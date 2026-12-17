<?php
/**
 * Files d'attente : services (lettre du ticket, couleur, ordre, module) et
 * statistiques du jour. Les tickets se numérotent à partir de 1 chaque jour.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/file_attente.php';
exiger_perm('admin');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        $action = $_POST['action'] ?? '';
        if ($action === 'basculer') {
            $db->prepare('UPDATE files_services SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            return 'Statut du service modifié.';
        }
        if ($action === 'vider') {
            $n = $db->exec("UPDATE files_tickets SET statut = 'annule', termine_at = NOW() WHERE jour = CURDATE() AND statut IN ('attente', 'appele')");
            audit('file_vider', "$n ticket(s) annulé(s)");
            return "$n ticket(s) du jour annulé(s).";
        }
        $nom = trim((string) ($_POST['nom'] ?? ''));
        $pref = strtoupper(trim((string) ($_POST['prefixe'] ?? '')));
        if ($nom === '') throw new FileException('Le nom du service est obligatoire.');
        if (!preg_match('/^[A-Z]{1,3}$/', $pref)) throw new FileException('La lettre du ticket : 1 à 3 lettres majuscules.');
        $module = array_key_exists($_POST['module'] ?? '', MODULES) ? $_POST['module'] : 'clinique';
        $coul = preg_match('/^#[0-9a-fA-F]{6}$/', (string) ($_POST['couleur'] ?? '')) ? $_POST['couleur'] : '#047857';
        $p = [':n' => mb_substr($nom, 0, 80), ':p' => $pref, ':m' => $module, ':c' => $coul, ':o' => (int) ($_POST['ordre'] ?? 0)];
        try {
            if ($id) {
                $db->prepare('UPDATE files_services SET nom = :n, prefixe = :p, module = :m, couleur = :c, ordre = :o WHERE id = :id')->execute($p + [':id' => $id]);
            } else {
                $db->prepare('INSERT INTO files_services (nom, prefixe, module, couleur, ordre) VALUES (:n, :p, :m, :c, :o)')->execute($p);
            }
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') throw new FileException("La lettre « $pref » est déjà utilisée par un autre service.");
            throw $e;
        }
        audit('file_service', "$pref — $nom");
        return 'Service enregistré.';
    }, 'admin/files.php');
}

$edit = null;
if (isset($_GET['id'])) {
    $st = $db->prepare('SELECT * FROM files_services WHERE id = :id');
    $st->execute([':id' => (int) $_GET['id']]);
    $edit = $st->fetch() ?: null;
}
$services = $db->query("SELECT s.*, COUNT(t.id) AS emis, SUM(t.statut = 'attente') AS attente, SUM(t.statut = 'termine') AS servis, SUM(t.statut = 'absent') AS absents,
                               ROUND(AVG(CASE WHEN t.appele_at IS NOT NULL THEN TIMESTAMPDIFF(SECOND, t.created_at, t.appele_at) END) / 60, 1) AS attente_moy
                        FROM files_services s LEFT JOIN files_tickets t ON t.service_id = s.id AND t.jour = CURDATE()
                        GROUP BY s.id ORDER BY s.ordre, s.nom")->fetchAll();
$enCours = array_sum(array_map(fn($s) => (int) $s['attente'], $services));

layout_debut('Files d\'attente', 'files',
    '<a class="btn btn-outline-secondary" target="_blank" href="' . e(url('file/borne.php')) . '"><i class="bi bi-ticket-perforated me-1" aria-hidden="true"></i>Borne</a>'
    . '<a class="btn btn-outline-secondary" target="_blank" href="' . e(url('file/ecran.php')) . '"><i class="bi bi-tv me-1" aria-hidden="true"></i>Écran d\'appel</a>');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier le service' : 'Nouveau service' ?></h2></div>
        <div class="carte-corps">
            <div class="mb-2"><label class="form-label" for="nom">Nom affiché</label><input class="form-control" id="nom" name="nom" maxlength="80" required value="<?= e($edit['nom'] ?? '') ?>" placeholder="Laboratoire, Caisse…"></div>
            <div class="row g-2 mb-2">
                <div class="col-4"><label class="form-label" for="pref">Lettre</label><input class="form-control text-uppercase mono" id="pref" name="prefixe" maxlength="3" required value="<?= e($edit['prefixe'] ?? '') ?>"></div>
                <div class="col-8"><label class="form-label" for="mod">Activité</label><select class="form-select" id="mod" name="module">
                    <?php foreach (MODULES as $m => [$lib]): ?><option value="<?= $m ?>" <?= ($edit['module'] ?? 'clinique') === $m ? 'selected' : '' ?>><?= e($lib) ?></option><?php endforeach; ?></select></div>
            </div>
            <div class="row g-2 mb-3">
                <div class="col-6"><label class="form-label" for="coul">Couleur</label><input type="color" class="form-control form-control-color w-100" id="coul" name="couleur" value="<?= e($edit['couleur'] ?? '#047857') ?>"></div>
                <div class="col-6"><label class="form-label" for="ordre">Ordre</label><input class="form-control" type="number" id="ordre" name="ordre" value="<?= (int) ($edit['ordre'] ?? 0) ?>"></div>
            </div>
            <button class="btn btn-primary">Enregistrer</button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('admin/files.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte">
        <div class="carte-tete"><h2>Services et activité du jour</h2>
            <?php if ($enCours): ?>
            <form method="post" class="ms-auto" data-confirm="Annuler les <?= $enCours ?> ticket(s) encore en attente aujourd'hui ?"><?= csrf_field() ?><input type="hidden" name="action" value="vider">
                <button class="btn btn-sm btn-outline-danger">Vider la file du jour</button></form>
            <?php endif; ?></div>
        <div class="table-responsive"><table class="table align-middle mb-0">
            <thead><tr><th>Service</th><th>Activité</th><th class="num">Émis</th><th class="num">En attente</th><th class="num">Servis</th><th class="num">Absents</th><th class="num">Attente moy.</th><th></th></tr></thead>
            <tbody><?php foreach ($services as $s): ?>
                <tr class="<?= $s['actif'] ? '' : 'text-secondary' ?>">
                    <td><span class="ticket-file" style="background:<?= e($s['couleur']) ?>"><?= e($s['prefixe']) ?></span> <strong><?= e($s['nom']) ?></strong><?= $s['actif'] ? '' : ' <span class="pastille pastille-neutre">Inactif</span>' ?></td>
                    <td><?= pastille_module($s['module']) ?></td>
                    <td class="num"><?= (int) $s['emis'] ?></td><td class="num fw-semibold"><?= (int) $s['attente'] ?></td><td class="num"><?= (int) $s['servis'] ?></td>
                    <td class="num"><?= (int) $s['absents'] ?></td><td class="num"><?= $s['attente_moy'] !== null ? e($s['attente_moy']) . ' min' : '—' ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="?id=<?= (int) $s['id'] ?>" aria-label="Modifier <?= e($s['nom']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                        <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="basculer"><input type="hidden" name="id" value="<?= (int) $s['id'] ?>">
                            <button class="btn btn-sm <?= $s['actif'] ? 'btn-outline-danger' : 'btn-outline-success' ?>"><?= $s['actif'] ? 'Désactiver' : 'Activer' ?></button></form>
                    </td>
                </tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </section>
</div>
</div>
<?php layout_fin();
