<?php
/**
 * Stock : réception de marchandise (scan), ajustement, inventaire, historique des mouvements.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
$u  = exiger_perm('admin');
$db = getDB();

// Recherche AJAX d'un produit pour le formulaire (scan ou nom)
if (isset($_GET['chercher'])) {
    $_SERVER['HTTP_ACCEPT'] = 'application/json';
    $code = trim((string) $_GET['chercher']);
    $res = decoder_code($code);
    json_reponse(['ok' => true, 'produits' => $res ? [produit_public($res['produit'])] : rechercher_produits($code, 'alimentation', 8)]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $id    = (int) ($_POST['produit_id'] ?? 0);
    $type  = $_POST['type'] ?? '';
    $qte   = (float) str_replace([' ', ','], ['', '.'], (string) ($_POST['quantite'] ?? '0'));
    $ref   = mb_substr(trim((string) ($_POST['reference'] ?? '')), 0, 40) ?: null;
    $com   = mb_substr(trim((string) ($_POST['commentaire'] ?? '')), 0, 255) ?: null;
    // Les produits de pharmacie se gèrent par lots (pharmacie/receptions.php, pharmacie/peremptions.php)
    $st = $db->prepare("SELECT * FROM produits WHERE id = ? AND module = 'alimentation'");
    $st->execute([$id]);
    $p = $st->fetch();
    if (!$p) {
        flash('Choisissez un produit.', 'danger');
    } elseif (!in_array($type, ['entree', 'ajustement', 'inventaire'], true)) {
        flash('Type de mouvement invalide.', 'danger');
    } elseif ($type === 'entree' && $qte <= 0) {
        flash('La quantité reçue doit être positive.', 'danger');
    } elseif ($type === 'ajustement' && ($qte == 0 || !$com)) {
        flash('Un ajustement demande une quantité (+/−) et un motif (casse, péremption…).', 'danger');
    } elseif ($type === 'inventaire' && $qte < 0) {
        flash('Le stock compté ne peut pas être négatif.', 'danger');
    } else {
        $db->beginTransaction();
        $delta = $type === 'inventaire' ? $qte - (float) $p['stock'] : $qte;
        $apres = mouvement_stock($id, $type, $delta, $ref, $com ?? ($type === 'inventaire' ? 'Comptage : ' . fmt_qte($qte, $p['unite']) : null), $u['id']);
        $db->commit();
        audit('stock_' . $type, "{$p['nom']} : " . ($delta >= 0 ? '+' : '') . $delta);
        flash("{$p['nom']} : stock " . fmt_qte($apres, $p['unite']) . ' (' . ($delta >= 0 ? '+' : '') . fmt_qte($delta, $p['unite']) . ').');
    }
    rediriger('admin/stock.php' . ($id ? '?produit=' . $id : ''));
}

$fProd = (int) ($_GET['produit'] ?? 0);
$fType = (string) ($_GET['type'] ?? '');
$where = ["p.module = 'alimentation'"]; $args = [];
if ($fProd) { $where[] = 'm.produit_id = ?'; $args[] = $fProd; }
if ($fType) { $where[] = 'm.type = ?'; $args[] = $fType; }
$st = $db->prepare('SELECT m.*, p.nom, p.unite, u.prenom FROM mouvements_stock m JOIN produits p ON p.id = m.produit_id
                    LEFT JOIN utilisateurs u ON u.id = m.utilisateur_id WHERE ' . implode(' AND ', $where) . ' ORDER BY m.id DESC LIMIT 200');
$st->execute($args);
$mvts = $st->fetchAll();
$alertes = $db->query("SELECT id, nom, stock, stock_alerte, unite, prix_achat FROM produits WHERE module = 'alimentation' AND actif = 1 AND stock <= stock_alerte ORDER BY stock")->fetchAll();
$valeur = (float) $db->query("SELECT COALESCE(SUM(GREATEST(stock, 0) * prix_achat), 0) FROM produits WHERE module = 'alimentation' AND actif = 1")->fetchColumn();
$prodSel = null;
if ($fProd) { $s = $db->prepare('SELECT * FROM produits WHERE id = ?'); $s->execute([$fProd]); $prodSel = $s->fetch(); }

$libTypes = ['entree' => ['Réception', 'pastille-ok'], 'vente' => ['Vente', 'pastille-neutre'], 'retour' => ['Retour (avoir)', 'pastille-attente'],
             'ajustement' => ['Ajustement', 'pastille-ko'], 'inventaire' => ['Inventaire', 'pastille-neutre'], 'perime' => ['Retrait (périmé)', 'pastille-ko']];
layout_debut('Stock', 'stock');
?>
<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="kpi"><div class="kpi-label"><i class="bi bi-cash-stack" aria-hidden="true"></i>Valeur du stock (prix d'achat)</div><div class="kpi-val"><?= money($valeur) ?></div></div></div>
    <div class="col-md-4"><div class="kpi <?= $alertes ? 'kpi-alerte' : '' ?>"><div class="kpi-label"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i>Produits sous le seuil</div><div class="kpi-val"><?= count($alertes) ?></div></div></div>
    <div class="col-md-4"><div class="kpi"><div class="kpi-label"><i class="bi bi-boxes" aria-hidden="true"></i>Inventaire</div><div class="kpi-sub mt-2">Choisissez « Inventaire » et saisissez la quantité comptée : l'écart est enregistré.</div></div></div>
</div>

<div class="row g-3">
    <div class="col-xl-4">
        <form method="post" class="carte" id="f-mvt">
            <div class="carte-tete"><i class="bi bi-box-arrow-in-down" aria-hidden="true"></i><h2>Mouvement de stock</h2></div>
            <div class="carte-corps">
                <?= csrf_field() ?>
                <input type="hidden" name="produit_id" id="produit_id" value="<?= (int) ($prodSel['id'] ?? 0) ?>">
                <label class="form-label" for="cherche">Produit (scan ou nom)</label>
                <div class="position-relative mb-2">
                    <input class="form-control form-control-lg" id="cherche" autocomplete="off" placeholder="Scannez le produit…" value="<?= e($prodSel['nom'] ?? '') ?>" <?= $prodSel ? '' : 'autofocus' ?>>
                    <div class="list-group position-absolute w-100 shadow" id="resultats" style="z-index:10"></div>
                </div>
                <div class="small text-secondary mb-3" id="info-prod"><?= $prodSel ? 'Stock actuel : <strong>' . e(fmt_qte($prodSel['stock'], $prodSel['unite'])) . '</strong>' : '' ?></div>
                <fieldset class="mb-3">
                    <legend class="form-label">Type</legend>
                    <div class="btn-group w-100" role="group">
                        <input type="radio" class="btn-check" name="type" id="t-entree" value="entree" checked><label class="btn btn-outline-primary" for="t-entree">Réception</label>
                        <input type="radio" class="btn-check" name="type" id="t-ajust" value="ajustement"><label class="btn btn-outline-primary" for="t-ajust">Ajustement</label>
                        <input type="radio" class="btn-check" name="type" id="t-inv" value="inventaire"><label class="btn btn-outline-primary" for="t-inv">Inventaire</label>
                    </div>
                </fieldset>
                <label class="form-label" for="quantite" id="lbl-qte">Quantité reçue</label>
                <input class="form-control form-control-lg text-end mb-1" id="quantite" name="quantite" inputmode="decimal" required>
                <div class="form-text mb-3" id="aide-qte">Nombre d'unités (ou kg) livrées.</div>
                <label class="form-label" for="reference">Référence <span class="fw-normal text-secondary">(bon de livraison, facture fournisseur)</span></label>
                <input class="form-control mb-3" id="reference" name="reference" maxlength="40">
                <label class="form-label" for="commentaire">Commentaire / motif</label>
                <input class="form-control mb-3" id="commentaire" name="commentaire" maxlength="255">
                <button class="btn btn-primary w-100 btn-lg"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer le mouvement</button>
            </div>
        </form>

        <section class="carte mt-3">
            <div class="carte-tete"><h2>À réapprovisionner</h2></div>
            <?php if (!$alertes): ?><div class="vide"><i class="bi bi-check2-circle" aria-hidden="true"></i>Rien à signaler.</div><?php else: ?>
            <table class="table table-hover"><tbody>
            <?php foreach ($alertes as $a): ?>
                <tr><td><a class="fw-semibold" href="?produit=<?= (int) $a['id'] ?>"><?= e($a['nom']) ?></a></td>
                    <td class="num <?= $a['stock'] <= 0 ? 'text-danger' : 'text-warning' ?> fw-bold"><?= e(fmt_qte($a['stock'], $a['unite'])) ?></td></tr>
            <?php endforeach; ?>
            </tbody></table><?php endif; ?>
        </section>
    </div>

    <div class="col-xl-8">
        <section class="carte">
            <div class="carte-tete">
                <h2>Mouvements<?= $prodSel ? ' — ' . e($prodSel['nom']) : '' ?></h2>
                <form class="ms-auto d-flex gap-2" method="get">
                    <?php if ($fProd): ?><input type="hidden" name="produit" value="<?= $fProd ?>"><?php endif; ?>
                    <label class="visually-hidden" for="ftype">Type</label>
                    <select class="form-select form-select-sm" id="ftype" name="type" onchange="this.form.submit()">
                        <option value="">Tous les types</option>
                        <?php foreach ($libTypes as $k => [$l]): ?><option value="<?= $k ?>" <?= $fType === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
                    </select>
                    <?php if ($fProd || $fType): ?><a class="btn btn-sm btn-outline-secondary text-nowrap" href="?">Tout afficher</a><?php endif; ?>
                </form>
            </div>
            <div class="table-responsive"><table class="table table-hover">
                <thead><tr><th>Date</th><th>Produit</th><th>Type</th><th class="num">Quantité</th><th class="num">Stock après</th><th>Référence</th><th>Par</th></tr></thead>
                <tbody>
                <?php foreach ($mvts as $m): [$lib, $cls] = $libTypes[$m['type']]; ?>
                    <tr>
                        <td class="small text-nowrap"><?= e(fmt_date($m['created_at'])) ?></td>
                        <td><a href="?produit=<?= (int) $m['produit_id'] ?>"><?= e($m['nom']) ?></a></td>
                        <td><span class="pastille <?= $cls ?>"><?= $lib ?></span></td>
                        <td class="num fw-bold <?= $m['quantite'] < 0 ? 'text-danger' : 'text-success' ?>"><?= $m['quantite'] > 0 ? '+' : '' ?><?= e(fmt_qte($m['quantite'], $m['unite'])) ?></td>
                        <td class="num"><?= e(fmt_qte($m['stock_apres'], $m['unite'])) ?></td>
                        <td class="small"><span class="mono"><?= e($m['reference']) ?></span><?= $m['commentaire'] ? '<div class="text-secondary">' . e($m['commentaire']) . '</div>' : '' ?></td>
                        <td class="small"><?= e($m['prenom']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$mvts): ?><div class="vide"><i class="bi bi-arrow-left-right" aria-hidden="true"></i>Aucun mouvement.</div><?php endif; ?>
            </div>
        </section>
    </div>
</div>
<?php layout_fin(<<<'JS'
<script>
(() => {
    const champ = document.getElementById('cherche'), res = document.getElementById('resultats'), id = document.getElementById('produit_id'), info = document.getElementById('info-prod');
    let timer, liste = [];
    const fmt = (q, u) => u === 'piece' ? q : q.toLocaleString('fr-FR', { minimumFractionDigits: 3 }) + (u === 'kg' ? ' kg' : ' L');
    const choisir = (p) => { id.value = p.id; champ.value = p.nom; res.innerHTML = ''; info.innerHTML = 'Stock actuel : <strong>' + fmt(p.stock, p.unite) + '</strong>'; document.getElementById('quantite').focus(); };
    const chercher = async (q, auto) => {
        const r = await fetch('?chercher=' + encodeURIComponent(q), { headers: { Accept: 'application/json' } }).then(r => r.json());
        liste = r.produits || [];
        if (auto && liste.length === 1) { choisir(liste[0]); return; }
        res.innerHTML = liste.map((p, i) => `<button type="button" class="list-group-item list-group-item-action" data-i="${i}">${p.nom.replace(/</g, '&lt;')} <small class="text-secondary">${p.code_barre || ''}</small></button>`).join('')
            || (q.length > 1 ? '<div class="list-group-item text-secondary">Aucun produit</div>' : '');
    };
    champ.addEventListener('input', () => { id.value = 0; clearTimeout(timer); const q = champ.value.trim(); if (q.length >= 2 && !/^\d+$/.test(q)) timer = setTimeout(() => chercher(q, false), 200); });
    champ.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); const q = champ.value.trim(); if (q) chercher(q, true); } });
    res.addEventListener('click', (e) => { const b = e.target.closest('[data-i]'); if (b) choisir(liste[+b.dataset.i]); });
    const aides = { entree: ['Quantité reçue', "Nombre d'unités (ou kg) livrées."], ajustement: ['Correction (+ ou −)', 'Ex. −2 pour 2 articles cassés. Motif obligatoire.'], inventaire: ['Quantité comptée en rayon', "Le stock sera remplacé par ce nombre ; l'écart est tracé."] };
    document.querySelectorAll('[name=type]').forEach(r => r.addEventListener('change', () => { const [l, a] = aides[r.value]; document.getElementById('lbl-qte').textContent = l; document.getElementById('aide-qte').textContent = a; }));
    document.getElementById('f-mvt').addEventListener('submit', (e) => { if (id.value === '0') { e.preventDefault(); champ.focus(); info.innerHTML = '<span class="text-danger">Sélectionnez un produit.</span>'; } });
})();
</script>
JS);
