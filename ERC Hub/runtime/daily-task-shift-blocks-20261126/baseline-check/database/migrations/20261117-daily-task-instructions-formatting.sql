ALTER TABLE hub_daily_tasks ADD COLUMN IF NOT EXISTS instructions_format_json TEXT NULL;
ALTER TABLE hub_daily_task_rules ADD COLUMN IF NOT EXISTS instructions_format_json TEXT NULL;
