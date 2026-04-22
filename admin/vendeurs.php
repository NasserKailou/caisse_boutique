<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();
$db = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Vendeurs';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verifierCsrf();
    $action  = $_POST['action'] ?? '';
    $id      = (int)($_POST['id'] ?? 0);
    $nom     = trim($_POST['nom'] ?? '');
    $prenom  = trim($_POST['prenom'] ?? '');
    $username= trim($_POST['username'] ?? '');
    $pwd     = $_POST['password'] ?? '';
    if ($action==='ajouter' && $nom && $prenom && $username && $pwd) {
        try {
            $db->prepare('INSERT INTO utilisateurs (nom,prenom,username,password,role) VALUES (:n,:p,:u,:h,"vendeur")')
               ->execute([':n'=>$nom,':p'=>$prenom,':u'=>$username,':h'=>password_hash($pwd,PASSWORD_BCRYPT)]);
            flash('Vendeur cree !');
        } catch(PDOException $e){ flash('Identifiant deja utilise.','danger'); }
    } elseif ($action==='modifier' && $id && $nom && $prenom && $username) {
        if ($pwd) {
            $db->prepare('UPDATE utilisateurs SET nom=:n,prenom=:p,username=:u,password=:h WHERE id=:id')
               ->execute([':n'=>$nom,':p'=>$prenom,':u'=>$username,':h'=>password_hash($pwd,PASSWORD_BCRYPT),':id'=>$id]);
        } else {
            $db->prepare('UPDATE utilisateurs SET nom=:n,prenom=:p,username=:u WHERE id=:id')
               ->execute([':n'=>$nom,':p'=>$prenom,':u'=>$username,':id'=>$id]);
        }
        flash('Vendeur modifie !');
    } elseif ($action==='toggle' && $id) {
        $db->prepare('UPDATE utilisateurs SET actif=NOT actif WHERE id=:id AND role="vendeur"')->execute([':id'=>$id]);
        flash('Statut modifie.');
    } elseif ($action==='reinit_pwd' && $id) {
        $np='vendeur'.rand(100,999);
        $db->prepare('UPDATE utilisateurs SET password=:h WHERE id=:id')
           ->execute([':h'=>password_hash($np,PASSWORD_BCRYPT),':id'=>$id]);
        flash("Mot de passe reinitialise : $np",'warning');
    }
    header('Location: vendeurs.php'); exit;
}
$vendeurs = $db->query('SELECT u.*,
    (SELECT COUNT(*) FROM ventes WHERE vendeur_id=u.id) AS nb_ventes,
    (SELECT COALESCE(SUM(total),0) FROM ventes WHERE vendeur_id=u.id) AS total_ventes
    FROM utilisateurs u WHERE role="vendeur" ORDER BY nom')->fetchAll();
require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<div class="main-content">
<div class="topbar">
  <h5 class="mb-0 fw-bold text-primary"><i class="bi bi-people me-2"></i>Gestion des Vendeurs</h5>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalV" onclick="resetForm()">
    <i class="bi bi-person-plus me-1"></i>Nouveau vendeur</button>
</div>
<?=afficherFlash()?>
<div class="card"><div class="card-body p-0">
<table class="table table-hover table-striped mb-0">
<thead class="table-dark"><tr><th>Nom & Prenom</th><th>Identifiant</th><th class="text-center">Ventes</th><th class="text-end">CA Total</th><th class="text-center">Statut</th><th class="text-center">Actions</th></tr></thead>
<tbody>
<?php foreach($vendeurs as $v): ?>
<tr class="<?=$v['actif']?'':'table-secondary'?>">
  <td><div class="fw-semibold"><?=htmlspecialchars($v['prenom'].' '.$v['nom'])?></div>
      <small class="text-muted">Depuis le <?=date('d/m/Y',strtotime($v['created_at']))?></small></td>
  <td><code><?=htmlspecialchars($v['username'])?></code></td>
  <td class="text-center"><span class="badge bg-primary"><?=$v['nb_ventes']?></span></td>
  <td class="text-end fw-bold text-success"><?=number_format($v['total_ventes'],0,',',' ')?> <?=$config['devise']?></td>
  <td class="text-center"><?=$v['actif']?'<span class="badge bg-success">Actif</span>':'<span class="badge bg-secondary">Inactif</span>'?></td>
  <td class="text-center">
    <button class="btn btn-sm btn-outline-primary me-1" onclick="chargerEdit(<?=htmlspecialchars(json_encode($v))?>)">
      <i class="bi bi-pencil"></i></button>
    <form method="POST" class="d-inline">
      <input type="hidden" name="csrf_token" value="<?=csrfToken()?>">
      <input type="hidden" name="action" value="toggle">
      <input type="hidden" name="id" value="<?=$v['id']?>">
      <button class="btn btn-sm btn-outline-warning"><i class="bi bi-eye<?=$v['actif']?'-slash':''?>"></i></button>
    </form>
    <form method="POST" class="d-inline" onsubmit="return confirm('Reinitialiser le mot de passe ?')">
      <input type="hidden" name="csrf_token" value="<?=csrfToken()?>">
      <input type="hidden" name="action" value="reinit_pwd">
      <input type="hidden" name="id" value="<?=$v['id']?>">
      <button class="btn btn-sm btn-outline-danger ms-1"><i class="bi bi-key"></i></button>
    </form>
  </td>
</tr>
<?php endforeach; ?>
<?php if(empty($vendeurs)): ?>
<tr><td colspan="6" class="text-center text-muted py-4">Aucun vendeur.</td></tr>
<?php endif; ?>
</tbody></table></div></div>
</div>
<div class="modal fade" id="modalV" tabindex="-1">
<div class="modal-dialog modal-dialog-centered"><div class="modal-content">
  <div class="modal-header" style="background:linear-gradient(135deg,#1a237e,#1565c0)">
    <h5 class="modal-title text-white fw-bold" id="modalTitre">Nouveau Vendeur</h5>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
  </div>
  <form method="POST">
  <input type="hidden" name="csrf_token" value="<?=csrfToken()?>">
  <input type="hidden" name="action" id="f_action" value="ajouter">
  <input type="hidden" name="id" id="f_id" value="">
  <div class="modal-body"><div class="row g-3">
    <div class="col-md-6"><label class="form-label fw-semibold">Prenom *</label>
      <input type="text" name="prenom" id="f_prenom" class="form-control" required></div>
    <div class="col-md-6"><label class="form-label fw-semibold">Nom *</label>
      <input type="text" name="nom" id="f_nom" class="form-control" required></div>
    <div class="col-12"><label class="form-label fw-semibold">Identifiant *</label>
      <input type="text" name="username" id="f_username" class="form-control" required></div>
    <div class="col-12"><label class="form-label fw-semibold">Mot de passe</label>
      <small class="text-muted" id="pwd_hint">(obligatoire a la creation)</small>
      <input type="password" name="password" id="f_password" class="form-control"></div>
  </div></div>
  <div class="modal-footer">
    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
    <button type="submit" class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Enregistrer</button>
  </div>
  </form>
</div></div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
function resetForm(){
  document.getElementById('modalTitre').textContent='Nouveau Vendeur';
  document.getElementById('f_action').value='ajouter';
  document.getElementById('f_id').value='';
  ['prenom','nom','username','password'].forEach(f=>document.getElementById('f_'+f).value='');
  document.getElementById('pwd_hint').textContent='(obligatoire a la creation)';
  document.getElementById('f_password').required=true;
}
function chargerEdit(v){
  document.getElementById('modalTitre').textContent='Modifier Vendeur';
  document.getElementById('f_action').value='modifier';
  document.getElementById('f_id').value=v.id;
  document.getElementById('f_prenom').value=v.prenom;
  document.getElementById('f_nom').value=v.nom;
  document.getElementById('f_username').value=v.username;
  document.getElementById('f_password').value='';
  document.getElementById('pwd_hint').textContent='(laisser vide pour ne pas changer)';
  document.getElementById('f_password').required=false;
  new bootstrap.Modal(document.getElementById('modalV')).show();
}
</script></body></html>
