<?php
/**
 * Client de certification DGI.
 *
 * Deux modes (Paramètres › Certification DGI) :
 *   - « local » : appel direct du simulateur en PHP (aucun réseau, le plus fiable en démo) ;
 *   - « http »  : appel HTTP JSON vers une URL (le simulateur via dgi_simulateur/api.php,
 *                 ou demain l'API officielle si elle suit le même contrat).
 */
declare(strict_types=1);

require_once APP_ROOT . '/dgi_simulateur/Simulateur.php';

final class DgiClient
{
    public function __construct(
        private string $mode,
        private string $url,
        private string $jeton,
        private int $timeout = 10,
    ) {}

    /** emcf = API réelle de la DGI (HTTP) ; emcf_sim = simulateur intégré (appel direct). */
    public static function pourCanal(string $canal): self
    {
        return $canal === 'emcf'
            ? new self('http', (string) param('dgi_url', ''), (string) param('dgi_jeton', ''), (int) param('dgi_timeout', '10'))
            : new self('local', '', (string) param('dgi_sim_jeton', ''), 10);
    }

    /** @return array{0:int,1:array} [code HTTP, réponse] */
    public function requete(string $methode, string $route, ?array $corps = null): array
    {
        if ($this->mode !== 'http') {
            return (new DgiSimulateur())->traiter($methode, $route, $corps, $this->jeton);
        }

        if ($this->url === '') {
            return [0, ['errorDesc' => 'URL de l\'API DGI non configurée.']];
        }
        $ch = curl_init(rtrim($this->url, '/') . '/' . ltrim($route, '/'));
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $methode,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $this->jeton,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_POSTFIELDS     => $corps !== null ? json_encode($corps, JSON_UNESCAPED_UNICODE) : null,
        ]);
        $brut = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        if ($brut === false) {
            return [0, ['errorDesc' => 'Service DGI injoignable : ' . $err]];
        }
        $json = json_decode((string) $brut, true);
        return [$code, is_array($json) ? $json : ['errorDesc' => 'Réponse illisible du service DGI (HTTP ' . $code . ').']];
    }

    public function statut(): array
    {
        [$code, $rep] = $this->requete('GET', 'status');
        return ['ok' => $code === 200 && !empty($rep['status']), 'data' => $rep, 'code' => $code];
    }

    /**
     * Certifie une facture : demande puis confirmation.
     * @return array{ok:bool, message?:string, data?:array}
     */
    public function certifier(array $facture): array
    {
        [$code, $rep] = $this->requete('POST', 'invoice', $facture);
        if ($code !== 200 || empty($rep['uid'])) {
            return ['ok' => false, 'delai' => $code === 0 || $code >= 500,
                    'message' => $rep['errorDesc'] ?? ('Erreur HTTP ' . $code), 'brut' => json_encode($rep, JSON_UNESCAPED_UNICODE)];
        }
        $uid = $rep['uid'];

        [$code, $conf] = $this->requete('PUT', "invoice/$uid/confirm");
        if ($code !== 200 || empty($conf['codeDGI'])) {
            $this->requete('PUT', "invoice/$uid/cancel");     // libère la demande
            return ['ok' => false, 'delai' => $code === 0 || $code >= 500,
                    'message' => $conf['errorDesc'] ?? ('Confirmation refusée (HTTP ' . $code . ')'), 'brut' => json_encode($conf, JSON_UNESCAPED_UNICODE)];
        }
        return ['ok' => true, 'data' => $conf];
    }
}
