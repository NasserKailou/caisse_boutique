<?php
/**
 * ============================================================================
 *  Module Clinique / cabinet médical — logique métier
 * ============================================================================
 *  Parcours (repris de l'application dicko 2.8) :
 *
 *   1. Accueil : patient (existant ou nouveau) + type de consultation + médecin
 *      + assurance éventuelle → encaissement de la part patient → REÇU CERTIFIÉ
 *      (FV, source « consultation »).
 *   2. Le médecin / l'infirmier prescrit des examens et des soins (prestations
 *      « à facturer »). La caisse les encaisse → BULLETIN D'EXAMENS / ÉTAT DE
 *      SOINS CERTIFIÉ (une FV par document, comme dans dicko).
 *   3. Laboratoire : saisie des résultats ; infirmerie : soins réalisés.
 *   4. Médecin : constantes, observation, diagnostic, ordonnance, prochain RDV.
 *   5. Annulation d'une prestation facturée → AVOIR (FA) partiel certifié ;
 *      annulation de la consultation → FA pour tout ce qui a été facturé.
 *
 *  Tiers payant : le tarif conventionné (prix assuré) est facturé en entier ;
 *  la part de l'assureur (taux de couverture) est un règlement « transfert »
 *  (code V du MCF), le patient paie le reste.
 * ============================================================================
 */
declare(strict_types=1);

require_once __DIR__ . '/ventes.php';

const TYPES_PRESTATION = ['consultation' => 'Consultation', 'examen' => 'Examens', 'soin' => 'Soins'];
const SOURCES_CLINIQUE = ['consultation' => 'consultation', 'examen' => 'examens', 'soin' => 'soins'];

// ---------------------------------------------------------------------
//  Patients
// ---------------------------------------------------------------------

/** Crée ou met à jour un patient ; renvoie son id. */
function enregistrer_patient(array $d, int $userId, ?int $id = null): int
{
    $nom = trim((string) ($d['nom'] ?? ''));
    if ($nom === '') throw new VenteException('Le nom du patient est obligatoire.');
    $tel = preg_replace('/[^\d+ ]/', '', (string) ($d['telephone'] ?? ''));
    $naissance = trim((string) ($d['date_naissance'] ?? ''));
    if ($naissance !== '' && !DateTime::createFromFormat('Y-m-d', $naissance)) {
        throw new VenteException('Date de naissance invalide.');
    }
    $age = ($d['age'] ?? '') !== '' && $d['age'] !== null ? (int) $d['age'] : null;
    if ($age !== null && ($age < 0 || $age > 130)) throw new VenteException('Âge invalide.');
    $sexe = in_array($d['sexe'] ?? '', ['F', 'M'], true) ? $d['sexe'] : null;
    $situation = in_array($d['situation'] ?? '', ['celibataire', 'marie', 'divorce', 'veuf'], true) ? $d['situation'] : null;
    $partenaire = (int) ($d['partenaire_id'] ?? 0) ?: null;

    $champs = [
        ':nom' => mb_substr($nom, 0, 100), ':prenom' => texte_ou_null($d['prenom'] ?? null, 100), ':sexe' => $sexe,
        ':dn' => $naissance ?: null, ':age' => $naissance ? null : $age, ':an' => $naissance || $age === null ? null : (int) date('Y'),
        ':tel' => texte_ou_null($tel, 30), ':adr' => texte_ou_null($d['adresse'] ?? null, 255), ':nif' => texte_ou_null($d['nif'] ?? null, 30),
        ':sit' => $situation, ':gs' => texte_ou_null($d['groupe_sanguin'] ?? null, 4), ':all' => texte_ou_null($d['allergies'] ?? null, 255),
        ':poids' => decimal_ou_null($d['poids'] ?? null), ':part' => $partenaire, ':nass' => texte_ou_null($d['numero_assure'] ?? null, 50),
        ':struct' => texte_ou_null($d['structure'] ?? null, 120), ':taux' => $partenaire ? decimal_ou_null($d['taux_couverture'] ?? null) : null,
        ':contact' => texte_ou_null($d['personne_contact'] ?? null, 150),
    ];
    $db = getDB();
    if ($id) {
        $db->prepare('UPDATE patients SET nom = :nom, prenom = :prenom, sexe = :sexe, date_naissance = :dn, age_declare = :age,
                        annee_age = :an, telephone = :tel, adresse = :adr, nif = :nif, situation = :sit, groupe_sanguin = :gs,
                        allergies = :all, poids = :poids, partenaire_id = :part, numero_assure = :nass, structure = :struct,
                        taux_couverture = :taux, personne_contact = :contact WHERE id = :id')
           ->execute($champs + [':id' => $id]);
        return $id;
    }
    $numero = prochain_code('P', false);
    $db->prepare('INSERT INTO patients (numero, nom, prenom, sexe, date_naissance, age_declare, annee_age, telephone, adresse, nif,
                    situation, groupe_sanguin, allergies, poids, partenaire_id, numero_assure, structure, taux_couverture,
                    personne_contact, created_by)
                  VALUES (:num, :nom, :prenom, :sexe, :dn, :age, :an, :tel, :adr, :nif, :sit, :gs, :all, :poids, :part, :nass,
                    :struct, :taux, :contact, :u)')
       ->execute($champs + [':num' => $numero, ':u' => $userId]);
    $nouveau = (int) $db->lastInsertId();
    audit('patient_cree', "$numero " . mb_strtoupper($nom));
    return $nouveau;
}

function charger_patient(int $id): ?array
{
    $st = getDB()->prepare('SELECT p.*, pa.nom AS partenaire_nom, pa.taux_couverture AS taux_partenaire
                            FROM patients p LEFT JOIN partenaires pa ON pa.id = p.partenaire_id WHERE p.id = :id');
    $st->execute([':id' => $id]);
    return $st->fetch() ?: null;
}

/** Recherche rapide (nom, prénom, téléphone, n° de dossier, n° d'assuré). */
function rechercher_patients(string $q, int $limite = 10): array
{
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $st = getDB()->prepare("SELECT p.id, p.numero, p.nom, p.prenom, p.sexe, p.telephone, p.date_naissance, p.age_declare, p.annee_age,
                                   p.partenaire_id, p.taux_couverture, p.numero_assure, p.structure, pa.nom AS partenaire_nom,
                                   pa.taux_couverture AS taux_partenaire
                            FROM patients p LEFT JOIN partenaires pa ON pa.id = p.partenaire_id
                            WHERE p.actif = 1 AND (p.nom LIKE :q OR p.prenom LIKE :q2 OR CONCAT(p.nom, ' ', COALESCE(p.prenom, '')) LIKE :q3
                                  OR REPLACE(p.telephone, ' ', '') LIKE :t OR p.numero = :n OR p.numero_assure = :n2)
                            ORDER BY p.nom, p.prenom LIMIT " . (int) $limite);
    $st->execute([':q' => "$q%", ':q2' => "$q%", ':q3' => "%$q%", ':t' => '%' . preg_replace('/\s+/', '', $q) . '%',
                  ':n' => strtoupper($q), ':n2' => $q]);
    return array_map(fn($p) => [
        'id' => (int) $p['id'], 'numero' => $p['numero'], 'nom' => nom_patient($p), 'sexe' => $p['sexe'],
        'telephone' => $p['telephone'], 'age' => age_patient($p), 'partenaire_id' => $p['partenaire_id'] ? (int) $p['partenaire_id'] : null,
        'partenaire' => $p['partenaire_nom'], 'numero_assure' => $p['numero_assure'], 'structure' => $p['structure'],
        'taux' => $p['partenaire_id'] ? (float) ($p['taux_couverture'] ?? $p['taux_partenaire']) : null,
    ], $st->fetchAll());
}

/**
 * Recherche par numéro de téléphone (dès 3 chiffres saisis, à l'accueil) : renvoie la fiche
 * complète pour pré-remplir le formulaire. Les séparateurs (espaces, +, -, .) sont ignorés.
 */
function rechercher_patients_tel(string $tel, int $limite = 8): array
{
    $chiffres = preg_replace('/\D/', '', $tel);
    if (strlen($chiffres) < 3) return [];
    $st = getDB()->prepare("SELECT p.*, pa.nom AS partenaire_nom, pa.taux_couverture AS taux_partenaire
                            FROM patients p LEFT JOIN partenaires pa ON pa.id = p.partenaire_id
                            WHERE p.actif = 1 AND REGEXP_REPLACE(COALESCE(p.telephone, ''), '[^0-9]', '') LIKE :t
                            ORDER BY (REGEXP_REPLACE(COALESCE(p.telephone, ''), '[^0-9]', '') LIKE :debut) DESC, p.nom, p.prenom
                            LIMIT " . (int) $limite);
    $st->execute([':t' => "%$chiffres%", ':debut' => "$chiffres%"]);
    return array_map(fn($p) => [
        'id' => (int) $p['id'], 'numero' => $p['numero'], 'nom' => nom_patient($p),
        'nom_seul' => $p['nom'], 'prenom' => $p['prenom'], 'sexe' => $p['sexe'], 'date_naissance' => $p['date_naissance'],
        'age' => age_patient($p), 'telephone' => $p['telephone'], 'adresse' => $p['adresse'],
        'partenaire_id' => $p['partenaire_id'] ? (int) $p['partenaire_id'] : null, 'partenaire' => $p['partenaire_nom'],
        'numero_assure' => $p['numero_assure'], 'structure' => $p['structure'],
        'taux' => $p['partenaire_id'] ? (float) ($p['taux_couverture'] ?? $p['taux_partenaire']) : null,
    ], $st->fetchAll());
}

// ---------------------------------------------------------------------
//  Catalogue des actes et tarification
// ---------------------------------------------------------------------

function charger_acte(int $id, ?string $type = null): array
{
    $st = getDB()->prepare('SELECT * FROM actes WHERE id = :id AND actif = 1' . ($type ? ' AND type = :t' : ''));
    $st->execute($type ? [':id' => $id, ':t' => $type] : [':id' => $id]);
    $a = $st->fetch();
    if (!$a) throw new VenteException('Acte introuvable ou désactivé.');
    return $a;
}

/** Tarif appliqué : conventionné si le patient est pris en charge, sinon normal. */
function tarif_acte(array $acte, bool $assure): float
{
    return (float) ($assure ? $acte['prix_assure'] : $acte['prix']);
}

function actes_actifs(string $type): array
{
    $st = getDB()->prepare('SELECT * FROM actes WHERE type = :t AND actif = 1 ORDER BY categorie, libelle');
    $st->execute([':t' => $type]);
    return $st->fetchAll();
}

// ---------------------------------------------------------------------
//  Consultations
// ---------------------------------------------------------------------

/**
 * Nouvelle consultation : patient (id ou fiche), acte, médecin, assurance,
 * encaissement de la part patient et reçu certifié.
 * @return array{consultation_id:int, vente_id:int}
 */
function creer_consultation(array $d, array $paiement, int $userId): array
{
    $db = getDB();
    $db->beginTransaction();
    try {
        $patientId = (int) ($d['patient_id'] ?? 0);
        if (!$patientId) {
            $patientId = enregistrer_patient($d['patient'] ?? [], $userId);
        }
        $patient = charger_patient($patientId);
        if (!$patient) throw new VenteException('Patient introuvable.');
        $acte = charger_acte((int) ($d['acte_id'] ?? 0), 'consultation');
        $medecinId = (int) ($d['medecin_id'] ?? 0) ?: null;
        if ($medecinId) {
            $st = $db->prepare('SELECT 1 FROM personnel WHERE id = :id AND actif = 1');
            $st->execute([':id' => $medecinId]);
            if (!$st->fetchColumn()) throw new VenteException('Médecin introuvable.');
        } elseif (param('clinique_medecin_obligatoire', '1') === '1') {
            throw new VenteException('Choisissez le médecin traitant.');
        }
        $tp = tiers_payant((int) ($d['partenaire_id'] ?? 0) ?: null, $d['taux_couverture'] ?? null);
        $assure = $tp['partenaire_id'] !== null;
        if ($assure && (int) $patient['partenaire_id'] !== $tp['partenaire_id']) {
            // l'assureur choisi devient l'assureur habituel du patient (comme dans dicko)
            $db->prepare('UPDATE patients SET partenaire_id = :p, numero_assure = COALESCE(:n, numero_assure),
                            structure = COALESCE(:s, structure) WHERE id = :id')
               ->execute([':p' => $tp['partenaire_id'], ':n' => texte_ou_null($d['numero_assure'] ?? null, 50),
                          ':s' => texte_ou_null($d['structure'] ?? null, 120), ':id' => $patientId]);
        }

        $numero = prochain_code('C');
        $db->prepare('INSERT INTO consultations (numero, patient_id, acte_id, medecin_id, partenaire_id, taux_couverture, numero_assure,
                        structure, motif, statut, ticket_id, created_by)
                      VALUES (:n, :p, :a, :m, :part, :taux, :nass, :st, :motif, "attente", :tk, :u)')
           ->execute([':n' => $numero, ':p' => $patientId, ':a' => $acte['id'], ':m' => $medecinId, ':part' => $tp['partenaire_id'],
                      ':taux' => $tp['taux_couverture'],
                      ':nass' => $assure ? (texte_ou_null($d['numero_assure'] ?? null, 50) ?? $patient['numero_assure']) : null,
                      ':st' => $assure ? (texte_ou_null($d['structure'] ?? null, 120) ?? $patient['structure']) : null,
                      ':motif' => texte_ou_null($d['motif'] ?? null, 255), ':tk' => (int) ($d['ticket_id'] ?? 0) ?: null, ':u' => $userId]);
        $consultationId = (int) $db->lastInsertId();

        $prix   = tarif_acte($acte, $assure);
        $remise = max(0.0, min($prix, (float) ($d['remise'] ?? 0)));
        $db->prepare('INSERT INTO prestations (consultation_id, acte_id, type, libelle, quantite, prix_unitaire, remise, montant, groupe_taxe, created_by)
                      VALUES (:c, :a, "consultation", :l, 1, :pu, :r, :m, :g, :u)')
           ->execute([':c' => $consultationId, ':a' => $acte['id'], ':l' => $acte['libelle'], ':pu' => $prix, ':r' => $remise,
                      ':m' => $prix - $remise, ':g' => $acte['groupe_taxe'], ':u' => $userId]);

        if (!empty($d['ticket_id'])) {
            $db->prepare("UPDATE files_tickets SET patient_id = :p, statut = 'termine', termine_at = NOW() WHERE id = :t")
               ->execute([':p' => $patientId, ':t' => (int) $d['ticket_id']]);
        }
        $venteId = facturer_prestations_tx($consultationId, 'consultation', $paiement, $userId);
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('consultation', "$numero créée");
    certifier_vente($venteId);
    return ['consultation_id' => $consultationId, 'vente_id' => $venteId];
}

function charger_consultation(int $id): ?array
{
    $db = getDB();
    $st = $db->prepare("SELECT c.*, a.libelle AS acte_libelle, p.numero AS patient_numero, p.sexe, p.date_naissance, p.age_declare,
                               p.annee_age, p.telephone, p.adresse, p.groupe_sanguin, p.allergies,
                               TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient_nom,
                               TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', m.nom)) AS medecin_nom, m.specialite,
                               pa.nom AS partenaire_nom, CONCAT(u.prenom, ' ', u.nom) AS cree_par
                        FROM consultations c
                        JOIN patients p ON p.id = c.patient_id
                        JOIN actes a ON a.id = c.acte_id
                        LEFT JOIN personnel m ON m.id = c.medecin_id
                        LEFT JOIN partenaires pa ON pa.id = c.partenaire_id
                        LEFT JOIN utilisateurs u ON u.id = c.created_by
                        WHERE c.id = :id");
    $st->execute([':id' => $id]);
    $c = $st->fetch();
    if (!$c) return null;
    $c['age'] = age_patient($c);
    $st = $db->prepare('SELECT pr.*, v.numero AS facture, v.statut_dgi, a.numero AS avoir,
                               TRIM(CONCAT(COALESCE(ur.prenom, ""), " ", COALESCE(ur.nom, ""))) AS realise_par_nom
                        FROM prestations pr LEFT JOIN ventes v ON v.id = pr.vente_id LEFT JOIN ventes a ON a.id = pr.avoir_id
                        LEFT JOIN utilisateurs ur ON ur.id = pr.realise_par
                        WHERE pr.consultation_id = :id ORDER BY FIELD(pr.type, "consultation", "examen", "soin"), pr.id');
    $st->execute([':id' => $id]);
    $c['prestations'] = $st->fetchAll();
    $st = $db->prepare("SELECT id, numero, type, source, total_ttc, part_patient, part_assureur, statut_dgi, avoir_id, dgi_code, created_at
                        FROM ventes WHERE module = 'clinique' AND source_id = :id ORDER BY id");
    $st->execute([':id' => $id]);
    $c['factures'] = $st->fetchAll();
    $st = $db->prepare('SELECT * FROM ordonnances WHERE consultation_id = :id ORDER BY id');
    $st->execute([':id' => $id]);
    $c['ordonnances'] = $st->fetchAll();
    return $c;
}

/** Ajoute des examens / soins prescrits (statut « à facturer »). */
function ajouter_prestations(int $consultationId, string $type, array $items, int $userId): int
{
    if (!in_array($type, ['examen', 'soin'], true)) throw new VenteException('Type de prestation invalide.');
    $db = getDB();
    $st = $db->prepare('SELECT * FROM consultations WHERE id = :id');
    $st->execute([':id' => $consultationId]);
    $c = $st->fetch();
    if (!$c) throw new VenteException('Consultation introuvable.');
    if ($c['statut'] === 'annulee') throw new VenteException('Consultation annulée.');
    $assure = $c['partenaire_id'] !== null;
    $n = 0;
    foreach ($items as $it) {
        $acte = charger_acte((int) ($it['acte_id'] ?? 0), $type);
        $qte  = max(1, min(99, (int) ($it['quantite'] ?? 1)));
        $prix = tarif_acte($acte, $assure);
        $remise = max(0.0, min($prix * $qte, (float) ($it['remise'] ?? 0)));
        $db->prepare('INSERT INTO prestations (consultation_id, acte_id, type, libelle, quantite, prix_unitaire, remise, montant,
                        groupe_taxe, observation, created_by)
                      VALUES (:c, :a, :t, :l, :q, :pu, :r, :m, :g, :o, :u)')
           ->execute([':c' => $consultationId, ':a' => $acte['id'], ':t' => $type, ':l' => $acte['libelle'], ':q' => $qte,
                      ':pu' => $prix, ':r' => $remise, ':m' => $prix * $qte - $remise, ':g' => $acte['groupe_taxe'],
                      ':o' => texte_ou_null($it['observation'] ?? null, 500), ':u' => $userId]);
        $n++;
    }
    if ($n && $c['statut'] === 'attente') {
        $db->prepare("UPDATE consultations SET statut = 'en_cours' WHERE id = :id")->execute([':id' => $consultationId]);
    }
    return $n;
}

/**
 * Facture (FV) les prestations « à facturer » d'un type, dans la transaction
 * courante. La certification est faite par l'appelant, après validation.
 */
function facturer_prestations_tx(int $consultationId, string $type, array $paiement, int $userId): int
{
    $db = getDB();
    $st = $db->prepare('SELECT c.*, TRIM(CONCAT(UPPER(p.nom), " ", COALESCE(p.prenom, ""))) AS patient_nom, p.telephone, p.nif
                        FROM consultations c JOIN patients p ON p.id = c.patient_id WHERE c.id = :id FOR UPDATE');
    $st->execute([':id' => $consultationId]);
    $c = $st->fetch();
    if (!$c) throw new VenteException('Consultation introuvable.');
    if ($c['statut'] === 'annulee') throw new VenteException('Consultation annulée : aucune facturation possible.');

    $st = $db->prepare("SELECT * FROM prestations WHERE consultation_id = :c AND type = :t AND statut = 'a_facturer' ORDER BY id FOR UPDATE");
    $st->execute([':c' => $consultationId, ':t' => $type]);
    $prestations = $st->fetchAll();
    if (!$prestations) throw new VenteException('Aucune prestation à facturer.');

    $lignes = [];
    foreach ($prestations as $p) {
        if ((float) $p['montant'] <= 0) throw new VenteException("Montant nul pour « {$p['libelle']} » : le MCF refuse les lignes à 0.");
        $lignes[] = ligne_facture([
            'prestation_id' => (int) $p['id'], 'designation' => $p['libelle'], 'quantite' => (int) $p['quantite'],
            'prix_unitaire' => $p['prix_unitaire'], 'remise' => $p['remise'], 'groupe_taxe' => $p['groupe_taxe'],
            'montant_ttc' => $p['montant'],
        ]);
    }
    $tot = ventiler_taxes($lignes);
    $pec = $c['partenaire_id'] ? round($tot['ttc'] * (float) $c['taux_couverture'] / 100) : 0;
    $e = [
        'module' => 'clinique', 'source' => SOURCES_CLINIQUE[$type], 'source_id' => $consultationId,
        'client_nom' => $c['patient_nom'], 'client_tel' => $c['telephone'], 'client_nif' => $c['nif'],
        'patient_id' => $c['patient_id'], 'partenaire_id' => $c['partenaire_id'], 'taux_couverture' => $c['taux_couverture'],
    ] + valider_paiement($paiement, $tot['ttc'] - $pec);
    $f = creer_facture($e, $lignes, $userId);
    $upd = $db->prepare("UPDATE prestations SET statut = 'facturee', vente_id = :v WHERE id = :id");
    foreach ($prestations as $p) $upd->execute([':v' => $f['id'], ':id' => $p['id']]);
    return $f['id'];
}

/** Encaisse les examens ou soins prescrits : FV certifiée. */
function facturer_prestations(int $consultationId, string $type, array $paiement, int $userId): int
{
    if (!in_array($type, ['examen', 'soin'], true)) throw new VenteException('Type de prestation invalide.');
    $db = getDB();
    $db->beginTransaction();
    try {
        $venteId = facturer_prestations_tx($consultationId, $type, $paiement, $userId);
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    certifier_vente($venteId);
    return $venteId;
}

/**
 * Retire une prestation : non facturée → supprimée ; facturée → avoir partiel
 * certifié (la ligne de la FV est annulée). Renvoie l'id de l'avoir éventuel.
 */
function retirer_prestation(int $prestationId, string $motif, int $userId): ?int
{
    $db = getDB();
    $st = $db->prepare('SELECT * FROM prestations WHERE id = :id');
    $st->execute([':id' => $prestationId]);
    $p = $st->fetch();
    if (!$p) throw new VenteException('Prestation introuvable.');
    if ($p['type'] === 'consultation') throw new VenteException('Pour la consultation elle-même, annulez la consultation.');
    if ($p['statut'] === 'a_facturer') {
        $db->prepare('DELETE FROM prestations WHERE id = :id')->execute([':id' => $prestationId]);
        return null;
    }
    if ($p['statut'] === 'annulee') throw new VenteException('Prestation déjà annulée.');
    $st = $db->prepare('SELECT id FROM lignes_vente WHERE vente_id = :v AND prestation_id = :p');
    $st->execute([':v' => $p['vente_id'], ':p' => $prestationId]);
    $ligne = $st->fetchColumn();
    if (!$ligne) throw new VenteException('Ligne de facture introuvable.');
    return creer_avoir((int) $p['vente_id'], $motif, $userId, [(int) $ligne]);
}

/** Annule la consultation : avoirs certifiés pour tout ce qui a été facturé. */
function annuler_consultation(int $consultationId, string $motif, int $userId): array
{
    if (mb_strlen(trim($motif)) < 3) throw new VenteException('Indiquez le motif de l\'annulation.');
    $db = getDB();
    $st = $db->prepare('SELECT * FROM consultations WHERE id = :id');
    $st->execute([':id' => $consultationId]);
    $c = $st->fetch();
    if (!$c) throw new VenteException('Consultation introuvable.');
    if ($c['statut'] === 'annulee') throw new VenteException('Consultation déjà annulée.');

    $st = $db->prepare("SELECT id, statut_dgi FROM ventes WHERE module = 'clinique' AND source_id = :c AND type IN ('FV','FT','EV','ET') AND avoir_id IS NULL ORDER BY id");
    $st->execute([':c' => $consultationId]);
    $factures = $st->fetchAll();
    foreach ($factures as $f) {
        if ($f['statut_dgi'] !== 'certifiee') {
            throw new VenteException('Une facture de cette consultation n\'est pas encore certifiée : certifiez-la avant d\'annuler.');
        }
    }
    $avoirs = [];
    foreach ($factures as $f) {
        if (lignes_annulables((int) $f['id'])) $avoirs[] = creer_avoir((int) $f['id'], $motif, $userId);
    }
    $db->prepare("UPDATE prestations SET statut = 'annulee' WHERE consultation_id = :c AND statut = 'a_facturer'")->execute([':c' => $consultationId]);
    $db->prepare("UPDATE consultations SET statut = 'annulee', motif_annulation = :m WHERE id = :id")
       ->execute([':m' => mb_substr(trim($motif), 0, 255), ':id' => $consultationId]);
    audit('consultation_annulee', "{$c['numero']} : $motif");
    return $avoirs;
}

// ---------------------------------------------------------------------
//  Ordonnances
// ---------------------------------------------------------------------

/** @param array $lignes [{medicament, produit_id?, posologie?, duree?, quantite?}] */
function creer_ordonnance(int $consultationId, array $lignes, ?string $notes, int $userId): int
{
    $c = charger_consultation($consultationId);
    if (!$c) throw new VenteException('Consultation introuvable.');
    $lignes = array_values(array_filter($lignes, fn($l) => trim((string) ($l['medicament'] ?? '')) !== ''));
    if (!$lignes) throw new VenteException('Ajoutez au moins un médicament.');
    $db = getDB();
    $db->beginTransaction();
    try {
        $numero = prochain_code('OR');
        $db->prepare('INSERT INTO ordonnances (numero, consultation_id, patient_id, medecin_id, notes, created_by)
                      VALUES (:n, :c, :p, :m, :notes, :u)')
           ->execute([':n' => $numero, ':c' => $consultationId, ':p' => $c['patient_id'], ':m' => $c['medecin_id'],
                      ':notes' => texte_ou_null($notes, 500), ':u' => $userId]);
        $id = (int) $db->lastInsertId();
        $st = $db->prepare('INSERT INTO ordonnance_lignes (ordonnance_id, produit_id, medicament, posologie, duree, quantite)
                            VALUES (:o, :p, :m, :pos, :d, :q)');
        $chk = $db->prepare("SELECT id FROM produits WHERE id = :id AND module = 'pharmacie'");
        foreach ($lignes as $l) {
            $pid = (int) ($l['produit_id'] ?? 0) ?: null;
            if ($pid) { $chk->execute([':id' => $pid]); $pid = $chk->fetchColumn() ? $pid : null; }
            $st->execute([':o' => $id, ':p' => $pid, ':m' => mb_substr(trim($l['medicament']), 0, 200),
                          ':pos' => texte_ou_null($l['posologie'] ?? null, 200), ':d' => texte_ou_null($l['duree'] ?? null, 60),
                          ':q' => max(1, min(99, (int) ($l['quantite'] ?? 1)))]);
        }
        $db->commit();
    } catch (Throwable $t) {
        if ($db->inTransaction()) $db->rollBack();
        throw $t;
    }
    audit('ordonnance', "$numero ({$c['numero']})");
    return $id;
}

function charger_ordonnance(int $id): ?array
{
    $st = getDB()->prepare("SELECT o.*, TRIM(CONCAT(UPPER(p.nom), ' ', COALESCE(p.prenom, ''))) AS patient_nom, p.numero AS patient_numero,
                                   p.date_naissance, p.age_declare, p.annee_age, p.sexe, p.partenaire_id,
                                   COALESCE(p.taux_couverture, pa.taux_couverture) AS taux_patient, pa.nom AS partenaire_nom,
                                   TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', COALESCE(m.nom, ''))) AS medecin_nom, m.specialite,
                                   c.numero AS consultation_numero
                            FROM ordonnances o JOIN patients p ON p.id = o.patient_id
                            LEFT JOIN partenaires pa ON pa.id = p.partenaire_id
                            LEFT JOIN personnel m ON m.id = o.medecin_id LEFT JOIN consultations c ON c.id = o.consultation_id
                            WHERE o.id = :id");
    $st->execute([':id' => $id]);
    $o = $st->fetch();
    if (!$o) return null;
    $o['age'] = age_patient($o);
    $st = getDB()->prepare('SELECT ol.*, pr.nom AS produit_nom, pr.prix_vente, pr.stock, pr.actif AS produit_actif FROM ordonnance_lignes ol
                            LEFT JOIN produits pr ON pr.id = ol.produit_id WHERE ol.ordonnance_id = :id ORDER BY ol.id');
    $st->execute([':id' => $id]);
    $o['lignes'] = $st->fetchAll();
    return $o;
}

/** Pastille de statut de prestation. */
function pastille_prestation(array $p): string
{
    if ($p['statut'] === 'annulee') return '<span class="pastille pastille-ko">Annulée</span>';
    if ($p['statut'] === 'a_facturer') return '<span class="pastille pastille-attente">À encaisser</span>';
    if ($p['type'] !== 'consultation' && !$p['realise']) return '<span class="pastille pastille-info">Payée · à réaliser</span>';
    return '<span class="pastille pastille-ok">' . ($p['type'] === 'consultation' ? 'Payée' : 'Réalisée') . '</span>';
}

function libelle_statut_consultation(string $s): string
{
    return ['attente' => 'En salle d\'attente', 'en_cours' => 'En cours', 'terminee' => 'Terminée', 'annulee' => 'Annulée'][$s] ?? $s;
}
