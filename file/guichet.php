<?php
/**
 * Mon guichet : l'agent choisit les services qu'il traite et le nom de son guichet,
 * appelle le ticket suivant (les prioritaires d'abord), le rappelle, le marque absent
 * ou servi. Le ticket appelé s'affiche sur l'écran d'appel avec annonce vocale.
 * Raccourcis : F2 suivant · F4 rappeler · F8 absent.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/file_attente.php';
$u = exiger_perm('file.guichet');
$services = services_file();
// Services cochés par défaut selon le rôle
$defaut = match ($u['role']) {
    'pharmacien', 'caissier', 'vendeur' => ['pharmacie', 'alimentation'],
    'accueil'               => ['clinique'],
    'laborantin'            => ['clinique'],
    default                 => ['clinique'],
};

layout_debut('Mon guichet', 'file/guichet.php',
    '<a class="btn btn-outline-secondary" target="_blank" href="' . e(url('file/ecran.php')) . '"><i class="bi bi-tv me-1" aria-hidden="true"></i>Ouvrir l\'écran d\'appel</a>');
?>
<div class="row g-4">
<div class="col-lg-5">
    <section class="carte mb-3">
        <div class="carte-tete"><h2>Ticket en cours</h2><span class="ms-auto small text-secondary" id="g-nom-guichet"></span></div>
        <div class="guichet-appel" aria-live="polite">
            <div class="code" id="g-code">—</div>
            <div class="mt-1 fw-semibold" id="g-service">Aucun ticket appelé</div>
            <div class="small text-secondary" id="g-info"></div>
        </div>
        <div class="carte-corps d-grid gap-2">
            <button class="btn btn-primary btn-lg" id="b-suivant"><i class="bi bi-megaphone me-1" aria-hidden="true"></i>Appeler le suivant <kbd>F2</kbd></button>
            <div class="d-flex gap-2">
                <button class="btn btn-outline-secondary flex-fill" id="b-rappel" disabled><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Rappeler <kbd>F4</kbd></button>
                <button class="btn btn-outline-danger flex-fill" id="b-absent" disabled><i class="bi bi-person-x me-1" aria-hidden="true"></i>Absent <kbd>F8</kbd></button>
                <button class="btn btn-outline-success flex-fill" id="b-fini" disabled><i class="bi bi-check2 me-1" aria-hidden="true"></i>Servi</button>
            </div>
        </div>
    </section>
    <section class="carte">
        <div class="carte-tete"><h2>Réglages du guichet</h2></div>
        <div class="carte-corps">
            <label class="form-label" for="g-guichet">Nom affiché sur l'écran</label>
            <input class="form-control mb-3" id="g-guichet" maxlength="30" value="<?= e($u['guichet'] ?? '') ?>" placeholder="Guichet 1, Comptoir 2, Labo…">
            <fieldset><legend class="form-label fs-6">Services traités</legend>
            <?php foreach ($services as $s): ?>
                <div class="form-check"><input class="form-check-input" type="checkbox" value="<?= (int) $s['id'] ?>" id="s<?= (int) $s['id'] ?>" data-module="<?= e($s['module']) ?>"
                    <?= in_array($s['module'], $defaut, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="s<?= (int) $s['id'] ?>"><span class="ticket-file" style="background:<?= e($s['couleur']) ?>"><?= e($s['prefixe']) ?></span> <?= e($s['nom']) ?></label></div>
            <?php endforeach; ?>
            <?php if (!$services): ?><p class="text-secondary mb-0">Aucun service actif.</p><?php endif; ?>
            </fieldset>
        </div>
    </section>
</div>
<div class="col-lg-7">
    <div class="row g-3 mb-3">
        <div class="col-3"><div class="kpi"><div class="kpi-label">Émis</div><div class="kpi-val" id="k-emis">0</div></div></div>
        <div class="col-3"><div class="kpi"><div class="kpi-label">Servis</div><div class="kpi-val" id="k-servis">0</div></div></div>
        <div class="col-3"><div class="kpi"><div class="kpi-label">Absents</div><div class="kpi-val" id="k-absents">0</div></div></div>
        <div class="col-3"><div class="kpi"><div class="kpi-label">Attente moy.</div><div class="kpi-val" id="k-moy">0</div><div class="kpi-sub">minutes</div></div></div>
    </div>
    <section class="carte">
        <div class="carte-tete"><h2>En attente</h2><span class="ms-auto badge text-bg-warning" id="k-attente">0</span></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Ticket</th><th>Service</th><th>Nom</th><th class="num">Attente</th></tr></thead>
            <tbody id="g-liste"><tr><td colspan="4" class="text-secondary">Chargement…</td></tr></tbody>
        </table></div>
    </section>
</div>
</div>
<?php
$js = '<script>window.GUICHET = ' . json_encode(['api' => url('file/api.php'), 'csrf' => csrf_token(), 'uid' => $u['id']]) . ';</script>' . <<<'JS'
<script>
(() => {
    const G = window.GUICHET, $ = (id) => document.getElementById(id);
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const cle = 'guichet.' + G.uid;
    const cases = [...document.querySelectorAll('fieldset input[type=checkbox]')];
    let courant = null;

    // Réglages mémorisés sur ce poste
    try {
        const r = JSON.parse(localStorage.getItem(cle) || 'null');
        if (r) { cases.forEach((c) => c.checked = r.services.includes(+c.value)); if (r.guichet) $('g-guichet').value = r.guichet; }
    } catch (e) { /* réglages illisibles : valeurs par défaut */ }
    const services = () => cases.filter((c) => c.checked).map((c) => +c.value);
    const memoriser = () => localStorage.setItem(cle, JSON.stringify({ services: services(), guichet: $('g-guichet').value.trim() }));
    cases.forEach((c) => c.addEventListener('change', () => { memoriser(); rafraichir(); }));
    $('g-guichet').addEventListener('change', memoriser);

    async function appel(action, corps) {
        const r = await fetch(G.api + '?action=' + action, { method: 'POST', credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': G.csrf }, body: JSON.stringify(corps || {}) });
        const d = await r.json();
        if (!d.ok) throw new Error(d.message || 'Erreur');
        return d;
    }

    function afficherCourant(t) {
        courant = t;
        $('g-code').textContent = t ? t.code : '—';
        $('g-service').textContent = t ? t.service : 'Aucun ticket appelé';
        $('g-info').textContent = t ? [t.nom, t.priorite == 1 ? 'Prioritaire' : '', t.nb_appels > 1 ? t.nb_appels + ' appels' : ''].filter(Boolean).join(' · ') : '';
        $('g-nom-guichet').textContent = t && t.guichet ? t.guichet : '';
        ['b-rappel', 'b-absent', 'b-fini'].forEach((b) => $(b).disabled = !t);
    }

    async function rafraichir() {
        try {
            const r = await fetch(G.api + '?action=guichet&services=' + services().join(','), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
            const d = await r.json();
            if (!d.ok) return;
            afficherCourant(d.courant);
            $('k-emis').textContent = d.stats.emis; $('k-servis').textContent = d.stats.servis;
            $('k-absents').textContent = d.stats.absents; $('k-moy').textContent = d.stats.attente_moy;
            $('k-attente').textContent = d.attente.length;
            $('g-liste').innerHTML = d.attente.map((t) => `<tr${t.priorite == 1 ? ' class="table-warning"' : ''}>
                <td><span class="ticket-file" style="background:${esc(t.couleur)}">${esc(t.code)}</span>${t.priorite == 1 ? ' <span class="pastille pastille-attente">Prioritaire</span>' : ''}</td>
                <td>${esc(t.service)}</td><td>${esc(t.nom || '')}</td><td class="num">${+t.minutes} min</td></tr>`).join('')
                || '<tr><td colspan="4" class="text-secondary">Personne en attente.</td></tr>';
        } catch (e) { /* réseau : prochain cycle */ }
    }

    async function agir(fn) {
        try { await fn(); } catch (e) { alert(e.message); }
        rafraichir();
    }
    const suivant = () => agir(async () => {
        if (!services().length) throw new Error('Cochez au moins un service.');
        const d = await appel('appeler', { services: services(), guichet: $('g-guichet').value.trim() });
        if (!d.ticket) alert('Personne en attente pour les services sélectionnés.');
    });
    const rappeler = () => courant && agir(() => appel('rappeler', { id: courant.id, guichet: $('g-guichet').value.trim() }));
    const absent = () => courant && agir(() => appel('cloturer', { id: courant.id, statut: 'absent' }));
    const fini = () => courant && agir(() => appel('cloturer', { id: courant.id, statut: 'termine' }));
    $('b-suivant').addEventListener('click', suivant);
    $('b-rappel').addEventListener('click', rappeler);
    $('b-absent').addEventListener('click', absent);
    $('b-fini').addEventListener('click', fini);
    document.addEventListener('keydown', (e) => {
        const k = { F2: suivant, F4: rappeler, F8: absent }[e.key];
        if (k) { e.preventDefault(); k(); }
    });
    rafraichir();
    setInterval(rafraichir, 5000);
})();
</script>
JS;
layout_fin($js);
