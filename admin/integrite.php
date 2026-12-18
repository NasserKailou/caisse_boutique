<?php
/**
 * Contrôle d'inaltérabilité : recalcule la chaîne SHA-256 de TOUTES les factures et
 * avoirs (trois modules confondus) et vérifie séquence, liens et contenus.
 * Contrôle complémentaire : numérotation continue par type (FV, FA) et certification.
 * Export CSV du registre (avec l'empreinte de clôture) pour l'archivage ou le contrôle fiscal.
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once __DIR__ . '/../includes/ventes.php';
exiger_perm('admin');
$db = getDB();

$debut = microtime(true);
$chaine = verifier_chaine();
$duree = round((microtime(true) - $debut) * 1000);

// Numérotation continue par type (le numéro se termine par « -AAAA-NNNNNN »)
$trous = [];
foreach (array_keys(TYPES_FACTURE) as $t) {
    $nums = $db->query("SELECT numero FROM ventes WHERE type = '$t' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    $parAn = [];
    foreach ($nums as $n) {
        if (preg_match('/-(\d{4})-(\d+)$/', $n, $m)) $parAn[$m[1]][] = (int) $m[2];
    }
    foreach ($parAn as $an => $seq) {
        sort($seq);
        $attendu = 1;
        foreach ($seq as $s) {
            if ($s !== $attendu) $trous[] = "$t $an : n° " . str_pad((string) $attendu, 6, '0', STR_PAD_LEFT) . ($s - 1 > $attendu ? ' à ' . str_pad((string) ($s - 1), 6, '0', STR_PAD_LEFT) : '') . ' absent(s)';
            $attendu = $s + 1;
        }
    }
}
$resume = $db->query("SELECT module, type, COUNT(*) n, SUM(statut_dgi = 'certifiee') certifiees, MIN(created_at) premiere, MAX(created_at) derniere
                      FROM ventes GROUP BY module, type ORDER BY module, type")->fetchAll();
$derniere = $db->query('SELECT numero, empreinte, rang_chaine, created_at FROM ventes WHERE rang_chaine IS NOT NULL ORDER BY rang_chaine DESC LIMIT 1')->fetch();

if (($_GET['export'] ?? '') === 'csv') {
    audit('export_registre', "{$chaine['total']} document(s)");
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="registre_factures_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    csv_ligne($out, ['rang', 'numero', 'type', 'module', 'date', 'total_ht', 'total_tva', 'total_ttc', 'canal', 'nim', 'code_dgi', 'compteurs', 'empreinte_prec', 'empreinte'], ';');
    foreach ($db->query('SELECT * FROM ventes ORDER BY rang_chaine') as $v) {
        csv_ligne($out, [$v['rang_chaine'], $v['numero'], $v['type'], $v['module'], $v['created_at'], $v['total_ht'], $v['total_tva'], $v['total_ttc'],
                       $v['certif_canal'], $v['dgi_nim'], $v['dgi_code'], $v['dgi_compteurs'], $v['empreinte_prec'], $v['empreinte']], ';');
    }
    csv_ligne($out, ['# Contrôle du ' . date('Y-m-d H:i:s'), $chaine['ok'] ? 'chaîne intacte' : 'ANOMALIES', 'dernière empreinte', $derniere['empreinte'] ?? ''], ';');
    exit;
}
audit('controle_integrite', $chaine['ok'] ? "{$chaine['total']} document(s), chaîne intacte" : count($chaine['erreurs']) . ' anomalie(s)');

layout_debut('Intégrité des factures', 'integrite',
    '<a class="btn btn-outline-secondary" href="?export=csv"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>Exporter le registre</a>');
?>
<div class="alert <?= $chaine['ok'] && !$trous ? 'alert-success' : 'alert-danger' ?> d-flex gap-2 align-items-start">
    <i class="bi <?= $chaine['ok'] && !$trous ? 'bi-shield-check' : 'bi-shield-exclamation' ?> fs-4" aria-hidden="true"></i>
    <div>
        <?php if ($chaine['ok'] && !$trous): ?>
            <strong>Chaîne d'intégrité intacte.</strong> <?= (int) $chaine['total'] ?> facture(s) et avoir(s) contrôlé(s) en <?= $duree ?> ms :
            séquence continue, chaque facture liée à la précédente, aucun contenu modifié après émission.
        <?php else: ?>
            <strong>Anomalies détectées.</strong> <?= count($chaine['erreurs']) + count($trous) ?> problème(s) — détail ci-dessous. Toute modification directe de la base après émission est ainsi révélée.
        <?php endif; ?>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-md-4"><div class="kpi"><div class="kpi-label">Documents chaînés</div><div class="kpi-val"><?= (int) $chaine['total'] ?></div><div class="kpi-sub">FV + FA, trois activités</div></div></div>
    <div class="col-md-8"><div class="kpi"><div class="kpi-label">Empreinte de clôture (dernier maillon)</div>
        <div class="mono small mt-2 text-break"><?= e($derniere['empreinte'] ?? '—') ?></div>
        <div class="kpi-sub"><?= $derniere ? e($derniere['numero']) . ' · rang ' . (int) $derniere['rang_chaine'] . ' · ' . e(fmt_date($derniere['created_at'])) : '' ?> — à noter pour prouver l'état du registre à cette date.</div></div></div>
</div>

<?php if ($chaine['erreurs'] || $trous): ?>
<section class="carte mb-3"><div class="carte-tete"><h2>Anomalies</h2></div>
    <ul class="list-group list-group-flush">
        <?php foreach (array_merge($chaine['erreurs'], $trous) as $er): ?><li class="list-group-item text-danger"><?= e($er) ?></li><?php endforeach; ?>
    </ul></section>
<?php endif; ?>

<section class="carte mb-3"><div class="carte-tete"><h2>Registre par activité</h2></div>
    <table class="table mb-0"><thead><tr><th>Activité</th><th>Type</th><th class="num">Nombre</th><th class="num">Certifiés</th><th>Premier</th><th>Dernier</th></tr></thead><tbody>
    <?php foreach ($resume as $r): ?>
        <tr><td><?= pastille_module($r['module']) ?></td><td><?= e($r['type'] . ' — ' . libelle_type_facture($r['type'])) ?></td><td class="num"><?= (int) $r['n'] ?></td>
            <td class="num <?= (int) $r['certifiees'] < (int) $r['n'] ? 'text-danger fw-bold' : '' ?>"><?= (int) $r['certifiees'] ?></td>
            <td class="small"><?= e(fmt_date($r['premiere'])) ?></td><td class="small"><?= e(fmt_date($r['derniere'])) ?></td></tr>
    <?php endforeach; ?></tbody></table></section>

<section class="carte"><div class="carte-tete"><h2>Principe</h2></div>
    <div class="carte-corps small">
        <p>À l'émission, chaque facture reçoit un <strong>rang</strong> unique et une <strong>empreinte SHA-256</strong> calculée sur son contenu
            (numéro, type, date, montants, lignes, client) <em>et</em> sur l'empreinte de la facture précédente. Modifier, supprimer ou insérer une facture
            casse la chaîne à cet endroit, ce que ce contrôle révèle.</p>
        <p class="mb-0">Une facture n'est jamais modifiée ni supprimée : on l'annule, en tout ou partie, par un <strong>avoir certifié</strong> (FA) qui prend sa place dans la chaîne.</p>
    </div></section>
<?php layout_fin();
