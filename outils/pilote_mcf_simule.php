<?php
/**
 * =====================================================================
 *  Pilote MCF SIMULÉ : remplace le pilote « Niger_Driver » sur un poste
 *  de test qui n'a pas de boîtier MCF.
 *
 *  Il surveille le dossier d'échange (paramètre « mcf_dossier ») et
 *  répond à chaque <facture>.txt par un .rep (certifiée) ou un .err,
 *  exactement comme le vrai pilote.
 *
 *  Usage : php outils/pilote_mcf_simule.php [--une-fois] [--intervalle=500]
 *
 *  Cas d'usage : tester le canal « MCF (boîtier physique) » de bout en
 *  bout (dépôt du fichier, attente, lecture de la réponse, délai dépassé
 *  si le pilote est arrêté) sans le matériel. Les signatures produites
 *  commencent par « SIMU » et n'ont AUCUNE valeur fiscale : en
 *  environnement PRODUCTION, ce pilote refuse de démarrer.
 * =====================================================================
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit("Script en ligne de commande uniquement.\n");
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/mcf.php';
require_once __DIR__ . '/../dgi_simulateur/McfSimulateur.php';

$opts = getopt('', ['une-fois', 'intervalle::']);
$intervalleMs = max(100, (int) ($opts['intervalle'] ?? 500));
$uneFois = isset($opts['une-fois']);

if (param('certif_environnement', 'TEST') === 'PRODUCTION') {
    fwrite(STDERR, "Environnement PRODUCTION : le pilote simulé est interdit. Utilisez le pilote officiel du MCF.\n");
    exit(2);
}

$dossier = mcf_dossier();
if (!is_dir($dossier) && !@mkdir($dossier, 0775, true)) {
    fwrite(STDERR, "Dossier d'échange introuvable : $dossier\n");
    exit(1);
}

echo "Pilote MCF simulé — dossier : $dossier" . ($uneFois ? '' : " (Ctrl+C pour arrêter)") . "\n";
$sim = new McfSimulateur();

do {
    foreach (glob($dossier . '/*.txt') ?: [] as $f) {
        $base = basename($f, '.txt');
        // Laisse au poste de caisse le temps de finir d'écrire le fichier
        if (time() - (int) @filemtime($f) < 1 && !$uneFois) usleep(200_000);
        $ok = $sim->traiterFichier($dossier, $base);
        printf("[%s] %s → %s\n", date('H:i:s'), $base, $ok ? 'certifiée (.rep)' : 'rejetée (.err)');
    }
    if (!$uneFois) usleep($intervalleMs * 1000);
} while (!$uneFois);
