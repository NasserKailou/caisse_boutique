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
c=$(curl -s -o /dev/null -w '%{http_code}' "$B/admin/"); verifier "Administration protégée (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)

echo "-- Adresses sans .php"
c=$(curl -s -o /dev/null -w '%{http_code}' "$B/auth/login"); verifier "Adresse propre servie (auth/login → HTTP $c)" $([ "$c" = 200 ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$B/auth/login.php?mode=pin"); verifier "Ancien lien .php redirigé ($R)" $(contient "$R" "^302 .*/auth/login?mode=pin$")
R=$(curl -s -o /dev/null -w '%{redirect_url}' "$B/caisse/index.php"); verifier "…/index.php redirigé vers le dossier ($R)" $(contient "$R" "/caisse/$")
R=$(curl -s -o /dev/null -w '%{http_code}' "$B/caisse/api.php?action=journee"); verifier "API en .php non redirigée (HTTP $R)" $([ "$R" = 401 ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' -X POST "$B/auth/login.php"); verifier "Formulaire POST en .php non redirigé (HTTP $R)" $([ "$R" = 200 ] && echo 0 || echo 1)
for f in includes/helpers sql/schema config/database; do
    c=$(curl -s -o /dev/null -w '%{http_code}' "$B/$f"); verifier "$f (sans .php) toujours inaccessible (HTTP $c)" $([ "$c" = 403 ] && echo 0 || echo 1)
done
L=$(curl -s "$B/auth/login" | grep -c 'href="[^"]*\.php[?"]'); verifier "Aucun lien en .php dans la page de connexion ($L)" $([ "$L" = 0 ] && echo 0 || echo 1)

echo "-- Connexion vendeur par PIN"
PAGE=$(curl -s -c "$JV" -b "$JV" "$B/auth/login"); C=$(echo "$PAGE" | jeton)
UIDV=$(echo "$PAGE" | grep -o 'data-uid="[0-9]*"' | head -1 | grep -o '[0-9]*')
R=$(curl -s -c "$JV" -b "$JV" -d "csrf=$C&mode=pin&uid=$UIDV&pin=0000" "$B/auth/login")
verifier "PIN erroné refusé" $(contient "$R" "Code PIN incorrect")
C=$(curl -s -c "$JV" -b "$JV" "$B/auth/login" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JV" -b "$JV" -d "csrf=$C&mode=pin&uid=$UIDV&pin=1234" "$B/auth/login")
verifier "PIN 1234 accepté → caisse" $(contient "$R" "/caisse/$")
CS=$(curl -s -b "$JV" "$B/caisse/" | grep -o '"csrf":"[^"]*"' | sed 's/"csrf":"//;s/"//')
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/admin/parametres"); verifier "Vendeur redirigé hors de l'administration" $([ "$c" = 302 ] && echo 0 || echo 1)

echo "-- Scan"
R=$(json "$JV" "$B/caisse/api?action=scan&code=$(ean13 619000000001)"); verifier "EAN-13 reconnu (Riz parfumé)" $(contient "$R" '"ok":true')
ID1=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
R=$(json "$JV" "$B/caisse/api?action=scan&code=$(ean13 200010101250)"); verifier "Code balance : 1,250 kg de tomates" $(contient "$R" '"quantite":1.25')
ID2=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
R=$(json "$JV" "$B/caisse/api?action=scan&code=1234567890128"); verifier "Code inconnu signalé" $(contient "$R" 'Produit inconnu')
R=$(json "$JV" "$B/caisse/api?action=recherche&q=sucre"); verifier "Recherche par nom" $(contient "$R" 'Sucre')

echo "-- Vente"
R=$(curl -s -b "$JV" -H 'Content-Type: application/json' -d '{}' "$B/caisse/api?action=vendre"); verifier "Vente sans jeton CSRF refusée" $(contient "$R" '"ok":false')
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":1.5}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":99999}}" "$B/caisse/api?action=vendre")
verifier "Quantité décimale refusée pour un article à la pièce" $(contient "$R" "unité")
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":2}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":100}}" "$B/caisse/api?action=vendre")
verifier "Montant reçu insuffisant refusé" $(contient "$R" "insuffisant")
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":1}],\"paiement\":{\"mode\":\"mobile_money\"}}" "$B/caisse/api?action=vendre")
verifier "Mobile Money sans opérateur refusé" $(contient "$R" "opérateur")
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":2,\"prix\":1},{\"id\":$ID2,\"quantite\":1.25}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":10000}}" "$B/caisse/api?action=vendre")
verifier "Vente certifiée" $(contient "$R" '"statut_dgi":"certifiee"')
verifier "Prix envoyé par le navigateur ignoré (total 10 000)" $(contient "$R" '"total":10000')
VID=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
T=$(curl -s -b "$JV" "$B/caisse/ticket?id=$VID")
verifier "Ticket : bloc de certification" $(contient "$T" 'FACTURE CERTIFIÉE')
verifier "Ticket : QR code de vérification" $(contient "$T" 'verifier?c=SIM-')
CODE=$(echo "$T" | grep -o 'SIM-[A-Z0-9-]*' | head -1)
V=$(curl -s "$B/dgi_simulateur/verifier?c=$CODE"); verifier "Vérification publique : authentique" $(contient "$V" 'Facture authentique')
R=$(json "$JV" "$B/caisse/api?action=journee"); verifier "Ma journée" $(contient "$R" "\"id\":$VID")

echo "-- Administration"
C=$(curl -s -c "$JA" -b "$JA" "$B/auth/login" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JA" -b "$JA" -d "csrf=$C&mode=mdp&username=admin&password=Admin@2026" "$B/auth/login")
verifier "Connexion administrateur" $(contient "$R" "/admin/$")
for p in "" produits "produits?edit=0" categories stock etiquettes ventes "ventes?id=$VID" rapports utilisateurs dgi parametres journal partenaires files integrite; do
    U="$B/admin/$p"; p=${p:-index}
    H=$(curl -s -b "$JA" "$U"); L=$(echo "$H" | grep -c 'href="[^"]*\.php[?"#]'); [ "$L" = 0 ] || echo "     ($L lien(s) en .php dans admin/$p)"
    H=$(curl -s -b "$JA" -w '\n%{http_code}' "$U"); c=$(echo "$H" | tail -1)
    e=$(echo "$H" | grep -cE '<b>(Warning|Fatal error|Notice|Deprecated)</b>|Uncaught')
    [ "$L" = 0 ] || e=$((e+L))
    verifier "Page $p (HTTP $c, erreurs PHP : $e)" $([ "$c" = 200 ] && [ "$e" = 0 ] && echo 0 || echo 1)
done
CA=$(curl -s -b "$JA" "$B/admin/ventes?id=$VID" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JA" -c "$JA" -d "csrf=$CA&action=avoir&id=$VID&motif=Recette automatisée" "$B/admin/ventes")
AV=$(curl -s -b "$JA" "$R")
verifier "Avoir émis et certifié" $(echo "$AV" | grep -q 'Facture d&#039;avoir\|Facture d.avoir' && echo "$AV" | grep -q 'pastille-ok' && echo 0 || echo 1)
V=$(curl -s "$B/dgi_simulateur/verifier?c=$CODE"); verifier "Facture d'origine signalée « annulée par un avoir »" $(contient "$V" 'annulée par un avoir')

echo "-- Modules pharmacie, clinique et file d'attente (compte administrateur)"
for U in "caisse/?module=pharmacie" pharmacie/produits pharmacie/receptions pharmacie/peremptions pharmacie/fournisseurs \
         clinique/ clinique/patients clinique/consultations clinique/laboratoire clinique/soins clinique/rdv \
         clinique/actes clinique/personnel clinique/rapports file/guichet file/borne file/ecran \
         factures/ "factures/?type=FA" "factures/rapport?type_rapport=situation" "factures/rapport?type_rapport=journal" \
         "factures/rapport?type_rapport=avoirs" "factures/rapport?type_rapport=tva" "factures/rapport?type_rapport=nc"; do
    H=$(curl -s -b "$JA" -w '\n%{http_code}' "$B/$U"); c=$(echo "$H" | tail -1)
    e=$(echo "$H" | grep -cE '<b>(Warning|Fatal error|Notice|Deprecated|Parse error)</b>|Uncaught')
    verifier "Page $U (HTTP $c, erreurs PHP : $e)" $([ "$c" = 200 ] && [ "$e" = 0 ] && echo 0 || echo 1)
done
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/pharmacie/produits"); verifier "Caissier refusé au catalogue pharmacie (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/clinique/laboratoire"); verifier "Caissier refusé au laboratoire (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/clinique/actes"); verifier "Caissier refusé à la tarification des actes (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
P=$(curl -s -b "$JA" "$B/admin/integrite"); verifier "Chaîne d'intégrité intacte" $(contient "$P" 'intacte')

echo "-- Factures clients (module facturation)"
for U in facturation/ facturation/nouvelle facturation/clients facturation/articles; do
    H=$(curl -s -b "$JA" -w '\n%{http_code}' "$B/$U"); c=$(echo "$H" | tail -1)
    e=$(echo "$H" | grep -cE '<b>(Warning|Fatal error|Notice|Deprecated|Parse error)</b>|Uncaught')
    verifier "Page $U (HTTP $c, erreurs PHP : $e)" $([ "$c" = 200 ] && [ "$e" = 0 ] && echo 0 || echo 1)
done
CF=$(curl -s -b "$JA" "$B/facturation/nouvelle" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JA" -c "$JA" --data-urlencode "csrf=$CF" -d "type=FV&mode_prix=HT&isb=1&mode_paiement=virement" \
    --data-urlencode "objet=Recette HTTP" --data-urlencode "client[nom]=Recette HTTP SARL" --data-urlencode "client[nif]=4242/P" \
    --data-urlencode "lignes[0][designation]=Maintenance" -d "lignes[0][quantite]=2&lignes[0][prix]=10000&lignes[0][groupe]=B&lignes[0][ts]=0" \
    --data-urlencode "lignes[1][designation]=Débours timbre" -d "lignes[1][quantite]=1&lignes[1][prix]=1000&lignes[1][groupe]=K&lignes[1][ts]=0" "$B/facturation/nouvelle")
FID=$(echo "$R" | grep -o 'id=[0-9]*' | cut -d= -f2)
F=$(curl -s -b "$JA" "$B/facturation/facture?id=$FID")
verifier "Facture client créée et certifiée (id $FID)" $([ -n "$FID" ] && echo "$F" | grep -q 'Facture certifiée' && echo 0 || echo 1)
verifier "Précompte ISB 2 % affiché (400 FCFA)" $(echo "$F" | grep -q 'Précompte ISB (2 %)' && echo "$F" | grep -q '>400 FCFA<' && echo 0 || echo 1)
CW=$(echo "$F" | jeton)
curl -s -b "$JA" -o "$TMP/f.docx" -D "$TMP/h.txt" -d "csrf=$CW&id=$FID&qr=" "$B/facturation/word"
verifier "Export Word téléchargé (.docx)" $(grep -qi 'wordprocessingml' "$TMP/h.txt" && [ "$(head -c 2 "$TMP/f.docx")" = "PK" ] && echo 0 || echo 1)
R=$(curl -s -o /dev/null -w '%{http_code}' -b "$JA" -c "$JA" -d "csrf=$CW&id=$FID&action=annuler&motif_type=autre&motif=" "$B/facturation/facture")
F=$(curl -s -b "$JA" "$B/facturation/facture?id=$FID")
verifier "Annulation sans motif refusée" $(echo "$F" | grep -q 'Annulée par' && echo 1 || echo 0)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -b "$JA" -c "$JA" -d "csrf=$CW&id=$FID&action=annuler" --data-urlencode "motif_type=Erreur de saisie" --data-urlencode "motif=recette HTTP" "$B/facturation/facture")
AV=$(curl -s -b "$JA" "$R")
verifier "Annulation motivée : avoir FA certifié" $(echo "$AV" | grep -q "FACTURE D'AVOIR\|FACTURE D&#039;AVOIR" && echo "$AV" | grep -q 'Facture certifiée' && echo 0 || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JV" "$B/facturation/nouvelle"); verifier "Factures clients refusées au caissier (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)
JK="$TMP/k.txt"; C=$(curl -s -c "$JK" -b "$JK" "$B/auth/login" | jeton)
R=$(curl -s -o /dev/null -w '%{redirect_url}' -c "$JK" -b "$JK" -d "csrf=$C&mode=mdp&username=kobi&password=Kobi@2026" "$B/auth/login")
verifier "Connexion superadmin (kobi)" $(contient "$R" "/admin/$")
P=$(curl -s -b "$JK" "$B/admin/parametres"); verifier "Superadmin : choix des modules et identité de l'éditeur" $(contient "$P" 'name="modules\[\]"')
P=$(curl -s -b "$JA" "$B/admin/parametres"); verifier "Administrateur : modules verrouillés (réglés par l'éditeur)" $(contient "$P" "Réglé par l'éditeur")

echo "-- Sécurité renforcée : fichiers internes, en-têtes, module non activé"
for f in .git/config .gitignore .htaccess README.md docs/README.md tests/recette_http.sh tests/recette_modules outils/pilote_mcf_simule \
         source_dgi/outils/generer_dossier_dgi dgi_simulateur/Simulateur dgi_simulateur/McfSimulateur.php; do
    c=$(curl -s -o /dev/null -w '%{http_code}' "$B/$f"); verifier "$f non servi (HTTP $c)" $([ "$c" = 403 ] && echo 0 || echo 1)
done
c=$(curl -s -o /dev/null -w '%{http_code}' "$B/dgi_simulateur/verifier"); verifier "Vérification publique d'une facture toujours servie (HTTP $c)" $([ "$c" = 200 ] && echo 0 || echo 1)
H=$(curl -s -D - -o /dev/null -b "$JA" "$B/admin/")
verifier "En-tête Content-Security-Policy présent" $(contient "$H" "Content-Security-Policy: default-src 'self'")
verifier "En-tête X-Powered-By masqué" $(echo "$H" | grep -qi '^X-Powered-By' && echo 1 || echo 0)
CK=$(curl -s -b "$JK" "$B/admin/parametres" | jeton)
curl -s -o /dev/null -b "$JK" -c "$JK" --data-urlencode "csrf=$CK" -d "section=modules&modules[]=alimentation&modules[]=pharmacie&modules[]=clinique" \
     --data-urlencode "editeur_contact=Assistance recette" --data-urlencode "module_inactif_message=Module sur abonnement (recette)" "$B/admin/parametres"
H=$(curl -s -b "$JA" -w '\n%{http_code}' "$B/facturation/nouvelle")
verifier "Module désactivé : page dédiée (HTTP $(echo "$H" | tail -1))" $(echo "$H" | tail -1 | grep -q 403 && contient "$H" 'Module « Factures clients » non activé')
verifier "Page dédiée : message et contact de l'éditeur" $(echo "$H" | grep -q 'Module sur abonnement (recette)' && echo "$H" | grep -q 'Assistance recette' && echo 0 || echo 1)
H=$(curl -s -b "$JK" "$B/facturation/"); verifier "Superadmin : bouton « Activer ce module »" $(contient "$H" 'Activer ce module')
R=$(curl -s -b "$JA" -H 'Accept: application/json' "$B/facturation/"); verifier "Module désactivé : réponse JSON 403 explicite" $(contient "$R" "n'est pas activé")
curl -s -o /dev/null -b "$JK" -c "$JK" --data-urlencode "csrf=$CK" -d "section=modules&modules[]=alimentation&modules[]=pharmacie&modules[]=clinique&modules[]=facturation&editeur_contact=&module_inactif_message=" "$B/admin/parametres"
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JA" "$B/facturation/nouvelle"); verifier "Module réactivé : page de nouveau servie (HTTP $c)" $([ "$c" = 200 ] && echo 0 || echo 1)

echo "-- Pharmacie : vendeur → caisse → reçu, puis annulation par avoir"
JB="$TMP/b.txt"; JS="$TMP/s.txt"
connecter() { local C; C=$(curl -s -c "$1" -b "$1" "$B/auth/login" | jeton)
    curl -s -o /dev/null -c "$1" -b "$1" -d "csrf=$C&mode=mdp&username=$2&password=Caisse@2026" "$B/auth/login"
    curl -s -b "$1" "$B/caisse/?module=pharmacie" | grep -o '"csrf":"[^"]*"' | sed 's/"csrf":"//;s/"//'; }
papi() { curl -s -b "$1" -H 'Content-Type: application/json' -H 'Accept: application/json' -H "X-CSRF-Token: $2" ${4:+-d "$4"} "$B/caisse/api?module=pharmacie&action=$3"; }
CB=$(connecter "$JB" boubacar); CSA=$(connecter "$JS" salamatou)
PO=$(json "$JB" "$B/caisse/api?module=pharmacie&action=recherche&q=tramadol" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
R=$(papi "$JB" "$CB" vendre "{\"panier\":[{\"id\":$PO,\"quantite\":1}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":99999}}")
verifier "Vendeur : encaissement direct refusé" $(contient "$R" '"ok":false')
R=$(papi "$JB" "$CB" attente_mettre "{\"destination\":\"caisse\",\"contenu\":{\"lignes\":[{\"id\":$PO,\"quantite\":1}],\"pharma\":{}}}")
verifier "Vendeur : panier envoyé à la caisse avec un n° de bon" $(contient "$R" '"numero":[0-9]')
PID=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JB" "$B/caisse/bon?id=$PID&module=pharmacie"); verifier "Bon à présenter à la caisse imprimable (HTTP $c)" $([ "$c" = 200 ] && echo 0 || echo 1)
R=$(papi "$JS" "$CSA" caisse_liste); verifier "Caissier : le panier apparaît « à encaisser »" $(contient "$R" "\"id\":$PID")
R=$(papi "$JS" "$CSA" attente_reprendre "{\"id\":$PID}"); verifier "Caissier : panier pris en charge" $(contient "$R" '"ok":true')
R=$(papi "$JS" "$CSA" vendre "{\"panier\":[{\"id\":$PO,\"quantite\":1}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":99999},\"panier_id\":$PID}")
verifier "Caissier : vente certifiée sans ordonnance (non bloquant)" $(contient "$R" '"statut_dgi":"certifiee"')
PV=$(echo "$R" | grep -o '"id":[0-9]*' | head -1 | cut -d: -f2)
R=$(papi "$JS" "$CSA" vendre "{\"panier\":[{\"id\":$PO,\"quantite\":1}],\"paiement\":{\"mode\":\"especes\",\"montant_recu\":99999},\"panier_id\":$PID}")
verifier "Panier déjà encaissé : second encaissement refusé" $(contient "$R" 'déjà été encaissé')
T=$(curl -s -b "$JS" "$B/caisse/ticket?id=$PV"); verifier "Reçu : client par défaut « Client 1 »" $(contient "$T" 'Client 1')
verifier "Reçu : vendeur indiqué" $(contient "$T" 'Boubacar')
R=$(papi "$JB" "$CB" annuler "{\"id\":$PV,\"motif\":\"Erreur\"}"); verifier "Vendeur : annulation refusée" $(contient "$R" '"ok":false')
R=$(papi "$JS" "$CSA" annuler "{\"id\":$PV,\"motif\":\"\"}"); verifier "Annulation sans motif refusée" $(contient "$R" '"ok":false')
R=$(papi "$JS" "$CSA" annuler "{\"id\":$PV,\"motif\":\"Erreur de saisie\"}"); verifier "Caissier : facture annulée, avoir émis" $(contient "$R" 'FA-')
R=$(papi "$JS" "$CSA" annuler "{\"id\":$PV,\"motif\":\"Erreur de saisie\"}"); verifier "Facture déjà annulée : second avoir refusé" $(contient "$R" '"ok":false')
H=$(curl -s -b "$JS" -w '\n%{http_code}' "$B/factures/?etat=annulees"); verifier "Factures & situation (caissier) : facture annulée listée" $(echo "$H" | tail -1 | grep -q 200 && contient "$H" "$(echo "$T" | grep -o 'FV-[0-9]*-[0-9]*' | head -1)" || echo 1)
c=$(curl -s -o /dev/null -w '%{http_code}' -b "$JB" "$B/factures/"); verifier "Factures & situation refusée au vendeur (HTTP $c)" $([ "$c" = 302 ] && echo 0 || echo 1)

echo "-- Résilience (panne DGI simulée)"
CD=$(curl -s -b "$JA" "$B/admin/dgi" | jeton)
curl -s -o /dev/null -b "$JA" -c "$JA" -d "csrf=$CD&action=simulateur&latence=0&taux_echec=0&hors_ligne=1" "$B/admin/dgi"
R=$(poster "$JV" "$CS" "{\"panier\":[{\"id\":$ID1,\"quantite\":1}],\"paiement\":{\"mode\":\"carte\"}}" "$B/caisse/api?action=vendre")
verifier "Panne : vente enregistrée mais non certifiée" $(contient "$R" '"statut_dgi":"echec"')
curl -s -o /dev/null -b "$JA" -c "$JA" -d "csrf=$CD&action=simulateur&latence=300&taux_echec=0" "$B/admin/dgi"
curl -s -o /dev/null -b "$JA" -c "$JA" -d "csrf=$CD&action=certifier_tout" "$B/admin/dgi"
P=$(curl -s -b "$JA" "$B/admin/ventes?dgi=nc"); verifier "Retour du service : plus aucune facture en attente" $(contient "$P" 'Aucune vente sur cette période')

rm -rf "$TMP"
echo "== Résultat : $OK réussi(s), $KO échec(s)"
[ "$KO" -eq 0 ]
