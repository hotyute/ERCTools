<?php
declare(strict_types=1);

// Shared isolated schema, PDO adapter and roster fixtures; never live data.
ob_start();
require __DIR__ . '/test_rota_position_accounts.php';
ob_end_clean();
$db->exec('DROP TRIGGER reject_position_audit');
$pastStart = (new DateTimeImmutable('first day of this month', $zone))->modify('-2 months');
$pastMonth = $pastStart->format('Y-m');
$vacateDate = $pastStart->format('Y-m-d');
$untilDate = $pastStart->modify('+6 days')->format('Y-m-d');
$resumeDate = $pastStart->modify('+7 days')->format('Y-m-d');
$moveDate = $pastStart->modify('+1 month +13 days')->format('Y-m-d');
$moveBefore = (new DateTimeImmutable($moveDate))->modify('-1 day')->format('Y-m-d');
$before = $pastStart->modify('-1 day')->format('Y-m-d');
$after = $pastStart->modify('+8 days')->format('Y-m-d');
$resetHistory = static function () use ($reset, $db, $vacateDate, $untilDate, $resumeDate, $moveDate, $moveBefore, $before, $after): void {
    $reset();
    $db->exec("UPDATE rota_staff_assignments SET ends_on = '$moveBefore' WHERE staff_id IN (101,102)");
    $db->exec("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,team_label,is_vacant,starts_on,ends_on) VALUES
        (101,NULL,'Vacant','Vacant rota position',1,'$moveDate',NULL),
        (102,4,'Existing Account','North team',0,'$moveDate',NULL)");
    $db->exec("UPDATE rota_staff SET user_id=NULL,display_name='Vacant',team_label='Vacant rota position' WHERE id=101");
    $db->exec("UPDATE rota_staff SET user_id=4,display_name='Existing Account',team_label='North team' WHERE id=102");
    $db->exec("INSERT INTO rota_entries (id,staff_id,shift_date,shift_type_id,display_code,note,text_size_px,confirmed,extra_duty,shift_swap,pattern_changed) VALUES
        (4001,101,'$before',1,'D','Unchanged earlier history',16,1,0,0,0),
        (4002,101,'$vacateDate',1,'D','Keep day metadata',17,1,1,0,0),
        (4003,101,'$untilDate',2,'N','Keep night metadata',14,0,0,1,1),
        (4004,101,'$resumeDate',1,'D','First day on rota',16,1,0,0,0),
        (4005,101,'$after',2,'N','Keep later shift',15,1,0,0,0),
        (4006,101,'$moveBefore',1,'D','Keep next move boundary',16,1,0,0,0),
        (4007,101,'$moveDate',11,'XX','Already scheduled vacancy',16,0,0,0,0)");
    $db->exec("INSERT INTO rota_cell_notes (id,staff_id,shift_date,content,font_size_px) VALUES (4101,101,'$untilDate','Retain cell note',17)");
    $db->exec("INSERT INTO rota_private_notes (id,staff_id,shift_date,content,created_by_user_id,updated_by_user_id)
        VALUES (4102,101,'$untilDate','Retain private note',1,1)");
};
$resetHistory();
if (getenv('ERC_ROTA_HISTORY_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $user = $manager; $month = $pastMonth; $rotaTemporaryEnabled = true;
    $accounts = [['id' => 3, 'username' => 'new', 'display_name' => 'New Account', 'active' => true, 'on_rota' => false]];
    ob_start(); include dirname(__DIR__) . '/views/rota.php'; $html = ob_get_clean();
    echo json_encode(['html' => $html, 'data' => $repo->month($pastMonth, $manager), 'month' => $pastMonth,
        'start' => $vacateDate, 'until' => $untilDate, 'resume' => $resumeDate], JSON_THROW_ON_ERROR);
    exit;
}
$allRows = static fn (): array => $db->query('SELECT * FROM rota_entries ORDER BY id')->fetchAll();
$original = $allRows();
$originalNotes = $db->query('SELECT * FROM rota_private_notes ORDER BY id')->fetchAll();
$originalCellNotes = $db->query('SELECT * FROM rota_cell_notes ORDER BY id')->fetchAll();
$originalStaff = $db->query('SELECT * FROM rota_staff ORDER BY id')->fetchAll();
$changed = $repo->vacatePosition(101, ['effective_date' => $vacateDate, 'vacant_until' => $untilDate], $manager);
$check($changed['vacant_until'] === $untilDate && $changed['converted_entries'] === 2, 'Only the bounded historical period should be converted.');
$check((int) $position(101, $before)['user_id'] === 4, 'Dates before the selected correction must remain intact.');
foreach ([$vacateDate, $untilDate] as $date) $check((bool) $position(101, $date)['is_vacant'] && $position(101, $date)['user_id'] === null, 'Vacancy dates must have no occupant.');
$check((int) $position(101, $resumeDate)['user_id'] === 4 && $position(101, $resumeDate)['team_label'] === 'North team', 'The original person must resume on the following day.');
$check((bool) $position(101, $moveDate)['is_vacant'] && (int) $position(102, $moveDate)['user_id'] === 4, 'A later move must remain untouched on both lines.');
foreach ($allRows() as $index => $entry) {
    $expected = $original[$index];
    if (in_array((int) $entry['id'], [4002,4003], true)) {
        $expected['shift_type_id'] = (int) $entry['id'] === 4002 ? 11 : 12;
        $expected['display_code'] = 'XX'; $expected['updated_by_user_id'] = 1;
    }
    $check($entry === $expected, 'Converting a historical vacancy overwrote shift metadata or later entries.');
}
$check($db->query('SELECT * FROM rota_staff ORDER BY id')->fetchAll() === $originalStaff, 'Current account links or the later position were changed.');
$check($db->query('SELECT * FROM rota_private_notes ORDER BY id')->fetchAll() === $originalNotes && $db->query('SELECT * FROM rota_cell_notes ORDER BY id')->fetchAll() === $originalCellNotes, 'Historical notes must not be overwritten.');
$frozen = $snapshot();
foreach ([
    [101, ['effective_date' => $vacateDate], $manager, 'already vacant'],
    [101, ['effective_date' => $resumeDate, 'vacant_until' => $moveDate], $manager, 'next scheduled'],
    [101, ['effective_date' => $resumeDate, 'vacant_until' => $untilDate], $manager, 'end date'],
    [101, ['effective_date' => $resumeDate, 'vacant_until' => '2026-02-31'], $manager, 'valid effective'],
    [101, ['effective_date' => $resumeDate], $reader, 'permission'],
    [103, ['effective_date' => $resumeDate], $manager, 'Temporary cover'],
    [999, ['effective_date' => $resumeDate], $manager, 'not active'],
    [101, ['effective_date' => $pastStart->modify('-4 years')->format('Y-m-d')], $manager, 'supported rota range'],
] as [$id, $payload, $actor, $message]) {
    $fails(fn () => $repo->vacatePosition($id, $payload, $actor), $message);
    $check($snapshot() === $frozen, 'Rejected historical changes must roll back completely.');
}
$fails(fn () => $repo->cancelPositionChange(101, ['effective_date' => $vacateDate], $reader), 'permission');
$repo->cancelPositionChange(101, ['effective_date' => $vacateDate], $manager);
$check((int) $position(101, $vacateDate)['user_id'] === 4 && (int) $position(101, $resumeDate)['user_id'] === 4, 'Historical cancellation must restore the original person.');
$check((bool) $position(101, $moveDate)['is_vacant'] && (int) $position(102, $moveDate)['user_id'] === 4, 'Cancelling must preserve later moves.');
$check($allRows() === array_map(static function (array $entry): array { if (in_array((int) $entry['id'], [4002,4003], true)) $entry['updated_by_user_id'] = 1; return $entry; }, $original), 'Cancellation must restore shifts without losing metadata.');

$resetHistory();
$ongoing = $repo->vacatePosition(101, ['effective_month' => $pastMonth], $manager);
$check($ongoing['effective_date'] === $vacateDate && $ongoing['vacant_until'] === $moveBefore, 'Legacy month fields and ongoing vacancies must remain bounded by the next scheduled change.');
$check((int) $position(102, $moveDate)['user_id'] === 4, 'An ongoing historical correction must not overwrite a later move.');

$reset();
$repo->fillPosition(102, $fill(3, $resumeDate), $manager);
$check((int) $position(102, $resumeDate)['user_id'] === 3 && (bool) $position(102, $untilDate)['is_vacant'], 'Account fills must support exact historical dates.');
$repo->cancelPositionChange(102, ['effective_date' => $resumeDate], $manager);
$check((bool) $position(102, $resumeDate)['is_vacant'], 'Historical account fills must remain cancellable.');

// Ending exactly at a later boundary must keep that next assignment unchanged.
$resetHistory();
$nextBefore = $position(101, $moveDate);
$boundary = $repo->vacatePosition(101, ['effective_date' => $vacateDate, 'vacant_until' => $moveBefore], $manager);
$check($boundary['vacant_until'] === $moveBefore && $position(101, $moveDate) === $nextBefore, 'An end date must not replace an already scheduled next occupant.');

$resetHistory();
$beforeFailure = $snapshot();
$db->exec("CREATE TRIGGER reject_historical_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'position_vacated'
    BEGIN SELECT RAISE(ABORT, 'fixture historical audit failure'); END");
try { $repo->vacatePosition(101, ['effective_date' => $vacateDate, 'vacant_until' => $untilDate], $manager); throw new RuntimeException('Expected injected DB failure.'); } catch (PDOException) {}
$check($snapshot() === $beforeFailure && !$db->inTransaction(), 'Failure must roll back both dated boundaries, conversions and current links.');
echo "Historical rota vacancies: exact/bounded dates, day/night patterns, start dates, later moves, current links, notes/flags, validation, permissions, rollback, cancellation and account fills passed.\n";
