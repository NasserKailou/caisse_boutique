<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();
$db = getDB();
$configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config = $configRaw ?: ['nom_boutique' => 'Ma Boutique', 'devise' => 'FCFA'];
$devise = $config['devise'] ?? 'FCFA';

$produits = $db->query("
    SELECT p.*,
           COALESCE((SELECT SUM(lv.quantite) FROM lignes_vente lv WHERE lv.produit_id = p.id), 0) AS total_vendu,
           COALESCE((SELECT SUM(es.quantite) FROM entrees_stock es WHERE es.produit_id = p.id), 0) AS total_entre
    FROM produits p
    ORDER BY p.nom ASC
")->fetchAll(PDO::FETCH_ASSOC);

$totalProduits   = count($produits);
$totalStock      = array_sum(array_column($produits, 'stock_actuel'));
$valeurStock     = array_sum(array_map(fn($p) => $p['stock_actuel'] * $p['prix_vente'], $produits));
$nbRupture       = count(array_filter($produits, fn($p) => $p['stock_actuel'] == 0));
$nbAlerte        = count(array_filter($produits, fn($p) => $p['stock_actuel'] > 0 && $p['stock_actuel'] <= $p['stock_alerte']));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventaire de stock</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        body { background:#f0f2f5; font-family:'Segoe UI',sans-serif; }
        .page-header { background:linear-gradient(135deg,#1e3a5f,#2d6a9f); color:#fff; padding:1.2rem 1.5rem; margin-bottom:1.5rem; }
        .stat-card { border:none; border-radius:12px; transition:transform .2s; }
        .stat-card:hover { transform:translateY(-3px); }
        .badge-rupture { background:#dc3545; }
        .badge-alerte  { background:#fd7e14; }
        .badge-ok      { background:#28a745; }
        @media print {
            .no-print { display:none !important; }
            body { background:#fff; }
            .page-header { background:#1e3a5f !important; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
        }
    </style>
</head>
<body>

<div class="page-header no-print">
    <div class="d-flex align-items-center justify-content-between">
        <div>
            <h4 class="mb-0 fw-bold"><i class="fas fa-warehouse me-2"></i>Inventaire de stock</h4>
            <small class="opacity-75">État au <?= date('d/m/Y à H:i') ?></small>
        </div>
        <div class="d-flex gap-2">
            <button class="btn btn-light btn-sm" onclick="window.print()">
                <i class="fas fa-print me-1"></i>Imprimer
            </button>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">
                <i class="fas fa-arrow-left me-1"></i>Retour
            </a>
        </div>
    </div>
</div>

<div class="container-fluid px-4">

    <!-- Cartes stats -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="card stat-card bg-primary text-white shadow-sm">
                <div class="card-body text-center py-3">
                    <div class="fs-3 fw-bold"><?= $totalProduits ?></div>
                    <div class="small">Total produits</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card stat-card bg-success text-white shadow-sm">
                <div class="card-body text-center py-3">
                    <div class="fs-3 fw-bold"><?= number_format($totalStock, 0, ',', ' ') ?></div>
                    <div class="small">Unités en stock</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card stat-card bg-info text-white shadow-sm">
                <div class="card-body text-center py-3">
                    <div class="fs-3 fw-bold"><?= number_format($valeurStock, 0, ',', ' ') ?></div>
                    <div class="small">Valeur stock (<?= $devise ?>)</div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card stat-card bg-danger text-white shadow-sm">
                <div class="card-body text-center py-3">
                    <div class="fs-3 fw-bold"><?= $nbRupture ?> / <?= $nbAlerte ?></div>
                    <div class="small">Ruptures / Alertes</div>
                </div>
            </div>
        </div>
    </div>

    <!-- Filtres visuels -->
    <div class="card border-0 shadow-sm mb-3 no-print">
        <div class="card-body py-2 d-flex gap-2 flex-wrap">
            <button class="btn btn-sm btn-outline-secondary active" onclick="filtrerStock('tous', this)">
                Tous (<?= $totalProduits ?>)
            </button>
            <button class="btn btn-sm btn-outline-danger" onclick="filtrerStock('rupture', this)">
                <i class="fas fa-times-circle me-1"></i>Rupture (<?= $nbRupture ?>)
            </button>
            <button class="btn btn-sm btn-outline-warning" onclick="filtrerStock('alerte', this)">
                <i class="fas fa-exclamation-triangle me-1"></i>Alerte (<?= $nbAlerte ?>)
            </button>
            <button class="btn btn-sm btn-outline-success" onclick="filtrerStock('ok', this)">
                <i class="fas fa-check-circle me-1"></i>Stock OK
            </button>
        </div>
    </div>

    <!-- Tableau inventaire -->
    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            <table id="tableInventaire" class="table table-hover mb-0">
                <thead>
                    <tr class="table-dark">
                        <th>#</th>
                        <th>Produit</th>
                        <th class="text-end">Prix vente</th>
                        <th class="text-end">Seuil alerte</th>
                        <th class="text-center">Stock actuel</th>
                        <th class="text-end">Total entré</th>
                        <th class="text-end">Total vendu</th>
                        <th class="text-end">Valeur stock</th>
                        <th class="text-center no-print">État</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($produits as $i => $p):
                    $stock   = (int)$p['stock_actuel'];
                    $alerte  = (int)$p['stock_alerte'];
                    $valeur  = $stock * (float)$p['prix_vente'];

                    if ($stock == 0)           $etat = 'rupture';
                    elseif ($stock <= $alerte) $etat = 'alerte';
                    else                       $etat = 'ok';
                ?>
                <tr data-etat="<?= $etat ?>">
                    <td class="text-muted small"><?= $i + 1 ?></td>
                    <td>
                        <span class="fw-semibold"><?= htmlspecialchars($p['nom']) ?></span>
                        <?php if (!$p['actif']): ?><span class="badge bg-secondary ms-1 small">Inactif</span><?php endif; ?>
                    </td>
                    <td class="text-end"><?= number_format((float)$p['prix_vente'], 0, ',', ' ') ?> <?= $devise ?></td>
                    <td class="text-end text-muted"><?= $alerte ?></td>
                    <td class="text-center">
                        <span class="fw-bold fs-5
                            <?= $stock==0 ? 'text-danger' : ($stock<=$alerte ? 'text-warning' : 'text-success') ?>">
                            <?= $stock ?>
                        </span>
                    </td>
                    <td class="text-end text-muted"><?= number_format((int)$p['total_entre'], 0, ',', ' ') ?></td>
                    <td class="text-end text-muted"><?= number_format((int)$p['total_vendu'], 0, ',', ' ') ?></td>
                    <td class="text-end fw-semibold"><?= number_format($valeur, 0, ',', ' ') ?> <?= $devise ?></td>
                    <td class="text-center no-print">
                        <?php if ($etat === 'rupture'): ?>
                            <span class="badge badge-rupture">Rupture</span>
                        <?php elseif ($etat === 'alerte'): ?>
                            <span class="badge badge-alerte">Alerte</span>
                        <?php else: ?>
                            <span class="badge badge-ok">OK</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="table-secondary fw-bold">
                        <td colspan="2">TOTAL</td>
                        <td colspan="2"></td>
                        <td class="text-center"><?= number_format($totalStock, 0, ',', ' ') ?></td>
                        <td></td>
                        <td></td>
                        <td class="text-end"><?= number_format($valeurStock, 0, ',', ' ') ?> <?= $devise ?></td>
                        <td class="no-print"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function() {
    $('#tableInventaire').DataTable({
        language: {
            url: 'https://cdn.datatables.net/plug-ins/1.13.8/i18n/fr-FR.json'
        },
        pageLength: 25,
        order: [[1, 'asc']],
        columnDefs: [
            { orderable: false, targets: [8] }
        ]
    });
});

window.filtrerStock = function(type, btn) {
    document.querySelectorAll('.card-body .btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');

    const table = $('#tableInventaire').DataTable();
    table.rows().every(function() {
        const row  = this.node();
        const etat = row.getAttribute('data-etat');
        const show = type === 'tous' || etat === type;
        $(row).toggle(show);
    });
};
</script>
</body>
</html>
