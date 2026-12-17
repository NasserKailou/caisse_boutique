<?php
/**
 * Pharmacie — catalogue des médicaments et consommables : DCI, forme, dosage,
 * liste (libre / I / II / stupéfiant), ordonnance requise, gestion par lot,
 * tarifs et groupe de taxe DGI. Le stock entre par les réceptions (lots) et
 * sort par la caisse certifiée ; la fiche montre les lots FEFO et les mouvements.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('pharmacie.catalogue');
$db = getDB();
$groupes = groupes_taxe();
$categories = $db->query("SELECT id, nom FROM categories WHERE module = 'pharmacie' AND actif = 1 ORDER BY nom")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    traiter_post(function () use ($db, $u, $id, $groupes) {
        $action = $_POST['action'] ?? '';
        if ($action === 'basculer') {
            $db->prepare("UPDATE produits SET actif = 1 - actif WHERE id = :id AND module = 'pharmacie'")->execute([':id' => $id]);
            return 'Statut du produit modifié.';
        }
        if ($action === 'ajuster') {
            // Inventaire d'un produit NON géré par lot (les lots se corrigent par retrait / réception)
            $st = $db->prepare("SELECT * FROM produits WHERE id = :id AND module = 'pharmacie'");
            $st->execute([':id' => $id]);
            $p = $st->fetch();
            if (!$p) throw new VenteException('Produit introuvable.');
            if ($p['gere_par_lot']) throw new VenteException('Produit géré par lot : passez par une réception ou un retrait de lot.');
            $compte = nombre_saisi($_POST['stock_compte'] ?? '');
            if ($compte < 0) throw new VenteException('Quantité invalide.');
            $ecart = $compte - (float) $p['stock'];
            if (abs($ecart) < 0.0005) return 'Stock inchangé.';
            mouvement_stock($id, 'inventaire', $ecart, 'INV', texte_ou_null($_POST['motif'] ?? 'Inventaire', 255), $u['id']);
            audit('inventaire', "{$p['nom']} : {$p['stock']} → $compte");
            return 'Stock corrigé (' . ($ecart > 0 ? '+' : '') . fmt_qte($ecart) . ').';
        }

        $nom = trim((string) ($_POST['nom'] ?? ''));
        if ($nom === '') throw new VenteException('Le nom commercial est obligatoire.');
        $pv = nombre_saisi($_POST['prix_vente'] ?? 0);
        if ($pv <= 0) throw new VenteException('Le prix de vente doit être supérieur à 0.');
        $grp = (string) ($_POST['groupe_taxe'] ?? '');
        if (!isset($groupes[$grp])) throw new VenteException('Groupe de taxe invalide.');
        $liste = array_key_exists($_POST['liste'] ?? '', LISTES_MEDICAMENT) ? $_POST['liste'] : 'libre';
        $code = preg_replace('/\s+/', '', (string) ($_POST['code_barre'] ?? '')) ?: null;
        if ($code && strlen($code) > 32) throw new VenteException('Code-barres trop long.');
        // Les listes I, II et stupéfiants exigent toujours une ordonnance
        $ordo = $liste !== 'libre' || isset($_POST['ordonnance_requise']) ? 1 : 0;
        $p = [':cb' => $code, ':nom' => mb_substr($nom, 0, 150), ':cat' => (int) ($_POST['categorie_id'] ?? 0) ?: null, ':g' => $grp,
              ':pa' => nombre_saisi($_POST['prix_achat'] ?? 0), ':pv' => $pv, ':al' => nombre_saisi($_POST['stock_alerte'] ?? 0),
              ':dci' => texte_ou_null($_POST['dci'] ?? null, 150), ':f' => texte_ou_null($_POST['forme'] ?? null, 60),
              ':d' => texte_ou_null($_POST['dosage'] ?? null, 60), ':c' => texte_ou_null($_POST['conditionnement'] ?? null, 60),
              ':lab' => texte_ou_null($_POST['laboratoire'] ?? null, 100), ':l' => $liste, ':o' => $ordo,
              ':lot' => isset($_POST['gere_par_lot']) ? 1 : 0, ':r' => isset($_POST['touche_rapide']) ? 1 : 0];
        try {
            if ($id) {
                $st = $db->prepare("SELECT gere_par_lot, stock FROM produits WHERE id = :id AND module = 'pharmacie'");
                $st->execute([':id' => $id]);
                $avant = $st->fetch();
                if (!$avant) throw new VenteException('Produit introuvable.');
                if ($avant['gere_par_lot'] && !$p[':lot'] && (float) $avant['stock'] > 0) {
                    throw new VenteException('Impossible d\'abandonner la gestion par lot tant que des lots sont en stock.');
                }
                $db->prepare('UPDATE produits SET code_barre = :cb, nom = :nom, categorie_id = :cat, groupe_taxe = :g, prix_achat = :pa, prix_vente = :pv,
                              stock_alerte = :al, dci = :dci, forme = :f, dosage = :d, conditionnement = :c, laboratoire = :lab, liste = :l,
                              ordonnance_requise = :o, gere_par_lot = :lot, touche_rapide = :r WHERE id = :id')->execute($p + [':id' => $id]);
            } else {
                $db->prepare("INSERT INTO produits (module, code_barre, nom, categorie_id, groupe_taxe, prix_achat, prix_vente, stock_alerte, dci, forme,
                              dosage, conditionnement, laboratoire, liste, ordonnance_requise, gere_par_lot, touche_rapide)
                              VALUES ('pharmacie', :cb, :nom, :cat, :g, :pa, :pv, :al, :dci, :f, :d, :c, :lab, :l, :o, :lot, :r)")->execute($p);
                $id = (int) $db->lastInsertId();
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') throw new VenteException('Ce code-barres est déjà utilisé par un autre produit.');
            throw $e;
        }
        audit('produit_pharmacie', $nom);
        $_GET['voir'] = $id;
        return 'Produit enregistré.';
    }, 'pharmacie/produits.php' . ($id ? '?voir=' . $id : ''));
}

// ---------------------------------------------------------------------
//  Fiche produit (lots + mouvements) ou liste
// ---------------------------------------------------------------------
$voir = (int) ($_GET['voir'] ?? 0);
$edit = null;
if ($voir || isset($_GET['nouveau'])) {
    if ($voir) {
        $st = $db->prepare("SELECT p.*, c.nom AS categorie FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id WHERE p.id = :id AND p.module = 'pharmacie'");
        $st->execute([':id' => $voir]);
        $edit = $st->fetch() ?: null;
        if (!$edit) { flash('Produit introuvable.', 'danger'); rediriger('pharmacie/produits.php'); }
    }
}

$q = trim((string) ($_GET['q'] ?? ''));
$filtre = $_GET['filtre'] ?? '';
$where = ["p.module = 'pharmacie'"];
$par = [];
if ($q !== '') { $where[] = '(p.nom LIKE :q1 OR p.dci LIKE :q2 OR p.code_barre = :c)'; $par[':q1'] = $par[':q2'] = "%$q%"; $par[':c'] = $q; }
if (!empty($_GET['categorie'])) { $where[] = 'p.categorie_id = :cat'; $par[':cat'] = (int) $_GET['categorie']; }
if ($filtre === 'alerte') $where[] = 'p.actif = 1 AND p.stock <= p.stock_alerte';
if ($filtre === 'ordonnance') $where[] = 'p.ordonnance_requise = 1';
if ($filtre === 'inactifs') $where[] = 'p.actif = 0';
$st = $db->prepare('SELECT p.*, c.nom AS categorie,
                           (SELECT MIN(l.date_peremption) FROM lots l WHERE l.produit_id = p.id AND l.quantite > 0) AS prochaine_peremption
                    FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id WHERE ' . implode(' AND ', $where) . ' ORDER BY p.nom');
$st->execute($par);
$produits = $st->fetchAll();
$alerteJ = (int) param('pharma_alerte_jours', '90');

layout_debut('Médicaments', 'pharmacie/produits.php',
    '<a class="btn btn-primary" href="?nouveau=1"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nouveau produit</a>');

if ($edit || isset($_GET['nouveau'])):
    $lots = $edit ? $db->prepare('SELECT l.*, r.numero AS reception, DATEDIFF(l.date_peremption, CURDATE()) AS jours FROM lots l
                                  LEFT JOIN receptions r ON r.id = l.reception_id WHERE l.produit_id = :p ORDER BY l.quantite > 0 DESC, l.date_peremption') : null;
    if ($lots) { $lots->execute([':p' => $edit['id']]); $lots = $lots->fetchAll(); }
    $mvts = [];
    if ($edit) {
        $m = $db->prepare('SELECT m.*, l.numero_lot, CONCAT(u.prenom, " ", u.nom) AS agent FROM mouvements_stock m LEFT JOIN lots l ON l.id = m.lot_id
                           LEFT JOIN utilisateurs u ON u.id = m.utilisateur_id WHERE m.produit_id = :p ORDER BY m.id DESC LIMIT 25');
        $m->execute([':p' => $edit['id']]);
        $mvts = $m->fetchAll();
    }
?>
<p><a href="<?= e(url('pharmacie/produits.php')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Retour au catalogue</a></p>
<div class="row g-4">
<div class="col-xl-6">
    <form method="post" class="carte" aria-labelledby="t-fiche">
        <?= csrf_field() ?><input type="hidden" name="action" value="enregistrer"><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-fiche"><?= $edit ? e(designation_medicament($edit)) : 'Nouveau produit de pharmacie' ?></h2>
            <?php if ($edit && !$edit['actif']): ?><span class="ms-auto pastille pastille-neutre">Inactif</span><?php endif; ?></div>
        <div class="carte-corps row g-2">
            <div class="col-md-7"><label class="form-label" for="nom">Nom commercial</label><input class="form-control" id="nom" name="nom" maxlength="150" required value="<?= e($edit['nom'] ?? '') ?>"></div>
            <div class="col-md-5"><label class="form-label" for="cb">Code-barres</label><input class="form-control" id="cb" name="code_barre" maxlength="32" value="<?= e($edit['code_barre'] ?? '') ?>"></div>
            <div class="col-md-6"><label class="form-label" for="dci">DCI</label><input class="form-control" id="dci" name="dci" maxlength="150" value="<?= e($edit['dci'] ?? '') ?>" placeholder="Paracétamol…"></div>
            <div class="col-md-3"><label class="form-label" for="forme">Forme</label><input class="form-control" id="forme" name="forme" maxlength="60" list="formes" value="<?= e($edit['forme'] ?? '') ?>"></div>
            <datalist id="formes"><?php foreach (FORMES_MEDICAMENT as $f): ?><option value="<?= e($f) ?>"><?php endforeach; ?></datalist>
            <div class="col-md-3"><label class="form-label" for="dos">Dosage</label><input class="form-control" id="dos" name="dosage" maxlength="60" value="<?= e($edit['dosage'] ?? '') ?>" placeholder="500 mg"></div>
            <div class="col-md-6"><label class="form-label" for="cond">Conditionnement</label><input class="form-control" id="cond" name="conditionnement" maxlength="60" value="<?= e($edit['conditionnement'] ?? '') ?>" placeholder="Boîte de 20"></div>
            <div class="col-md-6"><label class="form-label" for="lab">Laboratoire</label><input class="form-control" id="lab" name="laboratoire" maxlength="100" value="<?= e($edit['laboratoire'] ?? '') ?>"></div>
            <div class="col-md-6"><label class="form-label" for="cat">Catégorie</label><select class="form-select" id="cat" name="categorie_id"><option value="">—</option>
                <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) ($edit['categorie_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-6"><label class="form-label" for="liste">Réglementation</label><select class="form-select" id="liste" name="liste">
                <?php foreach (LISTES_MEDICAMENT as $k => $l): ?><option value="<?= $k ?>" <?= ($edit['liste'] ?? 'libre') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label" for="pa">Prix d'achat</label><input class="form-control" id="pa" name="prix_achat" inputmode="decimal" value="<?= e($edit['prix_achat'] ?? '0') ?>"></div>
            <div class="col-md-4"><label class="form-label" for="pv">Prix de vente TTC</label><input class="form-control" id="pv" name="prix_vente" inputmode="decimal" required value="<?= e($edit['prix_vente'] ?? '') ?>"></div>
            <div class="col-md-4"><label class="form-label" for="al">Seuil d'alerte</label><input class="form-control" id="al" name="stock_alerte" inputmode="decimal" value="<?= e($edit['stock_alerte'] ?? '10') ?>"></div>
            <div class="col-12"><label class="form-label" for="g">Groupe de taxe DGI</label><select class="form-select" id="g" name="groupe_taxe">
                <?php foreach ($groupes as $c => $g): ?><option value="<?= e($c) ?>" <?= ($edit['groupe_taxe'] ?? 'A') === $c ? 'selected' : '' ?>><?= e($c . ' — ' . $g['libelle'] . ' (' . fmt_taux($g['taux']) . ')') ?></option><?php endforeach; ?></select>
                <div class="form-text">Les médicaments sont en principe exonérés (A) ; la parapharmacie relève du taux normal (B).</div></div>
            <div class="col-12 d-flex flex-wrap gap-3 mt-2">
                <div class="form-check"><input class="form-check-input" type="checkbox" id="lot" name="gere_par_lot" <?= ($edit['gere_par_lot'] ?? 1) ? 'checked' : '' ?>><label class="form-check-label" for="lot">Géré par lot (n° + péremption, sortie FEFO)</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="ordo" name="ordonnance_requise" <?= !empty($edit['ordonnance_requise']) ? 'checked' : '' ?>><label class="form-check-label" for="ordo">Ordonnance requise</label></div>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="rap" name="touche_rapide" <?= !empty($edit['touche_rapide']) ? 'checked' : '' ?>><label class="form-check-label" for="rap">Touche rapide en caisse</label></div>
            </div>
            <div class="col-12 mt-3"><button class="btn btn-primary">Enregistrer</button></div>
        </div>
    </form>
    <?php if ($edit): ?>
    <form method="post" class="mt-2"><?= csrf_field() ?><input type="hidden" name="action" value="basculer"><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>">
        <button class="btn btn-sm <?= $edit['actif'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"><?= $edit['actif'] ? 'Retirer de la vente' : 'Remettre en vente' ?></button></form>
    <?php endif; ?>
</div>
<?php if ($edit): ?>
<div class="col-xl-6">
    <section class="carte mb-4">
        <div class="carte-tete"><h2>Stock : <?= e(fmt_qte($edit['stock'])) ?></h2>
            <?php if ((float) $edit['stock'] <= (float) $edit['stock_alerte']): ?><span class="ms-auto pastille pastille-ko">Sous le seuil</span><?php endif; ?></div>
        <?php if ($edit['gere_par_lot']): ?>
            <table class="table table-sm mb-0"><thead><tr><th>Lot</th><th>Péremption</th><th class="num">Restant</th><th class="num">Initial</th><th>Réception</th></tr></thead><tbody>
            <?php foreach ($lots as $l): ?>
                <tr class="<?= (float) $l['quantite'] > 0 ? '' : 'text-secondary' ?>"><td class="font-monospace"><?= e($l['numero_lot']) ?></td>
                    <td><?= e(fmt_date($l['date_peremption'], false)) ?> <?= (float) $l['quantite'] > 0 ? pastille_peremption((int) $l['jours']) : '' ?></td>
                    <td class="num fw-semibold"><?= e(fmt_qte($l['quantite'])) ?></td><td class="num"><?= e(fmt_qte($l['quantite_initiale'])) ?></td><td class="small"><?= e($l['reception'] ?? '') ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$lots): ?><tr><td colspan="5" class="text-secondary">Aucun lot reçu. <a href="<?= e(url('pharmacie/receptions.php?nouveau=1')) ?>">Saisir une réception</a></td></tr><?php endif; ?>
            </tbody></table>
        <?php else: ?>
            <form method="post" class="carte-corps row g-2 align-items-end">
                <?= csrf_field() ?><input type="hidden" name="action" value="ajuster"><input type="hidden" name="id" value="<?= (int) $edit['id'] ?>">
                <div class="col-sm-4"><label class="form-label" for="sc">Stock compté</label><input class="form-control" id="sc" name="stock_compte" inputmode="decimal" required></div>
                <div class="col-sm-5"><label class="form-label" for="mo">Motif</label><input class="form-control" id="mo" name="motif" maxlength="255" value="Inventaire"></div>
                <div class="col-sm-3"><button class="btn btn-outline-primary w-100">Corriger</button></div>
            </form>
        <?php endif; ?>
    </section>
    <section class="carte"><div class="carte-tete"><h2>Derniers mouvements</h2></div>
        <table class="table table-sm mb-0"><thead><tr><th>Date</th><th>Type</th><th class="num">Qté</th><th class="num">Après</th><th>Réf.</th><th>Lot</th></tr></thead><tbody>
        <?php foreach ($mvts as $m): ?>
            <tr><td class="small"><?= e(fmt_date($m['created_at'])) ?></td><td><?= e(ucfirst($m['type'])) ?></td>
                <td class="num <?= $m['quantite'] < 0 ? 'text-danger' : 'text-success' ?>"><?= ($m['quantite'] > 0 ? '+' : '') . e(fmt_qte($m['quantite'])) ?></td>
                <td class="num"><?= e(fmt_qte($m['stock_apres'])) ?></td><td class="small"><?= e($m['reference'] ?? '') ?></td><td class="small font-monospace"><?= e($m['numero_lot'] ?? '') ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$mvts): ?><tr><td colspan="6" class="text-secondary">Aucun mouvement.</td></tr><?php endif; ?>
        </tbody></table></section>
</div>
<?php endif; ?>
</div>
<?php else: ?>
<form class="d-flex flex-wrap gap-2 mb-3" method="get" role="search">
    <label class="visually-hidden" for="q">Rechercher</label>
    <input class="form-control" style="max-width:320px" type="search" id="q" name="q" value="<?= e($q) ?>" placeholder="Nom, DCI ou code-barres">
    <select class="form-select" style="max-width:220px" name="filtre" aria-label="Filtre">
        <option value="">Tous les produits</option><option value="alerte" <?= $filtre === 'alerte' ? 'selected' : '' ?>>Sous le seuil d'alerte</option>
        <option value="ordonnance" <?= $filtre === 'ordonnance' ? 'selected' : '' ?>>Sur ordonnance</option><option value="inactifs" <?= $filtre === 'inactifs' ? 'selected' : '' ?>>Retirés de la vente</option>
    </select>
    <button class="btn btn-outline-primary">Filtrer</button>
</form>
<section class="carte">
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Produit</th><th>DCI</th><th>Régl.</th><th class="num">Prix TTC</th><th>Taxe</th><th class="num">Stock</th><th>Péremption</th></tr></thead>
        <tbody><?php foreach ($produits as $p): $jours = $p['prochaine_peremption'] ? (int) ((strtotime($p['prochaine_peremption']) - strtotime('today')) / 86400) : null; ?>
            <tr class="<?= $p['actif'] ? '' : 'text-secondary' ?>">
                <td><a class="fw-semibold" href="?voir=<?= (int) $p['id'] ?>"><?= e(designation_medicament($p)) ?></a>
                    <div class="small text-secondary"><?= e(trim(($p['conditionnement'] ?? '') . ' · ' . ($p['categorie'] ?? ''), ' ·')) ?></div></td>
                <td class="small"><?= e($p['dci'] ?? '') ?></td>
                <td><?= $p['ordonnance_requise'] ? '<span class="badge-ordo" title="Ordonnance requise">Rx</span> ' : '' ?><span class="small"><?= e(LISTES_MEDICAMENT[$p['liste']]) ?></span></td>
                <td class="num"><?= money($p['prix_vente'], false) ?></td><td><span class="badge text-bg-light"><?= e($p['groupe_taxe']) ?></span></td>
                <td class="num <?= (float) $p['stock'] <= (float) $p['stock_alerte'] ? 'text-danger fw-bold' : '' ?>"><?= e(fmt_qte($p['stock'])) ?></td>
                <td><?= $jours !== null ? pastille_peremption($jours) : '<span class="text-secondary">—</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$produits): ?><tr><td colspan="7"><div class="vide py-4">Aucun produit.</div></td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php endif;
layout_fin();
