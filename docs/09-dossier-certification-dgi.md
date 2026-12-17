# 9. Dossier technique de certification — système de facturation

Ce document décrit, à l'attention de la Direction Générale des Impôts, la façon dont l'application émet, certifie, conserve et contrôle les factures. Il accompagne la demande d'homologation du logiciel.

> **État actuel : version de test.** Les deux canaux réels (boîtier MCF et API e-MCF) sont implémentés selon les formats décrits ci-dessous, mais n'ont été éprouvés qu'avec les **simulateurs** fournis dans l'application, faute d'accès au matériel et à l'API officiels. Tous les documents produits jusqu'ici portent la mention « DOCUMENT DE TEST — SANS VALEUR FISCALE ». Les points à valider avec la DGI sont listés en fin de document (§ 9.9).

## 9.1 Présentation du logiciel

| | |
|---|---|
| Nom | Caisse certifiée — alimentation · pharmacie · clinique |
| Nature | Logiciel de caisse et de facturation multi-activités, installé sur le poste ou le serveur local de l'établissement |
| Technologie | PHP 8.2, MySQL/MariaDB, navigateur web ; fonctionne sans Internet (sauf canal e-MCF) |
| Activités couvertes | **Alimentation** (vente au détail, codes-barres, vente au poids) · **Pharmacie** (médicaments par lots, ordonnances, tiers payant) · **Clinique / cabinet médical** (consultations, examens, soins, tiers payant) · gestion des files d'attente |
| Documents émis | **FV** facture de vente · **FA** facture d'avoir (totale ou partielle), imprimées sur ticket 80 mm |

Les trois activités partagent **une seule numérotation, un seul moteur de certification et une seule chaîne d'intégrité** : il n'existe aucun chemin d'encaissement qui contourne la certification.

## 9.2 Cycle de vie d'une facture

```
 Encaissement            Enregistrement (transaction)                 Certification
 ───────────             ────────────────────────────                 ─────────────
 caissier valide  ──►  numéro FV-AAAA-NNNNNN attribué          ──►  canal configuré :
                       lignes, taxes recalculées côté serveur        MCF  (fichiers)
                       stock / lots décrémentés                      e-MCF (API HTTPS)
                       empreinte SHA-256 chaînée calculée            │
                                                                     ▼
                                                     réponse : NIM, compteurs, signature,
                                                     date, contenu du QR code
                                                                     │
                                       ticket imprimé avec le bloc « FACTURE CERTIFIÉE »
```

1. **Numérotation** continue par type et par année (`FV-2026-000001`, `FA-2026-000001`), attribuée par une table de séquences verrouillée dans la même transaction que la facture. Aucune suppression de facture n'est possible depuis l'application.
2. **Prix et taxes recalculés par le serveur** : un prix éventuellement envoyé par le navigateur est ignoré (contrôlé par la recette automatisée).
3. **La facture est enregistrée avant la certification.** Si le MCF ou l'API ne répond pas, elle reste « en attente » ou « échec » ; elle est certifiée plus tard **sous le même numéro** (bouton de relance, ou « Certifier les factures en attente »). Le ticket non certifié porte la mention « EN ATTENTE DE CERTIFICATION ».
4. **Avoir** : une facture ne se corrige jamais ; on émet une FA qui référence la FV d'origine (totale, ou sur une partie des lignes). L'avoir est émis par l'administrateur ou, si le paramètre *Annulation par les caissiers* est actif (par défaut), par un caissier depuis la caisse ou *Factures & situation*, avec un **motif obligatoire** tracé au journal ; une facture déjà annulée ne peut pas l'être une seconde fois. Un avoir est certifié **par le même canal que sa facture d'origine**, même si le canal configuré a changé entre-temps. Une ligne déjà remboursée ne peut pas l'être une seconde fois.

## 9.3 Canaux de certification

Choix dans *Administration › Certification DGI*.

| Canal | Usage | Autorisé en PRODUCTION |
|---|---|---|
| `mcf` — **MCF physique** | Boîtier MCF de l'établissement, piloté par son pilote officiel (Niger_Driver) via un dossier d'échange | ✅ |
| `emcf` — **API e-MCF** | Service en ligne de la DGI (HTTPS obligatoire en production) | ✅ |
| `mcf_sim` — MCF simulé | Tests sans boîtier ; même format de fichiers | ❌ |
| `emcf_sim` — e-MCF simulé | Tests sans réseau ; même contrat d'API | ❌ |

**Environnement.** Le paramètre *Environnement* vaut `TEST` ou `PRODUCTION`. En PRODUCTION, l'application **refuse** de certifier par un simulateur (la facture reste en attente avec un message explicite) et le pilote MCF simulé refuse de démarrer : il est impossible d'émettre en exploitation une facture portant une certification simulée.

### 9.3.1 MCF physique : protocole par fichiers

L'application dépose dans le dossier d'échange (paramétrable) un fichier `<numéro>.txt`, encodé en Windows-1252 par défaut, puis attend la réponse du pilote (délai paramétrable, 15 s par défaut).

```
@1op                                  ouverture
#NIF<nif de l'établissement>
#RTFV        (ou #RTFA pour un avoir)
#C*<nom client> …                     informations client
#VTTTC                                 prix exprimés TTC
#ISF<identifiant du MCF>
#FN<numéro de facture>
#RF<NIM>-<cptType>-<cptTotal>          avoir uniquement : référence de la FV d'origine
%<libellé>^<groupe><taux>%^<total>^<qté>^<pu>    une ligne par article / acte
#E<code paiement><montant>             paiements
:G… :H…                                commentaires
```

Réponse du pilote :

| Fichier | Contenu |
|---|---|
| `<numéro>.rep` | `cptType,cptTotal,FV\|FA,AAAAMMJJHHMMSS,NIM,NIF,SIGNATURE` |
| `<numéro>.err` | message d'erreur du MCF (refus) |
| *(rien dans le délai)* | MCF débranché ou pilote arrêté : la facture reste « échec », la demande est mise de côté (`.txt.abandon`) et la relance réutilise le même numéro ; une réponse tardive est reprise, jamais dupliquée |

Le QR code imprimé contient `F;NIM;SIGNATURE;NIF;DATE`. Les réponses sont archivées par mois (`mcf/archives/AAAAMM/`). Le dossier d'échange est interdit d'accès par le web.

### 9.3.2 API e-MCF

Circuit en deux temps, décrit en détail au [chapitre 5](05-certification-dgi.md) :

1. `POST /invoice` : la facture (NIF, type, articles, groupes de taxe, paiements, référence d'origine pour un avoir) ; le serveur contrôle, recalcule les taxes et renvoie un `uid` et les totaux.
2. `PUT /invoice/{uid}/confirm` : le serveur incrémente les compteurs, signe et renvoie le code, le NIM, les compteurs, la date et le contenu du QR code. Si les totaux calculés par le serveur diffèrent de ceux de l'application, la demande est annulée (`PUT /invoice/{uid}/cancel`) et la facture n'est pas certifiée.

Le format officiel n'étant pas encore communiqué, l'adaptation éventuelle se limite à `includes/dgi_client.php` et à la fonction `facture_dgi()` de `includes/certification.php`.

## 9.4 Mentions portées sur le ticket

- Identité de l'établissement : nom, adresse, téléphone, **NIF**, RCCM.
- Type et numéro du document, date et heure, caissier, poste ; pour un avoir, numéro de la facture d'origine.
- Lignes : désignation, quantité, prix unitaire, montant, **groupe de taxe** ; totaux HT, TVA par groupe, TTC ; mode de paiement, montant reçu, monnaie rendue.
- Pharmacie / clinique : patient, prescripteur, et pour le tiers payant la **part de l'organisme** et la **part du patient** (la facture est certifiée pour le **montant total**).
- Bloc **FACTURE CERTIFIÉE** : NIM, compteurs, code / signature (groupée par 4 caractères), date de certification, **QR code**.
- En environnement de test : « MCF SIMULÉ / e-MCF SIMULÉ — DOCUMENT DE TEST — SANS VALEUR FISCALE ».

## 9.5 Inaltérabilité, conservation et contrôle

| Mesure | Détail |
|---|---|
| **Chaîne d'empreintes** | Chaque document reçoit un rang et une empreinte SHA-256 calculée sur ses données fiscales (numéro, type, activité, caissier, facture d'origine, totaux HT/TVA/TTC, part de l'organisme, patient, organisme, et pour chaque ligne : désignation, quantité, prix, groupe de taxe, montant) **et sur l'empreinte du document précédent**. Toute modification directe en base, suppression ou insertion casse la chaîne. |
| **Contrôle d'intégrité** | *Administration › Intégrité* recalcule toute la chaîne, détecte les trous de numérotation par type et par année, et affiche l'empreinte de clôture. Chaque contrôle est inscrit au journal d'audit. La recette vérifie qu'une modification directe d'un montant est détectée. |
| **Registre exportable** | Export CSV du registre complet (empreintes et données de certification), tracé dans le journal. |
| **Journal de certification** | Chaque échange avec le MCF ou l'API (requête, réponse, durée, résultat) est conservé (table `certif_journal`). |
| **Journal d'audit** | Connexions, avoirs, changements de paramètres, de canal ou d'environnement, exports, contrôles : qui, quand, depuis quel poste. |
| **Pas de suppression** | Aucune fonction de l'application ne supprime ni ne modifie une facture émise. La remise à zéro de la base de démonstration est réservée à l'administrateur et tracée. |

> Limite connue : la chaîne d'empreintes **détecte** une altération faite directement en base, elle ne l'empêche pas. La protection du serveur de base de données relève de l'installation (compte MySQL dédié avec mot de passe, sauvegardes).

## 9.6 Sécurité des accès

- Comptes nominatifs, mots de passe et codes PIN chiffrés (bcrypt), blocage après des échecs répétés.
- **Huit rôles** (administrateur, caissier, vendeur, pharmacien, accueil, médecin, infirmier, laborantin) ; chaque page et chaque action vérifie la permission correspondante. Le vendeur ne peut ni encaisser ni annuler ; seul l'administrateur peut changer le canal et l'environnement de certification.
- Jeton anti-CSRF sur toutes les actions ; en-têtes de sécurité HTTP ; dossiers techniques (`includes/`, `config/`, `sql/`, `install/`, `mcf/`) interdits d'accès par le web.

## 9.7 Spécificités par activité

| Activité | Points relevant de la facturation |
|---|---|
| Alimentation | Codes-barres EAN, vente au poids (codes balance), prix toujours issus du catalogue |
| Pharmacie | Sortie des lots par date de péremption (premier périmé, premier sorti), **lot périmé jamais vendu**, ordonnance obligatoire pour les médicaments des listes I/II/stupéfiants, tiers payant (taux de l'organisme), réceptions fournisseurs |
| Clinique | Consultation encaissée et certifiée à l'accueil ; examens et soins prescrits encaissés séparément puis certifiés ; un acte payé mais non réalisé est remboursé par **avoir partiel** certifié ; tiers payant ; relevé par organisme |

## 9.8 Recette (preuves de fonctionnement)

Deux recettes automatisées, à relancer à chaque version :

```bash
php tests/recette_modules.php                                    # 38 contrôles fonctionnels
bash tests/recette_http.sh http://localhost:8085/caisse_boutique # 66 contrôles par HTTP
```

**Dernière exécution (17/12/2026) : 38/38 et 66/66 réussis.** Elles couvrent notamment :

- certification par chaque canal simulé, format du code et du QR code, vérification publique « authentique » ;
- avoir certifié par le canal de la facture d'origine, fichier MCF `#RTFA` avec référence `#RF` ;
- MCF débranché → facture « échec » → MCF rebranché → certifiée **sous le même numéro**, **sans doublon** ;
- environnement PRODUCTION → certification simulée refusée ;
- ordonnance obligatoire, lots FEFO, aucun lot périmé vendu, calcul du tiers payant ;
- clinique : consultation, examens, avoir partiel ;
- chaîne d'empreintes intacte et détection d'une modification directe en base ;
- sécurité : dossiers techniques en 403, API sans jeton en 401, prix forcé par le navigateur ignoré, cloisonnement des rôles.

Essai du canal MCF de bout en bout sans boîtier : `php outils/pilote_mcf_simule.php` joue le rôle du pilote officiel sur le dossier d'échange (mesuré : certification en 0,7 s ; pilote arrêté → délai dépassé, puis relance réussie sous le même numéro).

## 9.9 Points à valider avec la DGI avant la mise en production

1. **Format du fichier MCF** : confirmer les codes de ligne (`#RT`, `#RF`, `%…^`, `#E…`), les codes de paiement et l'encodage attendus par la version du pilote installée.
2. **Contrat de l'API e-MCF** : URL, authentification (jeton ou certificat), noms des champs, codes d'erreur ; adapter `includes/dgi_client.php` si besoin.
3. **Groupes de taxe** : lettres et taux officiels (paramétrés actuellement : A exonéré, B TVA 19 %, C 10 %, D 5 %, E 0 %, F exportation, G régime dérogatoire, H impôt synthétique, I consignation, J dépôt), en particulier pour les médicaments et les actes médicaux.
4. **Mentions obligatoires** du ticket ; besoin éventuel d'une facture au format A4 ; traitement du tiers payant (une facture pour le total, ou deux documents).
5. **Attribution** du NIM / ISF de l'établissement et du MCF.
6. Procédure en cas de panne prolongée du MCF ou du réseau (durée maximale de facturation en attente).

Une fois ces points validés : renseigner le canal réel et ses identifiants, passer l'environnement en **PRODUCTION**, vérifier sur un premier ticket que la mention « simulé » a disparu et que le QR code est reconnu par l'outil de vérification de la DGI.
