<?php
/**
 * =====================================================================
 *  Recette fonctionnelle des trois modules et des canaux de certification
 *  Usage : php tests/recette_modules.php
 *  Prérequis : base installée (php install/install.php --reset), environnement TEST.
 *  Effets : crée des factures et avoirs de test (certifiés par les SIMULATEURS),
 *           puis rétablit les paramètres de certification d'origine.
 * =====================================================================
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit("Script en ligne de commande uniquement.\n");
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ventes.php';
require_once __DIR__ . '/../includes/pharmacie.php';
require_once __DIR__ . '/../includes/clinique.php';
require_once __DIR__ . '/../includes/file_attente.php';
require_once __DIR__ . '/../dgi_simulateur/Simulateur.php';

$db = getDB();
$ok = $ko = 0;
function verifier(string $libelle, bool $condition, string $detail = ''): void
{
    global $ok, $ko;
    $condition ? $ok++ : $ko++;
    echo ($condition ? '  [OK] ' : '  [KO] ') . $libelle . ($detail !== '' && !$condition ? "  → $detail" : '') . "\n";
}
function leve(callable $fn): ?string
{
    try { $fn(); return null; } catch (VenteException | FileException $e) { return $e->getMessage(); }
}
function id_utilisateur(string $login): int
{
    $st = getDB()->prepare('SELECT id FROM utilisateurs WHERE username = ?');
    $st->execute([$login]);
    return (int) $st->fetchColumn();
}
function un(string $sql): mixed
{
    return getDB()->query($sql)->fetchColumn();
}

// Paramètres d'origine, rétablis à la fin
$origine = [];
foreach (['certif_canal', 'certif_environnement', 'mcf_sim_hors_ligne', 'dgi_sim_hors_ligne', 'dgi_sim_taux_echec', 'dgi_sim_latence_ms'] as $k) {
    $origine[$k] = param($k);
}
param_definir('dgi_sim_taux_echec', '0');
param_definir('dgi_sim_latence_ms', '0');
param_definir('dgi_sim_hors_ligne', '0');
param_definir('mcf_sim_hors_ligne', '0');
param_definir('certif_environnement', 'TEST');

$aicha = id_utilisateur('aicha');
$fatima = id_utilisateur('fatima');
$mariama = id_utilisateur('mariama');
$drabdou = id_utilisateur('drabdou');
$especes = ['mode' => 'especes', 'montant_recu' => 1000000];

try {
    // -----------------------------------------------------------------
    echo "== 1. Alimentation : vente certifiée par chaque canal simulé\n";
    $prodAlim = (int) un("SELECT id FROM produits WHERE module = 'alimentation' AND actif = 1 AND vendu_au_poids = 0 AND stock > 10 ORDER BY id LIMIT 1");
    $ventesCanal = [];
    foreach (['emcf_sim' => 'SIM-', 'mcf_sim' => 'SIMU'] as $canal => $prefixe) {
        param_definir('certif_canal', $canal);
        $id = enregistrer_vente([['id' => $prodAlim, 'quantite' => 2]], $especes, [], $aicha, ['module' => 'alimentation']);
        $v = certifier_vente($id);
        $ventesCanal[$canal] = $v;
        verifier("$canal : facture {$v['numero']} certifiée", $v['statut_dgi'] === 'certifiee', (string) $v['dgi_message']);
        verifier("$canal : canal enregistré sur la facture", $v['certif_canal'] === $canal, (string) $v['certif_canal']);
        verifier("$canal : code « {$prefixe}… »", str_starts_with((string) $v['dgi_code'], $prefixe), (string) $v['dgi_code']);
        verifier("$canal : compteurs et NIM renseignés", $v['dgi_nim'] && $v['dgi_compteurs'] && $v['dgi_cpt_total'] > 0);
    }
    verifier('MCF : QR au format F;NIM;SIGNATURE;NIF;DATE', (bool) preg_match('/^F;[^;]+;[A-Z0-9]{24};[^;]+;\d{14}$/', (string) $ventesCanal['mcf_sim']['dgi_qr']),
             (string) $ventesCanal['mcf_sim']['dgi_qr']);
    $sim = new DgiSimulateur();
    foreach ($ventesCanal as $canal => $v) {
        [$http, $r] = $sim->verifier((string) $v['dgi_code']);
        verifier("$canal : vérification publique du code = authentique", $http === 200 && !empty($r['valid']));
    }

    // -----------------------------------------------------------------
    echo "== 2. Avoir : même canal que la facture d'origine\n";
    param_definir('certif_canal', 'emcf_sim');   // on change de canal entre-temps
    $avoirId = creer_avoir((int) $ventesCanal['mcf_sim']['id'], 'Recette : retour client', $aicha);
    $a = charger_vente($avoirId);
    verifier("Avoir {$a['numero']} certifié", $a['statut_dgi'] === 'certifiee', (string) $a['dgi_message']);
    verifier('Avoir certifié par le MCF (canal de la facture d\'origine)', $a['certif_canal'] === 'mcf_sim', (string) $a['certif_canal']);
    $req = (string) un("SELECT requete FROM certif_journal WHERE vente_id = $avoirId ORDER BY id DESC LIMIT 1");
    verifier('Fichier MCF de l\'avoir : #RTFA et référence #RF à la facture d\'origine',
             str_contains($req, '#RTFA') && (bool) preg_match('/#RF[A-Z0-9]+-\d+-\d+/', $req));
    verifier('Facture d\'origine marquée annulée', (int) un('SELECT avoir_id FROM ventes WHERE id = ' . (int) $ventesCanal['mcf_sim']['id']) === $avoirId);

    // -----------------------------------------------------------------
    echo "== 3. Pharmacie : ordonnance, lots FEFO, tiers payant\n";
    param_definir('certif_canal', 'emcf_sim');
    $prodOrdo = (int) un("SELECT id FROM produits WHERE module = 'pharmacie' AND actif = 1 AND ordonnance_requise = 1 AND stock > 2 LIMIT 1");
    // Par défaut l'ordonnance n'est pas bloquante (fluidité de la caisse) : vente acceptée, tracée au journal
    param_definir('pharma_ordonnance_bloquante', '0');
    $id = enregistrer_vente([['id' => $prodOrdo, 'quantite' => 1]], $especes, [], $fatima, ['module' => 'pharmacie']);
    $v  = certifier_vente($id);
    verifier('Sans ordonnance : vente acceptée et certifiée (non bloquant)', $v['statut_dgi'] === 'certifiee');
    verifier('Sans ordonnance : vente faite sur le client par défaut', charger_vente($id)['client_nom'] === param('pharma_client_defaut', 'Client 1'));
    verifier('Sans ordonnance : tracé au journal', (int) un("SELECT COUNT(*) FROM journal WHERE action = 'vente_sans_ordonnance' AND details LIKE " . getDB()->quote($v['numero'] . '%')) === 1);
    // Mode strict (paramètre) : refusée sans prescripteur
    param_definir('pharma_ordonnance_bloquante', '1');
    $msg = leve(fn() => enregistrer_vente([['id' => $prodOrdo, 'quantite' => 1]], $especes, [], $fatima, ['module' => 'pharmacie']));
    verifier('Mode strict : médicament sur ordonnance refusé sans prescripteur', $msg !== null && str_contains($msg, 'Ordonnance obligatoire'), (string) $msg);
    param_definir('pharma_ordonnance_bloquante', '0');
    $id = enregistrer_vente([['id' => $prodOrdo, 'quantite' => 1]], $especes, [], $fatima, ['module' => 'pharmacie', 'prescripteur' => 'Dr Recette']);
    verifier('Accepté avec le prescripteur', $id > 0 && certifier_vente($id)['statut_dgi'] === 'certifiee');

    // FEFO : le lot valide qui périme le plus tôt sort en premier, jamais un lot périmé
    $prodLot = (int) un("SELECT l.produit_id FROM lots l JOIN produits p ON p.id = l.produit_id WHERE p.ordonnance_requise = 0 AND l.quantite > 0
                         AND l.date_peremption >= CURDATE() GROUP BY l.produit_id ORDER BY COUNT(*) DESC, l.produit_id LIMIT 1");
    $lotAttendu = (int) un("SELECT id FROM lots WHERE produit_id = $prodLot AND quantite > 0 AND date_peremption >= CURDATE() ORDER BY date_peremption, id LIMIT 1");
    $id = enregistrer_vente([['id' => $prodLot, 'quantite' => 1]], $especes, [], $fatima, ['module' => 'pharmacie']);
    certifier_vente($id);
    $lots = json_decode((string) un("SELECT lots FROM lignes_vente WHERE vente_id = $id"), true) ?: [];
    verifier('FEFO : lot valide le plus proche de la péremption prélevé', ($lots[0]['id'] ?? 0) === $lotAttendu, json_encode($lots));
    $perimeVendu = (int) un("SELECT COUNT(*) FROM mouvements_stock m JOIN lots l ON l.id = m.lot_id WHERE m.type = 'vente' AND l.date_peremption < DATE(m.created_at)");
    verifier('Aucun lot périmé n\'a jamais été vendu', $perimeVendu === 0, "$perimeVendu sortie(s)");

    // Tiers payant
    $pat = $db->query('SELECT p.id, pa.id AS partenaire, pa.taux_couverture FROM patients p JOIN partenaires pa ON pa.id = p.partenaire_id LIMIT 1')->fetch();
    $prodLibre = (int) un("SELECT id FROM produits WHERE module = 'pharmacie' AND actif = 1 AND ordonnance_requise = 0 AND stock > 5 ORDER BY prix_vente DESC LIMIT 1");
    $id = enregistrer_vente([['id' => $prodLibre, 'quantite' => 3]], ['mode' => 'especes', 'montant_recu' => 1000000], [], $fatima,
                            ['module' => 'pharmacie', 'patient_id' => (int) $pat['id'], 'partenaire_id' => (int) $pat['partenaire']]);
    $v = certifier_vente($id);
    $pecAttendue = round((float) $v['total_ttc'] * (float) $pat['taux_couverture'] / 100);
    verifier('Tiers payant : part assureur = TTC × taux', abs((float) $v['part_assureur'] - $pecAttendue) < 0.01, "{$v['part_assureur']} ≠ $pecAttendue");
    verifier('Tiers payant : part patient = TTC − part assureur', abs((float) $v['part_patient'] - ((float) $v['total_ttc'] - $pecAttendue)) < 0.01);
    verifier('Facture certifiée pour le TOTAL (pas seulement la part patient)', $v['statut_dgi'] === 'certifiee');

    // -----------------------------------------------------------------
    echo "== 4. Clinique : consultation, examens, avoir partiel\n";
    $patId = (int) un('SELECT id FROM patients WHERE partenaire_id IS NULL LIMIT 1');
    $acteCons = (int) un("SELECT id FROM actes WHERE type = 'consultation' AND actif = 1 LIMIT 1");
    $medecin = (int) un("SELECT id FROM personnel WHERE fonction = 'medecin' LIMIT 1");
    $r = creer_consultation(['patient_id' => $patId, 'acte_id' => $acteCons, 'medecin_id' => $medecin, 'motif' => 'Recette'], $especes, $mariama);
    $fv = charger_vente($r['vente_id']);
    verifier("Consultation {$fv['numero']} : reçu certifié (module clinique)", $fv['statut_dgi'] === 'certifiee' && $fv['module'] === 'clinique');
    $examens = $db->query("SELECT id FROM actes WHERE type = 'examen' AND actif = 1 LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);
    ajouter_prestations($r['consultation_id'], 'examen', array_map(fn($x) => ['acte_id' => (int) $x], $examens), $drabdou);
    $msg = leve(fn() => $db->query("SELECT 1")); // (sans effet : les examens non payés n'apparaissent pas au labo)
    $aFaire = (int) un("SELECT COUNT(*) FROM prestations WHERE consultation_id = {$r['consultation_id']} AND type = 'examen' AND statut = 'a_facturer'");
    verifier('Examens prescrits en attente de paiement', $aFaire === count($examens));
    $fvEx = facturer_prestations($r['consultation_id'], 'examen', $especes, $mariama);
    $vEx = charger_vente($fvEx);
    verifier("Examens encaissés : facture {$vEx['numero']} certifiée, " . count($vEx['lignes']) . ' ligne(s)', $vEx['statut_dgi'] === 'certifiee' && count($vEx['lignes']) === count($examens));
    $prest = (int) un("SELECT id FROM prestations WHERE vente_id = $fvEx ORDER BY id LIMIT 1");
    $avoirEx = retirer_prestation($prest, 'Recette : examen non réalisé', $mariama);
    $aEx = $avoirEx ? charger_vente($avoirEx) : null;
    verifier('Retrait d\'un examen payé → avoir PARTIEL certifié', $aEx && $aEx['statut_dgi'] === 'certifiee' && count($aEx['lignes']) === 1);
    verifier('La facture d\'examens reste valide pour les autres lignes', un("SELECT avoir_id FROM ventes WHERE id = $fvEx") === null);

    // -----------------------------------------------------------------
    echo "== 5. Robustesse : MCF débranché puis rebranché (pas de doublon)\n";
    param_definir('certif_canal', 'mcf_sim');
    param_definir('mcf_sim_hors_ligne', '1');
    $id = enregistrer_vente([['id' => $prodAlim, 'quantite' => 1]], $especes, [], $aicha, ['module' => 'alimentation']);
    $v = certifier_vente($id);
    verifier("MCF débranché : la facture {$v['numero']} est enregistrée, en échec de certification", $v['statut_dgi'] === 'echec', $v['statut_dgi']);
    param_definir('mcf_sim_hors_ligne', '0');
    $v = certifier_vente($id);
    verifier('MCF rebranché : relance → certifiée sous le MÊME numéro', $v['statut_dgi'] === 'certifiee' && $v['numero'] === charger_vente($id)['numero']);
    verifier('Une seule certification enregistrée par le MCF pour ce numéro',
             (int) un("SELECT COUNT(*) FROM dgi_sim_factures WHERE reference = " . $db->quote($v['numero'])) === 1);

    echo "== 6. Environnement de PRODUCTION : canal simulé refusé\n";
    param_definir('certif_environnement', 'PRODUCTION');
    param_definir('certif_canal', 'emcf_sim');
    $st = certif_statut();
    verifier('Statut du canal : indisponible en production', !$st['ok'] && str_contains($st['message'], 'interdit'), $st['message']);
    $id = enregistrer_vente([['id' => $prodAlim, 'quantite' => 1]], $especes, [], $aicha, ['module' => 'alimentation']);
    $v = certifier_vente($id);
    verifier('Facture NON certifiée par un simulateur en production', $v['statut_dgi'] === 'echec' && str_contains((string) $v['dgi_message'], 'PRODUCTION'), (string) $v['dgi_message']);
    param_definir('certif_environnement', 'TEST');
    $v = certifier_vente($id);
    verifier('Retour en TEST : la facture en attente est certifiée', $v['statut_dgi'] === 'certifiee');

    // -----------------------------------------------------------------
    echo "== 7. File d'attente : priorité\n";
    $srv = (int) un("SELECT id FROM files_services WHERE actif = 1 ORDER BY id LIMIT 1");
    $db->exec("UPDATE files_tickets SET statut = 'annule' WHERE jour = CURDATE() AND statut IN ('attente', 'appele') AND service_id = $srv");
    $t1 = emettre_ticket($srv);
    $t2 = emettre_ticket($srv, true);
    $appel = appeler_suivant([$srv], 'Recette', $aicha);
    verifier("Ticket prioritaire {$t2['code']} appelé avant {$t1['code']}", $appel && (int) $appel['id'] === $t2['id']);
    $appel2 = appeler_suivant([$srv], 'Recette', $aicha);
    verifier('Le ticket précédent est clos à l\'appel suivant', (string) un("SELECT statut FROM files_tickets WHERE id = {$t2['id']}") === 'termine' && $appel2 && (int) $appel2['id'] === $t1['id']);
    cloturer_ticket($t1['id'], 'termine');

    // -----------------------------------------------------------------
    echo "== 7b. Factures clients : types, HT/TTC, taxe spécifique, ISB, avoirs\n";
    require_once __DIR__ . '/../includes/facturation.php';
    require_once __DIR__ . '/../includes/docx.php';
    $admin = id_utilisateur('admin');
    $L = fn($d, $q, $p, $g, $ts = 0) => ['designation' => $d, 'quantite' => $q, 'prix' => $p, 'groupe' => $g, 'ts' => $ts];
    param_definir('certif_canal', 'emcf_sim'); parametres(true);
    $fa = charger_vente(creer_facture_client(['type' => 'FV', 'mode_prix' => 'HT', 'client' => ['nom' => 'Recette SARL', 'nif' => '12345/P'], 'isb' => 1,
        'lignes' => [$L('Prestation', 3, 10000, 'B', 500), $L('Fourniture', 2, 5000, 'C'), $L('Exonéré', 3, 1000, 'A')], 'mode_paiement' => 'virement'], $admin));
    verifier('FV en H.T. : HT 43 000, TVA 6 700, TS 1 500, TTC 51 200', [(int) $fa['total_ht'], (int) $fa['total_tva'], (int) $fa['total_ts'], (int) $fa['total_ttc']] === [43000, 6700, 1500, 51200],
             "{$fa['total_ht']} / {$fa['total_tva']} / {$fa['total_ts']} / {$fa['total_ttc']}");
    verifier('ISB 2 % (client avec NIF) sur la base hors I/J/K : 860', (float) $fa['isb_taux'] === 2.0 && (int) $fa['isb_montant'] === 860, "{$fa['isb_taux']} % → {$fa['isb_montant']}");
    verifier('Facture client certifiée par l\'e-MCF simulé', $fa['statut_dgi'] === 'certifiee', (string) $fa['dgi_message']);
    $fb = charger_vente(creer_facture_client(['type' => 'FV', 'mode_prix' => 'TTC', 'client' => ['nom' => 'Client sans NIF'], 'isb' => 1,
        'lignes' => [$L('Article', 2.5, 1190, 'B'), $L('Exonéré', 3.25, 1000, 'A')], 'mode_paiement' => 'credit'], $admin));
    verifier('FV en T.T.C., quantités décimales : TTC 6 225, ISB 5 % = 288', (int) $fb['total_ttc'] === 6225 && (float) $fb['isb_taux'] === 5.0 && (int) $fb['isb_montant'] === 288,
             "{$fb['total_ttc']} / {$fb['isb_taux']} / {$fb['isb_montant']}");
    verifier('Vente à crédit : rien d\'encaissé', (int) $fb['montant_recu'] === 0);
    verifier('Facture sans client ni NIF acceptée', leve(fn() => creer_facture_client(['type' => 'FV', 'lignes' => [$L('Comptant', 1, 500, 'A')]], $admin)) === null);
    verifier('NIF sans nom de client refusé', leve(fn() => creer_facture_client(['type' => 'FV', 'client' => ['nif' => '1/P'], 'lignes' => [$L('X', 1, 500, 'A')]], $admin)) !== null);
    verifier('Export (EV) avec un article du groupe B refusé', leve(fn() => creer_facture_client(['type' => 'EV', 'client' => ['nom' => 'Import SA'], 'lignes' => [$L('X', 1, 100, 'B')]], $admin)) !== null);
    verifier('Facture sans ligne refusée', leve(fn() => creer_facture_client(['type' => 'FV', 'lignes' => []], $admin)) !== null);
    $ev = creer_facture_client(['type' => 'EV', 'mode_prix' => 'HT', 'client' => ['nom' => 'Import SA'], 'lignes' => [$L('Export', 3, 20000, 'F'), $L('Exonéré', 2, 1000, 'A')]], $admin);
    $ft = creer_facture_client(['type' => 'FT', 'client' => ['nom' => 'Acompte SARL'], 'lignes' => [$L('Acompte 30 %', 1, 150000, 'B')]], $admin);
    $et = creer_facture_client(['type' => 'ET', 'client' => ['nom' => 'Import SA'], 'lignes' => [$L('Acompte export', 1, 50000, 'H')]], $admin);
    foreach ([$ev => ['EV', 'EA'], $ft => ['FT', 'FA'], $et => ['ET', 'EA']] as $id => [$tOrig, $tAvoir]) {
        $o = charger_vente($id);
        $av = charger_vente(creer_avoir($id, motif_annulation('Erreur de saisie', 'recette'), $admin));
        verifier("$tOrig {$o['numero']} certifiée, annulée par un avoir $tAvoir certifié", $o['type'] === $tOrig && $o['statut_dgi'] === 'certifiee'
                 && $av['type'] === $tAvoir && $av['statut_dgi'] === 'certifiee' && (int) $av['total_ttc'] === (int) $o['total_ttc'], "{$av['type']} {$av['statut_dgi']} {$av['dgi_message']}");
    }
    verifier('Numérotation propre à chaque type (EV-…)', str_starts_with(charger_vente($ev)['numero'], 'EV-'));
    verifier('Motif « autre » sans précision refusé', leve(fn() => motif_annulation('autre', '')) !== null);
    verifier('Motif vide refusé', leve(fn() => motif_annulation('', '')) !== null);
    // Canal MCF simulé : TS, débours (K) et ISB
    param_definir('certif_canal', 'mcf_sim'); parametres(true);
    $m = charger_vente(creer_facture_client(['type' => 'FV', 'mode_prix' => 'HT', 'client' => ['nom' => 'MCF Client', 'nif' => '999/P'], 'isb' => 1,
        'lignes' => [$L('Boisson', 3, 1000, 'B', 100), $L('Débours', 2, 5000, 'K')]], $admin));
    verifier('MCF simulé : FV avec TS et débours certifiée, ISB hors groupe K (60)', $m['statut_dgi'] === 'certifiee' && (int) $m['isb_montant'] === 60, "{$m['statut_dgi']} {$m['isb_montant']} {$m['dgi_message']}");
    $mev = creer_facture_client(['type' => 'EV', 'client' => ['nom' => 'Export MCF'], 'lignes' => [$L('Export', 2, 3000, 'F')]], $admin);
    verifier('MCF simulé : avoir EA d\'une EV certifié', charger_vente(creer_avoir($mev, 'Erreur de saisie', $admin))['statut_dgi'] === 'certifiee');
    param_definir('certif_canal', 'emcf_sim'); parametres(true);
    verifier('Montant en lettres (80 000 / 41 245)', montant_en_lettres(80000) === 'Quatre-vingt mille francs CFA' && montant_en_lettres(41245) === 'Quarante-et-un mille deux cent quarante-cinq francs CFA',
             montant_en_lettres(80000) . ' | ' . montant_en_lettres(41245));
    $docx = docx_facture_client($fa, null)->contenu();
    $zipF = tempnam(sys_get_temp_dir(), 'dx');
    file_put_contents($zipF, $docx);
    $zip = new ZipArchive();
    $xmlOk = $zip->open($zipF) === true && @simplexml_load_string((string) $zip->getFromName('word/document.xml')) !== false;
    if ($xmlOk) $zip->close();
    @unlink($zipF);
    verifier('Export Word (.docx) bien formé', $xmlOk);

    // -----------------------------------------------------------------
    echo "== 8. Inaltérabilité\n";
    $c = verifier_chaine();
    verifier("Chaîne SHA-256 intacte ({$c['total']} documents)", $c['ok'], implode(' | ', array_slice($c['erreurs'], 0, 3)));
    $nonCertif = (int) un("SELECT COUNT(*) FROM ventes WHERE statut_dgi <> 'certifiee'");
    verifier('Toutes les factures sont certifiées', $nonCertif === 0, "$nonCertif en attente");
    // Altération volontaire dans une transaction annulée : le contrôle doit la détecter
    $db->beginTransaction();
    $db->exec('UPDATE ventes SET total_ttc = total_ttc + 1 WHERE id = ' . (int) $ventesCanal['emcf_sim']['id']);
    $c2 = verifier_chaine();
    $db->rollBack();
    verifier('Une modification directe en base est détectée', !$c2['ok']);
    // -----------------------------------------------------------------
    echo "== 9. Sécurité : mots de passe, PIN, blocage par compte, session, export CSV\n";
    verifier('Mot de passe trop court refusé', probleme_mot_de_passe('Ab1') !== null);
    verifier('Mot de passe sans chiffre refusé', probleme_mot_de_passe('Abcdefghij') !== null);
    verifier('Mot de passe contenant l\'identifiant refusé', probleme_mot_de_passe('aicha2026x', 'aicha') !== null);
    verifier('Mot de passe conforme accepté', probleme_mot_de_passe('Solide-2026') === null);
    verifier('PIN faibles détectés (0000, 1234, 9876, 2580)', pin_faible('0000') && pin_faible('1234') && pin_faible('9876') && pin_faible('2580'));
    verifier('PIN ordinaire accepté (7391)', !pin_faible('7391'));
    $db->exec("DELETE FROM connexions_echouees WHERE identifiant = 'recette_verrou'");
    $stE = $db->prepare("INSERT INTO connexions_echouees (identifiant, ip) VALUES ('recette_verrou', ?)");
    for ($i = 1; $i <= MAX_ECHECS_COMPTE - 1; $i++) $stE->execute(["10.0.0.$i"]);
    verifier('Compte non verrouillé sous le seuil (échecs répartis sur plusieurs postes)', !compte_verrouille('recette_verrou'));
    $stE->execute(['10.0.1.1']);
    verifier('Compte verrouillé au seuil, quel que soit le poste', compte_verrouille('recette_verrou'));
    $db->exec("DELETE FROM connexions_echouees WHERE identifiant = 'recette_verrou'");
    $_SESSION = ['uid' => $aicha, 'role' => 'caissier'];
    verifier('Session valide pour un compte actif', compte_toujours_valide());
    $_SESSION['role'] = 'admin';
    verifier('Session refusée si le profil a changé', !compte_toujours_valide());
    $_SESSION['role'] = 'caissier';
    $db->beginTransaction();
    $db->exec("UPDATE utilisateurs SET actif = 0 WHERE id = $aicha");
    $desactive = !compte_toujours_valide();
    $db->rollBack();
    $_SESSION = [];
    verifier('Session refusée si le compte est désactivé', $desactive);
    $flux = fopen('php://memory', 'w+');
    csv_ligne($flux, ['=1+1', '-500', '@SOMME(A1)', 'Riz 25 kg']);
    rewind($flux);
    $csv = trim((string) stream_get_contents($flux));
    verifier('Export CSV : formules neutralisées, nombres négatifs intacts', $csv === "'=1+1;-500;'@SOMME(A1);\"Riz 25 kg\"", $csv);
    require_once __DIR__ . '/../includes/module_inactif.php';
    verifier('Module des permissions (caisse.pharmacie → pharmacie, facturation.* → facturation)',
             module_de_permission('caisse.pharmacie') === 'pharmacie' && module_de_permission('facturation.factures') === 'facturation' && module_de_permission('admin') === null);

} catch (Throwable $t) {
    $ko++;
    echo "  [KO] Exception : " . $t->getMessage() . ' (' . basename($t->getFile()) . ':' . $t->getLine() . ")\n";
} finally {
    foreach ($origine as $k => $v) param_definir($k, $v);
}

echo "\n== Résultat : $ok réussi(s), $ko échec(s)\n";
exit($ko ? 1 : 0);
