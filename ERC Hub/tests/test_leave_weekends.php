<?php
declare(strict_types=1);
require __DIR__.'/leave-working-shifts-fixture.php';
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$checkWeekend = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$expectWeekendFailure = static function (callable $operation, string $part) use ($checkWeekend, $db): void {
    try { $operation(); } catch (InvalidArgumentException $error) {
        $checkWeekend(str_contains($error->getMessage(), $part), 'Unexpected validation: ' . $error->getMessage());
        $checkWeekend(!$db->inTransaction(), 'Validation left a transaction open.');
        return;
    }
    throw new RuntimeException('Expected validation: ' . $part);
};
$period = static fn (string $start, string $end): array => ['periods' => [['start_date' => $start, 'end_date' => $end]]];
$weekend = $period('2026-10-24', '2026-10-25');
$checkWeekend($leave->previewRequest($weekend)['ordinary_leave_days'] === 2, 'A Saturday-Sunday request must preview as two days, including the DST change.');
foreach (['2026-10-24', '2026-10-25'] as $date) {
    $checkWeekend($leave->previewRequest($period($date, $date))['ordinary_leave_days'] === 1, 'A single weekend day must be bookable.');
}
$checkWeekend($leave->previewRequest($period('2026-10-19', '2026-10-25'))['ordinary_leave_days'] === 7, 'A whole week must include its weekend days.');
$split = ['periods' => [['start_date' => '2026-10-17', 'end_date' => '2026-10-17'], ['start_date' => '2026-10-18', 'end_date' => '2026-10-18']]];
$checkWeekend($leave->previewRequest($split)['ordinary_leave_days'] === 2, 'Separate weekend date blocks must use the same calculation.');
$prior = $db->query('SELECT * FROM hub_leave_requests WHERE id=100')->fetch();
$priorDays = $db->query('SELECT * FROM hub_leave_request_days WHERE request_id=100')->fetchAll();
$originalShifts = $db->query('SELECT * FROM rota_entries WHERE staff_id=8800 ORDER BY shift_date')->fetchAll();
$request = $leave->createRequest(2, $weekend + ['reason' => 'Weekend leave regression']);
$checkWeekend($request['requested_days'] === 2.0 && $request['status'] === 'pending', 'Weekend-only leave must submit successfully.');
$savedDays = $db->query('SELECT leave_date FROM hub_leave_request_days WHERE request_id=' . $request['id'] . ' ORDER BY leave_date')->fetchAll(PDO::FETCH_COLUMN);
$checkWeekend($savedDays === ['2026-10-24', '2026-10-25'], 'The submitted request must persist both weekend dates.');
$checkWeekend(count(array_filter($request['rota_preview']['days'], static fn (array $day): bool => $day['is_requested_leave_day'])) === 2, 'Both weekend days must be marked as requested in the review snapshot.');
$expectWeekendFailure(fn () => $leave->createRequest(2, $weekend), 'already covered');
$approved = $leave->review($request['id'], 'approved', '', $manager);
$checkWeekend($approved['status'] === 'approved' && (float) $db->query('SELECT used_days FROM hub_leave_entitlements WHERE user_id=2')->fetchColumn() === 3.0, 'Approval must charge exactly two new leave days.');
$checkWeekend((int) $db->query("SELECT COUNT(*) FROM rota_entries WHERE staff_id=8800 AND display_code='L' AND confirmed=1")->fetchColumn() === 2, 'Approval must set both weekend rota shifts to confirmed leave.');
$cancelled = $leave->cancelApproved($request['id'], 'Regression cancellation', $manager);
$checkWeekend($cancelled['status'] === 'cancelled' && $cancelled['restored_rota_cells'] === 2, 'Cancelling must restore both weekend shifts.');
$restoredShifts = $db->query('SELECT * FROM rota_entries WHERE staff_id=8800 ORDER BY shift_date')->fetchAll();
foreach ($originalShifts as $index => $row) {
    foreach (['shift_type_id', 'display_code', 'note', 'confirmed', 'extra_duty', 'shift_swap', 'pattern_changed'] as $field) {
        $checkWeekend($restoredShifts[$index][$field] === $row[$field], 'Cancellation changed original weekend shift data.');
    }
}
$checkWeekend((float) $db->query('SELECT used_days FROM hub_leave_entitlements WHERE user_id=2')->fetchColumn() === 1.0, 'Cancellation must return the weekend days without changing prior usage.');
$checkWeekend($db->query('SELECT * FROM hub_leave_requests WHERE id=100')->fetch() === $prior
    && $db->query('SELECT * FROM hub_leave_request_days WHERE request_id=100')->fetchAll() === $priorDays, 'Existing requests must not be recalculated.');

// A deliberately marked weekend holiday uses the same explicit opt-in as weekdays.
$db->exec("INSERT INTO rota_bank_holidays (holiday_date, title) VALUES ('2026-10-31', 'Fixture weekend holiday')");
$holidayPeriod = $period('2026-10-31', '2026-11-01');
$preview = $leave->previewRequest($holidayPeriod);
$checkWeekend($preview['ordinary_leave_days'] === 1 && array_column($preview['bank_holidays'], 'date') === ['2026-10-31'], 'Weekend Bank Holidays must be offered, not silently skipped.');
$unbooked = $leave->createRequest(2, $holidayPeriod);
$checkWeekend($unbooked['requested_days'] === 1.0, 'An unbooked weekend holiday must not be charged.');
$leave->withdraw($unbooked['id'], 2);
$booked = $leave->createRequest(2, $holidayPeriod + ['bank_holiday_dates' => ['2026-10-31']]);
$checkWeekend($booked['requested_days'] === 2.0 && count($booked['booked_bank_holidays']) === 1, 'Opting into the holiday must include both days.');
$expectWeekendFailure(fn () => $leave->createRequest(2, $period('2026-10-31', '2026-10-31')), 'only unbooked Bank Holidays');
$expectWeekendFailure(fn () => $leave->createRequest(2, $weekend + ['bank_holiday_dates' => ['2026-12-25']]), 'outside');
$db->exec('UPDATE hub_leave_entitlements SET allowance_days=1 WHERE user_id=2');
$expectWeekendFailure(fn () => $leave->createRequest(2, $period('2026-11-07', '2026-11-08')), 'currently available');
echo "Weekend leave: previews, single/separate blocks, submission, dates, overlap, approval, rota sync, cancellation, balances, bank holidays and existing-request preservation passed.\n";
