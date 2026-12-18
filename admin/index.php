<?php
/**
 * Tableau de bord de l'administrateur — les trois modules (alimentation, pharmacie, clinique).
 * Chiffre d'affaires NET = factures (FV) − avoirs (FA, montants positifs), y compris les avoirs partiels.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
exiger_perm('admin');
$db = getDB();
$modules = modules_actifs();

$signe = "CASE WHEN v.type IN ('FA','EA') THEN -1 ELSE 1 END";
$net = fn(string $periode) => $db->query("SELECT v.module, SUM(v.type IN ('FV','FT','EV','ET')) nb, COALESCE(SUM($signe * v.total_ttc), 0) ca,
                                                 COALESCE(SUM($signe * v.part_assureur), 0) assureur
                                          FROM ventes v WHERE $periode GROUP BY v.module")->fetchAll(PDO::FETCH_UNIQUE);
$jour = $net('DATE(v.created_at) = CURDATE()');
$hier = $net('DATE(v.created_at) = CURDATE() - INTERVAL 1 DAY');
$mois = $net("v.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')");
$somme = fn(array $t, string $k) => array_sum(array_map(fn($r) => (float) $r[$k], $t));
$caJour = $somme($jour, 'ca');
$caHier = $somme($hier, 'ca');
$evol = $caHier > 0 ? round(($caJour - $caHier) / $caHier * 100) : null;

$nonCertif = (int) $db->query("SELECT COUNT(*) FROM ventes WHERE statut_dgi <> 'certifiee'")->fetchColumn();
$certif = certif_statut();

$jours = [];
for ($i = 13; $i >= 0; $i--) $jours[date('Y-m-d', strtotime("-$i days"))] = array_fill_keys($modules, 0.0);
foreach ($db->query("SELECT DATE(v.created_at) d, v.module, SUM($signe * v.total_ttc) ca FROM ventes v
                     WHERE v.created_at >= CURDATE() - INTERVAL 13 DAY GROUP BY d, v.module") as $r) {
    if (isset($jours[$r['d']][$r['module']])) $jours[$r['d']][$r['module']] = (float) $r['ca'];
}
$maxJ = max(array_map('array_sum', $jours)) ?: 1;

// Alertes de tous les modules
$alertes = [];
if (in_array('alimentation', $modules, true)) {
    $n = (int) $db->query("SELECT COUNT(*) FROM produits WHERE module = 'alimentation' AND actif = 1 AND stock <= stock_alerte")->fetchColumn();
    if ($n) $alertes[] = ['basket2', "$n article(s) d'alimentation sous le seuil de stock", 'admin/stock.php'];
}
if (in_array('pharmacie', $modules, true)) {
    $n = (int) $db->query("SELECT COUNT(*) FROM produits WHERE module = 'pharmacie' AND actif = 1 AND stock <= stock_alerte")->fetchColumn();
    if ($n) $alertes[] = ['capsule', "$n médicament(s) sous le seuil de stock", 'pharmacie/produits.php?filtre=alerte'];
    $per = (int) $db->query('SELECT COUNT(*) FROM lots WHERE quantite > 0 AND date_peremption < CURDATE()')->fetchColumn();
    if ($per) $alertes[] = ['calendar-x', "$per lot(s) périmé(s) encore en stock — à retirer", 'pharmacie/peremptions.php'];
    $bientot = (int) $db->query('SELECT COUNT(*) FROM lots WHERE quantite > 0 AND date_peremption BETWEEN CURDATE() AND CURDATE() + INTERVAL '
                                . (int) param('pharma_alerte_jours', '90') . ' DAY')->fetchColumn();
    if ($bientot) $alertes[] = ['hourglass-split', "$bientot lot(s) périment sous " . (int) param('pharma_alerte_jours', '90') . ' jours', 'pharmacie/peremptions.php'];
}
if (in_array('clinique', $modules, true)) {
    $ex = (int) $db->query("SELECT COUNT(*) FROM prestations WHERE type = 'examen' AND statut = 'facturee' AND realise = 0")->fetchColumn();
    if ($ex) $alertes[] = ['eyedropper', "$ex examen(s) payé(s) en attente de résultat", 'clinique/laboratoire.php'];
    $so = (int) $db->query("SELECT COUNT(*) FROM prestations WHERE type = 'soin' AND statut = 'facturee' AND realise = 0")->fetchColumn();
    if ($so) $alertes[] = ['bandaid', "$so soin(s) payé(s) à réaliser", 'clinique/soins.php'];
}
$file = (int) $db->query("SELECT COUNT(*) FROM files_tickets WHERE jour = CURDATE() AND statut = 'attente'")->fetchColumn();
if ($file) $alertes[] = ['people', "$file personne(s) en file d'attente", 'file/guichet.php'];
if ($nonCertif) $alertes[] = ['patch-exclamation', "$nonCertif facture(s) non certifiée(s)", 'admin/dgi.php'];

$dernieres = $db->query("SELECT v.id, v.numero, v.type, v.module, v.total_ttc, v.statut_dgi, v.created_at, u.prenom FROM ventes v
                         JOIN utilisateurs u ON u.id = v.vendeur_id ORDER BY v.id DESC LIMIT 8")->fetchAll();
$couleurs = ['alimentation' => 'var(--c-brand)', 'pharmacie' => '#0f766e', 'clinique' => '#1d4ed8', 'facturation' => '#6d28d9'];
$liens = ['alimentation' => ['caisse/index.php', 'Caisse alimentation'], 'pharmacie' => ['caisse/index.php?module=pharmacie', 'Caisse pharmacie'],
          'clinique' => ['clinique/consultations.php', 'Accueil clinique'], 'facturation' => ['facturation/nouvelle.php', 'Nouvelle facture']];

layout_debut('Tableau de bord', 'index');
?>
<div class="row g-3 mb-3">
    <div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-label"><i class="bi bi-cash-coin" aria-hidden="true"></i>CA net du jour</div>
        <div class="kpi-val"><?= money($caJour) ?></div>
        <div class="kpi-sub"><?php if ($evol !== null): ?><span class="<?= $evol >= 0 ? 'text-success' : 'text-danger' ?> fw-semibold"><?= $evol >= 0 ? '▲' : '▼' ?> <?= abs($evol) ?> %</span> vs hier<?php else: ?>Pas de vente hier<?php endif; ?></div>
    </div></div>
    <div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-label"><i class="bi bi-calendar3" aria-hidden="true"></i>CA net du mois</div>
        <div class="kpi-val"><?= money($somme($mois, 'ca')) ?></div>
        <div class="kpi-sub"><?= (int) $somme($mois, 'nb') ?> facture(s) émise(s)</div>
    </div></div>
    <div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-label"><i class="bi bi-building-check" aria-hidden="true"></i>Tiers payant du mois</div>
        <div class="kpi-val"><?= money($somme($mois, 'assureur')) ?></div>
        <div class="kpi-sub"><a href="<?= e(url('clinique/rapports.php')) ?>">à réclamer aux partenaires</a></div>
    </div></div>
    <div class="col-6 col-xl-3"><div class="kpi <?= $nonCertif || !$certif['ok'] ? 'kpi-alerte' : '' ?>">
        <div class="kpi-label"><i class="bi bi-patch-check" aria-hidden="true"></i>Certification</div>
        <div class="kpi-val fs-6 mt-2"><span class="tag-canal"><?= e(strtoupper(str_replace('_sim', ' sim.', $certif['canal']))) ?></span>
            <span class="pastille <?= $certif['ok'] ? 'pastille-ok' : 'pastille-ko' ?>"><?= $certif['ok'] ? 'Prêt' : 'Indisponible' ?></span>
            <?= certif_production() ? '' : '<span class="pastille pastille-attente">TEST</span>' ?></div>
        <div class="kpi-sub"><?= $nonCertif ? '<a href="' . e(url('admin/dgi.php')) . '">' . $nonCertif . ' facture(s) non certifiée(s) — traiter</a>' : 'Toutes les factures sont certifiées' ?></div>
    </div></div>
</div>

<div class="row g-3 mb-3">
    <?php foreach ($modules as $m): $j = $jour[$m] ?? ['nb' => 0, 'ca' => 0]; $mo = $mois[$m] ?? ['nb' => 0, 'ca' => 0]; ?>
    <div class="col-md-4"><section class="carte h-100">
        <div class="carte-tete"><?= pastille_module($m) ?><a class="btn btn-sm btn-outline-primary ms-auto" href="<?= e(url($liens[$m][0])) ?>"><?= e($liens[$m][1]) ?></a></div>
        <div class="carte-corps d-flex justify-content-between">
            <div><div class="small text-secondary">Aujourd'hui</div><div class="fs-4 fw-bold num"><?= money($j['ca']) ?></div><div class="small"><?= (int) $j['nb'] ?> facture(s)</div></div>
            <div class="text-end"><div class="small text-secondary">Ce mois</div><div class="fs-5 fw-semibold num"><?= money($mo['ca']) ?></div><div class="small"><?= (int) $mo['nb'] ?> facture(s)</div></div>
        </div>
    </section></div>
    <?php endforeach; ?>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-8">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Chiffre d'affaires net — 14 derniers jours</h2>
                <div class="ms-auto d-flex gap-3 small"><?php foreach ($modules as $m): ?><span><span style="display:inline-block;width:10px;height:10px;border-radius:2px;background:<?= $couleurs[$m] ?>"></span> <?= e(libelle_module($m)) ?></span><?php endforeach; ?></div></div>
            <div class="carte-corps">
                <div class="histo" role="img" aria-label="Histogramme du chiffre d'affaires quotidien par module">
                    <?php foreach ($jours as $d => $parMod): $tot = array_sum($parMod); ?>
                        <div class="col" title="<?= e(fmt_date($d, false) . ' : ' . money($tot)) ?>">
                            <div class="d-flex flex-column-reverse" style="height:100%;width:100%">
                                <?php foreach ($parMod as $m => $ca): if ($ca <= 0) continue; ?>
                                    <div class="b" style="height:<?= round($ca / $maxJ * 100, 1) ?>%;background:<?= $couleurs[$m] ?>;border-radius:0"></div>
                                <?php endforeach; ?>
                            </div>
                            <div class="lbl"><?= e(date('d/m', strtotime($d))) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <table class="visually-hidden"><caption>CA net quotidien</caption><?php foreach ($jours as $d => $parMod): ?><tr><td><?= e($d) ?></td><td><?= e(money(array_sum($parMod))) ?></td></tr><?php endforeach; ?></table>
            </div>
        </section>
    </div>
    <div class="col-xl-4">
        <section class="carte h-100">
            <div class="carte-tete"><h2>À traiter</h2></div>
            <?php if (!$alertes): ?><div class="vide"><i class="bi bi-check2-circle" aria-hidden="true"></i>Rien à signaler.</div><?php endif; ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($alertes as [$ic, $txt, $lien]): ?>
                <li class="list-group-item d-flex align-items-center gap-2"><i class="bi bi-<?= $ic ?> text-warning" aria-hidden="true"></i>
                    <a class="link-dark" href="<?= e(url($lien)) ?>"><?= e($txt) ?></a></li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>
</div>

<section class="carte">
    <div class="carte-tete"><h2>Dernières factures</h2><div class="ms-auto"><a class="btn btn-sm btn-outline-primary" href="<?= e(url('admin/ventes.php')) ?>">Tout voir</a></div></div>
    <table class="table table-hover mb-0"><tbody>
        <?php foreach ($dernieres as $d): ?>
            <tr>
                <td><a class="mono small" href="<?= e(url('admin/ventes.php?id=' . $d['id'])) ?>"><?= e($d['numero']) ?></a></td>
                <td><?= pastille_module($d['module']) ?></td>
                <td class="small text-secondary"><?= e(date('d/m H:i', strtotime($d['created_at']))) ?> · <?= e($d['prenom']) ?></td>
                <td class="num fw-bold"><?= est_avoir($d['type']) ? '−' : '' ?><?= money($d['total_ttc'], false) ?></td>
                <td class="text-end"><?= pastille_dgi($d['statut_dgi']) ?></td>
            </tr>
        <?php endforeach; ?>
    </tbody></table>
</section>
<?php layout_fin();
