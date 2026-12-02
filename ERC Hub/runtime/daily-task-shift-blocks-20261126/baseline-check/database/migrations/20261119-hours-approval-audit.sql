CREATE TABLE IF NOT EXISTS hub_leave_hours_approval_log (
    hours_entry_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    decision VARCHAR(8) NOT NULL,
    reviewed_by_user_id BIGINT UNSIGNED NULL,
    reviewer_name VARCHAR(255) NOT NULL,
    reviewed_at DATETIME NOT NULL,
    review_note VARCHAR(1000) NULL,
    INDEX idx_hub_hours_approval_time (reviewed_at, hours_entry_id),
    CONSTRAINT fk_hub_hours_approval_entry FOREIGN KEY (hours_entry_id) REFERENCES hub_leave_hours_entries(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A settled manual entry was reviewed. Rota entries set by Administrators
-- at creation record the submitter as reviewer with the same timestamp.
-- A withdrawn Rota entry's review note may have been replaced by its removal reason.
INSERT INTO hub_leave_hours_approval_log (hours_entry_id, decision, reviewed_by_user_id, reviewer_name, reviewed_at, review_note)
SELECT h.id, CASE WHEN h.status = 'declined' THEN 'declined' ELSE 'approved' END,
       h.reviewed_by_user_id, COALESCE(NULLIF(r.display_name, ''), r.username, ''),
       h.reviewed_at, CASE WHEN h.status <> 'withdrawn' THEN h.review_note END
FROM hub_leave_hours_entries h
LEFT JOIN users r ON r.id = h.reviewed_by_user_id
WHERE h.reviewed_at IS NOT NULL
  AND (
      (h.entry_type IN ('earned', 'repaid') AND h.status IN ('approved', 'declined', 'cancelled'))
      OR (
          SUBSTR(h.entry_type, 1, 5) = 'rota_'
          AND h.status IN ('approved', 'declined', 'cancelled', 'withdrawn')
          AND (h.status = 'declined' OR h.reviewed_by_user_id <> h.submitted_by_user_id OR h.reviewed_at > h.created_at)
      )
  )
ON DUPLICATE KEY UPDATE hours_entry_id = VALUES(hours_entry_id);
