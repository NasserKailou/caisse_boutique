<?php
/**
 * ============================================================================
 *  Moteur de certification des factures — commun aux trois modules
 * ============================================================================
 *  Quatre canaux, choisis dans Administration › Certification :
 *
 *    mcf       MCF physique de l'établissement (pilote Niger_Driver, fichiers)
 *    emcf      API e-MCF / e-SECeF de la DGI (HTTP JSON)
 *    mcf_sim   MCF simulé   (même format de fichiers, sans boîtier)
 *    emcf_sim  e-MCF simulé (même contrat d'API, sans réseau)
 *
 *  Environnement :
 *    TEST        tous les canaux sont autorisés ;
 *    PRODUCTION  seuls les canaux réels (mcf, emcf) : aucune facture simulée.
 *
 *  Règles :
 *    - une facture est TOUJOURS enregistrée avant la certification ; en cas
 *      d'échec elle reste « en attente / échec » et est réémise plus tard, avec
 *      le même numéro (jamais de doublon : le MCF renvoie sa réponse tardive) ;
 *    - un avoir (FA) est certifié par le même canal que sa facture d'origine ;
 *    - chaque échange est journalisé (table certif_journal).
 * ============================================================================
 */
declare(strict_types=1);

require_once __DIR__ . '/mcf.php';
require_once __DIR__ . '/dgi_client.php';

const CANAUX_CERTIFICATION = [
    'mcf'      => 'MCF physique (boîtier + pilote Niger_Driver)',
    'emcf'     => 'API e-MCF de la DGI (en ligne)',
    'mcf_sim'  => 'MCF simulé (tests, sans boîtier)',
    'emcf_sim' => 'API e-MCF simulée (tests, sans réseau)',
];

function canal_simule(?string $canal): bool
{
    return in_array($canal, ['mcf_sim', 'emcf_sim'], true);
}

function canal_libelle(?string $canal): string
{
    return CANAUX_CERTIFICATION[$canal] ?? '—';
}

function certif_production(): bool
{
    return param('certif_environnement', 'TEST') === 'PRODUCTION';
}

/** Canal configuré. */
function certif_canal(): string
{
    $c = (string) param('certif_canal', 'emcf_sim');
    return isset(CANAUX_CERTIFICATION[$c]) ? $c : 'emcf_sim';
}

/** Code SECeF/DGI lisible (signature MCF regroupée par 4). */
function code_dgi_affiche(?string $code): string
{
    if (!$code) return '';
    if (str_contains($code, '-')) return $code;
    return implode('-', str_split($code, 4));
}

// ---------------------------------------------------------------------
//  Construction des documents pour chaque canal
// ---------------------------------------------------------------------

/**
 * Lignes prêtes à certifier : prix unitaire NET (remise incluse), totaux entiers.
 * Prix exprimés selon le mode de la facture : TTC (caisse) ou HT (factures clients).
 * 'ts' : taxe spécifique par unité (hors TVA).
 */
function lignes_certification(array $v): array
{
    $ht  = ($v['mode_prix'] ?? 'TTC') === 'HT';
    $out = [];
    foreach ($v['lignes'] as $l) {
        $qte = (float) $l['quantite'];
        $ttc = (int) round((float) ($ht ? $l['montant_ht'] : $l['montant_ttc']));   // montant de référence de la ligne
        $pu  = (int) round((float) ($ht ? $l['prix_unitaire_ht'] : $l['prix_unitaire']));
        $tsU = (float) ($l['ts_unitaire'] ?? 0);
        $tsL = (int) round((float) ($l['taxe_specifique'] ?? 0));
        $nom = $l['designation'];
        // Remise ou prix au poids : prix unitaire × quantité doit retomber sur le total
        if ((float) $l['remise'] > 0 || abs($pu * $qte - $ttc) > 0.5) {
            $puNet = $qte > 0 ? $ttc / $qte : $ttc;
            if (floor($qte) == $qte && abs(round($puNet) * $qte - $ttc) < 0.5) {
                $pu = (int) round($puNet);
            } else {
                $nom .= ' (' . rtrim(rtrim(number_format($qte, 3, ',', ''), '0'), ',') . ' ' . ($l['unite'] === 'piece' ? 'u' : $l['unite']) . ')';
                $qte = 1;
                $pu  = $ttc;
                $tsU = $tsL;
            }
        }
        if ($tsU > 0 && abs($tsU * $qte - $tsL) > 0.5) $tsU = $qte > 0 ? $tsL / $qte : $tsL;
        $out[] = ['nom' => $nom, 'code' => $l['code_barre'] ?? null, 'groupe' => $l['groupe_taxe'],
                  'taux' => (float) $l['taux_tva'], 'pu' => $pu, 'qte' => $qte, 'total' => (int) round($pu * $qte),
                  'ts' => (int) round($tsU)];
    }
    return $out;
}

/** Règlements : part du tiers payant + part du client (somme = total TTC + précompte ISB). */
function paiements_certification(array $v): array
{
    $total = (int) round((float) $v['total_ttc'] + (float) ($v['isb_montant'] ?? 0));
    $pec   = min((int) round((float) $v['part_assureur']), $total);
    $p = [];
    if ($pec > 0) $p[] = ['mode' => 'tiers_payant', 'montant' => $pec];
    if ($total - $pec > 0) {
        $mode = $v['mode_paiement'] === 'tiers_payant' ? 'especes' : $v['mode_paiement'];
        $p[] = ['mode' => $mode, 'montant' => $total - $pec];
    }
    return $p;
}

function nom_client_facture(array $v): string
{
    return trim((string) (($v['client_nom'] ?? '') ?: ($v['patient_nom'] ?? '')));
}

function mcf_construire(array $v): McfFacture
{
    $f = new McfFacture($v['numero'], $v['type'], $v['vendeur'], (string) param('nif', ''), (string) param('mcf_isf', ''));
    $f->client(nom_client_facture($v), ($v['client_tel'] ?? '') ?: ($v['patient_tel'] ?? ''), $v['client_nif'] ?? '', $v['patient_adresse'] ?? '');
    $f->modePrix($v['mode_prix'] ?? 'TTC')->isb((float) ($v['isb_montant'] ?? 0) > 0 ? (float) $v['isb_taux'] : 0);
    if (est_avoir($v['type'])) {
        $nim = preg_replace('/-\d+$/', '', (string) $v['dgi_nim_origine']);
        $f->reference($nim . '-' . $v['dgi_cpt_type_origine'] . '-' . $v['dgi_cpt_total_origine']);
    }
    foreach (lignes_certification($v) as $l) {
        $f->ligne($l['nom'], $l['groupe'], $l['taux'], $l['pu'], $l['qte'], $l['ts']);
    }
    foreach (paiements_certification($v) as $p) {
        $f->paiement(MCF_CODES_PAIEMENT[$p['mode']] ?? 'E', $p['montant']);
    }
    if ((float) $v['part_assureur'] > 0) {
        $f->commentaire('B', 'Prise en charge : ' . ($v['partenaire_nom'] ?? 'tiers payant') . ' à ' . fmt_taux($v['taux_couverture']));
        $f->commentaire('C', 'Montant pris en charge : ' . (int) round((float) $v['part_assureur']));
        $f->commentaire('D', 'Montant payé par le patient : ' . (int) round((float) $v['part_patient']));
    }
    $f->commentaire('G', (string) param('boutique_slogan', ''));
    if (est_avoir($v['type'])) {
        $f->commentaire('H', libelle_type_facture($v['type']) . ' : annule la facture ' . $v['numero_origine']);
    } elseif ($v['module'] === 'clinique') {
        $f->commentaire('H', (string) param('clinique_mention_recu', 'Reçu valable 10 jours'));
    }
    return $f;
}

/** Facture au format JSON de l'API e-MCF. */
function facture_dgi(array $v): array
{
    $f = [
        'nif'       => (string) param('nif', ''),
        'type'      => $v['type'],
        'reference' => $v['numero'],
        'priceMode' => $v['mode_prix'] ?? 'TTC',
        'operator'  => ['id' => (string) $v['vendeur_id'], 'name' => $v['vendeur']],
        'client'    => ['name' => nom_client_facture($v) ?: null, 'nif' => ($v['client_nif'] ?? null) ?: null,
                        'contact' => (($v['client_tel'] ?? '') ?: ($v['patient_tel'] ?? null)) ?: null],
        'items'     => array_map(fn($l) => [
            'code'     => $l['code'],
            'name'     => $l['nom'],
            'price'    => $l['pu'],
            'quantity' => $l['qte'],
            'taxGroup' => $l['groupe'],
        ] + ($l['ts'] > 0 ? ['specificTax' => $l['ts']] : []), lignes_certification($v)),
        'payment'   => array_map(fn($p) => ['name' => strtoupper($p['mode']), 'amount' => $p['montant']], paiements_certification($v)),
    ];
    if ((float) ($v['isb_montant'] ?? 0) > 0) {
        $f['isb'] = ['rate' => (float) $v['isb_taux']];
    }
    if (est_avoir($v['type'])) {
        $f['originalInvoiceCode'] = $v['dgi_code_origine'];
    }
    return $f;
}

// ---------------------------------------------------------------------
//  Certification par canal
// ---------------------------------------------------------------------

/**
 * @return array{ok:bool, message?:string, delai?:bool, requete:string, reponse:?string, data?:array}
 *   data : uid, code, nim, compteurs, cpt_type, cpt_total, date, qr, signature
 */
function certifier_par_canal(string $canal, array $v): array
{
    if (in_array($canal, ['mcf', 'mcf_sim'], true)) {
        $doc = mcf_construire($v);
        $emulateur = null;
        if ($canal === 'mcf_sim') {
            require_once APP_ROOT . '/dgi_simulateur/McfSimulateur.php';
            $emulateur = static fn(string $dir, string $base) => (new McfSimulateur())->traiterFichier($dir, $base);
        }
        try {
            $r = McfPasserelle::depuisParametres($emulateur)->envoyer($doc);
        } catch (McfException $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'delai' => $e->delai, 'requete' => $doc->contenu(), 'reponse' => null];
        }
        if ($r->type !== $v['type']) {
            return ['ok' => false, 'message' => "Réponse du MCF pour un type inattendu ({$r->type}).", 'requete' => $doc->contenu(), 'reponse' => $r->brut];
        }
        return ['ok' => true, 'requete' => $doc->contenu(), 'reponse' => $r->brut, 'data' => [
            'uid' => null, 'code' => $r->signature, 'nim' => $r->nim,
            'compteurs' => "{$r->cptType}/{$r->cptTotal} {$r->type}", 'cpt_type' => $r->cptType, 'cpt_total' => $r->cptTotal,
            'date' => $r->dateSql(), 'qr' => $r->qr(), 'signature' => $r->signature,
        ]];
    }

    // API e-MCF (réelle ou simulée)
    $doc = facture_dgi($v);
    $res = DgiClient::pourCanal($canal)->certifier($doc);
    $req = json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if (!$res['ok']) {
        return ['ok' => false, 'message' => $res['message'], 'delai' => !empty($res['delai']), 'requete' => $req, 'reponse' => $res['brut'] ?? null];
    }
    $d = $res['data'];
    // Compteurs e-MCF « total/parType TYPE » → « parType/total TYPE » (présentation MCF)
    $cptType = $cptTotal = null;
    if (preg_match('#^(\d+)/(\d+)\s+([A-Z]{2})$#', (string) $d['counters'], $m)) {
        [$cptTotal, $cptType] = [(int) $m[1], (int) $m[2]];
    }
    return ['ok' => true, 'requete' => $req, 'reponse' => json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'data' => [
        'uid' => $d['uid'], 'code' => $d['codeDGI'], 'nim' => $d['nim'],
        'compteurs' => $cptType !== null ? "$cptType/$cptTotal {$v['type']}" : (string) $d['counters'],
        'cpt_type' => $cptType, 'cpt_total' => $cptTotal,
        'date' => $d['dateTime'], 'qr' => $d['qrCode'], 'signature' => $d['signature'],
    ]];
}

function journaliser_certification(array $v, string $canal, array $res, int $ms): void
{
    try {
        getDB()->prepare('INSERT INTO certif_journal (vente_id, numero, type, canal, statut, requete, reponse, message, duree_ms, utilisateur_id)
                          VALUES (:v, :n, :t, :c, :s, :q, :r, :m, :d, :u)')
               ->execute([':v' => $v['id'], ':n' => $v['numero'], ':t' => $v['type'], ':c' => $canal,
                          ':s' => $res['ok'] ? 'certifiee' : (!empty($res['delai']) ? 'delai' : 'erreur'),
                          ':q' => $res['requete'] ?? null, ':r' => $res['reponse'] ?? null,
                          ':m' => isset($res['message']) ? mb_substr((string) $res['message'], 0, 500) : null,
                          ':d' => $ms, ':u' => $_SESSION['uid'] ?? null]);
    } catch (Throwable $t) {
        error_log('certif_journal: ' . $t->getMessage());
    }
}

/** État du canal configuré (pastille de la caisse, tableau de bord). */
function certif_statut(): array
{
    $canal = certif_canal();
    $base = ['canal' => $canal, 'libelle' => canal_libelle($canal), 'simulation' => canal_simule($canal),
             'production' => certif_production(), 'nim' => null];
    if (certif_production() && canal_simule($canal)) {
        return ['ok' => false, 'message' => 'Canal simulé interdit en production : choisissez le MCF ou l\'API DGI.'] + $base;
    }
    if (in_array($canal, ['mcf', 'mcf_sim'], true)) {
        $e = McfPasserelle::depuisParametres()->etat();
        if ($canal === 'mcf_sim' && param('mcf_sim_hors_ligne', '0') === '1') {
            return ['ok' => false, 'message' => 'MCF simulé débranché (panne simulée)'] + $base;
        }
        $msg = $e['ok'] ? ($canal === 'mcf' ? 'MCF : dossier d\'échange prêt' : 'MCF simulé prêt') : 'Dossier d\'échange MCF inaccessible';
        if ($e['en_attente'] > 0) $msg .= " — {$e['en_attente']} fichier(s) non pris par le pilote";
        return ['ok' => $e['ok'] && $e['en_attente'] === 0, 'message' => $msg, 'dossier' => $e['dossier'],
                'nim' => (string) param('mcf_nim', '')] + $base;
    }
    $s = DgiClient::pourCanal($canal)->statut();
    return ['ok' => $s['ok'], 'nim' => $s['data']['nim'] ?? null,
            'message' => $s['ok'] ? 'API DGI disponible' : ($s['data']['errorDesc'] ?? 'API DGI indisponible')] + $base;
}
