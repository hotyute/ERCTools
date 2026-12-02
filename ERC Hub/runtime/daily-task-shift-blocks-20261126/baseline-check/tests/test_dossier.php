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

$db = new class ('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]) extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$db->exec('PRAGMA foreign_keys = ON');
$db->exec("CREATE TABLE hub_dossier_entry_types (
    type_key TEXT PRIMARY KEY, name TEXT COLLATE NOCASE UNIQUE, icon_name TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1
);
INSERT INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES
    ('abbreviation', 'Abbreviation', 'text-aa'), ('reference', 'Reference note', 'file-text')");
$db->exec('CREATE TABLE hub_dossier_entries (
    id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES hub_dossier_entries (id) ON DELETE RESTRICT,
    entry_type TEXT NOT NULL REFERENCES hub_dossier_entry_types (type_key) ON DELETE RESTRICT,
    title TEXT NOT NULL, expansion TEXT, body TEXT NOT NULL,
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

$type = $repo->saveType(null, ['name' => 'Contact', 'icon_name' => 'custom-envelope']);
checkDossier($repo->entryTypes()[$type]['icon_name'] === 'custom-envelope', 'The chosen shared icon must be stored.');
foreach ([['contact', 'file-text'], ['A broken icon', 'unlisted-icon']] as [$name, $icon]) {
    try {
        $repo->saveType(null, ['name' => $name, 'icon_name' => $icon]);
        throw new LogicException('Duplicate names and unknown icons must be rejected.');
    } catch (InvalidArgumentException) {}
}
$repo->saveType($type, ['name' => 'Duty contacts', 'icon_name' => 'phone-incoming', 'version' => 1]);
$folder = $repo->save(null, ['entry_type' => $type, 'title' => 'Duty contacts folder'], 1);
$child = $repo->save(null, ['entry_type' => $type, 'title' => 'Primary contact', 'parent_id' => $folder], 2);
$grandchild = $repo->save(null, ['entry_type' => $type, 'title' => 'Escalation', 'body' => 'Ring the duty desk.', 'parent_id' => $child], 1);
$anotherChild = $repo->save(null, ['entry_type' => $type, 'title' => 'Previous contact', 'parent_id' => $folder], 2);
checkDossier($repo->browse($type, '', 1)['total'] === 4, 'Types must include nested entries.');
checkDossier($repo->browse($type, '', 1)['sections'][$type] === 'Duty contacts', 'Type renames must follow persisted entries.');
checkDossier($repo->browse('all', '', 1, $folder)['total'] === 2
    && $repo->browse('all', '', 1, $child)['total'] === 1, 'Folder browsing must show immediate children.');
$found = $repo->browse('all', 'duty desk', 1, $folder);
checkDossier($found['total'] === 1 && (int) $found['entries'][0]['id'] === $grandchild, 'Searching a branch must find deeper entries.');
checkDossier(array_map('intval', array_column($repo->browse('all', '', 1, $child)['path'], 'id')) === [$folder, $child],
    'The filing path must start at the root.');

$repo->setArchived($anotherChild, ['version' => 1], true, 1);
$repo->setArchived($folder, ['version' => 1], true, 1);
checkDossier($repo->browse($type, '', 1)['total'] === 0
    && $repo->browse('all', 'duty desk', 1)['total'] === 0, 'An archived folder must hide the entire branch from active results.');
checkDossier($repo->browse('archive', '', 1)['total'] === 1
    && $repo->browse('archive', 'duty desk', 1, $folder)['total'] === 1, 'Archived folder contents must remain readable through the archive.');
foreach ([
    fn () => $repo->save(null, ['entry_type' => $type, 'title' => 'New contact', 'parent_id' => $child], 2),
    fn () => $repo->save($grandchild, ['entry_type' => $type, 'title' => 'An edit', 'version' => 1], 2),
    fn () => $repo->setArchived($anotherChild, ['version' => 2], false, 1),
] as $invalidChange) {
    try {
        $invalidChange();
        throw new LogicException('Direct writes must respect the archived ancestor.');
    } catch (RuntimeException $error) {
        checkDossier($error->getCode() === 409, 'Writing into an archived branch must return a conflict.');
    }
}
try {
    $repo->browse('all', '', 1, $child);
    throw new LogicException('Direct entry links must respect the archived ancestor.');
} catch (RuntimeException $error) {
    checkDossier($error->getCode() === 404, 'An archived branch must require the archive view.');
}
$repo->setArchived($folder, ['version' => 2], false, 1);
checkDossier($repo->browse($type, '', 1)['total'] === 3
    && $repo->browse('archive', '', 1)['total'] === 1, 'Restoring a branch must preserve independently archived entries.');

try {
    $repo->deleteType('reference', ['version' => 1]);
    throw new LogicException('Built-in types must be protected from deletion.');
} catch (InvalidArgumentException) {}
foreach ([
    fn () => $repo->deleteType($type, ['version' => 2]),
    fn () => $repo->deleteEntry($folder, ['version' => 3]),
    fn () => $repo->deleteEntry($grandchild, ['version' => 2]),
] as $invalidDelete) {
    try {
        $invalidDelete();
        throw new LogicException('Referenced and stale records must be protected from deletion.');
    } catch (RuntimeException $error) {
        checkDossier($error->getCode() === 409, 'A blocked delete must return a conflict.');
    }
}
$repo->deleteEntry($grandchild, ['version' => 1]);
$repo->deleteEntry($child, ['version' => 1]);
try {
    $repo->deleteEntry($folder, ['version' => 3]);
    throw new LogicException('Archived children must also protect their parent from deletion.');
} catch (RuntimeException $error) {
    checkDossier($error->getCode() === 409, 'An archived child must block parent deletion.');
}
$repo->setArchived($anotherChild, ['version' => 2], false, 1);
$repo->deleteEntry($anotherChild, ['version' => 3]);
$repo->deleteEntry($folder, ['version' => 3]);
$repo->deleteType($type, ['version' => 2]);
checkDossier(!isset($repo->entryTypes()[$type]) && $repo->browse('all', 'Duty contacts folder', 1)['total'] === 0,
    'Deleting an empty entry or an unused custom type must remove it from the Dossier.');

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

echo "Dossier search, custom types, nested entries, version checks, archive, restore, deletion and permissions passed.\n";
