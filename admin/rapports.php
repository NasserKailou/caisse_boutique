<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();
$db = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Rapports';
$date_debut = $_GET['date_debut'] ?? date('Y-m-01');
$date_fin   = $_GET['date_fin']   ?? date('Y-m-d');
$vendeur_id = (int)($_GET['vendeur_id'] ?? 0);
$vendeurs   = $db->query('SELECT id,prenom,nom FROM utilisateurs WHERE role="vendeur" AND actif=1 ORDER BY nom')->fetchAll();
$where  = 'WHERE DATE(v.created_at) BETWEEN :d1 AND :d2';
$params = [':d1'=>$date_debut,':d2'=>$date_fin];
if ($vendeur_id>0) { $where.=' AND v.vendeur_id=:vid'; $params[':vid']=$vendeur_id; }
$r = $db->prepare("SELECT COUNT(v.id) AS nb,COALESCE(SUM(v.total),0) AS ca FROM ventes v $where");
$r->execute($params); $resume=$r->fetch();
$vs = $db->prepare("SELECT v.id,v.numero,v.total,v.created_at,u.prenom,u.nom,COUNT(lv.id) AS nl
    FROM ventes v JOIN utilisateurs u ON u.id=v.vendeur_id
    JOIN lignes_vente lv ON lv.vente_id=v.id $where GROUP BY v.id ORDER BY v.created_at DESC");
$vs->execute($params); $ventes=$vs->fetchAll();
$pv=$db->prepare("SELECT u.prenom,u.nom,COUNT(v.id) AS nb,SUM(v.total) AS total
    FROM ventes v JOIN utilisateurs u ON u.id=v.vendeur_id $where GROUP BY v.vendeur_id ORDER BY total DESC");
$pv->execute($params); $parVendeur=$pv->fetchAll();
require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<style>@media print{.sidebar,.topbar,.no-print{display:none!important}.main-content{margin-left:0!important}}</style>
<div class="main-content">
<div class="topbar">
  <h5 class="mb-0 fw-bold text-primary"><i class="bi bi-bar-chart-line me-2"></i>Rapports des Ventes</h5>
  <button onclick="window.print()" class="btn btn-outline-primary btn-sm no-print">
    <i class="bi bi-printer me-1"></i>Imprimer</button>
</div>
<?=afficherFlash()?>
<div class="card mb-4 no-print"><div class="card-body">
  <form method="GET" class="row g-3 align-items-end">
    <div class="col-md-3"><label class="form-label fw-semibold">Date debut</label>
      <input type="date" name="date_debut" class="form-control" value="<?=htmlspecialchars($date_debut)?>">
    </div>
    <div class="col-md-3"><label class="form-label fw-semibold">Date fin</label>
      <input type="date" name="date_fin" class="form-control" value="<?=htmlspecialchars($date_fin)?>">
    </div>
    <div class="col-md-3"><label class="form-label fw-semibold">Vendeur</label>
      <select name="vendeur_id" class="form-select">
        <option value="0">-- Tous --</option>
        <?php foreach($vendeurs as $v): ?>
        <option value="<?=$v['id']?>" <?=$vendeur_id==$v['id']?'selected':''?>>
          <?=htmlspecialchars($v['prenom'].' '.$v['nom'])?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="col-md-3">
      <button type="submit" class="btn btn-primary w-100"><i class="bi bi-search me-1"></i>Filtrer</button>
    </div>
  </form>
</div></div>
<div class="row g-3 mb-4">
  <div class="col-md-4"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#1a237e,#3949ab);border-radius:14px">
    <div style="font-size:12px;opacity:.8">Nombre de ventes</div>
    <div style="font-size:2rem;font-weight:800"><?=$resume['nb']?></div>
  </div></div>
  <div class="col-md-4"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#1b5e20,#2e7d32);border-radius:14px">
    <div style="font-size:12px;opacity:.8">Chiffre d'affaires</div>
    <div style="font-size:1.5rem;font-weight:800"><?=number_format($resume['ca'],0,',',' ')?> <small><?=$config['devise']?></small></div>
  </div></div>
  <div class="col-md-4"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#e65100,#f57c00);border-radius:14px">
    <div style="font-size:12px;opacity:.8">Panier moyen</div>
    <div style="font-size:1.5rem;font-weight:800">
      <?=($resume['nb']>0?number_format($resume['ca']/$resume['nb'],0,',',' '):0)?> <small><?=$config['devise']?></small>
    </div>
  </div></div>
</div>
<div class="row g-4">
  <div class="col-lg-8"><div class="card">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-bold text-primary mb-0"><i class="bi bi-table me-2"></i>Detail des ventes</h6>
    </div>
    <div class="card-body p-0"><div class="table-responsive">
    <table class="table table-hover table-striped mb-0">
      <thead class="table-dark"><tr><th>N Recu</th><th>Date</th><th>Vendeur</th><th class="text-center">Art.</th><th class="text-end">Montant</th><th class="no-print"></th></tr></thead>
      <tbody>
      <?php foreach($ventes as $v): ?>
      <tr>
        <td><code class="text-primary"><?=htmlspecialchars($v['numero'])?></code></td>
        <td><?=date('d/m/Y H:i',strtotime($v['created_at']))?></td>
        <td><?=htmlspecialchars($v['prenom'].' '.$v['nom'])?></td>
        <td class="text-center"><span class="badge bg-secondary"><?=$v['nl']?></span></td>
        <td class="text-end fw-bold text-success"><?=number_format($v['total'],0,',',' ')?> <?=$config['devise']?></td>
        <td class="text-center no-print">
          <a href="/caisse_boutique/vendeur/recu.php?id=<?=$v['id']?>" target="_blank" class="btn btn-sm btn-outline-primary">
            <i class="bi bi-printer"></i></a>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if(empty($ventes)): ?>
      <tr><td colspan="6" class="text-center text-muted py-4">Aucune vente sur cette periode.</td></tr>
      <?php endif; ?>
      </tbody>
      <?php if(!empty($ventes)): ?>
      <tfoot class="table-success fw-bold">
        <tr><td colspan="4" class="text-end">TOTAL</td>
            <td class="text-end"><?=number_format($resume['ca'],0,',',' ')?> <?=$config['devise']?></td>
            <td class="no-print"></td></tr>
      </tfoot>
      <?php endif; ?>
    </table></div></div>
  </div></div>
  <div class="col-lg-4"><div class="card">
    <div class="card-header bg-white border-0 pt-3">
      <h6 class="fw-bold text-primary mb-0"><i class="bi bi-people me-2"></i>Par vendeur</h6>
    </div>
    <div class="card-body p-0"><ul class="list-group list-group-flush">
      <?php foreach($parVendeur as $i=>$v): ?>
      <li class="list-group-item py-2">
        <div class="d-flex justify-content-between">
          <div><span class="badge bg-primary me-1">#<?=$i+1?></span><strong><?=htmlspecialchars($v['prenom'].' '.$v['nom'])?></strong><br>
               <small class="text-muted ms-4"><?=$v['nb']?> vente(s)</small></div>
          <span class="text-success fw-bold"><?=number_format($v['total'],0,',',' ')?><br><small><?=$config['devise']?></small></span>
        </div>
        <?php if($resume['ca']>0): ?>
        <div class="progress mt-1" style="height:4px">
          <div class="progress-bar bg-success" style="width:<?=round($v['total']/$resume['ca']*100)?>%"></div>
        </div>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
      <?php if(empty($parVendeur)): ?>
      <li class="list-group-item text-muted text-center py-3">Aucune donnee</li>
      <?php endif; ?>
    </ul></div>
  </div></div>
</div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body></html>
