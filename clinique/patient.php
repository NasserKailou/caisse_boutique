<?php
/**
 * Clinique — dossier patient : identité, antécédents, historique des consultations,
 * examens et résultats, ordonnances, factures certifiées (toutes origines).
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.patients');
$db = getDB();
$id = (int) ($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    exiger_perm('clinique.dossier');
    traiter_post(function () use ($id, $u, $db) {
        if (($_POST['action'] ?? '') === 'info_supprimer') {
            $db->prepare('DELETE FROM patient_infos WHERE id = :i AND patient_id = :p')->execute([':i' => (int) $_POST['info_id'], ':p' => $id]);
            return 'Information supprimée.';
        }
        $type = in_array($_POST['type'] ?? '', ['antecedent', 'allergie', 'note'], true) ? $_POST['type'] : 'note';
        $lib  = trim((string) ($_POST['libelle'] ?? ''));
        if ($lib === '') throw new VenteException('Libellé obligatoire.');
        $db->prepare('INSERT INTO patient_infos (patient_id, type, libelle, valeur, created_by) VALUES (:p, :t, :l, :v, :u)')
           ->execute([':p' => $id, ':t' => $type, ':l' => mb_substr($lib, 0, 150), ':v' => texte_ou_null($_POST['valeur'] ?? null, 500), ':u' => $u['id']]);
        return 'Information ajoutée au dossier.';
    }, "clinique/patient.php?id=$id");
}

$p = charger_patient($id);
if (!$p) { flash('Patient introuvable.', 'danger'); rediriger('clinique/patients.php'); }
$st = $db->prepare("SELECT c.*, a.libelle AS acte, TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', COALESCE(m.nom, ''))) AS medecin
                    FROM consultations c JOIN actes a ON a.id = c.acte_id LEFT JOIN personnel m ON m.id = c.medecin_id
                    WHERE c.patient_id = :p ORDER BY c.id DESC");
$st->execute([':p' => $id]);
$consults = $st->fetchAll();
$st = $db->prepare("SELECT pr.*, c.numero AS consultation FROM prestations pr JOIN consultations c ON c.id = pr.consultation_id
                    WHERE c.patient_id = :p AND pr.type = 'examen' AND pr.statut <> 'annulee' ORDER BY pr.id DESC LIMIT 50");
$st->execute([':p' => $id]);
$examens = $st->fetchAll();
$st = $db->prepare('SELECT * FROM ordonnances WHERE patient_id = :p ORDER BY id DESC');
$st->execute([':p' => $id]);
$ordonnances = $st->fetchAll();
$st = $db->prepare('SELECT id, numero, type, module, source, total_ttc, part_patient, part_assureur, statut_dgi, created_at FROM ventes WHERE patient_id = :p ORDER BY id DESC LIMIT 100');
$st->execute([':p' => $id]);
$factures = $st->fetchAll();
$st = $db->prepare('SELECT * FROM patient_infos WHERE patient_id = :p ORDER BY type, id DESC');
$st->execute([':p' => $id]);
$infos = $st->fetchAll();
$voitMedical = peut('clinique.dossier') || peut('clinique.medical');

$actions = '';
if (peut('clinique.creer')) $actions .= '<a class="btn btn-primary" href="' . e(url('clinique/consultations.php')) . '#nouvelle"><i class="bi bi-journal-plus me-1" aria-hidden="true"></i>Nouvelle consultation</a> ';
if (peut('clinique.creer') || peut('clinique.dossier')) $actions .= '<a class="btn btn-outline-secondary" href="' . e(url('clinique/patients.php?edit=' . $id)) . '#fiche"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Modifier</a>';
layout_debut('Dossier ' . $p['numero'], 'clinique/patients.php', $actions);
?>
<?= bandeau_patient($p, $p['partenaire_nom'] ? '<div class="ms-auto"><span class="pastille pastille-info">' . e($p['partenaire_nom']) . ' · ' . e(fmt_taux($p['taux_couverture'] ?? $p['taux_partenaire'])) . '</span>'
    . ($p['numero_assure'] ? '<div class="small mono text-end mt-1">' . e($p['numero_assure']) . '</div>' : '') . '</div>' : '') ?>

<div class="row g-4">
    <div class="col-xl-8">
        <section class="carte mb-4" aria-labelledby="t-hist">
            <div class="carte-tete"><h2 id="t-hist">Historique des consultations</h2><span class="ms-auto text-secondary small"><?= count($consults) ?></span></div>
            <?php if (!$consults): ?><div class="vide">Aucune consultation.</div><?php else: ?>
            <div class="table-responsive"><table class="table table-hover">
                <thead><tr><th>Date</th><th>N°</th><th>Consultation</th><th>Médecin</th><?php if ($voitMedical): ?><th>Diagnostic</th><?php endif; ?><th>Statut</th></tr></thead>
                <tbody>
                <?php foreach ($consults as $c): ?>
                    <tr>
                        <td><?= e(fmt_date($c['created_at'])) ?></td>
                        <td class="mono"><a href="<?= e(url('clinique/consultation.php?id=' . (int) $c['id'])) ?>"><?= e($c['numero']) ?></a></td>
                        <td><?= e($c['acte']) ?></td>
                        <td><?= trim($c['medecin']) ? 'Dr ' . e($c['medecin']) : '—' ?></td>
                        <?php if ($voitMedical): ?><td><?= e($c['diagnostic'] ?? '—') ?></td><?php endif; ?>
                        <td><span class="pastille <?= ['attente' => 'pastille-attente', 'en_cours' => 'pastille-info', 'terminee' => 'pastille-ok', 'annulee' => 'pastille-ko'][$c['statut']] ?>"><?= e(libelle_statut_consultation($c['statut'])) ?></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
            <?php endif; ?>
        </section>

        <?php if ($voitMedical || peut('clinique.examens')): ?>
        <section class="carte mb-4" aria-labelledby="t-exam">
            <div class="carte-tete"><h2 id="t-exam">Examens et résultats</h2></div>
            <?php if (!$examens): ?><div class="vide">Aucun examen.</div><?php else: ?>
            <div class="table-responsive"><table class="table">
                <thead><tr><th>Date</th><th>Examen</th><th>Résultat</th><th>Statut</th></tr></thead>
                <tbody><?php foreach ($examens as $x): ?>
                    <tr><td><?= e(fmt_date($x['created_at'], false)) ?></td><td><?= e($x['libelle']) ?><br><small class="mono text-secondary"><?= e($x['consultation']) ?></small></td>
                        <td class="small"><?= nl2br(e($x['resultat'] ?? '')) ?: '—' ?></td><td><?= pastille_prestation($x) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="carte" aria-labelledby="t-fact">
            <div class="carte-tete"><h2 id="t-fact">Factures certifiées (clinique et pharmacie)</h2></div>
            <?php if (!$factures): ?><div class="vide">Aucune facture.</div><?php else: ?>
            <div class="table-responsive"><table class="table table-hover">
                <thead><tr><th>Date</th><th>Facture</th><th>Module</th><th class="num">Total</th><th class="num">Assurance</th><th class="num">Patient</th><th>DGI</th></tr></thead>
                <tbody><?php foreach ($factures as $f): ?>
                    <tr><td><?= e(fmt_date($f['created_at'])) ?></td><td><?= lien_facture($f, est_avoir($f['type']) ? 'link-danger mono' : 'link-dark mono') ?></td><td><?= pastille_module($f['module']) ?></td>
                        <td class="num"><?= est_avoir($f['type']) ? '−' : '' ?><?= e(money($f['total_ttc'], false)) ?></td><td class="num"><?= e(money($f['part_assureur'], false)) ?></td>
                        <td class="num"><?= e(money($f['part_patient'], false)) ?></td><td><?= pastille_dgi($f['statut_dgi']) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-xl-4">
        <section class="carte mb-4" aria-labelledby="t-id">
            <div class="carte-tete"><h2 id="t-id">Identité</h2></div>
            <dl class="info-grille carte-corps">
                <div><dt>Né(e) le</dt><dd><?= e(fmt_date($p['date_naissance'], false)) ?></dd></div>
                <div><dt>Situation</dt><dd><?= e($p['situation'] ?? '—') ?></dd></div>
                <div><dt>Adresse</dt><dd><?= e($p['adresse'] ?? '—') ?></dd></div>
                <div><dt>À prévenir</dt><dd><?= e($p['personne_contact'] ?? '—') ?></dd></div>
                <div><dt>Poids</dt><dd><?= $p['poids'] ? e($p['poids']) . ' kg' : '—' ?></dd></div>
                <div><dt>Employeur</dt><dd><?= e($p['structure'] ?? '—') ?></dd></div>
                <div><dt>Créé le</dt><dd><?= e(fmt_date($p['created_at'], false)) ?></dd></div>
            </dl>
        </section>

        <?php if ($voitMedical): ?>
        <section class="carte mb-4" aria-labelledby="t-ant">
            <div class="carte-tete"><h2 id="t-ant">Antécédents et notes</h2></div>
            <?php if ($infos): ?><ul class="list-group list-group-flush">
                <?php foreach ($infos as $i): ?>
                    <li class="list-group-item d-flex gap-2"><span class="pastille <?= $i['type'] === 'allergie' ? 'pastille-ko' : 'pastille-neutre' ?>"><?= e(ucfirst($i['type'])) ?></span>
                        <div class="flex-grow-1"><strong><?= e($i['libelle']) ?></strong><?= $i['valeur'] ? '<div class="small">' . e($i['valeur']) . '</div>' : '' ?></div>
                        <?php if (peut('clinique.dossier')): ?><form method="post" data-confirm="Supprimer cette information ?"><?= csrf_field() ?><input type="hidden" name="action" value="info_supprimer"><input type="hidden" name="info_id" value="<?= (int) $i['id'] ?>"><button class="btn btn-sm btn-link text-danger" aria-label="Supprimer"><i class="bi bi-x-lg" aria-hidden="true"></i></button></form><?php endif; ?>
                    </li>
                <?php endforeach; ?></ul>
            <?php else: ?><div class="carte-corps text-secondary">Aucun antécédent renseigné.</div><?php endif; ?>
            <?php if (peut('clinique.dossier')): ?>
            <form method="post" class="carte-corps border-top">
                <?= csrf_field() ?><input type="hidden" name="action" value="info">
                <div class="row g-2">
                    <div class="col-5"><label class="form-label" for="i-type">Type</label><select class="form-select" id="i-type" name="type"><option value="antecedent">Antécédent</option><option value="allergie">Allergie</option><option value="note">Note</option></select></div>
                    <div class="col-7"><label class="form-label" for="i-lib">Libellé</label><input class="form-control" id="i-lib" name="libelle" maxlength="150" required></div>
                    <div class="col-12"><label class="form-label" for="i-val">Détail</label><input class="form-control" id="i-val" name="valeur" maxlength="500"></div>
                </div>
                <button class="btn btn-outline-primary w-100 mt-2">Ajouter</button>
            </form>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <section class="carte" aria-labelledby="t-ord">
            <div class="carte-tete"><h2 id="t-ord">Ordonnances</h2></div>
            <?php if (!$ordonnances): ?><div class="carte-corps text-secondary">Aucune ordonnance.</div><?php else: ?>
            <ul class="list-group list-group-flush"><?php foreach ($ordonnances as $o): ?>
                <li class="list-group-item d-flex align-items-center gap-2"><span class="mono"><?= e($o['numero']) ?></span><span class="small text-secondary"><?= e(fmt_date($o['created_at'], false)) ?></span>
                    <a class="ms-auto btn btn-sm btn-outline-secondary" target="_blank" href="<?= e(url('clinique/document.php?type=ordonnance&id=' . (int) $o['id'])) ?>"><i class="bi bi-printer" aria-hidden="true"></i></a></li>
            <?php endforeach; ?></ul>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php layout_fin();
