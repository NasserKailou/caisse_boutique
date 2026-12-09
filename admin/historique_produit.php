<?php
// admin/historique_produit.php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();

header('Content-Type: application/json; charset=utf-8');

$pid = (int)($_GET['id'] ?? 0);
if ($pid <= 0) {
    echo json_encode(['success' => false, 'message' => 'ID invalide']);
    exit;
}

try {
    $db = getDB();

    // Infos produit
    $stmt = $db->prepare("SELECT * FROM produits WHERE id = :id");
    $stmt->execute([':id' => $pid]);
    $produit = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$produit) {
        echo json_encode(['success' => false, 'message' => 'Produit introuvable']);
        exit;
    }

    // Entrées de stock
    $entrees = $db->prepare("
        SELECT e.id, e.quantite, e.commentaire, e.created_at,
               u.prenom, u.nom AS unom
        FROM entrees_stock e
        LEFT JOIN utilisateurs u ON u.id = e.admin_id
        WHERE e.produit_id = :pid
        ORDER BY e.created_at DESC
    ");
    $entrees->execute([':pid' => $pid]);
    $listeEntrees = $entrees->fetchAll(PDO::FETCH_ASSOC);

    // Ventes (lignes de vente liées à ce produit)
    // On suppose une table lignes_vente(produit_id, quantite, prix_unitaire, vente_id)
    // et une table ventes(id, numero, created_at, vendeur_id)
    $ventes = $db->prepare("
        SELECT lv.quantite, lv.prix_unitaire,
               v.id AS vente_id, v.numero, v.created_at,
               u.prenom, u.nom AS unom
        FROM lignes_vente lv
        JOIN ventes v        ON v.id = lv.vente_id
        LEFT JOIN utilisateurs u ON u.id = v.vendeur_id
        WHERE lv.produit_id = :pid
        ORDER BY v.created_at DESC
    ");
    $ventes->execute([':pid' => $pid]);
    $listeVentes = $ventes->fetchAll(PDO::FETCH_ASSOC);

    // Totaux
    $totalEntrees = array_sum(array_column($listeEntrees, 'quantite'));
    $totalVendu   = array_sum(array_column($listeVentes,  'quantite'));
    $caGenere     = 0;
    foreach ($listeVentes as $v) {
        $caGenere += (float)$v['prix_unitaire'] * (int)$v['quantite'];
    }

    echo json_encode([
        'success'      => true,
        'produit'      => $produit,
        'entrees'      => $listeEntrees,
        'ventes'       => $listeVentes,
        'totalEntrees' => $totalEntrees,
        'totalVendu'   => $totalVendu,
        'caGenere'     => $caGenere,
    ]);

} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
