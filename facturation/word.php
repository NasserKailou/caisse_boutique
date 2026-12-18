<?php
/**
 * Export Word (.docx) d'une facture client, modifiable pour une mise au propre.
 * POST id + qr (matrice du QR code dessiné par la page, convertie en image PNG).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/facturation.php';
require_once __DIR__ . '/../includes/docx.php';
exiger_perm('facturation.factures');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') rediriger('facturation/index.php');
csrf_verifier();

$v = charger_vente((int) ($_POST['id'] ?? 0));
if (!$v || $v['module'] !== 'facturation') {
    http_response_code(404);
    exit('Facture introuvable.');
}
$qr = $v['statut_dgi'] === 'certifiee' ? qr_png_depuis_matrice(substr((string) ($_POST['qr'] ?? ''), 0, 40000)) : null;
$octets = docx_facture_client($v, $qr)->contenu();
audit('facture_word', $v['numero']);
header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '_', $v['numero']) . '.docx"');
header('Content-Length: ' . strlen($octets));
header('Cache-Control: private, no-store');
echo $octets;
