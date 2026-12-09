/* =====================================================================
   Caisse Alimentation — logique de l'écran vendeur
   - Douchette USB/Bluetooth : elle « tape » le code puis Entrée → ajout.
   - Recherche par nom (≥ 2 lettres), touches rapides, codes balance (poids).
   - Le serveur recalcule tout (prix, taxes) : les montants affichés ici
     ne sont qu'un aperçu.
   ===================================================================== */
(() => {
    'use strict';
    const C = window.CAISSE;
    const $ = (s, el = document) => el.querySelector(s);
    const $$ = (s, el = document) => [...el.querySelectorAll(s)];

    // ------------------------------------------------------------------
    //  État
    // ------------------------------------------------------------------
    const CLE_STOCKAGE = 'caisse.ticket.' + C.userId;
    let lignes = [];          // {uid, id, nom, code, prix, unite, poids, groupe, quantite}
    let sel = -1;             // index de la ligne sélectionnée
    let multiplicateur = null;
    let derniereVente = null;
    let suggestions = [], suggSel = -1, rechercheTimer = null, rechercheSeq = 0;
    let enCours = false;

    const scan = $('#scan');
    const modales = {
        paiement: new bootstrap.Modal('#m-paiement'),
        qte:      new bootstrap.Modal('#m-qte'),
        confirm:  new bootstrap.Modal('#m-confirm'),
        journee:  new bootstrap.Modal('#m-journee'),
    };
    const modaleOuverte = () => !!document.querySelector('.modal.show');

    // ------------------------------------------------------------------
    //  Outils
    // ------------------------------------------------------------------
    const fmt = (n) => Math.round(n).toLocaleString('fr-FR').replace(/ | /g, ' ');
    const money = (n) => fmt(n) + ' ' + C.devise;
    const fmtQte = (q, unite) => unite === 'piece'
        ? String(q)
        : q.toLocaleString('fr-FR', { minimumFractionDigits: 3, maximumFractionDigits: 3 }) + (unite === 'kg' ? ' kg' : ' L');
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const totalLigne = (l) => Math.round(l.prix * l.quantite);

    async function api(action, { params = {}, body = null } = {}) {
        const q = new URLSearchParams({ action, ...params });
        const r = await fetch(C.api + '?' + q, {
            method: body ? 'POST' : 'GET',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-Token': C.csrf },
            body: body ? JSON.stringify(body) : null,
            credentials: 'same-origin',
        });
        if (r.status === 401) { location.href = C.login; throw new Error('Session expirée'); }
        let data;
        try { data = await r.json(); } catch { data = { ok: false, message: 'Réponse invalide du serveur (HTTP ' + r.status + ').' }; }
        return data;
    }

    // Sons courts (Web Audio) : bip de confirmation / buzzer d'erreur
    let audio;
    function son(type) {
        try {
            audio ??= new (window.AudioContext || window.webkitAudioContext)();
            const o = audio.createOscillator(), g = audio.createGain();
            o.type = type === 'ok' ? 'sine' : 'square';
            o.frequency.value = type === 'ok' ? 1250 : 180;
            g.gain.value = type === 'ok' ? 0.08 : 0.06;
            o.connect(g); g.connect(audio.destination);
            o.start(); o.stop(audio.currentTime + (type === 'ok' ? 0.07 : 0.28));
        } catch { /* audio indisponible */ }
    }

    function flash(type, html, prix = null) {
        const f = $('#flash');
        f.className = 'flash-scan ' + (type || '');
        const icone = type === 'ok' ? 'bi-check-circle-fill' : type === 'ko' ? 'bi-exclamation-octagon-fill' : 'bi-info-circle';
        f.innerHTML = `<i class="bi ${icone}" aria-hidden="true"></i><span>${html}</span>` + (prix !== null ? `<span class="prix">${money(prix)}</span>` : '');
    }

    // ------------------------------------------------------------------
    //  Ticket
    // ------------------------------------------------------------------
    function sauvegarder() {
        try { localStorage.setItem(CLE_STOCKAGE, JSON.stringify(lignes)); } catch { /* quota */ }
    }

    function ajouter(p, quantite = null) {
        if (p.poids && !quantite) {
            demanderQuantite({ produit: p, poids: true });
            return;
        }
        const qte = quantite ?? (multiplicateur || 1);
        if (p.unite === 'piece' && !Number.isInteger(qte)) {
            son('ko'); flash('ko', `« ${esc(p.nom)} » se vend à l'unité.`); return;
        }
        let idx = p.poids ? -1 : lignes.findIndex((l) => l.id === p.id);
        if (idx >= 0) {
            lignes[idx].quantite += qte;
        } else {
            lignes.push({ uid: Date.now() + Math.random(), id: p.id, nom: p.nom, code: p.code_barre, prix: p.prix,
                          unite: p.unite, poids: p.poids, groupe: p.groupe, quantite: qte });
            idx = lignes.length - 1;
        }
        sel = idx;
        multiplicateur = null;
        majMultiplicateur();
        son('ok');
        flash('ok', `<strong>${esc(p.nom)}</strong> × ${esc(fmtQte(lignes[idx].quantite, p.unite))}`, totalLigne(lignes[idx]));
        rendre(idx);
    }

    function changerQuantite(i, q) {
        if (i < 0 || i >= lignes.length) return;
        const l = lignes[i];
        q = l.unite === 'piece' ? Math.round(q) : Math.round(q * 1000) / 1000;
        if (q <= 0) { retirer(i); return; }
        if (q > 9999) q = 9999;
        l.quantite = q;
        rendre();
    }

    function retirer(i) {
        if (i < 0 || i >= lignes.length) return;
        const [l] = lignes.splice(i, 1);
        sel = Math.min(i, lignes.length - 1);
        flash('', `Article retiré : ${esc(l.nom)}`);
        rendre();
    }

    function vider() {
        lignes = []; sel = -1; multiplicateur = null; majMultiplicateur();
        rendre();
    }

    function totaux() {
        const groupes = {};
        let nb = 0;
        lignes.forEach((l) => {
            groupes[l.groupe] = (groupes[l.groupe] || 0) + totalLigne(l);
            nb += l.unite === 'piece' ? l.quantite : 1;
        });
        let ht = 0, ttc = 0;
        Object.entries(groupes).forEach(([g, t]) => {
            const taux = C.taux[g] ?? 0;
            ht += Math.round(t / (1 + taux / 100));
            ttc += t;
        });
        return { nb, ht, tva: ttc - ht, ttc };
    }

    function rendre(nouveau = -1) {
        const cont = $('#lignes');
        $('#ticket-vide').hidden = lignes.length > 0;
        cont.innerHTML = lignes.map((l, i) => `
            <div class="ligne${i === sel ? ' sel' : ''}${i === nouveau ? ' nouveau' : ''}" role="listitem" data-i="${i}" aria-current="${i === sel}">
                <span class="n">${i + 1}</span>
                <span class="des"><strong>${esc(l.nom)}</strong><small>${esc(l.code || (l.poids ? 'au poids' : ''))} · ${esc(l.groupe)}</small></span>
                <span class="pu">${fmt(l.prix)}${l.unite !== 'piece' ? '/' + (l.unite === 'kg' ? 'kg' : 'L') : ''}</span>
                <span class="qte">
                    <button type="button" data-act="moins" aria-label="Diminuer la quantité de ${esc(l.nom)}">−</button>
                    <output>${esc(fmtQte(l.quantite, l.unite))}</output>
                    <button type="button" data-act="plus" aria-label="Augmenter la quantité de ${esc(l.nom)}">+</button>
                </span>
                <span class="tot">${fmt(totalLigne(l))}</span>
                <button type="button" class="btn-suppr" data-act="suppr" aria-label="Retirer ${esc(l.nom)}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
            </div>`).join('');
        const t = totaux();
        $('#t-nb').textContent = t.nb;
        $('#t-ht').textContent = money(t.ht);
        $('#t-tva').textContent = money(t.tva);
        $('#t-ttc').textContent = fmt(t.ttc);
        const vide = lignes.length === 0;
        $('#btn-encaisser').disabled = vide;
        $('#btn-annuler').disabled = vide;
        $('#btn-qte').disabled = sel < 0;
        $('#btn-suppr').disabled = sel < 0;
        cont.querySelector('.sel')?.scrollIntoView({ block: 'nearest' });
        sauvegarder();
    }

    $('#lignes').addEventListener('click', (e) => {
        const ligne = e.target.closest('.ligne');
        if (!ligne) return;
        const i = +ligne.dataset.i;
        const act = e.target.closest('[data-act]')?.dataset.act;
        sel = i;
        if (act === 'plus') changerQuantite(i, lignes[i].quantite + (lignes[i].unite === 'piece' ? 1 : 0.1));
        else if (act === 'moins') changerQuantite(i, lignes[i].quantite - (lignes[i].unite === 'piece' ? 1 : 0.1));
        else if (act === 'suppr') retirer(i);
        else rendre();
        scan.focus();
    });

    // ------------------------------------------------------------------
    //  Scan & recherche
    // ------------------------------------------------------------------
    function majMultiplicateur() {
        const b = $('#scan-mult');
        b.hidden = !multiplicateur;
        b.textContent = multiplicateur ? '× ' + multiplicateur : '';
    }

    async function traiterSaisie() {
        let v = scan.value.trim();
        if (suggSel >= 0 && suggestions[suggSel]) {
            choisirSuggestion(suggSel);
            return;
        }
        if (!v) return;

        // « 3* » ou « 3*CODE » : multiplicateur de quantité
        const m = v.match(/^(\d{1,4})\s*[*xX]\s*(.*)$/);
        if (m) {
            multiplicateur = parseInt(m[1], 10) || null;
            majMultiplicateur();
            v = m[2].trim();
            scan.value = v;
            if (!v) { flash('', `Quantité ${multiplicateur} : scannez l'article.`); return; }
        }

        if (/^\d{3,}$/.test(v)) {         // code-barres
            scan.value = '';
            fermerSuggestions();
            const r = await api('scan', { params: { code: v } });
            if (r.ok) {
                ajouter(r.produit, r.quantite ?? null);
            } else {
                son('ko');
                flash('ko', `${esc(r.message || 'Produit inconnu')} — vérifiez le code ou cherchez par nom.`);
            }
        } else {                           // texte : on prend la 1re suggestion
            await rechercher(v);
            if (suggestions.length === 1) choisirSuggestion(0);
            else if (suggestions.length === 0) { son('ko'); flash('ko', `Aucun article ne correspond à « ${esc(v)} ».`); }
        }
    }

    async function rechercher(q) {
        const seq = ++rechercheSeq;
        const r = await api('recherche', { params: { q } });
        if (seq !== rechercheSeq) return;
        suggestions = r.produits || [];
        suggSel = suggestions.length ? 0 : -1;
        afficherSuggestions();
    }

    function afficherSuggestions() {
        const box = $('#suggestions');
        if (!suggestions.length) { fermerSuggestions(); return; }
        box.innerHTML = suggestions.map((p, i) => `
            <div class="sugg" role="option" id="sugg-${i}" data-i="${i}" aria-selected="${i === suggSel}">
                <span class="nom">${esc(p.nom)}<br><span class="code">${esc(p.code_barre || (p.poids ? 'vendu au poids' : '—'))} · stock ${esc(fmtQte(p.stock, p.unite))}</span></span>
                <span class="prix">${money(p.prix)}${p.unite !== 'piece' ? '/' + (p.unite === 'kg' ? 'kg' : 'L') : ''}</span>
            </div>`).join('');
        box.hidden = false;
        scan.setAttribute('aria-expanded', 'true');
        scan.setAttribute('aria-activedescendant', suggSel >= 0 ? 'sugg-' + suggSel : '');
        box.querySelector('[aria-selected="true"]')?.scrollIntoView({ block: 'nearest' });
    }

    function fermerSuggestions() {
        suggestions = []; suggSel = -1;
        $('#suggestions').hidden = true;
        scan.setAttribute('aria-expanded', 'false');
        scan.removeAttribute('aria-activedescendant');
    }

    function choisirSuggestion(i) {
        const p = suggestions[i];
        scan.value = '';
        fermerSuggestions();
        if (p) ajouter(p);
    }

    $('#suggestions').addEventListener('mousedown', (e) => {
        const s = e.target.closest('.sugg');
        if (s) { e.preventDefault(); choisirSuggestion(+s.dataset.i); scan.focus(); }
    });

    scan.addEventListener('input', () => {
        const v = scan.value.trim().replace(/^\d{1,4}\s*[*xX]\s*/, '');
        clearTimeout(rechercheTimer);
        // Les douchettes tapent des chiffres très vite : on ne cherche que si la saisie contient des lettres
        if (v.length >= 2 && /[a-zA-ZÀ-ÿ]/.test(v)) {
            rechercheTimer = setTimeout(() => rechercher(v), 180);
        } else {
            fermerSuggestions();
        }
    });

    scan.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); traiterSaisie(); return; }
        if (!$('#suggestions').hidden) {
            if (e.key === 'ArrowDown') { e.preventDefault(); suggSel = Math.min(suggSel + 1, suggestions.length - 1); afficherSuggestions(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); suggSel = Math.max(suggSel - 1, 0); afficherSuggestions(); }
            else if (e.key === 'Escape') { e.preventDefault(); fermerSuggestions(); }
            return;
        }
        if (scan.value !== '') {
            if (e.key === 'Escape') { scan.value = ''; multiplicateur = null; majMultiplicateur(); }
            return;
        }
        // Champ vide : raccourcis d'édition du ticket
        if (e.key === 'ArrowDown' && lignes.length) { e.preventDefault(); sel = Math.min(sel + 1, lignes.length - 1); rendre(); }
        else if (e.key === 'ArrowUp' && lignes.length) { e.preventDefault(); sel = Math.max(sel - 1, 0); rendre(); }
        else if ((e.key === '+' || e.key === 'Add') && sel >= 0) { e.preventDefault(); changerQuantite(sel, lignes[sel].quantite + (lignes[sel].unite === 'piece' ? 1 : 0.1)); }
        else if ((e.key === '-' || e.key === 'Subtract') && sel >= 0) { e.preventDefault(); changerQuantite(sel, lignes[sel].quantite - (lignes[sel].unite === 'piece' ? 1 : 0.1)); }
        else if (e.key === 'Delete' && sel >= 0) { e.preventDefault(); retirer(sel); }
    });

    // ------------------------------------------------------------------
    //  Touches rapides
    // ------------------------------------------------------------------
    $('#rapides').innerHTML = C.rapides.length
        ? C.rapides.map((p, i) => `<button type="button" class="touche" data-i="${i}" style="--cat:${esc(p.couleur || '#047857')}">
              <strong>${esc(p.nom)}</strong><span>${money(p.prix)}${p.unite !== 'piece' ? '/kg' : ''}</span></button>`).join('')
        : '<p class="text-secondary small px-1">Aucune touche rapide. L\'administrateur peut en définir dans la fiche produit.</p>';
    $('#rapides').addEventListener('click', (e) => {
        const t = e.target.closest('.touche');
        if (t) { ajouter(C.rapides[+t.dataset.i]); if (!modaleOuverte()) scan.focus(); }
    });

    // ------------------------------------------------------------------
    //  Quantité / poids
    // ------------------------------------------------------------------
    let ctxQte = null;
    function demanderQuantite(ctx) {
        ctxQte = ctx;
        const p = ctx.produit || lignes[ctx.index];
        const poids = p.unite !== 'piece';
        $('#m-qte-titre').textContent = ctx.produit ? 'Poids à facturer' : 'Modifier la quantité';
        $('#qte-produit').textContent = p.nom + ' — ' + money(p.prix) + (poids ? ' / ' + (p.unite === 'kg' ? 'kg' : 'L') : '');
        $('#qte-label').textContent = poids ? (p.unite === 'kg' ? 'Poids (kg) — ex. 1,250' : 'Volume (L)') : 'Quantité';
        $('#qte-val').value = ctx.produit ? '' : String(lignes[ctx.index].quantite).replace('.', ',');
        const rapides = poids ? [0.25, 0.5, 1, 1.5, 2, 3, 5, 10] : [1, 2, 3, 4, 5, 6, 10, 12];
        $('#qte-rapides').innerHTML = rapides.map((v) => `<button type="button" data-v="${v}">${poids ? String(v).replace('.', ',') + (p.unite === 'kg' ? ' kg' : ' L') : v}</button>`).join('');
        modales.qte.show();
    }
    $('#m-qte').addEventListener('shown.bs.modal', () => { $('#qte-val').focus(); $('#qte-val').select(); });
    $('#m-qte').addEventListener('hidden.bs.modal', () => scan.focus());
    $('#qte-rapides').addEventListener('click', (e) => {
        const b = e.target.closest('[data-v]');
        if (b) { $('#qte-val').value = b.dataset.v.replace('.', ','); $('#f-qte').requestSubmit(); }
    });
    $('#f-qte').addEventListener('submit', (e) => {
        e.preventDefault();
        const q = parseFloat($('#qte-val').value.replace(',', '.'));
        if (!(q > 0)) { $('#qte-val').focus(); return; }
        modales.qte.hide();
        if (ctxQte.produit) ajouter(ctxQte.produit, Math.round(q * 1000) / 1000);
        else changerQuantite(ctxQte.index, q);
    });

    // ------------------------------------------------------------------
    //  Paiement
    // ------------------------------------------------------------------
    let mode = 'especes', operateur = null;

    function choisirMode(m) {
        mode = m;
        $$('.mode').forEach((b) => b.setAttribute('aria-checked', b.dataset.mode === m));
        $$('[data-panneau]').forEach((p) => p.hidden = p.dataset.panneau !== m);
        $('#pay-erreur').hidden = true;
        setTimeout(() => (m === 'especes' ? $('#pay-recu') : m === 'carte' ? $('#pay-ref-cb') : $('.operateurs button'))?.focus(), 50);
    }
    $$('.mode').forEach((b) => b.addEventListener('click', () => choisirMode(b.dataset.mode)));
    $$('.operateurs button').forEach((b) => b.addEventListener('click', () => {
        operateur = b.dataset.op;
        $$('.operateurs button').forEach((x) => x.setAttribute('aria-checked', x === b));
        $('#pay-ref-mm').focus();
    }));

    function billets(total) {
        const vals = new Set([total]);
        [500, 1000, 2000, 5000, 10000].forEach((u) => vals.add(Math.ceil(total / u) * u));
        [1000, 2000, 5000, 10000, 20000].forEach((b) => { if (b > total) vals.add(b); });
        return [...vals].filter((v) => v >= total).sort((a, b) => a - b).slice(0, 8);
    }

    function majRendu() {
        const total = totaux().ttc;
        const recu = parseInt($('#pay-recu').value.replace(/\D/g, ''), 10) || 0;
        const r = $('#pay-rendu');
        r.classList.toggle('ok', recu >= total);
        r.classList.toggle('ko', recu > 0 && recu < total);
        r.querySelector('span').textContent = recu >= total || recu === 0 ? 'Monnaie à rendre' : 'Il manque';
        r.querySelector('output').textContent = money(Math.abs(recu - total) * (recu === 0 ? 0 : 1));
    }

    $('#pay-recu').addEventListener('input', (e) => {
        const n = e.target.value.replace(/\D/g, '');
        e.target.value = n ? fmt(+n) : '';
        majRendu();
    });
    $('#billets').addEventListener('click', (e) => {
        const b = e.target.closest('[data-v]');
        if (b) { $('#pay-recu').value = fmt(+b.dataset.v); majRendu(); $('#btn-valider').focus(); }
    });

    function ouvrirPaiement() {
        if (!lignes.length || modaleOuverte()) return;
        fermerSuggestions();
        const total = totaux().ttc;
        $('#pay-total').textContent = money(total);
        $('#billets').innerHTML = billets(total).map((v, i) => `<button type="button" data-v="${v}">${i === 0 ? 'Exact' : fmt(v)}</button>`).join('');
        $('#pay-recu').value = '';
        $('#pay-ref-mm').value = ''; $('#pay-ref-cb').value = '';
        operateur = null; $$('.operateurs button').forEach((x) => x.setAttribute('aria-checked', 'false'));
        etapePaiement('saisie');
        choisirMode('especes');
        majRendu();
        modales.paiement.show();
    }

    function etapePaiement(etape) {
        $('#pay-saisie').hidden = etape !== 'saisie';
        $('#pay-traitement').hidden = etape !== 'traitement';
        $('#pay-fin').hidden = etape !== 'fin';
        $('#pay-pied').hidden = etape !== 'saisie';
        $('#fin-pied').hidden = etape !== 'fin';
        $('#m-paiement .btn-close').hidden = etape === 'traitement';
    }

    function erreurPaiement(msg) {
        const el = $('#pay-erreur');
        el.textContent = msg; el.hidden = false;
        son('ko');
    }

    async function valider() {
        if (enCours) return;
        const total = totaux().ttc;
        const paiement = { mode };
        if (mode === 'especes') {
            const recu = parseInt($('#pay-recu').value.replace(/\D/g, ''), 10) || total;   // vide = montant exact
            if (recu < total) { erreurPaiement('Le montant reçu est inférieur au total.'); $('#pay-recu').focus(); return; }
            paiement.montant_recu = recu;
        } else if (mode === 'mobile_money') {
            if (!operateur) { erreurPaiement('Choisissez l\'opérateur Mobile Money.'); return; }
            paiement.operateur = operateur;
            paiement.reference = $('#pay-ref-mm').value.trim();
        } else {
            paiement.reference = $('#pay-ref-cb').value.trim();
        }

        enCours = true;
        etapePaiement('traitement');
        try {
            const r = await api('vendre', { body: {
                panier: lignes.map((l) => ({ id: l.id, quantite: l.quantite })),
                paiement,
                client: { nom: $('#client-nom').value.trim(), nif: $('#client-nif').value.trim() },
            } });
            if (!r.ok) { etapePaiement('saisie'); erreurPaiement(r.message || 'Vente refusée.'); return; }
            derniereVente = r.vente;
            afficherFin(r.vente);
            vider();
            $('#client-nom').value = ''; $('#client-nif').value = '';
            if (C.autoPrint) imprimer(r.vente.id);
        } catch (err) {
            etapePaiement('saisie');
            erreurPaiement('Connexion au serveur impossible. Le ticket est conservé : réessayez.');
        } finally {
            enCours = false;
        }
    }

    function afficherFin(v) {
        etapePaiement('fin');
        $('#fin-numero').textContent = 'Facture ' + v.numero + ' — ' + money(v.total);
        $('#fin-rendu-zone').hidden = v.mode !== 'especes';
        $('#fin-rendu').textContent = money(v.rendu);
        const certifiee = v.statut_dgi === 'certifiee';
        $('#fin-icone').className = 'icone ' + (certifiee ? 'ok' : 'attente');
        $('#fin-icone').innerHTML = `<i class="bi ${certifiee ? 'bi-check-lg' : 'bi-hourglass-split'}" aria-hidden="true"></i>`;
        $('#fin-titre').textContent = certifiee ? 'Vente validée et certifiée' : 'Vente validée — certification en attente';
        $('#fin-dgi').innerHTML = certifiee
            ? `<div class="text-secondary small mb-1">Code de certification</div><span class="code-dgi">${esc(v.dgi_code)}</span>`
            : `<div class="alert alert-warning text-start mb-0"><strong>Facture non certifiée :</strong> ${esc(v.dgi_message || 'service DGI indisponible')}.<br>
               La vente est enregistrée ; la certification sera relancée (menu « Ma journée » ou par l'administrateur).</div>`;
        son(certifiee ? 'ok' : 'ko');
        setTimeout(() => $('#btn-nouvelle').focus(), 50);
    }

    function nouvelleVente() {
        modales.paiement.hide();
        flash('', 'Prêt à scanner.');
    }

    function imprimer(id) {
        const f = $('#impression');
        f.src = C.ticket + '?id=' + id + '&print=1&t=' + Date.now();
    }

    $('#btn-encaisser').addEventListener('click', ouvrirPaiement);
    $('#btn-valider').addEventListener('click', valider);
    $('#btn-nouvelle').addEventListener('click', nouvelleVente);
    $('#btn-imprimer').addEventListener('click', () => derniereVente && imprimer(derniereVente.id));
    $('#m-paiement').addEventListener('hidden.bs.modal', () => { etapePaiement('saisie'); scan.focus(); });
    $('#m-paiement').addEventListener('keydown', (e) => {
        if (e.key === 'Enter' && !$('#pay-saisie').hidden && !e.target.matches('summary, button')) { e.preventDefault(); valider(); }
        else if (e.key === 'Enter' && !$('#pay-fin').hidden) { e.preventDefault(); nouvelleVente(); }
        else if ((e.key === 'p' || e.key === 'P') && !$('#pay-fin').hidden) { e.preventDefault(); derniereVente && imprimer(derniereVente.id); }
    });

    // ------------------------------------------------------------------
    //  Annulation du ticket
    // ------------------------------------------------------------------
    const demanderAnnulation = () => { if (lignes.length && !modaleOuverte()) modales.confirm.show(); };
    $('#btn-annuler').addEventListener('click', demanderAnnulation);
    $('#btn-confirm-annuler').addEventListener('click', () => { vider(); modales.confirm.hide(); flash('', 'Ticket annulé.'); });
    $('#m-confirm').addEventListener('shown.bs.modal', () => $('#m-confirm [data-bs-dismiss]').focus());
    $('#m-confirm').addEventListener('hidden.bs.modal', () => scan.focus());
    $('#btn-qte').addEventListener('click', () => sel >= 0 && demanderQuantite({ index: sel }));
    $('#btn-suppr').addEventListener('click', () => { retirer(sel); scan.focus(); });

    // ------------------------------------------------------------------
    //  Ma journée
    // ------------------------------------------------------------------
    const PASTILLES = {
        certifiee:  '<span class="pastille pastille-ok">Certifiée</span>',
        en_attente: '<span class="pastille pastille-attente">En attente</span>',
        echec:      '<span class="pastille pastille-ko">Non certifiée</span>',
    };
    const MODES = { especes: 'Espèces', mobile_money: 'Mobile Money', carte: 'Carte' };

    async function ouvrirJournee() {
        if (modaleOuverte()) return;
        modales.journee.show();
        const corps = $('#journee-corps');
        const r = await api('journee');
        if (!r.ok) { corps.innerHTML = `<div class="alert alert-danger">${esc(r.message)}</div>`; return; }
        const total = r.modes.reduce((s, m) => s + +m.total, 0);
        const nb = r.modes.reduce((s, m) => s + +m.nb, 0);
        corps.innerHTML = `
            <div class="row g-2 mb-3">
                <div class="col-6 col-md-3"><div class="kpi"><div class="kpi-label">Ventes</div><div class="kpi-val">${nb}</div></div></div>
                <div class="col-6 col-md-3"><div class="kpi"><div class="kpi-label">Chiffre d'affaires</div><div class="kpi-val">${fmt(total)}</div><div class="kpi-sub">${esc(C.devise)}</div></div></div>
                ${r.modes.map((m) => `<div class="col-6 col-md-3"><div class="kpi"><div class="kpi-label">${esc(MODES[m.mode_paiement])}</div><div class="kpi-val">${fmt(m.total)}</div><div class="kpi-sub">${m.nb} vente(s)</div></div></div>`).join('')}
            </div>
            ${r.ventes.length ? `<div class="table-responsive"><table class="table table-hover align-middle">
                <thead><tr><th>Heure</th><th>Facture</th><th>Paiement</th><th class="num">Montant</th><th>DGI</th><th></th></tr></thead>
                <tbody>${r.ventes.map((v) => `<tr>
                    <td class="num">${esc(v.created_at.slice(11, 16))}</td>
                    <td class="mono">${esc(v.numero)}${v.avoir_id ? ' <span class="pastille pastille-neutre">Annulée</span>' : ''}</td>
                    <td>${esc(MODES[v.mode_paiement])}</td>
                    <td class="num fw-bold">${v.type === 'FA' ? '−' : ''}${fmt(v.total_ttc)}</td>
                    <td>${PASTILLES[v.statut_dgi]}</td>
                    <td class="text-end text-nowrap">
                        ${v.statut_dgi !== 'certifiee' ? `<button class="btn btn-sm btn-outline-primary" data-certif="${v.id}"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Certifier</button>` : ''}
                        <button class="btn btn-sm btn-outline-secondary" data-ticket="${v.id}" aria-label="Réimprimer le ticket ${esc(v.numero)}"><i class="bi bi-printer" aria-hidden="true"></i></button>
                    </td></tr>`).join('')}</tbody></table></div>`
            : '<div class="vide"><i class="bi bi-receipt" aria-hidden="true"></i>Aucune vente aujourd\'hui.</div>'}`;
    }
    $('#journee-corps').addEventListener('click', async (e) => {
        const t = e.target.closest('[data-ticket]');
        if (t) { imprimer(t.dataset.ticket); return; }
        const c = e.target.closest('[data-certif]');
        if (c) {
            c.disabled = true;
            const r = await api('certifier', { body: { id: +c.dataset.certif } });
            if (r.ok && r.vente.statut_dgi === 'certifiee') { son('ok'); }
            else { son('ko'); alertePlate(r.vente?.dgi_message || r.message || 'Échec de la certification.'); }
            modales.journee.hide();
            setTimeout(ouvrirJournee, 350);
        }
    });
    $('#m-journee').addEventListener('hidden.bs.modal', () => scan.focus());
    $('#btn-journee').addEventListener('click', ouvrirJournee);

    function alertePlate(msg) { flash('ko', esc(msg)); }

    // ------------------------------------------------------------------
    //  Raccourcis globaux
    // ------------------------------------------------------------------
    document.addEventListener('keydown', (e) => {
        if (e.key === 'F8') { e.preventDefault(); ouvrirPaiement(); return; }
        if (e.key === 'F10') { e.preventDefault(); ouvrirJournee(); return; }
        if (modaleOuverte()) return;
        if (e.key === 'F2') { e.preventDefault(); scan.focus(); scan.select(); }
        else if (e.key === 'F4') { e.preventDefault(); if (sel >= 0) demanderQuantite({ index: sel }); }
        else if (e.key === 'F9') { e.preventDefault(); demanderAnnulation(); }
        else if (document.activeElement !== scan && e.key.length === 1 && !e.ctrlKey && !e.altKey && !e.metaKey
                 && !e.target.matches('input, textarea, select')) {
            // Toute frappe (douchette incluse) revient dans le champ de scan
            scan.focus();
        }
    });
    // Après un clic hors champ, on rend le focus au scan (sauf sur un contrôle)
    document.addEventListener('click', (e) => {
        if (!modaleOuverte() && !e.target.closest('input, textarea, select, button, a, summary, form')) scan.focus();
    });

    // ------------------------------------------------------------------
    //  Horloge & état DGI
    // ------------------------------------------------------------------
    const horloge = () => {
        $('#horloge').textContent = new Date().toLocaleString('fr-FR', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
    };
    horloge(); setInterval(horloge, 15000);

    async function etatDgi() {
        const el = $('#dgi-etat');
        try {
            const r = await api('dgi');
            el.className = 'dgi-etat ' + (r.ok ? 'ok' : 'ko');
            el.textContent = r.ok ? 'DGI en ligne' : 'DGI hors ligne';
            el.title = r.message + (r.nim ? ' — NIM ' + r.nim : '');
        } catch {
            el.className = 'dgi-etat ko'; el.textContent = 'Serveur injoignable';
        }
    }
    etatDgi(); setInterval(etatDgi, 60000);

    // ------------------------------------------------------------------
    //  Reprise d'un ticket interrompu (rechargement de page, coupure)
    // ------------------------------------------------------------------
    try {
        const saved = JSON.parse(localStorage.getItem(CLE_STOCKAGE) || '[]');
        if (Array.isArray(saved) && saved.length) {
            lignes = saved; sel = saved.length - 1;
            flash('', 'Ticket en cours restauré (' + saved.length + ' ligne(s)).');
        }
    } catch { /* ignore */ }
    rendre();
    scan.focus();
})();
