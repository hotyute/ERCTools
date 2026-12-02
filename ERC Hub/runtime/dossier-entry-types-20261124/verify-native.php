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
    $check(isset($types['abbreviation'], $types['reference']), 'The built-in types must still be available.');
    hub_dossier()->browse('all', '', 1);
    hub_dossier()->browse('all', 'dossier_schema_verification', 1);
    $db = hub_db();
    $db->query("EXPLAIN INSERT INTO hub_dossier_entry_types (type_key, name, icon_name) SELECT '', '', '' WHERE 1 = 0");
    $db->query("EXPLAIN UPDATE hub_dossier_entry_types SET name = name WHERE 1 = 0");
    $db->query('EXPLAIN UPDATE hub_dossier_entries SET archived_at = archived_at WHERE 1 = 0');
    $check((int) $db->query(
        "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()
         AND TABLE_NAME = 'hub_dossier_entries' AND CONSTRAINT_NAME IN ('fk_dossier_entry_type', 'fk_dossier_parent')"
    )->fetchColumn() === 2, 'The type and parent constraints must be installed.');
    echo "Live Dossier schema, built-in types, query and web account privileges verified.\n";
    exit;
}

$check($mode === 'sandbox' && preg_match('#^/tmp/erc-dossier-mdb-[A-Za-z0-9]{10}/dossier.sock$#D', $socket) === 1, 'The verifier requires the isolated MariaDB socket.');
require $release . '/src/DossierRepository.php';
$db = new PDO('mysql:unix_socket=' . $socket . ';charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$check($db->query('SELECT @@socket')->fetchColumn() === $socket, 'The isolated MariaDB instance could not be verified.');
$applyFile = static function (string $path) use ($db): void {
    foreach (preg_split('/;[ \t]*(?:\R|$)/', file_get_contents($path)) as $statement) {
        if (trim($statement) !== '') $db->exec($statement);
    }
};
$db->exec('CREATE DATABASE dossier_upgrade_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
$db->exec('USE dossier_upgrade_test');
$db->exec('CREATE TABLE users (id BIGINT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
$db->exec('INSERT INTO users (id) VALUES (1), (2)');
$applyFile($release . '/database/migrations/20261124-dossier.sql');
$db->exec("INSERT INTO hub_dossier_entries (entry_type, title, expansion, body, version, created_by_user_id) VALUES
    ('abbreviation', 'ETA', 'Estimated time of arrival', 'Fixture legacy note', 3, 2),
    ('reference', 'Duty desk', NULL, 'Fixture reference', 1, 1)");
$migration = $release . '/database/migrations/20261124-dossier-entry-types-and-nesting.sql';
$applyFile($migration);
$repo = new ERCHub\DossierRepository($db);
$legacy = $repo->browse('abbreviation', 'Estimated', 1)['entries'][0];
$check($legacy['version'] === 3 && $legacy['parent_id'] === null && $legacy['body'] === 'Fixture legacy note', 'Existing rows must survive the schema upgrade.');
$custom = $repo->saveType(null, ['name' => 'Emergency Contacts', 'icon_name' => 'custom-envelope']);
$folder = $repo->save(null, ['entry_type' => $custom, 'title' => 'Contact directory'], 1);
$child = $repo->save(null, ['entry_type' => 'reference', 'title' => 'Primary contact', 'body' => 'Contact the lead.', 'parent_id' => $folder], 2);
$repo->save(null, ['entry_type' => $custom, 'title' => 'Escalation', 'body' => 'Check with the duty officer.', 'parent_id' => $child], 1);
$repo->saveType($custom, ['name' => 'Duty contacts', 'icon_name' => 'custom-envelope', 'version' => 1]);
$check($repo->browse('all', 'duty officer', 1, $folder)['total'] === 1, 'A scoped native search must find grandchildren.');
$check($repo->browse($custom, '', 1)['total'] === 2, 'The custom type filter must include descendants.');
$applyFile($migration);
$check($repo->entryTypes()[$custom]['name'] === 'Duty contacts'
    && (int) $repo->browse('all', '', 1, $folder)['entries'][0]['id'] === $child, 'Reapplying the migration must preserve custom records and parent links.');
$repo->setArchived($folder, ['version' => 1], true, 1);
$check($repo->browse('all', 'duty officer', 1)['total'] === 0
    && $repo->browse('archive', 'duty officer', 1, $folder)['total'] === 1, 'Effective archive visibility must cover descendants.');
$repo->setArchived($folder, ['version' => 2], false, 1);
$check($repo->browse('all', 'duty officer', 1)['total'] === 1, 'Restoring the parent must reveal its descendants.');
echo "Isolated MariaDB passed the exact upgrade, reapply, legacy preservation, Icon Picker types, nested search and archive checks.\n";
