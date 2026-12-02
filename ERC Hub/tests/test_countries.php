<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/CountryRepository.php';

use ERCHub\CountryRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(['INSERT IGNORE', ' FOR UPDATE'], ['INSERT OR IGNORE', ''], $query);
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, active INTEGER, position TEXT)');
$db->exec('CREATE TABLE hub_observer_module_access (user_id INTEGER, module_key TEXT, granted_by_user_id INTEGER, PRIMARY KEY(user_id,module_key))');
$db->exec("INSERT INTO users VALUES (1,'admin','Administrator',1,'Administrator'),(2,'jon','Jon',1,'ERC'),
    (3,'marlon','Marlon',1,'ERC'),(4,'nick','Nick',1,'ERC'),(5,'observer','Observer',1,'Observer')");
$db->exec('CREATE TABLE hub_countries (id INTEGER PRIMARY KEY AUTOINCREMENT, legacy_key TEXT UNIQUE, name TEXT UNIQUE,
    staff_id INTEGER, assignee_user_id INTEGER, legacy_owner_name TEXT, cycle_months INTEGER, set_code TEXT NOT NULL DEFAULT \'N\', active INTEGER DEFAULT 1)');
$db->exec('CREATE TABLE hub_country_staff (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, user_id INTEGER UNIQUE, legacy_name TEXT UNIQUE)');
$db->exec('CREATE TABLE hub_country_sets (code TEXT PRIMARY KEY, name TEXT UNIQUE, sort_order INTEGER)');
$db->exec('CREATE TABLE hub_country_components (country_id INTEGER, component_key TEXT, updated_on TEXT,
    submitted INTEGER DEFAULT 0, signed_off INTEGER DEFAULT 0, changes_requested INTEGER DEFAULT 0, signed_off_on TEXT, review_note TEXT, changes_note TEXT,
    actioned_on TEXT, legacy_staff_checked INTEGER, updated_by_user_id INTEGER, reviewed_by_user_id INTEGER,
    PRIMARY KEY (country_id, component_key))');
$db->exec('CREATE TABLE hub_country_events (id INTEGER PRIMARY KEY AUTOINCREMENT, country_id INTEGER, component_key TEXT,
    action TEXT, summary TEXT, actor_user_id INTEGER)');
$repo = new CountryRepository($db, dirname(__DIR__) . '/database/imports/country-profiles-2026.json');
$admin = ['id' => 1, 'position' => 'Administrator', 'can_manage_countries' => true];
$jon = ['id' => 2, 'position' => 'ERC', 'can_manage_countries' => false];
$observer = ['id' => 5, 'position' => 'Observer', 'observer_modules' => ['countries'], 'can_manage_countries' => false];
$all = $repo->overview($admin, true);
$mine = $repo->overview($jon);
if (count($all['countries']) !== 249 || count($mine['countries']) !== 28
    || count($repo->overview($observer)['countries']) !== 249
    || count($all['source_conflicts']) !== 3) {
    throw new RuntimeException('Country import, owner resolution or visibility failed.');
}
$setCounts = array_count_values(array_column($all['countries'], 'set_code'));
if (($setCounts['A'] ?? 0) !== 111 || ($setCounts['B'] ?? 0) !== 124 || ($setCounts['N'] ?? 0) !== 14) {
    throw new RuntimeException('Spreadsheet Set A/Set B membership was not imported.');
}
$jamesSetB = current(array_filter($all['countries'], static fn (array $row): bool => $row['name'] === 'Burkina Faso'));
if (!$jamesSetB || $jamesSetB['set_code'] !== 'B' || $jamesSetB['cycle_months'] !== 6) {
    throw new RuntimeException('The six-month Set B heading on James’s left-hand list was not preserved.');
}
if (count($all['staff']) < 4 || count(array_filter($all['countries'], static fn (array $row): bool => $row['staff_id'] !== null)) < 200) {
    throw new RuntimeException('Countries staff roster backfill failed.');
}
foreach ([
    3 => [59 => 'up_to_date', 60 => 'due_soon', 90 => 'due_soon', 91 => 'overdue'],
    6 => [149 => 'up_to_date', 150 => 'due_soon', 180 => 'due_soon', 181 => 'overdue'],
] as $cycle => $boundaries) {
    $colourId = $repo->saveCountry(null, [
        'name' => "Colour boundary $cycle", 'set_code' => $cycle === 3 ? 'A' : 'B', 'cycle_months' => $cycle,
    ], $admin);
    $newRow = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $colourId));
    if ($newRow['components']['local_intel']['status'] !== 'not_started') {
        throw new RuntimeException('A country without an update date should stay neutral.');
    }
    foreach ($boundaries as $age => $expectedStatus) {
        $updateDate = date('Y-m-d', strtotime("-$age days"));
        $checked = !in_array($age, [59, 149], true);
        $repo->saveComponent($colourId, 'local_intel', ['action' => 'request_check', 'updated_on' => $updateDate], $admin);
        if ($checked) $repo->saveComponent($colourId, 'local_intel', ['action' => 'approve_check'], $admin);
        $row = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $item): bool => $item['id'] === $colourId));
        $component = $row['components']['local_intel'];
        $expectedDueOn = (new DateTimeImmutable($updateDate))->modify('+' . ($cycle === 3 ? 90 : 180) . ' days')->format('Y-m-d');
        if ($component['status'] !== $expectedStatus || $component['signed_off'] !== $checked || $component['due_on'] !== $expectedDueOn) {
            throw new RuntimeException("The $cycle-month date colour or check state was wrong at $age days.");
        }
    }
    $repo->deleteCountry($colourId, $admin);
}
$unscheduledId = $repo->saveCountry(null, ['name' => 'Unscheduled colour check', 'set_code' => 'N'], $admin);
$repo->saveComponent($unscheduledId, 'local_intel', ['action' => 'request_check', 'updated_on' => date('Y-m-d')], $admin);
$repo->saveComponent($unscheduledId, 'local_intel', ['action' => 'approve_check'], $admin);
$unscheduled = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $unscheduledId));
if ($unscheduled['components']['local_intel']['status'] !== 'updated' || $unscheduled['components']['local_intel']['due_on'] !== null) {
    throw new RuntimeException('An unscheduled update should not receive a cycle colour or due date.');
}
$repo->deleteCountry($unscheduledId, $admin);
$afghanistan = current(array_filter($all['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if (!$afghanistan || $afghanistan['assignee_user_id'] !== 2 || $afghanistan['cycle_months'] !== 6 || $afghanistan['set_code'] !== 'B'
    || !$afghanistan['components']['local_intel']['signed_off']) {
    throw new RuntimeException('Master-list assignment or legacy check import was not preserved.');
}
$id = $afghanistan['id'];
try {
    $repo->saveComponent($id, 'local_intel', ['action' => 'approve_check'], $jon);
    throw new RuntimeException('Staff could sign off their own work.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Staff could sign off their own work.') throw $error;
}
$recentDate = date('Y-m-d', strtotime('-1 day'));
$actionedDate = date('Y-m-d', strtotime('-2 days'));
// Existing/imported completion dates must survive ordinary updates without being editable there.
$db->prepare('UPDATE hub_country_components SET actioned_on = ? WHERE country_id = ? AND component_key = ?')
    ->execute([$actionedDate, $id, 'local_intel']);
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'updated_on' => $recentDate], $jon);
$updated = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if ($updated['components']['local_intel']['signed_off'] || $updated['components']['local_intel']['submitted']
    || $updated['components']['local_intel']['status'] !== 'up_to_date'
    || $updated['components']['local_intel']['actioned_on'] !== $actionedDate) {
    throw new RuntimeException('Saving new work should clear the old sign-off without requesting a check.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'request_check', 'updated_on' => $recentDate], $jon);
$pending = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if (!$pending['components']['local_intel']['submitted'] || $pending['components']['local_intel']['signed_off']
    || $pending['components']['local_intel']['actioned_on'] !== $actionedDate) {
    throw new RuntimeException('Request check did not submit the saved date for review.');
}
try {
    $repo->saveComponent($id, 'local_intel', ['action' => 'cancel_check'], $jon);
    throw new RuntimeException('Staff cancelled their own pending check.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Staff cancelled their own pending check.') throw $error;
}
$repo->saveComponent($id, 'local_intel', ['action' => 'cancel_check'], $admin);
$cancelledPending = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if ($cancelledPending['components']['local_intel']['submitted'] || $cancelledPending['components']['local_intel']['changes_requested']
    || $cancelledPending['components']['local_intel']['updated_on'] !== $recentDate) {
    throw new RuntimeException('Cancelling a pending check did not restore unsent work while preserving its date.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'request_check', 'updated_on' => $recentDate], $jon);
$repo->saveComponent($id, 'local_intel', ['action' => 'request_changes'], $admin);
$optionalNote = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if (!$optionalNote['components']['local_intel']['changes_requested'] || $optionalNote['components']['local_intel']['changes_note'] !== null
    || $optionalNote['components']['local_intel']['actioned_on'] !== null) {
    throw new RuntimeException('A new changes request must allow an omitted Reviewer Note and start without a completion date.');
}
$awaitingBeforeLegacy = $repo->overview($admin, true)['stats']['awaiting_review'];
$db->prepare('UPDATE hub_country_components SET submitted = 1 WHERE country_id = ? AND component_key = ?')->execute([$id, 'local_intel']);
if ($repo->overview($admin, true)['stats']['awaiting_review'] !== $awaitingBeforeLegacy) {
    throw new RuntimeException('A changes request with a legacy submission flag must stay out of the awaiting-check total.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'cancel_check'], $admin);
$repo->saveComponent($id, 'local_intel', ['action' => 'request_check'], $jon);
$pendingBeforeNotes = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
foreach (['review_note', 'changes_note'] as $noteField) {
    try {
        $repo->saveComponent($id, 'local_intel', ['action' => $noteField === 'review_note' ? 'save_update' : 'request_changes', $noteField => str_repeat('x', 4001)], $admin);
        throw new RuntimeException('An oversized note was accepted.');
    } catch (InvalidArgumentException) {
        $unchanged = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
        if ($unchanged['components']['local_intel'] !== $pendingBeforeNotes['components']['local_intel']) {
            throw new RuntimeException('Invalid notes partially changed the pending check.');
        }
    }
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => 'General context'], $admin);
$repo->saveComponent($id, 'local_intel', ['action' => 'request_changes', 'changes_note' => 'Please correct the wording'], $admin);
$returned = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if (!$returned['components']['local_intel']['changes_requested'] || $returned['components']['local_intel']['submitted']
    || $returned['components']['local_intel']['review_note'] !== 'General context'
    || $returned['components']['local_intel']['changes_note'] !== 'Please correct the wording') {
    throw new RuntimeException('A manager changes request did not reach the assigned staff member.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => 'Updated general context'], $jon);
$editedNote = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($editedNote['components']['local_intel']['changes_note'] !== 'Please correct the wording'
    || $editedNote['components']['local_intel']['review_note'] !== 'Updated general context') {
    throw new RuntimeException('Editing the general Note must not change a Reviewer Note.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => ''], $jon);
$clearedNote = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($clearedNote['components']['local_intel']['review_note'] !== null
    || $clearedNote['components']['local_intel']['changes_note'] !== 'Please correct the wording'
    || !$clearedNote['components']['local_intel']['changes_requested']) {
    throw new RuntimeException('Save update must allow clearing a general Note without completing changes or clearing the Reviewer Note.');
}
foreach (['save_update', 'confirm_complete', 'save_review_details', 'approve_check', 'cancel_check'] as $wrongAction) {
    try {
        $repo->saveComponent($id, 'local_intel', ['action' => $wrongAction, 'changes_note' => 'Not permitted'], $admin);
        throw new RuntimeException('A Reviewer Note was changed outside Request Changes.');
    } catch (InvalidArgumentException) {
        // Request Changes is the only action that may write this field.
    }
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => 'General context'], $admin);
$repo->saveComponent($id, 'local_intel', ['action' => 'cancel_check'], $admin);
$cancelledChanges = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if ($cancelledChanges['components']['local_intel']['changes_requested'] || $cancelledChanges['components']['local_intel']['submitted']
    || $cancelledChanges['components']['local_intel']['review_note'] !== 'General context'
    || $cancelledChanges['components']['local_intel']['changes_note'] !== 'Please correct the wording'
    || $cancelledChanges['components']['local_intel']['updated_on'] !== $recentDate) {
    throw new RuntimeException('Cancelling requested changes did not clear the state or preserve the historical note and date.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'request_check', 'updated_on' => $recentDate], $jon);
$repo->saveComponent($id, 'local_intel', ['action' => 'request_changes', 'changes_note' => '  '], $admin);
$blankNote = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($blankNote['components']['local_intel']['changes_note'] !== null || $blankNote['components']['local_intel']['review_note'] !== 'General context') {
    throw new RuntimeException('A new optional Reviewer Note reused an old request note or overwrote the general Note.');
}
$beforeCompletion = $blankNote['components']['local_intel'];
foreach ([
    ['action' => 'request_check', 'updated_on' => $recentDate],
    ['action' => 'confirm_complete', 'actioned_on' => '2026-02-30'],
    ['action' => 'confirm_complete', 'actioned_on' => 'invalid'],
    ['action' => 'confirm_complete', 'actioned_on' => '2026-13-01'],
    ['action' => 'confirm_complete', 'actioned_on' => ''],
    ['action' => 'confirm_complete', 'actioned_on' => date('Y-m-d', strtotime('+1 day'))],
    ['action' => 'confirm_complete', 'updated_on' => null],
] as $invalidCompletion) {
    try {
        $repo->saveComponent($id, 'local_intel', $invalidCompletion, $jon);
        throw new RuntimeException('Invalid completion or a plain Request check bypassed the changes-response workflow.');
    } catch (InvalidArgumentException) {
        $unchanged = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
        if ($unchanged['components']['local_intel'] !== $beforeCompletion) {
            throw new RuntimeException('An invalid completion partially changed the work or review state.');
        }
    }
}
foreach ([$observer, ['id' => 4, 'can_manage_countries' => false]] as $unassignedActor) {
    try {
        $repo->saveComponent($id, 'local_intel', ['action' => 'confirm_complete', 'actioned_on' => $actionedDate], $unassignedActor);
        throw new RuntimeException('An unassigned account confirmed another person’s changes.');
    } catch (InvalidArgumentException) {
        // The completion response has the same assignment permissions as ordinary work.
    }
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'updated_on' => $recentDate], $jon);
$savedCorrection = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if (!$savedCorrection['components']['local_intel']['changes_requested'] || $savedCorrection['components']['local_intel']['actioned_on'] !== null) {
    throw new RuntimeException('Save update must not implicitly complete requested changes.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'confirm_complete', 'updated_on' => $recentDate, 'actioned_on' => $actionedDate], $jon);
$resubmitted = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if ($resubmitted['components']['local_intel']['changes_requested'] || !$resubmitted['components']['local_intel']['submitted']
    || $resubmitted['components']['local_intel']['signed_off'] || $resubmitted['components']['local_intel']['actioned_on'] !== $actionedDate) {
    throw new RuntimeException('Confirm complete must record the response date and return the work for review, not approve it.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => 'Reviewed'], $admin);
$repo->saveComponent($id, 'local_intel', ['action' => 'approve_check'], $admin);
$reviewed = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if (!$reviewed['components']['local_intel']['signed_off'] || $reviewed['components']['local_intel']['review_note'] !== 'Reviewed'
    || $reviewed['components']['local_intel']['changes_requested'] || $reviewed['components']['local_intel']['status'] !== 'up_to_date'
    || $reviewed['components']['local_intel']['actioned_on'] !== $actionedDate) {
    throw new RuntimeException('Manager sign-off changed the date-based colour or did not persist.');
}
try {
    $repo->saveComponent($id, 'local_intel', ['action' => 'cancel_check'], $admin);
    throw new RuntimeException('A completed check was cancelled.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A completed check was cancelled.') throw $error;
}
$staffVisible = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($staffVisible['components']['local_intel']['actioned_on'] !== $actionedDate) {
    throw new RuntimeException('Managers and staff must see the same saved Actioned on date.');
}
foreach (['save_update', 'request_check', 'approve_check', 'request_changes', 'save_review_details', 'cancel_check'] as $wrongAction) {
    try {
        $repo->saveComponent($id, 'local_intel', ['action' => $wrongAction, 'actioned_on' => $recentDate], $admin);
        throw new RuntimeException('An action date was saved outside Confirm complete.');
    } catch (InvalidArgumentException) {
        $stillReviewed = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $id));
        if ($stillReviewed['components']['local_intel'] !== $reviewed['components']['local_intel']) {
            throw new RuntimeException('An invalid action date partially changed the saved work or approval.');
        }
    }
}
try {
    $repo->saveComponent($id, 'local_intel', ['action' => 'request_changes', 'changes_note' => 'Not permitted'], $jon);
    throw new RuntimeException('Staff could write a changes-request Reviewer Note.');
} catch (InvalidArgumentException) {
    // General Notes are part of assigned work; Reviewer Notes remain manager-only.
}
try {
    $repo->saveComponent($id, 'local_intel', ['action' => 'confirm_complete', 'actioned_on' => $recentDate], $jon);
    throw new RuntimeException('Completed changes were confirmed again without a new request.');
} catch (InvalidArgumentException) {
    // An already checked response cannot be completed twice.
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => 'Staff general note'], $jon);
$noted = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($noted['components']['local_intel']['review_note'] !== 'Staff general note'
    || !$noted['components']['local_intel']['signed_off'] || $noted['components']['local_intel']['actioned_on'] !== $actionedDate) {
    throw new RuntimeException('Saving a general Note alone must not alter dates, colour or approval.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'request_check', 'review_note' => 'Work ready for recheck'], $jon);
$repo->saveComponent($id, 'local_intel', ['action' => 'request_changes', 'changes_note' => 'One more change'], $admin);
$newCycle = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($newCycle['components']['local_intel']['actioned_on'] !== null) {
    throw new RuntimeException('A new changes request reused the previous completion date.');
}
$repo->saveComponent($id, 'local_intel', ['action' => 'confirm_complete', 'review_note' => 'Changes completed'], $jon);
$completedToday = current(array_filter($repo->overview($jon)['countries'], static fn (array $row): bool => $row['id'] === $id));
if ($completedToday['components']['local_intel']['actioned_on'] !== date('Y-m-d')
    || !$completedToday['components']['local_intel']['submitted'] || $completedToday['components']['local_intel']['changes_requested']
    || $completedToday['components']['local_intel']['review_note'] !== 'Changes completed') {
    throw new RuntimeException('Confirm complete should default to today and return the work to the checking queue.');
}
$history = $db->query("SELECT summary FROM hub_country_events WHERE action = 'confirm_complete' ORDER BY id DESC")->fetchAll(PDO::FETCH_COLUMN);
if (count($history) !== 2 || !str_contains($history[1], '; actioned ' . $actionedDate)) {
    throw new RuntimeException('The original completion date must remain in the audit history after another review cycle.');
}
foreach (['approve_check', 'request_changes', 'cancel_check', 'save_review_details'] as $wrongNoteAction) {
    try {
        $repo->saveComponent($id, 'local_intel', ['action' => $wrongNoteAction, 'review_note' => 'Not permitted'], $admin);
        throw new RuntimeException('The general Note was saved by an obsolete or review-only action.');
    } catch (InvalidArgumentException) {
        // Notes use the same Save update flow as ordinary work, not Save review details.
    }
}
$repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'review_note' => 'Reviewed'], $admin);
$repo->saveComponent($id, 'local_intel', ['action' => 'approve_check'], $admin);
try {
    $repo->saveComponent($id, 'local_intel', ['action' => 'save_update', 'submitted' => false], $jon);
    throw new RuntimeException('Staff changed check state directly.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Staff changed check state directly.') throw $error;
}
try {
    $repo->saveComponent($id, 'embassy', ['action' => 'save_update', 'updated_on' => '2026-09-30', 'review_note' => 'Not my assignment'], ['id' => 4, 'can_manage_countries' => false]);
    throw new RuntimeException('A different staff member edited an assignment.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A different staff member edited an assignment.') throw $error;
}
try {
    $repo->overview($jon, true);
    throw new RuntimeException('Staff opened the manager register.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Staff opened the manager register.') throw $error;
}
$repo->saveCountry($id, ['name' => 'Afghanistan', 'assignee_user_id' => 3, 'cycle_months' => 3], $admin);
$moved = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['name'] === 'Afghanistan'));
if ($moved['assignee_user_id'] !== 3 || $moved['cycle_months'] !== 3 || $moved['set_code'] !== 'A') {
    throw new RuntimeException('Manager reassignment did not persist.');
}
$jonStaffId = (int) $afghanistan['staff_id'];
$jonRemaining = count($repo->overview($jon)['countries']);
$repo->setStaffAccount($jonStaffId, null, $admin);
if (count($repo->overview($jon)['countries']) !== 0) throw new RuntimeException('Unlinking a roster member did not remove account access.');
$repo->setStaffAccount($jonStaffId, 2, $admin);
if (count($repo->overview($jon)['countries']) !== $jonRemaining) throw new RuntimeException('Relinking a roster member did not restore account access.');
try {
    $repo->setStaffAccount($jonStaffId, 3, $admin);
    throw new RuntimeException('A Hub account was linked to two Countries staff members.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A Hub account was linked to two Countries staff members.') throw $error;
}
$staffId = $repo->addStaff('Test Country Specialist', null, $admin);
$newCountryId = $repo->saveCountry(null, ['name' => 'Test Country', 'staff_id' => $staffId, 'set_code' => 'B', 'cycle_months' => 6], $admin);
$created = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($created['staff_id'] !== $staffId || $created['assignee_user_id'] !== null || $created['legacy_owner_name'] !== 'Test Country Specialist'
    || $created['set_code'] !== 'B' || $created['cycle_months'] !== 6) {
    throw new RuntimeException('A newly added unlinked staff member could not receive a country.');
}
$repo->saveCountry($newCountryId, ['name' => 'Test Country', 'staff_id' => $staffId, 'set_code' => 'A', 'cycle_months' => 3], $admin);
$reSet = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($reSet['set_code'] !== 'A' || $reSet['cycle_months'] !== 3) {
    throw new RuntimeException('Moving a country between imported sets was not saved.');
}
$newSetCode = $repo->addSet('Europe profiles', $admin);
$repo->renameSet($newSetCode, 'European profiles', $admin);
$repo->saveCountry($newCountryId, ['name' => 'Test Country', 'staff_id' => $staffId,
    'set_code' => $newSetCode, 'cycle_months' => 3], $admin);
$namedSet = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($namedSet['set_code'] !== $newSetCode || $namedSet['cycle_months'] !== 3
    || !in_array('European profiles', array_column($repo->overview($admin, true)['sets'], 'name'), true)) {
    throw new RuntimeException('A new named set did not retain its country or independent update cycle.');
}
if ($repo->deleteSet($newSetCode, $admin) !== 1) throw new RuntimeException('Deleting a named set missed its country.');
$afterSetRemoval = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($afterSetRemoval['set_code'] !== 'N' || $afterSetRemoval['cycle_months'] !== 3) {
    throw new RuntimeException('Deleting a set lost the country cycle or did not ungroup it.');
}
$repo->renameStaff($staffId, 'Renamed Country Specialist', $admin);
$renamed = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($renamed['owner_label'] !== 'Renamed Country Specialist' || $renamed['legacy_owner_name'] !== 'Test Country Specialist'
    || $renamed['staff_id'] !== $staffId) {
    throw new RuntimeException('An unlinked staff rename did not update the visible owner while preserving source data.');
}
try {
    $repo->renameStaff($staffId, 'Jon', $admin);
    throw new RuntimeException('A duplicate Countries staff name was accepted.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A duplicate Countries staff name was accepted.') throw $error;
}
try {
    $repo->renameStaff($staffId, 'Not allowed', $jon);
    throw new RuntimeException('Non-manager renamed Countries staff.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Non-manager renamed Countries staff.') throw $error;
}
$repo->saveComponent($newCountryId, 'embassy', ['action' => 'request_check', 'updated_on' => '2026-09-30'], $admin);
$repo->saveComponent($newCountryId, 'embassy', ['action' => 'approve_check'], $admin);
$repo->setStaffAccount($staffId, 1, $admin);
$linked = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($linked['assignee_user_id'] !== 1 || $linked['staff_id'] !== $staffId) throw new RuntimeException('Linking staff did not grant account access.');
$repo->renameStaff($staffId, 'Linked Country Specialist', $admin);
$linkedRenamed = current(array_filter($repo->overview($admin, true)['staff'], static fn (array $row): bool => $row['id'] === $staffId));
$linkedCountry = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($linkedRenamed['name'] !== 'Linked Country Specialist' || $linkedCountry['owner_label'] !== 'Linked Country Specialist'
    || $linkedCountry['assignee_user_id'] !== 1) {
    throw new RuntimeException('A linked staff rename did not update its country group without changing account access.');
}
$repo->setStaffAccount($staffId, null, $admin);
$unlinked = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($unlinked['assignee_user_id'] !== null || $unlinked['staff_id'] !== $staffId
    || $unlinked['owner_label'] !== 'Linked Country Specialist' || !$unlinked['components']['embassy']['signed_off']) {
    throw new RuntimeException('Unlinking staff lost an assignment or a completed check.');
}
$removed = $repo->deleteStaff($staffId, $admin);
$afterRemoval = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['id'] === $newCountryId));
if ($removed !== 1 || $afterRemoval['staff_id'] !== null || $afterRemoval['assignee_user_id'] !== null
    || $afterRemoval['legacy_owner_name'] !== null || !$afterRemoval['components']['embassy']['signed_off']) {
    throw new RuntimeException('Removing staff did not safely unassign and preserve country work.');
}
$lateStaffId = $repo->addStaff('Late legacy owner', null, $admin);
$db->prepare('UPDATE hub_country_staff SET legacy_name = ? WHERE id = ?')->execute(['Late legacy owner', $lateStaffId]);
$repo->setStaffAccount($lateStaffId, 1, $admin);
$db->exec("INSERT INTO hub_countries (name, legacy_owner_name, active) VALUES ('Late imported country', 'Late legacy owner', 1)");
$lateImport = current(array_filter($repo->overview($admin, true)['countries'], static fn (array $row): bool => $row['name'] === 'Late imported country'));
if ($lateImport['staff_id'] !== $lateStaffId || $lateImport['assignee_user_id'] !== 1) {
    throw new RuntimeException('A later legacy country did not inherit its linked roster account.');
}
try {
    $repo->addStaff('Not allowed', null, $jon);
    throw new RuntimeException('Non-manager added Countries staff.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Non-manager added Countries staff.') throw $error;
}
$repo->deleteSet('A', $admin);
$afterImportedSetDeletion = $repo->overview($admin, true);
if (in_array('A', array_column($afterImportedSetDeletion['sets'], 'code'), true)
    || count(array_filter($afterImportedSetDeletion['countries'], static fn (array $row): bool => $row['set_code'] === 'A')) !== 0) {
    throw new RuntimeException('A deleted imported set was recreated or retained its countries.');
}
try {
    $repo->deleteCountry($newCountryId, $jon);
    throw new RuntimeException('Non-manager deleted a country.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Non-manager deleted a country.') throw $error;
}
$repo->deleteCountry($newCountryId, $admin);
foreach (['hub_countries' => 'id', 'hub_country_components' => 'country_id', 'hub_country_events' => 'country_id'] as $table => $column) {
    $statement = $db->prepare("SELECT COUNT(*) FROM $table WHERE $column = ?");
    $statement->execute([$newCountryId]);
    if ((int) $statement->fetchColumn() !== 0) throw new RuntimeException("Deleting a country retained $table data.");
}
try {
    $repo->deleteCountry($newCountryId, $admin);
    throw new RuntimeException('Deleting a missing country silently succeeded.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Deleting a missing country silently succeeded.') throw $error;
}
$observerWriter = array_replace($observer, ['observer_write_modules'=>['countries']]);
(new ERCHub\ObserverAccess($db))->replaceForUser(5,['countries'],1,[],['countries']);
$observerStaff=$repo->addStaff('Observer specialist',5,$admin);
$observerCountry=$repo->saveCountry(null,['name'=>'Observer test country','staff_id'=>$observerStaff,'set_code'=>'N'],$admin);
$mine=$repo->overview($observerWriter);
if (array_column($mine['countries'],'id')!==[$observerCountry]) throw new RuntimeException('A Countries writer was not restricted to their assignments.');
$repo->saveComponent($observerCountry,'local_intel',['action'=>'request_check','updated_on'=>'2026-10-23'],$observerWriter);
foreach ([[$observer,'save_update',$observerCountry],[$observerWriter,'approve_check',$observerCountry],[$observerWriter,'save_update',(int)$afghanistan['id']]] as [$actor,$action,$countryId]) {
    try { $repo->saveComponent($countryId,'local_intel',['action'=>$action],$actor); throw new LogicException('Observer gained unchecked Countries authority.'); }
    catch (InvalidArgumentException) {}
}
echo "Countries import, nesting data, set membership, deletion, staff roster, permissions and sign-off checks passed.\n";
