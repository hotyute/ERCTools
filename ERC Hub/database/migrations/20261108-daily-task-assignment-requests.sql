-- One receipt per Team Tasks submission, committed with its assignments.
CREATE TABLE IF NOT EXISTS hub_daily_task_assignment_requests (
    created_by_user_id BIGINT UNSIGNED NOT NULL,
    request_key CHAR(36) NOT NULL,
    payload_hash CHAR(64) NOT NULL,
    PRIMARY KEY (created_by_user_id, request_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
