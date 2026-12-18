# Sécurité de kobi-Soft (version 3.2)

Ce document recense les protections de l'application, celles qui existaient déjà et celles ajoutées en 3.2, ainsi que les règles d'exploitation à respecter chez le client.

## 1. Synthèse

| Domaine | Protection | Depuis |
|---|---|---|
| Fichiers servis | Dossiers internes, fichiers cachés (`.git`), documentation, scripts et documents bureautiques refusés (403) | 3.2 (renforcé) |
| En-têtes HTTP | CSP, `nosniff`, anti-iframe, `Referrer-Policy`, `Permissions-Policy`, COOP, `noindex`, HSTS en HTTPS ; `X-Powered-By` retiré | 3.2 (renforcé) |
| Connexion | Mots de passe et PIN hachés (bcrypt), blocage par poste **et par compte**, durée constante, journal | 3.2 (renforcé) |
| Session | Cookie `HttpOnly`, `SameSite=Lax`, `Secure` en HTTPS, mode strict, régénération à la connexion, expiration sur inactivité, **fermeture si le compte est désactivé ou change de profil** | 3.2 (renforcé) |
| Mots de passe | 8 à 72 caractères, une lettre et un chiffre, sans l'identifiant ; PIN faibles refusés en production | 3.2 |
| Droits | Permissions par rôle, modules activés par l'éditeur, page dédiée pour un module non activé, refus journalisés | 3.2 (renforcé) |
| Formulaires | Jeton CSRF sur tout POST et sur les appels JSON (`X-CSRF-Token`), déconnexion en POST | 3.0 |
| Base de données | Requêtes préparées (PDO, émulation désactivée) ; valeurs interpolées réduites à des entiers ou à des constantes | 3.0 |
| Affichage | Échappement systématique (`e()`) contre le XSS | 3.0 |
| Exports CSV | Neutralisation des formules (`=`, `+`, `-`, `@`) contre l'injection dans Excel | 3.2 |
| Envois de fichiers | Logo : type vérifié, 1 Mo maximum, nom généré ; CSV : 5 Mo maximum ; aucun script exécutable dans `uploads/` | 3.2 (renforcé) |
| Factures | Chaîne d'empreintes SHA-256, contrôle d'intégrité, certification DGI, annulation par avoir uniquement | 2.x |
| Journal d'audit | Connexions, échecs, blocages, accès refusés, ventes, avoirs, paramètres | 3.2 (renforcé) |

## 2. Fichiers jamais servis par le serveur web

Le `.htaccess` racine refuse, avec un code 403 :

- les fichiers et dossiers **cachés** : `.git`, `.gitignore`, `.htaccess`, `.claude`… (sauf `.well-known`) ;
- les dossiers internes : `config`, `includes`, `install`, `sql`, `mcf`, `tests`, `outils`, `docs` et `source_dgi` ;
- les classes internes du simulateur DGI. Seuls `dgi_simulateur/api.php` (avec jeton) et `dgi_simulateur/verifier` sont publics ;
- les fichiers `md`, `sh`, `ps1`, `bat`, `sql`, `log`, `bak`, `ini`, `env`, `docx`, `xlsx`, `pdf`, `zip` et autres archives, même sans `mod_rewrite`. Les factures Word sont **générées à la demande** par `facturation/word`, après contrôle des droits.

Pour une défense en profondeur, chaque dossier interne contient aussi un `.htaccess` avec `Require all denied`. Les scripts en ligne de commande (`install`, `outils`, `tests`, `source_dgi/outils`) refusent de s'exécuter par le web.

> Avant 3.2, `.git/` et les documents de `source_dgi/` étaient lisibles par le réseau local. La recette HTTP le vérifie désormais (section « Sécurité renforcée »).

## 3. En-têtes de sécurité

Ils sont envoyés par `includes/bootstrap.php` sur chaque page.

```
Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline';
  img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-src 'self'; frame-ancestors 'self';
  base-uri 'self'; form-action 'self'; object-src 'none'
X-Content-Type-Options: nosniff        X-Frame-Options: SAMEORIGIN        Referrer-Policy: same-origin
Cross-Origin-Opener-Policy: same-origin   X-Robots-Tag: noindex, nofollow
Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()
Strict-Transport-Security: max-age=31536000   (uniquement en HTTPS)
```

Toutes les ressources (Bootstrap, icônes, QR code) sont locales : la politique n'autorise que l'application elle-même. Aucun script ni formulaire ne peut donc envoyer de données vers un autre site. Le mot-clé `'unsafe-inline'` reste nécessaire tant que des scripts sont écrits dans les pages. Les sortir dans des fichiers `.js` permettrait de le retirer (piste d'amélioration).

## 4. Connexion et session

- **Blocage par poste.** 5 échecs en 15 minutes depuis la même adresse IP bloquent le poste.
- **Blocage par compte (nouveau).** 10 échecs en 15 minutes sur le même compte, quels que soient les postes, bloquent ce compte. Le blocage protège les codes PIN de 4 chiffres contre les essais répartis. Une connexion réussie remet le compteur à zéro. Chaque blocage est journalisé (`connexion_bloquee`).
- **Durée constante.** Un identifiant inconnu déclenche une vérification factice : le temps de réponse ne révèle pas si un compte existe.
- **Contrôle à chaque requête (nouveau).** Si l'administrateur désactive un compte ou change son profil, la session ouverte est fermée à la requête suivante. Sans ce contrôle, une caisse restait ouverte jusqu'à 12 heures.
- **Mode strict des sessions.** Un identifiant de session non créé par le serveur est refusé, et la session ne passe jamais par l'URL.
- **Expiration sur inactivité.** 1 heure pour l'administration, 12 heures pour la caisse (une journée).

## 5. Mots de passe et codes PIN

- **Mot de passe.** 8 à 72 caractères, au moins une lettre et un chiffre, sans l'identifiant (`probleme_mot_de_passe()`). La règle s'applique à toute création ou modification ; les mots de passe existants ne sont pas touchés.
- **PIN.** 4 chiffres. Un PIN faible (`0000`, `1234`, `9876`, `2580`…) est **signalé** en environnement TEST, où les comptes de démonstration en utilisent, et **refusé** en PRODUCTION (`pin_faible()`).
- **Hachage.** bcrypt (`password_hash`), recalculé automatiquement à la connexion si l'algorithme évolue.

## 6. Modules non activés

Les modules (alimentation, pharmacie, clinique, factures clients) sont activés par l'**éditeur** (compte superadmin), dans *Paramètres → Activités*. Une page d'un module désactivé n'est jamais servie, même à un administrateur et même par une adresse tapée à la main. À la place s'affiche une **page dédiée** (HTTP 403) qui présente :

- le nom de l'établissement et le module concerné ;
- un **message personnalisable** par l'éditeur (par exemple « Disponible sur abonnement ») ;
- ce que le module apporte ;
- le **contact de l'éditeur**, réglable lui aussi ;
- un bouton « Retour à mon espace » et, pour le superadmin, « Activer ce module ».

Les appels JSON reçoivent `403 {"ok":false,"message":"Le module « … » n'est pas activé…"}`. Le module est déduit du dossier de la page (`pharmacie/`, `clinique/`, `facturation/`) ou des permissions demandées (`caisse.pharmacie`…). Voir `includes/module_inactif.php`.

## 7. Journal d'audit

Il trace notamment : `connexion`, `connexion_echec`, `connexion_bloquee`, `deconnexion`, `acces_refuse` (page et permission demandées), `parametres`, `utilisateur_*`, ventes, avoirs et motifs, `facture_word`. Il est consultable dans *Administration → Journal*.

## 8. À faire chez le client (exploitation)

1. **Changer tous les comptes de démonstration** (`admin`, `kobi`, caissiers…) et leurs PIN avant la mise en service.
2. **Passer en HTTPS** si le logiciel est servi au-delà du poste local (certificat du réseau ou reverse proxy). Le cookie devient alors `Secure` et HSTS s'active.
3. Créer un **utilisateur MySQL dédié** (pas `root`), avec les seuls droits sur la base, déclaré dans `config/local.php` (ignoré par git).
4. Désactiver l'affichage des erreurs PHP en production (`display_errors = Off` dans `php.ini`) et garder les journaux (`log_errors = On`).
5. Mettre l'environnement de certification en **PRODUCTION** : les simulateurs sont alors refusés et les PIN faibles interdits.
6. Sauvegarder la base chaque jour (les factures certifiées sont des pièces comptables) et contrôler régulièrement la chaîne d'intégrité.
7. Mise à jour d'une base existante, sans réinstallation :

```sql
ALTER TABLE connexions_echouees ADD KEY idx_identifiant_date (identifiant, created_at);
```

## 9. Vérification

- `php tests/recette_modules.php`, section 9 : règles des mots de passe et des PIN, blocage par compte, validité de session, export CSV.
- `bash tests/recette_http.sh <url>`, section « Sécurité renforcée » : fichiers refusés, en-têtes, page « module non activé » (message, contact, JSON), réactivation.
