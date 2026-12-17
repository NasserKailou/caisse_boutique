<?php
/**
 * Pharmacie — suivi des lots : périmés et à péremption proche (seuil paramétrable),
 * retrait du stock (mouvement « perime » tracé), valeur du stock immobilisé.
 * Les lots périmés ne sont jamais vendus : la caisse prélève en FEFO parmi les lots valides.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('pharmacie.stock');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($u) {
        $q = retirer_lot((int) ($_POST['lot_id'] ?? 0), (string) ($_POST['motif'] ?? ''), $u['id']);
        return 'Lot retiré du stock (' . fmt_qte($q) . ' unité(s)).';
    }, 'pharmacie/peremptions.php' . (isset($_GET['jours']) ? '?jours=' . (int) $_GET['jours'] : ''));
}

$defaut = (int) param('pharma_alerte_jours', '90');
$jours = isset($_GET['jours']) ? max(0, min(730, (int) $_GET['jours'])) : $defaut;
$lots = lots_a_surveiller($jours);
$perimes = array_filter($lots, fn($l) => (int) $l['jours_restants'] < 0);
$valeur = fn(array $ls) => array_sum(array_map(fn($l) => (float) $l['quantite'] * (float) $l['prix_achat'], $ls));

layout_debut('Lots & péremptions', 'pharmacie/peremptions.php');
?>
<div class="row g-3 mb-4">
    <div class="col-sm-4"><div class="kpi kpi-alerte"><div class="kpi-label">Lots périmés en stock</div><div class="kpi-val"><?= count($perimes) ?></div><div class="kpi-sub">Valeur d'achat : <?= money($valeur($perimes)) ?></div></div></div>
    <div class="col-sm-4"><div class="kpi"><div class="kpi-label">Périment sous <?= $jours ?> jours</div><div class="kpi-val"><?= count($lots) - count($perimes) ?></div><div class="kpi-sub">Valeur d'achat : <?= money($valeur($lots) - $valeur($perimes)) ?></div></div></div>
    <div class="col-sm-4"><form class="kpi" method="get"><label class="kpi-label" for="j">Horizon de surveillance (jours)</label>
        <div class="d-flex gap-2 mt-1"><input class="form-control" type="number" id="j" name="jours" min="0" max="730" value="<?= $jours ?>"><button class="btn btn-outline-primary">OK</button></div></form></div>
</div>

<section class="carte">
    <div class="carte-tete"><h2>Lots à traiter</h2></div>
    <?php if (!$lots): ?><div class="vide"><i class="bi bi-calendar-check" aria-hidden="true"></i>Aucun lot ne périme dans les <?= $jours ?> prochains jours.</div><?php else: ?>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Produit</th><th>Lot</th><th>Péremption</th><th class="num">Quantité</th><th class="num">Valeur achat</th><th>Retrait</th></tr></thead>
        <tbody><?php foreach ($lots as $l): $perime = (int) $l['jours_restants'] < 0; ?>
            <tr class="<?= $perime ? 'table-danger' : '' ?>">
                <td><a class="fw-semibold" href="<?= e(url('pharmacie/produits.php?voir=' . (int) $l['produit_id'])) ?>"><?= e(designation_medicament($l)) ?></a></td>
                <td class="font-monospace"><?= e($l['numero_lot']) ?></td>
                <td><?= e(fmt_date($l['date_peremption'], false)) ?> <?= pastille_peremption((int) $l['jours_restants']) ?></td>
                <td class="num fw-semibold"><?= e(fmt_qte($l['quantite'])) ?></td>
                <td class="num"><?= money((float) $l['quantite'] * (float) $l['prix_achat'], false) ?></td>
                <td>
                    <form method="post" class="d-flex gap-1" data-confirm="Retirer du stock les <?= e(fmt_qte($l['quantite'])) ?> unité(s) du lot <?= e($l['numero_lot']) ?> ?">
                        <?= csrf_field() ?><input type="hidden" name="lot_id" value="<?= (int) $l['id'] ?>">
                        <label class="visually-hidden" for="m<?= (int) $l['id'] ?>">Motif</label>
                        <select class="form-select form-select-sm" id="m<?= (int) $l['id'] ?>" name="motif" style="max-width:170px">
                            <option <?= $perime ? 'selected' : '' ?>>Lot périmé</option><option>Retour fournisseur</option><option>Produit abîmé</option><option>Rappel de lot</option>
                        </select>
                        <button class="btn btn-sm <?= $perime ? 'btn-danger' : 'btn-outline-danger' ?> text-nowrap">Retirer</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>
<?php layout_fin();
