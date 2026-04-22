<?php
$page_title  = $page_title ?? 'Admin';
$config_head = $config_head ?? getDB()->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=htmlspecialchars($page_title)?> — <?=htmlspecialchars($config_head['nom_boutique']??'Boutique')?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
<style>
body{background:#f0f4f8}
.sidebar{background:linear-gradient(180deg,#1a237e,#1565c0);min-height:100vh;width:240px;position:fixed;top:0;left:0;padding:20px 0;z-index:100}
.sidebar .brand{color:#fff;text-align:center;padding:10px 15px 20px;border-bottom:1px solid rgba(255,255,255,.2);font-weight:700;font-size:15px}
.sidebar a{display:flex;align-items:center;gap:10px;color:rgba(255,255,255,.85);padding:11px 20px;text-decoration:none;font-size:14px;transition:all .2s}
.sidebar a:hover,.sidebar a.active{background:rgba(255,255,255,.18);color:#fff;border-left:4px solid #90caf9}
.sidebar a i{font-size:18px;width:22px}
.main-content{margin-left:240px;padding:24px}
.card{border:none;border-radius:12px;box-shadow:0 2px 12px rgba(0,0,0,.07)}
.topbar{background:#fff;border-radius:12px;padding:12px 20px;margin-bottom:20px;display:flex;justify-content:space-between;align-items:center;box-shadow:0 2px 8px rgba(0,0,0,.06)}
.btn-primary{background:linear-gradient(135deg,#1a237e,#1565c0);border:none}
.btn-primary:hover{opacity:.9}
</style>
