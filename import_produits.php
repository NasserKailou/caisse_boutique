<?php
// ============================================================
//  import_produits.php
//  Accès : http://localhost/caisse_boutique/import_produits.php
//  A SUPPRIMER après utilisation !
// ============================================================
require_once 'config/database.php';

// ── Liste complète des produits ──────────────────────────────
$produits = [
    ['nom' => 'Labou sanni',                  'prix' => 5000],
    ['nom' => 'Labou sanni +',                'prix' => 6000],
    ['nom' => 'Bb glisse moi',                'prix' => 3500],
    ['nom' => 'Zumar Yar gata',               'prix' => 3000],
    ['nom' => 'Colle a moi',                  'prix' => 4500],
    ['nom' => 'Tais toi bae',                 'prix' => 9000],
    ['nom' => 'Dan maliki pro',               'prix' => 7000],
    ['nom' => 'Mai autority',                 'prix' => 8000],
    ['nom' => 'Mai capacity',                 'prix' => 7000],
    ['nom' => 'Yar gwal',                     'prix' => 5000],
    ['nom' => 'Ruwan dadi',                   'prix' => 7000],
    ['nom' => 'Malaka Sarka',                 'prix' => 20000],
    ['nom' => 'Produits d\'infection',        'prix' => 10000],
    ['nom' => 'Kit infection',                'prix' => 15000],
    ['nom' => 'Wande Koissay',                'prix' => 8000],
    ['nom' => 'Malta sexy',                   'prix' => 7000],
    ['nom' => 'Mowar Mace',                   'prix' => 12000],
    ['nom' => 'Femme sans rivale',            'prix' => 8000],
    ['nom' => 'Touche moi +',                 'prix' => 12000],
    ['nom' => 'Sabaya',                       'prix' => 6000],
    ['nom' => 'Entre nous',                   'prix' => 10000],
    ['nom' => 'Dadi Na',                      'prix' => 12000],
    ['nom' => 'Wayo Matata',                  'prix' => 6000],
    ['nom' => 'Zamzam magique',               'prix' => 5500],
    ['nom' => 'Kit mai Guidan Dadi',          'prix' => 13000],
    ['nom' => 'Ni kadai Nassan sirrina',      'prix' => 8000],
    ['nom' => 'Boulala',                      'prix' => 5000],
    ['nom' => 'Jan aiki',                     'prix' => 5000],
    ['nom' => 'Mr Baltazar',                  'prix' => 8000],
    ['nom' => 'Poudre hemorrhoides',          'prix' => 5000],
    ['nom' => 'Produit d\'hemorrhoides',      'prix' => 5000],
    ['nom' => 'Miel Mai Makarkata',           'prix' => 10000],
    ['nom' => 'Poudre Fessier',               'prix' => 12000],
    ['nom' => 'Piment homme',                 'prix' => 6000],
    ['nom' => 'Oeuf tanga',                   'prix' => 5000],
    ['nom' => 'Vibromasseur',                 'prix' => 8000],
    ['nom' => 'Toukoudi sexy',                'prix' => 6000],
    ['nom' => 'Goumba serrage',               'prix' => 7000],
    ['nom' => 'Loungoun dadi',                'prix' => 4000],
    ['nom' => 'Paradis sur terre',            'prix' => 9000],
    ['nom' => 'Savon de toilette intime',     'prix' => 6000],
    ['nom' => 'Gel intime',                   'prix' => 3000],
    ['nom' => 'Malaka Goron tula',            'prix' => 9000],
    ['nom' => 'Vibration',                    'prix' => 16000],
    ['nom' => 'Parfum Humza',                 'prix' => 19000],
    ['nom' => 'Kit bonne fete mon Halal',     'prix' => 12000],
    ['nom' => 'Malaka Yar Bariki',            'prix' => 12000],
    ['nom' => 'Malaka Suis Moi',              'prix' => 18000],
    ['nom' => 'Good Woman',                   'prix' => 5000],
    ['nom' => 'Delicieuse woman',             'prix' => 5500],
    ['nom' => 'Kit hemorrhoide',              'prix' => 11000],
    ['nom' => 'GTD',                          'prix' => 8000],
    ['nom' => 'Dechire calecon',              'prix' => 8000],
    ['nom' => 'Kit 2eme Virginite',           'prix' => 50000],
    ['nom' => 'Pilule 2eme Virginite',        'prix' => 15000],
    ['nom' => 'Miel la princesse',            'prix' => 10000],
    ['nom' => 'Tisane femme douce',           'prix' => 5000],
    ['nom' => 'Tisane femme fontaine',        'prix' => 7000],
    ['nom' => 'Kani koy',                     'prix' => 3500],
    ['nom' => 'Kani Gna',                     'prix' => 10000],
];

$db = getDB();

// ── Traitement ────────────────────────────────────────────────
$inseres  = 0;
$ignores  = 0;
$erreurs  = [];
$details  = [];

$stmtCheck  = $db->prepare("SELECT id FROM produits WHERE nom = :nom");
$stmtInsert = $db->prepare(
    "INSERT INTO produits (nom, prix_achat, prix_vente, stock_actuel, stock_alerte, actif)
     VALUES (:nom, :pa, :pv, 0, 5, 1)"
);

foreach ($produits as $p) {
    $nom  = trim($p['nom']);
    $prix = (int)$p['prix'];

    // Prix achat estimé à 70% du prix de vente
    $prix_achat = (int)round($prix * 0.70);

    $stmtCheck->execute([':nom' => $nom]);
    $existant = $stmtCheck->fetch();

    if ($existant) {
        $ignores++;
        $details[] = ['nom' => $nom, 'prix' => $prix, 'statut' => 'ignore', 'msg' => 'Deja existant'];
    } else {
        try {
            $stmtInsert->execute([':nom' => $nom, ':pa' => $prix_achat, ':pv' => $prix]);
            $inseres++;
            $details[] = ['nom' => $nom, 'prix' => $prix, 'statut' => 'ok', 'msg' => 'Insere'];
        } catch (Exception $e) {
            $erreurs[] = $nom;
            $details[] = ['nom' => $nom, 'prix' => $prix, 'statut' => 'erreur', 'msg' => $e->getMessage()];
        }
    }
}

$total = count($produits);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Import Produits</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
</head>
<body class="bg-light p-4">
<div class="container" style="max-width:900px">
    <div class="card shadow">
        <div class="card-header text-white" style="background:linear-gradient(135deg,#1a237e,#1565c0)">
            <h5 class="mb-0">
                <i class="bi bi-box-seam me-2"></i>
                Importation des Produits — Résultat
            </h5>
        </div>
        <div class="card-body">

            <!-- Résumé statistiques -->
            <div class="row g-3 mb-4">
                <div class="col-md-3">
                    <div class="card text-center p-3 text-white"
                         style="background:linear-gradient(135deg,#1a237e,#3949ab);border-radius:12px">
                        <div style="font-size:12px;opacity:.8">Total produits</div>
                        <div style="font-size:2rem;font-weight:800"><?= $total ?></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card text-center p-3 text-white"
                         style="background:linear-gradient(135deg,#1b5e20,#2e7d32);border-radius:12px">
                        <div style="font-size:12px;opacity:.8">Inseres</div>
                        <div style="font-size:2rem;font-weight:800"><?= $inseres ?></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card text-center p-3 text-white"
                         style="background:linear-gradient(135deg,#e65100,#f57c00);border-radius:12px">
                        <div style="font-size:12px;opacity:.8">Ignores (doublon)</div>
                        <div style="font-size:2rem;font-weight:800"><?= $ignores ?></div>
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="card text-center p-3 text-white"
                         style="background:linear-gradient(135deg,#b71c1c,#e53935);border-radius:12px">
                        <div style="font-size:12px;opacity:.8">Erreurs</div>
                        <div style="font-size:2rem;font-weight:800"><?= count($erreurs) ?></div>
                    </div>
                </div>
            </div>

            <?php if ($inseres > 0): ?>
            <div class="alert alert-success">
                <i class="bi bi-check-circle-fill me-2"></i>
                <strong><?= $inseres ?> produit(s) insere(s) avec succes !</strong>
                <br><small>Prix d'achat calcule automatiquement a 70% du prix de vente (modifiable dans admin > produits).</small>
            </div>
            <?php endif; ?>

            <?php if (!empty($erreurs)): ?>
            <div class="alert alert-danger">
                <i class="bi bi-exclamation-triangle-fill me-2"></i>
                <strong>Erreurs sur :</strong> <?= implode(', ', $erreurs) ?>
            </div>
            <?php endif; ?>

            <!-- Tableau détail -->
            <div class="table-responsive" style="max-height:450px;overflow-y:auto">
            <table class="table table-hover table-striped table-sm mb-0">
                <thead class="table-dark sticky-top">
                    <tr>
                        <th>#</th>
                        <th>Nom du produit</th>
                        <th class="text-end">Prix vente</th>
                        <th class="text-end">Prix achat (70%)</th>
                        <th class="text-center">Statut</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($details as $i => $d):
                    $badgeClass = match($d['statut']) {
                        'ok'     => 'bg-success',
                        'ignore' => 'bg-warning text-dark',
                        default  => 'bg-danger',
                    };
                    $badgeLabel = match($d['statut']) {
                        'ok'     => '✅ Insere',
                        'ignore' => '⚠️ Doublon',
                        default  => '❌ Erreur',
                    };
                ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td class="fw-semibold"><?= htmlspecialchars($d['nom']) ?></td>
                    <td class="text-end text-primary fw-bold">
                        <?= number_format($d['prix'], 0, ',', ' ') ?> FCFA
                    </td>
                    <td class="text-end text-muted">
                        <?= number_format((int)round($d['prix'] * 0.70), 0, ',', ' ') ?> FCFA
                    </td>
                    <td class="text-center">
                        <span class="badge <?= $badgeClass ?>"><?= $badgeLabel ?></span>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>

            <!-- Boutons action -->
            <div class="mt-4 d-flex gap-3">
                <a href="admin/produits.php" class="btn btn-primary">
                    <i class="bi bi-box-seam me-1"></i>Voir les produits dans l'admin
                </a>
                <a href="admin/stock.php" class="btn btn-outline-success">
                    <i class="bi bi-archive me-1"></i>Faire les entrees de stock
                </a>
                <a href="vendeur/caisse.php" class="btn btn-outline-secondary">
                    <i class="bi bi-cart3 me-1"></i>Interface caisse
                </a>
            </div>

            <div class="alert alert-danger mt-3">
                <i class="bi bi-shield-exclamation me-2"></i>
                <strong>IMPORTANT :</strong> Supprimez ce fichier apres utilisation !<br>
                <code>C:/xampp/htdocs/caisse_boutique/import_produits.php</code>
            </div>

        </div>
    </div>
</div>
</body>
</html>
