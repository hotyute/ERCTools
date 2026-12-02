-- Shared tasks use the shift date and type for their assignment.
ALTER TABLE hub_daily_tasks
    MODIFY COLUMN staff_id BIGINT UNSIGNED NULL,
    MODIFY COLUMN assignee_user_id BIGINT UNSIGNED NULL,
    MODIFY COLUMN assignee_name VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS completed_by_user_id BIGINT UNSIGNED NULL,
    ADD COLUMN IF NOT EXISTS completed_by_name VARCHAR(255) NULL,
    ADD COLUMN IF NOT EXISTS shared_shift_type_id SMALLINT UNSIGNED
        GENERATED ALWAYS AS (CASE WHEN assignee_user_id IS NULL THEN shift_type_id END) VIRTUAL,
    ADD UNIQUE KEY IF NOT EXISTS uq_daily_task_shared_occurrence (rule_id, shift_date, shared_shift_type_id);
