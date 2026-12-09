<?php
require_once __DIR__ . '/../includes/bootstrap.php';

// Déconnexion uniquement en POST avec jeton CSRF (évite les déconnexions forcées par lien)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    audit('deconnexion');
    $_SESSION = [];
    session_destroy();
}
rediriger('auth/login.php');
