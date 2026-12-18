<?php
/**
 * Partenaires de tiers payant (assurances, mutuelles, entreprises, État, ONG) :
 * taux de prise en charge par défaut, coordonnées, volume pris en charge.
 * Le taux s'applique aux factures de la clinique et de la pharmacie des patients affiliés.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
exiger_perm('admin');
$db = getDB();
const TYPES_PARTENAIRE = ['assurance' => 'Assurance', 'mutuelle' => 'Mutuelle', 'entreprise' => 'Entreprise', 'etat' => 'État / organisme public', 'ong' => 'ONG'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'basculer') {
            $db->prepare('UPDATE partenaires SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            return 'Statut du partenaire modifié.';
        }
        $nom = trim((string) ($_POST['nom'] ?? ''));
        if ($nom === '') throw new VenteException('Le nom est obligatoire.');
        $type = array_key_exists($_POST['type'] ?? '', TYPES_PARTENAIRE) ? $_POST['type'] : 'assurance';
        $taux = (float) str_replace(',', '.', (string) ($_POST['taux_couverture'] ?? '0'));
        if ($taux < 0 || $taux > 100) throw new VenteException('Le taux de prise en charge doit être compris entre 0 et 100 %.');
        $p = [':n' => mb_substr($nom, 0, 150), ':ty' => $type, ':tx' => $taux, ':t' => texte_ou_null($_POST['telephone'] ?? null, 30),
              ':a' => texte_ou_null($_POST['adresse'] ?? null, 255), ':nif' => texte_ou_null($_POST['nif'] ?? null, 30)];
        try {
            if ($id) {
                $db->prepare('UPDATE partenaires SET nom = :n, type = :ty, taux_couverture = :tx, telephone = :t, adresse = :a, nif = :nif WHERE id = :id')
                   ->execute($p + [':id' => $id]);
            } else {
                $db->prepare('INSERT INTO partenaires (nom, type, taux_couverture, telephone, adresse, nif) VALUES (:n, :ty, :tx, :t, :a, :nif)')->execute($p);
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') throw new VenteException('Un partenaire porte déjà ce nom.');
            throw $e;
        }
        audit($id ? 'partenaire_modifie' : 'partenaire_cree', "$nom ($taux %)");
        return 'Partenaire enregistré. Le taux s\'applique aux prochaines factures (les factures émises ne changent pas).';
    }, 'admin/partenaires.php');
}

$edit = null;
if (isset($_GET['id'])) {
    $st = $db->prepare('SELECT * FROM partenaires WHERE id = :id');
    $st->execute([':id' => (int) $_GET['id']]);
    $edit = $st->fetch() ?: null;
}
$liste = $db->query("SELECT pa.*, (SELECT COUNT(*) FROM patients p WHERE p.partenaire_id = pa.id) AS patients,
                            (SELECT COALESCE(SUM(CASE WHEN v.type IN ('FA','EA') THEN -v.part_assureur ELSE v.part_assureur END), 0) FROM ventes v
                             WHERE v.partenaire_id = pa.id AND v.created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS mois
                     FROM partenaires pa ORDER BY pa.actif DESC, pa.nom")->fetchAll();

layout_debut('Partenaires — tiers payant', 'partenaires');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier le partenaire' : 'Nouveau partenaire' ?></h2></div>
        <div class="carte-corps">
            <div class="mb-2"><label class="form-label" for="nom">Nom</label><input class="form-control" id="nom" name="nom" maxlength="150" required value="<?= e($edit['nom'] ?? '') ?>"></div>
            <div class="row g-2 mb-2">
                <div class="col-7"><label class="form-label" for="type">Type</label><select class="form-select" id="type" name="type">
                    <?php foreach (TYPES_PARTENAIRE as $k => $l): ?><option value="<?= $k ?>" <?= ($edit['type'] ?? 'assurance') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div class="col-5"><label class="form-label" for="tx">Prise en charge (%)</label><input class="form-control" id="tx" name="taux_couverture" type="number" min="0" max="100" step="0.01" required value="<?= e($edit['taux_couverture'] ?? '80') ?>"></div>
            </div>
            <div class="mb-2"><label class="form-label" for="tel">Téléphone</label><input class="form-control" id="tel" name="telephone" maxlength="30" value="<?= e($edit['telephone'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="adr">Adresse</label><input class="form-control" id="adr" name="adresse" maxlength="255" value="<?= e($edit['adresse'] ?? '') ?>"></div>
            <div class="mb-3"><label class="form-label" for="nif">NIF</label><input class="form-control" id="nif" name="nif" maxlength="30" value="<?= e($edit['nif'] ?? '') ?>"></div>
            <button class="btn btn-primary">Enregistrer</button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('admin/partenaires.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte"><div class="carte-tete"><h2>Partenaires (<?= count($liste) ?>)</h2>
        <a class="btn btn-sm btn-outline-secondary ms-auto" href="<?= e(url('clinique/rapports.php')) ?>"><i class="bi bi-file-earmark-bar-graph me-1" aria-hidden="true"></i>Relevés</a></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Partenaire</th><th>Type</th><th class="num">Taux</th><th class="num">Patients</th><th class="num">Pris en charge (mois)</th><th></th></tr></thead>
            <tbody><?php foreach ($liste as $p): ?>
                <tr class="<?= $p['actif'] ? '' : 'text-secondary' ?>">
                    <td><strong><?= e($p['nom']) ?></strong><?= $p['actif'] ? '' : ' <span class="pastille pastille-neutre">Inactif</span>' ?>
                        <div class="small text-secondary"><?= e(trim(($p['telephone'] ?? '') . ' · NIF ' . ($p['nif'] ?? '—'), ' ·')) ?></div></td>
                    <td><?= e(TYPES_PARTENAIRE[$p['type']] ?? $p['type']) ?></td>
                    <td class="num fw-semibold"><?= e(fmt_taux($p['taux_couverture'])) ?></td>
                    <td class="num"><?= (int) $p['patients'] ?></td>
                    <td class="num"><?= money($p['mois'], false) ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= (int) $p['id'] ?>" aria-label="Modifier <?= e($p['nom']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="basculer"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                            <button class="btn btn-sm <?= $p['actif'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"><?= $p['actif'] ? 'Désactiver' : 'Réactiver' ?></button></form>
                    </td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </section>
</div>
</div>
<?php layout_fin();
