CREATE TABLE IF NOT EXISTS hub_dossier_entry_types (
    type_key VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    name VARCHAR(64) NOT NULL,
    icon_name VARCHAR(80) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_dossier_entry_type_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES
    ('abbreviation', 'Abbreviation', 'text-aa'),
    ('reference', 'Reference note', 'file-text');

SET @erc_dossier_type_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries'
        AND COLUMN_NAME = 'entry_type' AND DATA_TYPE = 'enum'
), 'ALTER TABLE hub_dossier_entries MODIFY COLUMN entry_type VARCHAR(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL', 'DO 0');
PREPARE erc_dossier_type_upgrade FROM @erc_dossier_type_sql;
EXECUTE erc_dossier_type_upgrade;
DEALLOCATE PREPARE erc_dossier_type_upgrade;

ALTER TABLE hub_dossier_entries
    ADD COLUMN IF NOT EXISTS parent_id BIGINT UNSIGNED NULL AFTER id,
    ADD INDEX IF NOT EXISTS idx_dossier_parent_title (parent_id, archived_at, title, id);

SET @erc_dossier_type_fk_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries' AND CONSTRAINT_NAME = 'fk_dossier_entry_type'
), 'DO 0', 'ALTER TABLE hub_dossier_entries ADD CONSTRAINT fk_dossier_entry_type FOREIGN KEY (entry_type) REFERENCES hub_dossier_entry_types (type_key)');
PREPARE erc_dossier_type_fk FROM @erc_dossier_type_fk_sql;
EXECUTE erc_dossier_type_fk;
DEALLOCATE PREPARE erc_dossier_type_fk;

SET @erc_dossier_parent_fk_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_dossier_entries' AND CONSTRAINT_NAME = 'fk_dossier_parent'
), 'DO 0', 'ALTER TABLE hub_dossier_entries ADD CONSTRAINT fk_dossier_parent FOREIGN KEY (parent_id) REFERENCES hub_dossier_entries (id)');
PREPARE erc_dossier_parent_fk FROM @erc_dossier_parent_fk_sql;
EXECUTE erc_dossier_parent_fk;
DEALLOCATE PREPARE erc_dossier_parent_fk;
