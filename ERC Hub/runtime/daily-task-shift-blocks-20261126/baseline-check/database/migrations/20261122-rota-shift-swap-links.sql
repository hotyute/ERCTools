CREATE TABLE IF NOT EXISTS rota_shift_swap_links (
    entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    linked_entry_id BIGINT UNSIGNED NOT NULL UNIQUE,
    CONSTRAINT chk_rota_swap_distinct_entries CHECK (entry_id <> linked_entry_id),
    CONSTRAINT fk_rota_swap_entry FOREIGN KEY (entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_swap_linked_entry FOREIGN KEY (linked_entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
