CREATE TABLE IF NOT EXISTS hub_employee_shifts (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    shift_code VARCHAR(20) NOT NULL,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    updated_by_user_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_employee_shift_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_employee_shift_editor FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_employee_shift_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(40) NOT NULL,
    previous_json MEDIUMTEXT NOT NULL,
    current_json MEDIUMTEXT NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    actor_name VARCHAR(160) NOT NULL,
    created_at DATETIME NOT NULL,
    INDEX idx_employee_shift_audit (user_id,id),
    CONSTRAINT fk_employee_shift_audit_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_employee_shift_audit_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_leave_shift_snapshots (
    request_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    shift_code VARCHAR(20) NULL,
    minutes_per_shift SMALLINT UNSIGNED NULL,
    includes_weekends TINYINT(1) NOT NULL,
    shift_revision INT UNSIGNED NOT NULL,
    captured_at DATETIME NOT NULL,
    CONSTRAINT fk_leave_shift_snapshot_request FOREIGN KEY (request_id) REFERENCES hub_leave_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
