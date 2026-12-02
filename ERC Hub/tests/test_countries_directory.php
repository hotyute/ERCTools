<?php

declare(strict_types=1);

// Shared isolated schema, importer and ordinary staff/manager permission tests.
ob_start();
require __DIR__ . '/test_countries.php';
ob_end_clean();
$checkDirectory = static function (bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); };
$directoryStaff = $repo->addStaff('Directory specialist & QA', null, $admin);
$directoryId = $repo->saveCountry(null, ['name' => 'Directory country <QA>', 'staff_id' => $directoryStaff], $admin);
$unassignedId = $repo->saveCountry(null, ['name' => 'Directory unassigned'], $admin);
$inactiveId = $repo->saveCountry(null, ['name' => 'Directory inactive', 'active' => false], $admin);
$db->prepare("UPDATE hub_country_components SET review_note='PRIVATE GENERAL NOTE', changes_note='PRIVATE REVIEW NOTE',
    updated_on='2026-01-01', changes_requested=1 WHERE country_id=?")->execute([$directoryId]);
$control = $repo->overview($admin, true);
$expected = array_map(static fn (array $row): array => [
    'id' => $row['id'], 'name' => $row['name'], 'owner_label' => $row['owner_label'], 'set_code' => $row['set_code'],
],
    array_values(array_filter($control['countries'], static fn (array $row): bool => $row['active'])));
$snapshotDirectory = static function () use ($db): string {
    $all = [];
    foreach (['users', 'hub_countries', 'hub_country_staff', 'hub_country_sets', 'hub_country_components', 'hub_country_events'] as $table) {
        $all[$table] = $db->query("SELECT * FROM $table ORDER BY rowid")->fetchAll(PDO::FETCH_ASSOC);
    }
    return json_encode($all, JSON_THROW_ON_ERROR);
};
$before = $snapshotDirectory();
foreach ([$jon, $admin, $observer, ['id' => 99, 'position' => 'ERC', 'can_manage_countries' => false]] as $actor) {
    $directory = $repo->assignmentDirectory($actor);
    $checkDirectory($directory['countries'] === $expected, 'Everyone with module access must see the same active assignment directory.');
    $checkDirectory($directory['manage'] === false && $directory['directory'] === true, 'The directory must never become a management response.');
    $checkDirectory($directory['users'] === [] && $directory['staff'] === [] && $directory['stats'] === [] && $directory['source_conflicts'] === [], 'The directory exposed management data.');
    $checkDirectory(count($directory['countries']) > 200, 'The full directory must not have a row limit.');
    foreach ($directory['countries'] as $country) {
        $fields = array_keys($country); sort($fields);
        $checkDirectory($fields === ['id', 'name', 'owner_label', 'set_code'], 'A directory country contains private progress/account fields.');
    }
    $encoded = json_encode($directory, JSON_THROW_ON_ERROR);
    $checkDirectory(!str_contains($encoded, 'PRIVATE GENERAL NOTE') && !str_contains($encoded, 'PRIVATE REVIEW NOTE'), 'Private country notes leaked through the directory.');
}
$byId = array_column($repo->assignmentDirectory($jon)['countries'], null, 'id');
$checkDirectory($byId[$directoryId]['owner_label'] === 'Directory specialist & QA', 'Roster-only staff must remain visible without a linked account.');
$checkDirectory($byId[$unassignedId]['owner_label'] === 'Unassigned' && !isset($byId[$inactiveId]), 'Unassigned/inactive countries were not handled correctly.');
$checkDirectory($snapshotDirectory() === $before, 'Looking up country assignments changed database records.');
$mine = $repo->overview($jon)['countries'];
$checkDirectory(!in_array($directoryId, array_column($mine, 'id'), true)
    && count(array_filter($mine, static fn (array $row): bool => $row['assignee_user_id'] !== 2)) === 0,
    'Adding the directory expanded personal work access.');
foreach ([
    fn () => $repo->overview($jon, true),
    fn () => $repo->saveComponent($directoryId, 'local_intel', ['action' => 'save_update', 'updated_on' => '2026-10-01'], $jon),
    fn () => $repo->saveCountry($directoryId, ['name' => 'Not permitted'], $jon),
    fn () => $repo->assignmentDirectory(['id' => 5, 'position' => 'Observer', 'observer_modules' => []]),
    fn () => $repo->assignmentDirectory([]),
] as $operation) {
    try { $operation(); throw new RuntimeException('A restricted operation was allowed.'); }
    catch (InvalidArgumentException) {}
}
$checkDirectory($snapshotDirectory() === $before, 'Rejected access changed country records.');
$repo->renameStaff($directoryStaff, 'Renamed directory specialist', $admin);
$updated = array_column($repo->assignmentDirectory($jon)['countries'], null, 'id');
$checkDirectory($updated[$directoryId]['owner_label'] === 'Renamed directory specialist', 'The directory did not reflect the current owner name.');
echo "Countries directory: all active assignments, roster/account labels, unassigned countries, minimal read-only data, no row cap, unchanged personal/Observer/management permissions and live rename data passed.\n";
