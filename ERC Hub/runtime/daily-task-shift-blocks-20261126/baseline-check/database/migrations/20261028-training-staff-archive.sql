-- Nullable archive state preserves existing trainee identities, account links,
-- assignments and completion dates. Existing removal semantics stay separate.
ALTER TABLE hub_training_staff
    ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL AFTER user_id,
    ADD COLUMN IF NOT EXISTS archived_by_user_id BIGINT UNSIGNED NULL AFTER archived_at;

SET @training_archive_fk_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_training_staff'
          AND CONSTRAINT_NAME = 'fk_hub_training_staff_archiver'),
    'SELECT 1',
    'ALTER TABLE hub_training_staff ADD CONSTRAINT fk_hub_training_staff_archiver FOREIGN KEY (archived_by_user_id) REFERENCES users(id) ON DELETE SET NULL'
);
PREPARE training_archive_fk FROM @training_archive_fk_sql;
EXECUTE training_archive_fk;
DEALLOCATE PREPARE training_archive_fk;
