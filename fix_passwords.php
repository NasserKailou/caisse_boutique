<?php
// ============================================================
//  fix_passwords.php
//  Accès : http://localhost/caisse_boutique/fix_passwords.php
//  A SUPPRIMER après utilisation !
// ============================================================
require_once 'config/database.php';

$comptes = [
    ['username' => 'admin',  'password' => 'admin123',   'role' => 'admin'],
    ['username' => 'moussa', 'password' => 'vendeur123', 'role' => 'vendeur'],
];

$db = getDB();
$resultats = [];

foreach ($comptes as $compte) {
    $hash = password_hash($compte['password'], PASSWORD_BCRYPT, ['cost' => 10]);

    // Vérifier si le compte existe
    $stmt = $db->prepare("SELECT id FROM utilisateurs WHERE username = :u");
    $stmt->execute([':u' => $compte['username']]);
    $existant = $stmt->fetch();

    if ($existant) {
        // Mettre à jour le mot de passe
        $db->prepare("UPDATE utilisateurs SET password = :h WHERE username = :u")
           ->execute([':h' => $hash, ':u' => $compte['username']]);
        $action = 'MIS A JOUR';
    } else {
        // Créer le compte s'il n'existe pas
        $db->prepare("INSERT INTO utilisateurs (nom, prenom, username, password, role)
                      VALUES ('Admin','Super',:u,:h,:r)")
           ->execute([':u' => $compte['username'], ':h' => $hash, ':r' => $compte['role']]);
        $action = 'CREE';
    }

    // Vérification immédiate
    $stmt2 = $db->prepare("SELECT password FROM utilisateurs WHERE username = :u");
    $stmt2->execute([':u' => $compte['username']]);
    $row = $stmt2->fetch();
    $ok  = password_verify($compte['password'], $row['password']) ? '✅ OK' : '❌ ECHEC';

    $resultats[] = [
        'username' => $compte['username'],
        'password' => $compte['password'],
        'action'   => $action,
        'hash'     => substr($hash, 0, 30) . '...',
        'verify'   => $ok,
    ];
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <title>Fix Passwords</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light p-4">
<div class="container" style="max-width:700px">
    <div class="card shadow">
        <div class="card-header bg-primary text-white">
            <h5 class="mb-0">🔐 Correction des mots de passe</h5>
        </div>
        <div class="card-body">
            <table class="table table-bordered table-hover">
                <thead class="table-dark">
                    <tr>
                        <th>Identifiant</th>
                        <th>Mot de passe</th>
                        <th>Action</th>
                        <th>Hash (aperçu)</th>
                        <th>Vérification</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($resultats as $r): ?>
                <tr>
                    <td><strong><?= $r['username'] ?></strong></td>
                    <td><code><?= $r['password'] ?></code></td>
                    <td><span class="badge bg-success"><?= $r['action'] ?></span></td>
                    <td><small class="text-muted"><?= $r['hash'] ?></small></td>
                    <td><?= $r['verify'] ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <div class="alert alert-success mt-3">
                <h6 class="fw-bold">✅ Comptes prêts à utiliser :</h6>
                <ul class="mb-0">
                    <li><strong>Admin :</strong> login = <code>admin</code> / mdp = <code>admin123</code></li>
                    <li><strong>Vendeur :</strong> login = <code>moussa</code> / mdp = <code>vendeur123</code></li>
                </ul>
            </div>

            <div class="alert alert-danger mt-2">
                <strong>⚠️ IMPORTANT :</strong> Supprimez ce fichier après utilisation !<br>
                <code>C:/xampp/htdocs/caisse_boutique/fix_passwords.php</code>
            </div>

            <a href="auth/login.php" class="btn btn-primary mt-2">
                → Aller à la page de connexion
            </a>
        </div>
    </div>
</div>
</body>
</html>
