<?php

declare(strict_types=1);

// Reuse the isolated rota schema and MySQL-to-SQLite adapter. No live records.
ob_start();
require __DIR__ . '/test_rota_temporary_staff.php';
ob_end_clean();

$zone = new DateTimeZone('Europe/London');
$today = (new DateTimeImmutable('today', $zone))->format('Y-m-d');
$offset = static fn (int $days): string => (new DateTimeImmutable($today, $zone))->modify(sprintf('%+d days', $days))->format('Y-m-d');
$db->exec("INSERT INTO users (id, username, display_name, active, position) VALUES
    (3,'new','New Account',1,'ERC'), (4,'existing','Existing Account',1,'ERC'),
    (5,'inactive','Inactive Account',0,'ERC'), (6,'archived','Archived Account',1,'ERC'),
    (7,'scheduled','Scheduled Account',1,'ERC'), (8,'later','Later Occupant',1,'ERC')");
$reset = static function () use ($db, $today, $offset): void {
    foreach (['rota_private_note_reads', 'rota_private_note_replies', 'rota_private_notes', 'rota_cell_notes',
        'rota_entries', 'rota_staff_assignments', 'hub_leave_rota_changes', 'hub_custom_notification_schedules', 'rota_audit_log', 'rota_staff'] as $table) {
        $db->exec('DELETE FROM ' . $table);
    }
    $db->exec("INSERT OR REPLACE INTO rota_shift_types (id,code,name,category,rota_effect,color,text_color) VALUES
        (1,'D','Day','Working','day','#FFFF00','#000000'), (2,'N','Night','Working','night','#FF0000','#000000'),
        (11,'XX','Vacant day','Vacant','vacancy','#FFFF00','#000000'), (12,'XXN','Vacant night','Vacant','vacancy','#FF0000','#000000')");
    $db->exec("INSERT INTO rota_staff (id,user_id,display_name,team_label,active,is_temporary) VALUES
        (101,4,'Existing Account','North team',1,0),(102,NULL,'Vacant','Vacant rota position',1,0),
        (103,NULL,'Temporary Cover','Temporary cover',1,1),(104,6,'Archived Account','ERC team',0,0),
        (105,7,'Scheduled Account','ERC team',1,0)");
    $db->exec("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,team_label,is_vacant,starts_on,ends_on) VALUES
        (101,4,'Existing Account','North team',0,'2020-01-01',NULL),
        (102,NULL,'Vacant','Vacant rota position',1,'2020-01-01',NULL),
        (103,NULL,'Temporary Cover','Temporary cover',0,'2020-01-01','2030-12-31'),
        (104,6,'Archived Account','ERC team',0,'2020-01-01',NULL),
        (105,7,'Scheduled Account','ERC team',0,'{$offset(10)}',NULL)");
    $db->exec("INSERT INTO rota_entries (id,staff_id,shift_date,shift_type_id,display_code,note,text_size_px,confirmed) VALUES
        (2001,102,'{$offset(-1)}',11,'XX','Earlier history',16,0),
        (2002,102,'$today',11,'XX','Keep this note',15,1),
        (2003,102,'{$offset(1)}',12,'XX','Night vacancy',14,0),
        (2004,101,'$today',1,'D','Source shift',16,1),
        (2005,101,'{$offset(1)}',2,'N','Source night',16,0)");
    $db->exec("INSERT INTO rota_private_notes (id,staff_id,shift_date,content,created_by_user_id,updated_by_user_id)
        VALUES (3001,102,'{$offset(-1)}','Private earlier note',1,1)");
};
$position = static function (int $staffId, string $date) use ($db): array {
    $find = $db->prepare('SELECT * FROM rota_staff_assignments WHERE staff_id = ? AND starts_on <= ?
        AND (ends_on IS NULL OR ends_on >= ?) ORDER BY starts_on DESC, id DESC LIMIT 1');
    $find->execute([$staffId, $date, $date]);
    return $find->fetch() ?: [];
};
$entries = static fn (): array => $db->query('SELECT * FROM rota_entries ORDER BY id')->fetchAll();
$fill = static fn (int $accountId, string $date, bool $live = true): array => [
    'source_type' => 'account', 'user_id' => $accountId, 'effective_date' => $date, 'make_live' => $live,
];

$reset();
if (getenv('ERC_ROTA_POSITION_ACCOUNTS_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $user = $manager;
    $month = substr($today, 0, 7);
    $rotaTemporaryEnabled = true;
    $fixtureLayout = getenv('ERC_ROTA_FIXTURE_LAYOUT') ?: 'classic';
    $rotaLayout = $fixtureLayout === 'sticky' ? 'sticky' : 'classic';
    $accounts = [['id' => 3, 'username' => 'new', 'display_name' => 'New Account', 'active' => true, 'on_rota' => false],
        ['id' => 4, 'username' => 'existing', 'display_name' => 'Existing Account', 'active' => true, 'on_rota' => true]];
    ob_start();
    if (str_starts_with($fixtureLayout, 'lab-')) {
        $previewLayout = substr($fixtureLayout, 4); $liveLayout = $previewLayout === 'sticky' ? 'classic' : 'sticky';
        include dirname(__DIR__) . '/views/admin-rota-lab.php';
    } else include dirname(__DIR__) . '/views/rota.php';
    $html = ob_get_clean();
    echo json_encode(['html' => $html, 'data' => $repo->month($month, $manager), 'today' => $today], JSON_THROW_ON_ERROR);
    exit;
}

$originalEntries = $entries();
$staffCount = (int) $db->query('SELECT COUNT(*) FROM rota_staff')->fetchColumn();
$new = $repo->fillPosition(102, $fill(3, $today), $manager);
$check($new['account_added'] && $new['source_staff_id'] === null && $new['linked_staff_id'] === 102, 'New accounts should link directly to the vacant line.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_staff')->fetchColumn() === $staffCount, 'Filling an existing vacant position must not add an extra empty line.');
$check((int) $db->query('SELECT user_id FROM rota_staff WHERE id = 102')->fetchColumn() === 3, 'A current fill must create the account’s current rota link.');
$check((int) $position(102, $today)['user_id'] === 3 && (int) $position(102, $offset(-1))['is_vacant'] === 1, 'Exact-date linking must preserve the earlier occupant.');
$check($entries()[0] === $originalEntries[0], 'Earlier vacancy cells must remain unchanged.');
$check($entries()[1]['display_code'] === 'D' && $entries()[2]['display_code'] === 'N', 'Make live must preserve day/night patterns.');
$check($entries()[1]['note'] === 'Keep this note' && $entries()[1]['text_size_px'] === 15 && $entries()[1]['confirmed'] === 1, 'Activating shifts must not overwrite notes, text size or flags.');
$check($entries()[3] === $originalEntries[3] && $entries()[4] === $originalEntries[4], 'A new account fill must not change unrelated staff shifts.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_private_notes WHERE id = 3001')->fetchColumn() === 1, 'Earlier private notes must be preserved.');
$frozen = $snapshot();
$fails(fn () => $repo->fillPosition(102, $fill(3, $today), $manager), 'already occupies');
$check($snapshot() === $frozen, 'Retrying the same fill must not create duplicate records.');
$repo->cancelPositionChange(102, ['effective_date' => $today], $manager);
$check((int) $position(102, $today)['is_vacant'] === 1 && $db->query('SELECT user_id FROM rota_staff WHERE id = 102')->fetchColumn() === null, 'Cancel a new account fill using the existing position-change system.');

foreach (['account', 'rota'] as $mode) {
    $reset();
    $moved = $repo->fillPosition(102, $mode === 'account' ? $fill(4, $today) : ['source_staff_id' => 101, 'effective_date' => $today, 'make_live' => true], $manager);
    $check(!$moved['account_added'] && $moved['source_staff_id'] === 101, 'Account selection must reuse the existing dated move, as does the original staff selector.');
    $check((int) $position(101, $today)['is_vacant'] === 1 && (int) $position(102, $today)['user_id'] === 4, 'Move the occupant while leaving their old line vacant.');
    $check((int) $position(101, $offset(-1))['user_id'] === 4 && (int) $position(102, $offset(-1))['is_vacant'] === 1, 'Moving must retain both positions’ earlier history.');
    $check($position(102, $today)['team_label'] === 'North team', 'Reuse the existing staff team label.');
    $check((int) $db->query('SELECT COUNT(*) FROM rota_staff WHERE user_id = 4')->fetchColumn() === 1, 'Accounts must never have two current staff links.');
    $check($entries()[3]['display_code'] === 'XX' && $entries()[4]['display_code'] === 'XX', 'The former day/night line becomes vacant.');
    $returned = $repo->fillPosition(101, $fill(4, $today), $manager);
    $check($returned['cancelled'] && count($returned['cancelled_staff_ids']) === 2, 'Selecting the account to move back must retain inverse-move cancellation.');
    $check((int) $position(101, $today)['user_id'] === 4 && (int) $position(102, $today)['is_vacant'] === 1, 'Inverse cancellation must restore the original positions.');
}

$reset();
$future = $repo->fillPosition(102, $fill(3, $offset(5), false), $manager);
$check($future['account_added'] && !$future['made_live'], 'Future fills should allow Make live to remain off.');
$check((int) $position(102, $today)['is_vacant'] === 1 && (int) $position(102, $offset(5))['user_id'] === 3, 'Future linking must start on the selected date, not today.');
$check($db->query('SELECT user_id FROM rota_staff WHERE id = 102')->fetchColumn() === null, 'Future fills must not replace today’s vacant cached identity.');
$check($entries()[1]['display_code'] === 'XX', 'Make live off must preserve vacancy cells.');

$reset();
$archivedHistory = $position(104, $today);
$repo->fillPosition(102, $fill(6, $today), $manager);
$check($position(104, $today) === $archivedHistory, 'Reuse an account with an archived staff link without overwriting archived history.');
$check((int) $db->query('SELECT active FROM rota_staff WHERE id = 104')->fetchColumn() === 0
    && $db->query('SELECT user_id FROM rota_staff WHERE id = 104')->fetchColumn() === null, 'An inactive cached link must not block the new position or reactivate the old one.');

$reset();
foreach ([[$fill(5, $today), 102, $manager, 'active'], [$fill(99999, $today), 102, $manager, 'active'],
    [$fill(3, $today), 101, $manager, 'no longer vacant'], [$fill(3, $today), 103, $manager, 'Temporary'],
    [$fill(3, $today), 104, $manager, 'active vacant'], [$fill(3, $today), 102, $reader, 'permission'],
    [$fill(7, $today), 102, $manager, 'already scheduled'], [$fill(3, '2026-02-31'), 102, $manager, 'valid effective'],
    [['source_type' => 'wrong'], 102, $manager, 'Rota Staff'], [['source_type' => 'account', 'user_id' => -3, 'effective_date' => $today], 102, $manager, 'active']] as [$payload, $target, $actor, $message]) {
    $before = $snapshot();
    $fails(fn () => $repo->fillPosition($target, $payload, $actor), $message);
    $check($snapshot() === $before, 'Rejected fill must roll back all timeline/link changes.');
}

// An earlier bounded period must not conflict with a later scheduled position.
$db->exec("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,team_label,is_vacant,starts_on)
    VALUES (102,8,'Later Occupant','ERC team',0,'{$offset(9)}')");
$bounded = $repo->fillPosition(102, $fill(7, $today), $manager);
$check($position(102, $today)['ends_on'] === $offset(8) && (int) $position(102, $offset(9))['user_id'] === 8, 'Keep the destination’s later scheduled occupant.');
$check((int) $position(105, $offset(10))['user_id'] === 7, 'Keep this account’s later non-overlapping schedule.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_staff WHERE user_id = 7')->fetchColumn() === 1, 'Release only the cached future link before linking the bounded current position.');

// Reusing existing staff must not create duplicate future occupants either.
foreach (['account', 'rota'] as $mode) {
    $reset();
    $db->exec("UPDATE rota_staff_assignments SET ends_on = '{$offset(9)}' WHERE staff_id = 101");
    $db->exec("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,team_label,is_vacant,starts_on)
        VALUES (101,4,'Existing Account','Future team',0,'{$offset(10)}')");
    $before = $snapshot();
    $payload = $mode === 'account' ? $fill(4, $today) : ['source_staff_id' => 101, 'effective_date' => $today];
    $fails(fn () => $repo->fillPosition(102, $payload, $manager), 'already scheduled');
    $check($snapshot() === $before, 'A move must not duplicate a scheduled future return to the original line.');
}

$reset();
$beforeFailure = $snapshot();
$db->exec("CREATE TRIGGER reject_position_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'position_filled'
    BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
try { $repo->fillPosition(102, $fill(3, $today), $manager); throw new RuntimeException('Expected the injected audit failure.'); } catch (PDOException) {}
$check($snapshot() === $beforeFailure && !$db->inTransaction(), 'A DB failure must roll back assignment, cached link, shifts and audit together.');
echo "Vacant position accounts, existing-staff reuse, exact/future dates, conversion, cancellation, archive/history preservation, overlap guards, permissions and rollback passed.\n";
