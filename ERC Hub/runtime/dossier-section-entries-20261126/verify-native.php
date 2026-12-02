<?php

declare(strict_types=1);

[$script, $mode, $release, $target, $socket] = array_pad($argv, 5, '');
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

if ($mode === 'installed') {
    putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
    require $target . '/src/bootstrap.php';
    $types = hub_dossier()->entryTypes();
    $check(isset($types['abbreviation'], $types['reference'], $types['section']), 'Built-in Dossier types are missing.');
    $dossier = hub_dossier()->browse('all', '', 1);
    hub_dossier()->browse('all', 'schema verification', 1);
    $canWriteDossier = true;
    $canManageDossier = true;
    ob_start();
    require $target . '/views/dossier.php';
    $html = ob_get_clean();
    $check(str_contains($html, 'data-dossier-new="entry"') && str_contains($html, 'name="is_tab"'),
        'Dossier entry controls did not render.');
    $db = hub_db();
    $db->query("EXPLAIN INSERT INTO hub_dossier_entry_types (type_key, name, icon_name, fields_json) SELECT '', '', '', NULL WHERE 1 = 0");
    $db->query("EXPLAIN UPDATE hub_dossier_entries SET is_tab = is_tab WHERE 1 = 0");
    $parent = $db->query('SELECT id FROM hub_dossier_entries WHERE parent_id IS NULL AND archived_at IS NULL ORDER BY id LIMIT 1')->fetchColumn();
    if ($parent !== false) {
        hub_dossier()->browse('all', '', 1, (int) $parent);
    }
    echo "Live Dossier entry and tab queries, controls, and database access verified.\n";
    exit;
}

$check($mode === 'sandbox' && preg_match('#^/tmp/erc-dossier-mdb-[A-Za-z0-9]{10}/dossier.sock$#D', $socket) === 1,
    'The verifier requires the isolated MariaDB socket.');
require $release . '/src/DossierRepository.php';
$db = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$check($db->query('SELECT @@socket')->fetchColumn() === $socket, 'Could not verify the isolated MariaDB instance.');
$db->exec('CREATE DATABASE dossier_upgrade_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->exec('USE dossier_upgrade_test');
$db->exec('CREATE TABLE users (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$db->exec('INSERT INTO users (id) VALUES (1), (2)');
$apply = static function (string $basename) use ($db, $release): void {
    foreach (preg_split('/;[ \t]*(?:\R|$)/', file_get_contents($release . '/database/migrations/' . $basename)) as $statement) {
        if (trim($statement) !== '') $db->exec($statement);
    }
};
$apply('20261124-dossier.sql');
$db->exec("INSERT INTO hub_dossier_entries (entry_type, title, expansion, body, version, created_by_user_id) VALUES
    ('abbreviation', 'ETA', 'Estimated time of arrival', 'Legacy note', 3, 2),
    ('reference', 'Existing reference', NULL, 'Legacy reference', 1, 1)");
$apply('20261124-dossier-entry-types-and-nesting.sql');
$db->exec("INSERT INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES ('custom-0123456789abcdef', 'Legacy type', 'file-text')");
$db->exec("INSERT INTO hub_dossier_entries (entry_type, title, body, parent_id) VALUES
    ('custom-0123456789abcdef', 'Existing nested entry', 'Keep these details', 2)");

$apply('20261126-dossier-fields.sql');
$migration = '20261126-dossier-section-entries.sql';
$apply($migration);
$repo = new ERCHub\DossierRepository($db);
$legacy = $repo->browse('abbreviation', 'Estimated', 1)['entries'][0];
$check($legacy['version'] === 3 && $legacy['parent_id'] === null && $legacy['body'] === 'Legacy note' && $legacy['fields'] === [],
    'Legacy entries must survive the migration.');
$priorTab = $repo->browse('all', '', 1, 2)['tabs'][0];
$check($priorTab['title'] === 'Existing nested entry' && $repo->browse('all', '', 1, (int) $priorTab['id'])['current']['body'] === 'Keep these details',
    'The migration must preserve existing parents, tabs and custom entries.');

$type = $repo->saveType(null, [
    'name' => 'Emergency contacts', 'icon_name' => 'custom-envelope', 'title_label' => 'Service',
    'fields' => [
        ['type' => 'email', 'label' => 'Email', 'required' => true],
        ['type' => 'select', 'label' => 'Category', 'options' => ['Internal', 'External']],
        ['type' => 'textarea', 'label' => 'Instructions'],
    ],
]);
$fields = array_column($repo->entryTypes()[$type]['fields'], 'id', 'label');
$folder = $repo->save(null, ['entry_type' => 'section', 'title' => 'Operations'], 1);
$entry = $repo->save(null, ['entry_type' => $type, 'title' => 'Duty lead', 'parent_id' => $folder, 'fields' => [
    $fields['Email'] => 'lead@example.org', $fields['Category'] => 'Internal', $fields['Instructions'] => 'Check "key_1" at 100% coverage.',
]], 2);
$nested = $repo->save(null, ['entry_type' => 'section', 'title' => 'Follow-up', 'parent_id' => $entry], 2);
$normal = $repo->save(null, [
    'entry_type' => 'reference', 'title' => 'Shift log', 'body' => 'Note the start and end of the shift.',
    'parent_id' => $folder, 'is_tab' => false,
], 2);
$folderView = $repo->browse('all', '', 1, $folder);
$check((int) $folderView['tabs'][0]['id'] === $entry && (int) $folderView['entries'][0]['id'] === $normal,
    'Only entries saved as tabs should be present on the tab rail.');
$repo->save($normal, [
    'entry_type' => 'reference', 'title' => 'Operations log', 'version' => 1, 'is_tab' => true,
], 2);
$folderView = $repo->browse('all', '', 1, $folder);
$check(count($folderView['tabs']) === 2 && $folderView['entries'] === [], 'Changing the placement should move the entry to the tab rail.');
$repo->save($normal, ['entry_type' => 'reference', 'title' => 'Operations log', 'version' => 2, 'is_tab' => false], 2);
$repo->save($normal, ['entry_type' => 'reference', 'title' => 'Operations log', 'version' => 3], 2);
$check($repo->browse('all', '"key_1" at 100%', 1, $folder)['total'] === 1, 'Native search must match custom field answers.');
$apply($migration);
$view = $repo->browse('all', '', 1, $entry);
$check($view['current']['fields'][$fields['Email']]['value'] === 'lead@example.org'
    && (int) $view['tabs'][0]['id'] === $nested
    && (int) $repo->browse('all', '', 1, $folder)['entries'][0]['id'] === $normal,
    'Reapplying the migration must preserve saved answers, child tabs and ordinary entries.');
$repo->setArchived($entry, ['version' => 1], true, 1);
$check($repo->browse('all', '', 1, $folder)['tabs'] === []
    && $repo->browse('archive', '', 1, $entry)['current']['fields'][$fields['Email']]['value'] === 'lead@example.org',
    'Archived tabs must remain readable in the archive with their field values.');
echo "Isolated MariaDB verified legacy tabs, ordinary entries, placement changes, migration replay and archive visibility.\n";
