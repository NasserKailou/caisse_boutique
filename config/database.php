<?php
/**
 * Connexion à la base de données.
 * Pour surcharger ces valeurs sans modifier le dépôt, créez config/local.php
 * (ignoré par git) qui définit les mêmes constantes.
 */
if (is_file(__DIR__ . '/local.php')) {
    require_once __DIR__ . '/local.php';
}
defined('DB_HOST')    || define('DB_HOST',    'localhost');
defined('DB_NAME')    || define('DB_NAME',    'caisse_alimentation');
defined('DB_USER')    || define('DB_USER',    'root');
defined('DB_PASS')    || define('DB_PASS',    '');
defined('DB_CHARSET') || define('DB_CHARSET', 'utf8mb4');

function getDB(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET;
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]);
        } catch (PDOException $e) {
            error_log('Connexion BDD impossible : ' . $e->getMessage());
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, "Connexion BDD impossible : {$e->getMessage()}\n");
                exit(1);
            }
            http_response_code(503);
            die('<div style="font-family:system-ui;padding:2rem;color:#991b1b"><h2>Base de données indisponible</h2>'
              . '<p>Vérifiez que MySQL est démarré et que l\'installation a été faite (<code>php install/install.php</code>).</p></div>');
        }
    }
    return $pdo;
}
