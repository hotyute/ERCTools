<?php

declare(strict_types=1);

[$script, $root, $appConfig, $adminConfig] = $argv;
require __DIR__ . '/tests/daily-tasks-fixture.php';
dailyTaskClasses($root);
require $root . '/src/Database.php';
require $root . '/src/LeaveRepository.php';

$config = require $appConfig;
$admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$credentials = [];
foreach (explode(';', $admin['databaseConnectionString']) as $item) {
    if (str_contains($item, '=')) {
        [$key, $value] = array_map('trim', explode('=', $item, 2));
        $credentials[strtoupper($key)] = $value;
    }
}
$db = (new ERCHub\Database(array_replace($config['database'], [
    'username' => $credentials['UID'], 'password' => $credentials['PWD'],
])))->pdo();

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// All writes below use connection-private MariaDB temporary tables.
foreach (['rota_staff', 'rota_staff_assignments', 'rota_shift_types', 'rota_entries', 'rota_cell_notes',
    'rota_audit_log', 'hub_leave_request_days', 'hub_leave_rota_changes', 'hub_daily_tasks'] as $table) {
    $ddl = $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM)[1];
    $lines = array_filter(explode("\n", $ddl), static fn (string $line): bool => !preg_match('/^\s*CONSTRAINT /', $line));
    $ddl = preg_replace('/,\s*\) ENGINE=/s', "\n) ENGINE=", implode("\n", $lines));
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl));
}
$migration = file_get_contents($root . '/database/migrations/20261119-rota-day-shift-types.sql');
$db->exec($migration);
$db->exec($migration);
$db->exec("CREATE TEMPORARY TABLE users (id INT PRIMARY KEY, active INT)");
$db->exec("CREATE TEMPORARY TABLE hub_employee_shifts (user_id INT PRIMARY KEY, shift_code VARCHAR(8))");
$db->exec("INSERT INTO users VALUES (2,1)");
$db->exec("INSERT INTO hub_employee_shifts VALUES (2,'office')");
$db->exec("INSERT INTO rota_staff (id,user_id,display_name) VALUES (11,2,'Test Worker')");
$db->exec("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,starts_on) VALUES (11,2,'Test Worker','2026-01-01')");
$db->exec("INSERT INTO rota_shift_types (id,code,name,rota_effect,color) VALUES
    (1,'D','Day','day','#FFE100'), (2,'N','Night','night','#FF0000'), (3,'L','Leave','leave','#666666')");

$timezone = (string) ($config['app']['timezone'] ?? 'Europe/London');
$actor = ['id' => 1, 'username' => 'test-admin', 'position' => 'Administrator', 'can_edit_rota' => true];
$rota = new ERCHub\RotaRepository($db, $timezone);
$day = ['staff_id' => 11, 'date' => '2026-11-20', 'type_code' => 'D'];
$night = array_replace($day, ['type_code' => 'N']);
$override = ['work_shift_type' => 'shift', 'work_start_time' => '13:30', 'work_end_time' => '17:30'];
$typeForAccount = static fn (bool $lock): ?string => $rota->workingShiftsOn($day['date'], 2, 11, $lock)[0]['work_shift_type'];
verify($rota->saveCell($day, $actor)['work_shift_type'] === null && $typeForAccount(false) === 'office',
    'A Day shift must use the employee default.');
verify(array_intersect_key($rota->saveCell($day + $override, $actor), $override) === array_intersect_key($rota->saveCell($day, $actor), $override)
    && $typeForAccount(true) === 'shift', 'The tools must agree on the type of a four-hour cover shift.');

$db->exec("INSERT INTO hub_leave_request_days (request_id,leave_date) VALUES (20,'2026-11-20')");
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), $timezone);
$request = ['id' => 20, 'user_id' => 2];
$stored = static fn (): array => $db->query('SELECT work_shift_type, work_start_time, work_end_time FROM rota_entries WHERE staff_id=11')->fetch(PDO::FETCH_NUM);
$db->beginTransaction();
$applied = (new ReflectionMethod($leave, 'applyToRota'))->invoke($leave, $request, $actor);
$db->commit();
verify($applied === 1 && $stored() === [null, null, null], 'Leave must clear the working fields from the active entry.');
$db->beginTransaction();
$restored = (new ReflectionMethod($leave, 'restoreRota'))->invoke($leave, $request, $actor);
$db->commit();
verify($restored === 1 && $stored() === ['shift', '13:30:00', '17:30:00'], 'Cancelling leave must restore the exact cover type and hours.');

verify($rota->saveCell($day + ['work_shift_type' => null], $actor)['work_shift_type'] === null
    && $typeForAccount(true) === 'office', 'The default must return after clearing the override.');
$rota->saveCell($day + $override, $actor);
verify($rota->saveCell($night, $actor)['work_shift_type'] === null && $stored() === [null, null, null],
    'A Night shift must clear the old Day cover fields.');
echo "MariaDB verified Rota defaults, four-hour cover, eligibility, Night changes and leave restoration.\n";
