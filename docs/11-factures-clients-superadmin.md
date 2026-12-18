# Factures clients, superadministrateur et dossier DGI (version 3.2)

## 1. Superadministrateur (éditeur du logiciel)

Le compte **superadmin** (démonstration : `kobi` / `Kobi@2026`) appartient à l'éditeur, Kobi MultiServices. Il a tous les droits de l'administrateur, plus :

- **choix des modules activés** chez le client (alimentation, pharmacie, clinique, factures clients) dans *Paramètres → Activités* ;
- **page « module non activé »** : message personnalisé et contact de l'éditeur (voir [sécurité, §6](12-securite.md#6-modules-non-activés)) ;
- **identité de l'établissement** : nom, logo, couleur, NIF, RCCM, adresse, en-têtes et pieds de ticket et de facture, conditions de paiement par défaut.

L'administrateur du client voit ces réglages **verrouillés**, avec la mention « Réglé par l'éditeur du logiciel ». Il ne peut ni modifier, ni désactiver, ni supprimer un compte superadmin.

## 2. Annulation d'une facture : motif obligatoire

Le caissier, et tout profil autorisé, annule une facture **par un avoir certifié**. Il doit choisir un **motif** (erreur de saisie, retour, geste commercial, etc.). Avec le motif « Autre », une précision d'au moins 5 caractères est exigée. Le motif est imprimé sur l'avoir, transmis à la certification et inscrit au journal d'audit.

## 3. Factures clients (module « facturation »)

Ce module sert à facturer des clients **en dehors des tickets de caisse** : prestations, ventes à terme, export. Menu **Factures clients** : *Nouvelle facture*, *Factures*, *Clients*, *Articles*.

| Fonction | Détail |
|---|---|
| Types | Facture de vente (FV), d'acompte (FT), de vente à l'exportation (EV), d'acompte à l'exportation (ET). Les avoirs sont automatiques : FA pour FV/FT, EA pour EV/ET. |
| Prix | Saisie **H.T.** ou **T.T.C.**, au choix pour chaque facture. |
| Groupes de taxe | A à K, avec la taxe spécifique par unité en sus de la TVA. À l'export, seuls les groupes A, F et H sont admis. |
| Précompte ISB | 2 % si le client a un NIF, 5 % sinon. Il est calculé sur le H.T. hors groupes I, J et K et s'ajoute au net à payer. |
| Client | Fiche existante, saisie libre (enregistrable) ou aucun client. Un NIF sans nom est refusé. |
| Articles | Catalogue propre au module, ou ligne libre ajoutable au catalogue. |
| Règlement | Virement, chèque, espèces, Mobile Money, carte, ou crédit (rien d'encaissé, suivi par client). |
| Impression | Facture A4 avec montant en lettres, tableau des taxes et bloc de certification (code, NIM, compteurs, QR). |
| Word | Bouton **Word (.docx)** : la facture certifiée, QR compris, à mettre au propre dans Word. |

Chaque facture est numérotée **dans la séquence de son type** (par exemple `EV-2026-000001`), certifiée par le canal configuré (MCF ou e-MCF) et chaînée dans l'empreinte SHA-256.

## 4. Dossier de dépôt DGI (SFE)

Les outils `source_dgi/outils/` produisent le dossier dans `source_dgi/a_deposer/`. Ce dossier contient des documents personnels et **n'est jamais versionné** (`.gitignore`).

```bash
php source_dgi/outils/generer_dossier_dgi.php
```

Le script :

1. installe une base isolée `caisse_dgi_test` ;
2. produit et certifie, sur le simulateur, les **24 cas de test** en T.T.C. et en H.T. ;
3. fait les captures des factures avec Chrome sans interface ;
4. écrit les documents Word :
   - `1_Demande_homologation_SFE_KOBI.docx`, à déposer si le SFE est **commercialisé** ;
   - `2_Auto-declaration_SFE_KOBI.docx`, à déposer pour un SFE à **usage propre** ;
   - `3_Cas_de_test_SFE_KOBI.docx`, la fiche de chaque cas avec ses deux factures.

Les captures portent la mention « EXEMPLE GÉNÉRÉ EN ENVIRONNEMENT DE TEST (SIMULATEUR) ». Elles **doivent être remplacées** par les factures certifiées par le MCF / e-MCF de la DGI en mode test, avant le dépôt ou à la demande de la DGI.

## 5. Points à confirmer avec la DGI

- Format MCF de la ligne de taxe spécifique (`^ts`), du mode de prix (`#VTTTC` / `#VTHT`) et du précompte (`#ISB`).
- Codes de paiement « virement » (B) et « crédit » (A).
- Taux du groupe G (régime dérogatoire), réglé à 0 % par défaut et modifiable dans *Paramètres → TVA*.
