<?php
/**
 * Socle commun des pages de la clinique / du cabinet médical.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/clinique.php';

/** Liste du personnel actif d'une fonction (médecins par défaut). */
function personnel_actif(string ...$fonctions): array
{
    $fonctions = $fonctions ?: ['medecin'];
    $in = implode(',', array_map(fn($f) => getDB()->quote($f), $fonctions));
    return getDB()->query("SELECT id, nom, prenom, fonction, specialite FROM personnel WHERE actif = 1 AND fonction IN ($in) ORDER BY nom, prenom")->fetchAll();
}

function nom_personnel(array $p): string
{
    return trim(($p['prenom'] ?? '') . ' ' . ($p['nom'] ?? ''));
}

/** <option> des médecins (le médecin connecté est présélectionné). */
function options_medecins(?int $choisi = null): string
{
    $moi = personnel_connecte();
    $choisi ??= ($moi && $moi['fonction'] === 'medecin') ? (int) $moi['id'] : null;
    $h = '';
    foreach (personnel_actif('medecin', 'sage_femme') as $m) {
        $h .= '<option value="' . (int) $m['id'] . '"' . ((int) $m['id'] === $choisi ? ' selected' : '') . '>Dr ' . e(nom_personnel($m))
            . ($m['specialite'] ? ' — ' . e($m['specialite']) : '') . '</option>';
    }
    return $h;
}

function options_partenaires(?int $choisi = null): string
{
    $h = '';
    foreach (getDB()->query('SELECT id, nom, taux_couverture FROM partenaires WHERE actif = 1 ORDER BY nom') as $p) {
        $h .= '<option value="' . (int) $p['id'] . '" data-taux="' . e($p['taux_couverture']) . '"' . ((int) $p['id'] === $choisi ? ' selected' : '') . '>'
            . e($p['nom']) . ' (' . e(fmt_taux($p['taux_couverture'])) . ')</option>';
    }
    return $h;
}

/** Champs de règlement de la part patient (espèces, mobile money, carte, chèque). */
function champs_paiement(string $prefixe = 'pay'): string
{
    $ops = '';
    foreach (operateurs_mobile_money() as $op) $ops .= '<option>' . e($op) . '</option>';
    return <<<HTML
    <div class="row g-2 align-items-end champs-paiement">
        <div class="col-md-4">
            <label class="form-label" for="{$prefixe}-mode">Mode de paiement</label>
            <select class="form-select" id="{$prefixe}-mode" name="mode" data-mode>
                <option value="especes">Espèces</option><option value="mobile_money">Mobile Money</option>
                <option value="carte">Carte bancaire</option><option value="cheque">Chèque</option>
            </select>
        </div>
        <div class="col-md-4" data-si="especes">
            <label class="form-label" for="{$prefixe}-recu">Montant reçu</label>
            <input class="form-control" id="{$prefixe}-recu" name="montant_recu" inputmode="numeric" placeholder="vide = montant exact">
        </div>
        <div class="col-md-4" data-si="mobile_money" hidden>
            <label class="form-label" for="{$prefixe}-op">Opérateur</label>
            <select class="form-select" id="{$prefixe}-op" name="operateur">$ops</select>
        </div>
        <div class="col-md-4" data-si="mobile_money carte cheque" hidden>
            <label class="form-label" for="{$prefixe}-ref">Référence</label>
            <input class="form-control" id="{$prefixe}-ref" name="reference" maxlength="60">
        </div>
    </div>
    HTML;
}

/** Lit le règlement posté ; un montant reçu vide vaut le montant exact. */
function paiement_poste(float $aPayer): array
{
    $mode = (string) ($_POST['mode'] ?? 'especes');
    $recu = preg_replace('/\D/', '', (string) ($_POST['montant_recu'] ?? ''));
    return ['mode' => $mode, 'montant_recu' => $recu === '' ? $aPayer : (float) $recu,
            'operateur' => $_POST['operateur'] ?? null, 'reference' => $_POST['reference'] ?? null];
}

/** Script commun : recherche patient, affichage conditionnel des champs de paiement. */
function scripts_clinique(): string
{
    return '<script>window.CLINIQUE = ' . json_encode(['api' => url('clinique/api.php'), 'devise' => devise()]) . ';</script>'
         . '<script src="' . e(url('assets/js/clinique.js')) . '?v=' . e(APP_VERSION) . '"></script>';
}

/** Bandeau d'identité du patient. */
function bandeau_patient(array $p, string $extra = ''): string
{
    $nom = nom_patient($p);
    $age = age_patient($p);
    $infos = array_filter([
        $p['numero'] ?? null,
        $p['sexe'] ? ($p['sexe'] === 'F' ? 'Femme' : 'Homme') : null,
        $age !== null ? "$age ans" : null,
        $p['telephone'] ?? null,
        !empty($p['groupe_sanguin']) ? 'Groupe ' . $p['groupe_sanguin'] : null,
    ]);
    $h = '<div class="patient-bandeau"><div class="avatar" aria-hidden="true">' . e(mb_strtoupper(mb_substr($nom, 0, 1))) . '</div><div>'
       . '<h2>' . e($nom) . '</h2><div class="meta">' . e(implode(' · ', $infos)) . '</div>';
    if (!empty($p['allergies'])) $h .= '<div class="alerte"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> Allergies : ' . e($p['allergies']) . '</div>';
    return $h . '</div>' . $extra . '</div>';
}
