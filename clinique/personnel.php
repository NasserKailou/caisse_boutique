<?php
/**
 * Clinique — personnel soignant (médecins, infirmiers, laborantins…) et lien
 * éventuel avec un compte de connexion (le médecin connecté retrouve ses patients).
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('admin');
$db = getDB();
const FONCTIONS = ['medecin' => 'Médecin', 'infirmier' => 'Infirmier(ère)', 'sage_femme' => 'Sage-femme', 'laborantin' => 'Laborantin',
                   'pharmacien' => 'Pharmacien', 'administratif' => 'Administratif', 'autre' => 'Autre'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'basculer') {
            $db->prepare('UPDATE personnel SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            return 'Statut modifié.';
        }
        $nom = trim((string) ($_POST['nom'] ?? ''));
        if ($nom === '') throw new VenteException('Le nom est obligatoire.');
        $fonction = $_POST['fonction'] ?? '';
        if (!isset(FONCTIONS[$fonction])) throw new VenteException('Fonction invalide.');
        $userId = (int) ($_POST['utilisateur_id'] ?? 0) ?: null;
        if ($userId) {
            $st = $db->prepare('SELECT COUNT(*) FROM personnel WHERE utilisateur_id = :u AND id <> :id');
            $st->execute([':u' => $userId, ':id' => $id]);
            if ($st->fetchColumn()) throw new VenteException('Ce compte est déjà lié à une autre fiche du personnel.');
        }
        $p = [':n' => mb_substr($nom, 0, 100), ':p' => texte_ou_null($_POST['prenom'] ?? null, 100), ':f' => $fonction,
              ':s' => texte_ou_null($_POST['specialite'] ?? null, 100), ':t' => texte_ou_null($_POST['telephone'] ?? null, 30),
              ':a' => texte_ou_null($_POST['adresse'] ?? null, 255), ':u' => $userId];
        if ($id) {
            $db->prepare('UPDATE personnel SET nom = :n, prenom = :p, fonction = :f, specialite = :s, telephone = :t, adresse = :a, utilisateur_id = :u WHERE id = :id')
               ->execute($p + [':id' => $id]);
        } else {
            $db->prepare('INSERT INTO personnel (nom, prenom, fonction, specialite, telephone, adresse, utilisateur_id) VALUES (:n, :p, :f, :s, :t, :a, :u)')->execute($p);
        }
        audit($id ? 'personnel_modifie' : 'personnel_cree', $nom);
        return 'Fiche enregistrée.';
    }, 'clinique/personnel.php');
}

$edit = null;
if (isset($_GET['id'])) {
    $st = $db->prepare('SELECT * FROM personnel WHERE id = :id');
    $st->execute([':id' => (int) $_GET['id']]);
    $edit = $st->fetch() ?: null;
}
$liste = $db->query("SELECT p.*, u.username, u.role, (SELECT COUNT(*) FROM consultations c WHERE c.medecin_id = p.id) AS consultations
                     FROM personnel p LEFT JOIN utilisateurs u ON u.id = p.utilisateur_id ORDER BY p.actif DESC, p.fonction, p.nom")->fetchAll();
$comptes = $db->query("SELECT id, username, prenom, nom, role FROM utilisateurs WHERE actif = 1 AND role <> 'admin' ORDER BY prenom")->fetchAll();

layout_debut('Personnel soignant', 'clinique/personnel.php');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier la fiche' : 'Nouveau membre du personnel' ?></h2></div>
        <div class="carte-corps">
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="nom">Nom</label><input class="form-control" id="nom" name="nom" maxlength="100" required value="<?= e($edit['nom'] ?? '') ?>"></div>
                <div class="col-6"><label class="form-label" for="prenom">Prénom</label><input class="form-control" id="prenom" name="prenom" maxlength="100" value="<?= e($edit['prenom'] ?? '') ?>"></div>
            </div>
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="fonction">Fonction</label><select class="form-select" id="fonction" name="fonction">
                    <?php foreach (FONCTIONS as $k => $l): ?><option value="<?= $k ?>" <?= ($edit['fonction'] ?? 'medecin') === $k ? 'selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
                <div class="col-6"><label class="form-label" for="spe">Spécialité</label><input class="form-control" id="spe" name="specialite" maxlength="100" value="<?= e($edit['specialite'] ?? '') ?>"></div>
            </div>
            <div class="mb-2"><label class="form-label" for="tel">Téléphone</label><input class="form-control" id="tel" name="telephone" maxlength="30" value="<?= e($edit['telephone'] ?? '') ?>"></div>
            <div class="mb-2"><label class="form-label" for="adr">Adresse</label><input class="form-control" id="adr" name="adresse" maxlength="255" value="<?= e($edit['adresse'] ?? '') ?>"></div>
            <div class="mb-3"><label class="form-label" for="cpt">Compte de connexion lié</label><select class="form-select" id="cpt" name="utilisateur_id"><option value="">— aucun —</option>
                <?php foreach ($comptes as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) ($edit['utilisateur_id'] ?? 0) === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['prenom'] . ' ' . $c['nom'] . ' (' . $c['username'] . ' · ' . role_libelle($c['role']) . ')') ?></option><?php endforeach; ?></select>
                <div class="form-text">Le médecin lié voit « Mes patients du jour » et est présélectionné dans les consultations.</div></div>
            <button class="btn btn-primary">Enregistrer</button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('clinique/personnel.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte"><div class="carte-tete"><h2>Personnel (<?= count($liste) ?>)</h2></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Nom</th><th>Fonction</th><th>Téléphone</th><th>Compte</th><th class="num">Consult.</th><th></th></tr></thead>
            <tbody><?php foreach ($liste as $p): ?>
                <tr class="<?= $p['actif'] ? '' : 'text-secondary' ?>">
                    <td><strong><?= e(nom_personnel($p)) ?></strong><?= $p['actif'] ? '' : ' <span class="pastille pastille-neutre">Inactif</span>' ?></td>
                    <td><?= e(FONCTIONS[$p['fonction']]) ?><?= $p['specialite'] ? '<div class="small text-secondary">' . e($p['specialite']) . '</div>' : '' ?></td>
                    <td><?= e($p['telephone'] ?? '') ?></td>
                    <td><?= $p['username'] ? '<code>' . e($p['username']) . '</code>' : '<span class="text-secondary">—</span>' ?></td>
                    <td class="num"><?= (int) $p['consultations'] ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= (int) $p['id'] ?>" aria-label="Modifier <?= e(nom_personnel($p)) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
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
