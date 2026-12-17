<?php
/**
 * ============================================================================
 *  Gestion des files d'attente (pharmacie, clinique, caisse)
 * ============================================================================
 *  Borne : le client prend un ticket (P-012) pour un service.
 *  Guichet : l'agent appelle le suivant (prioritaires d'abord, puis ordre
 *  d'arrivée), rappelle, marque absent ou termine.
 *  Écran : affiche les derniers appels (synthèse vocale côté navigateur).
 *  Numérotation remise à zéro chaque jour, par service.
 * ============================================================================
 */
declare(strict_types=1);

const STATUTS_TICKET = ['attente' => 'En attente', 'appele' => 'Appelé', 'termine' => 'Servi', 'absent' => 'Absent', 'annule' => 'Annulé'];

class FileException extends RuntimeException {}

function services_file(bool $actifsSeulement = true): array
{
    $mods = modules_actifs();
    $rows = getDB()->query('SELECT * FROM files_services' . ($actifsSeulement ? ' WHERE actif = 1' : '') . ' ORDER BY ordre, nom')->fetchAll();
    return array_values(array_filter($rows, fn($s) => !$actifsSeulement || in_array($s['module'], $mods, true)));
}

function charger_service_file(int $id): array
{
    $st = getDB()->prepare('SELECT * FROM files_services WHERE id = :id AND actif = 1');
    $st->execute([':id' => $id]);
    $s = $st->fetch();
    if (!$s) throw new FileException('Service introuvable.');
    return $s;
}

/** Émet un ticket (borne ou accueil). */
function emettre_ticket(int $serviceId, bool $prioritaire = false, ?string $nom = null, ?int $patientId = null): array
{
    $s = charger_service_file($serviceId);
    $db = getDB();
    $db->beginTransaction();
    try {
        // verrou sur le service : numérotation sans doublon
        $db->prepare('SELECT id FROM files_services WHERE id = :id FOR UPDATE')->execute([':id' => $serviceId]);
        $st = $db->prepare('SELECT COALESCE(MAX(numero), 0) + 1 FROM files_tickets WHERE service_id = :s AND jour = CURDATE()');
        $st->execute([':s' => $serviceId]);
        $n = (int) $st->fetchColumn();
        $code = sprintf('%s-%03d', $s['prefixe'], $n);
        $db->prepare('INSERT INTO files_tickets (service_id, jour, numero, code, priorite, nom, patient_id) VALUES (:s, CURDATE(), :n, :c, :p, :nom, :pat)')
           ->execute([':s' => $serviceId, ':n' => $n, ':c' => $code, ':p' => $prioritaire ? 1 : 0,
                      ':nom' => $nom !== null && trim($nom) !== '' ? mb_substr(trim($nom), 0, 150) : null, ':pat' => $patientId]);
        $id = (int) $db->lastInsertId();
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    $st = $db->prepare("SELECT COUNT(*) FROM files_tickets WHERE service_id = :s AND jour = CURDATE() AND statut = 'attente' AND id < :id");
    $st->execute([':s' => $serviceId, ':id' => $id]);
    return ['id' => $id, 'code' => $code, 'service' => $s['nom'], 'couleur' => $s['couleur'], 'prioritaire' => $prioritaire,
            'devant' => (int) $st->fetchColumn(), 'heure' => date('H:i')];
}

function charger_ticket(int $id): ?array
{
    $st = getDB()->prepare('SELECT t.*, s.nom AS service, s.prefixe, s.module, s.couleur FROM files_tickets t
                            JOIN files_services s ON s.id = t.service_id WHERE t.id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: null;
}

/**
 * Appelle le ticket suivant d'un ou plusieurs services pour un guichet.
 * Le ticket en cours du guichet (appelé, non clos) est d'abord marqué servi.
 */
function appeler_suivant(array $serviceIds, string $guichet, int $agentId): ?array
{
    $serviceIds = array_values(array_filter(array_map('intval', $serviceIds)));
    if (!$serviceIds) throw new FileException('Choisissez au moins un service.');
    $guichet = mb_substr(trim($guichet) ?: 'Guichet', 0, 30);
    $db = getDB();
    $db->beginTransaction();
    try {
        $db->prepare("UPDATE files_tickets SET statut = 'termine', termine_at = NOW()
                      WHERE jour = CURDATE() AND statut = 'appele' AND guichet = :g AND agent_id = :a")
           ->execute([':g' => $guichet, ':a' => $agentId]);
        $in = implode(',', $serviceIds);
        $t = $db->query("SELECT id FROM files_tickets WHERE jour = CURDATE() AND statut = 'attente' AND service_id IN ($in)
                         ORDER BY priorite DESC, id LIMIT 1 FOR UPDATE")->fetchColumn();
        if ($t) {
            $db->prepare("UPDATE files_tickets SET statut = 'appele', guichet = :g, agent_id = :a, appele_at = NOW(), nb_appels = nb_appels + 1
                          WHERE id = :id")->execute([':g' => $guichet, ':a' => $agentId, ':id' => $t]);
        }
        $db->commit();
    } catch (Throwable $t2) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t2;
    }
    return $t ? charger_ticket((int) $t) : null;
}

/** Rappelle le ticket (re-diffusion sur l'écran). */
function rappeler_ticket(int $id, string $guichet, int $agentId): array
{
    $t = charger_ticket($id);
    if (!$t || !in_array($t['statut'], ['appele', 'absent'], true)) throw new FileException('Ticket non appelé.');
    getDB()->prepare("UPDATE files_tickets SET statut = 'appele', guichet = :g, agent_id = :a, appele_at = NOW(), nb_appels = nb_appels + 1 WHERE id = :id")
           ->execute([':g' => mb_substr(trim($guichet) ?: 'Guichet', 0, 30), ':a' => $agentId, ':id' => $id]);
    return charger_ticket($id);
}

/** Clôt un ticket : termine | absent | annule. */
function cloturer_ticket(int $id, string $statut, ?int $venteId = null): void
{
    if (!in_array($statut, ['termine', 'absent', 'annule'], true)) throw new FileException('Statut invalide.');
    $t = charger_ticket($id);
    if (!$t) throw new FileException('Ticket introuvable.');
    getDB()->prepare('UPDATE files_tickets SET statut = :s, termine_at = NOW(), vente_id = COALESCE(:v, vente_id) WHERE id = :id')
           ->execute([':s' => $statut, ':v' => $venteId, ':id' => $id]);
}

/** État de la file du jour (guichet / tableau de bord). */
function etat_file(array $serviceIds = []): array
{
    $db = getDB();
    $filtre = $serviceIds ? ' AND t.service_id IN (' . implode(',', array_map('intval', $serviceIds)) . ')' : '';
    $attente = $db->query("SELECT t.id, t.code, t.priorite, t.nom, t.created_at, s.nom AS service, s.couleur,
                                  TIMESTAMPDIFF(MINUTE, t.created_at, NOW()) AS minutes
                           FROM files_tickets t JOIN files_services s ON s.id = t.service_id
                           WHERE t.jour = CURDATE() AND t.statut = 'attente' $filtre ORDER BY t.priorite DESC, t.id")->fetchAll();
    $stats = $db->query("SELECT COUNT(*) AS emis, SUM(statut = 'termine') AS servis, SUM(statut = 'absent') AS absents,
                                ROUND(AVG(CASE WHEN appele_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, created_at, appele_at) END) / 60, 1) AS attente_moy
                         FROM files_tickets t WHERE jour = CURDATE() $filtre")->fetch();
    return ['attente' => $attente, 'stats' => array_map(fn($v) => $v === null ? 0 : $v, $stats)];
}

/** Données de l'écran d'appel : derniers tickets appelés + nombre en attente par service. */
function etat_ecran(?string $module = null): array
{
    $db = getDB();
    $filtre = $module ? ' AND s.module = ' . $db->quote($module) : '';
    $appels = $db->query("SELECT t.id, t.code, t.guichet, t.nb_appels, t.appele_at, s.nom AS service, s.couleur
                          FROM files_tickets t JOIN files_services s ON s.id = t.service_id
                          WHERE t.jour = CURDATE() AND t.statut = 'appele' $filtre ORDER BY t.appele_at DESC LIMIT 8")->fetchAll();
    $services = $db->query("SELECT s.id, s.nom, s.prefixe, s.couleur, SUM(t.statut = 'attente') AS en_attente
                            FROM files_services s LEFT JOIN files_tickets t ON t.service_id = s.id AND t.jour = CURDATE()
                            WHERE s.actif = 1 $filtre GROUP BY s.id ORDER BY s.ordre, s.nom")->fetchAll();
    return ['appels' => $appels, 'services' => $services, 'heure' => date('H:i')];
}
