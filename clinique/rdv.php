<?php
/**
 * Clinique — rendez-vous : agenda, prise de rendez-vous, suivi (honoré / absent / annulé).
 */
require_once __DIR__ . '/_commun.php';
$u  = exiger_perm('clinique.rdv');
$db = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    traiter_post(function () use ($u, $db) {
        if (($_POST['action'] ?? '') === 'statut') {
            $s = in_array($_POST['statut'] ?? '', ['honore', 'annule', 'absent', 'prevu'], true) ? $_POST['statut'] : 'prevu';
            $db->prepare('UPDATE rendez_vous SET statut = :s WHERE id = :id')->execute([':s' => $s, ':id' => (int) $_POST['id']]);
            return 'Rendez-vous mis à jour.';
        }
        $pid = (int) ($_POST['patient_id'] ?? 0) ?: null;
        $nom = trim((string) ($_POST['nom'] ?? ''));
        $tel = trim((string) ($_POST['telephone'] ?? ''));
        if ($pid) {
            $p = charger_patient($pid);
            if (!$p) throw new VenteException('Patient introuvable.');
            $nom = nom_patient($p);
            $tel = $tel ?: (string) $p['telephone'];
        }
        if ($nom === '') throw new VenteException('Indiquez le patient.');
        $d = DateTime::createFromFormat('Y-m-d H:i', ($_POST['date'] ?? '') . ' ' . ($_POST['heure'] ?? '08:00'));
        if (!$d) throw new VenteException('Date ou heure invalide.');
        $db->prepare('INSERT INTO rendez_vous (patient_id, nom, telephone, medecin_id, date_rdv, motif, created_by) VALUES (:p, :n, :t, :m, :d, :mo, :u)')
           ->execute([':p' => $pid, ':n' => mb_substr($nom, 0, 150), ':t' => texte_ou_null($tel, 30), ':m' => (int) ($_POST['medecin_id'] ?? 0) ?: null,
                      ':d' => $d->format('Y-m-d H:i:s'), ':mo' => texte_ou_null($_POST['motif'] ?? null, 255), ':u' => $u['id']]);
        return 'Rendez-vous enregistré pour le ' . $d->format('d/m/Y à H:i') . '.';
    }, 'clinique/rdv.php?du=' . urlencode($_GET['du'] ?? date('Y-m-d')));
}

$du = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['du'] ?? '') ? $_GET['du'] : date('Y-m-d');
$au = date('Y-m-d', strtotime("$du +6 days"));
$st = $db->prepare("SELECT r.*, TRIM(CONCAT(COALESCE(m.prenom, ''), ' ', COALESCE(m.nom, ''))) AS medecin FROM rendez_vous r
                    LEFT JOIN personnel m ON m.id = r.medecin_id WHERE DATE(r.date_rdv) BETWEEN :d AND :a ORDER BY r.date_rdv");
$st->execute([':d' => $du, ':a' => $au]);
$parJour = [];
foreach ($st->fetchAll() as $r) $parJour[substr($r['date_rdv'], 0, 10)][] = $r;
$jours = ['Dim.', 'Lun.', 'Mar.', 'Mer.', 'Jeu.', 'Ven.', 'Sam.'];

layout_debut('Rendez-vous', 'clinique/rdv.php');
?>
<form method="post" class="carte mb-4" aria-labelledby="t-new">
    <?= csrf_field() ?><input type="hidden" name="patient_id" id="patient_id">
    <div class="carte-tete"><h2 id="t-new">Nouveau rendez-vous</h2></div>
    <div class="carte-corps row g-2 align-items-end">
        <div class="col-lg-4" data-recherche="patients" data-garder>
            <label class="form-label" for="q-p">Patient (dossier existant)</label><input class="form-control" id="q-p" type="search" placeholder="Rechercher…">
        </div>
        <div class="col-lg-3"><label class="form-label" for="nom">ou nom</label><input class="form-control" id="nom" name="nom" maxlength="150"></div>
        <div class="col-lg-2"><label class="form-label" for="tel">Téléphone</label><input class="form-control" id="tel" name="telephone" maxlength="30"></div>
        <div class="col-lg-3"><label class="form-label" for="med">Médecin</label><select class="form-select" id="med" name="medecin_id"><option value="">—</option><?= options_medecins() ?></select></div>
        <div class="col-lg-2"><label class="form-label" for="date">Date</label><input class="form-control" type="date" id="date" name="date" min="<?= date('Y-m-d') ?>" required></div>
        <div class="col-lg-2"><label class="form-label" for="heure">Heure</label><input class="form-control" type="time" id="heure" name="heure" value="08:00" required></div>
        <div class="col-lg-6"><label class="form-label" for="motif">Motif</label><input class="form-control" id="motif" name="motif" maxlength="255"></div>
        <div class="col-lg-2"><button class="btn btn-primary w-100">Enregistrer</button></div>
    </div>
</form>

<div class="d-flex align-items-center gap-2 mb-3">
    <a class="btn btn-outline-secondary" href="?du=<?= e(date('Y-m-d', strtotime("$du -7 days"))) ?>" aria-label="Semaine précédente"><i class="bi bi-chevron-left" aria-hidden="true"></i></a>
    <strong>Semaine du <?= e(fmt_date($du, false)) ?> au <?= e(fmt_date($au, false)) ?></strong>
    <a class="btn btn-outline-secondary" href="?du=<?= e(date('Y-m-d', strtotime("$du +7 days"))) ?>" aria-label="Semaine suivante"><i class="bi bi-chevron-right" aria-hidden="true"></i></a>
    <a class="btn btn-link" href="?du=<?= date('Y-m-d') ?>">Aujourd'hui</a>
</div>
<div class="row g-3">
    <?php for ($i = 0; $i < 7; $i++): $j = date('Y-m-d', strtotime("$du +$i days")); ?>
    <div class="col-md-6 col-xl-3">
        <section class="carte h-100<?= $j === date('Y-m-d') ? ' border-success' : '' ?>">
            <div class="carte-tete"><h2><?= $jours[(int) date('w', strtotime($j))] ?> <?= e(date('d/m', strtotime($j))) ?></h2><span class="ms-auto badge text-bg-light"><?= count($parJour[$j] ?? []) ?></span></div>
            <?php if (empty($parJour[$j])): ?><div class="carte-corps text-secondary small">—</div><?php endif; ?>
            <ul class="list-group list-group-flush">
                <?php foreach ($parJour[$j] ?? [] as $r): ?>
                <li class="list-group-item">
                    <div class="d-flex gap-2"><strong class="num"><?= e(substr($r['date_rdv'], 11, 5)) ?></strong><span class="fw-semibold flex-grow-1"><?= e($r['nom']) ?></span>
                        <span class="pastille <?= ['prevu' => 'pastille-info', 'honore' => 'pastille-ok', 'annule' => 'pastille-neutre', 'absent' => 'pastille-ko'][$r['statut']] ?>"><?= e(['prevu' => 'Prévu', 'honore' => 'Honoré', 'annule' => 'Annulé', 'absent' => 'Absent'][$r['statut']]) ?></span></div>
                    <div class="small text-secondary"><?= e($r['motif'] ?? '') ?><?= trim($r['medecin']) ? ' · Dr ' . e($r['medecin']) : '' ?><?= $r['telephone'] ? ' · ' . e($r['telephone']) : '' ?></div>
                    <?php if ($r['statut'] === 'prevu'): ?>
                    <form method="post" class="d-flex gap-1 mt-1">
                        <?= csrf_field() ?><input type="hidden" name="action" value="statut"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                        <button class="btn btn-sm btn-outline-success" name="statut" value="honore">Honoré</button>
                        <button class="btn btn-sm btn-outline-danger" name="statut" value="absent">Absent</button>
                        <button class="btn btn-sm btn-outline-secondary" name="statut" value="annule">Annuler</button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
        </section>
    </div>
    <?php endfor; ?>
</div>
<?php layout_fin(scripts_clinique() . "<script>document.querySelector('[data-recherche]').addEventListener('choix', (e) => {
    document.getElementById('patient_id').value = e.detail.id; document.getElementById('nom').value = e.detail.nom;
    document.getElementById('tel').value = e.detail.telephone || ''; document.getElementById('q-p').value = e.detail.nom; });</script>");
