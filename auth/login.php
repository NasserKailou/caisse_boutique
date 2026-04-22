<?php
require_once '../config/database.php';
require_once '../includes/session.php';
demarrerSession();
if (estConnecte()) {
    header($_SESSION['user_role']==='admin'
        ? 'Location: /caisse_boutique/admin/dashboard.php'
        : 'Location: /caisse_boutique/vendeur/caisse.php');
    exit;
}
$erreur = '';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    $username = trim($_POST['username'] ?? '');
    $password = trim($_POST['password'] ?? '');
    if ($username && $password) {
        $stmt = getDB()->prepare('SELECT * FROM utilisateurs WHERE username=:u AND actif=1 LIMIT 1');
        $stmt->execute([':u'=>$username]);
        $user = $stmt->fetch();
        if ($user && password_verify($password, $user['password'])) {
            session_regenerate_id(true);
            $_SESSION['user_id']     = $user['id'];
            $_SESSION['user_nom']    = $user['nom'];
            $_SESSION['user_prenom'] = $user['prenom'];
            $_SESSION['user_role']   = $user['role'];
            header($user['role']==='admin'
                ? 'Location: /caisse_boutique/admin/dashboard.php'
                : 'Location: /caisse_boutique/vendeur/caisse.php');
            exit;
        } else { $erreur = 'Identifiant ou mot de passe incorrect.'; }
    } else { $erreur = 'Veuillez remplir tous les champs.'; }
}
try { $cfg = getDB()->query('SELECT * FROM config_boutique LIMIT 1')->fetch(); }
catch(Exception $e){ $cfg=['nom_boutique'=>'Ma Boutique','logo_path'=>'']; }

// Construit l'URL absolue du logo 

?>
<!DOCTYPE html><html lang="fr"><head>
<meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Connexion</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{background:linear-gradient(135deg,#1a237e,#1565c0);min-height:100vh;display:flex;align-items:center}
.card-login{border:none;border-radius:16px;box-shadow:0 20px 60px rgba(0,0,0,.3)}
.logo-zone{background:linear-gradient(135deg,#1a237e,#1565c0);border-radius:16px 16px 0 0;padding:30px;text-align:center;color:#fff}
.btn-login{background:linear-gradient(135deg,#1a237e,#1565c0);border:none;border-radius:8px;padding:12px;font-weight:600}
</style></head><body>
<div class="container"><div class="row justify-content-center"><div class="col-md-4 col-sm-8">
<div class="card card-login">
  <div class="logo-zone">
    
   <img src="../uploads/logo/logo_1.jpeg"
     alt="Logo <?= htmlspecialchars($cfg['nom_boutique'] ?? 'Ma Boutique') ?>"
     id="logoImg"
     onerror="logoErreur()"
     style="
         width: 90px;
         height: 90px;
         object-fit: cover;
         object-position: center;
         border-radius: 50%;
         border: 3px solid #fff;
         box-shadow: 0 0 0 3px #2d6a9f, 0 6px 20px rgba(45,106,159,.4);
         display: block;
         margin: 0 auto .8rem;
     ">

    <h4 class="mt-2 mb-0 fw-bold"><?=htmlspecialchars($cfg['nom_boutique']??'Ma Boutique')?></h4>
    <small class="opacity-75">Systeme de Caisse</small>
  </div>
  <div class="card-body p-4">
    <?php if($erreur): ?>
    <div class="alert alert-danger"><?=htmlspecialchars($erreur)?></div>
    <?php endif; ?>
    <form method="POST">
      <div class="mb-3">
        <label class="form-label fw-semibold"><i class="bi bi-person me-1"></i>Identifiant</label>
        <input type="text" name="username" class="form-control form-control-lg" required autofocus>
      </div>
      <div class="mb-4">
        <label class="form-label fw-semibold"><i class="bi bi-lock me-1"></i>Mot de passe</label>
        <div class="input-group">
          <input type="password" name="password" id="pwd" class="form-control form-control-lg" required>
          <button class="btn btn-outline-secondary" type="button" onclick="togglePwd()">
            <i class="bi bi-eye" id="eyeIcon"></i>
          </button>
        </div>
      </div>
      <button type="submit" class="btn btn-login btn-primary w-100 text-white fs-5">
        <i class="bi bi-box-arrow-in-right me-2"></i>Se Connecter
      </button>
    </form>
  </div>
  <div class="card-footer text-center text-muted py-3" style="border-radius:0 0 16px 16px">
    <small>&copy; <?=date('Y')?> &mdash; Gestion de Caisse</small>
  </div>
</div></div></div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function togglePwd(){
  const p=document.getElementById('pwd'),i=document.getElementById('eyeIcon');
  if(p.type==='password'){p.type='text';i.classList.replace('bi-eye','bi-eye-slash');}
  else{p.type='password';i.classList.replace('bi-eye-slash','bi-eye');}
}
</script>
</body></html>
