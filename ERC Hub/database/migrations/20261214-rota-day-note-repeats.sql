CREATE TABLE IF NOT EXISTS rota_day_note_repeats (
    row_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    shift_date DATE NOT NULL,
    repeat_rule VARCHAR(12) NOT NULL,
    repeat_until DATE NOT NULL,
    repeat_weekend_direction VARCHAR(8) NULL,
    repeat_weekend_weekday TINYINT UNSIGNED NULL,
    repeat_move_for VARCHAR(32) NULL,
    repeat_missing_date_direction VARCHAR(8) NULL,
    PRIMARY KEY (row_id, shift_date),
    INDEX idx_rota_note_repeats_range (repeat_until, shift_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
