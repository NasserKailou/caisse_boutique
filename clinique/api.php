<?php
/**
 * API JSON de la clinique (recherches pour les formulaires).
 *   GET ?action=patients&q=…   patients (nom, téléphone, n° de dossier, n° d'assuré)
 *   GET ?action=patients_tel&q=…  patients dont le téléphone contient ces chiffres (≥ 3) — fiche complète
 *   GET ?action=produits&q=…   médicaments du catalogue de la pharmacie (ordonnances)
 */
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/clinique.php';
$_SERVER['HTTP_ACCEPT'] = 'application/json';
$action = (string) ($_GET['action'] ?? '');
session_write_close();

switch ($action) {
    case 'patients':
        exiger_perm('clinique.patients', 'caisse.pharmacie');
        json_reponse(['ok' => true, 'resultats' => rechercher_patients((string) ($_GET['q'] ?? ''))]);
    case 'patients_tel':
        exiger_perm('clinique.patients', 'caisse.pharmacie');
        json_reponse(['ok' => true, 'resultats' => rechercher_patients_tel((string) ($_GET['q'] ?? ''))]);
    case 'produits':
        exiger_perm('clinique.medical');
        json_reponse(['ok' => true, 'resultats' => module_actif('pharmacie') ? rechercher_produits((string) ($_GET['q'] ?? ''), 'pharmacie') : []]);
}
json_reponse(['ok' => false, 'message' => 'Action inconnue.'], 400);
