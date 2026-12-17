# Caisse certifiée — alimentation · pharmacie · clinique

Logiciel de caisse et de facturation à **trois modules**, tous soumis à la **certification DGI de chaque facture** :

- **Alimentation** : codes-barres, vente au poids, encaissement (espèces, Mobile Money, carte).
- **Pharmacie** : médicaments par lots (FEFO, péremptions), ordonnances, tiers payant, réceptions fournisseurs.
- **Clinique / cabinet médical** : patients, consultations, examens, soins, ordonnances, rendez-vous, tiers payant.
- **Files d'attente** : borne à tickets, écran d'appel avec annonce vocale, guichets.

Certification par le **MCF physique** (boîtier + pilote, échange de fichiers) ou par l'**API e-MCF** de la DGI, avec un simulateur pour chacun (environnement TEST). Chaîne d'empreintes SHA-256 et contrôle d'intégrité.

PHP 8 natif · MySQL/MariaDB · Bootstrap 5 en local · fonctionne sans Internet.

## Démarrage rapide

```bash
git checkout multi-modules
php install/install.php          # crée la base caisse_alimentation + données de démonstration des 3 modules
```

Ouvrir `http://localhost/caisse_boutique/` (sur ce poste : `http://localhost:8085/caisse_boutique/`).

## Comptes de test

| Profil | Identifiant | Mot de passe | PIN caisse |
|---|---|---|---|
| Administrateur | `admin` | `Admin@2026` | — |
| Vendeur | `aicha` | `Caisse@2026` | `1234` |
| Vendeur | `ibrahim` | `Caisse@2026` | `5678` |
| Pharmacien | `fatima` | `Caisse@2026` | `2468` |
| Accueil clinique | `mariama` | `Caisse@2026` | `1357` |
| Médecins | `drabdou`, `drgarba` | `Caisse@2026` | `9999`, `8888` |
| Infirmier / laborantin | `hawa` / `oumar` | `Caisse@2026` | `4444` / `7777` |

> Comptes de démonstration : changez-les avant toute mise en service.

## Profils

Sept rôles (administrateur, caissier, pharmacien, accueil, médecin, infirmier, laborantin) : voir [docs/10](docs/10-pharmacie-clinique-files.md). Pour la caisse alimentation :

- **Vendeur** : connexion par PIN, écran de caisse optimisé pour la douchette et le clavier (`3*` + scan, `F8` encaisser, `Entrée` vente suivante), *Ma journée*, réimpression.
- **Administrateur** : tout le paramétrage (identité, logo, couleur, NIF, ticket, TVA, opérateurs Mobile Money), catalogue avec import CSV, stock, étiquettes code-barres, ventes et avoirs, rapports et TVA, utilisateurs, console de certification DGI, journal d'audit.

## Documentation

Documentation détaillée dans [`docs/`](docs/README.md) : diagnostic, installation, guides, simulateur DGI (contrat d'API), architecture, recette, design system, **dossier technique de certification DGI**, guides pharmacie / clinique / files d'attente.

## Tests

```bash
php tests/recette_modules.php                                        # 38 contrôles fonctionnels (3 modules, canaux, intégrité)
bash tests/recette_http.sh http://localhost:8085/caisse_boutique     # 66 contrôles par HTTP
php outils/pilote_mcf_simule.php                                     # pilote MCF simulé (canal « MCF physique » sans boîtier)
```
