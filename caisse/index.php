<?php
/**
 * Écran de caisse (profil vendeur) — conçu pour la vitesse :
 * scanner → (quantité) → F8 encaisser → Entrée → ticket certifié → vente suivante.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
$u  = exiger_role('vendeur');
$db = getDB();

$rapides = $db->query('SELECT p.*, c.couleur FROM produits p LEFT JOIN categories c ON c.id = p.categorie_id
                       WHERE p.actif = 1 AND p.touche_rapide = 1 ORDER BY p.nom LIMIT 24')->fetchAll();
$taux = array_map(fn($g) => (float) $g['taux'], groupes_taxe());
$logo = logo_url();

$config = [
    'csrf'      => csrf_token(),
    'api'       => url('caisse/api.php'),
    'ticket'    => url('caisse/ticket.php'),
    'login'     => url('auth/login.php'),
    'devise'    => devise(),
    'taux'      => $taux,
    'autoPrint' => param('ticket_auto_print', '0') === '1',
    'userId'    => $u['id'],
    'rapides'   => array_map(fn($p) => [
        'id' => (int) $p['id'], 'nom' => $p['nom'], 'code_barre' => $p['code_barre'], 'prix' => (float) $p['prix_vente'],
        'unite' => $p['unite'], 'poids' => (bool) $p['vendu_au_poids'], 'groupe' => $p['groupe_taxe'], 'couleur' => $p['couleur'],
    ], $rapides),
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Caisse — <?= e(param('boutique_nom', APP_NOM)) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap.min.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/bootstrap-icons.css')) ?>">
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>">
<?= theme_css() ?>
</head>
<body>
<div class="pos">
    <!-- Barre du haut -->
    <header class="pos-top">
        <div class="marque">
            <span class="logo"><?php if ($logo): ?><img src="<?= e($logo) ?>" alt=""><?php else: ?><i class="bi bi-basket2-fill" aria-hidden="true"></i><?php endif; ?></span>
            <span class="d-none d-md-inline"><?= e(param('boutique_nom', APP_NOM)) ?></span>
        </div>
        <div class="meta">
            <span><i class="bi bi-person-circle me-1" aria-hidden="true"></i><strong><?= e($u['prenom'] . ' ' . $u['nom']) ?></strong></span>
            <span id="horloge" class="num" aria-live="off"></span>
        </div>
        <div class="droite">
            <span class="dgi-etat" id="dgi-etat" title="État de la certification DGI" role="status">DGI…</span>
            <button class="btn-top" type="button" id="btn-journee"><i class="bi bi-receipt" aria-hidden="true"></i><span class="d-none d-lg-inline">Ma journée</span> <span class="kbd">F10</span></button>
            <?php if ($u['role'] === 'admin'): ?>
                <a class="btn-top" href="<?= e(url('admin/index.php')) ?>"><i class="bi bi-speedometer2" aria-hidden="true"></i><span class="d-none d-lg-inline">Administration</span></a>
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
                           placeholder="Scannez un article ou tapez son nom…" aria-describedby="scan-aide"
                           role="combobox" aria-expanded="false" aria-controls="suggestions" aria-autocomplete="list">
                    <span class="scan-mult" id="scan-mult" hidden></span>
                </div>
                <div class="scan-aide" id="scan-aide">
                    <span><span class="kbd">3*</span> puis scan = quantité 3</span>
                    <span><span class="kbd">↑ ↓</span> choisir ligne</span>
                    <span><span class="kbd">+ −</span> quantité</span>
                    <span><span class="kbd">F4</span> saisir quantité</span>
                    <span><span class="kbd">Suppr</span> retirer</span>
                    <span><span class="kbd">F8</span> encaisser</span>
                </div>
                <div class="suggestions" id="suggestions" role="listbox" aria-label="Articles trouvés" hidden></div>
            </div>

            <div class="flash-scan" id="flash" role="status" aria-live="polite">
                <i class="bi bi-info-circle" aria-hidden="true"></i><span>Prêt à scanner.</span>
            </div>

            <div class="ticket">
                <div class="ticket-tete" aria-hidden="true">
                    <span class="c-n">#</span><span>Article</span><span class="c-pu text-end">Prix unit.</span><span class="text-center">Quantité</span><span class="text-end">Total</span><span></span>
                </div>
                <div class="ticket-lignes" id="lignes" role="list"></div>
                <div class="ticket-vide" id="ticket-vide">
                    <div><i class="bi bi-upc-scan" aria-hidden="true"></i><strong>Aucun article</strong>Scannez le premier produit pour commencer la vente.</div>
                </div>
            </div>
        </section>

        <!-- Colonne droite : total + actions + touches rapides -->
        <aside class="pos-droite" aria-label="Paiement">
            <div class="total-box" aria-live="polite">
                <div class="ligne-tot"><span>Articles</span><span id="t-nb">0</span></div>
                <div class="ligne-tot"><span>Total HT</span><span id="t-ht">0</span></div>
                <div class="ligne-tot"><span>TVA</span><span id="t-tva">0</span></div>
                <div class="grand"><span>À PAYER</span><output id="t-ttc">0</output></div>
            </div>
            <button class="btn btn-primary btn-encaisser" id="btn-encaisser" type="button" disabled>
                <i class="bi bi-cash-coin" aria-hidden="true"></i> Encaisser <span class="kbd">F8</span>
            </button>
            <div class="actions-pos">
                <button type="button" id="btn-qte" disabled><i class="bi bi-123" aria-hidden="true"></i>Quantité <span class="kbd">F4</span></button>
                <button type="button" id="btn-suppr" class="danger" disabled><i class="bi bi-x-lg" aria-hidden="true"></i>Retirer <span class="kbd">Suppr</span></button>
                <button type="button" id="btn-annuler" class="danger" disabled><i class="bi bi-trash3" aria-hidden="true"></i>Annuler <span class="kbd">F9</span></button>
            </div>
            <div class="rapides">
                <h2>Touches rapides — articles sans code-barres</h2>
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
                <div class="pay-total"><small>Total à payer</small><output id="pay-total">0</output></div>
                <div class="modes" role="radiogroup" aria-label="Mode de paiement">
                    <button type="button" class="mode" role="radio" data-mode="especes" aria-checked="true"><i class="bi bi-cash-stack" aria-hidden="true"></i>Espèces</button>
                    <button type="button" class="mode" role="radio" data-mode="mobile_money" aria-checked="false"><i class="bi bi-phone" aria-hidden="true"></i>Mobile Money</button>
                    <button type="button" class="mode" role="radio" data-mode="carte" aria-checked="false"><i class="bi bi-credit-card" aria-hidden="true"></i>Carte</button>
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

                <details class="mt-3">
                    <summary class="form-label">Facture nominative (client professionnel)</summary>
                    <div class="row g-2 mt-1">
                        <div class="col-md-7"><label for="client-nom" class="form-label">Nom / raison sociale</label><input id="client-nom" class="form-control" maxlength="150"></div>
                        <div class="col-md-5"><label for="client-nif" class="form-label">NIF</label><input id="client-nif" class="form-control" maxlength="30"></div>
                    </div>
                </details>
                <div class="alert alert-danger mt-3 mb-0" id="pay-erreur" role="alert" hidden></div>
            </div>

            <div class="modal-body" id="pay-traitement" hidden>
                <div class="etape">
                    <div class="spinner-border text-success mb-3" style="width:3.5rem;height:3.5rem" role="status"><span class="visually-hidden">Traitement…</span></div>
                    <h3>Enregistrement et certification…</h3>
                    <p class="text-secondary mb-0">Transmission de la facture au service DGI.</p>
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
                <button type="button" class="btn btn-primary btn-lg px-5" id="btn-nouvelle"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Vente suivante <span class="kbd">Entrée</span></button>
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

<iframe id="impression" title="Impression du ticket" style="position:absolute;width:0;height:0;border:0" aria-hidden="true" tabindex="-1"></iframe>

<script>window.CAISSE = <?= json_encode($config, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="<?= e(url('assets/js/bootstrap.bundle.min.js')) ?>"></script>
<script src="<?= e(url('assets/js/caisse.js')) ?>?v=<?= e(APP_VERSION) ?>"></script>
</body>
</html>
