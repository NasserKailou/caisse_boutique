<?php
/**
 * ============================================================================
 *  SIMULATEUR DU MCF PHYSIQUE + de son pilote « Niger_Driver »
 * ============================================================================
 *  Lit un fichier <facture>.txt déposé dans le dossier d'échange, le contrôle
 *  comme le ferait le MCF, puis écrit :
 *     <facture>.rep  « cptType,cptTotal,FV|FA,AAAAMMJJHHMMSS,NIM,NIF,SIGNATURE »
 *     <facture>.err  message d'erreur (même style que le vrai MCF)
 *
 *  Sert à tester tout le circuit MCF SANS le boîtier :
 *    - canal « MCF simulé » : appelé directement après le dépôt du fichier ;
 *    - outils/pilote_mcf_simule.php : surveille le dossier comme le vrai pilote.
 *
 *  Les factures sont enregistrées dans dgi_sim_factures (comme pour l'e-MCF
 *  simulé) : la page publique de vérification fonctionne pour les deux canaux.
 *  Les signatures commencent par « SIMU » : AUCUNE valeur fiscale.
 * ============================================================================
 */
declare(strict_types=1);

require_once __DIR__ . '/Simulateur.php';

final class McfSimulateur
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? getDB();
    }

    /** Traite <dossier>/<base>.txt et écrit la réponse ; renvoie true si certifiée. */
    public function traiterFichier(string $dossier, string $base): bool
    {
        $txt = "$dossier/$base.txt";
        if (!is_file($txt)) return false;
        $brut = (string) file_get_contents($txt);
        @unlink($txt);                                  // le pilote « prend » le fichier
        if (!mb_check_encoding($brut, 'UTF-8')) {
            $brut = (string) @iconv('Windows-1252', 'UTF-8//IGNORE', $brut);
        }
        try {
            $rep = $this->certifier($brut);
            file_put_contents("$dossier/$base.rep", $rep);
            return true;
        } catch (McfSimRejet $e) {
            file_put_contents("$dossier/$base.err", '[ProcessData]' . $e->getMessage());
            return false;
        }
    }

    /** Traite tous les .txt présents (utilisé par le pilote simulé en boucle). */
    public function traiterDossier(string $dossier): int
    {
        $n = 0;
        foreach (glob($dossier . '/*.txt') ?: [] as $f) {
            $this->traiterFichier($dossier, basename($f, '.txt'));
            $n++;
        }
        return $n;
    }

    /** @return string ligne .rep */
    public function certifier(string $contenu): string
    {
        if (param('mcf_sim_hors_ligne', '0') === '1') {
            throw new McfSimRejet('MCF non connecté (panne simulée).');
        }
        $f = $this->analyser($contenu);

        $appareil = $this->appareil($f['isf']);
        if (!$appareil)                         throw new McfSimRejet("ISF inconnu : {$f['isf']}.");
        if ($f['nif'] !== $appareil['nif'])     throw new McfSimRejet('Le NIF ne correspond pas au MCF.');

        $refOrigine = null;
        if ($f['type'] === 'FA') {
            if (!$f['rf'])                      throw new McfSimRejet('Facture d\'avoir sans référence (#RF) de la facture d\'origine.');
            $origine = $this->factureOrigine($appareil, $f['rf']);
            if (!$origine)                      throw new McfSimRejet("Facture d'origine introuvable : {$f['rf']}.");
            $deja = $this->dejaAnnule($origine['code_dgi']);
            if ($deja + $f['total'] > (float) $origine['total_ttc'] + 1) {
                throw new McfSimRejet('Le montant des avoirs dépasse celui de la facture d\'origine.');
            }
            $refOrigine = $origine['code_dgi'];
        }

        $this->db->beginTransaction();
        try {
            $st = $this->db->prepare('SELECT * FROM dgi_sim_appareils WHERE nim = :n FOR UPDATE');
            $st->execute([':n' => $appareil['nim']]);
            $a = $st->fetch();
            $st = $this->db->prepare("SELECT 1 FROM dgi_sim_factures WHERE nim = :n AND reference = :r AND statut = 'confirmee'");
            $st->execute([':n' => $a['nim'], ':r' => $f['fn']]);
            if ($st->fetchColumn()) {
                throw new McfSimRejet("La facture {$f['fn']} est déjà certifiée.");
            }
            $col     = $f['type'] === 'FA' ? 'compteur_fa' : 'compteur_fv';
            $cptType = (int) $a[$col] + 1;
            $cptTot  = (int) $a['compteur_total'] + 1;
            $this->db->prepare("UPDATE dgi_sim_appareils SET compteur_total = :t, $col = :c WHERE nim = :n")
                     ->execute([':t' => $cptTot, ':c' => $cptType, ':n' => $a['nim']]);

            $date = date('YmdHis');
            $nimIndexe = $a['nim'] . '-1';
            $hmac = DgiSimulateur::signer($nimIndexe, $a['nif'], $f['type'], $f['fn'], $f['total'], "$cptType/$cptTot", $date);
            $signature = 'SIMU' . self::base32(substr($hmac, 0, 25), 20);

            $this->db->prepare("INSERT INTO dgi_sim_factures (uid, nim, nif, type, reference, reference_origine, payload,
                                  total_ht, total_tva, total_ttc, statut, code_dgi, compteurs, signature, confirmed_at)
                                VALUES (:uid, :nim, :nif, :t, :r, :ro, :p, :ht, :tva, :ttc, 'confirmee', :c, :k, :s, :d)")
                     ->execute([':uid' => DgiSimulateur::uuid(), ':nim' => $a['nim'], ':nif' => $a['nif'], ':t' => $f['type'],
                                ':r' => mb_substr($f['fn'], 0, 40), ':ro' => $refOrigine, ':p' => $contenu,
                                ':ht' => $f['ht'], ':tva' => $f['tva'], ':ttc' => $f['total'], ':c' => $signature,
                                ':k' => "$cptType/$cptTot {$f['type']}", ':s' => $hmac,
                                // même horodatage que celui signé (la vérification recalcule la signature)
                                ':d' => DateTime::createFromFormat('YmdHis', $date)->format('Y-m-d H:i:s')]);
            $this->db->commit();
        } catch (Throwable $t) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $t instanceof McfSimRejet ? $t : new McfSimRejet('Erreur interne du MCF simulé.');
        }
        return implode(',', [$cptType, $cptTot, $f['type'], $date, $nimIndexe, $a['nif'], $signature]);
    }

    /** Analyse et contrôle le format du fichier (règles du pilote réel). */
    private function analyser(string $contenu): array
    {
        $f = ['op' => '', 'nif' => '', 'type' => '', 'isf' => '', 'fn' => '', 'rf' => null,
              'lignes' => [], 'paiements' => 0, 'total' => 0.0, 'ht' => 0.0, 'tva' => 0.0];
        $groupes = groupes_taxe();
        $parGroupe = [];
        foreach (preg_split('/\r?\n/', $contenu) as $n => $l) {
            $l = rtrim($l);
            if ($l === '') continue;
            $no = $n + 1;
            if (str_starts_with($l, '@1'))            $f['op'] = substr($l, 2);
            elseif (str_starts_with($l, '#NIF'))      $f['nif'] = substr($l, 4);
            elseif (str_starts_with($l, '#RT'))       $f['type'] = substr($l, 3);
            elseif (str_starts_with($l, '#ISF'))      $f['isf'] = substr($l, 4);
            elseif (str_starts_with($l, '#FN'))       $f['fn'] = substr($l, 3);
            elseif (str_starts_with($l, '#RF'))       $f['rf'] = substr($l, 3);
            elseif (str_starts_with($l, '#E'))        {
                if (!preg_match('/^#E([A-Z])(\d+)$/', $l, $m)) {
                    throw new McfSimRejet("Erreur de format de fichier! Règlement invalide. Ligne#$no Les données:$l");
                }
                $f['paiements'] += (int) $m[2];
            }
            elseif (str_starts_with($l, '%'))         {
                $p = explode('^', substr($l, 1));
                if (count($p) < 5 || !preg_match('/^([A-Z])(\d+(?:\.\d+)?)%$/', $p[1], $g)
                    || !ctype_digit($p[2]) || (int) $p[2] <= 0 || !is_numeric($p[3]) || (float) $p[3] <= 0 || !ctype_digit($p[4])) {
                    throw new McfSimRejet("Erreur de format de fichier! Le champ «Description PLU» doit contenir un article LineTotal valide. (% <PLUITEMS ^> ...). Ligne#$no Les données:$l");
                }
                if (!isset($groupes[$g[1]]) || abs((float) $groupes[$g[1]]['taux'] - (float) $g[2]) > 0.001) {
                    throw new McfSimRejet("Groupe de taxe ou taux inconnu du MCF : {$g[1]}{$g[2]}%. Ligne#$no");
                }
                if (abs((float) $p[3] * (int) $p[4] - (int) $p[2]) > 1) {
                    throw new McfSimRejet("Total de ligne incohérent (quantité × prix ≠ total). Ligne#$no Les données:$l");
                }
                $parGroupe[$g[1]] = ($parGroupe[$g[1]] ?? 0) + (int) $p[2];
                $f['lignes'][] = $p;
            }
        }
        if (!in_array($f['type'], ['FV', 'FA'], true)) throw new McfSimRejet('Type de facture (#RT) invalide : FV ou FA attendu.');
        if ($f['nif'] === '' || $f['isf'] === '')      throw new McfSimRejet('NIF (#NIF) ou ISF (#ISF) manquant.');
        if ($f['fn'] === '')                           throw new McfSimRejet('Numéro de facture (#FN) manquant.');
        if ($f['op'] === '')                           throw new McfSimRejet('Opérateur (@1) manquant.');
        if (!$f['lignes'])                             throw new McfSimRejet('La facture ne contient aucun article.');
        foreach ($parGroupe as $code => $ttc) {
            $ht = round($ttc / (1 + (float) $groupes[$code]['taux'] / 100));
            $f['ht'] += $ht; $f['tva'] += $ttc - $ht; $f['total'] += $ttc;
        }
        if (abs($f['paiements'] - $f['total']) > 1) {
            throw new McfSimRejet("Le total des règlements ({$f['paiements']}) diffère du total de la facture ({$f['total']}).");
        }
        return $f;
    }

    private function appareil(string $isf): ?array
    {
        $st = $this->db->prepare("SELECT * FROM dgi_sim_appareils WHERE type = 'mcf' AND isf = :i AND actif = 1");
        $st->execute([':i' => $isf]);
        return $st->fetch() ?: null;
    }

    /** #RF<NIM>-<cptType>-<cptTotal> → FV certifiée correspondante. */
    private function factureOrigine(array $a, string $rf): ?array
    {
        if (!preg_match('/^(.+)-(\d+)-(\d+)$/', $rf, $m)) return null;
        $st = $this->db->prepare("SELECT * FROM dgi_sim_factures WHERE nim = :n AND type = 'FV' AND statut = 'confirmee' AND compteurs = :k");
        $st->execute([':n' => $a['nim'], ':k' => "{$m[2]}/{$m[3]} FV"]);
        return $st->fetch() ?: null;
    }

    private function dejaAnnule(string $codeOrigine): float
    {
        $st = $this->db->prepare("SELECT COALESCE(SUM(total_ttc), 0) FROM dgi_sim_factures WHERE reference_origine = :c AND statut = 'confirmee'");
        $st->execute([':c' => $codeOrigine]);
        return (float) $st->fetchColumn();
    }

    private static function base32(string $hex, int $longueur): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $bin = '';
        foreach (str_split($hex) as $h) $bin .= str_pad(base_convert($h, 16, 2), 4, '0', STR_PAD_LEFT);
        $s = '';
        foreach (str_split($bin, 5) as $bits) {
            if (strlen($bits) < 5) break;
            $s .= $alphabet[bindec($bits)];
        }
        return substr(str_pad($s, $longueur, 'A'), 0, $longueur);
    }
}

final class McfSimRejet extends RuntimeException {}
