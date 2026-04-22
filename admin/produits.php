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

    // ── AJOUTER ──────────────────────────────────────────────
    if ($action === 'ajouter' && $nom && $prix_vente > 0) {

        $stmt = $db->prepare(
            "INSERT INTO produits
                (nom, description, code_barre, prix_achat, prix_vente, stock_alerte)
             VALUES
                (:nom, :description, :code_barre, :prix_achat, :prix_vente, :stock_alerte)"
        );
        $stmt->execute([
            ':nom'          => $nom,
            ':description'  => $description,
            ':code_barre'   => $code_barre,
            ':prix_achat'   => $prix_achat,
            ':prix_vente'   => $prix_vente,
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
                stock_alerte = :stock_alerte
             WHERE id = :id"
        );
        $stmt->execute([
            ':nom'          => $nom,
            ':description'  => $description,
            ':code_barre'   => $code_barre,
            ':prix_achat'   => $prix_achat,
            ':prix_vente'   => $prix_vente,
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

// ── Chargement de TOUS les produits (DataTables gère la recherche) ──
$produits = $db->query("SELECT * FROM produits ORDER BY nom ASC")->fetchAll();

require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>

<!-- DataTables CSS -->
<link rel="stylesheet"
      href="https://cdn.datatables.net/1.13.8/css/dataTables.bootstrap5.min.css">
<link rel="stylesheet"
      href="https://cdn.datatables.net/buttons/2.4.2/css/buttons.bootstrap5.min.css">
<link rel="stylesheet"
      href="https://cdn.datatables.net/responsive/2.5.0/css/responsive.bootstrap5.min.css">

<style>
/* ── Personnalisation DataTables ── */
.dataTables_wrapper .dataTables_filter input {
    border: 1px solid #ced4da;
    border-radius: 8px;
    padding: 6px 12px;
    width: 280px;
}
.dataTables_wrapper .dataTables_filter input:focus {
    outline: none;
    border-color: #1565c0;
    box-shadow: 0 0 0 3px rgba(21,101,192,.15);
}
.dataTables_wrapper .dataTables_length select {
    border-radius: 8px;
    border: 1px solid #ced4da;
    padding: 4px 8px;
}
.dataTables_wrapper .dataTables_info,
.dataTables_wrapper .dataTables_paginate {
    margin-top: 12px;
}
.dataTables_wrapper .page-link {
    color: #1a237e;
}
.dataTables_wrapper .page-item.active .page-link {
    background-color: #1a237e;
    border-color:     #1a237e;
}
table.dataTable tbody tr:hover {
    background-color: #f0f4f8 !important;
}
.badge-stock {
    font-size: .8rem;
    padding: 5px 10px;
    border-radius: 20px;
}
.btn-action {
    width: 32px;
    height: 32px;
    padding: 0;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
}
#produits-table_filter label {
    display: flex;
    align-items: center;
    gap: 8px;
    font-weight: 600;
    color: #1a237e;
}
dt-search-icon::before {
    content: "🔍 ";
}
</style>

<div class="main-content">

    <!-- Topbar -->
    <div class="topbar">
        <h5 class="mb-0 fw-bold text-primary">
            <i class="bi bi-box-seam me-2"></i>Gestion des Produits
        </h5>
        <button class="btn btn-primary"
                data-bs-toggle="modal"
                data-bs-target="#modalProd"
                onclick="resetForm()">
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
        ?>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center"
                 style="background:linear-gradient(135deg,#1a237e,#3949ab);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">
                    Total produits
                </div>
                <div style="font-size:2rem;font-weight:800"><?= $total_produits ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center"
                 style="background:linear-gradient(135deg,#1b5e20,#2e7d32);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">
                    Produits actifs
                </div>
                <div style="font-size:2rem;font-weight:800"><?= $actifs ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center"
                 style="background:linear-gradient(135deg,#e65100,#f57c00);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">
                    Stock faible
                </div>
                <div style="font-size:2rem;font-weight:800"><?= $en_alerte ?></div>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 text-white text-center"
                 style="background:linear-gradient(135deg,#b71c1c,#e53935);border-radius:12px">
                <div style="font-size:11px;opacity:.8;text-transform:uppercase;letter-spacing:1px">
                    En rupture
                </div>
                <div style="font-size:2rem;font-weight:800"><?= $en_rupture ?></div>
            </div>
        </div>
    </div>

    <!-- Tableau DataTables -->
    <div class="card">
        <div class="card-body p-3">
            <div class="table-responsive">
                <table id="produits-table"
                       class="table table-hover table-striped align-middle w-100">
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
                            <div class="fw-semibold"><?= htmlspecialchars($p['nom']) ?></div>
                            <?php if (!empty($p['description'])): ?>
                            <small class="text-muted">
                                <?= htmlspecialchars(substr($p['description'], 0, 45)) ?>
                                <?= strlen($p['description']) > 45 ? '…' : '' ?>
                            </small>
                            <?php endif; ?>
                        </td>

                        <td>
                            <?php if ($p['code_barre']): ?>
                                <code class="bg-light px-2 py-1 rounded">
                                    <?= htmlspecialchars($p['code_barre']) ?>
                                </code>
                            <?php else: ?>
                                <span class="text-muted">—</span>
                            <?php endif; ?>
                        </td>

                        <td class="text-end">
                            <span class="text-muted">
                                <?= number_format($p['prix_achat'], 0, ',', ' ') ?>
                                <small><?= $config['devise'] ?></small>
                            </span>
                        </td>

                        <td class="text-end">
                            <span class="fw-bold text-primary fs-6">
                                <?= number_format($p['prix_vente'], 0, ',', ' ') ?>
                                <small><?= $config['devise'] ?></small>
                            </span>
                        </td>

                        <td class="text-center">
                            <?php if ($p['stock_actuel'] <= 0): ?>
                                <span class="badge bg-danger badge-stock">
                                    <i class="bi bi-x-circle me-1"></i>Rupture
                                </span>
                            <?php elseif ($p['stock_actuel'] <= $p['stock_alerte']): ?>
                                <span class="badge bg-warning text-dark badge-stock">
                                    <i class="bi bi-exclamation-triangle me-1"></i>
                                    <?= $p['stock_actuel'] ?>
                                </span>
                            <?php else: ?>
                                <span class="badge bg-success badge-stock">
                                    <i class="bi bi-check-circle me-1"></i>
                                    <?= $p['stock_actuel'] ?>
                                </span>
                            <?php endif; ?>
                        </td>

                        <td class="text-center">
                            <span class="badge bg-secondary">
                                <?= $p['stock_alerte'] ?>
                            </span>
                        </td>

                        <td class="text-center">
                            <?php if ($p['actif']): ?>
                                <span class="badge bg-success">
                                    <i class="bi bi-check-lg me-1"></i>Actif
                                </span>
                            <?php else: ?>
                                <span class="badge bg-secondary">
                                    <i class="bi bi-slash-circle me-1"></i>Inactif
                                </span>
                            <?php endif; ?>
                        </td>

                        <td class="text-center">
                            <div class="d-flex justify-content-center gap-1">

                                <!-- Modifier -->
                                <button class="btn btn-sm btn-outline-primary btn-action"
                                        title="Modifier ce produit"
                                        onclick='chargerEdit(<?= htmlspecialchars(
                                            json_encode($p), ENT_QUOTES
                                        ) ?>)'>
                                    <i class="bi bi-pencil"></i>
                                </button>

                                <!-- Activer / Désactiver -->
                                <form method="POST" class="d-inline m-0">
                                    <input type="hidden" name="csrf_token"
                                           value="<?= csrfToken() ?>">
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="id"     value="<?= $p['id'] ?>">
                                    <button type="submit"
                                            class="btn btn-sm btn-action
                                                   btn-outline-<?= $p['actif'] ? 'warning' : 'success' ?>"
                                            title="<?= $p['actif'] ? 'Désactiver' : 'Activer' ?>">
                                        <i class="bi bi-<?= $p['actif'] ? 'eye-slash' : 'eye' ?>"></i>
                                    </button>
                                </form>

                                <!-- Supprimer -->
                                <form method="POST" class="d-inline m-0"
                                      onsubmit="return confirm('Supprimer « <?= htmlspecialchars(
                                          addslashes($p['nom'])
                                      ) ?> » définitivement ?')">
                                    <input type="hidden" name="csrf_token"
                                           value="<?= csrfToken() ?>">
                                    <input type="hidden" name="action" value="supprimer">
                                    <input type="hidden" name="id"     value="<?= $p['id'] ?>">
                                    <button type="submit"
                                            class="btn btn-sm btn-outline-danger btn-action"
                                            title="Supprimer">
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
                            <td colspan="5" class="text-end text-muted small fw-semibold py-2">
                                Total stock cumulé :
                            </td>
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

</div><!-- /main-content -->


<!-- ══════════════════════════════════════
     MODAL Ajout / Modification produit
══════════════════════════════════════ -->
<div class="modal fade" id="modalProd" tabindex="-1">
<div class="modal-dialog modal-lg modal-dialog-centered">
<div class="modal-content border-0 shadow-lg">

    <div class="modal-header border-0"
         style="background:linear-gradient(135deg,#1a237e,#1565c0)">
        <h5 class="modal-title text-white fw-bold" id="modalTitre">
            <i class="bi bi-box-seam me-2"></i>Nouveau Produit
        </h5>
        <button type="button" class="btn-close btn-close-white"
                data-bs-dismiss="modal"></button>
    </div>

    <form method="POST" id="formProd">
        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
        <input type="hidden" name="action"     id="f_action" value="ajouter">
        <input type="hidden" name="id"         id="f_id"     value="">

        <div class="modal-body p-4">
            <div class="row g-3">

                <div class="col-md-8">
                    <label class="form-label fw-semibold">
                        Nom du produit <span class="text-danger">*</span>
                    </label>
                    <input type="text" name="nom" id="f_nom"
                           class="form-control form-control-lg"
                           placeholder="ex : Labou sanni +"
                           required>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold">Code Barre</label>
                    <input type="text" name="code_barre" id="f_code_barre"
                           class="form-control form-control-lg"
                           placeholder="Optionnel">
                </div>

                <div class="col-12">
                    <label class="form-label fw-semibold">Description</label>
                    <textarea name="description" id="f_description"
                              class="form-control" rows="2"
                              placeholder="Description courte…"></textarea>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold">
                        Prix d'achat (<?= $config['devise'] ?>)
                        <span class="text-danger">*</span>
                    </label>
                    <input type="number" name="prix_achat" id="f_prix_achat"
                           class="form-control form-control-lg"
                           min="0" step="1" value="0" required>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold">
                        Prix de vente (<?= $config['devise'] ?>)
                        <span class="text-danger">*</span>
                    </label>
                    <input type="number" name="prix_vente" id="f_prix_vente"
                           class="form-control form-control-lg"
                           min="1" step="1" value="0" required>
                </div>

                <div class="col-md-4">
                    <label class="form-label fw-semibold">Seuil d'alerte</label>
                    <input type="number" name="stock_alerte" id="f_stock_alerte"
                           class="form-control form-control-lg"
                           min="0" value="5">
                    <div class="form-text">Alerte si stock ≤ cette valeur</div>
                </div>

                <!-- Aperçu marge en temps réel -->
                <div class="col-12" id="marge-zone" style="display:none">
                    <div class="p-3 rounded-3" id="marge-box"
                         style="background:#f0f4f8;border-left:4px solid #1565c0">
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
            <button type="button" class="btn btn-outline-secondary"
                    data-bs-dismiss="modal">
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


<!-- ══════════════════════════════════
     SCRIPTS
══════════════════════════════════ -->
<!-- jQuery (requis par DataTables) -->
<script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>

<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- DataTables core + plugins -->
<script src="https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js"></script>
<script src="https://cdn.datatables.net/1.13.8/js/dataTables.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.bootstrap5.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.print.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js"></script>
<script src="https://cdn.datatables.net/responsive/2.5.0/js/responsive.bootstrap5.min.js"></script>
<!-- Export Excel/CSV -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>

<script>
const devise = "<?= htmlspecialchars($config['devise']) ?>";

// ══════════════════════════════════════════════════════════
//  Initialisation DataTables
// ══════════════════════════════════════════════════════════
$(document).ready(function () {
    $('#produits-table').DataTable({
        responsive : true,
        pageLength : 25,
        lengthMenu : [[10, 25, 50, 100, -1],
                      [10, 25, 50, 100, 'Tous']],
        order      : [[1, 'asc']], // tri par nom par défaut

        // Boutons d'export
        dom: '<"row align-items-center mb-3"' +
                 '<"col-md-6"<"d-flex align-items-center gap-2"lB>>' +
                 '<"col-md-6"f>' +
             '>' +
             'rt' +
             '<"row mt-3"' +
                 '<"col-md-5"i>' +
                 '<"col-md-7"p>' +
             '>',

        buttons: [
            {
                extend   : 'excelHtml5',
                text     : '<i class="bi bi-file-earmark-excel me-1"></i>Excel',
                className: 'btn btn-sm btn-outline-success',
                exportOptions: { columns: [0,1,2,3,4,5,6,7] }
            },
            {
                extend   : 'csvHtml5',
                text     : '<i class="bi bi-filetype-csv me-1"></i>CSV',
                className: 'btn btn-sm btn-outline-secondary',
                exportOptions: { columns: [0,1,2,3,4,5,6,7] }
            },
            {
                extend   : 'print',
                text     : '<i class="bi bi-printer me-1"></i>Imprimer',
                className: 'btn btn-sm btn-outline-primary',
                exportOptions: { columns: [0,1,2,3,4,5,6,7] },
                customize: function (win) {
                    $(win.document.body)
                        .css('font-size', '10pt')
                        .prepend('<h4 style="text-align:center">Liste des Produits — <?= htmlspecialchars($config['nom_boutique']) ?></h4>');
                }
            },
        ],

        language: {
            url: 'https://cdn.datatables.net/plug-ins/1.13.8/i18n/fr-FR.json'
        },

        // Colonnes non triables : Actions (col 8)
        columnDefs: [
            { orderable: false, targets: [8] },
            { className: 'text-end',    targets: [3, 4] },
            { className: 'text-center', targets: [5, 6, 7, 8] },
        ],

        // Coloration rapide des lignes selon stock
        createdRow: function (row, data, index) {
            const stockCell = $(row).find('td:eq(5)');
            if (stockCell.text().includes('Rupture')) {
                $(row).addClass('table-danger bg-opacity-25');
            }
        },

        initComplete: function () {
            // Personnaliser le label recherche
            $('.dataTables_filter label').html(
                '<i class="bi bi-search me-2 text-primary"></i>' +
                '<input type="search" class="form-control" ' +
                'placeholder="Rechercher un produit, code barre…">'
            );
        }
    });
});

// ══════════════════════════════════════════════════════════
//  Calcul marge en temps réel
// ══════════════════════════════════════════════════════════
function calculerMarge() {
    const pa  = parseFloat(document.getElementById('f_prix_achat').value) || 0;
    const pv  = parseFloat(document.getElementById('f_prix_vente').value) || 0;
    const zone = document.getElementById('marge-zone');
    const box  = document.getElementById('marge-box');

    if (pa > 0 || pv > 0) {
        zone.style.display = '';
        const marge = pv - pa;
        const pct   = pa > 0 ? ((marge / pa) * 100).toFixed(1) : '—';
        const color = marge >= 0 ? '#1b5e20' : '#b71c1c';
        const bg    = marge >= 0 ? '#f0faf0' : '#fff0f0';
        const border= marge >= 0 ? '#2e7d32' : '#c62828';

        box.style.background   = bg;
        box.style.borderColor  = border;

        document.getElementById('marge-pa').textContent =
            new Intl.NumberFormat('fr-FR').format(pa) + ' ' + devise;
        document.getElementById('marge-val').textContent =
            (marge >= 0 ? '+' : '') +
            new Intl.NumberFormat('fr-FR').format(marge) + ' ' + devise;
        document.getElementById('marge-val').style.color = color;
        document.getElementById('marge-pct').textContent =
            typeof pct === 'number' || !isNaN(pct) ? pct + ' %' : '—';
        document.getElementById('marge-pct').style.color = color;
    } else {
        zone.style.display = 'none';
    }
}

document.getElementById('f_prix_achat').addEventListener('input', calculerMarge);
document.getElementById('f_prix_vente').addEventListener('input', calculerMarge);

// ══════════════════════════════════════════════════════════
//  Réinitialiser le formulaire (nouveau produit)
// ══════════════════════════════════════════════════════════
function resetForm() {
    document.getElementById('modalTitre').innerHTML =
        '<i class="bi bi-plus-lg me-2"></i>Nouveau Produit';
    document.getElementById('f_action').value       = 'ajouter';
    document.getElementById('f_id').value           = '';
    document.getElementById('f_nom').value          = '';
    document.getElementById('f_description').value  = '';
    document.getElementById('f_code_barre').value   = '';
    document.getElementById('f_prix_achat').value   = '0';
    document.getElementById('f_prix_vente').value   = '0';
    document.getElementById('f_stock_alerte').value = '5';
    document.getElementById('marge-zone').style.display = 'none';
}

// ══════════════════════════════════════════════════════════
//  Charger les données pour modification
// ══════════════════════════════════════════════════════════
function chargerEdit(p) {
    document.getElementById('modalTitre').innerHTML =
        '<i class="bi bi-pencil me-2"></i>Modifier le Produit';
    document.getElementById('f_action').value        = 'modifier';
    document.getElementById('f_id').value            = p.id;
    document.getElementById('f_nom').value           = p.nom;
    document.getElementById('f_description').value   = p.description  || '';
    document.getElementById('f_code_barre').value    = p.code_barre   || '';
    document.getElementById('f_prix_achat').value    = p.prix_achat;
    document.getElementById('f_prix_vente').value    = p.prix_vente;
    document.getElementById('f_stock_alerte').value  = p.stock_alerte;
    calculerMarge();
    new bootstrap.Modal(document.getElementById('modalProd')).show();
}
</script>

</body>
</html>
