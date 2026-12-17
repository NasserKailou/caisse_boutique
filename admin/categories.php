<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
exiger_perm('admin');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $id  = (int) ($_POST['id'] ?? 0);
    $nom = mb_substr(trim((string) ($_POST['nom'] ?? '')), 0, 80);
    $mod = ($_POST['module'] ?? '') === 'pharmacie' ? 'pharmacie' : 'alimentation';
    $col = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($_POST['couleur'] ?? '')) ? $_POST['couleur'] : '#047857';
    try {
        if (($_POST['action'] ?? '') === 'supprimer') {
            $db->prepare('DELETE FROM categories WHERE id = ?')->execute([$id]);   // produits → catégorie NULL
            audit('categorie_suppression', "#$id");
            flash('Catégorie supprimée (ses produits sont conservés, sans catégorie).');
        } elseif ($nom === '') {
            flash('Le nom est obligatoire.', 'danger');
        } elseif ($id) {
            $db->prepare('UPDATE categories SET nom = ?, couleur = ? WHERE id = ?')->execute([$nom, $col, $id]);
            flash("Catégorie « $nom » modifiée.");
        } else {
            $db->prepare('INSERT INTO categories (nom, couleur, module) VALUES (?, ?, ?)')->execute([$nom, $col, $mod]);
            flash("Catégorie « $nom » créée.");
        }
    } catch (PDOException $e) {
        flash('Une catégorie porte déjà ce nom.', 'danger');
    }
    rediriger('admin/categories.php');
}

$cats = $db->query('SELECT c.*, COUNT(p.id) nb FROM categories c LEFT JOIN produits p ON p.categorie_id = c.id GROUP BY c.id ORDER BY c.module, c.nom')->fetchAll();
layout_debut('Catégories', 'categories');
?>
<div class="row g-3">
    <div class="col-lg-4">
        <form method="post" class="carte">
            <div class="carte-tete"><h2>Nouvelle catégorie</h2></div>
            <div class="carte-corps">
                <?= csrf_field() ?>
                <label class="form-label" for="nom">Nom</label>
                <input class="form-control mb-3" id="nom" name="nom" required maxlength="80" placeholder="ex. Surgelés">
                <label class="form-label" for="module">Module</label>
                <select class="form-select mb-3" id="module" name="module"><option value="alimentation">Alimentation</option><option value="pharmacie">Pharmacie</option></select>
                <label class="form-label" for="couleur">Couleur (repère visuel à la caisse)</label>
                <input type="color" class="form-control form-control-color mb-3" id="couleur" name="couleur" value="#047857">
                <button class="btn btn-primary w-100"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Ajouter</button>
            </div>
        </form>
    </div>
    <div class="col-lg-8">
        <section class="carte">
            <div class="carte-tete"><h2><?= count($cats) ?> catégorie(s)</h2></div>
            <table class="table align-middle">
                <thead><tr><th>Couleur</th><th>Module</th><th>Nom</th><th class="num">Produits</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($cats as $c): ?>
                    <tr>
                        <td><form method="post" id="f<?= (int) $c['id'] ?>"><?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"></form>
                            <input type="color" form="f<?= (int) $c['id'] ?>" class="form-control form-control-color" name="couleur" value="<?= e($c['couleur']) ?>" aria-label="Couleur de <?= e($c['nom']) ?>"></td>
                        <td><?= pastille_module($c['module']) ?></td>
                        <td><input form="f<?= (int) $c['id'] ?>" class="form-control" name="nom" value="<?= e($c['nom']) ?>" aria-label="Nom de la catégorie" required></td>
                        <td class="num"><a href="<?= e(url(($c['module'] === 'pharmacie' ? 'pharmacie/produits.php?categorie=' : 'admin/produits.php?categorie=') . $c['id'])) ?>"><?= (int) $c['nb'] ?></a></td>
                        <td class="text-end text-nowrap">
                            <button form="f<?= (int) $c['id'] ?>" class="btn btn-sm btn-outline-primary">Enregistrer</button>
                            <form method="post" class="d-inline" data-confirm="Supprimer la catégorie « <?= e($c['nom']) ?> » ?">
                                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="action" value="supprimer">
                                <button class="btn btn-sm btn-outline-danger btn-icon" aria-label="Supprimer <?= e($c['nom']) ?>"><i class="bi bi-trash3" aria-hidden="true"></i></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if (!$cats): ?><div class="vide"><i class="bi bi-tags" aria-hidden="true"></i>Aucune catégorie.</div><?php endif; ?>
        </section>
    </div>
</div>
<?php layout_fin();
