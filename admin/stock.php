<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();

$db = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Stocks';
$user = utilisateurConnecte();

/* =======================================================
   TRAITEMENT POST — création / modification / suppression
   ======================================================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifierCsrf();
    $action = $_POST['action'] ?? 'create';

    try {
        /* ---------- CREATION ---------- */
        if ($action === 'create') {
            $pid = (int)($_POST['produit_id'] ?? 0);
            $qte = (int)($_POST['quantite'] ?? 0);
            $com = trim($_POST['commentaire'] ?? '');

            if ($pid <= 0 || $qte <= 0) {
                flash('Donnees invalides.', 'danger');
            } else {
                $db->beginTransaction();
                $db->prepare('INSERT INTO entrees_stock (produit_id,quantite,commentaire,admin_id)
                              VALUES (:p,:q,:c,:a)')
                   ->execute([':p'=>$pid, ':q'=>$qte, ':c'=>$com, ':a'=>$user['id']]);
                $db->prepare('UPDATE produits SET stock_actuel = stock_actuel + :q WHERE id = :p')
                   ->execute([':q'=>$qte, ':p'=>$pid]);
                $db->commit();
                flash("Entree enregistree : +$qte unites.");
            }
        }

        /* ---------- MODIFICATION ---------- */
        elseif ($action === 'update') {
            $eid    = (int)($_POST['entree_id'] ?? 0);
            $newQte = (int)($_POST['quantite'] ?? 0);
            $newCom = trim($_POST['commentaire'] ?? '');

            if ($eid <= 0 || $newQte <= 0) {
                flash('Donnees invalides.', 'danger');
            } else {
                $db->beginTransaction();
                $stmt = $db->prepare('SELECT produit_id, quantite FROM entrees_stock WHERE id = :id FOR UPDATE');
                $stmt->execute([':id'=>$eid]);
                $entree = $stmt->fetch();

                if (!$entree) {
                    $db->rollBack();
                    flash('Entree introuvable.', 'danger');
                } else {
                    $delta = $newQte - (int)$entree['quantite'];

                    $stockStmt = $db->prepare('SELECT stock_actuel FROM produits WHERE id = :p FOR UPDATE');
                    $stockStmt->execute([':p'=>$entree['produit_id']]);
                    $stockActuel = (int)$stockStmt->fetchColumn();

                    if ($stockActuel + $delta < 0) {
                        $db->rollBack();
                        flash("Modification impossible : le stock deviendrait negatif (stock actuel : $stockActuel).", 'danger');
                    } else {
                        $db->prepare('UPDATE entrees_stock SET quantite = :q, commentaire = :c WHERE id = :id')
                           ->execute([':q'=>$newQte, ':c'=>$newCom, ':id'=>$eid]);
                        $db->prepare('UPDATE produits SET stock_actuel = stock_actuel + :d WHERE id = :p')
                           ->execute([':d'=>$delta, ':p'=>$entree['produit_id']]);
                        $db->commit();
                        flash("Entree modifiee (ajustement : ".($delta>=0?'+':'').$delta." unites).");
                    }
                }
            }
        }

        /* ---------- SUPPRESSION ---------- */
        elseif ($action === 'delete') {
            $eid = (int)($_POST['entree_id'] ?? 0);
            if ($eid <= 0) {
                flash('Entree invalide.', 'danger');
            } else {
                $db->beginTransaction();
                $stmt = $db->prepare('SELECT produit_id, quantite FROM entrees_stock WHERE id = :id FOR UPDATE');
                $stmt->execute([':id'=>$eid]);
                $entree = $stmt->fetch();

                if (!$entree) {
                    $db->rollBack();
                    flash('Entree introuvable.', 'danger');
                } else {
                    $stockStmt = $db->prepare('SELECT stock_actuel FROM produits WHERE id = :p FOR UPDATE');
                    $stockStmt->execute([':p'=>$entree['produit_id']]);
                    $stockActuel = (int)$stockStmt->fetchColumn();

                    if ($stockActuel - (int)$entree['quantite'] < 0) {
                        $db->rollBack();
                        flash("Suppression impossible : produits deja sortis du stock.", 'danger');
                    } else {
                        $db->prepare('UPDATE produits SET stock_actuel = stock_actuel - :q WHERE id = :p')
                           ->execute([':q'=>$entree['quantite'], ':p'=>$entree['produit_id']]);
                        $db->prepare('DELETE FROM entrees_stock WHERE id = :id')
                           ->execute([':id'=>$eid]);
                        $db->commit();
                        flash('Entree supprimee.');
                    }
                }
            }
        }
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        flash('Erreur : '.$e->getMessage(), 'danger');
    }

    header('Location: stock.php'); exit;
}

/* =======================================================
   LECTURE
   ======================================================= */
$produits = $db->query('SELECT id, nom, stock_actuel
                        FROM produits
                        WHERE actif = 1
                        ORDER BY nom')->fetchAll();

$historique = $db->query('SELECT e.*, p.nom AS pnom, u.prenom, u.nom AS unom
                          FROM entrees_stock e
                          JOIN produits p ON p.id = e.produit_id
                          JOIN utilisateurs u ON u.id = e.admin_id
                          ORDER BY e.created_at DESC
                          LIMIT 50')->fetchAll();

require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<style>
  .stock-card-header{background:linear-gradient(135deg,#1a237e,#1565c0);}
  .stock-search-wrap{position:relative;}
  .stock-search-wrap .bi-search{position:absolute;left:12px;top:50%;transform:translateY(-50%);color:#6c757d;z-index:2;}
  .stock-search-wrap input{padding-left:36px;}
  .stock-list-item{transition:background .15s;}
  .stock-list-item:hover{background:#f1f5f9;}
  .stock-badge{min-width:48px;text-align:center;font-weight:600;}
  .table-historique td{vertical-align:middle;}
  .btn-icon{width:32px;height:32px;padding:0;display:inline-flex;align-items:center;justify-content:center;}

  /* ===== Autocomplete personnalisé ===== */
  .autocomplete-box{
    position:absolute;
    top:100%;
    left:0;
    right:0;
    z-index:1050;
    background:#fff;
    border:1px solid #dee2e6;
    border-radius:.375rem;
    box-shadow:0 6px 18px rgba(0,0,0,.12);
    max-height:280px;
    overflow-y:auto;
    margin-top:2px;
    display:none;
  }
  .autocomplete-box.show{display:block;}
  .autocomplete-item{
    padding:8px 12px;
    cursor:pointer;
    display:flex;
    justify-content:space-between;
    align-items:center;
    border-bottom:1px solid #f1f1f1;
    font-size:.9rem;
  }
  .autocomplete-item:last-child{border-bottom:none;}
  .autocomplete-item:hover,
  .autocomplete-item.active{background:#e7f1ff;}
  .autocomplete-item .ac-nom{flex:1;color:#212529;}
  .autocomplete-item .ac-stock{
    font-weight:600;
    font-size:.78rem;
    padding:2px 8px;
    border-radius:10px;
    margin-left:8px;
    white-space:nowrap;
  }
  .ac-stock.ok    {background:#d1e7dd;color:#0f5132;}
  .ac-stock.low   {background:#fff3cd;color:#664d03;}
  .ac-stock.empty {background:#f8d7da;color:#842029;}
  .autocomplete-empty{padding:10px 12px;color:#6c757d;font-style:italic;font-size:.85rem;text-align:center;}
  mark.ac-hl{background:#fff3a0;padding:0;}
</style>

<div class="main-content">
  <div class="topbar">
    <h5 class="mb-0 fw-bold text-primary">
      <i class="bi bi-archive me-2"></i>Entrees de Stock
    </h5>
  </div>

  <?= afficherFlash() ?>

  <div class="row g-4">
    <!-- ============ COLONNE GAUCHE ============ -->
    <div class="col-lg-4">

      <!-- Formulaire nouvelle entrée -->
      <div class="card shadow-sm">
        <div class="card-header border-0 py-3 stock-card-header">
          <h6 class="text-white fw-bold mb-0">
            <i class="bi bi-plus-circle me-2"></i>Nouvelle Entree
          </h6>
        </div>
        <div class="card-body">
          <form method="POST" id="formEntree" autocomplete="off">
            <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
            <input type="hidden" name="action" value="create">
            <input type="hidden" name="produit_id" id="produit_id" required>

            <div class="mb-3 position-relative">
              <label class="form-label fw-semibold">Produit *</label>
              <div class="stock-search-wrap">
                <i class="bi bi-search"></i>
                <input type="text"
                       id="produit_search"
                       class="form-control"
                       placeholder="Cliquez ou tapez les premieres lettres..."
                       autocomplete="off"
                       required>
                <div class="autocomplete-box" id="autocomplete_box" role="listbox"></div>
              </div>
              <small class="text-muted" id="stock_info"></small>
            </div>

            <div class="mb-3">
              <label class="form-label fw-semibold">Quantite *</label>
              <input type="number" name="quantite" class="form-control" min="1" required>
            </div>

            <div class="mb-3">
              <label class="form-label fw-semibold">Commentaire / N BL</label>
              <input type="text" name="commentaire" class="form-control" placeholder="ex: BL-2026-001">
            </div>

            <button type="submit" class="btn btn-primary w-100">
              <i class="bi bi-plus-lg me-1"></i>Enregistrer
            </button>
          </form>
        </div>
      </div>

      <!-- Etat du stock -->
      <div class="card shadow-sm mt-3">
        <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
          <h6 class="fw-bold text-primary mb-0">
            <i class="bi bi-boxes me-2"></i>Etat du Stock
          </h6>
          <span class="badge bg-secondary"><?= count($produits) ?> produits</span>
        </div>
        <div class="card-body p-2">
          <input type="text" id="filtre_stock" class="form-control form-control-sm mb-2"
                 placeholder="Filtrer la liste...">
          <ul class="list-group list-group-flush" id="liste_stock"
              style="max-height:380px;overflow-y:auto;">
            <?php foreach ($produits as $p):
              $c = $p['stock_actuel'] <= 0 ? 'danger'
                 : ($p['stock_actuel'] <= 5 ? 'warning' : 'success'); ?>
              <li class="list-group-item stock-list-item d-flex justify-content-between align-items-center py-2"
                  data-nom="<?= htmlspecialchars(strtolower($p['nom'])) ?>">
                <small class="text-truncate me-2"><?= htmlspecialchars($p['nom']) ?></small>
                <span class="badge bg-<?= $c ?> stock-badge"><?= $p['stock_actuel'] ?></span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      </div>
    </div>

    <!-- ============ COLONNE DROITE ============ -->
    <div class="col-lg-8">
      <div class="card shadow-sm">
        <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
          <h6 class="fw-bold text-primary mb-0">
            <i class="bi bi-clock-history me-2"></i>Historique (50 dernieres)
          </h6>
          <input type="text" id="filtre_histo" class="form-control form-control-sm w-auto"
                 placeholder="Rechercher dans l'historique...">
        </div>
        <div class="card-body p-0">
          <div class="table-responsive">
            <table class="table table-hover table-striped mb-0 table-historique">
              <thead class="table-dark">
                <tr>
                  <th>Date</th>
                  <th>Produit</th>
                  <th class="text-center">Qte</th>
                  <th>Commentaire</th>
                  <th>Admin</th>
                  <th class="text-center">Actions</th>
                </tr>
              </thead>
              <tbody id="tbody_histo">
                <?php foreach ($historique as $e): ?>
                  <tr data-search="<?= htmlspecialchars(strtolower($e['pnom'].' '.$e['commentaire'].' '.$e['prenom'].' '.$e['unom'])) ?>">
                    <td><small><?= date('d/m/Y H:i', strtotime($e['created_at'])) ?></small></td>
                    <td class="fw-semibold"><?= htmlspecialchars($e['pnom']) ?></td>
                    <td class="text-center">
                      <span class="badge bg-success fs-6">+<?= $e['quantite'] ?></span>
                    </td>
                    <td><small class="text-muted"><?= htmlspecialchars($e['commentaire'] ?: '--') ?></small></td>
                    <td><small><?= htmlspecialchars($e['prenom'].' '.$e['unom']) ?></small></td>
                    <td class="text-center">
                      <button type="button"
                              class="btn btn-sm btn-outline-primary btn-icon me-1"
                              title="Modifier"
                              data-bs-toggle="modal"
                              data-bs-target="#modalEdit"
                              data-id="<?= $e['id'] ?>"
                              data-produit="<?= htmlspecialchars($e['pnom']) ?>"
                              data-qte="<?= $e['quantite'] ?>"
                              data-com="<?= htmlspecialchars($e['commentaire']) ?>">
                        <i class="bi bi-pencil"></i>
                      </button>
                      <form method="POST" class="d-inline form-delete">
                        <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="entree_id" value="<?= $e['id'] ?>">
                        <button type="submit"
                                class="btn btn-sm btn-outline-danger btn-icon"
                                title="Supprimer">
                          <i class="bi bi-trash"></i>
                        </button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
                <?php if (empty($historique)): ?>
                  <tr><td colspan="6" class="text-center text-muted py-4">Aucune entree.</td></tr>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- ============ MODAL MODIFICATION ============ -->
<div class="modal fade" id="modalEdit" tabindex="-1">
  <div class="modal-dialog">
    <div class="modal-content">
      <form method="POST">
        <div class="modal-header stock-card-header">
          <h6 class="modal-title text-white fw-bold">
            <i class="bi bi-pencil-square me-2"></i>Modifier l'entree
          </h6>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <input type="hidden" name="csrf_token" value="<?= csrfToken() ?>">
          <input type="hidden" name="action" value="update">
          <input type="hidden" name="entree_id" id="edit_id">

          <div class="mb-3">
            <label class="form-label fw-semibold">Produit</label>
            <input type="text" id="edit_produit" class="form-control" disabled>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold">Quantite *</label>
            <input type="number" name="quantite" id="edit_qte" class="form-control" min="1" required>
            <small class="text-muted">Le stock du produit sera ajuste automatiquement.</small>
          </div>
          <div class="mb-3">
            <label class="form-label fw-semibold">Commentaire / N BL</label>
            <input type="text" name="commentaire" id="edit_com" class="form-control">
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
          <button type="submit" class="btn btn-primary">
            <i class="bi bi-check-lg me-1"></i>Enregistrer
          </button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="../assets/js/bootstrap.bundle.min.js"></script>
<script>
/* =========================================================
   AUTOCOMPLETE PRODUIT PERSONNALISE
   - Au focus / clic : affiche TOUS les produits avec stock
   - A la saisie : filtre dynamiquement
   - Navigation clavier : ↑ ↓ Entrée Échap
   ========================================================= */
const produits = [
  <?php foreach ($produits as $p): ?>
  { id: <?= $p['id'] ?>, nom: <?= json_encode($p['nom']) ?>, stock: <?= (int)$p['stock_actuel'] ?> },
  <?php endforeach; ?>
];

const inputSearch = document.getElementById('produit_search');
const inputId     = document.getElementById('produit_id');
const stockInfo   = document.getElementById('stock_info');
const acBox       = document.getElementById('autocomplete_box');
let   acIndex     = -1; // index de l'élément surligné au clavier

/* Échappement HTML pour éviter toute injection */
function escapeHtml(str) {
  return String(str).replace(/[&<>"']/g, m => ({
    '&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'
  }[m]));
}

/* Surligne la portion correspondant à la requête */
function highlight(nom, query) {
  const safe = escapeHtml(nom);
  if (!query) return safe;
  const q = query.trim();
  if (!q) return safe;
  const re = new RegExp('(' + q.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'ig');
  return safe.replace(re, '<mark class="ac-hl">$1</mark>');
}

/* Classe CSS du badge stock */
function stockClass(s) {
  if (s <= 0)  return 'empty';
  if (s <= 5)  return 'low';
  return 'ok';
}

/* Construit et affiche la liste des suggestions */
function renderSuggestions(query) {
  const q = (query || '').trim().toLowerCase();
  const list = q
    ? produits.filter(p => p.nom.toLowerCase().includes(q))
    : produits.slice(); // tout afficher si vide

  acBox.innerHTML = '';
  acIndex = -1;

  if (list.length === 0) {
    acBox.innerHTML = '<div class="autocomplete-empty"><i class="bi bi-emoji-frown"></i> Aucun produit trouve</div>';
    acBox.classList.add('show');
    return;
  }

  list.forEach((p, i) => {
    const div = document.createElement('div');
    div.className = 'autocomplete-item';
    div.setAttribute('role', 'option');
    div.dataset.id    = p.id;
    div.dataset.nom   = p.nom;
    div.dataset.stock = p.stock;
    div.innerHTML = `
      <span class="ac-nom">${highlight(p.nom, q)}</span>
      <span class="ac-stock ${stockClass(p.stock)}">Stock : ${p.stock}</span>
    `;
    div.addEventListener('mousedown', (e) => {
      // mousedown plutôt que click pour éviter le blur avant le clic
      e.preventDefault();
      selectProduit(p);
    });
    acBox.appendChild(div);
  });

  acBox.classList.add('show');
}

/* Sélectionne un produit */
function selectProduit(p) {
  inputSearch.value = p.nom;
  inputId.value     = p.id;
  const cls = stockClass(p.stock);
  const color = cls === 'empty' ? 'text-danger' : (cls === 'low' ? 'text-warning' : 'text-success');
  stockInfo.innerHTML = `<i class="bi bi-info-circle"></i> Stock actuel : <strong class="${color}">${p.stock}</strong>`;
  hideSuggestions();
}

function hideSuggestions() {
  acBox.classList.remove('show');
  acIndex = -1;
}

/* Met en surbrillance l'élément à l'index donné */
function setActive(idx) {
  const items = acBox.querySelectorAll('.autocomplete-item');
  items.forEach(el => el.classList.remove('active'));
  if (idx >= 0 && idx < items.length) {
    items[idx].classList.add('active');
    items[idx].scrollIntoView({ block: 'nearest' });
    acIndex = idx;
  }
}

/* --- Événements input --- */
inputSearch.addEventListener('focus', () => {
  renderSuggestions(inputSearch.value);
});

inputSearch.addEventListener('click', () => {
  renderSuggestions(inputSearch.value);
});

inputSearch.addEventListener('input', () => {
  // Si la valeur ne correspond plus exactement, on invalide l'ID
  const v = inputSearch.value.trim().toLowerCase();
  const exact = produits.find(p => p.nom.toLowerCase() === v);
  if (exact) {
    inputId.value = exact.id;
    const cls = stockClass(exact.stock);
    const color = cls === 'empty' ? 'text-danger' : (cls === 'low' ? 'text-warning' : 'text-success');
    stockInfo.innerHTML = `<i class="bi bi-info-circle"></i> Stock actuel : <strong class="${color}">${exact.stock}</strong>`;
  } else {
    inputId.value = '';
    stockInfo.textContent = '';
  }
  renderSuggestions(inputSearch.value);
});

/* --- Navigation clavier --- */
inputSearch.addEventListener('keydown', (e) => {
  const items = acBox.querySelectorAll('.autocomplete-item');
  if (!acBox.classList.contains('show') || items.length === 0) return;

  if (e.key === 'ArrowDown') {
    e.preventDefault();
    setActive((acIndex + 1) % items.length);
  } else if (e.key === 'ArrowUp') {
    e.preventDefault();
    setActive((acIndex - 1 + items.length) % items.length);
  } else if (e.key === 'Enter') {
    if (acIndex >= 0) {
      e.preventDefault();
      const el = items[acIndex];
      selectProduit({
        id: parseInt(el.dataset.id, 10),
        nom: el.dataset.nom,
        stock: parseInt(el.dataset.stock, 10)
      });
    }
  } else if (e.key === 'Escape') {
    hideSuggestions();
  }
});

/* Fermeture si clic en dehors */
document.addEventListener('click', (e) => {
  if (!e.target.closest('.stock-search-wrap')) {
    hideSuggestions();
  }
});

/* --- Validation du formulaire --- */
document.getElementById('formEntree').addEventListener('submit', (e) => {
  if (!inputId.value) {
    e.preventDefault();
    alert('Veuillez selectionner un produit valide dans la liste.');
    inputSearch.focus();
    renderSuggestions(inputSearch.value);
  }
});

/* ---- Filtre liste etat du stock ---- */
document.getElementById('filtre_stock').addEventListener('input', (e) => {
  const q = e.target.value.toLowerCase();
  document.querySelectorAll('#liste_stock li').forEach(li => {
    li.style.display = li.dataset.nom.includes(q) ? '' : 'none';
  });
});

/* ---- Filtre historique ---- */
document.getElementById('filtre_histo').addEventListener('input', (e) => {
  const q = e.target.value.toLowerCase();
  document.querySelectorAll('#tbody_histo tr').forEach(tr => {
    if (!tr.dataset.search) return;
    tr.style.display = tr.dataset.search.includes(q) ? '' : 'none';
  });
});

/* ---- Modal édition : remplissage ---- */
document.getElementById('modalEdit').addEventListener('show.bs.modal', (ev) => {
  const btn = ev.relatedTarget;
  document.getElementById('edit_id').value      = btn.dataset.id;
  document.getElementById('edit_produit').value = btn.dataset.produit;
  document.getElementById('edit_qte').value     = btn.dataset.qte;
  document.getElementById('edit_com').value     = btn.dataset.com;
});

/* ---- Confirmation suppression ---- */
document.querySelectorAll('.form-delete').forEach(f => {
  f.addEventListener('submit', (e) => {
    if (!confirm('Supprimer cette entree ? Le stock sera diminue en consequence.')) {
      e.preventDefault();
    }
  });
});
</script>
</body></html>
