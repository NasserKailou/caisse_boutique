<?php
/**
 * Borne de tickets (écran tactile plein écran) : le client choisit un service,
 * coche « prioritaire » s'il y a lieu (urgence, femme enceinte, personne âgée…)
 * et reçoit un ticket numéroté imprimé (imprimante thermique 80 mm).
 *   ?module=pharmacie|clinique|alimentation  limite les services affichés.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/file_attente.php';
$u = exiger_perm('file.borne');

$module = in_array($_GET['module'] ?? '', modules_actifs(), true) ? $_GET['module'] : null;
$services = array_values(array_filter(services_file(), fn($s) => !$module || $s['module'] === $module));
$logo = logo_url();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Borne de tickets — <?= e(param('boutique_nom')) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e(APP_VERSION) ?>">
    <style><?= theme_css() ?>
        #impression { display: none; }
        @media print {
            @page { size: 80mm auto; margin: 3mm; }
            body > *:not(#impression) { display: none !important; }
            #impression { display: block; width: 72mm; font-family: monospace; text-align: center; color: #000; }
            #impression .code { font-size: 46px; font-weight: 900; margin: 2mm 0; }
        }
        .borne-retour { position: fixed; inset: 0; background: rgba(2,6,23,.92); display: none; align-items: center; justify-content: center; z-index: 10; }
        .borne-retour.visible { display: flex; }
        .borne-retour .carte-ticket { background: #fff; color: #0f172a; border-radius: 18px; padding: 32px 48px; text-align: center; min-width: 340px; }
        .borne-retour .code { font-size: 5rem; font-weight: 900; font-family: var(--f-mono); line-height: 1; }
    </style>
</head>
<body>
<main class="borne">
    <?php if ($logo): ?><img src="<?= e($logo) ?>" alt="" style="max-height:80px" class="mb-3"><?php endif; ?>
    <h1>Bienvenue — <?= e(param('boutique_nom')) ?></h1>
    <p class="sous">Touchez le service souhaité pour prendre votre ticket</p>
    <?php if (!$services): ?>
        <p class="alert alert-warning">Aucun service de file d'attente n'est actif. L'administrateur peut les configurer dans « Files d'attente ».</p>
    <?php endif; ?>
    <div class="borne-services">
        <?php foreach ($services as $s): ?>
        <button type="button" class="borne-service" style="--srv: <?= e($s['couleur']) ?>" data-service="<?= (int) $s['id'] ?>">
            <span><?= e($s['nom']) ?></span><small>Tickets <?= e($s['prefixe']) ?></small>
        </button>
        <?php endforeach; ?>
    </div>
    <label class="borne-prio"><input type="checkbox" id="prio"> Prioritaire (urgence, femme enceinte, personne âgée ou handicapée)</label>
    <p class="small mt-4" style="color: var(--c-dark-muted)">Borne : <?= e($u['prenom'] . ' ' . $u['nom']) ?> · <a class="link-light" href="<?= e(url(page_accueil($u['role']))) ?>">Quitter</a></p>
</main>

<div class="borne-retour" id="retour" role="dialog" aria-modal="true" aria-labelledby="r-code">
    <div class="carte-ticket">
        <div class="text-uppercase fw-bold text-secondary">Votre ticket</div>
        <div class="code" id="r-code">—</div>
        <div class="fs-5 fw-semibold" id="r-service"></div>
        <div class="mt-2" id="r-devant"></div>
        <div class="text-secondary mt-3">Le ticket s'imprime… Surveillez l'écran d'appel.</div>
    </div>
</div>

<div id="impression" aria-hidden="true">
    <div><strong><?= e(param('boutique_nom')) ?></strong></div>
    <div><?= e(param('boutique_tel')) ?></div>
    <div style="border-top:1px dashed #000;margin:2mm 0"></div>
    <div id="i-service"></div>
    <div class="code" id="i-code"></div>
    <div id="i-prio"></div>
    <div id="i-devant"></div>
    <div id="i-date"></div>
    <div style="border-top:1px dashed #000;margin:2mm 0"></div>
    <div>Merci de patienter, vous serez appelé.</div>
</div>

<script>
(() => {
    const csrf = <?= json_encode(csrf_token()) ?>, api = <?= json_encode(url('file/api.php')) ?>;
    const retour = document.getElementById('retour');
    let occupe = false;
    document.querySelectorAll('[data-service]').forEach((b) => b.addEventListener('click', async () => {
        if (occupe) return;
        occupe = true;
        try {
            const r = await fetch(api + '?action=emettre', { method: 'POST', credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
                body: JSON.stringify({ service_id: +b.dataset.service, prioritaire: document.getElementById('prio').checked }) });
            const d = await r.json();
            if (!d.ok) throw new Error(d.message || 'Erreur');
            const t = d.ticket, devant = t.devant === 0 ? 'Vous êtes le prochain' : t.devant + ' personne(s) avant vous';
            document.getElementById('r-code').textContent = document.getElementById('i-code').textContent = t.code;
            document.getElementById('r-service').textContent = document.getElementById('i-service').textContent = t.service;
            document.getElementById('r-devant').textContent = document.getElementById('i-devant').textContent = devant;
            document.getElementById('i-prio').textContent = t.prioritaire ? '★ PRIORITAIRE ★' : '';
            document.getElementById('i-date').textContent = new Date().toLocaleString('fr-FR');
            retour.classList.add('visible');
            setTimeout(() => window.print(), 150);
            setTimeout(() => { retour.classList.remove('visible'); document.getElementById('prio').checked = false; occupe = false; }, 5000);
        } catch (e) {
            alert('Impossible d\'émettre le ticket : ' + e.message);
            occupe = false;
        }
    }));
})();
</script>
</body>
</html>
