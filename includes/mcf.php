<?php
/**
 * ============================================================================
 *  Passerelle vers le MCF physique (Module de Contrôle de Facturation SECeF)
 * ============================================================================
 *  Le MCF est piloté par son logiciel « Niger_Driver » qui SURVEILLE un dossier
 *  d'échange. Protocole (repris à l'identique de l'application dicko 2.8, qui
 *  fonctionne avec un MCF réel) :
 *
 *    application ──► <dossier>/<facture>.txt ──► pilote ──► MCF ──► DGI
 *    application ◄── <dossier>/<facture>.rep   (succès)
 *                    <dossier>/<facture>.err   (rejet : message du MCF)
 *
 *  Fichier .txt (une instruction par ligne) :
 *    @1<opérateur>                     opérateur de caisse
 *    #NIF<nif>                         NIF de l'émetteur
 *    #RTFV | #RTFA                     type : facture de vente / d'avoir
 *    #CNOM.. #CTEL.. #CNIF.. #CADD..   client
 *    #VTTTC                            prix exprimés TTC
 *    #ISF<identifiant MCF>
 *    #FN<numéro de facture>
 *    #RF<NIM>-<cptType>-<cptTotal>     (FA) référence de la FV annulée
 *    %<libellé>^<groupe><taux>%^<total ligne>^<qté>^<prix unitaire>
 *    #E<code paiement><montant>        E espèces, M mobile, C carte, D chèque, V transfert / tiers payant
 *    :B … :H <texte>                   lignes de commentaire imprimées
 *
 *  Fichier .rep : « cptType,cptTotal,FV|FA,AAAAMMJJHHMMSS,NIM,NIF,SIGNATURE »
 *  (signature = code SECeF/DGI, 24 caractères ; QR : F;NIM;SIGNATURE;NIF;DATE)
 * ============================================================================
 */
declare(strict_types=1);

final class McfException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $delai = false)
    {
        parent::__construct($message);
    }
}

/** Codes de paiement du MCF (table mode_paiement du MCF de production). */
const MCF_CODES_PAIEMENT = [
    'especes'      => 'E',
    'mobile_money' => 'M',
    'carte'        => 'C',
    'cheque'       => 'D',
    'tiers_payant' => 'V',
];

final class McfFacture
{
    /** @var list<string> */
    private array $lignes = [];
    /** @var list<array{0:string,1:int}> */
    private array $paiements = [];
    /** @var list<string> */
    private array $commentaires = [];
    private ?string $reference = null;
    private array $client = ['nom' => '', 'tel' => '', 'nif' => '', 'adresse' => ''];

    public function __construct(
        public readonly string $numero,
        public readonly string $type,          // FV | FA
        private string $operateur,
        private string $nif,
        private string $isf,
    ) {}

    public function client(?string $nom, ?string $tel, ?string $nif, ?string $adresse): self
    {
        $this->client = ['nom' => (string) $nom, 'tel' => (string) $tel, 'nif' => (string) $nif, 'adresse' => (string) $adresse];
        return $this;
    }

    /** FA : référence de la FV annulée (NIM sans index, compteurs). */
    public function reference(string $ref): self
    {
        $this->reference = $ref;
        return $this;
    }

    public function ligne(string $libelle, string $groupe, float $taux, int $prixUnitaire, float $quantite): self
    {
        $total = (int) round($prixUnitaire * $quantite);
        $this->lignes[] = '%' . self::nettoyer($libelle) . '^' . $groupe . number_format($taux, 2, '.', '') . '%^'
                        . $total . '^' . self::qte($quantite) . '^' . $prixUnitaire;
        return $this;
    }

    public function paiement(string $code, int $montant): self
    {
        if ($montant > 0) $this->paiements[] = [$code, $montant];
        return $this;
    }

    public function commentaire(string $lettre, string $texte): self
    {
        $texte = self::nettoyer($texte);
        if ($texte !== '') $this->commentaires[] = ':' . $lettre . ' ' . $texte;
        return $this;
    }

    public function contenu(): string
    {
        $l = [];
        $l[] = '@1' . self::nettoyer($this->operateur);
        $l[] = '#NIF' . $this->nif;
        $l[] = '#RT' . $this->type;
        $l[] = '#CNOM' . self::nettoyer($this->client['nom']);
        $l[] = '#CTEL' . self::nettoyer($this->client['tel']);
        $l[] = '#CNIF' . self::nettoyer($this->client['nif']);
        $l[] = '#CADD' . self::nettoyer($this->client['adresse']);
        $l[] = '#VTTTC';
        $l[] = '#ISF' . $this->isf;
        $l[] = '#FN' . $this->numero;
        if ($this->type === 'FA' && $this->reference !== null) $l[] = '#RF' . $this->reference;
        foreach ($this->lignes as $x) $l[] = $x;
        foreach ($this->paiements as [$c, $m]) $l[] = '#E' . $c . $m;
        foreach ($this->commentaires as $c) $l[] = $c;
        return implode("\n", $l) . "\n";
    }

    /** Nom de base des fichiers d'échange (.txt / .rep / .err). */
    public function fichier(): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '_', $this->numero);
    }

    /** Retire ce qui casserait le format ligne / champ (^, retours à la ligne). */
    public static function nettoyer(?string $s): string
    {
        $s = trim(str_replace(['^', "\r", "\n", "\t"], ' ', (string) $s));
        return strcasecmp($s, 'null') === 0 ? '' : $s;
    }

    private static function qte(float $q): string
    {
        return floor($q) == $q ? (string) (int) $q : rtrim(rtrim(number_format($q, 3, '.', ''), '0'), '.');
    }
}

/** Réponse du MCF (contenu du fichier .rep). */
final class McfReponse
{
    public const LONGUEUR_SIGNATURE = 24;

    private function __construct(
        public readonly int $cptType,
        public readonly int $cptTotal,
        public readonly string $type,
        public readonly string $date,          // AAAAMMJJHHMMSS
        public readonly string $nim,
        public readonly string $nif,
        public readonly string $signature,
        public readonly string $brut,
    ) {}

    public static function lire(string $contenu): self
    {
        $ligne = '';
        foreach (preg_split('/\r?\n/', $contenu) as $l) {
            if (trim($l) !== '') { $ligne = trim($l); break; }
        }
        if ($ligne === '') throw new McfException('Réponse du MCF vide.');
        $p = array_map('trim', explode(',', $ligne));
        if (count($p) < 7) throw new McfException('Réponse du MCF incomplète (' . count($p) . ' champs au lieu de 7) : ' . $ligne);
        if (!in_array($p[2], ['FV', 'FA'], true)) throw new McfException('Type de facture inattendu dans la réponse du MCF : ' . $p[2]);
        if (strlen($p[6]) < self::LONGUEUR_SIGNATURE) throw new McfException('Signature SECeF invalide : ' . $p[6]);
        if (!preg_match('/^\d{14}$/', $p[3])) throw new McfException('Date SECeF invalide : ' . $p[3]);
        return new self((int) $p[0], (int) $p[1], $p[2], $p[3], $p[4], $p[5], $p[6], $ligne);
    }

    public function dateSql(): string
    {
        $d = DateTime::createFromFormat('YmdHis', $this->date);
        return $d ? $d->format('Y-m-d H:i:s') : date('Y-m-d H:i:s');
    }

    /** Contenu du QR code imprimé : F;NIM;SIGNATURE;NIF;DATE */
    public function qr(): string
    {
        return implode(';', ['F', $this->nim, $this->signature, $this->nif, $this->date]);
    }
}

/**
 * Échange de fichiers avec le pilote du MCF.
 * $emulateur : appelé juste après le dépôt du .txt (canal « MCF simulé ») ;
 * il joue le rôle du pilote et écrit le .rep / .err dans le même dossier.
 */
final class McfPasserelle
{
    public function __construct(
        private string $dossier,
        private int $delaiS = 30,
        private string $charset = 'Windows-1252',
        private ?Closure $emulateur = null,
        private int $pollMs = 200,
    ) {}

    public static function depuisParametres(?Closure $emulateur = null): self
    {
        return new self(
            mcf_dossier(),
            max(5, (int) param('mcf_delai_s', '30')),
            (string) param('mcf_charset', 'Windows-1252'),
            $emulateur,
        );
    }

    public function dossier(): string
    {
        return $this->dossier;
    }

    public function envoyer(McfFacture $f): McfReponse
    {
        $dir = $this->dossier;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            throw new McfException("Dossier d'échange MCF inaccessible : $dir");
        }
        $base = $f->fichier();
        $txt = "$dir/$base.txt";
        $rep = "$dir/$base.rep";
        $err = "$dir/$base.err";

        // 1. Réponse tardive d'une tentative précédente : la facture est DÉJÀ
        //    certifiée par le MCF ; on la récupère au lieu de la renvoyer.
        if (is_file($rep) && filesize($rep) > 0) {
            return $this->lireReponse($txt, $rep);
        }
        $this->archiver($err);

        // 2. Dépôt atomique (fichier temporaire puis renommage) : le pilote ne
        //    lit jamais un fichier à moitié écrit.
        $tmp = "$dir/$base.tmp";
        $contenu = $this->encoder($f->contenu());
        if (@file_put_contents($tmp, $contenu) === false || !@rename($tmp, $txt)) {
            @unlink($tmp);
            throw new McfException("Écriture du fichier MCF impossible dans $dir");
        }
        if ($this->emulateur) {
            ($this->emulateur)($dir, $base);
        }

        // 3. Attente de la réponse (.rep ou .err) jusqu'au délai maximum.
        $limite = microtime(true) + $this->delaiS;
        while (microtime(true) < $limite) {
            clearstatcache();
            if (is_file($rep) && filesize($rep) > 0) {
                return $this->lireReponse($txt, $rep);
            }
            if (is_file($err) && filesize($err) > 0) {
                usleep(100000);
                $msg = trim($this->decoder((string) file_get_contents($err)));
                $this->archiver($txt);
                $this->archiver($err);
                throw new McfException('MCF : ' . ($msg !== '' ? $msg : 'rejet sans message'));
            }
            usleep($this->pollMs * 1000);
        }

        // 4. Délai dépassé : on retire le fichier pour que le pilote ne le traite
        //    pas plus tard à notre insu (sauf s'il l'a déjà pris).
        clearstatcache();
        if (is_file($txt)) {
            $this->archiver($txt, "$base.txt.abandon");
        }
        throw new McfException("Aucune réponse du MCF après {$this->delaiS} s (MCF débranché ou pilote Niger_Driver arrêté ?)", true);
    }

    /** État du canal pour l'écran de caisse et l'administration. */
    public function etat(): array
    {
        $ok = is_dir($this->dossier) && is_writable($this->dossier);
        $attente = $ok ? count(glob($this->dossier . '/*.txt') ?: []) : 0;
        return ['ok' => $ok, 'dossier' => $this->dossier, 'en_attente' => $attente];
    }

    private function lireReponse(string $txt, string $rep): McfReponse
    {
        usleep(50000);                        // le pilote peut encore être en train d'écrire
        $r = McfReponse::lire($this->decoder((string) file_get_contents($rep)));
        $this->archiver($txt);
        $this->archiver($rep);
        return $r;
    }

    private function encoder(string $s): string
    {
        if (strcasecmp($this->charset, 'UTF-8') === 0) return $s;
        $c = @iconv('UTF-8', $this->charset . '//TRANSLIT', $s);
        return $c === false ? $s : $c;
    }

    private function decoder(string $s): string
    {
        if (strcasecmp($this->charset, 'UTF-8') === 0 || mb_check_encoding($s, 'UTF-8')) return $s;
        $c = @iconv($this->charset, 'UTF-8//IGNORE', $s);
        return $c === false ? $s : $c;
    }

    /** Déplace un fichier d'échange dans archives/AAAAMM/ (sans écraser). */
    private function archiver(string $f, ?string $nom = null): void
    {
        if (!is_file($f)) return;
        $dest = $this->dossier . '/archives/' . date('Ym');
        if (!is_dir($dest)) @mkdir($dest, 0775, true);
        $cible = $dest . '/' . ($nom ?? basename($f));
        if (is_file($cible)) $cible = $dest . '/' . time() . '_' . ($nom ?? basename($f));
        if (!@rename($f, $cible)) @unlink($f);
    }
}

/** Dossier d'échange avec le pilote du MCF (paramétrable, défaut : <application>/mcf). */
function mcf_dossier(): string
{
    $d = trim((string) param('mcf_dossier', ''));
    return rtrim(str_replace('\\', '/', $d !== '' ? $d : APP_ROOT . '/mcf'), '/');
}
