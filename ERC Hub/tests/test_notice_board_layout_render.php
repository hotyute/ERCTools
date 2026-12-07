<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/AttachmentFile.php';
require dirname(__DIR__) . '/src/NoticeAttachmentRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardPlayground.php';

use ERCHub\NoticeBoardPlayground;
use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function hub_url(string $path): string { return $path; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return 'TA'; }

$_SESSION = [];
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE hub_notice_taxonomy (id INTEGER PRIMARY KEY, config_json TEXT NOT NULL)');
$formatter = new NoticeBoardRepository($pdo, new NotificationRepository($pdo));
$user = ['id' => 7, 'username' => 'test-admin', 'display_name' => 'Test Admin', 'position' => 'Administrator'];
$noticeData = (new NoticeBoardPlayground($formatter, $user))->overview();
$noticeBoardSettings = [];
$noticePlayground = true;
$noticeLayout = 'combined-v3';
$noticeLiveLayout = 'classic';

if (in_array(getenv('ERC_NOTICE_COLOUR_DROPDOWN_FIXTURE'), ['live', 'playground'], true)) {
    $noticePlayground = getenv('ERC_NOTICE_COLOUR_DROPDOWN_FIXTURE') === 'playground';
    $user['can_manage_notices'] = true;
    $noticeData['taxonomy']['categories'] = [
        ['name' => 'General', 'background' => '#EDF2F4', 'text' => '#466174'],
        ['name' => 'Operations', 'background' => '#FFF1D9', 'text' => '#825619'],
    ];
    $noticeData['taxonomy']['priorities'] = [
        ['code' => 'normal', 'name' => 'Standard', 'background' => '#E9F7F3', 'text' => '#287565', 'accent' => '#8EB9AD'],
        ['code' => 'important', 'name' => 'Elevated', 'background' => '#B96B00', 'text' => '#FFFFFF', 'accent' => '#CF8916'],
        ['code' => 'urgent', 'name' => 'Critical', 'background' => '#BD2D29', 'text' => '#FFFFFF', 'accent' => '#C93632'],
    ];
    $noticeData['categories'] = ['General', 'Operations'];
    $noticeData['priorities'] = ['normal', 'important', 'urgent'];
    $noticeData['notices'][0]['category'] = 'Operations';
    $noticeData['notices'][0]['priority'] = 'urgent';
    $noticeData['notices'][0]['display_periods'] = ['all', 'week'];
    $noticeData['notices'][0]['expired'] = false;
    include dirname(__DIR__) . '/views/notice-board.php';
    exit;
}

if (getenv('ERC_NOTICE_ATTACHMENTS_FIXTURE') === '1') {
    $noticePlayground = false;
    $noticeLayout = 'columns-v1';
    $noticeData['notices'][0]['attachments'] = [
        ['id' => 41, 'name' => 'Site photo.png', 'mime_type' => 'image/png', 'byte_size' => 2048, 'kind' => 'photo', 'url' => '/api/notices/attachments/41'],
        ['id' => 42, 'name' => 'Briefing.mp3', 'mime_type' => 'audio/mpeg', 'byte_size' => 4096, 'kind' => 'audio', 'url' => '/api/notices/attachments/42'],
        ['id' => 43, 'name' => 'Instructions.pdf', 'mime_type' => 'application/octet-stream', 'byte_size' => 8192, 'kind' => 'file', 'url' => '/api/notices/attachments/43'],
        ['id' => 44, 'name' => 'Briefing.mp4', 'mime_type' => 'video/mp4', 'byte_size' => 16384, 'kind' => 'video', 'url' => '/api/notices/attachments/44'],
    ];
    ob_start();
    include dirname(__DIR__) . '/views/notice-board.php';
    echo ob_get_clean();
    exit;
}

ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$labMarkup = ob_get_clean();
if (getenv('ERC_NOTICE_RENDER_FIXTURE') === '1') {
    echo $labMarkup;
    exit;
}
if (getenv('ERC_NOTICE_LIVE_COLUMNS_FIXTURE') === '1') {
    $noticePlayground = false;
    $noticeLayout = 'columns-v1';
    $liveRevision = 0;
    foreach ($noticeData['notices'] as &$notice) {
        if ($notice['id'] === 3 && getenv('ERC_NOTICE_UNREAD_REPLY_FIXTURE') === '1') {
            $notice['reply_count'] = 2;
            $notice['unread_reply_count'] = 1;
        }
        if ($notice['id'] === 4) {
            $notice['priority'] = 'urgent';
            [$notice['body'], $notice['body_html']] = $formatter->formatBody(
                '',
                '<h3>Formatted briefing</h3><p style="text-align:center"><strong>Read this</strong><br>'
                . '<em>Before handover</em> <u>today</u></p>'
                . '<ul><li><span style="font-size:20px;color:#1a5a80">Check the Rota</span></li>'
                . '<li><a href="https://example.test/briefing">Open briefing</a></li></ul>'
                . '<blockquote>Pass it to the next shift.</blockquote>'
            );
        }
    }
    unset($notice);
    ob_start();
    include dirname(__DIR__) . '/views/notice-board.php';
    echo ob_get_clean();
    exit;
}
if (!str_contains($labMarkup, 'notice-layout-combined-v3')
    || !str_contains($labMarkup, 'data-notice-live-layout="classic"')
    || !str_contains($labMarkup, 'data-notice-lab-view')
    || !str_contains($labMarkup, 'data-notice-classic-row')
    || !str_contains($labMarkup, 'data-notice-favourites-filter')
    || !str_contains($labMarkup, 'data-notice-favourite')
    || !str_contains($labMarkup, 'data-notice-lab-publish')
    || !str_contains($labMarkup, 'name="expires_time"')
    || !str_contains($labMarkup, 'data-notice-reader-count>1/2 read</strong>')
    || !str_contains($labMarkup, 'aria-describedby="notice-reader-count-3"')) {
    throw new RuntimeException('The lab did not render the candidate design and publish action.');
}
if (!preg_match('/<article id="notice-3".*?<\/article>/s', $labMarkup, $labNotice)
    || !preg_match('/<header class="notice-message-letterhead">.*?notice-header-engagement.*?data-notice-read="3".*?data-notice-replies="3".*?data-edit-notice="3".*?data-archive-notice="3".*?<\/header>/s', $labNotice[0])
    || str_contains($labNotice[0], '<footer class="notice-acknowledgement">')
    || str_contains($labNotice[0], 'data-notice-read-label')
    || str_contains($labNotice[0], 'notice-new')
    || str_contains($labNotice[0], 'notice-expiry')
    || !preg_match('/data-notice-expires-at="[^"]+"/', $labNotice[0])) {
    throw new RuntimeException('The candidate should put compact controls and an expiry countdown in the header without separate reading or expiry labels.');
}
if (!preg_match('/<article id="notice-4".*?<\/article>/s', $labMarkup, $optionalNotice)
    || str_contains($optionalNotice[0], 'notice-reading-control')) {
    throw new RuntimeException('A notice with no required readers rendered an empty acknowledgement control.');
}

$noticePlayground = false;
$noticeLayout = 'classic';
$liveRevision = 0;
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$liveMarkup = ob_get_clean();
if (!str_contains($liveMarkup, 'notice-layout-classic')
    || str_contains($liveMarkup, 'data-notice-lab-publish')
    || !str_contains($liveMarkup, 'notice-expiry-countdown')
    || !str_contains($liveMarkup, 'data-notice-favourite')
    || !str_contains($liveMarkup, 'data-notice-reader-count>1 of 2 read</strong>')) {
    throw new RuntimeException('The live board did not retain the original design.');
}

$noticeLayout = 'combined-v1';
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$previousLiveMarkup = ob_get_clean();
if (!str_contains($previousLiveMarkup, 'notice-layout-combined-v1')
    || !str_contains($previousLiveMarkup, '<footer class="notice-acknowledgement">')
    || !str_contains($previousLiveMarkup, 'data-notice-read-label>Mark as read</strong>')) {
    throw new RuntimeException('The previously published design was not preserved.');
}

$noticeLayout = 'combined-v2';
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$previousCompactMarkup = ob_get_clean();
if (!str_contains($previousCompactMarkup, 'notice-layout-combined-v2')
    || !str_contains($previousCompactMarkup, 'notice-new')
    || !str_contains($previousCompactMarkup, 'notice-expiry')) {
    throw new RuntimeException('The previously published compact header design was not preserved.');
}

$noticeLayout = 'combined-v3';
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$publishedMarkup = ob_get_clean();
if (!str_contains($publishedMarkup, 'notice-layout-combined-v3')
    || str_contains($publishedMarkup, 'data-notice-lab-publish')
    || !str_contains($publishedMarkup, 'data-notice-reader-count>1/2 read</strong>')) {
    throw new RuntimeException('The live board did not render the newly published candidate design.');
}

$noticeLayout = 'columns-v1';
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$classicLiveMarkup = ob_get_clean();
if (!str_contains($classicLiveMarkup, 'notice-layout-columns-v1')
    || !str_contains($classicLiveMarkup, 'notice-layout-combined-v3')
    || !str_contains($classicLiveMarkup, 'notice-view-classic')
    || !str_contains($classicLiveMarkup, 'data-notice-classic-row')
    || !str_contains($classicLiveMarkup, 'data-notice-lab-view')
    || str_contains($classicLiveMarkup, 'data-notice-lab-publish')
    || str_contains($classicLiveMarkup, 'data-notice-playground="1"')
    || !str_contains($classicLiveMarkup, 'data-notice-reader-count>1/2 read</strong>')
    || !str_contains($classicLiveMarkup, 'notice-classic-read-line')
    || !preg_match('/<button class="notice-classic-readers"[^>]*data-notice-readers="3"[^>]*>.*?<svg\b.*?<strong id="notice-classic-reader-count-3" data-notice-reader-count>1\/2<\/strong><\/button>/s', $classicLiveMarkup)) {
    throw new RuntimeException('The live Classic view did not share its controls and notice data with the Playground.');
}

$noticeLayout = 'combined-v3';

$user['can_manage_notices'] = true;
$noticeData['taxonomy']['priorities'][2]['name'] = 'Critical';
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$managerMarkup = ob_get_clean();
if (!str_contains($managerMarkup, 'data-manage-notice-taxonomy')
    || !str_contains($managerMarkup, 'data-notice-taxonomy-dialog')
    || !str_contains($managerMarkup, 'Critical</option>')) {
    throw new RuntimeException('Notice Board managers need the category/priority popup and updated priority labels.');
}

$user['position'] = 'Staff';
$user['can_manage_notices'] = false;
foreach ($noticeData['notices'] as &$notice) {
    if ($notice['id'] === 3) $notice['author_user_id'] = -101;
}
unset($notice);
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$readerMarkup = ob_get_clean();
if (!preg_match('/<button class="notice-reader-summary"[^>]*data-notice-readers="3"[^>]*disabled[^>]*>/', $readerMarkup)
    || !str_contains($readerMarkup, 'data-notice-reader-count>1/2 read</strong>')) {
    throw new RuntimeException('Unread viewers should see the count without opening private readership details.');
}

$noticeLayout = 'columns-v1';
ob_start();
include dirname(__DIR__) . '/views/notice-board.php';
$readerClassicMarkup = ob_get_clean();
if (!preg_match('/<button class="notice-classic-readers"[^>]*data-notice-readers="3"[^>]*disabled[^>]*>.*?<svg\b.*?<strong[^>]*data-notice-reader-count>1\/2<\/strong><\/button>/s', $readerClassicMarkup)) {
    throw new RuntimeException('The Classic eye and count must share the same disabled readership button for unread viewers.');
}

echo "Notice Board design render checks passed.\n";
