<?php
/**
 * Connexion.
 *  - Onglet « Caisse » : le vendeur touche son nom puis tape son code PIN (rapide, tactile).
 *  - Onglet « Administration » : identifiant + mot de passe.
 */
require_once __DIR__ . '/../includes/bootstrap.php';

if ($u = utilisateur()) {
    rediriger(page_accueil($u['role']));
}

$db     = getDB();
$erreur = '';
$onglet = $_POST['mode'] ?? ($_GET['mode'] ?? 'pin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    // Compte visé (pour le blocage par compte en plus du blocage par poste)
    if ($onglet === 'pin') {
        $st = $db->prepare('SELECT username FROM utilisateurs WHERE id = :id');
        $st->execute([':id' => (int) ($_POST['uid'] ?? 0)]);
        $vise = (string) ($st->fetchColumn() ?: '#' . (int) ($_POST['uid'] ?? 0));
    } else {
        $vise = mb_substr(trim((string) ($_POST['username'] ?? '')), 0, 50);
    }
    if (trop_de_tentatives($vise)) {
        audit('connexion_bloquee', $vise);
        $erreur = 'Trop de tentatives. Patientez 15 minutes ou contactez l\'administrateur.';
    } elseif ($onglet === 'pin') {
        $id  = (int) ($_POST['uid'] ?? 0);
        $pin = (string) ($_POST['pin'] ?? '');
        $st  = $db->prepare('SELECT * FROM utilisateurs WHERE id = :id AND actif = 1 AND pin IS NOT NULL');
        $st->execute([':id' => $id]);
        $user = $st->fetch();
        if (!$user) verification_factice($pin);
        if ($user && preg_match('/^\d{4,6}$/', $pin) && password_verify($pin, $user['pin'])) {
            connecter($user);
            rediriger_apres_login($user['role']);
        }
        enregistrer_echec($user['username'] ?? "#$id");
        $erreur = 'Code PIN incorrect.';
    } else {
        $login = trim((string) ($_POST['username'] ?? ''));
        $mdp   = (string) ($_POST['password'] ?? '');
        $st    = $db->prepare('SELECT * FROM utilisateurs WHERE username = :u AND actif = 1');
        $st->execute([':u' => $login]);
        $user = $st->fetch();
        if (!$user) verification_factice($mdp);
        if ($user && password_verify($mdp, $user['password'])) {
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                $db->prepare('UPDATE utilisateurs SET password = :h WHERE id = :id')
                   ->execute([':h' => password_hash($mdp, PASSWORD_DEFAULT), ':id' => $user['id']]);
            }
            connecter($user);
            rediriger_apres_login($user['role']);
        }
        enregistrer_echec($login);
        $erreur = 'Identifiant ou mot de passe incorrect.';
    }
}

// Connexion rapide par PIN : tout le personnel sauf l'administrateur
$caissiers = $db->query("SELECT id, prenom, nom, role FROM utilisateurs WHERE actif = 1 AND role NOT IN ('admin', 'superadmin') AND pin IS NOT NULL
                         ORDER BY FIELD(role, 'caissier', 'vendeur', 'pharmacien', 'accueil', 'medecin', 'infirmier', 'laborantin'), prenom")->fetchAll();
$logo = logo_url();
$nomBoutique = param('boutique_nom', APP_NOM);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Connexion — <?= e($nomBoutique) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
<?= theme_css() ?>
</head>
<body class="page-centree">
<main class="login-box">
    <div class="login-tete">
        <div class="logo"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><i class="bi bi-basket2-fill" aria-hidden="true"></i><?php endif; ?></div>
        <h1><?= e($nomBoutique) ?></h1>
        <div class="text-secondary small"><?= e(APP_NOM) ?> · <?= e(implode(' · ', array_map(fn($m) => MODULES[$m][0], modules_actifs()))) ?></div>
    </div>

    <div class="login-onglets" role="tablist">
        <button type="button" role="tab" id="t-pin" aria-controls="p-pin" aria-selected="<?= $onglet === 'pin' ? 'true' : 'false' ?>"><i class="bi bi-grid-3x3-gap-fill me-1" aria-hidden="true"></i>Personnel</button>
        <button type="button" role="tab" id="t-mdp" aria-controls="p-mdp" aria-selected="<?= $onglet !== 'pin' ? 'true' : 'false' ?>"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Administration</button>
    </div>

    <div class="login-corps">
        <?= afficher_flash() ?>
        <?php if ($erreur): ?>
            <div class="alert alert-danger d-flex gap-2 align-items-center" role="alert"><i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i><?= e($erreur) ?></div>
        <?php endif; ?>

        <!-- Connexion caissier par PIN -->
        <section id="p-pin" role="tabpanel" aria-labelledby="t-pin" <?= $onglet !== 'pin' ? 'hidden' : '' ?>>
            <?php if (!$caissiers): ?>
                <p class="text-secondary text-center">Aucun compte avec code PIN. L'administrateur doit en créer un.</p>
            <?php else: ?>
            <form method="post" id="form-pin" autocomplete="off">
                <?= csrf_field() ?>
                <input type="hidden" name="mode" value="pin">
                <input type="hidden" name="uid" id="uid" value="<?= (int) ($_POST['uid'] ?? 0) ?>">
                <input type="hidden" name="pin" id="pin">
                <p class="form-label mb-2" id="lbl-caissier">1. Touchez votre nom</p>
                <div class="caissiers" role="group" aria-labelledby="lbl-caissier">
                    <?php foreach ($caissiers as $c): ?>
                        <button type="button" class="caissier" data-uid="<?= (int) $c['id'] ?>" aria-pressed="false">
                            <span class="avatar" aria-hidden="true"><?= e(mb_strtoupper(mb_substr($c['prenom'], 0, 1) . mb_substr($c['nom'], 0, 1))) ?></span>
                            <span><?= e($c['prenom']) ?></span>
                            <small class="text-secondary d-block" style="font-size:.7rem"><?= e(role_libelle($c['role'])) ?></small>
                        </button>
                    <?php endforeach; ?>
                </div>
                <p class="form-label mt-4 mb-0 text-center">2. Tapez votre code PIN</p>
                <div class="pin-points" aria-live="polite" aria-label="Chiffres saisis"><span></span><span></span><span></span><span></span></div>
                <div class="pave" role="group" aria-label="Pavé numérique">
                    <?php foreach ([1,2,3,4,5,6,7,8,9] as $n): ?><button type="button" data-k="<?= $n ?>"><?= $n ?></button><?php endforeach; ?>
                    <button type="button" data-k="C" aria-label="Effacer"><i class="bi bi-backspace" aria-hidden="true"></i></button>
                    <button type="button" data-k="0">0</button>
                    <button type="submit" class="text-white" style="background:var(--c-brand)" aria-label="Valider"><i class="bi bi-arrow-right" aria-hidden="true"></i></button>
                </div>
            </form>
            <?php endif; ?>
        </section>

        <!-- Connexion par mot de passe -->
        <section id="p-mdp" role="tabpanel" aria-labelledby="t-mdp" <?= $onglet === 'pin' ? 'hidden' : '' ?>>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="mode" value="mdp">
                <div class="mb-3">
                    <label for="username" class="form-label">Identifiant</label>
                    <input type="text" id="username" name="username" class="form-control form-control-lg" required autocomplete="username" value="<?= e($_POST['username'] ?? '') ?>">
                </div>
                <div class="mb-4">
                    <label for="password" class="form-label">Mot de passe</label>
                    <div class="input-group">
                        <input type="password" id="password" name="password" class="form-control form-control-lg" required autocomplete="current-password">
                        <button class="btn btn-outline-secondary" type="button" id="voir-mdp" aria-label="Afficher le mot de passe"><i class="bi bi-eye" aria-hidden="true"></i></button>
                    </div>
                </div>
                <button class="btn btn-primary btn-lg w-100"><i class="bi bi-box-arrow-in-right me-2" aria-hidden="true"></i>Se connecter</button>
            </form>
        </section>
    </div>
    <?= signature_editeur() ?>
</main>

<script>
(() => {
    // Onglets
    const tabs = document.querySelectorAll('[role=tab]');
    tabs.forEach(t => t.addEventListener('click', () => {
        tabs.forEach(x => { x.setAttribute('aria-selected', x === t); document.getElementById(x.getAttribute('aria-controls')).hidden = x !== t; });
        (t.id === 't-mdp' ? document.getElementById('username') : document.querySelector('.caissier'))?.focus();
    }));

    const voir = document.getElementById('voir-mdp');
    voir?.addEventListener('click', () => {
        const p = document.getElementById('password');
        p.type = p.type === 'password' ? 'text' : 'password';
        voir.querySelector('i').className = p.type === 'password' ? 'bi bi-eye' : 'bi bi-eye-slash';
    });

    // PIN
    const form = document.getElementById('form-pin');
    if (!form) return;
    const uid = document.getElementById('uid'), pin = document.getElementById('pin');
    const points = [...document.querySelectorAll('.pin-points span')];
    let saisie = '';
    const maj = () => points.forEach((p, i) => p.classList.toggle('plein', i < saisie.length));
    const choisir = (b) => {
        document.querySelectorAll('.caissier').forEach(x => x.setAttribute('aria-pressed', x === b));
        uid.value = b.dataset.uid; saisie = ''; maj();
    };
    document.querySelectorAll('.caissier').forEach(b => {
        b.addEventListener('click', () => choisir(b));
        if (b.dataset.uid === uid.value) choisir(b);
    });
    const envoyer = () => {
        if (uid.value === '0') { document.querySelector('.caissier')?.focus(); return; }
        pin.value = saisie; form.submit();
    };
    const touche = (k) => {
        if (k === 'C') saisie = saisie.slice(0, -1);
        else if (saisie.length < 6) saisie += k;
        maj();
        if (saisie.length === 4 && uid.value !== '0') envoyer();
    };
    document.querySelectorAll('.pave [data-k]').forEach(b => b.addEventListener('click', () => touche(b.dataset.k)));
    form.addEventListener('submit', (e) => { e.preventDefault(); envoyer(); });
    document.addEventListener('keydown', (e) => {
        if (document.getElementById('p-pin').hidden) return;
        if (/^\d$/.test(e.key)) touche(e.key);
        else if (e.key === 'Backspace') touche('C');
        else if (e.key === 'Enter') { e.preventDefault(); envoyer(); }
    });
})();
</script>
</body>
</html>
