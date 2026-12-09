<?php
// admin/produits.php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();

$db     = getDB();
$config = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch();
$config_side = $config;
$config_head = $config;
$page_title  = 'Produits';

// ── Traitement des formulaires ────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifierCsrf();

    $action       = $_POST['action']                ?? '';
    $nom          = trim($_POST['nom']          ?? '');
    $description  = trim($_POST['description']  ?? '');
    $code_barre   = trim($_POST['code_barre']   ?? '');
    $prix_achat   = (float)($_POST['prix_achat']  ?? 0);
    $prix_vente   = (float)($_POST['prix_vente']  ?? 0);
    $stock_alerte = (int)($_POST['stock_alerte']  ?? 5);
    $en_promotion = isset($_POST['en_promotion']) ? 1 : 0;
    $prix_promo   = (float)($_POST['prix_promo'] ?? 0);

    // Si pas en promo → on remet le prix promo à NULL
    if (!$en_promotion) $prix_promo = null;
    // Si en promo mais prix invalide → on annule la promo
    if ($en_promotion && ($prix_promo <= 0 || $prix_promo >= $prix_vente)) {
        flash("Promotion ignorée : le prix promo doit être > 0 et inférieur au prix de vente.", 'warning');
        $en_promotion = 0;
        $prix_promo   = null;
    }

    // ── AJOUTER ──────────────────────────────────────────────
    if ($action === 'ajouter' && $nom && $prix_vente > 0) {
        $stmt = $db->prepare(
            "INSERT INTO produits
                (nom, description, code_barre, prix_achat, prix_vente,
                 en_promotion, prix_promo, stock_alerte)
             VALUES
                (:nom, :description, :code_barre, :prix_achat, :prix_vente,
                 :en_promo, :prix_promo, :stock_alerte)"
        );
        $stmt->execute([
            ':nom'          => $nom,
            ':description'  => $description,
            ':code_barre'   => $code_barre,
            ':prix_achat'   => $prix_achat,
            ':prix_vente'   => $prix_vente,
            ':en_promo'     => $en_promotion,
            ':prix_promo'   => $prix_promo,
            ':stock_alerte' => $stock_alerte,
        ]);
        flash('Produit ajouté avec succès !', 'success');

    // ── MODIFIER ─────────────────────────────────────────────
    } elseif ($action === 'modifier' && $nom && $prix_vente > 0) {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $db->prepare(
            "UPDATE produits SET
                nom          = :nom,
                description  = :description,
                code_barre   = :code_barre,
                prix_achat   = :prix_achat,
                prix_vente   = :prix_vente,
                en_promotion = :en_promo,
                prix_promo   = :prix_promo,
                stock_alerte = :stock_alerte
             WHERE id = :id"
        );
        $stmt->execute([
            ':nom'          => $nom,
            ':description'  => $description,
            ':code_barre'   => $code_barre,
            ':prix_achat'   => $prix_achat,
            ':prix_vente'   => $prix_vente,
            ':en_promo'     => $en_promotion,
            ':prix_promo'   => $prix_promo,
            ':stock_alerte' => $stock_alerte,
            ':id'           => $id,
        ]);
        flash('Produit modifié avec succès !', 'success');

    // ── TOGGLE ACTIF ─────────────────────────────────────────
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("UPDATE produits SET actif = NOT actif WHERE id = :id")
           ->execute([':id' => $id]);
        flash('Statut du produit modifié.', 'warning');

    // ── TOGGLE PROMOTION RAPIDE ──────────────────────────────
    } elseif ($action === 'toggle_promo') {
        $id = (int)($_POST['id'] ?? 0);
        // Désactive simplement la promotion
        $db->prepare("UPDATE produits SET en_promotion = 0 WHERE id = :id")
           ->execute([':id' => $id]);
        flash('Promotion désactivée.', 'info');

    // ── SUPPRIMER ─────────────────────────────────────────────
    } elseif ($action === 'supprimer') {
        $id = (int)($_POST['id'] ?? 0);
        $db->prepare("DELETE FROM produits WHERE id = :id")
           ->execute([':id' => $id]);
        flash('Produit supprimé.', 'danger');
    }

    header('Location: produits.php');
    exit;
}

// ── Chargement de TOUS les produits ──
$produits = $db->query("SELECT * FROM produits ORDER BY nom ASC")->fetchAll();

require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>

<link rel="stylesheet" href="../assets/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet" href="../assets/css/buttons.bootstrap5.min.css">
<link rel="stylesheet" href="../assets/css/responsive.bootstrap5.min.css">

<style>
.dataTables_wrapper .dataTables_filter input { border:1px solid #ced4da; border-radius:8px; padding:6px 12px; width:280px; }
.dataTables_wrapper .dataTables_filter input:focus { outline:none; border-color:#1565c0; box-shadow:0 0 0 3px rgba(21,101,192,.15); }
.dataTables_wrapper .dataTables_length select { border-radius:8px; border:1px solid #ced4da; padding:4px 8px; }
.dataTables_wrapper .dataTables_info,
.dataTables_wrapper .dataTables_paginate { margin-top:12px; }
.dataTables_wrapper .page-link { color:#1a237e; }
.dataTables_wrapper .page-item.active .page-link { background-color:#1a237e; border-color:#1a237e; }
table.dataTable tbody tr:hover { background-color:#f0f4f8 !important; }
.badge-stock { font-size:.8rem; padding:5px 10px; border-radius:20px; }
.btn-action { width:32px; height:32px; padding:0; display:inline-flex; align-items:center; justify-content:center; border-radius:8px; }
#produits-table_filter label { display:flex; align-items:center; gap:8px; font-weight:600; color:#1a237e; }

/* Promotion */
.promo-badge {
    display:inline-block;
    background:linear-gradient(135deg,#dc3545,#fd7e14);
    color:#fff; font-size:.65rem; font-weight:700;
    padding:2px 7px; border-radius:10px;
    margin-left:5px; vertical-align:middle;
    animation: pulse 2s infinite;
}
@keyframes pulse {
    0%,100% { box-shadow:0 0 0 0 rgba(220,53,69,.5); }
    50%     { box-shadow:0 0 0 6px rgba(220,53,69,0);  }
}
.prix-barre { text-decoration:line-through; color:#999; font-size:.8rem; }
.prix-promo { color:#dc3545; font-weight:700; }

/* Bloc promotion dans la modal */
#promo-block {
    border:2px dashed #fd7e14; border-radius:10px;
    padding:1rem; background:#fff8f0;
    transition: all .3s;
}
#promo-block.disabled { opacity:.55; }

/* Modal historique : timeline */
.timeline-item {
    border-left:3px solid #dee2e6; padding:8px 12px 8px 16px;
    position:relative; margin-bottom:6px;
}
.timeline-item::before {
    content:''; position:absolute; left:-7px; top:14px;
    width:11px; height:11px; border-radius:50%;
    background:#fff; border:3px solid #1565c0;
}
.timeline-item.entree::before { border-color:#198754; }
.timeline-item.vente::before  { border-color:#dc3545; }
</style>

<div class="main-content">

    <div class="topbar">
        <h5 class="mb-0 fw-bold text-primary">
            <i class="bi bi-box-seam me-2"></i>Gestion des Produits
        </h5>
        <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#modalProd" onclick="resetForm()">
            <i class="bi bi-plus-lg me-1"></i>Nouveau produit
        </button>
    </div>

    <?= afficherFlash() ?>

    <!-- Cartes résumé -->
    <div class="row g-3 mb-4">
        <?php
        $total_produits = count($produits);
        $actifs         = count(array_filter($produits, fn($p) => $p['actif']));
        $en_rupture     = count(array_filter($produits, fn($p) => $p['stock_actuel'] <= 0));
        $en_alerte      = count(array_filter($produits, fn($p) => $p['stock_actuel'] > 0 && $p['stock_actuel'] <= $p['stock_alerte']));
        $en_promo       = count(array_filter($produits, fn($p) => !empty($p['en_promotion'])));
        ?>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center" style="background:linear-gradient(135deg,#1a237e,#3949ab);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">Total produits</div>
                <div style="font-size:2rem;font-weight:800"><?= $total_produits ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center" style="background:linear-gradient(135deg,#1b5e20,#2e7d32);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">Produits actifs</div>
                <div style="font-size:2rem;font-weight:800"><?= $actifs ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center" style="background:linear-gradient(135deg,#dc3545,#fd7e14);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">En promotion</div>
                <div style="font-size:2rem;font-weight:800"><?= $en_promo ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center" style="background:linear-gradient(135deg,#b71c1c,#e53935);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">En rupture</div>
                <div style="font-size:2rem;font-weight:800"><?= $en_rupture ?></div>
            </div>
        </div>
    </div>

    <!-- Tableau DataTables -->
    <div class="card">
        <div class="card-body p-3">
            <div class="table-responsive">
                <table id="produits-table" class="table table-hover table-striped align-middle w-100">
                    <thead class="table-dark">
                        <tr>
                            <th>#</th>
                            <th>Nom du produit</th>
                            <th>Code Barre</th>
                            <th class="text-end">Prix Achat</th>
                            <th class="text-end">Prix Vente</th>
                            <th class="text-center">Stock</th>
                            <th class="text-center">Alerte</th>
                            <th class="text-center">Statut</th>
                            <th class="text-center">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($produits as $p): ?>
                    <tr class="<?= $p['actif'] ? '' : 'table-secondary' ?>">
                        <td class="text-muted fw-light"><?= $p['id'] ?></td>
                        <td>
                            <div class="fw-semibold">
                                <?= htmlspecialchars($p['nom']) ?>
                                <?php if (!empty($p['en_promotion'])): ?>
                                    <span class="promo-badge"><i class="bi bi-tag-fill"></i> PROMO</span>
                                <?php endif; ?>
                            </div>
                            <?php if (!empty($p['description'])): ?>
                            <small class="text-muted">
                                <?= htmlspecialchars(substr($p['description'], 0, 45)) ?><?= strlen($p['description']) > 45 ? '…' : '' ?>
                            </small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($p['code_barre']): ?>
                                <code class="bg-light px-2 py-1 rounded"><?= htmlspecialchars($p['code_barre']) ?></code>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end">
                            <span class="text-muted"><?= number_format($p['prix_achat'], 0, ',', ' ') ?> <small><?= $config['devise'] ?></small></span>
                        </td>
                        <td class="text-end">
                            <?php if (!empty($p['en_promotion']) && !empty($p['prix_promo'])): ?>
                                <div class="prix-barre"><?= number_format($p['prix_vente'], 0, ',', ' ') ?> <?= $config['devise'] ?></div>
                                <div class="prix-promo fs-6">
                                    <?= number_format($p['prix_promo'], 0, ',', ' ') ?> <small><?= $config['devise'] ?></small>
                                </div>
                            <?php else: ?>
                                <span class="fw-bold text-primary fs-6">
                                    <?= number_format($p['prix_vente'], 0, ',', ' ') ?> <small><?= $config['devise'] ?></small>
                                </span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <?php if ($p['stock_actuel'] <= 0): ?>
                                <span class="badge bg-danger badge-stock"><i class="bi bi-x-circle me-1"></i>Rupture</span>
                            <?php elseif ($p['stock_actuel'] <= $p['stock_alerte']): ?>
                                <span class="badge bg-warning text-dark badge-stock"><i class="bi bi-exclamation-triangle me-1"></i><?= $p['stock_actuel'] ?></span>
                            <?php else: ?>
                                <span class="badge bg-success badge-stock"><i class="bi bi-check-circle me-1"></i><?= $p['stock_actuel'] ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <span class="badge bg-secondary"><?= $p['stock_alerte'] ?></span>
                        </td>
                        <td class="text-center">
                            <?php if ($p['actif']): ?>
                                <span class="badge bg-success"><i class="bi bi-check-lg me-1"></i>Actif</span>
                            <?php else: ?>
                                <span class="badge bg-secondary"><i class="bi bi-slash-circle me-1"></i>Inactif</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-center">
                            <div class="d-flex justify-content-center gap-1 flex-wrap">

                                <!-- Historique -->
                                <button class="btn btn-sm btn-outline-info btn-action"
                                        title="Voir l'historique des opérations"
                                        onclick="ouvrirHistorique(<?= (int)$p['id'] ?>, '<?= htmlspecialchars(addslashes($p['nom']), ENT_QUOTES) ?>')">
                                    <i class="bi bi-clock-history"></i>
                                </button>

                                <!-- Modifier -->
                                <button class="btn btn-sm btn-outline-primary btn-action"
                                        title="Modifier ce produit"
                                        onclick='chargerEdit(<?= htmlspecialchars(json_encode($p), ENT_QUOTES) ?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>

                                <!-- Activer/Désactiver -->
                                <form method="POST" class="d-inline m-0">
                                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                    <button type="submit"
                                            class="btn btn-sm btn-action btn-outline-<?= $p['actif'] ? 'warning' : 'success' ?>"
                                            title="<?= $p['actif'] ? 'Désactiver' : 'Activer' ?>">
                                        <i class="bi bi-<?= $p['actif'] ? 'eye-slash' : 'eye' ?>"></i>
                                    </button>
                                </form>

                                <!-- Supprimer -->
                                <form method="POST" class="d-inline m-0"
                                      onsubmit="return confirm('Supprimer « <?= htmlspecialchars(addslashes($p['nom'])) ?> » définitivement ?')">
                                    <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id" value="<?= $p['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger btn-action" title="Supprimer">
                                        <i class="bi bi-trash"></i>
                                    </button>
                                </form>

                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr class="table-light">
                            <td colspan="5" class="text-end text-muted small fw-semibold py-2">Total stock cumulé :</td>
                            <td class="text-center fw-bold text-primary">
                                <?= array_sum(array_column($produits, 'stock_actuel')) ?>
                            </td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

</div>

<!-- ══ MODAL Ajout/Modif produit ══ -->
<div class="modal fade" id="modalProd" tabindex="-1">
<div class="modal-dialog modal-lg modal-dialog-centered">
<div class="modal-content border-0 shadow-lg">
    <div class="modal-header border-0" style="background:linear-gradient(135deg,#1a237e,#1565c0)">
        <h5 class="modal-title text-white fw-bold" id="modalTitre">
            <i class="bi bi-box-seam me-2"></i>Nouveau Produit
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
    </div>

    <form method="POST" id="formProd">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="action"     id="f_action" value="ajouter">
        <input type="hidden" name="id"         id="f_id"     value="">

        <div class="modal-body p-4">
            <div class="row g-3">
                <div class="col-md-8">
                    <label class="form-label fw-semibold">Nom du produit <span class="text-danger">*</span></label>
                    <input type="text" name="nom" id="f_nom" class="form-control form-control-lg" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Code Barre</label>
                    <input type="text" name="code_barre" id="f_code_barre" class="form-control form-control-lg" placeholder="Optionnel">
                </div>
                <div class="col-12">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea name="description" id="f_description" class="form-control" rows="2"></textarea>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Prix d'achat (<?= $config['devise'] ?>) <span class="text-danger">*</span></label>
                    <input type="number" name="prix_achat" id="f_prix_achat" class="form-control form-control-lg" min="0" step="1" value="0" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Prix de vente (<?= $config['devise'] ?>) <span class="text-danger">*</span></label>
                    <input type="number" name="prix_vente" id="f_prix_vente" class="form-control form-control-lg" min="1" step="1" value="0" required>
                </div>
                <div class="col-md-4">
                    <label class="form-label fw-semibold">Seuil d'alerte</label>
                    <input type="number" name="stock_alerte" id="f_stock_alerte" class="form-control form-control-lg" min="0" value="5">
                    <div class="form-text">Alerte si stock ≤ cette valeur</div>
                </div>

                <!-- ═══ Bloc Promotion ═══ -->
                <div class="col-12">
                    <div id="promo-block" class="disabled">
                        <div class="form-check form-switch mb-2">
                            <input class="form-check-input" type="checkbox" name="en_promotion" id="f_en_promotion" value="1">
                            <label class="form-check-label fw-bold text-danger" for="f_en_promotion">
                                <i class="bi bi-tag-fill me-1"></i>Mettre ce produit en promotion
                            </label>
                        </div>
                        <div class="row g-2 align-items-end" id="promo-fields">
                            <div class="col-md-5">
                                <label class="form-label fw-semibold small">Prix promotionnel (<?= $config['devise'] ?>)</label>
                                <input type="number" name="prix_promo" id="f_prix_promo" class="form-control" min="1" step="1" value="0">
                            </div>
                            <div class="col-md-7">
                                <div class="alert alert-warning py-2 mb-0 small" id="promo-resume" style="display:none">
                                    <i class="bi bi-info-circle me-1"></i>
                                    <span id="promo-resume-text">—</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Aperçu marge -->
                <div class="col-12" id="marge-zone" style="display:none">
                    <div class="p-3 rounded-3" id="marge-box" style="background:#f0f4f8;border-left:4px solid #1565c0">
                        <div class="row text-center g-2">
                            <div class="col-4">
                                <div class="text-muted small">Prix achat</div>
                                <div class="fw-bold" id="marge-pa">—</div>
                            </div>
                            <div class="col-4">
                                <div class="text-muted small">Marge brute</div>
                                <div class="fw-bold fs-5" id="marge-val">—</div>
                            </div>
                            <div class="col-4">
                                <div class="text-muted small">Taux de marge</div>
                                <div class="fw-bold" id="marge-pct">—</div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal-footer border-0 pt-0">
            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                <i class="bi bi-x-lg me-1"></i>Annuler
            </button>
            <button type="submit" class="btn btn-primary px-5">
                <i class="bi bi-check-lg me-1"></i>Enregistrer
            </button>
        </div>
    </form>
</div>
</div>
</div>

<!-- ══ MODAL Historique du produit ══ -->
<div class="modal fade" id="modalHisto" tabindex="-1">
<div class="modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable">
<div class="modal-content border-0 shadow-lg">
    <div class="modal-header border-0" style="background:linear-gradient(135deg,#0d47a1,#1976d2)">
        <h5 class="modal-title text-white fw-bold">
            <i class="bi bi-clock-history me-2"></i>Historique — <span id="histo-nom">—</span>
        </h5>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
    </div>
    <div class="modal-body p-3">

        <!-- Statistiques -->
        <div class="row g-2 mb-3" id="histo-stats">
            <div class="col-md-3">
                <div class="card text-center p-2 bg-light border-0">
                    <small class="text-muted">Stock actuel</small>
                    <div class="fw-bold fs-5 text-primary" id="hs-stock">—</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card text-center p-2 bg-light border-0">
                    <small class="text-muted">Total entrées</small>
                    <div class="fw-bold fs-5 text-success" id="hs-entrees">—</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card text-center p-2 bg-light border-0">
                    <small class="text-muted">Total vendu</small>
                    <div class="fw-bold fs-5 text-danger" id="hs-vendu">—</div>
                </div>
            </div>
            <div class="col-md-3">
                <div class="card text-center p-2 bg-light border-0">
                    <small class="text-muted">CA généré</small>
                    <div class="fw-bold fs-5 text-info" id="hs-ca">—</div>
                </div>
            </div>
        </div>

        <!-- Onglets -->
        <ul class="nav nav-tabs" role="tablist">
            <li class="nav-item">
                <button class="nav-link active" data-bs-toggle="tab" data-bs-target="#tab-all" type="button">
                    <i class="bi bi-list-ul me-1"></i>Tout
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-entrees" type="button">
                    <i class="bi bi-box-arrow-in-down me-1 text-success"></i>Entrées (<span id="cpt-entrees">0</span>)
                </button>
            </li>
            <li class="nav-item">
                <button class="nav-link" data-bs-toggle="tab" data-bs-target="#tab-ventes" type="button">
                    <i class="bi bi-cart-check me-1 text-danger"></i>Ventes (<span id="cpt-ventes">0</span>)
                </button>
            </li>
        </ul>

        <div class="tab-content border border-top-0 p-3" style="max-height:50vh;overflow-y:auto">
            <div class="tab-pane fade show active" id="tab-all">
                <div id="histo-all">
                    <div class="text-center text-muted py-5">
                        <div class="spinner-border text-primary"></div>
                        <div class="mt-2">Chargement…</div>
                    </div>
                </div>
            </div>
            <div class="tab-pane fade" id="tab-entrees">
                <div id="histo-entrees"></div>
            </div>
            <div class="tab-pane fade" id="tab-ventes">
                <div id="histo-ventes"></div>
            </div>
        </div>

    </div>
    <div class="modal-footer border-0">
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Fermer</button>
    </div>
</div>
</div>
</div>

<!-- ══ SCRIPTS ══ -->
<script src="../assets/js/jquery-3.7.1.min.js"></script>
<script src="../assets/js/bootstrap.bundle.min.js"></script>
<script src="../assets/js/jquery.dataTables.min.js"></script>
<script src="../assets/js/dataTables.bootstrap5.min.js"></script>
<script src="../assets/js/dataTables.buttons.min.js"></script>
<script src="../assets/js/buttons.bootstrap5.min.js"></script>
<script src="../assets/js/buttons.print.min.js"></script>
<script src="../assets/js/dataTables.responsive.min.js"></script>
<script src="../assets/js/responsive.bootstrap5.min.js"></script>
<script src="../assets/js/jszip.min.js"></script>
<script src="../assets/js/buttons.html5.min.js"></script>

<script>
const devise = "<?= htmlspecialchars($config['devise']) ?>";

$(document).ready(function () {
    $('#produits-table').DataTable({
        responsive: true,
        pageLength: 25,
        lengthMenu: [[10, 25, 50, 100, -1], [10, 25, 50, 100, 'Tous']],
        order: [[1, 'asc']],
        dom: '<"row align-items-center mb-3"<"col-md-6"<"d-flex align-items-center gap-2"lB>><"col-md-6"f>>rt<"row mt-3"<"col-md-5"i><"col-md-7"p>>',
        buttons: [
            { extend:'excelHtml5', text:'<i class="bi bi-file-earmark-excel me-1"></i>Excel', className:'btn btn-sm btn-outline-success', exportOptions:{ columns:[0,1,2,3,4,5,6,7] } },
            { extend:'csvHtml5',   text:'<i class="bi bi-filetype-csv me-1"></i>CSV',         className:'btn btn-sm btn-outline-secondary', exportOptions:{ columns:[0,1,2,3,4,5,6,7] } },
            { extend:'print',      text:'<i class="bi bi-printer me-1"></i>Imprimer',         className:'btn btn-sm btn-outline-primary',   exportOptions:{ columns:[0,1,2,3,4,5,6,7] },
              customize:function(win){ $(win.document.body).css('font-size','10pt').prepend('<h4 style="text-align:center">Liste des Produits — <?= htmlspecialchars($config['nom_boutique']) ?></h4>'); } },
        ],
        language: { url: 'https://cdn.datatables.net/plug-ins/1.13.8/i18n/fr-FR.json' },
        columnDefs: [
            { orderable: false, targets: [8] },
            { className: 'text-end',    targets: [3, 4] },
            { className: 'text-center', targets: [5, 6, 7, 8] },
        ]
    });
});

/* ── Marge ── */
function calculerMarge() {
    const pa = parseFloat(document.getElementById('f_prix_achat').value) || 0;
    const pv = parseFloat(document.getElementById('f_prix_vente').value) || 0;
    const zone = document.getElementById('marge-zone');
    const box  = document.getElementById('marge-box');
    if (pa > 0 || pv > 0) {
        zone.style.display = '';
        const marge = pv - pa;
        const pct   = pa > 0 ? ((marge / pa) * 100).toFixed(1) : null;
        const color = marge >= 0 ? '#1b5e20' : '#b71c1c';
        const bg    = marge >= 0 ? '#f0faf0' : '#fff0f0';
        const border= marge >= 0 ? '#2e7d32' : '#c62828';
        box.style.background = bg; box.style.borderColor = border;
        document.getElementById('marge-pa').textContent  = new Intl.NumberFormat('fr-FR').format(pa) + ' ' + devise;
        document.getElementById('marge-val').textContent = (marge>=0?'+':'') + new Intl.NumberFormat('fr-FR').format(marge) + ' ' + devise;
        document.getElementById('marge-val').style.color = color;
        document.getElementById('marge-pct').textContent = pct !== null ? pct + ' %' : '—';
        document.getElementById('marge-pct').style.color = color;
    } else {
        zone.style.display = 'none';
    }
}
document.getElementById('f_prix_achat').addEventListener('input', calculerMarge);
document.getElementById('f_prix_vente').addEventListener('input', function(){ calculerMarge(); majPromoResume(); });

/* ── Promotion ── */
const cbPromo  = document.getElementById('f_en_promotion');
const inpPromo = document.getElementById('f_prix_promo');
const block    = document.getElementById('promo-block');

function togglePromoBlock() {
    if (cbPromo.checked) {
        block.classList.remove('disabled');
        inpPromo.disabled = false;
    } else {
        block.classList.add('disabled');
        inpPromo.disabled = true;
    }
    majPromoResume();
}
function majPromoResume() {
    const resume = document.getElementById('promo-resume');
    const txt    = document.getElementById('promo-resume-text');
    if (!cbPromo.checked) { resume.style.display='none'; return; }
    const pv = parseFloat(document.getElementById('f_prix_vente').value) || 0;
    const pp = parseFloat(inpPromo.value) || 0;
    if (pp <= 0 || pv <= 0) {
        resume.style.display=''; resume.className='alert alert-secondary py-2 mb-0 small';
        txt.textContent = 'Saisissez un prix promo valide.'; return;
    }
    if (pp >= pv) {
        resume.style.display=''; resume.className='alert alert-danger py-2 mb-0 small';
        txt.textContent = 'Le prix promo doit être inférieur au prix de vente.'; return;
    }
    const eco = pv - pp;
    const pct = ((eco / pv) * 100).toFixed(1);
    resume.style.display=''; resume.className='alert alert-success py-2 mb-0 small';
    txt.innerHTML = `Économie : <strong>${new Intl.NumberFormat('fr-FR').format(eco)} ${devise}</strong> (-${pct}%)`;
}
cbPromo.addEventListener('change', togglePromoBlock);
inpPromo.addEventListener('input', majPromoResume);

/* ── Reset ── */
function resetForm() {
    document.getElementById('modalTitre').innerHTML = '<i class="bi bi-plus-lg me-2"></i>Nouveau Produit';
    document.getElementById('f_action').value = 'ajouter';
    document.getElementById('f_id').value = '';
    document.getElementById('f_nom').value = '';
    document.getElementById('f_description').value = '';
    document.getElementById('f_code_barre').value  = '';
    document.getElementById('f_prix_achat').value  = '0';
    document.getElementById('f_prix_vente').value  = '0';
    document.getElementById('f_stock_alerte').value= '5';
    cbPromo.checked = false;
    inpPromo.value  = '0';
    togglePromoBlock();
    document.getElementById('marge-zone').style.display = 'none';
}

/* ── Édition ── */
function chargerEdit(p) {
    document.getElementById('modalTitre').innerHTML = '<i class="bi bi-pencil me-2"></i>Modifier le Produit';
    document.getElementById('f_action').value = 'modifier';
    document.getElementById('f_id').value     = p.id;
    document.getElementById('f_nom').value    = p.nom;
    document.getElementById('f_description').value = p.description || '';
    document.getElementById('f_code_barre').value  = p.code_barre  || '';
    document.getElementById('f_prix_achat').value  = p.prix_achat;
    document.getElementById('f_prix_vente').value  = p.prix_vente;
    document.getElementById('f_stock_alerte').value= p.stock_alerte;
    cbPromo.checked = !!parseInt(p.en_promotion || 0);
    inpPromo.value  = p.prix_promo || '0';
    togglePromoBlock();
    calculerMarge();
    new bootstrap.Modal(document.getElementById('modalProd')).show();
}

/* ══════════════════════════════════════════
   HISTORIQUE D'UN PRODUIT
══════════════════════════════════════════ */
function fmtDt(s) {
    const d = new Date(s.replace(' ', 'T'));
    return d.toLocaleDateString('fr-FR') + ' ' +
           d.toLocaleTimeString('fr-FR', {hour:'2-digit', minute:'2-digit'});
}
function fmtNb(n) { return Number(n).toLocaleString('fr-FR'); }

function ouvrirHistorique(id, nom) {
    document.getElementById('histo-nom').textContent = nom;
    ['histo-all','histo-entrees','histo-ventes'].forEach(k => {
        document.getElementById(k).innerHTML =
            '<div class="text-center text-muted py-5"><div class="spinner-border text-primary"></div><div class="mt-2">Chargement…</div></div>';
    });
    new bootstrap.Modal(document.getElementById('modalHisto')).show();

    fetch('historique_produit.php?id=' + id)
        .then(r => r.json())
        .then(data => {
            if (!data.success) {
                document.getElementById('histo-all').innerHTML =
                    '<div class="alert alert-danger">Erreur : ' + (data.message || 'Inconnue') + '</div>';
                return;
            }
            // Stats
            document.getElementById('hs-stock').textContent   = fmtNb(data.produit.stock_actuel);
            document.getElementById('hs-entrees').textContent = '+' + fmtNb(data.totalEntrees);
            document.getElementById('hs-vendu').textContent   = '-' + fmtNb(data.totalVendu);
            document.getElementById('hs-ca').textContent      = fmtNb(data.caGenere) + ' ' + devise;
            document.getElementById('cpt-entrees').textContent = data.entrees.length;
            document.getElementById('cpt-ventes').textContent  = data.ventes.length;

            // Constructeurs HTML
            const itemEntree = (e) => `
                <div class="timeline-item entree">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="badge bg-success me-1"><i class="bi bi-box-arrow-in-down"></i> Entrée stock</span>
                            <strong class="text-success">+${fmtNb(e.quantite)} unités</strong>
                            ${e.commentaire ? `<small class="text-muted ms-2">— ${escapeHtml(e.commentaire)}</small>` : ''}
                        </div>
                        <small class="text-muted">${fmtDt(e.created_at)}</small>
                    </div>
                    <small class="text-muted">Par ${escapeHtml((e.prenom||'')+' '+(e.unom||''))}</small>
                </div>`;

            const itemVente = (v) => `
                <div class="timeline-item vente">
                    <div class="d-flex justify-content-between align-items-start">
                        <div>
                            <span class="badge bg-danger me-1"><i class="bi bi-cart-check"></i> Vente</span>
                            <strong class="text-danger">-${fmtNb(v.quantite)} unités</strong>
                            <span class="text-muted ms-2">à ${fmtNb(v.prix_unitaire)} ${devise}</span>
                            <span class="badge bg-light text-dark ms-1">N° ${escapeHtml(v.numero)}</span>
                        </div>
                        <small class="text-muted">${fmtDt(v.created_at)}</small>
                    </div>
                    <small class="text-muted">Vendeur : ${escapeHtml((v.prenom||'')+' '+(v.unom||''))} • Total ligne : <strong>${fmtNb(v.prix_unitaire * v.quantite)} ${devise}</strong></small>
                </div>`;

            // Onglet Entrées
            document.getElementById('histo-entrees').innerHTML =
                data.entrees.length ? data.entrees.map(itemEntree).join('')
                                    : '<div class="text-center text-muted py-4">Aucune entrée enregistrée.</div>';

            // Onglet Ventes
            document.getElementById('histo-ventes').innerHTML =
                data.ventes.length ? data.ventes.map(itemVente).join('')
                                   : '<div class="text-center text-muted py-4">Aucune vente enregistrée.</div>';

            // Onglet "Tout" : fusion + tri par date desc
            const all = []
                .concat(data.entrees.map(e => ({ type:'entree', date:e.created_at, html:itemEntree(e) })))
                .concat(data.ventes.map(v  => ({ type:'vente',  date:v.created_at, html:itemVente(v)  })))
                .sort((a,b) => new Date(b.date) - new Date(a.date));

            document.getElementById('histo-all').innerHTML =
                all.length ? all.map(x => x.html).join('')
                           : '<div class="text-center text-muted py-4">Aucune opération enregistrée.</div>';
        })
        .catch(err => {
            document.getElementById('histo-all').innerHTML =
                '<div class="alert alert-danger">Erreur réseau : ' + err.message + '</div>';
        });
}

function escapeHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, m => ({
        '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
    }[m]));
}
</script>

</body>
</html>
