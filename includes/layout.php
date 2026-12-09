<?php
/**
 * Mise en page de l'administration.
 *   layout_debut('Produits', 'produits', '<a class="btn …">…</a>');
 *   … contenu …
 *   layout_fin();
 */
declare(strict_types=1);

function layout_debut(string $titre, string $actif, string $actions = ''): void
{
    $u = utilisateur();
    $enAttente = (int) getDB()->query("SELECT COUNT(*) FROM ventes WHERE statut_dgi <> 'certifiee'")->fetchColumn();
    $alertes   = (int) getDB()->query('SELECT COUNT(*) FROM produits WHERE actif = 1 AND stock <= stock_alerte')->fetchColumn();
    $logo = logo_url();
    $menu = [
        'Pilotage' => [
            ['index',        'speedometer2',    'Tableau de bord', 0],
            ['ventes',       'receipt',         'Ventes & factures', $enAttente],
            ['rapports',     'bar-chart-line',  'Rapports', 0],
        ],
        'Catalogue' => [
            ['produits',     'box-seam',        'Produits', 0],
            ['categories',   'tags',            'Catégories', 0],
            ['stock',        'boxes',           'Stock', $alertes],
            ['etiquettes',   'upc',             'Étiquettes code-barres', 0],
        ],
        'Configuration' => [
            ['utilisateurs', 'people',          'Utilisateurs', 0],
            ['dgi',          'patch-check',     'Certification DGI', 0],
            ['parametres',   'gear',            'Paramètres', 0],
            ['journal',      'journal-text',    'Journal d\'audit', 0],
        ],
    ];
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
            <div><strong><?= e(param('boutique_nom', APP_NOM)) ?></strong><small>Administration</small></div>
        </div>
        <a class="nav-item" href="<?= e(url('caisse/index.php')) ?>"><i class="bi bi-display" aria-hidden="true"></i>Ouvrir la caisse</a>
        <?php foreach ($menu as $section => $items): ?>
            <div class="nav-section"><?= e($section) ?></div>
            <?php foreach ($items as [$cle, $icone, $libelle, $compteur]): ?>
                <a class="nav-item<?= $cle === $actif ? ' active' : '' ?>" href="<?= e(url("admin/$cle.php")) ?>" <?= $cle === $actif ? 'aria-current="page"' : '' ?>>
                    <i class="bi bi-<?= $icone ?>" aria-hidden="true"></i><?= e($libelle) ?>
                    <?php if ($compteur > 0): ?><span class="nav-compteur" aria-label="<?= $compteur ?> élément(s) à traiter"><?= $compteur ?></span><?php endif; ?>
                </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
        <div class="nav-bas">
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
