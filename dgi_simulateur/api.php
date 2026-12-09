<?php
/**
 * API HTTP du simulateur DGI.
 *
 *   GET  {base}/dgi_simulateur/api.php/status
 *   POST {base}/dgi_simulateur/api.php/invoice
 *   PUT  {base}/dgi_simulateur/api.php/invoice/{uid}/confirm
 *   PUT  {base}/dgi_simulateur/api.php/invoice/{uid}/cancel
 *   GET  {base}/dgi_simulateur/api.php/invoice/{uid}
 *   GET  {base}/dgi_simulateur/api.php/verify/{code}
 *
 * La route peut aussi être passée en paramètre : api.php?route=invoice
 * En-tête requis : Authorization: Bearer <jeton>   (ou X-Api-Key: <jeton>)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/Simulateur.php';

$route = $_SERVER['PATH_INFO'] ?? ($_GET['route'] ?? '');

$jeton = '';
$entetes = function_exists('getallheaders') ? array_change_key_case(getallheaders(), CASE_LOWER) : [];
$auth = $entetes['authorization'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
if (preg_match('/^Bearer\s+(\S+)$/i', $auth, $m)) {
    $jeton = $m[1];
} elseif (!empty($entetes['x-api-key'])) {
    $jeton = $entetes['x-api-key'];
}

$corps = null;
if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT'], true)) {
    $brut  = (string) file_get_contents('php://input');
    $corps = $brut === '' ? [] : json_decode($brut, true);
    if ($brut !== '' && !is_array($corps)) {
        json_reponse(['errorCode' => 'ERR_JSON', 'errorDesc' => 'Corps JSON invalide.'], 400);
    }
}

[$code, $reponse] = (new DgiSimulateur())->traiter($_SERVER['REQUEST_METHOD'], (string) $route, $corps, $jeton);
json_reponse($reponse, $code);
