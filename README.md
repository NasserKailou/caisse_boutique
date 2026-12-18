# kobi-Soft — caisse certifiée alimentation · pharmacie · clinique

*Une solution **Kobi MultiServices**.*

Logiciel de caisse et de facturation à **quatre modules**, tous soumis à la **certification DGI de chaque facture** :

- **Alimentation** : codes-barres, vente au poids, encaissement (espèces, Mobile Money, carte).
- **Pharmacie** : médicaments par lots (FEFO, péremptions), ordonnances, tiers payant, réceptions fournisseurs.
- **Clinique / cabinet médical** : patients, consultations, examens, soins, ordonnances, rendez-vous, tiers payant.
- **Factures clients** : factures FV / FT / EV / ET hors tickets de caisse, prix H.T. ou T.T.C., taxe spécifique, précompte ISB, export Word (.docx) certifié.
- **Files d'attente** : borne à tickets, écran d'appel avec annonce vocale, guichets.

Certification par le **MCF physique** (boîtier + pilote, échange de fichiers) ou par l'**API e-MCF** de la DGI, avec un simulateur pour chacun (environnement TEST). Chaîne d'empreintes SHA-256 et contrôle d'intégrité.

PHP 8 natif · MySQL/MariaDB · Bootstrap 5 en local · fonctionne sans Internet.

## Démarrage rapide

```bash
git checkout multi-modules
php install/install.php          # crée la base caisse_alimentation + données de démonstration des 3 modules
```

Ouvrir `http://localhost/caisse_boutique/` (sur ce poste : `http://localhost:8085/caisse_boutique/`). Les adresses n'affichent pas « .php » (`caisse/ticket?id=12`) : Apache doit avoir `mod_rewrite` et `AllowOverride All`.

## Comptes de test

| Profil | Identifiant | Mot de passe | PIN caisse |
|---|---|---|---|
| Superadmin (éditeur : modules, identité) | `kobi` | `Kobi@2026` | — |
| Administrateur | `admin` | `Admin@2026` | — |
| Caissier (vend et encaisse) | `aicha` | `Caisse@2026` | `1234` |
| Caissier | `ibrahim` | `Caisse@2026` | `5678` |
| Caissier pharmacie | `salamatou` | `Caisse@2026` | `1470` |
| Vendeur (prépare, envoie à la caisse) | `boubacar` | `Caisse@2026` | `3690` |
| Pharmacien | `fatima` | `Caisse@2026` | `2468` |
| Accueil clinique | `mariama` | `Caisse@2026` | `1357` |
| Médecins | `drabdou`, `drgarba` | `Caisse@2026` | `9999`, `8888` |
| Infirmier / laborantin | `hawa` / `oumar` | `Caisse@2026` | `4444` / `7777` |

> Comptes de démonstration : changez-les avant toute mise en service.

## Profils

Huit rôles (administrateur, caissier, vendeur, pharmacien, accueil, médecin, infirmier, laborantin) : voir [docs/10](docs/10-pharmacie-clinique-files.md).

- **Vendeur** : saisit le panier et l'**envoie à la caisse** (n° de bon) ; il n'encaisse pas.
- **Caissier** (il est aussi vendeur) : connexion par PIN, écran de caisse optimisé pour la douchette et le clavier (`3*` + scan, `F8` encaisser, `Entrée` vente suivante), *Ma journée*, réimpression.
- **Factures & situation** : situation à tout moment (factures, avoirs, net, encaissé par mode et par caissier), **annulation d'une facture par avoir certifié, motif obligatoire**, rapports imprimables (situation, journal, avoirs, TVA, non certifiées).
- **Superadmin** (éditeur) : droits de l'administrateur, plus le choix des modules et l'identité de l'établissement : voir [docs/11](docs/11-factures-clients-superadmin.md).
- **Administrateur** : tout le paramétrage (identité, logo, couleur, NIF, ticket, TVA, opérateurs Mobile Money), catalogue avec import CSV, stock, étiquettes code-barres, ventes et avoirs, rapports et TVA, utilisateurs, console de certification DGI, journal d'audit.

## Documentation

Documentation détaillée dans [`docs/`](docs/README.md) : **sécurité** ([docs/12](docs/12-securite.md)), diagnostic, installation, guides, simulateur DGI (contrat d'API), architecture, recette, design system, **dossier technique de certification DGI**, guides pharmacie / clinique / files d'attente.

## Tests

```bash
php tests/recette_modules.php                                        # 73 contrôles fonctionnels (modules, factures clients, canaux, intégrité, sécurité)
bash tests/recette_http.sh http://localhost:8085/caisse_boutique     # 129 contrôles par HTTP
php outils/pilote_mcf_simule.php                                     # pilote MCF simulé (canal « MCF physique » sans boîtier)
```
