-- Keep the existing shift links while allowing several hours entries of each type.
SET @erc_rota_hours_key_sql = IF(EXISTS(
    SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'hub_rota_hours_deductions' AND INDEX_NAME = 'PRIMARY' AND COLUMN_NAME = 'id'
), 'SELECT 1', 'ALTER TABLE hub_rota_hours_deductions DROP PRIMARY KEY,
    ADD COLUMN id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT FIRST, ADD PRIMARY KEY (id),
    ADD KEY idx_hub_rota_hours_cell (staff_id, shift_date, entry_type)');
PREPARE erc_rota_hours_key_upgrade FROM @erc_rota_hours_key_sql;
EXECUTE erc_rota_hours_key_upgrade;
DEALLOCATE PREPARE erc_rota_hours_key_upgrade;
