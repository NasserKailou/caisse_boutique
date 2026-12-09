<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
exiger_role('admin');
$db = getDB();

// Chiffre d'affaires net = ventes non annulées par un avoir
$net = "type = 'FV' AND avoir_id IS NULL";
$jour = $db->query("SELECT COUNT(*) nb, COALESCE(SUM(total_ttc),0) ca, COALESCE(SUM(total_tva),0) tva FROM ventes WHERE $net AND DATE(created_at) = CURDATE()")->fetch();
$hier = (float) $db->query("SELECT COALESCE(SUM(total_ttc),0) FROM ventes WHERE $net AND DATE(created_at) = CURDATE() - INTERVAL 1 DAY")->fetchColumn();
$mois = $db->query("SELECT COUNT(*) nb, COALESCE(SUM(total_ttc),0) ca FROM ventes WHERE $net AND created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetch();
$nonCertif = (int) $db->query("SELECT COUNT(*) FROM ventes WHERE statut_dgi <> 'certifiee'")->fetchColumn();
$alertes = $db->query('SELECT id, nom, stock, stock_alerte, unite FROM produits WHERE actif = 1 AND stock <= stock_alerte ORDER BY stock / GREATEST(stock_alerte, 1) LIMIT 8')->fetchAll();

$jours = [];
for ($i = 13; $i >= 0; $i--) $jours[date('Y-m-d', strtotime("-$i days"))] = 0;
foreach ($db->query("SELECT DATE(created_at) d, SUM(total_ttc) ca FROM ventes WHERE $net AND created_at >= CURDATE() - INTERVAL 13 DAY GROUP BY d") as $r) {
    $jours[$r['d']] = (float) $r['ca'];
}
$maxJ = max($jours) ?: 1;

$top = $db->query("SELECT l.designation, SUM(l.quantite) q, SUM(l.montant_ttc) ca, MAX(l.unite) unite FROM lignes_vente l
                   JOIN ventes v ON v.id = l.vente_id WHERE v.$net AND v.created_at >= CURDATE() - INTERVAL 6 DAY
                   GROUP BY l.produit_id, l.designation ORDER BY ca DESC LIMIT 6")->fetchAll();
$maxTop = $top ? max(array_column($top, 'ca')) : 1;

$modes = $db->query("SELECT mode_paiement, COUNT(*) nb, SUM(total_ttc) ca FROM ventes WHERE $net AND DATE(created_at) = CURDATE() GROUP BY mode_paiement")->fetchAll();
$dernieres = $db->query("SELECT v.id, v.numero, v.type, v.total_ttc, v.statut_dgi, v.created_at, u.prenom FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id ORDER BY v.id DESC LIMIT 8")->fetchAll();
$dgi = DgiClient::depuisParametres()->statut();

$evol = $hier > 0 ? round(($jour['ca'] - $hier) / $hier * 100) : null;

layout_debut('Tableau de bord', 'index', '<a class="btn btn-primary" href="' . e(url('caisse/index.php')) . '"><i class="bi bi-display me-1" aria-hidden="true"></i>Ouvrir la caisse</a>');
?>
<div class="row g-3 mb-3">
    <div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-label"><i class="bi bi-cash-coin" aria-hidden="true"></i>CA du jour</div>
        <div class="kpi-val"><?= money($jour['ca']) ?></div>
        <div class="kpi-sub"><?php if ($evol !== null): ?><span class="<?= $evol >= 0 ? 'text-success' : 'text-danger' ?> fw-semibold"><?= $evol >= 0 ? '▲' : '▼' ?> <?= abs($evol) ?> %</span> vs hier<?php else: ?>Pas de vente hier<?php endif; ?></div>
    </div></div>
    <div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-label"><i class="bi bi-receipt" aria-hidden="true"></i>Ventes du jour</div>
        <div class="kpi-val"><?= (int) $jour['nb'] ?></div>
        <div class="kpi-sub">Panier moyen : <?= money($jour['nb'] ? $jour['ca'] / $jour['nb'] : 0) ?></div>
    </div></div>
    <div class="col-6 col-xl-3"><div class="kpi">
        <div class="kpi-label"><i class="bi bi-calendar3" aria-hidden="true"></i>CA du mois</div>
        <div class="kpi-val"><?= money($mois['ca']) ?></div>
        <div class="kpi-sub"><?= (int) $mois['nb'] ?> ventes · TVA du jour <?= money($jour['tva']) ?></div>
    </div></div>
    <div class="col-6 col-xl-3"><div class="kpi <?= $nonCertif ? 'kpi-alerte' : '' ?>">
        <div class="kpi-label"><i class="bi bi-patch-check" aria-hidden="true"></i>Certification DGI</div>
        <div class="kpi-val"><?= $nonCertif ?: '<i class="bi bi-check-circle-fill text-success" aria-hidden="true"></i>' ?></div>
        <div class="kpi-sub"><?= $nonCertif ? '<a href="' . e(url('admin/ventes.php?dgi=nc')) . '">facture(s) non certifiée(s) — traiter</a>' : 'Toutes les factures sont certifiées' ?></div>
    </div></div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-8">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Chiffre d'affaires — 14 derniers jours</h2></div>
            <div class="carte-corps">
                <div class="histo" role="img" aria-label="Histogramme du chiffre d'affaires quotidien">
                    <?php foreach ($jours as $d => $ca): ?>
                        <div class="col" title="<?= e(fmt_date($d, false) . ' : ' . money($ca)) ?>">
                            <div class="b" style="height:<?= max(1, round($ca / $maxJ * 100)) ?>%"></div>
                            <div class="lbl"><?= e(date('d/m', strtotime($d))) ?></div>
                        </div>
                    <?php endforeach; ?>
                </div>
                <table class="visually-hidden"><caption>CA quotidien</caption><?php foreach ($jours as $d => $ca): ?><tr><td><?= e($d) ?></td><td><?= e(money($ca)) ?></td></tr><?php endforeach; ?></table>
            </div>
        </section>
    </div>
    <div class="col-xl-4">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Encaissements du jour</h2></div>
            <div class="carte-corps">
                <?php if (!$modes): ?><div class="vide"><i class="bi bi-wallet2" aria-hidden="true"></i>Aucun encaissement aujourd'hui.</div><?php endif; ?>
                <?php foreach ($modes as $m): ?>
                    <div class="d-flex justify-content-between mb-1"><span class="fw-semibold"><?= e(libelle_paiement($m['mode_paiement'])) ?> <span class="text-secondary fw-normal">(<?= (int) $m['nb'] ?>)</span></span><span class="num fw-bold"><?= money($m['ca']) ?></span></div>
                    <div class="barre mb-3"><span style="width:<?= round($m['ca'] / max(1, $jour['ca']) * 100) ?>%"></span></div>
                <?php endforeach; ?>
                <hr>
                <div class="d-flex align-items-center gap-2">
                    <span class="pastille <?= $dgi['ok'] ? 'pastille-ok' : 'pastille-ko' ?>"><?= $dgi['ok'] ? 'Service DGI en ligne' : 'Service DGI injoignable' ?></span>
                    <?php if (!empty($dgi['data']['nim'])): ?><span class="text-secondary small">NIM <?= e($dgi['data']['nim']) ?></span><?php endif; ?>
                </div>
            </div>
        </section>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-4">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Meilleures ventes (7 j)</h2></div>
            <div class="carte-corps">
                <?php if (!$top): ?><div class="vide"><i class="bi bi-trophy" aria-hidden="true"></i>Pas encore de ventes.</div><?php endif; ?>
                <?php foreach ($top as $t): ?>
                    <div class="d-flex justify-content-between small mb-1"><span class="fw-semibold text-truncate me-2"><?= e($t['designation']) ?></span><span class="num"><?= money($t['ca']) ?></span></div>
                    <div class="barre mb-3"><span style="width:<?= round($t['ca'] / $maxTop * 100) ?>%"></span></div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
    <div class="col-xl-4">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Alertes de stock</h2><div class="ms-auto"><a class="btn btn-sm btn-outline-primary" href="<?= e(url('admin/stock.php')) ?>">Réapprovisionner</a></div></div>
            <?php if (!$alertes): ?><div class="vide"><i class="bi bi-check2-circle" aria-hidden="true"></i>Aucun produit sous le seuil.</div>
            <?php else: ?>
            <table class="table"><tbody>
                <?php foreach ($alertes as $a): ?>
                    <tr><td class="fw-semibold"><?= e($a['nom']) ?></td>
                        <td class="num"><span class="<?= $a['stock'] <= 0 ? 'text-danger' : 'text-warning' ?> fw-bold"><?= e(fmt_qte($a['stock'], $a['unite'])) ?></span> <span class="text-secondary">/ <?= e(fmt_qte($a['stock_alerte'], $a['unite'])) ?></span></td></tr>
                <?php endforeach; ?>
            </tbody></table>
            <?php endif; ?>
        </section>
    </div>
    <div class="col-xl-4">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Dernières factures</h2><div class="ms-auto"><a class="btn btn-sm btn-outline-primary" href="<?= e(url('admin/ventes.php')) ?>">Tout voir</a></div></div>
            <table class="table table-hover"><tbody>
                <?php foreach ($dernieres as $d): ?>
                    <tr>
                        <td><a class="mono small" href="<?= e(url('admin/ventes.php?id=' . $d['id'])) ?>"><?= e($d['numero']) ?></a><div class="text-secondary small"><?= e(date('d/m H:i', strtotime($d['created_at']))) ?> · <?= e($d['prenom']) ?></div></td>
                        <td class="num fw-bold"><?= $d['type'] === 'FA' ? '−' : '' ?><?= money($d['total_ttc'], false) ?></td>
                        <td class="text-end"><?= pastille_dgi($d['statut_dgi']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody></table>
        </section>
    </div>
</div>
<?php layout_fin();
