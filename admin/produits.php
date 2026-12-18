<?php
/**
 * Catalogue produits : liste, création / modification, import et export CSV.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
require_once __DIR__ . '/../includes/barcode.php';
$u  = exiger_perm('admin');
$db = getDB();
$groupes = groupes_taxe(true);
$categories = $db->query("SELECT id, nom FROM categories WHERE module = 'alimentation' ORDER BY nom")->fetchAll();

/** Code interne EAN-13 « 02 » (circulation restreinte, ne rentre pas en conflit avec les codes du commerce). */
function code_interne(PDO $db): string
{
    do {
        $base = '02' . str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
        $code = $base . ean_cle($base);
        $st = $db->prepare('SELECT 1 FROM produits WHERE code_barre = ?');
        $st->execute([$code]);
    } while ($st->fetchColumn());
    return $code;
}

function nombre(mixed $v): float
{
    return (float) str_replace([' ', ','], ['', '.'], (string) $v);
}

// ---------------------------------------------------------------------
//  Export CSV
// ---------------------------------------------------------------------
if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="produits_' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    csv_ligne($out, ['code_barre', 'code_plu', 'nom', 'categorie', 'groupe_taxe', 'prix_achat', 'prix_vente', 'unite', 'vendu_au_poids', 'stock', 'stock_alerte', 'touche_rapide', 'actif'], ';');
    foreach ($db->query('SELECT p.*, c.nom categorie FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id WHERE p.module = \'alimentation\' ORDER BY p.nom') as $p) {
        csv_ligne($out, [$p['code_barre'], $p['code_plu'], $p['nom'], $p['categorie'], $p['groupe_taxe'], $p['prix_achat'], $p['prix_vente'],
                       $p['unite'], $p['vendu_au_poids'], $p['stock'], $p['stock_alerte'], $p['touche_rapide'], $p['actif']], ';');
    }
    exit;
}

// ---------------------------------------------------------------------
//  Actions
// ---------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'enregistrer') {
            $id   = (int) ($_POST['id'] ?? 0);
            $nom  = mb_substr(trim((string) $_POST['nom']), 0, 150);
            $code = preg_replace('/\s+/', '', (string) ($_POST['code_barre'] ?? '')) ?: null;
            $poids = isset($_POST['vendu_au_poids']) ? 1 : 0;
            $unite = in_array($_POST['unite'] ?? '', ['piece', 'kg', 'litre'], true) ? $_POST['unite'] : 'piece';
            if ($poids && $unite === 'piece') $unite = 'kg';
            $plu  = $poids ? (preg_replace('/\D/', '', (string) ($_POST['code_plu'] ?? '')) ?: null) : null;
            $pv   = nombre($_POST['prix_vente'] ?? 0);
            $pa   = nombre($_POST['prix_achat'] ?? 0);
            $grp  = (string) ($_POST['groupe_taxe'] ?? '');
            $cat  = (int) ($_POST['categorie_id'] ?? 0) ?: null;

            if ($nom === '')                         throw new InvalidArgumentException('Le nom est obligatoire.');
            if ($pv <= 0)                            throw new InvalidArgumentException('Le prix de vente doit être supérieur à 0.');
            if (!isset($groupes[$grp]))              throw new InvalidArgumentException('Groupe de taxe invalide.');
            if ($code && strlen($code) > 32)         throw new InvalidArgumentException('Code-barres trop long.');
            if ($code && preg_match('/^\d{13}$/', $code) && !ean_valide($code)) throw new InvalidArgumentException('Code EAN-13 invalide (clé de contrôle).');
            if ($poids && (!$plu || strlen($plu) > 5)) throw new InvalidArgumentException('Un article au poids doit avoir un code PLU (1 à 5 chiffres) pour la balance.');
            if ($plu) $plu = str_pad($plu, 5, '0', STR_PAD_LEFT);

            $data = [':cb' => $code, ':plu' => $plu, ':nom' => $nom, ':cat' => $cat, ':g' => $grp, ':pa' => $pa, ':pv' => $pv, ':u' => $unite,
                     ':poids' => $poids, ':alerte' => nombre($_POST['stock_alerte'] ?? 0), ':rapide' => isset($_POST['touche_rapide']) ? 1 : 0,
                     ':actif' => isset($_POST['actif']) ? 1 : 0];
            if ($id) {
                $db->prepare('UPDATE produits SET code_barre=:cb, code_plu=:plu, nom=:nom, categorie_id=:cat, groupe_taxe=:g, prix_achat=:pa, prix_vente=:pv,
                              unite=:u, vendu_au_poids=:poids, stock_alerte=:alerte, touche_rapide=:rapide, actif=:actif WHERE id=:id')
                   ->execute($data + [':id' => $id]);
                audit('produit_modif', "#$id $nom");
                flash("Produit « $nom » mis à jour.");
            } else {
                $db->beginTransaction();
                $db->prepare('INSERT INTO produits (code_barre, code_plu, nom, categorie_id, groupe_taxe, prix_achat, prix_vente, unite, vendu_au_poids, stock_alerte, touche_rapide, actif)
                              VALUES (:cb, :plu, :nom, :cat, :g, :pa, :pv, :u, :poids, :alerte, :rapide, :actif)')->execute($data);
                $id = (int) $db->lastInsertId();
                $initial = nombre($_POST['stock_initial'] ?? 0);
                if ($initial > 0) mouvement_stock($id, 'entree', $initial, 'CREATION', 'Stock initial', $u['id']);
                $db->commit();
                audit('produit_creation', "#$id $nom");
                flash("Produit « $nom » créé.");
            }
            rediriger(isset($_POST['et_nouveau']) ? 'admin/produits.php?edit=0' : 'admin/produits.php');
        }

        if ($action === 'supprimer') {
            $id = (int) $_POST['id'];
            $st = $db->prepare('SELECT COUNT(*) FROM lignes_vente WHERE produit_id = ?');
            $st->execute([$id]);
            if ($st->fetchColumn() > 0) {
                $db->prepare('UPDATE produits SET actif = 0 WHERE id = ?')->execute([$id]);
                flash('Ce produit figure sur des factures : il a été désactivé (et non supprimé).', 'warning');
            } else {
                $db->prepare('DELETE FROM produits WHERE id = ?')->execute([$id]);
                flash('Produit supprimé.');
            }
            audit('produit_suppression', "#$id");
            rediriger('admin/produits.php');
        }

        if ($action === 'import' && !empty($_FILES['csv']['tmp_name'])) {
            if (($_FILES['csv']['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_uploaded_file($_FILES['csv']['tmp_name'])) throw new InvalidArgumentException('Échec de l\'envoi du fichier.');
            if ((int) $_FILES['csv']['size'] > 5 * 1024 * 1024) throw new InvalidArgumentException('Fichier CSV trop lourd (5 Mo maximum).');
            $f = fopen($_FILES['csv']['tmp_name'], 'r');
            $entete = fgetcsv($f, 0, ';');
            if (!$entete) throw new InvalidArgumentException('Fichier CSV vide.');
            $entete = array_map(fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $entete);
            if (!in_array('nom', $entete, true) || !in_array('prix_vente', $entete, true)) {
                throw new InvalidArgumentException('Colonnes obligatoires : nom ; prix_vente (séparateur point-virgule).');
            }
            $catIds = array_column($categories, 'id', 'nom');
            $creees = $majs = 0; $erreurs = [];
            $db->beginTransaction();
            $ligne = 1;
            while (($row = fgetcsv($f, 0, ';')) !== false) {
                $ligne++;
                if (count(array_filter($row, fn($v) => trim((string) $v) !== '')) === 0) continue;
                $r = array_combine($entete, array_pad(array_slice($row, 0, count($entete)), count($entete), ''));
                // Apostrophe de protection ajoutée à l'export (csv_ligne) : retirée à l'import
                $r = array_map(fn($v) => preg_replace("/^'(?=[=+\\-@])/", '', (string) $v), $r);
                $nom = trim((string) $r['nom']);
                $pv  = nombre($r['prix_vente']);
                if ($nom === '' || $pv <= 0) { $erreurs[] = "ligne $ligne"; continue; }
                $catNom = trim((string) ($r['categorie'] ?? ''));
                if ($catNom !== '' && !isset($catIds[$catNom])) {
                    $db->prepare('INSERT INTO categories (nom) VALUES (?)')->execute([$catNom]);
                    $catIds[$catNom] = (int) $db->lastInsertId();
                }
                $grp   = strtoupper(trim((string) ($r['groupe_taxe'] ?? ''))) ?: 'B';
                if (!isset($groupes[$grp])) $grp = array_key_first($groupes);
                $code  = preg_replace('/\s+/', '', (string) ($r['code_barre'] ?? '')) ?: null;
                $poids = (int) ($r['vendu_au_poids'] ?? 0) ? 1 : 0;
                $unite = in_array($r['unite'] ?? '', ['piece', 'kg', 'litre'], true) ? $r['unite'] : ($poids ? 'kg' : 'piece');
                $vals  = [$code, ($r['code_plu'] ?? '') !== '' ? str_pad(preg_replace('/\D/', '', $r['code_plu']), 5, '0', STR_PAD_LEFT) : null, mb_substr($nom, 0, 150),
                          $catNom !== '' ? $catIds[$catNom] : null, $grp, nombre($r['prix_achat'] ?? 0), $pv, $unite, $poids,
                          ($r['stock_alerte'] ?? '') !== '' ? nombre($r['stock_alerte']) : 5, (int) ($r['touche_rapide'] ?? 0) ? 1 : 0];
                $existant = null;
                if ($code) { $st = $db->prepare('SELECT id FROM produits WHERE code_barre = ?'); $st->execute([$code]); $existant = $st->fetchColumn(); }
                if ($existant) {
                    $db->prepare('UPDATE produits SET code_barre=?, code_plu=?, nom=?, categorie_id=?, groupe_taxe=?, prix_achat=?, prix_vente=?, unite=?, vendu_au_poids=?, stock_alerte=?, touche_rapide=? WHERE id=?')
                       ->execute([...$vals, $existant]);
                    $majs++;
                } else {
                    $db->prepare('INSERT INTO produits (code_barre, code_plu, nom, categorie_id, groupe_taxe, prix_achat, prix_vente, unite, vendu_au_poids, stock_alerte, touche_rapide) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
                       ->execute($vals);
                    $nid = (int) $db->lastInsertId();
                    if (nombre($r['stock'] ?? 0) > 0) mouvement_stock($nid, 'entree', nombre($r['stock']), 'IMPORT', 'Import CSV', $u['id']);
                    $creees++;
                }
            }
            $db->commit();
            audit('produits_import', "$creees créés, $majs mis à jour");
            flash("Import terminé : $creees produit(s) créé(s), $majs mis à jour." . ($erreurs ? ' Ignorées : ' . implode(', ', array_slice($erreurs, 0, 10)) : ''), $erreurs ? 'warning' : 'success');
            rediriger('admin/produits.php');
        }
    } catch (InvalidArgumentException $e) {
        if ($db->inTransaction()) $db->rollBack();
        flash($e->getMessage(), 'danger');
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        flash(str_contains($e->getMessage(), 'Duplicate') ? 'Ce code-barres ou ce code PLU est déjà utilisé par un autre produit.' : 'Erreur base de données : ' . $e->getMessage(), 'danger');
    }
    $retour = (int) ($_POST['id'] ?? 0);
    rediriger('admin/produits.php' . ($action === 'enregistrer' ? '?edit=' . $retour : ''));
}

// ---------------------------------------------------------------------
//  Formulaire
// ---------------------------------------------------------------------
if (isset($_GET['edit'])) {
    $id = (int) $_GET['edit'];
    $p = ['id' => 0, 'code_barre' => '', 'code_plu' => '', 'nom' => '', 'categorie_id' => null, 'groupe_taxe' => 'B', 'prix_achat' => '',
          'prix_vente' => '', 'unite' => 'piece', 'vendu_au_poids' => 0, 'stock' => 0, 'stock_alerte' => 5, 'touche_rapide' => 0, 'actif' => 1];
    if ($id) {
        $st = $db->prepare("SELECT * FROM produits WHERE id = ? AND module = 'alimentation'");
        $st->execute([$id]);
        $p = $st->fetch() ?: rediriger('admin/produits.php');
    }
    layout_debut($id ? 'Modifier un produit' : 'Nouveau produit', 'produits', '<a class="btn btn-outline-secondary" href="' . e(url('admin/produits.php')) . '"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Retour à la liste</a>');
    ?>
    <form method="post" class="carte" id="f-produit" style="max-width:980px">
        <?= csrf_field() ?><input type="hidden" name="action" value="enregistrer"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
        <div class="carte-corps">
            <div class="row g-3">
                <div class="col-md-7">
                    <label class="form-label" for="code_barre">Code-barres</label>
                    <div class="input-group input-group-lg">
                        <span class="input-group-text"><i class="bi bi-upc-scan" aria-hidden="true"></i></span>
                        <input class="form-control mono" id="code_barre" name="code_barre" maxlength="32" value="<?= e($p['code_barre']) ?>" placeholder="Scannez l'article ici" <?= $id ? '' : 'autofocus' ?> autocomplete="off">
                        <button class="btn btn-outline-secondary" type="button" id="gen-code" title="Pour un article sans code-barres">Générer</button>
                    </div>
                    <div class="form-text">Placez le curseur ici et scannez le produit avec la douchette. « Générer » crée un code interne à imprimer (menu Étiquettes).</div>
                </div>
                <div class="col-md-5">
                    <span class="form-label d-block">Aperçu</span>
                    <div id="apercu-code" class="border rounded bg-white d-flex align-items-center justify-content-center" style="min-height:92px"><?= $p['code_barre'] ? ean_svg($p['code_barre'], 44, 1.6) : '' ?></div>
                </div>
                <div class="col-md-8"><label class="form-label" for="nom">Désignation *</label>
                    <input class="form-control form-control-lg" id="nom" name="nom" required maxlength="150" value="<?= e($p['nom']) ?>"></div>
                <div class="col-md-4"><label class="form-label" for="categorie_id">Catégorie</label>
                    <select class="form-select form-select-lg" id="categorie_id" name="categorie_id"><option value="">—</option>
                        <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= (int) $p['categorie_id'] === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option><?php endforeach; ?>
                    </select></div>

                <div class="col-md-3"><label class="form-label" for="prix_achat">Prix d'achat</label>
                    <div class="input-group"><input class="form-control text-end" id="prix_achat" name="prix_achat" inputmode="decimal" value="<?= e($p['prix_achat'] === '' ? '' : (float) $p['prix_achat']) ?>"><span class="input-group-text"><?= e(devise()) ?></span></div></div>
                <div class="col-md-3"><label class="form-label" for="prix_vente">Prix de vente TTC *</label>
                    <div class="input-group"><input class="form-control text-end fw-bold" id="prix_vente" name="prix_vente" inputmode="decimal" required value="<?= e($p['prix_vente'] === '' ? '' : (float) $p['prix_vente']) ?>"><span class="input-group-text"><?= e(devise()) ?></span></div></div>
                <div class="col-md-3"><label class="form-label" for="groupe_taxe">Groupe de taxe *</label>
                    <select class="form-select" id="groupe_taxe" name="groupe_taxe">
                        <?php foreach ($groupes as $g): ?><option value="<?= e($g['code']) ?>" data-taux="<?= (float) $g['taux'] ?>" <?= $p['groupe_taxe'] === $g['code'] ? 'selected' : '' ?>><?= e($g['code'] . ' — ' . $g['libelle'] . ' (' . (float) $g['taux'] . ' %)') ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-md-3"><span class="form-label d-block">Marge</span><div class="form-control-plaintext fw-bold" id="marge" aria-live="polite">—</div></div>

                <div class="col-md-3"><label class="form-label" for="unite">Unité de vente</label>
                    <select class="form-select" id="unite" name="unite">
                        <?php foreach (['piece' => 'Pièce', 'kg' => 'Kilogramme', 'litre' => 'Litre'] as $k => $l): ?><option value="<?= $k ?>" <?= $p['unite'] === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
                    </select></div>
                <div class="col-md-3 d-flex align-items-end"><div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" role="switch" id="vendu_au_poids" name="vendu_au_poids" <?= $p['vendu_au_poids'] ? 'checked' : '' ?>>
                    <label class="form-check-label" for="vendu_au_poids">Vendu au poids (balance)</label></div></div>
                <div class="col-md-3" id="zone-plu"><label class="form-label" for="code_plu">Code PLU balance</label>
                    <input class="form-control mono" id="code_plu" name="code_plu" maxlength="5" inputmode="numeric" value="<?= e($p['code_plu']) ?>" placeholder="00101"></div>
                <div class="col-md-3"><label class="form-label" for="stock_alerte">Seuil d'alerte stock</label>
                    <input class="form-control text-end" id="stock_alerte" name="stock_alerte" inputmode="decimal" value="<?= e((float) $p['stock_alerte']) ?>"></div>

                <?php if (!$id): ?>
                    <div class="col-md-3"><label class="form-label" for="stock_initial">Stock initial</label>
                        <input class="form-control text-end" id="stock_initial" name="stock_initial" inputmode="decimal" value="0"></div>
                <?php else: ?>
                    <div class="col-md-3"><span class="form-label d-block">Stock actuel</span>
                        <div class="form-control-plaintext fw-bold"><?= e(fmt_qte($p['stock'], $p['unite'])) ?> <a class="small fw-normal ms-1" href="<?= e(url('admin/stock.php?produit=' . $id)) ?>">mouvements</a></div></div>
                <?php endif; ?>
                <div class="col-md-9 d-flex flex-wrap gap-4 align-items-end">
                    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="touche_rapide" name="touche_rapide" <?= $p['touche_rapide'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="touche_rapide">Touche rapide à la caisse</label></div>
                    <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" id="actif" name="actif" <?= $p['actif'] ? 'checked' : '' ?>>
                        <label class="form-check-label" for="actif">Produit actif (vendable)</label></div>
                </div>
            </div>
        </div>
        <div class="carte-tete border-top border-bottom-0 justify-content-end">
            <?php if (!$id): ?><button class="btn btn-outline-primary" name="et_nouveau" value="1"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Enregistrer et créer un autre</button><?php endif; ?>
            <button class="btn btn-primary px-4"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button>
        </div>
    </form>
    <?php
    layout_fin(<<<'JS'
<script>
(() => {
    const f = document.getElementById('f-produit');
    const cb = document.getElementById('code_barre');
    // Une douchette envoie « Entrée » après le code : on passe au champ suivant au lieu d'envoyer le formulaire
    cb.addEventListener('keydown', (e) => { if (e.key === 'Enter') { e.preventDefault(); document.getElementById('nom').focus(); } });
    document.getElementById('gen-code').addEventListener('click', () => {
        let b = '02'; for (let i = 0; i < 10; i++) b += Math.floor(Math.random() * 10);
        let s = 0; for (let i = 0; i < 12; i++) s += (+b[i]) * (i % 2 ? 3 : 1);
        cb.value = b + ((10 - s % 10) % 10);
        document.getElementById('apercu-code').innerHTML = '<span class="mono text-secondary">' + cb.value + '<br><small>aperçu après enregistrement</small></span>';
    });
    const pa = document.getElementById('prix_achat'), pv = document.getElementById('prix_vente'), g = document.getElementById('groupe_taxe');
    const num = (el) => parseFloat(el.value.replace(/\s/g, '').replace(',', '.')) || 0;
    const marge = () => {
        const taux = parseFloat(g.selectedOptions[0].dataset.taux) || 0;
        const ht = num(pv) / (1 + taux / 100), achat = num(pa);
        const el = document.getElementById('marge');
        if (!num(pv) || !achat) { el.textContent = '—'; el.className = 'form-control-plaintext fw-bold'; return; }
        const m = ht - achat;
        el.textContent = Math.round(m).toLocaleString('fr-FR') + ' (' + Math.round(m / ht * 100) + ' % du HT)';
        el.className = 'form-control-plaintext fw-bold ' + (m < 0 ? 'text-danger' : 'text-success');
    };
    [pa, pv, g].forEach((el) => el.addEventListener('input', marge)); marge();
    const poids = document.getElementById('vendu_au_poids'), zone = document.getElementById('zone-plu'), unite = document.getElementById('unite');
    const majPoids = () => { zone.hidden = !poids.checked; if (poids.checked && unite.value === 'piece') unite.value = 'kg'; };
    poids.addEventListener('change', majPoids); majPoids();
})();
</script>
JS);
    exit;
}

// ---------------------------------------------------------------------
//  Liste
// ---------------------------------------------------------------------
$q      = trim((string) ($_GET['q'] ?? ''));
$fCat   = (int) ($_GET['categorie'] ?? 0);
$fEtat  = (string) ($_GET['etat'] ?? '');
$page   = max(1, (int) ($_GET['page'] ?? 1));
$parPage = 50;

$where = ["p.module = 'alimentation'"];   // médicaments : pharmacie/produits.php
$args  = [];
if ($q !== '')      { $where[] = '(p.nom LIKE ? OR p.code_barre LIKE ? OR p.code_plu = ?)'; array_push($args, "%$q%", "$q%", $q); }
if ($fCat)          { $where[] = 'p.categorie_id = ?'; $args[] = $fCat; }
if ($fEtat === 'alerte')   $where[] = 'p.actif = 1 AND p.stock <= p.stock_alerte';
if ($fEtat === 'inactif')  $where[] = 'p.actif = 0';
if ($fEtat === 'sans_code') $where[] = "(p.code_barre IS NULL OR p.code_barre = '') AND p.vendu_au_poids = 0";
$w = implode(' AND ', $where);

$st = $db->prepare("SELECT COUNT(*) FROM produits p WHERE $w");
$st->execute($args);
$total = (int) $st->fetchColumn();
$st = $db->prepare("SELECT p.*, c.nom categorie, c.couleur FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id WHERE $w ORDER BY p.nom LIMIT $parPage OFFSET " . (($page - 1) * $parPage));
$st->execute($args);
$produits = $st->fetchAll();

layout_debut('Produits', 'produits',
    '<a class="btn btn-outline-secondary" href="?export=csv"><i class="bi bi-download me-1" aria-hidden="true"></i>Exporter</a>'
  . '<button class="btn btn-outline-secondary" data-bs-toggle="modal" data-bs-target="#m-import"><i class="bi bi-upload me-1" aria-hidden="true"></i>Importer</button>'
  . '<a class="btn btn-primary" href="?edit=0"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Nouveau produit</a>');
?>
<form class="carte carte-corps filtres mb-3" method="get" role="search">
    <div class="flex-grow-1"><label class="form-label" for="q">Rechercher (nom, code-barres, PLU)</label>
        <input class="form-control" id="q" name="q" value="<?= e($q) ?>" placeholder="Scannez ou tapez…" autofocus></div>
    <div><label class="form-label" for="categorie">Catégorie</label>
        <select class="form-select" id="categorie" name="categorie"><option value="0">Toutes</option>
            <?php foreach ($categories as $c): ?><option value="<?= (int) $c['id'] ?>" <?= $fCat === (int) $c['id'] ? 'selected' : '' ?>><?= e($c['nom']) ?></option><?php endforeach; ?>
        </select></div>
    <div><label class="form-label" for="etat">Filtre</label>
        <select class="form-select" id="etat" name="etat">
            <?php foreach (['' => 'Tous', 'alerte' => 'Stock en alerte', 'sans_code' => 'Sans code-barres', 'inactif' => 'Inactifs'] as $k => $l): ?><option value="<?= $k ?>" <?= $fEtat === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?>
        </select></div>
    <div><button class="btn btn-outline-primary"><i class="bi bi-search me-1" aria-hidden="true"></i>Filtrer</button></div>
</form>

<section class="carte">
    <div class="carte-tete"><h2><?= $total ?> produit(s)</h2></div>
    <div class="table-responsive">
        <table class="table table-hover">
            <thead><tr><th>Produit</th><th>Code-barres / PLU</th><th>Catégorie</th><th>Taxe</th><th class="num">Prix TTC</th><th class="num">Stock</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($produits as $p): $alerte = $p['stock'] <= $p['stock_alerte']; ?>
                <tr class="<?= $p['actif'] ? '' : 'text-secondary' ?>">
                    <td><a class="fw-semibold text-body" href="?edit=<?= (int) $p['id'] ?>"><?= e($p['nom']) ?></a>
                        <?php if ($p['touche_rapide']): ?><span class="pastille pastille-neutre ms-1">Touche rapide</span><?php endif; ?>
                        <?php if (!$p['actif']): ?><span class="pastille pastille-neutre ms-1">Inactif</span><?php endif; ?></td>
                    <td class="mono small"><?= $p['vendu_au_poids'] ? 'PLU ' . e($p['code_plu']) . ' <span class="text-secondary">(poids)</span>' : (e($p['code_barre']) ?: '<span class="text-warning">aucun</span>') ?></td>
                    <td><?php if ($p['categorie']): ?><span class="d-inline-block rounded-circle me-1" style="width:8px;height:8px;background:<?= e($p['couleur']) ?>"></span><?= e($p['categorie']) ?><?php endif; ?></td>
                    <td><span class="tag-taxe"><?= e($p['groupe_taxe']) ?></span></td>
                    <td class="num fw-bold"><?= money($p['prix_vente'], false) ?><?= $p['unite'] !== 'piece' ? '<span class="text-secondary fw-normal">/' . ($p['unite'] === 'kg' ? 'kg' : 'L') . '</span>' : '' ?></td>
                    <td class="num <?= $alerte ? ($p['stock'] <= 0 ? 'text-danger fw-bold' : 'text-warning fw-bold') : '' ?>"><?= e(fmt_qte($p['stock'], $p['unite'])) ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary btn-icon" href="?edit=<?= (int) $p['id'] ?>" aria-label="Modifier <?= e($p['nom']) ?>"><i class="bi bi-pencil" aria-hidden="true"></i></a>
                        <form method="post" class="d-inline" data-confirm="Supprimer « <?= e($p['nom']) ?> » ? (s'il a déjà été vendu, il sera seulement désactivé)">
                            <?= csrf_field() ?><input type="hidden" name="action" value="supprimer"><input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                            <button class="btn btn-sm btn-outline-danger btn-icon" aria-label="Supprimer <?= e($p['nom']) ?>"><i class="bi bi-trash3" aria-hidden="true"></i></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if (!$produits): ?><div class="vide"><i class="bi bi-box-seam" aria-hidden="true"></i>Aucun produit ne correspond.</div><?php endif; ?>
    </div>
    <div class="carte-corps d-flex justify-content-end"><?= pagination($total, $page, $parPage, ['q' => $q, 'categorie' => $fCat, 'etat' => $fEtat]) ?></div>
</section>

<div class="modal fade" id="m-import" tabindex="-1" aria-labelledby="m-import-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" enctype="multipart/form-data">
            <div class="modal-header"><h2 class="modal-title fs-5" id="m-import-titre">Importer des produits (CSV)</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button></div>
            <div class="modal-body">
                <?= csrf_field() ?><input type="hidden" name="action" value="import">
                <p class="small">Fichier CSV, séparateur <strong>point-virgule</strong>, première ligne = en-têtes. Colonnes reconnues :</p>
                <p class="mono small bg-light p-2 rounded">code_barre;code_plu;nom;categorie;groupe_taxe;prix_achat;prix_vente;unite;vendu_au_poids;stock;stock_alerte;touche_rapide</p>
                <p class="small text-secondary">Obligatoires : <strong>nom</strong> et <strong>prix_vente</strong>. Un produit dont le code-barres existe déjà est mis à jour. Astuce : exportez d'abord pour obtenir un modèle.</p>
                <label class="form-label" for="csv">Fichier</label>
                <input class="form-control" type="file" id="csv" name="csv" accept=".csv,text/csv" required>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Annuler</button><button class="btn btn-primary">Importer</button></div>
        </form>
    </div>
</div>
<?php layout_fin();
