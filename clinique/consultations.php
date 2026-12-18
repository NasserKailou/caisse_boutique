<?php
/**
 * Clinique — accueil : nouvelle consultation (patient, type, médecin, assurance,
 * encaissement → reçu certifié) et liste des consultations du jour.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.consultations');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'creer') {
    exiger_perm('clinique.creer');
    $nouveauId = null;
    traiter_post(function () use ($u, &$nouveauId) {
        $acte = charger_acte((int) ($_POST['acte_id'] ?? 0), 'consultation');
        $tp   = tiers_payant((int) ($_POST['partenaire_id'] ?? 0) ?: null, $_POST['taux_couverture'] ?? null);
        $prix = tarif_acte($acte, $tp['partenaire_id'] !== null);
        $remise = max(0.0, min($prix, (float) preg_replace('/[^\d.]/', '', (string) ($_POST['remise'] ?? '0'))));
        $aPayer = ($prix - $remise) - round(($prix - $remise) * $tp['taux_couverture'] / 100);
        $r = creer_consultation([
            'patient_id'     => (int) ($_POST['patient_id'] ?? 0),
            'patient'        => (array) ($_POST['patient'] ?? []),
            'acte_id'        => (int) $acte['id'],
            'medecin_id'     => (int) ($_POST['medecin_id'] ?? 0),
            'partenaire_id'  => $tp['partenaire_id'],
            'taux_couverture'=> $tp['partenaire_id'] ? $tp['taux_couverture'] : null,
            'numero_assure'  => $_POST['numero_assure'] ?? null,
            'structure'      => $_POST['structure'] ?? null,
            'motif'          => $_POST['motif'] ?? null,
            'remise'         => $remise,
            'ticket_id'      => (int) ($_POST['ticket_id'] ?? 0) ?: null,
        ], paiement_poste($aPayer), $u['id']);
        $v = charger_vente($r['vente_id']);
        $nouveauId = $r['consultation_id'];
        $_SESSION['imprimer'] = $r['vente_id'];
        return "Consultation enregistrée — reçu {$v['numero']} " . ($v['statut_dgi'] === 'certifiee' ? 'certifié.' : 'en attente de certification.');
    }, 'clinique/consultations.php');
}

// Filtres de la liste
$jour    = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['jour'] ?? '') ? $_GET['jour'] : date('Y-m-d');
$statut  = in_array($_GET['statut'] ?? '', ['attente', 'en_cours', 'terminee', 'annulee'], true) ? $_GET['statut'] : '';
$medecin = (int) ($_GET['medecin'] ?? 0);
$q       = trim((string) ($_GET['q'] ?? ''));
$where = ['DATE(c.created_at) = :j'];
$par   = [':j' => $jour];
if ($statut)  { $where[] = 'c.statut = :s';      $par[':s'] = $statut; }
if ($medecin) { $where[] = 'c.medecin_id = :m';  $par[':m'] = $medecin; }
if ($q !== '') { $where[] = '(p.nom LIKE :q OR p.prenom LIKE :q2 OR p.numero = :n OR c.numero = :n2)'; $par += [':q' => "%$q%", ':q2' => "%$q%", ':n' => $q, ':n2' => $q]; }
$st = $db->prepare("SELECT c.*, a.libelle AS acte, p.numero AS patient_numero, TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient,
                           TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', COALESCE(m.nom, ''))) AS medecin, pa.nom AS partenaire,
                           (SELECT COUNT(*) FROM prestations x WHERE x.consultation_id = c.id AND x.statut = 'a_facturer') AS a_encaisser,
                           (SELECT COALESCE(SUM(CASE WHEN v.type IN ('FV','FT','EV','ET') THEN v.total_ttc ELSE -v.total_ttc END), 0) FROM ventes v
                             WHERE v.module = 'clinique' AND v.source_id = c.id) AS facture
                    FROM consultations c JOIN patients p ON p.id = c.patient_id JOIN actes a ON a.id = c.acte_id
                    LEFT JOIN personnel m ON m.id = c.medecin_id LEFT JOIN partenaires pa ON pa.id = c.partenaire_id
                    WHERE " . implode(' AND ', $where) . ' ORDER BY c.id DESC');
$st->execute($par);
$liste = $st->fetchAll();

$actes = actes_actifs('consultation');
$ticketId = (int) ($_GET['ticket'] ?? 0);
$ticket = null;
if ($ticketId) {
    $st = $db->prepare('SELECT code, nom FROM files_tickets WHERE id = :id');
    $st->execute([':id' => $ticketId]);
    $ticket = $st->fetch() ?: null;
}
$imprimer = $_SESSION['imprimer'] ?? null;
unset($_SESSION['imprimer']);
$peutCreer = peut('clinique.creer');

layout_debut('Consultations', 'clinique/consultations.php',
    $peutCreer ? '<a href="#nouvelle" class="btn btn-primary"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nouvelle consultation</a>' : '');
?>
<?php if ($imprimer): ?>
    <div class="alert alert-success d-flex align-items-center gap-3">
        <i class="bi bi-printer fs-4" aria-hidden="true"></i>
        <div class="flex-grow-1">Le reçu certifié est prêt.</div>
        <a class="btn btn-success" href="<?= e(url('caisse/ticket.php?id=' . (int) $imprimer . '&print=1')) ?>" target="_blank">Imprimer le reçu</a>
    </div>
<?php endif; ?>

<?php if ($peutCreer): ?>
<section class="carte mb-4" id="nouvelle" aria-labelledby="t-nouvelle">
    <div class="carte-tete"><h2 id="t-nouvelle"><i class="bi bi-journal-plus me-1" aria-hidden="true"></i>Nouvelle consultation</h2>
        <?php if ($ticket): ?><span class="ms-auto ticket-file"><?= e($ticket['code']) ?></span><?php endif; ?></div>
    <form method="post" class="carte-corps" id="f-consult" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="creer">
        <input type="hidden" name="patient_id" id="patient_id">
        <input type="hidden" name="ticket_id" value="<?= $ticketId ?: '' ?>">

        <div class="row g-4">
            <div class="col-lg-7">
                <h3 class="h6 fw-bold">1. Patient</h3>
                <div class="position-relative">
                    <label class="form-label" for="np-tel">Téléphone du patient <span class="text-secondary small">— la liste s'affiche dès le 3<sup>e</sup> chiffre</span></label>
                    <input class="form-control form-control-lg" id="np-tel" name="patient[telephone]" maxlength="30" inputmode="tel" autocomplete="off"
                           role="combobox" aria-expanded="false" aria-controls="tel-liste" aria-autocomplete="list" autofocus>
                    <div class="list-group position-absolute w-100 shadow-sm" id="tel-liste" role="listbox" style="z-index:20; max-height:320px; overflow:auto" hidden></div>
                </div>
                <div class="alert alert-info d-flex align-items-center gap-2 mt-2 mb-0 py-2" id="patient-choisi" hidden></div>
                <div class="row g-2 mt-1" id="fiche-patient">
                    <div class="col-md-4"><label class="form-label" for="np-nom">Nom *</label><input class="form-control" id="np-nom" name="patient[nom]" maxlength="100" value="<?= e($ticket['nom'] ?? '') ?>"></div>
                    <div class="col-md-4"><label class="form-label" for="np-prenom">Prénom</label><input class="form-control" id="np-prenom" name="patient[prenom]" maxlength="100"></div>
                    <div class="col-md-4"><label class="form-label" for="np-sexe">Sexe</label><select class="form-select" id="np-sexe" name="patient[sexe]"><option value="">—</option><option value="F">Féminin</option><option value="M">Masculin</option></select></div>
                    <div class="col-md-4"><label class="form-label" for="np-dn">Date de naissance</label><input class="form-control" type="date" id="np-dn" name="patient[date_naissance]" max="<?= date('Y-m-d') ?>"></div>
                    <div class="col-md-2"><label class="form-label" for="np-age">ou âge</label><input class="form-control" id="np-age" name="patient[age]" inputmode="numeric" maxlength="3"></div>
                    <div class="col-md-6"><label class="form-label" for="np-adr">Adresse / quartier</label><input class="form-control" id="np-adr" name="patient[adresse]" maxlength="255"></div>
                </div>
                <details class="mt-2" id="autre-recherche">
                    <summary class="small text-secondary">Pas de téléphone ? Rechercher par nom, n° de dossier ou d'assuré</summary>
                    <div data-recherche="patients" data-vide="Aucun patient trouvé : remplissez la fiche ci-dessus." id="recherche-patient" class="mt-2">
                        <label class="form-label visually-hidden" for="q-patient">Rechercher un patient</label>
                        <input class="form-control" id="q-patient" type="search" placeholder="Nom, n° de dossier ou d'assuré">
                    </div>
                </details>

                <h3 class="h6 fw-bold mt-4">2. Type de consultation</h3>
                <div class="tuiles" role="radiogroup" aria-label="Type de consultation">
                    <?php foreach ($actes as $i => $a): ?>
                        <label class="tuile<?= $i === 0 ? ' actif' : '' ?>">
                            <input type="radio" name="acte_id" value="<?= (int) $a['id'] ?>" class="visually-hidden" data-prix="<?= e($a['prix']) ?>" data-prix-assure="<?= e($a['prix_assure']) ?>" <?= $i === 0 ? 'checked' : '' ?>>
                            <strong><?= e($a['libelle']) ?></strong>
                            <span><?= e(money($a['prix'])) ?><?= $a['prix_assure'] != $a['prix'] ? ' · assuré ' . e(money($a['prix_assure'], false)) : '' ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div class="row g-2 mt-2">
                    <div class="col-md-6">
                        <label class="form-label" for="medecin_id">Médecin<?= param('clinique_medecin_obligatoire', '1') === '1' ? ' *' : '' ?></label>
                        <select class="form-select" id="medecin_id" name="medecin_id"><option value="">— Choisir —</option><?= options_medecins() ?></select>
                    </div>
                    <div class="col-md-6"><label class="form-label" for="motif">Motif de consultation</label><input class="form-control" id="motif" name="motif" maxlength="255"></div>
                </div>
            </div>

            <div class="col-lg-5">
                <h3 class="h6 fw-bold">3. Prise en charge</h3>
                <div class="row g-2">
                    <div class="col-8"><label class="form-label" for="partenaire_id">Assurance / tiers payant</label>
                        <select class="form-select" id="partenaire_id" name="partenaire_id"><option value="">Aucune (non assuré)</option><?= options_partenaires() ?></select></div>
                    <div class="col-4"><label class="form-label" for="taux">Taux %</label><input class="form-control" id="taux" name="taux_couverture" inputmode="decimal" data-taux-depuis="partenaire_id"></div>
                    <div class="col-6"><label class="form-label" for="nass">N° d'assuré</label><input class="form-control" id="nass" name="numero_assure" maxlength="50"></div>
                    <div class="col-6"><label class="form-label" for="struct">Employeur / structure</label><input class="form-control" id="struct" name="structure" maxlength="120"></div>
                </div>

                <h3 class="h6 fw-bold mt-4">4. Encaissement</h3>
                <div class="recap-paiement mb-3" aria-live="polite">
                    <div class="l"><span>Tarif</span><span id="r-tarif">0</span></div>
                    <div class="l"><span>Remise</span><span><input name="remise" id="remise" class="form-control form-control-sm d-inline-block text-end" style="width:110px" inputmode="numeric" value="0" aria-label="Remise"></span></div>
                    <div class="l" id="r-pec-z" hidden><span>Part assurance</span><span id="r-pec">0</span></div>
                    <div class="g"><span>Part patient</span><output id="r-part-patient">0</output></div>
                </div>
                <?= champs_paiement('c') ?>
                <button class="btn btn-primary btn-lg w-100 mt-3"><i class="bi bi-patch-check me-1" aria-hidden="true"></i>Encaisser et émettre le reçu certifié</button>
            </div>
        </div>
    </form>
</section>
<?php endif; ?>

<section class="carte" aria-labelledby="t-liste">
    <div class="carte-tete"><h2 id="t-liste">Consultations du <?= e(fmt_date($jour, false)) ?></h2><span class="ms-auto text-secondary small"><?= count($liste) ?> consultation(s)</span></div>
    <form class="filtres carte-corps border-bottom" method="get">
        <div><label class="form-label" for="f-jour">Date</label><input class="form-control" type="date" id="f-jour" name="jour" value="<?= e($jour) ?>"></div>
        <div><label class="form-label" for="f-statut">Statut</label><select class="form-select" id="f-statut" name="statut"><option value="">Tous</option>
            <?php foreach (['attente', 'en_cours', 'terminee', 'annulee'] as $s): ?><option value="<?= $s ?>" <?= $s === $statut ? 'selected' : '' ?>><?= e(libelle_statut_consultation($s)) ?></option><?php endforeach; ?></select></div>
        <div><label class="form-label" for="f-med">Médecin</label><select class="form-select" id="f-med" name="medecin"><option value="">Tous</option><?= str_replace(' selected', '', options_medecins(0)) ?></select></div>
        <div class="flex-grow-1"><label class="form-label" for="f-q">Patient / n°</label><input class="form-control" id="f-q" name="q" value="<?= e($q) ?>"></div>
        <button class="btn btn-outline-secondary"><i class="bi bi-funnel" aria-hidden="true"></i> Filtrer</button>
    </form>
    <?php if (!$liste): ?>
        <div class="vide"><i class="bi bi-journal-medical" aria-hidden="true"></i>Aucune consultation pour ces critères.</div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover">
            <thead><tr><th>Heure</th><th>N°</th><th>Patient</th><th>Consultation</th><th>Médecin</th><th>Assurance</th><th class="num">Facturé</th><th>Statut</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($liste as $c): ?>
                <tr>
                    <td class="num"><?= e(substr($c['created_at'], 11, 5)) ?></td>
                    <td class="mono"><?= e($c['numero']) ?></td>
                    <td><strong><?= e($c['patient']) ?></strong><br><small class="text-secondary mono"><?= e($c['patient_numero']) ?></small></td>
                    <td><?= e($c['acte']) ?></td>
                    <td><?= trim($c['medecin']) ? 'Dr ' . e($c['medecin']) : '—' ?></td>
                    <td><?= $c['partenaire'] ? '<span class="pastille pastille-info">' . e($c['partenaire']) . ' ' . e(fmt_taux($c['taux_couverture'])) . '</span>' : '—' ?></td>
                    <td class="num"><?= e(money($c['facture'])) ?></td>
                    <td>
                        <span class="pastille <?= ['attente' => 'pastille-attente', 'en_cours' => 'pastille-info', 'terminee' => 'pastille-ok', 'annulee' => 'pastille-ko'][$c['statut']] ?>"><?= e(libelle_statut_consultation($c['statut'])) ?></span>
                        <?php if ($c['a_encaisser'] > 0): ?><span class="pastille pastille-attente" title="Prestations prescrites à encaisser"><?= (int) $c['a_encaisser'] ?> à encaisser</span><?php endif; ?>
                    </td>
                    <td class="text-end"><a class="btn btn-sm btn-outline-primary" href="<?= e(url('clinique/consultation.php?id=' . (int) $c['id'])) ?>">Ouvrir</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php
$js = <<<'JS'
<script>
(() => {
    const f = document.getElementById('f-consult');
    if (!f) return;
    const fmt = window.fmtMontant;
    const pid = document.getElementById('patient_id'), choisi = document.getElementById('patient-choisi');
    const part = document.getElementById('partenaire_id'), taux = document.getElementById('taux');
    const tel = document.getElementById('np-tel'), liste = document.getElementById('tel-liste');
    const champ = (id) => document.getElementById(id);
    const fiche = ['np-nom', 'np-prenom', 'np-sexe', 'np-dn', 'np-age', 'np-adr'];
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    // Sélection d'un patient : la fiche est complétée et verrouillée (le dossier existant fait foi)
    function choisir(p) {
        pid.value = p.id;
        tel.value = p.telephone || tel.value;
        champ('np-nom').value = p.nom_seul ?? p.nom ?? '';
        champ('np-prenom').value = p.prenom || '';
        champ('np-sexe').value = p.sexe || '';
        champ('np-dn').value = p.date_naissance || '';
        champ('np-age').value = p.date_naissance ? '' : (p.age ?? '');
        champ('np-adr').value = p.adresse || '';
        fiche.forEach((id) => { champ(id).readOnly = true; champ(id).classList.add('bg-body-secondary'); });
        champ('np-sexe').disabled = true;
        fermerListe();
        choisi.hidden = false;
        choisi.innerHTML = `<i class="bi bi-person-check-fill" aria-hidden="true"></i><strong></strong><span class="small"></span><button type="button" class="btn btn-sm btn-link ms-auto">Autre patient</button>`;
        choisi.querySelector('strong').textContent = p.nom;
        choisi.querySelector('.small').textContent = [p.numero, p.age != null ? p.age + ' ans' : '', p.telephone].filter(Boolean).join(' · ');
        choisi.querySelector('button').onclick = liberer;
        if (p.partenaire_id) {
            part.value = p.partenaire_id; part.dispatchEvent(new Event('change'));
            if (p.taux != null) taux.value = p.taux;
            champ('nass').value = p.numero_assure || '';
            champ('struct').value = p.structure || '';
        } else {
            part.value = ''; taux.value = ''; champ('nass').value = ''; champ('struct').value = '';
        }
        champ('autre-recherche').open = false;
        calc();
        champ('medecin_id').focus();
    }
    function liberer() {
        pid.value = ''; choisi.hidden = true;
        fiche.forEach((id) => { champ(id).readOnly = false; champ(id).classList.remove('bg-body-secondary'); champ(id).value = ''; });
        champ('np-sexe').disabled = false;
        tel.value = ''; tel.focus();
    }
    // Recherche par téléphone dès le 3e chiffre
    let minuteur = null, resultats = [], actif = -1, requete = 0;
    function fermerListe() { liste.hidden = true; liste.innerHTML = ''; tel.setAttribute('aria-expanded', 'false'); actif = -1; }
    function rendreListe() {
        if (!resultats.length) {
            liste.innerHTML = '<div class="list-group-item small text-secondary">Aucun patient avec ce numéro : remplissez la fiche pour un nouveau patient.</div>';
        } else {
            liste.innerHTML = resultats.map((p, i) => `<button type="button" role="option" class="list-group-item list-group-item-action d-flex gap-2 align-items-center${i === actif ? ' active' : ''}" data-i="${i}" aria-selected="${i === actif}">
                <i class="bi bi-person" aria-hidden="true"></i>
                <span class="flex-grow-1"><strong>${esc(p.nom)}</strong><br><small>${esc([p.numero, p.age != null ? p.age + ' ans' : '', p.sexe === 'F' ? 'F' : p.sexe === 'M' ? 'M' : ''].filter(Boolean).join(' · '))}</small></span>
                <span class="mono">${esc(p.telephone)}</span>${p.partenaire ? `<span class="pastille pastille-info">${esc(p.partenaire)}</span>` : ''}</button>`).join('');
        }
        liste.hidden = false; tel.setAttribute('aria-expanded', 'true');
    }
    liste.addEventListener('mousedown', (e) => { const b = e.target.closest('[data-i]'); if (b) { e.preventDefault(); choisir(resultats[+b.dataset.i]); } });
    tel.addEventListener('input', () => {
        if (pid.value) { // le téléphone change : on revient à une saisie libre
            pid.value = ''; choisi.hidden = true;
            fiche.forEach((id) => { champ(id).readOnly = false; champ(id).classList.remove('bg-body-secondary'); });
            champ('np-sexe').disabled = false;
        }
        clearTimeout(minuteur);
        const chiffres = tel.value.replace(/\D/g, '');
        if (chiffres.length < 3) { fermerListe(); return; }
        minuteur = setTimeout(async () => {
            const n = ++requete;
            try {
                const r = await fetch(window.CLINIQUE.api + '?action=patients_tel&q=' + encodeURIComponent(chiffres), { headers: { 'X-Requested-With': 'fetch' } });
                const d = await r.json();
                if (n !== requete) return; // réponse obsolète
                resultats = d.resultats || []; actif = resultats.length ? 0 : -1;
                rendreListe();
            } catch (_) { fermerListe(); }
        }, 200);
    });
    tel.addEventListener('keydown', (e) => {
        if (liste.hidden || !resultats.length) return;
        if (e.key === 'ArrowDown') { e.preventDefault(); actif = (actif + 1) % resultats.length; rendreListe(); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); actif = (actif - 1 + resultats.length) % resultats.length; rendreListe(); }
        else if (e.key === 'Enter') { e.preventDefault(); if (actif >= 0) choisir(resultats[actif]); }
        else if (e.key === 'Escape') { fermerListe(); }
    });
    tel.addEventListener('blur', () => setTimeout(fermerListe, 150));
    // Recherche secondaire (nom, dossier, assuré) : même sélection
    champ('recherche-patient').addEventListener('choix', (e) => choisir(e.detail));
    document.querySelectorAll('.tuile input').forEach((r) => r.addEventListener('change', () => {
        document.querySelectorAll('.tuile').forEach((t) => t.classList.toggle('actif', t.contains(r) && r.checked));
        calc();
    }));
    function calc() {
        const a = f.querySelector('input[name="acte_id"]:checked');
        if (!a) return;
        const assure = !!part.value;
        const tarif = +(assure ? a.dataset.prixAssure : a.dataset.prix);
        const remise = Math.min(tarif, +(document.getElementById('remise').value.replace(/\D/g, '')) || 0);
        const net = tarif - remise;
        const pec = assure ? Math.round(net * (parseFloat(String(taux.value).replace(',', '.')) || 0) / 100) : 0;
        document.getElementById('r-tarif').textContent = fmt(tarif);
        document.getElementById('r-pec-z').hidden = !pec;
        document.getElementById('r-pec').textContent = '− ' + fmt(pec);
        document.getElementById('r-part-patient').textContent = fmt(net - pec);
    }
    ['change', 'input'].forEach((ev) => { part.addEventListener(ev, calc); taux.addEventListener(ev, calc); document.getElementById('remise').addEventListener(ev, calc); });
    f.addEventListener('submit', (e) => {
        if (!pid.value && !champ('np-nom').value.trim()) {
            e.preventDefault(); alert('Choisissez un patient dans la liste ou renseignez le nom du nouveau patient.'); (tel.value ? champ('np-nom') : tel).focus();
        }
        champ('np-sexe').disabled = false; // pour que la valeur soit transmise
    });
    calc();
})();
</script>
JS;
layout_fin(scripts_clinique() . $js);
