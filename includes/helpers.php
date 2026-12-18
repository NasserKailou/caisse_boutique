<?php
/**
 * Fonctions utilitaires partagées (échappement, format, CSRF, JSON, paramètres, audit).
 */
declare(strict_types=1);

/** Échappement HTML. */
function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** URL absolue (depuis la racine web) d'un chemin de l'application. */
/**
 * Adresse d'une page de l'application, sans « .php » (cf. .htaccess) :
 *   url('caisse/ticket.php?id=3') → /caisse_boutique/caisse/ticket?id=3
 *   url('factures/index.php')     → /caisse_boutique/factures/
 * Un « .php » suivi de « / » (PATH_INFO, ex. dgi_simulateur/api.php/status) est conservé.
 * URL_PROPRES = false (config) rétablit les adresses en .php si le serveur n'a pas mod_rewrite.
 */
function url(string $chemin = ''): string
{
    $chemin = ltrim($chemin, '/');
    if (!defined('URL_PROPRES') || URL_PROPRES) {
        $chemin = preg_replace('~(^|/)index\.php(?=$|[?#])~', '$1', $chemin);
        $chemin = preg_replace('~\.php(?=$|[?#])~', '', $chemin);
    }
    return BASE_URL . '/' . $chemin;
}

function rediriger(string $chemin): never
{
    header('Location: ' . url($chemin));
    exit;
}

// ---------------------------------------------------------------------
//  Paramètres (table clé / valeur)
// ---------------------------------------------------------------------
function parametres(bool $recharger = false): array
{
    static $cache = null;
    if ($cache === null || $recharger) {
        $cache = [];
        foreach (getDB()->query('SELECT cle, valeur FROM parametres') as $r) {
            $cache[$r['cle']] = $r['valeur'];
        }
    }
    return $cache;
}

function param(string $cle, ?string $defaut = null): ?string
{
    $p = parametres();
    return array_key_exists($cle, $p) && $p[$cle] !== null ? $p[$cle] : $defaut;
}

function param_definir(string $cle, ?string $valeur): void
{
    getDB()->prepare('INSERT INTO parametres (cle, valeur) VALUES (:c, :v)
                      ON DUPLICATE KEY UPDATE valeur = VALUES(valeur)')
           ->execute([':c' => $cle, ':v' => $valeur]);
    parametres(true);
}

// ---------------------------------------------------------------------
//  Formats
// ---------------------------------------------------------------------
function devise(): string
{
    return param('devise', 'FCFA') ?? 'FCFA';
}

/** Montant : 12 500 FCFA (le franc CFA n'a pas de centimes). */
function money(float|int|string|null $n, bool $avecDevise = true): string
{
    $s = number_format((float) $n, 0, ',', ' ');
    return $avecDevise ? $s . ' ' . devise() : $s;
}

/** Quantité : 3 · 1,250 kg · 0,500 L */
function fmt_qte(float|int|string $q, string $unite = 'piece'): string
{
    $q = (float) $q;
    if ($unite === 'piece') {
        return rtrim(rtrim(number_format($q, 3, ',', ' '), '0'), ',');
    }
    return number_format($q, 3, ',', ' ') . ($unite === 'kg' ? ' kg' : ' L');
}

function fmt_date(?string $d, bool $heure = true): string
{
    if (!$d) return '—';
    $t = strtotime($d);
    return $heure ? date('d/m/Y H:i', $t) : date('d/m/Y', $t);
}

// ---------------------------------------------------------------------
//  CSRF
// ---------------------------------------------------------------------
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}

/** Vérifie le jeton (champ « csrf » ou en-tête X-CSRF-Token). */
function csrf_verifier(): void
{
    $recu = $_POST['csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($recu) || !hash_equals($_SESSION['csrf'] ?? '', $recu)) {
        if (requete_json()) {
            json_reponse(['ok' => false, 'message' => 'Session expirée, rechargez la page.'], 419);
        }
        http_response_code(419);
        exit('Jeton de sécurité invalide. Rechargez la page et réessayez.');
    }
}

// ---------------------------------------------------------------------
//  JSON
// ---------------------------------------------------------------------
function requete_json(): bool
{
    return str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')
        || str_contains($_SERVER['CONTENT_TYPE'] ?? '', 'application/json');
}

function json_reponse(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function corps_json(): array
{
    $d = json_decode((string) file_get_contents('php://input'), true);
    return is_array($d) ? $d : [];
}

// ---------------------------------------------------------------------
//  Messages flash
// ---------------------------------------------------------------------
function flash(string $msg, string $type = 'success'): void
{
    $_SESSION['flash'][] = ['msg' => $msg, 'type' => $type];
}

function afficher_flash(): string
{
    $html = '';
    $icones = ['success' => 'check-circle-fill', 'danger' => 'exclamation-octagon-fill',
               'warning' => 'exclamation-triangle-fill', 'info' => 'info-circle-fill'];
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $type = $f['type'];
        $html .= '<div class="alert alert-' . e($type) . ' alert-dismissible fade show d-flex align-items-center gap-2" role="alert">'
               . '<i class="bi bi-' . ($icones[$type] ?? 'info-circle-fill') . '" aria-hidden="true"></i>'
               . '<div>' . e($f['msg']) . '</div>'
               . '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button></div>';
    }
    unset($_SESSION['flash']);
    return $html;
}

// ---------------------------------------------------------------------
//  Divers
// ---------------------------------------------------------------------
/**
 * Écrit une ligne CSV sans risque d'« injection de formule » : un texte saisi (nom de produit, de patient…)
 * qui commence par = + - @ serait exécuté comme formule par Excel ; il est préfixé d'une apostrophe.
 * Les nombres (y compris négatifs) sont écrits tels quels.
 */
function csv_ligne($flux, array $valeurs, string $separateur = ';'): void
{
    $valeurs = array_map(static function ($v) {
        if (is_string($v) && $v !== '' && !is_numeric($v) && preg_match('/^[=+\-@\t\r]/', $v)) return "'" . $v;
        return $v;
    }, $valeurs);
    fputcsv($flux, $valeurs, $separateur);
}

/** Règle des mots de passe : 8 caractères au moins, une lettre et un chiffre, différent de l'identifiant. Null si conforme. */
function probleme_mot_de_passe(string $mdp, string $identifiant = ''): ?string
{
    if (mb_strlen($mdp) < 8) return 'Mot de passe : 8 caractères minimum.';
    if (mb_strlen($mdp) > 72) return 'Mot de passe : 72 caractères maximum.';
    if (!preg_match('/\pL/u', $mdp) || !preg_match('/\d/', $mdp)) return 'Mot de passe : au moins une lettre et un chiffre.';
    if ($identifiant !== '' && mb_stripos($mdp, $identifiant) !== false) return 'Le mot de passe ne doit pas contenir l\'identifiant.';
    return null;
}

/** Code PIN facile à deviner : chiffres identiques, suite croissante ou décroissante, codes les plus courants. */
function pin_faible(string $pin): bool
{
    if (preg_match('/^(\d)\1+$/', $pin)) return true;
    if (str_contains('01234567890', $pin) || str_contains('09876543210', $pin)) return true;
    return in_array($pin, ['1212', '2580', '0852', '1004', '2000', '6969', '1122', '1313'], true);
}

function ip_client(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 45);
}

/** Trace une action sensible dans le journal d'audit. */
function audit(string $action, string $details = ''): void
{
    try {
        getDB()->prepare('INSERT INTO journal (utilisateur_id, action, details, ip) VALUES (:u, :a, :d, :ip)')
               ->execute([':u' => $_SESSION['uid'] ?? null, ':a' => $action,
                          ':d' => mb_substr($details, 0, 500), ':ip' => ip_client()]);
    } catch (Throwable $t) {
        error_log('audit: ' . $t->getMessage());
    }
}

/**
 * Prochain numéro de facture, sans trou ni doublon.
 * À appeler DANS une transaction (verrou FOR UPDATE sur la séquence).
 */
// ---------------------------------------------------------------------
//  Types de facture normalisés (SFE Niger)
// ---------------------------------------------------------------------
const TYPES_FACTURE = [
    'FV' => 'Facture de vente',
    'FT' => "Facture d'acompte",
    'FA' => "Facture d'avoir",
    'EV' => "Facture de vente à l'exportation",
    'ET' => "Facture d'acompte à l'exportation",
    'EA' => "Facture d'avoir à l'exportation",
];
/** Groupes de taxe admis sur une facture à l'exportation. */
const GROUPES_EXPORT = ['A', 'F', 'H'];
/** Groupes hors base du précompte ISB (consignation, dépôts, débours). */
const GROUPES_HORS_ISB = ['I', 'J', 'K'];

function libelle_type_facture(string $t): string { return TYPES_FACTURE[$t] ?? $t; }
/** Avoir (FA ou EA) : montants négatifs dans les états. */
function est_avoir(?string $t): bool { return $t === 'FA' || $t === 'EA'; }
/** Facture de vente ou d'acompte, nationale ou à l'exportation. */
function est_type_vente(?string $t): bool { return in_array($t, ['FV', 'FT', 'EV', 'ET'], true); }
function est_export(?string $t): bool { return in_array($t, ['EV', 'ET', 'EA'], true); }
/** Type de l'avoir qui annule une facture : EA pour l'exportation, FA sinon. */
function type_avoir_pour(string $t): string { return est_export($t) ? 'EA' : 'FA'; }
/** Fragments SQL réutilisables. */
function sql_types_avoir(string $col = 'v.type'): string { return "$col IN ('FA','EA')"; }
function sql_types_vente(string $col = 'v.type'): string { return "$col IN ('FV','FT','EV','ET')"; }

function prochain_numero(string $type): string
{
    return prochain_code($type, true);
}

/** Groupes de taxe indexés par code. */
function groupes_taxe(bool $tous = false): array
{
    $sql = 'SELECT code, libelle, taux, actif FROM groupes_taxe' . ($tous ? '' : ' WHERE actif = 1') . ' ORDER BY code';
    $res = [];
    foreach (getDB()->query($sql) as $g) {
        $res[$g['code']] = $g;
    }
    return $res;
}

/** URL du logo de la boutique, ou chaîne vide. */
function logo_url(): string
{
    $chemin = param('logo', '');
    return ($chemin && is_file(APP_ROOT . '/' . $chemin)) ? url($chemin) : '';
}

// ---------------------------------------------------------------------
//  Thème : couleur de marque paramétrable
// ---------------------------------------------------------------------
function hex_rgb(string $hex): array
{
    $hex = ltrim($hex, '#');
    return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
}

function rgb_hex(array $c): string
{
    return sprintf('#%02x%02x%02x', ...array_map(fn($v) => max(0, min(255, (int) round($v))), $c));
}

/** Luminance relative WCAG. */
function luminance(array $c): float
{
    $l = array_map(function ($v) { $v /= 255; return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4; }, $c);
    return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
}

function melanger(array $c, array $avec, float $t): array
{
    return [$c[0] + ($avec[0] - $c[0]) * $t, $c[1] + ($avec[1] - $c[1]) * $t, $c[2] + ($avec[2] - $c[2]) * $t];
}

/**
 * Variables CSS de la couleur de marque. La couleur est assombrie si besoin
 * pour garantir un contraste ≥ 4,5:1 avec le texte blanc (WCAG AA).
 */
/**
 * Signature du logiciel : « kobi-Soft — une solution Kobi MultiServices » avec le logo de l'éditeur.
 * $variante : 'clair' (fond clair) ou 'sombre' (logo posé sur une pastille blanche).
 */
function signature_editeur(string $variante = 'clair'): string
{
    return '<div class="signature-editeur ' . ($variante === 'sombre' ? 'sombre' : '') . '">'
         . '<img src="' . e(url(APP_LOGO_EDITEUR)) . '" alt="' . e(APP_EDITEUR) . '" width="64" height="40">'
         . '<span><strong>' . e(APP_NOM) . '</strong> v' . e(APP_VERSION) . '<br>une solution ' . e(APP_EDITEUR) . '</span></div>';
}

function theme_css(): string
{
    $hex = (string) param('couleur_principale', '#047857');
    if (!preg_match('/^#[0-9a-fA-F]{6}$/', $hex)) $hex = '#047857';
    $c = hex_rgb($hex);
    for ($i = 0; $i < 20 && (1.05 / (luminance($c) + 0.05)) < 4.5; $i++) {
        $c = melanger($c, [0, 0, 0], 0.08);
    }
    $brand = rgb_hex($c);
    $hover = rgb_hex(melanger($c, [0, 0, 0], 0.18));
    $ink   = rgb_hex(melanger($c, [0, 0, 0], 0.45));
    $soft  = rgb_hex(melanger($c, [255, 255, 255], 0.92));
    $rgb   = implode(', ', array_map('intval', $c));
    return "<style>:root{--c-brand:$brand;--c-brand-hover:$hover;--c-brand-ink:$ink;--c-brand-soft:$soft;"
         . "--bs-primary-rgb:$rgb;--bs-link-color-rgb:$rgb;--c-brand-rgb:$rgb}</style>";
}

/** Opérateurs Mobile Money proposés à la caisse. */
function operateurs_mobile_money(): array
{
    $l = array_filter(array_map('trim', explode(',', (string) param('operateurs_mm', 'Airtel Money,Moov Money,Zamani Cash'))));
    return array_values($l) ?: ['Mobile Money'];
}

function libelle_paiement(string $mode): string
{
    return ['especes' => 'Espèces', 'mobile_money' => 'Mobile Money', 'carte' => 'Carte bancaire',
            'cheque' => 'Chèque', 'virement' => 'Virement bancaire', 'credit' => 'À crédit (à régler)',
            'tiers_payant' => 'Tiers payant'][$mode] ?? $mode;
}

/** Taux en pourcentage : 80 % · 12,5 % */
function fmt_taux(float|int|string|null $t): string
{
    return rtrim(rtrim(number_format((float) $t, 2, ',', ' '), '0'), ',') . ' %';
}

/**
 * Numéro de document séquentiel (dossier patient, consultation, réception…).
 *   prochain_code('C', true)  → C-2026-000001   (remis à zéro chaque année)
 *   prochain_code('P', false) → P-000001
 * À appeler dans une transaction pour garantir l'absence de doublon.
 */
function prochain_code(string $prefixe, bool $annuel = true): string
{
    $db  = getDB();
    $nom = $annuel ? $prefixe . '-' . date('Y') : $prefixe;
    $db->prepare('INSERT IGNORE INTO sequences (nom, valeur) VALUES (:n, 0)')->execute([':n' => $nom]);
    $st = $db->prepare('SELECT valeur FROM sequences WHERE nom = :n FOR UPDATE');
    $st->execute([':n' => $nom]);
    $val = (int) $st->fetchColumn() + 1;
    $db->prepare('UPDATE sequences SET valeur = :v WHERE nom = :n')->execute([':v' => $val, ':n' => $nom]);
    return sprintf('%s-%06d', $nom, $val);
}

/** Âge en années à partir de la date de naissance (ou de l'âge déclaré). */
function age_patient(array $p): ?int
{
    if (!empty($p['date_naissance'])) {
        return (int) (new DateTime($p['date_naissance']))->diff(new DateTime())->y;
    }
    if ($p['age_declare'] !== null && $p['age_declare'] !== '') {
        return (int) $p['age_declare'] + max(0, (int) date('Y') - (int) ($p['annee_age'] ?: date('Y')));
    }
    return null;
}

function nom_patient(array $p): string
{
    return trim(mb_strtoupper((string) $p['nom']) . ' ' . (string) ($p['prenom'] ?? ''));
}

/** Libellé de module (alimentation, pharmacie, clinique). */
function libelle_module(string $m): string
{
    return ['alimentation' => 'Alimentation', 'pharmacie' => 'Pharmacie', 'clinique' => 'Clinique', 'facturation' => 'Factures clients'][$m] ?? $m;
}

/** Valeur décimale saisie en français (« 12,5 ») ou vide → null. */
function decimal_ou_null(mixed $v): ?float
{
    $v = trim(str_replace([' ', ','], ['', '.'], (string) $v));
    return $v === '' || !is_numeric($v) ? null : (float) $v;
}
