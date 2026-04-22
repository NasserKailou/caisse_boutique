-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Hôte : 127.0.0.1
-- Généré le : lun. 20 avr. 2026 à 18:10
-- Version du serveur : 10.4.32-MariaDB
-- Version de PHP : 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Base de données : `caisse_boutique`
--

-- --------------------------------------------------------

--
-- Structure de la table `config_boutique`
--

CREATE TABLE `config_boutique` (
  `id` int(11) NOT NULL,
  `nom_boutique` varchar(150) NOT NULL DEFAULT 'Ma Boutique',
  `adresse` varchar(255) DEFAULT '',
  `telephone` varchar(50) DEFAULT '',
  `email` varchar(100) DEFAULT '',
  `logo_path` varchar(255) DEFAULT '',
  `message_entete` text DEFAULT NULL,
  `message_pied` text DEFAULT 'Merci pour votre achat !',
  `devise` varchar(10) NOT NULL DEFAULT 'FCFA',
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Déchargement des données de la table `config_boutique`
--

INSERT INTO `config_boutique` (`id`, `nom_boutique`, `adresse`, `telephone`, `email`, `logo_path`, `message_entete`, `message_pied`, `devise`, `updated_at`) VALUES
(1, 'Wassila Secret de Femme 227', 'Niamey, Niger', '+227 98960808', '', 'logo_1.jpeg', 'Boutique Wassila Secret de Femme 227', 'Merci pour votre fidelite !', 'FCFA', '2026-04-20 12:38:43');

-- --------------------------------------------------------

--
-- Structure de la table `entrees_stock`
--

CREATE TABLE `entrees_stock` (
  `id` int(11) NOT NULL,
  `produit_id` int(11) NOT NULL,
  `quantite` int(11) NOT NULL,
  `commentaire` varchar(255) DEFAULT '',
  `admin_id` int(11) NOT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Déchargement des données de la table `entrees_stock`
--

INSERT INTO `entrees_stock` (`id`, `produit_id`, `quantite`, `commentaire`, `admin_id`, `created_at`) VALUES
(1, 11, 10, '', 1, '2026-04-20 11:12:36'),
(2, 35, 20, '', 1, '2026-04-20 11:12:45'),
(3, 61, 13, '', 1, '2026-04-20 11:24:21'),
(4, 50, 11, '', 1, '2026-04-20 12:07:59'),
(5, 57, 4, '', 1, '2026-04-20 12:08:05'),
(6, 67, 34, '', 1, '2026-04-20 12:08:11');

-- --------------------------------------------------------

--
-- Structure de la table `lignes_vente`
--

CREATE TABLE `lignes_vente` (
  `id` int(11) NOT NULL,
  `vente_id` int(11) NOT NULL,
  `produit_id` int(11) NOT NULL,
  `quantite` int(11) NOT NULL,
  `prix_unitaire` decimal(10,2) NOT NULL,
  `sous_total` decimal(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Déchargement des données de la table `lignes_vente`
--

INSERT INTO `lignes_vente` (`id`, `vente_id`, `produit_id`, `quantite`, `prix_unitaire`, `sous_total`) VALUES
(1, 1, 35, 1, 5000.00, 5000.00),
(2, 2, 61, 2, 8000.00, 16000.00),
(3, 2, 35, 1, 5000.00, 5000.00),
(4, 3, 61, 1, 8000.00, 8000.00),
(5, 3, 35, 1, 5000.00, 5000.00),
(6, 4, 35, 1, 5000.00, 5000.00),
(7, 4, 61, 1, 8000.00, 8000.00),
(8, 5, 61, 1, 8000.00, 8000.00),
(9, 6, 61, 1, 8000.00, 8000.00),
(10, 7, 61, 1, 8000.00, 8000.00),
(11, 7, 35, 1, 5000.00, 5000.00),
(12, 8, 35, 1, 5000.00, 5000.00),
(13, 9, 67, 1, 3500.00, 3500.00),
(14, 9, 57, 1, 5000.00, 5000.00),
(15, 10, 61, 1, 8000.00, 8000.00),
(16, 11, 61, 1, 8000.00, 8000.00),
(17, 11, 67, 1, 3500.00, 3500.00),
(18, 12, 61, 1, 8000.00, 8000.00),
(19, 13, 35, 1, 5000.00, 5000.00),
(20, 14, 67, 1, 3500.00, 3500.00),
(21, 14, 50, 2, 3000.00, 6000.00),
(22, 14, 35, 1, 5000.00, 5000.00),
(23, 15, 50, 1, 3000.00, 3000.00);

-- --------------------------------------------------------

--
-- Structure de la table `produits`
--

CREATE TABLE `produits` (
  `id` int(11) NOT NULL,
  `nom` varchar(150) NOT NULL,
  `description` text DEFAULT '',
  `code_barre` varchar(50) DEFAULT '',
  `prix_achat` decimal(10,2) NOT NULL DEFAULT 0.00,
  `prix_vente` decimal(10,2) NOT NULL,
  `stock_actuel` int(11) NOT NULL DEFAULT 0,
  `stock_alerte` int(11) NOT NULL DEFAULT 5,
  `actif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp(),
  `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Déchargement des données de la table `produits`
--

INSERT INTO `produits` (`id`, `nom`, `description`, `code_barre`, `prix_achat`, `prix_vente`, `stock_actuel`, `stock_alerte`, `actif`, `created_at`, `updated_at`) VALUES
(9, 'Labou sanni', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(10, 'Labou sanni +', '', '', 4200.00, 6000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(11, 'Bb glisse moi', '', '', 2450.00, 3500.00, 10, 5, 0, '2026-04-20 11:10:47', '2026-04-20 11:14:44'),
(12, 'Zumar Yar gata', '', '', 2100.00, 3000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(13, 'Colle a moi', '', '', 3150.00, 4500.00, 0, 5, 0, '2026-04-20 11:10:47', '2026-04-20 11:14:49'),
(14, 'Tais toi bae', '', '', 6300.00, 9000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(15, 'Dan maliki pro', '', '', 4900.00, 7000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(16, 'Mai autority', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(17, 'Mai capacity', '', '', 4900.00, 7000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(18, 'Yar gwal', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(19, 'Ruwan dadi', '', '', 4900.00, 7000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(20, 'Malaka Sarka', '', '', 14000.00, 20000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(21, 'Produits d\'infection', '', '', 7000.00, 10000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(22, 'Kit infection', '', '', 10500.00, 15000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(23, 'Wande Koissay', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(24, 'Malta sexy', '', '', 4900.00, 7000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(25, 'Mowar Mace', '', '', 8400.00, 12000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(26, 'Femme sans rivale', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(27, 'Touche moi +', '', '', 8400.00, 12000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(28, 'Sabaya', '', '', 4200.00, 6000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(29, 'Entre nous', '', '', 7000.00, 10000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(30, 'Dadi Na', '', '', 8400.00, 12000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(31, 'Wayo Matata', '', '', 4200.00, 6000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(32, 'Zamzam magique', '', '', 3850.00, 5500.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(33, 'Kit mai Guidan Dadi', '', '', 9100.00, 13000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(34, 'Ni kadai Nassan sirrina', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(35, 'Boulala', '', '', 3500.00, 5000.00, 12, 5, 1, '2026-04-20 11:10:47', '2026-04-20 12:30:13'),
(36, 'Jan aiki', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(37, 'Mr Baltazar', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(38, 'Poudre hemorrhoides', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(39, 'Produit d\'hemorrhoides', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(40, 'Miel Mai Makarkata', '', '', 7000.00, 10000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(41, 'Poudre Fessier', '', '', 8400.00, 12000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(42, 'Piment homme', '', '', 4200.00, 6000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(43, 'Oeuf tanga', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(44, 'Vibromasseur', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(45, 'Toukoudi sexy', '', '', 4200.00, 6000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(46, 'Goumba serrage', '', '', 4900.00, 7000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(47, 'Loungoun dadi', '', '', 2800.00, 4000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(48, 'Paradis sur terre', '', '', 6300.00, 9000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(49, 'Savon de toilette intime', '', '', 4200.00, 6000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(50, 'Gel intime', '', '', 2100.00, 3000.00, 8, 5, 1, '2026-04-20 11:10:47', '2026-04-20 12:41:03'),
(51, 'Malaka Goron tula', '', '', 6300.00, 9000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(52, 'Vibration', '', '', 11200.00, 16000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(53, 'Parfum Humza', '', '', 13300.00, 19000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(54, 'Kit bonne fete mon Halal', '', '', 8400.00, 12000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(55, 'Malaka Yar Bariki', '', '', 8400.00, 12000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(56, 'Malaka Suis Moi', '', '', 12600.00, 18000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(57, 'Good Woman', '', '', 3500.00, 5000.00, 3, 5, 1, '2026-04-20 11:10:47', '2026-04-20 12:10:06'),
(58, 'Delicieuse woman', '', '', 3850.00, 5500.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(59, 'Kit hemorrhoide', '', '', 7700.00, 11000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(60, 'GTD', '', '', 5600.00, 8000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(61, 'Dechire calecon', '', '', 5600.00, 8000.00, 3, 5, 1, '2026-04-20 11:10:47', '2026-04-20 12:24:28'),
(62, 'Kit 2eme Virginite', '', '', 35000.00, 50000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(63, 'Pilule 2eme Virginite', '', '', 10500.00, 15000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(64, 'Miel la princesse', '', '', 7000.00, 10000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(65, 'Tisane femme douce', '', '', 3500.00, 5000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(66, 'Tisane femme fontaine', '', '', 4900.00, 7000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(67, 'Kani koy', '', '', 2450.00, 3500.00, 31, 5, 1, '2026-04-20 11:10:47', '2026-04-20 12:30:13'),
(68, 'Kani Gna', '', '', 7000.00, 10000.00, 0, 5, 1, '2026-04-20 11:10:47', '2026-04-20 11:10:47'),
(69, 'nouveau produit', '', '', 3000.00, 5000.00, 0, 5, 1, '2026-04-20 11:15:35', '2026-04-20 11:15:35');

-- --------------------------------------------------------

--
-- Structure de la table `utilisateurs`
--

CREATE TABLE `utilisateurs` (
  `id` int(11) NOT NULL,
  `nom` varchar(100) NOT NULL,
  `prenom` varchar(100) NOT NULL,
  `username` varchar(50) NOT NULL,
  `password` varchar(255) NOT NULL,
  `role` enum('admin','vendeur') NOT NULL DEFAULT 'vendeur',
  `actif` tinyint(1) NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Déchargement des données de la table `utilisateurs`
--

INSERT INTO `utilisateurs` (`id`, `nom`, `prenom`, `username`, `password`, `role`, `actif`, `created_at`) VALUES
(1, 'Super', 'Admin', 'admin', '$2y$10$VgmVWSF2H9QJPwMpzCO/turRImh9mUq9aWESLhxofEnhwr8CMVOUW', 'admin', 1, '2026-04-20 10:58:05'),
(2, 'Amadou', 'Moussa', 'moussa', '$2y$10$tBv0ceGaKcVb5U5Q4nO5a.ePoE4nrNnVUA5g1G7s9nSGviwYnOFe6', 'vendeur', 1, '2026-04-20 10:58:05'),
(3, 'Salim', 'nana', 'nana', '$2y$10$EDGZEVlr1JSvegVVFBBUG.3ibe6aCKz2w4GiZyPiBVJxkRjLEC3g.', 'vendeur', 1, '2026-04-20 12:33:39');

-- --------------------------------------------------------

--
-- Structure de la table `ventes`
--

CREATE TABLE `ventes` (
  `id` int(11) NOT NULL,
  `numero` varchar(30) NOT NULL,
  `vendeur_id` int(11) NOT NULL,
  `total` decimal(10,2) NOT NULL DEFAULT 0.00,
  `client_nom` varchar(150) DEFAULT NULL,
  `client_tel` varchar(30) DEFAULT NULL,
  `created_at` datetime NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Déchargement des données de la table `ventes`
--

INSERT INTO `ventes` (`id`, `numero`, `vendeur_id`, `total`, `client_nom`, `client_tel`, `created_at`) VALUES
(1, 'VNT-20260420-0001', 2, 5000.00, NULL, NULL, '2026-04-20 11:18:00'),
(2, 'VNT-20260420-64F84', 2, 21000.00, 'MINA', '90413363', '2026-04-20 11:48:37'),
(3, 'VNT-20260420-752FD', 2, 13000.00, 'NASSER', '90413363', '2026-04-20 11:50:03'),
(4, 'VNT-20260420-D46A7', 2, 13000.00, 'jjj', 'jjj', '2026-04-20 11:58:15'),
(5, 'VNT-20260420-2DB65', 2, 8000.00, 'dd', 'ddd', '2026-04-20 11:59:28'),
(6, 'VNT-20260420-54ED4', 2, 8000.00, 'hhh', '999999', '2026-04-20 12:03:33'),
(7, 'VNT-20260420-E54F6', 2, 13000.00, 'ZZZZ', '88998877', '2026-04-20 12:04:58'),
(8, 'VNT-20260420-D7489', 2, 5000.00, 'GGGGG', '88998877', '2026-04-20 12:06:06'),
(9, 'VNT-20260420-90D8B', 2, 8500.00, 'fffff', '99003300', '2026-04-20 12:10:06'),
(10, 'VNT-20260420-71204', 2, 8000.00, 'gggg', '90889933', '2026-04-20 12:19:20'),
(11, 'VNT-20260420-2D432', 2, 11500.00, 'uuuu', '99887788', '2026-04-20 12:23:54'),
(12, 'VNT-20260420-3F325', 2, 8000.00, 'TTT', '44554455', '2026-04-20 12:24:28'),
(13, 'VNT-20260420-0BD1D', 2, 5000.00, 'FFFF', '33223344', '2026-04-20 12:29:22'),
(14, 'VNT-20260420-E3984', 2, 14500.00, 'GGGG', 'GGGG', '2026-04-20 12:30:13'),
(15, 'VNT-20260420-9825E', 3, 3000.00, 'JUNIOR', '99889988', '2026-04-20 12:41:03');

--
-- Index pour les tables déchargées
--

--
-- Index pour la table `config_boutique`
--
ALTER TABLE `config_boutique`
  ADD PRIMARY KEY (`id`);

--
-- Index pour la table `entrees_stock`
--
ALTER TABLE `entrees_stock`
  ADD PRIMARY KEY (`id`),
  ADD KEY `produit_id` (`produit_id`),
  ADD KEY `admin_id` (`admin_id`);

--
-- Index pour la table `lignes_vente`
--
ALTER TABLE `lignes_vente`
  ADD PRIMARY KEY (`id`),
  ADD KEY `vente_id` (`vente_id`),
  ADD KEY `produit_id` (`produit_id`);

--
-- Index pour la table `produits`
--
ALTER TABLE `produits`
  ADD PRIMARY KEY (`id`);

--
-- Index pour la table `utilisateurs`
--
ALTER TABLE `utilisateurs`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `username` (`username`);

--
-- Index pour la table `ventes`
--
ALTER TABLE `ventes`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `numero` (`numero`),
  ADD KEY `vendeur_id` (`vendeur_id`);

--
-- AUTO_INCREMENT pour les tables déchargées
--

--
-- AUTO_INCREMENT pour la table `config_boutique`
--
ALTER TABLE `config_boutique`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT pour la table `entrees_stock`
--
ALTER TABLE `entrees_stock`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=7;

--
-- AUTO_INCREMENT pour la table `lignes_vente`
--
ALTER TABLE `lignes_vente`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=24;

--
-- AUTO_INCREMENT pour la table `produits`
--
ALTER TABLE `produits`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=70;

--
-- AUTO_INCREMENT pour la table `utilisateurs`
--
ALTER TABLE `utilisateurs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT pour la table `ventes`
--
ALTER TABLE `ventes`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=16;

--
-- Contraintes pour les tables déchargées
--

--
-- Contraintes pour la table `entrees_stock`
--
ALTER TABLE `entrees_stock`
  ADD CONSTRAINT `entrees_stock_ibfk_1` FOREIGN KEY (`produit_id`) REFERENCES `produits` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `entrees_stock_ibfk_2` FOREIGN KEY (`admin_id`) REFERENCES `utilisateurs` (`id`);

--
-- Contraintes pour la table `lignes_vente`
--
ALTER TABLE `lignes_vente`
  ADD CONSTRAINT `lignes_vente_ibfk_1` FOREIGN KEY (`vente_id`) REFERENCES `ventes` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `lignes_vente_ibfk_2` FOREIGN KEY (`produit_id`) REFERENCES `produits` (`id`);

--
-- Contraintes pour la table `ventes`
--
ALTER TABLE `ventes`
  ADD CONSTRAINT `ventes_ibfk_1` FOREIGN KEY (`vendeur_id`) REFERENCES `utilisateurs` (`id`);
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
