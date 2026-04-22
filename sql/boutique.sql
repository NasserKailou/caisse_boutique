CREATE DATABASE IF NOT EXISTS caisse_boutique CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE caisse_boutique;

CREATE TABLE utilisateurs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nom VARCHAR(100) NOT NULL,
    prenom VARCHAR(100) NOT NULL,
    username VARCHAR(50) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin','vendeur') NOT NULL DEFAULT 'vendeur',
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE config_boutique (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nom_boutique VARCHAR(150) NOT NULL DEFAULT 'Ma Boutique',
    adresse VARCHAR(255) DEFAULT '',
    telephone VARCHAR(50) DEFAULT '',
    email VARCHAR(100) DEFAULT '',
    logo_path VARCHAR(255) DEFAULT '',
    message_entete TEXT,
    message_pied TEXT DEFAULT 'Merci pour votre achat !',
    devise VARCHAR(10) NOT NULL DEFAULT 'FCFA',
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE produits (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nom VARCHAR(150) NOT NULL,
    description TEXT DEFAULT '',
    code_barre VARCHAR(50) DEFAULT '',
    prix_achat DECIMAL(10,2) NOT NULL DEFAULT 0,
    prix_vente DECIMAL(10,2) NOT NULL,
    stock_actuel INT NOT NULL DEFAULT 0,
    stock_alerte INT NOT NULL DEFAULT 5,
    actif TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE entrees_stock (
    id INT AUTO_INCREMENT PRIMARY KEY,
    produit_id INT NOT NULL,
    quantite INT NOT NULL,
    commentaire VARCHAR(255) DEFAULT '',
    admin_id INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (produit_id) REFERENCES produits(id) ON DELETE CASCADE,
    FOREIGN KEY (admin_id) REFERENCES utilisateurs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE ventes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    numero VARCHAR(30) NOT NULL UNIQUE,
    vendeur_id INT NOT NULL,
    total DECIMAL(10,2) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (vendeur_id) REFERENCES utilisateurs(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE lignes_vente (
    id INT AUTO_INCREMENT PRIMARY KEY,
    vente_id INT NOT NULL,
    produit_id INT NOT NULL,
    quantite INT NOT NULL,
    prix_unitaire DECIMAL(10,2) NOT NULL,
    sous_total DECIMAL(10,2) NOT NULL,
    FOREIGN KEY (vente_id) REFERENCES ventes(id) ON DELETE CASCADE,
    FOREIGN KEY (produit_id) REFERENCES produits(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO utilisateurs (nom,prenom,username,password,role) VALUES
('Super','Admin','admin','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','admin'),
('Amadou','Moussa','moussa','$2y$10$TKh8H1.PfuAi91cNqgHVoek2OEh0Z3lhzX6mkCqt55BKCvG0X6UQG','vendeur');

INSERT INTO config_boutique (nom_boutique,adresse,telephone,devise,message_pied)
VALUES ('Ma Boutique','Niamey, Niger','+227 00 00 00 00','FCFA','Merci pour votre fidelite !');

INSERT INTO produits (nom,description,prix_achat,prix_vente,stock_actuel,stock_alerte) VALUES
('Riz 25kg','Sac de riz 25kg',8000,10000,50,5),
('Sucre 1kg','Sucre cristallise',400,600,80,10),
('Huile 5L','Huile vegetale 5L',2000,2800,30,5),
('Farine 1kg','Farine de ble',350,500,60,10),
('Lait poudre','Lait en poudre 400g',800,1200,25,5),
('Savon 200g','Savon menage',150,250,100,15),
('Sel 1kg','Sel iode',100,200,70,10),
('Tomates boite','Concentre de tomates',250,400,45,8);
