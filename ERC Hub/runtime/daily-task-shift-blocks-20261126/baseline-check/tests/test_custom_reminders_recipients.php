<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/CustomNotificationRepository.php';

use ERCHub\CustomNotificationRepository;
use ERCHub\NotificationRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
@ $db->sqliteCreateFunction('GET_LOCK', static fn (): int => 1);
@ $db->sqliteCreateFunction('RELEASE_LOCK', static fn (): int => 1);
@ $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
@ $db->sqliteCreateFunction('FIELD', static function (string $value, string ...$choices): int {
    $position = array_search($value, $choices, true);
    return $position === false ? 0 : $position + 1;
});
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, initials TEXT, avatar_colour TEXT, active INTEGER)');
$db->exec("INSERT INTO users VALUES (1, 'one', 'One', '', '', 1), (2, 'two', 'Two', '', '', 1), (3, 'three', 'Three', '', '', 1)");
$db->exec('CREATE TABLE hub_custom_notification_schedules (
    id INTEGER PRIMARY KEY AUTOINCREMENT, recipient_user_id INTEGER, title TEXT, message TEXT,
    source_date TEXT, source_staff_id INTEGER, source_label TEXT, start_at TEXT, end_on TEXT,
    frequency TEXT, interval_days INTEGER, status TEXT, next_run_at TEXT, last_scheduled_at TEXT,
    last_sent_at TEXT, sent_count INTEGER DEFAULT 0, created_by_user_id INTEGER, updated_by_user_id INTEGER,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec('CREATE TABLE hub_custom_notification_recipients (
    schedule_id INTEGER NOT NULL, user_id INTEGER NOT NULL, PRIMARY KEY (schedule_id, user_id)
)');
$db->exec('CREATE TABLE hub_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT, title TEXT, message TEXT,
    link_url TEXT, actor_user_id INTEGER
)');

$zone = new DateTimeZone('Europe/London');
$repo = new CustomNotificationRepository($db, new NotificationRepository($db), $zone);
$actor = ['id' => 1, 'position' => 'Administrator'];
$start = new DateTimeImmutable('now', $zone);
$payload = [
    'recipient_user_ids' => [1, 2],
    'title' => 'Team reminder',
    'message' => 'Check the handover.',
    'start_at_local' => $start->format('Y-m-d\TH:i'),
    'end_on' => $start->format('Y-m-d'),
    'frequency' => 'once',
];
$created = $repo->save(null, $payload, $actor);
if ($created['recipient_user_ids'] !== [1, 2]
    || count($repo->overview()['schedules']) !== 1) {
    throw new RuntimeException('The multi-recipient schedule was not saved or listed.');
}
$updated = $repo->save($created['id'], array_replace($payload, ['recipient_user_ids' => [1, 3]]), $actor);
if ($updated['recipient_user_ids'] !== [1, 3]) {
    throw new RuntimeException('Editing recipients did not update the schedule.');
}
try {
    $repo->save(null, array_replace($payload, ['recipient_user_ids' => [1, 1]]), $actor);
    throw new RuntimeException('Duplicate recipients were accepted.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Duplicate recipients were accepted.') {
        throw $error;
    }
}
if ($repo->processDue() !== 2) {
    throw new RuntimeException('The schedule did not deliver one notification to each recipient.');
}
$sent = array_map('intval', $db->query('SELECT user_id FROM hub_notifications ORDER BY user_id')->fetchAll(PDO::FETCH_COLUMN));
if ($sent !== [1, 3]) {
    throw new RuntimeException('A reminder was duplicated or delivered to the wrong account.');
}

$db->prepare('INSERT INTO hub_custom_notification_schedules
    (recipient_user_id, title, message, start_at, end_on, frequency, interval_days, status, next_run_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        2, 'Older reminder', 'Saved before recipient lists existed.', gmdate('Y-m-d H:i:s'),
        $start->format('Y-m-d'), 'once', 1, 'paused', null,
    ]);
$legacy = array_values(array_filter($repo->overview()['schedules'],
    static fn (array $schedule): bool => $schedule['title'] === 'Older reminder'));
if (count($legacy) !== 1 || $legacy[0]['recipient_user_ids'] !== [2]) {
    throw new RuntimeException('Existing single-recipient reminders stopped loading.');
}
$db->prepare('INSERT INTO hub_custom_notification_schedules
    (recipient_user_id, title, message, start_at, end_on, frequency, interval_days, status, next_run_at)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
        2, 'Older active reminder', 'Still has one recipient.', gmdate('Y-m-d H:i:s'),
        $start->format('Y-m-d'), 'once', 1, 'active', gmdate('Y-m-d H:i:s'),
    ]);
if ($repo->processDue() !== 1
    || (int) $db->query('SELECT COUNT(*) FROM hub_notifications WHERE user_id = 2')->fetchColumn() !== 1) {
    throw new RuntimeException('An existing single-recipient reminder was not delivered.');
}

$yearlyStart = $start->modify('first day of last month')->setTime(9, 0);
$yearlyNext = $yearlyStart->modify('+1 year');
$yearly = $repo->save(null, array_replace($payload, [
    'title' => 'Yearly reminder',
    'start_at_local' => $yearlyStart->format('Y-m-d\TH:i'),
    'end_on' => $yearlyNext->format('Y-m-d'),
    'frequency' => 'yearly',
]), $actor);
$yearlyNextLocal = $yearlyNext->format('Y-m-d\TH:i');
if ($yearly['frequency'] !== 'yearly' || $yearly['next_run_at'] !== $yearlyNextLocal) {
    throw new RuntimeException('A yearly reminder must schedule the next anniversary at the original local time.');
}
$db->prepare('UPDATE hub_custom_notification_schedules SET next_run_at = start_at WHERE id = ?')->execute([$yearly['id']]);
if ($repo->processDue() !== 2 || $repo->processDue() !== 0) {
    throw new RuntimeException('A due yearly reminder must notify each recipient once.');
}
$rescheduled = array_column($repo->overview()['schedules'], null, 'id')[$yearly['id']];
if ($rescheduled['sent_count'] !== 1 || $rescheduled['next_run_at'] !== $yearlyNextLocal) {
    throw new RuntimeException('Delivery must keep the next anniversary, including on the stop date.');
}

$nextOccurrence = new ReflectionMethod($repo, 'nextOccurrence');
$leapStart = new DateTimeImmutable('2024-02-29 09:30', $zone);
foreach ([
    ['2024-02-29 09:30:00', '2028-02-29', '2025-02-28 09:30:00'],
    ['2026-03-01 00:00:00', '2028-02-29', '2027-02-28 09:30:00'],
    ['2027-02-28 09:30:00', '2028-02-29', '2028-02-29 09:30:00'],
    ['2027-02-28 09:30:00', '2028-02-28', null],
] as [$cutoff, $stop, $expected]) {
    $actual = $nextOccurrence->invoke($repo, $leapStart, $stop, 'yearly', 1, new DateTimeImmutable($cutoff, new DateTimeZone('UTC')));
    if ($actual !== $expected) {
        throw new RuntimeException('A leap-day reminder must honour its anniversary and stop date after ' . $cutoff . '.');
    }
}

echo "Multi-recipient and yearly reminder checks passed.\n";
