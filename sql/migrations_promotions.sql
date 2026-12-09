ALTER TABLE produits 
    ADD COLUMN en_promotion TINYINT(1) NOT NULL DEFAULT 0 AFTER prix_vente,
    ADD COLUMN prix_promo DECIMAL(10,2) NULL DEFAULT NULL AFTER en_promotion;

ALTER TABLE ventes 
    ADD COLUMN client_adresse VARCHAR(255) NULL DEFAULT NULL AFTER client_tel;
