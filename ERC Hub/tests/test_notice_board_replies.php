<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardRepository.php';
require dirname(__DIR__) . '/src/LiveUpdateRepository.php';

use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(['INSERT IGNORE INTO', ' FOR UPDATE'], ['INSERT OR IGNORE INTO', ''], $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('PRAGMA foreign_keys = ON');
@ $db->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'));
@ $db->sqliteCreateFunction('DATE_FORMAT', static fn (?string $value, string $format): ?string =>
    $value === null ? null : (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'));
@ $db->sqliteCreateFunction('IF', static fn (mixed $condition, mixed $yes, mixed $no): mixed => $condition ? $yes : $no);
@ $db->sqliteCreateFunction('FIELD', static function (string $value, string ...$choices): int {
    $index = array_search($value, $choices, true);
    return $index === false ? 0 : $index + 1;
});
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, initials TEXT, avatar_colour TEXT, position TEXT, active INTEGER DEFAULT 1)');
$db->exec("INSERT INTO users (id, username, display_name, initials, avatar_colour, position) VALUES
    (7, 'author', 'Author', 'AU', '', 'ERC'), (8, 'reader', 'Reader', 'RE', '', 'ERC'), (9, 'other', 'Other', 'OT', '', 'ERC')");
$db->exec("CREATE TABLE hub_notice_posts (
    id INTEGER PRIMARY KEY, author_user_id INTEGER, title TEXT DEFAULT 'Notice', body TEXT DEFAULT 'Notice content',
    body_html TEXT DEFAULT '', kind TEXT DEFAULT 'standard', status TEXT DEFAULT 'published', expires_at TEXT,
    legacy_author_id INTEGER, updated_by_user_id INTEGER, pinned INTEGER DEFAULT 0,
    category TEXT DEFAULT 'General', priority TEXT DEFAULT 'normal', sticky_background TEXT, sticky_text_color TEXT,
    created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, legacy_source_key TEXT
)");
$db->exec('CREATE TABLE hub_notice_required_readers (notice_id INTEGER, user_id INTEGER, required_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (notice_id, user_id))');
$db->exec('CREATE TABLE hub_notice_reads (notice_id INTEGER, user_id INTEGER, PRIMARY KEY (notice_id, user_id))');
$db->exec('CREATE TABLE hub_notice_import_authors (id INTEGER PRIMARY KEY, display_name TEXT, initials TEXT, source_key TEXT)');
$db->exec('CREATE TABLE hub_notice_favourites (notice_id INTEGER, user_id INTEGER, PRIMARY KEY (notice_id, user_id))');
$db->exec('CREATE TABLE hub_user_preferences (user_id INTEGER, preference_key TEXT, preference_value TEXT)');
$db->exec('CREATE TABLE hub_notice_taxonomy (id INTEGER PRIMARY KEY, config_json TEXT)');
$db->exec('CREATE TABLE hub_observer_module_access (user_id INTEGER, module_key TEXT)');
$db->exec('CREATE TABLE hub_notice_attachments (id INTEGER, notice_id INTEGER, original_name TEXT, mime_type TEXT, byte_size INTEGER, width INTEGER, height INTEGER, expires_at TEXT)');
$db->exec("CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT);
    INSERT INTO hub_portal_settings VALUES ('notice_board_2026_import_v1', 'complete:test'),
        ('notice_board_2026_followup_20260927_v1', 'complete:test')");
$db->exec('CREATE TABLE hub_notice_replies (
    id INTEGER PRIMARY KEY AUTOINCREMENT, notice_id INTEGER, author_user_id INTEGER, legacy_author_id INTEGER,
    body TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec('CREATE TABLE hub_notice_reply_reads (
    reply_id INTEGER, user_id INTEGER, seen_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (reply_id, user_id),
    FOREIGN KEY (reply_id) REFERENCES hub_notice_replies(id) ON DELETE CASCADE
)');
$db->exec('CREATE TABLE hub_notice_reply_likes (
    reply_id INTEGER, user_id INTEGER, PRIMARY KEY (reply_id, user_id),
    FOREIGN KEY (reply_id) REFERENCES hub_notice_replies(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
)');
$db->exec('CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER NOT NULL, updated_at TEXT)');
$db->exec('CREATE TABLE hub_notifications (
    id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, type TEXT, title TEXT, message TEXT, link_url TEXT, actor_user_id INTEGER,
    is_read INTEGER NOT NULL DEFAULT 0, read_at TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP
)');
$db->exec("INSERT INTO hub_notice_posts (id, author_user_id, status, kind, expires_at) VALUES
    (1, 7, 'published', 'standard', NULL),
    (2, 7, 'published', 'standard', '2000-01-01 00:00:00'),
    (3, 7, 'archived', 'standard', NULL),
    (4, 7, 'published', 'sticky', NULL),
    (5, NULL, 'published', 'standard', NULL)");
$db->exec('INSERT INTO hub_notice_required_readers (notice_id, user_id) VALUES (1, 8), (2, 8)');
$db->exec("UPDATE hub_notice_posts SET created_at = '2026-08-31 23:30:00' WHERE id = 1");
$inbox = new NotificationRepository($db);
$repo = new NoticeBoardRepository($db, $inbox);
$boardNotice = static fn (int $viewerId): array => array_column($repo->overview($viewerId, '2026-09')['notices'], null, 'id')[1];
$author = ['id' => 7, 'username' => 'author', 'display_name' => 'Author', 'position' => 'ERC'];
$reader = ['id' => 8, 'username' => 'reader', 'display_name' => 'Reader', 'position' => 'ERC'];

$context = $repo->replies(1, 7);
check($context['can_reply'] && !$context['is_required'], 'An author outside the required-reader list cannot open the reply composer.');
$discussion = $repo->addReply(1, 'A follow-up from the author', $author);
check($discussion['reply_count'] === 1 && $discussion['replies'][0]['is_viewer'], 'The author reply was not saved.');
check($boardNotice(7)['unread_reply_count'] === 0 && $boardNotice(8)['unread_reply_count'] === 1,
    'The board should count a reply as unread for other viewers, and already read for the author.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 0, 'The author was notified of their own reply.');

$discussion = $repo->addReply(1, 'A reply from the required reader', $reader);
check($discussion['reply_count'] === 2 && $discussion['is_required'] && $discussion['can_reply'], 'A required reader without a read receipt cannot reply.');
check($boardNotice(7)['unread_reply_count'] === 1 && $boardNotice(9)['unread_reply_count'] === 2,
    'The board missed an unread reply for a notice author or a view-only colleague.');
check((int) $db->query("SELECT COUNT(*) FROM hub_notifications WHERE user_id = 7 AND type = 'notice_reply'")->fetchColumn() === 1,
    'A required-reader reply did not notify the author.');
check($db->query('SELECT link_url FROM hub_notifications WHERE id = 1')->fetchColumn() === '/tools/notice-board?month=2026-09&reply=2#notice-1',
    'The reply notification must point at the exact reply and use the notice’s local month.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notice_reads')->fetchColumn() === 0, 'Replying should not mark the notice as read.');
check($db->query('SELECT user_id FROM hub_notice_required_readers WHERE notice_id = 1')->fetchAll(PDO::FETCH_COLUMN) === [8],
    'Replying should not add the author to the required-reader list.');

$db->exec('INSERT INTO hub_notice_required_readers (notice_id, user_id) VALUES (1, 7)');
$discussion = $repo->addReply(1, 'The author is also a required reader', $author);
check($discussion['reply_count'] === 3, 'An author who is also a required reader created a duplicate reply.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notifications')->fetchColumn() === 1, 'An author reply created a self-notification.');
check(!$repo->replies(1, 9)['can_reply'] && !$repo->replies(5, 9)['can_reply'], 'Unrelated viewers should not gain reply permissions.');

foreach ([[1, 9], [2, 7], [3, 7], [4, 7], [99, 7]] as [$noticeId, $userId]) {
    $rejected = false;
    try {
        $repo->addReply($noticeId, 'A disallowed reply', ['id' => $userId]);
    } catch (InvalidArgumentException) {
        $rejected = true;
    }
    check($rejected, "An unauthorized, expired, archived, sticky or missing notice accepted a reply: {$noticeId}/{$userId}.");
}
check((int) $db->query('SELECT COUNT(*) FROM hub_notice_replies')->fetchColumn() === 3, 'A rejected reply reached the database.');

$normalise = new ReflectionMethod($repo, 'normaliseNotice');
$notice = $db->query('SELECT * FROM hub_notice_posts WHERE id = 1')->fetch();
$notice['is_required'] = false;
$notice['is_read'] = false;
check($normalise->invoke($repo, $notice, 7)['can_reply'], 'The notice card still denies the author reply access.');
check(!$normalise->invoke($repo, $notice, 9)['can_reply'], 'The notice card allows an unrelated viewer to reply.');
$notice['expired'] = true;
check(!$normalise->invoke($repo, $notice, 7)['can_reply'], 'An expired notice card enables author replies.');

$otherAlert = $inbox->create(7, 'notice_reply', 'Another reply', 'Unrelated fixture', '/tools/notice-board?month=2026-09&reply=99#notice-1', 8);
$inbox->create(7, 'notice_posted', 'A new notice', 'Routine board alert', '/tools/notice-board?month=2026-09#notice-2', 8);
check($inbox->markReadForLocation(7, '/tools/notice-board') === 1, 'Browsing the board dismissed reply alerts or retained a regular board alert.');
check((int) $db->query('SELECT is_read FROM hub_notifications WHERE id = 1')->fetchColumn() === 0, 'The reply alert disappeared before the reply was seen.');
check($repo->replies(1, 7)['replies'][1]['seen_by'] === [], 'Fetching the discussion already counted as seeing its replies.');
check($repo->markRepliesSeen(2, 9, [1, 2]) === 0, 'Reply IDs from another discussion were accepted.');
check($repo->markRepliesSeen(1, 7, [1, 2, 2, 3]) === 1, 'An own reply was counted or the same receipt was added twice.');
check($boardNotice(7)['unread_reply_count'] === 0 && $boardNotice(7)['reply_count'] === 3 && $boardNotice(9)['unread_reply_count'] === 3,
    'A receipt should clear that viewer’s unread count alone and retain the total reply count.');
check((int) $db->query('SELECT is_read FROM hub_notifications WHERE id = 1')->fetchColumn() === 1
    && (int) $db->query('SELECT is_read FROM hub_notifications WHERE id = ' . $otherAlert)->fetchColumn() === 0,
    'Seeing a reply must clear just its alert.');
$db->exec("UPDATE hub_notice_reply_reads SET seen_at = '2000-01-01 10:00:00' WHERE reply_id = 2 AND user_id = 7");
check($repo->markRepliesSeen(1, 7, [2]) === 0, 'Reopening a seen reply counted a duplicate receipt.');
check($repo->markRepliesSeen(1, 9, [2]) === 1, 'An authorized viewer should not need replying rights to be recorded.');
$seenReply = $repo->replies(1, 9)['replies'][1];
check($seenReply['seen_by_viewer'] && array_column($seenReply['seen_by'], 'display_name') === ['Author', 'Other']
    && $seenReply['seen_by'][0]['seen_at'] === '2000-01-01T10:00:00Z', 'The list lacks the first seen times or the people who viewed the reply.');
check(!$repo->replies(1, 8)['replies'][1]['seen_by_viewer'], 'The reply author appeared in their own seen list.');
check((int) $db->query('SELECT COUNT(*) FROM hub_notice_reads')->fetchColumn() === 0, 'Seeing replies acknowledged the whole notice.');
$db->exec('UPDATE users SET active = 0 WHERE id = 9');
check($repo->markRepliesSeen(1, 9, [1]) === 0, 'An inactive account recorded a new receipt.');
$db->exec('UPDATE users SET active = 1 WHERE id = 9');
foreach ([fn () => $repo->markRepliesSeen(3, 9, [2]), fn () => $repo->markRepliesSeen(4, 9, [2]),
    fn () => $repo->markRepliesSeen(1, 9, ['2']), fn () => $repo->markRepliesSeen(1, 9, array_fill(0, 101, 2))] as $badReceipt) {
    try { $badReceipt(); throw new LogicException('An invalid receipt request was accepted.'); }
    catch (InvalidArgumentException) {}
}

$replyId = $seenReply['id'];
$notRequired = ['id' => 9, 'position' => 'ERC'];
$notificationsBefore = $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll();
check($seenReply['like_count'] === 0 && !$seenReply['liked_by_me'], 'Existing replies must start with zero likes.');
$liked = $repo->setReplyLike(1, $replyId, true, $notRequired);
check($liked['updated'] && !$liked['can_reply'] && $liked['replies'][1]['liked_by_me']
    && $liked['replies'][1]['like_count'] === 1, 'A writer outside the required-reader list could not like a visible reply.');
check(!$repo->setReplyLike(1, $replyId, true, $notRequired)['updated'], 'Retrying a like counted it again.');
check((new ERCHub\LiveUpdateRepository($db))->revision('notices') === 1, 'One saved like should publish one live revision.');
check($repo->replies(1, 7)['replies'][1]['like_count'] === 1 && !$repo->replies(1, 7)['replies'][1]['liked_by_me'],
    'Other viewers should see the shared count with their own pressed state.');
check($repo->setReplyLike(1, $replyId, true, $author)['replies'][1]['like_count'] === 2, 'A second member’s like was not counted.');
$unliked = $repo->setReplyLike(1, $replyId, false, $notRequired)['replies'][1];
check($unliked['like_count'] === 1 && !$unliked['liked_by_me'] && $unliked['seen_by'] === $seenReply['seen_by'],
    'Unliking must remove just the viewer’s reaction and preserve the receipts.');
check(!$repo->setReplyLike(1, $replyId, false, $notRequired)['updated'], 'An already absent like was marked as changed.');

$observer = ['id' => 9, 'position' => 'Observer', 'observer_modules' => ['notices']];
$observerWriter = $observer + ['observer_write_modules' => ['notices']];
$likePath = "/api/notices/1/replies/$replyId/like";
check(!ERCHub\ObserverAccess::allows($observer, $likePath, 'POST')
    && ERCHub\ObserverAccess::allows($observerWriter, $likePath, 'POST'), 'The like endpoint must follow explicit Observer write access.');
check($repo->setReplyLike(1, $replyId, true, $observerWriter)['replies'][1]['liked_by_me'], 'An Observer with write access could not like a reply.');
$repo->setReplyLike(1, $replyId, false, $observerWriter);
$db->exec('UPDATE users SET active = 0 WHERE id = 9');
foreach ([[1, $replyId, $observer], [1, $replyId, $reader + ['read_only_modules' => ['notices']]],
    [1, $replyId, $notRequired], [2, $replyId, $reader], [3, $replyId, $reader], [4, $replyId, $reader], [1, 999, $reader]]
    as [$noticeId, $targetReplyId, $actor]) {
    try { $repo->setReplyLike($noticeId, $targetReplyId, true, $actor); throw new LogicException('A forbidden like was accepted.'); }
    catch (InvalidArgumentException) {}
}
$db->exec('UPDATE users SET active = 1 WHERE id = 9');
check($repo->setReplyLike(1, $replyId, false, $author)['replies'][1]['like_count'] === 0, 'Forbidden requests changed the like count.');
$db->exec("CREATE TEMP TRIGGER reject_like_revision BEFORE INSERT ON hub_live_revisions
    BEGIN SELECT RAISE(ABORT, 'Injected live revision failure'); END");
try { $repo->setReplyLike(1, $replyId, true, $author); throw new LogicException('The live revision failure was not triggered.'); }
catch (PDOException $error) {
    check(str_contains($error->getMessage(), 'Injected live revision failure') && !$db->inTransaction()
        && $repo->replies(1, 7)['replies'][1]['like_count'] === 0, 'The live revision failure did not roll the like back.');
}
$db->exec('DROP TRIGGER reject_like_revision');
check($notificationsBefore === $db->query('SELECT * FROM hub_notifications ORDER BY id')->fetchAll(), 'Liking updated the notifications inbox.');

echo "Notice Board reply alerts, permissions, automatic receipts, first seen times and likes passed.\n";
