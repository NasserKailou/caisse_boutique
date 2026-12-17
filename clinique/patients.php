<?php
/**
 * Clinique — patients : recherche, création et modification des fiches.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.patients');
$db = getDB();
$peutModifier = peut('clinique.creer') || peut('clinique.dossier');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$peutModifier) exiger_perm('clinique.creer');
    $id = (int) ($_POST['id'] ?? 0) ?: null;
    $nouveau = null;
    traiter_post(function () use ($u, $id, &$nouveau) {
        $nouveau = enregistrer_patient($_POST, $u['id'], $id);
        return $id ? 'Fiche patient mise à jour.' : 'Patient enregistré.';
    }, 'clinique/patients.php' . ($id ? '?edit=' . $id : ''));
}

$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$parPage = 25;
$where = 'p.actif = 1';
$par = [];
if ($q !== '') {
    $where .= " AND (p.nom LIKE :q OR p.prenom LIKE :q2 OR p.telephone LIKE :t OR p.numero = :n OR p.numero_assure = :n2)";
    $par = [':q' => "%$q%", ':q2' => "%$q%", ':t' => "%$q%", ':n' => strtoupper($q), ':n2' => $q];
}
$st = $db->prepare("SELECT COUNT(*) FROM patients p WHERE $where");
$st->execute($par);
$total = (int) $st->fetchColumn();
$st = $db->prepare("SELECT p.*, pa.nom AS partenaire,
                           (SELECT COUNT(*) FROM consultations c WHERE c.patient_id = p.id) AS nb_consult,
                           (SELECT MAX(c.created_at) FROM consultations c WHERE c.patient_id = p.id) AS derniere
                    FROM patients p LEFT JOIN partenaires pa ON pa.id = p.partenaire_id
                    WHERE $where ORDER BY p.id DESC LIMIT $parPage OFFSET " . (($page - 1) * $parPage));
$st->execute($par);
$patients = $st->fetchAll();

$edit = null;
if (!empty($_GET['edit'])) $edit = charger_patient((int) $_GET['edit']);
$f = $edit ?? [];
$v = fn($k) => e($f[$k] ?? '');

layout_debut('Patients', 'clinique/patients.php',
    $peutModifier ? '<a class="btn btn-primary" href="?nouveau=1#fiche"><i class="bi bi-person-plus me-1" aria-hidden="true"></i>Nouveau patient</a>' : '');
?>
<?php if ($peutModifier && ($edit || !empty($_GET['nouveau']))): ?>
<form method="post" class="carte mb-4" id="fiche" aria-labelledby="t-fiche">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
    <div class="carte-tete"><h2 id="t-fiche"><?= $edit ? 'Fiche ' . e($edit['numero']) : 'Nouveau patient' ?></h2>
        <a class="ms-auto btn btn-sm btn-outline-secondary" href="<?= e(url('clinique/patients.php')) ?>">Fermer</a></div>
    <div class="carte-corps">
        <div class="row g-3">
            <div class="col-md-3"><label class="form-label" for="nom">Nom *</label><input class="form-control" id="nom" name="nom" required maxlength="100" value="<?= $v('nom') ?>"></div>
            <div class="col-md-3"><label class="form-label" for="prenom">Prénom</label><input class="form-control" id="prenom" name="prenom" maxlength="100" value="<?= $v('prenom') ?>"></div>
            <div class="col-md-2"><label class="form-label" for="sexe">Sexe</label><select class="form-select" id="sexe" name="sexe"><option value="">—</option>
                <option value="F" <?= ($f['sexe'] ?? '') === 'F' ? 'selected' : '' ?>>Féminin</option><option value="M" <?= ($f['sexe'] ?? '') === 'M' ? 'selected' : '' ?>>Masculin</option></select></div>
            <div class="col-md-2"><label class="form-label" for="dn">Date de naissance</label><input class="form-control" type="date" id="dn" name="date_naissance" max="<?= date('Y-m-d') ?>" value="<?= $v('date_naissance') ?>"></div>
            <div class="col-md-2"><label class="form-label" for="age">ou âge</label><input class="form-control" id="age" name="age" inputmode="numeric" value="<?= $f && !$f['date_naissance'] ? e(age_patient($f)) : '' ?>"></div>
            <div class="col-md-3"><label class="form-label" for="tel">Téléphone</label><input class="form-control" id="tel" name="telephone" maxlength="30" value="<?= $v('telephone') ?>"></div>
            <div class="col-md-5"><label class="form-label" for="adr">Adresse / quartier</label><input class="form-control" id="adr" name="adresse" maxlength="255" value="<?= $v('adresse') ?>"></div>
            <div class="col-md-2"><label class="form-label" for="sit">Situation</label><select class="form-select" id="sit" name="situation"><option value="">—</option>
                <?php foreach (['celibataire' => 'Célibataire', 'marie' => 'Marié(e)', 'divorce' => 'Divorcé(e)', 'veuf' => 'Veuf / veuve'] as $k => $l): ?><option value="<?= $k ?>" <?= ($f['situation'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><label class="form-label" for="nif">NIF</label><input class="form-control" id="nif" name="nif" maxlength="30" value="<?= $v('nif') ?>"></div>
            <div class="col-md-2"><label class="form-label" for="gs">Groupe sanguin</label><select class="form-select" id="gs" name="groupe_sanguin"><option value="">—</option>
                <?php foreach (['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'] as $g): ?><option <?= ($f['groupe_sanguin'] ?? '') === $g ? 'selected' : '' ?>><?= $g ?></option><?php endforeach; ?></select></div>
            <div class="col-md-2"><label class="form-label" for="poids">Poids (kg)</label><input class="form-control" id="poids" name="poids" inputmode="decimal" value="<?= $v('poids') ?>"></div>
            <div class="col-md-4"><label class="form-label" for="all">Allergies</label><input class="form-control" id="all" name="allergies" maxlength="255" value="<?= $v('allergies') ?>"></div>
            <div class="col-md-4"><label class="form-label" for="contact">Personne à prévenir</label><input class="form-control" id="contact" name="personne_contact" maxlength="150" value="<?= $v('personne_contact') ?>"></div>
            <div class="col-12"><hr class="my-1"><span class="form-label">Assurance habituelle</span></div>
            <div class="col-md-4"><label class="form-label" for="part">Assurance / tiers payant</label><select class="form-select" id="part" name="partenaire_id"><option value="">Aucune</option><?= options_partenaires((int) ($f['partenaire_id'] ?? 0)) ?></select></div>
            <div class="col-md-2"><label class="form-label" for="taux">Taux propre %</label><input class="form-control" id="taux" name="taux_couverture" inputmode="decimal" value="<?= $v('taux_couverture') ?>" data-taux-depuis="part"></div>
            <div class="col-md-3"><label class="form-label" for="nass">N° d'assuré</label><input class="form-control" id="nass" name="numero_assure" maxlength="50" value="<?= $v('numero_assure') ?>"></div>
            <div class="col-md-3"><label class="form-label" for="str">Employeur / structure</label><input class="form-control" id="str" name="structure" maxlength="120" value="<?= $v('structure') ?>"></div>
        </div>
        <button class="btn btn-primary mt-3"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button>
    </div>
</form>
<?php endif; ?>

<section class="carte" aria-labelledby="t-liste">
    <div class="carte-tete"><h2 id="t-liste">Patients</h2><span class="ms-auto text-secondary small"><?= $total ?> patient(s)</span></div>
    <form class="filtres carte-corps border-bottom" method="get">
        <div class="flex-grow-1"><label class="form-label" for="q">Nom, téléphone, n° de dossier ou d'assuré</label><input class="form-control" id="q" name="q" value="<?= e($q) ?>" type="search"></div>
        <button class="btn btn-outline-secondary"><i class="bi bi-search" aria-hidden="true"></i> Rechercher</button>
    </form>
    <?php if (!$patients): ?><div class="vide"><i class="bi bi-people" aria-hidden="true"></i>Aucun patient.</div><?php else: ?>
    <div class="table-responsive"><table class="table table-hover">
        <thead><tr><th>Dossier</th><th>Patient</th><th>Âge</th><th>Téléphone</th><th>Assurance</th><th class="num">Consult.</th><th>Dernière visite</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($patients as $p): ?>
            <tr>
                <td class="mono"><?= e($p['numero']) ?></td>
                <td><a class="fw-semibold text-decoration-none" href="<?= e(url('clinique/patient.php?id=' . (int) $p['id'])) ?>"><?= e(nom_patient($p)) ?></a> <?= $p['sexe'] ? '<small class="text-secondary">' . e($p['sexe']) . '</small>' : '' ?></td>
                <td><?= ($a = age_patient($p)) !== null ? $a . ' ans' : '—' ?></td>
                <td><?= e($p['telephone']) ?></td>
                <td><?= $p['partenaire'] ? '<span class="pastille pastille-info">' . e($p['partenaire']) . '</span>' : '—' ?></td>
                <td class="num"><?= (int) $p['nb_consult'] ?></td>
                <td><?= e(fmt_date($p['derniere'], false)) ?></td>
                <td class="text-end text-nowrap">
                    <a class="btn btn-sm btn-outline-primary" href="<?= e(url('clinique/patient.php?id=' . (int) $p['id'])) ?>">Dossier</a>
                    <?php if ($peutModifier): ?><a class="btn btn-sm btn-outline-secondary" href="?edit=<?= (int) $p['id'] ?>#fiche" aria-label="Modifier <?= e(nom_patient($p)) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="carte-corps"><?= pagination($total, $page, $parPage, ['q' => $q]) ?></div>
    <?php endif; ?>
</section>
<?php layout_fin(scripts_clinique());
