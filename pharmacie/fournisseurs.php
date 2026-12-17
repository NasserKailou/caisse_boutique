<?php
/**
 * Pharmacie — fournisseurs (grossistes, laboratoires) et volume des réceptions.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('pharmacie.stock');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'basculer') {
            $db->prepare('UPDATE fournisseurs SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            return 'Statut du fournisseur modifié.';
        }
        $nom = trim((string) ($_POST['nom'] ?? ''));
        if ($nom === '') throw new VenteException('Le nom est obligatoire.');
        $p = [':n' => mb_substr($nom, 0, 150), ':t' => texte_ou_null($_POST['telephone'] ?? null, 30),
              ':a' => texte_ou_null($_POST['adresse'] ?? null, 255), ':nif' => texte_ou_null($_POST['nif'] ?? null, 30)];
        if ($id) {
            $db->prepare('UPDATE fournisseurs SET nom = :n, telephone = :t, adresse = :a, nif = :nif WHERE id = :id')->execute($p + [':id' => $id]);
        } else {
            $db->prepare('INSERT INTO fournisseurs (nom, telephone, adresse, nif) VALUES (:n, :t, :a, :nif)')->execute($p);
        }
        audit($id ? 'fournisseur_modifie' : 'fournisseur_cree', $nom);
        return 'Fournisseur enregistré.';
    }, 'pharmacie/fournisseurs.php');
}

$edit = null;
if (isset($_GET['id'])) {
    $st = $db->prepare('SELECT * FROM fournisseurs WHERE id = :id');
    $st->execute([':id' => (int) $_GET['id']]);
    $edit = $st->fetch() ?: null;
}
$liste = $db->query('SELECT f.*, COUNT(r.id) AS receptions, COALESCE(SUM(r.montant), 0) AS montant, MAX(r.created_at) AS derniere
                     FROM fournisseurs f LEFT JOIN receptions r ON r.fournisseur_id = f.id GROUP BY f.id ORDER BY f.actif DESC, f.nom')->fetchAll();

layout_debut('Fournisseurs', 'pharmacie/fournisseurs.php');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier le fournisseur' : 'Nouveau fournisseur' ?></h2></div>
        <div class="carte-corps">
            <div class="mb-2"><label class="form-label" for="nom">Raison sociale</label><input class="form-control" id="nom" name="nom" maxlength="150" required value="<?= e($edit['nom'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="tel">Téléphone</label><input class="form-control" id="tel" name="telephone" maxlength="30" value="<?= e($edit['telephone'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="adr">Adresse</label><input class="form-control" id="adr" name="adresse" maxlength="255" value="<?= e($edit['adresse'] ?? '') ?>"></div>
            <div class="mb-3"><label class="form-label" for="nif">NIF</label><input class="form-control" id="nif" name="nif" maxlength="30" value="<?= e($edit['nif'] ?? '') ?>"></div>
            <button class="btn btn-primary">Enregistrer</button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('pharmacie/fournisseurs.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte"><div class="carte-tete"><h2>Fournisseurs (<?= count($liste) ?>)</h2></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Fournisseur</th><th>Contact</th><th>NIF</th><th class="num">Réceptions</th><th class="num">Montant</th><th></th></tr></thead>
            <tbody><?php foreach ($liste as $f): ?>
                <tr class="<?= $f['actif'] ? '' : 'text-secondary' ?>">
                    <td><strong><?= e($f['nom']) ?></strong><?= $f['actif'] ? '' : ' <span class="pastille pastille-neutre">Inactif</span>' ?>
                        <?= $f['derniere'] ? '<div class="small text-secondary">Dernière livraison : ' . e(fmt_date($f['derniere'], false)) . '</div>' : '' ?></td>
                    <td class="small"><?= e($f['telephone'] ?? '') ?><br><?= e($f['adresse'] ?? '') ?></td>
                    <td><?= e($f['nif'] ?? '') ?></td><td class="num"><?= (int) $f['receptions'] ?></td><td class="num"><?= money($f['montant'], false) ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= (int) $f['id'] ?>" aria-label="Modifier <?= e($f['nom']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="basculer"><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                            <button class="btn btn-sm <?= $f['actif'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"><?= $f['actif'] ? 'Désactiver' : 'Réactiver' ?></button></form>
                    </td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </section>
</div>
</div>
<?php layout_fin();
