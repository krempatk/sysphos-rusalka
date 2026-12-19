
/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*!40111 SET @OLD_SQL_NOTES=@@SQL_NOTES, SQL_NOTES=0 */;
DROP TABLE IF EXISTS `ubli_audit_log`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_audit_log` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) DEFAULT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `action` varchar(20) NOT NULL COMMENT 'INSERT, UPDATE, DELETE, LOGIN',
  `entity_table` varchar(64) NOT NULL,
  `entity_id` int(11) DEFAULT NULL,
  `old_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`old_values`)),
  `new_values` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (json_valid(`new_values`)),
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_user` (`user_id`),
  KEY `idx_subject` (`subject_id`),
  KEY `idx_entity` (`entity_table`,`entity_id`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=1016 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Auditní záznam změn a systémových událostí';
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_balance_data`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_balance_data` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `pond_id` int(10) unsigned NOT NULL COMMENT 'ID rybníka (ubli_ponds)',
  `year` int(11) NOT NULL COMMENT 'Rok bilance',
  `balance_group_id` int(10) unsigned NOT NULL COMMENT 'ID skupiny (ubli_catalogs)',
  `balance_item_id` int(10) unsigned NOT NULL COMMENT 'ID položky (ubli_catalogs)',
  `row_index` int(10) unsigned NOT NULL DEFAULT 0 COMMENT 'Index řádku pro opakovatelné skupiny',
  `value` text DEFAULT NULL COMMENT 'Uložená hodnota (číslo, text, ID)',
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_pond_year` (`pond_id`,`year`),
  KEY `idx_group_item` (`balance_group_id`,`balance_item_id`)
) ENGINE=InnoDB AUTO_INCREMENT=52479 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_czech_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_catalogs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_catalogs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `catalog_type` varchar(50) NOT NULL COMMENT 'Typ položky (např. contact_role)',
  `name` varchar(255) NOT NULL COMMENT 'Název položky (např. Správce, Rybář)',
  `parent_id` int(11) DEFAULT NULL,
  `data_type` varchar(10) DEFAULT NULL,
  `ext` tinyint(1) NOT NULL DEFAULT 0,
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `type_deleted_at_idx` (`catalog_type`,`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=13831 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Centrální číselník pro různé typy dat';
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_contacts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_contacts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `email` varchar(255) DEFAULT NULL,
  `phone` varchar(50) DEFAULT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `password` varchar(255) DEFAULT NULL,
  `roles` text DEFAULT NULL,
  `settings` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `fk_ubli_contacts_subject_id` (`subject_id`),
  CONSTRAINT `fk_ubli_contacts_subject_id` FOREIGN KEY (`subject_id`) REFERENCES `ubli_catalogs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Seznam kontaktních osob';
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_documents`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_documents` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `module` varchar(50) DEFAULT NULL COMMENT 'Název modulu (např. pond)',
  `parent_id` int(10) unsigned DEFAULT NULL COMMENT 'ID záznamu v modulu',
  `document_type_id` int(11) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `file_path` varchar(255) DEFAULT NULL,
  `original_filename` varchar(255) NOT NULL,
  `mime_type` varchar(100) NOT NULL,
  `file_content` longblob DEFAULT NULL,
  `file_size` int(11) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ubli_pond_documents_ibfk_2` (`document_type_id`),
  KEY `idx_module_parent` (`module`,`parent_id`),
  CONSTRAINT `ubli_documents_ibfk_2` FOREIGN KEY (`document_type_id`) REFERENCES `ubli_catalogs` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_measurement_points`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_measurement_points` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pond_id` int(11) DEFAULT NULL,
  `subject_id` int(11) DEFAULT NULL,
  `shared_subjects` text DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `type` tinyint(1) NOT NULL DEFAULT 1 COMMENT 'Typ měřícího bodu (0 = MMS, 1 = rybník, 2 = řeka)',
  `coordinates_gps` varchar(255) DEFAULT NULL,
  `source` varchar(100) DEFAULT NULL,
  `external_id` varchar(100) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `pond_id` (`pond_id`),
  KEY `idx_mp_subject_id` (`subject_id`),
  CONSTRAINT `fk_measurement_points_pond` FOREIGN KEY (`pond_id`) REFERENCES `ubli_ponds` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
  CONSTRAINT `fk_mp_subject` FOREIGN KEY (`subject_id`) REFERENCES `ubli_catalogs` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=9856 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_measurements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_measurements` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `point_id` int(11) NOT NULL,
  `unit_id` int(11) DEFAULT NULL COMMENT 'Měřící velíčina',
  `value` decimal(10,2) NOT NULL COMMENT 'Naměřená hodnota',
  `measurement_time` datetime NOT NULL COMMENT 'Čas měření',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_point_time` (`point_id`,`measurement_time`),
  CONSTRAINT `fk_point` FOREIGN KEY (`point_id`) REFERENCES `ubli_measurement_points` (`id`) ON UPDATE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=120172 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_ponds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_ponds` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL COMMENT 'Název',
  `osm_id` bigint(20) DEFAULT NULL COMMENT 'ID openstreetmap',
  `zabaged_id` varchar(255) DEFAULT NULL,
  `economic_entity` int(11) DEFAULT NULL COMMENT 'Hospodařící subjekt',
  `center` int(11) DEFAULT NULL COMMENT 'Středisko',
  `bastion` int(11) DEFAULT NULL COMMENT 'Bašta',
  `pond_system` text DEFAULT NULL COMMENT 'Rybniční soustava',
  `land_owner` varchar(255) DEFAULT NULL COMMENT 'Vlastník rybníka/pozemku',
  `area_pond` decimal(10,2) DEFAULT NULL COMMENT 'Vodní plocha rybníka [Ha]',
  `area_cadastral` decimal(10,2) DEFAULT NULL COMMENT 'Plocha katastrální [Ha]',
  `volume_storage` decimal(10,2) DEFAULT NULL COMMENT 'Objem stálého nadržení [m3]',
  `altitude_storage` decimal(10,2) DEFAULT NULL COMMENT 'Nadmořská výška stálého nadržení [n.m.n.]',
  `volume_max` decimal(10,2) DEFAULT NULL COMMENT '	Objem - maximální [m3]',
  `altitude_max` decimal(10,2) DEFAULT NULL COMMENT 'Nadmořská výška max [n.m.n.]',
  `hydrological_number` varchar(255) DEFAULT NULL COMMENT 'Č. hydrologického pořadí',
  `use_case` int(11) DEFAULT NULL COMMENT 'Způsob využití',
  `water_mode` int(11) DEFAULT NULL COMMENT 'Vodní režim',
  `protected_area` tinyint(1) NOT NULL DEFAULT 0 COMMENT 'Chráněné území',
  `cadastral` text DEFAULT NULL COMMENT 'Katastrální území',
  `orp` int(11) DEFAULT NULL COMMENT 'ORP',
  `region` int(11) DEFAULT NULL COMMENT 'Kraj',
  `catchment` int(11) DEFAULT NULL COMMENT 'Správce povodí',
  `watercourse` text NOT NULL COMMENT 'Správce vodního toku',
  `parcel_number` varchar(255) DEFAULT NULL COMMENT 'Parcelní číslo',
  `note` text DEFAULT NULL COMMENT 'Poznámka',
  `coordinates_gps` text DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `ubli_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8 */;
CREATE TABLE `ubli_roles` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `permissions` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'Oprávnění k modulům (presenterům).' CHECK (json_valid(`permissions`)),
  `access_policies` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL COMMENT 'Pravidla pro přístup k datům (např. pro rybníky).' CHECK (json_valid(`access_policies`)),
  PRIMARY KEY (`id`),
  UNIQUE KEY `name` (`name`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Definice uživatelských rolí a jejich oprávnění.';
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*!40111 SET SQL_NOTES=@OLD_SQL_NOTES */;

