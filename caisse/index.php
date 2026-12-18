<?php
/**
 * Écran de caisse — alimentation (défaut) ou pharmacie (?module=pharmacie).
 * Conçu pour la vitesse : scanner → (quantité) → F8 encaisser → Entrée → ticket certifié → client suivant.
 * Pharmacie : patient & tiers payant (F6), ordonnance de la clinique (F7), ordonnance obligatoire
 * pour les produits listés, sortie des lots FEFO, file d'attente du comptoir.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/file_attente.php';
$module = ($_GET['module'] ?? '') === 'pharmacie' ? 'pharmacie' : 'alimentation';
$u  = exiger_perm("caisse.$module");
$db = getDB();
$pharma = $module === 'pharmacie';

$st = $db->prepare('SELECT p.*, c.couleur FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id
                    WHERE p.actif = 1 AND p.touche_rapide = 1 AND p.module = :m ORDER BY p.nom LIMIT 24');
$st->execute([':m' => $module]);
$rapides = $st->fetchAll();
$taux = array_map(fn($g) => (float) $g['taux'], groupes_taxe(true));
$logo = logo_url();
$partenaires = $pharma ? $db->query('SELECT id, nom, taux_couverture FROM partenaires WHERE actif = 1 ORDER BY nom')->fetchAll() : [];
$fileActive = (bool) array_filter(services_file(), fn($s) => $s['module'] === $module);
$autres = array_values(array_filter(['alimentation', 'pharmacie'], fn($m) => $m !== $module && peut("caisse.$m")));

$config = [
    'csrf'      => csrf_token(),
    'api'       => url('caisse/api.php'),
    'ticket'    => url('caisse/ticket.php'),
    'login'     => url('auth/login.php'),
    'module'    => $module,
    'devise'    => devise(),
    'taux'      => $taux,
    'autoPrint' => param('ticket_auto_print', '0') === '1',
    'userId'    => $u['id'],
    'file'      => $fileActive,
    'encaisser' => peut('caisse.encaisser'),          // false : vendeur → « Envoyer à la caisse »
    'annuler'   => peut('ventes.annuler'),
    'ordoBloquante' => param('pharma_ordonnance_bloquante', '0') === '1',
    'clientDefaut'  => $pharma ? (string) param('pharma_client_defaut', 'Client 1') : '',
    'bon'       => url('caisse/bon.php'),
    'partenaires' => array_map(fn($p) => ['id' => (int) $p['id'], 'nom' => $p['nom'], 'taux' => (float) $p['taux_couverture']], $partenaires),
    'rapides'   => array_map(fn($p) => [
        'id' => (int) $p['id'], 'nom' => $p['nom'], 'code_barre' => $p['code_barre'], 'prix' => (float) $p['prix_vente'],
        'unite' => $p['unite'], 'poids' => (bool) $p['vendu_au_poids'], 'groupe' => $p['groupe_taxe'], 'couleur' => $p['couleur'],
        'ordonnance' => (bool) $p['ordonnance_requise'],
    ], $rapides),
];
$encaisser = peut('caisse.encaisser');
$titre = ($pharma ? 'Comptoir pharmacie' : 'Caisse') . ($encaisser ? '' : ' — vendeur');
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($titre) ?> — <?= e(param('boutique_nom', APP_NOM)) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>?v=<?= e(APP_VERSION) ?>">
<?= theme_css() ?>
</head>
<body>
<div class="pos">
    <!-- Barre du haut -->
    <header class="pos-top">
        <div class="marque">
            <span class="logo"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><i class="bi bi-<?= $pharma ? 'capsule' : 'basket2-fill' ?>" aria-hidden="true"></i><?php endif; ?></span>
            <span class="d-none d-md-inline"><?= e(param('boutique_nom', APP_NOM)) ?> <small class="text-secondary fw-normal">· <?= e($titre) ?></small></span>
        </div>
        <div class="meta">
            <span><i class="bi bi-person-circle me-1" aria-hidden="true"></i><strong><?= e($u['prenom'] . ' ' . $u['nom']) ?></strong></span>
            <span id="horloge" class="num" aria-live="off"></span>
        </div>
        <div class="droite">
            <?php if ($fileActive): ?>
                <span class="d-inline-flex align-items-center gap-2" id="file-widget">
                    <span class="ticket-file" id="file-courant" hidden></span>
                    <button class="btn-top" type="button" id="btn-file-appeler" title="Appeler le client suivant de la file"><i class="bi bi-megaphone" aria-hidden="true"></i><span class="d-none d-xl-inline">Suivant</span> <span class="badge text-bg-warning" id="file-nb">0</span> <span class="kbd">F11</span></button>
                </span>
            <?php endif; ?>
            <?php if ($encaisser): ?>
                <button class="btn-top" type="button" id="btn-a-encaisser" title="Paniers envoyés par les vendeurs"><i class="bi bi-inboxes" aria-hidden="true"></i><span class="d-none d-lg-inline">À encaisser</span> <span class="badge text-bg-warning" id="a-encaisser-nb">0</span> <span class="kbd">F12</span></button>
            <?php endif; ?>
            <?php if (peut('factures.situation')): ?>
                <a class="btn-top" href="<?= e(url('factures/index.php?module=' . $module)) ?>"><i class="bi bi-receipt-cutoff" aria-hidden="true"></i><span class="d-none d-lg-inline">Factures</span></a>
            <?php endif; ?>
            <span class="dgi-etat" id="dgi-etat" title="État de la certification" role="status">DGI…</span>
            <button class="btn-top" type="button" id="btn-journee"><i class="bi bi-receipt" aria-hidden="true"></i><span class="d-none d-lg-inline">Ma journée</span> <span class="kbd">F10</span></button>
            <?php foreach ($autres as $m): ?>
                <a class="btn-top" href="<?= e(url('caisse/index.php' . ($m === 'pharmacie' ? '?module=pharmacie' : ''))) ?>"><i class="bi bi-<?= MODULES[$m][1] ?>" aria-hidden="true"></i><span class="d-none d-lg-inline"><?= e(MODULES[$m][0]) ?></span></a>
            <?php endforeach; ?>
            <?php if (menu_gestion()): ?>
                <a class="btn-top" href="<?= e(url(page_gestion())) ?>"><i class="bi bi-grid" aria-hidden="true"></i><span class="d-none d-lg-inline">Gestion</span></a>
            <?php endif; ?>
            <form method="post" action="<?= e(url('auth/logout.php')) ?>" class="m-0">
                <?= csrf_field() ?>
                <button class="btn-top" type="submit" aria-label="Se déconnecter"><i class="bi bi-box-arrow-right" aria-hidden="true"></i><span class="d-none d-lg-inline">Quitter</span></button>
            </form>
        </div>
    </header>

    <div class="pos-corps">
        <!-- Colonne gauche : scan + ticket -->
        <section class="pos-gauche" aria-label="Ticket en cours">
            <div class="scan">
                <div class="scan-champ">
                    <i class="bi bi-upc-scan" aria-hidden="true"></i>
                    <label for="scan" class="visually-hidden">Scanner un code-barres ou rechercher un article</label>
                    <input id="scan" type="text" autocomplete="off" spellcheck="false" autofocus
                           placeholder="<?= $pharma ? 'Scannez la boîte ou tapez le nom / la DCI…' : 'Scannez un article ou tapez son nom…' ?>" aria-describedby="scan-aide"
                           role="combobox" aria-expanded="false" aria-controls="suggestions" aria-autocomplete="list">
                    <span class="scan-mult" id="scan-mult" hidden></span>
                </div>
                <div class="scan-aide" id="scan-aide">
                    <span><span class="kbd">3*</span> puis scan = quantité 3</span>
                    <span><span class="kbd">+ −</span> quantité</span>
                    <span><span class="kbd">F4</span> quantité</span>
                    <?php if ($pharma): ?><span><span class="kbd">F6</span> patient / assurance</span><span><span class="kbd">F7</span> ordonnance</span><?php endif; ?>
                    <span><span class="kbd">F3</span> mettre en attente</span>
                    <span><span class="kbd">F8</span> <?= $encaisser ? 'encaisser' : 'envoyer à la caisse' ?></span>
                </div>
                <div class="suggestions" id="suggestions" role="listbox" aria-label="Articles trouvés" hidden></div>
            </div>

            <?php if ($pharma): ?>
            <div class="pos-patient" id="pos-patient" aria-live="polite"></div>
            <?php endif; ?>

            <div class="flash-scan" id="flash" role="status" aria-live="polite">
                <i class="bi bi-info-circle" aria-hidden="true"></i><span>Prêt à scanner.</span>
            </div>

            <div class="ticket">
                <div class="ticket-tete" aria-hidden="true">
                    <span class="c-n">#</span><span>Article</span><span class="c-pu text-end">Prix unit.</span><span class="text-center">Quantité</span><span class="text-end">Total</span><span></span>
                </div>
                <div class="ticket-lignes" id="lignes" role="list"></div>
                <div class="ticket-vide" id="ticket-vide">
                    <div><i class="bi bi-upc-scan" aria-hidden="true"></i><strong>Aucun article</strong><?= $pharma ? 'Scannez le premier produit ou chargez une ordonnance (F7).' : 'Scannez le premier produit pour commencer la vente.' ?></div>
                </div>
            </div>
        </section>

        <!-- Colonne droite : total + actions + touches rapides -->
        <aside class="pos-droite" aria-label="Paiement">
            <div class="total-box" aria-live="polite">
                <div class="ligne-tot"><span>Articles</span><span id="t-nb">0</span></div>
                <div class="ligne-tot"><span>Total HT</span><span id="t-ht">0</span></div>
                <div class="ligne-tot"><span>TVA</span><span id="t-tva">0</span></div>
                <div class="ligne-tot" id="t-tp-zone" hidden><span>Total TTC</span><span id="t-total">0</span></div>
                <div class="ligne-tot" id="t-pec-zone" hidden><span id="t-pec-lib">Part assurance</span><span id="t-pec">0</span></div>
                <div class="grand"><span id="t-lib">À PAYER</span><output id="t-ttc">0</output></div>
            </div>
            <button class="btn btn-primary btn-encaisser" id="btn-encaisser" type="button" disabled>
                <?php if ($encaisser): ?><i class="bi bi-cash-coin" aria-hidden="true"></i> Encaisser<?php else: ?><i class="bi bi-send" aria-hidden="true"></i> Envoyer à la caisse<?php endif; ?> <span class="kbd">F8</span>
            </button>
            <div class="actions-pos">
                <button type="button" id="btn-qte" disabled><i class="bi bi-123" aria-hidden="true"></i>Quantité <span class="kbd">F4</span></button>
                <button type="button" id="btn-suppr" class="danger" disabled><i class="bi bi-x-lg" aria-hidden="true"></i>Retirer <span class="kbd">Suppr</span></button>
                <button type="button" id="btn-annuler" class="danger" disabled><i class="bi bi-trash3" aria-hidden="true"></i>Annuler <span class="kbd">F9</span></button>
                <?php if ($pharma): ?>
                    <button type="button" id="btn-patient"><i class="bi bi-person-vcard" aria-hidden="true"></i>Patient / assur. <span class="kbd">F6</span></button>
                    <button type="button" id="btn-ordonnance"><i class="bi bi-file-medical" aria-hidden="true"></i>Ordonnance <span class="kbd">F7</span></button>
                <?php endif; ?>
                <button type="button" id="btn-attente"><i class="bi bi-pause-circle" aria-hidden="true"></i><span id="lib-attente">Attente</span> <span class="kbd">F3</span></button>
            </div>
            <div class="rapides">
                <h2>Touches rapides<?= $pharma ? '' : ' — articles sans code-barres' ?></h2>
                <div class="rapides-grille" id="rapides"></div>
            </div>
        </aside>
    </div>
</div>

<!-- Modale paiement -->
<div class="modal fade" id="m-paiement" tabindex="-1" aria-labelledby="m-paiement-titre" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-paiement-titre">Encaissement</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body" id="pay-saisie">
                <div class="pay-total"><small id="pay-lib">Total à payer</small><output id="pay-total">0</output><div class="text-secondary small" id="pay-tp"></div></div>
                <div id="pay-modes-zone">
                <div class="modes" role="radiogroup" aria-label="Mode de paiement" <?= $pharma ? 'style="grid-template-columns:repeat(4,1fr)"' : '' ?>>
                    <button type="button" class="mode" role="radio" data-mode="especes" aria-checked="true"><i class="bi bi-cash-stack" aria-hidden="true"></i>Espèces</button>
                    <button type="button" class="mode" role="radio" data-mode="mobile_money" aria-checked="false"><i class="bi bi-phone" aria-hidden="true"></i>Mobile Money</button>
                    <button type="button" class="mode" role="radio" data-mode="carte" aria-checked="false"><i class="bi bi-credit-card" aria-hidden="true"></i>Carte</button>
                    <?php if ($pharma): ?><button type="button" class="mode" role="radio" data-mode="cheque" aria-checked="false"><i class="bi bi-bank" aria-hidden="true"></i>Chèque</button><?php endif; ?>
                </div>

                <div data-panneau="especes">
                    <label for="pay-recu" class="form-label">Montant reçu du client</label>
                    <input id="pay-recu" class="form-control champ-montant" inputmode="numeric" autocomplete="off">
                    <div class="billets" id="billets" aria-label="Montants rapides"></div>
                    <div class="rendu" id="pay-rendu" aria-live="polite"><span>Monnaie à rendre</span><output>0</output></div>
                </div>

                <div data-panneau="mobile_money" hidden>
                    <p class="form-label">Opérateur</p>
                    <div class="operateurs" role="radiogroup" aria-label="Opérateur Mobile Money">
                        <?php foreach ([...operateurs_mobile_money(), 'Autre'] as $op): ?>
                            <button type="button" role="radio" aria-checked="false" data-op="<?= e($op) ?>"><?= e($op) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <label for="pay-ref-mm" class="form-label mt-3">Référence de la transaction <span class="text-secondary fw-normal">(facultatif)</span></label>
                    <input id="pay-ref-mm" class="form-control form-control-lg" autocomplete="off" maxlength="60">
                </div>

                <div data-panneau="carte" hidden>
                    <label for="pay-ref-cb" class="form-label">N° d'autorisation du terminal <span class="text-secondary fw-normal">(facultatif)</span></label>
                    <input id="pay-ref-cb" class="form-control form-control-lg" autocomplete="off" maxlength="60">
                </div>
                <div data-panneau="cheque" hidden>
                    <label for="pay-ref-ch" class="form-label">N° du chèque et banque</label>
                    <input id="pay-ref-ch" class="form-control form-control-lg" autocomplete="off" maxlength="60">
                </div>
                </div>
                <div class="alert alert-info mb-0" id="pay-tp-seul" hidden><i class="bi bi-shield-check me-1" aria-hidden="true"></i>Prise en charge à 100 % : rien à encaisser auprès du patient. La facture sera certifiée avec un règlement « tiers payant ».</div>

                <details class="mt-3" id="details-client">
                    <summary class="form-label"><?= $pharma ? 'Client : <strong>' . e((string) param('pharma_client_defaut', 'Client 1')) . '</strong> — préciser le nom si le client le demande' : 'Facture nominative (client professionnel)' ?></summary>
                    <div class="row g-2 mt-1">
                        <div class="col-md-7"><label for="client-nom" class="form-label">Nom / raison sociale</label><input id="client-nom" class="form-control" maxlength="150"></div>
                        <div class="col-md-5"><label for="client-nif" class="form-label">NIF</label><input id="client-nif" class="form-control" maxlength="30"></div>
                    </div>
                </details>
                <div class="alert alert-warning mt-3 mb-0 py-2" id="pay-sans-ordo" hidden><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Médicament sur ordonnance délivré <strong>sans ordonnance</strong> : la vente est autorisée et sera signalée au journal.</div>
                <div class="alert alert-danger mt-3 mb-0" id="pay-erreur" role="alert" hidden></div>
            </div>

            <div class="modal-body" id="pay-traitement" hidden>
                <div class="etape">
                    <div class="spinner-border text-success mb-3" style="width:3.5rem;height:3.5rem" role="status"><span class="visually-hidden">Traitement…</span></div>
                    <h3>Enregistrement et certification…</h3>
                    <p class="text-secondary mb-0" id="trait-canal">Transmission de la facture pour certification.</p>
                </div>
            </div>

            <div class="modal-body" id="pay-fin" hidden>
                <div class="etape">
                    <div class="icone ok" id="fin-icone"><i class="bi bi-check-lg" aria-hidden="true"></i></div>
                    <h3 id="fin-titre">Vente validée</h3>
                    <p class="mb-1 text-secondary" id="fin-numero"></p>
                    <div id="fin-rendu-zone"><div class="text-secondary fw-semibold mt-3">Monnaie à rendre</div><div class="rendu-final" id="fin-rendu">0</div></div>
                    <div class="mt-3" id="fin-dgi"></div>
                </div>
            </div>

            <div class="modal-footer" id="pay-pied">
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Retour <span class="kbd">Échap</span></button>
                <button type="button" class="btn btn-primary btn-lg px-5" id="btn-valider"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Valider le paiement <span class="kbd">Entrée</span></button>
            </div>
            <div class="modal-footer" id="fin-pied" hidden>
                <button type="button" class="btn btn-outline-secondary btn-lg" id="btn-imprimer"><i class="bi bi-printer me-1" aria-hidden="true"></i>Imprimer <span class="kbd">P</span></button>
                <button type="button" class="btn btn-primary btn-lg px-5" id="btn-nouvelle"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Client suivant <span class="kbd">Entrée</span></button>
            </div>
        </div>
    </div>
</div>

<!-- Modale quantité / poids -->
<div class="modal fade" id="m-qte" tabindex="-1" aria-labelledby="m-qte-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="f-qte">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-qte-titre">Quantité</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <p class="fw-bold mb-2" id="qte-produit"></p>
                <label for="qte-val" class="form-label" id="qte-label">Quantité</label>
                <input id="qte-val" class="form-control champ-montant" inputmode="decimal" autocomplete="off" required>
                <div class="billets" id="qte-rapides"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Annuler</button>
                <button class="btn btn-primary btn-lg px-4">Valider <span class="kbd">Entrée</span></button>
            </div>
        </form>
    </div>
</div>

<!-- Modale confirmation (annulation du ticket) -->
<div class="modal fade" id="m-confirm" tabindex="-1" aria-labelledby="m-confirm-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body etape">
                <div class="icone attente"><i class="bi bi-trash3" aria-hidden="true"></i></div>
                <h3 id="m-confirm-titre">Annuler le ticket en cours ?</h3>
                <p class="text-secondary mb-0">Tous les articles scannés seront retirés. Aucune facture n'est émise.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Non, garder</button>
                <button type="button" class="btn btn-danger btn-lg" id="btn-confirm-annuler">Oui, annuler</button>
            </div>
        </div>
    </div>
</div>

<!-- Modale « Ma journée » -->
<div class="modal fade" id="m-journee" tabindex="-1" aria-labelledby="m-journee-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-journee-titre">Ma journée — <?= e(date('d/m/Y')) ?></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body" id="journee-corps"><div class="text-center p-4"><div class="spinner-border text-success" role="status"></div></div></div>
        </div>
    </div>
</div>

<!-- Modale paniers en attente -->
<div class="modal fade" id="m-attente" tabindex="-1" aria-labelledby="m-attente-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-attente-titre">Paniers en attente</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <form class="d-flex gap-2 mb-3" id="f-attente">
                    <label for="attente-lib" class="visually-hidden">Nom du client</label>
                    <input id="attente-lib" class="form-control form-control-lg" maxlength="150" placeholder="Nom du client (ex. Mme Rabi — va chercher l'argent)">
                    <button class="btn btn-primary btn-lg text-nowrap" id="btn-attente-mettre"><i class="bi bi-pause-circle me-1" aria-hidden="true"></i>Mettre le ticket en attente</button>
                </form>
                <div id="attente-liste"></div>
            </div>
        </div>
    </div>
</div>

<!-- Modale « À encaisser » : paniers envoyés par les vendeurs (caissier) -->
<div class="modal fade" id="m-caisse" tabindex="-1" aria-labelledby="m-caisse-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-caisse-titre"><i class="bi bi-inboxes me-1" aria-hidden="true"></i>Paniers à encaisser</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <form class="d-flex gap-2 mb-3" id="f-bon">
                    <label for="bon-num" class="visually-hidden">N° du bon</label>
                    <input id="bon-num" class="form-control form-control-lg mono" inputmode="numeric" placeholder="N° du bon donné par le client" autocomplete="off">
                    <button class="btn btn-primary btn-lg text-nowrap"><i class="bi bi-cash-coin me-1" aria-hidden="true"></i>Encaisser</button>
                </form>
                <div id="caisse-liste"></div>
            </div>
        </div>
    </div>
</div>

<!-- Modale : panier envoyé à la caisse (vendeur) -->
<div class="modal fade" id="m-envoye" tabindex="-1" aria-labelledby="m-envoye-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-body etape">
                <div class="icone ok"><i class="bi bi-send-check" aria-hidden="true"></i></div>
                <h3 id="m-envoye-titre">Panier envoyé à la caisse</h3>
                <div class="text-secondary">Bon n°</div>
                <div class="rendu-final mono" id="envoye-num">—</div>
                <p class="mb-0" id="envoye-info"></p>
                <p class="text-secondary small mt-2 mb-0">Le client donne ce numéro à la caisse, paie et reçoit sa facture certifiée.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-lg" id="btn-bon-imprimer"><i class="bi bi-printer me-1" aria-hidden="true"></i>Imprimer le bon <span class="kbd">P</span></button>
                <button type="button" class="btn btn-primary btn-lg px-4" data-bs-dismiss="modal">Client suivant <span class="kbd">Entrée</span></button>
            </div>
        </div>
    </div>
</div>

<!-- Modale : annuler une facture (facture d'avoir) -->
<div class="modal fade" id="m-annul" tabindex="-1" aria-labelledby="m-annul-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="f-annul">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-annul-titre">Annuler la facture <span class="mono" id="annul-num"></span></h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <p class="text-secondary">Une <strong>facture d'avoir</strong> du même montant est émise et certifiée ; les articles reviennent en stock. Une facture certifiée n'est jamais supprimée.</p>
                <label for="annul-motif" class="form-label">Motif *</label>
                <select id="annul-motif-type" class="form-select mb-2" aria-label="Motif de l'annulation">
                    <option value="" selected disabled>— Choisir le motif —</option><option>Erreur de saisie</option><option>Retour de marchandise</option><option>Client a renoncé à l'achat</option><option>Erreur de prix ou de quantité</option><option>Facture établie au mauvais client</option><option value="autre">Autre (préciser)</option>
                </select>
                <input id="annul-motif" class="form-control" maxlength="200" placeholder="Précision (facultatif ; obligatoire pour « Autre »)" aria-label="Précision du motif">
                <div class="form-text">Le motif est imprimé sur la facture d'avoir et enregistré au journal.</div>
                <div class="alert alert-danger mt-3 mb-0" id="annul-erreur" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Retour</button>
                <button class="btn btn-danger btn-lg" id="btn-annul-ok"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Annuler la facture</button>
            </div>
        </form>
    </div>
</div>

<?php if ($pharma): ?>
<!-- Modale patient / assurance / prescription -->
<div class="modal fade" id="m-patient" tabindex="-1" aria-labelledby="m-patient-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form class="modal-content" id="f-patient" autocomplete="off">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-patient-titre">Patient, assurance et prescription</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <div class="position-relative mb-2">
                    <label for="pat-q" class="form-label">Patient <span class="text-secondary fw-normal">— nom, téléphone, n° de dossier ou d'assuré</span></label>
                    <div class="input-group">
                        <input id="pat-q" class="form-control form-control-lg" role="combobox" aria-expanded="false" aria-controls="pat-res">
                        <button class="btn btn-outline-secondary" type="button" id="pat-nouveau"><i class="bi bi-person-plus" aria-hidden="true"></i> Nouveau</button>
                    </div>
                    <div class="recherche-liste" id="pat-res" role="listbox" hidden></div>
                </div>
                <div id="pat-choisi" class="alert alert-info py-2 d-flex align-items-center gap-2" hidden></div>
                <fieldset id="pat-creation" class="border rounded p-3 mb-3" hidden>
                    <legend class="form-label fs-6 float-none w-auto px-1 mb-0">Nouveau patient</legend>
                    <div class="row g-2">
                        <div class="col-md-4"><label class="form-label" for="np-nom">Nom *</label><input id="np-nom" class="form-control" maxlength="100"></div>
                        <div class="col-md-4"><label class="form-label" for="np-prenom">Prénom</label><input id="np-prenom" class="form-control" maxlength="100"></div>
                        <div class="col-md-4"><label class="form-label" for="np-tel">Téléphone</label><input id="np-tel" class="form-control" maxlength="30" inputmode="tel"></div>
                        <div class="col-md-3"><label class="form-label" for="np-sexe">Sexe</label><select id="np-sexe" class="form-select"><option value="">—</option><option value="F">Féminin</option><option value="M">Masculin</option></select></div>
                        <div class="col-md-3"><label class="form-label" for="np-age">Âge</label><input id="np-age" class="form-control" inputmode="numeric" maxlength="3"></div>
                        <div class="col-md-6 d-flex align-items-end"><button type="button" class="btn btn-primary w-100" id="np-creer">Créer le dossier patient</button></div>
                    </div>
                </fieldset>
                <div class="row g-2">
                    <div class="col-md-7">
                        <label for="pat-part" class="form-label">Assurance / tiers payant</label>
                        <select id="pat-part" class="form-select form-select-lg">
                            <option value="">Aucune — le patient paie tout</option>
                            <?php foreach ($partenaires as $p): ?><option value="<?= (int) $p['id'] ?>" data-taux="<?= e($p['taux_couverture']) ?>"><?= e($p['nom']) ?> (<?= e(fmt_taux($p['taux_couverture'])) ?>)</option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-5">
                        <label for="pat-taux" class="form-label">Taux de prise en charge (%)</label>
                        <input id="pat-taux" class="form-control form-control-lg" inputmode="decimal" disabled>
                    </div>
                    <div class="col-md-7"><label for="pat-presc" class="form-label">Prescripteur</label><input id="pat-presc" class="form-control" maxlength="150" placeholder="Dr …"></div>
                    <div class="col-md-5"><label for="pat-ordref" class="form-label">N° d'ordonnance</label><input id="pat-ordref" class="form-control" maxlength="60"></div>
                </div>
                <div class="alert alert-danger mt-3 mb-0" id="pat-erreur" role="alert" hidden></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-danger me-auto" id="pat-effacer"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Vente sans patient</button>
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Fermer</button>
                <button class="btn btn-primary btn-lg px-4">Appliquer <span class="kbd">Entrée</span></button>
            </div>
        </form>
    </div>
</div>

<!-- Modale ordonnance de la clinique -->
<div class="modal fade" id="m-ordo" tabindex="-1" aria-labelledby="m-ordo-titre" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="m-ordo-titre">Dispenser une ordonnance de la clinique</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fermer"></button>
            </div>
            <div class="modal-body">
                <form class="d-flex gap-2 mb-3" id="f-ordo">
                    <label for="ordo-num" class="visually-hidden">Numéro d'ordonnance</label>
                    <input id="ordo-num" class="form-control form-control-lg mono" placeholder="OR-<?= date('Y') ?>-000001 ou 1" autocomplete="off">
                    <button class="btn btn-primary btn-lg text-nowrap"><i class="bi bi-search me-1" aria-hidden="true"></i>Charger</button>
                </form>
                <div id="ordo-detail"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary btn-lg" data-bs-dismiss="modal">Fermer</button>
                <button type="button" class="btn btn-primary btn-lg px-4" id="btn-ordo-ajouter" disabled><i class="bi bi-cart-plus me-1" aria-hidden="true"></i>Ajouter au ticket</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<iframe id="impression" title="Impression du ticket" style="position:absolute;width:0;height:0;border:0" aria-hidden="true" tabindex="-1"></iframe>

<script>window.CAISSE = <?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= e(url('assets/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/caisse.js')) ?>?v=<?= e(APP_VERSION) ?>"></script>
</body>
</html>
