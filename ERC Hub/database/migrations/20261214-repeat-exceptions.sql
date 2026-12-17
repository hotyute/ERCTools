CREATE TABLE IF NOT EXISTS hub_repeat_exceptions (
    scope_key VARCHAR(24) NOT NULL,
    series_id BIGINT UNSIGNED NOT NULL,
    series_anchor VARCHAR(10) NOT NULL DEFAULT '',
    occurrence_date DATE NOT NULL,
    starts_on DATE NULL,
    ends_on DATE NULL,
    replacement_json TEXT NULL,
    PRIMARY KEY (scope_key, series_id, series_anchor, occurrence_date),
    INDEX idx_repeat_exceptions_span (scope_key, starts_on, ends_on)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
