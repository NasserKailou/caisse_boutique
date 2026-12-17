<?php
/**
 * API JSON de la file d'attente (borne, écran d'appel, guichet).
 *   GET  ?action=ecran[&module=]                 → derniers appels + nombre en attente par service
 *   POST ?action=emettre {service_id, prioritaire, nom}          (file.borne)
 *   GET  ?action=guichet&services=1,2            → file en attente + ticket en cours de l'agent (file.guichet)
 *   POST ?action=appeler {services:[..], guichet}               (file.guichet)
 *   POST ?action=rappeler {id} · ?action=cloturer {id, statut}  (file.guichet)
 * Les POST exigent l'en-tête X-CSRF-Token.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/file_attente.php';

$action = $_GET['action'] ?? '';
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$u = exiger_perm(...match ($action) {
    'emettre' => ['file.borne'],
    'ecran'   => ['file.guichet', 'file.borne'],
    default   => ['file.guichet'],
});
if ($post) csrf_verifier();

/** Services autorisés pour la requête (liste d'ids filtrée par les services actifs). */
function services_demandes(mixed $brut): array
{
    $ids = is_array($brut) ? $brut : explode(',', (string) $brut);
    $actifs = array_map(fn($s) => (int) $s['id'], services_file());
    return array_values(array_intersect($actifs, array_map('intval', $ids)));
}

/** Ticket en cours (appelé) de l'agent connecté. */
function ticket_courant(int $agentId): ?array
{
    $st = getDB()->prepare("SELECT t.id, t.code, t.nom, t.nb_appels, t.guichet, t.priorite, s.nom AS service, s.couleur
                            FROM files_tickets t JOIN files_services s ON s.id = t.service_id
                            WHERE t.jour = CURDATE() AND t.statut = 'appele' AND t.agent_id = :a ORDER BY t.appele_at DESC LIMIT 1");
    $st->execute([':a' => $agentId]);
    return $st->fetch() ?: null;
}

try {
    switch ($action) {
        case 'ecran':
            $m = $_GET['module'] ?? '';
            json_reponse(['ok' => true] + etat_ecran(in_array($m, modules_actifs(), true) ? $m : null));

        case 'emettre':
            if (!$post) break;
            $d = corps_json();
            $t = emettre_ticket((int) ($d['service_id'] ?? 0), !empty($d['prioritaire']), isset($d['nom']) ? (string) $d['nom'] : null);
            audit('ticket_file', $t['code'] . ($t['prioritaire'] ? ' (prioritaire)' : ''));
            json_reponse(['ok' => true, 'ticket' => $t]);

        case 'guichet':
            $ids = services_demandes($_GET['services'] ?? '');
            $e = $ids ? etat_file($ids) : ['attente' => [], 'stats' => ['emis' => 0, 'servis' => 0, 'absents' => 0, 'attente_moy' => 0]];
            json_reponse(['ok' => true, 'attente' => $e['attente'], 'stats' => $e['stats'], 'courant' => ticket_courant($u['id'])]);

        case 'appeler':
            if (!$post) break;
            $d = corps_json();
            $guichet = mb_substr(trim((string) ($d['guichet'] ?? '')) ?: ($u['guichet'] ?? '') ?: 'Guichet', 0, 30);
            $_SESSION['guichet'] = $guichet;
            $t = appeler_suivant(services_demandes($d['services'] ?? []), $guichet, $u['id']);
            json_reponse(['ok' => true, 'ticket' => $t]);

        case 'rappeler':
            if (!$post) break;
            $d = corps_json();
            $guichet = trim((string) ($d['guichet'] ?? '')) ?: ($u['guichet'] ?? '') ?: 'Guichet';
            json_reponse(['ok' => true, 'ticket' => rappeler_ticket((int) ($d['id'] ?? 0), $guichet, $u['id'])]);

        case 'cloturer':
            if (!$post) break;
            $d = corps_json();
            cloturer_ticket((int) ($d['id'] ?? 0), (string) ($d['statut'] ?? 'termine'));
            json_reponse(['ok' => true]);
    }
    json_reponse(['ok' => false, 'message' => 'Action inconnue.'], 400);
} catch (FileException $e) {
    json_reponse(['ok' => false, 'message' => $e->getMessage()], 422);
} catch (Throwable $t) {
    error_log('file/api: ' . $t->getMessage());
    json_reponse(['ok' => false, 'message' => 'Erreur interne.'], 500);
}
