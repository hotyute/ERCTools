<?php

declare(strict_types=1);

// Reuse the real rota fixture and exercise the existing notification/live
// repositories together, not a second notification implementation.
ob_start();
require __DIR__ . '/test_rota_temporary_staff.php';
ob_end_clean();
require dirname(__DIR__) . '/src/PermissionRepository.php';
require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/LiveUpdateRepository.php';

$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT, PRIMARY KEY(position_name, capability))');
$db->exec('CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT, PRIMARY KEY(user_id, capability))');
$db->exec("CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE hub_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT,
    title TEXT, message TEXT, link_url TEXT, actor_user_id INTEGER, is_read INTEGER DEFAULT 0,
    read_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("INSERT INTO users (id, username, display_name, active, position) VALUES
    (20, 'later', 'Later Occupant', 1, 'ERC'),
    (21, 'editor', 'Granted Editor', 1, 'ERC'),
    (22, 'position-editor', 'Position Editor', 1, 'Supervisor'),
    (23, 'observer', 'Observer', 1, 'Observer'),
    (24, 'revoked', 'Former Editor', 1, 'ERC'),
    (25, 'inactive', 'Inactive Admin', 0, 'Administrator'),
    (26, 'uninvolved', 'Uninvolved Admin', 1, 'Administrator'),
    (27, 'former-occupant', 'Former Occupant', 1, 'ERC'),
    (28, 'denied', 'Denied Admin', 1, 'Administrator')");
$db->exec("INSERT INTO hub_position_capabilities VALUES ('Supervisor', 'edit_rota')");
$db->exec("INSERT INTO hub_user_capabilities VALUES (21, 'edit_rota', 'grant'), (28, 'edit_rota', 'deny')");
$db->exec("INSERT INTO rota_staff (display_name, team_label) VALUES ('Notification position', 'ERC team')");
$staffId = (int) $db->lastInsertId();
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, starts_on, ends_on) VALUES
    ($staffId, 2, 'Rota Reader', '2026-10-01', '2026-10-15'),
    ($staffId, 20, 'Later Occupant', '2026-10-16', NULL)");
$permissions = new ERCHub\PermissionRepository($db);
$live = new ERCHub\LiveUpdateRepository($db);
$notifications = new ERCHub\NotificationRepository($db, $live);
$repo = new ERCHub\RotaRepository($db, 'Europe/London', true, null, $notifications);
$editor = ['id' => 22, 'username' => 'position-editor', 'display_name' => 'Position Editor', 'position' => 'Supervisor', 'can_edit_rota' => true];
$slot = ['staff_id' => $staffId, 'date' => '2026-10-07'];
$note = $repo->savePrivateNote($slot + ['content' => 'Private content must not be repeated in the notification'], $manager);
$repo->savePrivateNote($slot + ['content' => $note['content']], $editor);
$thread = $slot + ['note_id' => $note['id']];
$seed = $db->prepare('INSERT INTO rota_private_note_replies (note_id, user_id, content) VALUES (?, ?, ?)');
foreach ([21, 21, 23, 24, 25, 27, 28] as $authorId) {
    $seed->execute([$note['id'], $authorId, 'An older reply']);
}
$rows = static fn (): array => $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll();
$targetIds = static function (array $items): array {
    $ids = array_map('intval', array_column($items, 'user_id'));
    sort($ids);
    return $ids;
};
$check($rows() === [], 'Existing notes/replies were notified retroactively.');
$reply = $repo->replyToPrivateNote($thread + ['content' => 'A new private message'], $manager);
$items = $rows();
$check($targetIds($items) === [2, 21, 22], 'Recipients omitted an authorised participant or included the sender, Observer, inactive/revoked account or uninvolved manager.');
foreach ($items as $item) {
    $check($item['type'] === 'rota_private_note_reply' && (int) $item['actor_user_id'] === 1, 'Wrong notification type or actor.');
    $check($item['title'] === 'New private rota reply' && str_contains($item['message'], 'Rota Reader on 7 Oct 2026'), 'Notification does not identify the note date/person.');
    $check(!str_contains($item['message'], $note['content']) && !str_contains($item['message'], 'A new private message'), 'Private message content leaked into the notification.');
    parse_str((string) parse_url($item['link_url'], PHP_URL_QUERY), $query);
    $check(parse_url($item['link_url'], PHP_URL_PATH) === '/rota' && $query === [
        'month' => '2026-10', 'focus_date' => '2026-10-07', 'focus_staff' => (string) $staffId,
        'private_note' => (string) $note['id'],
    ], 'Notification link did not retain the saved note identity and rota date.');
    $check($live->revision($live->notificationChannel((int) $item['user_id'])) === 1, 'Recipient did not receive a live notification revision.');
}
$check($live->revision($live->notificationChannel(1)) === 0, 'Sender received a live self-notification.');
$check($notifications->summaryForUser(2)['module_counts'] === ['rota' => 1], 'Notification did not use the shared rota navigation/bell counters.');
$repo->replyToPrivateNote($thread + ['content' => 'Employee response'], $reader);
$check($targetIds(array_slice($rows(), 3)) === [1, 21, 22], 'An employee reply did not notify the original author and authorised discussion participants.');
$beforeRead = count($rows());
$latest = $repo->privateNoteReplies($thread, $reader);
$repo->markPrivateNoteRepliesRead($thread + ['through_reply_id' => $latest['last_reply_id']], $reader);
$check(count($rows()) === $beforeRead, 'Reading the replies generated another notification.');

// Permission revocation is evaluated at send time, including per-user denials.
$db->exec("UPDATE hub_user_capabilities SET effect = 'deny' WHERE user_id = 21 AND capability = 'edit_rota'");
$db->exec("INSERT INTO hub_user_capabilities VALUES (22, 'edit_rota', 'deny')");
$repo->replyToPrivateNote($thread + ['content' => 'After access changed'], $manager);
$check($targetIds(array_slice($rows(), $beforeRead)) === [2], 'Revoked participants still received a private reply notification.');

// The linked employee is chosen by the note date, not the current holder.
$future = ['staff_id' => $staffId, 'date' => '2026-10-17'];
$futureNote = $repo->savePrivateNote($future + ['content' => 'Later occupant note'], $manager);
$seed->execute([$futureNote['id'], 2, 'A former participant']);
$beforeFuture = count($rows());
$repo->replyToPrivateNote($future + ['note_id' => $futureNote['id'], 'content' => 'Later date reply'], $manager);
$check($targetIds(array_slice($rows(), $beforeFuture)) === [20], 'Notification used the wrong dated occupant or a former participant without access.');
$beforeInvalid = $rows();
$fails(fn () => $repo->replyToPrivateNote($thread + ['content' => 'No access'], ['id' => 26, 'username' => 'uninvolved', 'position' => 'ERC', 'can_edit_rota' => false]), 'Private notes');
$fails(fn () => $repo->replyToPrivateNote($thread + ['content' => ''], $reader), '1 and 4,000');
$check($rows() === $beforeInvalid, 'A rejected reply sent notifications.');

// A failed notification must roll back both the reply and live notifications.
$db->exec('UPDATE hub_user_capabilities SET effect = "grant" WHERE user_id = 21 AND capability = "edit_rota"');
$snapshot = static fn (): array => [
    $db->query('SELECT * FROM rota_private_note_replies ORDER BY id')->fetchAll(),
    $db->query('SELECT * FROM rota_audit_log ORDER BY id')->fetchAll(), $rows(),
    $db->query('SELECT * FROM hub_live_revisions ORDER BY channel')->fetchAll(),
];
$beforeFailure = $snapshot();
$db->exec("CREATE TRIGGER notification_failure BEFORE INSERT ON hub_notifications WHEN NEW.user_id = 21
    BEGIN SELECT RAISE(ABORT, 'Simulated notification failure'); END");
try {
    $repo->replyToPrivateNote($thread + ['content' => 'Must roll back'], $manager);
    throw new RuntimeException('A simulated notification failure did not reject the reply.');
} catch (PDOException $error) {
    $check(str_contains($error->getMessage(), 'Simulated notification failure'), 'Unexpected database error.');
}
$check(!$db->inTransaction() && $snapshot() === $beforeFailure, 'A failed send left a reply, audit or live notification behind.');

echo "Private rota reply notifications: dated recipients, author/participants, no duplicates/self-alerts, current permissions, privacy, deep links, shared live channels/counters and atomic failure passed.\n";
