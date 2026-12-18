<?php
/**
 * Rôles, permissions et modules activés.
 *
 * Le super administrateur (compte de l'éditeur, Kobi MultiServices) a tous les droits de
 * l'administrateur et, seul, règle les modules actifs et l'identité du client (nom, NIF,
 * logo, en-têtes), les taxes et la remise à zéro.
 * L'administrateur a tous les autres droits. Les autres rôles reçoivent des
 * permissions précises, valables seulement si le module concerné est activé
 * (Paramètres › Modules : alimentation, pharmacie, clinique).
 */
declare(strict_types=1);

const ROLES = [
    'superadmin' => 'Super administrateur (éditeur)',
    'admin'      => 'Administrateur',
    'caissier'   => 'Caissier (vend et encaisse)',
    'vendeur'    => 'Vendeur (prépare, envoie à la caisse)',
    'pharmacien' => 'Pharmacien',
    'accueil'    => 'Accueil / secrétariat',
    'medecin'    => 'Médecin',
    'infirmier'  => 'Infirmier(ère)',
    'laborantin' => 'Laborantin',
];

const MODULES = [
    'alimentation' => ['Alimentation', 'basket2'],
    'pharmacie'    => ['Pharmacie', 'capsule'],
    'clinique'     => ['Clinique / cabinet médical', 'heart-pulse'],
    'facturation'  => ['Factures clients', 'file-earmark-text'],
];

/** Permission => rôles autorisés (en plus de l'administrateur). */
const PERMISSIONS = [
    'caisse.alimentation'   => ['caissier', 'vendeur'],           // écran de caisse (le vendeur y prépare les paniers)
    'caisse.pharmacie'      => ['caissier', 'vendeur', 'pharmacien'],
    'caisse.encaisser'      => ['caissier', 'pharmacien'],        // encaisser et émettre la facture certifiée
    'ventes.annuler'        => ['caissier', 'pharmacien'],        // annuler une facture (avoir) — si autorisé dans les paramètres
    'factures.situation'    => ['caissier', 'pharmacien', 'accueil'],   // factures, situation, rapports imprimables
    'pharmacie.catalogue'   => ['pharmacien'],
    'pharmacie.stock'       => ['pharmacien'],
    'file.guichet'          => ['caissier', 'vendeur', 'pharmacien', 'accueil', 'medecin', 'infirmier', 'laborantin'],
    'file.borne'            => ['caissier', 'vendeur', 'pharmacien', 'accueil'],
    'clinique.patients'     => ['accueil', 'caissier', 'medecin', 'infirmier', 'laborantin'],
    'clinique.consultations'=> ['accueil', 'caissier', 'medecin', 'infirmier', 'laborantin'],
    'clinique.creer'        => ['accueil', 'caissier'],           // nouvelle consultation + encaissement
    'clinique.facturer'     => ['accueil', 'caissier'],           // encaisser examens / soins
    'clinique.prescrire'    => ['accueil', 'caissier', 'medecin', 'infirmier'],   // ajouter examens / soins
    'clinique.medical'      => ['medecin'],                       // observation, diagnostic, ordonnance
    'clinique.constantes'   => ['medecin', 'infirmier'],
    'clinique.dossier'      => ['medecin', 'infirmier'],          // antécédents, historique médical
    'clinique.examens'      => ['medecin', 'laborantin'],         // saisie des résultats
    'clinique.soins'        => ['medecin', 'infirmier'],          // réalisation des soins
    'clinique.rdv'          => ['accueil', 'medecin'],
    'facturation.factures'  => [],                                // factures clients A4 : administrateurs
];

/** Profils d'administration : l'administrateur et le super administrateur (éditeur). */
function role_admin(string $role): bool
{
    return $role === 'admin' || $role === 'superadmin';
}

function role_libelle(string $role): string
{
    return ROLES[$role] ?? $role;
}

/** Modules activés pour l'établissement. */
function modules_actifs(): array
{
    $m = array_filter(array_map('trim', explode(',', (string) param('modules_actifs', 'alimentation,pharmacie,clinique'))));
    return array_values(array_intersect(array_keys(MODULES), $m)) ?: ['alimentation'];
}

function module_actif(string $module): bool
{
    return in_array($module, modules_actifs(), true);
}

/** Module concerné par une permission. */
function module_de_permission(string $perm): ?string
{
    return match (true) {
        $perm === 'caisse.alimentation'                                       => 'alimentation',
        $perm === 'caisse.pharmacie' || str_starts_with($perm, 'pharmacie.')  => 'pharmacie',
        str_starts_with($perm, 'clinique.')                                   => 'clinique',
        str_starts_with($perm, 'facturation.')                                => 'facturation',
        default                                                               => null,
    };
}

function peut(string $perm, ?array $u = null): bool
{
    $u ??= utilisateur();
    if (!$u) return false;
    $module = module_de_permission($perm);
    if ($module && !module_actif($module)) return false;
    if ($perm === 'superadmin') return $u['role'] === 'superadmin';
    if ($perm === 'admin') return role_admin($u['role']);
    if ($perm === 'ventes.annuler' && !role_admin($u['role']) && param('annulation_caissier', '1') !== '1') return false;
    if (role_admin($u['role'])) return true;
    return in_array($u['role'], PERMISSIONS[$perm] ?? [], true);
}

/** Exige une des permissions (pages : redirection ; API JSON : 401 / 403). */
function exiger_perm(string ...$perms): array
{
    $u = utilisateur();
    if (!$u) {
        if (requete_json()) json_reponse(['ok' => false, 'message' => 'Non connecté.'], 401);
        memoriser_retour();
        rediriger('auth/login.php');
    }
    // Page d'un module désactivé (dossier pharmacie/, clinique/, facturation/) : page dédiée, quel que soit le profil
    require_once __DIR__ . '/module_inactif.php';
    $modulePage = module_de_page();
    if ($modulePage !== null && !module_actif($modulePage)) module_inactif($modulePage, $u);
    foreach ($perms as $p) {
        if (peut($p, $u)) return $u;
    }
    // Refus dû uniquement à des modules désactivés (ex. caisse pharmacie) : même page dédiée
    $modules = array_map('module_de_permission', $perms);
    if (!in_array(null, $modules, true)) {
        $inactifs = array_values(array_filter($modules, fn($m) => !module_actif($m)));
        if (count($inactifs) === count($modules)) module_inactif($inactifs[0], $u);
    }
    audit('acces_refuse', mb_substr(strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') . ' — ' . implode(', ', $perms), 0, 300));
    if (requete_json()) json_reponse(['ok' => false, 'message' => 'Accès refusé.'], 403);
    flash('Accès refusé : cette page n\'est pas ouverte à votre profil.', 'warning');
    rediriger(page_accueil($u['role']));
}

/** Page d'arrivée après connexion, selon le rôle et les modules activés. */
function page_accueil(string $role): string
{
    $m = modules_actifs();
    $clinique = in_array('clinique', $m, true);
    return match (true) {
        role_admin($role)                                         => 'admin/index.php',
        in_array($role, ['caissier', 'vendeur'], true) && !in_array('alimentation', $m, true) && in_array('pharmacie', $m, true)
                                                                  => 'caisse/index.php?module=pharmacie',
        $role === 'pharmacien' && in_array('pharmacie', $m, true) => 'caisse/index.php?module=pharmacie',
        $role === 'accueil' && $clinique                          => 'clinique/consultations.php',
        $role === 'medecin' && $clinique                          => 'clinique/index.php',
        $role === 'infirmier' && $clinique                        => 'clinique/soins.php',
        $role === 'laborantin' && $clinique                       => 'clinique/laboratoire.php',
        in_array('alimentation', $m, true)                        => 'caisse/index.php',
        in_array('pharmacie', $m, true)                           => 'caisse/index.php?module=pharmacie',
        default                                                   => 'clinique/consultations.php',
    };
}

/** Première page de gestion (hors caisse) accessible à l'utilisateur. */
function page_gestion(): string
{
    foreach (menu_gestion() as $items) {
        foreach ($items as $i) {
            if (!str_starts_with($i[0], 'caisse/')) return $i[0];
        }
    }
    return page_accueil(utilisateur()['role'] ?? '');
}

/** Fiche « personnel » (médecin, infirmier…) liée au compte connecté. */
function personnel_connecte(): ?array
{
    $u = utilisateur();
    if (!$u) return null;
    static $cache = [];
    if (!array_key_exists($u['id'], $cache)) {
        $st = getDB()->prepare('SELECT * FROM personnel WHERE utilisateur_id = :u AND actif = 1 LIMIT 1');
        $st->execute([':u' => $u['id']]);
        $cache[$u['id']] = $st->fetch() ?: null;
    }
    return $cache[$u['id']];
}

/**
 * Menu de l'espace de gestion : [section => [[chemin, icône, libellé, permission, compteur]]].
 * Seules les entrées autorisées pour l'utilisateur sont renvoyées.
 */
function menu_gestion(): array
{
    $db = getDB();
    $compte = static function (string $sql) use ($db): int {
        try { return (int) $db->query($sql)->fetchColumn(); } catch (Throwable) { return 0; }
    };
    $estAdmin = peut('admin');

    $menu = [
        'Pilotage' => [
            ['admin/index.php',    'speedometer2',   'Tableau de bord', 'admin', 0],
            ['admin/ventes.php',   'receipt',        'Factures certifiées', 'admin',
                $estAdmin ? $compte("SELECT COUNT(*) FROM ventes WHERE statut_dgi <> 'certifiee'") : 0],
            ['factures/index.php', 'receipt-cutoff', 'Factures & situation', 'factures.situation', 0],
            ['admin/rapports.php', 'bar-chart-line', 'Rapports', 'admin', 0],
        ],
        'Alimentation' => [
            ['caisse/index.php',     'display',  'Caisse', 'caisse.alimentation', 0],
            ['admin/produits.php',   'box-seam', 'Produits', 'admin', 0],
            ['admin/categories.php', 'tags',     'Catégories', 'admin', 0],
            ['admin/stock.php',      'boxes',    'Stock', 'admin',
                $estAdmin ? $compte("SELECT COUNT(*) FROM produits WHERE module = 'alimentation' AND actif = 1 AND stock <= stock_alerte") : 0],
            ['admin/etiquettes.php', 'upc',      'Étiquettes', 'admin', 0],
        ],
        'Pharmacie' => [
            ['caisse/index.php?module=pharmacie', 'capsule',      'Comptoir / caisse', 'caisse.pharmacie', 0],
            ['pharmacie/produits.php',            'capsule-pill', 'Médicaments', 'pharmacie.catalogue', 0],
            ['pharmacie/receptions.php',          'truck',        'Réceptions', 'pharmacie.stock', 0],
            ['pharmacie/peremptions.php',         'calendar-x',   'Lots & péremptions', 'pharmacie.stock',
                peut('pharmacie.stock') ? $compte('SELECT COUNT(*) FROM lots WHERE quantite > 0 AND date_peremption <= (CURDATE() + INTERVAL '
                                                  . (int) param('pharma_alerte_jours', '90') . ' DAY)') : 0],
            ['pharmacie/fournisseurs.php',        'building',     'Fournisseurs', 'pharmacie.stock', 0],
        ],
        'Clinique' => [
            ['clinique/index.php',         'clipboard2-pulse', 'Mes patients du jour', 'clinique.medical', 0],
            ['clinique/consultations.php', 'journal-medical',  'Consultations', 'clinique.consultations', 0],
            ['clinique/patients.php',      'person-vcard',     'Patients', 'clinique.patients', 0],
            ['clinique/laboratoire.php',   'eyedropper',       'Laboratoire', 'clinique.examens',
                peut('clinique.examens') ? $compte("SELECT COUNT(*) FROM prestations WHERE type = 'examen' AND statut = 'facturee' AND realise = 0") : 0],
            ['clinique/soins.php',         'bandaid',          'Soins', 'clinique.soins',
                peut('clinique.soins') ? $compte("SELECT COUNT(*) FROM prestations WHERE type = 'soin' AND statut = 'facturee' AND realise = 0") : 0],
            ['clinique/rdv.php',           'calendar-week',    'Rendez-vous', 'clinique.rdv', 0],
            ['clinique/rapports.php',      'file-earmark-bar-graph', 'Situation & tiers payant', 'admin', 0],
            ['clinique/actes.php',         'list-check',       'Actes & tarifs', 'admin', 0],
            ['clinique/personnel.php',     'person-badge',     'Personnel soignant', 'admin', 0],
        ],
        'Factures clients' => [
            ['facturation/nouvelle.php', 'file-earmark-plus', 'Nouvelle facture', 'facturation.factures', 0],
            ['facturation/index.php',    'file-earmark-text', 'Factures clients', 'facturation.factures', 0],
            ['facturation/clients.php',  'building',          'Clients', 'facturation.factures', 0],
            ['facturation/articles.php', 'tags',              'Articles & services', 'facturation.factures', 0],
        ],
        'File d\'attente' => [
            ['file/guichet.php', 'megaphone',         'Mon guichet', 'file.guichet', 0],
            ['file/borne.php',   'ticket-perforated', 'Borne de tickets', 'file.borne', 0],
            ['file/ecran.php',   'tv',                'Écran d\'appel', 'file.guichet', 0],
        ],
        'Configuration' => [
            ['admin/partenaires.php',  'shield-plus',  'Assurances & tiers payants', 'admin', 0],
            ['admin/utilisateurs.php', 'people',       'Utilisateurs', 'admin', 0],
            ['admin/files.php',        'people-fill',  'Files d\'attente', 'admin', 0],
            ['admin/dgi.php',          'patch-check',  'Certification', 'admin', 0],
            ['admin/integrite.php',    'shield-lock',  'Intégrité des factures', 'admin', 0],
            ['admin/parametres.php',   'gear',         'Paramètres', 'admin', 0],
            ['admin/journal.php',      'journal-text', 'Journal d\'audit', 'admin', 0],
        ],
    ];
    $modulesSection = ['Alimentation' => 'alimentation', 'Pharmacie' => 'pharmacie', 'Clinique' => 'clinique', 'Factures clients' => 'facturation'];
    $res = [];
    foreach ($menu as $section => $items) {
        if (isset($modulesSection[$section]) && !module_actif($modulesSection[$section])) continue;
        if ($section === 'File d\'attente' && !module_actif('pharmacie') && !module_actif('clinique')) continue;
        $ok = array_values(array_filter($items, fn($i) => peut($i[3])));
        if ($ok) $res[$section] = $ok;
    }
    return $res;
}
