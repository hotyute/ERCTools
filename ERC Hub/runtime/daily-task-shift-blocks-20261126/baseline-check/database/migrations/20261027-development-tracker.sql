CREATE TABLE IF NOT EXISTS hub_development_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    product VARCHAR(30) NOT NULL DEFAULT 'hub',
    kind VARCHAR(20) NOT NULL DEFAULT 'bug',
    priority VARCHAR(20) NOT NULL DEFAULT 'normal',
    status VARCHAR(20) NOT NULL DEFAULT 'new',
    affected_area VARCHAR(160) NOT NULL DEFAULT '',
    description MEDIUMTEXT NOT NULL,
    expected_result TEXT NOT NULL,
    reproduce_steps TEXT NOT NULL,
    reference_url VARCHAR(1000) NOT NULL DEFAULT '',
    checklist_json MEDIUMTEXT NOT NULL,
    requested_by_user_id BIGINT UNSIGNED NULL,
    assigned_to_user_id BIGINT UNSIGNED NULL,
    target_date DATE NULL,
    completed_at DATETIME NULL,
    archived_at DATETIME NULL,
    version INT UNSIGNED NOT NULL DEFAULT 1,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_hub_development_queue (archived_at, status, created_at, id),
    INDEX idx_hub_development_product (product, kind),
    INDEX idx_hub_development_requester (requested_by_user_id),
    INDEX idx_hub_development_assignee (assigned_to_user_id),
    CONSTRAINT fk_hub_development_requester FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_development_assignee FOREIGN KEY (assigned_to_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS hub_development_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    entry_id BIGINT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NULL,
    kind VARCHAR(20) NOT NULL,
    body TEXT NOT NULL,
    changes_json MEDIUMTEXT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_development_activity (entry_id, id),
    CONSTRAINT fk_hub_development_activity_entry FOREIGN KEY (entry_id) REFERENCES hub_development_entries(id) ON DELETE RESTRICT,
    CONSTRAINT fk_hub_development_activity_actor FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO hub_live_revisions (channel,revision) VALUES ('development-tracker',0);
