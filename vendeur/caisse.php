<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerVendeur();

$db = getDB();

$configRaw = $db->query("SELECT * FROM config_boutique LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$config = $configRaw ?: [
    'nom_boutique' => 'Ma Boutique', 'adresse' => '', 'telephone' => '',
    'email' => '', 'message_entete' => '', 'message_pied' => '',
    'logo_path' => '', 'devise' => 'FCFA',
];

// Logo URL
$LOGO_URL = '';
if (!empty($config['logo_path']) && file_exists(__DIR__ . '/../' . $config['logo_path'])) {
    $proto    = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'];
    $base     = str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'])));
    $LOGO_URL = $proto . '://' . $host . rtrim($base, '/') . '/' . ltrim($config['logo_path'], '/');
}

$vendeur = $_SESSION['user'] ?? $_SESSION['utilisateur'] ?? null;
if (!$vendeur) {
    if (!empty($_SESSION['user_id'])) {
        $s = $db->prepare("SELECT * FROM utilisateurs WHERE id = :id LIMIT 1");
        $s->execute([':id' => $_SESSION['user_id']]);
        $vendeur = $s->fetch(PDO::FETCH_ASSOC) ?: [];
        $_SESSION['user'] = $vendeur;
    } else {
        $vendeur = ['prenom' => 'Vendeur', 'nom' => '', 'id' => 0];
    }
}

$vendeurNom  = htmlspecialchars(trim(($vendeur['prenom'] ?? '') . ' ' . ($vendeur['nom'] ?? '')));
$vendeurId   = (int)($vendeur['id'] ?? 0);
$nomBoutique = htmlspecialchars($config['nom_boutique']);
$devise      = htmlspecialchars($config['devise'] ?? 'FCFA');

$produits = $db->query(
    "SELECT id, nom, prix_vente, prix_promo, en_promotion, stock_actuel, stock_alerte
     FROM produits WHERE actif = 1 AND stock_actuel > 0 ORDER BY nom ASC"
)->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Caisse — <?= $nomBoutique ?></title>
    <link rel="stylesheet" href="../assets/css/bootstrap.min.css">
    <link rel="stylesheet" href="../assets/css/all.min.css">
    <style>
        :root { --brand:#1e3a5f; --brand-light:#2d6a9f; --bg:#f0f2f5; }
        *, *::before, *::after { box-sizing:border-box; margin:0; padding:0; }
        body { background:var(--bg); font-family:'Segoe UI',sans-serif; min-height:100vh; }

        /* ── Navbar ── */
        .top-nav {
            background:linear-gradient(135deg,var(--brand),var(--brand-light));
            color:#fff; padding:.5rem 1.2rem;
            display:flex; align-items:center; justify-content:space-between;
            position:sticky; top:0; z-index:100;
            box-shadow:0 2px 10px rgba(0,0,0,.3);
        }
        .brand-zone { display:flex; align-items:center; gap:.6rem; }
        .brand-logo { height:38px; width:38px; object-fit:contain; border-radius:7px; background:rgba(255,255,255,.9); padding:2px; }
        .brand-text { font-size:1rem; font-weight:700; }
        .nav-meta   { font-size:.8rem; opacity:.9; }
        .nav-btn, .nav-link-btn {
            color:#fff; border:1px solid rgba(255,255,255,.4);
            padding:.28rem .75rem; border-radius:6px;
            font-size:.8rem; cursor:pointer;
            background:rgba(255,255,255,.1);
            text-decoration:none; transition:background .2s;
        }
        .nav-btn:hover, .nav-link-btn:hover { background:rgba(255,255,255,.22); color:#fff; }

        /* ── Layout ── */
        .wrap { padding:1rem 1.2rem; }

        /* ── Recherche ── */
        .search-box { border:2px solid #dee2e6; border-radius:10px; transition:border-color .2s; }
        .search-box:focus { border-color:var(--brand-light); box-shadow:0 0 0 3px rgba(45,106,159,.15); outline:none; }

        /* ── Grille produits ── */
        .produits-grid { display:grid; grid-template-columns:repeat(3,1fr); gap:.6rem; }
        @media(max-width:900px){ .produits-grid{ grid-template-columns:repeat(2,1fr); } }
        @media(max-width:500px) { .produits-grid{ grid-template-columns:1fr; } }

        /* ── Carte produit ── */
        .prod-card {
            background:#fff; border:2px solid #e9ecef; border-radius:12px;
            cursor:pointer; position:relative; transition:all .2s;
            overflow:hidden; padding-bottom:.75rem;
        }
        .prod-card:hover { border-color:var(--brand-light); transform:translateY(-4px); box-shadow:0 8px 20px rgba(45,106,159,.2); }
        .stk-badge { position:absolute; top:7px; right:7px; font-size:.67rem; padding:.2em .5em; border-radius:20px; }
        .prod-icon { text-align:center; font-size:2rem; padding:.8rem 0 .25rem; }
        .prod-nom  { text-align:center; font-weight:600; font-size:.8rem; padding:0 .4rem .2rem; min-height:2.4em; overflow:hidden; }
        .prod-prix { text-align:center; font-weight:700; font-size:.88rem; color:var(--brand-light); }

        /* ── Panier ── */
        .panier-wrap { background:#fff; border-radius:14px; box-shadow:0 4px 16px rgba(0,0,0,.08); display:flex; flex-direction:column; height:100%; }
        .panier-head { padding:.8rem 1rem; border-bottom:2px solid var(--bg); display:flex; align-items:center; justify-content:space-between; }
        .panier-body { flex:1; overflow-y:auto; padding:.4rem .75rem; max-height:400px; }
        .panier-vide { text-align:center; color:#bbb; padding:3rem 0; }
        .p-item { display:flex; align-items:center; gap:.4rem; padding:.5rem 0; border-bottom:1px solid #f0f0f0; }
        .pi-info { flex:1; min-width:0; }
        .pi-nom  { font-size:.8rem; font-weight:600; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
        .pi-det  { font-size:.72rem; color:#888; }
        .pi-st   { font-size:.8rem; font-weight:700; color:var(--brand-light); white-space:nowrap; }
        .pi-btns { display:flex; gap:3px; }
        .iq-btn  { width:25px; height:25px; border:1px solid #dee2e6; background:#f8f9fa; border-radius:50%; font-size:.8rem; cursor:pointer; display:flex; align-items:center; justify-content:center; line-height:1; transition:background .15s; }
        .iq-btn:hover { background:#e9ecef; }
        .iq-btn.rm:hover { background:#ffeaea; border-color:#dc3545; color:#dc3545; }
        .panier-foot { padding:.8rem 1rem; border-top:2px solid var(--bg); }
        #total-ttc { font-size:1.4rem; font-weight:800; color:var(--brand); }
        .btn-valider { background:linear-gradient(135deg,#28a745,#20c997); border:none; color:#fff; font-weight:700; border-radius:10px; transition:all .2s; }
        .btn-valider:hover:not(:disabled) { background:linear-gradient(135deg,#218838,#17a589); transform:translateY(-1px); color:#fff; }
        .btn-valider:disabled { opacity:.5; cursor:not-allowed; }

        /* ── Modals Bootstrap (quantité, validation, situation) ── */
        .mh-blue   { background:linear-gradient(135deg,#1e3a5f,#2d6a9f); color:#fff; }
        .mh-green  { background:linear-gradient(135deg,#28a745,#20c997); color:#fff; }
        .mh-purple { background:linear-gradient(135deg,#6f42c1,#9c27b0); color:#fff; }
        .qte-zone  { display:flex; align-items:center; justify-content:center; gap:1rem; margin:1rem 0; }
        .qte-zone input { width:90px; font-size:1.5rem; font-weight:700; text-align:center; border:2px solid #dee2e6; border-radius:10px; padding:.3rem; }
        .big-btn { width:42px; height:42px; border:2px solid #dee2e6; background:#fff; border-radius:50%; font-size:1.3rem; cursor:pointer; display:flex; align-items:center; justify-content:center; font-weight:700; transition:background .15s; }
        .big-btn:hover { background:#e9ecef; }
        .sit-table th { background:#1e3a5f; color:#fff; font-size:.82rem; }

        /* ══════════════════════════════════════════
           OVERLAY SPINNER — 100% custom, pas Bootstrap
        ══════════════════════════════════════════ */
        #overlayLoad {
            display: none;          /* caché par défaut */
            position: fixed;
            inset: 0;               /* top:0 right:0 bottom:0 left:0 */
            background: rgba(0,0,0,.55);
            z-index: 9999;
            align-items: center;
            justify-content: center;
        }
        #overlayLoad.actif {
            display: flex;          /* visible quand actif */
        }
        #overlayLoad .box {
            background: #fff;
            border-radius: 14px;
            padding: 2rem 2.5rem;
            text-align: center;
            box-shadow: 0 10px 40px rgba(0,0,0,.3);
        }
        #overlayLoad .spinner {
            width: 3rem; height: 3rem;
            border: 4px solid #dee2e6;
            border-top-color: #2d6a9f;
            border-radius: 50%;
            animation: spin .75s linear infinite;
            margin: 0 auto 1rem;
        }
        @keyframes spin { to { transform:rotate(360deg); } }

        /* ══════════════════════════════════════════
           OVERLAY REÇU — 100% custom, pas Bootstrap
        ══════════════════════════════════════════ */
        #overlayRecu {
            display: none;
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,.6);
            z-index: 9998;
            align-items: center;
            justify-content: center;
            padding: 1rem;
        }
        #overlayRecu.actif { display: flex; }
        #overlayRecu .recu-dialog {
            background: #fff;
            border-radius: 14px;
            box-shadow: 0 15px 50px rgba(0,0,0,.35);
            width: 100%;
            max-width: 380px;
            max-height: 90vh;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }
        #overlayRecu .recu-header {
            background: linear-gradient(135deg,#28a745,#20c997);
            color: #fff;
            padding: .85rem 1.2rem;
            font-weight: 700;
            font-size: 1rem;
            display: flex;
            align-items: center;
            gap: .5rem;
            flex-shrink: 0;
        }
        #overlayRecu .recu-body {
            flex: 1;
            overflow-y: auto;
            padding: 1rem;
        }
        #overlayRecu .recu-footer {
            padding: .75rem 1rem;
            display: flex;
            gap: .5rem;
            justify-content: center;
            border-top: 1px solid #eee;
            flex-shrink: 0;
        }

        /* ── Contenu du reçu (ticket thermique) ── */
        #recuContent {
            font-family: 'Courier New', monospace;
            font-size: 12px;
            max-width: 300px;
            margin: 0 auto;
        }
        #recuContent .rc  { text-align:center; }
        #recuContent .rb  { font-weight:700; }
        #recuContent .rhr { border-top:1px dashed #000; margin:4px 0; }
        #recuContent .rhr2{ border-top:2px solid #000; margin:5px 0; }
        #recuContent table{ width:100%; border-collapse:collapse; }
        #recuContent td   { padding:2px 0; font-size:11px; vertical-align:top; }
        #recuContent .tdr { text-align:right; }
        #recuContent .rtot td { font-weight:700; border-top:1px solid #000; padding-top:3px; }
        #recuContent .cli { background:#f5f5f5; padding:3px 5px; border:1px solid #ddd; border-radius:3px; margin:4px 0; font-size:11px; }
        #recuContent .logo-recu { display:block; max-height:55px; max-width:180px; object-fit:contain; margin:0 auto 6px; }

        /* ── Impression : on imprime uniquement le reçu ── */
        @media print {
            body > *                { display:none !important; }
            #overlayRecu            { display:block !important; position:static !important;
                                      background:none !important; padding:0 !important; }
            #overlayRecu .recu-dialog { box-shadow:none !important; max-width:80mm !important;
                                        border-radius:0 !important; max-height:none !important; }
            #overlayRecu .recu-header,
            #overlayRecu .recu-footer { display:none !important; }
            #overlayRecu .recu-body   { overflow:visible !important; padding:0 !important; }
        }

        /* Promo sur la carte produit */
            .promo-corner {
                position:absolute; top:0; left:0;
                background:linear-gradient(135deg,#dc3545,#fd7e14);
                color:#fff; font-size:.62rem; font-weight:800;
                padding:3px 10px; border-radius:0 0 8px 0;
                letter-spacing:.5px; z-index:2;
            }
            .prix-old { text-decoration:line-through; color:#999; font-size:.72rem; display:block; }
            .prix-new { color:#dc3545; font-weight:800; }
            .prod-card.promo { border-color:#fd7e14; }
            .prod-card.promo:hover { box-shadow:0 8px 20px rgba(253,126,20,.35); }
            /* Marqueur promo dans le panier */
            .promo-tag-panier {
                background:#dc3545; color:#fff; font-size:.6rem;
                padding:1px 5px; border-radius:8px; margin-left:4px; font-weight:700;
            }

/* ── Autocomplete client (téléphone) ── */
.client-search-wrap { position: relative; }
.client-suggestions {
    position: absolute;
    top: 100%;
    left: 0;
    right: 0;
    background: #fff;
    border: 1px solid #dee2e6;
    border-top: none;
    border-radius: 0 0 8px 8px;
    max-height: 220px;
    overflow-y: auto;
    z-index: 1060;
    box-shadow: 0 6px 16px rgba(0,0,0,.12);
    display: none;
}
.client-suggestions.actif { display: block; }
.client-suggestions .item {
    padding: .5rem .75rem;
    cursor: pointer;
    border-bottom: 1px solid #f1f1f1;
    transition: background .15s;
}
.client-suggestions .item:last-child { border-bottom: none; }
.client-suggestions .item:hover,
.client-suggestions .item.actif { background: #e7f1ff; }
.client-suggestions .tel  { font-weight: 700; color: #1e3a5f; font-size: .9rem; }
.client-suggestions .nom  { font-size: .82rem; color: #333; }
.client-suggestions .adr  { font-size: .75rem; color: #888; }
.client-suggestions .none { padding: .6rem .75rem; color: #888; font-size: .85rem; font-style: italic; }
.client-tag-existant {
    display: inline-block;
    background: #d1e7dd;
    color: #0f5132;
    font-size: .7rem;
    padding: 1px 8px;
    border-radius: 10px;
    margin-left: 6px;
    font-weight: 600;
}

    </style>
</head>
<body>

<!-- ══ NAVBAR ══ -->
<div class="top-nav">
    <div class="brand-zone">
        <?php if ($LOGO_URL): ?>
            <img src="<?= htmlspecialchars($LOGO_URL) ?>" class="brand-logo" alt="Logo"
                 onerror="this.style.display='none'">
        <?php endif; ?>
        <span class="brand-text"><?= $nomBoutique ?></span>
    </div>
    <div class="d-flex align-items-center gap-2 flex-wrap">
        <span class="nav-meta d-none d-sm-inline">
            <i class="fas fa-user-circle me-1"></i><?= $vendeurNom ?>
        </span>
        <span class="nav-meta d-none d-md-inline" id="horloge"></span>
        <button class="nav-btn" onclick="ouvrirSituation()">
            <i class="fas fa-chart-bar me-1"></i>Mes ventes
        </button>
        <a class="nav-link-btn" href="../auth/logout.php">
            <i class="fas fa-sign-out-alt me-1"></i>Déconnexion
        </a>
    </div>
</div>

<!-- ══ CONTENU ══ -->
<div class="wrap">
<div class="row g-3">

    <!-- PRODUITS -->
    <div class="col-lg-7 col-xl-8">
        <div class="mb-3">
            <input type="text" id="searchInput" class="form-control search-box form-control-lg"
                   placeholder="🔍 Rechercher un produit…" autocomplete="off">
        </div>
        <p class="text-muted small mb-2">
            <span id="cptProd"><?= count($produits) ?></span> produit(s) disponible(s)
        </p>
        <div class="produits-grid">
        <?php if (empty($produits)): ?>
            <div class="text-center text-muted py-5" style="grid-column:1/-1">
                <i class="fas fa-box-open fa-3x mb-2 d-block"></i>
                Aucun produit en stock.
            </div>
        <?php else: ?>
            <?php foreach ($produits as $p):
                    $isA      = (int)$p['stock_actuel'] <= (int)$p['stock_alerte'];
                    $enPromo  = !empty($p['en_promotion']) && !empty($p['prix_promo']) && $p['prix_promo'] < $p['prix_vente'];
                    $prixFinal= $enPromo ? (float)$p['prix_promo'] : (float)$p['prix_vente'];
                ?>
                <div class="prod-item" data-nom="<?= strtolower(htmlspecialchars($p['nom'])) ?>">
                    <div class="prod-card <?= $enPromo ? 'promo' : '' ?>"
                         data-id="<?= (int)$p['id'] ?>"
                         data-nom="<?= htmlspecialchars($p['nom'], ENT_QUOTES) ?>"
                         data-prix="<?= $prixFinal ?>"
                         data-prix-normal="<?= (float)$p['prix_vente'] ?>"
                         data-promo="<?= $enPromo ? 1 : 0 ?>"
                         data-stock="<?= (int)$p['stock_actuel'] ?>"
                         onclick="ouvrirQte(this)">
                        <?php if ($enPromo): ?>
                            <span class="promo-corner"><i class="fas fa-tag"></i> PROMO</span>
                        <?php endif; ?>
                        <span class="stk-badge <?= $isA ? 'bg-warning text-dark' : 'bg-success text-white' ?>">
                            <?= (int)$p['stock_actuel'] ?>
                        </span>
                        <div class="prod-icon"><?= $enPromo ? '🏷️' : '🛒' ?></div>
                        <div class="prod-nom"><?= htmlspecialchars($p['nom']) ?></div>
                        <div class="prod-prix">
                            <?php if ($enPromo): ?>
                                <span class="prix-old"><?= number_format((float)$p['prix_vente'],0,',',' ') ?> <?= $devise ?></span>
                                <span class="prix-new"><?= number_format((float)$p['prix_promo'],0,',',' ') ?> <?= $devise ?></span>
                            <?php else: ?>
                                <?= number_format((float)$p['prix_vente'],0,',',' ') ?> <?= $devise ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>

        <?php endif; ?>
        </div>
    </div>

    <!-- PANIER -->
    <div class="col-lg-5 col-xl-4">
        <div class="panier-wrap">
            <div class="panier-head">
                <h5 class="mb-0 fw-bold">
                    <i class="fas fa-shopping-cart text-primary me-2"></i>Panier
                    <span class="badge bg-primary rounded-pill ms-1" id="nbBadge">0</span>
                </h5>
                <button class="btn btn-sm btn-outline-danger" onclick="viderPanier()">
                    <i class="fas fa-trash-alt"></i>
                </button>
            </div>
            <div class="panier-body">
                <div class="panier-vide" id="panierVide">
                    <i class="fas fa-shopping-cart fa-2x d-block mb-2"></i>Panier vide
                </div>
                <div id="panierListe"></div>
            </div>
            <div class="panier-foot">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span class="fw-semibold text-muted">Total :</span>
                    <span id="total-ttc">0 <?= $devise ?></span>
                </div>
                <button class="btn btn-valider w-100 py-2" id="btnValider"
                        disabled onclick="ouvrirValidation()">
                    <i class="fas fa-check-circle me-2"></i>Valider la vente
                </button>
            </div>
        </div>
    </div>

</div>
</div>


<!-- ══════════════════════════════════════════════
     OVERLAY SPINNER (100% custom — AUCUN Bootstrap)
══════════════════════════════════════════════ -->
<div id="overlayLoad">
    <div class="box">
        <div class="spinner"></div>
        <p class="fw-bold mb-0" style="color:#1e3a5f">Traitement en cours…</p>
        <p class="text-muted small mb-0">Veuillez patienter</p>
    </div>
</div>


<!-- ══════════════════════════════════════════════
     OVERLAY REÇU (100% custom — AUCUN Bootstrap)
══════════════════════════════════════════════ -->
<div id="overlayRecu">
    <div class="recu-dialog">
        <div class="recu-header">
            <i class="fas fa-receipt"></i> Reçu de vente
        </div>
        <div class="recu-body">
            <div id="recuContent"></div>
        </div>
        <div class="recu-footer">
            <button class="btn btn-primary px-4" onclick="imprimerRecu()">
                <i class="fas fa-print me-1"></i>Imprimer
            </button>
            <button class="btn btn-success px-4" onclick="fermerRecu()">
                <i class="fas fa-plus me-1"></i>Nouvelle vente
            </button>
        </div>
    </div>
</div>


<!-- ══ MODAL QUANTITÉ (Bootstrap OK ici) ══ -->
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
                    <input type="number" id="mdQteInput" value="1" min="1">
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


<!-- ══ MODAL VALIDATION (Bootstrap OK ici) ══ -->
<div class="modal fade" id="mdValidation" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header mh-green border-0">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-cash-register me-2"></i>Finaliser la vente
                </h5>
                <button type="button" class="btn-close btn-close-white"
                        data-bs-dismiss="modal"></button>
            </div>
           <div class="modal-body px-4 pt-4">
    <div class="alert alert-info py-2 small mb-3">
        <i class="fas fa-info-circle me-1"></i>
        Saisissez le <strong>numéro</strong> en premier — si le client existe déjà, son nom et son adresse seront remplis automatiquement.
    </div>

    <!-- 1. TÉLÉPHONE (avec autocomplete) -->
    <div class="mb-3 client-search-wrap">
        <label class="form-label fw-semibold">
            <i class="fas fa-phone me-1 text-muted"></i>Téléphone
            <span id="cTagExistant" class="client-tag-existant" style="display:none">
                <i class="fas fa-check-circle"></i> Client existant
            </span>
        </label>
        <input type="tel" id="cTel" class="form-control"
               placeholder="Ex : 99 95 99 99" autocomplete="off">
        <div id="cSuggestions" class="client-suggestions"></div>
    </div>

    <!-- 2. NOM -->
    <div class="mb-3">
        <label class="form-label fw-semibold">
            <i class="fas fa-user me-1 text-muted"></i>Nom du client
        </label>
        <input type="text" id="cNom" class="form-control"
               placeholder="Ex : Aminata Traoré">
    </div>

    <!-- 3. ADRESSE -->
    <div class="mb-4">
        <label class="form-label fw-semibold">
            <i class="fas fa-map-marker-alt me-1 text-muted"></i>Adresse
        </label>
        <input type="text" id="cAdresse" class="form-control"
               placeholder="Ex : Niamey, Bobiel 3">
    </div>

    <hr>
    <div class="d-flex justify-content-between align-items-center mt-3">
        <span class="fw-bold fs-5">Total à encaisser :</span>
        <span class="fw-bold fs-4 text-success" id="mdTotal">0 <?= $devise ?></span>
    </div>
</div>

            <div class="modal-footer border-0 px-4 pb-4">
                <button type="button" class="btn btn-secondary"
                        data-bs-dismiss="modal">Annuler</button>
                <button type="button" class="btn btn-success px-4 fw-bold"
                        id="btnEncaisser">
                    <i class="fas fa-check me-2"></i>Confirmer & encaisser
                </button>
            </div>
        </div>
    </div>
</div>


<!-- ══ MODAL SITUATION VENDEUR (Bootstrap OK ici) ══ -->
<div class="modal fade" id="mdSituation" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered modal-xl">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header mh-purple border-0">
                <h5 class="modal-title fw-bold">
                    <i class="fas fa-chart-bar me-2"></i>Mes ventes — <?= $vendeurNom ?>
                </h5>
                <button type="button" class="btn-close btn-close-white"
                        data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-4">
                <div class="row g-2 mb-4">
                    <div class="col-md-4">
                        <label class="form-label fw-semibold small">Date de début</label>
                        <input type="date" id="sitDebut" class="form-control"
                               value="<?= date('Y-m-01') ?>">
                    </div>
                    <div class="col-md-4">
                        <label class="form-label fw-semibold small">Date de fin</label>
                        <input type="date" id="sitFin" class="form-control"
                               value="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="col-md-4 d-flex align-items-end">
                        <button class="btn btn-primary w-100" onclick="chargerSituation()">
                            <i class="fas fa-search me-1"></i>Afficher
                        </button>
                    </div>
                </div>
                <div class="row g-3 mb-4">
                    <div class="col-4">
                        <div class="card border-0 bg-primary text-white text-center p-3">
                            <div class="fs-4 fw-bold" id="sitNbVentes">—</div>
                            <div class="small">Ventes</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="card border-0 bg-success text-white text-center p-3">
                            <div class="fs-4 fw-bold" id="sitCA">—</div>
                            <div class="small">CA Total</div>
                        </div>
                    </div>
                    <div class="col-4">
                        <div class="card border-0 bg-info text-white text-center p-3">
                            <div class="fs-4 fw-bold" id="sitMoy">—</div>
                            <div class="small">Panier moyen</div>
                        </div>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover sit-table">
                        <thead>
                            <tr>
                                <th>N° Vente</th>
                                <th>Date & Heure</th>
                                <th>Client</th>
                                <th>Articles</th>
                                <th class="text-end">Total</th>
                                <th class="text-center">Reçu</th>
                            </tr>
                        </thead>
                        <tbody id="sitBody">
                            <tr><td colspan="6" class="text-center text-muted py-4">
                                Cliquez sur "Afficher" pour charger les données.
                            </td></tr>
                        </tbody>
                    </table>
                </div>
                <div class="text-end mt-2">
                    <button class="btn btn-outline-secondary btn-sm"
                            onclick="imprimerSituation()">
                        <i class="fas fa-print me-1"></i>Imprimer la situation
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>


<!-- ══ SCRIPTS ══ -->
<script src="../assets/js/bootstrap.bundle.min.js"></script>
<script>
'use strict';

/* ══ Constantes PHP → JS ══ */
const DEVISE      = <?= json_encode($devise) ?>;
const VENDEUR_ID  = <?= (int)$vendeurId ?>;
const VENDEUR_NOM = <?= json_encode($vendeurNom) ?>;
const LOGO_URL    = <?= json_encode($LOGO_URL) ?>;
const CFG = <?= json_encode([
    'nom'     => $config['nom_boutique'],
    'adresse' => $config['adresse']        ?? '',
    'tel'     => $config['telephone']      ?? '',
    'email'   => $config['email']          ?? '',
    'entete'  => $config['message_entete'] ?? '',
    'pied'    => $config['message_pied']   ?? '',
]) ?>;

/* ══ Utilitaires ══ */
function fmt(n) {
    return Number(n).toLocaleString('fr-FR', { maximumFractionDigits: 0 });
}
function esc(s) {
    const d = document.createElement('div');
    d.appendChild(document.createTextNode(String(s ?? '')));
    return d.innerHTML;
}
function fmtDt(s) {
    const d = new Date(s);
    return d.toLocaleDateString('fr-FR') + ' '
         + d.toLocaleTimeString('fr-FR', { hour:'2-digit', minute:'2-digit' });
}

/* ══════════════════════════════════════════
   SPINNER OVERLAY — show / hide directs
══════════════════════════════════════════ */
const overlayLoad = document.getElementById('overlayLoad');

function showLoad() {
    overlayLoad.classList.add('actif');
}
function hideLoad() {
    overlayLoad.classList.remove('actif');
}

/* ══════════════════════════════════════════
   REÇU OVERLAY — show / hide directs
══════════════════════════════════════════ */
const overlayRecu = document.getElementById('overlayRecu');

function showRecu() {
    overlayRecu.classList.add('actif');
}
function hideRecu() {
    overlayRecu.classList.remove('actif');
}

window.fermerRecu  = hideRecu;
window.imprimerRecu = function() { window.print(); };

/* ══════════════════════════════════════════
   MODAL Bootstrap — uniquement pour qté,
   validation et situation
══════════════════════════════════════════ */
function bsModal(id) {
    return bootstrap.Modal.getOrCreateInstance(document.getElementById(id));
}

/* ══════════════════════════════════════════
   HORLOGE
══════════════════════════════════════════ */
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

/* ══════════════════════════════════════════
   PANIER
══════════════════════════════════════════ */
let panier = [];

function renderPanier() {
    const liste = document.getElementById('panierListe');
    const vide  = document.getElementById('panierVide');
    const btn   = document.getElementById('btnValider');
    const badge = document.getElementById('nbBadge');
    const totEl = document.getElementById('total-ttc');

    if (!panier.length) {
        vide.style.display = '';
        liste.innerHTML    = '';
        totEl.textContent  = '0 ' + DEVISE;
        btn.disabled       = true;
        badge.textContent  = '0';
        return;
    }

    vide.style.display = 'none';
    btn.disabled = false;
    let total = 0, nb = 0;

    liste.innerHTML = panier.map((it, i) => {
        const st = it.prix * it.qte;
        total += st;
        nb    += it.qte;
        return `
            <div class="p-item">
                <div class="pi-info">
                    <div class="pi-nom">
                        ${esc(it.nom)}
                        ${it.promo ? '<span class="promo-tag-panier">PROMO</span>' : ''}
                    </div>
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
    if (panier[i].qte < 1)                    panier.splice(i, 1);
    else if (panier[i].qte > panier[i].stock) panier[i].qte = panier[i].stock;
    renderPanier();
};
window.retirer = function(i) { panier.splice(i, 1); renderPanier(); };
window.viderPanier = function() {
    if (!panier.length) return;
    if (confirm('Vider tout le panier ?')) { panier = []; renderPanier(); }
};

/* ══════════════════════════════════════════
   MODAL QUANTITÉ
══════════════════════════════════════════ */
let prodEnCours = null;

function majST() {
    if (!prodEnCours) return;
    const q  = parseInt(document.getElementById('mdQteInput').value) || 1;
    document.getElementById('mdSousTotal').innerHTML =
        `Sous-total : <strong>${fmt(q * prodEnCours.prix)}</strong> ${DEVISE}`;
}

document.getElementById('btnMoins').addEventListener('click', function () {
    const inp = document.getElementById('mdQteInput');
    inp.value = Math.max(1, parseInt(inp.value || 1) - 1);
    majST();
});
document.getElementById('btnPlus').addEventListener('click', function () {
    const inp = document.getElementById('mdQteInput');
    inp.value = Math.min(prodEnCours ? prodEnCours.stock : 999, parseInt(inp.value || 1) + 1);
    majST();
});
document.getElementById('mdQteInput').addEventListener('input', majST);

window.ouvrirQte = function (el) {
    prodEnCours = {
        id:    parseInt(el.dataset.id),
        nom:   el.dataset.nom,
        prix:  parseFloat(el.dataset.prix),         // prix appliqué (promo ou normal)
        prixNormal: parseFloat(el.dataset.prixNormal || el.dataset.prix),
        promo: el.dataset.promo === '1',
        stock: parseInt(el.dataset.stock)
    };
    document.getElementById('mdNom').innerHTML = esc(prodEnCours.nom)
        + (prodEnCours.promo ? ' <span class="badge bg-danger ms-1">PROMO</span>' : '');
    document.getElementById('mdPrix').innerHTML = prodEnCours.promo
        ? `<span style="text-decoration:line-through;color:#999;font-size:.85rem">${fmt(prodEnCours.prixNormal)} ${DEVISE}</span> <span class="text-danger">${fmt(prodEnCours.prix)} ${DEVISE}</span>`
        : `${fmt(prodEnCours.prix)} ${DEVISE}`;
    document.getElementById('mdStock').textContent = prodEnCours.stock;
    const inp = document.getElementById('mdQteInput');
    inp.value = 1;
    inp.max   = prodEnCours.stock;
    majST();
    bsModal('mdQte').show();
};


document.getElementById('btnConfirmer').addEventListener('click', function () {
    const qte = parseInt(document.getElementById('mdQteInput').value) || 0;
    if (qte < 1) { alert('Quantité minimale : 1'); return; }
    if (qte > prodEnCours.stock) {
        alert('Stock maximum : ' + prodEnCours.stock);
        document.getElementById('mdQteInput').value = prodEnCours.stock;
        return;
    }
    const idx = panier.findIndex(p => p.id === prodEnCours.id);
    if (idx >= 0) {
        const total = panier[idx].qte + qte;
        if (total > prodEnCours.stock) {
            alert('Stock insuffisant (max ' + prodEnCours.stock + ')'); return;
        }
        panier[idx].qte = total;
    } else {
        panier.push({ ...prodEnCours, qte });
    }
    bsModal('mdQte').hide();
    renderPanier();
});

/* ══════════════════════════════════════════
   AUTOCOMPLETE CLIENT (par téléphone)
══════════════════════════════════════════ */
let CLIENTS_CACHE = [];   // [{client_tel, client_nom, client_adresse}, ...]
let suggestionIndex = -1;

// Chargement initial des clients (1 seule fois au démarrage)
fetch('get_clients.php')
    .then(r => r.json())
    .then(data => {
        if (data.success) CLIENTS_CACHE = data.clients || [];
    })
    .catch(() => { /* silencieux : pas de suggestions, mais saisie libre OK */ });

const inputTel    = document.getElementById('cTel');
const inputNom    = document.getElementById('cNom');
const inputAdr    = document.getElementById('cAdresse');
const boxSugg     = document.getElementById('cSuggestions');
const tagExistant = document.getElementById('cTagExistant');

function normalizeTel(s) {
    return String(s || '').replace(/\s+/g, '');
}

function renderSuggestions(matches) {
    if (!matches.length) {
        boxSugg.innerHTML = '<div class="none">Aucun client trouvé — saisie libre.</div>';
        boxSugg.classList.add('actif');
        return;
    }
    boxSugg.innerHTML = matches.map((c, i) => `
        <div class="item" data-idx="${i}">
            <div class="tel"><i class="fas fa-phone fa-xs me-1"></i>${esc(c.client_tel)}</div>
            ${c.client_nom     ? `<div class="nom">${esc(c.client_nom)}</div>` : ''}
            ${c.client_adresse ? `<div class="adr"><i class="fas fa-map-marker-alt fa-xs me-1"></i>${esc(c.client_adresse)}</div>` : ''}
        </div>
    `).join('');
    boxSugg.classList.add('actif');
    suggestionIndex = -1;

    // Liaison clic
    boxSugg.querySelectorAll('.item').forEach(el => {
        el.addEventListener('click', () => selectionnerClient(matches[parseInt(el.dataset.idx)]));
    });
}

function selectionnerClient(c) {
    inputTel.value = c.client_tel || '';
    inputNom.value = c.client_nom || '';
    inputAdr.value = c.client_adresse || '';
    tagExistant.style.display = 'inline-block';
    boxSugg.classList.remove('actif');
}

function chercherClients(saisie) {
    const q = normalizeTel(saisie);
    if (q.length < 2) {
        boxSugg.classList.remove('actif');
        tagExistant.style.display = 'none';
        return;
    }
    // 1. Priorité : numéros qui COMMENCENT par la saisie
    let matches = CLIENTS_CACHE.filter(c => normalizeTel(c.client_tel).startsWith(q));
    // 2. Fallback : numéros qui CONTIENNENT la saisie
    if (!matches.length) {
        matches = CLIENTS_CACHE.filter(c => normalizeTel(c.client_tel).includes(q));
    }
    renderSuggestions(matches.slice(0, 8)); // max 8 résultats

    // Tag "client existant" si match exact
    const exact = CLIENTS_CACHE.find(c => normalizeTel(c.client_tel) === q);
    tagExistant.style.display = exact ? 'inline-block' : 'none';
}

inputTel.addEventListener('input', e => chercherClients(e.target.value));
inputTel.addEventListener('focus', e => { if (e.target.value) chercherClients(e.target.value); });

// Navigation clavier (↑ ↓ Entrée Échap)
inputTel.addEventListener('keydown', e => {
    const items = boxSugg.querySelectorAll('.item');
    if (!items.length) return;

    if (e.key === 'ArrowDown') {
        e.preventDefault();
        suggestionIndex = (suggestionIndex + 1) % items.length;
        items.forEach((el, i) => el.classList.toggle('actif', i === suggestionIndex));
        items[suggestionIndex].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        suggestionIndex = (suggestionIndex - 1 + items.length) % items.length;
        items.forEach((el, i) => el.classList.toggle('actif', i === suggestionIndex));
        items[suggestionIndex].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter' && suggestionIndex >= 0) {
        e.preventDefault();
        items[suggestionIndex].click();
    } else if (e.key === 'Escape') {
        boxSugg.classList.remove('actif');
    }
});

// Fermer le dropdown quand on clique ailleurs
document.addEventListener('click', e => {
    if (!e.target.closest('.client-search-wrap')) {
        boxSugg.classList.remove('actif');
    }
});

// Si on modifie manuellement le tél, on retire le tag "existant"
inputTel.addEventListener('input', () => {
    const q = normalizeTel(inputTel.value);
    const exact = CLIENTS_CACHE.find(c => normalizeTel(c.client_tel) === q);
    if (!exact) tagExistant.style.display = 'none';
});


/* ══════════════════════════════════════════
   MODAL VALIDATION
══════════════════════════════════════════ */
window.ouvrirValidation = function () {
    if (!panier.length) return;
    const total = panier.reduce((s, p) => s + p.prix * p.qte, 0);
    document.getElementById('mdTotal').textContent = fmt(total) + ' ' + DEVISE;
    document.getElementById('cTel').value     = '';
    document.getElementById('cNom').value     = '';
    document.getElementById('cAdresse').value = '';
    document.getElementById('cSuggestions').classList.remove('actif');
    document.getElementById('cTagExistant').style.display = 'none';
    bsModal('mdValidation').show();
    // Focus auto sur le téléphone (1er champ logique)
    setTimeout(() => document.getElementById('cTel').focus(), 350);
};



/* ══════════════════════════════════════════
   BOUTON ENCAISSER
   — Ferme modal Bootstrap → attend 400ms
     (durée animation Bootstrap) → lance fetch
   — Résultat : affiche overlay reçu directement
══════════════════════════════════════════ */
document.getElementById('btnEncaisser').addEventListener('click', function () {
    if (!panier.length) return;

    const clientNom     = document.getElementById('cNom').value.trim();
    const clientTel     = document.getElementById('cTel').value.trim();
    const clientAdresse = document.getElementById('cAdresse').value.trim();   // ← AJOUT
    const panierSnapshot = panier.map(p => ({ ...p }));

    bsModal('mdValidation').hide();

    setTimeout(function () {
        showLoad();

        fetch('valider_vente.php', {
            method:  'POST',
            headers: { 'Content-Type': 'application/json' },
            body:    JSON.stringify({
                panier:         panierSnapshot.map(p => ({ id: p.id, qte: p.qte, prix: p.prix })),
                client_nom:     clientNom,
                client_tel:     clientTel,
                client_adresse: clientAdresse                                  // ← AJOUT
            })
        })
        .then(function (r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        })
        .then(function (data) {
            hideLoad();
            if (data.success) {
                panierSnapshot.forEach(function (item) {
                    const card = document.querySelector('.prod-card[data-id="' + item.id + '"]');
                    if (card) {
                        const ns = Math.max(0, parseInt(card.dataset.stock) - item.qte);
                        card.dataset.stock = ns;
                        const badge = card.querySelector('.stk-badge');
                        if (badge) badge.textContent = ns;
                        if (ns === 0) {
                            const parent = card.closest('.prod-item');
                            if (parent) parent.style.display = 'none';
                            const cpt = document.getElementById('cptProd');
                            if (cpt) cpt.textContent = Math.max(0, parseInt(cpt.textContent) - 1);
                        }
                    }
                });

                panier = [];
                renderPanier();

                // ← MODIF : on passe l'adresse à la fonction reçu
                afficherRecuOverlay(data.vente, clientNom, clientTel, clientAdresse, panierSnapshot);
            } else {
                alert('❌ ' + (data.message || 'Échec de la vente.'));
            }
        })
        .catch(function (err) {
            hideLoad();
            alert('❌ Erreur réseau : ' + err.message);
        });
    }, 450);
});


/* ══════════════════════════════════════════
   GÉNÉRATION DU REÇU HTML
══════════════════════════════════════════ */
function buildRecuHTML(vente, clientNom, clientTel, clientAdresse, lignes) {
    const logoHTML = LOGO_URL
        ? `<img src="${LOGO_URL}" class="logo-recu" alt="Logo" onerror="this.style.display='none'">`
        : '';

    const clientBlock = (clientNom || clientTel || clientAdresse) ? `
        <div class="rhr"></div>
        <div class="cli">
            <span class="rb">👤 Client :</span>
            ${clientNom     ? `<div>Nom : ${esc(clientNom)}</div>`         : ''}
            ${clientTel     ? `<div>Tél : ${esc(clientTel)}</div>`         : ''}
            ${clientAdresse ? `<div>Adresse : ${esc(clientAdresse)}</div>` : ''}
        </div>` : '';

    const lignesHTML = lignes.map(it => `
        <tr>
            <td>${esc(it.nom)}${it.promo ? ' <span style="background:#dc3545;color:#fff;padding:0 4px;border-radius:3px;font-size:9px">PROMO</span>' : ''}</td>
            <td class="tdr">${it.qte}</td>
            <td class="tdr">${fmt(it.prix)}</td>
            <td class="tdr">${fmt(it.prix * it.qte)}</td>
        </tr>`).join('');

    return `
        ${logoHTML}
        <div class="rc rb" style="font-size:13px">${esc(CFG.nom)}</div>
        ${CFG.adresse ? `<div class="rc">${esc(CFG.adresse)}</div>`         : ''}
        ${CFG.tel     ? `<div class="rc">Tél : ${esc(CFG.tel)}</div>`       : ''}
        ${CFG.email   ? `<div class="rc">${esc(CFG.email)}</div>`           : ''}
        ${CFG.entete  ? `<div class="rc" style="font-style:italic">${esc(CFG.entete)}</div>` : ''}
        <div class="rhr2"></div>
        <div class="rc rb" style="font-size:12px">REÇU DE VENTE</div>
        <div class="rhr"></div>
        <table>
            <tr><td>N° :</td>      <td class="tdr rb">${esc(vente.numero)}</td></tr>
            <tr><td>Date :</td>    <td class="tdr">${fmtDt(vente.created_at)}</td></tr>
            <tr><td>Vendeur :</td> <td class="tdr">${esc(VENDEUR_NOM)}</td></tr>
        </table>
        ${clientBlock}
        <div class="rhr"></div>
        <table>
            <thead>
                <tr>
                    <td class="rb" style="width:44%">Article</td>
                    <td class="rb tdr" style="width:10%">Qté</td>
                    <td class="rb tdr" style="width:23%">P.U</td>
                    <td class="rb tdr" style="width:23%">S/T</td>
                </tr>
            </thead>
            <tbody>
                <tr><td colspan="4"><div class="rhr"></div></td></tr>
                ${lignesHTML}
            </tbody>
            <tfoot>
                <tr class="rtot">
                    <td colspan="3">TOTAL</td>
                    <td class="tdr">${fmt(vente.total)} ${DEVISE}</td>
                </tr>
            </tfoot>
        </table>
        <div class="rhr2"></div>
        ${CFG.pied ? `<div class="rc" style="font-style:italic;margin-top:5px">${esc(CFG.pied)}</div>` : ''}
        <div class="rc" style="margin-top:7px;font-size:10px">
            Merci de votre confiance !<br>
            Conservez ce reçu comme preuve d'achat.
        </div>`;
}

function afficherRecuOverlay(vente, clientNom, clientTel, clientAdresse, lignes) {
    document.getElementById('recuContent').innerHTML =
        buildRecuHTML(vente, clientNom, clientTel, clientAdresse, lignes);
    showRecu();
}

function afficherRecuOverlay(vente, clientNom, clientTel,clientAdresse, lignes) {
    document.getElementById('recuContent').innerHTML =
        buildRecuHTML(vente, clientNom, clientTel,clientAdresse, lignes);
    showRecu(); // ← affichage direct, aucune animation Bootstrap
}

/* ══════════════════════════════════════════
   REÇU DEPUIS SITUATION
══════════════════════════════════════════ */
window.voirRecuSit = function (venteId) {
    fetch('get_recu.php?id=' + venteId)
        .then(r => r.json())
        .then(function (data) {
            if (!data.success) { alert('Erreur : ' + data.message); return; }
            bsModal('mdSituation').hide();
            setTimeout(function () {
                const lignes = data.lignes.map(l => ({
                    nom:  l.produit_nom,
                    prix: parseFloat(l.prix_unitaire),
                    qte:  parseInt(l.quantite)
                }));
                afficherRecuOverlay(
                    data.vente,
                    data.vente.client_nom     || '',
                    data.vente.client_tel     || '',
                    data.vente.client_adresse || '',   // ← AJOUT
                    lignes
                );
            }, 400);
        })
        .catch(err => alert('Erreur : ' + err.message));
};


/* ══════════════════════════════════════════
   SITUATION VENDEUR
══════════════════════════════════════════ */
window.ouvrirSituation = function () {
    bsModal('mdSituation').show();
    chargerSituation();
};

window.chargerSituation = function () {
    const debut = document.getElementById('sitDebut').value;
    const fin   = document.getElementById('sitFin').value;
    if (!debut || !fin) { alert('Veuillez sélectionner les deux dates.'); return; }

    const tbody = document.getElementById('sitBody');
    tbody.innerHTML = '<tr><td colspan="6" class="text-center py-3">'
        + '<div class="spinner-border spinner-border-sm text-primary me-2"></div>Chargement…</td></tr>';

    fetch('get_situation.php?debut=' + debut + '&fin=' + fin)
        .then(r => r.json())
        .then(function (data) {
            if (!data.success) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">'
                    + 'Erreur : ' + esc(data.message) + '</td></tr>';
                return;
            }
            const ventes = data.ventes;
            document.getElementById('sitNbVentes').textContent = ventes.length;
            const ca = ventes.reduce((s, v) => s + parseFloat(v.total), 0);
            document.getElementById('sitCA').textContent  = fmt(ca) + ' ' + DEVISE;
            document.getElementById('sitMoy').textContent =
                ventes.length ? fmt(ca / ventes.length) + ' ' + DEVISE : '0 ' + DEVISE;

            if (!ventes.length) {
                tbody.innerHTML = '<tr><td colspan="6" class="text-center text-muted py-4">'
                    + 'Aucune vente sur cette période.</td></tr>';
                return;
            }
            tbody.innerHTML = ventes.map(v => `
                <tr>
                    <td><span class="badge bg-secondary">${esc(v.numero)}</span></td>
                    <td>${fmtDt(v.created_at)}</td>
                    <td>${v.client_nom ? esc(v.client_nom) : '<span class="text-muted">—</span>'}</td>
                    <td><span class="badge bg-info text-dark">${v.nb_articles} art.</span></td>
                    <td class="text-end fw-bold text-success">${fmt(v.total)} ${DEVISE}</td>
                    <td class="text-center">
                        <button class="btn btn-sm btn-outline-primary py-0 px-2"
                                onclick="voirRecuSit(${v.id})">
                            <i class="fas fa-eye"></i>
                        </button>
                    </td>
                </tr>`).join('');
        })
        .catch(err => {
            tbody.innerHTML = '<tr><td colspan="6" class="text-danger text-center py-3">'
                + 'Erreur réseau : ' + err.message + '</td></tr>';
        });
};

window.imprimerSituation = function () {
    const debut = document.getElementById('sitDebut').value;
    const fin   = document.getElementById('sitFin').value;
    window.open(
        'print_situation.php?debut=' + debut + '&fin=' + fin + '&vendeur_id=' + VENDEUR_ID,
        '_blank'
    );
};

/* ══════════════════════════════════════════
   RECHERCHE PRODUITS
══════════════════════════════════════════ */
document.getElementById('searchInput').addEventListener('input', function () {
    const term = this.value.toLowerCase().trim();
    let n = 0;
    document.querySelectorAll('.prod-item').forEach(function (el) {
        const match = el.dataset.nom.includes(term);
        el.style.display = match ? '' : 'none';
        if (match) n++;
    });
    document.getElementById('cptProd').textContent = n;
});
</script>
</body>
</html>
