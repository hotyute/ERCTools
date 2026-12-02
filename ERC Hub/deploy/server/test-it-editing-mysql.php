<?php

declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0 || !in_array($argc, [4, 5], true)) {
    throw new RuntimeException('Run as root with source, private database config, test cases and an optional migration path.');
}
[$script, $source, $configPath, $cases] = $argv;
$migration = $argv[4] ?? null;
foreach (array_filter([$source . '/src/ITFaultRepository.php', $configPath, $cases, $migration]) as $path) {
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Missing or unsafe IT test input.');
}
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($configPath)), true, 32, JSON_THROW_ON_ERROR);
$credentials = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (!str_contains($part, '=')) continue;
    [$key, $value] = array_map('trim', explode('=', $part, 2));
    $credentials[strtoupper($key)] = $value;
}
foreach (['SERVER', 'DATABASE', 'UID', 'PWD'] as $key) {
    if (empty($credentials[$key])) throw new RuntimeException('Incomplete private database configuration.');
}
$dsn = 'mysql:host=' . $credentials['SERVER'] . ';port=' . ($credentials['PORT'] ?? '3306') . ';dbname=' . $credentials['DATABASE'] . ';charset=utf8mb4';
$db = new PDO($dsn, $credentials['UID'], $credentials['PWD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
]);
$db->exec("SET time_zone = '+00:00'");
require $source . '/src/NotificationRepository.php';
require $source . '/src/ITFaultRepository.php';
require $cases;

// Only connection-private temporary tables receive fixture accounts, entries,
// history and notifications. Their names shadow the actual site in this session.
$db->exec('CREATE TEMPORARY TABLE users (id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(120), display_name VARCHAR(120), active TINYINT, position VARCHAR(30), initials VARCHAR(10), avatar_colour VARCHAR(20))');
$db->exec("INSERT INTO users VALUES (1,'admin','Admin',1,'Administrator','',''),(2,'manager','IT Manager',1,'ERC','',''),(3,'reporter','Reporter',1,'ERC','',''),(4,'assignee','Assignee',1,'ERC','','')");
foreach (['hub_it_faults', 'hub_it_fault_events', 'hub_notifications', 'hub_position_capabilities', 'hub_user_capabilities'] as $table) {
    $definition = $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM)[1];
    $lines = array_filter(explode("\n", $definition), static fn (string $line): bool => !preg_match('/^\s*CONSTRAINT .* FOREIGN KEY /', $line));
    $definition = str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', implode("\n", $lines));
    $definition = preg_replace('/,\s*\n\)/', "\n)", $definition);
    $definition = preg_replace('/AUTO_INCREMENT=\d+/', 'AUTO_INCREMENT=1', $definition);
    $db->exec($definition);
}
if ($migration !== null) {
    $definition = $db->query('SHOW CREATE TABLE hub_it_faults')->fetch(PDO::FETCH_NUM)[1];
    if (!str_starts_with($definition, 'CREATE TEMPORARY TABLE ')) throw new RuntimeException('The migration test requires a temporary IT Log table.');
    $db->exec(file_get_contents($migration));
}
$repo = new ERCHub\ITFaultRepository($db, new ERCHub\NotificationRepository($db));
itFaultEditingCases($db, $repo);
echo "MariaDB IT Log creation and edits, occurrence dates, All Pods, permissions and history passed on temporary tables. No live records changed.\n";
