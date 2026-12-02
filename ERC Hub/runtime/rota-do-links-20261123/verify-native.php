<?php

declare(strict_types=1);

[$script, $mode, $release, $target, $adminConfig, $migration] = $argv;
require $release . '/src/RotaDaysOwedLinkRepository.php';

$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

if ($mode === 'installed') {
    require $target . '/src/Database.php';
    $config = require (getenv('ERC_HUB_CONFIG') ?: $target . '/config/config.php');
    $db = (new ERCHub\Database($config['database']))->pdo();
    $db->query('SELECT entry_id, linked_entry_id FROM rota_days_owed_links LIMIT 0');
    $db->query('EXPLAIN INSERT INTO rota_days_owed_links (entry_id, linked_entry_id) SELECT 0, 0 WHERE 1 = 0');
    $db->query('EXPLAIN DELETE FROM rota_days_owed_links WHERE 1 = 0');
    $cascades = $db->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'rota_days_owed_links'
          AND REFERENCED_TABLE_NAME = 'rota_entries' AND DELETE_RULE = 'CASCADE'")->fetchColumn();
    $check((int) $cascades === 2, 'Both DO link endpoints must cascade on deletion.');
    echo "Installed DO link schema and web-account permissions verified.\n";
    exit;
}

$check($mode === 'sandbox', 'Unknown verification mode.');
$config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfig)), true, 32, JSON_THROW_ON_ERROR);
$connection = [];
foreach (explode(';', $config['databaseConnectionString']) as $part) {
    if (!str_contains($part, '=')) continue;
    [$key, $value] = array_map('trim', explode('=', $part, 2));
    $connection[strtoupper($key)] = $value;
}
$dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $connection['SERVER'], $connection['PORT'] ?? '3306', $connection['DATABASE']);
$db = new PDO($dsn, $connection['UID'], $connection['PWD'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$tables = [
    'rota_entries' => 'id BIGINT UNSIGNED PRIMARY KEY, staff_id BIGINT UNSIGNED, shift_date DATE, shift_type_id INT,
        display_code VARCHAR(12), shift_swap TINYINT NOT NULL DEFAULT 0',
    'rota_staff' => 'id BIGINT UNSIGNED PRIMARY KEY, active TINYINT DEFAULT 1, is_temporary TINYINT DEFAULT 0, display_order INT DEFAULT 1',
    'rota_staff_assignments' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, staff_id BIGINT UNSIGNED, display_name VARCHAR(100),
        starts_on DATE, ends_on DATE NULL, is_vacant TINYINT DEFAULT 0',
    'rota_shift_types' => 'id INT PRIMARY KEY, code VARCHAR(12), rota_effect VARCHAR(8)',
    'rota_audit_log' => 'action VARCHAR(50), staff_id BIGINT UNSIGNED, shift_date DATE, summary VARCHAR(500),
        actor_user_id BIGINT UNSIGNED, actor_username VARCHAR(50)',
    'rota_shift_swap_links' => 'entry_id BIGINT UNSIGNED PRIMARY KEY, linked_entry_id BIGINT UNSIGNED NOT NULL',
];
foreach ($tables as $table => $columns) {
    $db->exec("CREATE TEMPORARY TABLE $table ($columns) ENGINE=InnoDB");
}
$sql = preg_replace('/,\R\h+CONSTRAINT fk_rota_do_[^\r\n]+?(?=,\R|\R\))/', '', file_get_contents($migration));
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql));
foreach ([...array_keys($tables), 'rota_days_owed_links'] as $table) {
    $ddl = $db->query("SHOW CREATE TABLE $table")->fetch(PDO::FETCH_NUM)[1];
    $check(str_contains($ddl, 'CREATE TEMPORARY TABLE'), 'Refusing to write to a permanent table during verification.');
}

$db->exec('INSERT INTO rota_staff (id) VALUES (1), (2), (3)');
$db->exec("INSERT INTO rota_staff_assignments (staff_id, display_name, starts_on) VALUES
    (1, 'DO holder', '2020-01-01'), (2, 'Night worker', '2020-01-01'), (3, 'Second DO holder', '2020-01-01')");
$db->exec("INSERT INTO rota_shift_types VALUES (1, 'DO', 'none'), (2, 'N', 'night'), (3, 'L', 'leave')");
$db->exec("INSERT INTO rota_entries (id, staff_id, shift_type_id, display_code, shift_date) VALUES
    (10, 1, 1, 'DO', '2026-11-30'), (11, 2, 2, 'N', '2026-10-27'),
    (12, 3, 1, 'DO', '2026-12-03'), (13, 3, 3, 'L', '2026-12-04')");
$swaps = new ERCHub\RotaShiftSwapRepository($db);
$candidate = $swaps->options('2026-10-27');
$check(count($candidate) === 1 && (int) $candidate[0]['id'] === 11, 'The shared picker must return the working shift.');
$links = new ERCHub\RotaDaysOwedLinkRepository($db);
$actor = ['id' => 1, 'username' => 'fixture'];
$db->beginTransaction();
$links->save(10, 11, null, $actor);
$links->save(12, 11, null, $actor);
$db->commit();
$entries = [
    ['id' => 10, 'type_code' => 'DO', 'rota_effect' => 'none'],
    ['id' => 11, 'type_code' => 'N', 'rota_effect' => 'night'],
    ['id' => 12, 'type_code' => 'DO', 'rota_effect' => 'none'],
];
$details = $links->details($entries);
$check((int) $details[10]['do_link']['id'] === 11 && count($details[11]['linked_dos']) === 2, 'Both DOs must reference the same working shift.');
$db->beginTransaction();
try {
    $links->save(10, 13, 11, $actor);
    throw new RuntimeException('A Leave entry was accepted as a working shift.');
} catch (InvalidArgumentException $error) {
    $db->rollBack();
    $check(str_contains($error->getMessage(), 'working shift'), 'Native working-shift validation failed.');
}
$db->beginTransaction();
$links->unlinkMatching('re.id = ?', [11], $actor);
$db->commit();
$check($links->details($entries) === [] && (int) $db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn() === 8,
    'Removing the working shift must clear both DO links and audit every affected date.');
echo "Native MariaDB DO link, shared picker, backlinks, validation and cleanup passed in temporary tables.\n";
