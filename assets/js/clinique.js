/* =====================================================================
   Clinique — composants partagés
   - [data-recherche="patients|produits"] : champ de recherche avec liste ;
     au choix, l'élément émet l'évènement « choix » (detail = élément).
   - .champs-paiement : affiche les champs utiles au mode choisi.
   - [data-taux-depuis] : recopie le taux du partenaire choisi.
   ===================================================================== */
(() => {
    'use strict';
    const C = window.CLINIQUE || {};
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const fmt = (n) => Math.round(n).toLocaleString('fr-FR').replace(/ | /g, ' ');
    window.fmtMontant = (n) => fmt(n) + ' ' + (C.devise || '');

    const rendus = {
        patients: (p) => `<i class="bi bi-person" aria-hidden="true"></i><span class="flex-grow-1"><strong>${esc(p.nom)}</strong><br>
            <small class="text-secondary">${esc(p.numero)}${p.age != null ? ' · ' + p.age + ' ans' : ''}${p.telephone ? ' · ' + esc(p.telephone) : ''}</small></span>
            ${p.partenaire ? `<span class="pastille pastille-info">${esc(p.partenaire)}</span>` : ''}`,
        produits: (p) => `<i class="bi bi-capsule" aria-hidden="true"></i><span class="flex-grow-1"><strong>${esc(p.nom)}</strong>
            ${p.forme ? '<small class="text-secondary"> ' + esc(p.forme) + '</small>' : ''}<br><small class="text-secondary">${esc(p.dci || '')} · stock ${p.stock}</small></span>
            <span class="fw-bold">${fmt(p.prix)}</span>`,
    };

    document.querySelectorAll('[data-recherche]').forEach((box) => {
        const type = box.dataset.recherche;
        const input = box.querySelector('input');
        const liste = document.createElement('div');
        liste.className = 'recherche-liste'; liste.hidden = true; liste.setAttribute('role', 'listbox');
        box.style.position = 'relative';
        box.appendChild(liste);
        input.setAttribute('role', 'combobox'); input.setAttribute('aria-expanded', 'false'); input.setAttribute('autocomplete', 'off');
        let data = [], idx = -1, seq = 0, timer;
        const fermer = () => { liste.hidden = true; input.setAttribute('aria-expanded', 'false'); idx = -1; };
        const afficher = () => {
            liste.innerHTML = data.length
                ? data.map((d, i) => `<button type="button" role="option" data-i="${i}" aria-selected="${i === idx}">${rendus[type](d)}</button>`).join('')
                : `<div class="p-3 text-secondary">${box.dataset.vide || 'Aucun résultat.'}</div>`;
            liste.hidden = false; input.setAttribute('aria-expanded', 'true');
        };
        const choisir = (i) => {
            const d = data[i];
            if (!d) return;
            fermer();
            if (box.dataset.garder === undefined) input.value = '';
            box.dispatchEvent(new CustomEvent('choix', { detail: d, bubbles: true }));
        };
        input.addEventListener('input', () => {
            clearTimeout(timer);
            const q = input.value.trim();
            if (q.length < 2) { fermer(); return; }
            timer = setTimeout(async () => {
                const s = ++seq;
                try {
                    const r = await fetch(C.api + '?' + new URLSearchParams({ action: type, q }), { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
                    const j = await r.json();
                    if (s !== seq) return;
                    data = j.resultats || []; idx = data.length ? 0 : -1; afficher();
                } catch { /* réseau */ }
            }, 200);
        });
        input.addEventListener('keydown', (e) => {
            if (liste.hidden) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); idx = Math.min(idx + 1, data.length - 1); afficher(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); idx = Math.max(idx - 1, 0); afficher(); }
            else if (e.key === 'Enter') { e.preventDefault(); choisir(idx); }
            else if (e.key === 'Escape') { fermer(); }
        });
        liste.addEventListener('mousedown', (e) => { const b = e.target.closest('[data-i]'); if (b) { e.preventDefault(); choisir(+b.dataset.i); } });
        input.addEventListener('blur', () => setTimeout(fermer, 150));
    });

    // Champs de paiement selon le mode
    document.querySelectorAll('.champs-paiement').forEach((z) => {
        const sel = z.querySelector('[data-mode]');
        const maj = () => z.querySelectorAll('[data-si]').forEach((c) => (c.hidden = !c.dataset.si.split(' ').includes(sel.value)));
        sel.addEventListener('change', maj); maj();
    });
    document.querySelectorAll('input[name="montant_recu"]').forEach((i) => i.addEventListener('input', () => {
        const n = i.value.replace(/\D/g, ''); i.value = n ? fmt(+n) : '';
    }));

    // Taux de prise en charge recopié depuis le partenaire choisi
    document.querySelectorAll('[data-taux-depuis]').forEach((champ) => {
        const sel = document.getElementById(champ.dataset.tauxDepuis);
        const maj = () => { const o = sel.selectedOptions[0]; champ.disabled = !o?.value; if (!o?.value) champ.value = ''; else if (!champ.dataset.garde) champ.value = o.dataset.taux; champ.dataset.garde = ''; };
        sel.addEventListener('change', maj);
        champ.dataset.garde = champ.value ? '1' : ''; maj();
    });
})();
