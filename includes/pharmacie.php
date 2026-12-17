<?php
/**
 * ============================================================================
 *  Module Pharmacie — approvisionnement et lots
 * ============================================================================
 *  - Réception fournisseur (bon BR-AAAA-NNNNNN) : chaque ligne crée un lot
 *    (n° de lot + date de péremption) et un mouvement d'entrée.
 *  - La vente prélève les lots en FEFO (voir prelever_lots dans ventes.php).
 *  - Retrait des lots périmés : mouvement « perime » tracé.
 *  La vente au comptoir elle-même passe par la caisse (caisse/?module=pharmacie)
 *  et produit une facture normalisée certifiée comme les autres modules.
 * ============================================================================
 */
declare(strict_types=1);

require_once __DIR__ . '/ventes.php';

/**
 * Enregistre une réception fournisseur.
 * @param array $lignes [{produit_id, numero_lot, date_peremption (Y-m-d), quantite, prix_achat}]
 * @return int id de la réception
 */
function creer_reception(?int $fournisseurId, ?string $referenceBl, array $lignes, ?string $observation, int $userId): int
{
    $lignes = array_values(array_filter($lignes, fn($l) => (int) ($l['produit_id'] ?? 0) > 0 && (float) ($l['quantite'] ?? 0) > 0));
    if (!$lignes) throw new VenteException('Ajoutez au moins un produit avec une quantité.');
    $db = getDB();
    $db->beginTransaction();
    try {
        $numero = prochain_code('BR');
        $db->prepare('INSERT INTO receptions (numero, fournisseur_id, reference_bl, observation, utilisateur_id)
                      VALUES (:n, :f, :r, :o, :u)')
           ->execute([':n' => $numero, ':f' => $fournisseurId ?: null, ':r' => texte_ou_null($referenceBl, 60),
                      ':o' => texte_ou_null($observation, 255), ':u' => $userId]);
        $recId = (int) $db->lastInsertId();
        $prod = $db->prepare("SELECT * FROM produits WHERE id = :id AND module = 'pharmacie' FOR UPDATE");
        $total = 0.0;
        foreach ($lignes as $i => $l) {
            $prod->execute([':id' => (int) $l['produit_id']]);
            $p = $prod->fetch();
            if (!$p) throw new VenteException('Ligne ' . ($i + 1) . ' : produit de pharmacie introuvable.');
            $qte  = (float) $l['quantite'];
            $prix = max(0.0, (float) ($l['prix_achat'] ?? $p['prix_achat']));
            $lotNo = trim((string) ($l['numero_lot'] ?? ''));
            $per   = trim((string) ($l['date_peremption'] ?? ''));
            if ($p['gere_par_lot']) {
                if ($lotNo === '') throw new VenteException("« {$p['nom']} » : le numéro de lot est obligatoire.");
                $d = DateTime::createFromFormat('!Y-m-d', $per);
                if (!$d) throw new VenteException("« {$p['nom']} » : date de péremption invalide.");
                if ($d < new DateTime('today')) throw new VenteException("« {$p['nom']} » : lot déjà périmé, réception refusée.");
                $db->prepare('INSERT INTO lots (produit_id, numero_lot, date_peremption, quantite, quantite_initiale, prix_achat, reception_id)
                              VALUES (:p, :n, :d, :q, :q2, :pa, :r)')
                   ->execute([':p' => $p['id'], ':n' => mb_substr($lotNo, 0, 50), ':d' => $per, ':q' => $qte, ':q2' => $qte,
                              ':pa' => $prix, ':r' => $recId]);
                $lotId = (int) $db->lastInsertId();
            } else {
                $lotId = null;
            }
            mouvement_stock((int) $p['id'], 'entree', $qte, $numero, $lotNo !== '' ? "Lot $lotNo" : 'Réception', $userId, $lotId);
            if ($prix > 0) {
                $db->prepare('UPDATE produits SET prix_achat = :pa WHERE id = :id')->execute([':pa' => $prix, ':id' => $p['id']]);
            }
            $total += $qte * $prix;
        }
        $db->prepare('UPDATE receptions SET montant = :m WHERE id = :id')->execute([':m' => round($total, 2), ':id' => $recId]);
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('reception', "$numero (" . count($lignes) . ' ligne(s), ' . money($total) . ')');
    return $recId;
}

/** Sort du stock la quantité restante d'un lot (périmé, abîmé, rappel de lot). */
function retirer_lot(int $lotId, string $motif, int $userId): float
{
    $motif = trim($motif) ?: 'Lot périmé';
    $db = getDB();
    $db->beginTransaction();
    try {
        $st = $db->prepare('SELECT l.*, p.nom FROM lots l JOIN produits p ON p.id = l.produit_id WHERE l.id = :id FOR UPDATE');
        $st->execute([':id' => $lotId]);
        $lot = $st->fetch();
        if (!$lot) throw new VenteException('Lot introuvable.');
        $q = (float) $lot['quantite'];
        if ($q <= 0) throw new VenteException('Ce lot est déjà vide.');
        $db->prepare('UPDATE lots SET quantite = 0 WHERE id = :id')->execute([':id' => $lotId]);
        mouvement_stock((int) $lot['produit_id'], 'perime', -$q, 'LOT ' . $lot['numero_lot'], mb_substr($motif, 0, 255), $userId, $lotId);
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('lot_retire', "{$lot['nom']} lot {$lot['numero_lot']} : $q unité(s) — $motif");
    return $q;
}

/** Lots en stock périmés ou périmant sous $jours jours. */
function lots_a_surveiller(int $jours): array
{
    $st = getDB()->prepare("SELECT l.*, p.nom, p.dosage, p.forme, p.prix_vente,
                                   DATEDIFF(l.date_peremption, CURDATE()) AS jours_restants
                            FROM lots l JOIN produits p ON p.id = l.produit_id
                            WHERE l.quantite > 0 AND l.date_peremption <= DATE_ADD(CURDATE(), INTERVAL :j DAY)
                            ORDER BY l.date_peremption, p.nom");
    $st->bindValue(':j', max(0, $jours), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll();
}

/** Lots disponibles d'un produit (ordre FEFO). */
function lots_produit(int $produitId): array
{
    $st = getDB()->prepare('SELECT l.*, DATEDIFF(l.date_peremption, CURDATE()) AS jours_restants FROM lots l
                            WHERE l.produit_id = :p AND l.quantite > 0 ORDER BY l.date_peremption, l.id');
    $st->execute([':p' => $produitId]);
    return $st->fetchAll();
}

function charger_reception(int $id): ?array
{
    $db = getDB();
    $st = $db->prepare('SELECT r.*, f.nom AS fournisseur, CONCAT(u.prenom, " ", u.nom) AS agent FROM receptions r
                        LEFT JOIN fournisseurs f ON f.id = r.fournisseur_id LEFT JOIN utilisateurs u ON u.id = r.utilisateur_id
                        WHERE r.id = :id');
    $st->execute([':id' => $id]);
    $r = $st->fetch();
    if (!$r) return null;
    $st = $db->prepare("SELECT m.quantite, m.commentaire, p.nom, p.dosage, p.forme, l.numero_lot, l.date_peremption, l.prix_achat
                        FROM mouvements_stock m JOIN produits p ON p.id = m.produit_id LEFT JOIN lots l ON l.id = m.lot_id
                        WHERE m.reference = :n AND m.type = 'entree' ORDER BY m.id");
    $st->execute([':n' => $r['numero']]);
    $r['lignes'] = $st->fetchAll();
    return $r;
}

/** Désignation complète d'un médicament : nom + forme + dosage. */
function designation_medicament(array $p): string
{
    return trim($p['nom'] . ' ' . ($p['forme'] ?? '') . ' ' . ($p['dosage'] ?? ''));
}

function libelle_liste(string $l): string
{
    return ['libre' => 'Vente libre', 'liste_I' => 'Liste I', 'liste_II' => 'Liste II', 'stupefiant' => 'Stupéfiant'][$l] ?? $l;
}
