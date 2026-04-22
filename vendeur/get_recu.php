<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();

ob_start();
header('Content-Type: application/json; charset=utf-8');

$vente_id   = (int)($_GET['id'] ?? 0);
$vendeur_id = (int)(
    $_SESSION['user']['id']
    ?? $_SESSION['utilisateur']['id']
    ?? 0
);

if (!$vente_id) {
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'ID invalide.']);
    exit;
}

$db = getDB();

$configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config    = $configRaw ?: [];

// URL absolue du logo
$logoUrl = '';
if (!empty($config['logo_path'])) {
    $proto  = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'];
    $base   = dirname(dirname($_SERVER['SCRIPT_NAME'])); // remonte à caisse_boutique/
    $logoUrl = $proto . '://' . $host . rtrim($base, '/') . '/' . ltrim($config['logo_path'], '/');
}

$stmt = $db->prepare(
    "SELECT v.*, u.prenom AS vendeur_prenom, u.nom AS vendeur_nom
     FROM ventes v
     JOIN utilisateurs u ON v.vendeur_id = u.id
     WHERE v.id = :id AND v.vendeur_id = :vid"
);
$stmt->execute([':id' => $vente_id, ':vid' => $vendeur_id]);
$vente = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$vente) {
    ob_end_clean();
    echo json_encode(['success' => false, 'message' => 'Vente introuvable.']);
    exit;
}

$stmtL = $db->prepare(
    "SELECT lv.*, p.nom AS produit_nom
     FROM lignes_vente lv
     JOIN produits p ON lv.produit_id = p.id
     WHERE lv.vente_id = :id"
);
$stmtL->execute([':id' => $vente_id]);
$lignes = $stmtL->fetchAll(PDO::FETCH_ASSOC);

ob_end_clean();
echo json_encode([
    'success' => true,
    'vente'   => $vente,
    'lignes'  => $lignes,
    'logo'    => $logoUrl,
]);
