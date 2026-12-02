<?php

declare(strict_types=1);

// Reuse the isolated rota schema/adapter, never a live account or database.
ob_start();
require __DIR__ . '/test_rota_temporary_staff.php';
ob_end_clean();
require_once dirname(__DIR__) . '/src/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/LeaveRepository.php';
@$db->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
@$db->sqliteCreateFunction('GREATEST', static fn (...$values): mixed => max($values));
$db->exec("CREATE TABLE hub_leave_entitlements (user_id INTEGER, leave_year INTEGER, allowance_days REAL DEFAULT 28,
    adjustment_days REAL DEFAULT 0, used_days REAL DEFAULT 0, advance_used_days REAL DEFAULT 0,
    updated_by_user_id INTEGER, PRIMARY KEY(user_id, leave_year));
    CREATE TABLE hub_leave_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, leave_year INTEGER,
    start_date TEXT, end_date TEXT, requested_days REAL, next_year_days REAL DEFAULT 0, reason TEXT, status TEXT DEFAULT 'pending',
    supervisor_note TEXT, reviewed_by_user_id INTEGER, reviewed_at TEXT, condition_responded_at TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE hub_leave_request_periods (id INTEGER PRIMARY KEY AUTOINCREMENT, request_id INTEGER,
    sort_order INTEGER, start_date TEXT, end_date TEXT);
    CREATE TABLE hub_leave_request_days (request_id INTEGER, leave_date TEXT, is_bank_holiday INTEGER DEFAULT 0,
    PRIMARY KEY(request_id, leave_date));
    CREATE TABLE hub_rota_annual_leave (staff_id INTEGER, shift_date TEXT, counted INTEGER NOT NULL DEFAULT 1,
    charged_user_id INTEGER, PRIMARY KEY(staff_id, shift_date), UNIQUE(charged_user_id, shift_date));
    CREATE TABLE hub_leave_balance_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, leave_year INTEGER,
    action TEXT, amount_days REAL, balance_before REAL, balance_after REAL, leave_request_id INTEGER, actor_user_id INTEGER,
    note TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE hub_leave_replenishment_schedules (user_id INTEGER PRIMARY KEY, allowance_days REAL, next_run_at TEXT,
    carry_over INTEGER, recurring_annually INTEGER, status TEXT, note TEXT, last_run_at TEXT, last_run_leave_year INTEGER,
    created_by_user_id INTEGER, updated_by_user_id INTEGER);
    CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT);
    CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT);
    CREATE TABLE hub_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT,
    title TEXT, message TEXT, link_url TEXT, actor_user_id INTEGER);
    ALTER TABLE hub_leave_rota_changes ADD COLUMN restored_at TEXT;
    INSERT INTO rota_shift_types (id, code, name, rota_effect, color, text_color) VALUES (8800, 'L', 'Leave', 'leave', '#666666', '#FFFFFF');
    INSERT INTO rota_staff (id, user_id, display_name, active) VALUES (8800, 2, 'Weekend worker', 1);
    INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, team_label, is_vacant, starts_on)
    VALUES (8800, 2, 'Weekend worker', 'ERC team', 0, '2020-01-01');
    INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code, note) VALUES
    (8800, '2026-10-24', 1, 'D', 'Original Saturday shift'), (8800, '2026-10-25', 2, 'N', 'Original Sunday shift');
    INSERT INTO hub_leave_entitlements (user_id, leave_year, allowance_days, adjustment_days, used_days, updated_by_user_id)
    VALUES (2, 2026, 28, 0, 1, 1);
    INSERT INTO hub_leave_requests (id, user_id, leave_year, start_date, end_date, requested_days, status)
    VALUES (100, 2, 2026, '2026-01-09', '2026-01-11', 1, 'approved');
    INSERT INTO hub_leave_request_periods (request_id, sort_order, start_date, end_date) VALUES (100, 1, '2026-01-09', '2026-01-11');
    INSERT INTO hub_leave_request_days VALUES (100, '2026-01-09', 0);");
