SET @prefill_rota_annual_leave = NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hub_rota_annual_leave'
);

CREATE TABLE IF NOT EXISTS hub_rota_annual_leave (
    staff_id BIGINT UNSIGNED NOT NULL,
    shift_date DATE NOT NULL,
    counted TINYINT(1) NOT NULL DEFAULT 1,
    charged_user_id BIGINT UNSIGNED NULL,
    PRIMARY KEY (staff_id, shift_date),
    UNIQUE KEY uq_rota_annual_leave_account_day (charged_user_id, shift_date),
    CONSTRAINT fk_rota_annual_leave_staff FOREIGN KEY (staff_id) REFERENCES rota_staff(id) ON DELETE CASCADE,
    CONSTRAINT fk_rota_annual_leave_account FOREIGN KEY (charged_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Record previously entered Leave without posting new balance deductions.
INSERT IGNORE INTO hub_rota_annual_leave (staff_id, shift_date)
SELECT entry.staff_id, entry.shift_date
FROM rota_entries entry
JOIN rota_shift_types shift ON shift.id = entry.shift_type_id AND shift.rota_effect = 'leave'
WHERE @prefill_rota_annual_leave = 1 AND NOT EXISTS (
    SELECT 1 FROM hub_leave_rota_changes change_record
    JOIN hub_leave_requests request ON request.id = change_record.leave_request_id
    WHERE change_record.staff_id = entry.staff_id AND change_record.leave_date = entry.shift_date
      AND change_record.applied_entry_id = entry.id AND change_record.restored_at IS NULL
      AND request.status = 'approved'
);
