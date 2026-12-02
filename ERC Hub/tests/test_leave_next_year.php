<?php

declare(strict_types=1);

require __DIR__ . '/leave-working-shifts-fixture.php';

@$db->sqliteCreateFunction('FIELD', static function (string $value, string ...$choices): int {
    $position = array_search($value, $choices, true);
    return $position === false ? 0 : $position + 1;
});
@$db->sqliteCreateFunction('GET_LOCK', static fn (): int => 1);
@$db->sqliteCreateFunction('RELEASE_LOCK', static fn (): int => 1);

$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$accountId = 2;
$today = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
$currentYear = (int) $today->format('Y');
$year = $currentYear + 1;
$next = $year + 1;
$assert = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$reject = static function (callable $action, string $message) use ($assert, $db): void {
    try {
        $action();
    } catch (InvalidArgumentException $error) {
        $assert(str_contains($error->getMessage(), $message) && !$db->inTransaction(), $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected a rejection containing '$message'.");
};
$balance = static fn (int $balanceYear): array => $leave->balanceHistory($accountId, $balanceYear)['balance'];
$dates = ['start_date' => "$year-05-10", 'end_date' => "$year-05-15"];
$holiday = ['bank_holiday_dates' => ["$year-05-12"]];
$db->prepare('INSERT INTO hub_leave_entitlements (user_id, leave_year, allowance_days, used_days) VALUES (2, ?, 5, 1), (2, ?, 10, 1)')
    ->execute([$year, $next]);
$db->prepare("INSERT INTO rota_bank_holidays (holiday_date, title) VALUES (?, 'Fixture holiday')")->execute($holiday['bank_holiday_dates']);
$shift = $db->prepare("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (8800, ?, 1, 'D')");
foreach (range(10, 15) as $day) {
    $shift->execute(["$year-05-$day"]);
}
$other = $leave->createRequest($accountId, ['start_date' => "$next-06-01", 'end_date' => "$next-06-03"]);

$browserPreview = $leave->previewRequest($dates, $accountId);
$checkedPreview = $leave->previewRequest($dates + $holiday, $accountId);
$ordinary = $browserPreview['allocation'];
$allocation = $checkedPreview['allocation'];
$assert($allocation['year_days'] === 4.0 && $allocation['next_year_days'] === 2.0
    && $allocation['next_year_available_days'] === 6.0 && $allocation['can_use_next_year'],
    'Preview must show the exact shortage after using the booking year and honour next-year reservations.');
$assert($ordinary['next_year_days'] === 1.0, 'Only a selected Bank Holiday should increase the advance.');
$payload = $dates + $holiday + ['use_next_year' => true, 'allocation_token' => $allocation['token']];
$reject(fn () => $leave->createRequest($accountId, $dates + $holiday), 'currently available');
$reject(fn () => $leave->createRequest($accountId, $dates + $holiday + ['use_next_year' => 'true']), 'currently available');
$reject(fn () => $leave->createRequest($accountId, array_replace($payload, ['allocation_token' => $ordinary['token']])), 'balances changed');
$assert($balance($year)['pending_days'] === 0.0 && $balance($next)['pending_days'] === 3.0,
    'Looking at the allocation or failing validation must never reserve any dates.');

$request = $leave->createRequest($accountId, $payload);
$id = $request['id'];
$assert($request['requested_days'] === 6.0 && $request['leave_year_days'] === 4.0 && $request['next_year_days'] === 2.0,
    'The employee’s explicit consent must record the agreed split.');
$assert($balance($year)['pending_days'] === 4.0 && $balance($next)['pending_days'] === 5.0
    && $balance($next)['used_days'] === 1.0, 'Pending reservations must affect each year without spending leave yet.');
$admin = $leave->adminOverview($next);
$accounts = array_column($admin['balances'], null, 'id');
$assert($accounts[$accountId]['available_days'] === 4.0, 'Admin and personal balances must count next-year advances as reservations.');
$reject(fn () => $leave->createRequest($accountId, ['start_date' => "$next-07-01", 'end_date' => "$next-07-05"]), 'currently available');

if (in_array('--fixture', $argv, true)) {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    function hub_avatar_style(array $person): string { return ''; }
    function hub_initials(array $person): string { return 'QA'; }

    $borrowedRequest = $request;
    $user = ['id' => $accountId, 'position' => 'ERC'];
    $leaveData = $leave->overview($accountId, $year);
    ob_start();
    require dirname(__DIR__) . '/views/leave.php';
    $personalHtml = ob_get_clean();
    $user = $manager + ['can_review_leave' => true, 'can_manage_leave_balances' => true];
    $adminData = [
        'tests' => ['tests' => [], 'questions' => [], 'assignments' => [], 'users' => []],
        'leave' => $admin,
        'people' => [],
        'permissions' => null,
    ];
    $_GET['tab'] = 'leave';
    ob_start();
    require dirname(__DIR__) . '/views/admin.php';
    $adminHtml = ob_get_clean();
    $request = $borrowedRequest;
    echo json_encode(compact('personalHtml', 'adminHtml', 'year', 'next', 'request', 'dates', 'browserPreview', 'checkedPreview'), JSON_THROW_ON_ERROR);
    exit;
}

$reject(fn () => $leave->review($id, 'approved', '', $manager), 'confirm the next-year');
$reject(fn () => $leave->withdraw($id, (int) $manager['id']), 'Only one of your pending');
$reject(fn () => $leave->review($id, 'conditional', 'Cover confirmed', $manager, 'old-token'), 'confirm the next-year');
$nextLimit = $db->prepare('UPDATE hub_leave_entitlements SET allowance_days = ? WHERE user_id = 2 AND leave_year = ?');
$nextLimit->execute([2, $next]);
$reject(fn () => $leave->review($id, 'approved', '', $manager, $request['advance_token']), "in $next");
$assert($balance($year)['used_days'] === 1.0 && $leave->rotaLeaveStates($dates['start_date'], $dates['end_date']) === [],
    'Approval must roll back both balances and the Rota when the advance runs out.');
$nextLimit->execute([10, $next]);

$conditional = $leave->review($id, 'conditional', 'Cover confirmed', $manager, $request['advance_token']);
$assert($conditional['status'] === 'conditional' && $balance($next)['pending_days'] === 5.0, 'Conditional approval must retain both reservations.');
$approved = $leave->respondToConditional($id, $accountId, 'accept', ['id' => $accountId, 'username' => 'reader']);
$assert($approved['status'] === 'approved' && $balance($year)['used_days'] === 5.0 && $balance($next)['used_days'] === 3.0
    && $balance($next)['advance_used_days'] === 2.0 && $balance($next)['pending_days'] === 3.0,
    'Final approval must convert each reservation into a charge exactly once.');
$assert(count($leave->rotaLeaveStates($dates['start_date'], $dates['end_date'], 8800)) === 6, 'All six actual dates must be marked on the Rota.');
$decisions = array_column($leave->adminOverview($year)['requests'], 'decision_balances', 'id');
$assert($decisions[$id] === [$year => ['before' => 4.0, 'after' => 0.0], $next => ['before' => 9.0, 'after' => 7.0]],
    'Review must show the separate audited balances for a split approval.');
$reject(fn () => $leave->respondToConditional($id, $accountId, 'accept', ['id' => $accountId, 'username' => 'reader']), 'no longer awaiting');

$leave->replenishEveryone($next, $manager);
$assert($balance($next)['remaining_days'] === 26.0 && $balance($next)['pending_days'] === 3.0,
    'Replenishment must retain both advance usage and pending reservations.');
$cancelled = $leave->cancelApproved($id, '', $manager);
$assert($cancelled['restored_rota_cells'] === 6 && $balance($year)['remaining_days'] === 4.0 && $balance($next)['remaining_days'] === 28.0
    && $balance($next)['advance_used_days'] === 0.0, 'Cancellation must return each portion to its original allowance after renewal.');
foreach ([$year => [4.0, -4.0], $next => [2.0, -2.0]] as $auditYear => $amounts) {
    $history = $leave->balanceHistory($accountId, $auditYear)['history'];
    $entries = array_filter($history, static fn (array $entry): bool => $entry['leave_request_id'] === $id);
    $assert(array_column($entries, 'amount_days') === $amounts, 'Both debits and refunds must be audited against their own year.');
}
$leave->withdraw($other['id'], $accountId);

$withdrawn = $leave->createRequest($accountId, $payload);
$leave->withdraw($withdrawn['id'], $accountId);
$declined = $leave->createRequest($accountId, $payload);
$leave->review($declined['id'], 'declined', '', $manager);
$assert($balance($year)['pending_days'] === 0.0 && $balance($next)['pending_days'] === 0.0, 'Withdrawals and declines must release both years.');

$db->prepare("INSERT INTO hub_leave_replenishment_schedules (user_id, allowance_days, next_run_at, carry_over, recurring_annually, status)
    VALUES (2, 1.5, ?, 0, 0, 'active')")->execute(["$next-01-02 00:00:00"]);
$unfunded = $leave->previewRequest($dates + $holiday, $accountId)['allocation'];
$assert(!$unfunded['can_use_next_year'] && $unfunded['next_year_available_days'] === 1.5, 'A smaller scheduled allotment must limit the advance.');
$reject(fn () => $leave->createRequest($accountId, $payload), 'currently available');

$db->prepare("UPDATE hub_leave_replenishment_schedules SET next_run_at = ?, allowance_days = 22 WHERE user_id = 2")
    ->execute([$today->setTime(0, 0)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
$leave->overview($accountId, $currentYear);
$db->prepare('UPDATE hub_leave_entitlements SET used_days = 6, advance_used_days = 2.5 WHERE user_id = 2 AND leave_year = ?')->execute([$currentYear]);
$assert($leave->processDueReplenishments() === 1 && $balance($currentYear)['remaining_days'] === 19.5,
    'Scheduled renewal must retain existing advance charges.');

echo "Advance leave passed: opt-in, split reservations, holiday selection, approval, Rota, audit, renewal and refunds.\n";
