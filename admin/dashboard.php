<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();
$db=$config=$config_side=$config_head=null;
$db     = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Tableau de bord';
$stats = $db->query('SELECT COUNT(DISTINCT v.id) AS nb_ventes_jour,
    COALESCE(SUM(v.total),0) AS ca_jour,
    COUNT(DISTINCT v.vendeur_id) AS nb_vendeurs_actifs,
    (SELECT COUNT(*) FROM produits WHERE stock_actuel<=stock_alerte AND actif=1) AS produits_alerte
    FROM ventes v WHERE DATE(v.created_at)=CURDATE()')->fetch();
$topVendeurs = $db->query('SELECT u.prenom,u.nom,COUNT(v.id) AS nb_ventes,SUM(v.total) AS total_ventes
    FROM ventes v JOIN utilisateurs u ON u.id=v.vendeur_id
    WHERE MONTH(v.created_at)=MONTH(CURDATE()) AND YEAR(v.created_at)=YEAR(CURDATE())
    GROUP BY v.vendeur_id ORDER BY total_ventes DESC LIMIT 5')->fetchAll();
$dernieresVentes = $db->query('SELECT v.*,u.nom,u.prenom FROM ventes v
    JOIN utilisateurs u ON u.id=v.vendeur_id ORDER BY v.created_at DESC LIMIT 10')->fetchAll();
$alerteStock = $db->query('SELECT nom,stock_actuel,stock_alerte FROM produits
    WHERE stock_actuel<=stock_alerte AND actif=1 ORDER BY stock_actuel ASC LIMIT 8')->fetchAll();
require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<div class="main-content">
<div class="topbar">
  <h5 class="mb-0 fw-bold text-primary"><i class="bi bi-speedometer2 me-2"></i>Tableau de Bord</h5>
  <span class="text-muted"><?=date('d/m/Y')?></span>
</div>
<?=afficherFlash()?>
<div class="row g-3 mb-4">
  <div class="col-md-3"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#1a237e,#3949ab);border-radius:14px">
    <div style="font-size:13px;opacity:.85">Ventes aujourd'hui</div>
    <div style="font-size:2rem;font-weight:800"><?=$stats['nb_ventes_jour']?></div>
  </div></div>
  <div class="col-md-3"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#1b5e20,#388e3c);border-radius:14px">
    <div style="font-size:13px;opacity:.85">CA du jour</div>
    <div style="font-size:1.5rem;font-weight:800"><?=number_format($stats['ca_jour'],0,',',' ')?> <small><?=$config['devise']?></small></div>
  </div></div>
  <div class="col-md-3"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#e65100,#f57c00);border-radius:14px">
    <div style="font-size:13px;opacity:.85">Vendeurs actifs</div>
    <div style="font-size:2rem;font-weight:800"><?=$stats['nb_vendeurs_actifs']?></div>
  </div></div>
  <div class="col-md-3"><div class="card p-3 text-white" style="background:linear-gradient(135deg,#b71c1c,#e53935);border-radius:14px">
    <div style="font-size:13px;opacity:.85">Produits en alerte</div>
    <div style="font-size:2rem;font-weight:800"><?=$stats['produits_alerte']?></div>
  </div></div>
</div>
<div class="row g-3">
  <div class="col-lg-7"><div class="card">
    <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between">
      <h6 class="fw-bold text-primary mb-0"><i class="bi bi-clock-history me-2"></i>Dernieres ventes</h6>
      <a href="rapports.php" class="btn btn-sm btn-outline-primary">Voir tout</a>
    </div>
    <div class="card-body p-0">
      <table class="table table-hover table-sm mb-0">
        <thead class="table-light"><tr><th>N Recu</th><th>Vendeur</th><th>Heure</th><th class="text-end">Montant</th><th></th></tr></thead>
        <tbody>
        <?php foreach($dernieresVentes as $v): ?>
        <tr>
          <td><code><?=htmlspecialchars($v['numero'])?></code></td>
          <td><?=htmlspecialchars($v['prenom'].' '.$v['nom'])?></td>
          <td><?=date('H:i',strtotime($v['created_at']))?></td>
          <td class="text-end fw-bold text-success"><?=number_format($v['total'],0,',',' ')?> <?=$config['devise']?></td>
          <td><a href="/caisse_boutique/vendeur/recu.php?id=<?=$v['id']?>" target="_blank" class="btn btn-sm btn-outline-secondary"><i class="bi bi-printer"></i></a></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div></div>
  <div class="col-lg-5">
    <?php if(!empty($alerteStock)): ?>
    <div class="card mb-3">
      <div class="card-header bg-danger text-white border-0 py-2">
        <h6 class="mb-0 fw-bold"><i class="bi bi-exclamation-triangle me-2"></i>Alertes Stock</h6>
      </div>
      <div class="card-body p-0"><ul class="list-group list-group-flush">
        <?php foreach($alerteStock as $p): ?>
        <li class="list-group-item d-flex justify-content-between py-2">
          <?=htmlspecialchars($p['nom'])?>
          <span class="badge bg-danger"><?=$p['stock_actuel']?>/<?=$p['stock_alerte']?></span>
        </li>
        <?php endforeach; ?>
      </ul></div>
    </div>
    <?php endif; ?>
    <div class="card">
      <div class="card-header bg-white border-0 pt-3">
        <h6 class="fw-bold text-primary mb-0"><i class="bi bi-trophy me-2"></i>Top Vendeurs</h6>
      </div>
      <div class="card-body p-0"><ul class="list-group list-group-flush">
        <?php foreach($topVendeurs as $i=>$v): ?>
        <li class="list-group-item d-flex justify-content-between py-2">
          <div><span class="badge bg-primary me-2">#<?=$i+1?></span><?=htmlspecialchars($v['prenom'].' '.$v['nom'])?><br>
          <small class="text-muted ms-4"><?=$v['nb_ventes']?> ventes</small></div>
          <strong class="text-success"><?=number_format($v['total_ventes'],0,',',' ')?> <?=$config['devise']?></strong>
        </li>
        <?php endforeach; ?>
        <?php if(empty($topVendeurs)): ?>
        <li class="list-group-item text-muted text-center py-3">Aucune vente ce mois</li>
        <?php endif; ?>
      </ul></div>
    </div>
  </div>
</div>
</div>
<script src="../assets/js/bootstrap.bundle.min.js"></script>
</body></html>
