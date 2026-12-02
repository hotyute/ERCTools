<?php

declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0 || $argc !== 4) {
    throw new RuntimeException('Run as root with source, private database config and test cases paths.');
}
[$script, $source, $configPath, $cases] = $argv;
foreach ([$source . '/src/TrainingRepository.php', $configPath, $cases] as $path) {
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Missing or unsafe test input.');
}
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($configPath)), true, 32, JSON_THROW_ON_ERROR);
$credentials = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $credentials[strtoupper($key)] = $value;
    }
}
foreach (['SERVER', 'DATABASE', 'UID', 'PWD'] as $key) {
    if (empty($credentials[$key])) throw new RuntimeException('Incomplete private database configuration.');
}
$dsn = 'mysql:host=' . $credentials['SERVER'] . ';port=' . ($credentials['PORT'] ?? '3306') . ';dbname=' . $credentials['DATABASE'] . ';charset=utf8mb4';
$db = new PDO($dsn, $credentials['UID'], $credentials['PWD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$db->exec("SET time_zone = '+00:00'");
require $source . '/src/NotificationRepository.php';
require $source . '/src/TrainingRepository.php';
require $cases;

// Temporary tables shadow the live tables only in this connection. No fixture
// trainees, readings, accounts or notifications can enter the actual site.
$db->exec('CREATE TEMPORARY TABLE users (id BIGINT UNSIGNED PRIMARY KEY, display_name VARCHAR(120), username VARCHAR(120), active TINYINT)');
foreach (['hub_training_staff', 'hub_training_items', 'hub_training_assignments', 'hub_training_completions', 'hub_notifications'] as $table) {
    $definition = $db->query('SHOW CREATE TABLE ' . $table)->fetch(PDO::FETCH_NUM)[1];
    // MariaDB rejects CREATE TEMPORARY TABLE t LIKE t. Read the definition
    // before shadowing it, retaining real columns/indexes without foreign keys.
    $lines = array_filter(explode("\n", $definition), static fn (string $line): bool => !preg_match('/^\s*CONSTRAINT .* FOREIGN KEY /', $line));
    $definition = str_replace('CREATE TABLE ', 'CREATE TEMPORARY TABLE ', implode("\n", $lines));
    $definition = preg_replace('/,\s*\n\)/', "\n)", $definition);
    $definition = preg_replace('/AUTO_INCREMENT=\d+/', 'AUTO_INCREMENT=1', $definition);
    $db->exec($definition);
}
$db->exec('ALTER TABLE hub_training_staff ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL, ADD COLUMN IF NOT EXISTS archived_by_user_id BIGINT UNSIGNED NULL');
$db->exec("INSERT INTO users VALUES (1,'Administrator','admin',1),(2,'Reader','reader',1),
    (3,'Reader Two','reader2',1),(4,'Available Account','available',1),(5,'Inactive Reader','inactive',0),(6,'Another Account','another',1)");
$db->exec("INSERT INTO hub_training_items (id,category,title,renewal_months,active,sort_order) VALUES
    (1,'General','First material',12,1,1),(2,'Posters','Second material',0,1,2),
    (3,'General','New material',0,1,3),(4,'Reports','Inactive material',0,0,4)");
$db->exec("INSERT INTO hub_training_assignments (id,item_id,user_id,legacy_key,legacy_staff_name,due_on,active) VALUES
    (1,1,2,'historic:reader','Reader','2026-12-01',1),(2,2,2,NULL,NULL,'2027-01-01',0),
    (3,1,NULL,'historic:former','Former Staff',NULL,1),(4,1,5,NULL,NULL,NULL,1),(5,2,3,NULL,NULL,NULL,1)");
$db->exec("INSERT INTO hub_training_completions (assignment_id,completed_on,source) VALUES (1,'2026-09-01','import'),(3,'2026-08-01','import')");
$repo = new ERCHub\TrainingRepository($db, new ERCHub\NotificationRepository($db), new DateTimeZone('Europe/London'), '/nonexistent-training-import.json');
trainingArchiveCases($db, $repo, ['id' => 1, 'can_manage_training' => true]);
echo "MySQL archive/restore passed using temporary tables only. No live records changed.\n";
