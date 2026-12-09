# 3. Guide du vendeur (caissier)

L'écran de caisse est fait pour aller vite : **scanner → encaisser → Entrée**. Tout se fait au clavier, à la douchette ou au doigt (écran tactile).

## 3.1 Se connecter

1. Onglet **Caisse** (affiché par défaut).
2. Touchez **votre prénom**.
3. Tapez votre **code PIN** à 4 chiffres : la connexion se fait automatiquement au 4ᵉ chiffre.

> Session valable 12 h. Bouton **Quitter** (en haut à droite) en fin de service.

## 3.2 L'écran

```
┌──────────────────────────────────────────────────────────────────────────┐
│ Boutique · Aïcha · heure            [DGI en ligne] [Ma journée F10] [Quitter]│
├───────────────────────────────────────────────┬──────────────────────────┤
│ ▌Scannez un article ou tapez son nom…         │  Articles          5     │
│  aide raccourcis                              │  Total HT     8 403      │
│ ✓ Riz parfumé 5 kg × 2               9 000    │  TVA            597      │
├───────────────────────────────────────────────┤  À PAYER     9 000       │
│ # Article        Prix u.   − Qté +    Total ✕ │ [   ENCAISSER  F8   ]    │
│ 1 Riz parfumé…   4 500     −  2  +    9 000   │ [Qté F4][Retirer][Annuler]│
│ …                                             │  Touches rapides         │
└───────────────────────────────────────────────┴──────────────────────────┘
```

- La pastille **DGI** indique si la certification est disponible (vert) ou non (rouge).
- Le **champ de scan** a toujours le curseur : vous pouvez scanner à tout moment.

## 3.3 Vendre

| Action | Comment |
|---|---|
| Ajouter un article | **Scannez-le.** Bip court = ajouté. Scanner à nouveau le même article augmente la quantité. |
| Ajouter plusieurs fois | Tapez `3*` puis scannez → quantité 3. |
| Article sans code-barres | **Touches rapides** (colonne de droite) ou tapez le début du nom (`riz`, `sucre`…), choisissez avec `↑ ↓` puis `Entrée`. |
| Article au poids | Scannez l'**étiquette de la balance** (le poids est lu automatiquement), ou touchez la touche rapide et saisissez le poids (ex. `1,25` kg). |
| Changer une quantité | Touchez la ligne puis `+` / `−`, ou `F4` pour taper la quantité. |
| Choisir une ligne | `↑` / `↓` (champ de scan vide). |
| Retirer une ligne | `Suppr` ou ✕. |
| Annuler tout le ticket | `F9` puis confirmer. Aucune facture n'est émise. |

Buzzer grave + message rouge = **produit inconnu** : vérifiez le code, cherchez par nom, ou prévenez l'administrateur.

## 3.4 Encaisser

1. **`F8`** (ou bouton **Encaisser**).
2. Choisissez le mode :
   - **Espèces** : tapez le montant reçu ou touchez un billet rapide (« Exact », 5 000, 10 000…). La **monnaie à rendre** s'affiche en grand. *Champ vide + Entrée = montant exact.*
   - **Mobile Money** : touchez l'opérateur, saisissez la référence de transaction si vous l'avez.
   - **Carte** : saisissez le n° d'autorisation du terminal (facultatif).
   - *Facture nominative* (client professionnel) : dépliez la section et saisissez nom et NIF du client.
3. **`Entrée`** pour valider.
4. L'écran indique **« Vente validée et certifiée »**, la monnaie à rendre et le code de certification.
5. **`P`** pour imprimer le ticket (ou impression automatique si activée), **`Entrée`** pour la vente suivante.

### Si la certification échoue

Message orange « certification en attente » : **la vente est bien enregistrée**, rendez la monnaie normalement. Le ticket indique « Facture en attente de certification ». La certification est relancée plus tard (par vous dans *Ma journée*, ou par l'administrateur).

## 3.5 Ma journée (`F10`)

- Nombre de ventes et chiffre d'affaires du jour, par mode de paiement : utile pour le contrôle de caisse en fin de service.
- Liste de vos tickets : **réimprimer** (icône imprimante) ou **Certifier** une vente restée en attente.

## 3.6 Aide-mémoire des raccourcis

| Touche | Action |
|---|---|
| `F2` | Revenir au champ de scan |
| `3*` + scan | Quantité multiple |
| `↑` `↓` | Sélectionner une ligne |
| `+` `−` | Quantité de la ligne |
| `F4` | Saisir la quantité / le poids |
| `Suppr` | Retirer la ligne |
| `F8` | Encaisser |
| `Entrée` | Valider le paiement / vente suivante |
| `P` | Imprimer le ticket (après la vente) |
| `F9` | Annuler le ticket |
| `F10` | Ma journée |
| `Échap` | Fermer / effacer la saisie |

## 3.7 Bon à savoir

- Si la page est rechargée ou le courant coupé, le **ticket en cours est restauré** à la reconnexion.
- Un vendeur **ne peut pas** annuler une facture déjà encaissée : seul l'administrateur peut émettre un avoir.
- Les prix sont ceux du catalogue : ils ne peuvent pas être modifiés à la caisse.
