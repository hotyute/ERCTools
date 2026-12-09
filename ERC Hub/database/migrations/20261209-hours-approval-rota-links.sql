CREATE TABLE IF NOT EXISTS hub_hours_approval_rota_links (
    hours_entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    rota_entry_id BIGINT UNSIGNED NOT NULL,
    rota_user_id BIGINT UNSIGNED NOT NULL,
    INDEX idx_hours_approval_rota_entry (rota_entry_id),
    CONSTRAINT fk_hours_rota_approval FOREIGN KEY (hours_entry_id) REFERENCES hub_leave_hours_approval_log(hours_entry_id) ON DELETE CASCADE,
    CONSTRAINT fk_hours_rota_shift FOREIGN KEY (rota_entry_id) REFERENCES rota_entries(id) ON DELETE CASCADE,
    CONSTRAINT fk_hours_rota_occupant FOREIGN KEY (rota_user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
