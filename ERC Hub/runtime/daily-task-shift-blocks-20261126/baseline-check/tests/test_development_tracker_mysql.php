<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(77);
$root = realpath($argv[1] ?? dirname(__DIR__));
if (!$root) throw new RuntimeException('Choose a Hub root.');
$configPath = $argv[2] ?? '';
require $root . '/src/Database.php';
require $root . '/src/PermissionRepository.php';
require $root . '/src/NotificationRepository.php';
require $root . '/src/DevelopmentTrackerRepository.php';
require __DIR__ . '/development-tracker-cases.php';
$config = require $configPath;
$appDb = (new ERCHub\Database($config['database']))->pdo();
if (($argv[4] ?? '') === '--installed') {
    $appDb->query('SELECT id, title, product, kind, priority, status, affected_area, description, expected_result, reproduce_steps, reference_url, checklist_json, requested_by_user_id, assigned_to_user_id, target_date, completed_at, archived_at, version, created_at, updated_at FROM hub_development_entries LIMIT 0');
    $appDb->query('SELECT id, entry_id, actor_user_id, kind, body, changes_json, created_at FROM hub_development_activity LIMIT 0');
    $revision = $appDb->query("SELECT revision FROM hub_live_revisions WHERE channel = 'development-tracker'")->fetchColumn();
    if ($revision === false) throw new RuntimeException('The installed live channel is missing.');
}
$admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($argv[3])), true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', $admin['databaseConnectionString']) as $part) {
    if (str_contains($part, '=')) { [$key,$value] = array_map('trim', explode('=', $part, 2)); $parts[strtoupper($key)] = $value; }
}
$config['database']['username'] = $parts['UID'];
$config['database']['password'] = $parts['PWD'];
unset($admin, $parts);
$db = new class($config['database']['dsn'], $config['database']['username'], $config['database']['password'], [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]) extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        // MySQL cannot reference one TEMPORARY table twice in a statement.
        // Identical, connection-private copies stand in for the two user joins.
        return parent::prepare(strtr($query, ['LEFT JOIN users r ON'=>'LEFT JOIN development_test_requesters r ON', 'LEFT JOIN users a ON'=>'LEFT JOIN development_test_assignees a ON']), $options);
    }
};
$db->exec("SET time_zone = '+00:00'");
$db->exec("SET SESSION sql_mode = CONCAT_WS(',', @@SESSION.sql_mode, 'STRICT_TRANS_TABLES')");
$temporary = [];
try {
    $tables = [
        'users' => 'id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(60), display_name VARCHAR(120), position VARCHAR(60), active TINYINT NOT NULL DEFAULT 1',
        'hub_position_capabilities' => 'position_name VARCHAR(60), capability VARCHAR(80)',
        'hub_user_capabilities' => 'user_id BIGINT UNSIGNED, capability VARCHAR(80), effect VARCHAR(10)',
        'hub_observer_module_access' => 'user_id BIGINT UNSIGNED, module_key VARCHAR(80)',
        'hub_live_revisions' => 'channel VARCHAR(100) PRIMARY KEY, revision BIGINT NOT NULL DEFAULT 0, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
        'hub_notifications' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED, type VARCHAR(40), title VARCHAR(180), message VARCHAR(1000), link_url VARCHAR(1000), actor_user_id BIGINT UNSIGNED, is_read TINYINT DEFAULT 0, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
    ];
    foreach ($tables as $table => $columns) {
        $db->exec('CREATE TEMPORARY TABLE ' . $table . '(' . $columns . ') ENGINE=InnoDB');
        $temporary[] = $table;
    }
    $schemaPath = is_file(__DIR__ . '/development-migration.sql') ? __DIR__ . '/development-migration.sql' : $root . '/database/migrations/20261027-development-tracker.sql';
    $schema = file_get_contents($schemaPath);
    preg_match_all('/CREATE TABLE IF NOT EXISTS (hub_development_\w+) \(\n(.*?)\n\) ENGINE=/s', $schema, $matches, PREG_SET_ORDER);
    if (count($matches) !== 2) throw new RuntimeException('Expected the two new tracker table definitions.');
    foreach ($matches as $table) {
        $columns = [];
        foreach (explode("\n", $table[2]) as $line) {
            $line = trim($line, " \t\r\n,");
            if (!str_starts_with($line, 'CONSTRAINT')) $columns[] = $line;
        }
        $db->exec('CREATE TEMPORARY TABLE ' . $table[1] . '(' . implode(',', $columns) . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $temporary[] = $table[1];
    }
    $db->exec("INSERT INTO users VALUES(1,'sam','Sam','Administrator',1),(2,'office','Office Manager','Manager',1),(3,'staff','Colleague','ERC',1),(4,'dev','Tracker Manager','Manager',1),(5,'observer','Observer','Observer',1),(6,'writer','Observer Writer','Observer',1);
        INSERT INTO hub_user_capabilities VALUES(2,'submit_development_requests','grant'),(4,'manage_development_tracker','grant');
        INSERT INTO hub_observer_module_access VALUES(5,'development_tracker'),(6,'development_tracker'),(6,'write:development_tracker');
        INSERT INTO hub_live_revisions(channel,revision) VALUES('development-tracker',0)");
    foreach (['development_test_requesters','development_test_assignees'] as $copy) {
        $db->exec('CREATE TEMPORARY TABLE ' . $copy . ' AS SELECT * FROM users');
        $temporary[] = $copy;
    }
    $permissions = new ERCHub\PermissionRepository($db);
    $actors = [];
    foreach ($db->query('SELECT * FROM users ORDER BY id')->fetchAll() as $actor) {
        if ((int)$actor['id'] >= 5) {
            $actor['observer_modules'] = ['development_tracker'];
            $actor['observer_write_modules'] = (int)$actor['id'] === 6 ? ['development_tracker'] : [];
        }
        $actors[(int)$actor['id']] = $actor + $permissions->flagsFor($actor);
    }
    developmentCases($db, new ERCHub\DevelopmentTrackerRepository($db, new ERCHub\NotificationRepository($db)), $actors);
    echo "Native MySQL verification passed. Connection-private temporary tables only; no live requests, notifications or account changes.\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    foreach (array_reverse($temporary) as $table) $db->exec('DROP TEMPORARY TABLE IF EXISTS ' . $table);
}
