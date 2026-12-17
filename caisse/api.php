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
 *   GET  ?action=attente_liste          → paniers mis en attente
 *   POST ?action=attente_mettre|attente_reprendre|attente_abandonner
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
            if (!$v || ($v['vendeur_id'] != $u['id'] && $u['role'] !== 'admin')) {
                json_reponse(['ok' => false, 'message' => 'Vente introuvable.'], 404);
            }
            json_reponse(['ok' => true, 'vente' => resume_vente(certifier_vente($id))]);

        case 'journee':
            $db = getDB();
            $st = $db->prepare("SELECT mode_paiement, COUNT(*) nb, COALESCE(SUM(part_patient), 0) total, COALESCE(SUM(part_assureur), 0) assureur
                                FROM ventes WHERE vendeur_id = :u AND module = :m AND type = 'FV' AND avoir_id IS NULL
                                AND DATE(created_at) = CURDATE() GROUP BY mode_paiement");
            $st->execute([':u' => $u['id'], ':m' => $module]);
            $modes = $st->fetchAll();
            $st = $db->prepare("SELECT id, numero, type, total_ttc, part_patient, part_assureur, mode_paiement, statut_dgi, avoir_id, created_at
                                FROM ventes WHERE vendeur_id = :u AND module = :m AND DATE(created_at) = CURDATE() ORDER BY id DESC LIMIT 50");
            $st->execute([':u' => $u['id'], ':m' => $module]);
            json_reponse(['ok' => true, 'modes' => $modes, 'ventes' => $st->fetchAll()]);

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
                                    LEFT JOIN utilisateurs u ON u.id = a.cree_par WHERE a.module = :m AND a.statut = 'attente' ORDER BY a.id DESC LIMIT 30");
            $st->execute([':m' => $module]);
            json_reponse(['ok' => true, 'paniers' => $st->fetchAll()]);

        case 'attente_mettre':
            if (!$post) break;
            $d = corps_json();
            $contenu = json_encode($d['contenu'] ?? [], JSON_UNESCAPED_UNICODE);
            if (strlen($contenu) > 200000 || empty($d['contenu']['lignes'])) throw new VenteException('Panier vide ou trop volumineux.');
            $lib = texte_ou_null($d['libelle'] ?? null, 150) ?? ('Panier de ' . date('H:i'));
            getDB()->prepare('INSERT INTO paniers_attente (module, libelle, contenu, ticket_id, cree_par) VALUES (:m, :l, :c, :t, :u)')
                   ->execute([':m' => $module, ':l' => $lib, ':c' => $contenu, ':t' => (int) ($d['ticket_id'] ?? 0) ?: null, ':u' => $u['id']]);
            json_reponse(['ok' => true]);

        case 'attente_reprendre':
            if (!$post) break;
            $id = (int) (corps_json()['id'] ?? 0);
            $st = getDB()->prepare("SELECT * FROM paniers_attente WHERE id = :id AND module = :m AND statut = 'attente'");
            $st->execute([':id' => $id, ':m' => $module]);
            $p = $st->fetch();
            if (!$p) json_reponse(['ok' => false, 'message' => 'Panier introuvable ou déjà repris.'], 404);
            json_reponse(['ok' => true, 'panier' => ['id' => (int) $p['id'], 'contenu' => json_decode($p['contenu'], true)]]);

        case 'attente_abandonner':
            if (!$post) break;
            getDB()->prepare("UPDATE paniers_attente SET statut = 'abandonne' WHERE id = :id AND module = :m AND statut = 'attente'")
                   ->execute([':id' => (int) (corps_json()['id'] ?? 0), ':m' => $module]);
            json_reponse(['ok' => true]);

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
