<?php
/**
 * API JSON de la caisse.
 *   GET  ?action=scan&code=…        → produit correspondant au code-barres
 *   GET  ?action=recherche&q=…      → recherche par nom / code
 *   GET  ?action=journee            → ventes du jour du caissier connecté
 *   GET  ?action=dgi                → état du service de certification
 *   POST ?action=vendre             → enregistre + certifie une vente   (JSON, en-tête X-CSRF-Token)
 *   POST ?action=certifier          → relance la certification d'une vente
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/ventes.php';

$_SERVER['HTTP_ACCEPT'] = 'application/json';      // réponses d'erreur d'auth en JSON
$u = exiger_role('vendeur');
$action = (string) ($_GET['action'] ?? '');
$post   = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) {
    csrf_verifier();
}
session_write_close();                              // libère le verrou de session (requêtes parallèles)

try {
    switch ($action) {
        case 'scan':
            $res = decoder_code((string) ($_GET['code'] ?? ''));
            if (!$res) {
                json_reponse(['ok' => false, 'message' => 'Produit inconnu : ' . mb_substr((string) ($_GET['code'] ?? ''), 0, 32)], 404);
            }
            json_reponse(['ok' => true, 'produit' => produit_public($res['produit']), 'quantite' => $res['quantite']]);

        case 'recherche':
            json_reponse(['ok' => true, 'produits' => rechercher_produits((string) ($_GET['q'] ?? ''))]);

        case 'vendre':
            if (!$post) break;
            $d  = corps_json();
            $id = enregistrer_vente((array) ($d['panier'] ?? []), (array) ($d['paiement'] ?? []), (array) ($d['client'] ?? []), $u['id']);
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
            $st = $db->prepare("SELECT mode_paiement, COUNT(*) nb, COALESCE(SUM(total_ttc), 0) total FROM ventes
                                WHERE vendeur_id = :u AND type = 'FV' AND avoir_id IS NULL AND DATE(created_at) = CURDATE()
                                GROUP BY mode_paiement");
            $st->execute([':u' => $u['id']]);
            $modes = $st->fetchAll();
            $st = $db->prepare("SELECT id, numero, type, total_ttc, mode_paiement, statut_dgi, avoir_id, created_at FROM ventes
                                WHERE vendeur_id = :u AND DATE(created_at) = CURDATE() ORDER BY id DESC LIMIT 50");
            $st->execute([':u' => $u['id']]);
            json_reponse(['ok' => true, 'modes' => $modes, 'ventes' => $st->fetchAll()]);

        case 'dgi':
            $s = DgiClient::depuisParametres()->statut();
            json_reponse(['ok' => $s['ok'], 'nim' => $s['data']['nim'] ?? null,
                          'message' => $s['ok'] ? 'Certification disponible' : ($s['data']['errorDesc'] ?? 'Service indisponible')]);
    }
    json_reponse(['ok' => false, 'message' => 'Action inconnue.'], 400);
} catch (VenteException $e) {
    json_reponse(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (Throwable $t) {
    error_log('caisse/api: ' . $t->getMessage());
    json_reponse(['ok' => false, 'message' => 'Erreur interne. Réessayez ou prévenez l\'administrateur.'], 500);
}

function resume_vente(array $v): array
{
    return [
        'id'         => (int) $v['id'],
        'numero'     => $v['numero'],
        'total'      => (float) $v['total_ttc'],
        'recu'       => (float) $v['montant_recu'],
        'rendu'      => (float) $v['monnaie_rendue'],
        'mode'       => $v['mode_paiement'],
        'statut_dgi' => $v['statut_dgi'],
        'dgi_code'   => $v['dgi_code'],
        'dgi_message'=> $v['dgi_message'],
    ];
}
