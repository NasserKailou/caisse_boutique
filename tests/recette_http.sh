#!/usr/bin/env bash
# =====================================================================
#  Recette automatisée par HTTP — Caisse certifiée (alimentation, pharmacie, clinique)
#  Usage : bash tests/recette_http.sh [URL_DE_BASE]
#     ex. : bash tests/recette_http.sh http://localhost:8085/caisse_boutique
#  Prérequis : base installée avec les comptes de test (php install/install.php)
#  Effets : crée des ventes de test et un avoir dans la base.
# =====================================================================
B="${1:-http://localhost/caisse_boutique}"
TMP="$(mktemp -d)"; JV="$TMP/v.txt"; JA="$TMP/a.txt"
OK=0; KO=0
verifier() { # libellé, condition (0 = succès)
    if [ "$2" -eq 0 ]; then echo "  [OK] $1"; OK=$((OK+1)); else echo "  [KO] $1"; KO=$((KO+1)); fi
}
contient() { echo "$1" | grep -q -- "$2"; echo $?; }
jeton()   { grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
json()    { curl -s -b "$1" -H 'Accept: application/json' "$2"; }
poster()  { curl -s -b "$1" -H 'Content-Type: application/json' -H "X-CSRF-Token: $2" -d "$3" "$4"; }
ean13()   { local b=$1 s=0; for i in $(seq 0 11); do d=${b:$i:1}; [ $((i%2)) -eq 1 ] && s=$((s+d*3)) || s=$((s+d)); done; echo "$b$(( (10 - s%10) % 10 ))"; }

echo "== Recette sur $B"

echo "-- Sécurité"
for f in install/install.php includes/helpers.php config/database.php sql/schema.sql mcf/LISEZMOI.md; do
    c=$(curl -s -o /dev/null -w '%{http_code}' "$B/$f"); verifier "$f inaccessible (HTTP $c)" $([ "$c" = 403 ] && echo 0 || echo 1)
done
c=$(curl -s -o /dev/null -w '%{http_code}' "$B/dgi_simulateur/api.php/status"); verifier "API DGI sans jeton refusée (HTTP $c)" $([ "$c" = 401 ] && echo 0 || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' "$B/admin/index.php"); verifier "Administration protégée (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)

echo "-- Connexion vendeur par PIN"
PAGE=$(curl -s -c "$JV" -b "$JV" "$B/auth/login.php"); C=$(echo "$PAGE" | jeton)
UIDV=$(echo "$PAGE" | grep -o 'data-uid="[0-9]*"' | head -1 | grep -o '[0-9]*')
R=$(curl -s -c "$JV" -b "$JV" -d "csrf=$C&mode=pin&uid=$UIDV&pin=0000" "$B/auth/login.php")
verifier "PIN erroné refusé" $(contient "$R" "Code PIN incorrect")
C=$(curl -s -c "$JV" -b "$JV" "$B/auth/login.php" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JV" -b "$JV" -d "csrf=$C&mode=pin&uid=$UIDV&pin=1234" "$B/auth/login.php")
verifier "PIN 1234 accepté → caisse" $(contient "$R" "caisse/index.php")
CS=$(curl -s -b "$JV" "$B/caisse/index.php" | grep -o '"csrf":"[^"]*"' | sed 's/"csrf":"//;s/"//')
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/admin/parametres.php"); verifier "Vendeur redirigé hors de l'administration" $([ "$c" = 302 ] && echo 0 || echo 1)

echo "-- Scan"
R=$(json "$JV" "$B/caisse/api.php?action=scan&code=$(ean13 619000000001)"); verifier "EAN-13 reconnu (Riz parfumé)" $(contient "$R" '"ok":true')
ID1=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
R=$(json "$JV" "$B/caisse/api.php?action=scan&code=$(ean13 200010101250)"); verifier "Code balance : 1,250 kg de tomates" $(contient "$R" '"quantite":1.25')
ID2=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
R=$(json "$JV" "$B/caisse/api.php?action=scan&code=1234567890128"); verifier "Code inconnu signalé" $(contient "$R" 'Produit inconnu')
R=$(json "$JV" "$B/caisse/api.php?action=recherche&q=sucre"); verifier "Recherche par nom" $(contient "$R" 'Sucre')

echo "-- Vente"
R=$(curl -s -b "$JV" -H 'Content-Type: application/json' -d '{}' "$B/caisse/api.php?action=vendre"); verifier "Vente sans jeton CSRF refusée" $(contient "$R" '"ok":false')
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":1.5}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":99999}}" "$B/caisse/api.php?action=vendre")
verifier "Quantité décimale refusée pour un article à la pièce" $(contient "$R" "unité")
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":2}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":100}}" "$B/caisse/api.php?action=vendre")
verifier "Montant reçu insuffisant refusé" $(contient "$R" "insuffisant")
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":1}],\"paiement\":{\"mode\":\"mobile_money\"}}" "$B/caisse/api.php?action=vendre")
verifier "Mobile Money sans opérateur refusé" $(contient "$R" "opérateur")
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":2,\"prix\":1},{\"id\":$ID2,\"quantite\":1.25}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":10000}}" "$B/caisse/api.php?action=vendre")
verifier "Vente certifiée" $(contient "$R" '"statut_dgi":"certifiee"')
verifier "Prix envoyé par le navigateur ignoré (total 10 000)" $(contient "$R" '"total":10000')
VID=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
T=$(curl -s -b "$JV" "$B/caisse/ticket.php?id=$VID")
verifier "Ticket : bloc de certification" $(contient "$T" 'FACTURE CERTIFIÉE')
verifier "Ticket : QR code de vérification" $(contient "$T" 'verifier.php?c=SIM-')
CODE=$(echo "$T" | grep -o 'SIM-[A-Z0-9-]*' | head -1)
V=$(curl -s "$B/dgi_simulateur/verifier.php?c=$CODE"); verifier "Vérification publique : authentique" $(contient "$V" 'Facture authentique')
R=$(json "$JV" "$B/caisse/api.php?action=journee"); verifier "Ma journée" $(contient "$R" "\"id\":$VID")

echo "-- Administration"
C=$(curl -s -c "$JA" -b "$JA" "$B/auth/login.php" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JA" -b "$JA" -d "csrf=$C&mode=mdp&username=admin&password=Admin@2026" "$B/auth/login.php")
verifier "Connexion administrateur" $(contient "$R" "admin/index.php")
for p in index produits "produits.php?edit=0" categories stock etiquettes ventes "ventes.php?id=$VID" rapports utilisateurs dgi parametres journal partenaires files integrite; do
    [[ $p == *.php* ]] && U="$B/admin/$p" || U="$B/admin/$p.php"
    H=$(curl -s -b "$JA" -w '\n%{http_code}' "$U"); c=$(echo "$H" | tail -1)
    e=$(echo "$H" | grep -cE '<b>(Warning|Fatal error|Notice|Deprecated)</b>|Uncaught')
    verifier "Page $p (HTTP $c, erreurs PHP : $e)" $([ "$c" = 200 ] && [ "$e" = 0 ] && echo 0 || echo 1)
done
CA=$(curl -s -b "$JA" "$B/admin/ventes.php?id=$VID" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JA" -c "$JA" -d "csrf=$CA&action=avoir&id=$VID&motif=Recette automatisée" "$B/admin/ventes.php")
AV=$(curl -s -b "$JA" "$R")
verifier "Avoir émis et certifié" $(echo "$AV" | grep -q 'Facture d&#039;avoir\|Facture d.avoir' && echo "$AV" | grep -q 'pastille-ok' && echo 0 || echo 1)
V=$(curl -s "$B/dgi_simulateur/verifier.php?c=$CODE"); verifier "Facture d'origine signalée « annulée par un avoir »" $(contient "$V" 'annulée par un avoir')

echo "-- Modules pharmacie, clinique et file d'attente (compte administrateur)"
for U in caisse/index.php?module=pharmacie pharmacie/produits.php pharmacie/receptions.php pharmacie/peremptions.php pharmacie/fournisseurs.php \
         clinique/index.php clinique/patients.php clinique/consultations.php clinique/laboratoire.php clinique/soins.php clinique/rdv.php \
         clinique/actes.php clinique/personnel.php clinique/rapports.php file/guichet.php file/borne.php file/ecran.php; do
    H=$(curl -s -b "$JA" -w '\n%{http_code}' "$B/$U"); c=$(echo "$H" | tail -1)
    e=$(echo "$H" | grep -cE '<b>(Warning|Fatal error|Notice|Deprecated|Parse error)</b>|Uncaught')
    verifier "Page $U (HTTP $c, erreurs PHP : $e)" $([ "$c" = 200 ] && [ "$e" = 0 ] && echo 0 || echo 1)
done
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/pharmacie/produits.php"); verifier "Caissier refusé au catalogue pharmacie (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/clinique/laboratoire.php"); verifier "Caissier refusé au laboratoire (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/clinique/actes.php"); verifier "Caissier refusé à la tarification des actes (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
P=$(curl -s -b "$JA" "$B/admin/integrite.php"); verifier "Chaîne d'intégrité intacte" $(contient "$P" 'intacte')

echo "-- Résilience (panne DGI simulée)"
CD=$(curl -s -b "$JA" "$B/admin/dgi.php" | jeton)
curl -s -o /dev/null -b "$JA" -c "$JA" -d "csrf=$CD&action=simulateur&latence=0&taux_echec=0&hors_ligne=1" "$B/admin/dgi.php"
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":1}],\"paiement\":{\"mode\":\"carte\"}}" "$B/caisse/api.php?action=vendre")
verifier "Panne : vente enregistrée mais non certifiée" $(contient "$R" '"statut_dgi":"echec"')
curl -s -o /dev/null -b "$JA" -c "$JA" -d "csrf=$CD&action=simulateur&latence=300&taux_echec=0" "$B/admin/dgi.php"
curl -s -o /dev/null -b "$JA" -c "$JA" -d "csrf=$CD&action=certifier_tout" "$B/admin/dgi.php"
P=$(curl -s -b "$JA" "$B/admin/ventes.php?dgi=nc"); verifier "Retour du service : plus aucune facture en attente" $(contient "$P" 'Aucune vente sur cette période')

rm -rf "$TMP"
echo "== Résultat : $OK réussi(s), $KO échec(s)"
[ "$KO" -eq 0 ]
