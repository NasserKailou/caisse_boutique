<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();
header('Content-Type: application/json');

$input = json_decode(file_get_contents('php://input'), true);
if (!$input || empty($input['panier'])) {
    echo json_encode(['success' => false, 'message' => 'Panier vide ou données invalides.']);
    exit;
}

$db = getDB();

try {
    $db->beginTransaction();
    $total  = 0;
    $lignes = [];

    foreach ($input['panier'] as $item) {
        $id   = (int)$item['id'];
        $qte  = (int)$item['qte'];
        $prix = (float)$item['prix'];

        $stmt = $db->prepare("SELECT stock_actuel, prix_vente, nom FROM produits WHERE id = :id AND actif = 1 FOR UPDATE");
        $stmt->execute([':id' => $id]);
        $prod = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$prod || $prod['stock_actuel'] < $qte) {
            $db->rollBack();
            echo json_encode(['success' => false, 'message' => "Stock insuffisant pour : " . ($prod['nom'] ?? "ID $id")]);
            exit;
        }

        $sous_total = $prix * $qte;
        $total     += $sous_total;
        $lignes[]   = ['id' => $id, 'qte' => $qte, 'prix' => $prix, 'sous_total' => $sous_total, 'nom' => $prod['nom']];
    }

    $numero         = 'VNT-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
    $client_nom     = trim($input['client_nom']     ?? '');
    $client_tel     = trim($input['client_tel']     ?? '');
    $client_adresse = trim($input['client_adresse'] ?? '');   // ← AJOUT

    $stmt = $db->prepare(
        "INSERT INTO ventes (numero, vendeur_id, total, client_nom, client_tel, client_adresse, created_at)
         VALUES (:numero, :vendeur_id, :total, :client_nom, :client_tel, :client_adresse, NOW())"
    );
    $stmt->execute([
        ':numero'         => $numero,
        ':vendeur_id'     => $_SESSION['user']['id'] ?? $_SESSION['utilisateur']['id'],
        ':total'          => $total,
        ':client_nom'     => $client_nom,
        ':client_tel'     => $client_tel,
        ':client_adresse' => $client_adresse,                 // ← AJOUT
    ]);
    $vente_id = $db->lastInsertId();

    $stmtL = $db->prepare(
        "INSERT INTO lignes_vente (vente_id, produit_id, quantite, prix_unitaire, sous_total)
         VALUES (:vente_id, :produit_id, :quantite, :prix_unitaire, :sous_total)"
    );
    $stmtS = $db->prepare("UPDATE produits SET stock_actuel = stock_actuel - :qte WHERE id = :id");

    foreach ($lignes as $l) {
        $stmtL->execute([
            ':vente_id'      => $vente_id,
            ':produit_id'    => $l['id'],
            ':quantite'      => $l['qte'],
            ':prix_unitaire' => $l['prix'],
            ':sous_total'    => $l['sous_total'],
        ]);
        $stmtS->execute([':qte' => $l['qte'], ':id' => $l['id']]);
    }

    $db->commit();

    echo json_encode([
        'success'  => true,
        'vente_id' => $vente_id,
        'vente'    => [
            'id'             => $vente_id,
            'numero'         => $numero,
            'total'          => $total,
            'client_nom'     => $client_nom,
            'client_tel'     => $client_tel,
            'client_adresse' => $client_adresse,              // ← AJOUT
            'created_at'     => date('Y-m-d H:i:s'),
        ]
    ]);

} catch (Exception $e) {
    $db->rollBack();
    echo json_encode(['success' => false, 'message' => 'Erreur serveur : ' . $e->getMessage()]);
}
