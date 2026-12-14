<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/LiveUpdateRepository.php';
require dirname(__DIR__) . '/src/NotificationRepository.php';

use ERCHub\LiveUpdateRepository;
use ERCHub\NotificationRepository;

function deleteAllCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(['ON DUPLICATE KEY UPDATE', 'UTC_TIMESTAMP()'], ['ON CONFLICT(channel) DO UPDATE SET', 'CURRENT_TIMESTAMP'], $query);
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('DATE_FORMAT', static fn (?string $value, string $format): ?string => $value === null ? null
    : (new DateTimeImmutable($value))->format('Y-m-d\TH:i:s\Z'), 2);
$db->exec("CREATE TABLE hub_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, type TEXT,
    title TEXT, message TEXT, link_url TEXT, actor_user_id INTEGER, is_read INTEGER DEFAULT 0, read_at TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec('CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("CREATE TABLE hub_private_messages (id INTEGER PRIMARY KEY, body TEXT);
    INSERT INTO hub_private_messages VALUES (1, 'Related chat stays intact');
    CREATE TABLE hub_notice_posts (id INTEGER PRIMARY KEY, body TEXT);
    INSERT INTO hub_notice_posts VALUES (1, 'Related notice stays intact')");
$live = new LiveUpdateRepository($db);
$repo = new NotificationRepository($db, $live);
$seed = $db->prepare("INSERT INTO hub_notifications (user_id, type, title, message, link_url, is_read)
    VALUES (?, ?, 'Fixture notification', 'Fixture details', ?, ?)");
for ($index = 0; $index < 151; $index++) $seed->execute([1, 'private_message', '/messages', $index % 2]);
for ($index = 0; $index < 7; $index++) $seed->execute([2, 'custom_reminder', '/rota', $index % 2]);
$otherInbox = $db->query('SELECT * FROM hub_notifications WHERE user_id = 2 ORDER BY id')->fetchAll();
$before = $live->revision('notifications-1');
deleteAllCheck(count($repo->listForUser(1, 100)) === 100, 'The fixture must have notifications beyond the visible page.');
deleteAllCheck($repo->deleteAllForUser(1) === 151, 'Delete all did not clear read, unread and older notifications together.');
deleteAllCheck($repo->summaryForUser(1, 100) === ['unread_count' => 0, 'module_counts' => [], 'items' => []], 'The inbox and module badges did not become empty.');
deleteAllCheck($live->revision('notifications-1') === $before + 1, 'Bulk deletion must send one live update to the account.');
deleteAllCheck($live->revision('notifications-2') === 0, 'Bulk deletion notified another account.');
deleteAllCheck($otherInbox === $db->query('SELECT * FROM hub_notifications WHERE user_id = 2 ORDER BY id')->fetchAll(), 'Bulk deletion changed another account’s notifications.');
deleteAllCheck((int) $db->query('SELECT COUNT(*) FROM hub_private_messages')->fetchColumn() === 1
    && (int) $db->query('SELECT COUNT(*) FROM hub_notice_posts')->fetchColumn() === 1, 'Deleting notifications deleted a related record.');
deleteAllCheck(!$db->inTransaction(), 'Bulk deletion left its transaction open.');
$before = $live->revision('notifications-1');
deleteAllCheck($repo->deleteAllForUser(1) === 0 && $live->revision('notifications-1') === $before, 'An empty inbox was not an idempotent no-op.');
foreach ([0, -1] as $invalidId) {
    try {
        $repo->deleteAllForUser($invalidId);
        throw new RuntimeException('An invalid account was accepted.');
    } catch (InvalidArgumentException) { }
}

$id = $repo->create(1, 'custom_reminder', 'New reminder', 'New notifications must still arrive.', '/rota');
deleteAllCheck($repo->listForUser(1)[0]['id'] === $id && $repo->summaryForUser(1)['unread_count'] === 1, 'Deleting the inbox prevented later notifications.');
deleteAllCheck($repo->summaryForUser(1, 6, ['disabled_modules' => ['rota']]) === ['unread_count' => 0, 'module_counts' => [], 'items' => []],
    'Notifications and badge counts must hide links to modules set to Off.');
deleteAllCheck(!$repo->deleteForUser(1, (int) $otherInbox[0]['id']), 'Individual deletion lost its ownership guard.');
$before = $live->revision('notifications-1');
$db->beginTransaction();
deleteAllCheck($repo->deleteAllForUser(1) === 1 && $db->inTransaction(), 'Bulk deletion committed the caller’s transaction.');
$db->rollBack();
deleteAllCheck(count($repo->listForUser(1)) === 1 && $live->revision('notifications-1') === $before, 'A caller rollback did not restore the inbox and its live revision.');

$db->exec("CREATE TRIGGER reject_notification_refresh BEFORE UPDATE ON hub_live_revisions
    WHEN NEW.channel = 'notifications-1' BEGIN SELECT RAISE(ABORT, 'Isolated live update failure'); END");
try {
    $repo->deleteAllForUser(1);
    throw new RuntimeException('The fixture live failure was not triggered.');
} catch (PDOException) { }
deleteAllCheck(count($repo->listForUser(1)) === 1 && $live->revision('notifications-1') === $before && !$db->inTransaction(), 'A failed live update did not roll back the deletion.');
$db->exec('DROP TRIGGER reject_notification_refresh');
deleteAllCheck((new NotificationRepository($db))->deleteAllForUser(1) === 1, 'Bulk deletion must also work without a live-update repository.');

$reminder = $repo->create(1, 'custom_reminder', 'Chat reminder', 'A regular reminder linking to Messages.', '/messages');
$direct = $repo->create(1, 'private_message', 'Private message', 'Open the message.', '/messages?conversation=8&message=12');
$group = $repo->create(1, 'private_message_group_request', 'Group request', 'Review the request.', '/messages?group-requests=1');
$notice = $repo->create(1, 'notice_posted', 'Notice', 'Open the board.', '/tools/notice-board');
$split = $repo->inboxesForUser(1, 1, []);
deleteAllCheck($split['unread_count'] === 2 && $split['messages']['unread_count'] === 2
    && array_column($split['items'], 'id') === [$notice] && array_column($split['messages']['items'], 'id') === [$group],
    'Each inbox must have its own count and room for its newest item.');
$split = $repo->inboxesForUser(1, 6, ['disabled_modules' => ['messages']]);
deleteAllCheck(array_column($split['items'], 'id') === [$notice] && $split['messages']['items'] === [], 'Disabled Messages exposed a notification preview.');
deleteAllCheck($repo->markReadForLocation(1, '/messages', ['conversation' => 8]) === 1
    && $repo->summaryForUser(1, 6, [], NotificationRepository::MESSAGES_INBOX)['unread_count'] === 2,
    'Opening Messages cleared alerts before their chats or notifications were read.');
deleteAllCheck($repo->markRead(1, [$direct], false, NotificationRepository::ACTIVITY_INBOX) === 0
    && $repo->markRead(1, [], true, NotificationRepository::ACTIVITY_INBOX) === 1,
    'Mark read in the activity inbox crossed into message notifications.');
deleteAllCheck($repo->markRead(1, [], true, NotificationRepository::MESSAGES_INBOX) === 2, 'The message inbox did not mark both its alerts read.');
deleteAllCheck($repo->deleteSelectedForUser(1, [$direct, $reminder], NotificationRepository::MESSAGES_INBOX) === 1
    && !$repo->deleteForUser(1, $group, NotificationRepository::ACTIVITY_INBOX),
    'Deleting specific alerts crossed between inboxes.');
deleteAllCheck($repo->deleteAllForUser(1, NotificationRepository::ACTIVITY_INBOX) === 2
    && array_column($repo->listForUser(1), 'id') === [$group]
    && $repo->deleteAllForUser(1, NotificationRepository::MESSAGES_INBOX) === 1,
    'Delete all removed an alert from the other inbox or missed an older alert.');

if (getenv('ERC_NOTIFICATION_PAGE_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $messageFixture = getenv('ERC_NOTIFICATION_PAGE_INBOX') === NotificationRepository::MESSAGES_INBOX;
    $notificationInbox = $messageFixture ? NotificationRepository::MESSAGES_INBOX : NotificationRepository::ACTIVITY_INBOX;
    if ($messageFixture) $repo->create(2, 'private_message', 'Message alert', 'Open this message.', '/messages?conversation=8&message=17');
    $notifications = getenv('ERC_NOTIFICATION_PAGE_EMPTY') === '1' ? [] : $repo->listForUser(2, 100, [], $notificationInbox);
    echo '<!doctype html><html><head><meta charset="utf-8"></head><body data-csrf-token="notification-fixture" data-user-id="2" data-notifications-live="1" data-session-idle-minutes="0">';
    echo '<div class="topbar-actions"><button data-notification-trigger aria-expanded="false">Notifications <b data-notification-badge>4</b></button><b data-message-badge>9</b></div>';
    echo '<aside data-notification-menu hidden><strong data-notification-count>4</strong><div data-notification-list></div></aside>';
    echo '<b data-module-notification-badge="rota">4</b><b data-hours-review-count>3</b><main>';
    include dirname(__DIR__) . '/views/notifications.php';
    echo '</main><div class="toast-stack" data-toast-stack></div></body></html>';
    exit;
}

echo "Notification inboxes: separate lists and scoped actions, account isolation, live revisions, related records and atomic rollback passed.\n";
