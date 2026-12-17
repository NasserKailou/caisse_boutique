<?php
/**
 * Bon de commande d'un vendeur (ticket 80 mm) : le client le présente à la caisse, qui
 * encaisse et remet la FACTURE CERTIFIÉE. Ce bon n'est PAS une facture (mention imprimée).
 *   ?id=<panier>&print=1
 */
require_once __DIR__ . '/../includes/bootstrap.php';
$db = getDB();
$st = $db->prepare("SELECT a.*, CONCAT(u.prenom, ' ', u.nom) AS vendeur FROM paniers_attente a LEFT JOIN utilisateurs u ON u.id = a.cree_par
                    WHERE a.id = :id AND a.destination = 'caisse'");
$st->execute([':id' => (int) ($_GET['id'] ?? 0)]);
$b = $st->fetch();
$u = exiger_perm('caisse.' . ($b['module'] ?? 'alimentation'));
if (!$b) { http_response_code(404); exit('Bon introuvable.'); }
$c = json_decode((string) $b['contenu'], true) ?: [];
$lignes = (array) ($c['lignes'] ?? []);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Bon n° <?= (int) $b['numero'] ?> — <?= e(param('boutique_nom')) ?></title>
<style>
    @page { size: 80mm auto; margin: 3mm; }
    body { font: 12px/1.35 monospace; width: 72mm; margin: 0 auto; color: #000; }
    .c { text-align: center; } .r { text-align: right; } .sep { border-top: 1px dashed #000; margin: 2mm 0; }
    .num { font-size: 44px; font-weight: 900; line-height: 1; margin: 1mm 0; }
    table { width: 100%; border-collapse: collapse; } td { vertical-align: top; padding: .3mm 0; }
    .avert { border: 1px solid #000; padding: 1.5mm; margin-top: 2mm; font-weight: 700; text-align: center; }
    @media screen { body { margin-top: 10mm; } .outils { text-align: center; margin: 6mm 0; } }
    @media print { .outils { display: none; } }
</style>
</head>
<body>
<div class="c"><strong><?= e(param('boutique_nom')) ?></strong></div>
<div class="c">BON À PRÉSENTER À LA CAISSE</div>
<div class="c num">N° <?= (int) $b['numero'] ?></div>
<div class="c"><?= e(fmt_date($b['created_at'])) ?> · vendeur <?= e((string) $b['vendeur']) ?></div>
<?php if ($b['client']): ?><div class="c">Client : <?= e($b['client']) ?></div><?php endif; ?>
<div class="sep"></div>
<table>
    <?php foreach ($lignes as $l): ?>
        <tr><td colspan="2"><?= e((string) ($l['nom'] ?? '')) ?></td></tr>
        <tr><td><?= e(fmt_qte((float) ($l['quantite'] ?? 0), (string) ($l['unite'] ?? 'piece'))) ?> × <?= e(money((float) ($l['prix'] ?? 0), false)) ?></td>
            <td class="r"><?= e(money(round((float) ($l['prix'] ?? 0) * (float) ($l['quantite'] ?? 0)), false)) ?></td></tr>
    <?php endforeach; ?>
</table>
<div class="sep"></div>
<table><tr><td><strong>À PAYER (indicatif)</strong></td><td class="r"><strong><?= e(money((float) $b['total'])) ?></strong></td></tr></table>
<div class="avert">CE BON N'EST PAS UNE FACTURE<br>Exigez votre facture certifiée à la caisse.</div>
<div class="outils"><button type="button" onclick="window.print()">Imprimer</button></div>
<?php if (!empty($_GET['print'])): ?><script>window.addEventListener('load', () => setTimeout(() => window.print(), 100));</script><?php endif; ?>
</body>
</html>
