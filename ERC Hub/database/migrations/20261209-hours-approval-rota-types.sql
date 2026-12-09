ALTER TABLE hub_hours_approval_rota_links
    ADD COLUMN IF NOT EXISTS hours_kind VARCHAR(16) NULL;
