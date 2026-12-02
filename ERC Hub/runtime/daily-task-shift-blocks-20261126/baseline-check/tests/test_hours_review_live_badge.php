<?php

declare(strict_types=1);

ob_start();
require __DIR__ . '/test_hours_tracker_adjustments.php';
ob_end_clean();
require dirname(__DIR__) . '/src/LiveUpdateRepository.php';

function badgeLiveCheck(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$db->exec("CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER DEFAULT 0, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("INSERT INTO users (id,username,display_name,active,position) VALUES
    (4,'second-admin','Second Administrator',1,'Administrator'),(5,'manager','Balance Manager',1,'Manager'),
    (6,'inactive-admin','Inactive Administrator',0,'Administrator')");
$live = new ERCHub\LiveUpdateRepository($db);
$notifications = new ERCHub\NotificationRepository($db, $live);
$tracker = new ERCHub\HoursTrackerRepository($db, $notifications, 'Europe/London');
$payload = ['relationship' => 'company_owes_me', 'entry_type' => 'earned', 'minutes' => 60,
    'occurred_on' => date('Y-m-d'), 'note' => 'Isolated badge update fixture'];
$revisions = static fn (): array => [$live->revision('notifications-1'), $live->revision('notifications-4')];
$alertsFor = static function (int $id) use ($db): int {
    $query = $db->prepare('SELECT COUNT(*) FROM hub_notifications WHERE user_id = ?');
    $query->execute([$id]); return (int) $query->fetchColumn();
};
$beforeCount = $tracker->reviewCount($admin);
$created = $tracker->create($alice, $payload);
badgeLiveCheck($tracker->reviewCount($admin) === $beforeCount + 1 && min($revisions()) > 0, 'Submitting must refresh every active administrator’s live count.');
badgeLiveCheck($live->revision('notifications-5') === 0 && $live->revision('notifications-6') === 0, 'Managers and inactive administrators must not get approval-count updates.');
$before = $revisions(); $alerts = $alertsFor(4);
$tracker->review($created['id'], 'approved', '', $admin);
badgeLiveCheck($revisions()[0] > $before[0] && $revisions()[1] > $before[1], 'Approvals must wake both the approving administrator and other administrators.');
badgeLiveCheck($alertsFor(4) === $alerts && $tracker->reviewCount($admin) === $beforeCount, 'Badge refreshes must not create extra notification alerts.');

$created = $tracker->create($alice, $payload);
$before = $revisions(); $alerts = $alertsFor(4);
$tracker->withdraw($created['id'], $alice);
badgeLiveCheck($revisions()[0] > $before[0] && $revisions()[1] > $before[1] && $alertsFor(4) === $alerts, 'Withdrawal must update reviewers without extra alerts.');

$before = $revisions(); $ownAlerts = $alertsFor(1);
$self = $tracker->create($admin, $payload);
badgeLiveCheck($revisions()[0] > $before[0] && $revisions()[1] > $before[1] && $alertsFor(1) === $ownAlerts, 'Self-submission must update the submitting administrator’s badge without a self-notification.');
$before = $revisions();
$tracker->review($self['id'], 'declined', 'Fixture correction needed', ['id' => 4, 'position' => 'Administrator']);
badgeLiveCheck($revisions()[0] > $before[0] && $revisions()[1] > $before[1], 'Declines must also refresh every administrator.');

$created = $tracker->create($alice, $payload);
$before = $revisions(); $count = $tracker->reviewCount($admin);
$db->exec("CREATE TRIGGER reject_reviewer_refresh BEFORE UPDATE ON hub_live_revisions WHEN NEW.channel = 'notifications-4'
    BEGIN SELECT RAISE(ABORT, 'fixture live failure'); END");
try { $tracker->withdraw($created['id'], $alice); throw new RuntimeException('Expected the injected live-update failure.'); } catch (PDOException) {}
badgeLiveCheck($revisions() === $before && $tracker->reviewCount($admin) === $count && !$db->inTransaction(), 'A failed live refresh must roll back the count change and earlier revision updates together.');
echo "Hours Tracker live approval badges: submissions, self-submissions, approvals, declines, withdrawals, administrator scope, no extra alerts, and atomic rollback passed.\n";
