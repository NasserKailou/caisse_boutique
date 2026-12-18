-- =====================================================================
--  Caisse certifiée multi-activités — schéma MySQL / MariaDB
--  Modules : Alimentation · Pharmacie · Clinique / cabinet médical
--  Toutes les factures (FV / FA) passent par UNE numérotation et UN moteur
--  de certification (MCF physique ou API e-MCF de la DGI).
--  Base : caisse_alimentation (configurable)   ·   Encodage : utf8mb4
--  Exécuté par : php install/install.php
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
--  Utilisateurs et rôles
--    superadmin  : compte de l'éditeur (Kobi MultiServices) : tout ce que fait l'admin + modules actifs,
--                  identité du client (nom, NIF, logo, en-têtes), taxes, remise à zéro
--    admin       : paramétrage courant, tous les modules, factures clients
--    vendeur     : caisse (alimentation, encaissement pharmacie / clinique)
--    pharmacien  : comptoir pharmacie, catalogue, lots, réceptions
--    accueil     : patients, consultations (création + encaissement), RDV, file
--    medecin     : consultations (volet médical), ordonnances, dossier patient
--    infirmier   : soins, constantes, dossier patient
--    laborantin  : examens et saisie des résultats
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS utilisateurs;
CREATE TABLE utilisateurs (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    nom                 VARCHAR(100) NOT NULL,
    prenom              VARCHAR(100) NOT NULL,
    username            VARCHAR(50)  NOT NULL UNIQUE,
    password            VARCHAR(255) NOT NULL,              -- bcrypt
    pin                 VARCHAR(255) NULL,                  -- bcrypt du code PIN (connexion rapide)
    role                ENUM('superadmin','admin','caissier','vendeur','pharmacien','accueil','medecin','infirmier','laborantin') NOT NULL DEFAULT 'caissier',
    guichet             VARCHAR(30) NULL,                   -- guichet par défaut (file d'attente)
    actif               TINYINT(1) NOT NULL DEFAULT 1,
    derniere_connexion  DATETIME NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS connexions_echouees;
CREATE TABLE connexions_echouees (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    identifiant VARCHAR(50) NOT NULL,
    ip          VARCHAR(45) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ip_date (ip, created_at),
    KEY idx_identifiant_date (identifiant, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS parametres;
CREATE TABLE parametres (
    cle         VARCHAR(60) PRIMARY KEY,
    valeur      TEXT NULL,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Séquences : factures (FV-AAAA / FA-AAAA), consultations, patients, réceptions…
DROP TABLE IF EXISTS sequences;
CREATE TABLE sequences (
    nom     VARCHAR(30) PRIMARY KEY,
    valeur  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Catalogue (alimentation + pharmacie)
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS groupes_taxe;
CREATE TABLE groupes_taxe (
    code     CHAR(1) PRIMARY KEY,
    libelle  VARCHAR(80) NOT NULL,
    taux     DECIMAL(5,2) NOT NULL DEFAULT 0,
    actif    TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS categories;
CREATE TABLE categories (
    id       INT AUTO_INCREMENT PRIMARY KEY,
    module   ENUM('alimentation','pharmacie') NOT NULL DEFAULT 'alimentation',
    nom      VARCHAR(80) NOT NULL,
    couleur  VARCHAR(7)  NOT NULL DEFAULT '#059669',
    actif    TINYINT(1)  NOT NULL DEFAULT 1,
    UNIQUE KEY uq_cat (module, nom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS produits;
CREATE TABLE produits (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    module              ENUM('alimentation','pharmacie') NOT NULL DEFAULT 'alimentation',
    code_barre          VARCHAR(32)  NULL UNIQUE,
    code_plu            VARCHAR(5)   NULL UNIQUE,
    nom                 VARCHAR(150) NOT NULL,
    categorie_id        INT NULL,
    groupe_taxe         CHAR(1) NOT NULL DEFAULT 'B',
    prix_achat          DECIMAL(12,2) NOT NULL DEFAULT 0,
    prix_vente          DECIMAL(12,2) NOT NULL,              -- TTC
    unite               ENUM('piece','kg','litre') NOT NULL DEFAULT 'piece',
    vendu_au_poids      TINYINT(1) NOT NULL DEFAULT 0,
    stock               DECIMAL(12,3) NOT NULL DEFAULT 0,    -- pharmacie : somme des lots
    stock_alerte        DECIMAL(12,3) NOT NULL DEFAULT 5,
    touche_rapide       TINYINT(1) NOT NULL DEFAULT 0,
    -- Pharmacie
    dci                 VARCHAR(150) NULL,                   -- dénomination commune internationale
    forme               VARCHAR(60)  NULL,                   -- comprimé, sirop, injectable…
    dosage              VARCHAR(60)  NULL,
    conditionnement     VARCHAR(60)  NULL,                   -- boîte de 20, flacon 100 ml…
    laboratoire         VARCHAR(100) NULL,
    liste               ENUM('libre','liste_I','liste_II','stupefiant') NOT NULL DEFAULT 'libre',
    ordonnance_requise  TINYINT(1) NOT NULL DEFAULT 0,
    gere_par_lot        TINYINT(1) NOT NULL DEFAULT 0,
    actif               TINYINT(1) NOT NULL DEFAULT 1,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_nom (nom),
    KEY idx_module (module, actif),
    KEY idx_dci (dci),
    CONSTRAINT fk_prod_cat FOREIGN KEY (categorie_id) REFERENCES categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_prod_taxe FOREIGN KEY (groupe_taxe) REFERENCES groupes_taxe(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS fournisseurs;
CREATE TABLE fournisseurs (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    nom         VARCHAR(150) NOT NULL,
    telephone   VARCHAR(30)  NULL,
    adresse     VARCHAR(255) NULL,
    nif         VARCHAR(30)  NULL,
    actif       TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Réception fournisseur (bon d'entrée en stock)
DROP TABLE IF EXISTS receptions;
CREATE TABLE receptions (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    numero          VARCHAR(30) NOT NULL UNIQUE,              -- BR-2026-000001
    fournisseur_id  INT NULL,
    reference_bl    VARCHAR(60) NULL,                         -- n° du bon de livraison / facture fournisseur
    montant         DECIMAL(14,2) NOT NULL DEFAULT 0,
    observation     VARCHAR(255) NULL,
    utilisateur_id  INT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rec_four FOREIGN KEY (fournisseur_id) REFERENCES fournisseurs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Lots (pharmacie) : sortie FEFO (premier périmé, premier sorti)
DROP TABLE IF EXISTS lots;
CREATE TABLE lots (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    produit_id       INT NOT NULL,
    numero_lot       VARCHAR(50) NOT NULL,
    date_peremption  DATE NOT NULL,
    quantite         DECIMAL(12,3) NOT NULL DEFAULT 0,       -- restant
    quantite_initiale DECIMAL(12,3) NOT NULL DEFAULT 0,
    prix_achat       DECIMAL(12,2) NOT NULL DEFAULT 0,
    reception_id     INT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_fefo (produit_id, date_peremption),
    CONSTRAINT fk_lot_prod FOREIGN KEY (produit_id) REFERENCES produits(id) ON DELETE CASCADE,
    CONSTRAINT fk_lot_rec FOREIGN KEY (reception_id) REFERENCES receptions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mouvements_stock;
CREATE TABLE mouvements_stock (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    produit_id      INT NOT NULL,
    lot_id          INT NULL,
    type            ENUM('entree','vente','retour','ajustement','inventaire','perime') NOT NULL,
    quantite        DECIMAL(12,3) NOT NULL,
    stock_apres     DECIMAL(12,3) NOT NULL,
    reference       VARCHAR(40) NULL,
    commentaire     VARCHAR(255) NULL,
    utilisateur_id  INT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prod_date (produit_id, created_at),
    CONSTRAINT fk_mvt_prod FOREIGN KEY (produit_id) REFERENCES produits(id) ON DELETE CASCADE,
    CONSTRAINT fk_mvt_lot FOREIGN KEY (lot_id) REFERENCES lots(id) ON DELETE SET NULL,
    CONSTRAINT fk_mvt_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Tiers payants, patients, personnel soignant
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS partenaires;
CREATE TABLE partenaires (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    nom               VARCHAR(150) NOT NULL UNIQUE,
    type              ENUM('assurance','mutuelle','entreprise','etat','ong') NOT NULL DEFAULT 'assurance',
    taux_couverture   DECIMAL(5,2) NOT NULL DEFAULT 80,       -- % pris en charge par défaut
    telephone         VARCHAR(30)  NULL,
    adresse           VARCHAR(255) NULL,
    nif               VARCHAR(30)  NULL,
    actif             TINYINT(1) NOT NULL DEFAULT 1,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS patients;
CREATE TABLE patients (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    numero              VARCHAR(20) NOT NULL UNIQUE,          -- n° de dossier P-000001
    nom                 VARCHAR(100) NOT NULL,
    prenom              VARCHAR(100) NULL,
    sexe                ENUM('F','M') NULL,
    date_naissance      DATE NULL,
    age_declare         SMALLINT NULL,                        -- si la date de naissance est inconnue
    annee_age           SMALLINT NULL,                        -- année de déclaration de l'âge
    telephone           VARCHAR(30) NULL,
    adresse             VARCHAR(255) NULL,
    nif                 VARCHAR(30) NULL,
    situation           ENUM('celibataire','marie','divorce','veuf') NULL,
    groupe_sanguin      VARCHAR(4) NULL,
    allergies           VARCHAR(255) NULL,
    poids               DECIMAL(5,1) NULL,
    partenaire_id       INT NULL,                             -- assureur habituel
    numero_assure       VARCHAR(50) NULL,
    structure           VARCHAR(120) NULL,                    -- employeur de l'assuré
    taux_couverture     DECIMAL(5,2) NULL,                    -- taux propre (sinon celui de l'assureur)
    personne_contact    VARCHAR(150) NULL,
    actif               TINYINT(1) NOT NULL DEFAULT 1,
    created_by          INT NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_nom (nom, prenom),
    KEY idx_tel (telephone),
    CONSTRAINT fk_pat_part FOREIGN KEY (partenaire_id) REFERENCES partenaires(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Informations médicales complémentaires (antécédents, allergies, constantes, notes)
DROP TABLE IF EXISTS patient_infos;
CREATE TABLE patient_infos (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    patient_id  INT NOT NULL,
    type        ENUM('antecedent','allergie','constante','note') NOT NULL DEFAULT 'note',
    libelle     VARCHAR(150) NOT NULL,
    valeur      VARCHAR(500) NULL,
    created_by  INT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_patient (patient_id),
    CONSTRAINT fk_pinfo_pat FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS personnel;
CREATE TABLE personnel (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    nom             VARCHAR(100) NOT NULL,
    prenom          VARCHAR(100) NULL,
    fonction        ENUM('medecin','infirmier','sage_femme','laborantin','pharmacien','administratif','autre') NOT NULL DEFAULT 'medecin',
    specialite      VARCHAR(100) NULL,
    telephone       VARCHAR(30) NULL,
    adresse         VARCHAR(255) NULL,
    utilisateur_id  INT NULL,                                 -- compte de connexion lié
    actif           TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_pers_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Clinique : catalogue des actes, consultations, prestations
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS actes;
CREATE TABLE actes (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    type          ENUM('consultation','examen','soin') NOT NULL,
    code          VARCHAR(20)  NULL UNIQUE,
    libelle       VARCHAR(150) NOT NULL,
    categorie     VARCHAR(60)  NULL,                          -- Laboratoire, Imagerie, Pansement…
    prix          DECIMAL(12,2) NOT NULL,                     -- tarif normal (patient non assuré)
    prix_assure   DECIMAL(12,2) NOT NULL,                     -- tarif conventionné (tiers payant)
    groupe_taxe   CHAR(1) NOT NULL DEFAULT 'A',
    actif         TINYINT(1) NOT NULL DEFAULT 1,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_type (type, actif),
    CONSTRAINT fk_acte_taxe FOREIGN KEY (groupe_taxe) REFERENCES groupes_taxe(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS consultations;
CREATE TABLE consultations (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    numero            VARCHAR(30) NOT NULL UNIQUE,            -- C-2026-000001
    patient_id        INT NOT NULL,
    acte_id           INT NOT NULL,                           -- type de consultation
    medecin_id        INT NULL,                               -- personnel
    partenaire_id     INT NULL,
    taux_couverture   DECIMAL(5,2) NOT NULL DEFAULT 0,        -- % pris en charge
    numero_assure     VARCHAR(50) NULL,
    structure         VARCHAR(120) NULL,
    motif             VARCHAR(255) NULL,
    -- constantes
    tension           VARCHAR(15) NULL,
    temperature       DECIMAL(4,1) NULL,
    poids             DECIMAL(5,1) NULL,
    taille            SMALLINT NULL,
    pouls             SMALLINT NULL,
    spo2              SMALLINT NULL,
    -- volet médical
    observation       TEXT NULL,
    diagnostic        VARCHAR(255) NULL,
    conclusion        TEXT NULL,
    date_rdv          DATE NULL,                              -- prochain rendez-vous
    statut            ENUM('attente','en_cours','terminee','annulee') NOT NULL DEFAULT 'attente',
    motif_annulation  VARCHAR(255) NULL,
    ticket_id         INT NULL,                               -- ticket de file d'attente
    created_by        INT NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_date (created_at),
    KEY idx_patient (patient_id),
    KEY idx_medecin (medecin_id, statut),
    CONSTRAINT fk_cons_pat FOREIGN KEY (patient_id) REFERENCES patients(id),
    CONSTRAINT fk_cons_acte FOREIGN KEY (acte_id) REFERENCES actes(id),
    CONSTRAINT fk_cons_med FOREIGN KEY (medecin_id) REFERENCES personnel(id) ON DELETE SET NULL,
    CONSTRAINT fk_cons_part FOREIGN KEY (partenaire_id) REFERENCES partenaires(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Prestations d'une consultation (la consultation elle-même, examens, soins).
-- Chacune n'est facturée qu'une fois (vente_id) et annulée qu'une fois (avoir_id).
DROP TABLE IF EXISTS prestations;
CREATE TABLE prestations (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    consultation_id   INT NOT NULL,
    acte_id           INT NULL,
    type              ENUM('consultation','examen','soin') NOT NULL,
    libelle           VARCHAR(150) NOT NULL,
    quantite          INT NOT NULL DEFAULT 1,
    prix_unitaire     DECIMAL(12,2) NOT NULL,                 -- tarif appliqué (normal ou conventionné)
    remise            DECIMAL(12,2) NOT NULL DEFAULT 0,
    montant           DECIMAL(12,2) NOT NULL,                 -- prix × qté − remise
    groupe_taxe       CHAR(1) NOT NULL DEFAULT 'A',
    statut            ENUM('a_facturer','facturee','annulee') NOT NULL DEFAULT 'a_facturer',
    vente_id          INT NULL,                               -- FV qui l'a facturée
    avoir_id          INT NULL,                               -- FA qui l'a annulée
    -- réalisation / résultat
    realise           TINYINT(1) NOT NULL DEFAULT 0,
    realise_par       INT NULL,
    realise_at        DATETIME NULL,
    resultat          TEXT NULL,
    observation       VARCHAR(500) NULL,
    created_by        INT NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_cons (consultation_id, type),
    KEY idx_statut (statut),
    CONSTRAINT fk_prest_cons FOREIGN KEY (consultation_id) REFERENCES consultations(id) ON DELETE CASCADE,
    CONSTRAINT fk_prest_acte FOREIGN KEY (acte_id) REFERENCES actes(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ordonnances;
CREATE TABLE ordonnances (
    id                INT AUTO_INCREMENT PRIMARY KEY,
    numero            VARCHAR(30) NOT NULL UNIQUE,            -- OR-2026-000001
    consultation_id   INT NULL,
    patient_id        INT NOT NULL,
    medecin_id        INT NULL,
    notes             VARCHAR(500) NULL,
    statut            ENUM('emise','partielle','dispensee') NOT NULL DEFAULT 'emise',
    vente_id          INT NULL,                               -- dispensation en pharmacie
    created_by        INT NULL,
    created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_patient (patient_id),
    CONSTRAINT fk_ord_cons FOREIGN KEY (consultation_id) REFERENCES consultations(id) ON DELETE SET NULL,
    CONSTRAINT fk_ord_pat FOREIGN KEY (patient_id) REFERENCES patients(id),
    CONSTRAINT fk_ord_med FOREIGN KEY (medecin_id) REFERENCES personnel(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ordonnance_lignes;
CREATE TABLE ordonnance_lignes (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    ordonnance_id    INT NOT NULL,
    produit_id       INT NULL,                                -- médicament du catalogue pharmacie
    medicament       VARCHAR(200) NOT NULL,
    posologie        VARCHAR(200) NULL,
    duree            VARCHAR(60)  NULL,
    quantite         INT NOT NULL DEFAULT 1,                  -- boîtes / unités à délivrer
    quantite_delivree INT NOT NULL DEFAULT 0,
    CONSTRAINT fk_ordl_ord FOREIGN KEY (ordonnance_id) REFERENCES ordonnances(id) ON DELETE CASCADE,
    CONSTRAINT fk_ordl_prod FOREIGN KEY (produit_id) REFERENCES produits(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS rendez_vous;
CREATE TABLE rendez_vous (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    patient_id    INT NULL,
    nom           VARCHAR(150) NOT NULL,
    telephone     VARCHAR(30)  NULL,
    medecin_id    INT NULL,
    date_rdv      DATETIME NOT NULL,
    motif         VARCHAR(255) NULL,
    statut        ENUM('prevu','honore','annule','absent') NOT NULL DEFAULT 'prevu',
    consultation_id INT NULL,                                -- consultation d'origine
    created_by    INT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_date (date_rdv),
    CONSTRAINT fk_rdv_pat FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE SET NULL,
    CONSTRAINT fk_rdv_med FOREIGN KEY (medecin_id) REFERENCES personnel(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Files d'attente (pharmacie, accueil clinique, laboratoire, caisse…)
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS files_services;
CREATE TABLE files_services (
    id        INT AUTO_INCREMENT PRIMARY KEY,
    module    ENUM('pharmacie','clinique','alimentation') NOT NULL,
    nom       VARCHAR(80) NOT NULL,
    prefixe   VARCHAR(3)  NOT NULL UNIQUE,                    -- lettre du ticket : P, C, L, K…
    couleur   VARCHAR(7)  NOT NULL DEFAULT '#047857',
    ordre     SMALLINT NOT NULL DEFAULT 0,
    actif     TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS files_tickets;
CREATE TABLE files_tickets (
    id            INT AUTO_INCREMENT PRIMARY KEY,
    service_id    INT NOT NULL,
    jour          DATE NOT NULL,
    numero        INT NOT NULL,
    code          VARCHAR(10) NOT NULL,                       -- P-012
    priorite      TINYINT(1) NOT NULL DEFAULT 0,              -- urgence, femme enceinte, personne âgée
    nom           VARCHAR(150) NULL,
    patient_id    INT NULL,
    statut        ENUM('attente','appele','termine','absent','annule') NOT NULL DEFAULT 'attente',
    guichet       VARCHAR(30) NULL,
    agent_id      INT NULL,
    nb_appels     TINYINT NOT NULL DEFAULT 0,
    vente_id      INT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    appele_at     DATETIME NULL,
    termine_at    DATETIME NULL,
    UNIQUE KEY uq_ticket (service_id, jour, numero),
    KEY idx_file (service_id, jour, statut),
    CONSTRAINT fk_tk_srv FOREIGN KEY (service_id) REFERENCES files_services(id) ON DELETE CASCADE,
    CONSTRAINT fk_tk_pat FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Paniers préparés au comptoir et mis en attente (pharmacien → caisse)
DROP TABLE IF EXISTS paniers_attente;
CREATE TABLE paniers_attente (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    module      ENUM('alimentation','pharmacie') NOT NULL,
    libelle     VARCHAR(150) NOT NULL,
    contenu     MEDIUMTEXT NOT NULL,                          -- JSON : lignes + infos patient / assurance
    destination ENUM('attente','caisse') NOT NULL DEFAULT 'attente', -- attente = mis de côté ; caisse = envoyé par un vendeur à la caisse
    numero      SMALLINT NULL,                                -- n° du bon du jour (paniers envoyés à la caisse)
    client      VARCHAR(150) NULL,
    total       DECIMAL(12,2) NULL,                           -- aperçu calculé à l'envoi (la caisse recalcule)
    ticket_id   INT NULL,
    cree_par    INT NULL,
    statut      ENUM('attente','encours','repris','abandonne') NOT NULL DEFAULT 'attente',
    repris_par  INT NULL,                                     -- caissier qui encaisse
    vente_id    INT NULL,                                     -- facture émise
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_statut (module, statut),
    KEY idx_dest (destination, statut, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Factures (FV = facture de vente, FA = facture d'avoir) — TOUS modules
--  Une facture n'est jamais supprimée ni modifiée après émission : on
--  l'annule (en tout ou partie) par un avoir certifié. Chaque facture est
--  chaînée à la précédente par une empreinte SHA-256 (inaltérabilité).
-- ---------------------------------------------------------------------
-- ---------------------------------------------------------------------
--  Factures clients (module « facturation ») : clients et articles / services
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS clients;
CREATE TABLE clients (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    nom         VARCHAR(150) NOT NULL,                      -- raison sociale ou nom
    contact     VARCHAR(100) NULL,                          -- personne à contacter
    nif         VARCHAR(30)  NULL,
    rccm        VARCHAR(50)  NULL,
    telephone   VARCHAR(30)  NULL,
    email       VARCHAR(100) NULL,
    adresse     VARCHAR(255) NULL,
    actif       TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_nom (nom)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS articles;
CREATE TABLE articles (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    reference   VARCHAR(40)  NULL UNIQUE,
    designation VARCHAR(150) NOT NULL,
    unite       VARCHAR(20)  NOT NULL DEFAULT 'unité',      -- unité, heure, jour, forfait, m², kg…
    prix_ht     DECIMAL(12,2) NOT NULL DEFAULT 0,           -- prix unitaire hors taxe
    groupe_taxe CHAR(1) NOT NULL DEFAULT 'B',
    taxe_specifique DECIMAL(12,2) NOT NULL DEFAULT 0,       -- taxe spécifique par unité (hors TVA)
    actif       TINYINT(1) NOT NULL DEFAULT 1,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_designation (designation),
    CONSTRAINT fk_article_taxe FOREIGN KEY (groupe_taxe) REFERENCES groupes_taxe(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS ventes;
CREATE TABLE ventes (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    numero              VARCHAR(30) NOT NULL UNIQUE,
    -- FV vente, FT acompte, FA avoir ; EV / ET / EA : mêmes documents à l'exportation
    type                ENUM('FV','FT','FA','EV','ET','EA') NOT NULL DEFAULT 'FV',
    mode_prix           ENUM('TTC','HT') NOT NULL DEFAULT 'TTC',  -- prix saisis TTC (caisse) ou HT (factures clients)
    module              ENUM('alimentation','pharmacie','clinique','facturation') NOT NULL DEFAULT 'alimentation',
    source              VARCHAR(20) NOT NULL DEFAULT 'caisse',   -- caisse, comptoir, consultation, examens, soins
    source_id           INT NULL,                                -- consultation_id…
    vente_origine_id    INT NULL,                                -- FA : facture annulée
    vendeur_id          INT NOT NULL,                            -- caissier qui a encaissé / émis
    prepare_par         INT NULL,                                -- vendeur qui a préparé le panier (vente envoyée à la caisse)
    client_nom          VARCHAR(150) NULL,
    client_nif          VARCHAR(30)  NULL,
    client_tel          VARCHAR(30)  NULL,
    client_id           INT NULL,                                -- factures clients
    client_adresse      VARCHAR(255) NULL,
    objet               VARCHAR(255) NULL,                       -- factures clients : objet de la facture
    echeance            DATE NULL,                               -- factures clients : date limite de paiement
    notes               VARCHAR(1000) NULL,                      -- factures clients : conditions, mentions
    patient_id          INT NULL,
    partenaire_id       INT NULL,
    taux_couverture     DECIMAL(5,2) NOT NULL DEFAULT 0,
    part_assureur       DECIMAL(12,2) NOT NULL DEFAULT 0,        -- tiers payant
    part_patient        DECIMAL(12,2) NOT NULL DEFAULT 0,        -- encaissé
    prescripteur        VARCHAR(150) NULL,                       -- pharmacie
    ordonnance_ref      VARCHAR(60)  NULL,
    total_ht            DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_tva           DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_ttc           DECIMAL(12,2) NOT NULL DEFAULT 0,        -- TVA et taxe spécifique comprises
    total_ts            DECIMAL(12,2) NOT NULL DEFAULT 0,        -- taxe spécifique
    isb_taux            DECIMAL(5,2)  NOT NULL DEFAULT 0,        -- précompte ISB (2 % client avec NIF, 5 % sans)
    isb_montant         DECIMAL(12,2) NOT NULL DEFAULT 0,        -- net à payer = total TTC + précompte ISB
    mode_paiement       ENUM('especes','mobile_money','carte','cheque','virement','credit','tiers_payant') NOT NULL DEFAULT 'especes',
    operateur_paiement  VARCHAR(40) NULL,
    reference_paiement  VARCHAR(60) NULL,
    montant_recu        DECIMAL(12,2) NOT NULL DEFAULT 0,
    monnaie_rendue      DECIMAL(12,2) NOT NULL DEFAULT 0,
    avoir_id            INT NULL,                                -- FV entièrement annulée : dernier avoir
    motif_avoir         VARCHAR(255) NULL,
    -- Certification
    statut_dgi          ENUM('en_attente','certifiee','echec') NOT NULL DEFAULT 'en_attente',
    certif_canal        VARCHAR(12)  NULL,                       -- mcf, mcf_sim, emcf, emcf_sim
    dgi_uid             VARCHAR(40)  NULL,
    dgi_code            VARCHAR(40)  NULL,                       -- code SECeF/DGI (signature MCF)
    dgi_nim             VARCHAR(30)  NULL,
    dgi_compteurs       VARCHAR(30)  NULL,                       -- « 33/40 FV »
    dgi_cpt_type        INT NULL,
    dgi_cpt_total       INT NULL,
    dgi_date            DATETIME     NULL,
    dgi_qr              VARCHAR(255) NULL,
    dgi_signature       VARCHAR(128) NULL,
    dgi_message         VARCHAR(255) NULL,
    dgi_tentatives      INT NOT NULL DEFAULT 0,
    -- Inaltérabilité (chaînage SHA-256 dans l'ordre d'émission)
    rang_chaine         INT NULL UNIQUE,
    empreinte_prec      CHAR(64) NULL,
    empreinte           CHAR(64) NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_date (created_at),
    KEY idx_module_date (module, created_at),
    KEY idx_vendeur_date (vendeur_id, created_at),
    KEY idx_statut_dgi (statut_dgi),
    KEY idx_patient (patient_id),
    KEY idx_partenaire (partenaire_id),
    KEY idx_client (client_id),
    KEY idx_source (source, source_id),
    CONSTRAINT fk_vente_vendeur FOREIGN KEY (vendeur_id) REFERENCES utilisateurs(id),
    CONSTRAINT fk_vente_origine FOREIGN KEY (vente_origine_id) REFERENCES ventes(id),
    CONSTRAINT fk_vente_patient FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE SET NULL,
    CONSTRAINT fk_vente_part FOREIGN KEY (partenaire_id) REFERENCES partenaires(id) ON DELETE SET NULL,
    CONSTRAINT fk_vente_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS lignes_vente;
CREATE TABLE lignes_vente (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    vente_id        INT NOT NULL,
    produit_id      INT NULL,                                -- article (alimentation / pharmacie)
    prestation_id   INT NULL,                                -- acte (clinique)
    ligne_origine_id INT NULL,                               -- FA : ligne de la FV annulée
    designation     VARCHAR(150) NOT NULL,
    code_barre      VARCHAR(32)  NULL,
    quantite        DECIMAL(12,3) NOT NULL,
    unite           VARCHAR(10)   NOT NULL DEFAULT 'piece',
    prix_unitaire   DECIMAL(12,2) NOT NULL,                  -- TTC (hors taxe spécifique)
    prix_unitaire_ht DECIMAL(12,2) NULL,                     -- prix saisi HT (factures en mode HT)
    ts_unitaire     DECIMAL(12,2) NOT NULL DEFAULT 0,        -- taxe spécifique par unité
    taxe_specifique DECIMAL(12,2) NOT NULL DEFAULT 0,        -- taxe spécifique de la ligne (hors montant_ttc)
    remise          DECIMAL(12,2) NOT NULL DEFAULT 0,
    groupe_taxe     CHAR(1)       NOT NULL,
    taux_tva        DECIMAL(5,2)  NOT NULL,
    montant_ttc     DECIMAL(12,2) NOT NULL,
    montant_ht      DECIMAL(12,2) NOT NULL,
    montant_tva     DECIMAL(12,2) NOT NULL,
    lots            VARCHAR(500)  NULL,                      -- JSON [{id, numero, peremption, qte}]
    KEY idx_vente (vente_id),
    KEY idx_origine (ligne_origine_id),
    CONSTRAINT fk_ligne_vente FOREIGN KEY (vente_id) REFERENCES ventes(id) ON DELETE CASCADE,
    CONSTRAINT fk_ligne_prod FOREIGN KEY (produit_id) REFERENCES produits(id),
    CONSTRAINT fk_ligne_prest FOREIGN KEY (prestation_id) REFERENCES prestations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal de TOUS les échanges de certification (MCF ou API)
DROP TABLE IF EXISTS certif_journal;
CREATE TABLE certif_journal (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    vente_id        INT NULL,
    numero          VARCHAR(30) NULL,
    type            CHAR(2) NULL,
    canal           VARCHAR(12) NOT NULL,
    statut          ENUM('certifiee','erreur','delai') NOT NULL,
    requete         MEDIUMTEXT NULL,
    reponse         TEXT NULL,
    message         VARCHAR(500) NULL,
    duree_ms        INT NOT NULL DEFAULT 0,
    utilisateur_id  INT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_date (created_at),
    KEY idx_vente (vente_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS journal;
CREATE TABLE journal (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    utilisateur_id  INT NULL,
    action          VARCHAR(60) NOT NULL,
    details         VARCHAR(500) NULL,
    ip              VARCHAR(45) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- =====================================================================
--  SIMULATEURS DGI — tables « côté administration fiscale »
--  Un appareil e-MCF (API) et un MCF physique simulé partagent ces tables :
--  la page publique de vérification couvre ainsi les deux canaux.
-- =====================================================================
DROP TABLE IF EXISTS dgi_sim_appareils;
CREATE TABLE dgi_sim_appareils (
    nim             VARCHAR(30) PRIMARY KEY,
    type            ENUM('emcf','mcf') NOT NULL DEFAULT 'emcf',
    isf             VARCHAR(30) NULL,                        -- MCF : identifiant ISF
    nif             VARCHAR(30) NOT NULL,
    raison_sociale  VARCHAR(150) NOT NULL,
    token_hash      CHAR(64) NOT NULL,
    compteur_total  INT NOT NULL DEFAULT 0,
    compteur_fv     INT NOT NULL DEFAULT 0,
    compteur_fa     INT NOT NULL DEFAULT 0,
    compteur_ft     INT NOT NULL DEFAULT 0,
    compteur_ev     INT NOT NULL DEFAULT 0,
    compteur_et     INT NOT NULL DEFAULT 0,
    compteur_ea     INT NOT NULL DEFAULT 0,
    actif           TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS dgi_sim_factures;
CREATE TABLE dgi_sim_factures (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    uid             CHAR(36) NOT NULL UNIQUE,
    nim             VARCHAR(30) NOT NULL,
    nif             VARCHAR(30) NOT NULL,
    type            ENUM('FV','FT','FA','EV','ET','EA') NOT NULL,
    reference       VARCHAR(40) NOT NULL,
    reference_origine VARCHAR(60) NULL,
    payload         MEDIUMTEXT NOT NULL,
    total_ht        DECIMAL(12,2) NOT NULL,
    total_tva       DECIMAL(12,2) NOT NULL,
    total_ttc       DECIMAL(12,2) NOT NULL,
    total_ts        DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_isb       DECIMAL(12,2) NOT NULL DEFAULT 0,
    statut          ENUM('en_attente','confirmee','annulee','expiree') NOT NULL DEFAULT 'en_attente',
    code_dgi        VARCHAR(40) NULL UNIQUE,
    compteurs       VARCHAR(30) NULL,
    signature       CHAR(64) NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    confirmed_at    DATETIME NULL,
    KEY idx_nim (nim, statut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS dgi_sim_journal;
CREATE TABLE dgi_sim_journal (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    methode     VARCHAR(8)  NOT NULL,
    route       VARCHAR(80) NOT NULL,
    http_code   SMALLINT    NOT NULL,
    requete     MEDIUMTEXT  NULL,
    reponse     MEDIUMTEXT  NULL,
    duree_ms    INT NOT NULL DEFAULT 0,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_date (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
