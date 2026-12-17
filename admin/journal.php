<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
exiger_perm('admin');
$db = getDB();

$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$parPage = 100;
$where = '1=1'; $args = [];
if ($q !== '') { $where = '(j.action LIKE ? OR j.details LIKE ? OR u.username LIKE ?)'; $args = ["%$q%", "%$q%", "%$q%"]; }
$st = $db->prepare("SELECT COUNT(*) FROM journal j LEFT JOIN utilisateurs u ON u.id = j.utilisateur_id WHERE $where");
$st->execute($args);
$total = (int) $st->fetchColumn();
$st = $db->prepare("SELECT j.*, u.username FROM journal j LEFT JOIN utilisateurs u ON u.id = j.utilisateur_id WHERE $where ORDER BY j.id DESC LIMIT $parPage OFFSET " . (($page - 1) * $parPage));
$st->execute($args);
$lignes = $st->fetchAll();

layout_debut('Journal d\'audit', 'journal');
?>
<form class="carte carte-corps filtres mb-3" method="get" role="search">
    <div class="flex-grow-1"><label class="form-label" for="q">Rechercher (action, détail, utilisateur)</label><input class="form-control" id="q" name="q" value="<?= e($q) ?>"></div>
    <div><button class="btn btn-outline-primary"><i class="bi bi-search me-1" aria-hidden="true"></i>Rechercher</button></div>
</form>
<section class="carte">
    <div class="carte-tete"><h2><?= $total ?> évènement(s)</h2><span class="ms-auto small text-secondary">Connexions, paramétrage, avoirs, stock, échecs de certification…</span></div>
    <div class="table-responsive"><table class="table table-hover">
        <thead><tr><th>Date</th><th>Utilisateur</th><th>Action</th><th>Détail</th><th>IP</th></tr></thead>
        <tbody>
        <?php foreach ($lignes as $l): ?>
            <tr class="<?= str_contains($l['action'], 'echec') ? 'table-warning' : '' ?>">
                <td class="small text-nowrap"><?= e(fmt_date($l['created_at'])) ?></td>
                <td class="mono small"><?= e($l['username'] ?? '—') ?></td>
                <td><span class="pastille pastille-neutre"><?= e($l['action']) ?></span></td>
                <td class="small"><?= e($l['details']) ?></td>
                <td class="mono small text-secondary"><?= e($l['ip']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$lignes): ?><div class="vide"><i class="bi bi-journal-text" aria-hidden="true"></i>Aucun évènement.</div><?php endif; ?>
    </div>
    <div class="carte-corps d-flex justify-content-end"><?= pagination($total, $page, $parPage, ['q' => $q]) ?></div>
</section>
<?php layout_fin();
