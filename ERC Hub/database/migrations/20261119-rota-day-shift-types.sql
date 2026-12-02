ALTER TABLE rota_entries ADD COLUMN IF NOT EXISTS work_shift_type VARCHAR(8) NULL;
ALTER TABLE hub_daily_tasks ADD COLUMN IF NOT EXISTS work_shift_type VARCHAR(8) NULL;
