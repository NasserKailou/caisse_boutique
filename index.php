<?php
require_once __DIR__ . '/includes/bootstrap.php';
$u = utilisateur();
rediriger($u ? page_accueil($u['role']) : 'auth/login.php');
