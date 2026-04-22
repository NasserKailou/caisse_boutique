<?php
/**
 * Helper centralisé : retourne l'URL publique du logo de la boutique.
 * Usage : require_once '../includes/config_logo.php';
 * Puis   : echo $LOGO_URL;  // dans les <img src="...">
 */
if (!isset($db)) {
    // Si $db n'est pas encore disponible, on le crée
    require_once __DIR__ . '/../config/database.php';
    $db = getDB();
}

if (!isset($config) || !$config) {
    $configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $config    = $configRaw ?: [];
}

$LOGO_URL   = '';
$LOGO_PATH  = $config['logo_path'] ?? '';  // ex: "uploads/logo/logo.png"

if ($LOGO_PATH && file_exists(__DIR__ . '/../' . $LOGO_PATH)) {
    // Construit l'URL absolue depuis la racine web
    $proto      = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host       = $_SERVER['HTTP_HOST'];
    // Chemin de base = dossier caisse_boutique/ dans le serveur web
    $scriptDir  = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
    // On remonte jusqu'à caisse_boutique/
    $parts      = explode('/', trim($scriptDir, '/'));
    $base       = '';
    foreach ($parts as $p) {
        $base .= '/' . $p;
        if ($p === 'caisse_boutique') break;
    }
    $LOGO_URL = $proto . '://' . $host . $base . '/' . ltrim($LOGO_PATH, '/');
}

$NOM_BOUTIQUE = htmlspecialchars($config['nom_boutique'] ?? 'Ma Boutique');
$DEVISE       = htmlspecialchars($config['devise'] ?? 'FCFA');
