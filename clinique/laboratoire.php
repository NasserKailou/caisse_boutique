<?php
/**
 * Clinique — laboratoire : examens PAYÉS à réaliser (le reçu certifié fait foi),
 * saisie des résultats, impression du compte rendu.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.examens');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($u, $db) {
        $pid = (int) ($_POST['prestation_id'] ?? 0);
        $res = trim((string) ($_POST['resultat'] ?? ''));
        if ($res === '') throw new VenteException('Saisissez le résultat.');
        $st = $db->prepare("UPDATE prestations SET resultat = :r, realise = 1, realise_par = :u, realise_at = NOW()
                            WHERE id = :id AND type = 'examen' AND statut = 'facturee'");
        $st->execute([':r' => mb_substr($res, 0, 20000), ':u' => $u['id'], ':id' => $pid]);
        if (!$st->rowCount()) throw new VenteException('Examen introuvable ou non encaissé.');
        audit('resultat_examen', "Prestation #$pid");
        return 'Résultat enregistré.';
    }, 'clinique/laboratoire.php' . (isset($_GET['vue']) ? '?vue=' . urlencode($_GET['vue']) : ''));
}

$vue = ($_GET['vue'] ?? '') === 'faits' ? 'faits' : 'a_faire';
$sql = "SELECT pr.*, c.numero AS consultation, c.id AS cid, v.numero AS facture, v.statut_dgi,
               TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient, p.sexe, p.date_naissance, p.age_declare, p.annee_age,
               TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', COALESCE(m.nom, ''))) AS medecin
        FROM prestations pr JOIN consultations c ON c.id = pr.consultation_id JOIN patients p ON p.id = c.patient_id
        LEFT JOIN ventes v ON v.id = pr.vente_id LEFT JOIN personnel m ON m.id = c.medecin_id
        WHERE pr.type = 'examen' AND pr.statut = 'facturee' AND pr.realise = " . ($vue === 'faits' ? '1 AND pr.realise_at >= CURDATE() - INTERVAL 7 DAY ORDER BY pr.realise_at DESC' : '0 ORDER BY pr.id');
$liste = $db->query($sql)->fetchAll();
$nonPayes = (int) $db->query("SELECT COUNT(*) FROM prestations WHERE type = 'examen' AND statut = 'a_facturer'")->fetchColumn();

layout_debut('Laboratoire', 'clinique/laboratoire.php');
?>
<ul class="nav nav-pills mb-3">
    <li class="nav-item"><a class="nav-link <?= $vue === 'a_faire' ? 'active' : '' ?>" href="?vue=a_faire">À réaliser</a></li>
    <li class="nav-item"><a class="nav-link <?= $vue === 'faits' ? 'active' : '' ?>" href="?vue=faits">Réalisés (7 jours)</a></li>
</ul>
<?php if ($nonPayes && $vue === 'a_faire'): ?>
    <div class="alert alert-warning py-2"><i class="bi bi-info-circle me-1" aria-hidden="true"></i><?= $nonPayes ?> examen(s) prescrit(s) ne sont pas encore encaissés : ils apparaîtront ici après paiement à l'accueil.</div>
<?php endif; ?>

<?php if (!$liste): ?>
    <div class="carte"><div class="vide"><i class="bi bi-eyedropper" aria-hidden="true"></i><?= $vue === 'a_faire' ? 'Aucun examen en attente.' : 'Aucun examen réalisé ces 7 derniers jours.' ?></div></div>
<?php endif; ?>
<div class="row g-3">
    <?php foreach ($liste as $x): $age = age_patient($x); ?>
    <div class="col-lg-6">
        <form method="post" class="carte h-100">
            <?= csrf_field() ?><input type="hidden" name="prestation_id" value="<?= (int) $x['id'] ?>">
            <div class="carte-tete">
                <h2><?= e($x['libelle']) ?></h2>
                <span class="ms-auto"><?= $x['statut_dgi'] === 'certifiee' ? '<span class="pastille pastille-ok">Payé</span>' : '<span class="pastille pastille-attente">Payé · certif. en attente</span>' ?></span>
            </div>
            <div class="carte-corps">
                <div class="mb-2"><strong><?= e($x['patient']) ?></strong> <span class="text-secondary small"><?= e($x['sexe'] ?? '') ?><?= $age !== null ? ' · ' . $age . ' ans' : '' ?></span>
                    <div class="small text-secondary"><a href="<?= e(url('clinique/consultation.php?id=' . (int) $x['cid'])) ?>"><?= e($x['consultation']) ?></a> · reçu <?= e($x['facture']) ?><?= trim($x['medecin']) ? ' · Dr ' . e($x['medecin']) : '' ?> · <?= e(fmt_date($x['created_at'])) ?></div></div>
                <label class="form-label" for="r<?= (int) $x['id'] ?>">Résultat</label>
                <textarea class="form-control" id="r<?= (int) $x['id'] ?>" name="resultat" rows="3" required><?= e($x['resultat']) ?></textarea>
                <div class="d-flex gap-2 mt-2">
                    <button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i><?= $vue === 'faits' ? 'Corriger' : 'Valider le résultat' ?></button>
                    <a class="btn btn-outline-secondary" target="_blank" href="<?= e(url('clinique/document.php?type=resultats&id=' . (int) $x['cid'])) ?>"><i class="bi bi-printer" aria-hidden="true"></i> Compte rendu</a>
                </div>
            </div>
        </form>
    </div>
    <?php endforeach; ?>
</div>
<?php layout_fin();
