<?php
/**
 * Facturation commune aux trois modules (alimentation, pharmacie, clinique) :
 * lecture des codes-barres, lots FEFO, tiers payant, calcul des taxes,
 * enregistrement, chaînage d'intégrité, certification et avoirs.
 *
 * Règle d'or : le serveur ne fait JAMAIS confiance aux prix envoyés par le
 * navigateur. Seuls l'identifiant du produit / de la prestation et la quantité
 * sont acceptés ; tout le reste est relu en base.
 */
declare(strict_types=1);

require_once __DIR__ . '/certification.php';

class VenteException extends RuntimeException {}

// ---------------------------------------------------------------------
//  Produits & codes-barres
// ---------------------------------------------------------------------

/** Représentation d'un produit renvoyée à la caisse. */
function produit_public(array $p): array
{
    return [
        'id'         => (int) $p['id'],
        'nom'        => $p['nom'],
        'code_barre' => $p['code_barre'],
        'prix'       => (float) $p['prix_vente'],
        'unite'      => $p['unite'],
        'poids'      => (bool) $p['vendu_au_poids'],
        'groupe'     => $p['groupe_taxe'],
        'stock'      => (float) $p['stock'],
        'categorie'  => $p['categorie'] ?? null,
        'couleur'    => $p['couleur'] ?? null,
        'dci'        => $p['dci'] ?? null,
        'forme'      => trim(($p['forme'] ?? '') . ' ' . ($p['dosage'] ?? '')) ?: null,
        'ordonnance' => (bool) ($p['ordonnance_requise'] ?? false),
        'liste'      => $p['liste'] ?? 'libre',
        'peremption' => $p['prochaine_peremption'] ?? null,
    ];
}

function sql_produit(string $module): string
{
    $peremption = $module === 'pharmacie'
        ? ', (SELECT MIN(l.date_peremption) FROM lots l WHERE l.produit_id = p.id AND l.quantite > 0 AND l.date_peremption >= CURDATE()) AS prochaine_peremption'
        : '';
    return "SELECT p.*, c.nom AS categorie, c.couleur$peremption FROM produits p
            LEFT JOIN categories c ON c.id = p.categorie_id WHERE p.actif = 1 AND p.module = " . getDB()->quote($module);
}

/**
 * Décode un code scanné :
 *  - code-barres exact (EAN-13, EAN-8, UPC, CIP, code interne) ;
 *  - code « balance » EAN-13 20…29 + PLU 5 chiffres + poids en grammes (alimentation).
 * @return array{produit:array, quantite:?float}|null
 */
function decoder_code(string $code, string $module = 'alimentation'): ?array
{
    $code = preg_replace('/\s+/', '', $code);
    if ($code === '' || strlen($code) > 32) return null;
    $db = getDB();

    $st = $db->prepare(sql_produit($module) . ' AND p.code_barre = :c LIMIT 1');
    $st->execute([':c' => $code]);
    if ($p = $st->fetch()) {
        return ['produit' => $p, 'quantite' => null];
    }

    if ($module === 'alimentation') {
        $prefixes = array_map('trim', explode(',', (string) param('ean_poids_prefixes', '20,21,22,23,24,25,26,27,28,29')));
        if (preg_match('/^\d{13}$/', $code) && in_array(substr($code, 0, 2), $prefixes, true)) {
            $plu     = substr($code, 2, 5);
            $grammes = (int) substr($code, 7, 5);
            $st = $db->prepare(sql_produit($module) . ' AND p.code_plu = :plu AND p.vendu_au_poids = 1 LIMIT 1');
            $st->execute([':plu' => $plu]);
            if (($p = $st->fetch()) && $grammes > 0) {
                return ['produit' => $p, 'quantite' => $grammes / 1000];
            }
        }
    }
    return null;
}

/** Recherche par nom, DCI (pharmacie), code-barres partiel ou PLU. */
function rechercher_produits(string $q, string $module = 'alimentation', int $limite = 12): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $st = getDB()->prepare(sql_produit($module) . ' AND (p.nom LIKE :q OR p.dci LIKE :q2 OR p.code_barre LIKE :d OR p.code_plu = :e)
                            ORDER BY (p.nom LIKE :debut) DESC, p.nom LIMIT ' . (int) $limite);
    $st->execute([':q' => "%$q%", ':q2' => "%$q%", ':d' => "$q%", ':e' => $q, ':debut' => "$q%"]);
    return array_map('produit_public', $st->fetchAll());
}

/** Ajoute un mouvement de stock et met à jour le stock du produit. */
function mouvement_stock(int $produitId, string $type, float $quantite, ?string $ref, ?string $commentaire, ?int $userId, ?int $lotId = null): float
{
    $db = getDB();
    $db->prepare('UPDATE produits SET stock = stock + :q WHERE id = :id')->execute([':q' => $quantite, ':id' => $produitId]);
    $st = $db->prepare('SELECT stock FROM produits WHERE id = :id');
    $st->execute([':id' => $produitId]);
    $apres = (float) $st->fetchColumn();
    $db->prepare('INSERT INTO mouvements_stock (produit_id, lot_id, type, quantite, stock_apres, reference, commentaire, utilisateur_id)
                  VALUES (:p, :l, :t, :q, :a, :r, :c, :u)')
       ->execute([':p' => $produitId, ':l' => $lotId, ':t' => $type, ':q' => $quantite, ':a' => $apres,
                  ':r' => $ref, ':c' => $commentaire, ':u' => $userId]);
    return $apres;
}

// ---------------------------------------------------------------------
//  Lots (pharmacie) — FEFO : premier périmé, premier sorti
// ---------------------------------------------------------------------

/**
 * Prélève $qte sur les lots NON périmés du produit, du plus proche de la
 * péremption au plus lointain. À appeler dans une transaction.
 * @return list<array{id:int, numero:string, peremption:string, qte:float}>
 */
function prelever_lots(array $produit, float $qte, string $ref, int $userId): array
{
    $db = getDB();
    $st = $db->prepare('SELECT * FROM lots WHERE produit_id = :p AND quantite > 0 AND date_peremption >= CURDATE()
                        ORDER BY date_peremption, id FOR UPDATE');
    $st->execute([':p' => $produit['id']]);
    $reste = $qte;
    $pris = [];
    foreach ($st->fetchAll() as $lot) {
        if ($reste <= 0) break;
        $q = min($reste, (float) $lot['quantite']);
        $db->prepare('UPDATE lots SET quantite = quantite - :q WHERE id = :id')->execute([':q' => $q, ':id' => $lot['id']]);
        mouvement_stock((int) $produit['id'], 'vente', -$q, $ref, null, $userId, (int) $lot['id']);
        $pris[] = ['id' => (int) $lot['id'], 'numero' => $lot['numero_lot'], 'peremption' => $lot['date_peremption'], 'qte' => $q];
        $reste -= $q;
    }
    if ($reste > 0.0001) {
        if (param('stock_negatif', '1') !== '1') {
            throw new VenteException("Stock non périmé insuffisant pour « {$produit['nom']} ».");
        }
        mouvement_stock((int) $produit['id'], 'vente', -$reste, $ref, 'Hors lot (stock insuffisant)', $userId);
    }
    return $pris;
}

/** Remet en stock (avoir) en recréditant les lots d'origine. */
function restituer_lots(int $produitId, float $qte, ?string $lotsJson, string $ref, string $commentaire, int $userId): void
{
    $db = getDB();
    $lots = $lotsJson ? (json_decode($lotsJson, true) ?: []) : [];
    $reste = $qte;
    foreach ($lots as $l) {
        if ($reste <= 0) break;
        $q = min($reste, (float) $l['qte']);
        $db->prepare('UPDATE lots SET quantite = quantite + :q WHERE id = :id')->execute([':q' => $q, ':id' => $l['id']]);
        mouvement_stock($produitId, 'retour', $q, $ref, $commentaire, $userId, (int) $l['id']);
        $reste -= $q;
    }
    if ($reste > 0.0001) {
        mouvement_stock($produitId, 'retour', $reste, $ref, $commentaire, $userId);
    }
}

// ---------------------------------------------------------------------
//  Calcul fiscal
// ---------------------------------------------------------------------

/**
 * Ventilation par groupe de taxe à partir de lignes [groupe_taxe, taux_tva, montant_ttc, montant_ht, taxe_specifique].
 *  - prix TTC (caisse)            : HT du groupe = TTC / (1 + taux) ;
 *  - prix HT (factures clients)   : TVA du groupe = HT × taux, TTC = HT + TVA.
 * La taxe spécifique (hors TVA) s'ajoute au total TTC : 'ttc' = Σ TTC des groupes + 'ts'.
 */
function ventiler_taxes(array $lignes, string $mode = 'TTC'): array
{
    $g = [];
    $ts = 0.0;
    foreach ($lignes as $l) {
        $code = $l['groupe_taxe'];
        $g[$code] ??= ['code' => $code, 'taux' => (float) $l['taux_tva'], 'ttc' => 0.0, 'ht' => 0.0];
        $g[$code]['ttc'] += (float) $l['montant_ttc'];
        $g[$code]['ht']  += (float) ($l['montant_ht'] ?? 0);
        $ts += (float) ($l['taxe_specifique'] ?? 0);
    }
    ksort($g);
    $tot = ['groupes' => [], 'ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0, 'ts' => $ts];
    foreach ($g as $x) {
        if ($mode === 'HT') {
            $x['ht']  = round($x['ht']);
            $x['tva'] = round($x['ht'] * $x['taux'] / 100);
            $x['ttc'] = $x['ht'] + $x['tva'];
        } else {
            $x['ht']  = round($x['ttc'] / (1 + $x['taux'] / 100));
            $x['tva'] = $x['ttc'] - $x['ht'];
        }
        $tot['groupes'][] = $x;
        $tot['ht']  += $x['ht'];
        $tot['tva'] += $x['tva'];
        $tot['ttc'] += $x['ttc'];
    }
    $tot['ttc'] += $ts;
    return $tot;
}

/** Base du précompte ISB : HT des groupes hors consignation, dépôts et débours. */
function base_isb(array $tot): float
{
    $b = 0.0;
    foreach ($tot['groupes'] as $x) {
        if (!in_array($x['code'], GROUPES_HORS_ISB, true)) $b += $x['ht'];
    }
    return $b;
}

/** Ligne de facture normalisée : taux du groupe et montants HT / TVA calculés. */
function ligne_facture(array $l): array
{
    if (isset($l['taux_tva'])) {
        $taux = (float) $l['taux_tva'];           // avoir : taux figé de la facture d'origine
    } else {
        $g = groupes_taxe()[$l['groupe_taxe']] ?? null;
        if (!$g) throw new VenteException("Groupe de taxe « {$l['groupe_taxe']} » inactif pour « {$l['designation']} ».");
        $taux = (float) $g['taux'];
    }
    $qte = (float) $l['quantite'];
    if (isset($l['prix_unitaire_ht']) && $l['prix_unitaire_ht'] !== null) {
        // Prix saisi hors taxe : HT de la ligne puis TVA
        $puHt = round((float) $l['prix_unitaire_ht'], 2);
        $ht   = round($puHt * $qte);
        $ttc  = $ht + round($ht * $taux / 100);
        $l['prix_unitaire_ht'] = $puHt;
        $l['prix_unitaire']    = round($puHt * (1 + $taux / 100), 2);
    } else {
        $ttc = round((float) $l['montant_ttc']);
        $ht  = round($ttc / (1 + $taux / 100));
        $l['prix_unitaire_ht'] = null;
    }
    $tsU = round((float) ($l['ts_unitaire'] ?? 0), 2);
    if ($tsU < 0) throw new VenteException("Taxe spécifique invalide pour « {$l['designation']} ».");
    $l['ts_unitaire']     = $tsU;
    $l['taxe_specifique'] = round($tsU * $qte);
    $l['montant_ttc']     = $ttc;
    return $l + [
        'produit_id' => null, 'prestation_id' => null, 'ligne_origine_id' => null, 'code_barre' => null,
        'unite' => 'piece', 'remise' => 0, 'lots' => null,
        'taux_tva' => $taux, 'montant_ht' => $ht, 'montant_tva' => $ttc - $ht,
    ];
}

/**
 * Construit les lignes d'une vente depuis le panier [{id, quantite}].
 * Les produits sont relus en base (verrouillés) : prix, taxe, stock.
 * Chaque ligne garde le produit lu dans '_produit' (retiré avant insertion).
 */
function construire_lignes(array $panier, string $module = 'alimentation'): array
{
    if (!$panier) throw new VenteException('Le panier est vide.');
    if (count($panier) > 300) throw new VenteException('Trop de lignes dans le panier.');

    $st = getDB()->prepare('SELECT * FROM produits WHERE id = :id AND actif = 1 AND module = :m FOR UPDATE');
    $stockNegatif = param('stock_negatif', '1') === '1';
    $lignes = [];

    foreach ($panier as $item) {
        $id  = (int) ($item['id'] ?? 0);
        $qte = round((float) ($item['quantite'] ?? 0), 3);
        $st->execute([':id' => $id, ':m' => $module]);
        $p = $st->fetch();
        if (!$p) throw new VenteException("Produit introuvable ou désactivé (#$id).");
        if ($qte <= 0 || $qte > 9999) throw new VenteException("Quantité invalide pour « {$p['nom']} ».");
        if ($p['unite'] === 'piece' && floor($qte) != $qte) {
            throw new VenteException("« {$p['nom']} » se vend à l'unité : quantité entière attendue.");
        }
        if (!$stockNegatif && (float) $p['stock'] < $qte) {
            throw new VenteException("Stock insuffisant pour « {$p['nom']} » (reste " . fmt_qte($p['stock'], $p['unite']) . ').');
        }
        $nom = $p['nom'];
        if ($module === 'pharmacie' && $p['dosage'] && !str_contains($nom, (string) $p['dosage'])) $nom .= ' ' . $p['dosage'];
        $l = ligne_facture([
            'produit_id'    => (int) $p['id'],
            'designation'   => mb_substr($nom, 0, 150),
            'code_barre'    => $p['code_barre'],
            'quantite'      => $qte,
            'unite'         => $p['unite'],
            'prix_unitaire' => (float) $p['prix_vente'],
            'groupe_taxe'   => $p['groupe_taxe'],
            'montant_ttc'   => round((float) $p['prix_vente'] * $qte),
        ]);
        $l['_produit'] = $p;
        $lignes[] = $l;
    }
    return $lignes;
}

/** Insère les lignes d'une facture ; renvoie les identifiants créés (même ordre). */
function inserer_lignes(int $venteId, array $lignes): array
{
    $st = getDB()->prepare('INSERT INTO lignes_vente (vente_id, produit_id, prestation_id, ligne_origine_id, designation, code_barre,
                              quantite, unite, prix_unitaire, prix_unitaire_ht, ts_unitaire, taxe_specifique, remise, groupe_taxe,
                              taux_tva, montant_ttc, montant_ht, montant_tva, lots)
                            VALUES (:v, :p, :pr, :o, :d, :cb, :q, :u, :pu, :puht, :tsu, :ts, :r, :g, :t, :ttc, :ht, :tva, :lots)');
    $ids = [];
    foreach ($lignes as $l) {
        $st->execute([':v' => $venteId, ':p' => $l['produit_id'], ':pr' => $l['prestation_id'], ':o' => $l['ligne_origine_id'],
                      ':d' => $l['designation'], ':cb' => $l['code_barre'], ':q' => $l['quantite'], ':u' => $l['unite'],
                      ':pu' => $l['prix_unitaire'], ':puht' => $l['prix_unitaire_ht'] ?? null, ':tsu' => $l['ts_unitaire'] ?? 0,
                      ':ts' => $l['taxe_specifique'] ?? 0, ':r' => $l['remise'], ':g' => $l['groupe_taxe'], ':t' => $l['taux_tva'],
                      ':ttc' => $l['montant_ttc'], ':ht' => $l['montant_ht'], ':tva' => $l['montant_tva'], ':lots' => $l['lots']]);
        $ids[] = (int) getDB()->lastInsertId();
    }
    return $ids;
}

function texte_ou_null(mixed $v, int $max): ?string
{
    $v = trim((string) ($v ?? ''));
    return $v === '' ? null : mb_substr($v, 0, $max);
}

// ---------------------------------------------------------------------
//  Création d'une facture (tous modules) — à appeler DANS une transaction
// ---------------------------------------------------------------------

/**
 * @param array $e en-tête : type, module, source, source_id, vente_origine_id, client_nom/nif/tel, patient_id,
 *                 partenaire_id, taux_couverture, prescripteur, ordonnance_ref, mode_paiement,
 *                 operateur_paiement, reference_paiement, montant_recu, motif_avoir
 * @return array{id:int, numero:string, lignes:list<int>, part_patient:float}
 */
function creer_facture(array $e, array $lignes, int $vendeurId): array
{
    if (!$lignes) throw new VenteException('La facture ne contient aucune ligne.');
    $db   = getDB();
    $type = $e['type'] ?? 'FV';
    if (!isset(TYPES_FACTURE[$type])) throw new VenteException("Type de facture inconnu : $type.");
    if (est_export($type)) {
        foreach ($lignes as $l) {
            if (!in_array($l['groupe_taxe'], GROUPES_EXPORT, true)) {
                throw new VenteException("Facture à l'exportation : groupe {$l['groupe_taxe']} non admis pour « {$l['designation']} » (groupes " . implode(', ', GROUPES_EXPORT) . ').');
            }
        }
    }
    $mode = ($e['mode_prix'] ?? 'TTC') === 'HT' ? 'HT' : 'TTC';
    $tot  = ventiler_taxes($lignes, $mode);
    $isbTaux = (float) ($e['isb_taux'] ?? 0);
    if (!in_array($isbTaux, [0.0, 2.0, 5.0], true)) throw new VenteException('Précompte ISB : taux de 2 % ou 5 % attendu.');
    $isb  = round(base_isb($tot) * $isbTaux / 100);
    $taux = !empty($e['partenaire_id']) ? max(0.0, min(100.0, (float) ($e['taux_couverture'] ?? 0))) : 0.0;
    $pec  = round($tot['ttc'] * $taux / 100);
    $partPatient = $tot['ttc'] + $isb - $pec;
    $recu = $e['montant_recu'] ?? $partPatient;

    $numero = prochain_numero($type);
    $db->prepare('INSERT INTO ventes (numero, type, mode_prix, total_ts, isb_taux, isb_montant, module, source, source_id, vente_origine_id, vendeur_id, client_nom, client_nif,
                    client_tel, patient_id, partenaire_id, taux_couverture, part_assureur, part_patient, prescripteur, ordonnance_ref,
                    total_ht, total_tva, total_ttc, mode_paiement, operateur_paiement, reference_paiement, montant_recu,
                    monnaie_rendue, motif_avoir)
                  VALUES (:n, :t, :mp, :ts, :isbt, :isb, :mod, :src, :sid, :o, :v, :cn, :cnif, :ctel, :pat, :part, :taux, :pec, :pp, :presc, :ord,
                    :ht, :tva, :ttc, :mode, :op, :ref, :recu, :rendu, :motif)')
       ->execute([
           ':n' => $numero, ':t' => $type, ':mp' => $mode, ':ts' => $tot['ts'], ':isbt' => $isbTaux, ':isb' => $isb, ':mod' => $e['module'] ?? 'alimentation', ':src' => $e['source'] ?? 'caisse',
           ':sid' => $e['source_id'] ?? null, ':o' => $e['vente_origine_id'] ?? null, ':v' => $vendeurId,
           ':cn' => texte_ou_null($e['client_nom'] ?? null, 150), ':cnif' => texte_ou_null($e['client_nif'] ?? null, 30),
           ':ctel' => texte_ou_null($e['client_tel'] ?? null, 30), ':pat' => $e['patient_id'] ?? null,
           ':part' => $e['partenaire_id'] ?? null, ':taux' => $taux, ':pec' => $pec, ':pp' => $partPatient,
           ':presc' => texte_ou_null($e['prescripteur'] ?? null, 150), ':ord' => texte_ou_null($e['ordonnance_ref'] ?? null, 60),
           ':ht' => $tot['ht'], ':tva' => $tot['tva'], ':ttc' => $tot['ttc'],
           ':mode' => $partPatient <= 0 && $pec > 0 ? 'tiers_payant' : ($e['mode_paiement'] ?? 'especes'),
           ':op' => $e['operateur_paiement'] ?? null, ':ref' => $e['reference_paiement'] ?? null,
           ':recu' => $recu, ':rendu' => max(0, $recu - $partPatient),
           ':motif' => texte_ou_null($e['motif_avoir'] ?? null, 255),
       ]);
    $id = (int) $db->lastInsertId();
    $lignesIds = inserer_lignes($id, $lignes);
    chainer_vente($id);
    return ['id' => $id, 'numero' => $numero, 'lignes' => $lignesIds, 'part_patient' => $partPatient];
}

/** Contrôle le règlement de la part patient et renvoie les champs de paiement. */
function valider_paiement(array $paiement, float $aPayer): array
{
    if ($aPayer <= 0) {
        return ['mode_paiement' => 'tiers_payant', 'montant_recu' => 0];
    }
    $mode = (string) ($paiement['mode'] ?? '');
    if (!in_array($mode, ['especes', 'mobile_money', 'carte', 'cheque'], true)) {
        throw new VenteException('Mode de paiement invalide.');
    }
    if ($mode === 'especes') {
        $recu = round((float) ($paiement['montant_recu'] ?? 0));
        if ($recu < $aPayer) {
            throw new VenteException('Montant reçu insuffisant : ' . money($recu) . ' pour ' . money($aPayer) . '.');
        }
        return ['mode_paiement' => 'especes', 'montant_recu' => $recu];
    }
    $operateur = texte_ou_null($paiement['operateur'] ?? null, 40);
    if ($mode === 'mobile_money' && !$operateur) {
        throw new VenteException('Choisissez l\'opérateur Mobile Money.');
    }
    return ['mode_paiement' => $mode, 'montant_recu' => $aPayer, 'operateur_paiement' => $operateur,
            'reference_paiement' => texte_ou_null($paiement['reference'] ?? null, 60)];
}

/** Tiers payant : partenaire actif et taux appliqué (taux saisi borné, sinon taux du partenaire). */
function tiers_payant(?int $partenaireId, mixed $taux): array
{
    if (!$partenaireId) return ['partenaire_id' => null, 'taux_couverture' => 0.0];
    $st = getDB()->prepare('SELECT * FROM partenaires WHERE id = :id AND actif = 1');
    $st->execute([':id' => $partenaireId]);
    $p = $st->fetch();
    if (!$p) throw new VenteException('Assurance / tiers payant introuvable ou désactivé.');
    $t = decimal_ou_null($taux);
    $t = $t === null ? (float) $p['taux_couverture'] : $t;
    if ($t < 0 || $t > 100) throw new VenteException('Taux de prise en charge invalide (0 à 100 %).');
    return ['partenaire_id' => (int) $p['id'], 'taux_couverture' => $t];
}

// ---------------------------------------------------------------------
//  Vente au comptoir (alimentation, pharmacie)
// ---------------------------------------------------------------------

/**
 * @param array $panier   [{id, quantite}]
 * @param array $paiement {mode, montant_recu?, operateur?, reference?}
 * @param array $client   {nom?, nif?, tel?}
 * @param array $opts     module, patient_id, partenaire_id, taux, prescripteur, ordonnance_ref, ordonnance_id, ticket_id, panier_id
 * @return int id de la vente
 */
function enregistrer_vente(array $panier, array $paiement, array $client, int $vendeurId, array $opts = []): int
{
    $module = ($opts['module'] ?? '') === 'pharmacie' ? 'pharmacie' : 'alimentation';
    $db = getDB();
    $db->beginTransaction();
    try {
        // Panier préparé par un vendeur (ou mis en attente) : verrouillé pour ne jamais être encaissé deux fois
        $panierSrc = null;
        if (!empty($opts['panier_id'])) {
            $st = $db->prepare('SELECT * FROM paniers_attente WHERE id = :p FOR UPDATE');
            $st->execute([':p' => (int) $opts['panier_id']]);
            $panierSrc = $st->fetch() ?: null;
            if ($panierSrc && $panierSrc['statut'] === 'repris') throw new VenteException('Ce panier a déjà été encaissé.');
            if ($panierSrc && $panierSrc['statut'] === 'abandonne') throw new VenteException('Ce panier a été annulé.');
        }
        $lignes = construire_lignes($panier, $module);
        $tot    = ventiler_taxes($lignes);

        $e = ['module' => $module, 'source' => $module === 'pharmacie' ? 'comptoir' : 'caisse',
              'client_nom' => $client['nom'] ?? null, 'client_nif' => $client['nif'] ?? null, 'client_tel' => $client['tel'] ?? null];

        if ($module === 'pharmacie') {
            $patientId = (int) ($opts['patient_id'] ?? 0) ?: null;
            if ($patientId) {
                $st = $db->prepare('SELECT * FROM patients WHERE id = :id AND actif = 1');
                $st->execute([':id' => $patientId]);
                $pat = $st->fetch();
                if (!$pat) throw new VenteException('Patient introuvable.');
                $e['patient_id'] = $patientId;
                $e['client_nom'] = texte_ou_null($e['client_nom'], 150) ?? nom_patient($pat);
                $e['client_tel'] = texte_ou_null($e['client_tel'], 30) ?? $pat['telephone'];
            }
            $e += tiers_payant((int) ($opts['partenaire_id'] ?? 0) ?: null, $opts['taux'] ?? null);
            if ($e['partenaire_id'] && !$patientId && texte_ou_null($e['client_nom'], 150) === null) {
                throw new VenteException('Tiers payant : indiquez le patient bénéficiaire de la prise en charge.');
            }
            $e['prescripteur']   = $opts['prescripteur'] ?? null;
            $e['ordonnance_ref'] = $opts['ordonnance_ref'] ?? null;
            // Médicaments sur ordonnance délivrés sans ordonnance : par défaut la vente passe (le comptoir ne doit
            // pas être bloqué) et l'écart est tracé au journal ; bloquant si l'administrateur l'a décidé.
            $sousOrdonnance = array_filter($lignes, fn($l) => !empty($l['_produit']['ordonnance_requise']));
            $sansOrdonnance = null;
            if ($sousOrdonnance && texte_ou_null($e['prescripteur'], 150) === null
                && texte_ou_null($e['ordonnance_ref'], 60) === null && empty($opts['ordonnance_id'])) {
                $sansOrdonnance = implode(', ', array_map(fn($l) => $l['designation'], $sousOrdonnance));
                if (param('pharma_ordonnance_bloquante', '0') === '1') {
                    throw new VenteException("Ordonnance obligatoire pour : $sansOrdonnance. Renseignez le prescripteur ou le n° d'ordonnance.");
                }
            }
            // Client par défaut (« Client 1 ») : le client ne donne son nom que s'il le demande
            if (!$patientId && texte_ou_null($e['client_nom'], 150) === null) {
                $e['client_nom'] = (string) param('pharma_client_defaut', 'Client 1') ?: 'Client 1';
            }
        }

        $pec = !empty($e['partenaire_id']) ? round($tot['ttc'] * (float) $e['taux_couverture'] / 100) : 0;
        $e += valider_paiement($paiement, $tot['ttc'] - $pec);

        $produits = array_column($lignes, '_produit');
        $f = creer_facture($e, array_map(fn($l) => array_diff_key($l, ['_produit' => 1]), $lignes), $vendeurId);
        if (!empty($sansOrdonnance)) audit('vente_sans_ordonnance', "{$f['numero']} : $sansOrdonnance");

        // Sorties de stock : lots FEFO (pharmacie) ou mouvement simple
        foreach ($lignes as $i => $l) {
            $p = $produits[$i];
            if ($module === 'pharmacie' && $p['gere_par_lot']) {
                $lots = prelever_lots($p, (float) $l['quantite'], $f['numero'], $vendeurId);
                $db->prepare('UPDATE lignes_vente SET lots = :l WHERE id = :id')
                   ->execute([':l' => $lots ? json_encode($lots) : null, ':id' => $f['lignes'][$i]]);
            } else {
                mouvement_stock((int) $l['produit_id'], 'vente', -$l['quantite'], $f['numero'], null, $vendeurId);
            }
        }

        // Ordonnance de la clinique dispensée, ticket de file clos, panier en attente repris
        if (!empty($opts['ordonnance_id'])) {
            marquer_ordonnance_dispensee((int) $opts['ordonnance_id'], $f['id'], $lignes);
        }
        if (!empty($opts['ticket_id'])) {
            $db->prepare("UPDATE files_tickets SET vente_id = :v, statut = 'termine', termine_at = NOW() WHERE id = :t")
               ->execute([':v' => $f['id'], ':t' => (int) $opts['ticket_id']]);
        }
        if ($panierSrc) {
            $db->prepare("UPDATE paniers_attente SET statut = 'repris', vente_id = :v, repris_par = :u WHERE id = :p")
               ->execute([':v' => $f['id'], ':u' => $vendeurId, ':p' => (int) $panierSrc['id']]);
            // Vente préparée par un vendeur : on garde son nom (hors empreinte fiscale, simple information)
            if ($panierSrc['destination'] === 'caisse' && (int) $panierSrc['cree_par'] !== $vendeurId) {
                $db->prepare('UPDATE ventes SET prepare_par = :p WHERE id = :id')->execute([':p' => (int) $panierSrc['cree_par'], ':id' => $f['id']]);
            }
        }
        $db->commit();
        return $f['id'];
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
}

/** Met à jour les quantités délivrées d'une ordonnance (statut partielle / dispensée). */
function marquer_ordonnance_dispensee(int $ordonnanceId, int $venteId, array $lignes): void
{
    $db = getDB();
    $vendu = [];
    foreach ($lignes as $l) $vendu[(int) $l['produit_id']] = ($vendu[(int) $l['produit_id']] ?? 0) + (float) $l['quantite'];
    $st = $db->prepare('SELECT * FROM ordonnance_lignes WHERE ordonnance_id = :o');
    $st->execute([':o' => $ordonnanceId]);
    $complet = true;
    foreach ($st->fetchAll() as $ol) {
        $manque = (int) $ol['quantite'] - (int) $ol['quantite_delivree'];
        $q = $ol['produit_id'] ? (int) min($manque, $vendu[(int) $ol['produit_id']] ?? 0) : 0;
        if ($q > 0) {
            $db->prepare('UPDATE ordonnance_lignes SET quantite_delivree = quantite_delivree + :q WHERE id = :id')
               ->execute([':q' => $q, ':id' => $ol['id']]);
            $vendu[(int) $ol['produit_id']] -= $q;
        }
        if ($manque - max(0, $q) > 0) $complet = false;
    }
    $db->prepare('UPDATE ordonnances SET statut = :s, vente_id = :v WHERE id = :id')
       ->execute([':s' => $complet ? 'dispensee' : 'partielle', ':v' => $venteId, ':id' => $ordonnanceId]);
}

// ---------------------------------------------------------------------
//  Lecture
// ---------------------------------------------------------------------
function charger_vente(int $id): ?array
{
    $db = getDB();
    $st = $db->prepare("SELECT v.*, CONCAT(u.prenom, ' ', u.nom) AS vendeur, CONCAT(pp.prenom, ' ', pp.nom) AS prepare_par_nom,
                               o.numero AS numero_origine, o.dgi_code AS dgi_code_origine, o.dgi_nim AS dgi_nim_origine,
                               o.dgi_cpt_type AS dgi_cpt_type_origine, o.dgi_cpt_total AS dgi_cpt_total_origine,
                               o.certif_canal AS canal_origine, o.statut_dgi AS statut_dgi_origine,
                               a.numero AS numero_avoir,
                               TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient_nom, p.numero AS patient_numero,
                               p.telephone AS patient_tel, p.adresse AS patient_adresse, pa.nom AS partenaire_nom
                        FROM ventes v
                        JOIN utilisateurs u ON u.id = v.vendeur_id
                        LEFT JOIN utilisateurs pp ON pp.id = v.prepare_par
                        LEFT JOIN ventes o ON o.id = v.vente_origine_id
                        LEFT JOIN ventes a ON a.id = v.avoir_id
                        LEFT JOIN patients p ON p.id = v.patient_id
                        LEFT JOIN partenaires pa ON pa.id = v.partenaire_id
                        WHERE v.id = :id");
    $st->execute([':id' => $id]);
    $v = $st->fetch();
    if (!$v) return null;
    $st = $db->prepare('SELECT * FROM lignes_vente WHERE vente_id = :id ORDER BY id');
    $st->execute([':id' => $id]);
    $v['lignes'] = $st->fetchAll();
    $v['taxes']  = ventiler_taxes($v['lignes'], $v['mode_prix'] ?? 'TTC');
    return $v;
}

// ---------------------------------------------------------------------
//  Certification
// ---------------------------------------------------------------------

/** Canal à utiliser : un avoir suit le canal de sa facture d'origine. */
function canal_pour(array $v): string
{
    if (est_avoir($v['type']) && !empty($v['canal_origine'])) return $v['canal_origine'];
    return certif_canal();
}

/**
 * Certifie une facture par le canal configuré (MCF ou API DGI, réel ou simulé).
 * Une facture non certifiée reste enregistrée « en attente / échec » et peut être relancée.
 */
function certifier_vente(int $id): array
{
    $v = charger_vente($id);
    if (!$v) throw new VenteException('Facture introuvable.');
    if ($v['statut_dgi'] === 'certifiee') return $v;

    $db    = getDB();
    $canal = canal_pour($v);
    $echec = function (string $msg) use ($db, $id): array {
        $db->prepare('UPDATE ventes SET statut_dgi = "echec", dgi_message = :m, dgi_tentatives = dgi_tentatives + 1 WHERE id = :id')
           ->execute([':m' => mb_substr($msg, 0, 255), ':id' => $id]);
        return charger_vente($id);
    };
    if (est_avoir($v['type']) && $v['statut_dgi_origine'] !== 'certifiee') {
        return $echec('Facture d\'origine non certifiée : certifiez-la d\'abord.');
    }
    if (certif_production() && canal_simule($canal) && est_type_vente($v['type'])) {
        return $echec('Environnement de PRODUCTION : canal simulé interdit (configurez le MCF ou l\'API DGI).');
    }

    $t0  = microtime(true);
    $res = certifier_par_canal($canal, $v);
    journaliser_certification($v, $canal, $res, (int) round((microtime(true) - $t0) * 1000));

    if ($res['ok']) {
        $d = $res['data'];
        $db->prepare('UPDATE ventes SET statut_dgi = "certifiee", certif_canal = :canal, dgi_uid = :uid, dgi_code = :c, dgi_nim = :nim,
                        dgi_compteurs = :k, dgi_cpt_type = :kt, dgi_cpt_total = :ktot, dgi_date = :d, dgi_qr = :qr,
                        dgi_signature = :s, dgi_message = NULL, dgi_tentatives = dgi_tentatives + 1 WHERE id = :id')
           ->execute([':canal' => $canal, ':uid' => $d['uid'], ':c' => $d['code'], ':nim' => $d['nim'], ':k' => $d['compteurs'],
                      ':kt' => $d['cpt_type'], ':ktot' => $d['cpt_total'], ':d' => $d['date'], ':qr' => $d['qr'],
                      ':s' => $d['signature'], ':id' => $id]);
        return charger_vente($id);
    }
    audit('certification_echec', $v['numero'] . ' (' . $canal . ') : ' . $res['message']);
    return $echec((string) $res['message']);
}

/** Relance la certification des factures en attente / en échec (ordre d'émission). */
function certifier_en_attente(int $max = 50): array
{
    $ids = getDB()->query('SELECT id FROM ventes WHERE statut_dgi <> "certifiee" ORDER BY id LIMIT ' . (int) $max)
                  ->fetchAll(PDO::FETCH_COLUMN);
    $ok = 0;
    foreach ($ids as $id) {
        if (certifier_vente((int) $id)['statut_dgi'] === 'certifiee') $ok++;
    }
    return ['total' => count($ids), 'certifiees' => $ok];
}

// ---------------------------------------------------------------------
//  Avoir (annulation totale ou partielle d'une facture certifiée)
// ---------------------------------------------------------------------

/** Lignes d'une facture de vente pas encore annulées par un avoir. */
function lignes_annulables(int $venteId): array
{
    $st = getDB()->prepare('SELECT l.* FROM lignes_vente l
                            WHERE l.vente_id = :id AND NOT EXISTS (SELECT 1 FROM lignes_vente a WHERE a.ligne_origine_id = l.id)
                            ORDER BY l.id');
    $st->execute([':id' => $venteId]);
    return $st->fetchAll();
}

/**
 * @param ?array $ligneIds lignes de la FV à annuler (null = toutes les lignes restantes)
 * @return int id de l'avoir
 */
/**
 * Motif d'annulation saisi : un motif de la liste (+ précision facultative) ou « autre » + précision obligatoire.
 * Le motif est imprimé sur la facture d'avoir et tracé au journal d'audit.
 */
function motif_annulation(string $type, string $precision): string
{
    $type = trim($type);
    $precision = trim($precision);
    if ($type === '') throw new VenteException('Choisissez le motif de l\'annulation.');
    if ($type === 'autre') {
        if (mb_strlen($precision) < 5) throw new VenteException('Précisez le motif de l\'annulation (5 caractères au moins).');
        return mb_substr($precision, 0, 255);
    }
    return mb_substr($type . ($precision !== '' ? ' — ' . $precision : ''), 0, 255);
}

function creer_avoir(int $venteId, string $motif, int $userId, ?array $ligneIds = null): int
{
    $motif = trim($motif);
    if (mb_strlen($motif) < 3) throw new VenteException('Indiquez le motif de l\'annulation.');

    $db = getDB();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM ventes WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $venteId]);
        $v = $st->fetch();
        if (!$v || !est_type_vente($v['type'])) throw new VenteException('Seule une facture de vente ou d\'acompte peut être annulée.');
        if ($v['avoir_id'])                   throw new VenteException('Cette facture est déjà entièrement annulée.');
        if ($v['statut_dgi'] !== 'certifiee') throw new VenteException('Certifiez d\'abord la facture avant de l\'annuler.');

        $restantes = lignes_annulables($venteId);
        $voulues   = $ligneIds === null ? null : array_map('intval', $ligneIds);
        $choisies  = $voulues === null ? $restantes
                   : array_values(array_filter($restantes, fn($l) => in_array((int) $l['id'], $voulues, true)));
        if (!$choisies) throw new VenteException('Aucune ligne à annuler (déjà annulée ?).');

        $lignes = array_map(fn($l) => ligne_facture([
            'produit_id' => $l['produit_id'], 'prestation_id' => $l['prestation_id'], 'ligne_origine_id' => (int) $l['id'],
            'designation' => $l['designation'], 'code_barre' => $l['code_barre'], 'quantite' => $l['quantite'],
            'unite' => $l['unite'], 'prix_unitaire' => $l['prix_unitaire'], 'prix_unitaire_ht' => $l['prix_unitaire_ht'],
            'ts_unitaire' => $l['ts_unitaire'], 'remise' => $l['remise'],
            'groupe_taxe' => $l['groupe_taxe'], 'taux_tva' => $l['taux_tva'], 'montant_ttc' => $l['montant_ttc'], 'lots' => $l['lots'],
        ]), $choisies);

        $f = creer_facture([
            'type' => type_avoir_pour($v['type']), 'mode_prix' => $v['mode_prix'], 'isb_taux' => $v['isb_taux'], 'module' => $v['module'], 'source' => $v['source'], 'source_id' => $v['source_id'],
            'vente_origine_id' => $venteId, 'client_nom' => $v['client_nom'], 'client_nif' => $v['client_nif'],
            'client_tel' => $v['client_tel'], 'patient_id' => $v['patient_id'], 'partenaire_id' => $v['partenaire_id'],
            'taux_couverture' => $v['taux_couverture'], 'prescripteur' => $v['prescripteur'], 'ordonnance_ref' => $v['ordonnance_ref'],
            'mode_paiement' => $v['mode_paiement'], 'operateur_paiement' => $v['operateur_paiement'], 'motif_avoir' => $motif,
        ], $lignes, $userId);
        if ($v['module'] === 'facturation') {
            $db->prepare('UPDATE ventes SET client_id = :c, client_adresse = :a, objet = :o WHERE id = :id')
               ->execute([':c' => $v['client_id'], ':a' => $v['client_adresse'], ':o' => $v['objet'], ':id' => $f['id']]);
        }

        $complet = count($choisies) === count($restantes);
        $db->prepare('UPDATE ventes SET avoir_id = IF(:c = 1, :a, avoir_id), motif_avoir = :m WHERE id = :id')
           ->execute([':c' => $complet ? 1 : 0, ':a' => $f['id'], ':m' => mb_substr($motif, 0, 255), ':id' => $venteId]);

        foreach ($choisies as $l) {
            if ($l['produit_id']) {
                restituer_lots((int) $l['produit_id'], (float) $l['quantite'], $l['lots'], $f['numero'], 'Avoir sur ' . $v['numero'], $userId);
            }
            if ($l['prestation_id']) {
                $db->prepare("UPDATE prestations SET statut = 'annulee', avoir_id = :a WHERE id = :p")
                   ->execute([':a' => $f['id'], ':p' => $l['prestation_id']]);
            }
        }
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('avoir', "{$f['numero']} " . ($complet ? 'annule' : 'annule partiellement') . " {$v['numero']} : $motif");
    certifier_vente($f['id']);
    return $f['id'];
}

// ---------------------------------------------------------------------
//  Inaltérabilité : chaînage SHA-256 des factures dans l'ordre d'émission
// ---------------------------------------------------------------------

/** Données figées d'une facture entrant dans l'empreinte. */
function contenu_empreinte(array $v, array $lignes, int $rang, string $precedente): string
{
    $n2 = fn($x) => number_format((float) $x, 2, '.', '');
    $parts = [$rang, $v['numero'], $v['type'], $v['module'], $v['vendeur_id'], $v['vente_origine_id'] ?? '',
              $n2($v['total_ht']), $n2($v['total_tva']), $n2($v['total_ttc']), $n2($v['part_assureur']),
              $v['patient_id'] ?? '', $v['partenaire_id'] ?? ''];
    // Champs ajoutés en 3.2 : présents dans l'empreinte seulement s'ils sont utilisés (chaînes antérieures inchangées)
    if (($v['mode_prix'] ?? 'TTC') !== 'TTC' || (float) ($v['total_ts'] ?? 0) != 0 || (float) ($v['isb_montant'] ?? 0) != 0) {
        $parts[] = implode('~', [$v['mode_prix'], $n2($v['total_ts']), $n2($v['isb_taux']), $n2($v['isb_montant'])]);
    }
    foreach ($lignes as $l) {
        $x = [$l['designation'], number_format((float) $l['quantite'], 3, '.', ''),
              $n2($l['prix_unitaire']), $l['groupe_taxe'], $n2($l['montant_ttc'])];
        if ((float) ($l['taxe_specifique'] ?? 0) != 0 || ($l['prix_unitaire_ht'] ?? null) !== null) {
            $x[] = $n2($l['prix_unitaire_ht'] ?? 0);
            $x[] = $n2($l['taxe_specifique'] ?? 0);
        }
        $parts[] = implode('~', $x);
    }
    $parts[] = $precedente;
    return implode('|', $parts);
}

/** Calcule et enregistre l'empreinte d'une facture (dans la transaction de création). */
function chainer_vente(int $id): void
{
    $db = getDB();
    $db->exec("INSERT IGNORE INTO sequences (nom, valeur) VALUES ('CHAINE', 0)");
    $rang = (int) $db->query("SELECT valeur FROM sequences WHERE nom = 'CHAINE' FOR UPDATE")->fetchColumn() + 1;
    $db->prepare("UPDATE sequences SET valeur = :v WHERE nom = 'CHAINE'")->execute([':v' => $rang]);
    $prec = (string) ($db->query('SELECT empreinte FROM ventes WHERE rang_chaine = ' . ($rang - 1))->fetchColumn() ?: str_repeat('0', 64));

    $st = $db->prepare('SELECT * FROM ventes WHERE id = :id');
    $st->execute([':id' => $id]);
    $v = $st->fetch();
    $st = $db->prepare('SELECT * FROM lignes_vente WHERE vente_id = :id ORDER BY id');
    $st->execute([':id' => $id]);
    $hash = hash('sha256', contenu_empreinte($v, $st->fetchAll(), $rang, $prec));
    $db->prepare('UPDATE ventes SET rang_chaine = :r, empreinte_prec = :p, empreinte = :h WHERE id = :id')
       ->execute([':r' => $rang, ':p' => $prec, ':h' => $hash, ':id' => $id]);
}

/**
 * Vérifie toute la chaîne : chaque facture doit avoir l'empreinte recalculée
 * attendue et pointer sur la précédente. Toute modification en base est détectée.
 * @return array{total:int, ok:bool, erreurs:list<string>}
 */
function verifier_chaine(): array
{
    $db = getDB();
    $lignesPar = [];
    foreach ($db->query('SELECT * FROM lignes_vente ORDER BY vente_id, id') as $l) {
        $lignesPar[(int) $l['vente_id']][] = $l;
    }
    $erreurs = [];
    $prec = str_repeat('0', 64);
    $attendu = 1;
    $n = 0;
    foreach ($db->query('SELECT * FROM ventes ORDER BY rang_chaine IS NULL, rang_chaine') as $v) {
        $n++;
        if ($v['rang_chaine'] === null) { $erreurs[] = "{$v['numero']} : facture non chaînée."; continue; }
        if ((int) $v['rang_chaine'] !== $attendu) $erreurs[] = "Rupture de séquence avant {$v['numero']} (rang {$v['rang_chaine']}, attendu $attendu).";
        if ($v['empreinte_prec'] !== $prec) $erreurs[] = "{$v['numero']} : lien vers la facture précédente invalide.";
        $calc = hash('sha256', contenu_empreinte($v, $lignesPar[(int) $v['id']] ?? [], (int) $v['rang_chaine'], (string) $v['empreinte_prec']));
        if (!hash_equals((string) $v['empreinte'], $calc)) $erreurs[] = "{$v['numero']} : contenu modifié après émission (empreinte invalide).";
        $prec = (string) $v['empreinte'];
        $attendu = (int) $v['rang_chaine'] + 1;
        if (count($erreurs) > 200) break;
    }
    return ['total' => $n, 'ok' => !$erreurs, 'erreurs' => $erreurs];
}
