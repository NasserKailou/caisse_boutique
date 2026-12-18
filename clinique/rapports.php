<?php
/**
 * Clinique — situation de la période : recettes par nature de prestation et par médecin,
 * relevé tiers payant par partenaire (montants à réclamer), export CSV du relevé.
 * Les avoirs (FA, montants positifs) sont déduits : net = FV − FA.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('admin');
$db = getDB();

$du = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['du'] ?? '') ? $_GET['du'] : date('Y-m-01');
$au = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['au'] ?? '') ? $_GET['au'] : date('Y-m-d');
if ($au < $du) [$du, $au] = [$au, $du];
$partId = (int) ($_GET['partenaire'] ?? 0);
$per = [':du' => $du, ':au' => $au];
$signe = "CASE WHEN v.type IN ('FA','EA') THEN -1 ELSE 1 END";
$periode = "v.module = 'clinique' AND DATE(v.created_at) BETWEEN :du AND :au";

function q(PDO $db, string $sql, array $p): array { $st = $db->prepare($sql); $st->execute($p); return $st->fetchAll(); }

// Relevé détaillé du tiers payant (factures et avoirs portant une part assureur)
$relevePar = $partId ? ' AND v.partenaire_id = :p' : '';
$pReleve = $per + ($partId ? [':p' => $partId] : []);
$releve = q($db, "SELECT v.numero, v.type, v.created_at, v.source, v.taux_couverture, v.total_ttc, v.part_assureur, v.part_patient, v.dgi_code,
                         pa.nom AS partenaire, TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient, p.numero AS dossier, c.numero_assure
                  FROM ventes v JOIN partenaires pa ON pa.id = v.partenaire_id LEFT JOIN patients p ON p.id = v.patient_id
                  LEFT JOIN consultations c ON c.id = v.source_id
                  WHERE $periode AND v.part_assureur > 0 $relevePar ORDER BY pa.nom, v.created_at", $pReleve);

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tiers_payant_' . $du . '_' . $au . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    csv_ligne($out, ['partenaire', 'facture', 'type', 'date', 'patient', 'dossier', 'n_assure', 'nature', 'taux', 'total_ttc', 'part_assureur', 'part_patient', 'code_dgi'], ';');
    foreach ($releve as $r) {
        $s = est_avoir($r['type']) ? -1 : 1;
        csv_ligne($out, [$r['partenaire'], $r['numero'], $r['type'], $r['created_at'], $r['patient'], $r['dossier'], $r['numero_assure'], $r['source'],
                       $r['taux_couverture'], $s * $r['total_ttc'], $s * $r['part_assureur'], $s * $r['part_patient'], $r['dgi_code']], ';');
    }
    exit;
}

$syn = q($db, "SELECT SUM(v.type IN ('FV','FT','EV','ET')) nb_fv, SUM(v.type IN ('FA','EA')) nb_fa, COALESCE(SUM($signe * v.total_ttc), 0) ttc,
                      COALESCE(SUM($signe * v.part_patient), 0) patient, COALESCE(SUM($signe * v.part_assureur), 0) assureur,
                      SUM(v.statut_dgi <> 'certifiee') non_certifiees
               FROM ventes v WHERE $periode", $per)[0];
$parNature = q($db, "SELECT v.source, SUM(v.type IN ('FV','FT','EV','ET')) nb, SUM($signe * v.total_ttc) ttc, SUM($signe * v.part_assureur) assureur
                     FROM ventes v WHERE $periode GROUP BY v.source ORDER BY ttc DESC", $per);
$parMedecin = q($db, "SELECT TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', m.nom)) medecin,
                             COUNT(DISTINCT c.id) consultations, SUM($signe * v.total_ttc) ttc
                      FROM ventes v JOIN consultations c ON c.id = v.source_id LEFT JOIN personnel m ON m.id = c.medecin_id
                      WHERE $periode GROUP BY m.id ORDER BY ttc DESC", $per);
$parActe = q($db, "SELECT pr.type, pr.libelle, SUM(pr.quantite) qte, SUM(pr.montant) montant FROM prestations pr
                   JOIN ventes v ON v.id = pr.vente_id
                   WHERE $periode AND pr.statut = 'facturee' GROUP BY pr.type, pr.libelle ORDER BY montant DESC LIMIT 15", $per);
$parPartenaire = [];
foreach ($releve as $r) {
    $s = est_avoir($r['type']) ? -1 : 1;
    $k = $r['partenaire'];
    $parPartenaire[$k] ??= ['nb' => 0, 'ttc' => 0, 'assureur' => 0];
    $parPartenaire[$k]['nb'] += est_type_vente($r['type']) ? 1 : 0;
    $parPartenaire[$k]['ttc'] += $s * $r['total_ttc'];
    $parPartenaire[$k]['assureur'] += $s * $r['part_assureur'];
}
$natures = ['consultation' => 'Consultations', 'examens' => 'Examens', 'soins' => 'Soins'];

layout_debut('Situation clinique & tiers payant', 'clinique/rapports.php');
?>
<form class="carte carte-corps row g-2 align-items-end mb-4" method="get">
    <div class="col-sm-3"><label class="form-label" for="du">Du</label><input class="form-control" type="date" id="du" name="du" value="<?= e($du) ?>"></div>
    <div class="col-sm-3"><label class="form-label" for="au">Au</label><input class="form-control" type="date" id="au" name="au" value="<?= e($au) ?>"></div>
    <div class="col-sm-4"><label class="form-label" for="pa">Partenaire (relevé)</label>
        <select class="form-select" id="pa" name="partenaire"><option value="0">Tous</option><?= options_partenaires($partId ?: null) ?></select></div>
    <div class="col-sm-2"><button class="btn btn-primary w-100">Afficher</button></div>
</form>

<div class="row g-3 mb-4">
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label">Recettes nettes TTC</div><div class="kpi-val"><?= money($syn['ttc']) ?></div><div class="kpi-sub"><?= (int) $syn['nb_fv'] ?> facture(s), <?= (int) $syn['nb_fa'] ?> avoir(s)</div></div></div>
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label">Encaissé (part patients)</div><div class="kpi-val"><?= money($syn['patient']) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label">À réclamer aux partenaires</div><div class="kpi-val text-primary"><?= money($syn['assureur']) ?></div></div></div>
    <div class="col-6 col-lg-3"><div class="kpi"><div class="kpi-label">Non certifiées</div><div class="kpi-val <?= $syn['non_certifiees'] ? 'text-danger' : '' ?>"><?= (int) $syn['non_certifiees'] ?></div></div></div>
</div>

<div class="row g-3 mb-4">
    <div class="col-lg-4"><section class="carte h-100"><div class="carte-tete"><h2>Par nature</h2></div>
        <table class="table mb-0"><thead><tr><th>Nature</th><th class="num">Fact.</th><th class="num">Net TTC</th></tr></thead><tbody>
        <?php foreach ($parNature as $r): ?><tr><td><?= e($natures[$r['source']] ?? $r['source']) ?></td><td class="num"><?= (int) $r['nb'] ?></td><td class="num"><?= money($r['ttc']) ?></td></tr><?php endforeach; ?>
        <?php if (!$parNature): ?><tr><td colspan="3" class="text-secondary">Aucune facture.</td></tr><?php endif; ?>
        </tbody></table></section></div>
    <div class="col-lg-4"><section class="carte h-100"><div class="carte-tete"><h2>Par médecin</h2></div>
        <table class="table mb-0"><thead><tr><th>Médecin</th><th class="num">Consult.</th><th class="num">Net TTC</th></tr></thead><tbody>
        <?php foreach ($parMedecin as $r): ?><tr><td><?= e($r['medecin'] ? 'Dr ' . $r['medecin'] : 'Non attribué') ?></td><td class="num"><?= (int) $r['consultations'] ?></td><td class="num"><?= money($r['ttc']) ?></td></tr><?php endforeach; ?>
        </tbody></table></section></div>
    <div class="col-lg-4"><section class="carte h-100"><div class="carte-tete"><h2>Par partenaire</h2></div>
        <table class="table mb-0"><thead><tr><th>Partenaire</th><th class="num">Fact.</th><th class="num">Part assureur</th></tr></thead><tbody>
        <?php foreach ($parPartenaire as $nom => $r): ?><tr><td><?= e($nom) ?></td><td class="num"><?= (int) $r['nb'] ?></td><td class="num fw-semibold"><?= money($r['assureur']) ?></td></tr><?php endforeach; ?>
        <?php if (!$parPartenaire): ?><tr><td colspan="3" class="text-secondary">Aucune prise en charge.</td></tr><?php endif; ?>
        </tbody></table></section></div>
</div>

<section class="carte mb-4"><div class="carte-tete"><h2>Actes les plus facturés</h2></div>
    <table class="table mb-0"><thead><tr><th>Type</th><th>Acte</th><th class="num">Qté</th><th class="num">Montant</th></tr></thead><tbody>
    <?php foreach ($parActe as $r): ?><tr><td><?= e(TYPES_PRESTATION[$r['type']] ?? $r['type']) ?></td><td><?= e($r['libelle']) ?></td><td class="num"><?= (int) $r['qte'] ?></td><td class="num"><?= money($r['montant']) ?></td></tr><?php endforeach; ?>
    </tbody></table></section>

<section class="carte">
    <div class="carte-tete"><h2>Relevé tiers payant</h2>
        <a class="btn btn-sm btn-outline-secondary ms-auto" href="?<?= e(http_build_query(['du' => $du, 'au' => $au, 'partenaire' => $partId, 'export' => 'csv'])) ?>"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>Exporter CSV</a>
        <button type="button" class="btn btn-sm btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer" aria-hidden="true"></i></button></div>
    <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Partenaire</th><th>Facture</th><th>Date</th><th>Patient</th><th>N° assuré</th><th class="num">Taux</th><th class="num">TTC</th><th class="num">Part assureur</th><th>Code DGI</th></tr></thead>
        <tbody><?php foreach ($releve as $r): $s = est_avoir($r['type']) ? -1 : 1; ?>
            <tr<?= $s < 0 ? ' class="table-warning"' : '' ?>><td><?= e($r['partenaire']) ?></td><td><?= e($r['numero']) ?></td><td><?= e(fmt_date($r['created_at'], false)) ?></td>
                <td><?= e($r['patient']) ?> <span class="text-secondary small"><?= e($r['dossier']) ?></span></td><td><?= e($r['numero_assure'] ?? '') ?></td>
                <td class="num"><?= e(fmt_taux($r['taux_couverture'])) ?></td><td class="num"><?= money($s * $r['total_ttc'], false) ?></td>
                <td class="num fw-semibold"><?= money($s * $r['part_assureur'], false) ?></td><td class="small font-monospace"><?= e($r['dgi_code'] ?? '') ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$releve): ?><tr><td colspan="9" class="text-secondary">Aucune facture avec prise en charge sur la période.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php layout_fin();
