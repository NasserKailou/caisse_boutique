<?php
/**
 * Installation de kobi-Soft (Kobi MultiServices), caisse certifiée multi-modules (ligne de commande uniquement).
 * Modules : Alimentation · Pharmacie · Clinique / cabinet médical · Files d'attente.
 *
 *   php install/install.php               installe (refuse si la base contient déjà des tables)
 *   php install/install.php --reset       SUPPRIME et recrée toutes les tables
 *   php install/install.php --sans-demo   n'ajoute pas l'historique de démonstration
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Installation possible uniquement en ligne de commande.');
}

require_once __DIR__ . '/../config/database.php';

$reset    = in_array('--reset', $argv, true);
$sansDemo = in_array('--sans-demo', $argv, true);

function ok(string $m): void { echo "  \u{2713} $m\n"; }
function ko(string $m): void { echo "  ! $m\n"; }

echo "\n== kobi-Soft — installation ==\n";

// 1. Base de données ----------------------------------------------------------
$srv = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$srv->exec('CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
ok('Base « ' . DB_NAME . ' » disponible');

$nb = (int) $srv->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = " . $srv->quote(DB_NAME))->fetchColumn();
if ($nb > 0 && !$reset) {
    fwrite(STDERR, "\n  La base contient déjà $nb table(s). Relancez avec --reset pour TOUT effacer et réinstaller.\n\n");
    exit(1);
}

// 2. Schéma ------------------------------------------------------------------
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ventes.php';
require_once __DIR__ . '/../includes/pharmacie.php';
require_once __DIR__ . '/../includes/clinique.php';
require_once __DIR__ . '/../includes/file_attente.php';
$db  = getDB();
if ($reset) {
    $db->exec('SET FOREIGN_KEY_CHECKS = 0');
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) $db->exec("DROP TABLE `$t`");
    $db->exec('SET FOREIGN_KEY_CHECKS = 1');
}
$sql = file_get_contents(__DIR__ . '/../sql/schema.sql');
$sql = preg_replace('/^\s*--.*$/m', '', $sql);
foreach (array_filter(array_map('trim', explode(";\n", str_replace("\r\n", "\n", $sql)))) as $req) {
    $db->exec($req);
}
ok('Schéma créé (' . count($db->query('SHOW TABLES')->fetchAll()) . ' tables)');

// 3. Paramètres --------------------------------------------------------------
$nif     = '1234567/A';                     // NIF FICTIF de démonstration
$jetonSim = bin2hex(random_bytes(24));
$nimEmcf = 'SIM' . str_pad((string) random_int(1, 9999999), 7, '0', STR_PAD_LEFT);
$isfMcf  = 'ISF' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
$nimMcf  = 'SIMU' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);
$params = [
    // Établissement
    'boutique_nom'       => 'Centre Santé & Commerce Démo',
    'boutique_adresse'   => 'Quartier Plateau, Niamey — Niger',
    'boutique_tel'       => '+227 20 00 00 00',
    'boutique_email'     => 'contact@demo.example',
    'boutique_slogan'    => 'Alimentation · Pharmacie · Clinique',
    'nif'                => $nif,
    'rccm'               => 'NE-NIM-2026-B-0000',
    'devise'             => 'FCFA',
    'logo'               => '',
    'couleur_principale' => '#047857',
    'modules_actifs'     => 'alimentation,pharmacie,clinique,facturation',
    // Factures clients (A4)
    'facture_conditions' => 'Paiement à réception de facture, par virement, chèque ou espèces.',
    'facture_pied'       => 'Banque Démo — compte n° NE000 00000 0000000000 00 · RCCM NE-NIM-2026-B-0000 · NIF 1234567/A',
    // Tickets
    'ticket_entete'      => 'Bienvenue !',
    'ticket_pied'        => 'Merci de votre visite — à bientôt !',
    'ticket_auto_print'  => '0',
    // Alimentation
    'stock_negatif'      => '1',
    'operateurs_mm'      => 'Airtel Money,Moov Money,Zamani Cash',
    'ean_poids_prefixes' => '20,21,22,23,24,25,26,27,28,29',
    // Pharmacie / clinique
    'pharma_alerte_jours'         => '90',
    'clinique_medecin_obligatoire'=> '1',
    'clinique_mention_recu'       => 'Conservez ce reçu : il est exigé pour les résultats.',
    'pharma_client_defaut'        => 'Client 1',   // client des ventes au comptoir sans nom
    'pharma_ordonnance_bloquante' => '0',          // 0 = avertir seulement (la vente passe, tracée au journal)
    'annulation_caissier'         => '1',          // les caissiers peuvent annuler une facture (avoir certifié)
    'url_publique'       => '',
    // Certification
    'certif_environnement' => 'TEST',          // TEST | PRODUCTION
    'certif_canal'       => 'emcf_sim',        // mcf | emcf | mcf_sim | emcf_sim
    'dgi_url'            => '',                // API e-MCF officielle (fournie par la DGI)
    'dgi_jeton'          => '',
    'dgi_timeout'        => '10',
    'dgi_sim_jeton'      => $jetonSim,
    'dgi_sim_secret'     => bin2hex(random_bytes(32)),
    'dgi_sim_latence_ms' => '300',
    'dgi_sim_taux_echec' => '0',
    'dgi_sim_hors_ligne' => '0',
    'mcf_isf'            => $isfMcf,
    'mcf_nim'            => $nimMcf,
    'mcf_dossier'        => '',                // vide = dossier « mcf » de l'application
    'mcf_delai_s'        => '15',
    'mcf_charset'        => 'Windows-1252',
    'mcf_sim_hors_ligne' => '0',
];
$st = $db->prepare('INSERT INTO parametres (cle, valeur) VALUES (:c, :v)');
foreach ($params as $c => $v) $st->execute([':c' => $c, ':v' => $v]);
parametres(true);
ok('Paramètres par défaut enregistrés (environnement TEST, canal e-MCF simulé)');

// 4. Groupes de taxe : nomenclature DGI Niger (codes A à J du MCF) -----------
$db->exec("INSERT INTO groupes_taxe (code, libelle, taux) VALUES
    ('A', 'Exonéré', 0),
    ('B', 'TVA taxable 1 (19 %)', 19),
    ('C', 'TVA taxable 2 (10 %)', 10),
    ('D', 'TVA taxable 3 (5 %)', 5),
    ('E', 'Taxable TVA 0 %', 0),
    ('F', 'Exportation de produits taxables', 0),
    ('G', 'TVA régime dérogatoire', 0),
    ('H', 'Régime fiscal IS (impôt synthétique)', 0),
    ('I', 'Consignation d\'emballage', 0),
    ('J', 'Dépôts', 0),
    ('K', 'Débours', 0)");
ok('Groupes de taxe A à K (nomenclature SFE / MCF Niger)');

// 5. Appareils de certification simulés --------------------------------------
$st = $db->prepare('INSERT INTO dgi_sim_appareils (nim, type, isf, nif, raison_sociale, token_hash) VALUES (?, ?, ?, ?, ?, ?)');
$st->execute([$nimEmcf, 'emcf', null, $nif, $params['boutique_nom'], hash('sha256', $jetonSim)]);
$st->execute([$nimMcf, 'mcf', $isfMcf, $nif, $params['boutique_nom'], hash('sha256', bin2hex(random_bytes(16)))]);
ok("e-MCF simulé : NIM $nimEmcf · MCF simulé : ISF $isfMcf / NIM $nimMcf");
$dossierMcf = mcf_dossier();
if (!is_dir($dossierMcf)) @mkdir($dossierMcf, 0775, true);
ok("Dossier d'échange MCF : $dossierMcf");

// 6. Comptes de test (un par rôle) et personnel soignant ---------------------
// [nom, prénom, identifiant, mot de passe, PIN, rôle, guichet, fonction personnel, spécialité]
$comptes = [
    ['MultiServices', 'Kobi', 'kobi',    'Kobi@2026',   null,   'superadmin', null,        null,         null],
    ['Admin',    'Système',  'admin',    'Admin@2026',  null,   'admin',      null,        null,         null],
    ['Moussa',   'Aïcha',    'aicha',    'Caisse@2026', '1234', 'caissier',   'Caisse 1',  null,         null],
    ['Issoufou', 'Ibrahim',  'ibrahim',  'Caisse@2026', '5678', 'caissier',   'Caisse 2',  null,         null],
    ['Adamou',   'Salamatou','salamatou','Caisse@2026', '1470', 'caissier',   'Caisse pharmacie', null,  null],
    ['Ali',      'Boubacar', 'boubacar', 'Caisse@2026', '3690', 'vendeur',    'Comptoir 2', null,        null],
    ['Hamani',   'Fatima',   'fatima',   'Caisse@2026', '2468', 'pharmacien', 'Comptoir 1','pharmacien', null],
    ['Sani',     'Mariama',  'mariama',  'Caisse@2026', '1357', 'accueil',    'Accueil',   'administratif', null],
    ['Abdou',    'Moussa',   'drabdou',  'Caisse@2026', '9999', 'medecin',    'Bureau 1',  'medecin',    'Médecine générale'],
    ['Garba',    'Zeinabou', 'drgarba',  'Caisse@2026', '8888', 'medecin',    'Bureau 2',  'medecin',    'Pédiatrie'],
    ['Idrissa',  'Hawa',     'hawa',     'Caisse@2026', '4444', 'infirmier',  'Soins',     'infirmier',  null],
    ['Oumarou',  'Oumar',    'oumar',    'Caisse@2026', '7777', 'laborantin', 'Labo',      'laborantin', 'Biologie médicale'],
];
$stU = $db->prepare('INSERT INTO utilisateurs (nom, prenom, username, password, pin, role, guichet) VALUES (?, ?, ?, ?, ?, ?, ?)');
$stP = $db->prepare('INSERT INTO personnel (nom, prenom, fonction, specialite, telephone, utilisateur_id) VALUES (?, ?, ?, ?, ?, ?)');
$uid = [];
$medecins = [];
foreach ($comptes as [$nom, $prenom, $login, $mdp, $pin, $role, $guichet, $fonction, $spec]) {
    $stU->execute([$nom, $prenom, $login, password_hash($mdp, PASSWORD_DEFAULT), $pin ? password_hash($pin, PASSWORD_DEFAULT) : null, $role, $guichet]);
    $uid[$login] = (int) $db->lastInsertId();
    if ($fonction) {
        $stP->execute([$nom, $prenom, $fonction, $spec, '+227 90 00 00 ' . str_pad((string) count($uid), 2, '0', STR_PAD_LEFT), $uid[$login]]);
        if ($fonction === 'medecin') $medecins[] = (int) $db->lastInsertId();
    }
}
$stP->execute(['Boubacar', 'Amina', 'sage_femme', 'Santé maternelle', null, null]);
ok(count($comptes) . ' comptes (éditeur, admin, vendeurs, pharmacien, accueil, médecins, infirmier, laborantin)');
$adminId = $uid['admin'];

// 7. Alimentation : catégories & produits (codes-barres FICTIFS valides EAN-13)
function ean13(string $douze): string
{
    $s = 0;
    foreach (str_split($douze) as $i => $d) $s += (int) $d * ($i % 2 ? 3 : 1);
    return $douze . ((10 - $s % 10) % 10);
}
$cats = [
    'Épicerie'          => '#b45309', 'Boissons'        => '#0369a1', 'Produits laitiers' => '#7c3aed',
    'Fruits & légumes'  => '#15803d', 'Boucherie'       => '#b91c1c', 'Boulangerie'       => '#a16207',
    'Hygiène & entretien'=> '#0f766e', 'Bébé'           => '#db2777',
];
$catId = [];
$stC = $db->prepare('INSERT INTO categories (module, nom, couleur) VALUES (?, ?, ?)');
foreach ($cats as $n => $c) { $stC->execute(['alimentation', $n, $c]); $catId[$n] = (int) $db->lastInsertId(); }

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
$st = $db->prepare("INSERT INTO produits (module, code_barre, code_plu, nom, categorie_id, groupe_taxe, prix_achat, prix_vente, unite,
                      vendu_au_poids, stock, stock_alerte, touche_rapide) VALUES ('alimentation', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
foreach ($produits as $i => [$nom, $cat, $tx, $pa, $pv, $u, $poids, $plu, $stock, $alerte, $rapide]) {
    $code = $poids ? null : ean13('6190000' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT));
    $st->execute([$code, $plu, $nom, $catId[$cat], $tx, $pa, $pv, $u, $poids, 0, $alerte, $rapide]);
    mouvement_stock((int) $db->lastInsertId(), 'inventaire', (float) $stock, 'INIT', 'Stock initial', $adminId);
}
ok(count($produits) . ' produits d\'alimentation et stock initial');

// 8. Pharmacie : fournisseurs, catégories, médicaments, réception par lots ----
$stF = $db->prepare('INSERT INTO fournisseurs (nom, telephone, adresse) VALUES (?, ?, ?)');
$stF->execute(['Grossiste Pharma Sahel (démo)', '+227 20 11 11 11', 'Zone industrielle, Niamey']);
$fourn1 = (int) $db->lastInsertId();
$stF->execute(['Dépôt Médical du Fleuve (démo)', '+227 20 22 22 22', 'Boulevard de la Liberté, Niamey']);
$fourn2 = (int) $db->lastInsertId();

$catsPh = ['Antalgiques' => '#dc2626', 'Antibiotiques' => '#2563eb', 'Antipaludéens' => '#16a34a', 'Gastro-entérologie' => '#ca8a04',
           'Vitamines & fortifiants' => '#ea580c', 'Parapharmacie' => '#0d9488', 'Matériel médical' => '#64748b'];
$catPh = [];
foreach ($catsPh as $n => $c) { $stC->execute(['pharmacie', $n, $c]); $catPh[$n] = (int) $db->lastInsertId(); }

// [nom, dci, forme, dosage, conditionnement, liste, ordonnance, catégorie, taxe, prix achat, prix vente, alerte, lot]
$meds = [
    ['Paracétamol',          'Paracétamol',              'Comprimé',   '500 mg',  'Boîte de 20',     'libre',   0, 'Antalgiques',            'A', 250,  400,  30, 1],
    ['Paracétamol sirop',    'Paracétamol',              'Sirop',      '120 mg/5 ml', 'Flacon 100 ml', 'libre', 0, 'Antalgiques',            'A', 600,  900,  10, 1],
    ['Ibuprofène',           'Ibuprofène',               'Comprimé',   '400 mg',  'Boîte de 30',     'libre',   0, 'Antalgiques',            'A', 700,  1100, 15, 1],
    ['Tramadol',             'Tramadol',                 'Gélule',     '50 mg',   'Boîte de 20',     'liste_I', 1, 'Antalgiques',            'A', 1500, 2400, 5,  1],
    ['Amoxicilline',         'Amoxicilline',             'Gélule',     '500 mg',  'Boîte de 12',     'liste_I', 1, 'Antibiotiques',          'A', 900,  1500, 20, 1],
    ['Amoxicilline sirop',   'Amoxicilline',             'Poudre pour suspension', '250 mg/5 ml', 'Flacon 60 ml', 'liste_I', 1, 'Antibiotiques', 'A', 1100, 1800, 10, 1],
    ['Ciprofloxacine',       'Ciprofloxacine',           'Comprimé',   '500 mg',  'Boîte de 10',     'liste_I', 1, 'Antibiotiques',          'A', 1200, 2000, 10, 1],
    ['Métronidazole',        'Métronidazole',            'Comprimé',   '250 mg',  'Boîte de 20',     'liste_I', 1, 'Antibiotiques',          'A', 500,  850,  15, 1],
    ['Artéméther-Luméfantrine', 'Artéméther + Luméfantrine', 'Comprimé', '20/120 mg', 'Boîte de 24', 'libre',   0, 'Antipaludéens',          'A', 1800, 2800, 20, 1],
    ['Artésunate injectable','Artésunate',               'Injectable', '60 mg',   'Flacon + solvant','liste_I', 1, 'Antipaludéens',          'A', 2500, 3800, 10, 1],
    ['Quinine',              'Quinine',                  'Comprimé',   '300 mg',  'Boîte de 20',     'liste_I', 1, 'Antipaludéens',          'A', 1300, 2100, 8,  1],
    ['Oméprazole',           'Oméprazole',               'Gélule',     '20 mg',   'Boîte de 14',     'liste_II',0, 'Gastro-entérologie',     'A', 800,  1300, 10, 1],
    ['Sels de réhydratation orale', 'SRO',               'Poudre',     '20,5 g',  'Sachet',          'libre',   0, 'Gastro-entérologie',     'A', 100,  200,  50, 1],
    ['Zinc',                 'Sulfate de zinc',          'Comprimé dispersible', '20 mg', 'Boîte de 10', 'libre', 0, 'Gastro-entérologie',     'A', 300,  500,  20, 1],
    ['Vitamine C',           'Acide ascorbique',         'Comprimé effervescent', '1 g', 'Tube de 10', 'libre',  0, 'Vitamines & fortifiants','B', 800,  1300, 10, 1],
    ['Fer + Acide folique',  'Fer + acide folique',      'Comprimé',   '60/0,4 mg','Boîte de 30',    'libre',   0, 'Vitamines & fortifiants','A', 400,  700,  15, 1],
    ['Gel hydroalcoolique',  null,                       'Gel',        null,      'Flacon 100 ml',   'libre',   0, 'Parapharmacie',          'B', 600,  1000, 10, 0],
    ['Crème hydratante',     null,                       'Crème',      null,      'Tube 50 ml',      'libre',   0, 'Parapharmacie',          'B', 1500, 2500, 5,  0],
    ['Moustiquaire imprégnée', null,                     null,         null,      '2 places',        'libre',   0, 'Parapharmacie',          'A', 2500, 3500, 5,  0],
    ['Seringue 5 ml',        null,                       null,         null,      'Unité',           'libre',   0, 'Matériel médical',       'A', 50,   100,  100,0],
    ['Compresses stériles',  null,                       null,         null,      'Boîte de 10',     'libre',   0, 'Matériel médical',       'A', 300,  500,  20, 0],
    ['Thermomètre digital',  null,                       null,         null,      'Unité',           'libre',   0, 'Matériel médical',       'B', 1800, 3000, 3,  0],
];
$st = $db->prepare("INSERT INTO produits (module, code_barre, nom, categorie_id, groupe_taxe, prix_achat, prix_vente, unite, stock, stock_alerte,
                      touche_rapide, dci, forme, dosage, conditionnement, laboratoire, liste, ordonnance_requise, gere_par_lot)
                    VALUES ('pharmacie', ?, ?, ?, ?, ?, ?, 'piece', 0, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
$medId = [];
$reception1 = $reception2 = [];
foreach ($meds as $i => [$nom, $dci, $forme, $dosage, $cond, $liste, $ord, $cat, $tx, $pa, $pv, $alerte, $lot]) {
    $code = ean13('6191000' . str_pad((string) ($i + 1), 5, '0', STR_PAD_LEFT));
    $st->execute([$code, $nom, $catPh[$cat], $tx, $pa, $pv, $alerte, $i < 4 ? 1 : 0, $dci, $forme, $dosage, $cond,
                  'Laboratoire démo', $liste, $ord, $lot]);
    $id = (int) $db->lastInsertId();
    $medId[$nom] = $id;
    // Deux lots par médicament : un proche de la péremption (FEFO), un lointain
    $reception1[] = ['produit_id' => $id, 'numero_lot' => $lot ? 'A' . random_int(10000, 99999) : '', 'quantite' => random_int(10, 30),
                     'date_peremption' => date('Y-m-d', strtotime('+' . random_int(45, 120) . ' days')), 'prix_achat' => $pa];
    $reception2[] = ['produit_id' => $id, 'numero_lot' => $lot ? 'B' . random_int(10000, 99999) : '', 'quantite' => random_int(30, 80),
                     'date_peremption' => date('Y-m-d', strtotime('+' . random_int(400, 900) . ' days')), 'prix_achat' => $pa];
}
creer_reception($fourn1, 'BL-2026-1101', $reception1, 'Réception de démonstration', $uid['fatima']);
creer_reception($fourn2, 'FAC-88421', $reception2, 'Réception de démonstration', $uid['fatima']);
// Un lot déjà périmé (à retirer depuis « Péremptions »)
$db->prepare('INSERT INTO lots (produit_id, numero_lot, date_peremption, quantite, quantite_initiale, prix_achat) VALUES (?, ?, ?, 6, 6, 500)')
   ->execute([$medId['Métronidazole'], 'P-EXPIRE', date('Y-m-d', strtotime('-10 days'))]);
mouvement_stock($medId['Métronidazole'], 'entree', 6, 'INIT', 'Lot périmé (démo)', $adminId, (int) $db->lastInsertId());
ok(count($meds) . ' produits de pharmacie, 2 réceptions par lots, 1 lot périmé');

// 9. Partenaires (assurances / tiers payant) — noms FICTIFS --------------------
$stPa = $db->prepare('INSERT INTO partenaires (nom, type, taux_couverture, telephone) VALUES (?, ?, ?, ?)');
$partenaires = [];
foreach ([['Sahel Assurances (démo)', 'assurance', 80], ['Mutuelle Solidarité Santé (démo)', 'mutuelle', 70],
          ['Société Minière Démo', 'entreprise', 100], ['Prise en charge État (démo)', 'etat', 100]] as [$n, $t, $tx]) {
    $stPa->execute([$n, $t, $tx, '+227 20 33 33 33']);
    $partenaires[] = (int) $db->lastInsertId();
}
ok(count($partenaires) . ' partenaires de tiers payant');

// 10. Actes médicaux (tarif normal / tarif conventionné) ---------------------
// [type, code, libellé, catégorie, prix, prix assuré]
$actes = [
    ['consultation', 'CG',   'Consultation générale',          'Consultation', 3000,  2500],
    ['consultation', 'CS',   'Consultation spécialisée',       'Consultation', 7500,  6000],
    ['consultation', 'CP',   'Consultation pédiatrique',       'Consultation', 3000,  2500],
    ['consultation', 'CPN',  'Consultation prénatale',         'Consultation', 2000,  2000],
    ['consultation', 'URG',  'Consultation d\'urgence',        'Consultation', 5000,  4000],
    ['examen', 'NFS',  'Numération formule sanguine (NFS)',    'Laboratoire', 4000,  3500],
    ['examen', 'GE',   'Goutte épaisse (paludisme)',           'Laboratoire', 1500,  1200],
    ['examen', 'TDR',  'Test de diagnostic rapide paludisme',  'Laboratoire', 1000,  1000],
    ['examen', 'GLY',  'Glycémie à jeun',                      'Laboratoire', 1500,  1200],
    ['examen', 'CREA', 'Créatininémie',                        'Laboratoire', 3000,  2500],
    ['examen', 'WID',  'Sérodiagnostic de Widal',              'Laboratoire', 3000,  2500],
    ['examen', 'ECBU', 'ECBU',                                 'Laboratoire', 5000,  4500],
    ['examen', 'CRP',  'Protéine C réactive (CRP)',            'Laboratoire', 4000,  3500],
    ['examen', 'BHCG', 'Test de grossesse (β-HCG)',            'Laboratoire', 2000,  1500],
    ['examen', 'ECHO', 'Échographie abdominale',               'Imagerie',    15000, 12000],
    ['examen', 'RXT',  'Radiographie du thorax',               'Imagerie',    12000, 10000],
    ['soin',   'PS',   'Pansement simple',                     'Pansement',   1500,  1200],
    ['soin',   'PC',   'Pansement complexe',                   'Pansement',   3000,  2500],
    ['soin',   'INJ',  'Injection IM / IV',                    'Injection',   500,   500],
    ['soin',   'PERF', 'Pose de perfusion',                    'Injection',   3000,  2500],
    ['soin',   'SUT',  'Suture (par point)',                   'Petite chirurgie', 1000, 800],
    ['soin',   'NEB',  'Nébulisation',                         'Soins respiratoires', 2500, 2000],
];
$stA = $db->prepare('INSERT INTO actes (type, code, libelle, categorie, prix, prix_assure, groupe_taxe) VALUES (?, ?, ?, ?, ?, ?, ?)');
$acteId = [];
foreach ($actes as [$t, $c, $l, $cat, $p, $pa]) { $stA->execute([$t, $c, $l, $cat, $p, $pa, 'A']); $acteId[$c] = (int) $db->lastInsertId(); }
ok(count($actes) . ' actes (consultations, examens, soins)');

// 11. Patients (FICTIFS) -------------------------------------------------------
$patientsDemo = [
    ['nom' => 'Mahamadou', 'prenom' => 'Ali',      'sexe' => 'M', 'date_naissance' => '1985-03-14', 'telephone' => '+227 96 11 22 33', 'adresse' => 'Yantala'],
    ['nom' => 'Souley',    'prenom' => 'Rabi',     'sexe' => 'F', 'date_naissance' => '1992-07-02', 'telephone' => '+227 97 22 33 44', 'adresse' => 'Lazaret',
     'partenaire_id' => $partenaires[0], 'numero_assure' => 'SA-458812', 'structure' => 'Banque démo'],
    ['nom' => 'Harouna',   'prenom' => 'Ismaël',   'sexe' => 'M', 'age' => 6, 'telephone' => '+227 98 33 44 55', 'adresse' => 'Koira Kano'],
    ['nom' => 'Adamou',    'prenom' => 'Hadiza',   'sexe' => 'F', 'date_naissance' => '1978-11-20', 'telephone' => '+227 99 44 55 66', 'adresse' => 'Plateau',
     'partenaire_id' => $partenaires[1], 'numero_assure' => 'MSS-10234', 'structure' => 'Enseignement'],
    ['nom' => 'Kountché',  'prenom' => 'Salif',    'sexe' => 'M', 'date_naissance' => '1969-01-05', 'telephone' => '+227 90 55 66 77', 'adresse' => 'Gamkalé',
     'partenaire_id' => $partenaires[2], 'numero_assure' => 'SMD-0042', 'structure' => 'Société Minière Démo'],
    ['nom' => 'Tanko',     'prenom' => 'Balkissa', 'sexe' => 'F', 'age' => 31, 'telephone' => '+227 91 66 77 88', 'adresse' => 'Talladjé', 'groupe_sanguin' => 'O+'],
    ['nom' => 'Issa',      'prenom' => 'Abdoulaye','sexe' => 'M', 'age' => 54, 'telephone' => '+227 92 77 88 99', 'adresse' => 'Banifandou', 'allergies' => 'Pénicilline'],
    ['nom' => 'Moumouni',  'prenom' => 'Safiatou', 'sexe' => 'F', 'date_naissance' => '2019-05-30', 'telephone' => '+227 93 88 99 00', 'adresse' => 'Dar Es Salam'],
];
$patId = [];
foreach ($patientsDemo as $p) $patId[] = enregistrer_patient($p, $uid['mariama']);
ok(count($patId) . ' patients');

// 12. Files d'attente -----------------------------------------------------------
$stS = $db->prepare('INSERT INTO files_services (module, nom, prefixe, couleur, ordre) VALUES (?, ?, ?, ?, ?)');
foreach ([['pharmacie', 'Pharmacie — comptoir', 'P', '#047857', 1], ['clinique', 'Accueil clinique', 'C', '#1d4ed8', 2],
          ['clinique', 'Laboratoire — prélèvements', 'L', '#7c3aed', 3], ['clinique', 'Salle de soins', 'S', '#db2777', 4],
          ['alimentation', 'Caisse alimentation', 'A', '#b45309', 5]] as $s) $stS->execute($s);
ok('5 services de file d\'attente (P, C, L, S, A)');

// 12 bis. Factures clients : clients et articles / services (FICTIFS) --------
$stCl = $db->prepare('INSERT INTO clients (nom, contact, nif, rccm, telephone, email, adresse) VALUES (?, ?, ?, ?, ?, ?, ?)');
foreach ([
    ['Société Sahel Bâtiment (démo)', 'M. Issa Garba', '7654321/B', 'NE-NIM-2019-B-1111', '+227 20 11 22 33', 'compta@sahel-batiment.example', 'Route de Tillabéri, Niamey'],
    ['ONG Santé Pour Tous (démo)',    'Mme Rakia Ali', '2345678/C', null,                 '+227 96 44 55 66', 'admin@spt.example',             'Quartier Yantala, Niamey'],
    ['École Les Étoiles (démo)',      'Le directeur',  null,        null,                 '+227 90 77 88 99', null,                            'Quartier Lazaret, Niamey'],
] as $c) $stCl->execute($c);
$stAr = $db->prepare('INSERT INTO articles (reference, designation, unite, prix_ht, groupe_taxe) VALUES (?, ?, ?, ?, ?)');
foreach ([
    ['PREST-01', 'Livraison et installation',          'forfait', 25000, 'B'],
    ['PREST-02', 'Journée de formation du personnel',  'jour',    75000, 'B'],
    ['FOURN-01', 'Carton de 12 rames de papier A4',     'carton',  28000, 'B'],
    ['FOURN-02', 'Kit de premiers secours',             'unité',   18500, 'B'],
    ['SERV-01',  'Maintenance mensuelle',               'mois',    40000, 'B'],
] as $a) $stAr->execute($a);
ok('3 clients et 5 articles / services pour les factures clients');

// 13. Historique de démonstration ---------------------------------------------
if (!$sansDemo) {
    param_definir('dgi_sim_latence_ms', '0');
    $dater = function (int $id, int $j) use ($db): void {
        $quand = date('Y-m-d H:i:s', strtotime("-$j days") - random_int(0, 8 * 3600));
        if ($quand > date('Y-m-d H:i:s')) $quand = date('Y-m-d H:i:s');
        $db->prepare('UPDATE ventes SET created_at = :d WHERE id = :id')->execute([':d' => $quand, ':id' => $id]);
    };
    $nbVentes = 0;
    $vendre = function (callable $f, string $quoi) use (&$nbVentes) {
        try { $r = $f(); $nbVentes++; return $r; } catch (Throwable $t) { ko("$quoi ignorée : {$t->getMessage()}"); return null; }
    };

    // 13a. Alimentation : 14 jours de ventes
    $ids = $db->query("SELECT id, unite FROM produits WHERE module = 'alimentation'")->fetchAll();
    for ($j = 13; $j >= 0; $j--) {
        for ($k = 0, $n = random_int(4, 8); $k < $n; $k++) {
            $panier = [];
            foreach ((array) array_rand($ids, random_int(1, 5)) as $idx) {
                $p = $ids[$idx];
                $panier[] = ['id' => $p['id'], 'quantite' => $p['unite'] === 'piece' ? random_int(1, 3) : random_int(250, 2500) / 1000];
            }
            $mode = ['especes', 'especes', 'especes', 'mobile_money', 'carte'][random_int(0, 4)];
            $vendre(function () use ($panier, $mode, $uid, $dater, $j, $db) {
                $id = enregistrer_vente($panier, ['mode' => $mode, 'montant_recu' => 100000, 'operateur' => 'Airtel Money'], [],
                                        random_int(0, 1) ? $uid['aicha'] : $uid['ibrahim']);
                certifier_vente($id);
                $db->prepare("UPDATE ventes SET montant_recu = total_ttc, monnaie_rendue = 0 WHERE id = :id AND mode_paiement = 'especes'")
                   ->execute([':id' => $id]);
                $dater($id, $j);
            }, 'Vente alimentation');
        }
    }

    // 13b. Pharmacie : ventes libres, sur ordonnance, en tiers payant
    $libres = ['Paracétamol', 'Ibuprofène', 'Sels de réhydratation orale', 'Zinc', 'Vitamine C', 'Gel hydroalcoolique',
               'Artéméther-Luméfantrine', 'Moustiquaire imprégnée', 'Fer + Acide folique', 'Compresses stériles'];
    for ($j = 9; $j >= 0; $j--) {
        for ($k = 0, $n = random_int(3, 6); $k < $n; $k++) {
            $choix = (array) array_rand(array_flip($libres), random_int(1, 3));
            $panier = array_map(fn($nom) => ['id' => $medId[$nom], 'quantite' => random_int(1, 2)], $choix);
            $assure = random_int(0, 3) === 0;
            $vendre(function () use ($panier, $assure, $uid, $patId, $partenaires, $dater, $j, $medId) {
                $opts = ['module' => 'pharmacie'];
                if ($assure) {
                    $panier[] = ['id' => $medId['Amoxicilline'], 'quantite' => 1];
                    $opts += ['patient_id' => $patId[1], 'partenaire_id' => $partenaires[0], 'prescripteur' => 'Dr Abdou Moussa'];
                }
                $id = enregistrer_vente($panier, ['mode' => 'especes', 'montant_recu' => 50000], [], $uid['fatima'], $opts);
                certifier_vente($id);
                $dater($id, $j);
            }, 'Vente pharmacie');
        }
    }

    // 13c. Clinique : consultations, examens, soins, ordonnances
    // Les deux derniers dossiers restent « en cours » : examens et soins payés mais pas encore réalisés (laboratoire / salle de soins).
    $cash = ['mode' => 'especes', 'montant_recu' => 100000];
    $scenarios = [
        [0, 'CG',  ['GE', 'NFS'], ['INJ'],          ['Artéméther-Luméfantrine' => 1, 'Paracétamol' => 1], 'Paludisme simple'],
        [1, 'CS',  ['ECHO', 'CRP'], [],              ['Oméprazole' => 2],                                  'Gastrite'],
        [2, 'CP',  ['TDR'],        ['NEB'],          ['Paracétamol sirop' => 1, 'Amoxicilline sirop' => 1], 'Infection respiratoire'],
        [3, 'CG',  ['GLY', 'CREA'], [],              [],                                                   'Suivi diabète'],
        [4, 'CS',  ['RXT'],        ['PC'],           ['Ibuprofène' => 1],                                  'Traumatisme du genou'],
        [5, 'CPN', ['BHCG', 'NFS'], [],              ['Fer + Acide folique' => 1],                         'Grossesse 12 SA'],
        [6, 'URG', ['GE'],         ['PERF', 'INJ'],  ['Artésunate injectable' => 2],                       'Paludisme grave'],
    ];
    foreach ($scenarios as $i => [$p, $cons, $exams, $soins, $ordo, $diag]) {
        $vendre(function () use ($p, $cons, $exams, $soins, $ordo, $diag, $i, $uid, $patId, $patientsDemo, $acteId, $medecins, $medId, $cash, $db) {
            $assure = $patientsDemo[$p]['partenaire_id'] ?? null;
            $r = creer_consultation(['patient_id' => $patId[$p], 'acte_id' => $acteId[$cons], 'medecin_id' => $medecins[$i % 2],
                                     'partenaire_id' => $assure, 'motif' => $diag], $cash, $uid['mariama']);
            $cid = $r['consultation_id'];
            $db->prepare("UPDATE consultations SET statut = 'en_cours', tension = '12/8', temperature = :t, poids = 68, pouls = 82,
                            observation = 'Examen clinique réalisé (démonstration).', diagnostic = :d WHERE id = :id")
               ->execute([':t' => $i % 3 ? 37.2 : 39.1, ':d' => $diag, ':id' => $cid]);
            if ($exams) {
                ajouter_prestations($cid, 'examen', array_map(fn($c) => ['acte_id' => $acteId[$c]], $exams), $uid['drabdou']);
                facturer_prestations($cid, 'examen', $cash, $uid['mariama']);
                if ($i < 5) $db->prepare("UPDATE prestations SET realise = 1, realise_par = :u, realise_at = NOW(), resultat = 'Résultat de démonstration : normal'
                              WHERE consultation_id = :c AND type = 'examen'")->execute([':u' => $uid['oumar'], ':c' => $cid]);
            }
            if ($soins) {
                ajouter_prestations($cid, 'soin', array_map(fn($c) => ['acte_id' => $acteId[$c]], $soins), $uid['drabdou']);
                facturer_prestations($cid, 'soin', $cash, $uid['mariama']);
                if ($i < 5) $db->prepare("UPDATE prestations SET realise = 1, realise_par = :u, realise_at = NOW()
                              WHERE consultation_id = :c AND type = 'soin'")->execute([':u' => $uid['hawa'], ':c' => $cid]);
            }
            if ($ordo) {
                creer_ordonnance($cid, array_map(fn($nom, $q) => ['medicament' => $nom, 'produit_id' => $medId[$nom], 'quantite' => $q,
                                                                  'posologie' => '1 matin et soir', 'duree' => '5 jours'], array_keys($ordo), $ordo),
                                 null, $uid['drabdou']);
            }
            if ($i < 5) $db->prepare("UPDATE consultations SET statut = 'terminee' WHERE id = :id")->execute([':id' => $cid]);
        }, 'Consultation');
    }
    // Ordonnance dispensée à la pharmacie
    $o = $db->query('SELECT id, numero, patient_id FROM ordonnances ORDER BY id LIMIT 1')->fetch();
    if ($o) {
        $ord = charger_ordonnance((int) $o['id']);
        $vendre(function () use ($ord, $o, $uid) {
            $panier = array_map(fn($l) => ['id' => (int) $l['produit_id'], 'quantite' => (int) $l['quantite']], $ord['lignes']);
            $id = enregistrer_vente($panier, ['mode' => 'mobile_money', 'operateur' => 'Airtel Money'], [], $uid['fatima'],
                                    ['module' => 'pharmacie', 'patient_id' => $o['patient_id'], 'ordonnance_id' => $o['id'],
                                     'ordonnance_ref' => $o['numero'], 'prescripteur' => $ord['medecin_nom']]);
            certifier_vente($id);
        }, 'Dispensation d\'ordonnance');
    }
    // Avoir partiel : un examen annulé après encaissement ; une consultation annulée entièrement
    $pr = $db->query("SELECT id FROM prestations WHERE type = 'examen' AND statut = 'facturee' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($pr) $vendre(fn() => retirer_prestation((int) $pr, 'Examen non réalisé (réactif indisponible)', $uid['admin']), 'Avoir partiel');
    $vendre(function () use ($patId, $acteId, $medecins, $cash, $uid) {
        $r = creer_consultation(['patient_id' => $patId[7], 'acte_id' => $acteId['CP'], 'medecin_id' => $medecins[1]], $cash, $uid['mariama']);
        annuler_consultation($r['consultation_id'], 'Patient reparti sans être consulté', $uid['admin']);
    }, 'Consultation annulée');
    // Une vente alimentation annulée (avoir total)
    $v = $db->query("SELECT id FROM ventes WHERE module = 'alimentation' AND type = 'FV' AND statut_dgi = 'certifiee' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($v) $vendre(fn() => creer_avoir((int) $v, 'Erreur de caisse (démonstration)', $uid['admin']), 'Avoir alimentation');

    // 13d. Deux factures certifiées par le canal MCF simulé (fichiers .txt / .rep)
    param_definir('certif_canal', 'mcf_sim');
    $prodAlim = (int) $db->query("SELECT id FROM produits WHERE module = 'alimentation' ORDER BY id LIMIT 1")->fetchColumn();
    foreach ([[$medId['Paracétamol'], 'pharmacie'], [$prodAlim, 'alimentation']] as [$pid, $mod]) {
        $vendre(function () use ($pid, $mod, $uid) {
            $id = enregistrer_vente([['id' => (int) $pid, 'quantite' => 2]], ['mode' => 'especes', 'montant_recu' => 10000], [],
                                    $mod === 'pharmacie' ? $uid['fatima'] : $uid['aicha'], ['module' => $mod]);
            $r = certifier_vente($id);
            if ($r['statut_dgi'] !== 'certifiee') throw new RuntimeException('MCF simulé : ' . ($r['dgi_message'] ?? 'échec'));
        }, 'Vente MCF simulé');
    }
    param_definir('certif_canal', 'emcf_sim');

    // 13e. Tickets de file d'attente du jour
    $srvIds = $db->query('SELECT prefixe, id FROM files_services')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach (['P', 'P', 'C', 'C', 'C', 'L', 'P'] as $k => $pre) emettre_ticket((int) $srvIds[$pre], $k === 3);
    appeler_suivant([$srvIds['P']], 'Comptoir 1', $uid['fatima']);
    appeler_suivant([$srvIds['C']], 'Accueil', $uid['mariama']);

    param_definir('dgi_sim_latence_ms', '300');
    $stats = $db->query("SELECT module, type, COUNT(*) n, SUM(statut_dgi = 'certifiee') c FROM ventes GROUP BY module, type ORDER BY module, type")->fetchAll();
    ok("$nbVentes opérations de démonstration :");
    foreach ($stats as $s) echo "      {$s['module']} {$s['type']} : {$s['n']} ({$s['c']} certifiées)\n";
    $ch = verifier_chaine();
    ok('Chaîne d\'intégrité : ' . $ch['total'] . ' factures, ' . ($ch['ok'] ? 'intacte' : 'ERREURS : ' . implode(' ; ', $ch['erreurs'])));
}

echo "\nInstallation terminée.\n";
echo "  Ouvrir      : http://localhost:8085/caisse_boutique/\n";
echo "  Éditeur     : kobi / Kobi@2026   (super administrateur : modules, identité du client)\n";
echo "  Admin       : admin / Admin@2026\n";
echo "  Autres comptes (mot de passe Caisse@2026) :\n";
echo "    aicha, ibrahim, salamatou (caissiers · PIN 1234 / 5678 / 1470)   boubacar (vendeur pharmacie · 3690)   fatima (pharmacien · 2468)\n";
echo "    mariama (accueil · 1357)   drabdou, drgarba (médecins · 9999 / 8888)\n";
echo "    hawa (infirmier · 4444)    oumar (laborantin · 7777)\n\n";
