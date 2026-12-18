<?php
/**
 * Clients des factures A4 : fiche (raison sociale, NIF, RCCM, contacts, adresse), activation,
 * chiffre facturé et accès direct à une nouvelle facture.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/facturation.php';
exiger_perm('facturation.factures');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($db) {
        $id = (int) ($_POST['id'] ?? 0);
        if (($_POST['action'] ?? '') === 'basculer') {
            $db->prepare('UPDATE clients SET actif = 1 - actif WHERE id = :id')->execute([':id' => $id]);
            return 'Statut du client modifié.';
        }
        enregistrer_client($_POST, $id ?: null);
        audit($id ? 'client_modifie' : 'client_cree', (string) ($_POST['nom'] ?? ''));
        return 'Client enregistré.';
    }, 'facturation/clients.php');
}

$edit = isset($_GET['id']) ? client_facturation((int) $_GET['id']) : null;
$liste = $db->query("SELECT c.*, (SELECT COUNT(*) FROM ventes v WHERE v.client_id = c.id AND v.type IN ('FV','FT','EV','ET')) nb,
                            (SELECT COALESCE(SUM(CASE WHEN v.type IN ('FA','EA') THEN -(v.total_ttc + v.isb_montant) ELSE v.total_ttc + v.isb_montant END), 0)
                             FROM ventes v WHERE v.client_id = c.id) total,
                            (SELECT COALESCE(SUM(CASE WHEN v.type IN ('FA','EA') THEN -v.part_patient ELSE v.part_patient END), 0)
                             FROM ventes v WHERE v.client_id = c.id AND v.mode_paiement = 'credit') credit
                     FROM clients c ORDER BY c.actif DESC, c.nom")->fetchAll();
$champ = fn(string $k) => e($edit[$k] ?? '');

layout_debut('Clients — factures', 'facturation/clients.php');
?>
<div class="row g-4">
<div class="col-xl-4">
    <form method="post" class="carte" aria-labelledby="t-form">
        <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int) ($edit['id'] ?? 0) ?>">
        <div class="carte-tete"><h2 id="t-form"><?= $edit ? 'Modifier le client' : 'Nouveau client' ?></h2></div>
        <div class="carte-corps">
            <div class="mb-2"><label class="form-label" for="nom">Nom / raison sociale *</label><input class="form-control" id="nom" name="nom" maxlength="150" required value="<?= $champ('nom') ?>"></div>
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="nif">NIF</label><input class="form-control" id="nif" name="nif" maxlength="30" value="<?= $champ('nif') ?>"></div>
                <div class="col-6"><label class="form-label" for="rccm">RCCM</label><input class="form-control" id="rccm" name="rccm" maxlength="50" value="<?= $champ('rccm') ?>"></div>
            </div>
            <div class="mb-2"><label class="form-label" for="contact">Personne à contacter</label><input class="form-control" id="contact" name="contact" maxlength="100" value="<?= $champ('contact') ?>"></div>
            <div class="row g-2 mb-2">
                <div class="col-6"><label class="form-label" for="tel">Téléphone</label><input class="form-control" id="tel" name="telephone" maxlength="30" value="<?= $champ('telephone') ?>"></div>
                <div class="col-6"><label class="form-label" for="email">E-mail</label><input class="form-control" type="email" id="email" name="email" maxlength="100" value="<?= $champ('email') ?>"></div>
            </div>
            <div class="mb-3"><label class="form-label" for="adr">Adresse</label><input class="form-control" id="adr" name="adresse" maxlength="255" value="<?= $champ('adresse') ?>"></div>
            <p class="small text-secondary">Le NIF détermine le taux du précompte ISB : 2 % avec NIF, 5 % sans.</p>
            <button class="btn btn-primary">Enregistrer</button>
            <?php if ($edit): ?><a class="btn btn-link" href="<?= e(url('facturation/clients.php')) ?>">Annuler</a><?php endif; ?>
        </div>
    </form>
</div>
<div class="col-xl-8">
    <section class="carte"><div class="carte-tete"><h2>Clients (<?= count($liste) ?>)</h2></div>
    <div class="table-responsive"><table class="table align-middle mb-0">
        <thead><tr><th>Client</th><th>Contact</th><th class="num">Factures</th><th class="num">Facturé net</th><th class="num">À crédit</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody>
        <?php foreach ($liste as $c): ?>
            <tr class="<?= $c['actif'] ? '' : 'text-secondary' ?>">
                <td><strong><?= e($c['nom']) ?></strong><?= $c['actif'] ? '' : ' <span class="pastille pastille-neutre">Inactif</span>' ?>
                    <div class="small text-secondary"><?= $c['nif'] ? 'NIF ' . e($c['nif']) : 'Sans NIF' ?><?= $c['rccm'] ? ' · RCCM ' . e($c['rccm']) : '' ?></div></td>
                <td class="small"><?= e($c['contact']) ?><div><?= e($c['telephone']) ?></div><div><?= e($c['email']) ?></div></td>
                <td class="num"><?= (int) $c['nb'] ?></td>
                <td class="num"><?= money($c['total'], false) ?></td>
                <td class="num <?= (float) $c['credit'] > 0 ? 'text-danger fw-bold' : '' ?>"><?= money($c['credit'], false) ?></td>
                <td class="text-end text-nowrap">
                    <?php if ($c['actif']): ?><a class="btn btn-sm btn-outline-primary" href="<?= e(url('facturation/nouvelle.php?client=' . (int) $c['id'])) ?>" title="Nouvelle facture"><i class="bi bi-file-earmark-plus" aria-hidden="true"></i><span class="visually-hidden">Facturer <?= e($c['nom']) ?></span></a><?php endif; ?>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(url('facturation/index.php?client=' . (int) $c['id'] . '&du=2000-01-01')) ?>" title="Factures du client"><i class="bi bi-list-ul" aria-hidden="true"></i><span class="visually-hidden">Factures de <?= e($c['nom']) ?></span></a>
                    <a class="btn btn-sm btn-outline-secondary" href="<?= e(url('facturation/clients.php?id=' . (int) $c['id'])) ?>">Modifier</a>
                    <?= form_post('', 'class="d-inline"') ?><input type="hidden" name="id" value="<?= (int) $c['id'] ?>"><input type="hidden" name="action" value="basculer">
                        <button class="btn btn-sm btn-outline-<?= $c['actif'] ? 'danger' : 'success' ?>"><?= $c['actif'] ? 'Désactiver' : 'Activer' ?></button></form>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$liste): ?><tr><td colspan="6" class="text-center text-secondary py-4">Aucun client enregistré.</td></tr><?php endif; ?>
        </tbody>
    </table></div></section>
</div>
</div>
<?php layout_fin();
