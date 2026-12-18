<?php
/**
 * Facture client A4 : affichage, impression, export Word (.docx), annulation par avoir
 * (motif obligatoire) et relance de la certification.
 *   facture.php?id=12          affichage
 *   facture.php?id=12&print=1  impression automatique
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/facturation.php';
$u = exiger_perm('facturation.factures');

$v = charger_vente((int) ($_GET['id'] ?? $_POST['id'] ?? 0));
if (!$v || $v['module'] !== 'facturation') {
    http_response_code(404);
    exit('Facture introuvable.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $retour = 'facturation/facture.php?id=' . (int) $v['id'];
    try {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'annuler') {
            $motif = motif_annulation((string) ($_POST['motif_type'] ?? ''), (string) ($_POST['motif'] ?? ''));
            $avoirId = creer_avoir((int) $v['id'], $motif, $u['id']);
            $a = charger_vente($avoirId);
            flash(libelle_type_facture($a['type']) . " {$a['numero']} émise" . ($a['statut_dgi'] === 'certifiee' ? ' et certifiée.' : ' — certification en attente.'));
            $retour = 'facturation/facture.php?id=' . $avoirId;
        } elseif ($action === 'certifier') {
            $r = certifier_vente((int) $v['id']);
            flash($r['statut_dgi'] === 'certifiee' ? 'Facture certifiée.' : 'Certification impossible : ' . $r['dgi_message'], $r['statut_dgi'] === 'certifiee' ? 'success' : 'danger');
        }
    } catch (VenteException $e) {
        flash($e->getMessage(), 'danger');
    }
    rediriger($retour);
}

$annulable = est_type_vente($v['type']) && !$v['avoir_id'] && $v['statut_dgi'] === 'certifiee' && peut('ventes.annuler');
$avoirs = [];
if (est_type_vente($v['type'])) {
    $st = getDB()->prepare('SELECT id, numero, type, total_ttc FROM ventes WHERE vente_origine_id = :id ORDER BY id');
    $st->execute([':id' => $v['id']]);
    $avoirs = $st->fetchAll();
}
$coul = (string) param('couleur_principale', '#1f4e79');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($v['numero']) ?> — <?= e(param('boutique_nom', APP_NOM)) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<style>
body{background:#e9edf2}
.barre{position:sticky;top:0;z-index:10;background:#fff;border-bottom:1px solid #dde3ea;padding:.6rem 1rem;display:flex;flex-wrap:wrap;gap:.5rem;align-items:center}
.feuille{padding:1.2rem 0 2rem}.facture-a4{box-shadow:0 4px 24px rgba(0,0,0,.12)}
:root{--fa4:<?= e($coul) ?>}
<?= css_facture_client() ?>
</style>
</head>
<body>
<div class="barre no-print">
    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('facturation/index.php')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Factures clients</a>
    <strong class="ms-1"><?= e(libelle_type_facture($v['type'])) ?> <?= e($v['numero']) ?></strong>
    <?php if ($v['statut_dgi'] === 'certifiee'): ?><span class="badge text-bg-success">Certifiée</span><?php else: ?><span class="badge text-bg-warning">Non certifiée</span><?php endif; ?>
    <?php if ($v['avoir_id']): ?><span class="badge text-bg-secondary">Annulée</span><?php elseif ($avoirs): ?><span class="badge text-bg-secondary">Avoir partiel</span><?php endif; ?>
    <div class="ms-auto d-flex flex-wrap gap-2">
        <?php foreach ($avoirs as $a): ?><a class="btn btn-sm btn-outline-danger" href="<?= e(url('facturation/facture.php?id=' . (int) $a['id'])) ?>"><?= e($a['type'] . ' ' . $a['numero']) ?></a><?php endforeach; ?>
        <?php if (est_avoir($v['type']) && $v['vente_origine_id']): ?><a class="btn btn-sm btn-outline-secondary" href="<?= e(url('facturation/facture.php?id=' . (int) $v['vente_origine_id'])) ?>">Facture d'origine</a><?php endif; ?>
        <?php if ($v['statut_dgi'] !== 'certifiee'): ?>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $v['id'] ?>"><input type="hidden" name="action" value="certifier">
                <button class="btn btn-sm btn-warning"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Certifier</button></form>
        <?php endif; ?>
        <button class="btn btn-sm btn-primary" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i> Imprimer</button>
        <form method="post" action="<?= e(url('facturation/word.php')) ?>" id="f-word" class="d-inline"><?= csrf_field() ?>
            <input type="hidden" name="id" value="<?= (int) $v['id'] ?>"><input type="hidden" name="qr" id="qr-matrice">
            <button class="btn btn-sm btn-outline-primary"><i class="bi bi-file-earmark-word" aria-hidden="true"></i> Word (.docx)</button></form>
        <?php if ($annulable): ?><button class="btn btn-sm btn-outline-danger" data-bs-toggle="modal" data-bs-target="#m-annul"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Annuler (avoir)</button><?php endif; ?>
        <a class="btn btn-sm btn-success" href="<?= e(url('facturation/nouvelle.php')) ?>"><i class="bi bi-plus-lg" aria-hidden="true"></i> Nouvelle facture</a>
    </div>
</div>
<div class="no-print px-3 pt-2"><?= afficher_flash() ?></div>
<main class="feuille"><?= html_facture_client($v) ?></main>

<?php if ($annulable): ?>
<div class="modal fade no-print" id="m-annul" tabindex="-1" aria-labelledby="t-annul" aria-hidden="true"><div class="modal-dialog"><form method="post" class="modal-content" id="f-annul">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $v['id'] ?>"><input type="hidden" name="action" value="annuler">
    <div class="modal-header"><h2 class="modal-title fs-5" id="t-annul">Annuler la facture <?= e($v['numero']) ?></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button></div>
    <div class="modal-body">
        <p>Une <strong><?= e(mb_strtolower(libelle_type_facture(type_avoir_pour($v['type'])))) ?></strong> de <?= money((float) $v['total_ttc'] + (float) $v['isb_montant']) ?> sera émise et certifiée. La facture d'origine reste au registre.</p>
        <label class="form-label" for="an-type">Motif *</label>
        <select class="form-select mb-2" id="an-type" name="motif_type" required>
            <option value="" selected disabled>— Choisir le motif —</option><option>Erreur de saisie</option><option>Erreur de prix ou de quantité</option>
            <option>Facture établie au mauvais client</option><option>Prestation annulée</option><option>Remise commerciale accordée</option><option value="autre">Autre (préciser)</option>
        </select>
        <label class="form-label" for="an-motif">Précision <span class="text-secondary fw-normal" id="an-aide">(facultatif)</span></label>
        <input class="form-control" id="an-motif" name="motif" maxlength="200">
        <div class="form-text">Le motif est imprimé sur l'avoir et enregistré au journal.</div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Fermer</button><button class="btn btn-danger">Émettre l'avoir</button></div>
</form></div></div>
<?php endif; ?>

<script src="<?= e(url('assets/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/vendor/qrcode.js')) ?>"></script>
<script>
<?= js_qr_facture() ?>
document.getElementById('f-word').addEventListener('submit', () => {
    const q = document.querySelector('.fa4-qr');
    document.getElementById('qr-matrice').value = q ? (q.dataset.matrice || '') : '';
});
const an = document.getElementById('an-type');
if (an) {
    const p = document.getElementById('an-motif');
    an.addEventListener('change', () => {
        const ob = an.value === 'autre';
        p.required = ob; p.minLength = ob ? 5 : 0;
        document.getElementById('an-aide').textContent = ob ? '(obligatoire)' : '(facultatif)';
    });
}
<?php if (isset($_GET['print'])): ?>window.addEventListener('load', () => setTimeout(() => window.print(), 300));<?php endif; ?>
</script>
</body>
</html>
