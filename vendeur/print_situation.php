<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();

$vendeur_id = (int)($_SESSION['user']['id'] ?? $_SESSION['utilisateur']['id'] ?? 0);
$debut = $_GET['debut'] ?? date('Y-m-01');
$fin   = $_GET['fin']   ?? date('Y-m-d');

$db = getDB();
$configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config    = $configRaw ?: ['nom_boutique' => 'Ma Boutique', 'devise' => 'FCFA'];
$devise    = $config['devise'] ?? 'FCFA';

$vendeur = $_SESSION['user'] ?? $_SESSION['utilisateur'] ?? ['prenom'=>'','nom'=>''];
$vendeurNom = trim(($vendeur['prenom']??'') . ' ' . ($vendeur['nom']??''));

$stmt = $db->prepare("
    SELECT v.id, v.numero, v.total, v.client_nom, v.created_at,
           COUNT(lv.id) AS nb_articles
    FROM ventes v
    LEFT JOIN lignes_vente lv ON lv.vente_id = v.id
    WHERE v.vendeur_id = :vid
      AND v.created_at >= :debut
      AND v.created_at < DATE_ADD(:fin, INTERVAL 1 DAY)
    GROUP BY v.id, v.numero, v.total, v.client_nom, v.created_at
    ORDER BY v.created_at DESC
");
$stmt->execute([':vid' => $vendeur_id, ':debut' => $debut, ':fin' => $fin]);
$ventes = $stmt->fetchAll(PDO::FETCH_ASSOC);

$ca      = array_sum(array_column($ventes, 'total'));
$nbVentes= count($ventes);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Situation des ventes — <?= htmlspecialchars($vendeurNom) ?></title>
    <style>
        * { box-sizing:border-box; margin:0; padding:0; }
        body { font-family:'Segoe UI',sans-serif; font-size:12px; color:#000; padding:15px; }
        h2 { font-size:16px; text-align:center; margin-bottom:4px; }
        .sub { text-align:center; font-size:11px; color:#555; margin-bottom:10px; }
        .stats { display:flex; gap:10px; margin-bottom:12px; }
        .stat-box { flex:1; border:1px solid #ccc; border-radius:6px; padding:8px; text-align:center; }
        .stat-box .val { font-size:16px; font-weight:700; }
        table { width:100%; border-collapse:collapse; margin-top:6px; }
        th { background:#1e3a5f; color:#fff; padding:5px 6px; font-size:11px; text-align:left; }
        td { padding:4px 6px; border-bottom:1px solid #eee; font-size:11px; }
        tr:nth-child(even) { background:#f9f9f9; }
        .total-row td { font-weight:700; border-top:2px solid #333; background:#f0f2f5; }
        .footer { text-align:center; margin-top:14px; font-size:10px; color:#888; }
        @media print { button { display:none; } }
    </style>
</head>
<body>

<h2><?= htmlspecialchars($config['nom_boutique']) ?> — Situation des ventes</h2>
<div class="sub">
    Vendeur : <strong><?= htmlspecialchars($vendeurNom) ?></strong> |
    Période : <strong><?= date('d/m/Y', strtotime($debut)) ?></strong>
    au <strong><?= date('d/m/Y', strtotime($fin)) ?></strong> |
    Édité le <?= date('d/m/Y à H:i') ?>
</div>

<div class="stats">
    <div class="stat-box">
        <div class="val"><?= $nbVentes ?></div>
        <div>Ventes</div>
    </div>
    <div class="stat-box">
        <div class="val"><?= number_format($ca, 0, ',', ' ') ?> <?= $devise ?></div>
        <div>CA Total</div>
    </div>
    <div class="stat-box">
        <div class="val"><?= $nbVentes ? number_format($ca/$nbVentes, 0, ',', ' ') : 0 ?> <?= $devise ?></div>
        <div>Panier moyen</div>
    </div>
</div>

<table>
    <thead>
        <tr>
            <th>#</th>
            <th>N° Vente</th>
            <th>Date & Heure</th>
            <th>Client</th>
            <th>Articles</th>
            <th style="text-align:right">Total</th>
        </tr>
    </thead>
    <tbody>
        <?php foreach ($ventes as $i => $v): ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><?= htmlspecialchars($v['numero']) ?></td>
            <td><?= date('d/m/Y H:i', strtotime($v['created_at'])) ?></td>
            <td><?= $v['client_nom'] ? htmlspecialchars($v['client_nom']) : '—' ?></td>
            <td><?= (int)$v['nb_articles'] ?> art.</td>
            <td style="text-align:right"><?= number_format($v['total'], 0, ',', ' ') ?> <?= $devise ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="total-row">
            <td colspan="5">TOTAL GÉNÉRAL</td>
            <td style="text-align:right"><?= number_format($ca, 0, ',', ' ') ?> <?= $devise ?></td>
        </tr>
    </tbody>
</table>

<div class="footer">Document généré automatiquement — <?= htmlspecialchars($config['nom_boutique']) ?></div>

<div style="text-align:center;margin-top:12px;">
    <button onclick="window.print()" style="padding:6px 18px;background:#1e3a5f;color:#fff;border:none;border-radius:6px;cursor:pointer;font-size:12px;">
        🖨️ Imprimer
    </button>
</div>
<script>window.onload = function(){ window.print(); }</script>
</body>
</html>
