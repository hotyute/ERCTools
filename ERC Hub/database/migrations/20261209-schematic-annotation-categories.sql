CREATE TABLE IF NOT EXISTS hub_schematic_annotation_categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    set_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(80) NOT NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_schematic_category_name (set_id, name),
    CONSTRAINT fk_schematic_category_set FOREIGN KEY (set_id) REFERENCES hub_schematic_sets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_schematic_annotations
    ADD COLUMN IF NOT EXISTS category_id BIGINT UNSIGNED NULL AFTER secondary_area,
    ADD INDEX IF NOT EXISTS idx_schematic_annotation_category (category_id);

SET @schematic_category_fk = IF(EXISTS (
    SELECT 1 FROM information_schema.TABLE_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_schematic_annotations'
      AND CONSTRAINT_NAME = 'fk_schematic_annotation_category'
), 'DO 0', 'ALTER TABLE hub_schematic_annotations ADD CONSTRAINT fk_schematic_annotation_category FOREIGN KEY (category_id) REFERENCES hub_schematic_annotation_categories(id) ON DELETE SET NULL');
PREPARE schematic_category_fk FROM @schematic_category_fk;
EXECUTE schematic_category_fk;
DEALLOCATE PREPARE schematic_category_fk;
