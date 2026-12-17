<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/RotaRepository.php';
require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';

use ERCHub\RotaRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace([' FOR UPDATE', 'INSERT IGNORE', '? = 1'], ['', 'INSERT OR IGNORE', 'CAST(? AS INTEGER) = 1'], $query);
        if (str_contains($query, 'UPDATE rota_entries re')) {
            $query = preg_replace('/UPDATE rota_entries re\s+JOIN rota_shift_types current_type ON current_type.id = re.shift_type_id\s+SET re.shift_type_id = \?, re.display_code = \?, re.updated_by_user_id = \?/',
                'UPDATE rota_entries AS re SET shift_type_id = ?, display_code = ?, updated_by_user_id = ?', $query);
            $query = str_replace(['current_type.rota_effect', 'current_type.code'],
                ['(SELECT rota_effect FROM rota_shift_types WHERE id = re.shift_type_id)', '(SELECT code FROM rota_shift_types WHERE id = re.shift_type_id)'], $query);
        }
        if (str_contains($query, 'ON DUPLICATE KEY UPDATE')) {
            $conflict = match (true) {
                str_contains($query, 'INSERT INTO rota_private_note_reads') => 'note_id, user_id',
                str_contains($query, 'INSERT INTO hub_live_revisions') => 'channel',
                str_contains($query, 'INSERT INTO hub_portal_settings') => 'setting_key',
                str_contains($query, 'INSERT INTO hub_user_preferences') => 'user_id, preference_key',
                str_contains($query, 'INSERT INTO rota_day_note_repeats') => 'row_id, shift_date',
                str_contains($query, 'INSERT INTO rota_day_notes') => 'shift_date',
                str_contains($query, 'INSERT INTO rota_supplementary_day_notes') => 'row_id, shift_date',
                default => 'staff_id, shift_date',
            };
            $query = str_replace('ON DUPLICATE KEY UPDATE', 'ON CONFLICT(' . $conflict . ') DO UPDATE SET', $query);
            $query = preg_replace('/VALUES\((\w+)\)/', 'excluded.$1', $query);
            $query = str_replace('GREATEST(', 'MAX(', $query);
        }
        return parent::prepare($query, $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        return parent::query(str_replace(' FOR UPDATE', '', $query), $fetchMode, ...$fetchModeArgs);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('DATE_FORMAT', static function (?string $value, string $format): ?string {
    return $value === null ? null : (new DateTimeImmutable($value))->format(strtr($format,
        ['%Y' => 'Y', '%m' => 'm', '%d' => 'd', '%H' => 'H', '%i' => 'i', '%s' => 's', 'T' => '\\T', 'Z' => '\\Z']));
}, 2);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, active INTEGER,
    position TEXT, initials TEXT DEFAULT '', avatar_colour TEXT DEFAULT '')");
$db->exec("INSERT INTO users (id, username, display_name, active, position) VALUES (1, 'manager', 'Rota Manager', 1, 'Administrator'),
    (2, 'reader', 'Rota Reader', 1, 'ERC')");
$db->exec("CREATE TABLE hub_employee_shifts (user_id INTEGER PRIMARY KEY, shift_code TEXT NOT NULL,
    revision INTEGER NOT NULL DEFAULT 1, updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL,
    updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE hub_site_edit_audit (action TEXT, target_key TEXT, previous_value TEXT, new_value TEXT,
    actor_user_id INTEGER, actor_username TEXT)");
$db->exec("CREATE TABLE rota_staff (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE,
    display_name TEXT, team_label TEXT DEFAULT 'ERC team', display_order INTEGER DEFAULT 0, active INTEGER DEFAULT 1,
    is_temporary INTEGER DEFAULT 0, description TEXT DEFAULT '', merged_into_staff_id INTEGER)");
$db->exec("CREATE TABLE rota_staff_assignments (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, user_id INTEGER,
    display_name TEXT, team_label TEXT, is_vacant INTEGER DEFAULT 0, starts_on TEXT, ends_on TEXT, changed_by_user_id INTEGER)");
$db->exec("CREATE TABLE rota_shift_types (id INTEGER PRIMARY KEY, code TEXT, name TEXT, category TEXT, rota_effect TEXT,
    color TEXT, text_color TEXT, sort_order INTEGER DEFAULT 0, active INTEGER DEFAULT 1)");
$db->exec("INSERT INTO rota_shift_types (id, code, name, category, rota_effect, color, text_color) VALUES
    (1, 'D', 'Day', 'Working', 'day', '#FFFF00', '#000000'), (2, 'N', 'Night', 'Working', 'night', '#FF0000', '#000000')");
$db->exec("CREATE TABLE rota_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, shift_date TEXT, shift_type_id INTEGER,
    display_code TEXT, text_size_px INTEGER, wrap_text INTEGER NOT NULL DEFAULT 1, work_start_time TEXT, work_end_time TEXT, work_shift_type TEXT,
    note TEXT, confirmed INTEGER DEFAULT 0, extra_duty INTEGER DEFAULT 0,
    shift_swap INTEGER DEFAULT 0, pattern_changed INTEGER DEFAULT 0, pending_confirmation INTEGER DEFAULT 0,
    updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(staff_id, shift_date))");
require __DIR__ . '/_rota-shift-swap-links-schema.php';
$db->exec("CREATE TABLE rota_cell_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, shift_date TEXT, content TEXT,
    text_color TEXT, font_size_px INTEGER, is_bold INTEGER DEFAULT 0, is_italic INTEGER DEFAULT 0, is_underline INTEGER DEFAULT 0,
    text_align TEXT DEFAULT 'center', updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(staff_id, shift_date))");
$db->exec("CREATE TABLE rota_private_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, staff_id INTEGER, shift_date TEXT, content TEXT,
    created_by_user_id INTEGER, updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE(staff_id, shift_date))");
$db->exec("CREATE TABLE rota_private_note_replies (id INTEGER PRIMARY KEY AUTOINCREMENT, note_id INTEGER, user_id INTEGER,
    content TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(note_id) REFERENCES rota_private_notes(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL)");
$db->exec("CREATE TABLE rota_private_note_reads (note_id INTEGER, user_id INTEGER, last_read_reply_id INTEGER DEFAULT 0,
    read_at TEXT DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(note_id, user_id),
    FOREIGN KEY(note_id) REFERENCES rota_private_notes(id) ON DELETE CASCADE,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE)");
$db->exec("CREATE TABLE rota_day_notes (shift_date TEXT PRIMARY KEY, note TEXT, note_ends_on TEXT, background_color TEXT,
    note_text_color TEXT, note_font_size_px INTEGER, note_bold INTEGER DEFAULT 0, note_italic INTEGER DEFAULT 0,
    note_underline INTEGER DEFAULT 0, note_align TEXT DEFAULT 'center', updated_by_user_id INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE rota_bank_holidays (holiday_date TEXT, title TEXT, source TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
$db->exec("CREATE TABLE rota_months (month_start TEXT PRIMARY KEY, status TEXT DEFAULT 'draft', announcement TEXT,
    published_at TEXT, updated_at TEXT DEFAULT CURRENT_TIMESTAMP)");
require __DIR__ . '/_rota-day-note-rows-schema.php';
$db->exec("CREATE TABLE rota_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT, staff_id INTEGER,
    shift_date TEXT, summary TEXT, actor_user_id INTEGER, actor_username TEXT)");
$db->exec("CREATE TABLE hub_leave_rota_changes (id INTEGER PRIMARY KEY, staff_id INTEGER, leave_request_id INTEGER,
    leave_date TEXT, applied_entry_id INTEGER, previous_entry_json TEXT, UNIQUE(leave_request_id, staff_id, leave_date))");
$db->exec("CREATE TABLE hub_custom_notification_schedules (id INTEGER PRIMARY KEY, source_staff_id INTEGER, title TEXT)");

$manager = ['id' => 1, 'username' => 'manager', 'position' => 'Administrator', 'can_edit_rota' => true];
$reader = ['id' => 2, 'username' => 'reader', 'position' => 'ERC', 'can_edit_rota' => false];
$repo = new RotaRepository($db, 'Europe/London');
$cover = static function (string $start, string $end, string $name = 'Ada Cover'): array {
    return ['display_name' => $name, 'description' => 'Experienced office cover — North team', 'team_label' => 'Temporary cover',
        'starts_on' => $start, 'ends_on' => $end, 'shifts' => [['date' => $start, 'effect' => 'day'], ['date' => $end, 'effect' => 'night']]];
};
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};
$fails = static function (callable $action, string $part) use ($check, $db): void {
    try { $action(); } catch (InvalidArgumentException $error) {
        $check(str_contains($error->getMessage(), $part), 'Unexpected validation: ' . $error->getMessage());
        $check(!$db->inTransaction(), 'Validation left a transaction open.');
        return;
    }
    throw new RuntimeException('Expected validation containing ' . $part);
};
$snapshot = static function () use ($db): array {
    $result = [];
    foreach (['rota_staff', 'rota_staff_assignments', 'rota_entries', 'rota_cell_notes', 'rota_private_notes',
        'hub_leave_rota_changes', 'hub_custom_notification_schedules', 'rota_audit_log'] as $table) {
        $result[$table] = $db->query("SELECT * FROM $table ORDER BY id")->fetchAll();
    }
    return $result;
};

$original = $repo->addTemporaryStaff($cover('2026-08-02', '2026-08-04'), $manager);
$originalId = $original['id'];
$oldPeriod = $db->query('SELECT * FROM rota_staff_assignments')->fetchAll();
$oldEntries = $db->query('SELECT * FROM rota_entries ORDER BY id')->fetchAll();
$reusePayload = ['reuse_staff_id' => $originalId] + $cover('2026-10-03', '2026-10-05', 'Do not rename Ada');
$reusePayload['description'] = 'Do not replace her saved description';
$reused = $repo->addTemporaryStaff($reusePayload, $manager);
$repo->addTemporaryStaff(['reuse_staff_id' => $originalId] + $cover('2026-10-15', '2026-10-17'), $manager);
$check($reused['id'] === $originalId && $reused['reused'], 'Reuse created another staff identity.');
$check($reused['display_name'] === 'Ada Cover' && $reused['description'] === $original['description'], 'Reuse overwrote saved identity details.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_staff')->fetchColumn() === 1, 'Reuse increased the staff count.');
$check($oldPeriod === $db->query("SELECT * FROM rota_staff_assignments WHERE starts_on LIKE '2026-08%' ORDER BY id")->fetchAll(), 'Reuse changed a past cover period.');
$check($oldEntries === $db->query("SELECT * FROM rota_entries WHERE shift_date LIKE '2026-08%' ORDER BY id")->fetchAll(), 'Reuse changed historical shifts.');
$unchanged = $snapshot();
$fails(fn () => $repo->addTemporaryStaff(['reuse_staff_id' => $originalId] + $cover('2026-10-05', '2026-10-08'), $manager), 'already has a temporary cover period');
$check($snapshot() === $unchanged, 'Overlapping reuse made a partial change.');
$fails(fn () => $repo->addTemporaryStaff($cover('2026-09-02', '2026-09-04', ' ada cover '), $manager), 'already exist');
$fails(fn () => $repo->addTemporaryStaff(['different_person' => true, 'description' => ''] + $cover('2026-09-02', '2026-09-04'), $manager), 'Add a description');
$fails(fn () => $repo->addTemporaryStaff(['reuse_staff_id' => 'bogus'] + $cover('2026-09-02', '2026-09-04'), $manager), 'valid previous');
$fails(fn () => $repo->temporaryStaff($reader), 'permission');
$fails(fn () => $repo->addTemporaryStaff($cover('2026-09-02', '2026-09-04', 'No permission'), $reader), 'permission');
$disabled = new RotaRepository($db, 'Europe/London', false);
$fails(fn () => $disabled->temporaryStaff($manager), 'disabled');
$fails(fn () => $disabled->addTemporaryStaff($reusePayload, $manager), 'disabled');

$duplicate = $repo->addTemporaryStaff(['different_person' => true, 'description' => 'Legacy duplicate of Ada'] + $cover('2026-10-08', '2026-10-10'), $manager);
$sourceId = $duplicate['id'];
$previous = $repo->addTemporaryStaff($cover('2026-09-02', '2026-09-04', 'Previous Month Only'), $manager);
$db->exec("INSERT INTO rota_staff (user_id, display_name, team_label, is_temporary) VALUES (1, 'Rota Manager', 'ERC team', 0)");
$permanentId = (int) $db->lastInsertId();
$db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, team_label, starts_on)
    VALUES ($permanentId, 1, 'Rota Manager', 'ERC team', '2026-10-01')");
$db->exec("INSERT INTO rota_staff (display_name, team_label, display_order, is_temporary)
    VALUES ('Vacant', 'Vacant rota position', 1000, 0)");
$vacancyId = (int) $db->lastInsertId();
$db->exec("INSERT INTO rota_staff_assignments (staff_id, display_name, team_label, is_vacant, starts_on)
    VALUES ($vacancyId, 'Vacant', 'Vacant rota position', 1, '2026-10-01')");
$month = $repo->month('2026-10', $manager);
$check(array_column($month['staff'], 'id') === [$permanentId, $vacancyId, $originalId, $sourceId],
    'A later-added vacancy appeared below temporary cover.');
$repo->reorderStaff([$sourceId, $vacancyId, $originalId, $permanentId], $manager);
$month = $repo->month('2026-10', $manager);
$check(array_column($month['staff'], 'id') === [$vacancyId, $permanentId, $sourceId, $originalId],
    'Reordering must retain the order within each group while keeping temporary staff last.');
$check(count(array_filter($month['staff'], fn (array $member): bool => $member['id'] === $originalId)) === 1, 'Multiple periods appear as multiple rows.');
$check(!in_array($previous['id'], array_column($month['staff'], 'id'), true), 'An old temporary person appeared outside their dates.');
$check(in_array($previous['id'], array_column($repo->temporaryStaff($manager), 'id'), true), 'Previous-month staff are missing from the reuse catalog.');
$publicMonth = $repo->month('2026-10', $reader);
$check(array_column($publicMonth['staff'], 'id') === [$vacancyId, $permanentId, $sourceId, $originalId],
    'Temporary-last ordering must also apply to non-editing viewers.');
foreach ($publicMonth['staff'] as $member) $check(!array_key_exists('description', $member), 'Identification descriptions leaked to ordinary viewers.');
$gapMonth = $repo->month('2026-07', $manager);
$check(!in_array($originalId, array_column($gapMonth['staff'], 'id'), true), 'Reuse extended cover into earlier months.');

if (getenv('ERC_ROTA_TEMPORARY_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $user = $manager;
    $month = '2026-10';
    $rotaTemporaryEnabled = true;
    $rotaLayout = getenv('ERC_ROTA_FIXTURE_LAYOUT') === 'sticky' ? 'sticky' : 'classic';
    $accounts = [['id' => 1, 'username' => 'manager', 'display_name' => 'Rota Manager', 'active' => true, 'on_rota' => true],
        ['id' => 2, 'username' => 'reader', 'display_name' => 'Rota Reader', 'active' => true]];
    ob_start();
    require dirname(__DIR__) . '/views/rota.php';
    $html = ob_get_clean();
    echo json_encode(['html' => $html, 'data' => $repo->month('2026-10', $manager), 'catalog' => $repo->temporaryStaff($manager)], JSON_THROW_ON_ERROR);
    exit;
}

$update = ['display_name' => 'Ada Cover', 'team_label' => 'Temporary cover', 'description' => 'Updated reusable description'];
$repo->updateStaff($originalId, $update, $manager);
$fails(fn () => $repo->updateStaff($originalId, ['description' => str_repeat('a', 1001)] + $update, $manager), '1,000');
$check($repo->temporaryStaff($manager)[0]['description'] === $update['description'], 'Description edit was not retained.');
$fails(fn () => $repo->updateStaff($originalId, $update, $reader), 'permission');
$fails(fn () => $disabled->updateStaff($originalId, $update, $manager), 'disabled');
$fails(fn () => $repo->addTemporaryStaff(['reuse_staff_id' => $permanentId] + $cover('2027-01-02', '2027-01-04'), $manager), 'permanent position');
$fails(fn () => $repo->updateStaff($originalId, ['link_temporary_staff_id' => $originalId] + $update, $manager), 'different temporary');
$fails(fn () => $repo->updateStaff($originalId, ['link_temporary_staff_id' => $permanentId] + $update, $manager), 'permanent position');
$fails(fn () => $repo->updateStaff($permanentId, ['link_temporary_staff_id' => $originalId] + $update, $manager), 'Only temporary');

$conflict = $repo->addTemporaryStaff($cover('2026-10-04', '2026-10-06', 'Conflicting cover'), $manager);
$unchanged = $snapshot();
$fails(fn () => $repo->updateStaff($conflict['id'], ['link_temporary_staff_id' => $originalId] + $update, $manager), 'overlapping');
$check($snapshot() === $unchanged, 'Conflicting linking changed rows or audit history.');
$db->exec("INSERT INTO rota_cell_notes (staff_id, shift_date, content) VALUES ($sourceId, '2026-10-08', 'Visible cover note')");
$db->exec("INSERT INTO rota_private_notes (staff_id, shift_date, content, updated_by_user_id) VALUES ($sourceId, '2026-10-08', 'Private cover note', 1)");
$entryId = (int) $db->query("SELECT id FROM rota_entries WHERE staff_id = $sourceId ORDER BY id LIMIT 1")->fetchColumn();
$db->exec("INSERT INTO hub_leave_rota_changes VALUES (1, $sourceId, 71, '2026-10-08', $entryId, NULL)");
$db->exec("INSERT INTO hub_custom_notification_schedules VALUES (1, $sourceId, 'Cover reminder')");
$sourceRows = $db->query("SELECT * FROM rota_entries WHERE staff_id = $sourceId ORDER BY id")->fetchAll();
$linked = $repo->updateStaff($sourceId, ['link_temporary_staff_id' => $originalId] + $update, $manager);
$check($linked['id'] === $originalId && $linked['linked_from_staff_id'] === $sourceId, 'Linking kept the wrong identity.');
$db->exec("UPDATE rota_staff_assignments SET display_name = 'Earlier recorded name' WHERE staff_id = $originalId AND starts_on = '2026-08-02'");
$savedPeriods = $db->query("SELECT * FROM rota_staff_assignments WHERE staff_id = $originalId ORDER BY id")->fetchAll();
$repo->updateStaff($originalId, ['description' => 'Another identification note'] + $update, $manager);
$check($savedPeriods === $db->query("SELECT * FROM rota_staff_assignments WHERE staff_id = $originalId ORDER BY id")->fetchAll(), 'Editing a description rewrote historical period labels.');
foreach ($sourceRows as &$row) $row['staff_id'] = $originalId;
unset($row);
$moved = $db->query("SELECT * FROM rota_entries WHERE id IN (" . implode(',', array_column($sourceRows, 'id')) . ') ORDER BY id')->fetchAll();
$check($sourceRows === $moved, 'Linking lost shift IDs, flags, dates or contents.');
foreach (['rota_cell_notes', 'rota_private_notes', 'hub_leave_rota_changes'] as $table) {
    $check((int) $db->query("SELECT staff_id FROM $table LIMIT 1")->fetchColumn() === $originalId, 'Linking lost related data: ' . $table);
}
$check((int) $db->query('SELECT source_staff_id FROM hub_custom_notification_schedules')->fetchColumn() === $originalId, 'A reminder still points to the duplicate.');
$check(!in_array($sourceId, array_column($repo->temporaryStaff($manager), 'id'), true), 'The linked duplicate remains selectable.');
$check((int) $db->query("SELECT COUNT(*) FROM rota_audit_log WHERE staff_id = $sourceId")->fetchColumn() > 0, 'The original audit trail was removed.');
$repo->month('2026-10', $manager);
$check((int) $db->query("SELECT COUNT(*) FROM rota_staff_assignments WHERE staff_id = $sourceId")->fetchColumn() === 0, 'A month reload regenerated a merged staff assignment.');
$fails(fn () => $repo->addTemporaryStaff(['reuse_staff_id' => $sourceId] + $cover('2027-01-02', '2027-01-04'), $manager), 'already been linked');
$fails(fn () => $repo->updateStaff($sourceId, $update, $manager), 'already been linked');
$db->exec("UPDATE rota_staff SET active = 0 WHERE id = {$previous['id']}");
$reactivated = $repo->addTemporaryStaff(['reuse_staff_id' => $previous['id']] + $cover('2027-02-02', '2027-02-04'), $manager);
$check($reactivated['id'] === $previous['id'], 'Archived reuse created a new identity.');
$check((int) $db->query("SELECT active FROM rota_staff WHERE id = {$previous['id']}")->fetchColumn() === 1, 'Archived reuse did not reactivate the person.');

// The overview's live schedule uses the same permanent-before-temporary rule.
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/London')))->format('Y-m-d');
$db->exec("DELETE FROM rota_entries WHERE shift_date = '$today'");
foreach ([$permanentId, $originalId] as $id) {
    $db->exec("DELETE FROM rota_staff_assignments WHERE staff_id = $id");
    $db->exec("INSERT INTO rota_staff_assignments (staff_id, user_id, display_name, team_label, starts_on)
        VALUES ($id, NULL, 'Test person $id', 'Test team', '$today')");
    $db->exec("INSERT INTO rota_entries (staff_id, shift_date, shift_type_id, display_code)
        VALUES ($id, '$today', 1, 'D')");
}
$db->exec("UPDATE rota_staff SET display_order = 0 WHERE id = $originalId");
$db->exec("UPDATE rota_staff SET display_order = 1000 WHERE id = $permanentId");
$check(array_column($repo->todaysShifts(), 'display_name') === ["Test person $permanentId", "Test person $originalId"],
    'The overview live schedule must also keep temporary staff last.');

echo "Temporary rota staff creation, reuse, descriptions, linking, history, permissions and temporary-last ordering passed.\n";
