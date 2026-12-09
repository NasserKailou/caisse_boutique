<?php
/**
 * Logique métier des ventes : lecture des codes-barres, calcul des taxes,
 * enregistrement, mouvements de stock, certification DGI et avoirs.
 *
 * Règle d'or : le serveur ne fait JAMAIS confiance aux prix envoyés par le
 * navigateur. Seuls l'identifiant du produit et la quantité sont acceptés.
 */
declare(strict_types=1);

require_once __DIR__ . '/dgi_client.php';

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
    ];
}

const SQL_PRODUIT = 'SELECT p.*, c.nom AS categorie, c.couleur FROM produits p
                     LEFT JOIN categories c ON c.id = p.categorie_id WHERE p.actif = 1';

/**
 * Décode un code scanné.
 *  - code-barres exact (EAN-13, EAN-8, UPC, code interne) ;
 *  - code « balance » EAN-13 commençant par 20…29 : 2P PPPPP WWWWW C
 *    (PLU sur 5 chiffres + poids en grammes sur 5 chiffres).
 * @return array{produit:array, quantite:?float}|null
 */
function decoder_code(string $code): ?array
{
    $code = preg_replace('/\s+/', '', $code);
    if ($code === '' || strlen($code) > 32) return null;
    $db = getDB();

    $st = $db->prepare(SQL_PRODUIT . ' AND p.code_barre = :c LIMIT 1');
    $st->execute([':c' => $code]);
    if ($p = $st->fetch()) {
        return ['produit' => $p, 'quantite' => null];
    }

    $prefixes = array_map('trim', explode(',', (string) param('ean_poids_prefixes', '20,21,22,23,24,25,26,27,28,29')));
    if (preg_match('/^\d{13}$/', $code) && in_array(substr($code, 0, 2), $prefixes, true)) {
        $plu    = substr($code, 2, 5);
        $grammes = (int) substr($code, 7, 5);
        $st = $db->prepare(SQL_PRODUIT . ' AND p.code_plu = :plu AND p.vendu_au_poids = 1 LIMIT 1');
        $st->execute([':plu' => $plu]);
        if (($p = $st->fetch()) && $grammes > 0) {
            return ['produit' => $p, 'quantite' => $grammes / 1000];
        }
    }
    return null;
}

/** Recherche par nom, code-barres partiel ou PLU. */
function rechercher_produits(string $q, int $limite = 12): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $st = getDB()->prepare(SQL_PRODUIT . ' AND (p.nom LIKE :q OR p.code_barre LIKE :d OR p.code_plu = :e)
                            ORDER BY (p.nom LIKE :debut) DESC, p.nom LIMIT ' . (int) $limite);
    $st->execute([':q' => "%$q%", ':d' => "$q%", ':e' => $q, ':debut' => "$q%"]);
    return array_map('produit_public', $st->fetchAll());
}

/** Ajoute un mouvement de stock et met à jour le stock du produit. */
function mouvement_stock(int $produitId, string $type, float $quantite, ?string $ref, ?string $commentaire, ?int $userId): float
{
    $db = getDB();
    $db->prepare('UPDATE produits SET stock = stock + :q WHERE id = :id')->execute([':q' => $quantite, ':id' => $produitId]);
    $st = $db->prepare('SELECT stock FROM produits WHERE id = :id');
    $st->execute([':id' => $produitId]);
    $apres = (float) $st->fetchColumn();
    $db->prepare('INSERT INTO mouvements_stock (produit_id, type, quantite, stock_apres, reference, commentaire, utilisateur_id)
                  VALUES (:p, :t, :q, :a, :r, :c, :u)')
       ->execute([':p' => $produitId, ':t' => $type, ':q' => $quantite, ':a' => $apres,
                  ':r' => $ref, ':c' => $commentaire, ':u' => $userId]);
    return $apres;
}

// ---------------------------------------------------------------------
//  Calcul fiscal
// ---------------------------------------------------------------------

/**
 * Ventilation par groupe de taxe à partir de lignes [groupe_taxe, taux_tva, montant_ttc].
 * Les prix de vente sont TTC : HT = TTC / (1 + taux).
 */
function ventiler_taxes(array $lignes): array
{
    $g = [];
    foreach ($lignes as $l) {
        $code = $l['groupe_taxe'];
        $g[$code] ??= ['code' => $code, 'taux' => (float) $l['taux_tva'], 'ttc' => 0.0];
        $g[$code]['ttc'] += (float) $l['montant_ttc'];
    }
    ksort($g);
    $tot = ['groupes' => [], 'ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0];
    foreach ($g as $x) {
        $x['ht']  = round($x['ttc'] / (1 + $x['taux'] / 100));
        $x['tva'] = $x['ttc'] - $x['ht'];
        $tot['groupes'][] = $x;
        $tot['ht']  += $x['ht'];
        $tot['tva'] += $x['tva'];
        $tot['ttc'] += $x['ttc'];
    }
    return $tot;
}

/**
 * Construit les lignes d'une vente depuis le panier [{id, quantite}].
 * Les produits sont relus en base (verrouillés) : prix, taxe, stock.
 */
function construire_lignes(array $panier): array
{
    if (!$panier) throw new VenteException('Le panier est vide.');
    if (count($panier) > 300) throw new VenteException('Trop de lignes dans le panier.');

    $groupes = groupes_taxe();
    $db = getDB();
    $st = $db->prepare('SELECT * FROM produits WHERE id = :id AND actif = 1 FOR UPDATE');
    $stockNegatif = param('stock_negatif', '1') === '1';
    $lignes = [];

    foreach ($panier as $item) {
        $id  = (int) ($item['id'] ?? 0);
        $qte = round((float) ($item['quantite'] ?? 0), 3);
        $st->execute([':id' => $id]);
        $p = $st->fetch();
        if (!$p) throw new VenteException("Produit introuvable ou désactivé (#$id).");
        if ($qte <= 0 || $qte > 9999) throw new VenteException("Quantité invalide pour « {$p['nom']} ».");
        if ($p['unite'] === 'piece' && floor($qte) != $qte) {
            throw new VenteException("« {$p['nom']} » se vend à l'unité : quantité entière attendue.");
        }
        if (!$stockNegatif && (float) $p['stock'] < $qte) {
            throw new VenteException("Stock insuffisant pour « {$p['nom']} » (reste " . fmt_qte($p['stock'], $p['unite']) . ').');
        }
        $g = $groupes[$p['groupe_taxe']] ?? null;
        if (!$g) throw new VenteException("Groupe de taxe inactif pour « {$p['nom']} ».");

        $ttc  = round((float) $p['prix_vente'] * $qte);
        $taux = (float) $g['taux'];
        $ht   = round($ttc / (1 + $taux / 100));
        $lignes[] = [
            'produit_id'    => (int) $p['id'],
            'designation'   => $p['nom'],
            'code_barre'    => $p['code_barre'],
            'quantite'      => $qte,
            'unite'         => $p['unite'],
            'prix_unitaire' => (float) $p['prix_vente'],
            'groupe_taxe'   => $p['groupe_taxe'],
            'taux_tva'      => $taux,
            'montant_ttc'   => $ttc,
            'montant_ht'    => $ht,
            'montant_tva'   => $ttc - $ht,
        ];
    }
    return $lignes;
}

function inserer_lignes(int $venteId, array $lignes): void
{
    $st = getDB()->prepare('INSERT INTO lignes_vente (vente_id, produit_id, designation, code_barre, quantite, unite,
                              prix_unitaire, groupe_taxe, taux_tva, montant_ttc, montant_ht, montant_tva)
                            VALUES (:v, :p, :d, :cb, :q, :u, :pu, :g, :t, :ttc, :ht, :tva)');
    foreach ($lignes as $l) {
        $st->execute([':v' => $venteId, ':p' => $l['produit_id'], ':d' => $l['designation'], ':cb' => $l['code_barre'],
                      ':q' => $l['quantite'], ':u' => $l['unite'], ':pu' => $l['prix_unitaire'], ':g' => $l['groupe_taxe'],
                      ':t' => $l['taux_tva'], ':ttc' => $l['montant_ttc'], ':ht' => $l['montant_ht'], ':tva' => $l['montant_tva']]);
    }
}

// ---------------------------------------------------------------------
//  Enregistrement d'une vente
// ---------------------------------------------------------------------

/**
 * @param array $panier   [{id, quantite}]
 * @param array $paiement {mode, montant_recu?, operateur?, reference?}
 * @param array $client   {nom?, nif?}
 * @return int id de la vente
 */
function enregistrer_vente(array $panier, array $paiement, array $client, int $vendeurId): int
{
    $db = getDB();
    $db->beginTransaction();
    try {
        $lignes = construire_lignes($panier);
        $tot    = ventiler_taxes($lignes);

        $mode = (string) ($paiement['mode'] ?? '');
        if (!in_array($mode, ['especes', 'mobile_money', 'carte'], true)) {
            throw new VenteException('Mode de paiement invalide.');
        }
        $operateur = $reference = null;
        if ($mode === 'especes') {
            $recu = round((float) ($paiement['montant_recu'] ?? 0));
            if ($recu < $tot['ttc']) {
                throw new VenteException('Montant reçu insuffisant : ' . money($recu) . ' pour ' . money($tot['ttc']) . '.');
            }
        } else {
            $recu      = $tot['ttc'];
            $operateur = mb_substr(trim((string) ($paiement['operateur'] ?? '')), 0, 40) ?: null;
            $reference = mb_substr(trim((string) ($paiement['reference'] ?? '')), 0, 60) ?: null;
            if ($mode === 'mobile_money' && !$operateur) {
                throw new VenteException('Choisissez l\'opérateur Mobile Money.');
            }
        }

        $numero = prochain_numero('FV');
        $db->prepare('INSERT INTO ventes (numero, type, vendeur_id, client_nom, client_nif, total_ht, total_tva, total_ttc,
                        mode_paiement, operateur_paiement, reference_paiement, montant_recu, monnaie_rendue)
                      VALUES (:n, "FV", :v, :cn, :cnif, :ht, :tva, :ttc, :m, :op, :ref, :recu, :rendu)')
           ->execute([
               ':n' => $numero, ':v' => $vendeurId,
               ':cn'   => mb_substr(trim((string) ($client['nom'] ?? '')), 0, 150) ?: null,
               ':cnif' => mb_substr(trim((string) ($client['nif'] ?? '')), 0, 30) ?: null,
               ':ht' => $tot['ht'], ':tva' => $tot['tva'], ':ttc' => $tot['ttc'],
               ':m' => $mode, ':op' => $operateur, ':ref' => $reference,
               ':recu' => $recu, ':rendu' => $recu - $tot['ttc'],
           ]);
        $venteId = (int) $db->lastInsertId();

        inserer_lignes($venteId, $lignes);
        foreach ($lignes as $l) {
            mouvement_stock($l['produit_id'], 'vente', -$l['quantite'], $numero, null, $vendeurId);
        }
        $db->commit();
        return $venteId;
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
}

// ---------------------------------------------------------------------
//  Lecture
// ---------------------------------------------------------------------
function charger_vente(int $id): ?array
{
    $db = getDB();
    $st = $db->prepare('SELECT v.*, CONCAT(u.prenom, " ", u.nom) AS vendeur, o.numero AS numero_origine,
                               o.dgi_code AS dgi_code_origine, a.numero AS numero_avoir
                        FROM ventes v
                        JOIN utilisateurs u ON u.id = v.vendeur_id
                        LEFT JOIN ventes o ON o.id = v.vente_origine_id
                        LEFT JOIN ventes a ON a.id = v.avoir_id
                        WHERE v.id = :id');
    $st->execute([':id' => $id]);
    $v = $st->fetch();
    if (!$v) return null;
    $st = $db->prepare('SELECT * FROM lignes_vente WHERE vente_id = :id ORDER BY id');
    $st->execute([':id' => $id]);
    $v['lignes'] = $st->fetchAll();
    $v['taxes']  = ventiler_taxes($v['lignes']);
    return $v;
}

// ---------------------------------------------------------------------
//  Certification DGI
// ---------------------------------------------------------------------

/** Construit la facture au format attendu par l'API de certification. */
function facture_dgi(array $v): array
{
    $f = [
        'nif'       => (string) param('nif', ''),
        'type'      => $v['type'],
        'reference' => $v['numero'],
        'operator'  => ['id' => (string) $v['vendeur_id'], 'name' => $v['vendeur']],
        'client'    => ['name' => $v['client_nom'] ?: null, 'nif' => $v['client_nif'] ?: null],
        'items'     => array_map(fn($l) => [
            'code'     => $l['code_barre'],
            'name'     => $l['designation'],
            'price'    => (float) $l['prix_unitaire'],
            'quantity' => (float) $l['quantite'],
            'taxGroup' => $l['groupe_taxe'],
        ], $v['lignes']),
        'payment'   => [['name' => $v['mode_paiement'], 'amount' => (float) $v['total_ttc']]],
    ];
    if ($v['type'] === 'FA') {
        $f['originalInvoiceCode'] = $v['dgi_code_origine'];
    }
    return $f;
}

/**
 * Certifie une vente auprès de la DGI (ou du simulateur).
 * Une vente non certifiée reste enregistrée « en attente » et peut être relancée.
 */
function certifier_vente(int $id): array
{
    $v = charger_vente($id);
    if (!$v) throw new VenteException('Vente introuvable.');
    if ($v['statut_dgi'] === 'certifiee') return $v;

    $db = getDB();
    $res = DgiClient::depuisParametres()->certifier(facture_dgi($v));

    if ($res['ok']) {
        $d = $res['data'];
        $db->prepare('UPDATE ventes SET statut_dgi = "certifiee", dgi_uid = :uid, dgi_code = :c, dgi_nim = :nim,
                        dgi_compteurs = :k, dgi_date = :d, dgi_qr = :qr, dgi_signature = :s, dgi_message = NULL,
                        dgi_tentatives = dgi_tentatives + 1 WHERE id = :id')
           ->execute([':uid' => $d['uid'], ':c' => $d['codeDGI'], ':nim' => $d['nim'], ':k' => $d['counters'],
                      ':d' => $d['dateTime'], ':qr' => $d['qrCode'], ':s' => $d['signature'], ':id' => $id]);
    } else {
        $db->prepare('UPDATE ventes SET statut_dgi = "echec", dgi_message = :m, dgi_tentatives = dgi_tentatives + 1 WHERE id = :id')
           ->execute([':m' => mb_substr((string) $res['message'], 0, 255), ':id' => $id]);
        audit('dgi_echec', $v['numero'] . ' : ' . $res['message']);
    }
    return charger_vente($id);
}

/** Relance la certification de toutes les factures en attente / en échec. */
function certifier_en_attente(int $max = 50): array
{
    $ids = getDB()->query('SELECT id FROM ventes WHERE statut_dgi <> "certifiee" ORDER BY id LIMIT ' . (int) $max)
                  ->fetchAll(PDO::FETCH_COLUMN);
    $ok = 0;
    foreach ($ids as $id) {
        // Un avoir ne peut être certifié qu'après sa facture d'origine : l'ordre par id le garantit.
        if (certifier_vente((int) $id)['statut_dgi'] === 'certifiee') $ok++;
    }
    return ['total' => count($ids), 'certifiees' => $ok];
}

// ---------------------------------------------------------------------
//  Avoir (annulation d'une facture certifiée)
// ---------------------------------------------------------------------
function creer_avoir(int $venteId, string $motif, int $userId): int
{
    $motif = trim($motif);
    if (mb_strlen($motif) < 3) throw new VenteException('Indiquez le motif de l\'annulation.');

    $db = getDB();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT * FROM ventes WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $venteId]);
        $v = $st->fetch();
        if (!$v || $v['type'] !== 'FV')          throw new VenteException('Seule une facture de vente peut être annulée.');
        if ($v['avoir_id'])                      throw new VenteException('Cette facture est déjà annulée par un avoir.');
        if ($v['statut_dgi'] !== 'certifiee')    throw new VenteException('Certifiez d\'abord la facture avant de l\'annuler.');

        $st = $db->prepare('SELECT * FROM lignes_vente WHERE vente_id = :id');
        $st->execute([':id' => $venteId]);
        $lignes = $st->fetchAll();

        $numero = prochain_numero('FA');
        $db->prepare('INSERT INTO ventes (numero, type, vente_origine_id, vendeur_id, client_nom, client_nif, total_ht, total_tva,
                        total_ttc, mode_paiement, operateur_paiement, montant_recu, monnaie_rendue, motif_avoir)
                      VALUES (:n, "FA", :o, :u, :cn, :cnif, :ht, :tva, :ttc, :m, :op, :ttc2, 0, :motif)')
           ->execute([':n' => $numero, ':o' => $venteId, ':u' => $userId, ':cn' => $v['client_nom'], ':cnif' => $v['client_nif'],
                      ':ht' => $v['total_ht'], ':tva' => $v['total_tva'], ':ttc' => $v['total_ttc'], ':m' => $v['mode_paiement'],
                      ':op' => $v['operateur_paiement'], ':ttc2' => $v['total_ttc'], ':motif' => mb_substr($motif, 0, 255)]);
        $avoirId = (int) $db->lastInsertId();
        inserer_lignes($avoirId, $lignes);

        $db->prepare('UPDATE ventes SET avoir_id = :a, motif_avoir = :m WHERE id = :id')
           ->execute([':a' => $avoirId, ':m' => mb_substr($motif, 0, 255), ':id' => $venteId]);
        foreach ($lignes as $l) {
            mouvement_stock((int) $l['produit_id'], 'retour', (float) $l['quantite'], $numero, 'Avoir sur ' . $v['numero'], $userId);
        }
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('avoir', "$numero annule {$v['numero']} : $motif");
    certifier_vente($avoirId);
    return $avoirId;
}
