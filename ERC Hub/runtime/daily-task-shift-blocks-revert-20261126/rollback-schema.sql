SET SESSION lock_wait_timeout = 15;

ALTER TABLE hub_daily_tasks
    DROP INDEX IF EXISTS uq_daily_task_occurrence,
    DROP INDEX IF EXISTS uq_daily_task_shared_occurrence,
    DROP INDEX IF EXISTS uq_daily_task_block,
    DROP INDEX IF EXISTS idx_daily_task_block_end,
    ADD UNIQUE INDEX uq_daily_task_occurrence (rule_id, staff_id, shift_date, assignee_user_id),
    ADD UNIQUE INDEX uq_daily_task_shared_occurrence (rule_id, shift_date, shared_shift_type_id);

ALTER TABLE hub_daily_tasks
    DROP COLUMN IF EXISTS regular_rule_id,
    DROP COLUMN IF EXISTS block_key,
    DROP COLUMN IF EXISTS block_starts_on,
    DROP COLUMN IF EXISTS block_ends_on;

ALTER TABLE hub_daily_tasks DROP INDEX IF EXISTS idx_daily_tasks_rule;

DROP TABLE IF EXISTS rota_planned_shift_cells;
