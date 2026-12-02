<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/DossierRepository.php';
require dirname(__DIR__) . '/src/PermissionRepository.php';

use ERCHub\DossierRepository;
use ERCHub\ObserverAccess;
use ERCHub\PermissionRepository;

function checkDossier(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE hub_dossier_entries (
    id INTEGER PRIMARY KEY, entry_type TEXT NOT NULL, title TEXT NOT NULL, expansion TEXT, body TEXT NOT NULL,
    version INTEGER NOT NULL DEFAULT 1, updated_at TEXT, archived_at TEXT, created_by_user_id INTEGER, updated_by_user_id INTEGER
)');
$repo = new DossierRepository($db);
$abbreviation = ['entry_type' => 'abbreviation', 'title' => 'TST', 'expansion' => 'Test entry', 'body' => "First line\nSecond line"];
$reference = ['entry_type' => 'reference', 'title' => 'Example reference', 'body' => 'Includes 100%_of the details.'];
$repo->save(null, $abbreviation, 1);
$repo->save(null, $reference, 2);
checkDossier($repo->browse('abbreviation', 'test ENTRY', 1)['total'] === 1, 'Abbreviation meanings must be searchable.');
checkDossier($repo->browse('all', 'second line', 1)['total'] === 1, 'The full notes must be searchable.');
checkDossier($repo->browse('all', '%_', 1)['entries'][0]['entry_type'] === 'reference'
    && $repo->browse('all', '%_', 1)['total'] === 1, 'The search must treat literal wildcard characters as text.');
checkDossier($repo->browse('reference', 'TST', 1)['total'] === 0, 'The reference filter must limit search to reference notes.');

$repo->save(1, array_replace($abbreviation, ['title' => 'TEST', 'version' => 1]), 2);
try {
    $repo->setArchived(1, ['version' => 1], true, 1);
    throw new LogicException('Stale actions must never overwrite a newer record.');
} catch (RuntimeException $error) {
    checkDossier($error->getCode() === 409, 'A stale action must return a conflict.');
}

$repo->setArchived(1, ['version' => 2], true, 1);
checkDossier($repo->browse('all', 'TEST', 1)['total'] === 0, 'Archived entries must stay out of active search.');
$archived = $repo->browse('archive', 'TEST', 1)['entries'][0];
checkDossier($archived['body'] === $abbreviation['body'], 'Archiving must preserve the full content.');
try {
    $repo->save(1, $abbreviation + ['version' => $archived['version']], 2);
    throw new LogicException('Archived entries must be restored before editing.');
} catch (RuntimeException $error) {
    checkDossier($error->getCode() === 409, 'Editing an archived entry must return a conflict.');
}

$repo->setArchived(1, ['version' => $archived['version']], false, 1);
checkDossier($repo->browse('archive', '', 1)['total'] === 0
    && $repo->browse('abbreviation', '', 1)['entries'][0]['title'] === 'TEST', 'Restoring must return the saved record to active results.');
try {
    $repo->save(null, array_replace($abbreviation, ['expansion' => '']), 1);
    throw new LogicException('An abbreviation requires a meaning.');
} catch (InvalidArgumentException) {
}

for ($index = 0; $index < 25; $index++) {
    $repo->save(null, array_replace($reference, ['title' => sprintf('Reference %02d', $index)]), 1);
}
$last = $repo->browse('reference', '', 1000);
checkDossier($last['page'] === 2 && count($last['entries']) === 2, 'Pagination must clamp to the last results page.');

$db->exec('CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT);
           CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT);');
$permissions = new PermissionRepository($db);
$view = ['id' => 1, 'position' => 'ERC'];
$write = ['id' => 2, 'position' => 'ERC'];
$admin = ['id' => 3, 'position' => 'Administrator'];
$off = ['id' => 4, 'position' => 'ERC'];
$observer = ['id' => 5, 'position' => 'Observer', 'observer_modules' => ['dossier']];
$db->exec("INSERT INTO hub_user_capabilities VALUES (2, 'write_dossier', 'allow'), (4, 'off_dossier', 'allow')");
$view += $permissions->flagsFor($view);
$write += $permissions->flagsFor($write);
$admin += $permissions->flagsFor($admin);
$off += $permissions->flagsFor($off);
checkDossier(PermissionRepository::allowsRankAccess($view, '/tools/dossier') && !$view['can_write_dossier'], 'Staff must start with read access.');
checkDossier($write['can_write_dossier'] && !$write['can_manage_dossier'], 'Write must allow edits without granting archive management.');
checkDossier($admin['can_write_dossier'] && $admin['can_manage_dossier'], 'Administrators need management access.');
checkDossier(!PermissionRepository::allowsRankLink($off, '/tools/dossier')
    && !PermissionRepository::allowsRankAccess($off, '/api/dossier/entries/1/restore'), 'Off must cover links and write endpoints.');
checkDossier(ObserverAccess::allows($observer, '/tools/dossier', 'GET')
    && !ObserverAccess::allows($observer, '/api/dossier/entries', 'POST'), 'An Observer Dossier grant must be read-only.');

echo "Dossier search, validation, pagination, version checks, archive, restore and permissions passed.\n";
