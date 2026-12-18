<?php
/**
 * Factures & situation : filtres communs à la liste (factures/index.php) et aux
 * rapports imprimables (factures/rapport.php).
 * Montants : un avoir (FA) est stocké en positif et compté en NÉGATIF (net = FV − FA).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
require_once __DIR__ . '/../includes/certification.php';

/** Modules dont l'utilisateur peut consulter les factures. */
function modules_factures(): array
{
    if (peut('admin')) return modules_actifs();
    return array_values(array_filter(modules_actifs(), fn($m) => match ($m) {
        'alimentation' => peut('caisse.alimentation') && peut('caisse.encaisser'),
        'pharmacie'    => peut('caisse.pharmacie') && peut('caisse.encaisser'),
        'clinique'     => peut('clinique.facturer'),
        'facturation'  => peut('facturation.factures'),
        default        => false,
    }));
}

/**
 * Lit les filtres de la requête.
 * @return array{f: array, where: string, par: array}
 */
function filtres_factures(): array
{
    $mods = modules_factures();
    $g = $_GET;
    $f = [
        'du'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', $g['du'] ?? '') ? $g['du'] : date('Y-m-d'),
        'au'      => preg_match('/^\d{4}-\d{2}-\d{2}$/', $g['au'] ?? '') ? $g['au'] : date('Y-m-d'),
        'module'  => in_array($g['module'] ?? '', $mods, true) ? $g['module'] : '',
        'caissier'=> (int) ($g['caissier'] ?? 0),
        'type'    => isset(TYPES_FACTURE[$g['type'] ?? '']) ? $g['type'] : '',
        'etat'    => in_array($g['etat'] ?? '', ['nc', 'annulees'], true) ? $g['etat'] : '',
        'q'       => trim(mb_substr((string) ($g['q'] ?? ''), 0, 60)),
    ];
    if ($f['au'] < $f['du']) [$f['du'], $f['au']] = [$f['au'], $f['du']];
    $w = ['DATE(v.created_at) BETWEEN :du AND :au'];
    $p = [':du' => $f['du'], ':au' => $f['au']];
    if ($f['module']) {
        $w[] = 'v.module = :mod'; $p[':mod'] = $f['module'];
    } else {
        // jamais les factures d'un module non autorisé
        $w[] = $mods ? "v.module IN ('" . implode("','", $mods) . "')" : '0';
    }
    if ($f['caissier']) { $w[] = 'v.vendeur_id = :cai'; $p[':cai'] = $f['caissier']; }
    if ($f['type'])     { $w[] = 'v.type = :typ';      $p[':typ'] = $f['type']; }
    if ($f['etat'] === 'nc')       $w[] = "v.statut_dgi <> 'certifiee'";
    if ($f['etat'] === 'annulees') $w[] = "v.type IN ('FV','FT','EV','ET') AND (v.avoir_id IS NOT NULL OR EXISTS (SELECT 1 FROM ventes x WHERE x.vente_origine_id = v.id))";
    if ($f['q'] !== '') {
        $w[] = '(v.numero LIKE :q1 OR v.client_nom LIKE :q2 OR v.dgi_code LIKE :q3)';
        $p += [':q1' => '%' . $f['q'] . '%', ':q2' => '%' . $f['q'] . '%', ':q3' => '%' . $f['q'] . '%'];
    }
    return ['f' => $f, 'where' => implode(' AND ', $w), 'par' => $p];
}

/** Paramètres d'URL des filtres (pour liens, pagination, impression). */
function query_filtres(array $f, array $plus = []): string
{
    return http_build_query(array_filter($f + $plus, fn($v) => $v !== '' && $v !== 0 && $v !== null));
}

function lignes_sql(string $sql, array $par): array
{
    $st = getDB()->prepare($sql);
    $st->execute($par);
    return $st->fetchAll();
}

const SIGNE = "(CASE WHEN v.type IN ('FA','EA') THEN -1 ELSE 1 END)";

/** Synthèse de la sélection : brut, avoirs, net, TVA, encaissé, à crédit (factures clients), ISB, tiers payant, non certifiées. */
function synthese_factures(string $where, array $par): array
{
    $s = SIGNE;
    return lignes_sql("SELECT SUM(v.type IN ('FV','FT','EV','ET')) nb_fv, SUM(v.type IN ('FA','EA')) nb_fa,
                              COALESCE(SUM(CASE WHEN v.type IN ('FV','FT','EV','ET') THEN v.total_ttc END), 0) brut,
                              COALESCE(SUM(CASE WHEN v.type IN ('FA','EA') THEN v.total_ttc END), 0) avoirs,
                              COALESCE(SUM($s * v.total_ttc), 0) net, COALESCE(SUM($s * v.total_ht), 0) ht, COALESCE(SUM($s * v.total_tva), 0) tva,
                              COALESCE(SUM(CASE WHEN v.mode_paiement <> 'credit' THEN $s * v.part_patient END), 0) encaisse,
                              COALESCE(SUM(CASE WHEN v.mode_paiement = 'credit' THEN $s * v.part_patient END), 0) credit,
                              COALESCE(SUM($s * v.isb_montant), 0) isb, COALESCE(SUM($s * v.part_assureur), 0) tiers,
                              SUM(v.statut_dgi <> 'certifiee') nc
                       FROM ventes v WHERE $where", $par)[0];
}

/** Caissiers ayant émis des documents (pour le filtre). */
function caissiers_factures(): array
{
    return getDB()->query("SELECT DISTINCT u.id, CONCAT(u.prenom, ' ', u.nom) nom FROM utilisateurs u JOIN ventes v ON v.vendeur_id = u.id ORDER BY nom")->fetchAll();
}
