<?php
require_once '../includes/session.php';
demarrerSession();
session_destroy();
header('Location: /caisse_boutique/auth/login.php');
exit;
