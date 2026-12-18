<?php
/**
 * Point d'entrée commun : à inclure en première ligne de chaque page.
 *   require_once __DIR__ . '/../includes/bootstrap.php';
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));
define('APP_NOM', 'kobi-Soft');                     // nom du logiciel
define('APP_EDITEUR', 'Kobi MultiServices');        // entreprise promotrice
define('APP_LOGO_EDITEUR', 'assets/img/kobi-multiservices.jpg');
define('APP_VERSION', '3.2.0');

date_default_timezone_set('Africa/Niamey');
mb_internal_encoding('UTF-8');

require_once APP_ROOT . '/config/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/roles.php';

// URL de base de l'application (ex : /caisse_boutique), détectée automatiquement
if (!defined('BASE_URL')) {
    // En ligne de commande (installation), on suppose l'application servie sous /<nom du dossier>
    $base = PHP_SAPI === 'cli' ? '/' . basename(APP_ROOT) : '';
    if (PHP_SAPI !== 'cli' && !empty($_SERVER['DOCUMENT_ROOT'])) {
        $docRoot = str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT']));
        $root    = str_replace('\\', '/', (string) realpath(APP_ROOT));
        if ($docRoot !== '' && stripos($root, $docRoot) === 0) {
            $base = substr($root, strlen($docRoot));
        }
    }
    define('BASE_URL', rtrim($base, '/'));
}

if (PHP_SAPI !== 'cli') {
    // En-têtes de sécurité (voir docs/12-securite.md). Toutes les ressources sont locales :
    // la politique de contenu n'autorise que l'application elle-même.
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header('Cross-Origin-Opener-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; "
         . "img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; frame-ancestors 'self'; "
         . "base-uri 'self'; form-action 'self'; object-src 'none'");
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000');
    }
    demarrerSession();
}
