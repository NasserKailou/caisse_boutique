<?php
/**
 * Rapports imprimables (A4) des factures, à tout moment, avec les filtres de la page Factures :
 *   type_rapport = situation | journal | avoirs | tva | nc
 * Chaque impression est inscrite au journal d'audit.
 */
require_once __DIR__ . '/_commun.php';
$u = exiger_perm('factures.situation');

['f' => $f, 'where' => $where, 'par' => $par] = filtres_factures();
$types = ['situation' => 'Situation de caisse', 'journal' => 'Journal des factures', 'avoirs' => 'Avoirs émis',
          'tva' => 'TVA collectée par groupe', 'nc' => 'Factures non certifiées'];
$type = array_key_exists($_GET['type_rapport'] ?? '', $types) ? $_GET['type_rapport'] : 'situation';
$s = SIGNE;
$syn = synthese_factures($where, $par);
audit('rapport_factures', "$type {$f['du']} → {$f['au']}" . ($f['module'] ? " ({$f['module']})" : ''));

$sql = "SELECT v.*, CONCAT(u.prenom, ' ', u.nom) caissier, o.numero origine FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id
        LEFT JOIN ventes o ON o.id = v.vente_origine_id WHERE $where";
$docs = match ($type) {
    'journal' => lignes_sql("$sql ORDER BY v.id", $par),
    'avoirs'  => lignes_sql("$sql AND v.type IN ('FA','EA') ORDER BY v.id", $par),
    'nc'      => lignes_sql("$sql AND v.statut_dgi <> 'certifiee' ORDER BY v.id", $par),
    default   => [],
};
$tva = lignes_sql("SELECT l.groupe_taxe, l.taux_tva, SUM($s * l.montant_ht) ht, SUM($s * l.montant_tva) tva, SUM($s * l.montant_ttc) ttc
                   FROM lignes_vente l JOIN ventes v ON v.id = l.vente_id WHERE $where GROUP BY l.groupe_taxe, l.taux_tva ORDER BY l.groupe_taxe", $par);
$parMode = lignes_sql("SELECT v.mode_paiement, SUM(v.type IN ('FV','FT','EV','ET')) nb, SUM($s * v.part_patient) total FROM ventes v WHERE $where GROUP BY v.mode_paiement ORDER BY total DESC", $par);
$parCaissier = lignes_sql("SELECT CONCAT(u.prenom, ' ', u.nom) nom, SUM(v.type IN ('FV','FT','EV','ET')) nb, SUM(v.type IN ('FA','EA')) nb_fa, SUM($s * v.total_ttc) net, SUM($s * v.part_patient) encaisse
                           FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id WHERE $where GROUP BY u.id ORDER BY nom", $par);
$parModule = lignes_sql("SELECT v.module, SUM(v.type IN ('FV','FT','EV','ET')) nb, SUM(v.type IN ('FA','EA')) nb_fa, SUM($s * v.total_ttc) net FROM ventes v WHERE $where GROUP BY v.module", $par);
$bornes = lignes_sql("SELECT MIN(v.numero) premier, MAX(v.numero) dernier, v.type FROM ventes v WHERE $where GROUP BY v.type", $par);
$caissier = $f['caissier'] ? (lignes_sql("SELECT CONCAT(prenom, ' ', nom) n FROM utilisateurs WHERE id = :i", [':i' => $f['caissier']])[0]['n'] ?? '') : '';
$logo = logo_url();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title><?= e($types[$type]) ?> — <?= e(param('boutique_nom')) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<style>
    @page { size: A4; margin: 12mm; }
    body { font-size: 12px; color: #000; background: #fff; }
    .feuille { max-width: 190mm; margin: 0 auto; padding: 8mm 0; }
    h1 { font-size: 18px; font-weight: 800; margin: 0; }
    table { font-size: 11.5px; } .table > :not(caption) > * > * { padding: 3px 6px; }
    .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
    .tot td { font-weight: 700; border-top: 2px solid #000; }
    .bloc { break-inside: avoid; margin-bottom: 6mm; }
    .signatures { display: grid; grid-template-columns: 1fr 1fr; gap: 20mm; margin-top: 12mm; }
    .signatures div { border-top: 1px solid #000; padding-top: 2mm; text-align: center; }
    .outils { position: sticky; top: 0; background: #f1f5f9; padding: 8px; text-align: center; border-bottom: 1px solid #cbd5e1; }
    @media print { .outils { display: none; } .feuille { padding: 0; } }
</style>
</head>
<body>
<div class="outils">
    <button class="btn btn-primary btn-sm" onclick="window.print()">Imprimer</button>
    <?php foreach ($types as $k => $lib): ?><a class="btn btn-sm <?= $k === $type ? 'btn-dark' : 'btn-outline-secondary' ?>" href="?<?= e(query_filtres($f, ['type_rapport' => $k])) ?>"><?= e($lib) ?></a> <?php endforeach; ?>
</div>
<div class="feuille">
    <div class="d-flex align-items-center gap-3 mb-3 pb-2 border-bottom border-dark">
        <?php if ($logo): ?><img src="<?= e($logo) ?>" alt="" style="max-height:50px"><?php endif; ?>
        <div class="flex-grow-1">
            <strong style="font-size:15px"><?= e(param('boutique_nom')) ?></strong><br>
            <?= e(param('boutique_adresse')) ?> · <?= e(param('boutique_tel')) ?> · NIF <?= e(param('nif')) ?>
        </div>
        <div class="text-end"><h1><?= e($types[$type]) ?></h1>
            Du <?= e(fmt_date($f['du'], false)) ?> au <?= e(fmt_date($f['au'], false)) ?><br>
            <?= e($f['module'] ? MODULES[$f['module']][0] : 'Toutes activités') ?><?= $caissier ? ' · ' . e($caissier) : '' ?>
        </div>
    </div>

    <table class="table table-bordered bloc">
        <tr><td>Factures de vente</td><td class="num"><?= (int) $syn['nb_fv'] ?></td><td class="num"><?= money($syn['brut']) ?></td>
            <td>Avoirs</td><td class="num"><?= (int) $syn['nb_fa'] ?></td><td class="num">− <?= money($syn['avoirs']) ?></td></tr>
        <tr class="fw-bold"><td>Chiffre d'affaires net TTC</td><td></td><td class="num"><?= money($syn['net']) ?></td>
            <td>dont TVA nette</td><td></td><td class="num"><?= money($syn['tva']) ?></td></tr>
        <tr><td>Encaissé auprès des clients</td><td></td><td class="num"><?= money($syn['encaisse']) ?></td>
            <td>Tiers payant à recouvrer</td><td></td><td class="num"><?= money($syn['tiers']) ?></td></tr>
        <?php if ((float) $syn['credit'] || (float) $syn['isb']): ?><tr><td>Factures clients à crédit (à encaisser)</td><td></td><td class="num"><?= money($syn['credit']) ?></td>
            <td>Précompte ISB facturé</td><td></td><td class="num"><?= money($syn['isb']) ?></td></tr><?php endif; ?>
        <?php if ($bornes): ?><tr><td colspan="6" class="small">Numéros : <?php foreach ($bornes as $b): ?><?= e($b['premier']) ?> → <?= e($b['dernier']) ?> &nbsp; <?php endforeach; ?>
            <?= $syn['nc'] ? ' · <strong>' . (int) $syn['nc'] . ' document(s) non certifié(s)</strong>' : ' · tous les documents sont certifiés' ?></td></tr><?php endif; ?>
    </table>

    <?php if ($type === 'situation'): ?>
        <div class="row g-3">
            <div class="col-6 bloc"><h2 class="h6 fw-bold">Encaissé par mode de paiement</h2>
                <table class="table table-sm table-bordered"><thead><tr><th>Mode</th><th class="num">Factures</th><th class="num">Montant net</th></tr></thead>
                <tbody><?php foreach ($parMode as $m): ?><tr><td><?= e(libelle_paiement((string) $m['mode_paiement'])) ?></td><td class="num"><?= (int) $m['nb'] ?></td><td class="num"><?= money($m['total'], false) ?></td></tr><?php endforeach; ?></tbody>
                <tfoot><tr class="tot"><td>Total</td><td class="num"><?= (int) array_sum(array_column($parMode, 'nb')) ?></td><td class="num"><?= money(array_sum(array_column($parMode, 'total')), false) ?></td></tr></tfoot></table></div>
            <div class="col-6 bloc"><h2 class="h6 fw-bold">Par activité</h2>
                <table class="table table-sm table-bordered"><thead><tr><th>Activité</th><th class="num">FV</th><th class="num">FA</th><th class="num">Net TTC</th></tr></thead>
                <tbody><?php foreach ($parModule as $m): ?><tr><td><?= e(MODULES[$m['module']][0] ?? $m['module']) ?></td><td class="num"><?= (int) $m['nb'] ?></td><td class="num"><?= (int) $m['nb_fa'] ?></td><td class="num"><?= money($m['net'], false) ?></td></tr><?php endforeach; ?></tbody></table></div>
        </div>
        <div class="bloc"><h2 class="h6 fw-bold">Par caissier</h2>
            <table class="table table-sm table-bordered"><thead><tr><th>Caissier</th><th class="num">Factures</th><th class="num">Avoirs</th><th class="num">Net TTC</th><th class="num">Encaissé</th></tr></thead>
            <tbody><?php foreach ($parCaissier as $c): ?><tr><td><?= e($c['nom']) ?></td><td class="num"><?= (int) $c['nb'] ?></td><td class="num"><?= (int) $c['nb_fa'] ?></td><td class="num"><?= money($c['net'], false) ?></td><td class="num"><?= money($c['encaisse'], false) ?></td></tr><?php endforeach; ?></tbody></table></div>
    <?php endif; ?>

    <?php if (in_array($type, ['situation', 'tva'], true)): ?>
        <div class="bloc"><h2 class="h6 fw-bold">TVA par groupe de taxe (nette des avoirs)</h2>
            <table class="table table-sm table-bordered"><thead><tr><th>Groupe</th><th class="num">Taux</th><th class="num">Base HT</th><th class="num">TVA</th><th class="num">TTC</th></tr></thead>
            <tbody><?php foreach ($tva as $t): ?><tr><td><?= e($t['groupe_taxe']) ?></td><td class="num"><?= (float) $t['taux_tva'] ?> %</td><td class="num"><?= money($t['ht'], false) ?></td><td class="num"><?= money($t['tva'], false) ?></td><td class="num"><?= money($t['ttc'], false) ?></td></tr><?php endforeach; ?></tbody>
            <tfoot><tr class="tot"><td colspan="2">Total</td><td class="num"><?= money(array_sum(array_column($tva, 'ht')), false) ?></td><td class="num"><?= money(array_sum(array_column($tva, 'tva')), false) ?></td><td class="num"><?= money(array_sum(array_column($tva, 'ttc')), false) ?></td></tr></tfoot></table>
            <p class="small text-secondary mb-0">Calcul ligne à ligne : un écart de quelques francs avec les totaux des factures peut provenir des arrondis.</p></div>
    <?php endif; ?>

    <?php if (in_array($type, ['journal', 'avoirs', 'nc'], true)): ?>
        <table class="table table-sm table-bordered">
            <thead><tr><th>N°</th><th>Date</th><th>Client</th><th>Caissier</th><th>Paiement</th><th class="num">HT</th><th class="num">TVA</th><th class="num">TTC</th>
                <th><?= $type === 'avoirs' ? 'Facture d\'origine / motif' : 'Certification' ?></th></tr></thead>
            <tbody>
            <?php foreach ($docs as $d): $sg = est_avoir($d['type']) ? '− ' : ''; ?>
                <tr><td class="text-nowrap"><?= e($d['numero']) ?></td><td class="text-nowrap"><?= e(fmt_date($d['created_at'])) ?></td><td><?= e((string) $d['client_nom']) ?></td>
                    <td><?= e($d['caissier']) ?></td><td><?= e(libelle_paiement((string) $d['mode_paiement'])) ?></td>
                    <td class="num"><?= $sg . money($d['total_ht'], false) ?></td><td class="num"><?= $sg . money($d['total_tva'], false) ?></td><td class="num"><?= $sg . money($d['total_ttc'], false) ?></td>
                    <td class="small"><?php if ($type === 'avoirs'): ?><?= e((string) $d['origine']) ?> — <?= e((string) $d['motif_avoir']) ?>
                        <?php else: ?><?= $d['statut_dgi'] === 'certifiee' ? e(code_dgi_affiche($d['dgi_code'])) : '<strong>' . e($d['statut_dgi'] === 'echec' ? 'Échec' : 'En attente') . '</strong> ' . e((string) $d['dgi_message']) ?><?php endif; ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$docs): ?><tr><td colspan="9" class="text-center text-secondary">Aucun document.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($docs): $sig = fn($d) => est_avoir($d['type']) ? -1 : 1; ?>
            <tfoot><tr class="tot"><td colspan="5"><?= count($docs) ?> document(s)</td>
                <td class="num"><?= money(array_sum(array_map(fn($d) => $sig($d) * $d['total_ht'], $docs)), false) ?></td>
                <td class="num"><?= money(array_sum(array_map(fn($d) => $sig($d) * $d['total_tva'], $docs)), false) ?></td>
                <td class="num"><?= money(array_sum(array_map(fn($d) => $sig($d) * $d['total_ttc'], $docs)), false) ?></td><td></td></tr></tfoot>
            <?php endif; ?>
        </table>
    <?php endif; ?>

    <?php if ($type === 'situation'): ?>
        <div class="signatures"><div>Le caissier</div><div>Le responsable</div></div>
    <?php endif; ?>
    <p class="small text-secondary mt-4 mb-0">Édité le <?= e(date('d/m/Y à H:i')) ?> par <?= e($u['prenom'] . ' ' . $u['nom']) ?> — <?= e(APP_NOM) ?> (<?= e(APP_EDITEUR) ?>)</p>
</div>
<?php if (!empty($_GET['print'])): ?><script>window.addEventListener('load', () => setTimeout(() => window.print(), 200));</script><?php endif; ?>
</body>
</html>
