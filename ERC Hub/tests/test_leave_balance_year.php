<?php

declare(strict_types=1);

require __DIR__ . '/leave-working-shifts-fixture.php';
require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';

@$db->sqliteCreateFunction('FIELD', static function (string $value, string ...$choices): int {
    $position = array_search($value, $choices, true);
    return $position === false ? 0 : $position + 1;
});

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$accountId = 2;
$currentYear = (int) (new DateTimeImmutable('today', new DateTimeZone('Europe/London')))->format('Y');
$nextYear = $currentYear + 1;
$currentBalance = $leave->overview($accountId, $currentYear)['balance'];
$currentHistory = $leave->balanceHistory($accountId, $currentYear);

$emptyHistory = $leave->balanceHistory($accountId, $nextYear + 1);
$assert($emptyHistory['balance'] === null && $emptyHistory['history'] === [], 'Viewing an unused year must show an empty history.');
$assert($db->query('SELECT COUNT(*) FROM hub_leave_entitlements WHERE leave_year = ' . ($nextYear + 1))->fetchColumn() === 0,
    'Viewing balance history must not create an entitlement.');

$addShift = $db->prepare("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code) VALUES (8800, ?, 1, 'D')");
foreach (['04', '05'] as $month) {
    foreach (range(10, 13) as $date) {
        $addShift->execute(["$nextYear-$month-$date"]);
    }
}
$april = $leave->createRequest($accountId, ['start_date' => "$nextYear-04-10", 'end_date' => "$nextYear-04-13"]);
$may = $leave->createRequest($accountId, ['start_date' => "$nextYear-05-10", 'end_date' => "$nextYear-05-13"]);
$leave->review($april['id'], 'approved', '', $manager);
$leave->review($may['id'], 'conditional', 'Confirm cover', $manager);
$reserved = $leave->balanceHistory($accountId, $nextYear);
$assert($reserved['balance']['used_days'] === 4.0 && $reserved['balance']['pending_days'] === 4.0,
    'A conditional approval must reserve its days in the request year until accepted.');
$leave->respondToConditional($may['id'], $accountId, 'accept', ['id' => $accountId, 'username' => 'reader']);
$cancelled = $leave->cancelApproved($april['id'], '', $manager);
$assert($cancelled['status'] === 'cancelled' && $cancelled['restored_rota_cells'] === 4, 'Cancelling next year’s leave must restore its original shifts.');
$assert(count($leave->rotaLeaveStates("$nextYear-05-10", "$nextYear-05-13", 8800)) === 4, 'The remaining approved request must still be linked to the Rota.');

$nextHistory = $leave->balanceHistory($accountId, $nextYear);
$assert($nextHistory['year'] === $nextYear && $nextHistory['balance']['used_days'] === 4.0
    && $nextHistory['balance']['remaining_days'] === 24.0 && $nextHistory['balance']['pending_days'] === 0.0,
    'History must show the balance after the approval and refund in the selected year.');
$assert(array_column($nextHistory['history'], 'leave_request_id') === [$april['id'], $may['id'], $april['id']]
    && array_column($nextHistory['history'], 'amount_days') === [4.0, -4.0, -4.0],
    'The selected year must contain both charges and the cancellation refund.');
$assert($leave->balanceHistory($accountId, $currentYear) === $currentHistory, 'Future leave must leave this year’s balance and history alone.');

$personal = $leave->overview($accountId, $nextYear);
$admin = $leave->adminOverview($nextYear);
$decisionBalances = array_column($admin['requests'], 'decision_balances', 'id');
$assert($decisionBalances[$may['id']] === [$nextYear => ['before' => 24.0, 'after' => 20.0]]
    && $decisionBalances[$april['id']] === [$nextYear => ['before' => 20.0, 'after' => 24.0]],
    'Review must show the recorded balances for the approval or cancellation on each card.');
$assert($decisionBalances[100] === [], 'An older approval without an audit record must have no invented balances.');
$visibleRequests = array_column($personal['requests'], 'status', 'id');
$assert(in_array($nextYear, $personal['years'], true) && $personal['years'] === $admin['years'],
    'The same years must be offered to employees and leave managers.');
$assert($visibleRequests[$april['id']] === 'cancelled' && $visibleRequests[$may['id']] === 'approved',
    'Both requests must remain in the employee’s request history.');
$assert($personal['balance']['available_days'] === 24.0 && $currentHistory['balance'] === $currentBalance,
    'The employee’s page must show the same year-specific entitlement as balance history.');

$db->exec("INSERT INTO users (id, username, display_name, position, active) VALUES
    (3, 'former', 'Former staff member', 'ERC', 0),
    (4, 'archived-empty', 'Inactive without a balance', 'ERC', 0),
    (5, 'observer', 'Active observer', 'Observer', 1),
    (6, 'former-observer', 'Inactive observer', 'Observer', 0)");
$db->prepare('INSERT INTO hub_leave_entitlements (user_id, leave_year, allowance_days, adjustment_days, used_days) VALUES (3, ?, 21, 1, 5)')
    ->execute([$nextYear]);
$inactive = array_column($leave->adminOverview($nextYear, 'inactive')['balances'], null, 'id');
$assert(array_keys($inactive) === [3, 4, 6] && $inactive[3]['remaining_days'] === 17.0
    && $inactive[4]['allowance_days'] === null && !$inactive[3]['active'],
    'The inactive filter must show recorded balances and accounts with no entitlement.');
$observers = $leave->adminOverview($nextYear, 'observers');
$assert(array_column($observers['balances'], 'id') === [5, 6] && $observers['balances'][0]['active'] && !$observers['balances'][1]['active'],
    'The Observers filter must show active and inactive Observer accounts.');
$assert(array_column($leave->adminOverview($nextYear, 'unknown')['balances'], 'id') === [1, 2],
    'The default filter must show active staff.');
$assert((int) $db->query('SELECT COUNT(*) FROM hub_leave_entitlements WHERE user_id IN (4, 6)')->fetchColumn() === 0,
    'Viewing inactive accounts must never create entitlements for them.');
$archivedHistory = $leave->balanceHistory(3, $nextYear);
$assert($archivedHistory['balance']['remaining_days'] === 17.0, 'History must load for an inactive account.');

if (in_array('--fixture', $argv, true)) {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    function hub_avatar_style(array $person): string { return ''; }
    function hub_initials(array $person): string { return 'QA'; }

    $year = in_array('--next-year', $argv, true) ? $nextYear : $currentYear;
    if (in_array('--personal', $argv, true)) {
        $user = ['id' => $accountId, 'position' => 'ERC'];
        $leaveData = $leave->overview($accountId, $year);
        require dirname(__DIR__) . '/views/leave.php';
    } else {
        $_GET['tab'] = in_array('--review', $argv, true) ? 'leave' : 'balances';
        if ($_GET['tab'] === 'leave') {
            date_default_timezone_set('Europe/London');
            $currentMonth = (new DateTimeImmutable('first day of this month'))->setTime(0, 30);
            $previousMonth = $currentMonth->modify('-1 month');
            $pastYear = $currentYear - 1;
            $archive = $leave->createRequest($accountId, ['start_date' => "$nextYear-06-18", 'end_date' => "$nextYear-06-18"]);
            $leave->review($archive['id'], 'approved', '', $manager);
            $closedArchive = $leave->createRequest($accountId, ['start_date' => "$nextYear-07-10", 'end_date' => "$nextYear-07-10"]);
            $leave->review($closedArchive['id'], 'declined', '', $manager);
            $setReviewDates = $db->prepare('UPDATE hub_leave_requests SET reviewed_at = ?, condition_responded_at = ? WHERE id = ?');
            $previousDecision = $previousMonth->format('Y-m-d') . ' 09:00:00';
            $monthStartUtc = $currentMonth->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            $setReviewDates->execute([$previousDecision, $monthStartUtc, $may['id']]);
            $setReviewDates->execute([$previousDecision, null, 100]);
            $setReviewDates->execute(["$pastYear-04-30 23:30:00", null, $archive['id']]);
            $setReviewDates->execute([$monthStartUtc, null, $april['id']]);
            $setReviewDates->execute(["$pastYear-04-30 23:30:00", null, $closedArchive['id']]);
            $reviewPeriods = [
                'currentMonth' => $currentMonth->format('F'),
                'previousMonth' => $previousMonth->format('F'),
                'previousMonthYear' => (int) $previousMonth->format('Y'),
                'archiveRequestId' => $archive['id'],
            ];
        }
        $accountFilter = in_array('--inactive', $argv, true) ? 'inactive'
            : (in_array('--observers', $argv, true) ? 'observers' : 'active');
        $user = $manager + ['can_review_leave' => true, 'can_manage_leave_balances' => true];
        $adminData = [
            'tests' => ['tests' => [], 'questions' => [], 'assignments' => [], 'users' => []],
            'leave' => $leave->adminOverview($year, $accountFilter),
            'people' => [],
            'permissions' => null,
        ];
        ob_start();
        require dirname(__DIR__) . '/views/admin.php';
        $html = ob_get_clean();
        echo json_encode(compact('html', 'accountId', 'currentYear', 'nextYear', 'currentHistory', 'nextHistory', 'archivedHistory')
            + ['reviewPeriods' => $reviewPeriods ?? null], JSON_THROW_ON_ERROR);
    }
} else {
    $june = $leave->createRequest($accountId, ['start_date' => "$nextYear-06-18", 'end_date' => "$nextYear-06-18"]);
    $leave->review($june['id'], 'approved', '', $manager);
    $setDecisionDates = $db->prepare('UPDATE hub_leave_requests SET reviewed_at = ?, condition_responded_at = ? WHERE id = ?');
    $setDecisionDates->execute(["$currentYear-02-01 09:00:00", "$currentYear-02-20 09:00:00", $may['id']]);
    $setDecisionDates->execute(["$currentYear-02-15 09:00:00", null, $june['id']]);
    $setDecisionDates->execute(["$currentYear-02-10 09:00:00", null, 100]);
    $declined = $leave->createRequest($accountId, ['start_date' => "$nextYear-07-10", 'end_date' => "$nextYear-07-10"]);
    $leave->review($declined['id'], 'declined', '', $manager);
    $setDecisionDates->execute(["$currentYear-02-12 09:00:00", null, $declined['id']]);
    $setDecisionDates->execute(["$currentYear-02-18 09:00:00", "$currentYear-02-08 09:00:00", $april['id']]);
    $withdrawn = $leave->createRequest($accountId, ['start_date' => "$nextYear-08-10", 'end_date' => "$nextYear-08-10"]);
    $leave->withdraw($withdrawn['id'], $accountId);
    $db->prepare('UPDATE hub_leave_requests SET updated_at = ? WHERE id = ?')->execute(["$currentYear-02-25 09:00:00", $withdrawn['id']]);
    $leave->adjustBalance($accountId, $nextYear, 2.0, 'Later adjustment', $manager);
    $reviewRequests = $leave->adminOverview($nextYear)['requests'];
    $decisionDates = array_column($reviewRequests, 'decision_at', 'id');
    $assert($decisionDates[$may['id']] === "$currentYear-02-20T09:00:00Z"
        && $decisionDates[$april['id']] === "$currentYear-02-18T09:00:00Z"
        && $decisionDates[$withdrawn['id']] === "$currentYear-02-25T09:00:00Z",
        'Approval, cancellation and withdrawal must expose their final decision time for month grouping.');
    $approved = array_filter($reviewRequests, static fn (array $request): bool => $request['status'] === 'approved');
    $assert(array_column($approved, 'id') === [$may['id'], $june['id'], 100],
        'Leave Review must show the newest final approvals first, including accepted conditions.');
    $closed = array_filter($reviewRequests, static fn (array $request): bool => in_array($request['status'], ['withdrawn', 'cancelled', 'declined'], true));
    $assert(array_column($closed, 'id') === [$withdrawn['id'], $april['id'], $declined['id']],
        'Closed Requests must follow the time of closure across all outcomes.');
    $recorded = array_column($closed, 'decision_balances', 'id');
    $noDebit = [$nextYear => ['before' => 23.0, 'after' => 23.0]];
    $assert($recorded[$withdrawn['id']] === $noDebit && $recorded[$declined['id']] === $noDebit
        && $recorded[$april['id']] === $decisionBalances[$april['id']],
        'Closure snapshots must preserve the balances at the time, including zero deductions and refunds.');
    echo "Leave balances, account filters, history, Rota restoration and review ordering passed.\n";
}
