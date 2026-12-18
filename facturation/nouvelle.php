<?php
/**
 * Nouvelle facture client (A4) : facture de vente, d'acompte, à l'exportation,
 * prix HT ou TTC, taxe spécifique, précompte ISB. Certifiée dès l'enregistrement.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/facturation.php';
$u = exiger_perm('facturation.factures');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    try {
        $id = creer_facture_client($_POST, $u['id']);
        $v = charger_vente($id);
        flash($v['statut_dgi'] === 'certifiee'
            ? "Facture {$v['numero']} enregistrée et certifiée."
            : "Facture {$v['numero']} enregistrée — certification en attente : " . ($v['dgi_message'] ?: 'relancez-la depuis la liste.'),
            $v['statut_dgi'] === 'certifiee' ? 'success' : 'warning');
        rediriger('facturation/facture.php?id=' . $id);
    } catch (VenteException $e) {
        flash($e->getMessage(), 'danger');
        $_SESSION['facture_brouillon'] = $_POST;
        rediriger('facturation/nouvelle.php');
    }
}

$brouillon = $_SESSION['facture_brouillon'] ?? null;
unset($_SESSION['facture_brouillon']);
$clients = clients_facturation();
$articles = array_map(fn($a) => ['id' => (int) $a['id'], 'ref' => $a['reference'], 'des' => $a['designation'], 'unite' => $a['unite'],
                                 'prix' => (float) $a['prix_ht'], 'groupe' => $a['groupe_taxe'], 'ts' => (float) $a['taxe_specifique']], articles_facturation());
$groupes = groupes_taxe();
$clientPre = (int) ($_GET['client'] ?? ($brouillon['client_id'] ?? 0));
$val = fn(string $k, string $def = '') => e($brouillon[$k] ?? $def);

layout_debut('Nouvelle facture client', 'facturation/nouvelle.php');
?>
<form method="post" id="f-facture" novalidate>
<?= csrf_field() ?>
<div class="row g-3">
<div class="col-xxl-9">
    <section class="carte mb-3"><div class="carte-tete"><h2>Document</h2></div><div class="carte-corps">
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label" for="type">Type de facture</label>
                <select class="form-select" id="type" name="type">
                    <?php foreach (TYPES_FACTURE as $t => $l): if (!est_type_vente($t)) continue; ?>
                        <option value="<?= $t ?>" <?= ($brouillon['type'] ?? 'FV') === $t ? 'selected' : '' ?>><?= e("$t — $l") ?></option>
                    <?php endforeach; ?></select></div>
            <div class="col-md-3"><span class="form-label d-block">Prix saisis</span>
                <div class="btn-group w-100" role="group" aria-label="Mode de prix">
                    <input type="radio" class="btn-check" name="mode_prix" id="mp-ht" value="HT" <?= ($brouillon['mode_prix'] ?? 'HT') === 'HT' ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="mp-ht">HT</label>
                    <input type="radio" class="btn-check" name="mode_prix" id="mp-ttc" value="TTC" <?= ($brouillon['mode_prix'] ?? '') === 'TTC' ? 'checked' : '' ?>><label class="btn btn-outline-primary" for="mp-ttc">TTC</label>
                </div></div>
            <div class="col-md-3"><label class="form-label" for="echeance">Échéance</label>
                <input class="form-control" type="date" id="echeance" name="echeance" value="<?= $val('echeance', date('Y-m-d', strtotime('+30 days'))) ?>"></div>
            <div class="col-md-2 d-flex align-items-end"><div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" id="isb" name="isb" value="1" <?= !empty($brouillon['isb']) ? 'checked' : '' ?>>
                <label class="form-check-label" for="isb">Précompte ISB</label></div></div>
            <div class="col-12"><label class="form-label" for="objet">Objet</label>
                <input class="form-control" id="objet" name="objet" maxlength="255" placeholder="Ex. : Maintenance du parc informatique — décembre" value="<?= $val('objet') ?>"></div>
        </div>
        <div class="form-text" id="aide-export" hidden>Facture à l'exportation : seuls les groupes <?= e(implode(', ', GROUPES_EXPORT)) ?> sont admis.</div>
    </div></section>

    <section class="carte mb-3"><div class="carte-tete"><h2>Lignes</h2>
        <div class="ms-auto d-flex gap-2">
            <select class="form-select form-select-sm" id="choix-article" aria-label="Ajouter un article du catalogue" style="min-width:16rem">
                <option value="">+ Article du catalogue…</option>
                <?php foreach ($articles as $a): ?><option value="<?= $a['id'] ?>"><?= e(($a['ref'] ? $a['ref'] . ' — ' : '') . $a['des']) ?></option><?php endforeach; ?>
            </select>
            <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" id="ajout-ligne"><i class="bi bi-plus-lg" aria-hidden="true"></i> Ligne libre</button>
        </div></div>
        <div class="table-responsive"><table class="table align-middle mb-0" id="t-lignes">
            <thead><tr><th style="min-width:16rem">Désignation</th><th style="width:7rem">Qté</th><th style="width:7rem">Unité</th>
                <th style="width:9rem">P.U. <span class="lib-mode">HT</span></th><th style="width:8rem">Taxe</th><th style="width:7rem" title="Taxe spécifique par unité">Taxe spéc.</th>
                <th class="num" style="width:9rem">Montant</th><th style="width:5rem"><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody></tbody>
        </table></div>
        <template id="tpl-ligne"><tr>
            <td><input class="form-control form-control-sm" name="lignes[__][designation]" maxlength="150" required aria-label="Désignation">
                <input type="hidden" name="lignes[__][article_id]"><input type="hidden" name="lignes[__][reference]">
                <div class="form-check small mt-1 enreg"><input class="form-check-input" type="checkbox" name="lignes[__][enregistrer]" value="1" id="enr-__"><label class="form-check-label" for="enr-__">Ajouter au catalogue</label></div></td>
            <td><input class="form-control form-control-sm" name="lignes[__][quantite]" inputmode="decimal" value="1" required aria-label="Quantité"></td>
            <td><input class="form-control form-control-sm" name="lignes[__][unite]" list="unites" value="unité" maxlength="10" aria-label="Unité"></td>
            <td><input class="form-control form-control-sm" name="lignes[__][prix]" inputmode="decimal" required aria-label="Prix unitaire"></td>
            <td><select class="form-select form-select-sm" name="lignes[__][groupe]" aria-label="Groupe de taxe">
                <?php foreach ($groupes as $g): ?><option value="<?= e($g['code']) ?>" data-taux="<?= (float) $g['taux'] ?>" <?= $g['code'] === 'B' ? 'selected' : '' ?>><?= e($g['code'] . ' · ' . fmt_taux($g['taux'])) ?></option><?php endforeach; ?>
            </select></td>
            <td><input class="form-control form-control-sm" name="lignes[__][ts]" inputmode="decimal" value="0" aria-label="Taxe spécifique par unité"></td>
            <td class="num fw-semibold montant">0</td>
            <td><button type="button" class="btn btn-sm btn-outline-danger suppr" aria-label="Supprimer la ligne"><i class="bi bi-trash" aria-hidden="true"></i></button></td>
        </tr></template>
        <datalist id="unites"><?php foreach (UNITES_ARTICLE as $un): ?><option value="<?= e($un) ?>"><?php endforeach; ?></datalist>
    </section>

    <section class="carte mb-3"><div class="carte-tete"><h2>Règlement et mentions</h2></div><div class="carte-corps">
        <div class="row g-2">
            <div class="col-md-4"><label class="form-label" for="mode_paiement">Mode de paiement</label>
                <select class="form-select" id="mode_paiement" name="mode_paiement">
                    <?php foreach (MODES_PAIEMENT_FACTURE as $mp): ?><option value="<?= $mp ?>" <?= ($brouillon['mode_paiement'] ?? 'virement') === $mp ? 'selected' : '' ?>><?= e(libelle_paiement($mp)) ?></option><?php endforeach; ?>
                </select></div>
            <div class="col-md-4" id="bloc-operateur" hidden><label class="form-label" for="operateur">Opérateur</label>
                <select class="form-select" id="operateur" name="operateur_paiement"><?php foreach (operateurs_mobile_money() as $op): ?><option><?= e($op) ?></option><?php endforeach; ?></select></div>
            <div class="col-md-4"><label class="form-label" for="reference_paiement">Référence du paiement</label>
                <input class="form-control" id="reference_paiement" name="reference_paiement" maxlength="60" placeholder="N° de chèque, de virement…" value="<?= $val('reference_paiement') ?>"></div>
            <div class="col-12"><label class="form-label" for="notes">Conditions et mentions imprimées</label>
                <textarea class="form-control" id="notes" name="notes" rows="2" maxlength="1000"><?= $val('notes', (string) param('facture_conditions', '')) ?></textarea></div>
        </div>
    </div></section>
</div>

<div class="col-xxl-3">
    <section class="carte mb-3"><div class="carte-tete"><h2>Client</h2>
        <a class="ms-auto small" href="<?= e(url('facturation/clients.php')) ?>">Gérer les clients</a></div><div class="carte-corps">
        <label class="form-label" for="client_id">Client</label>
        <select class="form-select mb-2" id="client_id" name="client_id">
            <option value="0" data-nif="">— Nouveau client ou client non désigné —</option>
            <?php foreach ($clients as $c): ?><option value="<?= (int) $c['id'] ?>" data-nif="<?= e($c['nif']) ?>" <?= $clientPre === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?><?= $c['nif'] ? ' — NIF ' . e($c['nif']) : '' ?></option><?php endforeach; ?>
        </select>
        <div id="bloc-client">
            <div class="mb-2"><label class="form-label" for="c-nom">Nom / raison sociale</label><input class="form-control" id="c-nom" name="client[nom]" maxlength="150" value="<?= e($brouillon['client']['nom'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="c-nif">NIF</label><input class="form-control" id="c-nif" name="client[nif]" maxlength="30" value="<?= e($brouillon['client']['nif'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="c-tel">Téléphone</label><input class="form-control" id="c-tel" name="client[telephone]" maxlength="30" value="<?= e($brouillon['client']['telephone'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="c-adr">Adresse</label><input class="form-control" id="c-adr" name="client[adresse]" maxlength="255" value="<?= e($brouillon['client']['adresse'] ?? '') ?>"></div>
            <div class="form-check"><input class="form-check-input" type="checkbox" id="c-enr" name="enregistrer_client" value="1" checked><label class="form-check-label" for="c-enr">Enregistrer ce client</label></div>
        </div>
    </div></section>

    <section class="carte mb-3 position-sticky" style="top:1rem"><div class="carte-tete"><h2>Totaux (aperçu)</h2></div><div class="carte-corps">
        <table class="table table-sm mb-2"><tbody>
            <tr><th>Total HT</th><td class="num" id="t-ht">0</td></tr>
            <tr><th>TVA</th><td class="num" id="t-tva">0</td></tr>
            <tr><th>Taxe spécifique</th><td class="num" id="t-ts">0</td></tr>
            <tr><th>Total TTC</th><td class="num fw-bold" id="t-ttc">0</td></tr>
            <tr><th>Précompte ISB <span id="t-isb-taux"></span></th><td class="num" id="t-isb">0</td></tr>
            <tr class="table-primary"><th>Net à payer</th><td class="num fw-bold" id="t-net">0</td></tr>
        </tbody></table>
        <p class="small text-secondary mb-3">Montants définitifs calculés et certifiés à l'enregistrement.</p>
        <button class="btn btn-primary w-100" id="b-valider"><i class="bi bi-patch-check me-1" aria-hidden="true"></i>Enregistrer et certifier</button>
    </div></section>
</div>
</div>
</form>
<script>
(() => {
    const ARTICLES = <?= json_encode($articles, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const EXPORT = <?= json_encode(GROUPES_EXPORT) ?>, HORS_ISB = <?= json_encode(GROUPES_HORS_ISB) ?>;
    const BROUILLON = <?= json_encode(array_values(array_filter((array) ($brouillon['lignes'] ?? []), fn($l) => trim((string) ($l['designation'] ?? '')) !== '')), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const f = document.getElementById('f-facture'), tbody = document.querySelector('#t-lignes tbody'), tpl = document.getElementById('tpl-ligne');
    const num = v => { const n = parseFloat(String(v ?? '').replace(/\s/g, '').replace(',', '.')); return isNaN(n) ? 0 : n; };
    const fmt = n => Math.round(n).toLocaleString('fr-FR').replace(/ | /g, ' ');
    const modeHT = () => f.mode_prix.value === 'HT';
    let k = 0;
    function ajouter(d = {}) {
        const i = k++, tr = tpl.content.firstElementChild.cloneNode(true);
        tr.innerHTML = tr.innerHTML.replaceAll('__', i);
        const champ = n => tr.querySelector(`[name="lignes[${i}][${n}]"]`);
        Object.entries(d).forEach(([n, v]) => { const c = champ(n); if (c) c.type === 'checkbox' ? (c.checked = !!v) : (c.value = v ?? ''); });
        if (d.article_id) tr.querySelector('.enreg').hidden = true;
        tbody.appendChild(tr);
        calculer();
        champ(d.designation ? 'quantite' : 'designation').focus();
    }
    function calculer() {
        const ht = modeHT(), g = {}; let ts = 0;
        document.querySelectorAll('.lib-mode').forEach(s => s.textContent = ht ? 'HT' : 'TTC');
        tbody.querySelectorAll('tr').forEach(tr => {
            const q = num(tr.querySelector('[name$="[quantite]"]').value), p = num(tr.querySelector('[name$="[prix]"]').value);
            const sel = tr.querySelector('select'), taux = num(sel.selectedOptions[0]?.dataset.taux), code = sel.value;
            const m = Math.round(p * q);
            tr.querySelector('.montant').textContent = fmt(m);
            ts += Math.round(num(tr.querySelector('[name$="[ts]"]').value) * q);
            g[code] ??= {taux, m: 0}; g[code].m += m;
            sel.classList.toggle('is-invalid', f.type.value.startsWith('E') && !EXPORT.includes(code));
        });
        let tHT = 0, tTVA = 0, tTTC = 0, base = 0;
        Object.entries(g).forEach(([code, x]) => {
            const h = ht ? x.m : Math.round(x.m / (1 + x.taux / 100)), c = ht ? x.m + Math.round(x.m * x.taux / 100) : x.m;
            tHT += h; tTVA += c - h; tTTC += c; if (!HORS_ISB.includes(code)) base += h;
        });
        tTTC += ts;
        const nif = f.client_id.value !== '0' ? f.client_id.selectedOptions[0].dataset.nif : document.getElementById('c-nif').value.trim();
        const tauxIsb = f.isb.checked ? (nif ? 2 : 5) : 0, isb = Math.round(base * tauxIsb / 100);
        const set = (id, v) => document.getElementById(id).textContent = v;
        set('t-ht', fmt(tHT)); set('t-tva', fmt(tTVA)); set('t-ts', fmt(ts)); set('t-ttc', fmt(tTTC));
        set('t-isb', fmt(isb)); set('t-isb-taux', tauxIsb ? `(${tauxIsb} %)` : ''); set('t-net', fmt(tTTC + isb));
        document.getElementById('aide-export').hidden = !f.type.value.startsWith('E');
    }
    document.getElementById('ajout-ligne').addEventListener('click', () => ajouter());
    document.getElementById('choix-article').addEventListener('change', e => {
        const a = ARTICLES.find(x => x.id === +e.target.value); e.target.value = '';
        if (!a) return;
        const g = tpl.content.querySelector(`option[value="${a.groupe}"]`);
        const taux = g ? num(g.dataset.taux) : 0;
        ajouter({designation: a.des, article_id: a.id, reference: a.ref || '', unite: a.unite, groupe: a.groupe, ts: a.ts,
                 prix: modeHT() ? a.prix : Math.round(a.prix * (1 + taux / 100))});
    });
    tbody.addEventListener('input', calculer);
    tbody.addEventListener('change', calculer);
    tbody.addEventListener('click', e => { if (e.target.closest('.suppr')) { e.target.closest('tr').remove(); calculer(); } });
    f.addEventListener('change', e => { if (!e.target.closest('#t-lignes')) calculer(); });
    const majClient = () => { document.getElementById('bloc-client').hidden = f.client_id.value !== '0'; calculer(); };
    f.client_id.addEventListener('change', majClient);
    document.getElementById('c-nif').addEventListener('input', calculer);
    const majOp = () => document.getElementById('bloc-operateur').hidden = f.mode_paiement.value !== 'mobile_money';
    f.mode_paiement.addEventListener('change', majOp);
    f.addEventListener('submit', e => {
        if (!tbody.querySelector('tr')) { e.preventDefault(); alert('Ajoutez au moins une ligne.'); return; }
        if (!f.checkValidity()) { e.preventDefault(); f.reportValidity(); return; }
        document.getElementById('b-valider').disabled = true;
    });
    (BROUILLON.length ? BROUILLON : [{}]).forEach(l => ajouter(l));
    majClient(); majOp();
})();
</script>
<?php layout_fin();
