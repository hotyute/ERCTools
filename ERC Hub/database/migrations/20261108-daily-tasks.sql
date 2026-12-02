-- Daily Tasks. A recurring rule is a dated instruction for one working shift type.
CREATE TABLE IF NOT EXISTS hub_daily_task_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(160) NOT NULL,
    instructions VARCHAR(2000) NOT NULL DEFAULT '',
    shift_type_id SMALLINT UNSIGNED NOT NULL,
    starts_on DATE NOT NULL,
    ends_on DATE NULL,
    cancelled_at DATETIME NULL,
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    INDEX idx_daily_task_rules_dates (starts_on, ends_on, cancelled_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Keep the assignee and Rota slot as a snapshot when shifts are edited or removed.
CREATE TABLE IF NOT EXISTS hub_daily_tasks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    rule_id BIGINT UNSIGNED NULL,
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    shift_type_id SMALLINT UNSIGNED NOT NULL,
    shift_code VARCHAR(12) NOT NULL,
    shift_name VARCHAR(80) NOT NULL,
    assignee_user_id BIGINT UNSIGNED NOT NULL,
    assignee_name VARCHAR(255) NOT NULL,
    title VARCHAR(160) NOT NULL,
    instructions VARCHAR(2000) NOT NULL DEFAULT '',
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    cancelled_at DATETIME NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    UNIQUE KEY uq_daily_task_occurrence (rule_id, staff_id, shift_date, assignee_user_id),
    INDEX idx_daily_tasks_date (shift_date, id),
    INDEX idx_daily_tasks_assignee (assignee_user_id, shift_date),
    CONSTRAINT fk_daily_task_rule FOREIGN KEY (rule_id) REFERENCES hub_daily_task_rules(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
