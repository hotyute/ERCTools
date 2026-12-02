<?php

declare(strict_types=1);

[$script, $root, $appConfig, $adminConfig, $mode] = $argv;
foreach (['Database', 'EmployeeShiftRepository', 'RotaRepository', 'NotificationRepository', 'LeaveRepository'] as $class) {
    require $root . '/src/' . $class . '.php';
}

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$config = require $appConfig;
$timezone = (string) ($config['app']['timezone'] ?? 'Europe/London');
if ($mode === '--installed') {
    $db = (new ERCHub\Database($config['database']))->pdo();
    $db->query('SELECT work_start_time, work_end_time FROM rota_entries LIMIT 0');
    $db->query('SELECT user_id, shift_code FROM hub_employee_shifts LIMIT 0');
    $admin = $db->query("SELECT id, username, position FROM users WHERE position = 'Administrator' AND active = 1 LIMIT 1")->fetch();
    verify(is_array($admin), 'No active Administrator for the read test.');
    $overview = (new ERCHub\EmployeeShiftRepository($db))->overview($admin);
    verify($overview['working_hours_defaults'] === (new ERCHub\PortalSettingsRepository($db))->rotaWorkingHoursDefaults(),
        'Installed Admin Shifts reads a different set of working hours.');
    echo "Installed Rota schema and Admin Shifts read verified.\n";
    exit;
}

verify($mode === '--temporary' && PHP_OS_FAMILY === 'Linux' && posix_geteuid() === 0, 'Use the temporary-table check as root.');
$admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$credentials = [];
foreach (explode(';', $admin['databaseConnectionString']) as $item) {
    if (str_contains($item, '=')) {
        [$key, $value] = array_map('trim', explode('=', $item, 2));
        $credentials[strtoupper($key)] = $value;
    }
}
$db = (new ERCHub\Database(array_replace($config['database'], [
    'username' => $credentials['UID'],
    'password' => $credentials['PWD'],
])))->pdo();

// All writes go to connection-private test tables.
foreach ([
    'rota_staff', 'rota_staff_assignments', 'rota_shift_types', 'rota_entries', 'rota_cell_notes', 'rota_audit_log',
    'hub_portal_settings', 'hub_site_edit_audit', 'hub_leave_request_days', 'hub_leave_rota_changes',
] as $table) {
    $ddl = $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM)[1];
    $lines = array_filter(explode("\n", $ddl), static fn (string $line): bool => !preg_match('/^\s*CONSTRAINT /', $line));
    $ddl = preg_replace('/,\s*\) ENGINE=/s', "\n) ENGINE=", implode("\n", $lines));
    $db->exec(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl));
}
$migration = $root . '/database/migrations/20261115-rota-working-hours.sql';
$db->exec(file_get_contents($migration));
$db->exec(file_get_contents($migration));
$db->exec("INSERT INTO rota_staff (id,user_id,display_name) VALUES (11,2,'Test Worker')");
$db->exec("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,starts_on) VALUES (11,2,'Test Worker','2026-01-01')");
$db->exec("INSERT INTO rota_shift_types (id,code,name,rota_effect,color) VALUES
    (1,'D','Day','day','#FFE100'), (2,'N','Night','night','#FF0000'), (3,'L','Leave','leave','#666666')");
$actor = ['id' => 1, 'username' => 'test-admin', 'position' => 'Administrator', 'can_edit_rota' => true];
$settings = new ERCHub\PortalSettingsRepository($db);
$rota = new ERCHub\RotaRepository($db, $timezone);
$night = ['staff_id' => 11, 'date' => '2026-10-24', 'type_code' => 'N'];
$day = array_replace($night, ['type_code' => 'D']);
$fields = ['work_start_time' => null, 'work_end_time' => null];
$hours = static fn (array $entry): array => array_intersect_key($entry, $fields);
$override = ['work_start_time' => '18:05', 'work_end_time' => '06:15'];
$initial = $settings->rotaWorkingHoursDefaults();
verify($initial['night'] === ['start' => '17:30', 'end' => '05:30'], 'Incorrect overnight default.');
verify($hours($rota->saveCell($night, $actor)) === $fields, 'Default shift stored explicit work times.');
verify($hours($rota->saveCell($night + $override, $actor)) === $override, 'Overnight override did not round-trip.');
verify($hours($rota->saveCell($night + ['note' => 'Existing app request'], $actor)) === $override,
    'A client omitting the times cleared an override.');

$revision = $rota->revision('2026-10');
$newDefaults = ['night' => ['start' => '18:30', 'end' => '06:30']];
verify($settings->saveRotaWorkingHoursDefaults($newDefaults, $actor) === array_replace($initial, $newDefaults)
    && $rota->revision('2026-10') > $revision, 'The default and Rota revision did not update together.');
verify($hours($rota->saveCell($night, $actor)) === $override, 'Changing a default replaced cell-specific times.');

$db->exec("INSERT INTO hub_leave_request_days (request_id, leave_date) VALUES (20, '2026-10-24')");
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), $timezone);
$request = ['id' => 20, 'user_id' => 2];
$readTimes = static fn (): array => $db->query('SELECT work_start_time, work_end_time FROM rota_entries WHERE staff_id = 11')->fetch(PDO::FETCH_NUM);
$db->beginTransaction();
$applied = (new ReflectionMethod($leave, 'applyToRota'))->invoke($leave, $request, $actor);
$db->commit();
verify($applied === 1 && $readTimes() === [null, null], 'Applying leave did not clear active work times.');
$db->beginTransaction();
$restored = (new ReflectionMethod($leave, 'restoreRota'))->invoke($leave, $request, $actor);
$db->commit();
verify($restored === 1 && $readTimes() === ['18:05:00', '06:15:00'], 'Cancelling leave did not restore the exact work times.');

verify($hours($rota->saveCell($day, $actor)) === $fields, 'Changing a shift type did not clear inherited override fields.');
verify($hours($rota->saveCell($night + $override, $actor)) === $override, 'Replacing the override failed.');
verify($hours($rota->saveCell($night + $fields, $actor)) === $fields, 'Reset did not clear the override.');
echo "MariaDB temporary tables verified defaults, live revision, overnight overrides, leave restoration and reset.\n";
