<?php
/**
 * Clinique — documents médicaux imprimables au format A5 :
 *   ?type=ordonnance&id=<ordonnance>   ordonnance médicale
 *   ?type=resultats&id=<consultation>  compte rendu des examens
 * Ces documents ne sont pas des factures : les reçus certifiés se trouvent sur caisse/ticket.php.
 */
require_once __DIR__ . '/_commun.php';
$u = exiger_perm('clinique.consultations', 'caisse.pharmacie');

$type = $_GET['type'] ?? '';
$id   = (int) ($_GET['id'] ?? 0);
if ($type === 'ordonnance') {
    $doc = charger_ordonnance($id);
    $titre = 'Ordonnance';
} elseif ($type === 'resultats') {
    $doc = charger_consultation($id);
    if ($doc) $doc['examens'] = array_values(array_filter($doc['prestations'], fn($p) => $p['type'] === 'examen' && $p['statut'] === 'facturee'));
    $titre = 'Compte rendu d\'examens';
} else {
    $doc = null;
    $titre = 'Document';
}
if (!$doc) {
    http_response_code(404);
    exit('Document introuvable.');
}
$logo = logo_url();
$patientNom = $doc['patient_nom'];
$age = $doc['age'] ?? null;
$medecin = trim((string) $doc['medecin_nom']);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($titre) ?> — <?= e($patientNom) ?></title>
    <link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
    <style>@page { size: A5; margin: 10mm; } body { background: #e9ecef; }</style>
</head>
<body>
<div class="no-print text-center my-3">
    <button class="btn btn-primary" onclick="window.print()">Imprimer</button>
    <button class="btn btn-outline-secondary" onclick="window.close()">Fermer</button>
</div>
<main class="doc-a5 my-3">
    <header class="d-flex gap-3 align-items-center border-bottom pb-2">
        <?php if ($logo): ?><img src="<?= e($logo) ?>" alt="" style="max-height:60px;max-width:90px"><?php endif; ?>
        <div class="flex-grow-1">
            <div class="fw-bold fs-5"><?= e(param('boutique_nom')) ?></div>
            <div class="small"><?= e(param('boutique_adresse')) ?> · Tél : <?= e(param('boutique_tel')) ?></div>
        </div>
        <div class="text-end small">
            <?php if ($medecin): ?><div class="fw-semibold">Dr <?= e($medecin) ?></div><div><?= e($doc['specialite'] ?? '') ?></div><?php endif; ?>
            <div><?= e(fmt_date($doc['created_at'], false)) ?></div>
        </div>
    </header>

    <h1><?= e($titre) ?></h1>
    <p class="mb-3">
        <strong>Patient :</strong> <?= e($patientNom) ?> <span class="text-secondary">(<?= e($doc['patient_numero']) ?>)</span>
        <?= $doc['sexe'] ? ' · ' . e($doc['sexe']) : '' ?><?= $age !== null ? ' · ' . (int) $age . ' ans' : '' ?>
        <br><strong>Réf. :</strong> <?= e($type === 'ordonnance' ? $doc['numero'] . ($doc['consultation_numero'] ? ' · consultation ' . $doc['consultation_numero'] : '') : $doc['numero']) ?>
    </p>

    <?php if ($type === 'ordonnance'): ?>
        <ol class="ps-3">
            <?php foreach ($doc['lignes'] as $l): ?>
            <li class="mb-2">
                <strong><?= e($l['medicament']) ?></strong> — <?= (int) $l['quantite'] ?> boîte(s)/unité(s)
                <?php if ($l['posologie'] || $l['duree']): ?><div><?= e($l['posologie'] ?? '') ?><?= $l['duree'] ? ' · pendant ' . e($l['duree']) : '' ?></div><?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php if ($doc['notes']): ?><p class="mt-3"><em><?= nl2br(e($doc['notes'])) ?></em></p><?php endif; ?>
    <?php else: ?>
        <?php if ($doc['diagnostic']): ?><p><strong>Diagnostic / indication :</strong> <?= e($doc['diagnostic']) ?></p><?php endif; ?>
        <table>
            <thead><tr><th style="width:38%">Examen</th><th>Résultat</th><th style="width:18%">Date</th></tr></thead>
            <tbody>
            <?php foreach ($doc['examens'] as $x): ?>
                <tr><td><?= e($x['libelle']) ?></td>
                    <td><?= $x['realise'] ? nl2br(e($x['resultat'])) : '<em>En cours</em>' ?></td>
                    <td><?= $x['realise_at'] ? e(fmt_date($x['realise_at'], false)) : '' ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$doc['examens']): ?><tr><td colspan="3"><em>Aucun examen encaissé pour cette consultation.</em></td></tr><?php endif; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <footer class="d-flex justify-content-between mt-5 small">
        <span>Document médical — ne vaut pas facture.</span>
        <span class="text-center" style="min-width:40%">Signature et cachet<br><br><br></span>
    </footer>
</main>
</body>
</html>
