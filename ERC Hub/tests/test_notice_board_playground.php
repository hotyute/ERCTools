<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardRepository.php';
require dirname(__DIR__) . '/src/NoticeBoardPlayground.php';

use ERCHub\NoticeBoardPlayground;
use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$_SESSION = [];
// The lab keeps its posts in session but reads the shared taxonomy settings.
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE hub_notice_taxonomy (id INTEGER PRIMARY KEY, config_json TEXT NOT NULL)');
$formatter = new NoticeBoardRepository($pdo, new NotificationRepository($pdo));
$actor = ['id' => 7, 'username' => 'test-admin', 'display_name' => 'Test Admin', 'position' => 'Administrator'];
$lab = new NoticeBoardPlayground($formatter, $actor);

$initial = $lab->overview();
check(count($initial['notices']) === 3, 'Expected three sample notices.');
check(count($initial['sticky_notices']) === 2, 'Expected two sample stickies.');
check($initial['stats']['unread'] === 1, 'Expected one notice awaiting acknowledgement.');

$tomorrow = (new DateTimeImmutable('tomorrow', new DateTimeZone('Europe/London')))->format('Y-m-d');
$expectedExpiry = (new DateTimeImmutable($tomorrow . ' 14:30', new DateTimeZone('Europe/London')))
    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
check($formatter->expiryInstantForInput('2026-07-01', '', false)?->format('Y-m-d\TH:i:s\Z') === '2026-07-01T23:59:59Z', 'Date-only expiry changed.');
check($formatter->expiryInstantForInput('2026-07-01', '14:30', false)?->format('Y-m-d\TH:i:s\Z') === '2026-07-01T13:30:00Z', 'UK summer-time conversion failed.');
$normaliseNotice = new ReflectionMethod($formatter, 'normaliseNotice');
$storedNotice = [
    'id' => 1, 'author_user_id' => 7, 'legacy_author_id' => null, 'updated_by_user_id' => null,
    'pinned' => 0, 'kind' => 'standard', 'body' => 'Notice', 'body_html' => '',
    'created_at' => '2026-07-01T12:00:00Z', 'expires_at' => '2026-07-01T13:30:00Z',
    'expires_on' => '2026-07-01',
];
$timedNotice = $normaliseNotice->invoke($formatter, $storedNotice);
check($timedNotice['expires_on'] === '2026-07-01' && $timedNotice['expires_time'] === '14:30', 'Saved expiry time was not returned for editing.');
$storedNotice['expires_at'] = '2026-07-01T23:59:59Z';
$dateOnlyNotice = $normaliseNotice->invoke($formatter, $storedNotice);
check($dateOnlyNotice['expires_time'] === '', 'An existing date-only expiry acquired a clock time.');
foreach ([['', '14:30'], ['2026-02-30', '14:30'], [$tomorrow, '25:00']] as [$date, $time]) {
    try {
        $formatter->expiryInstantForInput($date, $time);
        throw new RuntimeException('Invalid notice expiry was accepted.');
    } catch (InvalidArgumentException) {
        // Invalid combinations must not be saved by either board.
    }
}

$notice = $lab->saveNotice(null, [
    'kind' => 'standard', 'title' => 'Practice title', 'body' => 'Practice content',
    'category' => 'General', 'priority' => 'urgent', 'required_user_ids' => [7, -101],
    'expires_on' => $tomorrow, 'expires_time' => '14:30',
]);
check($notice['title'] === 'Practice title', 'The practice notice was not created.');
check($notice['audience_count'] === 2, 'Required readers were not retained.');
check($notice['expires_at'] === $expectedExpiry && $notice['expires_time'] === '14:30', 'Timed playground expiry was not retained.');
check(!$notice['is_favourite'], 'New playground notices should not start as favourites.');
check($lab->setFavourite($notice['id'], true), 'The playground favourite was not set.');
$updated = $lab->saveNotice($notice['id'], ['kind' => 'standard', 'title' => 'Edited practice title', 'body' => 'Practice content']);
check($updated['title'] === 'Edited practice title', 'Practice edit did not apply.');
check($updated['audience_count'] === 2, 'A partial edit cleared required readers.');
check($updated['expires_at'] === $expectedExpiry, 'A partial edit cleared the expiry time.');
check($updated['is_favourite'], 'Editing removed the playground favourite.');
check(!$lab->setFavourite($notice['id'], false), 'The playground favourite was not removed.');
check(!array_values(array_filter($lab->overview()['notices'], static fn (array $row): bool => $row['id'] === $notice['id']))[0]['is_favourite'], 'The removed favourite remained on the playground.');

$read = $lab->setRead($notice['id'], true);
check($read['is_read'] && $read['readership']['read_count'] === 1, 'Read confirmation failed.');
$discussion = $lab->addReply($notice['id'], 'A test reply');
check($discussion['reply_count'] === 1, 'Reply was not added.');
$ownReply = $discussion['replies'][0];
check($ownReply['can_edit'], 'The playground does not expose editing for an owned reply.');
$lab->setReplyLike($notice['id'], $ownReply['id'], true);
$sampleLike = $lab->setReplyLike($notice['id'], $ownReply['id'], true)['replies'][0];
check($sampleLike['liked_by_me'] && $sampleLike['like_count'] === 1, 'The Lab did not keep a single practice like.');
$discussion = $lab->editReply($notice['id'], $ownReply['id'], 'A corrected test reply', $ownReply['body']);
check($discussion['updated'] && $discussion['reply_count'] === 1 && $discussion['replies'][0]['created_at'] === $ownReply['created_at'], 'The playground edit recreated the reply.');
check($discussion['replies'][0]['body'] === 'A corrected test reply', 'The playground edit did not update its isolated state.');
try { $lab->editReply($notice['id'], $ownReply['id'], 'A stale edit', $ownReply['body']); throw new RuntimeException('A stale playground edit was accepted.'); }
catch (InvalidArgumentException) { }
check(!$lab->editReply($notice['id'], $ownReply['id'], 'A corrected test reply')['updated'], 'An unchanged playground reply must not be marked updated.');
check($lab->replies($notice['id'])['replies'][0]['liked_by_me'], 'Editing the Lab reply lost its like.');
check(!$lab->setReplyLike($notice['id'], $ownReply['id'], false)['replies'][0]['liked_by_me'], 'The Lab like could not be removed.');
$afterDeletion = $lab->deleteReply($notice['id'], $ownReply['id']);
check($afterDeletion['reply_count'] === 0 && $afterDeletion['replies'] === [], 'A deleted playground reply remained in the discussion.');

$ownNotice = $lab->saveNotice(null, [
    'kind' => 'standard', 'title' => 'Author follow-up', 'body' => 'A notice for another reader',
    'required_user_ids' => [-101],
]);
check(!$ownNotice['is_required'] && !$ownNotice['is_read'] && $ownNotice['can_reply'], 'An author outside the audience cannot reply on the playground.');
check($lab->replies($ownNotice['id'])['can_reply'], 'The playground composer blocks the author.');
check($lab->addReply($ownNotice['id'], 'My own follow-up')['reply_count'] === 1, 'The playground rejected the author reply.');
$ownNotice = array_values(array_filter($lab->overview()['notices'], static fn (array $row): bool => $row['id'] === $ownNotice['id']))[0];
check(!$ownNotice['is_read'] && $ownNotice['audience_count'] === 1 && $ownNotice['read_count'] === 0, 'The author reply changed playground read receipts.');
$lab->archive($ownNotice['id']);

$lab->archive($notice['id']);
check(count($lab->overview()['notices']) === 3, 'Archived notice remains on the active board.');
$lab->reset();
check(count($lab->overview()['notices']) === 3, 'Reset did not restore the sample board.');

echo "Notice Board playground checks passed.\n";
