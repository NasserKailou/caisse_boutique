<?php
/**
 * Génération de codes-barres EAN-13 / EAN-8 en SVG (sans dépendance).
 * Utilisé pour imprimer des étiquettes et tester la douchette.
 */
declare(strict_types=1);

function ean_cle(string $sansCle): int
{
    $s = 0;
    $n = strlen($sansCle);
    for ($i = 0; $i < $n; $i++) {
        // Poids 3 sur les positions impaires en partant de la droite
        $s += (int) $sansCle[$n - 1 - $i] * ($i % 2 === 0 ? 3 : 1);
    }
    return (10 - $s % 10) % 10;
}

function ean_valide(string $code): bool
{
    return (bool) preg_match('/^(\d{8}|\d{13})$/', $code) && ean_cle(substr($code, 0, -1)) === (int) substr($code, -1);
}

/** Code balance : 2P + PLU(5) + grammes(5) + clé. */
function ean_poids(string $prefixe, string $plu, float $kg): string
{
    $base = $prefixe . str_pad($plu, 5, '0', STR_PAD_LEFT) . str_pad((string) (int) round($kg * 1000), 5, '0', STR_PAD_LEFT);
    return $base . ean_cle($base);
}

/** SVG d'un code EAN-13 ou EAN-8 ; chaîne vide si le code n'est pas un EAN valide. */
function ean_svg(string $code, int $hauteur = 60, float $module = 2.0): string
{
    if (!ean_valide($code)) return '';
    $L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
    $R = array_map(fn($b) => strtr($b, '01', '10'), $L);
    $G = array_map('strrev', $R);
    $parites = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];

    if (strlen($code) === 13) {
        $p = $parites[(int) $code[0]];
        $bits = '101';
        for ($i = 1; $i <= 6; $i++) $bits .= $p[$i - 1] === 'L' ? $L[(int) $code[$i]] : $G[(int) $code[$i]];
        $bits .= '01010';
        for ($i = 7; $i <= 12; $i++) $bits .= $R[(int) $code[$i]];
        $bits .= '101';
        $gardes = [[0, 3], [45, 50], [92, 95]];
    } else {
        $bits = '101';
        for ($i = 0; $i < 4; $i++) $bits .= $L[(int) $code[$i]];
        $bits .= '01010';
        for ($i = 4; $i < 8; $i++) $bits .= $R[(int) $code[$i]];
        $bits .= '101';
        $gardes = [[0, 3], [31, 36], [64, 67]];
    }

    $marge = 9 * $module;                 // zone de silence
    $largeur = strlen($bits) * $module + 2 * $marge;
    $hTexte = 14;
    $rects = '';
    $n = strlen($bits);
    for ($i = 0; $i < $n; $i++) {
        if ($bits[$i] !== '1') continue;
        $garde = false;
        foreach ($gardes as [$a, $b]) if ($i >= $a && $i < $b) $garde = true;
        $h = $garde ? $hauteur + 6 : $hauteur;
        $rects .= sprintf('<rect x="%.2f" y="0" width="%.2f" height="%d"/>', $marge + $i * $module, $module, $h);
    }
    $texte = htmlspecialchars($code, ENT_QUOTES);
    return sprintf(
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %.2f %d" width="%.2f" height="%d" role="img" aria-label="Code-barres %s">'
        . '<rect width="100%%" height="100%%" fill="#fff"/><g fill="#000">%s</g>'
        . '<text x="50%%" y="%d" font-family="monospace" font-size="12" text-anchor="middle" letter-spacing="2">%s</text></svg>',
        $largeur, $hauteur + $hTexte + 6, $largeur, $hauteur + $hTexte + 6, $texte, $rects, $hauteur + $hTexte + 4, $texte
    );
}
