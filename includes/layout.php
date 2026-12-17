<?php
/**
 * Mise en page de l'espace de gestion (tous modules, menu selon le rôle).
 *   layout_debut('Produits', 'admin/produits.php', '<a class="btn …">…</a>');
 *   (un identifiant court « produits » désigne admin/produits.php)
 *   … contenu …
 *   layout_fin();
 */
declare(strict_types=1);

function layout_debut(string $titre, string $actif, string $actions = ''): void
{
    $u = utilisateur();
    $logo = logo_url();
    $menu = menu_gestion();
    if (!str_contains($actif, '/')) $actif = "admin/$actif.php";
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($titre) ?> — <?= e(param('boutique_nom', APP_NOM)) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e(APP_VERSION) ?>">
<?= theme_css() ?>
</head>
<body>
<a href="#contenu" class="visually-hidden-focusable btn btn-primary position-absolute m-2" style="z-index:100">Aller au contenu</a>
<div class="admin-shell">
    <nav class="admin-nav" id="admin-nav" aria-label="Menu principal">
        <div class="admin-brand">
            <span class="logo"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><i class="bi bi-basket2-fill" aria-hidden="true"></i><?php endif; ?></span>
            <div><strong><?= e(param('boutique_nom', APP_NOM)) ?></strong><small><?= e(role_libelle($u['role'])) ?></small></div>
        </div>
        <?php foreach ($menu as $section => $items): ?>
            <div class="nav-section"><?= e($section) ?></div>
            <?php foreach ($items as [$cle, $icone, $libelle, , $compteur]): ?>
                <a class="nav-item<?= $cle === $actif ? ' active' : '' ?>" href="<?= e(url($cle)) ?>" <?= $cle === $actif ? 'aria-current="page"' : '' ?>>
                    <i class="bi bi-<?= $icone ?>" aria-hidden="true"></i><?= e($libelle) ?>
                    <?php if ($compteur > 0): ?><span class="nav-compteur" aria-label="<?= $compteur ?> élément(s) à traiter"><?= $compteur ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <div class="nav-bas">
            <?= signature_editeur('sombre') ?>
            <form method="post" action="<?= e(url('auth/logout.php')) ?>" class="m-0">
                <?= csrf_field() ?>
                <button class="nav-item btn btn-link text-start w-100 border-0" style="color:var(--c-dark-ink);text-decoration:none">
                    <i class="bi bi-box-arrow-right" aria-hidden="true"></i>Déconnexion
                </button>
            </form>
        </div>
    </nav>

    <div class="admin-main">
        <header class="admin-top">
            <button class="btn btn-outline-secondary btn-icon btn-menu" type="button" id="btn-menu" aria-controls="admin-nav" aria-expanded="false" aria-label="Ouvrir le menu"><i class="bi bi-list" aria-hidden="true"></i></button>
            <h1><?= e($titre) ?></h1>
            <div class="actions">
                <?= $actions ?>
                <span class="text-secondary small d-none d-md-inline ms-2"><i class="bi bi-person-circle me-1" aria-hidden="true"></i><?= e($u['prenom'] . ' ' . $u['nom']) ?></span>
            </div>
        </header>
        <main class="admin-content" id="contenu">
            <?= afficher_flash() ?>
    <?php
}

function layout_fin(string $scripts = ''): void
{
    ?>
        </main>
    </div>
</div>
<script src="<?= e(url('assets/js/bootstrap.bundle.min.js')) ?>"></script>
<script>
    (() => {
        const nav = document.getElementById('admin-nav'), btn = document.getElementById('btn-menu');
        btn?.addEventListener('click', () => { const o = nav.classList.toggle('ouvert'); btn.setAttribute('aria-expanded', o); });
        document.addEventListener('click', (e) => { if (nav.classList.contains('ouvert') && !nav.contains(e.target) && !btn.contains(e.target)) { nav.classList.remove('ouvert'); btn.setAttribute('aria-expanded', 'false'); } });
        // Confirmation des actions sensibles : <form data-confirm="…">
        document.querySelectorAll('form[data-confirm]').forEach((f) => f.addEventListener('submit', (e) => { if (!confirm(f.dataset.confirm)) e.preventDefault(); }));
    })();
</script>
<?= $scripts ?>
</body>
</html>
    <?php
}

/** Pagination simple. */
function pagination(int $total, int $page, int $parPage, array $query): string
{
    $pages = (int) ceil($total / $parPage);
    if ($pages <= 1) return '';
    $html = '<nav aria-label="Pagination"><ul class="pagination pagination-sm mb-0">';
    for ($p = max(1, $page - 3); $p <= min($pages, $page + 3); $p++) {
        $q = http_build_query(array_merge($query, ['page' => $p]));
        $html .= '<li class="page-item' . ($p === $page ? ' active' : '') . '"><a class="page-link" href="?' . e($q) . '">' . $p . '</a></li>';
    }
    return $html . '</ul></nav>';
}

/** Pastille de statut DGI. */
function pastille_dgi(string $statut): string
{
    return match ($statut) {
        'certifiee'  => '<span class="pastille pastille-ok">Certifiée</span>',
        'echec'      => '<span class="pastille pastille-ko">Échec</span>',
        default      => '<span class="pastille pastille-attente">En attente</span>',
    };
}

/** Pastille de module (alimentation, pharmacie, clinique). */
function pastille_module(string $module): string
{
    $ic = MODULES[$module][1] ?? 'circle';
    return '<span class="pastille pastille-module pastille-' . e($module) . '"><i class="bi bi-' . $ic . '" aria-hidden="true"></i> '
         . e(libelle_module($module)) . '</span>';
}

/** Lien vers la page de garde du justificatif certifié (ticket / reçu). */
function lien_facture(array $v, string $classe = 'link-dark fw-semibold'): string
{
    return '<a class="' . $classe . ' text-decoration-none" href="' . e(url('caisse/ticket.php?id=' . (int) $v['id'])) . '" target="_blank">'
         . e($v['numero']) . '</a>';
}

/** Ouvre un formulaire POST protégé (avec jeton CSRF). */
function form_post(string $action = '', string $attrs = ''): string
{
    return '<form method="post"' . ($action !== '' ? ' action="' . e($action) . '"' : '') . ($attrs ? " $attrs" : '') . '>' . csrf_field();
}

/**
 * Exécute une action POST protégée (CSRF), affiche le message et redirige (motif PRG).
 * $fn renvoie le message de succès (ou null) ; une erreur métier (VenteException, FileException)
 * devient un message d'erreur, toute autre exception est journalisée.
 */
function traiter_post(callable $fn, string $retour): never
{
    csrf_verifier();
    try {
        $msg = $fn();
        if ($msg) flash($msg);
    } catch (VenteException | FileException $e) {
        flash($e->getMessage(), 'danger');
    } catch (Throwable $t) {
        error_log('traiter_post: ' . $t->getMessage());
        flash('Erreur interne : ' . $t->getMessage(), 'danger');
    }
    rediriger($retour);
}
