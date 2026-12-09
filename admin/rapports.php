<?php
require_once '../config/database.php';
require_once '../includes/session.php';
exigerAdmin();

$db = getDB();
$config = $db->query('SELECT * FROM config_boutique LIMIT 1')->fetch();
$config_side = $config; $config_head = $config; $page_title = 'Rapports';

/* ─── Filtres ─── */
$date_debut = $_GET['date_debut'] ?? date('Y-m-01');
$date_fin   = $_GET['date_fin']   ?? date('Y-m-d');
$vendeur_id = (int)($_GET['vendeur_id'] ?? 0);
$client_tel = trim($_GET['client_tel'] ?? '');

$vendeurs = $db->query('SELECT id, prenom, nom FROM utilisateurs
                        WHERE role = "vendeur" AND actif = 1
                        ORDER BY nom')->fetchAll();

/* ─── Liste de TOUS les clients distincts (pour l'autocomplete) ─── */
$clients = $db->query("
    SELECT client_tel, client_nom, client_adresse, COUNT(*) AS nb_ventes
    FROM ventes v1
    WHERE client_tel IS NOT NULL AND client_tel <> ''
      AND created_at = (
          SELECT MAX(created_at) FROM ventes v2
          WHERE v2.client_tel = v1.client_tel
      )
    GROUP BY client_tel
    ORDER BY client_nom ASC, client_tel ASC
")->fetchAll();

/* ─── Conditions WHERE communes ─── */
$where  = 'WHERE DATE(v.created_at) BETWEEN :d1 AND :d2';
$params = [':d1' => $date_debut, ':d2' => $date_fin];

if ($vendeur_id > 0) {
    $where .= ' AND v.vendeur_id = :vid';
    $params[':vid'] = $vendeur_id;
}
if ($client_tel !== '') {
    $where .= ' AND v.client_tel = :ctel';
    $params[':ctel'] = $client_tel;
}

/* ─── Résumé global ─── */
$r = $db->prepare("SELECT COUNT(v.id) AS nb, COALESCE(SUM(v.total),0) AS ca
                   FROM ventes v $where");
$r->execute($params);
$resume = $r->fetch();

/* ─── Liste des ventes ─── */
$vs = $db->prepare("SELECT v.id, v.numero, v.total, v.created_at,
                           v.client_nom, v.client_tel, v.client_adresse,
                           u.prenom, u.nom, COUNT(lv.id) AS nl
                    FROM ventes v
                    JOIN utilisateurs u ON u.id = v.vendeur_id
                    JOIN lignes_vente lv ON lv.vente_id = v.id
                    $where
                    GROUP BY v.id
                    ORDER BY v.created_at DESC");
$vs->execute($params);
$ventes = $vs->fetchAll();

/* ─── Détail produit-par-produit (uniquement si un client est sélectionné) ─── */
$detailLignes = [];
$infoClient = null;
if ($client_tel !== '' && !empty($ventes)) {
    $venteIds = array_column($ventes, 'id');
    $in = implode(',', array_fill(0, count($venteIds), '?'));
    $stmt = $db->prepare("SELECT lv.vente_id, lv.quantite, lv.prix_unitaire,
                                 (lv.quantite * lv.prix_unitaire) AS sous_total,
                                 p.nom AS produit_nom
                          FROM lignes_vente lv
                          JOIN produits p ON p.id = lv.produit_id
                          WHERE lv.vente_id IN ($in)
                          ORDER BY lv.id ASC");
    $stmt->execute($venteIds);
    foreach ($stmt->fetchAll() as $l) {
        $detailLignes[$l['vente_id']][] = $l;
    }
    $infoClient = [
        'nom'     => $ventes[0]['client_nom'],
        'tel'     => $ventes[0]['client_tel'],
        'adresse' => $ventes[0]['client_adresse'],
    ];
}

/* ─── Stats par vendeur ─── */
$pv = $db->prepare("SELECT u.prenom, u.nom, COUNT(v.id) AS nb, SUM(v.total) AS total
                    FROM ventes v JOIN utilisateurs u ON u.id = v.vendeur_id
                    $where
                    GROUP BY v.vendeur_id
                    ORDER BY total DESC");
$pv->execute($params);
$parVendeur = $pv->fetchAll();

/* ─── Top 10 des clients fidèles ─── */
$whereTop  = 'WHERE DATE(v.created_at) BETWEEN :d1 AND :d2
              AND v.client_tel IS NOT NULL AND v.client_tel <> ""';
$paramsTop = [':d1' => $date_debut, ':d2' => $date_fin];
if ($vendeur_id > 0) {
    $whereTop .= ' AND v.vendeur_id = :vid';
    $paramsTop[':vid'] = $vendeur_id;
}

$tc = $db->prepare("
    SELECT v.client_tel,
           MAX(v.client_nom)     AS client_nom,
           MAX(v.client_adresse) AS client_adresse,
           COUNT(v.id)           AS nb_ventes,
           SUM(v.total)          AS ca_total,
           AVG(v.total)          AS panier_moyen,
           MAX(v.created_at)     AS derniere_visite
    FROM ventes v
    $whereTop
    GROUP BY v.client_tel
    ORDER BY ca_total DESC
    LIMIT 10
");
$tc->execute($paramsTop);
$topClients = $tc->fetchAll();

require_once '../includes/admin_head.php';
require_once '../includes/sidebar.php';
?>
<style>
    @media print {
        .sidebar, .topbar, .no-print { display:none !important; }
        .main-content { margin-left:0 !important; }
    }
    /* Autocomplete client */
    .client-search-wrap { position: relative; }
    .client-suggestions {
        position: absolute; top: 100%; left: 0; right: 0;
        background: #fff; border: 1px solid #dee2e6; border-top: none;
        border-radius: 0 0 8px 8px;
        max-height: 260px; overflow-y: auto;
        z-index: 1050; box-shadow: 0 6px 16px rgba(0,0,0,.12);
        display: none;
    }
    .client-suggestions.actif { display: block; }
    .client-suggestions .item {
        padding: .5rem .75rem; cursor: pointer;
        border-bottom: 1px solid #f1f1f1; transition: background .15s;
    }
    .client-suggestions .item:hover,
    .client-suggestions .item.actif { background: #e7f1ff; }
    .client-suggestions .nom { font-weight: 700; color: #1a237e; font-size: .9rem; }
    .client-suggestions .tel { font-size: .82rem; color: #555; }
    .client-suggestions .meta { font-size: .72rem; color: #888; }
    .client-suggestions .none { padding: .6rem .75rem; color: #888; font-style: italic; }

    .client-selected-tag {
        background: #d1e7dd; color: #0f5132;
        padding: .35rem .7rem; border-radius: 6px;
        font-size: .85rem; display: inline-flex; align-items: center; gap: .5rem;
    }
    .vente-block {
        border: 1px solid #e0e0e0; border-radius: 10px;
        margin-bottom: 1rem; overflow: hidden;
    }
    .vente-block-head {
        background: linear-gradient(135deg, #1a237e, #3949ab);
        color: #fff; padding: .6rem 1rem;
        display: flex; justify-content: space-between; align-items: center;
        flex-wrap: wrap; gap: .5rem;
    }
    .vente-block-head code {
        color: #fff200; background: rgba(0,0,0,.2);
        padding: 1px 6px; border-radius: 4px;
    }

    /* Top 10 clients */
    .top-card-header {
        background: linear-gradient(135deg, #f57f17, #ffa000);
        color: #fff;
        border-radius: 12px 12px 0 0;
    }
    .top-clients-grid {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
        gap: 0;
    }
    @media (max-width: 768px) {
        .top-clients-grid { grid-template-columns: 1fr; }
    }
    .rang-badge {
        display: inline-block;
        min-width: 28px;
        text-align: center;
        font-weight: 700;
        font-size: 1rem;
        margin-right: 4px;
    }
    .top-client-item {
        padding: .6rem .9rem;
        border-bottom: 1px solid #f0f0f0;
        border-right: 1px solid #f0f0f0;
    }
    .top-client-item:nth-child(odd) { border-right: 1px solid #f0f0f0; }
    .top-client-item:nth-child(even) { border-right: none; }
    @media (max-width: 768px) {
        .top-client-item { border-right: none !important; }
    }
    .top-client-item.podium-1 { background: linear-gradient(90deg, #fff8e1 0%, #fff 70%); }
    .top-client-item.podium-2 { background: linear-gradient(90deg, #f5f5f5 0%, #fff 70%); }
    .top-client-item.podium-3 { background: linear-gradient(90deg, #fbe9e7 0%, #fff 70%); }
</style>

<div class="main-content">
<div class="topbar">
    <h5 class="mb-0 fw-bold text-primary">
        <i class="bi bi-bar-chart-line me-2"></i>Rapports des Ventes
    </h5>
    <button onclick="window.print()" class="btn btn-outline-primary btn-sm no-print">
        <i class="bi bi-printer me-1"></i>Imprimer
    </button>
</div>

<?= afficherFlash() ?>

<!-- ═══ FILTRES ═══ -->
<div class="card mb-4 no-print"><div class="card-body">
    <form method="GET" class="row g-3 align-items-end" id="formFiltre">
        <div class="col-md-3">
            <label class="form-label fw-semibold">Date début</label>
            <input type="date" name="date_debut" class="form-control"
                   value="<?= htmlspecialchars($date_debut) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label fw-semibold">Date fin</label>
            <input type="date" name="date_fin" class="form-control"
                   value="<?= htmlspecialchars($date_fin) ?>">
        </div>
        <div class="col-md-3">
            <label class="form-label fw-semibold">Vendeur</label>
            <select name="vendeur_id" class="form-select">
                <option value="0">-- Tous --</option>
                <?php foreach ($vendeurs as $v): ?>
                    <option value="<?= $v['id'] ?>" <?= $vendeur_id == $v['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($v['prenom'].' '.$v['nom']) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>

        <div class="col-md-3 client-search-wrap">
            <label class="form-label fw-semibold">
                <i class="bi bi-person me-1"></i>Client
            </label>
            <input type="text" id="clientSearch" class="form-control"
                   placeholder="Nom ou numéro..." autocomplete="off"
                   value="<?= $client_tel ? htmlspecialchars(($infoClient['nom'] ?? '').' — '.$client_tel) : '' ?>">
            <input type="hidden" name="client_tel" id="clientTel"
                   value="<?= htmlspecialchars($client_tel) ?>">
            <div id="clientSuggestions" class="client-suggestions"></div>
        </div>

        <div class="col-md-9">
            <?php if ($client_tel !== '' && $infoClient): ?>
                <div class="client-selected-tag">
                    <i class="bi bi-check-circle-fill"></i>
                    <span>Client filtré : <strong><?= htmlspecialchars($infoClient['nom'] ?: '(sans nom)') ?></strong>
                          — <?= htmlspecialchars($infoClient['tel']) ?>
                          <?= $infoClient['adresse'] ? ' — '.htmlspecialchars($infoClient['adresse']) : '' ?>
                    </span>
                    <a href="?date_debut=<?= urlencode($date_debut) ?>&date_fin=<?= urlencode($date_fin) ?>&vendeur_id=<?= $vendeur_id ?>"
                       class="btn btn-sm btn-outline-danger ms-2" title="Retirer le filtre client">
                        <i class="bi bi-x"></i>
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <div class="col-md-3">
            <button type="submit" class="btn btn-primary w-100">
                <i class="bi bi-search me-1"></i>Filtrer
            </button>
        </div>
    </form>
</div></div>

<!-- ═══ KPI ═══ -->
<div class="row g-3 mb-4">
    <div class="col-md-4">
        <div class="card p-3 text-white" style="background:linear-gradient(135deg,#1a237e,#3949ab);border-radius:14px">
            <div style="font-size:12px;opacity:.8">Nombre de ventes</div>
            <div style="font-size:2rem;font-weight:800"><?= $resume['nb'] ?></div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card p-3 text-white" style="background:linear-gradient(135deg,#1b5e20,#2e7d32);border-radius:14px">
            <div style="font-size:12px;opacity:.8">Chiffre d'affaires</div>
            <div style="font-size:1.5rem;font-weight:800">
                <?= number_format($resume['ca'],0,',',' ') ?>
                <small><?= $config['devise'] ?></small>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card p-3 text-white" style="background:linear-gradient(135deg,#e65100,#f57c00);border-radius:14px">
            <div style="font-size:12px;opacity:.8">Panier moyen</div>
            <div style="font-size:1.5rem;font-weight:800">
                <?= ($resume['nb'] > 0 ? number_format($resume['ca']/$resume['nb'],0,',',' ') : 0) ?>
                <small><?= $config['devise'] ?></small>
            </div>
        </div>
    </div>
</div>

<!-- ═══ VUE DETAIL CLIENT (si filtre client actif) ═══ -->
<?php if ($client_tel !== '' && !empty($ventes)): ?>
<div class="card mb-4">
    <div class="card-header bg-white border-0 pt-3 d-flex justify-content-between align-items-center">
        <h6 class="fw-bold text-primary mb-0">
            <i class="bi bi-person-vcard me-2"></i>Historique détaillé du client
            <span class="badge bg-info ms-2"><?= count($ventes) ?> vente(s)</span>
        </h6>
    </div>
    <div class="card-body">
        <?php foreach ($ventes as $v): ?>
            <div class="vente-block">
                <div class="vente-block-head">
                    <div>
                        <code><?= htmlspecialchars($v['numero']) ?></code>
                        <span class="ms-2"><i class="bi bi-calendar3 me-1"></i>
                            <?= date('d/m/Y H:i', strtotime($v['created_at'])) ?>
                        </span>
                        <span class="ms-3"><i class="bi bi-person-badge me-1"></i>
                            <?= htmlspecialchars($v['prenom'].' '.$v['nom']) ?>
                        </span>
                    </div>
                    <div>
                        <span class="me-3 fw-bold">
                            <?= number_format($v['total'],0,',',' ') ?> <?= $config['devise'] ?>
                        </span>
                        <a href="/caisse_boutique/vendeur/recu.php?id=<?= $v['id'] ?>"
                           target="_blank"
                           class="btn btn-sm btn-light no-print" title="Voir le reçu">
                            <i class="bi bi-receipt"></i> Reçu
                        </a>
                    </div>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead class="table-light">
                            <tr>
                                <th style="width:5%">#</th>
                                <th>Produit</th>
                                <th class="text-center" style="width:10%">Qté</th>
                                <th class="text-end" style="width:18%">P.U</th>
                                <th class="text-end" style="width:20%">Sous-total</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($detailLignes[$v['id']] ?? [] as $i => $l): ?>
                                <tr>
                                    <td><?= $i + 1 ?></td>
                                    <td><?= htmlspecialchars($l['produit_nom']) ?></td>
                                    <td class="text-center">
                                        <span class="badge bg-secondary"><?= $l['quantite'] ?></span>
                                    </td>
                                    <td class="text-end">
                                        <?= number_format($l['prix_unitaire'],0,',',' ') ?>
                                    </td>
                                    <td class="text-end fw-semibold">
                                        <?= number_format($l['sous_total'],0,',',' ') ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- ═══ VUE GLOBALE : Détail des ventes + Par vendeur ═══ -->
<div class="row g-4">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header bg-white border-0 pt-3">
                <h6 class="fw-bold text-primary mb-0">
                    <i class="bi bi-table me-2"></i>Détail des ventes
                </h6>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover table-striped mb-0">
                        <thead class="table-dark">
                            <tr>
                                <th>N° Reçu</th>
                                <th>Date</th>
                                <th>Vendeur</th>
                                <?php if ($client_tel === ''): ?>
                                    <th>Client</th>
                                <?php endif; ?>
                                <th class="text-center">Art.</th>
                                <th class="text-end">Montant</th>
                                <th class="no-print"></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($ventes as $v): ?>
                                <tr>
                                    <td><code class="text-primary"><?= htmlspecialchars($v['numero']) ?></code></td>
                                    <td><?= date('d/m/Y H:i', strtotime($v['created_at'])) ?></td>
                                    <td><?= htmlspecialchars($v['prenom'].' '.$v['nom']) ?></td>
                                    <?php if ($client_tel === ''): ?>
                                        <td>
                                            <?php if ($v['client_nom'] || $v['client_tel']): ?>
                                                <small>
                                                    <?= htmlspecialchars($v['client_nom'] ?: '—') ?><br>
                                                    <span class="text-muted"><?= htmlspecialchars($v['client_tel']) ?></span>
                                                </small>
                                            <?php else: ?>
                                                <span class="text-muted">—</span>
                                            <?php endif; ?>
                                        </td>
                                    <?php endif; ?>
                                    <td class="text-center">
                                        <span class="badge bg-secondary"><?= $v['nl'] ?></span>
                                    </td>
                                    <td class="text-end fw-bold text-success">
                                        <?= number_format($v['total'],0,',',' ') ?> <?= $config['devise'] ?>
                                    </td>
                                    <td class="text-center no-print">
                                        <a href="/caisse_boutique/vendeur/recu.php?id=<?= $v['id'] ?>"
                                           target="_blank" class="btn btn-sm btn-outline-primary"
                                           title="Voir reçu">
                                            <i class="bi bi-printer"></i>
                                        </a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($ventes)): ?>
                                <tr>
                                    <td colspan="<?= $client_tel === '' ? 7 : 6 ?>"
                                        class="text-center text-muted py-4">
                                        Aucune vente sur cette période.
                                    </td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                        <?php if (!empty($ventes)): ?>
                            <tfoot class="table-success fw-bold">
                                <tr>
                                    <td colspan="<?= $client_tel === '' ? 5 : 4 ?>" class="text-end">TOTAL</td>
                                    <td class="text-end">
                                        <?= number_format($resume['ca'],0,',',' ') ?> <?= $config['devise'] ?>
                                    </td>
                                    <td class="no-print"></td>
                                </tr>
                            </tfoot>
                        <?php endif; ?>
                    </table>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header bg-white border-0 pt-3">
                <h6 class="fw-bold text-primary mb-0">
                    <i class="bi bi-people me-2"></i>Par vendeur
                </h6>
            </div>
            <div class="card-body p-0">
                <ul class="list-group list-group-flush">
                    <?php foreach ($parVendeur as $i => $v): ?>
                        <li class="list-group-item py-2">
                            <div class="d-flex justify-content-between">
                                <div>
                                    <span class="badge bg-primary me-1">#<?= $i+1 ?></span>
                                    <strong><?= htmlspecialchars($v['prenom'].' '.$v['nom']) ?></strong><br>
                                    <small class="text-muted ms-4"><?= $v['nb'] ?> vente(s)</small>
                                </div>
                                <span class="text-success fw-bold">
                                    <?= number_format($v['total'],0,',',' ') ?><br>
                                    <small><?= $config['devise'] ?></small>
                                </span>
                            </div>
                            <?php if ($resume['ca'] > 0): ?>
                                <div class="progress mt-1" style="height:4px">
                                    <div class="progress-bar bg-success"
                                         style="width:<?= round($v['total']/$resume['ca']*100) ?>%"></div>
                                </div>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                    <?php if (empty($parVendeur)): ?>
                        <li class="list-group-item text-muted text-center py-3">Aucune donnée</li>
                    <?php endif; ?>
                </ul>
            </div>
        </div>
    </div>
</div>

<!-- ═══ TOP 10 CLIENTS FIDÈLES (pleine largeur, en dessous) ═══ -->
<div class="card mt-4">
    <div class="card-header top-card-header border-0 d-flex justify-content-between align-items-center py-3">
        <h6 class="fw-bold mb-0">
            <i class="bi bi-trophy-fill me-2"></i>Top 10 des clients fidèles
            <small class="ms-2 fw-normal opacity-75">
                (<?= date('d/m/Y', strtotime($date_debut)) ?> → <?= date('d/m/Y', strtotime($date_fin)) ?>)
            </small>
        </h6>
        <div class="btn-group btn-group-sm no-print" role="group" id="topClientsToggle">
            <button type="button" class="btn btn-light active" data-tri="ca">
                <i class="bi bi-cash-coin me-1"></i>Par CA
            </button>
            <button type="button" class="btn btn-light" data-tri="nb">
                <i class="bi bi-bar-chart-line me-1"></i>Par fréquence
            </button>
        </div>
    </div>
    <div class="card-body p-0">
        <?php if (empty($topClients)): ?>
            <div class="text-center text-muted py-4">
                Aucun client identifié sur cette période.<br>
                <small>Les clients sans numéro de téléphone ne sont pas comptabilisés.</small>
            </div>
        <?php else: ?>
            <div class="top-clients-grid" id="topClientsList">
                <?php
                $maxCA = max(array_column($topClients, 'ca_total'));
                $medals = ['🥇', '🥈', '🥉'];
                foreach ($topClients as $i => $c):
                    $rang   = $i + 1;
                    $medal  = $medals[$i] ?? '';
                    $pct    = $maxCA > 0 ? round($c['ca_total'] / $maxCA * 100) : 0;
                    $panier = round($c['panier_moyen']);
                    $podiumClass = $rang <= 3 ? "podium-$rang" : '';
                ?>
                    <div class="top-client-item <?= $podiumClass ?>"
                         data-ca="<?= (float)$c['ca_total'] ?>"
                         data-nb="<?= (int)$c['nb_ventes'] ?>">
                        <div class="d-flex justify-content-between align-items-start">
                            <div style="flex:1; min-width:0">
                                <div>
                                    <span class="rang-badge"><?= $medal ?: '#'.$rang ?></span>
                                    <strong class="text-truncate d-inline-block"
                                            style="max-width:200px;vertical-align:middle">
                                        <?= htmlspecialchars($c['client_nom'] ?: '(sans nom)') ?>
                                    </strong>
                                </div>
                                <small class="text-muted d-block ms-4">
                                    <i class="bi bi-telephone me-1"></i><?= htmlspecialchars($c['client_tel']) ?>
                                </small>
                                <small class="d-block ms-4 mt-1">
                                    <span class="badge bg-info text-dark me-1"><?= $c['nb_ventes'] ?> vente(s)</span>
                                    <span class="text-secondary">Panier moy. <?= number_format($panier,0,',',' ') ?> <?= $config['devise'] ?></span>
                                </small>
                                <small class="text-muted d-block ms-4">
                                    <i class="bi bi-clock-history me-1"></i>Dernière visite :
                                    <?= date('d/m/Y', strtotime($c['derniere_visite'])) ?>
                                </small>
                            </div>
                            <div class="text-end ms-2">
                                <div class="text-success fw-bold fs-6">
                                    <?= number_format($c['ca_total'],0,',',' ') ?>
                                </div>
                                <small class="text-muted"><?= $config['devise'] ?></small><br>
                                <a href="?date_debut=<?= urlencode($date_debut) ?>&date_fin=<?= urlencode($date_fin) ?>&vendeur_id=<?= $vendeur_id ?>&client_tel=<?= urlencode($c['client_tel']) ?>"
                                   class="btn btn-sm btn-outline-primary mt-1 no-print"
                                   title="Voir toutes ses ventes">
                                    <i class="bi bi-eye"></i> Détails
                                </a>
                            </div>
                        </div>
                        <div class="progress mt-2" style="height:5px">
                            <div class="progress-bar bg-warning"
                                 style="width:<?= $pct ?>%"></div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

</div>

<script src="../assets/js/bootstrap.bundle.min.js"></script>
<script>
/* ═══ Liste des clients pour autocomplete ═══ */
const CLIENTS = <?= json_encode(array_map(function($c){
    return [
        'tel'      => $c['client_tel'],
        'nom'      => $c['client_nom'] ?: '(sans nom)',
        'adresse'  => $c['client_adresse'] ?: '',
        'nb'       => (int)$c['nb_ventes'],
    ];
}, $clients), JSON_UNESCAPED_UNICODE) ?>;

const inputSearch = document.getElementById('clientSearch');
const inputTel    = document.getElementById('clientTel');
const boxSugg     = document.getElementById('clientSuggestions');
let suggIndex = -1;

function escHtml(s) {
    const d = document.createElement('div');
    d.appendChild(document.createTextNode(String(s ?? '')));
    return d.innerHTML;
}
function normalize(s) {
    return String(s || '').toLowerCase().replace(/\s+/g, '');
}

function renderSugg(matches) {
    if (!matches.length) {
        boxSugg.innerHTML = '<div class="none">Aucun client trouvé.</div>';
        boxSugg.classList.add('actif');
        return;
    }
    boxSugg.innerHTML = matches.map((c, i) => `
        <div class="item" data-idx="${i}">
            <div class="nom"><i class="bi bi-person-fill me-1"></i>${escHtml(c.nom)}</div>
            <div class="tel"><i class="bi bi-telephone me-1"></i>${escHtml(c.tel)}</div>
            ${c.adresse ? `<div class="meta"><i class="bi bi-geo-alt me-1"></i>${escHtml(c.adresse)}</div>` : ''}
            <div class="meta">${c.nb} vente(s)</div>
        </div>
    `).join('');
    boxSugg.classList.add('actif');
    suggIndex = -1;

    boxSugg.querySelectorAll('.item').forEach(el => {
        el.addEventListener('click', () => {
            const c = matches[parseInt(el.dataset.idx)];
            inputSearch.value = c.nom + ' — ' + c.tel;
            inputTel.value = c.tel;
            boxSugg.classList.remove('actif');
        });
    });
}

inputSearch.addEventListener('input', () => {
    inputTel.value = '';
    const q = normalize(inputSearch.value);
    if (q.length < 1) {
        renderSugg(CLIENTS.slice(0, 50));
        return;
    }
    const matches = CLIENTS.filter(c =>
        normalize(c.nom).includes(q) || normalize(c.tel).includes(q)
    ).slice(0, 50);
    renderSugg(matches);
});

inputSearch.addEventListener('focus', () => {
    if (!inputSearch.value) renderSugg(CLIENTS.slice(0, 50));
    else inputSearch.dispatchEvent(new Event('input'));
});

inputSearch.addEventListener('keydown', e => {
    const items = boxSugg.querySelectorAll('.item');
    if (!items.length) return;
    if (e.key === 'ArrowDown') {
        e.preventDefault();
        suggIndex = (suggIndex + 1) % items.length;
        items.forEach((el, i) => el.classList.toggle('actif', i === suggIndex));
        items[suggIndex].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        suggIndex = (suggIndex - 1 + items.length) % items.length;
        items.forEach((el, i) => el.classList.toggle('actif', i === suggIndex));
        items[suggIndex].scrollIntoView({ block: 'nearest' });
    } else if (e.key === 'Enter' && suggIndex >= 0) {
        e.preventDefault();
        items[suggIndex].click();
    } else if (e.key === 'Escape') {
        boxSugg.classList.remove('actif');
    }
});

document.addEventListener('click', e => {
    if (!e.target.closest('.client-search-wrap')) boxSugg.classList.remove('actif');
});

inputSearch.addEventListener('blur', () => {
    setTimeout(() => {
        if (!inputSearch.value.trim()) inputTel.value = '';
    }, 200);
});

/* ═══ Toggle Top clients : tri par CA ou par fréquence ═══ */
const toggleBtns = document.querySelectorAll('#topClientsToggle button');
const topList    = document.getElementById('topClientsList');

if (toggleBtns.length && topList) {
    toggleBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            toggleBtns.forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            const tri = btn.dataset.tri;
            const items = Array.from(topList.querySelectorAll('.top-client-item'));
            if (!items.length) return;

            items.sort((a, b) => {
                const va = parseFloat(a.dataset[tri]);
                const vb = parseFloat(b.dataset[tri]);
                return vb - va;
            });

            const medals = ['🥇', '🥈', '🥉'];
            items.forEach((it, i) => {
                topList.appendChild(it);
                const badge = it.querySelector('.rang-badge');
                if (badge) badge.textContent = medals[i] || '#' + (i + 1);
                // Reset des classes podium puis ré-attribution selon le nouveau rang
                it.classList.remove('podium-1', 'podium-2', 'podium-3');
                if (i < 3) it.classList.add('podium-' + (i + 1));
            });
        });
    });
}
</script>
</body></html>
