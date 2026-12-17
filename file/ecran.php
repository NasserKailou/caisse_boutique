<?php
/**
 * Écran d'appel (téléviseur de la salle d'attente) : ticket appelé en grand,
 * derniers appels, nombre de personnes en attente par service. Annonce vocale
 * (synthèse vocale du navigateur) et carillon à chaque nouvel appel ou rappel.
 *   ?module=pharmacie|clinique|alimentation  limite l'affichage à un module.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/file_attente.php';
$u = exiger_perm('file.guichet', 'file.borne');
$module = in_array($_GET['module'] ?? '', modules_actifs(), true) ? $_GET['module'] : '';
$logo = logo_url();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Écran d'appel — <?= e(param('boutique_nom')) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e(APP_VERSION) ?>">
    <?= theme_css() ?>
    <style>
        .son { position: fixed; bottom: 16px; right: 16px; z-index: 5; }
    </style>
</head>
<body>
<main class="ecran">
    <header class="ecran-tete">
        <?php if ($logo): ?><img src="<?= e($logo) ?>" alt="" style="max-height:48px"><?php endif; ?>
        <h1><?= e(param('boutique_nom')) ?><?= $module ? ' — ' . e(libelle_module($module)) : '' ?></h1>
        <span class="heure" id="heure"><?= date('H:i') ?></span>
    </header>
    <section class="ecran-courant" id="courant" aria-live="assertive">
        <div class="label">Ticket appelé</div>
        <div class="code" id="c-code">—</div>
        <div class="guichet" id="c-guichet"></div>
        <div class="fs-4 mt-2" id="c-service" style="color: var(--c-dark-muted)"></div>
    </section>
    <section class="ecran-liste">
        <h2>Derniers appels</h2>
        <div id="appels" class="d-flex flex-column gap-2"></div>
        <h2 class="mt-4">En attente</h2>
        <div class="ecran-attente" id="attente"></div>
        <div class="mt-auto pt-4"><?= signature_editeur('sombre') ?></div>
    </section>
</main>
<button type="button" class="btn btn-warning son" id="son">🔊 Activer les annonces sonores</button>

<script>
(() => {
    const api = <?= json_encode(url('file/api.php?action=ecran&module=' . $module)) ?>;
    const $ = (id) => document.getElementById(id);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    let sonActif = false, dernier = null, ctx = null;

    $('son').addEventListener('click', () => {
        sonActif = true;
        ctx = new (window.AudioContext || window.webkitAudioContext)();
        $('son').remove();
        annoncer({ code: '', guichet: '' }, true);
    });

    function carillon() {
        if (!ctx) return;
        [660, 880].forEach((f, i) => {
            const o = ctx.createOscillator(), g = ctx.createGain();
            o.frequency.value = f; o.connect(g); g.connect(ctx.destination);
            const t = ctx.currentTime + i * 0.35;
            g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.4, t + 0.03); g.gain.exponentialRampToValueAtTime(0.0001, t + 0.6);
            o.start(t); o.stop(t + 0.65);
        });
    }

    function annoncer(a, test = false) {
        if (!sonActif) return;
        carillon();
        if (!('speechSynthesis' in window)) return;
        // « P-012 » est lu « ticket P, 12 »
        const m = /^([A-Z]+)-0*(\d+)$/.exec(a.code || '');
        const texte = test ? 'Annonces sonores activées.' : `Ticket ${m ? m[1] + ', ' + m[2] : a.code}. Présentez-vous au ${a.guichet || 'guichet'}.`;
        setTimeout(() => {
            const u = new SpeechSynthesisUtterance(texte);
            u.lang = 'fr-FR'; u.rate = 0.9;
            speechSynthesis.cancel(); speechSynthesis.speak(u);
        }, 700);
    }

    async function rafraichir() {
        try {
            const r = await fetch(api, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            if (r.status === 401) { location.reload(); return; }
            const d = await r.json();
            if (!d.ok) return;
            $('heure').textContent = d.heure;
            const a = d.appels[0];
            if (a) {
                const cle = a.id + ':' + a.nb_appels + ':' + a.appele_at;
                if (cle !== dernier) {
                    $('c-code').textContent = a.code;
                    $('c-guichet').textContent = '→ ' + (a.guichet || 'Guichet');
                    $('c-service').textContent = a.service;
                    if (dernier !== null) {
                        $('courant').classList.remove('flash'); void $('courant').offsetWidth; $('courant').classList.add('flash');
                        annoncer(a);
                    }
                    dernier = cle;
                }
            } else if (dernier === null) {
                dernier = '';
            }
            $('appels').innerHTML = d.appels.slice(1).map((x) =>
                `<div class="ecran-appel" style="--srv:${esc(x.couleur)}"><span>${esc(x.code)}</span><span class="small fw-normal">${esc(x.service)}</span><span class="g">${esc(x.guichet)}</span></div>`).join('')
                || '<div style="color:var(--c-dark-muted)">—</div>';
            $('attente').innerHTML = d.services.map((s) => `<span>${esc(s.nom)} : <strong>${+s.en_attente || 0}</strong></span>`).join('');
        } catch (e) { /* réseau : on réessaie au prochain cycle */ }
    }
    rafraichir();
    setInterval(rafraichir, 3000);
})();
</script>
</body>
</html>
