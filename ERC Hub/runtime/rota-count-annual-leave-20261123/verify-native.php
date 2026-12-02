<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc !== 6) {
    exit(64);
}
[$script, $mode, $release, $target, $adminConfig, $migration] = $argv;
require $target . '/src/NotificationRepository.php';
require $target . '/src/LiveUpdateRepository.php';
require $release . '/src/LeaveRepository.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

if ($mode === 'installed') {
    require $target . '/src/Database.php';
    $config = require (getenv('ERC_HUB_CONFIG') ?: $target . '/config/config.php');
    $db = (new ERCHub\Database($config['database']))->pdo();
    $leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
    $range = $db->query("SELECT MIN(entry.shift_date) AS start_date, MAX(entry.shift_date) AS end_date
        FROM rota_entries entry JOIN rota_shift_types shift ON shift.id = entry.shift_type_id WHERE shift.rota_effect = 'leave'")->fetch();
    $states = $range['start_date'] === null ? [] : $leave->rotaLeaveStates($range['start_date'], $range['end_date']);
    $check(!in_array(null, $states, true), 'At least one existing Leave cell was missed by the deployment.');
    $check((int) $db->query('SELECT COUNT(*) FROM hub_rota_annual_leave WHERE charged_user_id IS NOT NULL')->fetchColumn() === 0,
        'Historical prefill must never introduce a charge.');
    $db->query('EXPLAIN INSERT INTO hub_rota_annual_leave (staff_id, shift_date) SELECT 0, CURRENT_DATE() WHERE 1 = 0');
    $db->query('EXPLAIN UPDATE hub_rota_annual_leave SET counted = 0 WHERE 1 = 0');
    $db->query('EXPLAIN DELETE FROM hub_rota_annual_leave WHERE 1 = 0');
    $histories = array_count_values($states);
    printf("Installed prefill verified: %d historical cells and %d approved-request cells. Zero new balance charges.\n",
        $histories['historical'] ?? 0, $histories['request'] ?? 0);
    exit;
}

$check($mode === 'sandbox', 'Unknown verification mode.');
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$connection = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $connection[strtoupper($key)] = $value;
    }
}
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $connection['SERVER'], $connection['PORT'] ?? '3306', $connection['DATABASE']);
$db = new PDO($dsn, $connection['UID'], $connection['PWD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$tables = ['rota_entries', 'rota_shift_types', 'rota_staff_assignments', 'hub_leave_requests', 'hub_leave_request_days',
    'hub_leave_rota_changes', 'hub_leave_entitlements', 'hub_leave_balance_audit', 'hub_live_revisions'];
foreach ($tables as $table) {
    $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $lines = array_filter(explode("\n", $ddl), static fn (string $line): bool => !preg_match('/^\s+CONSTRAINT /', $line));
    $ddl = preg_replace('/,\s*\) ENGINE=/s', "\n) ENGINE=", implode("\n", $lines));
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl));
}
$sql = file_get_contents($migration);
$check(preg_match('/CREATE TABLE IF NOT EXISTS hub_rota_annual_leave \(.*?ENGINE=[^;]+;/s', $sql, $match) === 1, 'No annual leave table in the migration.');
$ddl = preg_replace('/,\R\h+CONSTRAINT [^\r\n]+?(?=,\R|\R\))/', '', $match[0]);
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS ', 'CREATE TEMPORARY TABLE ', $ddl));
foreach ([...$tables, 'hub_rota_annual_leave'] as $table) {
    $ddl = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $check(str_contains($ddl, 'CREATE TEMPORARY TABLE'), 'Refusing to seed a permanent table during verification.');
}

$year = (int) gmdate('Y');
$old = "$year-05-10";
$approved = "$year-06-12";
$new = "$year-12-23";
$pending = "$year-12-24";
$db->exec("INSERT INTO rota_shift_types (id, code, name, rota_effect, color, text_color) VALUES
    (1, 'D', 'Day', 'day', '#FFFF00', '#000000'), (2, 'L', 'Leave', 'leave', '#666666', '#FFFFFF')");
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, is_vacant, starts_on)
    VALUES (1, 20, 'Fixture', 0, '2020-01-01'), (2, 20, 'Fixture', 0, '2020-01-01')");
$db->exec("INSERT INTO rota_entries (id, staff_id, shift_date, shift_type_id, display_code, note) VALUES
    (10, 1, '$old', 2, 'L', 'Original note'), (11, 1, '$approved', 2, 'L', 'Edited note'), (12, 1, '$new', 1, 'D', NULL)");
$db->exec("INSERT INTO hub_leave_requests (id, user_id, leave_year, start_date, end_date, requested_days, status)
    VALUES (7, 20, $year, '$approved', '$approved', 1, 'approved'), (8, 20, $year, '$pending', '$pending', 1, 'pending')");
$db->exec("INSERT INTO hub_leave_request_days (request_id, leave_date) VALUES (7, '$approved'), (8, '$pending')");
$db->exec("INSERT INTO hub_leave_rota_changes (leave_request_id, staff_id, leave_date, applied_entry_id) VALUES (7, 1, '$approved', 11)");
$db->exec("INSERT INTO hub_leave_entitlements (user_id, leave_year, allowance_days, adjustment_days, used_days) VALUES (20, $year, 28, -2, 4)");
$db->exec('SET @prefill_rota_annual_leave = 1');
$insert = strstr($sql, 'INSERT IGNORE INTO hub_rota_annual_leave');
$check($insert !== false, 'The migration is missing the historical seed.');
$db->exec($insert);
$used = static fn (): float => (float) $db->query('SELECT used_days FROM hub_leave_entitlements WHERE user_id = 20')->fetchColumn();
$live = new ERCHub\LiveUpdateRepository($db);
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London', liveUpdates: $live);
$check($leave->rotaLeaveStates($old, $new) === ["1:$old" => 'historical', "1:$approved" => 'request']
    && $used() === 4.0, 'Native historical and approved classification must preserve the original balance.');
$actor = ['id' => 1, 'position' => 'Administrator', 'can_edit_rota' => true];
$db->beginTransaction();
$leave->syncRotaLeave(1, $new, 20, true, ['leave_counted' => true], $actor);
$db->exec('UPDATE rota_entries SET shift_type_id = 2 WHERE id = 12');
$db->commit();
$check($used() === 5.0 && $live->revision('leave') === 1 && $leave->rotaLeaveStates($new, $new)["1:$new"] === 'charged',
    'The native charge and leave revision must commit together.');
foreach ([[$new, 'already counted'], [$pending, 'awaiting a decision']] as [$date, $message]) {
    $db->beginTransaction();
    try {
        $leave->syncRotaLeave(2, $date, 20, true, ['leave_counted' => true], $actor);
        throw new RuntimeException('A duplicate or reserved charge was accepted.');
    } catch (InvalidArgumentException $error) {
        $db->rollBack();
        $check(str_contains($error->getMessage(), $message), 'The native reservation check failed.');
    }
}
$db->beginTransaction();
$leave->syncRotaLeave(1, $new, null, false, [], $actor);
$db->commit();
$check($used() === 4.0 && $live->revision('leave') === 2, 'Removing a native charge must return one day to the original account.');
echo "Native MariaDB migration, historical prefill, approval links, reservations, charge and refund checks passed using temporary tables.\n";
