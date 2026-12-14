<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/ObserverAccess.php';
require_once dirname(__DIR__) . '/src/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/MessageRepository.php';

use ERCHub\AttachmentFile;
use ERCHub\MessageRepository;
use ERCHub\NotificationRepository;

/** Translate MySQL syntax only; exercise the real repository against a transactional database. */
final class MessageTestDatabase extends PDO
{
    private ?int $reusedId = null;

    public function __construct(string $dsn = 'sqlite::memory:')
    {
        parent::__construct($dsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        @$this->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
        @$this->sqliteCreateFunction('DATE_FORMAT', static fn (?string $value, string $format): ?string =>
            $value === null ? null : gmdate('Y-m-d\TH:i:s\Z', strtotime($value . ' UTC')));
        @$this->sqliteCreateFunction('GREATEST', static fn (int ...$values): int => max($values));
        @$this->sqliteCreateFunction('FIELD', static fn (mixed $value, mixed ...$values): int => (int) array_search($value, $values, true));
        @$this->sqliteCreateFunction('CONCAT', static fn (mixed ...$values): string => implode('', $values));
        @$this->sqliteCreateFunction('LAST_INSERT_ID', function (int $id): int { return $this->reusedId = $id; });
        if ($this->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn()) return;
        $this->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT,
            initials TEXT DEFAULT '', avatar_colour TEXT DEFAULT '', position TEXT, active INTEGER DEFAULT 1);
            INSERT INTO users (id, username, display_name, position, active) VALUES
                (1, 'sender', 'Sender', 'ERC', 1), (2, 'two', 'Two', 'ERC', 1),
                (3, 'three', 'Three', 'ERC', 1), (4, 'inactive', 'Inactive', 'ERC', 0),
                (5, 'observer', 'Observer', 'Observer', 1);
            CREATE TABLE hub_observer_module_access (user_id INTEGER, module_key TEXT);
            CREATE TABLE hub_message_blocks (blocker_user_id INTEGER, blocked_user_id INTEGER);
            CREATE TABLE hub_message_conversations (id INTEGER PRIMARY KEY AUTOINCREMENT, direct_key TEXT UNIQUE,
                created_by_user_id INTEGER, group_name TEXT, closed_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE hub_message_participants (conversation_id INTEGER, user_id INTEGER,
                last_read_message_id INTEGER, last_read_at TEXT, cleared_through_message_id INTEGER DEFAULT 0,
                deleted_through_message_id INTEGER DEFAULT 0, left_at TEXT, PRIMARY KEY (conversation_id, user_id));
            CREATE TABLE hub_message_group_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, requested_by_user_id INTEGER,
                group_name TEXT, recipient_user_ids TEXT, status TEXT DEFAULT 'pending', reviewed_by_user_id INTEGER,
                reviewed_at TEXT, conversation_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE hub_private_messages (id INTEGER PRIMARY KEY AUTOINCREMENT, conversation_id INTEGER,
                sender_user_id INTEGER, reply_to_message_id INTEGER, body TEXT, is_forwarded INTEGER DEFAULT 0, system_event TEXT, edited_at TEXT, deleted_at TEXT, deleted_by_user_id INTEGER,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE hub_message_presence (conversation_id INTEGER, user_id INTEGER, is_typing INTEGER, updated_at TEXT, PRIMARY KEY(conversation_id,user_id));
            CREATE TABLE hub_site_edit_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT, target_key TEXT,
                previous_value TEXT, new_value TEXT, actor_user_id INTEGER, actor_username TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE hub_private_message_images (id INTEGER PRIMARY KEY AUTOINCREMENT, message_id INTEGER UNIQUE,
                storage_name TEXT UNIQUE, original_name TEXT, mime_type TEXT, byte_size INTEGER, width INTEGER, height INTEGER,
                expires_at TEXT, purged_at TEXT);
            CREATE TABLE hub_private_message_likes (message_id INTEGER, user_id INTEGER);
            CREATE TABLE hub_private_message_reports (message_id INTEGER, reporter_user_id INTEGER);
            CREATE TABLE hub_notifications (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT,
                title TEXT, message TEXT, link_url TEXT, actor_user_id INTEGER, is_read INTEGER DEFAULT 0,
                read_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (preg_match('/^\s*INSERT\b/', $query)) $this->reusedId = null;
        $query = str_replace([' FOR UPDATE', 'INSERT IGNORE', 'ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'],
            ['', 'INSERT OR IGNORE', 'ON CONFLICT(direct_key) DO UPDATE SET id = LAST_INSERT_ID(id)'], $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE is_typing = 1, updated_at = UTC_TIMESTAMP()',
            'ON CONFLICT(conversation_id,user_id) DO UPDATE SET is_typing = 1, updated_at = UTC_TIMESTAMP()', $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE updated_at = UTC_TIMESTAMP()',
            'ON CONFLICT(conversation_id,user_id) DO UPDATE SET updated_at = UTC_TIMESTAMP()', $query);
        $query = preg_replace('/DATE_SUB\((UTC_TIMESTAMP\(\)|\?), INTERVAL (\d+) (MINUTE|SECOND)\)/',
            "datetime($1, '-$2 $3')", $query);
        $query = preg_replace('/DATE_ADD\((\?), INTERVAL (\d+) (MINUTE|SECOND)\)/',
            "datetime($1, '+$2 $3')", $query);
        if (preg_match('/^\s*UPDATE\b/', $query)) $query = preg_replace('/\s+ORDER BY id DESC LIMIT 1$/', '', $query);
        $query = preg_replace('/LEFT\(([^,]+), (\d+)\)/', 'substr($1, 1, $2)', $query);
        return parent::prepare($query, $options);
    }

    public function lastInsertId(?string $name = null): string|false
    {
        return $this->reusedId === null ? parent::lastInsertId($name) : (string) $this->reusedId;
    }
}

function messageCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function messageReject(callable $operation, string $fragment): void
{
    try { $operation(); } catch (InvalidArgumentException $error) {
        messageCheck(str_contains($error->getMessage(), $fragment), 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('An invalid message operation was accepted: ' . $fragment);
}

function messageCounts(PDO $db): array
{
    return array_map(static fn (string $table): int => (int) $db->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn(),
        ['hub_message_conversations', 'hub_private_messages', 'hub_notifications', 'hub_private_message_images']);
}

function testMessageRecipients(?array $upload = null, bool $replyBatch = false): void
{
    $storage = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-message-recipients-' . bin2hex(random_bytes(8));
    AttachmentFile::ensureDirectory($storage);
    $actor = ['id' => 1, 'username' => 'sender', 'display_name' => 'Sender', 'position' => 'ERC'];
    $create = static function () use ($storage): array {
        $db = new MessageTestDatabase();
        return [$db, new MessageRepository($db, new NotificationRepository($db), ['image_upload_path' => $storage])];
    };
    try {
        [$db, $repo] = $create();
        $result = $repo->startMany(1, ['2', 3, 2], ' Hello both ', $actor);
        messageCheck($result['recipient_user_ids'] === [2, 3] && count($result['deliveries']) === 2, 'Recipients were not deduplicated.');
        messageCheck(messageCounts($db) === [2, 2, 2, 0], 'Expected two independent conversations/messages/notifications.');
        $notificationQuery = $db->prepare('SELECT link_url, message, is_read FROM hub_notifications WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $notificationFor = static function (int $recipient) use ($notificationQuery): array {
            $notificationQuery->execute([$recipient]);
            return $notificationQuery->fetch();
        };
        foreach ($result['deliveries'] as $delivery) {
            $id = $delivery['conversation_id'];
            $recipient = $delivery['recipient']['id'];
            $query = $db->prepare('SELECT user_id FROM hub_message_participants WHERE conversation_id = ? ORDER BY user_id');
            $query->execute([$id]);
            messageCheck(array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN)) === [1, $recipient], 'Another recipient was exposed as a participant.');
            $detail = $repo->conversation($id, $recipient);
            messageCheck($detail['messages'][0]['body'] === 'Hello both', 'Recipient did not receive the text.');
            messageCheck($notificationFor($recipient)['link_url'] === "/messages?conversation=$id&message=" . $delivery['message_id'],
                'The alert must link to this recipient’s copy of the message.');
            messageReject(fn () => $repo->conversation($id, $recipient === 2 ? 3 : 2), 'not available');
        }
        $conversationId = $result['deliveries'][0]['conversation_id'];
        $chatLink = '/messages?conversation=' . $conversationId;
        $db->prepare('UPDATE hub_notifications SET link_url = ? WHERE user_id = 2')->execute([$chatLink]);
        $again = $repo->start(1, 2, 'Existing private chat', $actor);
        messageCheck($again['conversation_id'] === $conversationId, 'An existing direct chat was duplicated.');
        messageCheck(messageCounts($db) === [2, 3, 2, 0], 'Legacy single-recipient sends or notification reuse regressed.');
        messageCheck($notificationFor(2)['link_url'] === $chatLink . '&message=' . $again['message_id'], 'Refreshing an older alert must add the new message ID.');
        $reply = $repo->reply($conversationId, 1, 'Latest message', null, $actor);
        $messageLink = $chatLink . '&message=' . $reply['message_id'];
        messageCheck($notificationFor(2)['link_url'] === $messageLink && messageCounts($db) === [2, 4, 2, 0],
            'The unread alert should keep its place and link to the latest message it previews.');
        $repo->editMessage($conversationId, $again['message_id'], 1, 'Older edit');
        messageCheck($notificationFor(2)['message'] === 'Latest message', 'Editing another message changed the linked preview.');
        $repo->editMessage($conversationId, $reply['message_id'], 1, 'Edited latest message');
        messageCheck($notificationFor(2)['message'] === 'Edited latest message', 'The linked preview did not follow its message edit.');
        $repo->deleteMessage($conversationId, $reply['message_id'], 1);
        messageCheck($notificationFor(2)['message'] === 'This message was deleted by its sender.' && $notificationFor(2)['link_url'] === $messageLink,
            'Deleting the linked message left its original preview.');

        $notifier = new NotificationRepository($db);
        $notifier->create(2, 'private_message', 'Earlier alert', 'Conversation only', $chatLink);
        $notifier->create(2, 'private_message', 'Other conversation', 'Different chat', $chatLink . '0&message=99');
        $repo->markRead($conversationId, 2);
        $readStatus = $db->query('SELECT is_read FROM hub_notifications WHERE user_id = 2 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        messageCheck(array_map('intval', $readStatus) === [1, 1, 0], 'Reading the chat must acknowledge both its link formats and leave other chats unread.');
        $before = messageCounts($db);
        foreach ([[], [1], [0], [2, 4], [2, 999], [2, 'bad'], [2, [3]], range(2, 47)] as $ids) {
            messageReject(fn () => $repo->startMany(1, $ids, 'Invalid', $actor), match (true) {
                $ids === [] => 'at least one', $ids === [1] => 'somebody else', count($ids) > 45 => 'up to 45',
                in_array(4, $ids, true), in_array(999, $ids, true) => 'active', default => 'valid',
            });
            messageCheck(messageCounts($db) === $before && !$db->inTransaction(), 'Rejected input left partial data or an open transaction.');
        }
        messageReject(fn () => $repo->startMany(1, [2, 3], '', $actor), 'Write a message');
        messageReject(fn () => $repo->startMany(1, [2, 3], str_repeat('a', 4001), $actor), '4,000');
        messageReject(fn () => $repo->startMany(1, [2], 'Malformed upload', $actor,
            ['name' => ['nested' => ['unsafe']], 'tmp_name' => ['nested' => ''], 'error' => ['nested' => 0]]), 'valid attachments');
        messageReject(fn () => $repo->startMany(1, [2], 'Too many files', $actor,
            ['name' => array_fill(0, 11, 'photo.png'), 'tmp_name' => array_fill(0, 11, ''), 'error' => array_fill(0, 11, 0)]), 'up to 10');
        messageReject(fn () => $repo->startMany(1, [2, 5], 'No observer access', $actor), 'Observer cannot receive');
        $db->exec("INSERT INTO hub_observer_module_access VALUES (5, 'messages')");
        $repo->startMany(1, [2, 5], 'Observer can receive', $actor);
        foreach ([[], ['start'], ['send']] as $actions) {
            $observer = ['id' => 5, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => $actions];
            messageReject(fn () => $repo->startMany(5, [2, 3], 'Not permitted', $observer), 'cannot start');
        }
        $repo->startMany(5, [2, 3], 'Permitted', ['id' => 5, 'position' => 'Observer',
            'observer_modules' => ['messages'], 'observer_message_actions' => ['start', 'send']]);

        foreach ([[3, 1], [1, 3]] as $block) {
            [$db, $repo] = $create();
            $db->prepare('INSERT INTO hub_message_blocks VALUES (?, ?)')->execute($block);
            messageReject(fn () => $repo->startMany(1, [2, 3], 'Do not partly send', $actor), 'not currently receiving');
            messageCheck(messageCounts($db) === [0, 0, 0, 0], 'A blocked batch partially delivered.');
        }
        [$db, $repo] = $create();
        $seed = $db->prepare('INSERT INTO hub_private_messages (sender_user_id, body) VALUES (1, ?)');
        for ($i = 0; $i < 44; $i++) $seed->execute(['Earlier']);
        messageReject(fn () => $repo->startMany(1, [2, 3], 'Over rate limit', $actor), 'too quickly');
        messageCheck(messageCounts($db) === [0, 44, 0, 0], 'The batch exceeded the per-message rate limit.');
        $repo->start(1, 2, 'Last permitted message', $actor);
        messageReject(fn () => $repo->start(1, 2, 'One too many', $actor), 'too quickly');

        // Exercise mid-batch database failure, not just validation before delivery.
        [$db, $repo] = $create();
        $db->exec("CREATE TRIGGER reject_second_notification BEFORE INSERT ON hub_notifications
            WHEN NEW.user_id = 3 BEGIN SELECT RAISE(ABORT, 'Simulated delivery failure'); END");
        try {
            $repo->startMany(1, [2, 3], 'Rollback every delivery', $actor, $upload);
            throw new RuntimeException('A simulated database failure did not occur.');
        } catch (PDOException $error) {
            messageCheck(str_contains($error->getMessage(), 'Simulated delivery failure'), 'Unexpected database failure.');
        }
        messageCheck(messageCounts($db) === [0, 0, 0, 0] && !$db->inTransaction(), 'Failed delivery did not roll back the entire batch.');
        messageCheck(glob($storage . DIRECTORY_SEPARATOR . '*') === [], 'Failed delivery left an attachment on disk.');

        if ($upload !== null) {
            [$db, $repo] = $create();
            $uploads = AttachmentFile::uploads($upload);
            $fileCount = count($uploads);
            if ($fileCount > 1) {
                $invalid = $upload;
                $invalid['name'][array_key_last($invalid['name'])] = 'unsafe.exe';
                messageReject(fn () => $repo->startMany(1, [2, 3], 'Reject the entire selection', $actor, $invalid), 'Choose a photo');
                messageCheck(messageCounts($db) === [0, 0, 0, 0], 'An invalid file partly delivered the batch.');
            }
            $result = $repo->startMany(1, [2, 3], '', $actor, $upload);
            $images = $db->query('SELECT * FROM hub_private_message_images ORDER BY id')->fetchAll();
            messageCheck(count($images) === 2 * $fileCount && count($result['deliveries'][0]['message_ids']) === $fileCount,
                'Not every selected file was delivered to each recipient.');
            messageCheck(count(array_unique(array_column($images, 'storage_name'))) === 2 * $fileCount, 'Private attachment copies were not isolated.');
            foreach ($images as $index => $image) {
                $recipient = intdiv($index, $fileCount) + 2;
                $file = $repo->imageForUser((int) $image['id'], $recipient);
                messageCheck(hash_file('sha256', $file['path']) === hash_file('sha256', $uploads[$index % $fileCount]['tmp_name']), 'Attachment content changed between recipients.');
                messageReject(fn () => $repo->imageForUser((int) $image['id'], $recipient === 2 ? 3 : 2), 'not available');
            }
            $repo->deleteMessage($result['deliveries'][0]['conversation_id'], $result['deliveries'][0]['message_id'], 1);
            messageReject(fn () => $repo->imageForUser((int) $images[0]['id'], 2), 'not available');
            messageCheck(is_file($repo->imageForUser((int) $images[$fileCount]['id'], 3)['path']), 'Deleting one message damaged another chat attachment.');
            if ($replyBatch) {
                $conversationId = $result['deliveries'][1]['conversation_id'];
                $replyToId = $result['deliveries'][1]['message_id'];
                $reply = $repo->reply($conversationId, 1, 'One caption', $replyToId, $actor, $upload);
                messageCheck(count($reply['message_ids']) === $fileCount, 'A reply lost selected files.');
                $sent = array_slice($reply['data']['messages'], -$fileCount);
                messageCheck($sent[0]['body'] === 'One caption' && array_sum(array_map(static fn (array $row): int => $row['body'] !== '' ? 1 : 0, $sent)) === 1,
                    'The caption was duplicated across files.');
                foreach ($sent as $message) messageCheck($message['reply_to_message_id'] === $replyToId && $message['image_available'], 'Reply context or attachment was lost.');
            } else $repo->start(1, 2, 'Single-recipient upload still works', $actor, $upload);
        }
    } finally {
        foreach (glob($storage . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (AttachmentFile::path($storage, basename($file)) === $file) unlink($file);
        }
        rmdir($storage);
    }
}

if (defined('ERC_MESSAGE_REPOSITORY_TEST_LIBRARY')) return;

if (PHP_SAPI === 'cli-server' && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    echo 'Message upload test ready';
    return;
}
if (PHP_SAPI === 'cli-server' && ($_POST['expect_error'] ?? '') === 'total') {
    $db = new MessageTestDatabase();
    $repo = new MessageRepository($db, new NotificationRepository($db));
    messageReject(fn () => $repo->startMany(1, [2], 'Oversize batch', ['id' => 1, 'position' => 'ERC'], $_FILES['attachments']), 'totalling no more than 30 MB');
    messageCheck(messageCounts($db) === [0, 0, 0, 0], 'Oversize attachments created messages.');
    echo "Aggregate attachment limit checks passed.\n";
    return;
}
testMessageRecipients(PHP_SAPI === 'cli-server' ? ($_FILES['attachments'] ?? $_FILES['attachment'] ?? throw new RuntimeException('Upload required.')) : null,
    !empty($_POST['reply_batch']));
echo "Private-message multi-recipient permissions, isolation, validation, rate limits, and rollback checks passed.\n";
