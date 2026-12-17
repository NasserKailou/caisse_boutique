<?php
/**
 * Certification des factures — commune aux trois modules (alimentation, pharmacie, clinique).
 *   - environnement TEST / PRODUCTION (la production interdit les canaux simulés) ;
 *   - canal : MCF physique (fichiers + pilote Niger_Driver), API e-MCF de la DGI,
 *     ou leurs simulateurs ;
 *   - paramètres de chaque canal, relance des factures en attente ;
 *   - journal des échanges (certif_journal) et du simulateur e-MCF (dgi_sim_journal).
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
$u  = exiger_perm('admin');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        switch ($_POST['action'] ?? '') {
            case 'canal':
                $canal = (string) ($_POST['certif_canal'] ?? '');
                $env = ($_POST['certif_environnement'] ?? '') === 'PRODUCTION' ? 'PRODUCTION' : 'TEST';
                if (!isset(CANAUX_CERTIFICATION[$canal])) throw new VenteException('Canal inconnu.');
                if ($env === 'PRODUCTION' && canal_simule($canal)) {
                    throw new VenteException('En PRODUCTION, seuls le MCF physique et l\'API e-MCF de la DGI sont autorisés.');
                }
                if ($canal === 'emcf' && !filter_var((string) param('dgi_url', ''), FILTER_VALIDATE_URL)) {
                    throw new VenteException('Renseignez d\'abord l\'URL de l\'API e-MCF fournie par la DGI.');
                }
                if ($canal === 'mcf' && (trim((string) param('mcf_isf', '')) === '' || trim((string) param('mcf_nim', '')) === '')) {
                    throw new VenteException('Renseignez d\'abord l\'ISF et le NIM du MCF.');
                }
                $avant = certif_canal() . '/' . param('certif_environnement', 'TEST');
                param_definir('certif_canal', $canal);
                param_definir('certif_environnement', $env);
                audit('certif_canal', "$avant → $canal/$env");
                return 'Canal de certification : ' . canal_libelle($canal) . " — environnement $env.";

            case 'emcf':
                $urlApi = trim((string) ($_POST['dgi_url'] ?? ''));
                if ($urlApi !== '' && !filter_var($urlApi, FILTER_VALIDATE_URL)) throw new VenteException('URL de l\'API invalide.');
                if ($urlApi !== '' && certif_production() && !str_starts_with($urlApi, 'https://')) {
                    throw new VenteException('En production, l\'API e-MCF doit être appelée en HTTPS.');
                }
                param_definir('dgi_url', $urlApi);
                param_definir('dgi_timeout', (string) max(2, min(60, (int) ($_POST['dgi_timeout'] ?? 10))));
                $jeton = trim((string) ($_POST['dgi_jeton'] ?? ''));
                if ($jeton !== '') param_definir('dgi_jeton', $jeton);
                audit('certif_emcf', 'URL ' . ($urlApi ?: '(vide)') . ($jeton !== '' ? ', nouveau jeton' : ''));
                return 'Paramètres de l\'API e-MCF enregistrés.';

            case 'mcf':
                $isf = strtoupper(trim((string) ($_POST['mcf_isf'] ?? '')));
                $nim = strtoupper(trim((string) ($_POST['mcf_nim'] ?? '')));
                if ($isf !== '' && !preg_match('/^[A-Z0-9-]{3,30}$/', $isf)) throw new VenteException('ISF invalide.');
                if ($nim !== '' && !preg_match('/^[A-Z0-9-]{3,30}$/', $nim)) throw new VenteException('NIM invalide.');
                $dossier = trim(str_replace('\\', '/', (string) ($_POST['mcf_dossier'] ?? '')));
                if ($dossier !== '' && !is_dir($dossier) && !@mkdir($dossier, 0775, true)) {
                    throw new VenteException("Le dossier d'échange « $dossier » n'existe pas et ne peut pas être créé.");
                }
                $charset = in_array($_POST['mcf_charset'] ?? '', ['Windows-1252', 'UTF-8', 'ISO-8859-1'], true) ? $_POST['mcf_charset'] : 'Windows-1252';
                param_definir('mcf_isf', $isf);
                param_definir('mcf_nim', $nim);
                param_definir('mcf_dossier', $dossier);
                param_definir('mcf_delai_s', (string) max(5, min(120, (int) ($_POST['mcf_delai_s'] ?? 15))));
                param_definir('mcf_charset', $charset);
                audit('certif_mcf', "ISF $isf, NIM $nim, dossier " . ($dossier ?: '(défaut)'));
                return 'Paramètres du MCF enregistrés.';

            case 'simulateur':
                param_definir('dgi_sim_latence_ms', (string) max(0, min(10000, (int) ($_POST['latence'] ?? 0))));
                param_definir('dgi_sim_taux_echec', (string) max(0, min(100, (int) ($_POST['taux_echec'] ?? 0))));
                param_definir('dgi_sim_hors_ligne', isset($_POST['hors_ligne']) ? '1' : '0');
                param_definir('mcf_sim_hors_ligne', isset($_POST['mcf_hors_ligne']) ? '1' : '0');
                audit('certif_simulateur', 'latence ' . param('dgi_sim_latence_ms') . ' ms, échec ' . param('dgi_sim_taux_echec')
                      . ' %, e-MCF hors ligne ' . param('dgi_sim_hors_ligne') . ', MCF débranché ' . param('mcf_sim_hors_ligne'));
                return 'Comportement des simulateurs mis à jour.';

            case 'jeton':
                $jeton = bin2hex(random_bytes(24));
                $db->prepare("UPDATE dgi_sim_appareils SET token_hash = ? WHERE type = 'emcf'")->execute([hash('sha256', $jeton)]);
                param_definir('dgi_sim_jeton', $jeton);
                audit('certif_jeton', 'Nouveau jeton du simulateur e-MCF');
                return 'Nouveau jeton du simulateur e-MCF généré.';

            case 'certifier_tout':
                $r = certifier_en_attente();
                if ($r['certifiees'] < $r['total']) {
                    flash("{$r['certifiees']} / {$r['total']} facture(s) certifiée(s). Consultez le journal ci-dessous.", 'warning');
                    return null;
                }
                return "{$r['certifiees']} facture(s) certifiée(s).";

            case 'purger':
                $db->exec('DELETE FROM dgi_sim_journal WHERE created_at < NOW() - INTERVAL 1 DAY');
                return 'Journal du simulateur purgé (échanges de plus d\'un jour).';
        }
        return null;
    }, 'admin/dgi.php');
}

$p = parametres();
$canal = certif_canal();
$statut = certif_statut();
$mcfEtat = McfPasserelle::depuisParametres()->etat();
$appareils = $db->query('SELECT * FROM dgi_sim_appareils ORDER BY type')->fetchAll();
$stats = $db->query('SELECT statut_dgi, COUNT(*) n FROM ventes GROUP BY statut_dgi')->fetchAll(PDO::FETCH_KEY_PAIR);
$parCanal = $db->query("SELECT COALESCE(certif_canal, '—') canal, module, COUNT(*) n FROM ventes WHERE statut_dgi = 'certifiee' GROUP BY certif_canal, module ORDER BY canal, module")->fetchAll();
$journal = $db->query('SELECT j.* FROM certif_journal j ORDER BY j.id DESC LIMIT 40')->fetchAll();
$journalSim = $db->query('SELECT * FROM dgi_sim_journal ORDER BY id DESC LIMIT 20')->fetchAll();
$enAttente = (int) ($stats['echec'] ?? 0) + (int) ($stats['en_attente'] ?? 0);
$urlSim = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . url('dgi_simulateur/api.php');
$masquer = fn(string $j) => $j === '' ? 'aucun' : substr($j, 0, 6) . '…' . substr($j, -4) . ' (inchangé si vide)';

layout_debut('Certification DGI', 'dgi', $enAttente
    ? form_post('', 'class="m-0"') . '<input type="hidden" name="action" value="certifier_tout"><button class="btn btn-primary"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Certifier les ' . $enAttente . ' facture(s) en attente</button></form>' : '');
?>
<?php if (certif_production()): ?>
<div class="alert alert-success d-flex gap-2"><i class="bi bi-shield-check fs-5" aria-hidden="true"></i>
    <div><strong>Environnement de PRODUCTION.</strong> Les factures sont certifiées par <?= e(canal_libelle($canal)) ?> et ont valeur fiscale. Les canaux simulés sont désactivés.</div></div>
<?php elseif (canal_simule($canal)): ?>
<div class="alert alert-warning d-flex gap-2"><i class="bi bi-cone-striped fs-5" aria-hidden="true"></i>
    <div><strong>Environnement de TEST — canal simulé.</strong> Les factures portent un code « SIM… » et la mention « sans valeur fiscale ».
    Pour la mise en service : renseignez le MCF (ISF, NIM, dossier du pilote) ou l'API e-MCF (URL + jeton fournis par la DGI), testez, puis passez en PRODUCTION.</div></div>
<?php else: ?>
<div class="alert alert-info d-flex gap-2"><i class="bi bi-info-circle fs-5" aria-hidden="true"></i>
    <div><strong>Environnement de TEST sur un canal réel</strong> (<?= e(canal_libelle($canal)) ?>) : à utiliser avec l'environnement de test fourni par la DGI.</div></div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-3"><div class="kpi <?= $statut['ok'] ? '' : 'kpi-alerte' ?>"><div class="kpi-label">Canal actif</div>
        <div class="kpi-val fs-6 mt-2"><span class="tag-canal"><?= e(strtoupper(str_replace('_sim', ' sim.', $canal))) ?></span>
            <span class="pastille <?= $statut['ok'] ? 'pastille-ok' : 'pastille-ko' ?>"><?= $statut['ok'] ? 'Prêt' : 'Indisponible' ?></span></div>
        <div class="kpi-sub"><?= e($statut['message']) ?></div></div></div>
    <div class="col-md-3"><div class="kpi"><div class="kpi-label">Environnement</div><div class="kpi-val fs-5 mt-2"><?= certif_production() ? 'PRODUCTION' : 'TEST' ?></div>
        <div class="kpi-sub">NIM : <span class="mono"><?= e($statut['nim'] ?: '—') ?></span></div></div></div>
    <div class="col-md-3"><div class="kpi"><div class="kpi-label">Factures certifiées</div><div class="kpi-val"><?= (int) ($stats['certifiee'] ?? 0) ?></div>
        <div class="kpi-sub"><a href="<?= e(url('admin/integrite.php')) ?>">Contrôler la chaîne d'intégrité</a></div></div></div>
    <div class="col-md-3"><div class="kpi <?= $enAttente ? 'kpi-alerte' : '' ?>"><div class="kpi-label">En attente / échec</div><div class="kpi-val"><?= $enAttente ?></div>
        <div class="kpi-sub">relancées automatiquement à la prochaine vente</div></div></div>
</div>

<form method="post" class="carte mb-3" data-confirm="Changer le canal de certification de toutes les caisses ?">
    <?= csrf_field() ?><input type="hidden" name="action" value="canal">
    <div class="carte-tete"><i class="bi bi-diagram-3" aria-hidden="true"></i><h2>Canal de certification et environnement</h2></div>
    <div class="carte-corps row g-3">
        <fieldset class="col-lg-8"><legend class="form-label">Canal utilisé par les trois modules</legend>
            <?php foreach (CANAUX_CERTIFICATION as $c => $lib): ?>
            <div class="form-check mb-1"><input class="form-check-input" type="radio" name="certif_canal" id="c-<?= $c ?>" value="<?= $c ?>" <?= $canal === $c ? 'checked' : '' ?>>
                <label class="form-check-label" for="c-<?= $c ?>"><strong><?= e($lib) ?></strong><?= canal_simule($c) ? ' <span class="pastille pastille-attente">test</span>' : '' ?></label></div>
            <?php endforeach; ?>
            <div class="form-text">Un avoir est toujours certifié par le même canal que la facture qu'il annule.</div>
        </fieldset>
        <div class="col-lg-4">
            <label class="form-label" for="env">Environnement</label>
            <select class="form-select" id="env" name="certif_environnement">
                <option value="TEST" <?= certif_production() ? '' : 'selected' ?>>TEST (homologation, démonstration)</option>
                <option value="PRODUCTION" <?= certif_production() ? 'selected' : '' ?>>PRODUCTION (factures à valeur fiscale)</option>
            </select>
            <button class="btn btn-primary mt-3 w-100"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Appliquer</button>
        </div>
    </div>
</form>

<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <form method="post" class="carte h-100">
            <?= csrf_field() ?><input type="hidden" name="action" value="mcf">
            <div class="carte-tete"><i class="bi bi-cpu" aria-hidden="true"></i><h2>MCF physique (boîtier)</h2>
                <span class="ms-auto pastille <?= $mcfEtat['ok'] ? 'pastille-ok' : 'pastille-ko' ?>"><?= $mcfEtat['ok'] ? 'Dossier prêt' : 'Dossier inaccessible' ?></span></div>
            <div class="carte-corps">
                <p class="small text-secondary">L'application dépose chaque facture dans le dossier d'échange (<span class="mono">&lt;n°&gt;.txt</span>) ; le pilote
                    <strong>Niger_Driver</strong> la transmet au MCF et répond par <span class="mono">.rep</span> (compteurs, NIM, signature) ou <span class="mono">.err</span>.</p>
                <div class="row g-2">
                    <div class="col-6"><label class="form-label" for="isf">ISF</label><input class="form-control mono" id="isf" name="mcf_isf" maxlength="30" value="<?= e($p['mcf_isf'] ?? '') ?>"></div>
                    <div class="col-6"><label class="form-label" for="nim">NIM du MCF</label><input class="form-control mono" id="nim" name="mcf_nim" maxlength="30" value="<?= e($p['mcf_nim'] ?? '') ?>"></div>
                    <div class="col-12"><label class="form-label" for="dos">Dossier d'échange du pilote</label>
                        <input class="form-control mono" id="dos" name="mcf_dossier" value="<?= e($p['mcf_dossier'] ?? '') ?>" placeholder="<?= e(APP_ROOT . '/mcf') ?>">
                        <div class="form-text">Actuel : <span class="mono"><?= e($mcfEtat['dossier']) ?></span><?= $mcfEtat['en_attente'] ? ' — <strong class="text-danger">' . (int) $mcfEtat['en_attente'] . ' fichier(s) non pris par le pilote</strong>' : '' ?></div></div>
                    <div class="col-6"><label class="form-label" for="del">Délai de réponse (s)</label><input class="form-control" type="number" id="del" name="mcf_delai_s" min="5" max="120" value="<?= e($p['mcf_delai_s'] ?? 15) ?>"></div>
                    <div class="col-6"><label class="form-label" for="cs">Encodage des fichiers</label><select class="form-select" id="cs" name="mcf_charset">
                        <?php foreach (['Windows-1252', 'ISO-8859-1', 'UTF-8'] as $cs): ?><option <?= ($p['mcf_charset'] ?? 'Windows-1252') === $cs ? 'selected' : '' ?>><?= $cs ?></option><?php endforeach; ?></select></div>
                </div>
            </div>
            <div class="carte-tete border-top border-bottom-0 justify-content-end"><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button></div>
        </form>
    </div>
    <div class="col-xl-6">
        <form method="post" class="carte h-100">
            <?= csrf_field() ?><input type="hidden" name="action" value="emcf">
            <div class="carte-tete"><i class="bi bi-cloud-check" aria-hidden="true"></i><h2>API e-MCF de la DGI</h2></div>
            <div class="carte-corps">
                <p class="small text-secondary">Certification en ligne : demande de facture, confirmation, puis code DGI, compteurs, signature et QR code.
                    URL et jeton sont fournis par la DGI lors de l'enrôlement.</p>
                <label class="form-label" for="dgi_url">URL de l'API</label>
                <input class="form-control mono mb-1" id="dgi_url" name="dgi_url" value="<?= e($p['dgi_url'] ?? '') ?>" placeholder="https://…">
                <div class="form-text mb-3">Pour tester le client HTTP contre le simulateur : <span class="mono"><?= e($urlSim) ?></span></div>
                <div class="row g-2">
                    <div class="col-8"><label class="form-label" for="dgi_jeton">Jeton d'accès</label>
                        <input class="form-control mono" id="dgi_jeton" name="dgi_jeton" placeholder="<?= e($masquer((string) ($p['dgi_jeton'] ?? ''))) ?>" autocomplete="off"></div>
                    <div class="col-4"><label class="form-label" for="dgi_timeout">Délai max (s)</label>
                        <input class="form-control" type="number" id="dgi_timeout" name="dgi_timeout" min="2" max="60" value="<?= e($p['dgi_timeout'] ?? 10) ?>"></div>
                </div>
            </div>
            <div class="carte-tete border-top border-bottom-0 justify-content-end"><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button></div>
        </form>
    </div>
</div>

<?php if (!certif_production()): ?>
<div class="row g-3 mb-3">
    <div class="col-xl-6">
        <form method="post" class="carte h-100">
            <?= csrf_field() ?><input type="hidden" name="action" value="simulateur">
            <div class="carte-tete"><i class="bi bi-sliders" aria-hidden="true"></i><h2>Comportement des simulateurs</h2></div>
            <div class="carte-corps">
                <p class="small text-secondary">Testez la robustesse face aux aléas : la facture est toujours enregistrée, la certification est relancée plus tard, sans doublon.</p>
                <label class="form-label" for="latence">Temps de réponse e-MCF : <output id="o-lat"><?= (int) ($p['dgi_sim_latence_ms'] ?? 0) ?></output> ms</label>
                <input type="range" class="form-range mb-3" id="latence" name="latence" min="0" max="3000" step="100" value="<?= (int) ($p['dgi_sim_latence_ms'] ?? 0) ?>" oninput="document.getElementById('o-lat').value = this.value">
                <label class="form-label" for="taux_echec">Erreurs réseau aléatoires e-MCF : <output id="o-ech"><?= (int) ($p['dgi_sim_taux_echec'] ?? 0) ?></output> %</label>
                <input type="range" class="form-range mb-3" id="taux_echec" name="taux_echec" min="0" max="100" step="5" value="<?= (int) ($p['dgi_sim_taux_echec'] ?? 0) ?>" oninput="document.getElementById('o-ech').value = this.value">
                <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="hors_ligne" name="hors_ligne" <?= ($p['dgi_sim_hors_ligne'] ?? '0') === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="hors_ligne">Simuler une <strong>panne de l'API e-MCF</strong></label></div>
                <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="mcf_hors_ligne" name="mcf_hors_ligne" <?= ($p['mcf_sim_hors_ligne'] ?? '0') === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="mcf_hors_ligne">Simuler un <strong>MCF débranché</strong> (pas de réponse du pilote)</label></div>
            </div>
            <div class="carte-tete border-top border-bottom-0">
                <button class="btn btn-outline-danger btn-sm" form="f-jeton"><i class="bi bi-key me-1" aria-hidden="true"></i>Régénérer le jeton e-MCF simulé</button>
                <a class="btn btn-outline-secondary btn-sm" target="_blank" href="<?= e(url('dgi_simulateur/verifier.php')) ?>"><i class="bi bi-qr-code-scan me-1" aria-hidden="true"></i>Vérification</a>
                <button class="btn btn-primary ms-auto"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Appliquer</button>
            </div>
        </form>
        <form method="post" id="f-jeton" data-confirm="Générer un nouveau jeton pour l'e-MCF simulé ?"><?= csrf_field() ?><input type="hidden" name="action" value="jeton"></form>
    </div>
    <div class="col-xl-6">
        <section class="carte h-100">
            <div class="carte-tete"><i class="bi bi-motherboard" aria-hidden="true"></i><h2>Appareils simulés</h2></div>
            <table class="table mb-0"><thead><tr><th>Type</th><th>NIM / ISF</th><th class="num">FV</th><th class="num">FA</th><th class="num">Total</th></tr></thead><tbody>
            <?php foreach ($appareils as $a): ?>
                <tr><td><?= $a['type'] === 'mcf' ? 'MCF' : 'e-MCF' ?></td><td class="mono small"><?= e($a['nim']) ?><?= $a['isf'] ? '<br>' . e($a['isf']) : '' ?></td>
                    <td class="num"><?= (int) $a['compteur_fv'] ?></td><td class="num"><?= (int) $a['compteur_fa'] ?></td><td class="num fw-semibold"><?= (int) $a['compteur_total'] ?></td></tr>
            <?php endforeach; ?></tbody></table>
            <div class="carte-corps small text-secondary">Pour simuler le pilote réel (dépôt de fichiers puis réponse asynchrone) :
                <span class="mono">php outils/pilote_mcf_simule.php</span> avec le canal « MCF physique ».</div>
        </section>
    </div>
</div>
<?php endif; ?>

<section class="carte mb-3">
    <div class="carte-tete"><i class="bi bi-pie-chart" aria-hidden="true"></i><h2>Factures certifiées par canal et module</h2></div>
    <table class="table mb-0"><thead><tr><th>Canal</th><th>Module</th><th class="num">Factures + avoirs</th></tr></thead><tbody>
    <?php foreach ($parCanal as $r): ?><tr><td><?= e(isset(CANAUX_CERTIFICATION[$r['canal']]) ? canal_libelle($r['canal']) : $r['canal']) ?></td><td><?= pastille_module($r['module']) ?></td><td class="num"><?= (int) $r['n'] ?></td></tr><?php endforeach; ?>
    </tbody></table>
</section>

<section class="carte mb-3">
    <div class="carte-tete"><i class="bi bi-activity" aria-hidden="true"></i><h2>Journal de certification (40 derniers échanges)</h2></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0">
        <thead><tr><th>Date</th><th>Facture</th><th>Canal</th><th>Résultat</th><th class="num">Durée</th><th>Détail</th></tr></thead>
        <tbody>
        <?php foreach ($journal as $j): ?>
            <tr>
                <td class="small text-nowrap"><?= e(date('d/m H:i:s', strtotime($j['created_at']))) ?></td>
                <td class="mono small"><?= e($j['numero'] ?? '') ?> <span class="text-secondary"><?= e($j['type'] ?? '') ?></span></td>
                <td><span class="tag-canal"><?= e($j['canal']) ?></span></td>
                <td><span class="pastille <?= $j['statut'] === 'certifiee' ? 'pastille-ok' : 'pastille-ko' ?>"><?= e(['certifiee' => 'Certifiée', 'erreur' => 'Erreur', 'delai' => 'Délai dépassé'][$j['statut']]) ?></span>
                    <?php if ($j['message']): ?><div class="small text-danger"><?= e($j['message']) ?></div><?php endif; ?></td>
                <td class="num small"><?= (int) $j['duree_ms'] ?> ms</td>
                <td><details><summary class="small">voir</summary>
                    <div class="small fw-semibold mt-2">Envoyé</div><pre class="small bg-light p-2 rounded mb-1" style="max-width:640px;white-space:pre-wrap"><?= e($j['requete'] ?? '') ?></pre>
                    <div class="small fw-semibold">Reçu</div><pre class="small bg-light p-2 rounded mb-0" style="max-width:640px;white-space:pre-wrap"><?= e($j['reponse'] ?? '—') ?></pre>
                </details></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if (!$journal): ?><div class="vide"><i class="bi bi-activity" aria-hidden="true"></i>Aucun échange enregistré.</div><?php endif; ?>
    </div>
</section>

<?php if ($journalSim): ?>
<section class="carte">
    <div class="carte-tete"><i class="bi bi-hdd-network" aria-hidden="true"></i><h2>Côté simulateur e-MCF (requêtes reçues)</h2>
        <form method="post" class="ms-auto"><?= csrf_field() ?><input type="hidden" name="action" value="purger"><button class="btn btn-sm btn-outline-secondary">Purger (&gt; 24 h)</button></form></div>
    <div class="table-responsive"><table class="table table-sm mb-0">
        <thead><tr><th>Date</th><th>Requête</th><th class="num">HTTP</th><th class="num">Durée</th></tr></thead>
        <tbody><?php foreach ($journalSim as $j): ?>
            <tr><td class="small"><?= e(date('d/m H:i:s', strtotime($j['created_at']))) ?></td><td class="mono small"><strong><?= e($j['methode']) ?></strong> /<?= e($j['route']) ?></td>
                <td class="num"><span class="pastille <?= $j['http_code'] < 300 ? 'pastille-ok' : 'pastille-ko' ?>"><?= (int) $j['http_code'] ?></span></td><td class="num small"><?= (int) $j['duree_ms'] ?> ms</td></tr>
        <?php endforeach; ?></tbody>
    </table></div>
</section>
<?php endif; ?>
<?php layout_fin();
