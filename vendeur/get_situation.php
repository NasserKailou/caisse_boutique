<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();

ob_start();
header('Content-Type: application/json; charset=utf-8');

$vendeur_id = (int)(
    $_SESSION['user']['id']
    ?? $_SESSION['utilisateur']['id']
    ?? 0
);
$debut = $_GET['debut'] ?? date('Y-m-01');
$fin   = $_GET['fin']   ?? date('Y-m-d');

$db = getDB();

try {
    $stmt = $db->prepare("
        SELECT
            v.id,
            v.numero,
            v.total,
            v.client_nom,
            v.client_tel,
            v.created_at,
            COUNT(lv.id)     AS nb_articles,
            SUM(lv.quantite) AS nb_unites
        FROM ventes v
        LEFT JOIN lignes_vente lv ON lv.vente_id = v.id
        WHERE v.vendeur_id = :vid
          AND v.created_at >= :debut
          AND v.created_at < DATE_ADD(:fin, INTERVAL 1 DAY)
        GROUP BY v.id, v.numero, v.total, v.client_nom, v.client_tel, v.created_at
        ORDER BY v.created_at DESC
    ");
    $stmt->execute([':vid' => $vendeur_id, ':debut' => $debut, ':fin' => $fin]);
    $ventes = $stmt->fetchAll(PDO::FETCH_ASSOC);
    ob_end_clean();
    echo json_encode(['success' => true, 'ventes' => $ventes]);
} catch (Exception $e) {
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
