# 7. Recette (tests)

## 7.1 Recette automatisée

```bash
php tests/recette_modules.php                                    # 73 contrôles fonctionnels
bash tests/recette_http.sh http://localhost:8085/caisse_boutique # 97 contrôles par HTTP
```

`recette_modules.php` appelle directement le code métier : certification par chaque canal simulé, avoir sur le canal d'origine, pharmacie (ordonnance non bloquante par défaut et tracée, client par défaut, mode strict, FEFO, tiers payant), clinique (consultation, examens, avoir partiel), MCF débranché puis rebranché sans doublon, refus des simulateurs en PRODUCTION, priorité des files d'attente, chaîne d'empreintes et détection d'une altération. Il rétablit les paramètres de certification à la fin.

**Dernière exécution (18/12/2026) : 73 réussis, 0 échec.** Elle inclut la section 7b (factures clients : H.T./T.T.C., taxe spécifique, ISB 2 %/5 %, export, acomptes, avoirs FA/EA, motif d'annulation, canal MCF, montant en lettres, Word) et la section 9 (sécurité : mots de passe, PIN, blocage par compte, session, CSV).

Le script joue un parcours complet par HTTP (connexion, scan, vente, ticket, vérification, administration, avoir, panne DGI) et affiche `[OK]` / `[KO]` pour chaque contrôle. Il crée des ventes de test : lancez-le sur une base de démonstration.

Pour `recette_http.sh`, **dernière exécution (18/12/2026) : 129 réussis, 0 échec**. Elle inclut les factures clients (création, ISB, Word, annulation motivée, superadmin) et la sécurité renforcée (fichiers internes refusés, en-têtes, page « module non activé »).

| Domaine | Contrôles |
|---|---|
| Sécurité | `install/`, `includes/`, `config/`, `sql/`, `mcf/` → 403 ; API DGI sans jeton → 401 ; administration sans session → redirection ; vente sans jeton CSRF refusée ; vendeur redirigé hors de l'administration |
| Adresses sans .php | adresse propre servie ; ancien lien `.php` redirigé (302) ; `…/index.php` → dossier ; API et POST en `.php` non redirigés ; `includes/helpers`, `sql/schema`, `config/database` toujours 403 ; aucun lien `.php` dans les pages |
| Connexion | PIN erroné refusé ; PIN correct → caisse ; admin par mot de passe |
| Scan | EAN-13 reconnu ; code balance `2000101012508` → 1,250 kg de tomates ; code inconnu signalé ; recherche par nom |
| Vente | Quantité décimale refusée pour un article à la pièce ; montant reçu insuffisant refusé ; Mobile Money sans opérateur refusé ; **prix forcé par le navigateur ignoré** ; vente certifiée |
| Ticket | Bloc « facture certifiée », QR code, page de vérification « authentique » |
| Administration | 16 pages : HTTP 200, sans erreur PHP |
| Modules | 24 pages pharmacie, clinique, files, *Factures & situation* et ses 5 rapports : HTTP 200 sans erreur PHP ; caissier refusé au catalogue pharmacie, au laboratoire et aux tarifs ; chaîne d'intégrité intacte |
| Avoir | Avoir certifié ; facture d'origine marquée « annulée par un avoir » à la vérification |
| Vendeur → caisse | vendeur : encaissement direct refusé ; panier envoyé avec n° de bon ; bon imprimable ; caissier : panier listé, pris en charge, vente certifiée sans ordonnance ; double encaissement refusé ; reçu « Client 1 » avec le nom du vendeur ; annulation refusée au vendeur, refusée sans motif, avoir émis, second avoir refusé ; facture annulée listée dans *Factures & situation* ; page refusée au vendeur |
| Résilience | Panne DGI → vente enregistrée « échec » ; retour du service → plus aucune facture en attente |

## 7.2 Recette manuelle (à faire au poste de caisse)

Les comportements visuels et matériels se vérifient sur place. Ils n'ont **pas** pu être contrôlés dans un navigateur pendant le développement.

| # | Scénario | Résultat attendu |
|---|---|---|
| M1 | Connexion : toucher « Aïcha », taper `1234` sur le pavé | Caisse ouverte sans appuyer sur « Valider » |
| M2 | Scanner un produit avec la douchette | Bip, bandeau vert, ligne surlignée, total mis à jour |
| M3 | Scanner deux fois le même produit | Quantité 2 sur la même ligne |
| M4 | Taper `3*` puis scanner | Badge « × 3 », puis ligne de quantité 3 |
| M5 | Taper `sucre`, `↓`, `Entrée` | Article ajouté |
| M6 | Touche rapide « Tomates » | Fenêtre de poids ; « 1 kg » ajoute la ligne |
| M7 | Imprimer *Étiquettes* et scanner une étiquette balance | Article au poids ajouté avec le bon poids |
| M8 | `↑` / `+` / `−` / `Suppr` / `F4` | Ligne modifiée comme indiqué |
| M9 | `F8`, champ vide, `Entrée` | Paiement exact, écran « Vente validée et certifiée » |
| M10 | `F8`, billet 10 000 | Monnaie à rendre correcte, en vert |
| M11 | `P` | Ticket 80 mm imprimé, QR lisible au téléphone (adresse publique renseignée) |
| M12 | Recharger la page avec un ticket en cours | Ticket restauré |
| M13 | Activer la panne DGI, vendre | Pastille rouge, vente « certification en attente », ticket « en attente » |
| M14 | `F10` → « Certifier » après rétablissement | Pastille « Certifiée » |
| M15 | Paramètres › Apparence : choisir « Framboise » | Toute l'application change de couleur |
| M16 | Paramètres › Identité : changer logo et nom | Visibles sur la connexion, la caisse, le ticket et le menu |
| M17 | Produits › Nouveau : scanner un code dans le champ | Curseur passé au champ « Désignation » |
| M18 | Produits › Importer un CSV exporté puis modifié | Produits créés ou mis à jour |
| M19 | Ventes › facture › « Émettre l'avoir » | Avoir FA certifié, stock réintégré |
| M20 | Écran tactile 10″ et tablette | Boutons ≥ 44 px, rien ne déborde |

## 7.3 Jeu de données de test

- 39 produits : épicerie, boissons, produits laitiers, boulangerie, hygiène, bébé, et 6 articles au poids (PLU `00101` à `00104`, `00201`, `00202`).
- Codes-barres **fictifs** mais valides : `6190000000019`, `6190000000026`… (Étiquettes › imprimer la planche).
- Groupes de taxe : A 0 % (produits de première nécessité), B 19 %, C 10 %.
- Environ 80 ventes certifiées sur 14 jours (sauf `--sans-demo`).
