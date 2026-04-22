<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();

$db = getDB();

// ── Config boutique ───────────────────────────────────────────────────────────
$configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config = $configRaw ?: [
    'nom_boutique'   => 'Ma Boutique',
    'adresse'        => '',
    'telephone'      => '',
    'email'          => '',
    'message_entete' => '',
    'message_pied'   => '',
    'logo_path'      => '',
    'devise'         => 'FCFA',
];

// ── Vendeur connecté ──────────────────────────────────────────────────────────
$vendeur = $_SESSION['user'] ?? $_SESSION['utilisateur'] ?? null;
if (!$vendeur) {
    if (!empty($_SESSION['user_id'])) {
        $stmtU = $db->prepare("SELECT * FROM utilisateurs WHERE id = :id LIMIT 1");
        $stmtU->execute([':id' => $_SESSION['user_id']]);
        $vendeur = $stmtU->fetch(PDO::FETCH_ASSOC) ?: [];
        $_SESSION['user'] = $vendeur;
    } else {
        $vendeur = ['prenom' => 'Vendeur', 'nom' => '', 'id' => 0];
    }
}

$vendeurNom  = htmlspecialchars(trim(($vendeur['prenom'] ?? '') . ' ' . ($vendeur['nom'] ?? '')));
$nomBoutique = htmlspecialchars($config['nom_boutique']);
$devise      = htmlspecialchars($config['devise'] ?? 'FCFA');

// ── Produits disponibles ──────────────────────────────────────────────────────
$produits = $db->query(
    "SELECT id, nom, prix_vente, stock_actuel, stock_alerte
     FROM produits
     WHERE actif = 1 AND stock_actuel > 0
     ORDER BY nom ASC"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Caisse — <?= $nomBoutique ?></title>

    <!-- Bootstrap CSS (sans integrity pour éviter les blocages réseau local) -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">

    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        :root {
            --brand:       #1e3a5f;
            --brand-light: #2d6a9f;
            --accent:      #28a745;
            --bg:          #f0f2f5;
            --devise:      "<?= $devise ?>";
        }

        * { box-sizing: border-box; margin: 0; padding: 0; }

        body {
            background: var(--bg);
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            min-height: 100vh;
        }

        /* ── Navbar ── */
        .top-nav {
            background: linear-gradient(135deg, var(--brand), var(--brand-light));
            color: #fff;
            padding: .65rem 1.4rem;
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: sticky;
            top: 0;
            z-index: 1050;
            box-shadow: 0 2px 10px rgba(0,0,0,.3);
        }
        .top-nav .brand  { font-size: 1.15rem; font-weight: 700; }
        .top-nav .meta   { font-size: .82rem; opacity: .9; }
        .top-nav a.deco  {
            color: #fff;
            border: 1px solid rgba(255,255,255,.5);
            padding: .3rem .8rem;
            border-radius: 6px;
            text-decoration: none;
            font-size: .82rem;
            transition: background .2s;
        }
        .top-nav a.deco:hover { background: rgba(255,255,255,.18); }

        /* ── Layout ── */
        .wrap { padding: 1rem 1.2rem; }

        /* ── Recherche ── */
        .search-box {
            border: 2px solid #dee2e6;
            border-radius: 10px;
            font-size: .97rem;
            transition: border-color .2s;
        }
        .search-box:focus {
            border-color: var(--brand-light);
            box-shadow: 0 0 0 3px rgba(45,106,159,.15);
            outline: none;
        }

        /* ── Grille produits ── */
        .produits-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: .6rem;
        }
        @media (max-width: 900px) { .produits-grid { grid-template-columns: repeat(2, 1fr); } }
        @media (max-width: 500px) { .produits-grid { grid-template-columns: 1fr; } }

        /* ── Carte produit ── */
        .prod-card {
            background: #fff;
            border: 2px solid #e9ecef;
            border-radius: 12px;
            cursor: pointer;
            position: relative;
            transition: border-color .2s, transform .2s, box-shadow .2s;
            overflow: hidden;
            padding-bottom: .75rem;
        }
        .prod-card:hover {
            border-color: var(--brand-light);
            transform: translateY(-4px);
            box-shadow: 0 8px 22px rgba(45,106,159,.22);
        }
        .prod-card:active { transform: translateY(-1px); }

        .prod-card .stk-badge {
            position: absolute;
            top: 7px; right: 7px;
            font-size: .67rem;
            padding: .22em .55em;
            border-radius: 20px;
        }
        .prod-card .prod-icon { text-align: center; font-size: 2.2rem; padding: .85rem 0 .3rem; }
        .prod-card .prod-nom  {
            text-align: center;
            font-weight: 600;
            font-size: .8rem;
            padding: 0 .5rem .25rem;
            min-height: 2.4em;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }
        .prod-card .prod-prix {
            text-align: center;
            font-weight: 700;
            font-size: .88rem;
            color: var(--brand-light);
        }

        /* ── Panier ── */
        .panier-wrap {
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 4px 18px rgba(0,0,0,.08);
            display: flex;
            flex-direction: column;
            height: 100%;
        }
        .panier-head {
            padding: .85rem 1rem;
            border-bottom: 2px solid var(--bg);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .panier-body {
            flex: 1;
            overflow-y: auto;
            padding: .4rem .75rem;
            max-height: 400px;
        }
        .panier-body::-webkit-scrollbar { width: 4px; }
        .panier-body::-webkit-scrollbar-thumb { background: #ccc; border-radius: 4px; }

        .panier-vide { text-align: center; color: #bbb; padding: 3rem 0; }

        .p-item {
            display: flex;
            align-items: center;
            gap: .45rem;
            padding: .5rem 0;
            border-bottom: 1px solid #f2f2f2;
            animation: fadeIn .18s ease;
        }
        @keyframes fadeIn { from { opacity:0; transform:translateX(12px); } to { opacity:1; } }

        .p-item .pi-info { flex: 1; min-width: 0; }
        .p-item .pi-nom  { font-size: .8rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .p-item .pi-det  { font-size: .73rem; color: #888; }
        .p-item .pi-st   { font-size: .8rem; font-weight: 700; color: var(--brand-light); white-space: nowrap; }
        .p-item .pi-btns { display: flex; gap: 3px; }

        .iq-btn {
            width: 25px; height: 25px;
            border: 1px solid #dee2e6;
            background: #f8f9fa;
            border-radius: 50%;
            font-size: .8rem;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: background .15s;
            line-height: 1;
        }
        .iq-btn:hover { background: #e9ecef; }
        .iq-btn.rm:hover { background: #ffeaea; border-color: #dc3545; color: #dc3545; }

        /* ── Footer panier ── */
        .panier-foot {
            padding: .8rem 1rem;
            border-top: 2px solid var(--bg);
        }
        #total-ttc {
            font-size: 1.45rem;
            font-weight: 800;
            color: var(--brand);
        }
        .btn-valider {
            background: linear-gradient(135deg, #28a745, #20c997);
            border: none; color: #fff; font-weight: 700;
            border-radius: 10px;
            transition: all .2s;
        }
        .btn-valider:hover:not(:disabled) {
            background: linear-gradient(135deg, #218838, #17a589);
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(40,167,69,.35);
            color: #fff;
        }
        .btn-valider:disabled { opacity: .5; cursor: not-allowed; }

        /* ── Modals header ── */
        .mh-blue  { background: linear-gradient(135deg, var(--brand), var(--brand-light)); color: #fff; }
        .mh-green { background: linear-gradient(135deg, #28a745, #20c997); color: #fff; }

        /* ── Input quantité modal ── */
        .qte-zone { display: flex; align-items: center; justify-content: center; gap: 1rem; margin: 1rem 0; }
        .qte-zone input {
            width: 90px;
            font-size: 1.5rem;
            font-weight: 700;
            text-align: center;
            border: 2px solid #dee2e6;
            border-radius: 10px;
            padding: .3rem;
        }
        .qte-zone input:focus { border-color: var(--brand-light); outline: none; }
        .big-btn {
            width: 42px; height: 42px;
            border: 2px solid #dee2e6;
            background: #fff;
            border-radius: 50%;
            font-size: 1.3rem;
            cursor: pointer;
            display: flex; align-items: center; justify-content: center;
            transition: background .15s;
            font-weight: 700;
            line-height: 1;
        }
        .big-btn:hover { background: #e9ecef; }
    </style>
</head>
<body>

<!-- ═══════ NAVBAR ═══════ -->
<div class="top-nav">
    <span class="brand"><i class="fas fa-cash-register me-2"></i><?= $nomBoutique ?></span>
    <div class="d-flex align-items-center gap-3">
        <span class="meta d-none d-sm-inline">
            <i class="fas fa-user-circle me-1"></i><?= $vendeurNom ?>
        </span>
        <span class="meta d-none d-md-inline" id="horloge"></span>
        <a class="deco" href="../auth/logout.php">
            <i class="fas fa-sign-out-alt me-1"></i>Déconnexion
        </a>
    </div>
</div>

<!-- ═══════ CONTENU ═══════ -->
<div class="wrap">
<div class="row g-3">

    <!-- ── PRODUITS ── -->
    <div class="col-lg-7 col-xl-8">

        <div class="mb-3">
            <input type="text" id="searchInput" class="form-control search-box form-control-lg"
                   placeholder="🔍 Rechercher un produit…" autocomplete="off">
        </div>

        <p class="text-muted small mb-2">
            <i class="fas fa-boxes me-1"></i>
            <span id="cptProd"><?= count($produits) ?></span> produit(s) disponible(s)
        </p>

        <div class="produits-grid" id="grilleProduits">
        <?php if (empty($produits)): ?>
            <div class="text-center text-muted py-5" style="grid-column:1/-1">
                <i class="fas fa-box-open fa-3x mb-2 d-block"></i>
                Aucun produit disponible en stock.
            </div>
        <?php else: ?>
            <?php foreach ($produits as $p):
                $isAlerte = (int)$p['stock_actuel'] <= (int)$p['stock_alerte'];
            ?>
            <div class="prod-item" data-nom="<?= strtolower(htmlspecialchars($p['nom'])) ?>">
                <div class="prod-card"
                     data-id="<?= (int)$p['id'] ?>"
                     data-nom="<?= htmlspecialchars($p['nom'], ENT_QUOTES) ?>"
                     data-prix="<?= (float)$p['prix_vente'] ?>"
                     data-stock="<?= (int)$p['stock_actuel'] ?>"
                     onclick="ouvrirQte(this)">

                    <span class="stk-badge <?= $isAlerte ? 'bg-warning text-dark' : 'bg-success text-white' ?>">
                        <?= (int)$p['stock_actuel'] ?>
                    </span>
                    <div class="prod-icon">🛒</div>
                    <div class="prod-nom"><?= htmlspecialchars($p['nom']) ?></div>
                    <div class="prod-prix">
                        <?= number_format((float)$p['prix_vente'], 0, ',', ' ') ?> <?= $devise ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        <?php endif; ?>
        </div>

    </div>

    <!-- ── PANIER ── -->
    <div class="col-lg-5 col-xl-4">
        <div class="panier-wrap">

            <div class="panier-head">
                <h5 class="mb-0 fw-bold">
                    <i class="fas fa-shopping-cart text-primary me-2"></i>
                    Panier
                    <span class="badge bg-primary rounded-pill ms-1" id="nbBadge">0</span>
                </h5>
                <button class="btn btn-sm btn-outline-danger" onclick="viderPanier()">
                    <i class="fas fa-trash-alt"></i>
                </button>
            </div>

            <div class="panier-body">
                <div class="panier-vide" id="panierVide">
                    <i class="fas fa-shopping-cart fa-2x d-block mb-2"></i>
                    Panier vide
                </div>
                <div id="panierListe"></div>
            </div>

            <div class="panier-foot">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span class="fw-semibold text-muted">Total :</span>
                    <span id="total-ttc">0 <?= $devise ?></span>
                </div>
                <button class="btn btn-valider w-100 py-2" id="btnValider" disabled
                        onclick="ouvrirValidation()">
                    <i class="fas fa-check-circle me-2"></i>Valider la vente
                </button>
            </div>

        </div>
    </div>

</div>
</div>


<!-- ══════════════════════════════════════════
     MODAL QUANTITÉ
══════════════════════════════════════════ -->
<div class="modal fade" id="mdQte" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered" style="max-width:340px">
        <div class="modal-content border-0 shadow-lg">

            <div class="modal-header mh-blue border-0">
                <h6 class="modal-title fw-bold">
                    <i class="fas fa-cart-plus me-2"></i>Ajouter au panier
                </h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body text-center py-4">
                <p class="fw-bold fs-6 mb-1" id="mdNom">—</p>
                <p class="text-primary fw-bold mb-1" id="mdPrix">—</p>
                <p class="text-muted small mb-1">
                    Stock dispo : <strong class="text-success" id="mdStock">—</strong>
                </p>

                <div class="qte-zone">
                    <button type="button" class="big-btn" id="btnMoins">−</button>
                    <input type="number" id="mdQte" value="1" min="1">
                    <button type="button" class="big-btn" id="btnPlus">+</button>
                </div>

                <div class="alert alert-success py-2 mb-0" id="mdSousTotal">
                    Sous-total : <strong>0</strong> <?= $devise ?>
                </div>
            </div>

            <div class="modal-footer border-0 justify-content-center pb-4">
                <button type="button" class="btn btn-secondary px-4"
                        data-bs-dismiss="modal">Annuler</button>
                <button type="button" class="btn btn-primary px-5 fw-bold"
                        id="btnConfirmer">
                    <i class="fas fa-plus me-1"></i>Ajouter
                </button>
            </div>

        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════
     MODAL VALIDATION VENTE
══════════════════════════════════════════ -->
<div class="modal fade" id="mdValidation" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">

            <div class="modal-header mh-green border-0">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-cash-register me-2"></i>Finaliser la vente
                </h5>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>

            <div class="modal-body px-4 pt-4">
                <div class="alert alert-info py-2 small mb-3">
                    <i class="fas fa-info-circle me-1"></i>
                    Informations client <strong>optionnelles</strong> — apparaîtront sur le reçu.
                </div>

                <div class="mb-3">
                    <label class="form-label fw-semibold">
                        <i class="fas fa-user me-1 text-muted"></i>Nom du client
                    </label>
                    <input type="text" id="cNom" class="form-control"
                           placeholder="Ex : Aminata Traoré">
                </div>
                <div class="mb-4">
                    <label class="form-label fw-semibold">
                        <i class="fas fa-phone me-1 text-muted"></i>Téléphone
                    </label>
                    <input type="tel" id="cTel" class="form-control"
                           placeholder="Ex : 07 00 00 00 00">
                </div>

                <hr>

                <div class="d-flex justify-content-between align-items-center mt-3">
                    <span class="fw-bold fs-5">Total à encaisser :</span>
                    <span class="fw-bold fs-4 text-success" id="mdTotal">0 <?= $devise ?></span>
                </div>
            </div>

            <div class="modal-footer border-0 px-4 pb-4">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Annuler</button>
                <button type="button" class="btn btn-success px-4 fw-bold" id="btnEncaisser">
                    <i class="fas fa-check me-2"></i>Confirmer & encaisser
                </button>
            </div>

        </div>
    </div>
</div>


<!-- ══════════════════════════════════════════
     MODAL CHARGEMENT
══════════════════════════════════════════ -->
<div class="modal fade" id="mdLoad" tabindex="-1"
     data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered modal-sm">
        <div class="modal-content border-0 shadow text-center p-4">
            <div class="spinner-border text-primary mx-auto mb-3"
                 style="width:3rem;height:3rem;" role="status"></div>
            <p class="fw-bold mb-0">Traitement…</p>
        </div>
    </div>
</div>


<!-- Bootstrap JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<script>
'use strict';

/* ── Config depuis PHP ── */
const DEVISE = <?= json_encode($devise) ?>;

/* ══════════════════════════════════════
   BOOTSTRAP MODAL — accès centralisé
══════════════════════════════════════ */
function getModal(id) {
    const el = document.getElementById(id);
    if (!el) { console.error('Modal introuvable :', id); return null; }
    return bootstrap.Modal.getOrCreateInstance(el);
}

/* Vérification au démarrage */
document.addEventListener('DOMContentLoaded', function () {

    if (typeof bootstrap === 'undefined') {
        alert('⚠️ Bootstrap JS non chargé. Vérifiez votre connexion internet ou chargez Bootstrap localement.');
        return;
    }

    /* ── Horloge ── */
    (function tick() {
        const el = document.getElementById('horloge');
        if (el) {
            const n = new Date();
            el.textContent =
                n.toLocaleDateString('fr-FR', { weekday:'short', day:'2-digit', month:'2-digit' })
                + ' · ' + n.toLocaleTimeString('fr-FR');
        }
        setTimeout(tick, 1000);
    })();

    /* ═══════════════════════════════════
       PANIER
    ═══════════════════════════════════ */
    let panier = [];

    function fmt(n) {
        return Number(n).toLocaleString('fr-FR', { maximumFractionDigits: 0 });
    }

    function esc(str) {
        return String(str)
            .replace(/&/g,'&amp;').replace(/</g,'&lt;')
            .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    }

    function renderPanier() {
        const liste  = document.getElementById('panierListe');
        const vide   = document.getElementById('panierVide');
        const btn    = document.getElementById('btnValider');
        const badge  = document.getElementById('nbBadge');
        const totEl  = document.getElementById('total-ttc');

        if (!panier.length) {
            vide.style.display = '';
            liste.innerHTML    = '';
            totEl.textContent  = '0 ' + DEVISE;
            btn.disabled       = true;
            badge.textContent  = '0';
            return;
        }

        vide.style.display = 'none';
        btn.disabled       = false;

        let total = 0, nb = 0;

        liste.innerHTML = panier.map((it, i) => {
            const st = it.prix * it.qte;
            total   += st;
            nb      += it.qte;
            return `
            <div class="p-item">
                <div class="pi-info">
                    <div class="pi-nom">${esc(it.nom)}</div>
                    <div class="pi-det">${fmt(it.prix)} ${DEVISE} × ${it.qte}</div>
                </div>
                <div class="pi-st">${fmt(st)}&nbsp;${DEVISE}</div>
                <div class="pi-btns">
                    <button class="iq-btn" onclick="modQte(${i},-1)">−</button>
                    <button class="iq-btn" onclick="modQte(${i}, 1)">+</button>
                    <button class="iq-btn rm" onclick="retirer(${i})">×</button>
                </div>
            </div>`;
        }).join('');

        badge.textContent = nb;
        totEl.textContent = fmt(total) + ' ' + DEVISE;
    }

    window.modQte = function(i, d) {
        panier[i].qte += d;
        if (panier[i].qte < 1) panier.splice(i, 1);
        else if (panier[i].qte > panier[i].stock) panier[i].qte = panier[i].stock;
        renderPanier();
    };

    window.retirer = function(i) { panier.splice(i, 1); renderPanier(); };

    window.viderPanier = function() {
        if (!panier.length) return;
        if (confirm('Vider tout le panier ?')) { panier = []; renderPanier(); }
    };

    /* ═══════════════════════════════════
       MODAL QUANTITÉ
    ═══════════════════════════════════ */
    let prodEnCours = null;

    const mdQteEl   = document.getElementById('mdQte');
    const mdNomEl   = document.getElementById('mdNom');
    const mdPrixEl  = document.getElementById('mdPrix');
    const mdStockEl = document.getElementById('mdStock');
    const mdStEl    = document.getElementById('mdSousTotal');

    function majST() {
        if (!prodEnCours) return;
        const q  = parseInt(mdQteEl.value) || 1;
        const st = q * prodEnCours.prix;
        mdStEl.innerHTML = `Sous-total : <strong>${fmt(st)}</strong> ${DEVISE}`;
    }

    /* Boutons +/- */
    document.getElementById('btnMoins').addEventListener('click', function() {
        let v = parseInt(mdQteEl.value) || 1;
        mdQteEl.value = Math.max(1, v - 1);
        majST();
    });

    document.getElementById('btnPlus').addEventListener('click', function() {
        let v = parseInt(mdQteEl.value) || 1;
        mdQteEl.value = Math.min(prodEnCours ? prodEnCours.stock : 999, v + 1);
        majST();
    });

    mdQteEl.addEventListener('input', function() {
        majST();
    });

    /* Ouvrir modal depuis un clic produit */
    window.ouvrirQte = function(cardEl) {
        const id    = parseInt(cardEl.dataset.id);
        const nom   = cardEl.dataset.nom;
        const prix  = parseFloat(cardEl.dataset.prix);
        const stock = parseInt(cardEl.dataset.stock);

        prodEnCours    = { id, nom, prix, stock };
        mdNomEl.textContent  = nom;
        mdPrixEl.textContent = fmt(prix) + ' ' + DEVISE;
        mdStockEl.textContent = stock;
        mdQteEl.value  = 1;
        mdQteEl.max    = stock;
        majST();

        getModal('mdQte').show();
    };

    /* Confirmer l'ajout */
    document.getElementById('btnConfirmer').addEventListener('click', function() {
        const qte = parseInt(mdQteEl.value) || 0;

        if (qte < 1) {
            alert('La quantité doit être au moins 1.');
            return;
        }
        if (qte > prodEnCours.stock) {
            alert('Quantité supérieure au stock disponible (' + prodEnCours.stock + ') !');
            mdQteEl.value = prodEnCours.stock;
            return;
        }

        const idx = panier.findIndex(p => p.id === prodEnCours.id);
        if (idx >= 0) {
            const total = panier[idx].qte + qte;
            if (total > prodEnCours.stock) {
                alert('Stock insuffisant. Déjà ' + panier[idx].qte + ' dans le panier, max ' + prodEnCours.stock + '.');
                return;
            }
            panier[idx].qte = total;
        } else {
            panier.push({
                id:    prodEnCours.id,
                nom:   prodEnCours.nom,
                prix:  prodEnCours.prix,
                stock: prodEnCours.stock,
                qte:   qte
            });
        }

        getModal('mdQte').hide();
        renderPanier();
    });

    /* ═══════════════════════════════════
       MODAL VALIDATION
    ═══════════════════════════════════ */
    window.ouvrirValidation = function() {
        if (!panier.length) return;
        const total = panier.reduce((s, p) => s + p.prix * p.qte, 0);
        document.getElementById('mdTotal').textContent = fmt(total) + ' ' + DEVISE;
        document.getElementById('cNom').value = '';
        document.getElementById('cTel').value = '';
        getModal('mdValidation').show();
    };

    document.getElementById('btnEncaisser').addEventListener('click', function() {
        if (!panier.length) return;

        getModal('mdValidation').hide();
        getModal('mdLoad').show();

        const payload = {
            panier:     panier.map(p => ({ id: p.id, qte: p.qte, prix: p.prix })),
            client_nom: document.getElementById('cNom').value.trim(),
            client_tel: document.getElementById('cTel').value.trim()
        };

        fetch('valider_vente.php', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify(payload)
        })
        .then(r => r.json())
        .then(data => {
            getModal('mdLoad').hide();
            if (data.success) {
                panier = [];
                renderPanier();
                window.open('recu.php?id=' + data.vente_id, '_blank');
            } else {
                alert('❌ Erreur : ' + (data.message || 'Échec de la vente.'));
            }
        })
        .catch(err => {
            getModal('mdLoad').hide();
            alert('❌ Erreur réseau : ' + err.message);
        });
    });

    /* ═══════════════════════════════════
       RECHERCHE PRODUITS
    ═══════════════════════════════════ */
    document.getElementById('searchInput').addEventListener('input', function() {
        const term = this.value.toLowerCase().trim();
        let n = 0;
        document.querySelectorAll('.prod-item').forEach(el => {
            const match = el.dataset.nom.includes(term);
            el.style.display = match ? '' : 'none';
            if (match) n++;
        });
        document.getElementById('cptProd').textContent = n;
    });

}); // fin DOMContentLoaded
</script>
</body>
</html>
