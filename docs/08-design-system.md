# 8. Design system et choix UX

Démarche « UI/UX Pro Max » : recherche d'un système adapté à un *point de vente alimentaire* (style **flat**, densité élevée, peu d'animation, grands éléments tactiles, fort contraste), puis adaptation au contexte (éclairage de magasin, écran tactile, douchette, heure de pointe).

## 8.1 Principes

1. **Vitesse d'abord** : le geste principal (scanner) ne demande aucun clic ; le curseur revient toujours dans le champ de scan, et toute frappe y est redirigée.
2. **Clavier et tactile à égalité** : chaque action a un bouton ≥ 44 px **et** un raccourci affiché (`F8`, `F9`…).
3. **Retour immédiat** : bip + bandeau vert + ligne surlignée à l'ajout ; buzzer + bandeau rouge en cas d'erreur ; total en très grand caractère.
4. **Jamais de perte** : ticket en cours sauvegardé localement ; vente enregistrée même si la DGI est indisponible.
5. **Le statut fiscal toujours visible** : pastille DGI dans la barre du haut, statut de chaque facture, mention de simulation sur le ticket.

## 8.2 Jetons (variables CSS — `assets/css/app.css`)

| Rôle | Variable | Valeur par défaut |
|---|---|---|
| Fond | `--c-bg` | `#f1f5f9` (ardoise 100) |
| Surface | `--c-surface` | `#ffffff` |
| Texte | `--c-ink` / `--c-ink-2` | `#0f172a` / `#334155` |
| Texte secondaire | `--c-muted` | `#64748b` (4,7:1 sur blanc) |
| Bordure | `--c-border` | `#e2e8f0` |
| **Marque** | `--c-brand` | `#047857` (émeraude 700, 5,5:1 avec du blanc) — **paramétrable** |
| Marque survol / encre / fond doux | `--c-brand-hover` / `--c-brand-ink` / `--c-brand-soft` | dérivées automatiquement |
| Danger / attention / info | `--c-danger` / `--c-warning` / `--c-info` | `#b91c1c` / `#b45309` / `#0369a1` |
| Panneaux sombres | `--c-dark` | `#0f172a` (barre de caisse, total, menu admin) |
| Focus | `--c-focus` | `#f59e0b` (anneau de 3 px, visible sur fond clair et sombre) |

**Couleur de marque paramétrable** : `theme_css()` (`includes/helpers.php`) lit `couleur_principale`, l'assombrit pas à pas jusqu'à un contraste ≥ 4,5:1 avec le blanc (WCAG AA), puis calcule les variantes survol, encre et fond doux. Elle est injectée après `app.css` dans toutes les pages.

Le **rouge** est réservé aux actions destructives et aux erreurs ; le **vert de marque** sert à l'action principale et à la validation.

## 8.3 Typographie et chiffres

- Polices système (`Segoe UI Variable`, `system-ui`…) : aucun téléchargement, rendu net sous Windows.
- `font-variant-numeric: tabular-nums` sur tous les montants (classe `.num`) : les colonnes de prix restent alignées.
- Total à payer : 2,6 rem en caisse, 3 rem dans la fenêtre de paiement ; monnaie rendue : 2,6 rem.

## 8.4 Composants

| Composant | Usage |
|---|---|
| `.kpi` | Indicateurs (tableau de bord, Ma journée, rapports) |
| `.carte`, `.carte-tete`, `.carte-corps` | Blocs de l'administration |
| `.pastille-ok/ko/attente/neutre` | Statuts (le texte accompagne toujours la couleur) |
| `.tag-taxe` | Lettre du groupe de taxe |
| `.scan-champ`, `.suggestions`, `.flash-scan` | Saisie de caisse |
| `.ligne`, `.qte` | Lignes du ticket (sélection, `+`/`−`) |
| `.total-box`, `.btn-encaisser`, `.actions-pos`, `.touche` | Colonne de paiement |
| `.mode`, `.billets`, `.rendu`, `.operateurs` | Fenêtre d'encaissement |
| `.pave`, `.caissier` | Connexion par PIN |
| `.histo`, `.barre` | Graphiques légers en CSS (avec tableau équivalent masqué pour les lecteurs d'écran) |

## 8.5 Accessibilité (WCAG 2.2 AA visée)

- Contrastes ≥ 4,5:1 (texte) ; focus visible sur tous les contrôles, y compris dans les fenêtres.
- Libellés explicites (`<label>`, `aria-label` sur les boutons à icône, icônes décoratives en `aria-hidden`).
- Zones `aria-live` : bandeau de scan, total, monnaie rendue, points du PIN.
- Combobox ARIA pour la recherche d'articles (`aria-expanded`, `aria-activedescendant`, `role="option"`).
- Lien d'évitement « Aller au contenu » dans l'administration.
- `prefers-reduced-motion` respecté (animations neutralisées).
- Le statut n'est jamais porté par la couleur seule (texte + icône).

## 8.6 Mises en page

- **Caisse** (≥ 1 100 px) : ticket à gauche, colonne de paiement de 400 px à droite. Tablette : colonne de 320 px, colonnes « # » et « prix unitaire » masquées. Mobile (< 760 px) : une seule colonne.
- **Administration** : menu latéral sombre de 248 px ; en dessous de 992 px, menu escamotable (bouton ☰).
- **Ticket** : 80 mm, police à chasse fixe, noir sur blanc (impression thermique), QR code de 30 mm.
