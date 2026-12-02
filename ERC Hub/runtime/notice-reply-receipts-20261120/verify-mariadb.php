<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli' || $argc < 4) exit(64);
[, $root, $appConfig, $adminConfig] = $argv;

require $root . '/src/Database.php';
require $root . '/src/NoticeBoardRepository.php';
require $root . '/src/NotificationRepository.php';
require $root . '/src/LiveUpdateRepository.php';

use ERCHub\Database;
use ERCHub\LiveUpdateRepository;
use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

function safeCheck(bool $pass, string $error): void
{
    if (!$pass) throw new RuntimeException($error);
}

$config = (require $appConfig)['database'];
if (($argv[4] ?? '') === '--installed') {
    $app = (new Database($config))->pdo();
    $keyCount = $app->query("SELECT COUNT(DISTINCT REFERENCED_TABLE_NAME)
        FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
            AND TABLE_NAME = 'hub_notice_reply_reads' AND REFERENCED_TABLE_NAME IN ('hub_notice_replies', 'users')")->fetchColumn();
    safeCheck((int) $keyCount === 2, 'Both receipt foreign keys are required.');
    $app->query('SELECT reply_id, user_id, seen_at FROM hub_notice_reply_reads LIMIT 0');
    $app->beginTransaction();
    try {
        safeCheck($app->exec('INSERT INTO hub_notice_reply_reads (reply_id, user_id)
            SELECT reply_id, user_id FROM hub_notice_reply_reads WHERE 1 = 0') === 0, 'Could not check receipt write access.');
    } finally {
        $app->rollBack();
    }
    echo "Installed receipt schema and application grants verified.\n";
    exit;
}

$private = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$connection = [];
foreach (explode(';', (string) $private['databaseConnectionString']) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $connection[strtoupper($key)] = $value;
    }
}
safeCheck(!empty($connection['UID']) && isset($connection['PWD']), 'Temporary-table database access is unavailable.');
$config['username'] = $connection['UID'];
$config['password'] = $connection['PWD'];
$db = (new Database($config))->pdo();
unset($private, $config, $connection);

$definitions = [
    'users' => "id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(50), display_name VARCHAR(50),
        initials VARCHAR(8), avatar_colour VARCHAR(9), position VARCHAR(25), active INT DEFAULT 1",
    'hub_notice_posts' => "id BIGINT UNSIGNED PRIMARY KEY, author_user_id BIGINT UNSIGNED, title VARCHAR(180),
        status VARCHAR(25) DEFAULT 'published', kind VARCHAR(20) DEFAULT 'standard', expires_at DATETIME NULL, created_at TIMESTAMP",
    'hub_notice_required_readers' => 'notice_id BIGINT UNSIGNED, user_id BIGINT UNSIGNED, PRIMARY KEY (notice_id, user_id)',
    'hub_notice_import_authors' => 'id BIGINT UNSIGNED PRIMARY KEY, display_name VARCHAR(100), initials VARCHAR(10)',
    'hub_notice_replies' => 'id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT, notice_id BIGINT UNSIGNED,
        author_user_id BIGINT UNSIGNED NULL, legacy_author_id BIGINT UNSIGNED NULL, body TEXT,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
    'hub_notice_reply_reads' => 'reply_id BIGINT UNSIGNED NOT NULL, user_id BIGINT UNSIGNED NOT NULL,
        seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (reply_id, user_id)',
    'hub_notifications' => 'id BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT, user_id BIGINT UNSIGNED, type VARCHAR(40),
        title VARCHAR(180), message VARCHAR(1000), link_url VARCHAR(500), actor_user_id BIGINT UNSIGNED,
        is_read TINYINT NOT NULL DEFAULT 0, read_at DATETIME NULL',
    'hub_live_revisions' => 'channel VARCHAR(40) PRIMARY KEY, revision BIGINT UNSIGNED NOT NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP',
];

foreach ($definitions as $table => $ddl) {
    $db->exec("CREATE TEMPORARY TABLE $table ($ddl) ENGINE=InnoDB");
    $definition = $db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM);
    safeCheck(str_contains(strtoupper($definition[1] ?? ''), 'CREATE TEMPORARY TABLE'), 'Refusing to run the fixture without isolated tables.');
}

$db->exec("INSERT INTO users (id, username, display_name) VALUES (1, 'author', 'Author'), (2, 'reader', 'Reader'), (3, 'viewer', 'Viewer')");
$db->exec("INSERT INTO hub_notice_posts (id, author_user_id, title, created_at)
    VALUES (21, 1, 'Notice test', '2026-08-31 23:30:00'), (22, 1, 'Other discussion', '2026-09-01 00:00:00')");
$db->exec('INSERT INTO hub_notice_required_readers VALUES (21, 2)');
$live = new LiveUpdateRepository($db);
$inbox = new NotificationRepository($db, $live);
$repo = new NoticeBoardRepository($db, $inbox);
$reply = $repo->addReply(21, 'Fixture reply', ['id' => 2, 'position' => 'ERC', 'display_name' => 'Reader'])['replies'][0];
$replyId = $reply['id'];
$alert = $db->query('SELECT * FROM hub_notifications')->fetch();
safeCheck((int) $alert['user_id'] === 1 && $alert['link_url'] === '/tools/notice-board?month=2026-09&reply=' . $replyId . '#notice-21'
    && $live->revision('notifications-1') === 1 && $reply['seen_by'] === [], 'Reply alert or initial receipt state failed.');
safeCheck($inbox->markReadForLocation(1, '/tools/notice-board') === 0, 'Browsing the board cleared the reply alert.');
safeCheck($repo->markRepliesSeen(22, 3, [$replyId]) === 0 && $repo->markRepliesSeen(21, 2, [$replyId]) === 0,
    'A foreign or own reply was accepted.');
safeCheck($repo->markRepliesSeen(21, 1, [$replyId, $replyId]) === 1 && $repo->markRepliesSeen(21, 1, [$replyId]) === 0,
    'The first receipt must be idempotent.');
safeCheck($live->revision('notifications-1') === 2 && (int) $db->query('SELECT is_read FROM hub_notifications')->fetchColumn() === 1,
    'Seeing the specific reply did not clear its alert or update the inbox.');
safeCheck($repo->markRepliesSeen(21, 3, [$replyId]) === 1
    && array_column($repo->replies(21, 3)['replies'][0]['seen_by'], 'id') === [1, 3],
    'The readers did not appear under the reply.');
echo "MariaDB temporary-table checks passed for delivery, exact reply links, unique receipts and live inbox updates.\n";
