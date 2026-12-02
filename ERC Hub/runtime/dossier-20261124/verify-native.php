<?php
declare(strict_types=1);

[$script, $mode, $release, $target, $adminConfig] = $argv;
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

if ($mode === 'installed') {
    putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
    require $target . '/src/bootstrap.php';
    hub_dossier()->browse('all', '', 1);
    hub_db()->query("EXPLAIN INSERT INTO hub_dossier_entries (entry_type, title, body) SELECT 'reference', '', '' WHERE 1 = 0");
    hub_db()->query("EXPLAIN UPDATE hub_dossier_entries SET archived_at = CURRENT_TIMESTAMP WHERE 1 = 0");
    $admin = ['id' => 0, 'position' => 'Administrator'];
    $admin += (new ERCHub\PermissionRepository(hub_db()))->flagsFor($admin);
    $modules = array_column(hub_site_editor()->navigationModulesFor('tools', $admin), 'url', 'id');
    $check($admin['can_manage_dossier'] && ($modules['dossier'] ?? null) === '/tools/dossier', 'The live Tools menu or Powers check failed.');
    echo "Installed schema, app access, Tools navigation and Powers verified.\n";
    exit;
}

require $release . '/src/DossierRepository.php';
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$connection = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (!str_contains($part, '=')) continue;
    [$key, $value] = array_map('trim', explode('=', $part, 2));
    $connection[strtoupper($key)] = $value;
}
$db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $connection['SERVER'], $connection['PORT'] ?? '3306', $connection['DATABASE']),
    $connection['UID'], $connection['PWD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$definition = file_get_contents($release . '/database/migrations/20261124-dossier.sql');
$temporary = preg_replace('/,\R\h+CONSTRAINT fk_dossier_(?:creator|editor)[^\r\n]*?(?=,\R|\R\))/', '', $definition, -1, $constraints);
$temporary = str_replace('CREATE TABLE IF NOT EXISTS hub_dossier_entries', 'CREATE TEMPORARY TABLE hub_dossier_entries', $temporary, $tables);
$check($constraints === 2 && $tables === 1, 'Unexpected Dossier migration shape.');
$db->exec($temporary);
$create = $db->query('SHOW CREATE TABLE hub_dossier_entries')->fetch(PDO::FETCH_NUM)[1];
$check(str_contains($create, 'CREATE TEMPORARY TABLE'), 'Native tests require a temporary table.');

$repo = new ERCHub\DossierRepository($db);
$repo->save(null, ['entry_type' => 'abbreviation', 'title' => 'TST', 'expansion' => 'Test entry',
    'body' => "A private native test.\nContains 100%_ of the test details."], 1);
$repo->save(null, ['entry_type' => 'reference', 'title' => 'Native reference', 'body' => 'Multiline reference text.'], 1);
$check($repo->browse('all', '%_', 1)['total'] === 1, 'Native search must escape literal wildcards.');
$entry = $repo->browse('abbreviation', 'test ENTRY', 1)['entries'][0];
$repo->save((int) $entry['id'], array_replace($entry, ['expansion' => 'Updated test entry']), 2);
try {
    $repo->setArchived((int) $entry['id'], $entry, true, 2);
    throw new LogicException('A stale archive succeeded.');
} catch (RuntimeException $error) {
    $check($error->getCode() === 409, 'Stale native mutation must conflict.');
}
$entry = $repo->browse('abbreviation', 'updated', 1)['entries'][0];
$repo->setArchived((int) $entry['id'], $entry, true, 2);
$check($repo->browse('all', 'TST', 1)['total'] === 0, 'Archived entries must be filtered.');
$archived = $repo->browse('archive', 'TST', 1)['entries'][0];
$repo->setArchived((int) $entry['id'], $archived, false, 2);
$check($repo->browse('abbreviation', 'updated', 1)['total'] === 1, 'Native restore must retain edited content.');
echo "Native MariaDB search, editing, conflict handling and archive checks passed in a temporary table.\n";
