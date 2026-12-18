<?php
/**
 * Authentification et contrôle d'accès.
 * Rôles et permissions : voir includes/roles.php.
 */
declare(strict_types=1);

const SESSION_DUREE_ADMIN   = 3600;      // 1 h d'inactivité
const SESSION_DUREE_VENDEUR = 43200;     // 12 h (une journée de caisse)
const MAX_TENTATIVES        = 5;         // par IP…
const FENETRE_TENTATIVES    = 900;       // …sur 15 minutes
const MAX_ECHECS_COMPTE     = 10;        // par compte (toutes IP confondues) sur la même fenêtre

function demarrerSession(): void
{
    if (session_status() !== PHP_SESSION_NONE) {
        return;
    }
    // Identifiant de session refusé s'il n'a pas été créé par le serveur ; cookie seul (jamais dans l'URL)
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    session_name('CAISSEALIM');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();

    // Expiration sur inactivité
    if (isset($_SESSION['uid'])) {
        $duree = role_admin($_SESSION['role'] ?? '') ? SESSION_DUREE_ADMIN : SESSION_DUREE_VENDEUR;
        if (time() - ($_SESSION['vu'] ?? 0) > $duree) {
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['flash'][] = ['msg' => 'Session expirée, reconnectez-vous.', 'type' => 'warning'];
        } elseif (!compte_toujours_valide()) {
            // Compte désactivé, supprimé ou dont le profil a changé : la session ouverte est fermée
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['flash'][] = ['msg' => 'Votre compte a été modifié ou désactivé : reconnectez-vous.', 'type' => 'warning'];
        } else {
            $_SESSION['vu'] = time();
        }
    }
}

/** Le compte de la session existe-t-il encore, actif et avec le même profil ? (vérifié à chaque requête) */
function compte_toujours_valide(): bool
{
    try {
        $st = getDB()->prepare('SELECT role FROM utilisateurs WHERE id = :id AND actif = 1');
        $st->execute([':id' => (int) $_SESSION['uid']]);
        $role = $st->fetchColumn();
        return $role !== false && $role === ($_SESSION['role'] ?? '');
    } catch (Throwable $t) {
        error_log('compte_toujours_valide: ' . $t->getMessage());
        return true;   // base momentanément indisponible : la page affichera l'erreur elle-même
    }
}

/** Utilisateur connecté (ou null). */
function utilisateur(): ?array
{
    if (empty($_SESSION['uid'])) return null;
    return [
        'id'     => (int) $_SESSION['uid'],
        'nom'    => $_SESSION['nom'] ?? '',
        'prenom' => $_SESSION['prenom'] ?? '',
        'role'   => $_SESSION['role'] ?? '',
        'guichet'=> $_SESSION['guichet'] ?? null,
    ];
}

function est_admin(): bool
{
    return role_admin($_SESSION['role'] ?? '');
}

/**
 * Exige un des rôles donnés, sinon redirige (pages) ou renvoie 401/403 (API JSON).
 * L'administrateur a accès à tout (y compris la caisse, pour les tests).
 */
function exiger_role(string ...$roles): array
{
    $u = utilisateur();
    if (!$u) {
        if (requete_json()) json_reponse(['ok' => false, 'message' => 'Non connecté.'], 401);
        memoriser_retour();
        rediriger('auth/login.php');
    }
    if (!role_admin($u['role']) && !in_array($u['role'], $roles, true)) {
        if (requete_json()) json_reponse(['ok' => false, 'message' => 'Accès refusé.'], 403);
        rediriger(page_accueil($u['role']));
    }
    return $u;
}

/** Retient la page demandée (GET) pour y revenir après la connexion (ex. borne, écran d'appel). */
function memoriser_retour(): void
{
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $uri !== '' && !str_contains($uri, '/auth/')) {
        $_SESSION['apres_login'] = $uri;
    }
}

/** Après connexion : page mémorisée (même application) sinon page d'accueil du rôle. */
function rediriger_apres_login(string $role): never
{
    $retour = (string) ($_SESSION['apres_login'] ?? '');
    unset($_SESSION['apres_login']);
    $base = rtrim(BASE_URL, '/') . '/';
    if ($retour !== '' && str_starts_with($retour, $base) && !str_contains($retour, '//')) {
        header('Location: ' . $retour);
        exit;
    }
    rediriger(page_accueil($role));
}

function connecter(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['uid']    = (int) $user['id'];
    $_SESSION['nom']    = $user['nom'];
    $_SESSION['prenom'] = $user['prenom'];
    $_SESSION['role']   = $user['role'];
    $_SESSION['guichet']= $user['guichet'] ?? null;
    $_SESSION['vu']     = time();
    getDB()->prepare('UPDATE utilisateurs SET derniere_connexion = NOW() WHERE id = :id')
           ->execute([':id' => $user['id']]);
    effacer_echecs($user['username']);
    audit('connexion', $user['username'] . ' (' . $user['role'] . ')');
}

// ---------------------------------------------------------------------
//  Anti force-brute
// ---------------------------------------------------------------------
function trop_de_tentatives(?string $identifiant = null): bool
{
    $st = getDB()->prepare('SELECT COUNT(*) FROM connexions_echouees
                            WHERE ip = :ip AND created_at > (NOW() - INTERVAL :s SECOND)');
    $st->execute([':ip' => ip_client(), ':s' => FENETRE_TENTATIVES]);
    if ((int) $st->fetchColumn() >= MAX_TENTATIVES) return true;
    return $identifiant !== null && compte_verrouille($identifiant);
}

/** Trop d'échecs sur ce compte, d'où qu'ils viennent (protège les codes PIN courts contre les essais répartis). */
function compte_verrouille(string $identifiant): bool
{
    $st = getDB()->prepare('SELECT COUNT(*) FROM connexions_echouees
                            WHERE identifiant = :i AND created_at > (NOW() - INTERVAL :s SECOND)');
    $st->execute([':i' => mb_substr($identifiant, 0, 50), ':s' => FENETRE_TENTATIVES]);
    return (int) $st->fetchColumn() >= MAX_ECHECS_COMPTE;
}

/** Durée de vérification constante quand le compte n'existe pas (ne révèle pas les identifiants valides). */
function verification_factice(string $secret): void
{
    static $leurre = null;
    $leurre ??= password_hash('leurre-' . bin2hex(random_bytes(4)), PASSWORD_DEFAULT);
    password_verify($secret, $leurre);
}

function enregistrer_echec(string $identifiant): void
{
    getDB()->prepare('INSERT INTO connexions_echouees (identifiant, ip) VALUES (:i, :ip)')
           ->execute([':i' => mb_substr($identifiant, 0, 50), ':ip' => ip_client()]);
    audit('connexion_echec', $identifiant);
}

function effacer_echecs(?string $identifiant = null): void
{
    getDB()->prepare('DELETE FROM connexions_echouees WHERE ip = :ip')->execute([':ip' => ip_client()]);
    if ($identifiant !== null) {
        getDB()->prepare('DELETE FROM connexions_echouees WHERE identifiant = :i')->execute([':i' => mb_substr($identifiant, 0, 50)]);
    }
}
