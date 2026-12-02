ALTER TABLE rota_entries
    ADD COLUMN IF NOT EXISTS work_start_time TIME NULL AFTER wrap_text,
    ADD COLUMN IF NOT EXISTS work_end_time TIME NULL AFTER work_start_time;
