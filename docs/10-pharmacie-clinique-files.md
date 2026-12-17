# 10. Guides pharmacie, clinique et files d'attente

Les trois activités se pilotent depuis le même menu ; chaque utilisateur ne voit que ce que son rôle permet. Les activités ouvertes se choisissent dans *Paramètres › Modules*.

| Rôle | Compte de démonstration (PIN) | Accès |
|---|---|---|
| Caissier | `aicha` (1234), `ibrahim` (5678) | Caisses alimentation et pharmacie, accueil clinique (encaissement), guichet, borne |
| Pharmacien | `fatima` (2468) | Caisse pharmacie, catalogue, réceptions, péremptions, fournisseurs |
| Accueil | `mariama` (1357) | Patients, consultations (création et encaissement), rendez-vous, borne |
| Médecin | `drabdou` (9999), `drgarba` (8888) | Tableau de bord clinique, consultations, prescriptions, résultats, soins, rendez-vous |
| Infirmier | `hawa` (4444) | Soins à réaliser |
| Laborantin | `oumar` (7777) | Laboratoire : examens à réaliser, saisie des résultats |

Mot de passe de ces comptes de démonstration : `Caisse@2026` (administrateur : `admin` / `Admin@2026`). **À changer avant toute mise en service.**

## 10.1 Pharmacie

**Caisse pharmacie** (*Caisse › Pharmacie*) : même écran que la caisse alimentation (scan, recherche par nom ou DCI, `F8` encaisser), avec en plus :

- **Ordonnance** : pour un médicament des listes I, II ou stupéfiants, la vente est refusée tant que le prescripteur n'est pas indiqué.
- **Patient et tiers payant** : choisir le patient ; s'il est rattaché à un organisme (assurance, mutuelle, entreprise), la part de l'organisme est calculée selon son taux et le patient ne paie que sa part. La facture est certifiée pour le total.
- **Lots** : la sortie se fait automatiquement sur le lot valide qui périme le plus tôt ; un lot périmé n'est jamais vendu.

**Catalogue** (*Pharmacie › Produits*) : DCI, forme, dosage, conditionnement, laboratoire, liste (une liste autre que « libre » impose l'ordonnance), gestion par lot, seuil d'alerte, groupe de taxe. La fiche produit montre les lots en stock et les derniers mouvements ; l'ajustement d'inventaire est réservé aux produits sans lot.

**Réceptions** : *Nouvelle réception* → fournisseur, puis une ligne par produit (n° de lot, date de péremption, quantité, prix d'achat). Un lot déjà périmé est refusé. Le bon de réception est imprimable.

**Péremptions** : lots périmés et lots qui périment dans les N jours (*Paramètres › Santé*, 90 jours par défaut) ; *Retirer* sort le lot du stock avec un motif.

## 10.2 Clinique / cabinet médical

Parcours d'un patient :

1. **Accueil** — *Patients* : rechercher ou créer le patient (identité, contact, organisme de prise en charge et n° d'assuré). *Nouvelle consultation* : acte, médecin, motif → encaissement → **reçu certifié** imprimé.
2. **Médecin** — *Consultations* : ouvrir la consultation, saisir les constantes, l'observation et le diagnostic, **prescrire** examens et soins, rédiger l'**ordonnance** (imprimable en A5).
3. **Accueil / caisse** — la consultation affiche les prestations « à encaisser » : encaisser les examens ou les soins → **facture certifiée**.
4. **Laboratoire** — *Laboratoire* liste les examens payés à réaliser ; saisir le résultat. Le compte rendu des résultats s'imprime depuis la consultation.
5. **Soins** — *Soins* liste les soins payés ; l'infirmier les marque réalisés avec une observation.
6. Un examen ou soin **payé mais non réalisé** est retiré par l'administrateur depuis la consultation : un **avoir partiel certifié** est émis pour cette seule ligne.

**Rendez-vous** : agenda sur 7 jours, statut honoré / absent / annulé.

**Administration de la clinique** : *Actes et tarifs* (code, prix normal et prix assuré, groupe de taxe), *Personnel* (fonction, spécialité, compte utilisateur), *Organismes* (taux de prise en charge), *Rapports clinique* (recettes par nature, par médecin, par organisme, actes les plus fréquents, **relevé du tiers payant** exportable en CSV pour la facturation aux organismes).

## 10.3 Files d'attente

| Écran | Adresse | Usage |
|---|---|---|
| **Borne** | `file/borne.php` | Écran tactile à l'entrée : le visiteur choisit le service, coche « prioritaire » si besoin et reçoit un ticket imprimé (ex. `P-012`). |
| **Écran d'appel** | `file/ecran.php` | Téléviseur de la salle d'attente : ticket en cours par guichet et derniers appels. Cliquer une fois sur « Activer les annonces sonores » pour le carillon et l'annonce vocale. |
| **Guichet** | `file/guichet.php` | Poste de l'agent : cocher les services traités, nommer son guichet, puis *Appeler le suivant* (`F2`), *Rappeler* (`F4`), *Servi* (`F8`) ou *Absent*. |

Les tickets prioritaires passent avant les autres ; l'appel suivant clôt le ticket en cours. Les services (lettre, couleur, ordre) et la remise à zéro de la file du jour se gèrent dans *Administration › Files d'attente*.

## 10.4 Pilotage

- *Tableau de bord* : chiffre d'affaires net (factures − avoirs) par activité, histogramme sur 14 jours, alertes à traiter (factures non certifiées, ruptures, péremptions, examens en attente).
- *Rapports* : filtre par activité, montants nets des avoirs, TVA par groupe, compteurs de certification par appareil, export du journal des ventes.
- *Intégrité* : contrôle de la chaîne d'empreintes et de la numérotation, export du registre (voir le [chapitre 9](09-dossier-certification-dgi.md)).
