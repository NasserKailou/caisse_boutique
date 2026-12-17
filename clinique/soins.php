<?php
/**
 * Clinique — salle de soins : soins PAYÉS à réaliser, validation de la réalisation.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.soins');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($u, $db) {
        $pid = (int) ($_POST['prestation_id'] ?? 0);
        $st = $db->prepare("UPDATE prestations SET realise = 1, realise_par = :u, realise_at = NOW(), observation = COALESCE(:o, observation)
                            WHERE id = :id AND type = 'soin' AND statut = 'facturee' AND realise = 0");
        $st->execute([':u' => $u['id'], ':o' => texte_ou_null($_POST['observation'] ?? null, 500), ':id' => $pid]);
        if (!$st->rowCount()) throw new VenteException('Soin introuvable, non encaissé ou déjà réalisé.');
        audit('soin_realise', "Prestation #$pid");
        return 'Soin marqué comme réalisé.';
    }, 'clinique/soins.php');
}

$aFaire = $db->query("SELECT pr.*, c.numero AS consultation, c.id AS cid, v.numero AS facture,
                             TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient, p.allergies
                      FROM prestations pr JOIN consultations c ON c.id = pr.consultation_id JOIN patients p ON p.id = c.patient_id
                      LEFT JOIN ventes v ON v.id = pr.vente_id
                      WHERE pr.type = 'soin' AND pr.statut = 'facturee' AND pr.realise = 0 ORDER BY pr.id")->fetchAll();
$faits = $db->query("SELECT pr.*, c.numero AS consultation, c.id AS cid, TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient,
                            CONCAT(u.prenom, ' ', u.nom) AS par
                     FROM prestations pr JOIN consultations c ON c.id = pr.consultation_id JOIN patients p ON p.id = c.patient_id
                     LEFT JOIN utilisateurs u ON u.id = pr.realise_par
                     WHERE pr.type = 'soin' AND pr.realise = 1 AND DATE(pr.realise_at) = CURDATE() ORDER BY pr.realise_at DESC")->fetchAll();

layout_debut('Salle de soins', 'clinique/soins.php');
?>
<section class="carte mb-4" aria-labelledby="t-afaire">
    <div class="carte-tete"><h2 id="t-afaire">Soins à réaliser</h2><span class="ms-auto badge text-bg-warning"><?= count($aFaire) ?></span></div>
    <?php if (!$aFaire): ?><div class="vide"><i class="bi bi-bandaid" aria-hidden="true"></i>Aucun soin en attente.</div><?php else: ?>
    <div class="table-responsive"><table class="table align-middle">
        <thead><tr><th>Patient</th><th>Soin</th><th class="num">Qté</th><th>Consultation</th><th>Observation</th><th></th></tr></thead>
        <tbody><?php foreach ($aFaire as $s): ?>
            <tr>
                <td><strong><?= e($s['patient']) ?></strong><?= $s['allergies'] ? '<br><span class="pastille pastille-ko">Allergie : ' . e($s['allergies']) . '</span>' : '' ?></td>
                <td><?= e($s['libelle']) ?></td><td class="num"><?= (int) $s['quantite'] ?></td>
                <td class="small"><a href="<?= e(url('clinique/consultation.php?id=' . (int) $s['cid'])) ?>"><?= e($s['consultation']) ?></a><br><span class="text-secondary"><?= e($s['facture']) ?></span></td>
                <td colspan="2">
                    <form method="post" class="d-flex gap-2">
                        <?= csrf_field() ?><input type="hidden" name="prestation_id" value="<?= (int) $s['id'] ?>">
                        <label class="visually-hidden" for="o<?= (int) $s['id'] ?>">Observation</label>
                        <input class="form-control form-control-sm" id="o<?= (int) $s['id'] ?>" name="observation" maxlength="500" placeholder="Observation (facultatif)" value="<?= e($s['observation']) ?>">
                        <button class="btn btn-sm btn-primary text-nowrap"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Réalisé</button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?></tbody>
    </table></div>
    <?php endif; ?>
</section>

<section class="carte" aria-labelledby="t-faits">
    <div class="carte-tete"><h2 id="t-faits">Réalisés aujourd'hui</h2></div>
    <?php if (!$faits): ?><div class="vide py-4">Aucun soin réalisé aujourd'hui.</div><?php else: ?>
    <table class="table"><tbody><?php foreach ($faits as $s): ?>
        <tr><td class="num"><?= e(substr($s['realise_at'], 11, 5)) ?></td><td><strong><?= e($s['patient']) ?></strong></td><td><?= e($s['libelle']) ?> × <?= (int) $s['quantite'] ?></td><td class="small text-secondary"><?= e($s['observation'] ?? '') ?></td><td class="small"><?= e($s['par']) ?></td></tr>
    <?php endforeach; ?></tbody></table>
    <?php endif; ?>
</section>
<?php layout_fin();
