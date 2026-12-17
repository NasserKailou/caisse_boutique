<?php
/**
 * Pharmacie — réceptions fournisseur (bons BR-AAAA-NNNNNN) : chaque ligne crée
 * un lot (n° + péremption) et un mouvement d'entrée ; liste et détail imprimable.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('pharmacie.stock');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($u) {
        $lignes = [];
        foreach ((array) ($_POST['produit_id'] ?? []) as $i => $pid) {
            $lignes[] = ['produit_id' => (int) $pid, 'numero_lot' => $_POST['numero_lot'][$i] ?? '', 'date_peremption' => $_POST['date_peremption'][$i] ?? '',
                         'quantite' => nombre_saisi($_POST['quantite'][$i] ?? 0), 'prix_achat' => nombre_saisi($_POST['prix_achat'][$i] ?? 0)];
        }
        $id = creer_reception((int) ($_POST['fournisseur_id'] ?? 0) ?: null, $_POST['reference_bl'] ?? null, $lignes, $_POST['observation'] ?? null, $u['id']);
        $_SESSION['reception_creee'] = $id;
        return 'Réception enregistrée : le stock et les lots sont à jour.';
    }, 'pharmacie/receptions.php');
}
if (!empty($_SESSION['reception_creee'])) {
    $nouveau = (int) $_SESSION['reception_creee'];
    unset($_SESSION['reception_creee']);
    rediriger('pharmacie/receptions.php?id=' . $nouveau);
}

$detail = isset($_GET['id']) ? charger_reception((int) $_GET['id']) : null;

if ($detail):
    layout_debut('Réception ' . $detail['numero'], 'pharmacie/receptions.php',
        '<button class="btn btn-outline-secondary" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Imprimer</button>');
?>
<p class="no-print"><a href="<?= e(url('pharmacie/receptions.php')) ?>"><i class="bi bi-arrow-left" aria-hidden="true"></i> Toutes les réceptions</a></p>
<section class="carte">
    <div class="carte-tete"><h2>Bon de réception <?= e($detail['numero']) ?></h2></div>
    <div class="carte-corps">
        <dl class="info-grille mb-3">
            <dt>Date</dt><dd><?= e(fmt_date($detail['created_at'])) ?></dd>
            <dt>Fournisseur</dt><dd><?= e($detail['fournisseur'] ?? '—') ?></dd>
            <dt>BL / facture</dt><dd><?= e($detail['reference_bl'] ?? '—') ?></dd>
            <dt>Saisi par</dt><dd><?= e($detail['agent'] ?? '') ?></dd>
            <?php if ($detail['observation']): ?><dt>Observation</dt><dd><?= e($detail['observation']) ?></dd><?php endif; ?>
        </dl>
        <table class="table table-sm">
            <thead><tr><th>Produit</th><th>Lot</th><th>Péremption</th><th class="num">Qté</th><th class="num">P.U. achat</th><th class="num">Montant</th></tr></thead>
            <tbody><?php foreach ($detail['lignes'] as $l): ?>
                <tr><td><?= e(designation_medicament($l)) ?></td><td class="font-monospace"><?= e($l['numero_lot'] ?? '—') ?></td>
                    <td><?= $l['date_peremption'] ? e(fmt_date($l['date_peremption'], false)) : '—' ?></td><td class="num"><?= e(fmt_qte($l['quantite'])) ?></td>
                    <td class="num"><?= $l['prix_achat'] !== null ? money($l['prix_achat'], false) : '—' ?></td>
                    <td class="num"><?= $l['prix_achat'] !== null ? money($l['prix_achat'] * $l['quantite'], false) : '—' ?></td></tr>
            <?php endforeach; ?></tbody>
            <tfoot><tr><th colspan="5" class="text-end">Total</th><th class="num"><?= money($detail['montant']) ?></th></tr></tfoot>
        </table>
    </div>
</section>
<?php
    layout_fin();
    exit;
endif;

$produits = $db->query("SELECT id, nom, forme, dosage, prix_achat, gere_par_lot FROM produits WHERE module = 'pharmacie' AND actif = 1 ORDER BY nom")->fetchAll();
$liste = $db->query('SELECT r.*, f.nom AS fournisseur, CONCAT(u.prenom, " ", u.nom) AS agent,
                            (SELECT COUNT(*) FROM mouvements_stock m WHERE m.reference = r.numero AND m.type = "entree") AS nb_lignes
                     FROM receptions r LEFT JOIN fournisseurs f ON f.id = r.fournisseur_id LEFT JOIN utilisateurs u ON u.id = r.utilisateur_id
                     ORDER BY r.id DESC LIMIT 100')->fetchAll();
$optsProduits = '<option value="">— produit —</option>';
foreach ($produits as $p) {
    $optsProduits .= '<option value="' . (int) $p['id'] . '" data-pa="' . e($p['prix_achat']) . '" data-lot="' . (int) $p['gere_par_lot'] . '">' . e(designation_medicament($p)) . '</option>';
}

layout_debut('Réceptions fournisseur', 'pharmacie/receptions.php');
?>
<form method="post" class="carte mb-4" id="form-reception" aria-labelledby="t-new">
    <?= csrf_field() ?>
    <div class="carte-tete"><h2 id="t-new">Nouvelle réception</h2></div>
    <div class="carte-corps">
        <div class="row g-2 mb-3">
            <div class="col-md-4"><label class="form-label" for="four">Fournisseur</label><select class="form-select" id="four" name="fournisseur_id"><option value="">—</option><?= options_fournisseurs() ?></select></div>
            <div class="col-md-3"><label class="form-label" for="bl">N° BL / facture</label><input class="form-control" id="bl" name="reference_bl" maxlength="60"></div>
            <div class="col-md-5"><label class="form-label" for="obs">Observation</label><input class="form-control" id="obs" name="observation" maxlength="255"></div>
        </div>
        <div class="table-responsive"><table class="table table-sm align-middle" id="lignes">
            <thead><tr><th style="min-width:240px">Produit</th><th>N° de lot</th><th>Péremption</th><th style="width:110px">Quantité</th><th style="width:130px">P.U. achat</th><th class="num">Montant</th><th></th></tr></thead>
            <tbody></tbody>
            <tfoot><tr><td colspan="5"><button type="button" class="btn btn-sm btn-outline-primary" id="ajouter"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Ajouter une ligne</button></td>
                <th class="num" id="total">0</th><td></td></tr></tfoot>
        </table></div>
        <template id="modele-ligne"><tr>
            <td><select class="form-select form-select-sm" name="produit_id[]" aria-label="Produit" required><?= $optsProduits ?></select></td>
            <td><input class="form-control form-control-sm" name="numero_lot[]" maxlength="50" aria-label="Numéro de lot"></td>
            <td><input class="form-control form-control-sm" type="date" name="date_peremption[]" min="<?= date('Y-m-d') ?>" aria-label="Date de péremption"></td>
            <td><input class="form-control form-control-sm" name="quantite[]" type="number" min="1" step="1" required aria-label="Quantité"></td>
            <td><input class="form-control form-control-sm" name="prix_achat[]" inputmode="decimal" aria-label="Prix d'achat unitaire"></td>
            <td class="num montant">0</td>
            <td><button type="button" class="btn btn-sm btn-link text-danger retirer" aria-label="Retirer la ligne"><i class="bi bi-x-lg" aria-hidden="true"></i></button></td>
        </tr></template>
        <button class="btn btn-primary mt-2"><i class="bi bi-box-arrow-in-down me-1" aria-hidden="true"></i>Valider la réception</button>
    </div>
</form>

<section class="carte">
    <div class="carte-tete"><h2>Historique des réceptions</h2></div>
    <div class="table-responsive"><table class="table mb-0">
        <thead><tr><th>N°</th><th>Date</th><th>Fournisseur</th><th>BL</th><th class="num">Lignes</th><th class="num">Montant</th><th>Saisi par</th></tr></thead>
        <tbody><?php foreach ($liste as $r): ?>
            <tr><td><a class="fw-semibold" href="?id=<?= (int) $r['id'] ?>"><?= e($r['numero']) ?></a></td><td><?= e(fmt_date($r['created_at'])) ?></td>
                <td><?= e($r['fournisseur'] ?? '—') ?></td><td><?= e($r['reference_bl'] ?? '') ?></td><td class="num"><?= (int) $r['nb_lignes'] ?></td>
                <td class="num"><?= money($r['montant'], false) ?></td><td class="small"><?= e($r['agent'] ?? '') ?></td></tr>
        <?php endforeach; ?>
        <?php if (!$liste): ?><tr><td colspan="7" class="text-secondary">Aucune réception.</td></tr><?php endif; ?>
        </tbody>
    </table></div>
</section>
<?php
$js = <<<'JS'
<script>
(() => {
    const corps = document.querySelector('#lignes tbody'), modele = document.getElementById('modele-ligne');
    const fmt = (n) => Math.round(n).toLocaleString('fr-FR');
    const recalculer = () => {
        let t = 0;
        corps.querySelectorAll('tr').forEach((tr) => {
            const m = (parseFloat(tr.querySelector('[name="quantite[]"]').value) || 0) * (parseFloat(String(tr.querySelector('[name="prix_achat[]"]').value).replace(',', '.')) || 0);
            tr.querySelector('.montant').textContent = fmt(m); t += m;
        });
        document.getElementById('total').textContent = fmt(t);
    };
    const ajouter = () => {
        corps.appendChild(modele.content.cloneNode(true));
        const tr = corps.lastElementChild, sel = tr.querySelector('select');
        sel.addEventListener('change', () => {
            const o = sel.selectedOptions[0], lot = o && o.dataset.lot === '1';
            tr.querySelector('[name="prix_achat[]"]').value = o ? (o.dataset.pa || '') : '';
            tr.querySelector('[name="numero_lot[]"]').required = lot;
            tr.querySelector('[name="date_peremption[]"]').required = lot;
            recalculer();
        });
        tr.querySelector('.retirer').addEventListener('click', () => { tr.remove(); recalculer(); });
        tr.addEventListener('input', recalculer);
        sel.focus();
    };
    document.getElementById('ajouter').addEventListener('click', ajouter);
    ajouter();
})();
</script>
JS;
layout_fin($js);
