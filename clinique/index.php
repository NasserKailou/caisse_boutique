<?php
/**
 * Clinique — « Mes patients du jour » (médecin) : salle d'attente, consultations en cours,
 * résultats d'examens disponibles, rendez-vous du jour.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.medical');
$db = getDB();
$moi = personnel_connecte();
$medecinId = (int) ($_GET['medecin'] ?? ($moi && $moi['fonction'] === 'medecin' ? $moi['id'] : 0));

$filtre = $medecinId ? ' AND c.medecin_id = ' . $medecinId : '';
$liste = $db->query("SELECT c.id, c.numero, c.statut, c.created_at, c.motif, c.temperature, c.tension, a.libelle AS acte,
                            TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient, p.sexe, p.date_naissance, p.age_declare, p.annee_age,
                            p.allergies, pa.nom AS partenaire,
                            (SELECT COUNT(*) FROM prestations x WHERE x.consultation_id = c.id AND x.type = 'examen' AND x.statut = 'facturee') AS examens,
                            (SELECT COUNT(*) FROM prestations x WHERE x.consultation_id = c.id AND x.type = 'examen' AND x.statut = 'facturee' AND x.realise = 1) AS resultats
                     FROM consultations c JOIN patients p ON p.id = c.patient_id JOIN actes a ON a.id = c.acte_id
                     LEFT JOIN partenaires pa ON pa.id = c.partenaire_id
                     WHERE (DATE(c.created_at) = CURDATE() OR c.statut IN ('attente', 'en_cours')) AND c.statut <> 'annulee' $filtre
                     ORDER BY FIELD(c.statut, 'attente', 'en_cours', 'terminee'), c.id")->fetchAll();
$groupes = ['attente' => [], 'en_cours' => [], 'terminee' => []];
foreach ($liste as $c) $groupes[$c['statut']][] = $c;
$rdv = $db->query("SELECT r.*, TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', COALESCE(m.nom, ''))) AS medecin FROM rendez_vous r
                   LEFT JOIN personnel m ON m.id = r.medecin_id WHERE DATE(r.date_rdv) = CURDATE() AND r.statut = 'prevu'"
                  . ($medecinId ? ' AND r.medecin_id = ' . $medecinId : '') . ' ORDER BY r.date_rdv')->fetchAll();

layout_debut('Mes patients du jour', 'clinique/index.php');
?>
<form class="filtres mb-3" method="get">
    <div><label class="form-label" for="f-med">Médecin</label>
        <select class="form-select" id="f-med" name="medecin" onchange="this.form.submit()"><option value="0">Tous les médecins</option><?= options_medecins($medecinId ?: 0) ?></select></div>
</form>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label"><i class="bi bi-hourglass-split" aria-hidden="true"></i>En salle d'attente</div><div class="kpi-val"><?= count($groupes['attente']) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label"><i class="bi bi-activity" aria-hidden="true"></i>En cours</div><div class="kpi-val"><?= count($groupes['en_cours']) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label"><i class="bi bi-check2-circle" aria-hidden="true"></i>Terminées aujourd'hui</div><div class="kpi-val"><?= count($groupes['terminee']) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label"><i class="bi bi-calendar-check" aria-hidden="true"></i>Rendez-vous du jour</div><div class="kpi-val"><?= count($rdv) ?></div></div></div>
</div>

<div class="row g-4">
    <?php foreach (['attente' => 'Salle d\'attente', 'en_cours' => 'En cours', 'terminee' => 'Terminées'] as $s => $titre): ?>
    <div class="col-lg-4">
        <section class="carte h-100" aria-labelledby="t-<?= $s ?>">
            <div class="carte-tete"><h2 id="t-<?= $s ?>"><?= $titre ?></h2><span class="ms-auto badge text-bg-secondary"><?= count($groupes[$s]) ?></span></div>
            <?php if (!$groupes[$s]): ?><div class="vide py-4">Aucun patient.</div><?php endif; ?>
            <div class="list-group list-group-flush">
                <?php foreach ($groupes[$s] as $c): $age = age_patient($c); ?>
                    <a class="list-group-item list-group-item-action" href="<?= e(url('clinique/consultation.php?id=' . (int) $c['id'])) ?>">
                        <div class="d-flex align-items-center gap-2">
                            <strong><?= e($c['patient']) ?></strong>
                            <span class="small text-secondary"><?= $c['sexe'] ? e($c['sexe']) : '' ?><?= $age !== null ? ' · ' . $age . ' ans' : '' ?></span>
                            <span class="ms-auto small num"><?= e(substr($c['created_at'], 11, 5)) ?></span>
                        </div>
                        <div class="small text-secondary"><?= e($c['acte']) ?><?= $c['motif'] ? ' — ' . e($c['motif']) : '' ?></div>
                        <div class="d-flex flex-wrap gap-1 mt-1">
                            <?php if ($c['partenaire']): ?><span class="pastille pastille-info"><?= e($c['partenaire']) ?></span><?php endif; ?>
                            <?php if ($c['allergies']): ?><span class="pastille pastille-ko">Allergie</span><?php endif; ?>
                            <?php if ((float) $c['temperature'] >= 38.5): ?><span class="pastille pastille-attente"><?= e($c['temperature']) ?> °C</span><?php endif; ?>
                            <?php if ($c['examens'] > 0): ?><span class="pastille <?= $c['resultats'] == $c['examens'] ? 'pastille-ok' : 'pastille-neutre' ?>">Résultats <?= (int) $c['resultats'] ?>/<?= (int) $c['examens'] ?></span><?php endif; ?>
                        </div>
                    </a>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
    <?php endforeach; ?>
</div>

<?php if ($rdv): ?>
<section class="carte mt-4" aria-labelledby="t-rdv">
    <div class="carte-tete"><h2 id="t-rdv">Rendez-vous du jour</h2><a class="ms-auto btn btn-sm btn-outline-secondary" href="<?= e(url('clinique/rdv.php')) ?>">Tous les rendez-vous</a></div>
    <table class="table"><tbody>
        <?php foreach ($rdv as $r): ?>
            <tr><td class="num"><?= e(substr($r['date_rdv'], 11, 5)) ?></td><td><strong><?= e($r['nom']) ?></strong></td><td><?= e($r['motif']) ?></td><td><?= trim($r['medecin']) ? 'Dr ' . e($r['medecin']) : '' ?></td><td><?= e($r['telephone']) ?></td></tr>
        <?php endforeach; ?>
    </tbody></table>
</section>
<?php endif; ?>
<?php layout_fin('<script>setTimeout(() => location.reload(), 60000);</script>');
