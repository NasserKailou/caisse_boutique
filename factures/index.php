<?php
/**
 * Factures & situation (caissiers, pharmacien, accueil, administrateur) :
 *  - situation de la période (brut, avoirs, net, TVA, encaissé, tiers payant, par mode et par caissier) ;
 *  - liste des factures et avoirs, réimpression du ticket ;
 *  - ANNULATION d'une facture de vente → facture d'avoir certifiée (motif obligatoire) ;
 *  - rapports imprimables à tout moment (factures/rapport.php).
 */
require_once __DIR__ . '/_commun.php';
$u = exiger_perm('factures.situation');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'annuler') {
    $retour = 'factures/index.php?' . preg_replace('/[^\w=&%.\-]/', '', (string) ($_POST['retour'] ?? ''));
    traiter_post(function () use ($u) {
        if (!peut('ventes.annuler')) throw new VenteException('Annulation réservée à l\'administrateur.');
        $v = charger_vente((int) ($_POST['id'] ?? 0));
        if (!$v || !est_type_vente($v['type']) || !in_array($v['module'], modules_factures(), true)) throw new VenteException('Facture introuvable.');
        $motif = motif_annulation((string) ($_POST['motif_type'] ?? ''), (string) ($_POST['motif'] ?? ''));
        $avoirId = creer_avoir((int) $v['id'], $motif, $u['id']);
        $a = charger_vente($avoirId);
        $_SESSION['imprimer'] = $avoirId;
        return "Facture {$v['numero']} annulée : avoir {$a['numero']} " . ($a['statut_dgi'] === 'certifiee' ? 'certifié.' : 'émis — certification en attente.');
    }, $retour);
}

['f' => $f, 'where' => $where, 'par' => $par] = filtres_factures();
$mods = modules_factures();
$syn = synthese_factures($where, $par);
$s = SIGNE;
$parMode = lignes_sql("SELECT v.mode_paiement, SUM(v.type IN ('FV','FT','EV','ET')) nb, SUM($s * v.part_patient) total FROM ventes v WHERE $where GROUP BY v.mode_paiement ORDER BY total DESC", $par);
$parCaissier = lignes_sql("SELECT CONCAT(u.prenom, ' ', u.nom) nom, SUM(v.type IN ('FV','FT','EV','ET')) nb, SUM(v.type IN ('FA','EA')) nb_fa, SUM($s * v.total_ttc) net
                           FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id WHERE $where GROUP BY u.id ORDER BY net DESC", $par);

$page = max(1, (int) ($_GET['page'] ?? 1));
$parPage = 50;
$liste = lignes_sql("SELECT v.id, v.numero, v.type, v.module, v.created_at, v.client_nom, v.total_ttc, v.part_patient, v.mode_paiement, v.statut_dgi,
                            v.avoir_id, v.motif_avoir, o.numero AS origine, CONCAT(u.prenom, ' ', u.nom) AS caissier,
                            (SELECT COUNT(*) FROM ventes x WHERE x.vente_origine_id = v.id) AS nb_avoirs
                     FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id LEFT JOIN ventes o ON o.id = v.vente_origine_id
                     WHERE $where ORDER BY v.id DESC LIMIT $parPage OFFSET " . (($page - 1) * $parPage), $par);
$total = (int) $syn['nb_fv'] + (int) $syn['nb_fa'];
$peutAnnuler = peut('ventes.annuler');
$imprimer = $_SESSION['imprimer'] ?? null;
unset($_SESSION['imprimer']);
$qf = query_filtres($f);

$rapports = ['situation' => ['clipboard-data', 'Situation de caisse'], 'journal' => ['list-ol', 'Journal des factures'],
             'avoirs' => ['arrow-counterclockwise', 'Avoirs émis'], 'tva' => ['percent', 'TVA par groupe'], 'nc' => ['patch-exclamation', 'Non certifiées']];
$menuImpr = '<div class="dropdown"><button class="btn btn-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-printer me-1" aria-hidden="true"></i>Imprimer un rapport</button><ul class="dropdown-menu dropdown-menu-end">';
foreach ($rapports as $k => [$ic, $lib]) {
    $menuImpr .= '<li><a class="dropdown-item" target="_blank" href="' . e(url('factures/rapport.php?' . query_filtres($f, ['type_rapport' => $k, 'print' => 1]))) . '"><i class="bi bi-' . $ic . ' me-2" aria-hidden="true"></i>' . e($lib) . '</a></li>';
}
$menuImpr .= '</ul></div>';
layout_debut('Factures & situation', 'factures/index.php', $menuImpr);
?>
<form class="carte carte-corps filtres mb-3" method="get">
    <div><label class="form-label" for="du">Du</label><input class="form-control" type="date" id="du" name="du" value="<?= e($f['du']) ?>"></div>
    <div><label class="form-label" for="au">Au</label><input class="form-control" type="date" id="au" name="au" value="<?= e($f['au']) ?>"></div>
    <?php if (count($mods) > 1): ?>
    <div><label class="form-label" for="module">Activité</label><select class="form-select" id="module" name="module"><option value="">Toutes</option>
        <?php foreach ($mods as $m): ?><option value="<?= e($m) ?>" <?= $f['module'] === $m ? 'selected' : '' ?>><?= e(MODULES[$m][0]) ?></option><?php endforeach; ?></select></div>
    <?php endif; ?>
    <div><label class="form-label" for="caissier">Caissier</label><select class="form-select" id="caissier" name="caissier"><option value="0">Tous</option>
        <?php foreach (caissiers_factures() as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $f['caissier'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label" for="type">Document</label><select class="form-select" id="type" name="type"><option value="">Factures et avoirs</option>
        <?php foreach (TYPES_FACTURE as $tc => $tl): ?><option value="<?= $tc ?>" <?= $f['type'] === $tc ? 'selected' : '' ?>><?= e("$tc — $tl") ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label" for="etat">État</label><select class="form-select" id="etat" name="etat"><option value="">Tous</option>
        <option value="annulees" <?= $f['etat'] === 'annulees' ? 'selected' : '' ?>>Annulées (avoir émis)</option><option value="nc" <?= $f['etat'] === 'nc' ? 'selected' : '' ?>>Non certifiées</option></select></div>
    <div class="flex-grow-1"><label class="form-label" for="q">N°, client, code DGI</label><input class="form-control" id="q" name="q" value="<?= e($f['q']) ?>"></div>
    <div><button class="btn btn-outline-primary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Filtrer</button></div>
    <div class="d-flex gap-1 flex-wrap w-100">
        <?php foreach (["Aujourd'hui" => [date('Y-m-d'), date('Y-m-d')], 'Hier' => [date('Y-m-d', strtotime('-1 day')), date('Y-m-d', strtotime('-1 day'))],
                        '7 jours' => [date('Y-m-d', strtotime('-6 days')), date('Y-m-d')], 'Ce mois' => [date('Y-m-01'), date('Y-m-d')]] as $l => [$a, $b]): ?>
            <a class="btn btn-sm <?= $f['du'] === $a && $f['au'] === $b ? 'btn-primary' : 'btn-outline-secondary' ?>" href="?<?= e(query_filtres(['du' => $a, 'au' => $b] + $f)) ?>"><?= e($l) ?></a>
        <?php endforeach; ?>
    </div>
</form>

<?php if ($syn['nc']): ?><div class="alert alert-warning"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i><?= (int) $syn['nc'] ?> document(s) non certifié(s) dans la sélection.</div><?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-6 col-xl-2"><div class="kpi"><div class="kpi-label">Factures</div><div class="kpi-val"><?= money($syn['brut'], false) ?></div><div class="kpi-sub"><?= (int) $syn['nb_fv'] ?> facture(s)</div></div></div>
    <div class="col-6 col-xl-2"><div class="kpi"><div class="kpi-label">Avoirs</div><div class="kpi-val">− <?= money($syn['avoirs'], false) ?></div><div class="kpi-sub"><?= (int) $syn['nb_fa'] ?> avoir(s)</div></div></div>
    <div class="col-6 col-xl-2"><div class="kpi"><div class="kpi-label">Chiffre d'affaires net</div><div class="kpi-val"><?= money($syn['net'], false) ?></div><div class="kpi-sub"><?= e(devise()) ?> TTC</div></div></div>
    <div class="col-6 col-xl-2"><div class="kpi"><div class="kpi-label">TVA nette</div><div class="kpi-val"><?= money($syn['tva'], false) ?></div><div class="kpi-sub">HT <?= money($syn['ht'], false) ?></div></div></div>
    <div class="col-6 col-xl-2"><div class="kpi"><div class="kpi-label">Encaissé (clients)</div><div class="kpi-val"><?= money($syn['encaisse'], false) ?></div><div class="kpi-sub">net des avoirs</div></div></div>
    <div class="col-6 col-xl-2"><div class="kpi"><div class="kpi-label">Tiers payant</div><div class="kpi-val"><?= money($syn['tiers'], false) ?></div><div class="kpi-sub">à recouvrer<?= (float) $syn['credit'] ? ' · crédit clients ' . money($syn['credit'], false) : '' ?></div></div></div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6"><section class="carte h-100">
        <div class="carte-tete"><i class="bi bi-wallet2" aria-hidden="true"></i><h2>Encaissé par mode de paiement</h2></div>
        <table class="table mb-0"><thead><tr><th>Mode</th><th class="num">Factures</th><th class="num">Montant net</th></tr></thead>
            <tbody><?php foreach ($parMode as $m): ?><tr><td><?= e(libelle_paiement((string) $m['mode_paiement'])) ?></td><td class="num"><?= (int) $m['nb'] ?></td><td class="num fw-bold"><?= money($m['total'], false) ?></td></tr><?php endforeach; ?>
            <?php if (!$parMode): ?><tr><td colspan="3" class="text-secondary">—</td></tr><?php endif; ?></tbody></table>
    </section></div>
    <div class="col-lg-6"><section class="carte h-100">
        <div class="carte-tete"><i class="bi bi-person-badge" aria-hidden="true"></i><h2>Par caissier</h2></div>
        <table class="table mb-0"><thead><tr><th>Caissier</th><th class="num">Factures</th><th class="num">Avoirs</th><th class="num">Net TTC</th></tr></thead>
            <tbody><?php foreach ($parCaissier as $c): ?><tr><td><?= e($c['nom']) ?></td><td class="num"><?= (int) $c['nb'] ?></td><td class="num"><?= (int) $c['nb_fa'] ?></td><td class="num fw-bold"><?= money($c['net'], false) ?></td></tr><?php endforeach; ?>
            <?php if (!$parCaissier): ?><tr><td colspan="4" class="text-secondary">—</td></tr><?php endif; ?></tbody></table>
    </section></div>
</div>

<section class="carte">
    <div class="carte-tete"><i class="bi bi-receipt" aria-hidden="true"></i><h2>Documents (<?= $total ?>)</h2></div>
    <?php if (!$liste): ?>
        <div class="vide"><i class="bi bi-receipt" aria-hidden="true"></i>Aucun document pour ces critères.</div>
    <?php else: ?>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Date</th><th>N°</th><?php if (count($mods) > 1): ?><th>Activité</th><?php endif; ?><th>Client</th><th>Caissier</th><th>Paiement</th><th class="num">Montant</th><th>DGI</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($liste as $v): $fa = est_avoir($v['type']); ?>
            <tr>
                <td class="num text-nowrap"><?= e(fmt_date($v['created_at'])) ?></td>
                <td class="mono text-nowrap"><?= e($v['numero']) ?>
                    <?php if ($fa): ?><br><small class="text-secondary">avoir de <?= e((string) $v['origine']) ?></small>
                    <?php elseif ($v['avoir_id']): ?> <span class="pastille pastille-neutre">Annulée</span>
                    <?php elseif ($v['nb_avoirs']): ?> <span class="pastille pastille-neutre">Avoir partiel</span><?php endif; ?></td>
                <?php if (count($mods) > 1): ?><td><?= e(MODULES[$v['module']][0] ?? $v['module']) ?></td><?php endif; ?>
                <td><?= $v['client_nom'] ? e($v['client_nom']) : '<span class="text-secondary">—</span>' ?><?php if ($fa && $v['motif_avoir']): ?><br><small class="text-secondary">Motif : <?= e($v['motif_avoir']) ?></small><?php endif; ?></td>
                <td><?= e($v['caissier']) ?></td>
                <td><?= e(libelle_paiement((string) $v['mode_paiement'])) ?></td>
                <td class="num fw-bold <?= $fa ? 'text-danger' : '' ?>"><?= $fa ? '− ' : '' ?><?= money($v['total_ttc'], false) ?></td>
                <td><?= $v['statut_dgi'] === 'certifiee' ? '<span class="pastille pastille-ok">Certifiée</span>' : '<span class="pastille pastille-ko">Non certifiée</span>' ?></td>
                <td class="text-end text-nowrap">
                    <a class="btn btn-sm btn-outline-secondary" target="_blank" href="<?= e(url('caisse/ticket.php?id=' . (int) $v['id'])) ?>" aria-label="Ticket <?= e($v['numero']) ?>"><i class="bi bi-printer" aria-hidden="true"></i></a>
                    <?php if ($peutAnnuler && !$fa && !$v['avoir_id'] && !$v['nb_avoirs']): ?>
                        <button class="btn btn-sm btn-outline-danger" type="button" data-bs-toggle="modal" data-bs-target="#m-annuler" data-id="<?= (int) $v['id'] ?>" data-num="<?= e($v['numero']) ?>" data-montant="<?= e(money($v['total_ttc'])) ?>"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Annuler</button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="carte-corps d-flex justify-content-end"><?= pagination($total, $page, $parPage, array_filter($f)) ?></div>
    <?php endif; ?>
</section>

<?php if ($peutAnnuler): ?>
<div class="modal fade" id="m-annuler" tabindex="-1" aria-labelledby="m-annuler-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="annuler"><input type="hidden" name="id" id="an-id"><input type="hidden" name="retour" value="<?= e($qf) ?>">
            <div class="modal-header"><h2 class="modal-title fs-5" id="m-annuler-titre">Annuler la facture <span class="mono" id="an-num"></span></h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button></div>
            <div class="modal-body">
                <p>Une <strong>facture d'avoir</strong> de <strong id="an-montant"></strong> sera émise et certifiée ; les articles reviennent en stock. La facture d'origine est conservée (elle n'est jamais supprimée).</p>
                <label class="form-label" for="an-motif-type">Motif *</label>
                <select class="form-select mb-2" id="an-motif-type" name="motif_type" required>
                    <option value="" selected disabled>— Choisir le motif —</option><option>Erreur de saisie</option><option>Retour de marchandise</option><option>Client a renoncé à l'achat</option><option>Erreur de prix ou de quantité</option><option>Facture établie au mauvais client</option><option value="autre">Autre (préciser)</option>
                </select>
                <label class="form-label" for="an-motif">Précision <span class="text-secondary fw-normal" id="an-motif-aide">(facultatif)</span></label>
                <input class="form-control" id="an-motif" name="motif" maxlength="200" placeholder="Ex. : article rendu non ouvert, erreur de quantité sur la ligne 2…">
                <div class="form-text">Le motif est imprimé sur la facture d'avoir et enregistré au journal.</div>
                <?php if (peut('admin')): ?><p class="small text-secondary mt-2 mb-0">Avoir partiel (certaines lignes seulement) : <em>Pilotage › Factures certifiées</em>.</p><?php endif; ?>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Retour</button>
                <button class="btn btn-danger"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Annuler la facture</button></div>
        </form>
    </div>
</div>
<?php endif; ?>
<?php if ($imprimer): ?><iframe src="<?= e(url('caisse/ticket.php?id=' . (int) $imprimer . '&print=1')) ?>" title="Impression de l'avoir" style="position:absolute;width:0;height:0;border:0"></iframe><?php endif; ?>
<?php
layout_fin(<<<'JS'
<script>
(() => {
    const m = document.getElementById('m-annuler');
    if (!m) return;
    const type = document.getElementById('an-motif-type'), autre = document.getElementById('an-motif');
    m.addEventListener('show.bs.modal', (e) => {
        const b = e.relatedTarget;
        document.getElementById('an-id').value = b.dataset.id;
        document.getElementById('an-num').textContent = b.dataset.num;
        document.getElementById('an-montant').textContent = b.dataset.montant;
        type.selectedIndex = 0; autre.required = false; autre.minLength = 0; autre.value = '';
        document.getElementById('an-motif-aide').textContent = '(facultatif)';
    });
    type.addEventListener('change', () => {
        const obligatoire = type.value === 'autre';
        autre.required = obligatoire; autre.minLength = obligatoire ? 5 : 0;
        document.getElementById('an-motif-aide').textContent = obligatoire ? '(obligatoire)' : '(facultatif)';
        if (obligatoire) autre.focus();
    });
})();
</script>
JS);
