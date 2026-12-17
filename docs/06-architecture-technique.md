# 6. Architecture technique

## 6.1 Pile

PHP 8.2 natif (sans framework, sans Composer) · MySQL/MariaDB via PDO (requêtes préparées, `ERRMODE_EXCEPTION`) · Bootstrap 5.3 et Bootstrap Icons **en local** · JavaScript natif · générateur de QR code `qrcode-generator` (MIT, local). L'application fonctionne **sans Internet**.

## 6.2 Arborescence

```
caisse_boutique/
├── index.php                 Redirection selon le profil
├── auth/                     login.php (PIN / mot de passe), logout.php (POST + CSRF)
├── caisse/                   Profil vendeur
│   ├── index.php             Écran de caisse
│   ├── api.php               API JSON : scan, recherche, vendre, certifier, journée, état DGI
│   └── ticket.php            Ticket 80 mm (facture / avoir) avec QR code
├── admin/                    Profil administrateur
│   ├── index.php             Tableau de bord
│   ├── ventes.php            Factures, relance de certification, avoirs
│   ├── rapports.php          Rapports, TVA, export CSV
│   ├── produits.php          Catalogue + import/export CSV
│   ├── categories.php  stock.php  etiquettes.php
│   ├── utilisateurs.php  parametres.php  dgi.php  journal.php
├── dgi_simulateur/           « Serveur DGI » simulé
│   ├── Simulateur.php        Logique : contrôle, compteurs, signature, vérification
│   ├── api.php               Façade HTTP JSON
│   └── verifier.php          Page publique de vérification (QR code)
├── includes/                 (accès web interdit)
│   ├── bootstrap.php         Socle : config, session, en-têtes de sécurité, BASE_URL
│   ├── helpers.php           e(), url(), money(), CSRF, JSON, paramètres, audit, thème
│   ├── auth.php              Sessions, rôles, anti force brute
│   ├── ventes.php            Métier : codes-barres, taxes, vente, stock, certification, avoirs
│   ├── dgi_client.php        Client de certification (local / HTTP)
│   ├── barcode.php           EAN-13 / EAN-8 en SVG
│   └── layout.php            Gabarit de l'administration
├── config/database.php       Connexion (surcharge possible : config/local.php, ignoré par git)
├── install/install.php       Installateur CLI (accès web interdit)
├── sql/schema.sql            Schéma complet (3 modules, certification, files d'attente)
├── includes/certification.php Moteur de certification commun (4 canaux, TEST/PRODUCTION)
├── includes/mcf.php           Protocole fichiers du MCF (facture .txt, réponse .rep/.err)
├── includes/pharmacie.php     Lots FEFO, réceptions, péremptions
├── includes/clinique.php      Patients, consultations, prestations, ordonnances
├── includes/file_attente.php  Tickets, appels, priorités
├── includes/roles.php         Rôles, permissions, menu
├── pharmacie/ clinique/ file/ Pages des modules
├── mcf/                      Dossier d'échange avec le pilote MCF (accès web interdit)
├── outils/pilote_mcf_simule.php
├── assets/css/app.css        Design system
├── assets/js/caisse.js       Logique de l'écran de caisse
├── assets/vendor/qrcode.js
├── uploads/logo/             Logos (exécution de scripts interdite)
├── docs/                     Cette documentation
└── tests/                    recette_modules.php (CLI) et recette_http.sh (HTTP)
```

## 6.3 Modèle de données (base `caisse_alimentation`)

```
utilisateurs ─┬─< ventes >─┬─< lignes_vente >── produits >── categories
              │            └── ventes (vente_origine_id / avoir_id : FV ↔ FA)
              ├─< mouvements_stock >── produits
              └─< journal                         produits >── groupes_taxe
parametres (clé/valeur) · sequences (FV-AAAA, FA-AAAA) · connexions_echouees
dgi_sim_appareils · dgi_sim_factures · dgi_sim_journal   ← côté « DGI »
```

| Table | Points clés |
|---|---|
| `utilisateurs` | `role` ∈ {admin, vendeur, pharmacien, accueil, medecin, infirmier, laborantin} (voir `includes/roles.php`) ; `password` et `pin` en bcrypt. |
| `parametres` | Toute la configuration de la boutique (identité, couleur, ticket, ventes, DGI). |
| `groupes_taxe` | `code` (A, B, C…), `taux` en %. |
| `produits` | `code_barre` unique, `code_plu` unique (balance), `prix_vente` TTC, `unite`, `vendu_au_poids`, `stock` DECIMAL(12,3), `touche_rapide`. |
| `mouvements_stock` | Quantité signée + `stock_apres` : historique complet. |
| `ventes` | `numero` unique continu, `type` FV/FA, totaux HT/TVA/TTC, paiement, `statut_dgi`, champs `dgi_*` (code, NIM, compteurs, date, QR, signature, message, tentatives). |
| `lignes_vente` | Désignation, prix, groupe et taux **figés** au moment de la vente. |
| `dgi_sim_*` | Ce que stockerait la DGI : modules (NIM, NIF, jeton haché, compteurs), factures reçues, journal des échanges. |

## 6.4 Flux d'une vente

1. `caisse.js` envoie `POST caisse/api.php?action=vendre` avec `{panier: [{id, quantite}], paiement, client}` et l'en-tête `X-CSRF-Token`.
2. `enregistrer_vente()` (transaction) : relecture des produits `FOR UPDATE` → contrôles (quantité entière pour les pièces, stock si nécessaire, groupe de taxe actif) → calcul TTC ligne par ligne puis **ventilation par groupe** (`HT = round(TTC / (1 + taux))`) → contrôle du paiement → `prochain_numero('FV')` (verrou sur la séquence) → insertion de la vente, des lignes et des mouvements de stock → commit.
3. `certifier_vente()` : `facture_dgi()` construit la requête → `DgiClient::certifier()` (demande puis confirmation) → mise à jour des champs `dgi_*`, ou `statut_dgi = 'echec'` avec le message.
4. Réponse au navigateur → écran de fin (monnaie rendue, code) → impression via une iframe cachée (`ticket.php?print=1`).

Arrondis : le franc CFA n'a pas de centimes, tous les montants sont arrondis à l'unité ; l'arrondi se fait par ligne (TTC) puis par groupe (HT).

## 6.5 Sécurité

| Mesure | Implémentation |
|---|---|
| Authentification | bcrypt (`password_hash`), rehachage automatique, `session_regenerate_id` à la connexion |
| Sessions | Cookie `HttpOnly`, `SameSite=Lax`, `Secure` sous HTTPS ; expiration 1 h (admin) / 12 h (vendeur) |
| Force brute | 5 échecs par IP sur 15 min (`connexions_echouees`) |
| Autorisation | `exiger_role()` sur chaque page/API ; un vendeur ne voit que ses tickets |
| CSRF | Jeton de session sur tous les POST (champ ou en-tête) |
| Injection SQL | Requêtes préparées partout ; les seules valeurs interpolées sont des entiers forcés ou des listes blanches |
| XSS | `e()` (htmlspecialchars) en PHP, `esc()` en JS ; JSON injecté avec `JSON_HEX_TAG` |
| Intégrité des prix | Recalcul serveur ; le simulateur recalcule à son tour |
| Fichiers envoyés | Type vérifié (`getimagesize`), renommés, scripts interdits dans `uploads/` |
| En-têtes | `X-Content-Type-Options`, `X-Frame-Options: SAMEORIGIN`, `Referrer-Policy` |
| Traçabilité | Journal d'audit ; factures jamais supprimées (avoirs) |
| Dossiers internes | `.htaccess` « Require all denied » (`includes`, `config`, `install`, `sql`) |

## 6.6 Points d'extension

- **API DGI réelle** : `includes/dgi_client.php` + `facture_dgi()` (voir §5.7).
- **Nouveaux modes de paiement** : enum `ventes.mode_paiement`, `libelle_paiement()`, boutons de `caisse/index.php`.
- **Avoir partiel** : `creer_avoir()` prend aujourd'hui toutes les lignes ; il suffirait de lui passer une sélection de lignes et de quantités (le simulateur contrôle actuellement l'égalité des montants).
- **Multi-boutiques** : ajouter `boutique_id` aux tables métier et aux paramètres.

## 6.7 Tables des modules santé et de la certification

| Table | Rôle |
|---|---|
| `ventes` / `lignes_vente` | Communes aux 3 modules (`module`, `patient_id`, `partenaire_id`, `part_assureur`, `certif_canal`, `rang_chaine`, `empreinte`, `empreinte_prec`) ; une ligne peut porter une `prestation_id` (acte) ou une `ligne_origine_id` (avoir partiel) |
| `lots`, `receptions`, `fournisseurs` | Pharmacie : stock par lot et date de péremption |
| `patients`, `partenaires`, `actes`, `personnel` | Clinique : dossiers, organismes de prise en charge, tarifs, soignants |
| `consultations`, `prestations`, `ordonnances`, `ordonnance_lignes`, `rendez_vous` | Clinique : parcours patient |
| `files_services`, `files_tickets` | Files d'attente |
| `certif_journal` | Chaque échange avec le MCF ou l'API (requête, réponse, durée) |
