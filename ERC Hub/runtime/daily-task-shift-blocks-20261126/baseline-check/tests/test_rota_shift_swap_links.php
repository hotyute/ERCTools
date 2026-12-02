<?php

declare(strict_types=1);

require __DIR__ . '/leave-working-shifts-fixture.php';
require __DIR__ . '/_rota-days-owed-links-schema.php';
require_once dirname(__DIR__) . '/src/RotaDaysOwedLinkRepository.php';

$daysOwedLinks = new ERCHub\RotaDaysOwedLinkRepository($db);
$repo = new ERCHub\RotaRepository($db, 'Europe/London', daysOwedLinks: $daysOwedLinks);

$sourceDate = new DateTimeImmutable('first day of next month +10 days', new DateTimeZone('Europe/London'));
$targetDate = $sourceDate->modify('+1 month');
$source = $sourceDate->format('Y-m-d');
$target = $targetDate->format('Y-m-d');
$sourceMonth = $sourceDate->format('Y-m');
$targetMonth = $targetDate->format('Y-m');
$doDate = $sourceDate->modify('+1 day')->format('Y-m-d');

$db->exec("INSERT INTO rota_staff (id, display_name) VALUES (8801, 'Shift cover'), (8802, 'Another worker');
    INSERT INTO rota_staff_assignments (staff_id, display_name, team_label, starts_on) VALUES
    (8801, 'Shift cover', 'ERC team', '2020-01-01'), (8802, 'Another worker', 'ERC team', '2020-01-01');
    INSERT INTO rota_shift_types (id, code, name, rota_effect, color, text_color)
    VALUES (8801, 'DO', 'Days owed', 'none', '#397ADD', '#FFFFFF')");
$save = static fn (int $staff, string $date, array $shift = []): array => $repo->saveCell(
    $shift + ['staff_id' => $staff, 'date' => $date, 'kind' => 'shift', 'type_code' => 'D'], $manager
);
$night = $save(8801, $target, ['type_code' => 'N', 'work_start_time' => '19:00', 'work_end_time' => '07:00', 'note' => 'Overnight cover']);
$spare = $save(8802, $target);
$leaveEntry = $save(8802, $source, ['type_code' => 'L']);
$do = $save(8800, $doDate, ['type_code' => 'DO']);
if (getenv('ERC_ROTA_SWAP_LINK_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $day = $save(8800, $source, ['note' => 'Day shift']);
    $pages = [];
    $monthData = [];
    foreach ([$sourceMonth, $targetMonth] as $month) {
        $monthData[$month] = $repo->month($month, $reader);
        foreach (['editor' => $manager, 'reader' => $reader] as $access => $user) {
            $rotaTemporaryEnabled = true;
            $rotaLayout = $access === 'editor' ? 'classic' : 'sticky';
            ob_start();
            include dirname(__DIR__) . '/views/rota.php';
            $pages[$month][$access] = ob_get_clean();
        }
    }
    echo json_encode(compact('source', 'target', 'sourceMonth', 'targetMonth', 'pages', 'monthData', 'day', 'night', 'doDate', 'do'), JSON_THROW_ON_ERROR);
    exit;
}
$check(array_column($repo->shiftSwapOptions($source), 'id') === [], 'Leave or empty cells must not be offered as shifts.');
$check(array_column($repo->shiftSwapOptions($target), 'display_name') === ['Another worker', 'Shift cover'], 'Show saved working shifts and their dated names.');
$fails(fn () => $repo->shiftSwapOptions('2026-02-30'), 'valid swap date');

$revision = $repo->revision($targetMonth);
$day = $save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $night['id']]);
$check(($day['swap_link']['id'] ?? null) === $night['id'], 'The first save must return the selected partner.');
$readTarget = static fn (): array => $repo->month($targetMonth, $reader)['entries']['8801:' . $target];
$paired = $readTarget();
$check($paired['shift_swap'] && ($paired['swap_link']['id'] ?? null) === $day['id'], 'Readers must see the reciprocal link.');
$check($paired['work_start_time'] === '19:00' && $paired['work_end_time'] === '07:00'
    && $paired['display_code'] === 'N' && $paired['note'] === 'Overnight cover', 'Linking must preserve the partner shift details.');
$check($repo->revision($targetMonth) > $revision, 'The partner month must receive a live revision.');
$check(($save(8800, $source, ['shift_swap' => true, 'note' => 'Updated note'])['swap_link']['id'] ?? null) === $night['id'],
    'A normal shift edit must preserve the link.');

$linkCount = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM rota_shift_swap_links')->fetchColumn();
$fails(fn () => $save(8802, $target, ['shift_swap' => true, 'swap_link_id' => $night['id']]), 'already linked');
$fails(fn () => $save(8802, $target, ['shift_swap' => true, 'swap_link_id' => $spare['id']]), 'different shift');
$fails(fn () => $save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $spare['id']]), 'has changed');
$check($linkCount() === 2 && $readTarget()['swap_link']['id'] === $day['id'], 'A failed save must preserve the original pair.');

$save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $spare['id'], 'previous_swap_link_id' => $night['id']]);
$check($linkCount() === 2 && !isset($readTarget()['swap_link']), 'Replacing a link must clear its old partner.');
$save(8802, $target, ['shift_swap' => true, 'swap_link_id' => null, 'previous_swap_link_id' => $day['id']]);
$check($linkCount() === 0, 'A partner must be able to unlink both shifts.');

$save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $night['id']]);
$revision = $repo->revision($targetMonth);
$save(8800, $source, ['kind' => 'text', 'text' => 'Cover being reviewed']);
$check($linkCount() === 0 && $repo->revision($targetMonth) > $revision, 'Converting a linked shift to text must update both months.');

$save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $night['id']]);
$db->prepare('INSERT INTO hub_leave_request_days VALUES (501, ?, 0)')->execute([$source]);
$leave = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$db->beginTransaction();
(new ReflectionMethod($leave, 'applyToRota'))->invoke($leave, ['id' => 501, 'user_id' => 2], $manager);
$db->commit();
$check($linkCount() === 0 && !isset($readTarget()['swap_link']), 'Approved leave must remove a swap link.');

$save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $night['id']]);
$save(8800, $source, ['shift_swap' => false]);
$check($linkCount() === 0, 'Turning off the swap marker must unlink both entries.');

$readDo = static fn (): array => $repo->month($sourceMonth, $reader)['entries']['8800:' . $doDate];
$saveDo = static fn (array $change = []): array => $save(8800, $doDate, $change + ['type_code' => 'DO']);
$doLinkCount = static fn (): int => (int) $db->query('SELECT COUNT(*) FROM rota_days_owed_links')->fetchColumn();
$revision = $repo->revision($targetMonth);
$savedDo = $saveDo(['do_link_id' => $night['id']]);
$check($savedDo['do_link']['id'] === $night['id'] && $readDo()['do_link']['id'] === $night['id'], 'The DO must retain its link after reopening.');
$targetWithDo = $readTarget();
$check(array_column($targetWithDo['linked_dos'], 'id') === [$do['id']] && !isset($targetWithDo['swap_link']),
    'The working shift must link back to the DO separately from its swap flag.');
$check($repo->revision($targetMonth) > $revision && $doLinkCount() === 1, 'Linking a DO must update both months.');
$check($saveDo(['note' => 'Checked cover'])['do_link']['id'] === $night['id'], 'An ordinary DO edit must keep the link.');
$check($saveDo(['do_link_id' => $night['id']])['do_link']['id'] === $night['id'] && $doLinkCount() === 1, 'A repeated save must be idempotent.');
$fails(fn () => $saveDo(['do_link_id' => $spare['id']]), 'has changed');
$fails(fn () => $saveDo(['do_link_id' => $leaveEntry['id'], 'previous_do_link_id' => $night['id']]), 'working shift');
$fails(fn () => $saveDo(['do_link_id' => $do['id'], 'previous_do_link_id' => $night['id']]), 'different shift');
$fails(fn () => $save(8800, $source, ['do_link_id' => $night['id']]), 'Choose Days Owed');
$check($doLinkCount() === 1 && $readDo()['do_link']['id'] === $night['id'], 'A failed DO save must preserve its existing link.');
$save(8802, $doDate, ['type_code' => 'DO', 'do_link_id' => $night['id']]);
$check(count($readTarget()['linked_dos']) === 2, 'A working shift can have more than one referring DO.');
$save(8802, $doDate, ['kind' => 'text', 'text' => 'Replacement']);
$check($doLinkCount() === 1 && array_column($readTarget()['linked_dos'], 'id') === [$do['id']], 'Replacing one DO must preserve the others.');
$saveDo(['do_link_id' => $spare['id'], 'previous_do_link_id' => $night['id']]);
$check(!isset($readTarget()['linked_dos']) && $readDo()['do_link']['id'] === $spare['id'], 'Editing a DO link must move its backlink.');
$save(8802, $target, ['type_code' => 'L']);
$check($doLinkCount() === 0 && !isset($readDo()['do_link']), 'Converting the target to a nonworking shift must remove the link.');
$saveDo(['do_link_id' => $night['id']]);
$saveDo(['do_link_id' => null, 'previous_do_link_id' => $night['id']]);
$check($doLinkCount() === 0, 'The DO editor must be able to unlink the shift.');
$saveDo(['do_link_id' => $night['id']]);
$db->prepare('INSERT INTO hub_leave_request_days VALUES (502, ?, 0)')->execute([$doDate]);
$leaveWithLinks = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London', daysOwedLinks: $daysOwedLinks);
$db->beginTransaction();
(new ReflectionMethod($leaveWithLinks, 'applyToRota'))->invoke($leaveWithLinks, ['id' => 502, 'user_id' => 2], $manager);
$db->commit();
$check($doLinkCount() === 0 && !isset($readTarget()['linked_dos']), 'Approved leave replacing a DO must remove its link.');

$saveDo(['do_link_id' => $night['id']]);
$save(8800, $source, ['shift_swap' => true, 'swap_link_id' => $night['id']]);
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('DELETE FROM rota_entries WHERE id = ' . $night['id']);
$check($linkCount() === 0, 'Deleting either entry must cascade to both link records.');
$check($doLinkCount() === 0, 'Deleting the working shift must also cascade to DO links.');

$observer = ['position' => 'Observer', 'observer_modules' => ['rota']];
$optionsPath = '/api/rota/shift-swap-options';
$check(!ERCHub\ObserverAccess::allows($observer, $optionsPath, 'GET'), 'Read-only Observers cannot use the edit field.');
$check(ERCHub\ObserverAccess::allows($observer + ['observer_write_modules' => ['rota']], $optionsPath, 'GET'),
    'An Observer with Rota write access can choose available shifts.');

echo "Rota swap links passed: both months, roster candidates, reciprocal access, replacement, conflicts, unlink, text, leave and deleted entries.\n";
echo "Rota DO links passed: cross-month backlinks, multiple DOs, stale edits, replacements, approved leave and cascade cleanup.\n";
