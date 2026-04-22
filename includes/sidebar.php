<?php
$config_side = $config_side ?? getDB()->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$current = basename($_SERVER['PHP_SELF']);
function sideLink(string $file, string $icon, string $label, string $current): string {
    $active = ($current===$file)?'active':'';
    return '<a href="/caisse_boutique/admin/'.$file.'" class="'.$active.'">'.
           '<i class="bi bi-'.$icon.'"></i>'.$label.'</a>';
}
?>
<div class="sidebar">
    <div class="brand">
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
        <?=htmlspecialchars($config_side['nom_boutique']??'Boutique')?>
        <div style="font-size:11px;font-weight:normal;opacity:.7">Administration</div>
    </div>
    <?=sideLink('dashboard.php','speedometer2','Tableau de bord',$current)?>
    <?=sideLink('produits.php','box-seam','Produits',$current)?>
    <?=sideLink('stock.php','archive','Stocks',$current)?>
    <?=sideLink('vendeurs.php','people','Vendeurs',$current)?>
    <?=sideLink('rapports.php','bar-chart-line','Rapports',$current)?>
    <?=sideLink('config_boutique.php','gear','Configuration',$current)?>
    <hr style="border-color:rgba(255,255,255,.2);margin:10px 15px">
    <a href="/caisse_boutique/auth/logout.php"><i class="bi bi-box-arrow-right"></i>Deconnexion</a>
</div>
