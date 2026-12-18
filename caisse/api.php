<?php
/**
 * API JSON de la caisse (alimentation et pharmacie : paramètre module=…).
 *   GET  ?action=scan&code=…            → produit correspondant au code-barres
 *   GET  ?action=recherche&q=…          → recherche par nom / DCI / code
 *   GET  ?action=journee                → ventes du jour du caissier connecté
 *   GET  ?action=dgi                    → état du canal de certification
 *   POST ?action=vendre                 → enregistre + certifie une vente   (JSON, en-tête X-CSRF-Token)
 *   POST ?action=certifier              → relance la certification d'une vente
 *  Pharmacie :
 *   GET  ?action=patients&q=…           → recherche de patients
 *   POST ?action=patient_creer          → création rapide d'un patient
 *   GET  ?action=ordonnance&numero=…    → ordonnance de la clinique à dispenser
 *   GET  ?action=attente_liste          → paniers mis en attente + paniers envoyés à la caisse par le vendeur connecté
 *   POST ?action=attente_mettre {destination: attente|caisse}  → met de côté, ou ENVOIE À LA CAISSE (vendeur)
 *   GET  ?action=caisse_liste           → paniers des vendeurs à encaisser (caissier)
 *   POST ?action=attente_reprendre|attente_liberer|attente_abandonner
 *   POST ?action=annuler {id, motif}    → annule une facture : facture d'avoir certifiée
 *   GET  ?action=file_etat · POST ?action=file_appeler|file_rappeler|file_absent
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ventes.php';
require_once __DIR__ . '/../includes/clinique.php';
require_once __DIR__ . '/../includes/file_attente.php';

$_SERVER['HTTP_ACCEPT'] = 'application/json';      // réponses d'erreur d'auth en JSON
$module = ($_GET['module'] ?? '') === 'pharmacie' ? 'pharmacie' : 'alimentation';
$u = exiger_perm("caisse.$module");
$action = (string) ($_GET['action'] ?? '');
$post   = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    csrf_verifier();
}
session_write_close();                              // libère le verrou de session (requêtes parallèles)
$guichet = (string) ($u['guichet'] ?? '') ?: ($module === 'pharmacie' ? 'Comptoir' : 'Caisse');

try {
    switch ($action) {
        case 'scan':
            $res = decoder_code((string) ($_GET['code'] ?? ''), $module);
            if (!$res) {
                json_reponse(['ok' => false, 'message' => 'Produit inconnu : ' . mb_substr((string) ($_GET['code'] ?? ''), 0, 32)], 404);
            }
            json_reponse(['ok' => true, 'produit' => produit_public($res['produit']), 'quantite' => $res['quantite']]);

        case 'recherche':
            json_reponse(['ok' => true, 'produits' => rechercher_produits((string) ($_GET['q'] ?? ''), $module)]);

        case 'vendre':
            if (!$post) break;
            if (!peut('caisse.encaisser')) {
                json_reponse(['ok' => false, 'message' => 'Votre profil prépare les ventes : envoyez le panier à la caisse (F8).'], 403);
            }
            $d    = corps_json();
            $opts = ['module' => $module];
            if ($module === 'pharmacie') {
                $p = (array) ($d['pharmacie'] ?? []);
                $opts += [
                    'patient_id'     => (int) ($p['patient_id'] ?? 0) ?: null,
                    'partenaire_id'  => (int) ($p['partenaire_id'] ?? 0) ?: null,
                    'taux'           => $p['taux'] ?? null,
                    'prescripteur'   => texte_ou_null($p['prescripteur'] ?? null, 150),
                    'ordonnance_ref' => texte_ou_null($p['ordonnance_ref'] ?? null, 60),
                    'ordonnance_id'  => (int) ($p['ordonnance_id'] ?? 0) ?: null,
                ];
            }
            $opts['ticket_id'] = (int) ($d['ticket_id'] ?? 0) ?: null;
            $opts['panier_id'] = (int) ($d['panier_id'] ?? 0) ?: null;
            $id = enregistrer_vente((array) ($d['panier'] ?? []), (array) ($d['paiement'] ?? []), (array) ($d['client'] ?? []), $u['id'], $opts);
            $v  = certifier_vente($id);
            json_reponse(['ok' => true, 'vente' => resume_vente($v)]);

        case 'certifier':
            if (!$post) break;
            $id = (int) (corps_json()['id'] ?? 0);
            $v  = charger_vente($id);
            if (!$v || ($v['vendeur_id'] != $u['id'] && !role_admin($u['role']))) {
                json_reponse(['ok' => false, 'message' => 'Vente introuvable.'], 404);
            }
            json_reponse(['ok' => true, 'vente' => resume_vente(certifier_vente($id))]);

        case 'journee':
            $db = getDB();
            // Encaissé net : factures moins avoirs émis par ce caissier aujourd'hui
            $st = $db->prepare("SELECT mode_paiement, SUM(type IN ('FV','FT','EV','ET')) nb,
                                       COALESCE(SUM(CASE WHEN type IN ('FA','EA') THEN -part_patient ELSE part_patient END), 0) total,
                                       COALESCE(SUM(CASE WHEN type IN ('FA','EA') THEN -part_assureur ELSE part_assureur END), 0) assureur
                                FROM ventes WHERE vendeur_id = :u AND module = :m AND DATE(created_at) = CURDATE() GROUP BY mode_paiement");
            $st->execute([':u' => $u['id'], ':m' => $module]);
            $modes = $st->fetchAll();
            $st = $db->prepare("SELECT v.id, v.numero, v.type, v.total_ttc, v.part_patient, v.part_assureur, v.mode_paiement, v.statut_dgi, v.avoir_id, v.created_at,
                                       v.client_nom, (SELECT COUNT(*) FROM ventes x WHERE x.vente_origine_id = v.id) AS nb_avoirs
                                FROM ventes v WHERE v.vendeur_id = :u AND v.module = :m AND DATE(v.created_at) = CURDATE() ORDER BY v.id DESC LIMIT 50");
            $st->execute([':u' => $u['id'], ':m' => $module]);
            json_reponse(['ok' => true, 'modes' => $modes, 'ventes' => $st->fetchAll(), 'annuler' => peut('ventes.annuler')]);

        case 'dgi':
            $s = certif_statut();
            json_reponse(['ok' => $s['ok'], 'nim' => $s['nim'], 'message' => $s['message'], 'canal' => $s['libelle'],
                          'simulation' => $s['simulation'], 'production' => $s['production']]);

        // ---------------- Pharmacie : patient, assurance, ordonnance ----------------
        case 'patients':
            exiger_pharmacie($module);
            json_reponse(['ok' => true, 'patients' => rechercher_patients((string) ($_GET['q'] ?? ''))]);

        case 'patient_creer':
            if (!$post) break;
            exiger_pharmacie($module);
            $d  = corps_json();
            $id = enregistrer_patient($d, $u['id']);
            $p  = charger_patient($id);
            json_reponse(['ok' => true, 'patient' => ['id' => $id, 'numero' => $p['numero'], 'nom' => nom_patient($p),
                          'telephone' => $p['telephone'], 'age' => age_patient($p), 'partenaire_id' => $p['partenaire_id'] ? (int) $p['partenaire_id'] : null,
                          'partenaire' => $p['partenaire_nom'], 'taux' => $p['partenaire_id'] ? (float) ($p['taux_couverture'] ?? $p['taux_partenaire']) : null]]);

        case 'ordonnance':
            exiger_pharmacie($module);
            $num = strtoupper(trim((string) ($_GET['numero'] ?? '')));
            $st = getDB()->prepare('SELECT id FROM ordonnances WHERE numero = :n OR numero LIKE :suffixe ORDER BY id DESC LIMIT 1');
            $st->execute([':n' => $num, ':suffixe' => '%-' . str_pad(ltrim(preg_replace('/\D/', '', $num), '0'), 6, '0', STR_PAD_LEFT)]);
            $id = $st->fetchColumn();
            $o  = $id ? charger_ordonnance((int) $id) : null;
            if (!$o) json_reponse(['ok' => false, 'message' => "Ordonnance « $num » introuvable."], 404);
            if ($o['statut'] === 'dispensee') json_reponse(['ok' => false, 'message' => "Ordonnance {$o['numero']} déjà entièrement délivrée."], 422);
            $lignes = [];
            foreach ($o['lignes'] as $l) {
                $reste = (int) $l['quantite'] - (int) $l['quantite_delivree'];
                if ($reste <= 0) continue;
                $prod = null;
                if ($l['produit_id']) {
                    $st = getDB()->prepare(sql_produit('pharmacie') . ' AND p.id = :id');
                    $st->execute([':id' => $l['produit_id']]);
                    $prod = ($r = $st->fetch()) ? produit_public($r) : null;
                }
                $lignes[] = ['medicament' => $l['medicament'], 'posologie' => $l['posologie'], 'quantite' => $reste, 'produit' => $prod];
            }
            json_reponse(['ok' => true, 'ordonnance' => [
                'id' => (int) $o['id'], 'numero' => $o['numero'], 'date' => fmt_date($o['created_at'], false),
                'medecin' => trim('Dr ' . $o['medecin_nom']), 'patient_id' => (int) $o['patient_id'], 'patient' => $o['patient_nom'],
                'patient_numero' => $o['patient_numero'], 'partenaire_id' => $o['partenaire_id'] ? (int) $o['partenaire_id'] : null,
                'partenaire' => $o['partenaire_nom'], 'taux' => $o['partenaire_id'] ? (float) $o['taux_patient'] : null, 'lignes' => $lignes,
            ]]);

        // ---------------- Paniers en attente (client parti chercher de l'argent…) ----------------
        case 'attente_liste':
            $st = getDB()->prepare("SELECT a.id, a.libelle, a.created_at, a.ticket_id, CONCAT(u.prenom, ' ', u.nom) AS par FROM paniers_attente a
                                    LEFT JOIN utilisateurs u ON u.id = a.cree_par WHERE a.module = :m AND a.destination = 'attente' AND a.statut = 'attente'
                                    ORDER BY a.id DESC LIMIT 30");
            $st->execute([':m' => $module]);
            $paniers = $st->fetchAll();
            // Paniers que j'ai envoyés à la caisse aujourd'hui, avec leur état
            $st = getDB()->prepare("SELECT a.id, a.numero, a.client, a.total, a.statut, a.created_at, v.numero AS facture FROM paniers_attente a
                                    LEFT JOIN ventes v ON v.id = a.vente_id
                                    WHERE a.module = :m AND a.destination = 'caisse' AND a.cree_par = :u AND DATE(a.created_at) = CURDATE() ORDER BY a.id DESC LIMIT 50");
            $st->execute([':m' => $module, ':u' => $u['id']]);
            json_reponse(['ok' => true, 'paniers' => $paniers, 'envoyes' => $st->fetchAll()]);

        case 'caisse_liste':
            if (!peut('caisse.encaisser')) json_reponse(['ok' => true, 'paniers' => []]);
            $st = getDB()->prepare("SELECT a.id, a.numero, a.client, a.total, a.statut, a.created_at, a.repris_par = :moi AS a_moi,
                                           CONCAT(u.prenom, ' ', u.nom) AS vendeur, CONCAT(r.prenom, ' ', r.nom) AS caissier
                                    FROM paniers_attente a LEFT JOIN utilisateurs u ON u.id = a.cree_par LEFT JOIN utilisateurs r ON r.id = a.repris_par
                                    WHERE a.module = :m AND a.destination = 'caisse' AND a.statut IN ('attente', 'encours')
                                      AND a.created_at > NOW() - INTERVAL 2 DAY ORDER BY a.id LIMIT 60");
            $st->execute([':m' => $module, ':moi' => $u['id']]);
            json_reponse(['ok' => true, 'paniers' => $st->fetchAll()]);

        case 'attente_mettre':
            if (!$post) break;
            $d = corps_json();
            $contenu = json_encode($d['contenu'] ?? [], JSON_UNESCAPED_UNICODE);
            if (strlen($contenu) > 200000 || empty($d['contenu']['lignes'])) throw new VenteException('Panier vide ou trop volumineux.');
            $lib = texte_ou_null($d['libelle'] ?? null, 150) ?? ('Panier de ' . date('H:i'));
            if (($d['destination'] ?? '') !== 'caisse') {
                getDB()->prepare('INSERT INTO paniers_attente (module, libelle, contenu, ticket_id, cree_par) VALUES (:m, :l, :c, :t, :u)')
                       ->execute([':m' => $module, ':l' => $lib, ':c' => $contenu, ':t' => (int) ($d['ticket_id'] ?? 0) ?: null, ':u' => $u['id']]);
                json_reponse(['ok' => true]);
            }
            json_reponse(['ok' => true, 'bon' => envoyer_a_la_caisse($module, $d, $contenu, $lib, $u['id'])]);

        case 'attente_reprendre':
            if (!$post) break;
            $id = (int) (corps_json()['id'] ?? 0);
            $db = getDB();
            $st = $db->prepare('SELECT * FROM paniers_attente WHERE id = :id AND module = :m');
            $st->execute([':id' => $id, ':m' => $module]);
            $p = $st->fetch();
            if (!$p || !in_array($p['statut'], ['attente', 'encours'], true)) json_reponse(['ok' => false, 'message' => 'Panier introuvable ou déjà encaissé.'], 404);
            if ($p['destination'] === 'caisse') {
                if (!peut('caisse.encaisser')) json_reponse(['ok' => false, 'message' => 'Seule la caisse peut encaisser ce panier.'], 403);
                // Prise en charge exclusive : deux caissiers ne peuvent pas encaisser le même panier
                $up = $db->prepare("UPDATE paniers_attente SET statut = 'encours', repris_par = :u
                                     WHERE id = :id AND (statut = 'attente' OR (statut = 'encours' AND repris_par = :u2))");
                $up->execute([':u' => $u['id'], ':u2' => $u['id'], ':id' => $id]);
                if (!$up->rowCount()) json_reponse(['ok' => false, 'message' => 'Ce panier est déjà pris en charge par une autre caisse.'], 409);
            } elseif ($p['statut'] !== 'attente') {
                json_reponse(['ok' => false, 'message' => 'Panier déjà repris.'], 404);
            }
            json_reponse(['ok' => true, 'panier' => ['id' => (int) $p['id'], 'numero' => $p['numero'] ? (int) $p['numero'] : null,
                                                    'destination' => $p['destination'], 'contenu' => json_decode($p['contenu'], true)]]);

        case 'attente_liberer':           // le caissier rend un panier à la file « à encaisser » sans l'encaisser
            if (!$post) break;
            getDB()->prepare("UPDATE paniers_attente SET statut = 'attente', repris_par = NULL WHERE id = :id AND module = :m AND statut = 'encours' AND repris_par = :u")
                   ->execute([':id' => (int) (corps_json()['id'] ?? 0), ':m' => $module, ':u' => $u['id']]);
            json_reponse(['ok' => true]);

        case 'attente_abandonner':
            if (!$post) break;
            // un panier envoyé à la caisse ne peut être annulé que par la caisse ou par le vendeur qui l'a créé (tant qu'il n'est pas pris)
            $st = getDB()->prepare("UPDATE paniers_attente SET statut = 'abandonne' WHERE id = :id AND module = :m
                                     AND (statut = 'attente' OR (statut = 'encours' AND repris_par = :u))
                                     AND (destination = 'attente' OR cree_par = :u2 OR :caisse = 1)");
            $st->execute([':id' => (int) (corps_json()['id'] ?? 0), ':m' => $module, ':u' => $u['id'], ':u2' => $u['id'], ':caisse' => peut('caisse.encaisser') ? 1 : 0]);
            if (!$st->rowCount()) json_reponse(['ok' => false, 'message' => 'Panier introuvable, déjà encaissé ou pris en charge.'], 409);
            json_reponse(['ok' => true]);

        // ---------------- Annulation d'une facture : facture d'avoir certifiée ----------------
        case 'annuler':
            if (!$post) break;
            if (!peut('ventes.annuler')) json_reponse(['ok' => false, 'message' => 'Annulation réservée à l\'administrateur.'], 403);
            $d = corps_json();
            $motif = texte_ou_null($d['motif'] ?? null, 255);
            if ($motif === null || mb_strlen($motif) < 3) throw new VenteException('Indiquez le motif de l\'annulation.');
            $v = charger_vente((int) ($d['id'] ?? 0));
            if (!$v || !est_type_vente($v['type']) || $v['module'] !== $module) json_reponse(['ok' => false, 'message' => 'Facture introuvable.'], 404);
            $avoirId = creer_avoir((int) $v['id'], $motif, $u['id']);
            json_reponse(['ok' => true, 'vente' => resume_vente(charger_vente($avoirId))]);

        // ---------------- File d'attente du comptoir ----------------
        case 'file_etat':
            $ids = ids_services($module);
            $e = etat_file($ids);
            $st = getDB()->prepare("SELECT t.id, t.code, t.nom, t.nb_appels FROM files_tickets t WHERE t.jour = CURDATE() AND t.statut = 'appele'
                                    AND t.agent_id = :a ORDER BY t.appele_at DESC LIMIT 1");
            $st->execute([':a' => $u['id']]);
            json_reponse(['ok' => true, 'attente' => count($e['attente']), 'courant' => $st->fetch() ?: null, 'actif' => (bool) $ids]);

        case 'file_appeler':
            if (!$post) break;
            $t = appeler_suivant(ids_services($module), $guichet, $u['id']);
            json_reponse(['ok' => true, 'ticket' => $t ? ['id' => (int) $t['id'], 'code' => $t['code'], 'nom' => $t['nom']] : null]);

        case 'file_rappeler':
            if (!$post) break;
            $t = rappeler_ticket((int) (corps_json()['id'] ?? 0), $guichet, $u['id']);
            json_reponse(['ok' => true, 'ticket' => ['id' => (int) $t['id'], 'code' => $t['code']]]);

        case 'file_absent':
            if (!$post) break;
            cloturer_ticket((int) (corps_json()['id'] ?? 0), 'absent');
            json_reponse(['ok' => true]);
    }
    json_reponse(['ok' => false, 'message' => 'Action inconnue.'], 400);
} catch (VenteException | FileException $e) {
    json_reponse(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (Throwable $t) {
    error_log('caisse/api: ' . $t->getMessage());
    json_reponse(['ok' => false, 'message' => 'Erreur interne. Réessayez ou prévenez l\'administrateur.'], 500);
}

/**
 * Un vendeur envoie son panier à la caisse : contrôle des articles et du stock, total indicatif,
 * numéro de bon du jour (annoncé au client, qui le donne à la caisse).
 */
function envoyer_a_la_caisse(string $module, array $d, string $contenu, string $lib, int $userId): array
{
    $c = (array) ($d['contenu'] ?? []);
    $panier = array_map(fn($l) => ['id' => (int) ($l['id'] ?? 0), 'quantite' => (float) ($l['quantite'] ?? 0)], (array) ($c['lignes'] ?? []));
    $db = getDB();
    $db->beginTransaction();
    try {
        $tot = ventiler_taxes(construire_lignes($panier, $module));      // refuse un article inconnu ou en rupture
        $ph = (array) ($c['pharma'] ?? []);
        $pec = !empty($ph['partenaire_id']) ? round($tot['ttc'] * (float) ($ph['taux'] ?? 0) / 100) : 0;
        $client = texte_ou_null($ph['patient'] ?? null, 150) ?? texte_ou_null($d['libelle'] ?? null, 150);
        $st = $db->prepare("SELECT COALESCE(MAX(numero), 0) + 1 FROM paniers_attente
                            WHERE destination = 'caisse' AND module = :m AND DATE(created_at) = CURDATE() FOR UPDATE");
        $st->execute([':m' => $module]);
        $numero = (int) $st->fetchColumn();
        $db->prepare("INSERT INTO paniers_attente (module, libelle, contenu, destination, numero, client, total, ticket_id, cree_par)
                      VALUES (:m, :l, :c, 'caisse', :n, :cl, :t, :tk, :u)")
           ->execute([':m' => $module, ':l' => $lib, ':c' => $contenu, ':n' => $numero, ':cl' => $client, ':t' => $tot['ttc'] - $pec,
                      ':tk' => (int) ($d['ticket_id'] ?? 0) ?: null, ':u' => $userId]);
        $id = (int) $db->lastInsertId();
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    return ['id' => $id, 'numero' => $numero, 'total' => $tot['ttc'] - $pec, 'client' => $client];
}

function exiger_pharmacie(string $module): void
{
    if ($module !== 'pharmacie') json_reponse(['ok' => false, 'message' => 'Action réservée à la pharmacie.'], 400);
}

/** Services de file d'attente rattachés au module de la caisse. */
function ids_services(string $module): array
{
    return array_values(array_map(fn($s) => (int) $s['id'], array_filter(services_file(), fn($s) => $s['module'] === $module)));
}

function resume_vente(array $v): array
{
    return [
        'id'          => (int) $v['id'],
        'numero'      => $v['numero'],
        'total'       => (float) $v['total_ttc'],
        'part_patient'=> (float) $v['part_patient'],
        'part_assureur'=> (float) $v['part_assureur'],
        'recu'        => (float) $v['montant_recu'],
        'rendu'       => (float) $v['monnaie_rendue'],
        'mode'        => $v['mode_paiement'],
        'statut_dgi'  => $v['statut_dgi'],
        'dgi_code'    => $v['dgi_code'] ? code_dgi_affiche($v['dgi_code']) : null,
        'dgi_nim'     => $v['dgi_nim'],
        'dgi_compteurs'=> $v['dgi_compteurs'],
        'canal'       => $v['certif_canal'],
        'dgi_message' => $v['dgi_message'],
    ];
}
