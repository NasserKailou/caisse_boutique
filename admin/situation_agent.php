<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();

$db = getDB();
$configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config = $configRaw ?: ['nom_boutique' => 'Ma Boutique', 'devise' => 'FCFA'];
$devise = $config['devise'] ?? 'FCFA';

$vendeurs = $db->query(
    "SELECT id, prenom, nom FROM utilisateurs WHERE role = 'vendeur' ORDER BY nom"
)->fetchAll(PDO::FETCH_ASSOC);

// Traitement requête
$vendeur_id = (int)($_GET['vendeur_id'] ?? 0);
$debut      = $_GET['debut'] ?? date('Y-m-d');
$fin        = $_GET['fin']   ?? date('Y-m-d');
$ventes     = [];
$vendeurSel = null;
$ca = $nbVentes = 0;

if ($vendeur_id && $debut && $fin) {
    foreach ($vendeurs as $v) {
        if ($v['id'] == $vendeur_id) { $vendeurSel = $v; break; }
    }

    $stmt = $db->prepare("
        SELECT
            v.id, v.numero, v.total, v.client_nom, v.client_tel, v.created_at,
            COUNT(lv.id)       AS nb_articles,
            SUM(lv.quantite)   AS nb_unites
        FROM ventes v
        LEFT JOIN lignes_vente lv ON lv.vente_id = v.id
        WHERE v.vendeur_id = :vid
          AND v.created_at >= :debut
          AND v.created_at < DATE_ADD(:fin, INTERVAL 1 DAY)
        GROUP BY v.id, v.numero, v.total, v.client_nom, v.client_tel, v.created_at
        ORDER BY v.created_at DESC
    ");
    $stmt->execute([':vid' => $vendeur_id, ':debut' => $debut, ':fin' => $fin]);
    $ventes   = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $ca       = array_sum(array_column($ventes, 'total'));
    $nbVentes = count($ventes);
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Situation d'un agent</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        body { background:#f0f2f5; font-family:'Segoe UI',sans-serif; }
        .page-header { background:linear-gradient(135deg,#1e3a5f,#2d6a9f); color:#fff; padding:1.2rem 1.5rem; margin-bottom:1.5rem; }
        .filtre-card { border:none; border-radius:12px; box-shadow:0 2px 10px rgba(0,0,0,.07); }
        @media print {
            .no-print { display:none !important; }
            body { background:#fff; }
        }
    </style>
</head>
<body>

<div class="page-header no-print">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2">
        <div>
            <h4 class="mb-0 fw-bold"><i class="fas fa-user-chart me-2"></i>Situation d'un agent</h4>
            <small class="opacity-75">Analyse des ventes par vendeur et par période</small>
        </div>
        <div class="d-flex gap-2">
            <?php if ($vendeur_id && $ventes): ?>
            <button class="btn btn-light btn-sm" onclick="window.print()">
                <i class="fas fa-print me-1"></i>Imprimer
            </button>
            <?php endif; ?>
            <a href="dashboard.php" class="btn btn-outline-light btn-sm">
                <i class="fas fa-arrow-left me-1"></i>Retour
            </a>
        </div>
    </div>
</div>

<div class="container-fluid px-4">

    <!-- Formulaire de filtres -->
    <div class="card filtre-card mb-4 no-print">
        <div class="card-header bg-white fw-bold py-3">
            <i class="fas fa-filter me-2 text-primary"></i>Paramètres de recherche
        </div>
        <div class="card-body">
            <form method="GET" class="row g-3">
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Agent / Vendeur</label>
                    <select name="vendeur_id" class="form-select" required>
                        <option value="">— Sélectionner un agent —</option>
                        <?php foreach ($vendeurs as $v): ?>
                        <option value="<?= $v['id'] ?>"
                            <?= $v['id'] == $vendeur_id ? 'selected' : '' ?>>
                            <?= htmlspecialchars($v['prenom'] . ' ' . $v['nom']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Date de début</label>
                    <input type="date" name="debut" class="form-control"
                           value="<?= htmlspecialchars($debut) ?>" required>
                </div>
                <div class="col-md-3">
                    <label class="form-label fw-semibold">Date de fin</label>
                    <input type="date" name="fin" class="form-control"
                           value="<?= htmlspecialchars($fin) ?>" required>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fas fa-search me-1"></i>Générer
                    </button>
                </div>
            </form>
        </div>
    </div>

    <?php if ($vendeur_id && $vendeurSel): ?>

    <!-- En-tête résultat (visible à l'impression) -->
    <div class="text-center mb-3 d-none d-print-block">
        <h5><?= htmlspecialchars($config['nom_boutique']) ?> — Situation de vente</h5>
        <p>Agent : <strong><?= htmlspecialchars($vendeurSel['prenom'].' '.$vendeurSel['nom']) ?></strong> |
           Période : <?= date('d/m/Y', strtotime($debut)) ?> au <?= date('d/m/Y', strtotime($fin)) ?> |
           Édité le <?= date('d/m/Y H:i') ?>
        </p>
    </div>

    <!-- Cartes résumé -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="card border-0 bg-primary text-white shadow-sm text-center p-3">
                <div class="fs-3 fw-bold"><?= $nbVentes ?></div>
                <div class="small">Ventes</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 bg-success text-white shadow-sm text-center p-3">
                <div class="fs-3 fw-bold"><?= number_format($ca, 0, ',', ' ') ?></div>
                <div class="small">CA (<?= $devise ?>)</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 bg-info text-white shadow-sm text-center p-3">
                <div class="fs-3 fw-bold"><?= $nbVentes ? number_format($ca/$nbVentes, 0, ',', ' ') : 0 ?></div>
                <div class="small">Panier moyen (<?= $devise ?>)</div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card border-0 bg-warning text-dark shadow-sm text-center p-3">
                <div class="fs-3 fw-bold">
                    <?= array_sum(array_column($ventes, 'nb_unites')) ?>
                </div>
                <div class="small">Unités vendues</div>
            </div>
        </div>
    </div>

    <!-- Tableau des ventes -->
    <?php if ($ventes): ?>
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white d-flex justify-content-between align-items-center py-3">
            <h6 class="mb-0 fw-bold">
                <i class="fas fa-list me-2 text-primary"></i>
                Détail des ventes —
                <span class="text-muted fw-normal">
                    <?= htmlspecialchars($vendeurSel['prenom'].' '.$vendeurSel['nom']) ?>
                </span>
            </h6>
        </div>
        <div class="card-body p-0">
            <table id="tableSitAgent" class="table table-hover mb-0">
                <thead class="table-dark">
                    <tr>
                        <th>#</th>
                        <th>N° Vente</th>
                        <th>Date & Heure</th>
                        <th>Client</th>
                        <th class="text-center">Art.</th>
                        <th class="text-center">Unités</th>
                        <th class="text-end">Total</th>
                        <th class="text-center no-print">Reçu</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($ventes as $i => $v): ?>
                <tr>
                    <td class="text-muted small"><?= $i+1 ?></td>
                    <td><span class="badge bg-secondary"><?= htmlspecialchars($v['numero']) ?></span></td>
                    <td><?= date('d/m/Y H:i', strtotime($v['created_at'])) ?></td>
                    <td>
                        <?php if ($v['client_nom']): ?>
                            <?= htmlspecialchars($v['client_nom']) ?>
                            <?php if ($v['client_tel']): ?>
                                <br><small class="text-muted"><?= htmlspecialchars($v['client_tel']) ?></small>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="text-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="text-center"><?= (int)$v['nb_articles'] ?></td>
                    <td class="text-center"><?= (int)$v['nb_unites'] ?></td>
                    <td class="text-end fw-bold text-success">
                        <?= number_format($v['total'], 0, ',', ' ') ?> <?= $devise ?>
                    </td>
                    <td class="text-center no-print">
                        <a href="recu.php?id=<?= $v['id'] ?>" target="_blank"
                           class="btn btn-sm btn-outline-primary py-0 px-2">
                            <i class="fas fa-receipt"></i>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr class="table-secondary fw-bold">
                        <td colspan="4">TOTAL PÉRIODE</td>
                        <td></td>
                        <td class="text-center"><?= array_sum(array_column($ventes,'nb_unites')) ?></td>
                        <td class="text-end"><?= number_format($ca,0,',',' ') ?> <?= $devise ?></td>
                        <td class="no-print"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>
    <?php else: ?>
    <div class="alert alert-info">
        <i class="fas fa-info-circle me-2"></i>
        Aucune vente pour cet agent sur la période sélectionnée.
    </div>
    <?php endif; ?>

    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
<script>
$(document).ready(function() {
    <?php if ($ventes): ?>
    $('#tableSitAgent').DataTable({
        language: { url:'https://cdn.datatables.net/plug-ins/1.13.8/i18n/fr-FR.json' },
        pageLength: 25,
        order: [[2, 'desc']],
        columnDefs: [{ orderable:false, targets:[7] }]
    });
    <?php endif; ?>
});
</script>
</body>
</html>
