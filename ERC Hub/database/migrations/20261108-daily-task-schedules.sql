-- NULL preserves the original cadence of every matching shift.
ALTER TABLE hub_daily_task_rules
    ADD COLUMN IF NOT EXISTS schedule_json TEXT NULL;
