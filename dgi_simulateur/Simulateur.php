<?php
/**
 * ============================================================================
 *  SIMULATEUR DGI — Système Électronique Certifié de Facturation (SECeF)
 * ============================================================================
 *  Reproduit le fonctionnement d'une API de certification de factures de type
 *  « e-MCF » (module de contrôle de facturation en ligne) :
 *
 *    1. POST /invoice               → la DGI contrôle la facture, recalcule les
 *                                     taxes et renvoie un « uid » en attente.
 *    2. PUT  /invoice/{uid}/confirm → la DGI attribue les compteurs, le code de
 *                                     certification, la signature et le QR code.
 *       PUT  /invoice/{uid}/cancel  → abandon d'une demande non confirmée.
 *    3. GET  /status                → état du service et du module (NIM).
 *       GET  /invoice/{uid}         → consultation d'une demande.
 *       GET  /verify/{code}         → vérification publique d'une facture.
 *
 *  Authentification : en-tête « Authorization: Bearer <jeton> ».
 *  AUCUNE valeur fiscale : les codes commencent par « SIM- ».
 * ============================================================================
 */
declare(strict_types=1);

final class DgiSimulateur
{
    public const VERSION       = '1.0-sim';
    private const EXPIRATION_S = 300;   // une demande non confirmée expire après 5 min

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? getDB();
    }

    /**
     * Traite une requête et renvoie [code HTTP, corps de réponse].
     * Point d'entrée unique, utilisé par api.php (HTTP) et par le client local.
     */
    public function traiter(string $methode, string $route, ?array $corps, string $jeton): array
    {
        $debut   = microtime(true);
        $methode = strtoupper($methode);
        $route   = trim($route, '/');

        try {
            [$code, $rep] = $this->router($methode, $route, $corps ?? [], $jeton);
        } catch (Throwable $t) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            error_log('DgiSimulateur: ' . $t->getMessage());
            [$code, $rep] = [500, ['errorCode' => 'ERR_INTERNE', 'errorDesc' => 'Erreur interne du simulateur.']];
        }

        $this->journaliser($methode, $route, $corps, $code, $rep, (int) round((microtime(true) - $debut) * 1000));
        return [$code, $rep];
    }

    // ------------------------------------------------------------------
    //  Routage
    // ------------------------------------------------------------------
    private function router(string $m, string $route, array $corps, string $jeton): array
    {
        // La vérification publique ne demande pas de jeton (QR code scanné par un client)
        if ($m === 'GET' && preg_match('#^verify/([A-Z0-9-]{10,40})$#', $route, $x)) {
            return $this->verifier($x[1]);
        }

        // Simulation de panne / latence / erreurs réseau (réglable dans l'administration)
        if (param('dgi_sim_hors_ligne', '0') === '1') {
            return [503, ['errorCode' => 'ERR_INDISPONIBLE', 'errorDesc' => 'Service DGI indisponible (panne simulée).']];
        }
        $latence = (int) param('dgi_sim_latence_ms', '0');
        if ($latence > 0) {
            usleep(min($latence, 10000) * 1000);
        }
        $tauxEchec = (int) param('dgi_sim_taux_echec', '0');
        if ($tauxEchec > 0 && random_int(1, 100) <= $tauxEchec) {
            return [503, ['errorCode' => 'ERR_RESEAU', 'errorDesc' => 'Délai dépassé (erreur réseau simulée).']];
        }

        $appareil = $this->authentifier($jeton);
        if (!$appareil) {
            return [401, ['errorCode' => 'ERR_AUTH', 'errorDesc' => 'Jeton d\'accès invalide ou module désactivé.']];
        }

        $x = [];
        return match (true) {
            $m === 'GET' && $route === 'status'
                => $this->statut($appareil),
            $m === 'POST' && $route === 'invoice'
                => $this->demander($appareil, $corps),
            $m === 'GET' && (bool) preg_match('#^invoice/([0-9a-f-]{36})$#', $route, $x)
                => $this->consulter($appareil, $x[1]),
            $m === 'PUT' && (bool) preg_match('#^invoice/([0-9a-f-]{36})/confirm$#', $route, $x)
                => $this->confirmer($appareil, $x[1]),
            $m === 'PUT' && (bool) preg_match('#^invoice/([0-9a-f-]{36})/cancel$#', $route, $x)
                => $this->annuler($appareil, $x[1]),
            default
                => [404, ['errorCode' => 'ERR_ROUTE', 'errorDesc' => "Route inconnue : $m /$route"]],
        };
    }

    private function authentifier(string $jeton): ?array
    {
        if ($jeton === '') return null;
        $st = $this->db->prepare('SELECT * FROM dgi_sim_appareils WHERE token_hash = :h AND actif = 1');
        $st->execute([':h' => hash('sha256', $jeton)]);
        return $st->fetch() ?: null;
    }

    // ------------------------------------------------------------------
    //  GET /status
    // ------------------------------------------------------------------
    private function statut(array $a): array
    {
        $st = $this->db->prepare("SELECT COUNT(*) FROM dgi_sim_factures WHERE nim = :n AND statut = 'en_attente'
                                  AND created_at > (NOW() - INTERVAL :s SECOND)");
        $st->execute([':n' => $a['nim'], ':s' => self::EXPIRATION_S]);
        return [200, [
            'status'         => true,
            'version'        => self::VERSION,
            'simulation'     => true,
            'nim'            => $a['nim'],
            'nif'            => $a['nif'],
            'raisonSociale'  => $a['raison_sociale'],
            'compteurs'      => ['total' => (int) $a['compteur_total']] + array_combine(array_keys(TYPES_FACTURE),
                                    array_map(fn($t) => (int) $a['compteur_' . strtolower($t)], array_keys(TYPES_FACTURE))),
            'pendingRequestsCount' => (int) $st->fetchColumn(),
            'serverDateTime' => date('c'),
            'taxGroups'      => array_map(fn($g) => ['code' => $g['code'], 'rate' => (float) $g['taux']], array_values(groupes_taxe())),
        ]];
    }

    // ------------------------------------------------------------------
    //  POST /invoice — contrôle et pré-enregistrement
    // ------------------------------------------------------------------
    private function demander(array $a, array $f): array
    {
        $err = fn(string $c, string $d) => [400, ['errorCode' => $c, 'errorDesc' => $d]];

        if (($f['nif'] ?? '') !== $a['nif'])              return $err('ERR_NIF', 'Le NIF ne correspond pas au module.');
        $type = $f['type'] ?? '';
        if (!isset(TYPES_FACTURE[$type]))                 return $err('ERR_TYPE', 'Type de facture invalide (FV, FT, FA, EV, ET ou EA).');
        $modePrix = (string) ($f['priceMode'] ?? 'TTC');
        if (!in_array($modePrix, ['TTC', 'HT'], true))    return $err('ERR_MODE_PRIX', 'Mode de prix invalide (TTC ou HT).');
        $isbTaux = (float) ($f['isb']['rate'] ?? 0);
        if (!in_array($isbTaux, [0.0, 2.0, 5.0], true))   return $err('ERR_ISB', 'Précompte ISB : taux de 2 % ou 5 % attendu.');
        $ref = trim((string) ($f['reference'] ?? ''));
        if ($ref === '' || strlen($ref) > 30)             return $err('ERR_REFERENCE', 'Référence de facture manquante.');
        if (empty($f['operator']['name']))                return $err('ERR_OPERATEUR', 'Opérateur (caissier) manquant.');
        if (empty($f['items']) || !is_array($f['items'])) return $err('ERR_ARTICLES', 'La facture ne contient aucun article.');

        $st = $this->db->prepare("SELECT 1 FROM dgi_sim_factures WHERE nim = :n AND reference = :r AND statut = 'confirmee'");
        $st->execute([':n' => $a['nim'], ':r' => $ref]);
        if ($st->fetchColumn())                           return $err('ERR_DOUBLON', "La facture $ref est déjà certifiée.");

        // Avoir : doit référencer une facture certifiée, non encore annulée
        $refOrigine = null;
        $ttcOrigine = null;
        if ($type === 'FA' || $type === 'EA') {
            $refOrigine = (string) ($f['originalInvoiceCode'] ?? '');
            $typesOrigine = $type === 'EA' ? "'EV','ET'" : "'FV','FT'";
            $st = $this->db->prepare("SELECT total_ttc FROM dgi_sim_factures WHERE code_dgi = :c AND nif = :nif AND type IN ($typesOrigine) AND statut = 'confirmee'");
            $st->execute([':c' => $refOrigine, ':nif' => $a['nif']]);
            $ttcOrigine = $st->fetchColumn();
            if ($ttcOrigine === false)                    return $err('ERR_ORIGINE', 'Facture d\'origine introuvable, non certifiée ou d\'un type incompatible (' . $type . ').');
            // Avoirs partiels autorisés : leur cumul ne peut dépasser la facture d'origine
            $st = $this->db->prepare("SELECT COALESCE(SUM(total_ttc), 0) FROM dgi_sim_factures WHERE reference_origine = :c AND statut = 'confirmee'");
            $st->execute([':c' => $refOrigine]);
            $dejaAnnule = (float) $st->fetchColumn();
            if ($dejaAnnule >= (float) $ttcOrigine - 1)   return $err('ERR_DEJA_ANNULEE', 'Cette facture a déjà été entièrement annulée.');
            $ttcOrigine = (float) $ttcOrigine - $dejaAnnule;
        }

        // Recalcul des taxes par la « DGI » (ne fait pas confiance aux totaux envoyés)
        $groupes   = groupes_taxe();
        $parGroupe = [];
        $ts = 0.0;
        foreach ($f['items'] as $i => $it) {
            $n = $i + 1;
            $g = (string) ($it['taxGroup'] ?? '');
            $p = $it['price'] ?? null;
            $q = $it['quantity'] ?? null;
            if (empty($it['name']))                       return $err('ERR_ARTICLE', "Article n°$n sans désignation.");
            if (!isset($groupes[$g]))                     return $err('ERR_GROUPE_TAXE', "Groupe de taxe « $g » inconnu (article n°$n).");
            if (!is_numeric($p) || $p <= 0)               return $err('ERR_PRIX', "Prix invalide (article n°$n).");
            if (!is_numeric($q) || $q <= 0)               return $err('ERR_QUANTITE', "Quantité invalide (article n°$n).");
            if (str_starts_with($type, 'E') && !in_array($g, GROUPES_EXPORT, true)) {
                return $err('ERR_GROUPE_EXPORT', "Groupe « $g » non admis sur une facture à l'exportation (article n°$n).");
            }
            $tsU = $it['specificTax'] ?? 0;
            if (!is_numeric($tsU) || $tsU < 0)           return $err('ERR_TAXE_SPECIFIQUE', "Taxe spécifique invalide (article n°$n).");
            $ts += round((float) $tsU * (float) $q);
            $parGroupe[$g] = ($parGroupe[$g] ?? 0) + round((float) $p * (float) $q);
        }
        ksort($parGroupe);
        $totaux = ['priceMode' => $modePrix, 'groups' => [], 'ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0];
        $baseIsb = 0.0;
        foreach ($parGroupe as $g => $montant) {
            $taux = (float) $groupes[$g]['taux'];
            if ($modePrix === 'HT') {
                $ht  = $montant;
                $ttc = $ht + round($ht * $taux / 100);
            } else {
                $ttc = $montant;
                $ht  = round($ttc / (1 + $taux / 100));
            }
            if (!in_array($g, GROUPES_HORS_ISB, true)) $baseIsb += $ht;
            $totaux['groups'][] = ['code' => $g, 'rate' => $taux, 'ht' => $ht, 'tva' => $ttc - $ht, 'ttc' => $ttc];
            $totaux['ht']  += $ht;
            $totaux['tva'] += $ttc - $ht;
            $totaux['ttc'] += $ttc;
        }
        $totaux['specificTax'] = $ts;
        $totaux['ttc'] += $ts;
        $totaux['isb'] = round($baseIsb * $isbTaux / 100);
        $totaux['totalToPay'] = $totaux['ttc'] + $totaux['isb'];

        if ($refOrigine !== null && $totaux['ttc'] > (float) $ttcOrigine + 1) {
            return $err('ERR_MONTANT_AVOIR', 'Le montant de l\'avoir dépasse le solde non annulé de la facture d\'origine.');
        }
        $paye = array_sum(array_map(fn($p) => (float) ($p['amount'] ?? 0), (array) ($f['payment'] ?? [])));
        if (abs($paye - $totaux['totalToPay']) > 1) {
            return $err('ERR_PAIEMENT', "Le total des paiements ($paye) diffère du net à payer calculé ({$totaux['totalToPay']}).");
        }

        $uid = self::uuid();
        $this->db->prepare('INSERT INTO dgi_sim_factures (uid, nim, nif, type, reference, reference_origine, payload, total_ht, total_tva, total_ttc, total_ts, total_isb)
                            VALUES (:uid, :nim, :nif, :t, :r, :ro, :p, :ht, :tva, :ttc, :ts, :isb)')
                 ->execute([':uid' => $uid, ':nim' => $a['nim'], ':nif' => $a['nif'], ':t' => $type, ':r' => $ref,
                            ':ro' => $refOrigine, ':p' => json_encode($f, JSON_UNESCAPED_UNICODE),
                            ':ht' => $totaux['ht'], ':tva' => $totaux['tva'], ':ttc' => $totaux['ttc'],
                            ':ts' => $totaux['specificTax'], ':isb' => $totaux['isb']]);

        return [200, ['uid' => $uid, 'totals' => $totaux, 'expiresAt' => date('c', time() + self::EXPIRATION_S)]];
    }

    // ------------------------------------------------------------------
    //  GET /invoice/{uid}
    // ------------------------------------------------------------------
    private function consulter(array $a, string $uid): array
    {
        $f = $this->charger($a, $uid);
        return $f ? [200, $this->exposer($f)] : [404, ['errorCode' => 'ERR_UID', 'errorDesc' => 'Demande introuvable.']];
    }

    // ------------------------------------------------------------------
    //  PUT /invoice/{uid}/confirm — certification
    // ------------------------------------------------------------------
    private function confirmer(array $a, string $uid): array
    {
        $this->db->beginTransaction();
        $st = $this->db->prepare('SELECT * FROM dgi_sim_factures WHERE uid = :u AND nim = :n FOR UPDATE');
        $st->execute([':u' => $uid, ':n' => $a['nim']]);
        $f = $st->fetch();
        if (!$f) {
            $this->db->rollBack();
            return [404, ['errorCode' => 'ERR_UID', 'errorDesc' => 'Demande introuvable.']];
        }
        if ($f['statut'] === 'confirmee') {              // idempotent : renvoie la même certification
            $this->db->commit();
            return [200, $this->exposer($f)];
        }
        if ($f['statut'] !== 'en_attente' || strtotime($f['created_at']) < time() - self::EXPIRATION_S) {
            $this->db->prepare("UPDATE dgi_sim_factures SET statut = 'expiree' WHERE id = :id AND statut = 'en_attente'")
                     ->execute([':id' => $f['id']]);
            $this->db->commit();
            return [409, ['errorCode' => 'ERR_EXPIREE', 'errorDesc' => 'Demande expirée ou annulée : soumettez à nouveau la facture.']];
        }

        // Compteurs du module (verrouillés pour garantir une suite sans trou)
        $st = $this->db->prepare('SELECT * FROM dgi_sim_appareils WHERE nim = :n FOR UPDATE');
        $st->execute([':n' => $a['nim']]);
        $c       = $st->fetch();
        $total   = (int) $c['compteur_total'] + 1;
        $col     = 'compteur_' . strtolower($f['type']);           // type contrôlé (ENUM)
        $parType = (int) $c[$col] + 1;
        $this->db->prepare("UPDATE dgi_sim_appareils SET compteur_total = :t, $col = :p WHERE nim = :n")
                 ->execute([':t' => $total, ':p' => $parType, ':n' => $a['nim']]);

        $date      = date('Y-m-d H:i:s');
        $compteurs = "$total/$parType {$f['type']}";
        $signature = self::signer($f['nim'], $f['nif'], $f['type'], $f['reference'], (float) $f['total_ttc'], $compteurs, $date);
        $code      = self::codeDepuisSignature($signature);

        $this->db->prepare("UPDATE dgi_sim_factures SET statut = 'confirmee', code_dgi = :c, compteurs = :k,
                            signature = :s, confirmed_at = :d WHERE id = :id")
                 ->execute([':c' => $code, ':k' => $compteurs, ':s' => $signature, ':d' => $date, ':id' => $f['id']]);
        $this->db->commit();

        return [200, $this->exposer($this->charger($a, $uid))];
    }

    // ------------------------------------------------------------------
    //  PUT /invoice/{uid}/cancel
    // ------------------------------------------------------------------
    private function annuler(array $a, string $uid): array
    {
        $st = $this->db->prepare("UPDATE dgi_sim_factures SET statut = 'annulee' WHERE uid = :u AND nim = :n AND statut = 'en_attente'");
        $st->execute([':u' => $uid, ':n' => $a['nim']]);
        return $st->rowCount() === 0
            ? [409, ['errorCode' => 'ERR_ETAT', 'errorDesc' => 'Seule une demande en attente peut être annulée.']]
            : [200, ['uid' => $uid, 'status' => 'annulee']];
    }

    // ------------------------------------------------------------------
    //  GET /verify/{code} — vérification publique (QR code)
    // ------------------------------------------------------------------
    public function verifier(string $code): array
    {
        $st = $this->db->prepare("SELECT f.*, a.raison_sociale, a.type AS appareil FROM dgi_sim_factures f
                                  JOIN dgi_sim_appareils a ON a.nim = f.nim
                                  WHERE f.code_dgi = :c AND f.statut = 'confirmee'");
        $st->execute([':c' => strtoupper($code)]);
        $f = $st->fetch();
        if (!$f) {
            return [404, ['valid' => false, 'errorDesc' => 'Aucune facture certifiée ne correspond à ce code.']];
        }
        $attendue = $f['appareil'] === 'mcf'
            // MCF : signé sur le NIM indexé, les compteurs « n/m » et la date AAAAMMJJHHMMSS du fichier .rep
            ? self::signer($f['nim'] . '-1', $f['nif'], $f['type'], $f['reference'], (float) $f['total_ttc'],
                           (string) preg_replace('/\s+[A-Z]{2}$/', '', (string) $f['compteurs']), date('YmdHis', strtotime((string) $f['confirmed_at'])))
            : self::signer($f['nim'], $f['nif'], $f['type'], $f['reference'], (float) $f['total_ttc'], (string) $f['compteurs'], (string) $f['confirmed_at']);
        $st = $this->db->prepare("SELECT 1 FROM dgi_sim_factures WHERE reference_origine = :c AND statut = 'confirmee'");
        $st->execute([':c' => $f['code_dgi']]);
        return [200, [
            'valid'         => hash_equals($attendue, (string) $f['signature']),
            'simulation'    => true,
            'code'          => $f['code_dgi'],
            'type'          => $f['type'],
            'reference'     => $f['reference'],
            'nif'           => $f['nif'],
            'raisonSociale' => $f['raison_sociale'],
            'nim'           => $f['nim'],
            'counters'      => $f['compteurs'],
            'dateTime'      => $f['confirmed_at'],
            'totalHT'       => (float) $f['total_ht'],
            'totalTVA'      => (float) $f['total_tva'],
            'totalTTC'      => (float) $f['total_ttc'],
            'specificTax'   => (float) $f['total_ts'],
            'isb'           => (float) $f['total_isb'],
            'cancelledByCreditNote' => (bool) $st->fetchColumn(),
        ]];
    }

    // ------------------------------------------------------------------
    //  Outils
    // ------------------------------------------------------------------
    private function charger(array $a, string $uid): ?array
    {
        $st = $this->db->prepare('SELECT * FROM dgi_sim_factures WHERE uid = :u AND nim = :n');
        $st->execute([':u' => $uid, ':n' => $a['nim']]);
        return $st->fetch() ?: null;
    }

    private function exposer(array $f): array
    {
        return [
            'uid'       => $f['uid'],
            'status'    => $f['statut'],
            'type'      => $f['type'],
            'reference' => $f['reference'],
            'nim'       => $f['nim'],
            'codeDGI'   => $f['code_dgi'],
            'counters'  => $f['compteurs'],
            'dateTime'  => $f['confirmed_at'],
            'signature' => $f['signature'],
            'qrCode'    => $f['code_dgi'] ? self::contenuQr($f['code_dgi']) : null,
            'totals'    => ['ht' => (float) $f['total_ht'], 'tva' => (float) $f['total_tva'], 'ttc' => (float) $f['total_ttc']],
        ];
    }

    /** Signature HMAC-SHA256 des données essentielles de la facture. */
    public static function signer(string $nim, string $nif, string $type, string $ref, float $ttc, string $compteurs, string $date): string
    {
        $canon = implode('|', [$nim, $nif, $type, $ref, number_format($ttc, 2, '.', ''), $compteurs, $date]);
        return hash_hmac('sha256', $canon, self::secret());
    }

    /** Code lisible : SIM-XXXX-XXXX-XXXX-XXXX-XXXX (base32 de la signature). */
    public static function codeDepuisSignature(string $signatureHex): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';   // sans I, O, 0, 1 (ambigus)
        $bin = '';
        foreach (str_split(substr($signatureHex, 0, 25)) as $h) {
            $bin .= str_pad(base_convert($h, 16, 2), 4, '0', STR_PAD_LEFT);
        }
        $s = '';
        foreach (str_split(substr($bin, 0, 100), 5) as $bits) {
            $s .= $alphabet[bindec($bits)];
        }
        return 'SIM-' . implode('-', str_split($s, 4));
    }

    /** Contenu du QR code : URL de vérification publique. */
    public static function contenuQr(string $code): string
    {
        $base = rtrim((string) param('url_publique', ''), '/');
        if ($base === '') {
            $hote  = $_SERVER['HTTP_HOST'] ?? 'localhost';
            $proto = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base  = $proto . '://' . $hote . BASE_URL;
        }
        return $base . '/dgi_simulateur/verifier?c=' . rawurlencode($code);
    }

    private static function secret(): string
    {
        $s = (string) param('dgi_sim_secret', '');
        if ($s === '') {
            throw new RuntimeException('Secret du simulateur non initialisé (lancez install/install.php).');
        }
        return $s;
    }

    public static function uuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function journaliser(string $m, string $route, ?array $req, int $code, array $rep, int $ms): void
    {
        try {
            $this->db->prepare('INSERT INTO dgi_sim_journal (methode, route, http_code, requete, reponse, duree_ms)
                                VALUES (:m, :r, :c, :q, :p, :d)')
                     ->execute([':m' => $m, ':r' => mb_substr($route, 0, 80), ':c' => $code,
                                ':q' => $req ? json_encode($req, JSON_UNESCAPED_UNICODE) : null,
                                ':p' => json_encode($rep, JSON_UNESCAPED_UNICODE), ':d' => $ms]);
        } catch (Throwable $t) {
            error_log('DgiSimulateur journal: ' . $t->getMessage());
        }
    }
}
