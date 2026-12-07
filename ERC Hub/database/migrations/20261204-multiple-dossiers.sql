ALTER TABLE hub_dossier_entries
    ADD COLUMN IF NOT EXISTS is_dossier TINYINT(1) NOT NULL DEFAULT 0 AFTER is_tab;
