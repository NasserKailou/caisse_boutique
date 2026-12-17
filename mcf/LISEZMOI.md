# Dossier d'échange avec le pilote du MCF (Module de Contrôle de Facturation)

L'application dépose ici une facture `<ref>.txt` ; le pilote du boîtier la lit,
la supprime, puis répond par :

- `<ref>.rep` : `cptType,cptTotal,FV|FA,AAAAMMJJHHMMSS,NIM,NIF,SIGNATURE`
- `<ref>.err` : message d'erreur du MCF

Les réponses traitées sont archivées dans `archives/AAAAMM/`.

- **Aucun autre fichier `.txt` ne doit être placé ici** : le pilote le prendrait pour une facture.
- Le chemin est réglable dans Administration › Certification DGI › MCF
  (indiquez le dossier surveillé par le pilote officiel s'il est ailleurs).
- Sans boîtier : `php outils/pilote_mcf_simule.php` (refusé en environnement PRODUCTION).
- Ce dossier est interdit d'accès par le web (`.htaccess`).
