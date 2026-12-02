<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 6) {
    exit(64);
}
[$script, $mode, $release, $target, $adminConfig, $migration] = $argv;
require $target . '/src/NotificationRepository.php';
require $release . '/src/LeaveRepository.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
if ($mode === 'installed') {
    require $target . '/src/Database.php';
    $config = require '/etc/erc-hub/config.php';
    $db = (new ERCHub\Database($config['database']))->pdo();
    $db->exec('SET TRANSACTION READ ONLY');
    $db->beginTransaction();
    try {
        $account = $db->query('SELECT user_id, leave_year FROM hub_leave_entitlements ORDER BY leave_year DESC, user_id LIMIT 1')->fetch();
        $leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
        if ($account) {
            $history = $leave->balanceHistory((int) $account['user_id'], (int) $account['leave_year']);
            $check(isset($history['balance']['advance_used_days']), 'The application could not load the upgraded balance.');
        }
        $invalid = $db->query('SELECT COUNT(*) FROM hub_leave_requests WHERE next_year_days < 0 OR next_year_days > requested_days')->fetchColumn();
        $check((int) $invalid === 0, 'One or more requests have an invalid advance.');
        echo "Live schema and balance history verified with read-only queries.\n";
    } finally {
        $db->rollBack();
    }
    exit;
}

$check($mode === 'sandbox', 'Unknown verification mode.');
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $parts[strtoupper($key)] = $value;
    }
}
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $parts['SERVER'], $parts['PORT'] ?? '3306', $parts['DATABASE']);
$db = new PDO($dsn, $parts['UID'], $parts['PWD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$tables = [
    'rota_entries', 'rota_shift_types', 'rota_staff', 'rota_staff_assignments', 'rota_bank_holidays', 'rota_audit_log',
    'hub_rota_annual_leave', 'hub_leave_requests', 'hub_leave_request_days', 'hub_leave_request_periods',
    'hub_leave_rota_changes', 'hub_leave_entitlements', 'hub_leave_balance_audit', 'hub_leave_replenishment_schedules',
    'hub_user_capabilities', 'hub_position_capabilities', 'hub_notifications',
];
foreach ($tables as $table) {
    $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $lines = array_filter(explode("\n", $ddl), static fn (string $line): bool => !preg_match('/^\s+CONSTRAINT /', $line));
    $ddl = preg_replace('/,\s*\) ENGINE=/s', "\n) ENGINE=", implode("\n", $lines));
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl));
}
$db->exec("CREATE TEMPORARY TABLE users (
    id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(100), display_name VARCHAR(100),
    initials VARCHAR(8), avatar_colour VARCHAR(24), position VARCHAR(30), active TINYINT DEFAULT 1
) ENGINE=InnoDB");
foreach ([...$tables, 'users'] as $table) {
    $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $check(str_contains($ddl, 'CREATE TEMPORARY TABLE'), 'Refusing to seed a non-temporary table.');
}

$year = (int) gmdate('Y') + 1;
$next = $year + 1;
$db->exec("INSERT INTO users (id, username, display_name, position) VALUES (1, 'reviewer', 'Reviewer', 'Administrator'), (2, 'staff', 'Staff', 'ERC')");
$db->exec("INSERT INTO hub_leave_entitlements (user_id, leave_year, allowance_days, used_days) VALUES (2, $year, 8, 4), (2, $next, 10, 0)");
$db->exec("INSERT INTO hub_leave_requests (user_id, leave_year, start_date, end_date, requested_days, status)
    VALUES (2, $year, '$year-02-01', '$year-02-01', 1, 'declined')");
$db->exec("INSERT INTO rota_shift_types (id, code, name, rota_effect, color, text_color) VALUES
    (1, 'D', 'Day', 'day', '#FFFF00', '#000000'), (2, 'L', 'Leave', 'leave', '#666666', '#FFFFFF')");
$db->exec("INSERT INTO rota_staff (id, user_id, display_name, active) VALUES (1, 2, 'Staff', 1)");
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, is_vacant, starts_on) VALUES (1, 2, 'Staff', 0, '$year-01-01')");
$db->exec("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code)
    VALUES (1, '$year-06-01', 1, 'D'), (1, '$year-06-02', 1, 'D')");

foreach (array_filter(array_map('trim', explode(';', file_get_contents($migration)))) as $statement) {
    $db->exec($statement);
}
$check((float) $db->query("SELECT next_year_days FROM hub_leave_requests WHERE status = 'declined'")->fetchColumn() === 0.0,
    'The migration must leave old requests funded by their own year.');

$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$actor = ['id' => 1, 'username' => 'reviewer', 'position' => 'Administrator'];
$dates = ['start_date' => "$year-06-01", 'end_date' => "$year-06-06"];
$allocation = $leave->previewRequest($dates, 2)['allocation'];
$check($allocation['can_use_next_year'] && $allocation['year_days'] === 4.0 && $allocation['next_year_days'] === 2.0, 'Incorrect native allocation.');
$request = $leave->createRequest(2, $dates + ['use_next_year' => true, 'allocation_token' => $allocation['token']]);
$balance = static fn (int $balanceYear): array => $leave->balanceHistory(2, $balanceYear)['balance'];
$check($balance($year)['pending_days'] === 4.0 && $balance($next)['pending_days'] === 2.0, 'Incorrect native reservations.');
$leave->review($request['id'], 'approved', 'Advance verified', $actor, $request['advance_token']);
$check($balance($year)['used_days'] === 8.0 && $balance($next)['advance_used_days'] === 2.0
    && $balance($next)['pending_days'] === 0.0, 'Native approval must transfer both reservations.');
$check(count($leave->rotaLeaveStates($dates['start_date'], $dates['end_date'])) === 6, 'The native Rota did not receive the booked dates.');
$leave->replenishEveryone($next, $actor);
$check($balance($next)['remaining_days'] === 26.0, 'The native reset erased the next-year charge.');
$cancelled = $leave->cancelApproved($request['id'], '', $actor);
$check($cancelled['restored_rota_cells'] === 6 && $balance($year)['remaining_days'] === 4.0 && $balance($next)['remaining_days'] === 28.0,
    'Native cancellation must restore the Rota and both allowances.');
echo "Native MariaDB migration, split reservations, approval, Rota, renewal and cancellation passed using temporary tables.\n";
