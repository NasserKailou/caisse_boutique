<?php
/**
 * Planche d'étiquettes code-barres (impression A4).
 * - Produits avec code EAN : l'étiquette reprend leur code.
 * - Produits au poids : étiquettes « balance » d'exemple (poids choisi).
 * Pratique pour étiqueter les rayons et pour tester la douchette.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/barcode.php';
exiger_perm('admin');
$db = getDB();

$cat   = (int) ($_GET['categorie'] ?? 0);
$poids = max(0.005, min(99.999, (float) str_replace(',', '.', (string) ($_GET['poids'] ?? '1.250'))));
$ids   = array_map('intval', (array) ($_GET['p'] ?? []));
$prefixe = explode(',', (string) param('ean_poids_prefixes', '20'))[0] ?: '20';

$sql = 'SELECT p.*, c.nom categorie FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id WHERE p.actif = 1 AND p.module = \'alimentation\'';
$args = [];
if ($cat) { $sql .= ' AND p.categorie_id = ?'; $args[] = $cat; }
if ($ids) { $sql .= ' AND p.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')'; $args = array_merge($args, $ids); }
$st = $db->prepare($sql . ' ORDER BY c.nom, p.nom');
$st->execute($args);
$produits = $st->fetchAll();
$categories = $db->query("SELECT id, nom FROM categories WHERE module = 'alimentation' ORDER BY nom")->fetchAll();

layout_debut('Étiquettes code-barres', 'etiquettes', '<button class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer me-1" aria-hidden="true"></i>Imprimer la planche</button>');
?>
<style>
    .planche { display: grid; grid-template-columns: repeat(auto-fill, minmax(230px, 1fr)); gap: 10px; }
    .etiq { background: #fff; border: 1px dashed #94a3b8; border-radius: 6px; padding: 8px 10px; text-align: center; break-inside: avoid; }
    .etiq .n { font-weight: 700; font-size: .85rem; line-height: 1.2; min-height: 2.4em; }
    .etiq .px { font-weight: 800; font-size: 1.15rem; }
    .etiq svg { max-width: 100%; height: auto; }
    .etiq .info { font-size: .72rem; color: #475569; }
    @media print {
        .admin-nav, .admin-top, .filtres-zone, .alert { display: none !important; }
        .admin-shell { display: block; } .admin-content { padding: 0; }
        body { background: #fff; } .planche { grid-template-columns: repeat(3, 1fr); gap: 4mm; }
    }
</style>

<form class="carte carte-corps filtres filtres-zone mb-3" method="get">
    <div><label class="form-label" for="categorie">Catégorie</label>
        <select class="form-select" id="categorie" name="categorie"><option value="0">Toutes</option>
            <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $cat === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option><?php endforeach; ?>
        </select></div>
    <div><label class="form-label" for="poids">Poids d'exemple (articles au poids)</label>
        <div class="input-group"><input class="form-control" id="poids" name="poids" inputmode="decimal" value="<?= e(str_replace('.', ',', (string) $poids)) ?>" style="max-width:120px"><span class="input-group-text">kg</span></div></div>
    <div><button class="btn btn-outline-primary"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Afficher</button></div>
</form>
<div class="alert alert-info small"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>
    Les étiquettes « balance » simulent celles d'une balance poids-prix : le code contient le PLU et le poids (<?= e(fmt_qte($poids, 'kg')) ?>). Scannez-les à la caisse pour tester la vente au poids.</div>

<div class="planche">
    <?php foreach ($produits as $p):
        $code = $p['vendu_au_poids'] && $p['code_plu'] ? ean_poids($prefixe, $p['code_plu'], $poids) : (string) $p['code_barre'];
        $svg = $code ? ean_svg($code, 52, 1.8) : ''; ?>
        <div class="etiq">
            <div class="n"><?= e($p['nom']) ?></div>
            <div class="px"><?= e(money($p['vendu_au_poids'] ? $p['prix_vente'] * $poids : $p['prix_vente'])) ?></div>
            <?php if ($p['vendu_au_poids']): ?><div class="info"><?= e(fmt_qte($poids, 'kg')) ?> × <?= e(money($p['prix_vente'])) ?>/kg</div><?php endif; ?>
            <?= $svg ?: '<div class="info py-3">' . ($code ? 'Code non EAN : ' . e($code) : 'Pas de code-barres') . '</div>' ?>
        </div>
    <?php endforeach; ?>
    <?php if (!$produits): ?><div class="vide"><i class="bi bi-upc" aria-hidden="true"></i>Aucun produit.</div><?php endif; ?>
</div>
<?php layout_fin();
