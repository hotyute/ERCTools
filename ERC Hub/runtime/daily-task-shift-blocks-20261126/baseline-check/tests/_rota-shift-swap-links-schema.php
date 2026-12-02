<?php

$db->exec('CREATE TABLE rota_shift_swap_links (
    entry_id INTEGER PRIMARY KEY REFERENCES rota_entries(id) ON DELETE CASCADE,
    linked_entry_id INTEGER NOT NULL UNIQUE REFERENCES rota_entries(id) ON DELETE CASCADE,
    CHECK (entry_id <> linked_entry_id)
)');
