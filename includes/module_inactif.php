<?php
/**
 * Page affichée quand on ouvre un module qui n'est pas activé pour l'établissement
 * (lien ancien, favori, adresse tapée à la main…).
 * L'éditeur (superadmin) personnalise le message et son contact dans Paramètres → Activités.
 */
declare(strict_types=1);

/** Ce que chaque module apporte (présenté sur la page « module non activé »). */
const DESCRIPTIONS_MODULES = [
    'alimentation' => ['Caisse rapide à la douchette et au clavier, vente au poids', 'Stock, étiquettes code-barres, catalogue avec import CSV', 'Tickets certifiés DGI, avoirs, situation de caisse'],
    'pharmacie'    => ['Médicaments par lots, alerte de péremption (FEFO)', 'Ordonnances, tiers payant (assurances, mutuelles)', 'Réceptions fournisseurs et inventaire'],
    'clinique'     => ['Dossier patient, consultations, constantes et prescriptions', 'Examens de laboratoire, soins, rendez-vous', 'Facturation des actes et tiers payant'],
    'facturation'  => ['Factures de vente, d\'acompte et d\'exportation hors ticket de caisse', 'Prix H.T. ou T.T.C., taxe spécifique, précompte ISB', 'Fichier clients et articles, export Word certifié'],
];

/** Module dont relève la page demandée (d'après son dossier), ou null. */
function module_de_page(): ?string
{
    $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $racine = str_replace('\\', '/', APP_ROOT) . '/';
    if ($script === '' || !str_starts_with($script, $racine)) return null;
    $dossier = strtok(substr($script, strlen($racine)), '/');
    return match ($dossier) {
        'pharmacie'   => 'pharmacie',
        'clinique'    => 'clinique',
        'facturation' => 'facturation',
        default       => null,
    };
}

/** Répond « module non activé » : JSON 403 pour les API, page dédiée sinon. */
function module_inactif(string $module, array $u): never
{
    $lib = MODULES[$module][0] ?? $module;
    if (requete_json()) json_reponse(['ok' => false, 'message' => "Le module « $lib » n'est pas activé pour cet établissement."], 403);

    http_response_code(403);
    $icone   = MODULES[$module][1] ?? 'grid';
    $nom     = (string) param('boutique_nom', APP_NOM);
    $logo    = logo_url();
    $message = trim((string) param('module_inactif_message', ''));
    $contact = trim((string) param('editeur_contact', ''));
    $super   = $u['role'] === 'superadmin';
    $actifs  = modules_actifs();
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>Module non activé — <?= e($nom) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e(APP_VERSION) ?>">
<?= theme_css() ?>
</head>
<body class="page-centree">
<main class="login-box module-inactif" style="max-width:560px">
    <div class="login-tete">
        <div class="logo"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><i class="bi bi-shop" aria-hidden="true"></i><?php endif; ?></div>
        <h1><?= e($nom) ?></h1>
        <div class="text-secondary small"><?= e(APP_NOM) ?> · <?= e(implode(' · ', array_map(fn($m) => MODULES[$m][0], $actifs))) ?></div>
    </div>
    <div class="login-corps">
        <div class="d-flex align-items-center gap-3 mb-3">
            <span class="module-inactif-icone" aria-hidden="true"><i class="bi bi-<?= e($icone) ?>"></i><i class="bi bi-lock-fill cadenas"></i></span>
            <div>
                <h2 class="h5 mb-1">Module « <?= e($lib) ?> » non activé</h2>
                <p class="mb-0 text-secondary small">Cette partie du logiciel n'est pas ouverte pour <?= e($nom) ?>.</p>
            </div>
        </div>

        <?php if ($message !== ''): ?>
            <div class="alert alert-info small py-2"><?= nl2br(e($message)) ?></div>
        <?php endif; ?>

        <?php if (isset(DESCRIPTIONS_MODULES[$module])): ?>
            <p class="small fw-semibold mb-1">Avec ce module, vous disposez de :</p>
            <ul class="small mb-3">
                <?php foreach (DESCRIPTIONS_MODULES[$module] as $ligne): ?><li><?= e($ligne) ?></li><?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <?php if ($super): ?>
            <div class="alert alert-warning small py-2"><i class="bi bi-person-gear me-1" aria-hidden="true"></i>Vous êtes connecté avec le compte de l'éditeur : vous pouvez activer ce module dans les paramètres.</div>
        <?php else: ?>
            <p class="small mb-3"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>L'activation se fait par l'éditeur du logiciel, <strong><?= e(APP_EDITEUR) ?></strong><?= $contact !== '' ? ' : ' . e($contact) : '' ?>.
            <?= role_admin($u['role']) ? '' : 'Parlez-en à votre administrateur.' ?></p>
        <?php endif; ?>

        <div class="d-flex flex-wrap gap-2">
            <a class="btn btn-primary" href="<?= e(url(page_accueil($u['role']))) ?>"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Retour à mon espace</a>
            <?php if ($super): ?><a class="btn btn-outline-primary" href="<?= e(url('admin/parametres.php')) ?>#modules"><i class="bi bi-toggle-on me-1" aria-hidden="true"></i>Activer ce module</a><?php endif; ?>
        </div>
        <?= signature_editeur() ?>
    </div>
</main>
</body>
</html>
    <?php
    exit;
}
