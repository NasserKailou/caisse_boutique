<?php
/**
 * Factures certifiées des trois activités : consultation, relance de certification,
 * annulation totale ou PARTIELLE par avoir certifié (FA, même canal que la facture d'origine).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
$u  = exiger_perm('admin');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $id = (int) ($_POST['id'] ?? 0);
    try {
        switch ($_POST['action'] ?? '') {
            case 'certifier':
                $v = certifier_vente($id);
                $v['statut_dgi'] === 'certifiee'
                    ? flash("Facture {$v['numero']} certifiée : {$v['dgi_code']}.")
                    : flash("Échec de la certification : {$v['dgi_message']}", 'danger');
                break;
            case 'certifier_tout':
                $r = certifier_en_attente();
                flash("{$r['certifiees']} facture(s) certifiée(s) sur {$r['total']} en attente.", $r['certifiees'] === $r['total'] ? 'success' : 'warning');
                rediriger('admin/ventes.php');
            case 'avoir':
                $choix = isset($_POST['lignes']) ? array_map('intval', (array) $_POST['lignes']) : null;
                if ($choix === []) throw new VenteException('Cochez au moins une ligne à annuler.');
                $avoirId = creer_avoir($id, (string) ($_POST['motif'] ?? ''), $u['id'], $choix);
                $a = charger_vente($avoirId);
                flash("Avoir {$a['numero']} émis" . ($a['statut_dgi'] === 'certifiee' ? ' et certifié.' : ' (certification en attente).'), $a['statut_dgi'] === 'certifiee' ? 'success' : 'warning');
                rediriger('admin/ventes.php?id=' . $avoirId);
        }
    } catch (VenteException $e) {
        flash($e->getMessage(), 'danger');
    }
    rediriger('admin/ventes.php' . ($id ? '?id=' . $id : ''));
}

// ---------------------------------------------------------------------
//  Détail d'une facture
// ---------------------------------------------------------------------
if (!empty($_GET['id'])) {
    $v = charger_vente((int) $_GET['id']);
    if (!$v) rediriger('admin/ventes.php');
    $estAvoir = est_avoir($v['type']);
    $annulables = $estAvoir ? [] : lignes_annulables((int) $v['id']);
    $stA = $db->prepare('SELECT id, numero, total_ttc, statut_dgi, motif_avoir, created_at FROM ventes WHERE vente_origine_id = ? ORDER BY id');
    $stA->execute([$v['id']]);
    $avoirs = $stA->fetchAll();
    layout_debut(($estAvoir ? 'Avoir ' : 'Facture ') . $v['numero'], 'ventes',
        '<a class="btn btn-outline-secondary" href="' . e(url('admin/ventes.php')) . '"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Liste</a>'
      . '<a class="btn btn-outline-primary" target="_blank" href="' . e(url('caisse/ticket.php?id=' . $v['id'])) . '"><i class="bi bi-printer me-1" aria-hidden="true"></i>Ticket</a>');
    ?>
    <div class="row g-3">
        <div class="col-xl-8">
            <section class="carte mb-3">
                <div class="carte-tete">
                    <h2><?= $estAvoir ? 'Facture d\'avoir' : 'Facture de vente' ?></h2> <?= pastille_module($v['module']) ?>
                    <?php if ($v['avoir_id']): ?><span class="pastille pastille-neutre">Annulée par <a href="?id=<?= (int) $v['avoir_id'] ?>"><?= e($v['numero_avoir']) ?></a></span><?php endif; ?>
                    <div class="ms-auto"><?= pastille_dgi($v['statut_dgi']) ?></div>
                </div>
                <div class="carte-corps">
                    <dl class="row mb-0 small">
                        <dt class="col-sm-3">Date</dt><dd class="col-sm-9"><?= e(fmt_date($v['created_at'])) ?></dd>
                        <dt class="col-sm-3"><?= $estAvoir ? 'Émis par' : 'Caissier' ?></dt><dd class="col-sm-9"><?= e($v['vendeur']) ?></dd>
                        <dt class="col-sm-3">Paiement</dt><dd class="col-sm-9"><?= e(libelle_paiement($v['mode_paiement'])) ?><?= $v['operateur_paiement'] ? ' — ' . e($v['operateur_paiement']) : '' ?><?= $v['reference_paiement'] ? ' · réf. ' . e($v['reference_paiement']) : '' ?></dd>
                        <?php if ($v['mode_paiement'] === 'especes' && !$estAvoir): ?><dt class="col-sm-3">Reçu / rendu</dt><dd class="col-sm-9"><?= money($v['montant_recu']) ?> / <?= money($v['monnaie_rendue']) ?></dd><?php endif; ?>
                        <?php if ($v['client_nom'] || $v['client_nif']): ?><dt class="col-sm-3">Client</dt><dd class="col-sm-9"><?= e($v['client_nom']) ?> <?= $v['client_nif'] ? '· NIF ' . e($v['client_nif']) : '' ?></dd><?php endif; ?>
                        <?php if ($v['patient_nom']): ?><dt class="col-sm-3">Patient</dt><dd class="col-sm-9"><?= e($v['patient_nom']) ?> <span class="text-secondary"><?= e($v['patient_numero']) ?></span><?= $v['prescripteur'] ? ' · prescripteur ' . e($v['prescripteur']) : '' ?><?= $v['ordonnance_ref'] ? ' · ' . e($v['ordonnance_ref']) : '' ?></dd><?php endif; ?>
                        <?php if ($v['partenaire_id']): ?><dt class="col-sm-3">Tiers payant</dt><dd class="col-sm-9"><?= e($v['partenaire_nom']) ?> (<?= e(fmt_taux($v['taux_couverture'])) ?>) : <?= money($v['part_assureur']) ?> — part patient <?= money($v['part_patient']) ?></dd><?php endif; ?>
                        <?php if ($estAvoir): ?><dt class="col-sm-3">Annule</dt><dd class="col-sm-9"><a href="?id=<?= (int) $v['vente_origine_id'] ?>"><?= e($v['numero_origine']) ?></a> — <?= e($v['motif_avoir']) ?></dd><?php endif; ?>
                        <?php if (!$estAvoir && $v['motif_avoir']): ?><dt class="col-sm-3">Motif d'annulation</dt><dd class="col-sm-9"><?= e($v['motif_avoir']) ?></dd><?php endif; ?>
                    </dl>
                </div>
                <div class="table-responsive"><table class="table">
                    <thead><tr><th>Article</th><th class="num">Qté</th><th class="num">P.U. TTC</th><th>Taxe</th><th class="num">HT</th><th class="num">TVA</th><th class="num">TTC</th></tr></thead>
                    <tbody>
                    <?php foreach ($v['lignes'] as $l): ?>
                        <tr><td><?= e($l['designation']) ?><div class="mono small text-secondary"><?= e($l['code_barre']) ?></div></td>
                            <td class="num"><?= e(fmt_qte($l['quantite'], $l['unite'])) ?></td><td class="num"><?= money($l['prix_unitaire'], false) ?></td>
                            <td><span class="tag-taxe"><?= e($l['groupe_taxe']) ?></span> <?= (float) $l['taux_tva'] ?> %</td>
                            <td class="num"><?= money($l['montant_ht'], false) ?></td><td class="num"><?= money($l['montant_tva'], false) ?></td><td class="num fw-bold"><?= money($l['montant_ttc'], false) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <?php foreach ($v['taxes']['groupes'] as $g): ?>
                            <tr class="small text-secondary"><td colspan="4">Groupe <?= e($g['code']) ?> (<?= (float) $g['taux'] ?> %)</td><td class="num"><?= money($g['ht'], false) ?></td><td class="num"><?= money($g['tva'], false) ?></td><td class="num"><?= money($g['ttc'], false) ?></td></tr>
                        <?php endforeach; ?>
                        <tr class="fw-bold"><td colspan="4">Total</td><td class="num"><?= money($v['total_ht'], false) ?></td><td class="num"><?= money($v['total_tva'], false) ?></td><td class="num fs-5"><?= money($v['total_ttc']) ?></td></tr>
                    </tfoot>
                </table></div>
            </section>
        </div>
        <div class="col-xl-4">
            <section class="carte mb-3">
                <div class="carte-tete"><i class="bi bi-patch-check" aria-hidden="true"></i><h2>Certification DGI</h2></div>
                <div class="carte-corps">
                    <?php if ($v['statut_dgi'] === 'certifiee'): ?>
                        <div class="small text-secondary">Code de certification <span class="tag-canal"><?= e($v['certif_canal']) ?></span></div>
                        <div class="mono fw-bold mb-3"><?= e(code_dgi_affiche($v['dgi_code'])) ?></div>
                        <dl class="row small mb-3">
                            <dt class="col-5">NIM</dt><dd class="col-7 mono"><?= e($v['dgi_nim']) ?></dd>
                            <dt class="col-5">Compteurs</dt><dd class="col-7"><?= e($v['dgi_compteurs']) ?></dd>
                            <dt class="col-5">Certifiée le</dt><dd class="col-7"><?= e(fmt_date($v['dgi_date'])) ?></dd>
                            <dt class="col-5">Signature</dt><dd class="col-7 mono text-break" style="font-size:.7rem"><?= e($v['dgi_signature']) ?></dd>
                        </dl>
                        <div class="small text-secondary mb-1">Contenu du QR code</div><div class="mono small text-break mb-3"><?= e($v['dgi_qr']) ?></div>
                        <?php if (canal_simule($v['certif_canal'])): ?><a class="btn btn-outline-primary w-100" target="_blank" href="<?= e(url('dgi_simulateur/verifier.php?c=' . urlencode((string) $v['dgi_code']))) ?>"><i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>Vérifier (simulateur)</a><?php endif; ?>
                    <?php else: ?>
                        <div class="alert alert-warning small"><strong>Non certifiée.</strong> <?= e($v['dgi_message'] ?: 'En attente de transmission.') ?><br>Tentatives : <?= (int) $v['dgi_tentatives'] ?></div>
                        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="certifier"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                            <button class="btn btn-primary w-100"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Relancer la certification</button></form>
                    <?php endif; ?>
                </div>
            </section>
            <?php if ($avoirs): ?>
            <section class="carte mb-3"><div class="carte-tete"><h2>Avoirs émis sur cette facture</h2></div>
                <ul class="list-group list-group-flush"><?php foreach ($avoirs as $a): ?>
                    <li class="list-group-item d-flex gap-2"><a class="mono" href="?id=<?= (int) $a['id'] ?>"><?= e($a['numero']) ?></a><span class="small text-secondary flex-grow-1"><?= e($a['motif_avoir']) ?></span><span class="num fw-semibold">−<?= money($a['total_ttc'], false) ?></span></li>
                <?php endforeach; ?></ul></section>
            <?php endif; ?>
            <?php if (!$estAvoir && $annulables): ?>
            <section class="carte">
                <div class="carte-tete"><i class="bi bi-arrow-counterclockwise text-danger" aria-hidden="true"></i><h2>Annuler cette facture</h2></div>
                <form method="post" class="carte-corps" data-confirm="Émettre un avoir certifié sur la facture <?= e($v['numero']) ?> pour les lignes cochées ? Le stock sera réintégré.">
                    <?= csrf_field() ?><input type="hidden" name="action" value="avoir"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
                    <p class="small text-secondary">Une facture certifiée ne se supprime jamais : on émet une <strong>facture d'avoir</strong> certifiée pour tout ou partie des lignes ; le stock (et les lots) sont réintégrés, les prestations annulées.</p>
                    <fieldset class="mb-3"><legend class="form-label">Lignes à annuler</legend>
                    <?php foreach ($annulables as $l): ?>
                        <div class="form-check"><input class="form-check-input" type="checkbox" name="lignes[]" value="<?= (int) $l['id'] ?>" id="l<?= (int) $l['id'] ?>" checked>
                            <label class="form-check-label small" for="l<?= (int) $l['id'] ?>"><?= e($l['designation']) ?> × <?= e(fmt_qte($l['quantite'], $l['unite'])) ?> — <?= money($l['montant_ttc'], false) ?></label></div>
                    <?php endforeach; ?></fieldset>
                    <label class="form-label" for="motif">Motif</label>
                    <input class="form-control mb-3" id="motif" name="motif" required minlength="3" maxlength="255" placeholder="ex. Erreur de saisie, retour client…" <?= $v['statut_dgi'] !== 'certifiee' ? 'disabled' : '' ?>>
                    <button class="btn btn-outline-danger w-100" <?= $v['statut_dgi'] !== 'certifiee' ? 'disabled' : '' ?>><i class="bi bi-file-earmark-minus me-1" aria-hidden="true"></i>Émettre l'avoir</button>
                    <?php if ($v['statut_dgi'] !== 'certifiee'): ?><div class="form-text">Certifiez d'abord la facture.</div><?php endif; ?>
                </form>
            </section>
            <?php endif; ?>
        </div>
    </div>
    <?php
    layout_fin();
    exit;
}

// ---------------------------------------------------------------------
//  Liste
// ---------------------------------------------------------------------
$du   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['du'] ?? '') ? $_GET['du'] : date('Y-m-d', strtotime('-6 days'));
$au   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['au'] ?? '') ? $_GET['au'] : date('Y-m-d');
$vend = (int) ($_GET['vendeur'] ?? 0);
$mod  = in_array($_GET['module'] ?? '', array_keys(MODULES), true) ? $_GET['module'] : '';
$dgi  = (string) ($_GET['dgi'] ?? '');
$type = (string) ($_GET['type'] ?? '');
$q    = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$parPage = 50;

$where = []; $args = [];
if ($q !== '') { $where[] = '(v.numero LIKE ? OR v.dgi_code LIKE ? OR v.client_nom LIKE ?)'; array_push($args, "%$q%", "%$q%", "%$q%"); }
elseif ($dgi !== 'nc') { $where[] = 'DATE(v.created_at) BETWEEN ? AND ?'; array_push($args, $du, $au); }
if ($vend) { $where[] = 'v.vendeur_id = ?'; $args[] = $vend; }
if ($mod) { $where[] = 'v.module = ?'; $args[] = $mod; }
if ($dgi === 'nc') $where[] = "v.statut_dgi <> 'certifiee'";
if (isset(TYPES_FACTURE[$type])) { $where[] = 'v.type = ?'; $args[] = $type; }
$w = $where ? implode(' AND ', $where) : '1=1';

$st = $db->prepare("SELECT COUNT(*) n, COALESCE(SUM(CASE WHEN v.type IN ('FA','EA') THEN -v.total_ttc ELSE v.total_ttc END),0) ca FROM ventes v WHERE $w");
$st->execute($args);
$agg = $st->fetch();
$st = $db->prepare("SELECT v.*, u.prenom FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id WHERE $w ORDER BY v.id DESC LIMIT $parPage OFFSET " . (($page - 1) * $parPage));
$st->execute($args);
$ventes = $st->fetchAll();
$vendeurs = $db->query('SELECT id, prenom, nom FROM utilisateurs ORDER BY prenom')->fetchAll();
$nbNonCertif = (int) $db->query("SELECT COUNT(*) FROM ventes WHERE statut_dgi <> 'certifiee'")->fetchColumn();

$actions = $nbNonCertif
    ? '<form method="post" class="m-0">' . csrf_field() . '<input type="hidden" name="action" value="certifier_tout"><button class="btn btn-primary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Certifier les ' . $nbNonCertif . ' en attente</button></form>'
    : '';
layout_debut('Factures certifiées', 'ventes', $actions);
?>
<form class="carte carte-corps filtres mb-3" method="get">
    <div><label class="form-label" for="du">Du</label><input type="date" class="form-control" id="du" name="du" value="<?= e($du) ?>"></div>
    <div><label class="form-label" for="au">Au</label><input type="date" class="form-control" id="au" name="au" value="<?= e($au) ?>"></div>
    <div><label class="form-label" for="vendeur">Caissier</label>
        <select class="form-select" id="vendeur" name="vendeur"><option value="0">Tous</option>
            <?php foreach ($vendeurs as $x): ?><option value="<?= (int) $x['id'] ?>" <?= $vend === (int) $x['id'] ? 'selected' : '' ?>><?= e($x['prenom'] . ' ' . $x['nom']) ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label" for="module">Activité</label>
        <select class="form-select" id="module" name="module"><option value="">Toutes</option>
            <?php foreach (MODULES as $k => [$lib]): ?><option value="<?= $k ?>" <?= $mod === $k ? 'selected' : '' ?>><?= e($lib) ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label" for="type">Type</label>
        <select class="form-select" id="type" name="type"><option value="">Tous</option><?php foreach (TYPES_FACTURE as $tc => $tl): ?><option value="<?= $tc ?>" <?= $type === $tc ? 'selected' : '' ?>><?= e("$tc — $tl") ?></option><?php endforeach; ?></select></div>
    <div><label class="form-label" for="dgi">Certification</label>
        <select class="form-select" id="dgi" name="dgi"><option value="">Toutes</option><option value="nc" <?= $dgi === 'nc' ? 'selected' : '' ?>>Non certifiées</option></select></div>
    <div class="flex-grow-1"><label class="form-label" for="q">N° facture, code DGI, client</label><input class="form-control" id="q" name="q" value="<?= e($q) ?>"></div>
    <div><button class="btn btn-outline-primary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Filtrer</button></div>
</form>

<section class="carte">
    <div class="carte-tete"><h2><?= (int) $agg['n'] ?> document(s)</h2><div class="ms-auto fw-bold">CA net : <?= money($agg['ca']) ?></div></div>
    <div class="table-responsive"><table class="table table-hover">
        <thead><tr><th>N°</th><th>Activité</th><th>Date</th><th>Caissier</th><th>Paiement</th><th class="num">Total TTC</th><th>DGI</th><th>Code de certification</th></tr></thead>
        <tbody>
        <?php foreach ($ventes as $v): ?>
            <tr>
                <td><a class="mono fw-semibold" href="?id=<?= (int) $v['id'] ?>"><?= e($v['numero']) ?></a>
                    <?php if (est_avoir($v['type'])): ?><span class="pastille pastille-attente">Avoir</span><?php elseif ($v['avoir_id']): ?><span class="pastille pastille-neutre">Annulée</span><?php endif; ?></td>
                <td><?= pastille_module($v['module']) ?></td>
                <td class="small text-nowrap"><?= e(fmt_date($v['created_at'])) ?></td>
                <td><?= e($v['prenom']) ?></td>
                <td><?= e(libelle_paiement($v['mode_paiement'])) ?></td>
                <td class="num fw-bold"><?= est_avoir($v['type']) ? '−' : '' ?><?= money($v['total_ttc'], false) ?></td>
                <td><?= pastille_dgi($v['statut_dgi']) ?></td>
                <td class="mono small"><?= e(code_dgi_affiche($v['dgi_code'])) ?: '<span class="text-secondary">' . e(mb_strimwidth((string) $v['dgi_message'], 0, 50, '…')) . '</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$ventes): ?><div class="vide"><i class="bi bi-receipt" aria-hidden="true"></i>Aucune vente sur cette période.</div><?php endif; ?>
    </div>
    <div class="carte-corps d-flex justify-content-end"><?= pagination((int) $agg['n'], $page, $parPage, compact('du', 'au', 'q', 'type', 'dgi') + ['vendeur' => $vend, 'module' => $mod]) ?></div>
</section>
<?php layout_fin();
