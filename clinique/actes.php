<?php
/**
 * Clinique — catalogue des actes (consultations, examens, soins) et tarifs :
 * tarif normal, tarif conventionné (tiers payant) et groupe de taxe DGI.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('admin');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'basculer') {
            $db->prepare('UPDATE actes SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            audit('acte_statut', "Acte #$id");
            return 'Statut de l\'acte modifié.';
        }
        $type = $_POST['type'] ?? '';
        if (!isset(TYPES_PRESTATION[$type])) throw new VenteException('Type d\'acte invalide.');
        $lib = trim((string) ($_POST['libelle'] ?? ''));
        if ($lib === '') throw new VenteException('Le libellé est obligatoire.');
        $prix = decimal_ou_null($_POST['prix'] ?? null);
        if ($prix === null || $prix < 0) throw new VenteException('Tarif normal invalide.');
        $prixAss = decimal_ou_null($_POST['prix_assure'] ?? null) ?? $prix;
        if ($prixAss < 0) throw new VenteException('Tarif conventionné invalide.');
        $taxe = (string) ($_POST['groupe_taxe'] ?? 'A');
        if (!isset(groupes_taxe()[$taxe])) throw new VenteException('Groupe de taxe inconnu.');
        $code = texte_ou_null($_POST['code'] ?? null, 20);
        $p = [':t' => $type, ':c' => $code, ':l' => mb_substr($lib, 0, 150), ':cat' => texte_ou_null($_POST['categorie'] ?? null, 60),
              ':p' => $prix, ':pa' => $prixAss, ':g' => $taxe];
        try {
            if ($id) {
                $db->prepare('UPDATE actes SET type = :t, code = :c, libelle = :l, categorie = :cat, prix = :p, prix_assure = :pa, groupe_taxe = :g WHERE id = :id')
                   ->execute($p + [':id' => $id]);
            } else {
                $db->prepare('INSERT INTO actes (type, code, libelle, categorie, prix, prix_assure, groupe_taxe) VALUES (:t, :c, :l, :cat, :p, :pa, :g)')->execute($p);
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') throw new VenteException('Ce code d\'acte est déjà utilisé.');
            throw $e;
        }
        audit($id ? 'acte_modifie' : 'acte_cree', $lib);
        return $id ? 'Acte modifié (les factures déjà émises ne changent pas).' : 'Acte ajouté au catalogue.';
    }, 'clinique/actes.php');
}

$edit = null;
if (isset($_GET['id'])) {
    $st = $db->prepare('SELECT * FROM actes WHERE id = :id');
    $st->execute([':id' => (int) $_GET['id']]);
    $edit = $st->fetch() ?: null;
}
$filtre = isset(TYPES_PRESTATION[$_GET['type'] ?? '']) ? $_GET['type'] : '';
$st = $db->prepare('SELECT a.*, (SELECT COUNT(*) FROM prestations p WHERE p.acte_id = a.id) AS utilisations FROM actes a'
                   . ($filtre ? ' WHERE a.type = :t' : '') . " ORDER BY FIELD(a.type, 'consultation', 'examen', 'soin'), a.categorie, a.libelle");
$st->execute($filtre ? [':t' => $filtre] : []);
$actes = $st->fetchAll();
$taxes = groupes_taxe();

layout_debut('Actes & tarifs', 'clinique/actes.php');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier l\'acte' : 'Nouvel acte' ?></h2></div>
        <div class="carte-corps">
            <div class="mb-2"><label class="form-label" for="type">Type</label><select class="form-select" id="type" name="type">
                <?php foreach (TYPES_PRESTATION as $k => $l): ?><option value="<?= $k ?>" <?= ($edit['type'] ?? '') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
            <div class="row g-2 mb-2">
                <div class="col-4"><label class="form-label" for="code">Code</label><input class="form-control" id="code" name="code" maxlength="20" value="<?= e($edit['code'] ?? '') ?>"></div>
                <div class="col-8"><label class="form-label" for="cat">Catégorie</label><input class="form-control" id="cat" name="categorie" maxlength="60" list="cats" value="<?= e($edit['categorie'] ?? '') ?>"
                    placeholder="Laboratoire, Imagerie…"></div>
            </div>
            <datalist id="cats"><?php foreach (array_unique(array_filter(array_column($actes, 'categorie'))) as $c): ?><option value="<?= e($c) ?>"><?php endforeach; ?></datalist>
            <div class="mb-2"><label class="form-label" for="lib">Libellé</label><input class="form-control" id="lib" name="libelle" maxlength="150" required value="<?= e($edit['libelle'] ?? '') ?>"></div>
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="prix">Tarif normal (<?= e(devise()) ?>)</label><input class="form-control" id="prix" name="prix" type="number" min="0" step="1" required value="<?= e($edit['prix'] ?? '') ?>"></div>
                <div class="col-6"><label class="form-label" for="pa">Tarif conventionné</label><input class="form-control" id="pa" name="prix_assure" type="number" min="0" step="1" value="<?= e($edit['prix_assure'] ?? '') ?>" placeholder="= normal"></div>
            </div>
            <div class="mb-3"><label class="form-label" for="tx">Groupe de taxe DGI</label><select class="form-select" id="tx" name="groupe_taxe">
                <?php foreach ($taxes as $c => $g): ?><option value="<?= e($c) ?>" <?= ($edit['groupe_taxe'] ?? 'A') === $c ? 'selected' : '' ?>><?= e($c . ' — ' . $g['libelle'] . ' (' . fmt_taux($g['taux']) . ')') ?></option><?php endforeach; ?></select>
                <div class="form-text">Les actes médicaux sont en général exonérés (A).</div></div>
            <button class="btn btn-primary"><?= $edit ? 'Enregistrer' : 'Ajouter' ?></button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('clinique/actes.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte">
        <div class="carte-tete"><h2>Catalogue (<?= count($actes) ?>)</h2>
            <div class="ms-auto btn-group btn-group-sm">
                <a class="btn btn-outline-secondary <?= !$filtre ? 'active' : '' ?>" href="?">Tous</a>
                <?php foreach (TYPES_PRESTATION as $k => $l): ?><a class="btn btn-outline-secondary <?= $filtre === $k ? 'active' : '' ?>" href="?type=<?= $k ?>"><?= e($l) ?></a><?php endforeach; ?>
            </div></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Acte</th><th>Type</th><th class="num">Normal</th><th class="num">Conventionné</th><th>Taxe</th><th class="num">Util.</th><th></th></tr></thead>
            <tbody><?php foreach ($actes as $a): ?>
                <tr class="<?= $a['actif'] ? '' : 'text-secondary' ?>">
                    <td><strong><?= e($a['libelle']) ?></strong><div class="small text-secondary"><?= e(trim(($a['code'] ?? '') . ' · ' . ($a['categorie'] ?? ''), ' ·')) ?></div></td>
                    <td><?= e(TYPES_PRESTATION[$a['type']]) ?></td>
                    <td class="num"><?= money($a['prix'], false) ?></td><td class="num"><?= money($a['prix_assure'], false) ?></td>
                    <td><span class="badge text-bg-light"><?= e($a['groupe_taxe']) ?></span></td><td class="num"><?= (int) $a['utilisations'] ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= (int) $a['id'] ?>" aria-label="Modifier <?= e($a['libelle']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="basculer"><input type="hidden" name="id" value="<?= (int) $a['id'] ?>">
                            <button class="btn btn-sm <?= $a['actif'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"><?= $a['actif'] ? 'Désactiver' : 'Activer' ?></button></form>
                    </td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </section>
</div>
</div>
<?php layout_fin();
