<?php
/**
 * Rapports : synthèse, TVA collectée, ventilations, export CSV, clôture imprimable.
 * Chiffre d'affaires « net » = factures de vente non annulées par un avoir.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
exiger_role('admin');
$db = getDB();

$du = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['du'] ?? '') ? $_GET['du'] : date('Y-m-01');
$au = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['au'] ?? '') ? $_GET['au'] : date('Y-m-d');
if ($au < $du) [$du, $au] = [$au, $du];
$per = [$du, $au];
$net = "v.type = 'FV' AND v.avoir_id IS NULL AND DATE(v.created_at) BETWEEN ? AND ?";

function lignes(PDO $db, string $sql, array $args): array
{
    $st = $db->prepare($sql);
    $st->execute($args);
    return $st->fetchAll();
}

// Export CSV du journal des ventes
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header("Content-Disposition: attachment; filename=\"journal_ventes_{$du}_{$au}.csv\"");
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['numero', 'type', 'date', 'caissier', 'mode_paiement', 'total_ht', 'total_tva', 'total_ttc', 'statut_dgi', 'code_dgi', 'compteurs', 'annulee_par'], ';');
    foreach (lignes($db, "SELECT v.*, CONCAT(u.prenom,' ',u.nom) caissier, a.numero avoir FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id
                          LEFT JOIN ventes a ON a.id = v.avoir_id WHERE DATE(v.created_at) BETWEEN ? AND ? ORDER BY v.id", $per) as $v) {
        fputcsv($out, [$v['numero'], $v['type'], $v['created_at'], $v['caissier'], $v['mode_paiement'], $v['total_ht'], $v['total_tva'], $v['total_ttc'],
                       $v['statut_dgi'], $v['dgi_code'], $v['dgi_compteurs'], $v['avoir']], ';');
    }
    exit;
}

$syn = lignes($db, "SELECT COUNT(*) nb, COALESCE(SUM(total_ht),0) ht, COALESCE(SUM(total_tva),0) tva, COALESCE(SUM(total_ttc),0) ttc FROM ventes v WHERE $net", $per)[0];
$avoirs = lignes($db, "SELECT COUNT(*) nb, COALESCE(SUM(total_ttc),0) ttc FROM ventes v WHERE v.type = 'FA' AND DATE(v.created_at) BETWEEN ? AND ?", $per)[0];
$marge = (float) lignes($db, "SELECT COALESCE(SUM(l.montant_ht - l.quantite * p.prix_achat),0) m FROM lignes_vente l JOIN ventes v ON v.id = l.vente_id
                              JOIN produits p ON p.id = l.produit_id WHERE $net", $per)[0]['m'];
$tva = lignes($db, "SELECT l.groupe_taxe, l.taux_tva, SUM(l.montant_ht) ht, SUM(l.montant_tva) tva, SUM(l.montant_ttc) ttc FROM lignes_vente l
                    JOIN ventes v ON v.id = l.vente_id WHERE $net GROUP BY l.groupe_taxe, l.taux_tva ORDER BY l.groupe_taxe", $per);
$parJour = lignes($db, "SELECT DATE(v.created_at) d, COUNT(*) nb, SUM(v.total_ttc) ttc, SUM(v.total_tva) tva FROM ventes v WHERE $net GROUP BY d ORDER BY d", $per);
$parCaissier = lignes($db, "SELECT CONCAT(u.prenom,' ',u.nom) nom, COUNT(*) nb, SUM(v.total_ttc) ttc FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id WHERE $net GROUP BY u.id ORDER BY ttc DESC", $per);
$parMode = lignes($db, "SELECT v.mode_paiement, COUNT(*) nb, SUM(v.total_ttc) ttc FROM ventes v WHERE $net GROUP BY v.mode_paiement ORDER BY ttc DESC", $per);
$parCat = lignes($db, "SELECT COALESCE(c.nom, 'Sans catégorie') nom, SUM(l.montant_ttc) ttc FROM lignes_vente l JOIN ventes v ON v.id = l.vente_id
                       JOIN produits p ON p.id = l.produit_id LEFT JOIN categories c ON c.id = p.categorie_id WHERE $net GROUP BY c.id ORDER BY ttc DESC", $per);
$top = lignes($db, "SELECT l.designation, MAX(l.unite) unite, SUM(l.quantite) q, SUM(l.montant_ttc) ttc FROM lignes_vente l JOIN ventes v ON v.id = l.vente_id
                    WHERE $net GROUP BY l.produit_id, l.designation ORDER BY ttc DESC LIMIT 15", $per);
$nonCertif = (int) lignes($db, "SELECT COUNT(*) n FROM ventes v WHERE v.statut_dgi <> 'certifiee' AND DATE(v.created_at) BETWEEN ? AND ?", $per)[0]['n'];
$compteurs = lignes($db, "SELECT MIN(dgi_compteurs) premier, MAX(dgi_compteurs) dernier FROM ventes v WHERE v.statut_dgi = 'certifiee' AND DATE(v.created_at) BETWEEN ? AND ?", $per)[0];
$caTotal = max(1, (float) $syn['ttc']);

$q = '?du=' . urlencode($du) . '&au=' . urlencode($au);
layout_debut('Rapports', 'rapports',
    '<a class="btn btn-outline-secondary" href="' . e($q . '&export=csv') . '"><i class="bi bi-download me-1" aria-hidden="true"></i>Journal CSV</a>'
  . '<button class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Imprimer</button>');
?>
<style>@media print { .admin-nav, .admin-top, .no-print { display:none !important } .admin-shell { display:block } .admin-content { padding:0 } .carte { break-inside: avoid; } }</style>

<form class="carte carte-corps filtres mb-3 no-print" method="get">
    <div><label class="form-label" for="du">Du</label><input type="date" class="form-control" id="du" name="du" value="<?= e($du) ?>"></div>
    <div><label class="form-label" for="au">Au</label><input type="date" class="form-control" id="au" name="au" value="<?= e($au) ?>"></div>
    <div><button class="btn btn-outline-primary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Actualiser</button></div>
    <div class="d-flex gap-1 flex-wrap">
        <?php foreach (["Aujourd'hui" => [date('Y-m-d'), date('Y-m-d')], 'Hier' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
                        '7 jours' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')], 'Ce mois' => [date('Y-m-01'), date('Y-m-d')],
                        'Mois dernier' => [date('Y-m-01', strtotime('first day of last month')), date('Y-m-t', strtotime('last day of last month'))]] as $l => [$a, $b]): ?>
            <a class="btn btn-sm <?= $du === $a && $au === $b ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?du=<?= $a ?>&au=<?= $b ?>"><?= $l ?></a>
        <?php endforeach; ?>
    </div>
</form>

<h2 class="h5 mb-3">Période du <?= e(fmt_date($du, false)) ?> au <?= e(fmt_date($au, false)) ?> — <?= e(param('boutique_nom')) ?></h2>
<?php if ($nonCertif): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i><?= $nonCertif ?> document(s) non certifié(s) sur la période. <a href="<?= e(url('admin/ventes.php?dgi=nc')) ?>">Les traiter</a></div><?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-6 col-xl"><div class="kpi"><div class="kpi-label">CA net TTC</div><div class="kpi-val"><?= money($syn['ttc']) ?></div><div class="kpi-sub"><?= (int) $syn['nb'] ?> ventes</div></div></div>
    <div class="col-6 col-xl"><div class="kpi"><div class="kpi-label">CA HT</div><div class="kpi-val"><?= money($syn['ht']) ?></div></div></div>
    <div class="col-6 col-xl"><div class="kpi"><div class="kpi-label">TVA collectée</div><div class="kpi-val"><?= money($syn['tva']) ?></div></div></div>
    <div class="col-6 col-xl"><div class="kpi"><div class="kpi-label">Panier moyen</div><div class="kpi-val"><?= money($syn['nb'] ? $syn['ttc'] / $syn['nb'] : 0) ?></div></div></div>
    <div class="col-6 col-xl"><div class="kpi"><div class="kpi-label">Marge brute estimée</div><div class="kpi-val"><?= money($marge) ?></div><div class="kpi-sub">sur prix d'achat actuels</div></div></div>
    <div class="col-6 col-xl"><div class="kpi"><div class="kpi-label">Avoirs émis</div><div class="kpi-val"><?= (int) $avoirs['nb'] ?></div><div class="kpi-sub"><?= money($avoirs['ttc']) ?></div></div></div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <section class="carte h-100">
            <div class="carte-tete"><i class="bi bi-percent" aria-hidden="true"></i><h2>TVA par groupe (déclaration)</h2></div>
            <table class="table">
                <thead><tr><th>Groupe</th><th class="num">Taux</th><th class="num">Base HT</th><th class="num">TVA</th><th class="num">TTC</th></tr></thead>
                <tbody><?php foreach ($tva as $t): ?><tr><td><span class="tag-taxe"><?= e($t['groupe_taxe']) ?></span></td><td class="num"><?= (float) $t['taux_tva'] ?> %</td>
                    <td class="num"><?= money($t['ht'], false) ?></td><td class="num fw-bold"><?= money($t['tva'], false) ?></td><td class="num"><?= money($t['ttc'], false) ?></td></tr><?php endforeach; ?></tbody>
                <tfoot><tr class="fw-bold"><td colspan="2">Total</td><td class="num"><?= money(array_sum(array_column($tva, 'ht')), false) ?></td><td class="num"><?= money(array_sum(array_column($tva, 'tva')), false) ?></td><td class="num"><?= money(array_sum(array_column($tva, 'ttc')), false) ?></td></tr></tfoot>
            </table>
            <div class="carte-corps pt-0 small text-secondary">Totaux calculés ligne à ligne ; un écart de quelques francs avec les totaux de factures est dû aux arrondis.
                <?php if ($compteurs['premier']): ?><br>Compteurs DGI de la période : <?= e($compteurs['premier']) ?> → <?= e($compteurs['dernier']) ?><?php endif; ?></div>
        </section>
    </div>
    <div class="col-xl-3 col-md-6">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Par mode de paiement</h2></div>
            <div class="carte-corps">
                <?php foreach ($parMode as $m): ?>
                    <div class="d-flex justify-content-between small"><span class="fw-semibold"><?= e(libelle_paiement($m['mode_paiement'])) ?> (<?= (int) $m['nb'] ?>)</span><span class="num"><?= money($m['ttc'], false) ?></span></div>
                    <div class="barre mb-3"><span style="width:<?= round($m['ttc'] / $caTotal * 100) ?>%"></span></div>
                <?php endforeach; ?>
                <?php if (!$parMode): ?><div class="vide">—</div><?php endif; ?>
            </div>
        </section>
    </div>
    <div class="col-xl-3 col-md-6">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Par caissier</h2></div>
            <div class="carte-corps">
                <?php foreach ($parCaissier as $c): ?>
                    <div class="d-flex justify-content-between small"><span class="fw-semibold"><?= e($c['nom']) ?> (<?= (int) $c['nb'] ?>)</span><span class="num"><?= money($c['ttc'], false) ?></span></div>
                    <div class="barre mb-3"><span style="width:<?= round($c['ttc'] / $caTotal * 100) ?>%"></span></div>
                <?php endforeach; ?>
                <?php if (!$parCaissier): ?><div class="vide">—</div><?php endif; ?>
            </div>
        </section>
    </div>
</div>

<div class="row g-3">
    <div class="col-xl-4">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Par jour</h2></div>
            <div class="table-responsive" style="max-height:420px"><table class="table table-hover">
                <thead><tr><th>Jour</th><th class="num">Ventes</th><th class="num">TVA</th><th class="num">CA TTC</th></tr></thead>
                <tbody><?php foreach ($parJour as $j): ?><tr><td><?= e(fmt_date($j['d'], false)) ?></td><td class="num"><?= (int) $j['nb'] ?></td><td class="num"><?= money($j['tva'], false) ?></td><td class="num fw-bold"><?= money($j['ttc'], false) ?></td></tr><?php endforeach; ?></tbody>
            </table></div>
        </section>
    </div>
    <div class="col-xl-3">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Par catégorie</h2></div>
            <div class="carte-corps">
                <?php foreach ($parCat as $c): ?>
                    <div class="d-flex justify-content-between small"><span class="fw-semibold text-truncate me-2"><?= e($c['nom']) ?></span><span class="num"><?= money($c['ttc'], false) ?></span></div>
                    <div class="barre mb-3"><span style="width:<?= round($c['ttc'] / $caTotal * 100) ?>%"></span></div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>
    <div class="col-xl-5">
        <section class="carte h-100">
            <div class="carte-tete"><h2>Meilleurs produits</h2></div>
            <div class="table-responsive"><table class="table table-hover">
                <thead><tr><th>Produit</th><th class="num">Quantité</th><th class="num">CA TTC</th></tr></thead>
                <tbody><?php foreach ($top as $t): ?><tr><td><?= e($t['designation']) ?></td><td class="num"><?= e(fmt_qte($t['q'], $t['unite'])) ?></td><td class="num fw-bold"><?= money($t['ttc'], false) ?></td></tr><?php endforeach; ?></tbody>
            </table></div>
        </section>
    </div>
</div>
<?php layout_fin();
