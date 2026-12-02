<?php

declare(strict_types=1);

require __DIR__ . '/test_hours_tracker_adjustments.php';

use ERCHub\HoursTrackerRepository;
use ERCHub\NotificationRepository;

$clockNow = new DateTimeImmutable('2030-06-14 13:00:00', new DateTimeZone('Europe/London'));
$base = $clockNow->setTime(0, 0);
$future = $base->modify('+7 days')->format('Y-m-d');
$repo = new HoursTrackerRepository($db, new NotificationRepository($db), 'Europe/London',
    static function () use (&$clockNow): DateTimeImmutable { return $clockNow; });
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$snapshot = static fn (): array => array_map(static fn (string $table): array => $db->query('SELECT * FROM ' . $table . ' ORDER BY 1')->fetchAll(),
    ['hub_leave_hours_entries', 'hub_leave_hours_cancellations', 'hub_notifications', 'rota_audit_log', 'hub_rota_hours_deductions', 'rota_entries']);
$reject = static function (Closure $operation) use ($snapshot, $check, $db): void {
    $before = $snapshot();
    try { $operation(); throw new LogicException('An invalid cancellation was accepted.'); }
    catch (InvalidArgumentException) { }
    $check(!$db->inTransaction() && $snapshot() === $before, 'A rejected cancellation changed the ledger, audit, notifications or rota.');
};
$balances = static fn (): array => [$repo->overview($alice)['balances'], $repo->overview(['id'=>3,'position'=>'ERC'])['balances'],
    $repo->overview($admin)['all_balances']];
$baseline = $balances();
$pending = $repo->create($alice, ['relationship'=>'company_owes_me', 'entry_type'=>'earned', 'minutes'=>60,
    'occurred_on'=>$future, 'note'=>'Unapproved future claim']);
$claim = $repo->create($alice, ['relationship'=>'colleague_owes_me', 'counterparty_id'=>3, 'entry_type'=>'earned', 'minutes'=>30,
    'occurred_on'=>$future, 'note'=>'Preserve the original explanation']);
$repo->review($claim['id'], 'approved', 'Preserve the original approval note', $admin);
$add = $repo->adjust($admin, ['creditor_user_id'=>2, 'direction'=>'add', 'minutes'=>90, 'occurred_on'=>$future, 'reason'=>'Future company cover']);
$remove = $repo->adjust($admin, ['creditor_user_id'=>2, 'direction'=>'remove', 'minutes'=>20, 'occurred_on'=>$future, 'reason'=>'Future company deduction']);
$repayment = $repo->create($alice, ['relationship'=>'colleague_owes_me', 'counterparty_id'=>3, 'entry_type'=>'repaid', 'minutes'=>20,
    'occurred_on'=>$future, 'note'=>'Future repayment']);
$repo->review($repayment['id'], 'approved', '', $admin);
$check($balances() === $baseline, 'Scheduling changed a current balance.');
foreach ([$alice, ['id'=>3,'position'=>'ERC','can_manage_leave_balances'=>true],
    ['id'=>1,'position'=>'Observer','can_manage_leave_balances'=>true]] as $actor) {
    $reject(fn () => $repo->cancelScheduled($claim['id'], $actor));
}
$reject(fn () => $repo->cancelScheduled(999999, $admin));
$reject(fn () => $repo->cancelScheduled($pending['id'], $admin));
$reject(fn () => $repo->cancelScheduled($ownClaim['id'], $admin));

foreach ([$claim, $add, $remove, $repayment] as $item) {
    $raw = $db->query('SELECT * FROM hub_leave_hours_entries WHERE id=' . $item['id'])->fetch();
    $beforeNotifications = (int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn();
    $cancelled = $repo->cancelScheduled($item['id'], $admin);
    $check($cancelled['status'] === 'cancelled' && !$cancelled['is_scheduled']
        && $cancelled['cancelled_by_user_id'] === 1 && $cancelled['cancelled_by_name'] === 'Admin'
        && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $cancelled['cancelled_at']) === 1,
        'Cancellation lost the status, actor or UTC timestamp.');
    $after = $db->query('SELECT * FROM hub_leave_hours_entries WHERE id=' . $item['id'])->fetch();
    unset($raw['status'], $raw['updated_at'], $after['status'], $after['updated_at']);
    $check($raw === $after, 'Cancelling rewrote the original amount, effective date, explanation or approval.');
    $check(!in_array($item['id'], array_column($repo->overview($admin)['all_scheduled_entries'], 'id'), true), 'A cancelled entry remained scheduled.');
    $history = array_values(array_filter($repo->overview($alice)['entries'], static fn (array $entry): bool => $entry['id'] === $item['id']));
    $check(count($history) === 1 && $history[0]['status'] === 'cancelled', 'The entry disappeared from participant history.');
    $trail = $repo->overview($admin)['audit_trail'];
    $event = array_values(array_filter($trail, static fn (array $event): bool => $event['key'] === 'cancellation:' . $item['id']));
    $check(count($event) === 1 && $event[0]['entry']['cancelled_by_user_id'] === 1, 'The cancellation was missing or duplicated in the administrator audit.');
    if (str_starts_with($item['entry_type'], 'adjust_')) {
        $check(in_array('adjustment:' . $item['id'], array_column($trail, 'key'), true), 'Cancelling erased the original adjustment audit.');
    }
    $messages = $db->query('SELECT * FROM hub_notifications ORDER BY id LIMIT -1 OFFSET ' . $beforeNotifications)->fetchAll();
    $expected = $item['debtor_user_id'] === null ? [2] : [2, 3];
    $recipients = array_map('intval', array_column($messages, 'user_id')); sort($recipients);
    $check($recipients === $expected && count(array_unique($recipients)) === count($recipients), 'Participants were not notified exactly once, or the actor notified themselves.');
    foreach ($messages as $message) $check($message['title'] === 'Scheduled hours cancelled' && str_contains($message['message'], $future), 'The notification did not identify cancellation and its effective date.');
    $check($balances() === $baseline, 'Cancelling a scheduled entry changed a current balance.');
    $reject(fn () => $repo->cancelScheduled($item['id'], $admin));
    $reject(fn () => $repo->review($item['id'], 'approved', '', $admin));
}
$check($repo->overview($alice)['audit_trail'] === [] && $repo->overview(['id'=>3,'position'=>'ERC','can_manage_leave_balances'=>true])['audit_trail'] === [], 'Cancellation audit data leaked to non-administrators.');
$repo->withdraw($pending['id'], $alice);
$reject(fn () => $repo->cancelScheduled($pending['id'], $admin));

// All Rota kinds and directions use this same cancellation without changing the shift or its link.
$db->exec("INSERT INTO rota_staff (id,display_name) VALUES (99,'Alice')");
$db->exec("INSERT INTO rota_staff_assignments (id,staff_id,user_id,display_name,starts_on) VALUES (99,99,2,'Alice','1900-01-01')");
$db->exec("INSERT INTO rota_shift_types (id,code,name) VALUES (99,'D','Day'),(100,'DO','Days owed'),(101,'OFF','Rest day')");
$db->exec("INSERT INTO rota_entries (staff_id,shift_date,shift_type_id,extra_duty,shift_swap,pattern_changed,note)
    VALUES (99,'$future',99,1,1,1,'Keep the original shift and note')");
$rotaAdmin = $admin + ['username'=>'admin', 'can_edit_rota'=>true];
foreach (HoursTrackerRepository::rotaHoursModes() as $kind => $mode) {
    $typeId = ['rota_do' => 100, 'rota_off' => 101][$kind] ?? 99;
    $db->exec('UPDATE rota_entries SET shift_type_id=' . $typeId . ' WHERE staff_id=99');
    foreach (['add'=>$mode['increase'], 'remove'=>$mode['deduct']] as $direction => $type) {
        if ($type === null) continue;
        $before = $repo->rotaHours(99, $future, $rotaAdmin, $kind);
        $saved = $repo->saveRotaHours(['staff_id'=>99,'date'=>$future,'entry_id'=>$before['entry_id'],
            'debtor_user_id'=>null,'minutes'=>30,'direction'=>$direction], $rotaAdmin, $kind);
        $rotaBefore = [$db->query('SELECT * FROM rota_entries')->fetchAll(), $db->query('SELECT * FROM hub_rota_hours_deductions')->fetchAll()];
        $revision = (int) $db->query("SELECT MAX(id) FROM rota_audit_log WHERE shift_date='$future'")->fetchColumn();
        $repo->cancelScheduled($saved['entry_id'], $admin);
        $lastAudit = $db->query('SELECT id, action, staff_id, shift_date FROM rota_audit_log ORDER BY id DESC LIMIT 1')->fetch();
        $check($lastAudit['id'] > $revision && $lastAudit['action'] === 'rota_scheduled_hours_cancelled'
            && (int) $lastAudit['staff_id'] === 99 && $lastAudit['shift_date'] === $future, 'Cancelling linked hours did not wake the affected Rota.');
        $auditKeys = array_column($repo->overview($admin)['audit_trail'], 'key');
        $check(in_array('cancellation:' . $saved['entry_id'], $auditKeys, true) && !in_array('rota:' . $lastAudit['id'], $auditKeys, true),
            'A scheduled Rota cancellation should appear once in the Hours Tracker audit.');
        $check([$db->query('SELECT * FROM rota_entries')->fetchAll(), $db->query('SELECT * FROM hub_rota_hours_deductions')->fetchAll()] === $rotaBefore, 'Cancellation changed a shift, note or rota link.');
        $check($repo->rotaHours(99, $future, $rotaAdmin, $kind)['minutes'] === 0, 'Cancelled Rota hours still appeared as active.');
        $check($balances() === $baseline, 'Cancelled Rota hours changed a current balance.');
    }
}

// Both the ledger and its audit/notifications must roll back on failure.
$rollback = $repo->adjust($admin, ['creditor_user_id'=>2,'direction'=>'add','minutes'=>1,'occurred_on'=>$future,'reason'=>'Atomic cancellation']);
foreach (["CREATE TEMP TRIGGER cancellation_failure BEFORE INSERT ON hub_leave_hours_cancellations BEGIN SELECT RAISE(ABORT,'Audit failure'); END",
    "CREATE TEMP TRIGGER cancellation_failure BEFORE INSERT ON hub_notifications WHEN NEW.title='Scheduled hours cancelled' BEGIN SELECT RAISE(ABORT,'Notification failure'); END"] as $trigger) {
    $before = $snapshot(); $db->exec($trigger);
    try { $repo->cancelScheduled($rollback['id'], $admin); throw new LogicException('An incomplete cancellation was committed.'); }
    catch (PDOException) { }
    $check(!$db->inTransaction() && $snapshot() === $before, 'A failure partially cancelled hours or left an audit/notification behind.');
    $db->exec('DROP TRIGGER cancellation_failure');
}
$repo->cancelScheduled($rollback['id'], $admin);
$clockNow = new DateTimeImmutable($future . ' 00:00:00', new DateTimeZone('Europe/London'));
$check($balances() === $baseline && $repo->overview($admin)['all_scheduled_entries'] === [], 'Cancelled hours applied when the effective date arrived.');

// Midnight is based on the Hub timezone, not the browser or database timezone.
$tomorrow = $clockNow->modify('+1 day')->format('Y-m-d');
$boundary = $repo->adjust($admin, ['creditor_user_id'=>2,'direction'=>'add','minutes'=>1,'occurred_on'=>$tomorrow,'reason'=>'Midnight boundary']);
$clockNow = (new DateTimeImmutable($tomorrow, new DateTimeZone('Europe/London')))->modify('-1 second');
$check(in_array($boundary['id'], array_column($repo->overview($admin)['all_scheduled_entries'], 'id'), true), 'An entry stopped being scheduled before local midnight.');
$clockNow = $clockNow->modify('+1 second');
$reject(fn () => $repo->cancelScheduled($boundary['id'], $admin));
$check(!in_array($boundary['id'], array_column($repo->overview($admin)['all_scheduled_entries'], 'id'), true), 'An effective entry stayed in Scheduled.');

echo "Hours cancellations: administrator-only, all ledger/Rota kinds, future-date guard, retained approval/history/audit, participant alerts, no balance/shift changes, repeat protection and atomic rollback passed.\n";
