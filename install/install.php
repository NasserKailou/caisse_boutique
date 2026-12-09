<?php
/**
 * Installation de la Caisse Alimentation (ligne de commande uniquement).
 *
 *   php install/install.php               installe (refuse si la base contient déjà des tables)
 *   php install/install.php --reset       SUPPRIME et recrée toutes les tables
 *   php install/install.php --sans-demo   n'ajoute pas l'historique de ventes de démonstration
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Installation possible uniquement en ligne de commande.');
}

require_once __DIR__ . '/../config/database.php';

$reset    = in_array('--reset', $argv, true);
$sansDemo = in_array('--sans-demo', $argv, true);

function ok(string $m): void { echo "  \u{2713} $m\n"; }

echo "\n== Caisse Alimentation — installation ==\n";

// 1. Base de données
$srv = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$srv->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
ok('Base « ' . DB_NAME . ' » disponible');

$nb = (int) $srv->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $srv->quote(DB_NAME))->fetchColumn();
if ($nb > 0 && !$reset) {
    fwrite(STDERR, "\n  La base contient déjà $nb table(s). Relancez avec --reset pour TOUT effacer et réinstaller.\n\n");
    exit(1);
}

// 2. Schéma
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ventes.php';
$db  = getDB();
$sql = file_get_contents(__DIR__ . '/../sql/alimentation_schema.sql');
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
foreach (array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $sql)))) as $req) {
    $db->exec($req);
}
ok('Schéma créé (' . count($db->query('SHOW TABLES')->fetchAll()) . ' tables)');

// 3. Paramètres
$secret = bin2hex(random_bytes(32));
$jeton  = bin2hex(random_bytes(24));
$nif    = '1234567/A';                  // NIF FICTIF de démonstration
$nim    = 'SIM' . str_pad((string) random_int(1, 9999999), 7, '0', STR_PAD_LEFT);
$params = [
    'boutique_nom'      => 'Alimentation Le Bon Panier',
    'boutique_adresse'  => 'Quartier Plateau, Niamey — Niger',
    'boutique_tel'      => '+227 20 00 00 00',
    'boutique_email'    => 'contact@bonpanier.example',
    'nif'               => $nif,
    'rccm'              => 'NE-NIM-2026-B-0000',
    'devise'            => 'FCFA',
    'logo'              => '',
    'ticket_entete'     => 'Bienvenue !',
    'ticket_pied'       => 'Merci de votre visite — à bientôt !',
    'ticket_auto_print' => '0',
    'stock_negatif'     => '1',
    'couleur_principale'=> '#047857',
    'boutique_slogan'   => 'Votre épicerie de quartier',
    'operateurs_mm'     => 'Airtel Money,Moov Money,Zamani Cash',
    'ean_poids_prefixes'=> '20,21,22,23,24,25,26,27,28,29',
    'url_publique'      => '',
    'dgi_mode'          => 'local',
    'dgi_url'           => 'http://localhost:8085/caisse_boutique/dgi_simulateur/api.php',
    'dgi_jeton'         => $jeton,
    'dgi_timeout'       => '10',
    'dgi_sim_secret'    => $secret,
    'dgi_sim_latence_ms'=> '300',
    'dgi_sim_taux_echec'=> '0',
    'dgi_sim_hors_ligne'=> '0',
];
$st = $db->prepare('INSERT INTO parametres (cle, valeur) VALUES (:c, :v)');
foreach ($params as $c => $v) $st->execute([':c' => $c, ':v' => $v]);
parametres(true);
ok('Paramètres par défaut enregistrés');

// 4. Groupes de taxe (à aligner sur la nomenclature officielle de la DGI)
$db->exec("INSERT INTO groupes_taxe (code, libelle, taux) VALUES
    ('A', 'Exonéré (produits de première nécessité)', 0),
    ('B', 'TVA taux normal', 19),
    ('C', 'TVA taux réduit', 10)");
ok('Groupes de taxe A (0 %), B (19 %), C (10 %)');

// 5. Appareil (module) enregistré auprès du simulateur DGI
$db->prepare('INSERT INTO dgi_sim_appareils (nim, nif, raison_sociale, token_hash) VALUES (:n, :nif, :r, :h)')
   ->execute([':n' => $nim, ':nif' => $nif, ':r' => $params['boutique_nom'], ':h' => hash('sha256', $jeton)]);
ok("Module DGI simulé : NIM $nim");

// 6. Comptes de test
$comptes = [
    ['Admin',   'Système', 'admin',    'Admin@2026',  null,   'admin'],
    ['Moussa',  'Aïcha',   'aicha',    'Caisse@2026', '1234', 'vendeur'],
    ['Issoufou','Ibrahim', 'ibrahim',  'Caisse@2026', '5678', 'vendeur'],
];
$st = $db->prepare('INSERT INTO utilisateurs (nom, prenom, username, password, pin, role) VALUES (?, ?, ?, ?, ?, ?)');
foreach ($comptes as [$nom, $prenom, $login, $mdp, $pin, $role]) {
    $st->execute([$nom, $prenom, $login, password_hash($mdp, PASSWORD_DEFAULT), $pin ? password_hash($pin, PASSWORD_DEFAULT) : null, $role]);
}
ok('Comptes de test : admin / aicha / ibrahim');

// 7. Catégories & produits (codes-barres FICTIFS mais valides EAN-13)
$cats = [
    'Épicerie'          => '#b45309', 'Boissons'        => '#0369a1', 'Produits laitiers' => '#7c3aed',
    'Fruits & légumes'  => '#15803d', 'Boucherie'       => '#b91c1c', 'Boulangerie'       => '#a16207',
    'Hygiène & entretien'=> '#0f766e', 'Bébé'           => '#db2777',
];
$catId = [];
$st = $db->prepare('INSERT INTO categories (nom, couleur) VALUES (?, ?)');
foreach ($cats as $n => $c) { $st->execute([$n, $c]); $catId[$n] = (int) $db->lastInsertId(); }

function ean13(string $douze): string
{
    $s = 0;
    foreach (str_split($douze) as $i => $d) $s += (int) $d * ($i % 2 ? 3 : 1);
    return $douze . ((10 - $s % 10) % 10);
}

// [nom, catégorie, taxe, prix achat, prix vente, unité, au poids, PLU, stock, alerte, touche rapide]
$produits = [
    ['Riz parfumé 5 kg',            'Épicerie', 'A', 3800, 4500, 'piece', 0, null, 40, 8, 0],
    ['Riz brisé 25 kg',             'Épicerie', 'A', 15500, 17500, 'piece', 0, null, 20, 4, 0],
    ['Sucre en poudre 1 kg',        'Épicerie', 'A', 550, 650, 'piece', 0, null, 80, 15, 0],
    ['Sucre en morceaux 1 kg',      'Épicerie', 'A', 700, 850, 'piece', 0, null, 35, 8, 0],
    ['Huile végétale 1 L',          'Épicerie', 'A', 1050, 1250, 'piece', 0, null, 60, 12, 0],
    ['Huile végétale 5 L',          'Épicerie', 'A', 5000, 5800, 'piece', 0, null, 18, 4, 0],
    ['Farine de blé 1 kg',          'Épicerie', 'A', 450, 550, 'piece', 0, null, 50, 10, 0],
    ['Pâtes spaghetti 500 g',       'Épicerie', 'B', 300, 400, 'piece', 0, null, 90, 20, 0],
    ['Macaroni 500 g',              'Épicerie', 'B', 300, 400, 'piece', 0, null, 70, 15, 0],
    ['Concentré de tomate 400 g',   'Épicerie', 'B', 450, 600, 'piece', 0, null, 65, 12, 0],
    ['Bouillon cube (boîte 100)',   'Épicerie', 'B', 1700, 2100, 'piece', 0, null, 30, 6, 0],
    ['Sel iodé 1 kg',               'Épicerie', 'A', 150, 250, 'piece', 0, null, 75, 15, 0],
    ['Café soluble 200 g',          'Épicerie', 'B', 2300, 2900, 'piece', 0, null, 22, 5, 0],
    ['Thé vert 250 g',              'Épicerie', 'B', 900, 1200, 'piece', 0, null, 40, 8, 0],
    ['Lait en poudre 400 g',        'Produits laitiers', 'C', 1900, 2300, 'piece', 0, null, 35, 8, 0],
    ['Lait concentré sucré 397 g',  'Produits laitiers', 'C', 550, 700, 'piece', 0, null, 60, 12, 0],
    ['Yaourt nature 125 g',         'Produits laitiers', 'B', 200, 300, 'piece', 0, null, 48, 12, 0],
    ['Beurre doux 250 g',           'Produits laitiers', 'B', 1300, 1650, 'piece', 0, null, 20, 5, 0],
    ['Eau minérale 1,5 L',          'Boissons', 'B', 250, 350, 'piece', 0, null, 120, 24, 1],
    ['Eau minérale 0,5 L',          'Boissons', 'B', 120, 200, 'piece', 0, null, 150, 30, 0],
    ['Soda cola 33 cl',             'Boissons', 'B', 300, 450, 'piece', 0, null, 96, 24, 0],
    ['Jus de bissap 1 L',           'Boissons', 'B', 600, 850, 'piece', 0, null, 30, 6, 0],
    ['Jus d\'orange 1 L',           'Boissons', 'B', 900, 1200, 'piece', 0, null, 24, 6, 0],
    ['Pain baguette',               'Boulangerie', 'A', 125, 150, 'piece', 0, null, 100, 20, 1],
    ['Pain de mie',                 'Boulangerie', 'B', 600, 800, 'piece', 0, null, 25, 5, 0],
    ['Œufs (plateau de 30)',        'Produits laitiers', 'A', 2600, 3000, 'piece', 0, null, 15, 3, 1],
    ['Savon de ménage 400 g',       'Hygiène & entretien', 'B', 250, 350, 'piece', 0, null, 80, 15, 0],
    ['Lessive en poudre 1 kg',      'Hygiène & entretien', 'B', 950, 1250, 'piece', 0, null, 40, 8, 0],
    ['Dentifrice 75 ml',            'Hygiène & entretien', 'B', 500, 700, 'piece', 0, null, 45, 10, 0],
    ['Papier toilette (4 rouleaux)','Hygiène & entretien', 'B', 700, 950, 'piece', 0, null, 30, 6, 0],
    ['Eau de javel 1 L',            'Hygiène & entretien', 'B', 400, 550, 'piece', 0, null, 35, 8, 0],
    ['Couches bébé T3 (paquet 30)', 'Bébé', 'B', 4200, 5000, 'piece', 0, null, 12, 3, 0],
    ['Lait infantile 1er âge 400 g','Bébé', 'A', 3600, 4200, 'piece', 0, null, 10, 3, 0],
    // Articles au poids (code balance EAN-13 « 2x PLU poids »)
    ['Tomates fraîches (kg)',       'Fruits & légumes', 'A', 500, 800, 'kg', 1, '00101', 25, 5, 1],
    ['Oignons (kg)',                'Fruits & légumes', 'A', 350, 500, 'kg', 1, '00102', 40, 8, 1],
    ['Pommes de terre (kg)',        'Fruits & légumes', 'A', 450, 650, 'kg', 1, '00103', 30, 6, 1],
    ['Bananes (kg)',                'Fruits & légumes', 'A', 500, 750, 'kg', 1, '00104', 20, 4, 1],
    ['Viande de bœuf (kg)',         'Boucherie', 'A', 2800, 3500, 'kg', 1, '00201', 15, 3, 1],
    ['Poulet entier (kg)',          'Boucherie', 'A', 2200, 2800, 'kg', 1, '00202', 12, 3, 0],
];
$st = $db->prepare('INSERT INTO produits (code_barre, code_plu, nom, categorie_id, groupe_taxe, prix_achat, prix_vente, unite,
                      vendu_au_poids, stock, stock_alerte, touche_rapide) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$adminId = 1;
foreach ($produits as $i => [$nom, $cat, $tx, $pa, $pv, $u, $poids, $plu, $stock, $alerte, $rapide]) {
    $code = $poids ? null : ean13('6190000' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT));
    $st->execute([$code, $plu, $nom, $catId[$cat], $tx, $pa, $pv, $u, $poids, 0, $alerte, $rapide]);
    mouvement_stock((int) $db->lastInsertId(), 'inventaire', (float) $stock, 'INIT', 'Stock initial', $adminId);
}
ok(count($produits) . ' produits et stock initial');

// 8. Historique de démonstration (ventes réparties sur 14 jours, certifiées par le simulateur)
if (!$sansDemo) {
    param_definir('dgi_sim_latence_ms', '0');
    $ids = $db->query('SELECT id, unite FROM produits')->fetchAll();
    $nbVentes = 0;
    for ($j = 13; $j >= 0; $j--) {
        $parJour = random_int(4, 9);
        for ($k = 0; $k < $parJour; $k++) {
            $panier = [];
            foreach ((array) array_rand($ids, random_int(1, 5)) as $idx) {
                $p = $ids[$idx];
                $panier[] = ['id' => $p['id'], 'quantite' => $p['unite'] === 'piece' ? random_int(1, 3) : random_int(250, 2500) / 1000];
            }
            $modes = ['especes', 'especes', 'especes', 'mobile_money', 'carte'];
            $mode  = $modes[array_rand($modes)];
            try {
                $id = enregistrer_vente($panier, ['mode' => $mode, 'montant_recu' => 100000, 'operateur' => 'Airtel Money'], [], random_int(2, 3));
                certifier_vente($id);
                $quand = date('Y-m-d H:i:s', strtotime("-$j days") - random_int(0, 8 * 3600));
                if ($quand > date('Y-m-d H:i:s')) $quand = date('Y-m-d H:i:s');
                $db->prepare('UPDATE ventes SET created_at = :d, montant_recu = total_ttc, monnaie_rendue = 0 WHERE id = :id')
                   ->execute([':d' => $quand, ':id' => $id]);
                $nbVentes++;
            } catch (Throwable $t) {
                echo "  ! vente démo ignorée : {$t->getMessage()}\n";
            }
        }
    }
    param_definir('dgi_sim_latence_ms', '300');
    ok("$nbVentes ventes de démonstration certifiées");
}

echo "\nInstallation terminée.\n";
echo "  Ouvrir : http://localhost/caisse_boutique/\n";
echo "  Admin   : admin / Admin@2026\n";
echo "  Caisse  : aicha (PIN 1234) · ibrahim (PIN 5678) — mot de passe Caisse@2026\n\n";
