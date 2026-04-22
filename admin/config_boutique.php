<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();
$db = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Configuration';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verifierCsrf();
    $nom_boutique   = trim($_POST['nom_boutique'] ?? '');
    $adresse        = trim($_POST['adresse'] ?? '');
    $telephone      = trim($_POST['telephone'] ?? '');
    $email          = trim($_POST['email'] ?? '');
    $message_entete = trim($_POST['message_entete'] ?? '');
    $message_pied   = trim($_POST['message_pied'] ?? '');
    $devise         = trim($_POST['devise'] ?? 'FCFA');
    $logo_path      = $config['logo_path'];
    if (!empty($_FILES['logo']['name'])) {
        $ext = strtolower(pathinfo($_FILES['logo']['name'],PATHINFO_EXTENSION));
        if (in_array($ext,['jpg','jpeg','png','gif','webp']) && $_FILES['logo']['size']<2097152) {
            $dir = __DIR__.'/../uploads/logo/';
            if (!is_dir($dir)) mkdir($dir,0755,true);
            $newName = 'logo_'.$config['id'].'.'.$ext;
            move_uploaded_file($_FILES['logo']['tmp_name'],$dir.$newName);
            $logo_path = $newName;
        } else { flash('Logo invalide (max 2Mo, jpg/png/gif/webp).','warning'); }
    }
    $db->prepare('UPDATE config_boutique SET nom_boutique=:nb,adresse=:a,telephone=:t,email=:e,
        logo_path=:lp,message_entete=:me,message_pied=:mp,devise=:d WHERE id=:id')
       ->execute([':nb'=>$nom_boutique,':a'=>$adresse,':t'=>$telephone,':e'=>$email,
                  ':lp'=>$logo_path,':me'=>$message_entete,':mp'=>$message_pied,
                  ':d'=>$devise,':id'=>$config['id']]);
    flash('Configuration sauvegardee !');
    header('Location: config_boutique.php'); exit;
}
require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<div class="main-content">
<div class="topbar"><h5 class="mb-0 fw-bold text-primary"><i class="bi bi-gear me-2"></i>Configuration de la Boutique</h5></div>
<?=afficherFlash()?>
<div class="row g-4">
  <div class="col-lg-8"><div class="card"><div class="card-body p-4">
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="csrf_token" value="<?=csrfToken()?>">
      <h6 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="bi bi-shop me-2"></i>Informations generales</h6>
      <div class="row g-3 mb-4">
        <div class="col-md-6"><label class="form-label fw-semibold">Nom de la boutique *</label>
          <input type="text" name="nom_boutique" class="form-control" value="<?=htmlspecialchars($config['nom_boutique'])?>" required></div>
        <div class="col-md-3"><label class="form-label fw-semibold">Devise</label>
          <select name="devise" class="form-select">
            <?php foreach(['FCFA','XOF','EUR','USD','MAD','GHS'] as $d): ?>
            <option value="<?=$d?>" <?=$config['devise']===$d?'selected':''?>><?=$d?></option>
            <?php endforeach; ?>
          </select></div>
        <div class="col-md-3"><label class="form-label fw-semibold">Telephone</label>
          <input type="text" name="telephone" class="form-control" value="<?=htmlspecialchars($config['telephone'])?>"></div>
        <div class="col-md-6"><label class="form-label fw-semibold">Adresse</label>
          <input type="text" name="adresse" class="form-control" value="<?=htmlspecialchars($config['adresse'])?>"></div>
        <div class="col-md-6"><label class="form-label fw-semibold">Email</label>
          <input type="email" name="email" class="form-control" value="<?=htmlspecialchars($config['email'])?>"></div>
      </div>
      <h6 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="bi bi-file-text me-2"></i>Personnalisation du recu</h6>
      <div class="row g-3 mb-4">
        <div class="col-12"><label class="form-label fw-semibold">Message en-tete du recu</label>
          <input type="text" name="message_entete" class="form-control" value="<?=htmlspecialchars($config['message_entete'])?>"></div>
        <div class="col-12"><label class="form-label fw-semibold">Message pied du recu</label>
          <textarea name="message_pied" class="form-control" rows="2"><?=htmlspecialchars($config['message_pied'])?></textarea></div>
      </div>
      <h6 class="fw-bold text-primary border-bottom pb-2 mb-3"><i class="bi bi-image me-2"></i>Logo</h6>
      <div class="mb-4">
        <?php if(!empty($config['logo_path']) && file_exists('../uploads/logo/'.$config['logo_path'])): ?>
        <img src="/caisse_boutique/uploads/logo/<?=htmlspecialchars($config['logo_path'])?>" style="max-height:80px;border:1px solid #dee2e6;border-radius:8px;padding:5px;margin-bottom:8px">
        <?php endif; ?>
        <input type="file" name="logo" class="form-control" accept="image/*">
        <small class="text-muted">JPG, PNG, GIF, WEBP - Max 2Mo</small>
      </div>
      <button type="submit" class="btn btn-primary px-4">
        <i class="bi bi-save me-2"></i>Sauvegarder</button>
    </form>
  </div></div></div>
  <div class="col-lg-4"><div class="card">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-bold text-primary mb-0"><i class="bi bi-eye me-2"></i>Apercu du recu</h6>
    </div>
    <div class="card-body">
      <div style="font-family:Courier New,monospace;font-size:11px;border:1px dashed #ccc;padding:12px;border-radius:8px;background:#fafafa">
        <div style="text-align:center;border-bottom:1px dashed #999;padding-bottom:8px;margin-bottom:8px">
          <strong><?=htmlspecialchars($config['nom_boutique'])?></strong><br>
          <?=htmlspecialchars($config['adresse'])?><br>
          <?=htmlspecialchars($config['telephone'])?><br>
          <em style="font-size:10px"><?=htmlspecialchars($config['message_entete'])?></em>
        </div>
        <div>N Recu : VNT-<?=date('Ymd')?>-0001</div>
        <div>Date : <?=date('d/m/Y H:i')?></div>
        <div>Vendeur : Prenom Nom</div>
        <div style="border-top:1px dashed #999;border-bottom:1px dashed #999;margin:6px 0;padding:4px 0">
          Produit X &nbsp;&nbsp; 1 &nbsp;&nbsp; 1000 &nbsp;&nbsp; 1000
        </div>
        <div><strong>TOTAL : 1000 <?=htmlspecialchars($config['devise'])?></strong></div>
        <div style="text-align:center;border-top:1px dashed #999;margin-top:8px;padding-top:8px;font-size:10px">
          <?=htmlspecialchars($config['message_pied'])?>
        </div>
      </div>
    </div>
  </div></div>
</div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body></html>
