ALTER TABLE hub_dossier_entry_types
    ADD COLUMN IF NOT EXISTS fields_json JSON NULL;

ALTER TABLE hub_dossier_entries
    ADD COLUMN IF NOT EXISTS field_values_json JSON NULL,
    ADD COLUMN IF NOT EXISTS field_search MEDIUMTEXT NULL;

INSERT IGNORE INTO hub_dossier_entry_types (type_key, name, icon_name)
    VALUES ('section', 'Section', 'folder-open');
