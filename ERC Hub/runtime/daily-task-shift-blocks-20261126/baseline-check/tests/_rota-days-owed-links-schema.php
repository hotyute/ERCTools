<?php

$db->exec('CREATE TABLE rota_days_owed_links (
    entry_id INTEGER PRIMARY KEY REFERENCES rota_entries(id) ON DELETE CASCADE,
    linked_entry_id INTEGER NOT NULL REFERENCES rota_entries(id) ON DELETE CASCADE,
    CHECK (entry_id <> linked_entry_id)
)');
