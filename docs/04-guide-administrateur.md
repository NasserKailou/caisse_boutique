# 4. Guide de l'administrateur

L'administrateur fait **tout le paramétrage**. Connexion : onglet **Administration**, identifiant + mot de passe. Session de 1 h d'inactivité.

## 4.1 Menu

| Section | Page | Rôle |
|---|---|---|
| — | **Ouvrir la caisse** | L'admin peut aussi vendre (tests, remplacement). |
| Pilotage | **Tableau de bord** | CA du jour (comparé à hier), ventes, panier moyen, CA du mois, état de la certification, histogramme 14 jours, encaissements par mode, meilleures ventes, alertes de stock, dernières factures. |
| | **Ventes & factures** | Recherche, détail, relance de certification, **avoirs**. Pastille orange = factures non certifiées. |
| | **Rapports** | Synthèse de période, TVA par groupe, ventilations, export CSV, impression. |
| Catalogue | **Produits** | Fiches produit, import/export CSV. |
| | **Catégories** | Rayons + couleur (repère visuel des touches rapides). |
| | **Stock** | Réception, ajustement, inventaire, historique. Pastille = produits sous le seuil. |
| | **Étiquettes code-barres** | Planche A4 imprimable (EAN-13/EAN-8, étiquettes balance d'exemple). |
| Configuration | **Utilisateurs** | Comptes administrateur / vendeur, PIN. |
| | **Certification DGI** | Client de certification, pilotage du simulateur, journal des échanges. |
| | **Paramètres** | Identité, apparence, ticket, ventes, fiscalité, données. |
| | **Journal d'audit** | Qui a fait quoi, quand, depuis quelle IP. |

## 4.2 Paramètres (configurer une alimentation)

| Section | Champs |
|---|---|
| **Identité** | Nom*, slogan, adresse, téléphone, e-mail, **NIF** (imprimé sur chaque facture et transmis à la DGI), RCCM, **logo** (PNG/JPEG/WebP ≤ 1 Mo, remplaçable ou supprimable). Le module DGI simulé reprend automatiquement le NIF et la raison sociale. |
| **Apparence** | Couleur principale : 9 couleurs proposées ou couleur libre, avec aperçu. Elle s'applique aux boutons, au menu, à la caisse et à la connexion. Une couleur trop claire est **assombrie automatiquement** pour garder un contraste ≥ 4,5:1 avec le texte blanc. |
| **Ticket** | En-tête, pied de page, impression automatique après la vente, adresse publique de l'application (utilisée dans le QR code). |
| **Ventes & paiements** | Devise, opérateurs Mobile Money (liste séparée par des virgules), vente autorisée sur stock épuisé, préfixes des étiquettes balance (20 à 29). |
| **Fiscalité** | Groupes de taxe : lettre, libellé, taux, actif ; ajout d'un groupe. Les prix sont TTC. Un nouveau taux s'applique aux **ventes suivantes** (les factures passées conservent leur taux). |
| **Données** | Remise à zéro avant la mise en service : ventes, factures, numérotation et compteurs DGI ; option pour effacer aussi le catalogue. Confirmation par la saisie de `EFFACER`. |

## 4.3 Produits

- **Code-barres** : placez le curseur dans le champ et **scannez le produit** ; la douchette passe automatiquement au champ suivant. Contrôle de la clé EAN-13.
- **Générer** : crée un code interne `02xxxxxxxxxxC` (plage réservée à l'usage interne, sans conflit avec les codes du commerce) pour les articles sans code ; imprimez-le depuis *Étiquettes*.
- **Prix de vente TTC** et **groupe de taxe** : la **marge** (HT − prix d'achat) s'affiche en direct.
- **Vendu au poids** : unité kg ou litre, **code PLU** à 5 chiffres (celui programmé dans la balance).
- **Touche rapide** : le produit apparaît dans la colonne « Touches rapides » de la caisse (pain, œufs, fruits…).
- **Stock initial** à la création ; ensuite le stock évolue uniquement par mouvements (traçabilité).
- **Supprimer** : impossible si le produit figure sur une facture ; il est alors **désactivé**.
- **Import CSV** (séparateur `;`) — colonnes : `code_barre;code_plu;nom;categorie;groupe_taxe;prix_achat;prix_vente;unite;vendu_au_poids;stock;stock_alerte;touche_rapide`. Seuls `nom` et `prix_vente` sont obligatoires. Une catégorie inconnue est créée ; un code-barres existant met le produit à jour.

## 4.4 Stock

- **Réception** : scannez le produit, saisissez la quantité livrée et la référence du bon de livraison.
- **Ajustement** : correction signée (`-2` pour de la casse) avec **motif obligatoire**.
- **Inventaire** : saisissez la quantité **comptée** ; l'écart est calculé et tracé.
- Les ventes (sorties) et les avoirs (retours) créent leurs mouvements automatiquement.
- Valeur du stock au prix d'achat et liste des produits à réapprovisionner.

## 4.5 Ventes, certification et avoirs

- Filtres : période, caissier, type (facture / avoir), « non certifiées », recherche par n° de facture, code DGI ou client.
- **Détail** : lignes, ventilation de la TVA, paiement, bloc de certification (code, NIM, compteurs, date, signature, lien de vérification).
- **Relancer la certification** d'une facture, ou **« Certifier les N en attente »** en un clic.
- **Annuler une facture** : saisir le motif puis **Émettre l'avoir**. L'avoir `FA-AAAA-NNNNNN` est certifié, il référence la facture d'origine (contrôlé par la DGI), le **stock est réintégré** et la facture apparaît « Annulée ». Une facture doit être certifiée avant de pouvoir être annulée, et une seule fois.

## 4.6 Rapports

- Raccourcis : aujourd'hui, hier, 7 jours, ce mois, mois dernier, ou dates libres.
- **CA net** (factures non annulées), HT, **TVA collectée**, panier moyen, **marge brute estimée** (sur prix d'achat actuels), avoirs.
- **TVA par groupe** (base HT, TVA, TTC) pour la déclaration, et compteurs DGI de la période.
- Ventilation par mode de paiement, par caissier, par jour, par catégorie, et meilleurs produits.
- **Journal CSV** : toutes les factures et avoirs de la période (n°, montants, statut et code DGI).
- **Imprimer** : la mise en page d'impression masque le menu. Choisissez « Aujourd'hui » pour une clôture de journée.

## 4.7 Utilisateurs

- Deux profils : **Vendeur** (caisse uniquement, PIN obligatoire) et **Administrateur** (tout).
- Mot de passe : 8 caractères minimum ; PIN : exactement 4 chiffres (stockés chiffrés, bcrypt).
- Garde-fous : impossible de se désactiver ou de se rétrograder soi-même ; il reste toujours au moins un administrateur actif.

## 4.8 Certification DGI

Voir [05-certification-dgi.md](05-certification-dgi.md). Depuis la page :

- état du service, NIM, compteurs, nombre de factures en attente ;
- **mode** local (simulateur appelé directement) ou **HTTP** (URL + jeton) ;
- **pilotage du simulateur** : temps de réponse, taux d'erreurs aléatoires, panne totale (pour tester la résilience) ;
- régénération du jeton ;
- **journal des échanges** : chaque requête et réponse JSON, avec le code HTTP et la durée.

## 4.9 Journal d'audit

Connexions (réussies ou échouées), déconnexions, modifications de paramètres, de produits et d'utilisateurs, mouvements de stock, avoirs, échecs de certification, remises à zéro.
