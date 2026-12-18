<?php
/**
 * Articles & services des factures clients : référence, désignation, unité, prix HT,
 * groupe de taxe et taxe spécifique par unité. Indépendant du stock de la caisse.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/facturation.php';
exiger_perm('facturation.factures');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'basculer') {
            $db->prepare('UPDATE articles SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            return 'Statut de l\'article modifié.';
        }
        enregistrer_article($_POST, $id ?: null);
        audit($id ? 'article_modifie' : 'article_cree', (string) ($_POST['designation'] ?? ''));
        return 'Article enregistré. Les factures déjà émises ne changent pas.';
    }, 'facturation/articles.php');
}

$edit = null;
if (isset($_GET['id'])) {
    $st = $db->prepare('SELECT * FROM articles WHERE id = :id');
    $st->execute([':id' => (int) $_GET['id']]);
    $edit = $st->fetch() ?: null;
}
$liste = articles_facturation(false);
$groupes = groupes_taxe();
$champ = fn(string $k, string $d = '') => e($edit[$k] ?? $d);

layout_debut('Articles & services', 'facturation/articles.php');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier l\'article' : 'Nouvel article / service' ?></h2></div>
        <div class="carte-corps">
            <div class="mb-2"><label class="form-label" for="des">Désignation *</label><input class="form-control" id="des" name="designation" maxlength="150" required value="<?= $champ('designation') ?>"></div>
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="ref">Référence</label><input class="form-control" id="ref" name="reference" maxlength="40" value="<?= $champ('reference') ?>"></div>
                <div class="col-6"><label class="form-label" for="unite">Unité</label><input class="form-control" id="unite" name="unite" list="unites" maxlength="20" value="<?= $champ('unite', 'unité') ?>">
                    <datalist id="unites"><?php foreach (UNITES_ARTICLE as $un): ?><option value="<?= e($un) ?>"><?php endforeach; ?></datalist></div>
            </div>
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="prix">Prix unitaire HT *</label><input class="form-control" id="prix" name="prix_ht" inputmode="decimal" required value="<?= $champ('prix_ht') ?>"></div>
                <div class="col-6"><label class="form-label" for="ts">Taxe spécifique / unité</label><input class="form-control" id="ts" name="taxe_specifique" inputmode="decimal" value="<?= $champ('taxe_specifique', '0') ?>"></div>
            </div>
            <div class="mb-3"><label class="form-label" for="groupe">Groupe de taxe</label><select class="form-select" id="groupe" name="groupe_taxe">
                <?php foreach ($groupes as $g): ?><option value="<?= e($g['code']) ?>" <?= ($edit['groupe_taxe'] ?? 'B') === $g['code'] ? 'selected' : '' ?>><?= e($g['code'] . ' — ' . $g['libelle'] . ' (' . fmt_taux($g['taux']) . ')') ?></option><?php endforeach; ?>
            </select></div>
            <button class="btn btn-primary">Enregistrer</button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('facturation/articles.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte"><div class="carte-tete"><h2>Catalogue (<?= count($liste) ?>)</h2></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Référence</th><th>Désignation</th><th>Unité</th><th class="num">Prix HT</th><th>Taxe</th><th class="num">Taxe spéc.</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($liste as $a): ?>
            <tr class="<?= $a['actif'] ? '' : 'text-secondary' ?>">
                <td class="mono small"><?= e($a['reference']) ?></td>
                <td><?= e($a['designation']) ?><?= $a['actif'] ? '' : ' <span class="pastille pastille-neutre">Inactif</span>' ?></td>
                <td><?= e($a['unite']) ?></td>
                <td class="num"><?= money($a['prix_ht'], false) ?></td>
                <td><?= e($a['groupe_taxe']) ?> <span class="small text-secondary"><?= e(fmt_taux($groupes[$a['groupe_taxe']]['taux'] ?? 0)) ?></span></td>
                <td class="num"><?= (float) $a['taxe_specifique'] > 0 ? money($a['taxe_specifique'], false) : '' ?></td>
                <td class="text-end text-nowrap">
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(url('facturation/articles.php?id=' . (int) $a['id'])) ?>">Modifier</a>
                    <?= form_post('', 'class="d-inline"') ?><input type="hidden" name="id" value="<?= (int) $a['id'] ?>"><input type="hidden" name="action" value="basculer">
                        <button class="btn btn-sm btn-outline-<?= $a['actif'] ? 'danger' : 'success' ?>"><?= $a['actif'] ? 'Désactiver' : 'Activer' ?></button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$liste): ?><tr><td colspan="7" class="text-center text-secondary py-4">Aucun article. Ajoutez vos prestations et fournitures courantes.</td></tr><?php endif; ?>
        </tbody>
    </table></div></section>
</div>
</div>
<?php layout_fin();
