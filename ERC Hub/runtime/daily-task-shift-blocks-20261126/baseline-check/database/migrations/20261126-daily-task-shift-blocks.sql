CREATE TABLE IF NOT EXISTS rota_planned_shift_cells (
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    shift_type_id SMALLINT UNSIGNED NULL,
    work_shift_type VARCHAR(8) NULL,
    PRIMARY KEY (staff_id, shift_date),
    INDEX idx_rota_planned_shift_date (shift_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE hub_daily_tasks
    ADD COLUMN IF NOT EXISTS block_key CHAR(64) NULL,
    ADD COLUMN IF NOT EXISTS block_starts_on DATE NULL,
    ADD COLUMN IF NOT EXISTS block_ends_on DATE NULL;

ALTER TABLE hub_daily_tasks
    ADD COLUMN IF NOT EXISTS regular_rule_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN block_ends_on IS NULL THEN rule_id END) VIRTUAL,
    ADD UNIQUE INDEX IF NOT EXISTS uq_daily_task_block (block_key),
    ADD INDEX IF NOT EXISTS idx_daily_task_block_end (block_ends_on),
    ADD INDEX IF NOT EXISTS idx_daily_tasks_rule (rule_id);

ALTER TABLE hub_daily_tasks
    DROP INDEX IF EXISTS uq_daily_task_occurrence,
    DROP INDEX IF EXISTS uq_daily_task_shared_occurrence,
    ADD UNIQUE INDEX uq_daily_task_occurrence (regular_rule_id, staff_id, shift_date, assignee_user_id),
    ADD UNIQUE INDEX uq_daily_task_shared_occurrence (regular_rule_id, shift_date, shared_shift_type_id);
