<?php
require_once 'includes/session.php';
demarrerSession();
if (!estConnecte()) { header('Location: auth/login.php'); }
elseif ($_SESSION['user_role']==='admin') { header('Location: admin/dashboard.php'); }
else { header('Location: vendeur/caisse.php'); }
exit;
