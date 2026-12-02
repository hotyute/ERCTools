<?php

declare(strict_types=1);

require __DIR__ . '/leave-working-shifts-fixture.php';
require_once dirname(__DIR__) . '/src/LiveUpdateRepository.php';

$db->exec('CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$live = new ERCHub\LiveUpdateRepository($db);
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London', liveUpdates: $live);
$rota = new ERCHub\RotaRepository($db, 'Europe/London', leave: $leave);
$date = new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/London'));
$day = static fn (int $offset = 0): string => $date->modify("+$offset days")->format('Y-m-d');
$year = (int) $date->format('Y');
$used = static fn (int $account = 2): float => $leave->overview($account, $year)['balance']['used_days'];
$initial = $used();
$save = static fn (string $date, array $payload = [], ?array $actor = null): array => $rota->saveCell(
    $payload + ['staff_id' => 8800, 'date' => $date, 'type_code' => 'L'], $actor ?? $manager
);
$assert = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$reject = static function (callable $save, string $message) use ($assert, $db): void {
    try {
        $save();
    } catch (InvalidArgumentException $error) {
        $assert(str_contains($error->getMessage(), $message), 'Unexpected validation: ' . $error->getMessage());
        $assert(!$db->inTransaction(), 'A rejected operation must close its transaction.');
        return;
    }
    throw new RuntimeException('Expected validation: ' . $message);
};

$save('2025-06-09');
$db->exec("INSERT INTO hub_rota_annual_leave (staff_id, shift_date) VALUES (8800, '2025-06-09')");
$assert($save('2025-06-09')['leave_count_state'] === 'historical' && $used() === $initial, 'Existing ticks must not debit leave.');
$assert($save('2025-06-09', ['leave_counted' => false])['leave_count_state'] === 'historical_excluded', 'Historical ticks can be cleared.');
$assert($save('2025-06-09', ['leave_counted' => true])['leave_count_state'] === 'historical' && $used() === $initial, 'Restoring a historical tick must never debit leave.');

$manual = $day();
$assert($save($manual)['leave_count_state'] === null, 'New quick-painted Leave must be unchecked.');
$assert($save($manual, ['leave_counted' => true])['leave_count_state'] === 'charged' && $used() === $initial + 1, 'A saved tick must debit exactly one day.');
$assert($save($manual, ['leave_counted' => true])['leave_count_state'] === 'charged' && $used() === $initial + 1, 'Resaving must not debit twice.');
$assert($save($manual, ['note' => 'Revised note'])['leave_count_state'] === 'charged', 'An omitted choice must preserve the saved count.');
$assert($live->revision('leave') === 1, 'Only the balance change should publish a Leave revision.');
$reject(fn () => $leave->createRequest(2, ['start_date' => $manual, 'end_date' => $manual]), 'already counted');
$writeOnly = ['id' => 1, 'username' => 'manager', 'position' => 'ERC', 'can_write_rota' => true];
$reject(fn () => $save($manual, ['leave_counted' => false], $writeOnly), 'Only rota managers');
$reject(fn () => $save($manual, ['kind' => 'clear'], $writeOnly), 'Only rota managers');
$reject(fn () => $save($manual, ['type_code' => 'D', 'leave_counted' => true]), 'Only a Leave shift');
$reject(fn () => $save($manual, ['leave_counted' => null]), 'Only a Leave shift');
$assert($used() === $initial + 1, 'Rejected changes must preserve the recorded day and balance.');

$db->exec("CREATE TRIGGER reject_annual_leave_credit BEFORE INSERT ON hub_leave_balance_audit
    WHEN NEW.action = 'rota_leave_returned' BEGIN SELECT RAISE(ABORT, 'injected audit failure'); END");
try {
    $save($manual, ['kind' => 'text', 'text' => 'A replacement note']);
    throw new RuntimeException('Expected the injected audit failure.');
} catch (PDOException) {
    $assert(!$db->inTransaction() && $used() === $initial + 1, 'A failed audit must roll back the charge, cell, and balance.');
}
$db->exec('DROP TRIGGER reject_annual_leave_credit');
$save($manual, ['kind' => 'text', 'text' => 'A replacement note']);
$assert($used() === $initial, 'Replacing counted Leave with a text note must return the day.');
$save($manual, ['leave_counted' => true]);
$save($manual, ['type_code' => 'D']);
$assert($used() === $initial, 'Replacing counted Leave with a working shift must return the day.');

$request = $leave->createRequest(2, ['start_date' => $manual, 'end_date' => $manual]);
$reject(fn () => $save($manual, ['leave_counted' => true]), 'awaiting a decision');
$leave->review($request['id'], 'approved', '', $manager);
$states = $leave->rotaLeaveStates($manual, $manual);
$assert($states['8800:' . $manual] === 'request' && $used() === $initial + 1, 'An approved request must prefill the checkbox by its saved date.');
$assert($save($manual, ['note' => 'Approved leave #' . $request['id'], 'leave_counted' => true])['leave_count_state'] === 'request'
    && $used() === $initial + 1, 'Counting an approved date must never deduct it again.');
$assert($save($manual, ['note' => 'Changed approval note'])['leave_count_state'] === 'request', 'The approval link must survive a note edit.');
$save($manual, ['note' => 'Approved leave #' . $request['id']]);
$before = $rota->month(substr($manual, 0, 7), $manager);
$reader = $rota->month(substr($manual, 0, 7), $writeOnly);
$assert($before['entries']['8800:' . $manual]['leave_count_state'] === 'request'
    && !array_key_exists('leave_count_state', $reader['entries']['8800:' . $manual]), 'Count details must be scoped to rota managers.');
$leave->cancelApproved($request['id'], '', $manager);
$assert($used() === $initial && !isset($leave->rotaLeaveStates($manual, $manual)['8800:' . $manual]), 'Cancellation must restore a working shift and return just the request day.');

$save($manual, ['leave_counted' => true]);
$db->exec("INSERT INTO rota_staff (id, display_name, active) VALUES (8801, 'Other position', 1)");
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, is_vacant, starts_on) VALUES (8801, 2, 'Other position', 0, '2020-01-01')");
$reject(fn () => $save($manual, ['staff_id' => 8801, 'leave_counted' => true]), 'already counted');
$db->exec('DELETE FROM rota_staff_assignments WHERE staff_id = 8801');
$db->exec('DELETE FROM rota_staff WHERE id = 8801');
$leave->replenishEveryone($year, $manager);
$assert($used() === 0.0 && $save($manual)['leave_count_state'] === 'historical', 'Renewal must preserve the Rota record and settle its charge.');
$save($manual, ['leave_counted' => false]);
$assert($used() === 0.0, 'A settled charge must never credit a replenished balance.');

if (in_array('--fixture', $argv, true)) {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $month = $date->format('Y-m');
    [$historical, $approved, $unmarked, $working] = array_map(static fn (string $day): string => "$month-$day", ['05', '06', '07', '08']);
    foreach ([$historical, $approved, $unmarked] as $fixtureDate) {
        $save($fixtureDate);
    }
    $save($working, ['type_code' => 'D']);
    $db->prepare('INSERT INTO hub_rota_annual_leave (staff_id, shift_date) VALUES (8800, ?)')->execute([$historical]);
    $db->prepare("INSERT INTO hub_leave_requests (id, user_id, leave_year, start_date, end_date, requested_days, status)
        VALUES (802, 2, ?, ?, ?, 1, 'approved')")->execute([$year, $approved, $approved]);
    $db->prepare('INSERT INTO hub_leave_request_days VALUES (802, ?, 0)')->execute([$approved]);
    $data = $rota->month($month, $manager);
    require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';
    $user = $manager;
    $activePage = 'rota';
    $rotaLayout = getenv('ERC_ROTA_FIXTURE_LAYOUT') ?: 'classic';
    ob_start();
    require dirname(__DIR__) . '/views/rota.php';
    $html = ob_get_clean();
    echo json_encode(compact('data', 'html', 'historical', 'approved', 'unmarked', 'working'), JSON_THROW_ON_ERROR);
    exit;
}

echo "Annual Rota leave passed: historical records, approvals, opt-in, refunds, duplicate prevention, audit rollback, powers, and replenishment.\n";
