<?php
/**
 * Socle commun des pages de gestion de la pharmacie (catalogue, réceptions, lots, fournisseurs).
 * La vente au comptoir se fait à la caisse : caisse/index.php?module=pharmacie.
 */
declare(strict_types=1);

require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/pharmacie.php';

const FORMES_MEDICAMENT = ['Comprimé', 'Gélule', 'Sirop', 'Suspension', 'Injectable', 'Perfusion', 'Pommade', 'Crème', 'Collyre',
                           'Suppositoire', 'Sachet', 'Ovule', 'Spray', 'Consommable'];
const LISTES_MEDICAMENT = ['libre' => 'Vente libre', 'liste_I' => 'Liste I', 'liste_II' => 'Liste II', 'stupefiant' => 'Stupéfiant'];

function nombre_saisi(mixed $v): float
{
    return (float) str_replace([' ', ','], ['', '.'], (string) $v);
}

/** Pastille de péremption d'un lot selon les jours restants. */
function pastille_peremption(int $jours): string
{
    $alerte = (int) param('pharma_alerte_jours', '90');
    if ($jours < 0)        return '<span class="pastille pastille-ko">Périmé (' . -$jours . ' j)</span>';
    if ($jours <= 30)      return '<span class="pastille pastille-ko">' . $jours . ' j</span>';
    if ($jours <= $alerte) return '<span class="pastille pastille-attente">' . $jours . ' j</span>';
    return '<span class="pastille pastille-ok">' . $jours . ' j</span>';
}

/** <option> des fournisseurs actifs. */
function options_fournisseurs(?int $choisi = null): string
{
    $h = '';
    foreach (getDB()->query('SELECT id, nom FROM fournisseurs WHERE actif = 1 ORDER BY nom') as $f) {
        $h .= '<option value="' . (int) $f['id'] . '"' . ((int) $f['id'] === $choisi ? ' selected' : '') . '>' . e($f['nom']) . '</option>';
    }
    return $h;
}
