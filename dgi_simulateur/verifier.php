<?php
/**
 * Page publique de vérification d'une facture (cible du QR code imprimé sur le ticket).
 * Un client scanne le QR avec son téléphone et voit si la facture est authentique.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/Simulateur.php';

$code = strtoupper(trim((string) ($_GET['c'] ?? '')));
// QR du MCF : « F;NIM;SIGNATURE;NIF;AAAAMMJJHHMMSS » → la signature sert de code
if (str_contains($code, ';')) {
    $parts = explode(';', $code);
    $code = trim($parts[2] ?? '');
}
$res  = null;
if ($code !== '' && preg_match('/^[A-Z0-9-]{10,40}$/', $code)) {
    [, $res] = (new DgiSimulateur())->traiter('GET', 'verify/' . $code, null, '');
}
$valide = $res && !empty($res['valid']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Vérification de facture — Simulateur DGI</title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
<?= theme_css() ?>
</head>
<body class="page-centree">
<main class="carte-verif">
    <div class="bandeau-simulation" role="note"><i class="bi bi-cone-striped" aria-hidden="true"></i> Simulateur — aucune valeur fiscale</div>
    <h1 class="h4 mb-3">Vérification de facture</h1>

    <form method="get" class="d-flex gap-2 mb-4">
        <label for="c" class="visually-hidden">Code de certification</label>
        <input id="c" name="c" class="form-control" placeholder="Code e-MCF (SIM-XXXX-…) ou signature / QR du MCF" value="<?= e($code) ?>" autocomplete="off">
        <button class="btn btn-primary"><i class="bi bi-search" aria-hidden="true"></i><span class="visually-hidden">Vérifier</span></button>
    </form>

    <?php if ($code !== '' && !$res): ?>
        <div class="alert alert-warning">Format de code invalide.</div>
    <?php elseif ($res && !$valide && !isset($res['code'])): ?>
        <div class="verif-statut verif-ko"><i class="bi bi-x-octagon-fill" aria-hidden="true"></i>
            <div><strong>Facture inconnue</strong><br><?= e($res['errorDesc'] ?? '') ?></div></div>
    <?php elseif ($res): ?>
        <div class="verif-statut <?= $valide ? ($res['cancelledByCreditNote'] ? 'verif-alerte' : 'verif-ok') : 'verif-ko' ?>">
            <i class="bi <?= $valide ? 'bi-patch-check-fill' : 'bi-x-octagon-fill' ?>" aria-hidden="true"></i>
            <div>
                <strong><?= $valide ? 'Facture authentique' : 'Signature invalide : facture altérée' ?></strong>
                <?php if ($valide && $res['cancelledByCreditNote']): ?><br>Cette facture a été annulée par un avoir.<?php endif; ?>
            </div>
        </div>
        <dl class="verif-details">
            <dt>Émetteur</dt><dd><?= e($res['raisonSociale']) ?></dd>
            <dt>NIF</dt><dd><?= e($res['nif']) ?></dd>
            <dt>Type</dt><dd><?= e(libelle_type_facture((string) $res['type'])) ?></dd>
            <dt>N° facture</dt><dd><?= e($res['reference']) ?></dd>
            <dt>Date</dt><dd><?= e(fmt_date($res['dateTime'])) ?></dd>
            <dt>Total HT</dt><dd><?= e(money($res['totalHT'])) ?></dd>
            <dt>TVA</dt><dd><?= e(money($res['totalTVA'])) ?></dd>
            <?php if (!empty($res['specificTax'])): ?><dt>Taxe spécifique</dt><dd><?= e(money($res['specificTax'])) ?></dd><?php endif; ?>
            <dt>Total TTC</dt><dd class="fw-bold"><?= e(money($res['totalTTC'])) ?></dd>
            <?php if (!empty($res['isb'])): ?><dt>Précompte ISB</dt><dd><?= e(money($res['isb'])) ?></dd><?php endif; ?>
            <dt>NIM</dt><dd><?= e($res['nim']) ?></dd>
            <dt>Compteurs</dt><dd><?= e($res['counters']) ?></dd>
            <dt>Code</dt><dd class="font-monospace small"><?= e($res['code']) ?></dd>
        </dl>
    <?php endif; ?>
    <?= signature_editeur() ?>
</main>
</body>
</html>
