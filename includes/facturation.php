<?php
/**
 * Factures clients (module « facturation ») : factures A4 établies par l'administrateur,
 * indépendantes des tickets de caisse — clients, articles / services, prix HT ou TTC,
 * taxe spécifique, précompte ISB, factures d'acompte et à l'exportation.
 * Toutes passent par creer_facture() : même numérotation, même chaînage, même certification.
 */
declare(strict_types=1);

require_once __DIR__ . '/ventes.php';

const MODES_PAIEMENT_FACTURE = ['virement', 'cheque', 'especes', 'mobile_money', 'carte', 'credit'];
const UNITES_ARTICLE = ['unité', 'forfait', 'heure', 'jour', 'mois', 'kg', 'litre', 'm²', 'mètre', 'lot', 'carton'];

// ---------------------------------------------------------------------
//  Clients
// ---------------------------------------------------------------------
function clients_facturation(bool $actifsSeulement = true): array
{
    return getDB()->query('SELECT * FROM clients' . ($actifsSeulement ? ' WHERE actif = 1' : '') . ' ORDER BY actif DESC, nom')->fetchAll();
}

function client_facturation(int $id): ?array
{
    $st = getDB()->prepare('SELECT * FROM clients WHERE id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: null;
}

/** Crée ou met à jour un client ; renvoie son identifiant. */
function enregistrer_client(array $d, ?int $id = null): int
{
    $nom = trim((string) ($d['nom'] ?? ''));
    if (mb_strlen($nom) < 2) throw new VenteException('Indiquez le nom ou la raison sociale du client.');
    $email = texte_ou_null($d['email'] ?? null, 100);
    if ($email !== null && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new VenteException('Adresse e-mail du client invalide.');
    $p = [':n' => mb_substr($nom, 0, 150), ':c' => texte_ou_null($d['contact'] ?? null, 100), ':nif' => texte_ou_null($d['nif'] ?? null, 30),
          ':rc' => texte_ou_null($d['rccm'] ?? null, 50), ':t' => texte_ou_null($d['telephone'] ?? null, 30), ':e' => $email,
          ':a' => texte_ou_null($d['adresse'] ?? null, 255)];
    $db = getDB();
    if ($id) {
        $db->prepare('UPDATE clients SET nom = :n, contact = :c, nif = :nif, rccm = :rc, telephone = :t, email = :e, adresse = :a WHERE id = :id')
           ->execute($p + [':id' => $id]);
        return $id;
    }
    $db->prepare('INSERT INTO clients (nom, contact, nif, rccm, telephone, email, adresse) VALUES (:n, :c, :nif, :rc, :t, :e, :a)')->execute($p);
    return (int) $db->lastInsertId();
}

// ---------------------------------------------------------------------
//  Articles & services
// ---------------------------------------------------------------------
function articles_facturation(bool $actifsSeulement = true): array
{
    return getDB()->query('SELECT * FROM articles' . ($actifsSeulement ? ' WHERE actif = 1' : '') . ' ORDER BY actif DESC, designation')->fetchAll();
}

function enregistrer_article(array $d, ?int $id = null): int
{
    $des = trim((string) ($d['designation'] ?? ''));
    if (mb_strlen($des) < 2) throw new VenteException('Indiquez la désignation de l\'article.');
    $prix = decimal_ou_null($d['prix_ht'] ?? null);
    if ($prix === null || $prix < 0 || $prix > 999999999) throw new VenteException("Prix HT invalide pour « $des ».");
    $g = (string) ($d['groupe_taxe'] ?? 'B');
    if (!isset(groupes_taxe()[$g])) throw new VenteException('Groupe de taxe inconnu ou inactif.');
    $ts = decimal_ou_null($d['taxe_specifique'] ?? null) ?? 0.0;
    if ($ts < 0) throw new VenteException('Taxe spécifique invalide.');
    $p = [':r' => texte_ou_null($d['reference'] ?? null, 40), ':d' => mb_substr($des, 0, 150),
          ':u' => mb_substr(trim((string) ($d['unite'] ?? '')) ?: 'unité', 0, 20), ':p' => $prix, ':g' => $g, ':ts' => $ts];
    $db = getDB();
    try {
        if ($id) {
            $db->prepare('UPDATE articles SET reference = :r, designation = :d, unite = :u, prix_ht = :p, groupe_taxe = :g, taxe_specifique = :ts WHERE id = :id')
               ->execute($p + [':id' => $id]);
            return $id;
        }
        $db->prepare('INSERT INTO articles (reference, designation, unite, prix_ht, groupe_taxe, taxe_specifique) VALUES (:r, :d, :u, :p, :g, :ts)')->execute($p);
        return (int) $db->lastInsertId();
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') throw new VenteException('Cette référence d\'article existe déjà.');
        throw $e;
    }
}

// ---------------------------------------------------------------------
//  Création d'une facture client
// ---------------------------------------------------------------------

/**
 * @param array $d type (FV|FT|EV|ET), mode_prix (HT|TTC), client_id | client[nom, nif, telephone, adresse, email, contact],
 *                 enregistrer_client, objet, echeance (AAAA-MM-JJ), notes, isb (0|1), mode_paiement, reference_paiement,
 *                 operateur_paiement, lignes [{designation, quantite, prix, groupe, ts, unite, reference, article_id, enregistrer}]
 * @return int id de la facture (certifiée si le canal répond)
 */
function creer_facture_client(array $d, int $uid): int
{
    $type = (string) ($d['type'] ?? 'FV');
    if (!est_type_vente($type)) throw new VenteException('Type de facture invalide.');
    $mode = ($d['mode_prix'] ?? 'HT') === 'TTC' ? 'TTC' : 'HT';
    $paiement = (string) ($d['mode_paiement'] ?? 'virement');
    if (!in_array($paiement, MODES_PAIEMENT_FACTURE, true)) throw new VenteException('Mode de paiement invalide.');
    $echeance = trim((string) ($d['echeance'] ?? ''));
    if ($echeance !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $echeance)) throw new VenteException('Date d\'échéance invalide.');

    // Client : fiche existante ou saisie libre (enregistrée si demandé)
    $clientId = (int) ($d['client_id'] ?? 0) ?: null;
    $c = (array) ($d['client'] ?? []);
    if ($clientId) {
        $fiche = client_facturation($clientId);
        if (!$fiche || !$fiche['actif']) throw new VenteException('Client introuvable ou désactivé.');
        $c = ['nom' => $fiche['nom'], 'nif' => $fiche['nif'], 'telephone' => $fiche['telephone'], 'adresse' => $fiche['adresse']];
    } elseif (texte_ou_null($c['nom'] ?? null, 150) === null) {
        // Client non désigné (vente au comptant) : seul un NIF sans nom est refusé
        if (texte_ou_null($c['nif'] ?? null, 30) !== null) throw new VenteException('Indiquez le nom du client qui porte ce NIF.');
        $c = [];
    }

    // Précompte ISB : 2 % si le client a un NIF, 5 % sinon
    $isbTaux = !empty($d['isb']) ? (texte_ou_null($c['nif'] ?? null, 30) !== null ? 2.0 : 5.0) : 0.0;

    $groupes = groupes_taxe();
    $brutes = array_values(array_filter((array) ($d['lignes'] ?? []), fn($l) => trim((string) ($l['designation'] ?? '')) !== ''));
    if (!$brutes) throw new VenteException('Ajoutez au moins une ligne à la facture.');
    if (count($brutes) > 200) throw new VenteException('Trop de lignes (200 au plus).');

    $db = getDB();
    $db->beginTransaction();
    try {
        if (!$clientId && $c && !empty($d['enregistrer_client'])) {
            $clientId = enregistrer_client($c);
        }
        $lignes = [];
        foreach ($brutes as $i => $l) {
            $n = $i + 1;
            $des = mb_substr(trim((string) $l['designation']), 0, 150);
            $qte = decimal_ou_null($l['quantite'] ?? null);
            $prix = decimal_ou_null($l['prix'] ?? null);
            $ts = decimal_ou_null($l['ts'] ?? null) ?? 0.0;
            $g = (string) ($l['groupe'] ?? '');
            if ($qte === null || $qte <= 0 || $qte > 999999) throw new VenteException("Ligne $n : quantité invalide.");
            if ($prix === null || $prix <= 0 || $prix > 999999999) throw new VenteException("Ligne $n : prix unitaire invalide.");
            if ($ts < 0) throw new VenteException("Ligne $n : taxe spécifique invalide.");
            if (!isset($groupes[$g])) throw new VenteException("Ligne $n : groupe de taxe inconnu.");
            $unite = mb_substr(trim((string) ($l['unite'] ?? '')) ?: 'unité', 0, 10);
            $base = ['designation' => $des, 'quantite' => round($qte, 3), 'unite' => $unite, 'groupe_taxe' => $g, 'ts_unitaire' => $ts,
                     'code_barre' => texte_ou_null($l['reference'] ?? null, 32)];
            $lignes[] = ligne_facture($mode === 'HT'
                ? $base + ['prix_unitaire_ht' => round($prix, 2), 'prix_unitaire' => 0, 'montant_ttc' => 0]
                : $base + ['prix_unitaire' => round($prix, 2), 'montant_ttc' => round($prix * $qte)]);
            if (!empty($l['enregistrer']) && empty($l['article_id'])) {
                $prixHt = $mode === 'HT' ? $prix : round($prix / (1 + (float) $groupes[$g]['taux'] / 100), 2);
                enregistrer_article(['designation' => $des, 'unite' => $l['unite'] ?? 'unité', 'prix_ht' => $prixHt,
                                     'groupe_taxe' => $g, 'taxe_specifique' => $ts, 'reference' => $l['reference'] ?? null]);
            }
        }

        $e = ['type' => $type, 'mode_prix' => $mode, 'isb_taux' => $isbTaux, 'module' => 'facturation', 'source' => 'facture',
              'client_nom' => $c['nom'] ?? null, 'client_nif' => $c['nif'] ?? null, 'client_tel' => $c['telephone'] ?? null,
              'mode_paiement' => $paiement, 'reference_paiement' => texte_ou_null($d['reference_paiement'] ?? null, 60),
              'operateur_paiement' => $paiement === 'mobile_money' ? texte_ou_null($d['operateur_paiement'] ?? null, 40) : null];
        if ($paiement === 'credit') $e['montant_recu'] = 0;
        $f = creer_facture($e, $lignes, $uid);
        $db->prepare('UPDATE ventes SET client_id = :c, client_adresse = :a, objet = :o, echeance = :ech, notes = :n WHERE id = :id')
           ->execute([':c' => $clientId, ':a' => texte_ou_null($c['adresse'] ?? null, 255), ':o' => texte_ou_null($d['objet'] ?? null, 255),
                      ':ech' => $echeance ?: null, ':n' => texte_ou_null($d['notes'] ?? null, 1000), ':id' => $f['id']]);
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('facture_client', "{$f['numero']} ({$type}) — " . ($c['nom'] ?? ''));
    certifier_vente($f['id']);
    return $f['id'];
}

// ---------------------------------------------------------------------
//  Montant en lettres (français, FCFA)
// ---------------------------------------------------------------------
function nombre_en_lettres(int $n): string
{
    if ($n === 0) return 'zéro';
    if ($n < 0) return 'moins ' . nombre_en_lettres(-$n);
    $u = ['', 'un', 'deux', 'trois', 'quatre', 'cinq', 'six', 'sept', 'huit', 'neuf', 'dix', 'onze', 'douze', 'treize',
          'quatorze', 'quinze', 'seize', 'dix-sept', 'dix-huit', 'dix-neuf'];
    $d = ['', 'dix', 'vingt', 'trente', 'quarante', 'cinquante', 'soixante', 'soixante', 'quatre-vingt', 'quatre-vingt'];
    $cent = function (int $x) use ($u, $d): string {           // 0 … 999
        $s = '';
        $c = intdiv($x, 100);
        $r = $x % 100;
        if ($c > 0) $s = $c > 1 ? $u[$c] . ' cent' . ($r === 0 ? 's' : '') : 'cent';
        if ($r > 0) {
            if ($r < 20) {
                $m = $u[$r];
            } else {
                $dz = intdiv($r, 10);
                $un = $r % 10;
                if ($dz === 7 || $dz === 9) $m = $d[$dz] . ($dz === 7 && $un === 1 ? '-et-' : '-') . $u[10 + $un];
                else $m = $d[$dz] . ($un === 1 && $dz < 8 ? '-et-un' : ($un ? '-' . $u[$un] : ($dz === 8 ? 's' : '')));
            }
            $s .= ($s ? ' ' : '') . $m;
        }
        return $s;
    };
    $parts = [];
    foreach ([[1000000000, 'milliard'], [1000000, 'million'], [1000, 'mille'], [1, '']] as [$v, $nom]) {
        $q = intdiv($n, $v);
        $n %= $v;
        if ($q === 0) continue;
        if ($v === 1000) $parts[] = $q === 1 ? 'mille' : preg_replace('/(cent|vingt)s$/', '$1', $cent($q)) . ' mille';
        elseif ($v === 1) $parts[] = $cent($q);
        else $parts[] = $cent($q) . ' ' . $nom . ($q > 1 ? 's' : '');
    }
    return implode(' ', $parts);
}

function montant_en_lettres(float $m): string
{
    $s = nombre_en_lettres((int) round($m));
    return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1) . ' francs CFA';
}

// ---------------------------------------------------------------------
//  Modèle d'affichage commun (page A4, export Word, cas de test DGI)
// ---------------------------------------------------------------------
function modele_facture_client(array $v): array
{
    $ht = ($v['mode_prix'] ?? 'TTC') === 'HT';
    $lignes = [];
    foreach ($v['lignes'] as $i => $l) {
        $lignes[] = [
            'n' => $i + 1, 'ref' => (string) ($l['code_barre'] ?? ''), 'designation' => $l['designation'],
            'qte' => rtrim(rtrim(number_format((float) $l['quantite'], 3, ',', ''), '0'), ','),
            'unite' => $l['unite'] === 'piece' ? 'unité' : $l['unite'],
            'pu' => (float) ($ht ? $l['prix_unitaire_ht'] : $l['prix_unitaire']), 'groupe' => $l['groupe_taxe'], 'taux' => (float) $l['taux_tva'],
            'ts' => (float) $l['taxe_specifique'], 'montant' => (float) ($ht ? $l['montant_ht'] : $l['montant_ttc']),
        ];
    }
    $libGroupes = groupes_taxe(true);
    $groupes = array_map(fn($g) => $g + ['libelle' => $libGroupes[$g['code']]['libelle'] ?? ''], $v['taxes']['groupes']);
    $net = (float) $v['total_ttc'] + (float) $v['isb_montant'];
    return [
        'ht' => $ht, 'lignes' => $lignes, 'groupes' => $groupes, 'net' => $net,
        'titre' => mb_strtoupper(libelle_type_facture($v['type'])), 'avoir' => est_avoir($v['type']),
        'lettres' => montant_en_lettres($net),
        'canal' => $v['certif_canal'] ?: canal_pour($v),
    ];
}

/**
 * Corps HTML de la facture A4 : page, impression et cas de test DGI.
 * $o['mention_test'] : bandeau des exemples générés pour la DGI ; $o['logo'] : URL du logo.
 */
function html_facture_client(array $v, array $o = []): string
{
    $m = modele_facture_client($v);
    $logo = $o['logo'] ?? logo_url();
    $sim = canal_simule($m['canal']);
    $avecTs = (float) $v['total_ts'] > 0;
    ob_start();
    ?>
<article class="facture-a4">
    <?php if (!empty($o['mention_test'])): ?><div class="fa4-test"><?= e($o['mention_test']) ?></div><?php endif; ?>
    <header class="fa4-tete">
        <div class="fa4-emetteur">
            <?php if ($logo): ?><img class="fa4-logo" src="<?= e($logo) ?>" alt=""><?php endif; ?>
            <div>
                <div class="fa4-nom"><?= e(param('boutique_nom')) ?></div>
                <?php if (param('boutique_slogan')): ?><div class="fa4-slogan"><?= e(param('boutique_slogan')) ?></div><?php endif; ?>
                <div><?= e(param('boutique_adresse')) ?></div>
                <div>Tél. <?= e(param('boutique_tel')) ?><?= param('boutique_email') ? ' · ' . e(param('boutique_email')) : '' ?></div>
                <div>NIF <strong><?= e(param('nif')) ?></strong><?= param('rccm') ? ' · RCCM ' . e(param('rccm')) : '' ?></div>
            </div>
        </div>
        <div class="fa4-doc">
            <div class="fa4-titre"><?= e($m['titre']) ?></div>
            <table>
                <tr><th>N°</th><td class="mono"><?= e($v['numero']) ?></td></tr>
                <tr><th>Date</th><td><?= e(date('d/m/Y', strtotime($v['created_at']))) ?></td></tr>
                <?php if (!empty($v['echeance']) && !$m['avoir']): ?><tr><th>Échéance</th><td><?= e(date('d/m/Y', strtotime($v['echeance']))) ?></td></tr><?php endif; ?>
                <tr><th>Prix</th><td><?= $m['ht'] ? 'Hors taxes (HT)' : 'Toutes taxes comprises (TTC)' ?></td></tr>
            </table>
        </div>
    </header>

    <section class="fa4-parties">
        <div class="fa4-client">
            <div class="fa4-etiquette"><?= $m['avoir'] ? 'Client' : 'Facturé à' ?></div>
            <div class="fa4-client-nom"><?= e($v['client_nom'] ?: '—') ?></div>
            <?php if ($v['client_nif']): ?><div>NIF : <strong><?= e($v['client_nif']) ?></strong></div><?php endif; ?>
            <?php if (!empty($v['client_adresse'])): ?><div><?= e($v['client_adresse']) ?></div><?php endif; ?>
            <?php if ($v['client_tel']): ?><div>Tél. <?= e($v['client_tel']) ?></div><?php endif; ?>
        </div>
        <div class="fa4-objet">
            <?php if (!empty($v['objet'])): ?><div class="fa4-etiquette">Objet</div><div><?= e($v['objet']) ?></div><?php endif; ?>
            <?php if ($m['avoir']): ?>
                <div class="fa4-etiquette mt">Facture annulée</div><div class="mono"><?= e($v['numero_origine']) ?><?= $v['dgi_code_origine'] ? ' — ' . e(code_dgi_affiche($v['dgi_code_origine'])) : '' ?></div>
                <div class="fa4-etiquette mt">Motif</div><div><?= e($v['motif_avoir']) ?></div>
            <?php endif; ?>
            <?php if (est_export($v['type'])): ?><div class="fa4-etiquette mt">Opération</div><div>Exportation</div><?php endif; ?>
        </div>
    </section>

    <table class="fa4-lignes">
        <thead><tr><th class="c">N°</th><th>Désignation</th><th class="r">Qté</th><th>Unité</th><th class="r">P.U. <?= $m['ht'] ? 'HT' : 'TTC' ?></th><th class="c">Taxe</th><?php if ($avecTs): ?><th class="r">Taxe spéc.</th><?php endif; ?><th class="r">Montant <?= $m['ht'] ? 'HT' : 'TTC' ?></th></tr></thead>
        <tbody>
        <?php foreach ($m['lignes'] as $l): ?>
            <tr><td class="c"><?= $l['n'] ?></td><td><?= e($l['designation']) ?><?= $l['ref'] ? '<div class="fa4-ref">Réf. ' . e($l['ref']) . '</div>' : '' ?></td>
                <td class="r"><?= e($l['qte']) ?></td><td><?= e($l['unite']) ?></td><td class="r"><?= money($l['pu'], false) ?></td>
                <td class="c"><?= e($l['groupe']) ?><?= $l['taux'] > 0 ? ' (' . e(fmt_taux($l['taux'])) . ')' : '' ?></td>
                <?php if ($avecTs): ?><td class="r"><?= $l['ts'] > 0 ? money($l['ts'], false) : '' ?></td><?php endif; ?>
                <td class="r b"><?= money($l['montant'], false) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>

    <section class="fa4-bas">
        <div class="fa4-gauche">
            <table class="fa4-taxes">
                <thead><tr><th>Groupe de taxe</th><th class="r">Base HT</th><th class="r">TVA</th><th class="r">TTC</th></tr></thead>
                <tbody><?php foreach ($m['groupes'] as $g): ?>
                    <tr><td><?= e($g['code']) ?> — <?= e($g['libelle']) ?></td><td class="r"><?= money($g['ht'], false) ?></td><td class="r"><?= money($g['tva'], false) ?></td><td class="r"><?= money($g['ttc'], false) ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
            <p class="fa4-lettres"><?= $m['avoir'] ? 'Arrêté le présent avoir' : 'Arrêtée la présente facture' ?> à la somme de : <strong><?= e($m['lettres']) ?></strong>.</p>
            <p class="fa4-paiement">Règlement : <strong><?= e(libelle_paiement($v['mode_paiement'])) ?></strong><?= $v['operateur_paiement'] ? ' (' . e($v['operateur_paiement']) . ')' : '' ?><?= $v['reference_paiement'] ? ' · Réf. ' . e($v['reference_paiement']) : '' ?></p>
        </div>
        <table class="fa4-totaux">
            <tr><th>Total HT</th><td><?= money($v['total_ht']) ?></td></tr>
            <tr><th>TVA</th><td><?= money($v['total_tva']) ?></td></tr>
            <?php if ($avecTs): ?><tr><th>Taxe spécifique</th><td><?= money($v['total_ts']) ?></td></tr><?php endif; ?>
            <tr class="b"><th>Total TTC</th><td><?= money($v['total_ttc']) ?></td></tr>
            <?php if ((float) $v['isb_montant'] > 0): ?><tr><th>Précompte ISB (<?= e(fmt_taux($v['isb_taux'])) ?>)</th><td><?= money($v['isb_montant']) ?></td></tr><?php endif; ?>
            <tr class="fa4-net"><th><?= $m['avoir'] ? 'Net à rembourser' : 'Net à payer' ?></th><td><?= money($m['net']) ?></td></tr>
        </table>
    </section>

    <?php if ($v['statut_dgi'] === 'certifiee'): ?>
        <section class="fa4-certif">
            <div class="fa4-qr" data-qr="<?= e($v['dgi_qr']) ?>"></div>
            <div>
                <div class="b"><?= in_array($m['canal'], ['mcf', 'mcf_sim'], true) ? 'Facture certifiée — MCF' : 'Facture certifiée — e-MCF DGI' ?></div>
                <div>Code SECeF / DGI : <span class="mono b"><?= e(code_dgi_affiche($v['dgi_code'])) ?></span></div>
                <div>NIM : <span class="mono"><?= e($v['dgi_nim']) ?></span> · Compteurs : <span class="mono"><?= e($v['dgi_compteurs']) ?></span></div>
                <div>Certifiée le <?= e(date('d/m/Y à H:i:s', strtotime($v['dgi_date']))) ?></div>
                <div class="fa4-petit">Scannez le QR code pour vérifier l'authenticité de la facture.</div>
                <?php if ($sim): ?><div class="fa4-sim"><?= $m['canal'] === 'mcf_sim' ? 'MCF SIMULÉ' : 'e-MCF SIMULÉ' ?> — DOCUMENT DE TEST SANS VALEUR FISCALE</div><?php endif; ?>
            </div>
        </section>
    <?php else: ?>
        <div class="fa4-non-certif">FACTURE EN ATTENTE DE CERTIFICATION — ce document n'est pas une facture certifiée<?= $v['dgi_message'] ? ' (' . e($v['dgi_message']) . ')' : '' ?>.</div>
    <?php endif; ?>

    <?php if (!empty($v['notes'])): ?><section class="fa4-notes"><div class="fa4-etiquette">Conditions et mentions</div><?= nl2br(e($v['notes'])) ?></section><?php endif; ?>
    <footer class="fa4-pied"><?= e(param('facture_pied', '')) ?><div class="fa4-editeur">Établie par <?= e($v['vendeur']) ?> · <?= e(APP_NOM) ?></div></footer>
</article>
    <?php
    return (string) ob_get_clean();
}

/** Feuille de style de la facture A4 (écran + impression). */
function css_facture_client(): string
{
    return <<<'CSS'
.facture-a4{background:#fff;color:#111;width:210mm;min-height:297mm;margin:0 auto;padding:14mm 14mm 12mm;box-sizing:border-box;font:10.5pt/1.35 "Segoe UI",Arial,sans-serif;position:relative}
.facture-a4 .mono{font-family:Consolas,"Courier New",monospace}.facture-a4 .b{font-weight:700}.facture-a4 .r{text-align:right}.facture-a4 .c{text-align:center}
.fa4-test{border:2px dashed #b45309;color:#92400e;background:#fffbeb;text-align:center;font-weight:700;padding:2mm;margin-bottom:4mm;font-size:9.5pt}
.fa4-tete{display:flex;justify-content:space-between;gap:8mm;border-bottom:2px solid var(--fa4,#1f4e79);padding-bottom:4mm}
.fa4-emetteur{display:flex;gap:4mm;align-items:flex-start;font-size:9.5pt}.fa4-logo{max-width:32mm;max-height:24mm;object-fit:contain}
.fa4-nom{font-size:15pt;font-weight:800;color:var(--fa4,#1f4e79)}.fa4-slogan{font-style:italic;color:#555}
.fa4-doc{text-align:right;min-width:62mm}.fa4-titre{font-size:14pt;font-weight:800;color:var(--fa4,#1f4e79);margin-bottom:2mm}
.fa4-doc table{margin-left:auto;font-size:9.5pt;border-collapse:collapse}.fa4-doc th{text-align:left;padding:.4mm 3mm .4mm 0;color:#555;font-weight:600}.fa4-doc td{text-align:right}
.fa4-parties{display:flex;gap:6mm;margin:5mm 0}.fa4-client,.fa4-objet{flex:1;border:1px solid #cfd8e3;border-radius:2mm;padding:3mm 4mm;font-size:9.5pt}
.fa4-client{background:#f6f8fb}.fa4-client-nom{font-size:12pt;font-weight:700}.fa4-etiquette{font-size:8pt;text-transform:uppercase;letter-spacing:.05em;color:#667;font-weight:700}.fa4-etiquette.mt{margin-top:2mm}
.fa4-lignes{width:100%;border-collapse:collapse;font-size:9.5pt}.fa4-lignes th{background:var(--fa4,#1f4e79);color:#fff;padding:1.6mm 2mm;text-align:left}.fa4-lignes th.r{text-align:right}.fa4-lignes th.c{text-align:center}
.fa4-lignes td{padding:1.6mm 2mm;border-bottom:1px solid #e3e8ef;vertical-align:top}.fa4-lignes tbody tr:nth-child(even) td{background:#f8fafc}.fa4-ref{font-size:8pt;color:#666}
.fa4-bas{display:flex;gap:6mm;margin-top:5mm;align-items:flex-start}.fa4-gauche{flex:1}
.fa4-taxes{width:100%;border-collapse:collapse;font-size:8.5pt}.fa4-taxes th{background:#eef2f7;padding:1mm 2mm;text-align:left}.fa4-taxes th.r{text-align:right}.fa4-taxes td{padding:1mm 2mm;border-bottom:1px solid #e3e8ef}
.fa4-lettres,.fa4-paiement{font-size:9pt;margin:3mm 0 0}
.fa4-totaux{min-width:72mm;border-collapse:collapse;font-size:10pt}.fa4-totaux th{text-align:left;padding:1.2mm 3mm;font-weight:600;color:#333}.fa4-totaux td{text-align:right;padding:1.2mm 3mm;white-space:nowrap}
.fa4-totaux tr{border-bottom:1px solid #e3e8ef}.fa4-net th,.fa4-net td{background:var(--fa4,#1f4e79);color:#fff;font-size:12pt;font-weight:800}
.fa4-certif{display:flex;gap:5mm;align-items:center;margin-top:6mm;border:1.5px solid #198754;border-radius:2mm;padding:3mm 4mm;font-size:9.5pt;break-inside:avoid}
.fa4-qr{width:30mm;height:30mm;flex:none}.fa4-qr svg,.fa4-qr img{width:30mm;height:30mm;display:block}.fa4-petit{font-size:8pt;color:#555}
.fa4-sim{margin-top:1.5mm;font-weight:800;color:#b45309;font-size:8.5pt}
.fa4-non-certif{margin-top:6mm;border:2px solid #dc3545;color:#b02a37;padding:3mm;text-align:center;font-weight:700}
.fa4-notes{margin-top:5mm;font-size:9pt;border-left:3px solid var(--fa4,#1f4e79);padding-left:3mm}
.fa4-pied{margin-top:8mm;border-top:1px solid #cfd8e3;padding-top:2mm;font-size:8pt;color:#555;text-align:center}.fa4-editeur{margin-top:1mm;color:#888}
@media print{@page{size:A4;margin:0}body{background:#fff!important}.facture-a4{margin:0;box-shadow:none}.no-print{display:none!important}}
CSS;
}

/** Script qui dessine les QR codes des factures A4 (qrcode.js doit être chargé) et garde leur matrice (export Word). */
function js_qr_facture(): string
{
    return <<<'JS'
document.querySelectorAll('.fa4-qr[data-qr]').forEach(el => {
    if (!window.qrcode || !el.dataset.qr) return;
    const q = qrcode(0, 'M'); q.addData(el.dataset.qr); q.make();
    el.innerHTML = q.createSvgTag({cellSize: 4, margin: 0, scalable: true});
    const n = q.getModuleCount(), lignes = [];
    for (let y = 0; y < n; y++) { let l = ''; for (let x = 0; x < n; x++) l += q.isDark(y, x) ? '1' : '0'; lignes.push(l); }
    el.dataset.matrice = lignes.join(',');
});
JS;
}

/** Document Word de la facture (mise en page fidèle à la page A4, modifiable). */
function docx_facture_client(array $v, ?string $qrPng): Docx
{
    require_once __DIR__ . '/docx.php';
    $m = modele_facture_client($v);
    $coul = ltrim((string) param('couleur_principale', '#1f4e79'), '#') ?: '1F4E79';
    $d = new Docx(['taille' => 10]);
    $d->piedDePage(trim((string) param('facture_pied', '')) ?: (string) param('boutique_nom'));
    $L = $d->largeurUtile();

    // En-tête : émetteur | document
    $logo = (string) param('logo', '');
    $emetteur = [];
    if ($logo && is_file(APP_ROOT . '/' . $logo) && @getimagesize(APP_ROOT . '/' . $logo)) {
        $emetteur[] = [$d->runImage((string) file_get_contents(APP_ROOT . '/' . $logo), 2.6)];
    }
    $emetteur[] = [['t' => (string) param('boutique_nom'), 'b' => true, 'sz' => 15, 'color' => $coul]];
    if (param('boutique_slogan')) $emetteur[] = [['t' => (string) param('boutique_slogan'), 'i' => true, 'color' => '555555']];
    $emetteur[] = (string) param('boutique_adresse');
    $emetteur[] = 'Tél. ' . param('boutique_tel') . (param('boutique_email') ? ' · ' . param('boutique_email') : '');
    $emetteur[] = [['t' => 'NIF '], ['t' => (string) param('nif'), 'b' => true], ['t' => param('rccm') ? ' · RCCM ' . param('rccm') : '']];
    $doc = [[['t' => $m['titre'], 'b' => true, 'sz' => 14, 'color' => $coul]], 'N° ' . $v['numero'], 'Date : ' . date('d/m/Y', strtotime($v['created_at']))];
    if (!empty($v['echeance']) && !$m['avoir']) $doc[] = 'Échéance : ' . date('d/m/Y', strtotime($v['echeance']));
    $doc[] = 'Prix : ' . ($m['ht'] ? 'hors taxes (HT)' : 'toutes taxes comprises (TTC)');
    $d->table([[['c' => ['paras' => $emetteur], 'valign' => 'top'], ['c' => ['paras' => $doc], 'align' => 'right', 'valign' => 'top']]],
              ['borders' => false, 'widths' => [(int) ($L * .6), $L - (int) ($L * .6)], 'sz' => 9.5]);
    $d->p('', ['border' => $coul, 'after' => 120]);

    // Client | objet
    $client = [[['t' => $m['avoir'] ? 'CLIENT' : 'FACTURÉ À', 'b' => true, 'sz' => 8, 'color' => '666677']],
               [['t' => (string) ($v['client_nom'] ?: '—'), 'b' => true, 'sz' => 12]]];
    if ($v['client_nif']) $client[] = [['t' => 'NIF : '], ['t' => (string) $v['client_nif'], 'b' => true]];
    if (!empty($v['client_adresse'])) $client[] = (string) $v['client_adresse'];
    if ($v['client_tel']) $client[] = 'Tél. ' . $v['client_tel'];
    $objet = [];
    if (!empty($v['objet'])) { $objet[] = [['t' => 'OBJET', 'b' => true, 'sz' => 8, 'color' => '666677']]; $objet[] = (string) $v['objet']; }
    if ($m['avoir']) {
        $objet[] = [['t' => 'FACTURE ANNULÉE', 'b' => true, 'sz' => 8, 'color' => '666677']];
        $objet[] = $v['numero_origine'] . ($v['dgi_code_origine'] ? ' — ' . code_dgi_affiche($v['dgi_code_origine']) : '');
        $objet[] = [['t' => 'MOTIF', 'b' => true, 'sz' => 8, 'color' => '666677']];
        $objet[] = (string) $v['motif_avoir'];
    }
    if (est_export($v['type'])) { $objet[] = [['t' => 'OPÉRATION', 'b' => true, 'sz' => 8, 'color' => '666677']]; $objet[] = 'Exportation'; }
    $cases = [['c' => ['paras' => $client], 'fill' => 'F6F8FB', 'valign' => 'top']];
    if ($objet) $cases[] = ['c' => ['paras' => $objet], 'valign' => 'top'];
    $d->table([$cases], ['widths' => $objet ? [intdiv($L, 2), $L - intdiv($L, 2)] : [intdiv($L, 2)], 'couleur_bord' => 'CFD8E3', 'sz' => 9.5, 'pad' => 80]);

    // Lignes
    $avecTs = (float) $v['total_ts'] > 0;
    $tete = ['N°', 'Désignation', 'Qté', 'Unité', 'P.U. ' . ($m['ht'] ? 'HT' : 'TTC'), 'Taxe'];
    $w = [450, 0, 700, 800, 1300, 950];
    if ($avecTs) { $tete[] = 'Taxe spéc.'; $w[] = 1050; }
    $tete[] = 'Montant ' . ($m['ht'] ? 'HT' : 'TTC');
    $w[] = 1450;
    $w[1] = $L - array_sum($w);
    $rows = [array_map(fn($t) => ['c' => [['t' => $t, 'b' => true, 'color' => 'FFFFFF']], 'fill' => $coul], $tete)];
    foreach ($m['lignes'] as $l) {
        $r = [(string) $l['n'], $l['designation'] . ($l['ref'] ? "\nRéf. " . $l['ref'] : ''), $l['qte'], $l['unite'], money($l['pu'], false),
              $l['groupe'] . ($l['taux'] > 0 ? ' (' . fmt_taux($l['taux']) . ')' : '')];
        if ($avecTs) $r[] = $l['ts'] > 0 ? money($l['ts'], false) : '';
        $r[] = ['c' => [['t' => money($l['montant'], false), 'b' => true]]];
        $rows[] = $r;
    }
    $al = [0 => 'center', 2 => 'right', 4 => 'right', 5 => 'center', count($w) - 1 => 'right'];
    if ($avecTs) $al[count($w) - 2] = 'right';
    $d->table($rows, ['widths' => $w, 'header' => true, 'couleur_bord' => 'CFD8E3', 'sz' => 9, 'align' => $al]);

    // Taxes (gauche) | totaux (droite)
    $tax = [['Groupe de taxe', 'Base HT', 'TVA', 'TTC']];
    foreach ($m['groupes'] as $g) $tax[] = [$g['code'] . ' — ' . $g['libelle'], money($g['ht'], false), money($g['tva'], false), money($g['ttc'], false)];
    $tot = [['Total HT', money($v['total_ht'])], ['TVA', money($v['total_tva'])]];
    if ($avecTs) $tot[] = ['Taxe spécifique', money($v['total_ts'])];
    $tot[] = [['c' => [['t' => 'Total TTC', 'b' => true]]], ['c' => [['t' => money($v['total_ttc']), 'b' => true]]]];
    if ((float) $v['isb_montant'] > 0) $tot[] = ['Précompte ISB (' . fmt_taux($v['isb_taux']) . ')', money($v['isb_montant'])];
    $tot[] = [['c' => [['t' => $m['avoir'] ? 'Net à rembourser' : 'Net à payer', 'b' => true, 'color' => 'FFFFFF', 'sz' => 11]], 'fill' => $coul],
              ['c' => [['t' => money($m['net']), 'b' => true, 'color' => 'FFFFFF', 'sz' => 11]], 'fill' => $coul]];
    $gW = (int) ($L * .58);
    [$a, $b] = [(int) ($gW * .46), (int) ($gW * .18)];
    $d->table($tax, ['widths' => [$a, $b, $b, $gW - $a - 2 * $b],
                     'header' => true, 'fill_header' => 'EEF2F7', 'couleur_bord' => 'E3E8EF', 'sz' => 8.5, 'align' => [1 => 'right', 2 => 'right', 3 => 'right'], 'sans_espace' => true]);
    $d->p('');
    $d->table($tot, ['widths' => [2600, 2000], 'couleur_bord' => 'E3E8EF', 'sz' => 10, 'align' => [1 => 'right'], 'droite' => true]);
    $d->p([($m['avoir'] ? 'Arrêté le présent avoir' : 'Arrêtée la présente facture') . ' à la somme de : ', ['t' => $m['lettres'], 'b' => true], '.'], ['sz' => 9]);
    $d->p(['Règlement : ', ['t' => libelle_paiement($v['mode_paiement']), 'b' => true],
           ($v['operateur_paiement'] ? ' (' . $v['operateur_paiement'] . ')' : '') . ($v['reference_paiement'] ? ' · Réf. ' . $v['reference_paiement'] : '')], ['sz' => 9]);

    // Certification
    if ($v['statut_dgi'] === 'certifiee') {
        $txt = [[['t' => in_array($m['canal'], ['mcf', 'mcf_sim'], true) ? 'Facture certifiée — MCF' : 'Facture certifiée — e-MCF DGI', 'b' => true]],
                [['t' => 'Code SECeF / DGI : '], ['t' => code_dgi_affiche($v['dgi_code']), 'b' => true, 'font' => 'Consolas']],
                'NIM : ' . $v['dgi_nim'] . ' · Compteurs : ' . $v['dgi_compteurs'],
                'Certifiée le ' . date('d/m/Y à H:i:s', strtotime($v['dgi_date'])),
                [['t' => 'Scannez le QR code pour vérifier l\'authenticité de la facture.', 'sz' => 8, 'color' => '555555']]];
        if (canal_simule($m['canal'])) $txt[] = [['t' => ($m['canal'] === 'mcf_sim' ? 'MCF SIMULÉ' : 'e-MCF SIMULÉ') . ' — DOCUMENT DE TEST SANS VALEUR FISCALE', 'b' => true, 'color' => 'B45309', 'sz' => 8.5]];
        $d->table([[['c' => $qrPng ? [$d->runImage($qrPng, 3.0)] : 'QR', 'align' => 'center'], ['c' => ['paras' => $txt]]]],
                  ['widths' => [2000, $L - 2000], 'couleur_bord' => '198754', 'sz' => 9.5, 'pad' => 80]);
    } else {
        $d->p([['t' => 'FACTURE EN ATTENTE DE CERTIFICATION — ce document n\'est pas une facture certifiée.', 'b' => true, 'color' => 'B02A37']],
              ['align' => 'center', 'border' => 'DC3545', 'before' => 120]);
    }
    if (!empty($v['notes'])) {
        $d->p([['t' => 'CONDITIONS ET MENTIONS', 'b' => true, 'sz' => 8, 'color' => '666677']], ['before' => 160]);
        $d->p((string) $v['notes'], ['sz' => 9]);
    }
    $d->p([['t' => 'Établie par ' . $v['vendeur'] . ' · ' . APP_NOM, 'sz' => 8, 'color' => '888888']], ['align' => 'center', 'before' => 200]);
    return $d;
}
