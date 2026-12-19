-- ==============================================================================
-- Upgrade skript pro tabulku ubli_measurement_points (subject_id a shared_subjects)
-- ==============================================================================
-- Tento skript:
-- 1. Bezpečně přidá sloupce subject_id a shared_subjects (pokud ještě neexistují)
-- 2. Vytvoří index a cizí klíč na ubli_catalogs(id)
-- 3. Provede upgrade / synchronizaci dat podle lokálního prostředí
-- ==============================================================================

-- ------------------------------------------------------------------------------
-- ČÁST 1: Úprava struktury tabulky (DDL s kontrolou existence)
-- ------------------------------------------------------------------------------
DROP PROCEDURE IF EXISTS upgrade_measurement_points_schema;

DELIMITER $$
CREATE PROCEDURE upgrade_measurement_points_schema()
BEGIN
    -- 1. Přidání sloupce subject_id (pokud neexistuje)
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS 
        WHERE TABLE_SCHEMA = DATABASE() 
          AND TABLE_NAME = 'ubli_measurement_points' 
          AND COLUMN_NAME = 'subject_id'
    ) THEN
        ALTER TABLE `ubli_measurement_points` 
            ADD COLUMN `subject_id` INT(11) NULL DEFAULT NULL AFTER `pond_id`;
    END IF;

    -- 2. Přidání sloupce shared_subjects (pokud neexistuje)
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.COLUMNS 
        WHERE TABLE_SCHEMA = DATABASE() 
          AND TABLE_NAME = 'ubli_measurement_points' 
          AND COLUMN_NAME = 'shared_subjects'
    ) THEN
        ALTER TABLE `ubli_measurement_points` 
            ADD COLUMN `shared_subjects` TEXT NULL DEFAULT NULL AFTER `subject_id`;
    END IF;

    -- 3. Přidání indexu pro subject_id (pokud neexistuje)
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.STATISTICS 
        WHERE TABLE_SCHEMA = DATABASE() 
          AND TABLE_NAME = 'ubli_measurement_points' 
          AND INDEX_NAME = 'idx_mp_subject_id'
    ) THEN
        ALTER TABLE `ubli_measurement_points` 
            ADD INDEX `idx_mp_subject_id` (`subject_id`);
    END IF;

    -- 4. Přidání cizího klíče na ubli_catalogs (pokud neexistuje)
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.TABLE_CONSTRAINTS 
        WHERE CONSTRAINT_SCHEMA = DATABASE() 
          AND TABLE_NAME = 'ubli_measurement_points' 
          AND CONSTRAINT_NAME = 'fk_mp_subject'
    ) THEN
        ALTER TABLE `ubli_measurement_points` 
            ADD CONSTRAINT `fk_mp_subject` 
            FOREIGN KEY (`subject_id`) REFERENCES `ubli_catalogs` (`id`) 
            ON DELETE SET NULL ON UPDATE CASCADE;
    END IF;
END$$
DELIMITER ;

-- Spuštění procedury pro úpravu struktury
CALL upgrade_measurement_points_schema();
DROP PROCEDURE IF EXISTS upgrade_measurement_points_schema;

-- ------------------------------------------------------------------------------
-- ČÁST 2: Hromadná inicializace podle vazeb na rybníky a typ profilu
-- ------------------------------------------------------------------------------

-- 1. Nastavení vlastníka podle rybníka (hospodářského subjektu rybníka)
UPDATE `ubli_measurement_points` mp
JOIN `ubli_ponds` p ON mp.pond_id = p.id
SET mp.subject_id = p.economic_entity
WHERE p.economic_entity IS NOT NULL;

-- 2. Říční profily nebo profily se zdrojem "Povodí Vltavy" -> 13817 (Povodí Vltavy)
UPDATE `ubli_measurement_points`
SET `subject_id` = 13817
WHERE `subject_id` IS NULL AND (`source` = 'Povodí Vltavy' OR `type` = 2);

-- 3. Zbývající profily bez vlastníka nastavit na výchozí 13817 (Povodí Vltavy)
UPDATE `ubli_measurement_points`
SET `subject_id` = 13817
WHERE `subject_id` IS NULL;

-- ------------------------------------------------------------------------------
-- ČÁST 3: Exaktní nastavení subject_id a sdílení (shared_subjects) z lokálu
-- ------------------------------------------------------------------------------

-- MMS profily
UPDATE `ubli_measurement_points` SET `subject_id` = 13817, `source` = 'ČHMÚ / Povodí Vltavy' WHERE `id` = 1; -- Volary (Povodí Vltavy)
UPDATE `ubli_measurement_points` SET `subject_id` = 3, `source` = 'Jihočeský kraj' WHERE `id` = 2; -- Rychnov nad Malší (Jihočeský kraj)
UPDATE `ubli_measurement_points` SET `subject_id` = 13805, `source` = 'MMS Třeboň' WHERE `id` = 3; -- Rožmberk (Rybářství Třeboň)

-- Profily se sdílením (shared_subjects)
-- Bod 1049 (Veselí n.Lužnicí, vlastník Povodí Vltavy 13817) nasdílen pro Rybářství Třeboň (13805)
UPDATE `ubli_measurement_points` SET `subject_id` = 13817, `shared_subjects` = '[13805]' WHERE `id` = 1049;

-- Bod 2189 (r.Svět hráz směsný, vlastník Rybářství Třeboň 13805) nasdílen pro Povodí Vltavy (13817) a Jihočeský kraj (3)
UPDATE `ubli_measurement_points` SET `subject_id` = 13805, `shared_subjects` = '[13817,3]' WHERE `id` = 2189;

-- Ostatní profily Rybářství Třeboň (13805)
UPDATE `ubli_measurement_points` SET `subject_id` = 13805 WHERE `id` IN (2191, 2432, 2495, 2585);

-- Profily Krajského školního hospodářství (13806) - Řežabinec
UPDATE `ubli_measurement_points` SET `subject_id` = 13806 WHERE `id` IN (9851, 9852, 9853, 9854, 9855);

-- ------------------------------------------------------------------------------
-- ČÁST 4: Kontrolní výpis
-- ------------------------------------------------------------------------------
SELECT 
    mp.id, 
    mp.name, 
    mp.pond_id, 
    mp.subject_id, 
    c.name AS subject_name,
    mp.shared_subjects 
FROM `ubli_measurement_points` mp
LEFT JOIN `ubli_catalogs` c ON mp.subject_id = c.id
ORDER BY mp.id;
