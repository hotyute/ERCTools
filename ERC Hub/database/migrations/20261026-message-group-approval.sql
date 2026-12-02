-- Requests are kept separate: no group, membership or message exists until approved.
CREATE TABLE IF NOT EXISTS hub_message_group_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    requested_by_user_id BIGINT UNSIGNED NOT NULL,
    group_name VARCHAR(100) NOT NULL,
    recipient_user_ids TEXT NOT NULL,
    status VARCHAR(12) NOT NULL DEFAULT 'pending',
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    conversation_id BIGINT UNSIGNED NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_hub_group_request_owner (requested_by_user_id, status, id),
    INDEX idx_hub_group_request_review (status, id),
    CONSTRAINT fk_hub_group_request_owner FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_group_request_reviewer FOREIGN KEY (reviewed_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_hub_group_request_conversation FOREIGN KEY (conversation_id) REFERENCES hub_message_conversations(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
