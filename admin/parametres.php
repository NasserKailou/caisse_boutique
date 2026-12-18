<?php
/**
 * Paramètres de l'établissement (alimentation, pharmacie, clinique).
 * Sections : identité · activités (modules) · apparence · ticket · ventes & paiements · pharmacie & clinique · fiscalité · données.
 * Identité du client (nom, NIF, logo, en-têtes), ticket, modules, taxes et remise à zéro :
 * super administrateur (compte de l'éditeur) uniquement ; l'administrateur les voit en lecture seule.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
$u  = exiger_perm('admin');
$db = getDB();
$estSuper = peut('superadmin');
$verrou   = $estSuper ? '' : 'disabled';
const SECTIONS_EDITEUR = ['identite', 'modules', 'ticket', 'taxes', 'reinitialiser'];

const COULEURS = ['#047857' => 'Émeraude', '#15803d' => 'Vert', '#0369a1' => 'Bleu', '#1d4ed8' => 'Indigo',
                  '#7c3aed' => 'Violet', '#be123c' => 'Framboise', '#c2410c' => 'Orange', '#0f766e' => 'Sarcelle', '#334155' => 'Ardoise'];

function texte(string $cle, int $max = 255): string
{
    return mb_substr(trim((string) ($_POST[$cle] ?? '')), 0, $max);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verifier();
    $section = $_POST['section'] ?? '';
    if (in_array($section, SECTIONS_EDITEUR, true) && !$estSuper) {
        flash('Ce réglage est réservé à l\'éditeur du logiciel (super administrateur).', 'danger');
        rediriger('admin/parametres.php#' . $section);
    }
    try {
        switch ($section) {
            case 'identite':
                $nom = texte('boutique_nom', 150);
                if ($nom === '') throw new InvalidArgumentException('Le nom de la boutique est obligatoire.');
                $email = texte('boutique_email', 100);
                if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Adresse e-mail invalide.');
                foreach (['boutique_nom' => 150, 'boutique_slogan' => 150, 'boutique_adresse' => 255, 'boutique_tel' => 50,
                          'boutique_email' => 100, 'nif' => 30, 'rccm' => 50, 'facture_pied' => 500, 'facture_conditions' => 500] as $cle => $max) {
                    param_definir($cle, texte($cle, $max));
                }
                // Le module du simulateur DGI suit l'identité fiscale de la boutique
                $db->prepare('UPDATE dgi_sim_appareils SET nif = :nif, raison_sociale = :r')
                   ->execute([':nif' => param('nif'), ':r' => param('boutique_nom')]);

                // Logo
                if (!empty($_POST['supprimer_logo'])) {
                    param_definir('logo', '');
                } elseif (!empty($_FILES['logo']['name'])) {
                    $f = $_FILES['logo'];
                    if ($f['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Échec de l\'envoi du logo.');
                    if ($f['size'] > 1024 * 1024) throw new InvalidArgumentException('Logo trop lourd (1 Mo maximum).');
                    $info = @getimagesize($f['tmp_name']);
                    $ext  = [IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpg', IMAGETYPE_WEBP => 'webp'][$info[2] ?? 0] ?? null;
                    if (!$ext) throw new InvalidArgumentException('Format de logo non accepté (PNG, JPEG ou WebP).');
                    $chemin = 'uploads/logo/logo_' . date('YmdHis') . '.' . $ext;
                    if (!move_uploaded_file($f['tmp_name'], APP_ROOT . '/' . $chemin)) throw new RuntimeException('Impossible d\'enregistrer le logo.');
                    param_definir('logo', $chemin);
                }
                audit('parametres', 'Identité de la boutique');
                flash('Identité de la boutique enregistrée.');
                break;

            case 'modules':
                $choisis = array_values(array_intersect(array_keys(MODULES), (array) ($_POST['modules'] ?? [])));
                if (!$choisis) throw new InvalidArgumentException('Activez au moins une activité.');
                param_definir('modules_actifs', implode(',', $choisis));
                $contact = texte('editeur_contact', 255);
                if (preg_match('/[<>]/', $contact)) throw new InvalidArgumentException('Contact de l\'éditeur : caractères < et > interdits.');
                param_definir('editeur_contact', $contact);
                param_definir('module_inactif_message', texte('module_inactif_message', 500));
                audit('parametres', 'Modules actifs : ' . implode(', ', $choisis));
                flash('Activités enregistrées : ' . implode(', ', array_map('libelle_module', $choisis)) . '.');
                break;

            case 'sante':
                param_definir('pharma_alerte_jours', (string) max(7, min(730, (int) ($_POST['pharma_alerte_jours'] ?? 90))));
                param_definir('clinique_medecin_obligatoire', isset($_POST['clinique_medecin_obligatoire']) ? '1' : '0');
                param_definir('clinique_mention_recu', texte('clinique_mention_recu', 255));
                param_definir('pharma_client_defaut', texte('pharma_client_defaut', 150) ?: 'Client 1');
                param_definir('pharma_ordonnance_bloquante', isset($_POST['pharma_ordonnance_bloquante']) ? '1' : '0');
                param_definir('annulation_caissier', isset($_POST['annulation_caissier']) ? '1' : '0');
                audit('parametres', 'Pharmacie & clinique');
                flash('Paramètres pharmacie et clinique enregistrés.');
                break;

            case 'apparence':
                $c = texte('couleur_principale', 7);
                if (!preg_match('/^#[0-9a-fA-F]{6}$/', $c)) throw new InvalidArgumentException('Couleur invalide.');
                param_definir('couleur_principale', strtolower($c));
                audit('parametres', "Couleur $c");
                flash('Couleur de la marque appliquée à toute l\'application.');
                break;

            case 'ticket':
                param_definir('ticket_entete', texte('ticket_entete', 150));
                param_definir('ticket_pied', texte('ticket_pied', 255));
                param_definir('ticket_auto_print', isset($_POST['ticket_auto_print']) ? '1' : '0');
                $urlPub = texte('url_publique', 200);
                if ($urlPub !== '' && !filter_var($urlPub, FILTER_VALIDATE_URL)) throw new InvalidArgumentException('Adresse publique invalide (ex. http://192.168.1.10/caisse_boutique).');
                param_definir('url_publique', rtrim($urlPub, '/'));
                audit('parametres', 'Ticket');
                flash('Paramètres du ticket enregistrés.');
                break;

            case 'ventes':
                $devise = texte('devise', 10);
                if ($devise === '') throw new InvalidArgumentException('La devise est obligatoire.');
                param_definir('devise', $devise);
                param_definir('operateurs_mm', implode(',', array_filter(array_map('trim', explode(',', texte('operateurs_mm', 255))))));
                param_definir('stock_negatif', isset($_POST['stock_negatif']) ? '1' : '0');
                $pref = implode(',', array_filter(array_map('trim', explode(',', texte('ean_poids_prefixes', 60))), fn($p) => preg_match('/^2\d$/', $p)));
                param_definir('ean_poids_prefixes', $pref);
                audit('parametres', 'Ventes & paiements');
                flash('Paramètres de vente enregistrés.');
                break;

            case 'taxes':
                $st = $db->prepare('UPDATE groupes_taxe SET libelle = :l, taux = :t, actif = :a WHERE code = :c');
                foreach ((array) ($_POST['g'] ?? []) as $code => $g) {
                    $taux = (float) str_replace(',', '.', (string) ($g['taux'] ?? 0));
                    if ($taux < 0 || $taux > 100) throw new InvalidArgumentException("Taux invalide pour le groupe $code.");
                    $st->execute([':l' => mb_substr(trim((string) $g['libelle']), 0, 80), ':t' => $taux, ':a' => isset($g['actif']) ? 1 : 0, ':c' => $code]);
                }
                $nouveau = strtoupper(texte('nouveau_code', 1));
                if ($nouveau !== '') {
                    if (!preg_match('/^[A-Z]$/', $nouveau)) throw new InvalidArgumentException('Le code d\'un groupe est une lettre (A à Z).');
                    $db->prepare('INSERT INTO groupes_taxe (code, libelle, taux) VALUES (:c, :l, :t)')
                       ->execute([':c' => $nouveau, ':l' => texte('nouveau_libelle', 80) ?: "Groupe $nouveau", ':t' => (float) str_replace(',', '.', texte('nouveau_taux', 6))]);
                }
                audit('parametres', 'Groupes de taxe');
                flash('Groupes de taxe enregistrés. Les nouveaux taux s\'appliquent aux prochaines ventes.');
                break;

            case 'reinitialiser':
                if (texte('confirmation', 20) !== 'EFFACER') throw new InvalidArgumentException('Tapez EFFACER pour confirmer.');
                $db->exec('SET FOREIGN_KEY_CHECKS = 0');
                foreach (['lignes_vente', 'ventes', 'sequences', 'dgi_sim_factures', 'dgi_sim_journal', 'certif_journal', 'paniers_attente',
                          'prestations', 'consultations', 'ordonnance_lignes', 'ordonnances', 'rendez_vous', 'files_tickets'] as $t) $db->exec("TRUNCATE TABLE $t");
                $db->exec('UPDATE dgi_sim_appareils SET compteur_total = 0, compteur_fv = 0, compteur_fa = 0');
                if (!empty($_POST['avec_catalogue'])) {
                    foreach (['mouvements_stock', 'lots', 'receptions', 'produits', 'categories'] as $t) $db->exec("TRUNCATE TABLE $t");
                } else {
                    $db->exec("DELETE FROM mouvements_stock WHERE type IN ('vente','retour')");
                }
                $db->exec('SET FOREIGN_KEY_CHECKS = 1');
                audit('reinitialisation', !empty($_POST['avec_catalogue']) ? 'Ventes + catalogue' : 'Ventes');
                flash('Données effacées : la boutique repart de zéro.', 'warning');
                break;
        }
    } catch (InvalidArgumentException $e) {
        flash($e->getMessage(), 'danger');
    } catch (PDOException $e) {
        flash(str_contains($e->getMessage(), 'Duplicate') ? 'Ce code de groupe existe déjà.' : 'Erreur base de données.', 'danger');
    }
    rediriger('admin/parametres.php#' . preg_replace('/[^a-z]/', '', (string) $section));
}

$p = parametres();
$groupes = $db->query('SELECT g.*, (SELECT COUNT(*) FROM produits WHERE groupe_taxe = g.code) nb FROM groupes_taxe g ORDER BY code')->fetchAll();
$logo = logo_url();
$couleur = $p['couleur_principale'] ?? '#047857';

layout_debut('Paramètres', 'parametres');
?>
<div class="row g-3">
    <div class="col-lg-3">
        <nav class="carte p-2 position-sticky" style="top:76px" aria-label="Sections des paramètres">
            <?php foreach (['identite' => ['shop', 'Identité'], 'modules' => ['grid', 'Activités (modules)'], 'apparence' => ['palette', 'Apparence'], 'ticket' => ['printer', 'Ticket de caisse'],
                            'ventes' => ['cart-check', 'Ventes & paiements'], 'sante' => ['heart-pulse', 'Pharmacie & clinique'], 'taxes' => ['percent', 'Fiscalité (taxes)'],
                            'reinitialiser' => ['exclamation-triangle', 'Données']] as $id => [$ic, $lib]): ?>
                <a class="d-flex align-items-center gap-2 px-3 py-2 rounded text-decoration-none text-body fw-semibold" href="#<?= $id ?>"><i class="bi bi-<?= $ic ?> text-secondary" aria-hidden="true"></i><?= $lib ?></a>
            <?php endforeach; ?>
            <hr class="my-2">
            <a class="d-flex align-items-center gap-2 px-3 py-2 rounded text-decoration-none text-body fw-semibold" href="<?= e(url('admin/dgi.php')) ?>"><i class="bi bi-patch-check text-secondary" aria-hidden="true"></i>Certification DGI</a>
            <a class="d-flex align-items-center gap-2 px-3 py-2 rounded text-decoration-none text-body fw-semibold" href="<?= e(url('admin/utilisateurs.php')) ?>"><i class="bi bi-people text-secondary" aria-hidden="true"></i>Utilisateurs</a>
        </nav>
    </div>

    <div class="col-lg-9 d-flex flex-column gap-3">
        <!-- Identité -->
        <section class="carte" id="identite" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-shop" aria-hidden="true"></i><h2>Identité de l'établissement</h2></div>
            <form method="post" enctype="multipart/form-data" class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="section" value="identite">
                <?php if (!$estSuper): ?><div class="alert alert-secondary small py-2 mb-3"><i class="bi bi-lock me-1" aria-hidden="true"></i>Réglé par l'éditeur du logiciel (<?= e(APP_EDITEUR) ?>) : contactez-le pour toute modification.</div><?php endif; ?><fieldset <?= $verrou ?>>
                <div class="row g-3">
                    <div class="col-md-8">
                        <div class="row g-3">
                            <div class="col-12"><label class="form-label" for="boutique_nom">Nom de l'établissement *</label>
                                <input class="form-control" id="boutique_nom" name="boutique_nom" required maxlength="150" value="<?= e($p['boutique_nom'] ?? '') ?>"></div>
                            <div class="col-12"><label class="form-label" for="boutique_slogan">Slogan <span class="text-secondary fw-normal">(facultatif)</span></label>
                                <input class="form-control" id="boutique_slogan" name="boutique_slogan" maxlength="150" value="<?= e($p['boutique_slogan'] ?? '') ?>"></div>
                            <div class="col-12"><label class="form-label" for="boutique_adresse">Adresse</label>
                                <input class="form-control" id="boutique_adresse" name="boutique_adresse" maxlength="255" value="<?= e($p['boutique_adresse'] ?? '') ?>"></div>
                            <div class="col-md-6"><label class="form-label" for="boutique_tel">Téléphone</label>
                                <input class="form-control" id="boutique_tel" name="boutique_tel" type="tel" maxlength="50" value="<?= e($p['boutique_tel'] ?? '') ?>"></div>
                            <div class="col-md-6"><label class="form-label" for="boutique_email">E-mail</label>
                                <input class="form-control" id="boutique_email" name="boutique_email" type="email" maxlength="100" value="<?= e($p['boutique_email'] ?? '') ?>"></div>
                            <div class="col-md-6"><label class="form-label" for="nif">NIF (numéro d'identification fiscale)</label>
                                <input class="form-control mono" id="nif" name="nif" maxlength="30" value="<?= e($p['nif'] ?? '') ?>">
                                <div class="form-text">Imprimé sur chaque facture et transmis à la DGI.</div></div>
                            <div class="col-md-6"><label class="form-label" for="rccm">RCCM</label>
                                <input class="form-control mono" id="rccm" name="rccm" maxlength="50" value="<?= e($p['rccm'] ?? '') ?>"></div>
                            <div class="col-12"><label class="form-label" for="facture_conditions">Factures clients (A4) : conditions de paiement par défaut</label>
                                <textarea class="form-control" id="facture_conditions" name="facture_conditions" rows="2" maxlength="500" placeholder="Paiement à 30 jours par virement ou chèque."><?= e($p['facture_conditions'] ?? '') ?></textarea></div>
                            <div class="col-12"><label class="form-label" for="facture_pied">Factures clients (A4) : pied de page</label>
                                <textarea class="form-control" id="facture_pied" name="facture_pied" rows="2" maxlength="500" placeholder="Banque, n° de compte (RIB), capital, mentions légales…"><?= e($p['facture_pied'] ?? '') ?></textarea></div>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <span class="form-label d-block">Logo</span>
                        <div class="border rounded d-grid place-items-center mb-2 bg-light" style="height:150px;display:grid;place-items:center">
                            <?php if ($logo): ?><img src="<?= e($logo) ?>" alt="Logo actuel" style="max-width:90%;max-height:130px;object-fit:contain">
                            <?php else: ?><span class="text-secondary small"><i class="bi bi-image fs-2 d-block text-center" aria-hidden="true"></i>Aucun logo</span><?php endif; ?>
                        </div>
                        <label class="form-label small" for="logo">Changer le logo</label>
                        <input class="form-control form-control-sm" type="file" id="logo" name="logo" accept="image/png,image/jpeg,image/webp">
                        <div class="form-text">PNG, JPEG ou WebP — 1 Mo max. Carré conseillé.</div>
                        <?php if ($logo): ?><div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="supprimer_logo" id="supprimer_logo" value="1"><label class="form-check-label small" for="supprimer_logo">Supprimer le logo</label></div><?php endif; ?>
                    </div>
                </div>
                <div class="text-end mt-3"><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer l'identité</button></div>
                </fieldset>
            </form>
        </section>

        <!-- Apparence -->
        <section class="carte" id="apparence" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-palette" aria-hidden="true"></i><h2>Apparence</h2></div>
            <form method="post" class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="section" value="apparence">
                <p class="text-secondary small mb-3">La couleur principale s'applique aux boutons, au menu, à la caisse et à l'écran de connexion. Elle est assombrie automatiquement si nécessaire pour rester lisible (contraste WCAG AA).</p>
                <div class="d-flex flex-wrap gap-2 mb-3" role="radiogroup" aria-label="Couleurs proposées">
                    <?php foreach (COULEURS as $hex => $nomC): ?>
                        <button type="button" class="btn p-0 border-2 rounded-circle pastille-couleur" data-c="<?= $hex ?>" title="<?= e($nomC) ?>" aria-label="<?= e($nomC) ?>"
                                style="width:40px;height:40px;background:<?= $hex ?>;border:3px solid <?= strtolower($couleur) === $hex ? 'var(--c-ink)' : 'transparent' ?>"></button>
                    <?php endforeach; ?>
                </div>
                <div class="row g-3 align-items-end">
                    <div class="col-auto"><label class="form-label" for="couleur_principale">Couleur personnalisée</label>
                        <input type="color" class="form-control form-control-color" id="couleur_principale" name="couleur_principale" value="<?= e($couleur) ?>" style="width:80px;height:44px"></div>
                    <div class="col">
                        <span class="form-label d-block">Aperçu</span>
                        <div class="d-flex flex-wrap gap-2 align-items-center" id="apercu">
                            <span class="btn text-white" id="ap-btn" style="background:<?= e($couleur) ?>">Encaisser</span>
                            <span class="pastille" id="ap-pastille" style="background:<?= e($couleur) ?>22;color:<?= e($couleur) ?>">Certifiée</span>
                        </div>
                    </div>
                    <div class="col-auto"><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Appliquer</button></div>
                </div>
            </form>
        </section>

        <!-- Ticket -->
        <section class="carte" id="ticket" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-printer" aria-hidden="true"></i><h2>Ticket de caisse</h2></div>
            <form method="post" class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="section" value="ticket">
                <?php if (!$estSuper): ?><div class="alert alert-secondary small py-2 mb-3"><i class="bi bi-lock me-1" aria-hidden="true"></i>Réglé par l'éditeur du logiciel (<?= e(APP_EDITEUR) ?>) : contactez-le pour toute modification.</div><?php endif; ?><fieldset <?= $verrou ?>>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="ticket_entete">Message d'en-tête</label>
                        <input class="form-control" id="ticket_entete" name="ticket_entete" maxlength="150" value="<?= e($p['ticket_entete'] ?? '') ?>"></div>
                    <div class="col-md-6"><label class="form-label" for="ticket_pied">Message de bas de ticket</label>
                        <input class="form-control" id="ticket_pied" name="ticket_pied" maxlength="255" value="<?= e($p['ticket_pied'] ?? '') ?>"></div>
                    <div class="col-12"><div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="ticket_auto_print" name="ticket_auto_print" <?= ($p['ticket_auto_print'] ?? '0') === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="ticket_auto_print">Imprimer automatiquement le ticket après chaque vente</label></div></div>
                    <div class="col-12"><label class="form-label" for="url_publique">Adresse publique de l'application <span class="text-secondary fw-normal">(facultatif)</span></label>
                        <input class="form-control mono" id="url_publique" name="url_publique" placeholder="http://192.168.1.10/caisse_boutique" value="<?= e($p['url_publique'] ?? '') ?>">
                        <div class="form-text">Utilisée dans le QR code de vérification. Mettez l'adresse IP du poste sur le réseau local pour qu'un téléphone puisse l'ouvrir.</div></div>
                </div>
                <div class="text-end mt-3"><a class="btn btn-outline-secondary me-2" href="<?= e(url('admin/ventes.php')) ?>">Voir un ticket</a><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button></div>
                </fieldset>
            </form>
        </section>

        <!-- Ventes -->
        <section class="carte" id="ventes" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-cart-check" aria-hidden="true"></i><h2>Ventes & paiements</h2></div>
            <form method="post" class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="section" value="ventes">
                <div class="row g-3">
                    <div class="col-md-3"><label class="form-label" for="devise">Devise</label>
                        <input class="form-control" id="devise" name="devise" maxlength="10" required value="<?= e($p['devise'] ?? 'FCFA') ?>"></div>
                    <div class="col-md-9"><label class="form-label" for="operateurs_mm">Opérateurs Mobile Money</label>
                        <input class="form-control" id="operateurs_mm" name="operateurs_mm" value="<?= e($p['operateurs_mm'] ?? '') ?>">
                        <div class="form-text">Séparés par des virgules. Ils apparaissent comme boutons à la caisse.</div></div>
                    <div class="col-md-6"><label class="form-label" for="ean_poids_prefixes">Préfixes des étiquettes balance</label>
                        <input class="form-control mono" id="ean_poids_prefixes" name="ean_poids_prefixes" value="<?= e($p['ean_poids_prefixes'] ?? '') ?>">
                        <div class="form-text">Codes EAN-13 « 2X PLU POIDS » imprimés par la balance (par défaut 20 à 29).</div></div>
                    <div class="col-md-6 d-flex align-items-center"><div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" role="switch" id="stock_negatif" name="stock_negatif" <?= ($p['stock_negatif'] ?? '1') === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="stock_negatif">Autoriser la vente même si le stock informatique est épuisé<br><span class="text-secondary small">Recommandé : l'article est physiquement présent à la caisse.</span></label></div></div>
                </div>
                <div class="text-end mt-3"><button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button></div>
            </form>
        </section>

        <!-- Activités -->
        <section class="carte" id="modules" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-grid" aria-hidden="true"></i><h2>Activités de l'établissement</h2></div>
            <form method="post" class="carte-corps">
                <?= csrf_field() ?><input type="hidden" name="section" value="modules">
                <?php if (!$estSuper): ?><div class="alert alert-secondary small py-2 mb-3"><i class="bi bi-lock me-1" aria-hidden="true"></i>Réglé par l'éditeur du logiciel (<?= e(APP_EDITEUR) ?>) : contactez-le pour toute modification.</div><?php endif; ?><fieldset <?= $verrou ?>>
                <p class="text-secondary small">Chaque activité dispose de sa caisse, de ses écrans et de ses menus. Toutes émettent des factures normalisées certifiées par le même canal (MCF ou API e-MCF), dans une numérotation et une chaîne d'intégrité uniques.</p>
                <?php $actifs = modules_actifs(); foreach (MODULES as $m => [$lib, $ic]): ?>
                <div class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" role="switch" name="modules[]" value="<?= $m ?>" id="mod-<?= $m ?>" <?= in_array($m, $actifs, true) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="mod-<?= $m ?>"><i class="bi bi-<?= $ic ?> me-1" aria-hidden="true"></i><strong><?= e($lib) ?></strong></label></div>
                <?php endforeach; ?>
                <div class="row g-3 mt-1">
                    <div class="col-md-6"><label class="form-label" for="editeur_contact">Contact de l'éditeur (assistance)</label>
                        <input class="form-control" id="editeur_contact" name="editeur_contact" maxlength="255" placeholder="Téléphone, e-mail…" value="<?= e($p['editeur_contact'] ?? '') ?>">
                        <div class="form-text">Affiché sur la page « module non activé ».</div></div>
                    <div class="col-md-6"><label class="form-label" for="module_inactif_message">Message « module non activé »</label>
                        <textarea class="form-control" id="module_inactif_message" name="module_inactif_message" rows="2" maxlength="500" placeholder="Ex. : Ce module est disponible sur abonnement."><?= e($p['module_inactif_message'] ?? '') ?></textarea>
                        <div class="form-text">Texte libre présenté à l'utilisateur qui ouvre un module non activé.</div></div>
                </div>
                <button class="btn btn-primary mt-3"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button>
                </fieldset>
            </form>
        </section>

        <!-- Pharmacie & clinique -->
        <section class="carte" id="sante" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-heart-pulse" aria-hidden="true"></i><h2>Pharmacie & clinique</h2></div>
            <form method="post" class="carte-corps row g-3">
                <?= csrf_field() ?><input type="hidden" name="section" value="sante">
                <div class="col-md-4"><label class="form-label" for="pharma_alerte_jours">Alerte de péremption (jours)</label>
                    <input class="form-control" type="number" min="7" max="730" id="pharma_alerte_jours" name="pharma_alerte_jours" value="<?= e($p['pharma_alerte_jours'] ?? 90) ?>">
                    <div class="form-text">Les lots qui périment dans ce délai sont signalés.</div></div>
                <div class="col-md-8"><label class="form-label" for="clinique_mention_recu">Mention sur les reçus de la clinique</label>
                    <input class="form-control" id="clinique_mention_recu" name="clinique_mention_recu" maxlength="255" value="<?= e($p['clinique_mention_recu'] ?? '') ?>"></div>
                <div class="col-md-4"><label class="form-label" for="pharma_client_defaut">Client par défaut (pharmacie)</label>
                    <input class="form-control" id="pharma_client_defaut" name="pharma_client_defaut" maxlength="150" value="<?= e($p['pharma_client_defaut'] ?? 'Client 1') ?>">
                    <div class="form-text">Nom porté sur la facture quand le client ne donne pas le sien.</div></div>
                <div class="col-md-8 d-flex flex-column justify-content-center gap-2">
                    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="pharma_ordonnance_bloquante" name="pharma_ordonnance_bloquante" <?= ($p['pharma_ordonnance_bloquante'] ?? '0') === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="pharma_ordonnance_bloquante">Bloquer la vente d'un médicament sur ordonnance sans prescripteur</label>
                        <div class="form-text">Désactivé : la caisse affiche un avertissement, la vente passe et l'écart est inscrit au journal d'audit.</div></div>
                    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="annulation_caissier" name="annulation_caissier" <?= ($p['annulation_caissier'] ?? '1') === '1' ? 'checked' : '' ?>>
                        <label class="form-check-label" for="annulation_caissier">Les caissiers peuvent annuler une facture (facture d'avoir certifiée, motif obligatoire)</label></div>
                </div>
                <div class="col-12"><div class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="clinique_medecin_obligatoire" name="clinique_medecin_obligatoire" <?= ($p['clinique_medecin_obligatoire'] ?? '1') === '1' ? 'checked' : '' ?>>
                    <label class="form-check-label" for="clinique_medecin_obligatoire">Médecin obligatoire à l'enregistrement d'une consultation</label></div></div>
                <div class="col-12 d-flex flex-wrap gap-2">
                    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('admin/partenaires.php')) ?>"><i class="bi bi-building-check me-1" aria-hidden="true"></i>Partenaires (tiers payant)</a>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('admin/files.php')) ?>"><i class="bi bi-people me-1" aria-hidden="true"></i>Files d'attente</a>
                    <a class="btn btn-outline-secondary btn-sm" href="<?= e(url('clinique/actes.php')) ?>"><i class="bi bi-list-check me-1" aria-hidden="true"></i>Actes & tarifs</a>
                    <button class="btn btn-primary ms-auto"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button>
                </div>
            </form>
        </section>

        <!-- Taxes -->
        <section class="carte" id="taxes" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-percent" aria-hidden="true"></i><h2>Fiscalité — groupes de taxe</h2></div>
            <form method="post">
                <?= csrf_field() ?><input type="hidden" name="section" value="taxes">
                <div class="carte-corps pb-0"><?php if (!$estSuper): ?><div class="alert alert-secondary small py-2 mb-3"><i class="bi bi-lock me-1" aria-hidden="true"></i>Réglé par l'éditeur du logiciel (<?= e(APP_EDITEUR) ?>) : contactez-le pour toute modification.</div><?php endif; ?></div><fieldset <?= $verrou ?>>
                <div class="table-responsive"><table class="table align-middle">
                    <thead><tr><th>Groupe</th><th>Libellé</th><th style="width:130px">Taux (%)</th><th class="num">Produits</th><th>Actif</th></tr></thead>
                    <tbody>
                    <?php foreach ($groupes as $g): ?>
                        <tr>
                            <td><span class="tag-taxe"><?= e($g['code']) ?></span></td>
                            <td><input class="form-control form-control-sm" name="g[<?= e($g['code']) ?>][libelle]" value="<?= e($g['libelle']) ?>" aria-label="Libellé du groupe <?= e($g['code']) ?>"></td>
                            <td><input class="form-control form-control-sm text-end" name="g[<?= e($g['code']) ?>][taux]" inputmode="decimal" value="<?= e(rtrim(rtrim($g['taux'], '0'), '.')) ?>" aria-label="Taux du groupe <?= e($g['code']) ?>"></td>
                            <td class="num"><?= (int) $g['nb'] ?></td>
                            <td><input class="form-check-input" type="checkbox" name="g[<?= e($g['code']) ?>][actif]" <?= $g['actif'] ? 'checked' : '' ?> aria-label="Groupe <?= e($g['code']) ?> actif"></td>
                        </tr>
                    <?php endforeach; ?>
                        <tr class="table-light">
                            <td><input class="form-control form-control-sm text-center" name="nouveau_code" maxlength="1" placeholder="D" style="width:52px" aria-label="Lettre du nouveau groupe"></td>
                            <td><input class="form-control form-control-sm" name="nouveau_libelle" placeholder="Nouveau groupe (facultatif)" aria-label="Libellé du nouveau groupe"></td>
                            <td><input class="form-control form-control-sm text-end" name="nouveau_taux" inputmode="decimal" placeholder="0" aria-label="Taux du nouveau groupe"></td>
                            <td colspan="2"></td>
                        </tr>
                    </tbody>
                </table></div>
                <div class="carte-corps pt-0 d-flex flex-wrap gap-2 align-items-center">
                    <div class="text-secondary small flex-grow-1"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Les prix de vente sont TTC. Alignez les lettres et taux sur la nomenclature officielle de la DGI.</div>
                    <button class="btn btn-primary"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer</button>
                </div>
                </fieldset>
            </form>
        </section>

        <!-- Données -->
        <section class="carte border-danger-subtle" id="reinitialiser" style="scroll-margin-top:76px">
            <div class="carte-tete"><i class="bi bi-exclamation-triangle text-danger" aria-hidden="true"></i><h2>Données — repartir de zéro avant la mise en service</h2></div>
            <form method="post" class="carte-corps" data-confirm="Effacer définitivement les données ? Cette action est irréversible.">
                <?= csrf_field() ?><input type="hidden" name="section" value="reinitialiser">
                <?php if (!$estSuper): ?><div class="alert alert-secondary small py-2 mb-3"><i class="bi bi-lock me-1" aria-hidden="true"></i>Réglé par l'éditeur du logiciel (<?= e(APP_EDITEUR) ?>) : contactez-le pour toute modification.</div><?php endif; ?><fieldset <?= $verrou ?>>
                <p class="mb-2">Efface les factures de démonstration de toutes les activités (y compris les factures clients) (ventes, consultations, ordonnances, files d'attente), remet les numéros et les compteurs des appareils simulés à zéro. Les paramètres, utilisateurs, patients et partenaires sont conservés.</p>
                <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>À n'utiliser qu'avant la mise en service : en exploitation réelle, une facture certifiée ne doit jamais être supprimée (on l'annule par un avoir).</div>
                <div class="form-check mb-3"><input class="form-check-input" type="checkbox" name="avec_catalogue" id="avec_catalogue" value="1">
                    <label class="form-check-label" for="avec_catalogue">Effacer aussi les produits, médicaments, lots, réceptions, catégories et mouvements de stock</label></div>
                <div class="row g-2 align-items-end">
                    <div class="col-sm-5"><label class="form-label" for="confirmation">Tapez <strong>EFFACER</strong> pour confirmer</label>
                        <input class="form-control" id="confirmation" name="confirmation" autocomplete="off" required pattern="EFFACER"></div>
                    <div class="col-auto"><button class="btn btn-danger"><i class="bi bi-trash3 me-1" aria-hidden="true"></i>Effacer les données</button></div>
                </div>
                </fieldset>
            </form>
        </section>
    </div>
</div>
<?php layout_fin(<<<'JS'
<script>
(() => {
    const input = document.getElementById('couleur_principale');
    const maj = (c) => {
        document.getElementById('ap-btn').style.background = c;
        const p = document.getElementById('ap-pastille'); p.style.background = c + '22'; p.style.color = c;
        document.querySelectorAll('.pastille-couleur').forEach(b => b.style.borderColor = b.dataset.c === c.toLowerCase() ? 'var(--c-ink)' : 'transparent');
    };
    input.addEventListener('input', () => maj(input.value));
    document.querySelectorAll('.pastille-couleur').forEach(b => b.addEventListener('click', () => { input.value = b.dataset.c; maj(b.dataset.c); }));
})();
</script>
JS);
