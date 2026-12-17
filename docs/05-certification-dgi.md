# 5. Certification des factures — simulateur DGI

> Ce chapitre décrit le canal **API e-MCF** et son simulateur. Le canal **MCF physique** (échange de fichiers avec le pilote du boîtier), le choix TEST / PRODUCTION et l'ensemble des garanties sont décrits dans le [dossier technique de certification](09-dossier-certification-dgi.md).

## 5.1 Principe

Chaque facture émise doit être **certifiée** par l'administration fiscale. L'accès aux API de la DGI n'étant pas disponible, l'application embarque un **simulateur** (`dgi_simulateur/`) qui joue le rôle du serveur de la DGI. Il reproduit le circuit des systèmes électroniques de facturation certifiée (de type SECeF / e-MCF) :

```
 Caisse                      Client DGI                   Simulateur « DGI »
   │ Valider le paiement        │                               │
   │──► enregistrer la vente ──►│                               │
   │   (transaction, stock)     │ 1. POST /invoice ────────────►│ contrôle NIF, articles, groupes,
   │                            │                               │ recalcule les taxes, vérifie le paiement
   │                            │◄──────────── uid + totaux ────│ → demande « en attente » (5 min)
   │                            │ 2. PUT /invoice/{uid}/confirm►│ incrémente les compteurs (verrou),
   │                            │                               │ signe (HMAC-SHA256), génère le code
   │                            │◄── code, NIM, compteurs, QR ──│
   │◄── ticket certifié ────────│                               │
```

- La vente est **toujours enregistrée d'abord** : en cas de panne réseau ou DGI, elle reste « en attente » ou « échec » et sera certifiée plus tard (bouton de relance, ou « Certifier les factures en attente »).
- La confirmation est **idempotente** : la reconfirmer renvoie la même certification.
- Une demande non confirmée **expire après 5 minutes**.

> ⚠️ Les codes du simulateur commencent par **`SIM-`** et le ticket porte la mention **« SIMULATEUR DGI — DOCUMENT DE TEST — SANS VALEUR FISCALE »**. Ne pas utiliser en exploitation réelle tant que l'API officielle n'est pas branchée.

## 5.2 Ce qui figure sur le ticket certifié

| Élément | Exemple | Source |
|---|---|---|
| NIF du vendeur | `1234567/A` | Paramètres |
| N° de facture | `FV-2026-000083` | Numérotation continue |
| Lignes avec lettre du groupe de taxe | `2 x 4 500 [A]` | Catalogue |
| Ventilation par groupe (HT, TVA, TTC) | `B 19 % 378 72 450` | Calcul serveur |
| Code de certification | `SIM-884Y-7WLB-F8X8-NWQR-BN9T` | DGI (simulateur) |
| NIM (n° du module) | `SIM5947375` | DGI |
| Compteurs | `83/83 FV` (total / par type) | DGI |
| Date et heure de certification | `10/12/2026 00:01:12` | DGI |
| QR code | URL de vérification | DGI |

## 5.3 Vérification publique

Le QR code pointe vers `dgi_simulateur/verifier.php?c=<code>`. Scanné par un téléphone, il affiche : facture authentique ou non (la signature est recalculée), émetteur, NIF, n°, date, totaux, NIM, compteurs, et **« annulée par un avoir »** le cas échéant.
Pour qu'un téléphone puisse l'ouvrir, indiquez l'adresse IP du poste dans *Paramètres › Ticket › Adresse publique*.

## 5.4 Contrat de l'API

Base : `{application}/dgi_simulateur/api.php` (la route peut aussi être passée en `?route=`).
Authentification : `Authorization: Bearer <jeton>` (ou `X-Api-Key`). Réponses en JSON ; erreurs : `{"errorCode": "...", "errorDesc": "..."}`.

### `GET /status`

```json
{ "status": true, "version": "1.0-sim", "simulation": true, "nim": "SIM5947375", "nif": "1234567/A",
  "raisonSociale": "Alimentation Le Bon Panier", "compteurs": {"total": 92, "FV": 92, "FA": 0},
  "pendingRequestsCount": 0, "serverDateTime": "2026-12-10T00:01:00+01:00",
  "taxGroups": [{"code": "A", "rate": 0}, {"code": "B", "rate": 19}, {"code": "C", "rate": 10}] }
```

### `POST /invoice` — demande de certification

```json
{
  "nif": "1234567/A",
  "type": "FV",                         // FV = vente, FA = avoir
  "reference": "FV-2026-000083",
  "originalInvoiceCode": null,          // FA uniquement : code DGI de la facture annulée
  "operator": {"id": "2", "name": "Aïcha Moussa"},
  "client":   {"name": null, "nif": null},
  "items": [
    {"code": "6190000000019", "name": "Riz parfumé 5 kg", "price": 4500, "quantity": 2,    "taxGroup": "A"},
    {"code": null,            "name": "Tomates (kg)",     "price": 800,  "quantity": 1.25, "taxGroup": "A"}
  ],
  "payment": [{"name": "especes", "amount": 10000}]
}
```

Réponse `200` :

```json
{ "uid": "6c829497-e026-4cfe-b0c3-f8ca989759bd",
  "totals": {"groups": [{"code": "A", "rate": 0, "ht": 10000, "tva": 0, "ttc": 10000}], "ht": 10000, "tva": 0, "ttc": 10000},
  "expiresAt": "2026-12-10T00:06:00+01:00" }
```

Contrôles (code `400`) : `ERR_NIF`, `ERR_TYPE`, `ERR_REFERENCE`, `ERR_OPERATEUR`, `ERR_ARTICLES`, `ERR_DOUBLON` (référence déjà certifiée), `ERR_ORIGINE` / `ERR_DEJA_ANNULEE` / `ERR_MONTANT_AVOIR` (avoirs), `ERR_GROUPE_TAXE`, `ERR_PRIX`, `ERR_QUANTITE`, `ERR_PAIEMENT` (paiements ≠ total TTC recalculé).

### `PUT /invoice/{uid}/confirm`

```json
{ "uid": "…", "status": "confirmee", "type": "FV", "reference": "FV-2026-000083", "nim": "SIM5947375",
  "codeDGI": "SIM-884Y-7WLB-F8X8-NWQR-BN9T", "counters": "83/83 FV", "dateTime": "2026-12-10 00:01:12",
  "signature": "71b5…ff6d", "qrCode": "http://…/dgi_simulateur/verifier.php?c=SIM-884Y-…",
  "totals": {"ht": 10000, "tva": 0, "ttc": 10000} }
```

Erreurs : `404 ERR_UID`, `409 ERR_EXPIREE`.

### Autres routes

| Route | Rôle |
|---|---|
| `PUT /invoice/{uid}/cancel` | Abandonne une demande en attente (appelée automatiquement si la confirmation échoue). |
| `GET /invoice/{uid}` | Consulte une demande. |
| `GET /verify/{code}` | Vérification publique (sans jeton) : `valid`, émetteur, totaux, `cancelledByCreditNote`. |

Codes de service : `401 ERR_AUTH`, `503 ERR_INDISPONIBLE` (panne simulée), `503 ERR_RESEAU` (erreur aléatoire simulée), `500 ERR_INTERNE`.

### Essai en ligne de commande

```bash
T=<jeton : Certification DGI ou table parametres, clé dgi_jeton>
curl -H "Authorization: Bearer $T" http://localhost:8085/caisse_boutique/dgi_simulateur/api.php/status
```

## 5.5 Sécurité et intégrité

- **Signature** : `HMAC-SHA256(nim|nif|type|référence|ttc|compteurs|date, secret)`. Le secret (`dgi_sim_secret`) est généré à l'installation. Toute modification des données rend la vérification invalide.
- **Code lisible** : 25 caractères base32 (sans I, O, 0, 1) tirés de la signature, préfixés par `SIM-`.
- **Compteurs** sans trou : verrou `FOR UPDATE` sur le module pendant la confirmation.
- **Jeton** : seul son SHA-256 est stocké côté « DGI » ; il est régénérable depuis l'administration.
- Le simulateur **recalcule** les taxes et refuse un paiement incohérent : un client modifié ne peut pas faire certifier un faux total.

## 5.6 Simuler les incidents

*Administration › Certification DGI › Comportement du simulateur* :

| Réglage | Effet |
|---|---|
| Temps de réponse (0 à 3 000 ms) | Ajoute une latence à chaque appel. |
| Taux d'erreurs aléatoires (0 à 100 %) | Une proportion des appels renvoie `503 ERR_RESEAU`. |
| Panne totale | Tous les appels renvoient `503 ERR_INDISPONIBLE` ; la caisse affiche « DGI hors ligne ». |

Scénario de démonstration : activer la panne → faire une vente (ticket « en attente de certification ») → désactiver → *Certifier les factures en attente* → ticket réimprimé certifié.

## 5.7 Passer à l'API officielle

1. Obtenir de la DGI : URL de l'API, jeton (ou certificat), NIM attribué.
2. *Certification DGI* : mode **API HTTP**, URL, jeton.
3. Si le format officiel diffère du contrat ci-dessus, n'adapter que `includes/dgi_client.php` (méthode `certifier()`) et `facture_dgi()` dans `includes/ventes.php` ; le reste (caisse, tickets, relances, avoirs) est indépendant.
4. Vérifier que les groupes de taxe (lettres et taux) correspondent à la nomenclature officielle.
5. Retirer la mention « simulation » : elle disparaît automatiquement dès que le code n'est plus `SIM-` et que le mode n'est plus « local ».
