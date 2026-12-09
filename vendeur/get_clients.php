<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();

header('Content-Type: application/json; charset=utf-8');

try {
    $db = getDB();

    // Récupère les clients distincts depuis l'historique des ventes
    // En gardant le nom/adresse les plus récents pour chaque téléphone
    $sql = "
        SELECT client_tel, client_nom, client_adresse
        FROM ventes v1
        WHERE client_tel IS NOT NULL
          AND client_tel <> ''
          AND created_at = (
              SELECT MAX(created_at)
              FROM ventes v2
              WHERE v2.client_tel = v1.client_tel
          )
        GROUP BY client_tel
        ORDER BY client_tel ASC
    ";
    $clients = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'clients' => $clients]);
} catch (Exception $e) {
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
