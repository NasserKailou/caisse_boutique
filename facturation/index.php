<?php
/**
 * Factures clients : liste, filtres (période, client, type, état), totaux et restant à encaisser (crédit).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/facturation.php';
exiger_perm('facturation.factures');
$db = getDB();

$g = $_GET;
$du = preg_match('/^\d{4}-\d{2}-\d{2}$/', $g['du'] ?? '') ? $g['du'] : date('Y-m-01');
$au = preg_match('/^\d{4}-\d{2}-\d{2}$/', $g['au'] ?? '') ? $g['au'] : date('Y-m-d');
if ($au < $du) [$du, $au] = [$au, $du];
$type = isset(TYPES_FACTURE[$g['type'] ?? '']) ? $g['type'] : '';
$client = (int) ($g['client'] ?? 0);
$q = trim(mb_substr((string) ($g['q'] ?? ''), 0, 60));

$w = ["v.module = 'facturation'", 'DATE(v.created_at) BETWEEN :du AND :au'];
$p = [':du' => $du, ':au' => $au];
if ($type)   { $w[] = 'v.type = :t'; $p[':t'] = $type; }
if ($client) { $w[] = 'v.client_id = :c'; $p[':c'] = $client; }
if ($q !== '') { $w[] = '(v.numero LIKE :q1 OR v.client_nom LIKE :q2 OR v.objet LIKE :q3)'; $p += [':q1' => "%$q%", ':q2' => "%$q%", ':q3' => "%$q%"]; }
$where = implode(' AND ', $w);
$s = "(CASE WHEN v.type IN ('FA','EA') THEN -1 ELSE 1 END)";

$st = $db->prepare("SELECT COUNT(*) n, COALESCE(SUM($s * v.total_ht), 0) ht, COALESCE(SUM($s * v.total_tva), 0) tva,
                           COALESCE(SUM($s * v.total_ttc), 0) ttc, COALESCE(SUM($s * v.isb_montant), 0) isb,
                           COALESCE(SUM(CASE WHEN v.mode_paiement = 'credit' THEN $s * v.part_patient END), 0) credit,
                           SUM(v.statut_dgi <> 'certifiee') nc
                    FROM ventes v WHERE $where");
$st->execute($p);
$syn = $st->fetch();
$st = $db->prepare("SELECT v.*, (SELECT COUNT(*) FROM ventes x WHERE x.vente_origine_id = v.id) nb_avoirs FROM ventes v WHERE $where ORDER BY v.id DESC LIMIT 500");
$st->execute($p);
$liste = $st->fetchAll();

layout_debut('Factures clients', 'facturation/index.php',
    '<a class="btn btn-primary" href="' . e(url('facturation/nouvelle.php')) . '"><i class="bi bi-file-earmark-plus me-1" aria-hidden="true"></i>Nouvelle facture</a>');
?>
<form class="carte mb-3" method="get"><div class="carte-corps row g-2 align-items-end">
    <div class="col-6 col-md-2"><label class="form-label" for="du">Du</label><input class="form-control" type="date" id="du" name="du" value="<?= e($du) ?>"></div>
    <div class="col-6 col-md-2"><label class="form-label" for="au">Au</label><input class="form-control" type="date" id="au" name="au" value="<?= e($au) ?>"></div>
    <div class="col-md-3"><label class="form-label" for="client">Client</label><select class="form-select" id="client" name="client"><option value="0">Tous</option>
        <?php foreach (clients_facturation(false) as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $client === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label" for="type">Type</label><select class="form-select" id="type" name="type"><option value="">Tous</option>
        <?php foreach (TYPES_FACTURE as $tc => $tl): ?><option value="<?= $tc ?>" <?= $type === $tc ? 'selected' : '' ?>><?= e("$tc — $tl") ?></option><?php endforeach; ?></select></div>
    <div class="col-md-2"><label class="form-label" for="q">Recherche</label><input class="form-control" id="q" name="q" value="<?= e($q) ?>" placeholder="N°, client, objet"></div>
    <div class="col-md-1"><button class="btn btn-outline-primary w-100">Filtrer</button></div>
</div></form>

<?php if ($syn['nc']): ?><div class="alert alert-warning"><?= (int) $syn['nc'] ?> facture(s) non certifiée(s) : ouvrez-les pour relancer la certification.</div><?php endif; ?>
<div class="row g-3 mb-3">
    <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Facturé net (TTC)</div><div class="kpi-val"><?= money($syn['ttc'], false) ?></div><div class="kpi-sub"><?= (int) $syn['n'] ?> document(s), avoirs déduits</div></div></div>
    <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">TVA nette</div><div class="kpi-val"><?= money($syn['tva'], false) ?></div><div class="kpi-sub">HT <?= money($syn['ht'], false) ?></div></div></div>
    <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">Précompte ISB</div><div class="kpi-val"><?= money($syn['isb'], false) ?></div><div class="kpi-sub">facturé aux clients</div></div></div>
    <div class="col-6 col-xl-3"><div class="kpi"><div class="kpi-label">À crédit</div><div class="kpi-val"><?= money($syn['credit'], false) ?></div><div class="kpi-sub">reste à encaisser</div></div></div>
</div>

<section class="carte"><div class="carte-tete"><h2>Documents (<?= count($liste) ?>)</h2></div>
<div class="table-responsive"><table class="table align-middle mb-0">
    <thead><tr><th>N°</th><th>Date</th><th>Type</th><th>Client</th><th>Objet</th><th>Règlement</th><th class="num">Net à payer</th><th>DGI</th></tr></thead>
    <tbody>
    <?php foreach ($liste as $v): $av = est_avoir($v['type']); ?>
        <tr>
            <td><a class="mono fw-semibold text-decoration-none <?= $av ? 'link-danger' : 'link-dark' ?>" href="<?= e(url('facturation/facture.php?id=' . (int) $v['id'])) ?>"><?= e($v['numero']) ?></a>
                <?php if ($v['avoir_id']): ?><span class="pastille pastille-neutre">Annulée</span><?php elseif ((int) $v['nb_avoirs']): ?><span class="pastille pastille-neutre">Avoir partiel</span><?php endif; ?></td>
            <td class="small"><?= e(fmt_date($v['created_at'])) ?></td>
            <td><span class="pastille <?= $av ? 'pastille-attente' : 'pastille-info' ?>" title="<?= e(libelle_type_facture($v['type'])) ?>"><?= e($v['type']) ?></span> <span class="small text-secondary"><?= e($v['mode_prix']) ?></span></td>
            <td><?= e($v['client_nom']) ?><?= $v['client_nif'] ? '<div class="small text-secondary">NIF ' . e($v['client_nif']) . '</div>' : '' ?></td>
            <td class="small"><?= e($v['objet'] ?: ($av ? 'Motif : ' . $v['motif_avoir'] : '')) ?></td>
            <td class="small"><?= e(libelle_paiement($v['mode_paiement'])) ?><?= $v['echeance'] && $v['mode_paiement'] === 'credit' ? '<div class="text-secondary">échéance ' . e(fmt_date($v['echeance'], false)) . '</div>' : '' ?></td>
            <td class="num fw-bold"><?= $av ? '−' : '' ?><?= money((float) $v['total_ttc'] + (float) $v['isb_montant'], false) ?></td>
            <td><?= pastille_dgi($v['statut_dgi']) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$liste): ?><tr><td colspan="8" class="text-center text-secondary py-4">Aucune facture client sur la période. <a href="<?= e(url('facturation/nouvelle.php')) ?>">Créer une facture</a></td></tr><?php endif; ?>
    </tbody>
</table></div></section>
<?php layout_fin();
