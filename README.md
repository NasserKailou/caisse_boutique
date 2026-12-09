# Caisse Alimentation

Caisse enregistreuse pour **alimentation / épicerie** : lecture des codes-barres, vente au poids, encaissement (espèces, Mobile Money, carte) et **certification de chaque facture** auprès d'un **simulateur DGI** (code, NIM, compteurs, signature, QR code de vérification).

PHP 8 natif · MySQL/MariaDB · Bootstrap 5 en local · fonctionne sans Internet.

## Démarrage rapide

```bash
git checkout alimentation
php install/install.php          # crée la base caisse_alimentation + données de démonstration
```

Ouvrir `http://localhost/caisse_boutique/` (sur ce poste : `http://localhost:8085/caisse_boutique/`).

## Comptes de test

| Profil | Identifiant | Mot de passe | PIN caisse |
|---|---|---|---|
| Administrateur | `admin` | `Admin@2026` | — |
| Vendeur | `aicha` | `Caisse@2026` | `1234` |
| Vendeur | `ibrahim` | `Caisse@2026` | `5678` |

> Comptes de démonstration : changez-les avant toute mise en service.

## Deux profils

- **Vendeur** : connexion par PIN, écran de caisse optimisé pour la douchette et le clavier (`3*` + scan, `F8` encaisser, `Entrée` vente suivante), *Ma journée*, réimpression.
- **Administrateur** : tout le paramétrage (identité, logo, couleur, NIF, ticket, TVA, opérateurs Mobile Money), catalogue avec import CSV, stock, étiquettes code-barres, ventes et avoirs, rapports et TVA, utilisateurs, console de certification DGI, journal d'audit.

## Documentation

Documentation détaillée dans [`docs/`](docs/README.md) : diagnostic, installation, guides vendeur et administrateur, simulateur DGI (contrat d'API), architecture, recette, design system.

## Tests

```bash
bash tests/recette_http.sh http://localhost:8085/caisse_boutique     # 41 contrôles
```
