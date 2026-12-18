/* =====================================================================
   kobi-Soft — logique de l'écran de caisse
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
    const PHARMA = C.module === 'pharmacie';
    const CLE_STOCKAGE = 'caisse.ticket.' + C.module + '.' + C.userId;
    let lignes = [];          // {uid, id, nom, code, prix, unite, poids, groupe, quantite, ordonnance}
    let sel = -1;             // index de la ligne sélectionnée
    let multiplicateur = null;
    let derniereVente = null;
    let suggestions = [], suggSel = -1, rechercheTimer = null, rechercheSeq = 0;
    let enCours = false;
    // Pharmacie : patient, tiers payant, prescription ; file d'attente ; panier repris
    const pharmaVide = () => ({ patient_id: null, patient: '', partenaire_id: null, partenaire: '', taux: null,
                                prescripteur: '', ordonnance_ref: '', ordonnance_id: null });
    let pharma = pharmaVide();
    let ticketFile = null;    // {id, code}
    let panierId = null;
    let panierDest = null;    // 'attente' (mis de côté) ou 'caisse' (envoyé par un vendeur)
    let dernierBon = null;    // dernier bon envoyé à la caisse (vendeur)

    const scan = $('#scan');
    const modales = {
        paiement: new bootstrap.Modal('#m-paiement'),
        qte:      new bootstrap.Modal('#m-qte'),
        confirm:  new bootstrap.Modal('#m-confirm'),
        journee:  new bootstrap.Modal('#m-journee'),
        attente:  new bootstrap.Modal('#m-attente'),
        caisse:   C.encaisser ? new bootstrap.Modal('#m-caisse') : null,
        envoye:   new bootstrap.Modal('#m-envoye'),
        annul:    new bootstrap.Modal('#m-annul'),
        patient:  PHARMA ? new bootstrap.Modal('#m-patient') : null,
        ordo:     PHARMA ? new bootstrap.Modal('#m-ordo') : null,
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
        const q = new URLSearchParams({ action, module: C.module, ...params });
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
        try { localStorage.setItem(CLE_STOCKAGE, JSON.stringify({ lignes, pharma, ticketFile, panierId, panierDest })); } catch { /* quota */ }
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
                          unite: p.unite, poids: p.poids, groupe: p.groupe, quantite: qte, ordonnance: !!p.ordonnance,
                          forme: p.forme || '' });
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
        pharma = pharmaVide();
        if (panierId && panierDest === 'caisse') {
            // panier d'un vendeur abandonné à l'écran : il retourne dans la liste « À encaisser » (sans effet s'il vient d'être payé)
            api('attente_liberer', { body: { id: panierId } }).then(majCaisse).catch(() => {});
        }
        panierId = null; panierDest = null;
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
        // Tiers payant : part de l'assureur arrondie, le patient paie le reste
        const pec = pharma.partenaire_id ? Math.round(ttc * (+pharma.taux || 0) / 100) : 0;
        return { nb, ht, tva: ttc - ht, ttc, pec, patient: ttc - pec };
    }

    const sansOrdonnance = () => PHARMA && lignes.some((l) => l.ordonnance) && !pharma.prescripteur && !pharma.ordonnance_ref && !pharma.ordonnance_id;

    /** Bandeau patient / assurance / prescription (pharmacie). */
    function rendrePatient() {
        if (!PHARMA) return;
        const box = $('#pos-patient');
        const morceaux = [];
        if (pharma.patient) morceaux.push(`<i class="bi bi-person-vcard" aria-hidden="true"></i><strong>${esc(pharma.patient)}</strong>`);
        if (pharma.partenaire_id) morceaux.push(`<span class="tp">${esc(pharma.partenaire)} · ${esc(String(pharma.taux).replace('.', ','))} %</span>`);
        if (pharma.prescripteur || pharma.ordonnance_ref) morceaux.push(`<span class="ord"><i class="bi bi-file-medical" aria-hidden="true"></i> ${esc([pharma.ordonnance_ref, pharma.prescripteur].filter(Boolean).join(' · '))}</span>`);
        const manque = sansOrdonnance();
        if (manque) morceaux.push(C.ordoBloquante
            ? '<span class="text-danger fw-bold"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Ordonnance requise (F6)</span>'
            : '<span class="text-warning-emphasis fw-semibold"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Sans ordonnance — vente autorisée (prescripteur facultatif : F6)</span>');
        box.innerHTML = morceaux.length
            ? morceaux.join('') + '<button type="button" class="btn btn-sm btn-link ms-auto" data-act="patient">Modifier <span class="kbd">F6</span></button>'
            : `<span class="vide-p"><i class="bi bi-person" aria-hidden="true"></i> Client : <strong>${esc(C.clientDefaut || 'Client 1')}</strong> — <button type="button" class="btn btn-sm btn-link p-0 align-baseline" data-act="patient">patient / assurance (F6)</button></span>`;
    }

    function rendre(nouveau = -1) {
        const cont = $('#lignes');
        $('#ticket-vide').hidden = lignes.length > 0;
        cont.innerHTML = lignes.map((l, i) => `
            <div class="ligne${i === sel ? ' sel' : ''}${i === nouveau ? ' nouveau' : ''}" role="listitem" data-i="${i}" aria-current="${i === sel}">
                <span class="n">${i + 1}</span>
                <span class="des"><strong>${esc(l.nom)}${l.ordonnance ? '<span class="badge-ordo" title="Sur ordonnance">ORD</span>' : ''}</strong><small>${esc(l.forme ? l.forme + ' · ' : '')}${esc(l.code || (l.poids ? 'au poids' : ''))} · ${esc(l.groupe)}</small></span>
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
        $('#t-ttc').textContent = fmt(t.patient);
        $('#t-tp-zone').hidden = $('#t-pec-zone').hidden = !t.pec;
        $('#t-total').textContent = money(t.ttc);
        $('#t-pec').textContent = '− ' + money(t.pec);
        $('#t-pec-lib').textContent = 'Part ' + (pharma.partenaire || 'assurance');
        $('#t-lib').textContent = t.pec ? 'PART PATIENT' : 'À PAYER';
        $('#lib-attente').textContent = lignes.length ? 'Mettre en attente' : (C.encaisser ? 'Paniers en attente' : 'Mes paniers');
        rendrePatient();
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
                <span class="nom">${esc(p.nom)}${p.ordonnance ? '<span class="badge-ordo">ORD</span>' : ''}${p.forme ? ' <small class="text-secondary fw-normal">' + esc(p.forme) + '</small>' : ''}<br><span class="code">${p.dci ? esc(p.dci) + ' · ' : ''}${esc(p.code_barre || (p.poids ? 'vendu au poids' : '—'))} · stock ${esc(fmtQte(p.stock, p.unite))}${p.peremption ? ' · pér. ' + esc(p.peremption.split('-').reverse().join('/')) : ''}</span></span>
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
        setTimeout(() => (m === 'especes' ? $('#pay-recu') : m === 'carte' ? $('#pay-ref-cb') : m === 'cheque' ? $('#pay-ref-ch') : $('.operateurs button'))?.focus(), 50);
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
        const total = totaux().patient;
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
        if (!C.encaisser) { envoyerCaisse(); return; }          // vendeur : le panier part à la caisse
        $('#pay-sans-ordo').hidden = !sansOrdonnance() || C.ordoBloquante;
        if (sansOrdonnance() && C.ordoBloquante) {
            son('ko');
            flash('ko', 'Produit sur ordonnance : renseignez le prescripteur ou le n° d\'ordonnance (F6) avant d\'encaisser.');
            ouvrirPatient();
            return;
        }
        const t = totaux();
        const total = t.patient;
        $('#pay-lib').textContent = t.pec ? 'Part patient à payer' : 'Total à payer';
        $('#pay-total').textContent = money(total);
        $('#pay-tp').textContent = t.pec ? `Total ${money(t.ttc)} — pris en charge par ${pharma.partenaire} : ${money(t.pec)}` : '';
        $('#pay-modes-zone').hidden = total <= 0;
        $('#pay-tp-seul').hidden = total > 0;
        $('#details-client').hidden = !!pharma.patient_id;
        $('#billets').innerHTML = billets(total).map((v, i) => `<button type="button" data-v="${v}">${i === 0 ? 'Exact' : fmt(v)}</button>`).join('');
        $('#pay-recu').value = '';
        $('#pay-ref-mm').value = ''; $('#pay-ref-cb').value = '';
        if ($('#pay-ref-ch')) $('#pay-ref-ch').value = '';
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
        const total = totaux().patient;
        const paiement = { mode };
        if (total <= 0) {
            paiement.mode = 'tiers_payant';
        } else if (mode === 'especes') {
            const recu = parseInt($('#pay-recu').value.replace(/\D/g, ''), 10) || total;   // vide = montant exact
            if (recu < total) { erreurPaiement('Le montant reçu est inférieur au total.'); $('#pay-recu').focus(); return; }
            paiement.montant_recu = recu;
        } else if (mode === 'mobile_money') {
            if (!operateur) { erreurPaiement('Choisissez l\'opérateur Mobile Money.'); return; }
            paiement.operateur = operateur;
            paiement.reference = $('#pay-ref-mm').value.trim();
        } else if (mode === 'cheque') {
            paiement.reference = $('#pay-ref-ch').value.trim();
            if (!paiement.reference) { erreurPaiement('Indiquez le numéro du chèque.'); $('#pay-ref-ch').focus(); return; }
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
                pharmacie: PHARMA ? pharma : undefined,
                ticket_id: ticketFile?.id || null,
                panier_id: panierId,
            } });
            if (!r.ok) { etapePaiement('saisie'); erreurPaiement(r.message || 'Vente refusée.'); return; }
            derniereVente = r.vente;
            afficherFin(r.vente);
            if (ticketFile) { ticketFile = null; majFile(); }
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
        $('#fin-numero').textContent = 'Facture ' + v.numero + ' — ' + money(v.total)
            + (v.part_assureur > 0 ? ' (dont tiers payant ' + money(v.part_assureur) + ')' : '');
        $('#fin-rendu-zone').hidden = v.mode !== 'especes';
        $('#fin-rendu').textContent = money(v.rendu);
        const certifiee = v.statut_dgi === 'certifiee';
        $('#fin-icone').className = 'icone ' + (certifiee ? 'ok' : 'attente');
        $('#fin-icone').innerHTML = `<i class="bi ${certifiee ? 'bi-check-lg' : 'bi-hourglass-split'}" aria-hidden="true"></i>`;
        $('#fin-titre').textContent = certifiee ? 'Vente validée et certifiée' : 'Vente validée — certification en attente';
        $('#fin-dgi').innerHTML = certifiee
            ? `<div class="text-secondary small mb-1">Code de certification${v.dgi_nim ? ' — NIM ' + esc(v.dgi_nim) : ''}${v.dgi_compteurs ? ' — ' + esc(v.dgi_compteurs) : ''}</div><span class="code-dgi">${esc(v.dgi_code)}</span>`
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
    const MODES = { especes: 'Espèces', mobile_money: 'Mobile Money', carte: 'Carte', cheque: 'Chèque', tiers_payant: 'Tiers payant' };

    async function ouvrirJournee() {
        if (modaleOuverte()) return;
        if (!C.encaisser) { ouvrirAttente(); return; }        // vendeur : ses paniers envoyés à la caisse
        modales.journee.show();
        const corps = $('#journee-corps');
        const r = await api('journee');
        if (!r.ok) { corps.innerHTML = `<div class="alert alert-danger">${esc(r.message)}</div>`; return; }
        const total = r.modes.reduce((s, m) => s + +m.total, 0);
        const nb = r.modes.reduce((s, m) => s + +m.nb, 0);
        corps.innerHTML = `
            <div class="row g-2 mb-3">
                <div class="col-6 col-md-3"><div class="kpi"><div class="kpi-label">Ventes</div><div class="kpi-val">${nb}</div></div></div>
                <div class="col-6 col-md-3"><div class="kpi"><div class="kpi-label">Encaissé</div><div class="kpi-val">${fmt(total)}</div><div class="kpi-sub">${esc(C.devise)}</div></div></div>
                ${r.modes.map((m) => `<div class="col-6 col-md-3"><div class="kpi"><div class="kpi-label">${esc(MODES[m.mode_paiement])}</div><div class="kpi-val">${fmt(m.total)}</div><div class="kpi-sub">${m.nb} vente(s)</div></div></div>`).join('')}
            </div>
            ${r.ventes.length ? `<div class="table-responsive"><table class="table table-hover align-middle">
                <thead><tr><th>Heure</th><th>Facture</th><th>Paiement</th><th class="num">Montant</th><th>DGI</th><th></th></tr></thead>
                <tbody>${r.ventes.map((v) => `<tr>
                    <td class="num">${esc(v.created_at.slice(11, 16))}</td>
                    <td class="mono">${esc(v.numero)}${v.avoir_id ? ' <span class="pastille pastille-neutre">Annulée</span>' : (+v.nb_avoirs ? ' <span class="pastille pastille-neutre">Avoir partiel</span>' : '')}${['FA','EA'].includes(v.type) ? ' <span class="pastille pastille-info">Avoir</span>' : ''}</td>
                    <td>${esc(MODES[v.mode_paiement])}</td>
                    <td class="num fw-bold">${['FA','EA'].includes(v.type) ? '−' : ''}${fmt(v.total_ttc)}</td>
                    <td>${PASTILLES[v.statut_dgi]}</td>
                    <td class="text-end text-nowrap">
                        ${v.statut_dgi !== 'certifiee' ? `<button class="btn btn-sm btn-outline-primary" data-certif="${v.id}"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Certifier</button>` : ''}
                        <button class="btn btn-sm btn-outline-secondary" data-ticket="${v.id}" aria-label="Réimprimer le ticket ${esc(v.numero)}"><i class="bi bi-printer" aria-hidden="true"></i></button>
                        ${r.annuler && ['FV','FT','EV','ET'].includes(v.type) && !v.avoir_id && !+v.nb_avoirs ? `<button class="btn btn-sm btn-outline-danger" data-annuler="${v.id}" data-num="${esc(v.numero)}"><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i> Annuler</button>` : ''}
                    </td></tr>`).join('')}</tbody></table></div>`
            : '<div class="vide"><i class="bi bi-receipt" aria-hidden="true"></i>Aucune vente aujourd\'hui.</div>'}`;
    }
    $('#journee-corps').addEventListener('click', async (e) => {
        const t = e.target.closest('[data-ticket]');
        if (t) { imprimer(t.dataset.ticket); return; }
        const a = e.target.closest('[data-annuler]');
        if (a) { annulerId = +a.dataset.annuler; $('#annul-num').textContent = a.dataset.num; modales.journee.hide(); setTimeout(() => modales.annul.show(), 350); return; }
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
    $('#m-journee').addEventListener('hidden.bs.modal', () => { if (!modaleOuverte()) scan.focus(); });

    // Annulation d'une facture : facture d'avoir certifiée (motif obligatoire)
    let annulerId = null;
    $('#annul-motif-type').addEventListener('change', () => { $('#annul-erreur').hidden = true; if ($('#annul-motif-type').value === 'autre') $('#annul-motif').focus(); });
    $('#m-annul').addEventListener('show.bs.modal', () => { $('#annul-erreur').hidden = true; $('#annul-motif-type').selectedIndex = 0; $('#annul-motif').value = ''; });
    $('#m-annul').addEventListener('shown.bs.modal', () => $('#annul-motif-type').focus());
    $('#m-annul').addEventListener('hidden.bs.modal', () => scan.focus());
    $('#f-annul').addEventListener('submit', async (e) => {
        e.preventDefault();
        // Motif obligatoire : choisi dans la liste (+ précision facultative) ou « Autre » + précision
        const type = $('#annul-motif-type').value, precision = $('#annul-motif').value.trim();
        const erreur = !type ? 'Choisissez le motif de l\'annulation.'
                     : (type === 'autre' && precision.length < 5) ? 'Précisez le motif de l\'annulation (5 caractères au moins).' : '';
        if (erreur) { $('#annul-erreur').textContent = erreur; $('#annul-erreur').hidden = false; (type ? $('#annul-motif') : $('#annul-motif-type')).focus(); return; }
        const motif = type === 'autre' ? precision : type + (precision ? ' — ' + precision : '');
        $('#btn-annul-ok').disabled = true;
        try {
            const r = await api('annuler', { body: { id: annulerId, motif } });
            if (!r.ok) { $('#annul-erreur').textContent = r.message; $('#annul-erreur').hidden = false; son('ko'); return; }
            modales.annul.hide();
            son(r.vente.statut_dgi === 'certifiee' ? 'ok' : 'ko');
            flash(r.vente.statut_dgi === 'certifiee' ? 'ok' : 'ko', 'Facture annulée : avoir ' + esc(r.vente.numero) + (r.vente.statut_dgi === 'certifiee' ? ' certifié.' : ' — certification en attente.'));
            imprimer(r.vente.id);
        } finally { $('#btn-annul-ok').disabled = false; }
    });
    $('#btn-journee').addEventListener('click', ouvrirJournee);

    function alertePlate(msg) { flash('ko', esc(msg)); }

    // ------------------------------------------------------------------
    //  Paniers en attente (F3)
    // ------------------------------------------------------------------
    async function ouvrirAttente() {
        if (modaleOuverte()) return;
        $('#f-attente').hidden = lignes.length === 0;
        $('#attente-lib').value = pharma.patient || '';
        modales.attente.show();
        const liste = $('#attente-liste');
        liste.innerHTML = '<div class="text-center p-3"><div class="spinner-border text-success" role="status"></div></div>';
        const r = await api('attente_liste');
        if (!r.ok) { liste.innerHTML = `<div class="alert alert-danger">${esc(r.message)}</div>`; return; }
        const ETATS = { attente: '<span class="pastille pastille-attente">À payer</span>', encours: '<span class="pastille pastille-info">En caisse</span>',
                        repris: '<span class="pastille pastille-ok">Payé</span>', abandonne: '<span class="pastille pastille-neutre">Annulé</span>' };
        liste.innerHTML = (r.paniers.length
            ? `<div class="list-group">${r.paniers.map((p) => `<div class="list-group-item d-flex align-items-center gap-3">
                   <div class="flex-grow-1"><strong>${esc(p.libelle)}</strong><div class="small text-secondary">${esc(p.created_at.slice(11, 16))} · ${esc(p.par || '')}</div></div>
                   <button class="btn btn-primary" data-reprendre="${p.id}" ${lignes.length ? 'disabled title="Terminez ou mettez d\'abord en attente le ticket en cours"' : ''}><i class="bi bi-play-circle me-1" aria-hidden="true"></i>Reprendre</button>
                   <button class="btn btn-outline-danger" data-abandon="${p.id}" aria-label="Abandonner le panier ${esc(p.libelle)}"><i class="bi bi-trash3" aria-hidden="true"></i></button>
               </div>`).join('')}</div>`
            : '<div class="vide"><i class="bi bi-pause-circle" aria-hidden="true"></i>Aucun panier en attente.</div>')
          + (r.envoyes && r.envoyes.length ? `<h3 class="h6 fw-bold mt-4">Mes paniers envoyés à la caisse aujourd'hui</h3>
            <div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Bon</th><th>Heure</th><th>Client</th><th class="num">À payer</th><th>État</th><th></th></tr></thead>
            <tbody>${r.envoyes.map((p) => `<tr><td class="mono fw-bold">${p.numero}</td><td class="num">${esc(p.created_at.slice(11, 16))}</td><td>${esc(p.client || C.clientDefaut || '—')}</td>
                <td class="num">${fmt(p.total)}</td><td>${ETATS[p.statut] || ''} ${p.facture ? '<span class="mono small">' + esc(p.facture) + '</span>' : ''}</td>
                <td class="text-end text-nowrap"><button class="btn btn-sm btn-outline-secondary" data-bon="${p.id}" aria-label="Réimprimer le bon ${p.numero}"><i class="bi bi-printer" aria-hidden="true"></i></button>
                ${p.statut === 'attente' ? `<button class="btn btn-sm btn-outline-danger" data-abandon="${p.id}" aria-label="Annuler le bon ${p.numero}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : '');
    }

    /** Charge un panier repris (attente ou envoyé par un vendeur) dans le ticket. */
    function chargerPanier(p) {
        const c = p.contenu || {};
        lignes = c.lignes || []; pharma = { ...pharmaVide(), ...(c.pharma || {}) };
        ticketFile = c.ticketFile || null; panierId = p.id; panierDest = p.destination || 'attente';
        sel = lignes.length - 1; majFile();
        rendre();
    }

    // ------------------------------------------------------------------
    //  Vendeur : envoyer le panier à la caisse (F8)
    // ------------------------------------------------------------------
    async function envoyerCaisse() {
        if (!lignes.length || enCours) return;
        enCours = true;
        try {
            const r = await api('attente_mettre', { body: { destination: 'caisse', libelle: pharma.patient || '', ticket_id: ticketFile?.id || null,
                                                             contenu: { lignes, pharma, ticketFile } } });
            if (!r.ok) { son('ko'); flash('ko', esc(r.message || 'Envoi impossible.')); return; }
            const ancien = panierDest === 'attente' ? panierId : null;      // panier mis de côté puis envoyé : on retire l'ancien
            dernierBon = r.bon;
            panierId = null; panierDest = null; vider(); ticketFile = null; majFile();
            if (ancien) api('attente_abandonner', { body: { id: ancien } }).catch(() => {});
            $('#envoye-num').textContent = r.bon.numero;
            $('#envoye-info').innerHTML = `${r.bon.client ? esc(r.bon.client) + ' — ' : ''}à payer : <strong>${esc(money(r.bon.total))}</strong>`;
            son('ok');
            modales.envoye.show();
            if (C.autoPrint) imprimerBon(r.bon.id);
        } catch {
            flash('ko', 'Connexion au serveur impossible. Le ticket est conservé : réessayez.');
        } finally {
            enCours = false;
        }
    }
    function imprimerBon(id) { $('#impression').src = C.bon + '?id=' + id + '&print=1&t=' + Date.now(); }
    $('#btn-bon-imprimer').addEventListener('click', () => dernierBon && imprimerBon(dernierBon.id));
    $('#m-envoye').addEventListener('shown.bs.modal', () => $('#m-envoye [data-bs-dismiss]').focus());
    $('#m-envoye').addEventListener('hidden.bs.modal', () => scan.focus());
    $('#m-envoye').addEventListener('keydown', (e) => {
        if (e.key === 'p' || e.key === 'P') { e.preventDefault(); dernierBon && imprimerBon(dernierBon.id); }
    });

    // ------------------------------------------------------------------
    //  Caissier : paniers envoyés par les vendeurs (F12)
    // ------------------------------------------------------------------
    let aEncaisser = [], nbAvant = 0;
    async function majCaisse() {
        if (!C.encaisser) return;
        try {
            const r = await api('caisse_liste');
            if (!r.ok) return;
            aEncaisser = r.paniers;
            const n = aEncaisser.filter((p) => p.statut === 'attente').length;
            const b = $('#a-encaisser-nb');
            b.textContent = n; b.className = 'badge ' + (n ? 'text-bg-warning' : 'text-bg-secondary');
            if (n > nbAvant) son('ok');
            nbAvant = n;
            if ($('#m-caisse').classList.contains('show')) rendreCaisse();
        } catch { /* réseau : prochain essai */ }
    }
    function rendreCaisse() {
        $('#caisse-liste').innerHTML = aEncaisser.length
            ? `<div class="list-group">${aEncaisser.map((p) => {
                const pris = p.statut === 'encours' && !+p.a_moi;
                return `<div class="list-group-item d-flex align-items-center gap-3">
                    <span class="rendu-final mono fs-3 m-0" style="min-width:3ch">${p.numero}</span>
                    <div class="flex-grow-1"><strong>${esc(p.client || C.clientDefaut || 'Client')}</strong>
                        <div class="small text-secondary">${esc(p.created_at.slice(11, 16))} · vendeur ${esc(p.vendeur || '')}${pris ? ' · <span class="text-warning-emphasis">en cours chez ' + esc(p.caissier) + '</span>' : ''}</div></div>
                    <span class="fw-bold num">${esc(money(p.total))}</span>
                    <button class="btn btn-primary" data-encaisser="${p.id}" ${pris || lignes.length ? 'disabled' : ''}><i class="bi bi-cash-coin me-1" aria-hidden="true"></i>Encaisser</button>
                    <button class="btn btn-outline-danger" data-annuler-panier="${p.id}" ${pris ? 'disabled' : ''} aria-label="Annuler le bon ${p.numero}"><i class="bi bi-trash3" aria-hidden="true"></i></button>
                </div>`; }).join('')}</div>${lignes.length ? '<p class="small text-secondary mt-2 mb-0">Terminez d\'abord le ticket en cours.</p>' : ''}`
            : '<div class="vide"><i class="bi bi-inboxes" aria-hidden="true"></i>Aucun panier à encaisser.</div>';
    }
    async function ouvrirCaisse() {
        if (!C.encaisser || modaleOuverte()) return;
        rendreCaisse(); modales.caisse.show(); majCaisse();
    }
    async function encaisserPanier(id) {
        if (lignes.length) { flash('ko', 'Terminez ou annulez d\'abord le ticket en cours.'); son('ko'); return; }
        const r = await api('attente_reprendre', { body: { id } });
        if (!r.ok) { alertePlate(r.message); son('ko'); majCaisse(); return; }
        chargerPanier(r.panier);
        modales.caisse.hide();
        flash('ok', 'Bon n° ' + (r.panier.numero ?? '') + ' chargé : encaissez.');
        setTimeout(ouvrirPaiement, 350);
    }
    if (C.encaisser) {
        $('#btn-a-encaisser').addEventListener('click', ouvrirCaisse);
        $('#m-caisse').addEventListener('shown.bs.modal', () => $('#bon-num').focus());
        $('#m-caisse').addEventListener('hidden.bs.modal', () => { if (!modaleOuverte()) scan.focus(); });
        $('#caisse-liste').addEventListener('click', async (e) => {
            const en = e.target.closest('[data-encaisser]'), an = e.target.closest('[data-annuler-panier]');
            if (en) encaisserPanier(+en.dataset.encaisser);
            else if (an && confirm('Annuler ce bon ? Le vendeur devra le refaire.')) {
                const r = await api('attente_abandonner', { body: { id: +an.dataset.annulerPanier } });
                if (!r.ok) alertePlate(r.message);
                majCaisse();
            }
        });
        $('#f-bon').addEventListener('submit', (e) => {
            e.preventDefault();
            const n = +$('#bon-num').value.replace(/\D/g, '');
            const p = aEncaisser.find((x) => +x.numero === n && x.statut === 'attente') || aEncaisser.find((x) => +x.numero === n && +x.a_moi);
            $('#bon-num').value = '';
            if (p) encaisserPanier(p.id); else { son('ko'); alertePlate('Bon n° ' + n + ' introuvable ou déjà encaissé.'); }
        });
        majCaisse(); setInterval(majCaisse, 5000);
    }
    $('#m-attente').addEventListener('shown.bs.modal', () => ($('#f-attente').hidden ? $('#m-attente .btn-close') : $('#attente-lib')).focus());
    $('#m-attente').addEventListener('hidden.bs.modal', () => scan.focus());
    $('#f-attente').addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!lignes.length) return;
        const r = await api('attente_mettre', { body: { libelle: $('#attente-lib').value.trim(), ticket_id: ticketFile?.id || null,
                                                         contenu: { lignes, pharma, ticketFile } } });
        if (!r.ok) { alertePlate(r.message); return; }
        vider(); ticketFile = null; majFile();
        modales.attente.hide();
        flash('ok', 'Ticket mis en attente. Client suivant !');
    });
    $('#attente-liste').addEventListener('click', async (e) => {
        const rep = e.target.closest('[data-reprendre]'), ab = e.target.closest('[data-abandon]');
        if (rep) {
            const r = await api('attente_reprendre', { body: { id: +rep.dataset.reprendre } });
            if (!r.ok) { alertePlate(r.message); return; }
            chargerPanier(r.panier);
            modales.attente.hide();
            flash('ok', 'Panier repris : ' + lignes.length + ' ligne(s).');
        } else if (ab && confirm('Abandonner définitivement ce panier ?')) {
            const r = await api('attente_abandonner', { body: { id: +ab.dataset.abandon } });
            if (!r.ok) alertePlate(r.message);
            modales.attente.hide(); setTimeout(ouvrirAttente, 350);
        } else if (e.target.closest('[data-bon]')) {
            imprimerBon(+e.target.closest('[data-bon]').dataset.bon);
        }
    });
    $('#btn-attente').addEventListener('click', ouvrirAttente);

    // ------------------------------------------------------------------
    //  Pharmacie : patient & tiers payant (F6), ordonnance de la clinique (F7)
    // ------------------------------------------------------------------
    let patientChoisi = null, patSeq = 0, patTimer = null, ordoCharge = null;

    function ouvrirPatient() {
        if (!PHARMA || modaleOuverte()) return;
        patientChoisi = pharma.patient_id ? { id: pharma.patient_id, nom: pharma.patient } : null;
        $('#pat-q').value = ''; $('#pat-res').hidden = true; $('#pat-creation').hidden = true; $('#pat-erreur').hidden = true;
        $('#pat-part').value = pharma.partenaire_id || '';
        $('#pat-taux').value = pharma.taux ?? ''; $('#pat-taux').disabled = !pharma.partenaire_id;
        $('#pat-presc').value = pharma.prescripteur; $('#pat-ordref').value = pharma.ordonnance_ref;
        afficherPatientChoisi();
        modales.patient.show();
    }
    function afficherPatientChoisi() {
        const b = $('#pat-choisi');
        b.hidden = !patientChoisi;
        if (patientChoisi) b.innerHTML = `<i class="bi bi-person-check-fill" aria-hidden="true"></i><strong>${esc(patientChoisi.nom)}</strong>
            <span class="small">${esc(patientChoisi.numero || '')}${patientChoisi.age != null ? ' · ' + patientChoisi.age + ' ans' : ''}${patientChoisi.telephone ? ' · ' + esc(patientChoisi.telephone) : ''}</span>
            <button type="button" class="btn btn-sm btn-link ms-auto" id="pat-retirer">Changer</button>`;
    }
    function choisirPatient(p) {
        patientChoisi = p;
        $('#pat-res').hidden = true; $('#pat-q').value = ''; $('#pat-creation').hidden = true;
        if (p.partenaire_id) {
            $('#pat-part').value = p.partenaire_id;
            $('#pat-taux').value = p.taux ?? $('#pat-part').selectedOptions[0]?.dataset.taux ?? '';
            $('#pat-taux').disabled = false;
        }
        afficherPatientChoisi();
        $('#pat-presc').focus();
    }
    if (PHARMA) {
        $('#m-patient').addEventListener('shown.bs.modal', () => $('#pat-q').focus());
        $('#m-patient').addEventListener('hidden.bs.modal', () => scan.focus());
        $('#pat-q').addEventListener('input', () => {
            clearTimeout(patTimer);
            const q = $('#pat-q').value.trim();
            if (q.length < 2) { $('#pat-res').hidden = true; return; }
            patTimer = setTimeout(async () => {
                const seq = ++patSeq;
                const r = await api('patients', { params: { q } });
                if (seq !== patSeq) return;
                const res = $('#pat-res');
                res._data = r.patients || [];
                res.innerHTML = res._data.length
                    ? res._data.map((p, i) => `<button type="button" role="option" data-i="${i}"><i class="bi bi-person" aria-hidden="true"></i>
                        <span class="flex-grow-1"><strong>${esc(p.nom)}</strong><br><small class="text-secondary">${esc(p.numero)}${p.age != null ? ' · ' + p.age + ' ans' : ''}${p.telephone ? ' · ' + esc(p.telephone) : ''}</small></span>
                        ${p.partenaire ? `<span class="pastille pastille-info">${esc(p.partenaire)}</span>` : ''}</button>`).join('')
                    : '<div class="p-3 text-secondary">Aucun patient trouvé — utilisez « Nouveau ».</div>';
                res.hidden = false;
            }, 200);
        });
        $('#pat-res').addEventListener('click', (e) => {
            const b = e.target.closest('[data-i]');
            if (b) choisirPatient($('#pat-res')._data[+b.dataset.i]);
        });
        $('#pat-choisi').addEventListener('click', (e) => { if (e.target.id === 'pat-retirer') { patientChoisi = null; afficherPatientChoisi(); $('#pat-q').focus(); } });
        $('#pat-nouveau').addEventListener('click', () => {
            $('#pat-creation').hidden = false; $('#pat-res').hidden = true;
            const q = $('#pat-q').value.trim();
            if (q && !/^\+?\d/.test(q)) $('#np-nom').value = q.split(' ')[0];
            $('#np-nom').focus();
        });
        $('#np-creer').addEventListener('click', async () => {
            const r = await api('patient_creer', { body: { nom: $('#np-nom').value.trim(), prenom: $('#np-prenom').value.trim(),
                telephone: $('#np-tel').value.trim(), sexe: $('#np-sexe').value, age: $('#np-age').value.trim() } });
            if (!r.ok) { $('#pat-erreur').textContent = r.message; $('#pat-erreur').hidden = false; return; }
            $('#pat-erreur').hidden = true;
            ['#np-nom', '#np-prenom', '#np-tel', '#np-age'].forEach((s) => ($(s).value = ''));
            choisirPatient(r.patient);
        });
        $('#pat-part').addEventListener('change', () => {
            const o = $('#pat-part').selectedOptions[0];
            $('#pat-taux').disabled = !o.value;
            $('#pat-taux').value = o.value ? o.dataset.taux : '';
        });
        $('#f-patient').addEventListener('submit', (e) => {
            e.preventDefault();
            const part = $('#pat-part').value, taux = parseFloat($('#pat-taux').value.replace(',', '.'));
            if (part && !(taux >= 0 && taux <= 100)) { $('#pat-erreur').textContent = 'Taux de prise en charge invalide (0 à 100 %).'; $('#pat-erreur').hidden = false; return; }
            if (part && !patientChoisi) { $('#pat-erreur').textContent = 'Tiers payant : choisissez ou créez le patient bénéficiaire.'; $('#pat-erreur').hidden = false; return; }
            pharma.patient_id = patientChoisi?.id || null;
            pharma.patient = patientChoisi?.nom || '';
            pharma.partenaire_id = part ? +part : null;
            pharma.partenaire = part ? $('#pat-part').selectedOptions[0].textContent.replace(/\s*\(.*\)$/, '') : '';
            pharma.taux = part ? taux : null;
            pharma.prescripteur = $('#pat-presc').value.trim();
            pharma.ordonnance_ref = $('#pat-ordref').value.trim();
            modales.patient.hide();
            rendre();
            flash('ok', pharma.patient ? 'Patient : ' + esc(pharma.patient) + (pharma.partenaire_id ? ' — tiers payant ' + esc(pharma.partenaire) : '') : 'Informations enregistrées.');
        });
        $('#pat-effacer').addEventListener('click', () => {
            pharma = { ...pharmaVide(), ordonnance_id: pharma.ordonnance_id };
            modales.patient.hide(); rendre();
        });
        $('#btn-patient').addEventListener('click', ouvrirPatient);
        $('#pos-patient').addEventListener('click', (e) => { if (e.target.closest('[data-act="patient"]')) ouvrirPatient(); });

        // Ordonnance de la clinique
        const ouvrirOrdo = () => { if (modaleOuverte()) return; ordoCharge = null; $('#ordo-detail').innerHTML = ''; $('#btn-ordo-ajouter').disabled = true; modales.ordo.show(); };
        $('#m-ordo').addEventListener('shown.bs.modal', () => { $('#ordo-num').focus(); $('#ordo-num').select(); });
        $('#m-ordo').addEventListener('hidden.bs.modal', () => scan.focus());
        $('#btn-ordonnance').addEventListener('click', ouvrirOrdo);
        $('#f-ordo').addEventListener('submit', async (e) => {
            e.preventDefault();
            const num = $('#ordo-num').value.trim();
            if (!num) return;
            const r = await api('ordonnance', { params: { numero: num } });
            const d = $('#ordo-detail');
            if (!r.ok) { d.innerHTML = `<div class="alert alert-danger">${esc(r.message)}</div>`; $('#btn-ordo-ajouter').disabled = true; return; }
            ordoCharge = r.ordonnance;
            const o = ordoCharge;
            d.innerHTML = `<div class="patient-bandeau mb-3"><div class="avatar">${esc(o.patient.slice(0, 1))}</div>
                <div><h2>${esc(o.patient)}</h2><div class="meta">${esc(o.patient_numero)} · ${esc(o.numero)} du ${esc(o.date)} · ${esc(o.medecin)}</div></div>
                ${o.partenaire ? `<span class="pastille pastille-info ms-auto">${esc(o.partenaire)} · ${esc(String(o.taux).replace('.', ','))} %</span>` : ''}</div>
                <table class="table"><thead><tr><th>Médicament prescrit</th><th>Posologie</th><th class="num">À délivrer</th><th>Disponible</th></tr></thead><tbody>
                ${o.lignes.map((l) => `<tr><td><strong>${esc(l.medicament)}</strong></td><td class="small">${esc(l.posologie || '')}</td><td class="num">${l.quantite}</td>
                    <td>${l.produit ? (l.produit.stock >= l.quantite ? `<span class="pastille pastille-ok">${money(l.produit.prix)}</span>` : `<span class="pastille pastille-attente">Stock ${l.produit.stock}</span>`) : '<span class="pastille pastille-neutre">Hors catalogue</span>'}</td></tr>`).join('')}
                </tbody></table>`;
            $('#btn-ordo-ajouter').disabled = !o.lignes.some((l) => l.produit);
        });
        $('#btn-ordo-ajouter').addEventListener('click', () => {
            const o = ordoCharge;
            if (!o) return;
            o.lignes.filter((l) => l.produit).forEach((l) => { multiplicateur = null; ajouter(l.produit, l.quantite); });
            pharma = { ...pharma, patient_id: o.patient_id, patient: o.patient, ordonnance_id: o.id, ordonnance_ref: o.numero, prescripteur: o.medecin,
                       partenaire_id: o.partenaire_id, partenaire: o.partenaire || '', taux: o.taux };
            modales.ordo.hide(); rendre();
            flash('ok', `Ordonnance ${esc(o.numero)} chargée pour ${esc(o.patient)}.`);
        });
        window.ouvrirOrdo = ouvrirOrdo;
    }

    // ------------------------------------------------------------------
    //  File d'attente du comptoir (F11)
    // ------------------------------------------------------------------
    function majFile(nb = null) {
        if (!C.file) return;
        if (nb !== null) $('#file-nb').textContent = nb;
        const c = $('#file-courant');
        c.hidden = !ticketFile;
        c.textContent = ticketFile ? ticketFile.code : '';
        c.title = ticketFile ? 'Client servi : ticket ' + ticketFile.code : '';
    }
    async function etatFile() {
        if (!C.file) return;
        const r = await api('file_etat');
        if (r.ok) {
            if (r.courant && !ticketFile) ticketFile = { id: r.courant.id, code: r.courant.code };
            majFile(r.attente);
        }
    }
    async function appelerSuivant() {
        if (!C.file || modaleOuverte()) return;
        if (lignes.length) { flash('ko', 'Terminez (F8) ou mettez en attente (F3) le ticket en cours avant d\'appeler le suivant.'); son('ko'); return; }
        const r = await api('file_appeler', { body: {} });
        if (!r.ok) { alertePlate(r.message); return; }
        ticketFile = r.ticket ? { id: r.ticket.id, code: r.ticket.code } : null;
        majFile();
        if (r.ticket) { son('ok'); flash('ok', `Ticket <strong>${esc(r.ticket.code)}</strong> appelé${r.ticket.nom ? ' — ' + esc(r.ticket.nom) : ''}.`); }
        else flash('', 'Plus personne dans la file.');
        etatFile();
    }
    if (C.file) {
        $('#btn-file-appeler').addEventListener('click', appelerSuivant);
        etatFile(); setInterval(etatFile, 20000);
    }

    // ------------------------------------------------------------------
    //  Raccourcis globaux
    // ------------------------------------------------------------------
    document.addEventListener('keydown', (e) => {
        if (e.key === 'F8') { e.preventDefault(); ouvrirPaiement(); return; }
        if (e.key === 'F10') { e.preventDefault(); ouvrirJournee(); return; }
        if (modaleOuverte()) return;
        if (e.key === 'F3') { e.preventDefault(); ouvrirAttente(); return; }
        if (e.key === 'F11') { e.preventDefault(); appelerSuivant(); return; }
        if (e.key === 'F12' && C.encaisser) { e.preventDefault(); ouvrirCaisse(); return; }
        if (PHARMA && e.key === 'F6') { e.preventDefault(); ouvrirPatient(); return; }
        if (PHARMA && e.key === 'F7') { e.preventDefault(); window.ouvrirOrdo(); return; }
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
            el.textContent = (r.canal && /MCF/.test(r.canal) && !/e-MCF|API/.test(r.canal) ? 'MCF' : 'DGI') + (r.ok ? ' en ligne' : ' hors ligne') + (r.simulation ? ' (simulé)' : '');
            el.title = (r.canal ? r.canal + ' — ' : '') + r.message + (r.nim ? ' — NIM ' + r.nim : '');
        } catch {
            el.className = 'dgi-etat ko'; el.textContent = 'Serveur injoignable';
        }
    }
    etatDgi(); setInterval(etatDgi, 60000);

    // ------------------------------------------------------------------
    //  Reprise d'un ticket interrompu (rechargement de page, coupure)
    // ------------------------------------------------------------------
    try {
        const saved = JSON.parse(localStorage.getItem(CLE_STOCKAGE) || 'null');
        if (saved && Array.isArray(saved.lignes)) {
            lignes = saved.lignes; pharma = { ...pharmaVide(), ...(saved.pharma || {}) };
            ticketFile = saved.ticketFile || null; panierId = saved.panierId || null; panierDest = saved.panierDest || null;
            sel = lignes.length - 1;
            if (lignes.length) flash('', 'Ticket en cours restauré (' + lignes.length + ' ligne(s)).');
        }
    } catch { /* ignore */ }
    rendre();
    scan.focus();
})();
