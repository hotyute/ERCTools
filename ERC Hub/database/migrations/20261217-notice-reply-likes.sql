CREATE TABLE IF NOT EXISTS hub_notice_reply_likes (
    reply_id BIGINT UNSIGNED NOT NULL,
    user_id BIGINT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (reply_id, user_id),
    INDEX idx_hub_notice_reply_likes_user (user_id),
    CONSTRAINT fk_hub_notice_reply_likes_reply FOREIGN KEY (reply_id) REFERENCES hub_notice_replies(id) ON DELETE CASCADE,
    CONSTRAINT fk_hub_notice_reply_likes_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
