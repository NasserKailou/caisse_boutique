<?php
/**
 * Clinique — dossier d'une consultation.
 * Prestations (consultation, examens, soins) et leur facturation certifiée (une FV par document),
 * constantes, volet médical, ordonnances, factures / avoirs, annulation.
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.consultations');
$db = getDB();
$id = (int) ($_GET['id'] ?? 0);
$retour = "clinique/consultation.php?id=$id";

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    traiter_post(function () use ($action, $id, $u, $db) {
        switch ($action) {
            case 'prescrire':
                exiger_perm('clinique.prescrire');
                $type  = $_POST['type'] === 'soin' ? 'soin' : 'examen';
                $items = array_map(fn($a) => ['acte_id' => (int) $a, 'quantite' => (int) ($_POST['qte'][$a] ?? 1)], (array) ($_POST['actes'] ?? []));
                if (!$items) throw new VenteException('Cochez au moins un ' . ($type === 'soin' ? 'soin' : 'examen') . '.');
                $n = ajouter_prestations($id, $type, $items, $u['id']);
                return "$n " . ($type === 'soin' ? 'soin(s)' : 'examen(s)') . ' prescrit(s) — à encaisser à l\'accueil.';

            case 'encaisser':
                exiger_perm('clinique.facturer');
                $type = $_POST['type'] === 'soin' ? 'soin' : 'examen';
                $st = $db->prepare("SELECT COALESCE(SUM(montant), 0) FROM prestations WHERE consultation_id = :c AND type = :t AND statut = 'a_facturer'");
                $st->execute([':c' => $id, ':t' => $type]);
                $total = (float) $st->fetchColumn();
                $st = $db->prepare('SELECT partenaire_id, taux_couverture FROM consultations WHERE id = :id');
                $st->execute([':id' => $id]);
                $c = $st->fetch();
                $aPayer = $total - ($c['partenaire_id'] ? round($total * (float) $c['taux_couverture'] / 100) : 0);
                $venteId = facturer_prestations($id, $type, paiement_poste($aPayer), $u['id']);
                $v = charger_vente($venteId);
                $_SESSION['imprimer'] = $venteId;
                return ($type === 'soin' ? 'État de soins ' : 'Bulletin d\'examens ') . $v['numero']
                     . ($v['statut_dgi'] === 'certifiee' ? ' certifié.' : ' enregistré — certification en attente.');

            case 'retirer':
                $pid = (int) ($_POST['prestation_id'] ?? 0);
                $st = $db->prepare('SELECT statut FROM prestations WHERE id = :p AND consultation_id = :c');
                $st->execute([':p' => $pid, ':c' => $id]);
                $s = $st->fetchColumn();
                exiger_perm($s === 'a_facturer' ? 'clinique.prescrire' : 'admin');
                $avoir = retirer_prestation($pid, (string) ($_POST['motif'] ?? 'Prestation annulée'), $u['id']);
                if ($avoir) {
                    $a = charger_vente($avoir);
                    $_SESSION['imprimer'] = $avoir;
                    return "Prestation annulée par l'avoir {$a['numero']}" . ($a['statut_dgi'] === 'certifiee' ? ' (certifié).' : ' (certification en attente).');
                }
                return 'Prestation retirée.';

            case 'constantes':
                exiger_perm('clinique.constantes');
                $db->prepare("UPDATE consultations SET tension = :t, temperature = :temp, poids = :p, taille = :ta, pouls = :pl, spo2 = :s,
                                statut = IF(statut = 'attente', 'en_cours', statut) WHERE id = :id AND statut <> 'annulee'")
                   ->execute([':t' => texte_ou_null($_POST['tension'] ?? null, 15), ':temp' => decimal_ou_null($_POST['temperature'] ?? null),
                              ':p' => decimal_ou_null($_POST['poids'] ?? null), ':ta' => ($_POST['taille'] ?? '') !== '' ? (int) $_POST['taille'] : null,
                              ':pl' => ($_POST['pouls'] ?? '') !== '' ? (int) $_POST['pouls'] : null,
                              ':s' => ($_POST['spo2'] ?? '') !== '' ? (int) $_POST['spo2'] : null, ':id' => $id]);
                return 'Constantes enregistrées.';

            case 'medical':
                exiger_perm('clinique.medical');
                $rdv = trim((string) ($_POST['date_rdv'] ?? ''));
                if ($rdv !== '' && !DateTime::createFromFormat('Y-m-d', $rdv)) throw new VenteException('Date de rendez-vous invalide.');
                $terminer = !empty($_POST['terminer']);
                $db->prepare("UPDATE consultations SET observation = :o, diagnostic = :d, conclusion = :c, date_rdv = :r,
                                statut = :s WHERE id = :id AND statut <> 'annulee'")
                   ->execute([':o' => texte_ou_null($_POST['observation'] ?? null, 20000), ':d' => texte_ou_null($_POST['diagnostic'] ?? null, 255),
                              ':c' => texte_ou_null($_POST['conclusion'] ?? null, 20000), ':r' => $rdv ?: null,
                              ':s' => $terminer ? 'terminee' : 'en_cours', ':id' => $id]);
                if ($rdv !== '') {
                    $c = charger_consultation($id);
                    $existe = $db->prepare("SELECT id FROM rendez_vous WHERE consultation_id = :c AND statut = 'prevu'");
                    $existe->execute([':c' => $id]);
                    if ($rid = $existe->fetchColumn()) {
                        $db->prepare('UPDATE rendez_vous SET date_rdv = :d WHERE id = :id')->execute([':d' => "$rdv 08:00:00", ':id' => $rid]);
                    } else {
                        $db->prepare('INSERT INTO rendez_vous (patient_id, nom, telephone, medecin_id, date_rdv, motif, consultation_id, created_by)
                                      VALUES (:p, :n, :t, :m, :d, :mo, :c, :u)')
                           ->execute([':p' => $c['patient_id'], ':n' => $c['patient_nom'], ':t' => $c['telephone'], ':m' => $c['medecin_id'],
                                      ':d' => "$rdv 08:00:00", ':mo' => 'Contrôle — ' . ($c['diagnostic'] ?? $c['acte_libelle']), ':c' => $id, ':u' => $u['id']]);
                    }
                }
                return $terminer ? 'Consultation clôturée.' : 'Dossier médical enregistré.';

            case 'ordonnance':
                exiger_perm('clinique.medical');
                $lignes = [];
                foreach ((array) ($_POST['med'] ?? []) as $i => $m) {
                    $lignes[] = ['medicament' => $m, 'produit_id' => $_POST['produit_id'][$i] ?? null, 'posologie' => $_POST['posologie'][$i] ?? null,
                                 'duree' => $_POST['duree'][$i] ?? null, 'quantite' => $_POST['quantite'][$i] ?? 1];
                }
                $oid = creer_ordonnance($id, $lignes, $_POST['notes'] ?? null, $u['id']);
                $_SESSION['imprimer_doc'] = url("clinique/document.php?type=ordonnance&id=$oid");
                return 'Ordonnance enregistrée.';

            case 'certifier':
                exiger_perm('clinique.facturer');
                $v = certifier_vente((int) ($_POST['vente_id'] ?? 0));
                return $v['statut_dgi'] === 'certifiee' ? "Facture {$v['numero']} certifiée." : "Échec de certification : {$v['dgi_message']}";

            case 'annuler':
                exiger_perm('admin');
                $avoirs = annuler_consultation($id, (string) ($_POST['motif'] ?? ''), $u['id']);
                return 'Consultation annulée' . ($avoirs ? ' — ' . count($avoirs) . ' facture(s) d\'avoir certifiée(s).' : '.');
        }
        return null;
    }, $retour);
}

$c = charger_consultation($id);
if (!$c) { flash('Consultation introuvable.', 'danger'); rediriger('clinique/consultations.php'); }
$patient = charger_patient((int) $c['patient_id']);
$annulee = $c['statut'] === 'annulee';
$parType = ['consultation' => [], 'examen' => [], 'soin' => []];
foreach ($c['prestations'] as $p) $parType[$p['type']][] = $p;
$aEncaisser = ['examen' => 0.0, 'soin' => 0.0];
foreach (['examen', 'soin'] as $t) foreach ($parType[$t] as $p) if ($p['statut'] === 'a_facturer') $aEncaisser[$t] += (float) $p['montant'];
$taux = $c['partenaire_id'] ? (float) $c['taux_couverture'] : 0.0;
$imprimer = $_SESSION['imprimer'] ?? null;
$imprimerDoc = $_SESSION['imprimer_doc'] ?? null;
unset($_SESSION['imprimer'], $_SESSION['imprimer_doc']);
$actesPar = ['examen' => actes_actifs('examen'), 'soin' => actes_actifs('soin')];
$st = $db->prepare('SELECT ol.*, o.numero, o.statut FROM ordonnance_lignes ol JOIN ordonnances o ON o.id = ol.ordonnance_id WHERE o.consultation_id = :c ORDER BY ol.id');
$st->execute([':c' => $id]);
$lignesOrdo = [];
foreach ($st->fetchAll() as $l) $lignesOrdo[$l['ordonnance_id']][] = $l;

$statutClasse = ['attente' => 'pastille-attente', 'en_cours' => 'pastille-info', 'terminee' => 'pastille-ok', 'annulee' => 'pastille-ko'][$c['statut']];
layout_debut('Consultation ' . $c['numero'], 'clinique/consultations.php',
    '<a class="btn btn-outline-secondary" href="' . e(url('clinique/patient.php?id=' . (int) $c['patient_id'])) . '"><i class="bi bi-person-vcard me-1" aria-hidden="true"></i>Dossier patient</a>');
?>
<?php if ($imprimer || $imprimerDoc): ?>
    <div class="alert alert-success d-flex align-items-center gap-3">
        <i class="bi bi-printer fs-4" aria-hidden="true"></i><div class="flex-grow-1">Document prêt à imprimer.</div>
        <a class="btn btn-success" target="_blank" href="<?= e($imprimer ? url('caisse/ticket.php?id=' . (int) $imprimer . '&print=1') : $imprimerDoc) ?>">Imprimer</a>
    </div>
<?php endif; ?>

<?= bandeau_patient($patient, '<div class="ms-auto text-end"><span class="pastille ' . $statutClasse . '">' . e(libelle_statut_consultation($c['statut'])) . '</span>'
    . '<div class="small text-secondary mt-1">' . e(fmt_date($c['created_at'])) . ' · ' . e($c['acte_libelle']) . (trim($c['medecin_nom']) ? ' · Dr ' . e($c['medecin_nom']) : '') . '</div>'
    . ($c['partenaire_nom'] ? '<div class="mt-1"><span class="pastille pastille-info">' . e($c['partenaire_nom']) . ' · ' . e(fmt_taux($c['taux_couverture'])) . '</span>'
        . ($c['numero_assure'] ? ' <small class="mono">' . e($c['numero_assure']) . '</small>' : '') . '</div>' : '') . '</div>') ?>

<?php if ($annulee): ?><div class="alert alert-danger"><strong>Consultation annulée :</strong> <?= e($c['motif_annulation']) ?></div><?php endif; ?>

<div class="row g-4">
    <div class="col-xl-8">
        <!-- Prestations -->
        <section class="carte mb-4" aria-labelledby="t-prest">
            <div class="carte-tete"><h2 id="t-prest">Prestations</h2>
                <a class="ms-auto btn btn-sm btn-outline-secondary" target="_blank" href="<?= e(url('clinique/document.php?type=resultats&id=' . $id)) ?>"><i class="bi bi-file-earmark-medical me-1" aria-hidden="true"></i>Résultats d'examens</a></div>
            <div class="table-responsive">
                <table class="table align-middle">
                    <thead><tr><th>Type</th><th>Prestation</th><th class="num">Qté</th><th class="num">Montant</th><th>Statut</th><th>Facture</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach (['consultation', 'examen', 'soin'] as $t): foreach ($parType[$t] as $p): ?>
                        <tr>
                            <td><span class="small text-secondary"><?= e(TYPES_PRESTATION[$t]) ?></span></td>
                            <td><strong><?= e($p['libelle']) ?></strong>
                                <?php if ($p['resultat']): ?><div class="small text-secondary"><i class="bi bi-clipboard2-check" aria-hidden="true"></i> <?= e(mb_strimwidth($p['resultat'], 0, 90, '…')) ?></div><?php endif; ?>
                                <?php if ($p['realise_par_nom'] && trim($p['realise_par_nom'])): ?><div class="small text-secondary">Réalisé par <?= e($p['realise_par_nom']) ?> le <?= e(fmt_date($p['realise_at'])) ?></div><?php endif; ?></td>
                            <td class="num"><?= (int) $p['quantite'] ?></td>
                            <td class="num"><?= e(money($p['montant'])) ?><?= (float) $p['remise'] > 0 ? '<br><small class="text-secondary">rem. ' . e(money($p['remise'], false)) . '</small>' : '' ?></td>
                            <td><?= pastille_prestation($p) ?></td>
                            <td class="mono small"><?= $p['facture'] ? '<a href="' . e(url('caisse/ticket.php?id=' . (int) $p['vente_id'])) . '" target="_blank">' . e($p['facture']) . '</a>' : '—' ?>
                                <?= $p['avoir'] ? '<br><a class="text-danger" href="' . e(url('caisse/ticket.php?id=' . (int) $p['avoir_id'])) . '" target="_blank">' . e($p['avoir']) . '</a>' : '' ?></td>
                            <td class="text-end">
                                <?php if (!$annulee && $t !== 'consultation' && ($p['statut'] === 'a_facturer' ? peut('clinique.prescrire') : ($p['statut'] === 'facturee' && peut('admin')))): ?>
                                    <form method="post" class="d-inline" data-confirm="<?= $p['statut'] === 'facturee' ? 'Annuler cette prestation déjà payée ? Une facture d\'avoir certifiée sera émise.' : 'Retirer cette prestation ?' ?>">
                                        <?= csrf_field() ?><input type="hidden" name="action" value="retirer"><input type="hidden" name="prestation_id" value="<?= (int) $p['id'] ?>">
                                        <input type="hidden" name="motif" value="Prestation annulée à la demande">
                                        <button class="btn btn-sm btn-outline-danger" aria-label="<?= $p['statut'] === 'facturee' ? 'Annuler par avoir' : 'Retirer' ?> <?= e($p['libelle']) ?>"><i class="bi bi-<?= $p['statut'] === 'facturee' ? 'arrow-counterclockwise' : 'x-lg' ?>" aria-hidden="true"></i></button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php foreach (['examen' => 'examens', 'soin' => 'soins'] as $t => $lib): if ($aEncaisser[$t] > 0 && !$annulee): $pec = $taux ? round($aEncaisser[$t] * $taux / 100) : 0; ?>
                <div class="carte-corps border-top bg-light">
                    <?php if (peut('clinique.facturer')): ?>
                    <form method="post">
                        <?= csrf_field() ?><input type="hidden" name="action" value="encaisser"><input type="hidden" name="type" value="<?= $t ?>">
                        <div class="d-flex flex-wrap align-items-center gap-3 mb-2">
                            <strong><i class="bi bi-cash-coin me-1" aria-hidden="true"></i>Encaisser les <?= $lib ?> prescrits</strong>
                            <span>Total <?= e(money($aEncaisser[$t])) ?></span>
                            <?php if ($pec): ?><span class="text-secondary">Assurance − <?= e(money($pec)) ?></span><?php endif; ?>
                            <span class="fs-5 fw-bold ms-auto">Part patient : <?= e(money($aEncaisser[$t] - $pec)) ?></span>
                        </div>
                        <?= champs_paiement("p$t") ?>
                        <button class="btn btn-primary mt-2"><i class="bi bi-patch-check me-1" aria-hidden="true"></i>Encaisser et certifier le <?= $t === 'soin' ? 'l\'état de soins' : 'bulletin d\'examens' ?></button>
                    </form>
                    <?php else: ?>
                        <i class="bi bi-hourglass-split" aria-hidden="true"></i> <?= e(money($aEncaisser[$t])) ?> de <?= $lib ?> à encaisser à l'accueil avant réalisation.
                    <?php endif; ?>
                </div>
            <?php endif; endforeach; ?>
        </section>

        <?php if (!$annulee && peut('clinique.prescrire')): ?>
        <!-- Prescrire examens / soins -->
        <div class="row g-4 mb-4">
            <?php foreach (['examen' => 'Prescrire des examens', 'soin' => 'Prescrire des soins'] as $t => $titre): ?>
            <div class="col-md-6">
                <form method="post" class="carte h-100">
                    <?= csrf_field() ?><input type="hidden" name="action" value="prescrire"><input type="hidden" name="type" value="<?= $t ?>">
                    <div class="carte-tete"><h2><i class="bi bi-<?= $t === 'soin' ? 'bandaid' : 'eyedropper' ?> me-1" aria-hidden="true"></i><?= $titre ?></h2></div>
                    <div class="carte-corps" style="max-height:300px;overflow-y:auto">
                        <?php $cat = null; foreach ($actesPar[$t] as $a): if ($a['categorie'] !== $cat): $cat = $a['categorie']; ?>
                            <div class="small fw-bold text-secondary text-uppercase mt-2"><?= e($cat ?: 'Divers') ?></div>
                        <?php endif; ?>
                            <div class="d-flex align-items-center gap-2 py-1">
                                <input class="form-check-input mt-0" type="checkbox" name="actes[]" value="<?= (int) $a['id'] ?>" id="a<?= (int) $a['id'] ?>">
                                <label class="form-check-label flex-grow-1" for="a<?= (int) $a['id'] ?>"><?= e($a['libelle']) ?></label>
                                <span class="small text-secondary num"><?= e(money(tarif_acte($a, $c['partenaire_id'] !== null), false)) ?></span>
                                <?php if ($t === 'soin'): ?><input class="form-control form-control-sm" style="width:58px" name="qte[<?= (int) $a['id'] ?>]" value="1" inputmode="numeric" aria-label="Quantité <?= e($a['libelle']) ?>"><?php endif; ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <div class="carte-corps border-top"><button class="btn btn-outline-primary w-100">Ajouter à la consultation</button></div>
                </form>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- Volet médical -->
        <?php if (peut('clinique.medical') || peut('clinique.dossier')): $lecture = !peut('clinique.medical') || $annulee; ?>
        <form method="post" class="carte mb-4" aria-labelledby="t-med">
            <?= csrf_field() ?><input type="hidden" name="action" value="medical">
            <div class="carte-tete"><h2 id="t-med"><i class="bi bi-clipboard2-pulse me-1" aria-hidden="true"></i>Examen clinique et conclusion</h2></div>
            <div class="carte-corps">
                <div class="mb-3"><label class="form-label" for="obs">Observation / examen clinique</label>
                    <textarea class="form-control" id="obs" name="observation" rows="4" <?= $lecture ? 'readonly' : '' ?>><?= e($c['observation']) ?></textarea></div>
                <div class="row g-3">
                    <div class="col-md-6"><label class="form-label" for="diag">Diagnostic</label><input class="form-control" id="diag" name="diagnostic" maxlength="255" value="<?= e($c['diagnostic']) ?>" <?= $lecture ? 'readonly' : '' ?>></div>
                    <div class="col-md-6"><label class="form-label" for="rdv">Prochain rendez-vous</label><input class="form-control" type="date" id="rdv" name="date_rdv" min="<?= date('Y-m-d') ?>" value="<?= e($c['date_rdv']) ?>" <?= $lecture ? 'readonly' : '' ?>></div>
                    <div class="col-12"><label class="form-label" for="concl">Conclusion / conduite à tenir</label>
                        <textarea class="form-control" id="concl" name="conclusion" rows="3" <?= $lecture ? 'readonly' : '' ?>><?= e($c['conclusion']) ?></textarea></div>
                </div>
                <?php if (!$lecture): ?>
                <div class="d-flex gap-2 mt-3">
                    <button class="btn btn-outline-primary">Enregistrer</button>
                    <button class="btn btn-primary" name="terminer" value="1"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Enregistrer et clôturer la consultation</button>
                </div>
                <?php endif; ?>
            </div>
        </form>
        <?php endif; ?>

        <!-- Ordonnances -->
        <section class="carte mb-4" aria-labelledby="t-ordo">
            <div class="carte-tete"><h2 id="t-ordo"><i class="bi bi-file-medical me-1" aria-hidden="true"></i>Ordonnances</h2></div>
            <?php if ($c['ordonnances']): ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($c['ordonnances'] as $o): ?>
                    <li class="list-group-item">
                        <div class="d-flex align-items-center gap-2">
                            <strong class="mono"><?= e($o['numero']) ?></strong>
                            <span class="pastille <?= ['emise' => 'pastille-attente', 'partielle' => 'pastille-info', 'dispensee' => 'pastille-ok'][$o['statut']] ?>"><?= e(['emise' => 'À délivrer', 'partielle' => 'Partiellement délivrée', 'dispensee' => 'Délivrée en pharmacie'][$o['statut']]) ?></span>
                            <a class="ms-auto btn btn-sm btn-outline-secondary" target="_blank" href="<?= e(url('clinique/document.php?type=ordonnance&id=' . (int) $o['id'])) ?>"><i class="bi bi-printer" aria-hidden="true"></i> Imprimer</a>
                        </div>
                        <ul class="small mb-0 mt-1">
                            <?php foreach ($lignesOrdo[$o['id']] ?? [] as $l): ?>
                                <li><strong><?= e($l['medicament']) ?></strong> × <?= (int) $l['quantite'] ?><?= $l['posologie'] ? ' — ' . e($l['posologie']) : '' ?><?= $l['duree'] ? ' · ' . e($l['duree']) : '' ?></li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php else: ?><div class="carte-corps text-secondary">Aucune ordonnance.</div><?php endif; ?>

            <?php if (!$annulee && peut('clinique.medical')): ?>
            <form method="post" class="carte-corps border-top" id="f-ordo">
                <?= csrf_field() ?><input type="hidden" name="action" value="ordonnance">
                <h3 class="h6 fw-bold">Nouvelle ordonnance</h3>
                <div class="d-flex gap-2 mb-2">
                    <div data-recherche="produits" data-vide="Médicament absent du catalogue : utilisez « Saisie libre »." class="flex-grow-1">
                        <label class="visually-hidden" for="q-med">Rechercher un médicament</label>
                        <input class="form-control" id="q-med" type="search" placeholder="Rechercher un médicament de la pharmacie (nom ou DCI)…">
                    </div>
                    <button type="button" class="btn btn-outline-secondary" id="ajout-libre">Saisie libre</button>
                </div>
                <div class="table-responsive"><table class="table table-sm align-middle mb-2"><thead><tr><th>Médicament</th><th>Posologie</th><th>Durée</th><th style="width:80px">Qté</th><th></th></tr></thead><tbody id="ordo-lignes"></tbody></table></div>
                <label class="form-label" for="ordo-notes">Notes</label><input class="form-control mb-2" id="ordo-notes" name="notes" maxlength="500">
                <button class="btn btn-primary" id="ordo-ok" disabled><i class="bi bi-check2 me-1" aria-hidden="true"></i>Enregistrer l'ordonnance</button>
            </form>
            <?php endif; ?>
        </section>
    </div>

    <div class="col-xl-4">
        <!-- Constantes -->
        <form method="post" class="carte mb-4" aria-labelledby="t-const">
            <?= csrf_field() ?><input type="hidden" name="action" value="constantes">
            <div class="carte-tete"><h2 id="t-const"><i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>Constantes</h2></div>
            <div class="carte-corps">
                <?php $ro = !peut('clinique.constantes') || $annulee ? 'readonly' : ''; ?>
                <div class="row g-2">
                    <div class="col-6"><label class="form-label" for="k-ta">Tension (cmHg)</label><input class="form-control" id="k-ta" name="tension" value="<?= e($c['tension']) ?>" placeholder="12/8" <?= $ro ?>></div>
                    <div class="col-6"><label class="form-label" for="k-t">Température (°C)</label><input class="form-control" id="k-t" name="temperature" inputmode="decimal" value="<?= e($c['temperature']) ?>" <?= $ro ?>></div>
                    <div class="col-6"><label class="form-label" for="k-p">Poids (kg)</label><input class="form-control" id="k-p" name="poids" inputmode="decimal" value="<?= e($c['poids']) ?>" <?= $ro ?>></div>
                    <div class="col-6"><label class="form-label" for="k-ta2">Taille (cm)</label><input class="form-control" id="k-ta2" name="taille" inputmode="numeric" value="<?= e($c['taille']) ?>" <?= $ro ?>></div>
                    <div class="col-6"><label class="form-label" for="k-pl">Pouls (bpm)</label><input class="form-control" id="k-pl" name="pouls" inputmode="numeric" value="<?= e($c['pouls']) ?>" <?= $ro ?>></div>
                    <div class="col-6"><label class="form-label" for="k-s">SpO₂ (%)</label><input class="form-control" id="k-s" name="spo2" inputmode="numeric" value="<?= e($c['spo2']) ?>" <?= $ro ?>></div>
                </div>
                <?php if (!$ro): ?><button class="btn btn-outline-primary w-100 mt-3">Enregistrer les constantes</button><?php endif; ?>
                <?php if ((float) $c['temperature'] >= 38.5): ?><div class="alert alert-warning mt-3 mb-0 py-2"><i class="bi bi-thermometer-high" aria-hidden="true"></i> Fièvre : <?= e($c['temperature']) ?> °C</div><?php endif; ?>
            </div>
        </form>

        <!-- Factures certifiées -->
        <section class="carte mb-4" aria-labelledby="t-fact">
            <div class="carte-tete"><h2 id="t-fact"><i class="bi bi-receipt me-1" aria-hidden="true"></i>Factures certifiées</h2></div>
            <?php if (!$c['factures']): ?><div class="carte-corps text-secondary">Aucune facture.</div><?php else: ?>
            <ul class="list-group list-group-flush">
                <?php $totalNet = 0; foreach ($c['factures'] as $f): $totalNet += (est_avoir($f['type']) ? -1 : 1) * (float) $f['total_ttc']; ?>
                    <li class="list-group-item d-flex align-items-center gap-2">
                        <div class="flex-grow-1">
                            <a class="mono fw-semibold text-decoration-none <?= est_avoir($f['type']) ? 'text-danger' : '' ?>" href="<?= e(url('caisse/ticket.php?id=' . (int) $f['id'])) ?>" target="_blank"><?= e($f['numero']) ?></a>
                            <div class="small text-secondary"><?= e(est_avoir($f['type']) ? 'Avoir' : ucfirst($f['source'])) ?> · <?= e(fmt_date($f['created_at'])) ?></div>
                        </div>
                        <span class="num fw-bold"><?= est_avoir($f['type']) ? '−' : '' ?><?= e(money($f['total_ttc'], false)) ?></span>
                        <?= pastille_dgi($f['statut_dgi']) ?>
                        <?php if ($f['statut_dgi'] !== 'certifiee' && peut('clinique.facturer')): ?>
                            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="certifier"><input type="hidden" name="vente_id" value="<?= (int) $f['id'] ?>">
                                <button class="btn btn-sm btn-outline-primary" aria-label="Certifier <?= e($f['numero']) ?>"><i class="bi bi-arrow-repeat" aria-hidden="true"></i></button></form>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                <li class="list-group-item d-flex fw-bold"><span>Total net facturé</span><span class="ms-auto num"><?= e(money($totalNet)) ?></span></li>
            </ul>
            <?php endif; ?>
        </section>

        <?php if (!$annulee && peut('admin')): ?>
        <form method="post" class="carte" data-confirm="Annuler toute la consultation ? Des factures d'avoir certifiées seront émises pour tout ce qui a été encaissé.">
            <?= csrf_field() ?><input type="hidden" name="action" value="annuler">
            <div class="carte-tete"><h2 class="text-danger"><i class="bi bi-x-octagon me-1" aria-hidden="true"></i>Annuler la consultation</h2></div>
            <div class="carte-corps">
                <label class="form-label" for="motif-ann">Motif (obligatoire)</label>
                <input class="form-control mb-2" id="motif-ann" name="motif" required minlength="3" maxlength="255">
                <button class="btn btn-outline-danger w-100">Annuler et émettre les avoirs</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>

<?php
$js = <<<'JS'
<script>
(() => {
    const corps = document.getElementById('ordo-lignes');
    if (!corps) return;
    const ok = document.getElementById('ordo-ok');
    const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const ajouter = (p) => {
        const tr = document.createElement('tr');
        tr.innerHTML = `<td><input type="hidden" name="produit_id[]" value="${p ? p.id : ''}">
                <input class="form-control form-control-sm" name="med[]" required maxlength="200" value="${p ? esc(p.nom + (p.forme ? ' ' + p.forme : '')) : ''}" ${p ? 'readonly' : ''} aria-label="Médicament"></td>
            <td><input class="form-control form-control-sm" name="posologie[]" maxlength="200" placeholder="1 cp matin et soir" aria-label="Posologie"></td>
            <td><input class="form-control form-control-sm" name="duree[]" maxlength="60" placeholder="5 jours" aria-label="Durée"></td>
            <td><input class="form-control form-control-sm" name="quantite[]" value="1" inputmode="numeric" aria-label="Quantité"></td>
            <td><button type="button" class="btn btn-sm btn-outline-danger" aria-label="Retirer la ligne"><i class="bi bi-x-lg" aria-hidden="true"></i></button></td>`;
        tr.querySelector('button').onclick = () => { tr.remove(); ok.disabled = !corps.children.length; };
        corps.appendChild(tr);
        ok.disabled = false;
        tr.querySelector(p ? '[name="posologie[]"]' : '[name="med[]"]').focus();
    };
    document.querySelector('[data-recherche="produits"]').addEventListener('choix', (e) => ajouter(e.detail));
    document.getElementById('ajout-libre').addEventListener('click', () => ajouter(null));
})();
</script>
JS;
layout_fin(scripts_clinique() . $js);
