ALTER TABLE hub_it_faults
    ADD COLUMN IF NOT EXISTS occurred_at DATETIME NULL AFTER resolved_at;
