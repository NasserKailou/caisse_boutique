<?php
/**
 * Certification DGI : configuration du client, pilotage du simulateur, journal des échanges.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
exiger_role('admin');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    switch ($_POST['action'] ?? '') {
        case 'client':
            $mode = ($_POST['dgi_mode'] ?? '') === 'http' ? 'http' : 'local';
            $urlApi = trim((string) ($_POST['dgi_url'] ?? ''));
            if ($mode === 'http' && !filter_var($urlApi, FILTER_VALIDATE_URL)) {
                flash('URL de l\'API invalide.', 'danger');
                break;
            }
            param_definir('dgi_mode', $mode);
            param_definir('dgi_url', $urlApi);
            param_definir('dgi_timeout', (string) max(2, min(60, (int) ($_POST['dgi_timeout'] ?? 10))));
            $jeton = trim((string) ($_POST['dgi_jeton'] ?? ''));
            if ($jeton !== '') param_definir('dgi_jeton', $jeton);
            audit('dgi_config', "mode $mode");
            flash('Configuration du client DGI enregistrée.');
            break;
        case 'simulateur':
            param_definir('dgi_sim_latence_ms', (string) max(0, min(10000, (int) ($_POST['latence'] ?? 0))));
            param_definir('dgi_sim_taux_echec', (string) max(0, min(100, (int) ($_POST['taux_echec'] ?? 0))));
            param_definir('dgi_sim_hors_ligne', isset($_POST['hors_ligne']) ? '1' : '0');
            audit('dgi_simulateur', 'latence ' . param('dgi_sim_latence_ms') . ' ms, échec ' . param('dgi_sim_taux_echec') . ' %, hors ligne ' . param('dgi_sim_hors_ligne'));
            flash('Comportement du simulateur mis à jour.');
            break;
        case 'jeton':
            $jeton = bin2hex(random_bytes(24));
            $db->prepare('UPDATE dgi_sim_appareils SET token_hash = ?')->execute([hash('sha256', $jeton)]);
            param_definir('dgi_jeton', $jeton);
            audit('dgi_jeton', 'Nouveau jeton du simulateur');
            flash('Nouveau jeton généré et enregistré dans le client.');
            break;
        case 'certifier_tout':
            $r = certifier_en_attente();
            flash("{$r['certifiees']} / {$r['total']} facture(s) certifiée(s).", $r['certifiees'] === $r['total'] ? 'success' : 'warning');
            break;
        case 'purger':
            $db->exec('DELETE FROM dgi_sim_journal WHERE created_at < NOW() - INTERVAL 1 DAY');
            flash('Journal des échanges purgé (plus d\'un jour).');
            break;
    }
    rediriger('admin/dgi.php');
}

$client = DgiClient::depuisParametres();
$statut = $client->statut();
$appareil = $db->query('SELECT * FROM dgi_sim_appareils LIMIT 1')->fetch();
$journal = $db->query('SELECT * FROM dgi_sim_journal ORDER BY id DESC LIMIT 40')->fetchAll();
$stats = $db->query("SELECT statut_dgi, COUNT(*) n FROM ventes GROUP BY statut_dgi")->fetchAll(PDO::FETCH_KEY_PAIR);
$p = parametres();
$urlServeur = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . url('dgi_simulateur/api.php');
$jeton = (string) ($p['dgi_jeton'] ?? '');

layout_debut('Certification DGI', 'dgi', ($stats['echec'] ?? 0) + ($stats['en_attente'] ?? 0)
    ? '<form method="post" class="m-0">' . csrf_field() . '<input type="hidden" name="action" value="certifier_tout"><button class="btn btn-primary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Certifier les factures en attente</button></form>' : '');
?>
<div class="alert alert-warning d-flex gap-2"><i class="bi bi-cone-striped fs-5" aria-hidden="true"></i>
    <div><strong>Mode simulation.</strong> Les API de la DGI n'étant pas accessibles, un simulateur local reproduit le circuit de certification (demande → confirmation → code, compteurs, signature, QR code).
    Les factures portent un code « SIM- » et la mention « sans valeur fiscale ». Pour passer en production : mode HTTP + URL et jeton fournis par la DGI.</div></div>

<div class="row g-3 mb-3">
    <div class="col-md-3"><div class="kpi <?= $statut['ok'] ? '' : 'kpi-alerte' ?>"><div class="kpi-label">Service</div>
        <div class="kpi-val fs-5 mt-2"><span class="pastille <?= $statut['ok'] ? 'pastille-ok' : 'pastille-ko' ?>"><?= $statut['ok'] ? 'En ligne' : 'Injoignable' ?></span></div>
        <div class="kpi-sub"><?= $statut['ok'] ? 'v' . e($statut['data']['version'] ?? '') . ' · ' . ($p['dgi_mode'] === 'http' ? 'HTTP' : 'appel local') : e($statut['data']['errorDesc'] ?? '') ?></div></div></div>
    <div class="col-md-3"><div class="kpi"><div class="kpi-label">Module (NIM)</div><div class="kpi-val fs-5 mono mt-2"><?= e($statut['data']['nim'] ?? ($appareil['nim'] ?? '—')) ?></div><div class="kpi-sub">NIF <?= e($appareil['nif'] ?? '') ?></div></div></div>
    <div class="col-md-3"><div class="kpi"><div class="kpi-label">Compteurs</div><div class="kpi-val"><?= (int) ($appareil['compteur_total'] ?? 0) ?></div><div class="kpi-sub"><?= (int) ($appareil['compteur_fv'] ?? 0) ?> factures · <?= (int) ($appareil['compteur_fa'] ?? 0) ?> avoirs</div></div></div>
    <div class="col-md-3"><div class="kpi <?= ($stats['echec'] ?? 0) + ($stats['en_attente'] ?? 0) ? 'kpi-alerte' : '' ?>"><div class="kpi-label">Factures</div><div class="kpi-val"><?= (int) ($stats['certifiee'] ?? 0) ?></div>
        <div class="kpi-sub">certifiées · <?= (int) ($stats['echec'] ?? 0) + (int) ($stats['en_attente'] ?? 0) ?> en attente</div></div></div>
</div>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <form method="post" class="carte h-100">
            <div class="carte-tete"><i class="bi bi-plug" aria-hidden="true"></i><h2>Client de certification</h2></div>
            <div class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="action" value="client">
                <fieldset class="mb-3"><legend class="form-label">Mode de connexion</legend>
                    <div class="form-check"><input class="form-check-input" type="radio" name="dgi_mode" id="m-local" value="local" <?= ($p['dgi_mode'] ?? 'local') === 'local' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="m-local"><strong>Simulateur local</strong> — appel direct, sans réseau (recommandé pour la démonstration)</label></div>
                    <div class="form-check"><input class="form-check-input" type="radio" name="dgi_mode" id="m-http" value="http" <?= ($p['dgi_mode'] ?? '') === 'http' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="m-http"><strong>API HTTP</strong> — le simulateur via son URL, ou l'API officielle</label></div>
                </fieldset>
                <label class="form-label" for="dgi_url">URL de l'API</label>
                <div class="input-group mb-1"><input class="form-control mono" id="dgi_url" name="dgi_url" value="<?= e($p['dgi_url'] ?? '') ?>">
                    <button type="button" class="btn btn-outline-secondary" onclick="document.getElementById('dgi_url').value = <?= e(json_encode($urlServeur)) ?>">Ce serveur</button></div>
                <div class="form-text mb-3">Simulateur sur ce poste : <span class="mono"><?= e($urlServeur) ?></span></div>
                <div class="row g-2">
                    <div class="col-8"><label class="form-label" for="dgi_jeton">Jeton d'accès</label>
                        <input class="form-control mono" id="dgi_jeton" name="dgi_jeton" placeholder="<?= e($jeton ? substr($jeton, 0, 6) . '…' . substr($jeton, -4) . ' (inchangé si vide)' : 'aucun') ?>" autocomplete="off"></div>
                    <div class="col-4"><label class="form-label" for="dgi_timeout">Délai max (s)</label>
                        <input class="form-control" type="number" id="dgi_timeout" name="dgi_timeout" min="2" max="60" value="<?= e($p['dgi_timeout'] ?? 10) ?>"></div>
                </div>
            </div>
            <div class="carte-tete border-top border-bottom-0 justify-content-end"><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button></div>
        </form>
    </div>
    <div class="col-xl-6">
        <form method="post" class="carte h-100">
            <div class="carte-tete"><i class="bi bi-sliders" aria-hidden="true"></i><h2>Comportement du simulateur</h2></div>
            <div class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="action" value="simulateur">
                <p class="small text-secondary">Testez la robustesse de la caisse face aux aléas du réseau : la vente est toujours enregistrée, la certification est relancée plus tard.</p>
                <label class="form-label" for="latence">Temps de réponse simulé : <output id="o-lat"><?= (int) ($p['dgi_sim_latence_ms'] ?? 0) ?></output> ms</label>
                <input type="range" class="form-range mb-3" id="latence" name="latence" min="0" max="3000" step="100" value="<?= (int) ($p['dgi_sim_latence_ms'] ?? 0) ?>" oninput="document.getElementById('o-lat').value = this.value">
                <label class="form-label" for="taux_echec">Taux d'erreurs réseau aléatoires : <output id="o-ech"><?= (int) ($p['dgi_sim_taux_echec'] ?? 0) ?></output> %</label>
                <input type="range" class="form-range mb-3" id="taux_echec" name="taux_echec" min="0" max="100" step="5" value="<?= (int) ($p['dgi_sim_taux_echec'] ?? 0) ?>" oninput="document.getElementById('o-ech').value = this.value">
                <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" role="switch" id="hors_ligne" name="hors_ligne" <?= ($p['dgi_sim_hors_ligne'] ?? '0') === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="hors_ligne"><strong>Simuler une panne totale</strong> du service DGI</label></div>
            </div>
            <div class="carte-tete border-top border-bottom-0">
                <button class="btn btn-outline-danger btn-sm" form="f-jeton"><i class="bi bi-key me-1" aria-hidden="true"></i>Régénérer le jeton</button>
                <a class="btn btn-outline-secondary btn-sm" target="_blank" href="<?= e(url('dgi_simulateur/verifier.php')) ?>"><i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>Page de vérification</a>
                <button class="btn btn-primary ms-auto"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Appliquer</button>
            </div>
        </form>
        <form method="post" id="f-jeton" data-confirm="Générer un nouveau jeton ? L'ancien ne fonctionnera plus."><?= csrf_field() ?><input type="hidden" name="action" value="jeton"></form>
    </div>
</div>

<section class="carte">
    <div class="carte-tete"><i class="bi bi-activity" aria-hidden="true"></i><h2>Journal des échanges avec le service DGI</h2>
        <form method="post" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="action" value="purger"><button class="btn btn-sm btn-outline-secondary">Purger (&gt; 24 h)</button></form></div>
    <div class="table-responsive"><table class="table table-hover align-middle">
        <thead><tr><th>Date</th><th>Requête</th><th class="num">HTTP</th><th class="num">Durée</th><th>Détail</th></tr></thead>
        <tbody>
        <?php foreach ($journal as $j): $okH = $j['http_code'] < 300; ?>
            <tr>
                <td class="small text-nowrap"><?= e(date('d/m H:i:s', strtotime($j['created_at']))) ?></td>
                <td class="mono small"><span class="fw-bold"><?= e($j['methode']) ?></span> /<?= e($j['route']) ?></td>
                <td class="num"><span class="pastille <?= $okH ? 'pastille-ok' : 'pastille-ko' ?>"><?= (int) $j['http_code'] ?></span></td>
                <td class="num small"><?= (int) $j['duree_ms'] ?> ms</td>
                <td><details><summary class="small">voir</summary>
                    <?php if ($j['requete']): ?><div class="small fw-semibold mt-2">Requête</div><pre class="small bg-light p-2 rounded mb-1" style="max-width:640px;white-space:pre-wrap"><?= e(json_encode(json_decode($j['requete']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre><?php endif; ?>
                    <div class="small fw-semibold">Réponse</div><pre class="small bg-light p-2 rounded mb-0" style="max-width:640px;white-space:pre-wrap"><?= e(json_encode(json_decode($j['reponse']), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></pre>
                </details></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$journal): ?><div class="vide"><i class="bi bi-activity" aria-hidden="true"></i>Aucun échange enregistré.</div><?php endif; ?>
    </div>
</section>
<?php layout_fin();
