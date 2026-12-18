<?php
/**
 * Utilisateurs et profils (voir includes/roles.php).
 * Le profil « super administrateur » (compte de l'éditeur) n'est proposé, et ses comptes ne sont
 * modifiables, que par un super administrateur.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';   // certif_production() : règle des PIN selon l'environnement
$moi = exiger_perm('admin');
$db  = getDB();
$estSuper = peut('superadmin');
$rolesProposes = $estSuper ? ROLES : array_diff_key(ROLES, ['superadmin' => 1]);
/** Un administrateur ne peut ni voir en modification ni modifier un compte du super administrateur. */
$roleDe = function (int $id) use ($db): ?string {
    $st = $db->prepare('SELECT role FROM utilisateurs WHERE id = ?');
    $st->execute([$id]);
    return $st->fetchColumn() ?: null;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $id     = (int) ($_POST['id'] ?? 0);
    $nom    = mb_substr(trim((string) ($_POST['nom'] ?? '')), 0, 100);
    $prenom = mb_substr(trim((string) ($_POST['prenom'] ?? '')), 0, 100);
    $login  = mb_strtolower(trim((string) ($_POST['username'] ?? '')));
    $role   = array_key_exists($_POST['role'] ?? '', $rolesProposes) ? $_POST['role'] : 'caissier';
    if ($id && !$estSuper && $roleDe($id) === 'superadmin') {
        flash('Ce compte appartient à l\'éditeur du logiciel : seul un super administrateur peut le modifier.', 'danger');
        rediriger('admin/utilisateurs.php');
    }
    $guichet = mb_substr(trim((string) ($_POST['guichet'] ?? '')), 0, 30) ?: null;
    $mdp    = (string) ($_POST['password'] ?? '');
    $pin    = trim((string) ($_POST['pin'] ?? ''));
    $actif  = isset($_POST['actif']) ? 1 : 0;

    $erreurs = [];
    if ($nom === '' || $prenom === '')                         $erreurs[] = 'Nom et prénom obligatoires.';
    if (!preg_match('/^[a-z0-9._-]{3,50}$/', $login))          $erreurs[] = 'Identifiant : 3 à 50 caractères (lettres, chiffres, . _ -).';
    if ((!$id || $mdp !== '') && ($m = probleme_mot_de_passe($mdp, $login)) !== null) $erreurs[] = $m;
    if ($pin !== '' && !preg_match('/^\d{4}$/', $pin))         $erreurs[] = 'Le code PIN doit comporter exactement 4 chiffres.';
    if ($pin !== '' && preg_match('/^\d{4}$/', $pin) && pin_faible($pin)) {
        // Environnement de TEST : autorisé (comptes de démonstration) mais signalé ; PRODUCTION : refusé
        if (certif_production()) $erreurs[] = 'Code PIN trop facile à deviner (chiffres répétés ou suite) : choisissez-en un autre.';
        else flash('Code PIN très facile à deviner : il sera refusé en production.', 'warning');
    }
    if (!$id && !role_admin($role) && $pin === '')             $erreurs[] = 'Un compte du personnel doit avoir un code PIN (connexion rapide « Personnel »).';
    if ($id === $moi['id'] && (!$actif || $role !== $moi['role']))  $erreurs[] = 'Vous ne pouvez pas désactiver ni rétrograder votre propre compte.';
    if ($id && (!role_admin($role) || !$actif)) {
        $st = $db->prepare("SELECT COUNT(*) FROM utilisateurs WHERE role IN ('admin', 'superadmin') AND actif = 1 AND id <> ?");
        $st->execute([$id]);
        if (role_admin((string) $roleDe($id)) && (int) $st->fetchColumn() === 0) $erreurs[] = 'Il doit rester au moins un administrateur actif.';
    }

    if ($erreurs) {
        foreach ($erreurs as $er) flash($er, 'danger');
        rediriger('admin/utilisateurs.php?edit=' . $id);
    }
    try {
        if ($id) {
            $db->prepare('UPDATE utilisateurs SET nom = ?, prenom = ?, username = ?, role = ?, guichet = ?, actif = ? WHERE id = ?')->execute([$nom, $prenom, $login, $role, $guichet, $actif, $id]);
            if ($mdp !== '') $db->prepare('UPDATE utilisateurs SET password = ? WHERE id = ?')->execute([password_hash($mdp, PASSWORD_DEFAULT), $id]);
            if ($pin !== '') $db->prepare('UPDATE utilisateurs SET pin = ? WHERE id = ?')->execute([password_hash($pin, PASSWORD_DEFAULT), $id]);
            if (isset($_POST['retirer_pin'])) $db->prepare('UPDATE utilisateurs SET pin = NULL WHERE id = ?')->execute([$id]);
            audit('utilisateur_modif', "$login ($role)" . ($mdp !== '' ? ' + mot de passe' : '') . ($pin !== '' ? ' + PIN' : ''));
            flash("Compte « $login » mis à jour.");
        } else {
            $db->prepare('INSERT INTO utilisateurs (nom, prenom, username, password, pin, role, guichet, actif) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
               ->execute([$nom, $prenom, $login, password_hash($mdp, PASSWORD_DEFAULT), $pin !== '' ? password_hash($pin, PASSWORD_DEFAULT) : null, $role, $guichet, $actif]);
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
$f = ['id' => 0, 'nom' => '', 'prenom' => '', 'username' => '', 'role' => 'caissier', 'guichet' => null, 'actif' => 1, 'pin' => null];
if ($edit) {
    $st = $db->prepare('SELECT * FROM utilisateurs WHERE id = ?');
    $st->execute([$edit]);
    $f = $st->fetch() ?: $f;
    if ($f['role'] === 'superadmin' && !$estSuper) {
        flash('Ce compte appartient à l\'éditeur du logiciel : seul un super administrateur peut le modifier.', 'warning');
        rediriger('admin/utilisateurs.php');
    }
}
$users = $db->query("SELECT u.*, (SELECT COUNT(*) FROM ventes v WHERE v.vendeur_id = u.id AND DATE(v.created_at) = CURDATE()) ventes_jour
                     FROM utilisateurs u ORDER BY FIELD(u.role, 'superadmin', 'admin', 'caissier', 'vendeur', 'pharmacien', 'accueil', 'medecin', 'infirmier', 'laborantin'), u.prenom")->fetchAll();

layout_debut('Utilisateurs', 'utilisateurs', '<a class="btn btn-primary" href="?edit=0"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Nouvel utilisateur</a>');
?>
<div class="row g-3">
    <div class="<?= $edit !== null ? 'col-xl-7' : 'col-12' ?>">
        <section class="carte">
            <div class="carte-tete"><h2><?= count($users) ?> compte(s)</h2></div>
            <div class="table-responsive"><table class="table table-hover align-middle">
                <thead><tr><th>Nom</th><th>Identifiant</th><th>Profil</th><th>Connexion</th><th>Dernière connexion</th><th class="num">Ventes du jour</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($users as $x): ?>
                    <tr class="<?= $x['actif'] ? '' : 'text-secondary' ?>">
                        <td class="fw-semibold"><?= e($x['prenom'] . ' ' . $x['nom']) ?><?= $x['id'] == $moi['id'] ? ' <span class="pastille pastille-neutre">vous</span>' : '' ?></td>
                        <td class="mono"><?= e($x['username']) ?></td>
                        <td><span class="pastille <?= role_admin($x['role']) ? 'pastille-attente' : 'pastille-ok' ?>"><?= e(role_libelle($x['role'])) ?></span><?= $x['guichet'] ? ' <span class="small text-secondary">' . e($x['guichet']) . '</span>' : '' ?>
                            <?= $x['actif'] ? '' : '<span class="pastille pastille-ko">Désactivé</span>' ?></td>
                        <td><?= $x['pin'] ? '<i class="bi bi-grid-3x3-gap-fill text-success" aria-hidden="true"></i> PIN' : '<span class="text-secondary">mot de passe</span>' ?></td>
                        <td class="small"><?= e(fmt_date($x['derniere_connexion'])) ?></td>
                        <td class="num"><?= (int) $x['ventes_jour'] ?></td>
                        <td class="text-end"><?php if ($x['role'] === 'superadmin' && !$estSuper): ?><span class="small text-secondary">Compte de l'éditeur</span><?php else: ?><a class="btn btn-sm btn-outline-secondary" href="?edit=<?= (int) $x['id'] ?>"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Modifier</a><?php endif; ?></td>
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
                <div class="row g-2 mb-3">
                    <div class="col-7"><label class="form-label" for="role">Profil</label>
                        <select class="form-select" id="role" name="role">
                            <?php foreach ($rolesProposes as $r => $lib): ?><option value="<?= $r ?>" <?= $f['role'] === $r ? 'selected' : '' ?>><?= e($lib) ?></option><?php endforeach; ?>
                        </select>
                        <div class="form-text">Les droits de chaque profil sont décrits dans la documentation (rôles et permissions).</div></div>
                    <div class="col-5"><label class="form-label" for="guichet">Guichet / poste</label>
                        <input class="form-control" id="guichet" name="guichet" maxlength="30" value="<?= e($f['guichet'] ?? '') ?>" placeholder="Comptoir 1…">
                        <div class="form-text">Affiché sur l'écran d'appel.</div></div>
                </div>
                <div class="row g-3">
                    <div class="col-6"><label class="form-label" for="prenom">Prénom</label><input class="form-control" id="prenom" name="prenom" required maxlength="100" value="<?= e($f['prenom']) ?>"></div>
                    <div class="col-6"><label class="form-label" for="nom">Nom</label><input class="form-control" id="nom" name="nom" required maxlength="100" value="<?= e($f['nom']) ?>"></div>
                    <div class="col-12"><label class="form-label" for="username">Identifiant</label><input class="form-control mono" id="username" name="username" required pattern="[a-zA-Z0-9._\-]{3,50}" value="<?= e($f['username']) ?>"></div>
                    <div class="col-12"><label class="form-label" for="password">Mot de passe <?= $f['id'] ? '<span class="fw-normal text-secondary">(laisser vide pour ne pas changer)</span>' : '' ?></label>
                        <input class="form-control" type="password" id="password" name="password" minlength="8" maxlength="72" <?= $f['id'] ? '' : 'required' ?> autocomplete="new-password" aria-describedby="aide-mdp">
                        <div class="form-text" id="aide-mdp">8 caractères minimum, au moins une lettre et un chiffre, sans l'identifiant.</div>
                        <div class="form-text">8 caractères minimum.</div></div>
                    <div class="col-12"><label class="form-label" for="pin">Code PIN (4 chiffres) <?= $f['id'] && $f['pin'] ? '<span class="fw-normal text-secondary">— défini, laisser vide pour le conserver</span>' : '' ?></label>
                        <input class="form-control mono" id="pin" name="pin" inputmode="numeric" pattern="\d{4}" maxlength="4" autocomplete="off">
                        <div class="form-text">Connexion rapide : la personne touche son nom (onglet « Personnel ») puis tape ce code.</div>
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
