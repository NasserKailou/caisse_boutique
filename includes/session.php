<?php
function demarrerSession(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params(['lifetime'=>0,'path'=>'/','httponly'=>true,'samesite'=>'Strict']);
        session_start();
    }
}
function estConnecte(): bool { demarrerSession(); return isset($_SESSION['user_id']); }
function exigerConnexion(): void {
    if (!estConnecte()) { header('Location: /caisse_boutique/auth/login.php'); exit; }
}
function exigerAdmin(): void {
    exigerConnexion();
    if ($_SESSION['user_role'] !== 'admin') { header('Location: /caisse_boutique/vendeur/caisse.php'); exit; }
}
function exigerVendeur(): void {
    exigerConnexion();
    if (!in_array($_SESSION['user_role'], ['admin','vendeur'])) {
        header('Location: /caisse_boutique/auth/login.php'); exit;
    }
}
function utilisateurConnecte(): array {
    return ['id'=>$_SESSION['user_id']??null,'nom'=>$_SESSION['user_nom']??'',
            'prenom'=>$_SESSION['user_prenom']??'','role'=>$_SESSION['user_role']??''];
}
function csrfToken(): string {
    if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf_token'];
}
function verifierCsrf(): void {
    if (!hash_equals($_SESSION['csrf_token']??'', $_POST['csrf_token']??'')) {
        http_response_code(403); die('Token CSRF invalide.');
    }
}
function flash(string $msg, string $type='success'): void {
    $_SESSION['flash'] = ['msg'=>$msg,'type'=>$type];
}
function afficherFlash(): string {
    if (!isset($_SESSION['flash'])) return '';
    $f = $_SESSION['flash']; unset($_SESSION['flash']);
    $icons = ['success'=>'check-circle-fill','danger'=>'exclamation-triangle-fill',
              'warning'=>'exclamation-circle-fill','info'=>'info-circle-fill'];
    $icon = $icons[$f['type']] ?? 'info-circle-fill';
    return '<div class="alert alert-'.$f['type'].' alert-dismissible fade show" role="alert">'
        .'<i class="bi bi-'.$icon.' me-2"></i>'.htmlspecialchars($f['msg'])
        .'<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>';
}
