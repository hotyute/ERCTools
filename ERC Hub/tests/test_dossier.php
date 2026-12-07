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
    type_key TEXT PRIMARY KEY, name TEXT COLLATE NOCASE UNIQUE, icon_name TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1, fields_json TEXT
);
INSERT INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES
    ('abbreviation', 'Abbreviation', 'text-aa'), ('reference', 'Reference note', 'file-text'), ('section', 'Section', 'folder-open')");
$db->exec('CREATE TABLE hub_dossier_entries (
    id INTEGER PRIMARY KEY, parent_id INTEGER REFERENCES hub_dossier_entries (id) ON DELETE RESTRICT,
    is_tab INTEGER NOT NULL DEFAULT 1, is_dossier INTEGER NOT NULL DEFAULT 0,
    entry_type TEXT NOT NULL REFERENCES hub_dossier_entry_types (type_key) ON DELETE RESTRICT,
    title TEXT NOT NULL, expansion TEXT, body TEXT NOT NULL, field_values_json TEXT, field_search TEXT,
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
$child = $repo->save(null, ['entry_type' => $type, 'title' => 'Primary contact', 'parent_id' => $folder, 'is_tab' => false], 2);
$grandchild = $repo->save(null, ['entry_type' => $type, 'title' => 'Escalation', 'body' => 'Ring the duty desk.', 'parent_id' => $child, 'is_tab' => false], 1);
$anotherChild = $repo->save(null, ['entry_type' => $type, 'title' => 'Previous contact', 'parent_id' => $folder, 'is_tab' => false], 2);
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

$contactType = $repo->saveType(null, [
    'name' => 'Contact card', 'icon_name' => 'custom-envelope', 'title_label' => 'Service name',
    'fields' => [
        ['label' => 'Duty email', 'type' => 'email', 'required' => true],
        ['label' => 'Unit', 'type' => 'select', 'options' => ['Internal', 'External']],
        ['label' => 'Guide', 'type' => 'url'],
        ['label' => 'Notes', 'type' => 'textarea'],
        ['label' => 'Out of hours', 'type' => 'checkbox'],
        ['label' => 'Review date', 'type' => 'date'],
        ['label' => 'Priority', 'type' => 'number'],
        ['label' => 'Duty telephone', 'type' => 'tel'],
    ],
]);
$schema = $repo->entryTypes()[$contactType];
checkDossier($schema['title_label'] === 'Service name' && $schema['fields'][0]['required'],
    'Each custom type must save its title label and field requirements.');
$fieldIds = array_column($schema['fields'], 'id', 'label');
$filing = $repo->save(null, ['entry_type' => 'section', 'title' => 'Operations'], 1);
$answers = [
    $fieldIds['Duty email'] => 'duty@example.org', $fieldIds['Unit'] => 'External',
    $fieldIds['Guide'] => 'https://example.org/contact', $fieldIds['Notes'] => "Call \"team_1\" at 100% coverage.\nRecord the outcome.",
    $fieldIds['Out of hours'] => false, $fieldIds['Review date'] => '2028-02-29',
    $fieldIds['Priority'] => '-1.5', $fieldIds['Duty telephone'] => '+44 20 1234 5678',
];
$contact = ['entry_type' => $contactType, 'title' => 'Duty desk', 'parent_id' => $filing, 'body' => 'Keep legacy notes.'];
foreach ([
    [], array_replace($answers, [$fieldIds['Duty email'] => 'unqualified']),
    array_replace($answers, [$fieldIds['Guide'] => 'javascript:void(0)']),
    array_replace($answers, [$fieldIds['Review date'] => '2027-02-29']),
    array_replace($answers, [$fieldIds['Priority'] => 'NaN']),
    array_replace($answers, [$fieldIds['Unit'] => 'Unlisted']),
    $answers + ['unknown-field' => 'bogus'],
] as $invalid) {
    try {
        $repo->save(null, $contact + ['fields' => $invalid], 2);
        throw new LogicException('Invalid custom field answers must be rejected.');
    } catch (InvalidArgumentException) {}
}
$contactId = $repo->save(null, $contact + ['fields' => $answers, 'type_version' => $schema['version']], 2);
$sibling = $repo->save(null, ['entry_type' => 'section', 'title' => 'Escalations', 'parent_id' => $filing, 'is_tab' => false], 2);
$inline = $repo->save(null, array_replace($abbreviation, ['parent_id' => $filing, 'is_tab' => false]), 2);
$filingPage = $repo->browse('all', '', 1, $filing);
checkDossier(array_map('intval', array_column($filingPage['tabs'], 'id')) === [$contactId, $sibling]
    && array_map('intval', array_column($filingPage['entries'], 'id')) === [$inline],
    'A section should show its ordinary entries and its tabs in separate places, including legacy tabs.');
$childTab = $repo->save(null, ['entry_type' => 'section', 'title' => 'Duty process', 'parent_id' => $contactId], 2);
$deepTab = $repo->save(null, ['entry_type' => 'section', 'title' => 'Further action', 'parent_id' => $childTab], 2);
$tabView = $repo->browse('all', '', 1, $contactId);
checkDossier(array_map('intval', array_column($tabView['siblings'], 'id')) === [$contactId, $sibling]
    && array_map('intval', array_column($tabView['tabs'], 'id')) === [$childTab]
    && $tabView['current']['fields'][$fieldIds['Out of hours']]['value'] === false,
    'An open entry should expose ordered sibling and child tabs plus typed values.');
checkDossier(array_map('intval', array_column($repo->browse('all', '', 1, $deepTab)['path'], 'id')) === [$filing, $contactId, $childTab, $deepTab],
    'Tabs should keep their full path at each nested level.');
checkDossier($repo->browse('all', '"team_1" at 100%', 1, $filing)['total'] === 1,
    'Search must match the entered custom field text with punctuation.');
$newFields = $schema['fields'];
$newFields[0]['label'] = 'Escalation email';
$newFields[1]['options'] = ['Internal'];
array_pop($newFields);
$repo->saveType($contactType, ['name' => $schema['name'], 'icon_name' => $schema['icon_name'], 'version' => 1, 'fields' => $newFields]);
try {
    $repo->save($contactId, $contact + ['fields' => $answers, 'version' => 1, 'type_version' => 1], 2);
    throw new LogicException('Outdated popup schemas must be rejected.');
} catch (RuntimeException $error) {
    checkDossier($error->getCode() === 409, 'Editing an entry with a stale type version must return a conflict.');
}
$repo->save($contactId, array_diff_key($contact, ['body' => true]) + [
    'fields' => array_diff_key($answers, [$fieldIds['Duty telephone'] => true]), 'version' => 1, 'type_version' => 2,
], 2);
$savedContact = $repo->browse('all', '', 1, $contactId)['current'];
checkDossier($savedContact['fields'][$fieldIds['Duty email']]['label'] === 'Escalation email'
    && $savedContact['fields'][$fieldIds['Unit']]['value'] === 'External'
    && $savedContact['fields'][$fieldIds['Duty telephone']]['value'] === '+44 20 1234 5678'
    && $savedContact['body'] === 'Keep legacy notes.', 'Changing field definitions should preserve previous answers, choices and generic notes.');
$repo->setArchived($sibling, ['version' => 1], true, 1);
checkDossier(array_map('intval', array_column($repo->browse('all', '', 1, $contactId)['siblings'], 'id')) === [$contactId],
    'Archived entries must be excluded from live tabs.');
$repo->save($contactId, $contact + ['fields' => array_diff_key($answers, [$fieldIds['Duty telephone'] => true]), 'version' => 2,
    'is_tab' => false], 2);
$filingPage = $repo->browse('all', '', 1, $filing);
checkDossier($filingPage['tabs'] === []
    && array_map('intval', array_column($filingPage['entries'], 'id')) === [$inline, $contactId]
    && $filingPage['entries'][1]['fields'][$fieldIds['Duty email']]['value'] === 'duty@example.org'
    && (int) $repo->browse('all', '', 1, $contactId)['tabs'][0]['id'] === $childTab,
    'Switching a tab to a normal entry must preserve its fields and nested tabs.');

$loose = $repo->browse('all', '', 1);
checkDossier(array_map('intval', array_column($loose['root_tabs'], 'id')) === [$filing]
    && $loose['total'] === 27, 'Root tabs must be separate from loose papers, including older papers saved with is_tab=1.');
$destination = $repo->save(null, ['entry_type' => 'section', 'title' => 'Filing desk'], 2);
$filePaths = $repo->filingTabs();
checkDossier($filePaths[$deepTab] === 'General / Operations / Duty desk / Duty process / Further action'
    && !isset($filePaths[$sibling]) && !isset($filePaths[$contactId]), 'Filing locations must list visible tabs with their complete paths.');
try {
    $repo->save($contactId, $contact + ['file_parent_id' => $deepTab, 'version' => 3], 2);
    throw new LogicException('A paper with legacy nested files must not be moved into its own contents.');
} catch (InvalidArgumentException) {}
try {
    $repo->save($inline, $abbreviation + ['file_parent_id' => $sibling, 'version' => 1], 2);
    throw new LogicException('An archived destination must not accept a moved paper.');
} catch (RuntimeException $error) {
    checkDossier($error->getCode() === 409, 'An archived filing location must return a conflict.');
}
$repo->save($inline, $abbreviation + ['file_parent_id' => $destination, 'version' => 1], 2);
$moved = $repo->browse('all', '', 1, $destination)['entries'][0];
checkDossier((int) $moved['id'] === $inline && $moved['body'] === $abbreviation['body']
    && $repo->browse('all', '', 1, $filing)['total'] === 1, 'Moving a paper must retain its identity and content in its new tab.');
$repo->save($inline, $abbreviation + ['file_parent_id' => '', 'version' => 2], 2);
checkDossier($repo->browse('all', '', 1, $inline)['current']['parent_id'] === null
    && $repo->browse('all', '', 1, $destination)['total'] === 0, 'Loose papers must be a valid filing destination.');

$siteDossier = $repo->save(null, ['entry_type' => 'section', 'is_dossier' => true, 'title' => 'Site handbook'], 2);
$deskDossier = $repo->save(null, ['entry_type' => 'section', 'is_dossier' => true, 'title' => 'Duty handbook'], 2);
$siteTab = $repo->save(null, ['entry_type' => 'section', 'title' => 'Procedures', 'parent_id' => $siteDossier], 2);
$deskTab = $repo->save(null, ['entry_type' => 'section', 'title' => 'Procedures', 'parent_id' => $deskDossier], 2);
checkDossier(array_map('intval', array_column($repo->dossiers(), 'id')) === [$deskDossier, $siteDossier]
    && !in_array($siteDossier, array_column($repo->browse('all', '', 1)['root_tabs'], 'id')), 'Named dossiers belong on the shelf, outside the General filing tabs.');
$deskPage = $repo->browse('all', '', 1, $deskTab);
checkDossier($deskPage['dossier_id'] === $deskDossier
    && array_map('intval', array_column($deskPage['root_tabs'], 'id')) === [$deskTab], 'A dossier should show only its own top-level tabs.');
$filePaths = $repo->filingTabs();
checkDossier($filePaths[$siteDossier] === 'Site handbook' && $filePaths[$deskTab] === 'Duty handbook / Procedures',
    'Papers must be able to file directly in a named dossier or into its tabs.');
$filedAbbreviation = array_replace($abbreviation, ['body' => 'Dossier filing example.']);
$repo->save($inline, $filedAbbreviation + ['file_parent_id' => $siteTab, 'version' => 3], 2);
checkDossier($repo->browse('all', 'Dossier filing example', 1, $siteDossier)['total'] === 1
    && $repo->browse('all', 'Dossier filing example', 1, $deskDossier)['total'] === 0
    && $repo->browse('all', 'Dossier filing example', 1, general: true)['total'] === 0
    && $repo->browse('all', 'Dossier filing example', 1)['total'] === 1,
    'Searching across dossiers or inside a selected dossier must respect the filing location.');
$repo->save($inline, $filedAbbreviation + ['file_parent_id' => $deskDossier, 'version' => 4], 2);
checkDossier((int) $repo->browse('all', '', 1, $deskDossier)['entries'][0]['id'] === $inline,
    'Refiling between dossiers must retain the same paper.');
foreach ([
    fn () => $repo->save(null, ['entry_type' => 'section', 'is_dossier' => true, 'title' => 'Nested dossier', 'parent_id' => $deskDossier], 2),
    fn () => $repo->save($siteDossier, ['entry_type' => 'section', 'title' => 'Nested dossier', 'file_parent_id' => $deskDossier, 'version' => 1], 2),
    fn () => $repo->save($siteTab, ['entry_type' => 'section', 'is_dossier' => true, 'title' => 'Promoted tab', 'version' => 1], 2),
] as $invalidDossier) {
    try {
        $invalidDossier();
        throw new LogicException('Dossiers and their tabs must keep their place in the filing hierarchy.');
    } catch (InvalidArgumentException) {}
}
$repo->setArchived($deskDossier, ['version' => 1], true, 1);
checkDossier(array_map('intval', array_column($repo->dossiers(), 'id')) === [$siteDossier]
    && !isset($repo->filingTabs()[$deskTab]) && $repo->browse('all', 'Dossier filing example', 1)['total'] === 0,
    'Archiving a dossier must hide the whole folder from the shelf, filing picker and active search.');
$repo->setArchived($deskDossier, ['version' => 2], false, 1);
checkDossier((int) $repo->browse('all', '', 1, $deskDossier)['entries'][0]['id'] === $inline,
    'Restoring a dossier must restore its contents.');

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
