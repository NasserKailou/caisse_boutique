<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();
$db = getDB();

$vente_id = (int)($_GET['id'] ?? 0);
if (!$vente_id) { echo "Vente introuvable."; exit; }

$vente = $db->prepare(
    "SELECT v.*, u.nom AS vendeur_nom, u.prenom AS vendeur_prenom
     FROM ventes v
     JOIN utilisateurs u ON v.vendeur_id = u.id
     WHERE v.id = :id"
);
$vente->execute([':id' => $vente_id]);
$vente = $vente->fetch();
if (!$vente) { echo "Vente introuvable."; exit; }

$lignes = $db->prepare(
    "SELECT lv.*, p.nom AS produit_nom
     FROM lignes_vente lv
     JOIN produits p ON lv.produit_id = p.id
     WHERE lv.vente_id = :id"
);
$lignes->execute([':id' => $vente_id]);
$lignes = $lignes->fetchAll();

$config = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Reçu <?= htmlspecialchars($vente['numero']) ?></title>
    <style>
    * { margin: 0; padding: 0; box-sizing: border-box; }

    body {
        font-family: 'Courier New', monospace;
        font-size: 12px;
        width: 80mm;
        margin: 0 auto;
        padding: 5px;
        background: #fff;
    }

    .center { text-align: center; }
    .bold { font-weight: bold; }
    .hr { border-top: 1px dashed #000; margin: 4px 0; }
    .hr2 { border-top: 2px solid #000; margin: 4px 0; }

    table { width: 100%; border-collapse: collapse; }
    td { padding: 2px 0; vertical-align: top; }
    .td-right { text-align: right; }

    .total-ligne td {
        font-weight: bold;
        font-size: 13px;
        border-top: 1px solid #000;
        padding-top: 4px;
    }

    .logo-zone { text-align: center; margin-bottom: 4px; }
    .logo-zone img { max-width: 60mm; max-height: 20mm; }

    .client-block {
        background: #f5f5f5;
        padding: 3px 5px;
        border: 1px solid #ccc;
        margin: 4px 0;
        border-radius: 3px;
    }

    /* ======================================================
       RÈGLES D'IMPRESSION — C'est ici que tout se règle
       ====================================================== */
    @media print {
        @page {
            size: 80mm auto;
            margin: 0;
        }

        html, body {
            width: 80mm;
            margin: 0 !important;
            padding: 2mm !important;
            background: #fff;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }

        /* Force la fin du document juste après le contenu */
        body > *:last-child {
            margin-bottom: 0 !important;
            padding-bottom: 0 !important;
        }

        .no-print { display: none !important; }

        table, tr, td { page-break-inside: avoid; }
    }

</style>

</head>
<body>

<!-- EN-TÊTE -->
<div class="logo-zone">
    <?php if (!empty($config['logo_path']) && file_exists('../' . $config['logo_path'])): ?>
        <img src="../<?= htmlspecialchars($config['logo_path']) ?>" alt="Logo">
    <?php endif; ?>
</div>

<div class="center bold" style="font-size:14px;"><?= htmlspecialchars($config['nom_boutique'] ?? 'MA BOUTIQUE') ?></div>
<?php if (!empty($config['adresse'])): ?>
    <div class="center"><?= htmlspecialchars($config['adresse']) ?></div>
<?php endif; ?>
<?php if (!empty($config['telephone'])): ?>
    <div class="center">Tél : <?= htmlspecialchars($config['telephone']) ?></div>
<?php endif; ?>
<?php if (!empty($config['email'])): ?>
    <div class="center"><?= htmlspecialchars($config['email']) ?></div>
<?php endif; ?>
<?php if (!empty($config['message_entete'])): ?>
    <div class="center" style="font-style:italic;margin-top:4px;"><?= htmlspecialchars($config['message_entete']) ?></div>
<?php endif; ?>

<div class="hr2"></div>

<!-- INFO VENTE -->
<div class="center bold" style="font-size:13px;">REÇU DE VENTE</div>
<div class="hr"></div>

<table>
    <tr><td>N° :</td><td class="td-right bold"><?= htmlspecialchars($vente['numero']) ?></td></tr>
    <tr><td>Date :</td><td class="td-right"><?= date('d/m/Y H:i', strtotime($vente['created_at'])) ?></td></tr>
    <tr><td>Vendeur :</td><td class="td-right"><?= htmlspecialchars($vente['vendeur_prenom'] . ' ' . $vente['vendeur_nom']) ?></td></tr>
</table>

<!-- INFOS CLIENT -->
<?php if (!empty($vente['client_nom']) || !empty($vente['client_tel'])): ?>
<div class="hr"></div>
<div class="client-block">
    <div class="bold" style="margin-bottom:2px;">👤 Informations client :</div>
    <?php if (!empty($vente['client_nom'])): ?>
        <div>Nom : <?= htmlspecialchars($vente['client_nom']) ?></div>
    <?php endif; ?>
    <?php if (!empty($vente['client_tel'])): ?>
        <div>Tél : <?= htmlspecialchars($vente['client_tel']) ?></div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="hr"></div>

<!-- ARTICLES -->
<table>
    <thead>
        <tr>
            <td class="bold" style="width:45%">Article</td>
            <td class="bold td-right" style="width:15%">Qté</td>
            <td class="bold td-right" style="width:20%">P.U</td>
            <td class="bold td-right" style="width:20%">S/T</td>
        </tr>
    </thead>
    <tbody>
        <tr><td colspan="4"><div class="hr"></div></td></tr>
        <?php foreach ($lignes as $l): ?>
        <tr>
            <td><?= htmlspecialchars($l['produit_nom']) ?></td>
            <td class="td-right"><?= $l['quantite'] ?></td>
            <td class="td-right"><?= number_format($l['prix_unitaire'], 0, ',', ' ') ?></td>
            <td class="td-right"><?= number_format($l['sous_total'], 0, ',', ' ') ?></td>
        </tr>
        <?php endforeach; ?>
    </tbody>
    <tfoot>
        <tr class="total-ligne">
            <td colspan="3">TOTAL</td>
            <td class="td-right"><?= number_format($vente['total'], 0, ',', ' ') ?> FCFA</td>
        </tr>
    </tfoot>
</table>

<div class="hr2"></div>

<!-- PIED DE PAGE -->
<?php if (!empty($config['message_pied'])): ?>
    <div class="center" style="font-style:italic; margin-top:6px;">
        <?= htmlspecialchars($config['message_pied']) ?>
    </div>
<?php endif; ?>
<div class="center" style="margin-top:8px; font-size:10px;">
    Merci de votre confiance !<br>
    Conservez ce reçu comme preuve d'achat.
</div>

<br>

<!-- BOUTON IMPRESSION -->
<div class="no-print center" style="margin-top:10px;">
    <button onclick="window.print()" style="padding:8px 20px; font-size:13px; cursor:pointer;
            background:#28a745; color:#fff; border:none; border-radius:6px;">
        🖨️ Imprimer
    </button>
    <button onclick="window.close()" style="padding:8px 16px; font-size:13px; cursor:pointer;
            background:#6c757d; color:#fff; border:none; border-radius:6px; margin-left:8px;">
        ✖ Fermer
    </button>
</div>

<script>
    window.addEventListener('load', () => {
        setTimeout(() => {
            window.print();
            // Ferme la fenêtre automatiquement après impression (optionnel)
            window.addEventListener('afterprint', () => window.close());
        }, 700);
    });
</script>

</body>
</html>
