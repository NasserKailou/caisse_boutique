-- =====================================================================
--  Caisse Alimentation — schéma de base de données (MySQL / MariaDB)
--  Base : caisse_alimentation   ·   Encodage : utf8mb4
--  Exécuté par : php install/install.php   (ou import manuel phpMyAdmin)
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------------
--  Utilisateurs : deux profils seulement (admin / vendeur)
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS utilisateurs;
CREATE TABLE utilisateurs (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    nom                 VARCHAR(100) NOT NULL,
    prenom              VARCHAR(100) NOT NULL,
    username            VARCHAR(50)  NOT NULL UNIQUE,
    password            VARCHAR(255) NOT NULL,              -- bcrypt
    pin                 VARCHAR(255) NULL,                  -- bcrypt du code PIN (vendeurs)
    role                ENUM('admin','vendeur') NOT NULL DEFAULT 'vendeur',
    actif               TINYINT(1) NOT NULL DEFAULT 1,
    derniere_connexion  DATETIME NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Anti force-brute sur la connexion
DROP TABLE IF EXISTS connexions_echouees;
CREATE TABLE connexions_echouees (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    identifiant VARCHAR(50) NOT NULL,
    ip          VARCHAR(45) NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ip_date (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Paramètres (clé / valeur) : boutique, fiscalité, DGI, ticket
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS parametres;
CREATE TABLE parametres (
    cle         VARCHAR(60) PRIMARY KEY,
    valeur      TEXT NULL,
    updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Séquences de numérotation (factures FV / avoirs FA), sans trou
DROP TABLE IF EXISTS sequences;
CREATE TABLE sequences (
    nom     VARCHAR(30) PRIMARY KEY,
    valeur  INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Catalogue
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS groupes_taxe;
CREATE TABLE groupes_taxe (
    code     CHAR(1) PRIMARY KEY,                 -- A, B, C… (lettre imprimée sur la facture)
    libelle  VARCHAR(80) NOT NULL,
    taux     DECIMAL(5,2) NOT NULL DEFAULT 0,     -- en %
    actif    TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS categories;
CREATE TABLE categories (
    id       INT AUTO_INCREMENT PRIMARY KEY,
    nom      VARCHAR(80) NOT NULL UNIQUE,
    couleur  VARCHAR(7)  NOT NULL DEFAULT '#059669',
    actif    TINYINT(1)  NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS produits;
CREATE TABLE produits (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    code_barre      VARCHAR(32)  NULL UNIQUE,          -- EAN-13 / EAN-8 / UPC / code interne
    code_plu        VARCHAR(5)   NULL UNIQUE,          -- code balance (articles au poids)
    nom             VARCHAR(150) NOT NULL,
    categorie_id    INT NULL,
    groupe_taxe     CHAR(1) NOT NULL DEFAULT 'B',
    prix_achat      DECIMAL(12,2) NOT NULL DEFAULT 0,
    prix_vente      DECIMAL(12,2) NOT NULL,            -- prix TTC (par unité ou par kg)
    unite           ENUM('piece','kg','litre') NOT NULL DEFAULT 'piece',
    vendu_au_poids  TINYINT(1) NOT NULL DEFAULT 0,
    stock           DECIMAL(12,3) NOT NULL DEFAULT 0,
    stock_alerte    DECIMAL(12,3) NOT NULL DEFAULT 5,
    touche_rapide   TINYINT(1) NOT NULL DEFAULT 0,     -- affiché dans les touches rapides de la caisse
    actif           TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_nom (nom),
    CONSTRAINT fk_prod_cat FOREIGN KEY (categorie_id) REFERENCES categories(id) ON DELETE SET NULL,
    CONSTRAINT fk_prod_taxe FOREIGN KEY (groupe_taxe) REFERENCES groupes_taxe(code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS mouvements_stock;
CREATE TABLE mouvements_stock (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    produit_id      INT NOT NULL,
    type            ENUM('entree','vente','retour','ajustement','inventaire') NOT NULL,
    quantite        DECIMAL(12,3) NOT NULL,            -- signée : + entrée, - sortie
    stock_apres     DECIMAL(12,3) NOT NULL,
    reference       VARCHAR(40) NULL,                  -- n° de facture, bon de livraison…
    commentaire     VARCHAR(255) NULL,
    utilisateur_id  INT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_prod_date (produit_id, created_at),
    CONSTRAINT fk_mvt_prod FOREIGN KEY (produit_id) REFERENCES produits(id) ON DELETE CASCADE,
    CONSTRAINT fk_mvt_user FOREIGN KEY (utilisateur_id) REFERENCES utilisateurs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  Ventes / factures (FV = facture de vente, FA = facture d'avoir)
--  Une facture n'est jamais supprimée : on l'annule par un avoir certifié.
-- ---------------------------------------------------------------------
DROP TABLE IF EXISTS ventes;
CREATE TABLE ventes (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    numero              VARCHAR(30) NOT NULL UNIQUE,     -- FV-2026-000001 / FA-2026-000001
    type                ENUM('FV','FA') NOT NULL DEFAULT 'FV',
    vente_origine_id    INT NULL,                        -- pour un avoir : facture annulée
    vendeur_id          INT NOT NULL,
    client_nom          VARCHAR(150) NULL,
    client_nif          VARCHAR(30)  NULL,
    total_ht            DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_tva           DECIMAL(12,2) NOT NULL DEFAULT 0,
    total_ttc           DECIMAL(12,2) NOT NULL DEFAULT 0,
    mode_paiement       ENUM('especes','mobile_money','carte') NOT NULL DEFAULT 'especes',
    operateur_paiement  VARCHAR(40) NULL,                -- Airtel Money, Moov Money…
    reference_paiement  VARCHAR(60) NULL,
    montant_recu        DECIMAL(12,2) NOT NULL DEFAULT 0,
    monnaie_rendue      DECIMAL(12,2) NOT NULL DEFAULT 0,
    avoir_id            INT NULL,                        -- pour une FV : avoir qui l'annule
    motif_avoir         VARCHAR(255) NULL,
    -- Certification DGI
    statut_dgi          ENUM('en_attente','certifiee','echec') NOT NULL DEFAULT 'en_attente',
    dgi_uid             VARCHAR(40)  NULL,
    dgi_code            VARCHAR(40)  NULL,               -- code de certification
    dgi_nim             VARCHAR(20)  NULL,               -- n° d'identification du module
    dgi_compteurs       VARCHAR(30)  NULL,               -- ex : 125/98 FV
    dgi_date            DATETIME     NULL,
    dgi_qr              VARCHAR(255) NULL,               -- contenu du QR code
    dgi_signature       VARCHAR(128) NULL,
    dgi_message         VARCHAR(255) NULL,               -- dernière erreur
    dgi_tentatives      INT NOT NULL DEFAULT 0,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_date (created_at),
    KEY idx_vendeur_date (vendeur_id, created_at),
    KEY idx_statut_dgi (statut_dgi),
    CONSTRAINT fk_vente_vendeur FOREIGN KEY (vendeur_id) REFERENCES utilisateurs(id),
    CONSTRAINT fk_vente_origine FOREIGN KEY (vente_origine_id) REFERENCES ventes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS lignes_vente;
CREATE TABLE lignes_vente (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    vente_id        INT NOT NULL,
    produit_id      INT NOT NULL,
    designation     VARCHAR(150) NOT NULL,               -- figée au moment de la vente
    code_barre      VARCHAR(32)  NULL,
    quantite        DECIMAL(12,3) NOT NULL,
    unite           VARCHAR(10)   NOT NULL DEFAULT 'piece',
    prix_unitaire   DECIMAL(12,2) NOT NULL,              -- TTC
    groupe_taxe     CHAR(1)       NOT NULL,
    taux_tva        DECIMAL(5,2)  NOT NULL,
    montant_ttc     DECIMAL(12,2) NOT NULL,
    montant_ht      DECIMAL(12,2) NOT NULL,
    montant_tva     DECIMAL(12,2) NOT NULL,
    KEY idx_vente (vente_id),
    CONSTRAINT fk_ligne_vente FOREIGN KEY (vente_id) REFERENCES ventes(id) ON DELETE CASCADE,
    CONSTRAINT fk_ligne_prod FOREIGN KEY (produit_id) REFERENCES produits(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Journal d'audit (actions sensibles)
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
--  SIMULATEUR DGI — tables « côté administration fiscale »
--  Elles représentent ce que la DGI stockerait sur ses serveurs.
-- =====================================================================
DROP TABLE IF EXISTS dgi_sim_appareils;
CREATE TABLE dgi_sim_appareils (
    nim             VARCHAR(20) PRIMARY KEY,             -- n° d'identification du module (MCF)
    nif             VARCHAR(30) NOT NULL,                -- NIF du contribuable
    raison_sociale  VARCHAR(150) NOT NULL,
    token_hash      CHAR(64) NOT NULL,                   -- SHA-256 du jeton d'API
    compteur_total  INT NOT NULL DEFAULT 0,
    compteur_fv     INT NOT NULL DEFAULT 0,
    compteur_fa     INT NOT NULL DEFAULT 0,
    actif           TINYINT(1) NOT NULL DEFAULT 1,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS dgi_sim_factures;
CREATE TABLE dgi_sim_factures (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    uid             CHAR(36) NOT NULL UNIQUE,
    nim             VARCHAR(20) NOT NULL,
    nif             VARCHAR(30) NOT NULL,
    type            ENUM('FV','FA') NOT NULL,
    reference       VARCHAR(30) NOT NULL,                -- n° de facture côté contribuable
    reference_origine VARCHAR(40) NULL,                  -- FA : code DGI de la facture annulée
    payload         MEDIUMTEXT NOT NULL,                 -- JSON reçu
    total_ht        DECIMAL(12,2) NOT NULL,
    total_tva       DECIMAL(12,2) NOT NULL,
    total_ttc       DECIMAL(12,2) NOT NULL,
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
