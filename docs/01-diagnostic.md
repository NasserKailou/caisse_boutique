# 1. Diagnostic du projet initial et améliorations

> Branche `alimentation` — état de départ : commit `12ff427` sur `main` (« Etat initial du projet caisse_boutique »).

## 1.1 Ce qu'était le projet

Une caisse de boutique en PHP natif + MySQL + Bootstrap : deux profils (admin / vendeur), un catalogue, des entrées de stock, une vente par clic sur des cartes produits, un reçu imprimable et quelques rapports. Base `caisse`, 6 tables, environ 6 500 lignes de PHP.

## 1.2 Constats

### Sécurité — critique

| # | Constat | Risque | Fichier d'origine |
|---|---|---|---|
| S1 | `fix_passwords.php` accessible **sans authentification** : il réinitialise le mot de passe `admin` à `admin123` | Prise de contrôle totale par n'importe qui sur le réseau | `fix_passwords.php` |
| S2 | `import_produits.php` accessible sans authentification : il insère des produits | Altération du catalogue | `import_produits.php` |
| S3 | `valider_vente.php` **accepte le prix envoyé par le navigateur** (`$item['prix']`) | Un vendeur peut vendre à 1 FCFA en modifiant la requête | `vendeur/valider_vente.php` |
| S4 | Aucun jeton CSRF sur les API JSON (vente) ni sur la connexion ; CSRF absent de 5 pages admin sur 9 | Actions forcées depuis un autre site | `vendeur/*.php`, `admin/*.php` |
| S5 | Aucune limite de tentatives de connexion | Mot de passe devinable par force brute | `auth/login.php` |
| S6 | Message d'exception SQL affiché à l'écran (`$e->getMessage()`) | Fuite d'informations techniques | `config/database.php`, API |
| S7 | Déconnexion par simple lien GET | Déconnexion forcée | `auth/logout.php` |
| S8 | Dossier `uploads/` sans protection contre l'exécution de scripts | Exécution de code si un fichier PHP y est déposé | `uploads/` |

### Fonctionnel — bloquant pour une alimentation

| # | Constat |
|---|---|
| F1 | **Aucune lecture de code-barres** : la caisse ne charge même pas la colonne `code_barre`, la vente se fait par clic sur une carte produit. |
| F2 | **Aucune certification** des factures, pas de TVA, pas de NIF, pas de compteurs, pas de QR code. |
| F3 | Pas de mode de paiement, pas de calcul de monnaie rendue. |
| F4 | Pas de vente au poids (fruits, légumes, viande) ni de code balance. |
| F5 | Numéro de vente aléatoire (`uniqid`) : séquence non continue, ce qui est inacceptable pour des factures. |
| F6 | Aucun moyen d'annuler proprement une vente : il faut supprimer en base (perte de traçabilité). |
| F7 | Stock en entier uniquement ; aucun historique des sorties (seules les entrées sont tracées). |
| F8 | Produits en rupture masqués à la caisse : un article physiquement présent ne peut pas être vendu. |

### Qualité du code

| # | Constat |
|---|---|
| Q1 | Clés de session incohérentes (`$_SESSION['user_id']` à la connexion, mais `$_SESSION['user']['id']` ou `['utilisateur']['id']` dans la vente) : fonctionnement fragile. |
| Q2 | Fichiers en double (`caisse - Copie.php`, `recu - Copie.php`, `admin_head - Copie.php`), fonction JS déclarée deux fois (`afficherRecuOverlay`). |
| Q3 | Chemin `/caisse_boutique/` et logo `logo_1.jpeg` codés en dur, fonction `logoErreur()` appelée mais inexistante. |
| Q4 | Pages de 600 à 1 250 lignes mêlant SQL, HTML, CSS et JS ; styles dupliqués dans chaque page. |
| Q5 | Bootstrap chargé depuis un CDN sur la page de connexion (alors que les fichiers locaux existent) : échec hors connexion. |
| Q6 | Schéma SQL fourni (`sql/boutique.sql`) différent de la base réelle (colonnes client, promotions) ; migration cassée (`AFTER client_tel` sur une colonne absente du script). |
| Q7 | Bibliothèques inutilisées (jQuery, DataTables, JSZip, Font Awesome) : plus de 400 Ko chargés pour rien. |

### UX / ergonomie

- Caisse pensée pour la souris : pas de raccourcis clavier, pas de focus permanent sur un champ de scan.
- Une modale de quantité s'ouvre à chaque clic produit : trop lent en heure de pointe.
- Contraste insuffisant par endroits (texte gris clair sur blanc), pas de focus visible, icônes sans libellé accessible.
- Aucun retour sonore (bip) ni visuel clair après un ajout.

## 1.3 Ce qui a été fait

Le projet a été **reconstruit** sur la même pile (PHP 8 natif + MySQL + Bootstrap 5, sans framework ni dépendance à installer), dans une base séparée `caisse_alimentation`. L'ancienne base `caisse` n'est **pas** modifiée.

| Constat | Correction |
|---|---|
| S1, S2 | Scripts supprimés ; installation uniquement en ligne de commande (`install/install.php`, refusé depuis le web) ; `.htaccess` « Require all denied » sur `install/`, `includes/`, `config/`, `sql/`. |
| S3 | Le serveur relit chaque produit en base (`FOR UPDATE`) et **recalcule prix, taxes et totaux** ; seuls l'identifiant et la quantité sont acceptés. Le simulateur DGI recalcule aussi les totaux de son côté. |
| S4 | Jeton CSRF sur **tous** les formulaires et API (`csrf_verifier()`, en-tête `X-CSRF-Token`). |
| S5 | 5 essais par IP sur 15 minutes (table `connexions_echouees`), journalisés. |
| S6 | Erreurs consignées dans le log serveur ; message neutre côté utilisateur. |
| S7 | Déconnexion en POST + CSRF. |
| S8 | `uploads/.htaccess` interdit tout script ; le logo est vérifié (`getimagesize`, PNG/JPEG/WebP, 1 Mo max) et renommé. |
| F1 | Écran de caisse centré sur un champ de scan permanent, compatible avec toute douchette USB/Bluetooth en mode clavier. |
| F2 | Certification de **chaque** facture via un **simulateur DGI** (voir [05-certification-dgi.md](05-certification-dgi.md)) : code, NIM, compteurs, signature, QR code de vérification. |
| F3 | Espèces (montant reçu, billets rapides, monnaie rendue), Mobile Money (opérateurs paramétrables), carte. |
| F4 | Articles au poids, codes balance EAN-13 `2X PLU POIDS`, saisie du poids, touches rapides. |
| F5 | Numérotation continue par année : `FV-2026-000001`, `FA-2026-000001` (table `sequences` verrouillée). |
| F6 | Annulation par **facture d'avoir** certifiée, avec réintégration du stock ; la facture d'origine n'est jamais supprimée. |
| F7 | Stock décimal (kg/L) ; table `mouvements_stock` : entrée, vente, retour, ajustement, inventaire. |
| F8 | Paramètre « autoriser la vente si stock épuisé » (activé par défaut). |
| Q1 à Q7 | Socle commun (`includes/bootstrap.php`), sessions unifiées, URL de base détectée, design system unique (`assets/css/app.css`), bibliothèques inutiles retirées, schéma SQL unique et installateur testé. |
| UX | Voir [08-design-system.md](08-design-system.md) : raccourcis clavier, bip, focus permanent, contraste AA, connexion caissier par PIN. |

## 1.4 Limites connues / suites possibles

- **Simulateur uniquement** : le contrat d'API reprend le principe des systèmes de facturation certifiée (demande, puis confirmation), mais le format officiel de la DGI devra être confirmé lorsque l'accès sera ouvert ; seul `includes/dgi_client.php` devrait alors changer.
- Pas de gestion multi-caisses avec sessions de caisse ouvertes et fermées (fond de caisse, écart de caisse) ; le rapport « par caissier » et « Ma journée » couvrent le besoin courant.
- Pas d'avoir partiel (l'avoir annule la facture entière) ; pour un retour partiel : avoir total puis nouvelle vente.
- Pas de mode hors ligne côté navigateur : le ticket en cours est conservé localement, mais la validation nécessite le serveur local.
- Vérification visuelle dans un navigateur non effectuée pendant le développement (outil indisponible) : les tests ont été faits par requêtes HTTP (voir [07-recette.md](07-recette.md)).
