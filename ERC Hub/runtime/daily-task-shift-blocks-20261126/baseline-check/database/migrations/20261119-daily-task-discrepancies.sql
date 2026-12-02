CREATE TABLE IF NOT EXISTS hub_daily_task_discrepancies (
    task_id BIGINT UNSIGNED NOT NULL,
    outcome_version INT UNSIGNED NOT NULL,
    outcome VARCHAR(12) NOT NULL,
    outcome_at DATETIME NOT NULL,
    recipient_user_id BIGINT UNSIGNED NULL,
    flagged_by_user_id BIGINT UNSIGNED NOT NULL,
    flagged_by_name VARCHAR(255) NOT NULL,
    flagged_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note VARCHAR(500) NOT NULL DEFAULT '',
    PRIMARY KEY (task_id, outcome_version),
    CONSTRAINT fk_daily_task_discrepancy_task FOREIGN KEY (task_id) REFERENCES hub_daily_tasks(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
