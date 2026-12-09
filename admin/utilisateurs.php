<?php
/**
 * Utilisateurs : deux profils seulement.
 *  - Administrateur : tout le paramétrage (identifiant + mot de passe).
 *  - Vendeur : caisse uniquement, connexion rapide par code PIN à 4 chiffres.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$moi = exiger_role('admin');
$db  = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $id     = (int) ($_POST['id'] ?? 0);
    $nom    = mb_substr(trim((string) ($_POST['nom'] ?? '')), 0, 100);
    $prenom = mb_substr(trim((string) ($_POST['prenom'] ?? '')), 0, 100);
    $login  = mb_strtolower(trim((string) ($_POST['username'] ?? '')));
    $role   = ($_POST['role'] ?? '') === 'admin' ? 'admin' : 'vendeur';
    $mdp    = (string) ($_POST['password'] ?? '');
    $pin    = trim((string) ($_POST['pin'] ?? ''));
    $actif  = isset($_POST['actif']) ? 1 : 0;

    $erreurs = [];
    if ($nom === '' || $prenom === '')                         $erreurs[] = 'Nom et prénom obligatoires.';
    if (!preg_match('/^[a-z0-9._-]{3,50}$/', $login))          $erreurs[] = 'Identifiant : 3 à 50 caractères (lettres, chiffres, . _ -).';
    if ((!$id || $mdp !== '') && strlen($mdp) < 8)             $erreurs[] = 'Mot de passe : 8 caractères minimum.';
    if ($pin !== '' && !preg_match('/^\d{4}$/', $pin))         $erreurs[] = 'Le code PIN doit comporter exactement 4 chiffres.';
    if ($pin !== '' && in_array($pin, ['0000', '1111', '1234', '4321', '9999'], true) && !$id) {
        // autorisé (comptes de test) mais signalé
        flash('Code PIN très courant : pensez à le changer en production.', 'warning');
    }
    if (!$id && $role === 'vendeur' && $pin === '')            $erreurs[] = 'Un vendeur doit avoir un code PIN pour se connecter à la caisse.';
    if ($id === $moi['id'] && (!$actif || $role !== 'admin'))  $erreurs[] = 'Vous ne pouvez pas désactiver ni rétrograder votre propre compte.';
    if ($id && ($role !== 'admin' || !$actif)) {
        $st = $db->prepare("SELECT COUNT(*) FROM utilisateurs WHERE role = 'admin' AND actif = 1 AND id <> ?");
        $st->execute([$id]);
        $st2 = $db->prepare('SELECT role FROM utilisateurs WHERE id = ?');
        $st2->execute([$id]);
        if ($st2->fetchColumn() === 'admin' && (int) $st->fetchColumn() === 0) $erreurs[] = 'Il doit rester au moins un administrateur actif.';
    }

    if ($erreurs) {
        foreach ($erreurs as $er) flash($er, 'danger');
        rediriger('admin/utilisateurs.php?edit=' . $id);
    }
    try {
        if ($id) {
            $db->prepare('UPDATE utilisateurs SET nom = ?, prenom = ?, username = ?, role = ?, actif = ? WHERE id = ?')->execute([$nom, $prenom, $login, $role, $actif, $id]);
            if ($mdp !== '') $db->prepare('UPDATE utilisateurs SET password = ? WHERE id = ?')->execute([password_hash($mdp, PASSWORD_DEFAULT), $id]);
            if ($pin !== '') $db->prepare('UPDATE utilisateurs SET pin = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
            if (isset($_POST['retirer_pin'])) $db->prepare('UPDATE utilisateurs SET pin = NULL WHERE id = ?')->execute([$id]);
            audit('utilisateur_modif', "$login ($role)" . ($mdp !== '' ? ' + mot de passe' : '') . ($pin !== '' ? ' + PIN' : ''));
            flash("Compte « $login » mis à jour.");
        } else {
            $db->prepare('INSERT INTO utilisateurs (nom, prenom, username, password, pin, role, actif) VALUES (?, ?, ?, ?, ?, ?, ?)')
               ->execute([$nom, $prenom, $login, password_hash($mdp, PASSWORD_DEFAULT), $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : null, $role, $actif]);
            audit('utilisateur_creation', "$login ($role)");
            flash("Compte « $login » créé.");
        }
    } catch (PDOException $e) {
        flash('Cet identifiant est déjà utilisé.', 'danger');
        rediriger('admin/utilisateurs.php?edit=' . $id);
    }
    rediriger('admin/utilisateurs.php');
}

$edit = isset($_GET['edit']) ? (int) $_GET['edit'] : null;
$f = ['id' => 0, 'nom' => '', 'prenom' => '', 'username' => '', 'role' => 'vendeur', 'actif' => 1, 'pin' => null];
if ($edit) {
    $st = $db->prepare('SELECT * FROM utilisateurs WHERE id = ?');
    $st->execute([$edit]);
    $f = $st->fetch() ?: $f;
}
$users = $db->query("SELECT u.*, (SELECT COUNT(*) FROM ventes v WHERE v.vendeur_id = u.id AND DATE(v.created_at) = CURDATE()) ventes_jour
                     FROM utilisateurs u ORDER BY u.role, u.prenom")->fetchAll();

layout_debut('Utilisateurs', 'utilisateurs', '<a class="btn btn-primary" href="?edit=0"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Nouvel utilisateur</a>');
?>
<div class="row g-3">
    <div class="<?= $edit !== null ? 'col-xl-7' : 'col-12' ?>">
        <section class="carte">
            <div class="carte-tete"><h2><?= count($users) ?> compte(s)</h2></div>
            <div class="table-responsive"><table class="table table-hover align-middle">
                <thead><tr><th>Nom</th><th>Identifiant</th><th>Profil</th><th>Connexion caisse</th><th>Dernière connexion</th><th class="num">Ventes du jour</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($users as $x): ?>
                    <tr class="<?= $x['actif'] ? '' : 'text-secondary' ?>">
                        <td class="fw-semibold"><?= e($x['prenom'] . ' ' . $x['nom']) ?><?= $x['id'] == $moi['id'] ? ' <span class="pastille pastille-neutre">vous</span>' : '' ?></td>
                        <td class="mono"><?= e($x['username']) ?></td>
                        <td><?= $x['role'] === 'admin' ? '<span class="pastille pastille-attente">Administrateur</span>' : '<span class="pastille pastille-ok">Vendeur</span>' ?>
                            <?= $x['actif'] ? '' : '<span class="pastille pastille-ko">Désactivé</span>' ?></td>
                        <td><?= $x['pin'] ? '<i class="bi bi-grid-3x3-gap-fill text-success" aria-hidden="true"></i> PIN' : '<span class="text-secondary">mot de passe</span>' ?></td>
                        <td class="small"><?= e(fmt_date($x['derniere_connexion'])) ?></td>
                        <td class="num"><?= (int) $x['ventes_jour'] ?></td>
                        <td class="text-end"><a class="btn btn-sm btn-outline-secondary" href="?edit=<?= (int) $x['id'] ?>"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Modifier</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        </section>
    </div>

    <?php if ($edit !== null): ?>
    <div class="col-xl-5">
        <form method="post" class="carte" autocomplete="off">
            <div class="carte-tete"><h2><?= $f['id'] ? 'Modifier ' . e($f['username']) : 'Nouvel utilisateur' ?></h2><a class="ms-auto btn btn-sm btn-outline-secondary" href="?">Fermer</a></div>
            <div class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) $f['id'] ?>">
                <fieldset class="mb-3">
                    <legend class="form-label">Profil</legend>
                    <div class="row g-2">
                        <div class="col-6"><input type="radio" class="btn-check" name="role" id="r-vendeur" value="vendeur" <?= $f['role'] === 'vendeur' ? 'checked' : '' ?>>
                            <label class="btn btn-outline-primary w-100 py-3" for="r-vendeur"><i class="bi bi-display d-block fs-4" aria-hidden="true"></i>Vendeur<div class="small fw-normal">Caisse uniquement</div></label></div>
                        <div class="col-6"><input type="radio" class="btn-check" name="role" id="r-admin" value="admin" <?= $f['role'] === 'admin' ? 'checked' : '' ?>>
                            <label class="btn btn-outline-primary w-100 py-3" for="r-admin"><i class="bi bi-shield-lock d-block fs-4" aria-hidden="true"></i>Administrateur<div class="small fw-normal">Tout le paramétrage</div></label></div>
                    </div>
                </fieldset>
                <div class="row g-3">
                    <div class="col-6"><label class="form-label" for="prenom">Prénom</label><input class="form-control" id="prenom" name="prenom" required maxlength="100" value="<?= e($f['prenom']) ?>"></div>
                    <div class="col-6"><label class="form-label" for="nom">Nom</label><input class="form-control" id="nom" name="nom" required maxlength="100" value="<?= e($f['nom']) ?>"></div>
                    <div class="col-12"><label class="form-label" for="username">Identifiant</label><input class="form-control mono" id="username" name="username" required pattern="[a-zA-Z0-9._\-]{3,50}" value="<?= e($f['username']) ?>"></div>
                    <div class="col-12"><label class="form-label" for="password">Mot de passe <?= $f['id'] ? '<span class="fw-normal text-secondary">(laisser vide pour ne pas changer)</span>' : '' ?></label>
                        <input class="form-control" type="password" id="password" name="password" minlength="8" <?= $f['id'] ? '' : 'required' ?> autocomplete="new-password">
                        <div class="form-text">8 caractères minimum.</div></div>
                    <div class="col-12"><label class="form-label" for="pin">Code PIN caisse (4 chiffres) <?= $f['id'] && $f['pin'] ? '<span class="fw-normal text-secondary">— défini, laisser vide pour le conserver</span>' : '' ?></label>
                        <input class="form-control mono" id="pin" name="pin" inputmode="numeric" pattern="\d{4}" maxlength="4" autocomplete="off">
                        <div class="form-text">Le vendeur touche son nom puis tape ce code sur l'écran de connexion.</div>
                        <?php if ($f['id'] && $f['pin']): ?><div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="retirer_pin" id="retirer_pin"><label class="form-check-label small" for="retirer_pin">Retirer le code PIN</label></div><?php endif; ?></div>
                    <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="actif" name="actif" <?= $f['actif'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="actif">Compte actif</label></div></div>
                </div>
            </div>
            <div class="carte-tete border-top border-bottom-0 justify-content-end"><button class="btn btn-primary px-4"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button></div>
        </form>
    </div>
    <?php endif; ?>
</div>
<?php layout_fin();
