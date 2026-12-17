# 2. Installation et mise en service

## 2.1 Prérequis

| Élément | Version testée |
|---|---|
| PHP | 8.2 (extensions `pdo_mysql`, `mbstring`, `curl`, `gd` facultatif) |
| MySQL / MariaDB | MariaDB 10.4 (XAMPP) |
| Serveur web | Apache 2.4 avec `mod_rewrite` et `AllowOverride All` (`.htaccess` : adresses sans « .php », dossiers protégés). Sans `mod_rewrite`, ajouter `define('URL_PROPRES', false);` dans `config/local.php` |
| Navigateur caisse | Chrome / Edge récent |
| Douchette | Tout lecteur USB ou Bluetooth en **mode clavier (HID)** qui envoie « Entrée » après le code (réglage d'usine habituel) |
| Imprimante | Imprimante thermique 80 mm installée sous Windows (ou n'importe quelle imprimante) |

## 2.2 Installation pas à pas

1. **Récupérer le code** dans le dossier web, sur la branche `alimentation` :
   ```bash
   cd C:/xamppSites/htdocs/caisse_boutique
   git checkout alimentation
   ```
2. **Démarrer Apache et MySQL** (panneau XAMPP).
3. **Configurer la base** si nécessaire. Par défaut : `localhost`, utilisateur `root`, sans mot de passe, base `caisse_alimentation`.
   Pour d'autres valeurs, créez `config/local.php` (ignoré par git) :
   ```php
   <?php
   define('DB_HOST', 'localhost');
   define('DB_NAME', 'caisse_alimentation');
   define('DB_USER', 'caisse');
   define('DB_PASS', 'motdepasse-solide');
   ```
4. **Lancer l'installateur** (en ligne de commande uniquement) :
   ```bash
   php install/install.php               # première installation
   php install/install.php --reset       # efface TOUT et réinstalle
   php install/install.php --sans-demo   # sans les ventes de démonstration
   ```
   Il crée la base, les 14 tables, les paramètres, les groupes de taxe, le module DGI simulé (NIM, jeton, secret de signature), les comptes de test, 39 produits d'épicerie et, sauf `--sans-demo`, environ 80 ventes certifiées réparties sur 14 jours.
5. **Ouvrir l'application** : `http://localhost/caisse_boutique/`.
   > Sur ce poste, Apache écoute sur le port **8085** (le port 80 est occupé par un autre service) : `http://localhost:8085/caisse_boutique/`.

## 2.3 Comptes de test

| Profil | Identifiant | Mot de passe | PIN caisse | Usage |
|---|---|---|---|---|
| Administrateur | `admin` | `Admin@2026` | — | Tout le paramétrage |
| Vendeur | `aicha` (Aïcha Moussa) | `Caisse@2026` | `1234` | Caisse |
| Vendeur | `ibrahim` (Ibrahim Issoufou) | `Caisse@2026` | `5678` | Caisse |

> ⚠️ Ce sont des comptes **de test**. Avant la mise en service, changez tous les mots de passe et PIN (Administration › Utilisateurs) ou créez vos propres comptes et désactivez ceux-ci.

## 2.4 Configurer une nouvelle alimentation (première mise en service)

Connecté en `admin`, menu **Paramètres** :

1. **Identité de la boutique** : nom, slogan, adresse, téléphone, e-mail, **NIF**, RCCM, **logo** (PNG/JPEG/WebP, 1 Mo).
2. **Apparence** : couleur principale (palette ou couleur libre ; ajustée automatiquement pour rester lisible).
3. **Ticket de caisse** : messages d'en-tête et de pied, impression automatique, adresse publique (pour le QR code).
4. **Ventes & paiements** : devise, opérateurs Mobile Money, vente sur stock épuisé, préfixes des étiquettes balance.
5. **Fiscalité** : groupes de taxe (lettre, libellé, taux) à aligner sur la nomenclature DGI.
6. **Données** : « Effacer les données » pour supprimer les ventes de démonstration (et, si vous le souhaitez, le catalogue d'exemple). Tapez `EFFACER` pour confirmer.

Puis :

7. **Catégories** et **Produits** : saisie manuelle (scannez le code-barres directement dans la fiche) ou **import CSV** (menu Produits › Importer). Exportez d'abord pour obtenir un modèle.
8. **Stock** : réception de la marchandise (scan + quantité) ou inventaire.
9. **Utilisateurs** : créez un compte vendeur par caissier, avec un **PIN à 4 chiffres**.
10. **Certification DGI** : vérifiez que le service est « En ligne ».
11. **Étiquettes** : imprimez les codes-barres des articles sans code (codes internes `02…`) et testez la douchette.

## 2.5 Réglages poste de caisse

- **Plein écran** : touche `F11` dans Chrome/Edge, ou un raccourci `chrome.exe --kiosk http://localhost/caisse_boutique/`.
- **Impression du ticket sans boîte de dialogue** : lancez Chrome avec `--kiosk-printing` et définissez l'imprimante thermique comme imprimante par défaut. Activez « Imprimer automatiquement le ticket » dans Paramètres › Ticket.
- **QR code consultable depuis un téléphone** : dans Paramètres › Ticket, renseignez l'adresse IP du poste (ex. `http://192.168.1.10/caisse_boutique`).

## 2.6 Sauvegarde

Sauvegardez quotidiennement la base :

```bash
C:/xamppSites/mysql/bin/mysqldump.exe -uroot --single-transaction caisse_alimentation > sauvegarde_%date%.sql
```

et le dossier `uploads/` (logo). Les factures certifiées ne doivent jamais être perdues.

## 2.7 Dépannage

| Symptôme | Cause probable / solution |
|---|---|
| « Base de données indisponible » | MySQL arrêté, ou installation non faite : `php install/install.php`. |
| Page 404 | Mauvais port ou dossier : vérifiez l'URL (port 8085 sur ce poste). |
| La douchette n'ajoute rien | Le lecteur n'envoie pas « Entrée » : configurez le suffixe CR/Enter (code de réglage dans la notice du lecteur). Testez-le dans le Bloc-notes. |
| « Produit inconnu » | Code absent du catalogue : ajoutez-le dans Produits (scannez le code dans la fiche). |
| Pastille « DGI hors ligne » | Simulateur en panne simulée (Certification DGI › décocher « panne totale ») ou URL/jeton incorrects en mode HTTP. Les ventes restent enregistrées « en attente ». |
| « Trop de tentatives » | 5 échecs en 15 min depuis ce poste : patientez, ou videz la table `connexions_echouees`. |
