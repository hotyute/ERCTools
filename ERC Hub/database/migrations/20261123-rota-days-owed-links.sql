CREATE TABLE IF NOT EXISTS rota_days_owed_links (
    entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    linked_entry_id BIGINT UNSIGNED NOT NULL,
    INDEX idx_rota_do_linked_entry (linked_entry_id),
    CONSTRAINT chk_rota_do_distinct_entries CHECK (entry_id <> linked_entry_id),
    CONSTRAINT fk_rota_do_source FOREIGN KEY (entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_do_target FOREIGN KEY (linked_entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
