<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();
$db = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Stocks';
$user = utilisateurConnecte();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verifierCsrf();
    $pid=(int)$_POST['produit_id']; $qte=(int)$_POST['quantite'];
    $com=trim($_POST['commentaire']??'');
    if ($pid>0 && $qte>0) {
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO entrees_stock (produit_id,quantite,commentaire,admin_id) VALUES (:p,:q,:c,:a)')
               ->execute([':p'=>$pid,':q'=>$qte,':c'=>$com,':a'=>$user['id']]);
            $db->prepare('UPDATE produits SET stock_actuel=stock_actuel+:q WHERE id=:p')
               ->execute([':q'=>$qte,':p'=>$pid]);
            $db->commit();
            flash("Entree enregistree : +$qte unites.");
        } catch(Exception $e){ $db->rollBack(); flash('Erreur: '.$e->getMessage(),'danger'); }
    } else { flash('Donnees invalides.','danger'); }
    header('Location: stock.php'); exit;
}
$produits   = $db->query('SELECT id,nom,stock_actuel FROM produits WHERE actif=1 ORDER BY nom')->fetchAll();
$historique = $db->query('SELECT e.*,p.nom AS pnom,u.prenom,u.nom AS unom FROM entrees_stock e
    JOIN produits p ON p.id=e.produit_id JOIN utilisateurs u ON u.id=e.admin_id
    ORDER BY e.created_at DESC LIMIT 50')->fetchAll();
require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<div class="main-content">
<div class="topbar"><h5 class="mb-0 fw-bold text-primary"><i class="bi bi-archive me-2"></i>Entrees de Stock</h5></div>
<?=afficherFlash()?>
<div class="row g-4">
  <div class="col-lg-4">
    <div class="card">
      <div class="card-header border-0 py-3" style="background:linear-gradient(135deg,#1a237e,#1565c0)">
        <h6 class="text-white fw-bold mb-0"><i class="bi bi-plus-circle me-2"></i>Nouvelle Entree</h6>
      </div>
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?=csrfToken()?>">
          <div class="mb-3"><label class="form-label fw-semibold">Produit *</label>
            <select name="produit_id" class="form-select" required>
              <option value="">-- Selectionner --</option>
              <?php foreach($produits as $p): ?>
              <option value="<?=$p['id']?>"><?=htmlspecialchars($p['nom'])?> (<?=$p['stock_actuel']?>)</option>
              <?php endforeach; ?>
            </select></div>
          <div class="mb-3"><label class="form-label fw-semibold">Quantite *</label>
            <input type="number" name="quantite" class="form-control" min="1" required></div>
          <div class="mb-3"><label class="form-label fw-semibold">Commentaire / N BL</label>
            <input type="text" name="commentaire" class="form-control" placeholder="ex: BL-2026-001"></div>
          <button type="submit" class="btn btn-primary w-100">
            <i class="bi bi-plus-lg me-1"></i>Enregistrer</button>
        </form>
      </div>
    </div>
    <div class="card mt-3">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-bold text-primary mb-0"><i class="bi bi-boxes me-2"></i>Etat du Stock</h6>
      </div>
      <div class="card-body p-0"><ul class="list-group list-group-flush">
        <?php foreach($produits as $p):
          $c=$p['stock_actuel']<=0?'danger':($p['stock_actuel']<=5?'warning':'success'); ?>
        <li class="list-group-item d-flex justify-content-between py-2">
          <small><?=htmlspecialchars($p['nom'])?></small>
          <span class="badge bg-<?=$c?>"><?=$p['stock_actuel']?></span>
        </li>
        <?php endforeach; ?>
      </ul></div>
    </div>
  </div>
  <div class="col-lg-8"><div class="card">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-bold text-primary mb-0"><i class="bi bi-clock-history me-2"></i>Historique (50 dernieres)</h6>
    </div>
    <div class="card-body p-0"><div class="table-responsive">
    <table class="table table-hover table-striped mb-0">
      <thead class="table-dark"><tr><th>Date</th><th>Produit</th><th class="text-center">Qte</th><th>Commentaire</th><th>Admin</th></tr></thead>
      <tbody>
      <?php foreach($historique as $e): ?>
      <tr>
        <td><small><?=date('d/m/Y H:i',strtotime($e['created_at']))?></small></td>
        <td class="fw-semibold"><?=htmlspecialchars($e['pnom'])?></td>
        <td class="text-center"><span class="badge bg-success fs-6">+<?=$e['quantite']?></span></td>
        <td><small class="text-muted"><?=htmlspecialchars($e['commentaire']?:'--')?></small></td>
        <td><small><?=htmlspecialchars($e['prenom'].' '.$e['unom'])?></small></td>
      </tr>
      <?php endforeach; ?>
      <?php if(empty($historique)): ?>
      <tr><td colspan="5" class="text-center text-muted py-4">Aucune entree.</td></tr>
      <?php endif; ?>
      </tbody>
    </table></div></div>
  </div></div>
</div></div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body></html>
