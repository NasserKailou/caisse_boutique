<?php
/**
 * Ticket de caisse / facture certifiée — format imprimante thermique 80 mm.
 *   ticket.php?id=12          affichage
 *   ticket.php?id=12&print=1  impression automatique (iframe de la caisse)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ventes.php';
$u = exiger_role('vendeur');

$v = charger_vente((int) ($_GET['id'] ?? 0));
if (!$v || ($u['role'] !== 'admin' && (int) $v['vendeur_id'] !== $u['id'])) {
    http_response_code(404);
    exit('Facture introuvable.');
}
$simulation = param('dgi_mode', 'local') === 'local' || str_contains((string) $v['dgi_code'], 'SIM-');
$logo = logo_url();
$estAvoir = $v['type'] === 'FA';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($v['numero']) ?></title>
<style>
    @page { size: 80mm auto; margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; background: #e2e8f0; font: 12px/1.35 "Consolas", "Courier New", monospace; color: #000; }
    .ticket { width: 80mm; margin: 12px auto; background: #fff; padding: 5mm 4mm 7mm; }
    .c { text-align: center; } .r { text-align: right; } .b { font-weight: 700; }
    .logo { max-width: 34mm; max-height: 20mm; display: block; margin: 0 auto 2mm; }
    h1 { font-size: 15px; margin: 0; text-transform: uppercase; }
    .sep { border-top: 1px dashed #000; margin: 2.5mm 0; }
    .titre { font-size: 13px; font-weight: 700; text-align: center; letter-spacing: .5px; }
    table { width: 100%; border-collapse: collapse; }
    td { padding: 0.4mm 0; vertical-align: top; }
    .art td { padding-top: 1mm; }
    .det td { color: #222; font-size: 11px; }
    .total td { font-size: 16px; font-weight: 700; padding-top: 1.5mm; }
    .taxes th, .taxes td { font-size: 10.5px; text-align: right; padding: 0.3mm 0; }
    .taxes th:first-child, .taxes td:first-child { text-align: left; }
    .dgi { border: 1px solid #000; padding: 2mm; margin-top: 2mm; }
    .dgi .code { font-size: 12.5px; font-weight: 700; word-break: break-all; text-align: center; margin: 1mm 0; }
    .qr { display: flex; justify-content: center; margin: 2mm 0 1mm; }
    .qr svg { width: 30mm; height: 30mm; }
    .sim { border: 1px dashed #000; text-align: center; font-weight: 700; font-size: 10.5px; padding: 1mm; margin-top: 2mm; }
    .non-certif { border: 2px solid #000; text-align: center; font-weight: 700; padding: 2mm; margin-top: 2mm; }
    .outils { width: 80mm; margin: 0 auto 16px; display: flex; gap: 8px; }
    .outils button { flex: 1; padding: 10px; font: 600 14px system-ui; border: 0; border-radius: 6px; background: #047857; color: #fff; cursor: pointer; }
    .outils button.sec { background: #334155; }
    @media print { body { background: #fff; } .ticket { margin: 0; width: 80mm; } .outils { display: none; } }
</style>
</head>
<body>
<div class="ticket">
    <?php if ($logo): ?><img class="logo" src="<?= e($logo) ?>" alt=""><?php endif; ?>
    <div class="c">
        <h1><?= e(param('boutique_nom')) ?></h1>
        <div><?= e(param('boutique_adresse')) ?></div>
        <div>Tél : <?= e(param('boutique_tel')) ?></div>
        <div>NIF : <?= e(param('nif')) ?><?= param('rccm') ? ' · RCCM : ' . e(param('rccm')) : '' ?></div>
        <?php if (param('ticket_entete')): ?><div class="b" style="margin-top:1.5mm"><?= e(param('ticket_entete')) ?></div><?php endif; ?>
    </div>

    <div class="sep"></div>
    <div class="titre"><?= $estAvoir ? 'FACTURE D\'AVOIR' : 'FACTURE DE VENTE' ?></div>
    <table>
        <tr><td>N°</td><td class="r b"><?= e($v['numero']) ?></td></tr>
        <tr><td>Date</td><td class="r"><?= e(date('d/m/Y H:i:s', strtotime($v['created_at']))) ?></td></tr>
        <tr><td>Caissier</td><td class="r"><?= e($v['vendeur']) ?></td></tr>
        <?php if ($estAvoir): ?>
            <tr><td>Annule</td><td class="r b"><?= e($v['numero_origine']) ?></td></tr>
            <tr><td colspan="2">Motif : <?= e($v['motif_avoir']) ?></td></tr>
        <?php endif; ?>
        <?php if ($v['client_nom']): ?><tr><td>Client</td><td class="r"><?= e($v['client_nom']) ?></td></tr><?php endif; ?>
        <?php if ($v['client_nif']): ?><tr><td>NIF client</td><td class="r"><?= e($v['client_nif']) ?></td></tr><?php endif; ?>
    </table>

    <div class="sep"></div>
    <table>
        <?php foreach ($v['lignes'] as $l): ?>
            <tr class="art"><td colspan="2" class="b"><?= e($l['designation']) ?></td></tr>
            <tr class="det">
                <td><?= e(fmt_qte($l['quantite'], $l['unite'])) ?> x <?= e(money($l['prix_unitaire'], false)) ?> [<?= e($l['groupe_taxe']) ?>]</td>
                <td class="r b"><?= $estAvoir ? '-' : '' ?><?= e(money($l['montant_ttc'], false)) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>

    <div class="sep"></div>
    <table class="taxes">
        <tr><th>Grp</th><th>Taux</th><th>HT</th><th>TVA</th><th>TTC</th></tr>
        <?php foreach ($v['taxes']['groupes'] as $g): ?>
            <tr><td><?= e($g['code']) ?></td><td><?= e(rtrim(rtrim(number_format($g['taux'], 2, ',', ''), '0'), ',')) ?>%</td>
                <td><?= e(money($g['ht'], false)) ?></td><td><?= e(money($g['tva'], false)) ?></td><td><?= e(money($g['ttc'], false)) ?></td></tr>
        <?php endforeach; ?>
    </table>
    <table>
        <tr><td>Total HT</td><td class="r"><?= e(money($v['total_ht'])) ?></td></tr>
        <tr><td>Total TVA</td><td class="r"><?= e(money($v['total_tva'])) ?></td></tr>
        <tr class="total"><td><?= $estAvoir ? 'À REMBOURSER' : 'TOTAL TTC' ?></td><td class="r"><?= e(money($v['total_ttc'])) ?></td></tr>
    </table>

    <div class="sep"></div>
    <table>
        <tr><td>Paiement</td><td class="r"><?= e(libelle_paiement($v['mode_paiement'])) ?><?= $v['operateur_paiement'] ? ' (' . e($v['operateur_paiement']) . ')' : '' ?></td></tr>
        <?php if ($v['reference_paiement']): ?><tr><td>Référence</td><td class="r"><?= e($v['reference_paiement']) ?></td></tr><?php endif; ?>
        <?php if ($v['mode_paiement'] === 'especes' && !$estAvoir): ?>
            <tr><td>Reçu</td><td class="r"><?= e(money($v['montant_recu'])) ?></td></tr>
            <tr><td class="b">Rendu</td><td class="r b"><?= e(money($v['monnaie_rendue'])) ?></td></tr>
        <?php endif; ?>
    </table>

    <?php if ($v['statut_dgi'] === 'certifiee'): ?>
        <div class="dgi">
            <div class="c b">FACTURE CERTIFIÉE</div>
            <div class="code"><?= e($v['dgi_code']) ?></div>
            <table>
                <tr><td>NIM</td><td class="r"><?= e($v['dgi_nim']) ?></td></tr>
                <tr><td>Compteurs</td><td class="r"><?= e($v['dgi_compteurs']) ?></td></tr>
                <tr><td>Certifiée le</td><td class="r"><?= e(date('d/m/Y H:i:s', strtotime($v['dgi_date']))) ?></td></tr>
            </table>
            <div class="qr" id="qr" data-qr="<?= e($v['dgi_qr']) ?>"></div>
            <div class="c" style="font-size:10px">Scannez pour vérifier l'authenticité</div>
        </div>
        <?php if ($simulation): ?>
            <div class="sim">SIMULATEUR DGI — DOCUMENT DE TEST<br>SANS VALEUR FISCALE</div>
        <?php endif; ?>
    <?php else: ?>
        <div class="non-certif">FACTURE EN ATTENTE DE CERTIFICATION<br><span style="font-weight:400;font-size:10.5px">Ce ticket n'est pas une facture certifiée.</span></div>
    <?php endif; ?>

    <?php if (param('ticket_pied')): ?><div class="sep"></div><div class="c"><?= e(param('ticket_pied')) ?></div><?php endif; ?>
</div>

<div class="outils">
    <button type="button" onclick="window.print()">Imprimer</button>
    <button type="button" class="sec" onclick="history.length > 1 ? history.back() : window.close()">Fermer</button>
</div>

<script src="<?= e(url('assets/vendor/qrcode.js')) ?>"></script>
<script>
    const el = document.getElementById('qr');
    if (el && window.qrcode) {
        const q = qrcode(0, 'M');
        q.addData(el.dataset.qr);
        q.make();
        el.innerHTML = q.createSvgTag({ cellSize: 3, margin: 0, scalable: true });
    }
    <?php if (!empty($_GET['print'])): ?>
    window.addEventListener('load', () => setTimeout(() => window.print(), 150));
    <?php endif; ?>
</script>
</body>
</html>
