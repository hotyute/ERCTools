<?php

declare(strict_types=1);

[$script, $mode, $release, $target, $adminConfig, $migration] = $argv;
require $release . '/src/RotaShiftSwapRepository.php';

$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};

if ($mode === 'installed') {
    require $target . '/src/Database.php';
    $config = require (getenv('ERC_HUB_CONFIG') ?: $target . '/config/config.php');
    $db = (new ERCHub\Database($config['database']))->pdo();
    $links = new ERCHub\RotaShiftSwapRepository($db);
    $links->options(gmdate('Y-m-d'));
    $db->query('EXPLAIN INSERT INTO rota_shift_swap_links (entry_id, linked_entry_id) SELECT 0, 0 WHERE 1 = 0');
    $db->query('EXPLAIN DELETE FROM rota_shift_swap_links WHERE 1 = 0');
    $cascades = $db->query(
        "SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'rota_shift_swap_links'
             AND REFERENCED_TABLE_NAME = 'rota_entries' AND DELETE_RULE = 'CASCADE'"
    )->fetchColumn();
    $check((int) $cascades === 2, 'Installed swap links need both cascading foreign keys.');
    echo "Installed swap schema, web account access and shift query passed.\n";
    exit;
}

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
$sandboxTables = [
    'rota_entries' => 'id BIGINT UNSIGNED PRIMARY KEY, staff_id BIGINT UNSIGNED, shift_date DATE, shift_type_id INT,
        display_code VARCHAR(12), shift_swap TINYINT NOT NULL DEFAULT 0, updated_by_user_id BIGINT UNSIGNED',
    'rota_staff' => 'id BIGINT UNSIGNED PRIMARY KEY, active TINYINT DEFAULT 1, is_temporary TINYINT DEFAULT 0, display_order INT DEFAULT 1',
    'rota_staff_assignments' => 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, staff_id BIGINT UNSIGNED, display_name VARCHAR(100),
        starts_on DATE, ends_on DATE NULL, is_vacant TINYINT DEFAULT 0',
    'rota_shift_types' => 'id INT PRIMARY KEY, rota_effect VARCHAR(8)',
    'rota_audit_log' => 'action VARCHAR(50), staff_id BIGINT UNSIGNED, shift_date DATE, summary VARCHAR(500),
        actor_user_id BIGINT UNSIGNED, actor_username VARCHAR(50)',
];
foreach ($sandboxTables as $name => $columns) {
    $db->exec("CREATE TEMPORARY TABLE $name ($columns) ENGINE=InnoDB");
}
$sql = preg_replace('/(?:,\R\h+CONSTRAINT fk_rota_swap_.*?)(?=,\R|\R\))/m', '', file_get_contents($migration));
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql));
foreach ([...array_keys($sandboxTables), 'rota_shift_swap_links'] as $name) {
    $definition = $db->query("SHOW CREATE TABLE $name")->fetch(PDO::FETCH_NUM);
    $check(str_contains($definition[1], 'CREATE TEMPORARY TABLE'), 'Refusing to write to a permanent table during verification.');
}
$db->exec('INSERT INTO rota_staff (id) VALUES (1), (2), (3)');
$db->exec("INSERT INTO rota_staff_assignments (staff_id, display_name, starts_on) VALUES
    (1, 'Day worker', '2020-01-01'), (2, 'Night worker', '2020-01-01'), (3, 'Other worker', '2020-01-01')");
$db->exec("INSERT INTO rota_shift_types VALUES (1, 'day'), (2, 'night'), (3, 'leave')");
$db->exec("INSERT INTO rota_entries (id, staff_id, shift_type_id, display_code, shift_date, shift_swap) VALUES
    (10, 1, 1, 'D/SS', '2026-11-30', 1), (11, 2, 2, 'N', '2026-12-03', 0),
    (12, 3, 3, 'L', '2026-12-03', 0), (13, 3, 1, 'D/SS', '2026-12-04', 1)");
$links = new ERCHub\RotaShiftSwapRepository($db);
$actor = ['id' => 1, 'username' => 'fixture'];
$options = $links->options('2026-12-03');
$check(array_map('intval', array_column($options, 'id')) === [11], 'The native candidate listing included a non-working shift.');
$db->beginTransaction();
$db->query('SELECT id FROM rota_entries WHERE id = 10 FOR UPDATE')->fetchColumn();
$links->save(10, 11, null, $actor);
$db->commit();
$saved = $links->links([10, 11]);
$check((int) $saved[10]['id'] === 11 && (int) $saved[11]['id'] === 10, 'Both directions must be saved.');
$check((int) $db->query('SELECT COUNT(*) FROM rota_audit_log')->fetchColumn() === 2, 'Both dates need an audit entry.');
$db->beginTransaction();
$db->query('SELECT id FROM rota_entries WHERE id = 13 FOR UPDATE')->fetchColumn();
try {
    $links->save(13, 11, null, $actor);
    throw new RuntimeException('A second link to an already paired shift was accepted.');
} catch (InvalidArgumentException $error) {
    $db->rollBack();
    $check(str_contains($error->getMessage(), 'already linked'), 'The duplicate-link check failed.');
}
$db->beginTransaction();
$db->query('SELECT id FROM rota_entries WHERE id = 11 FOR UPDATE')->fetchColumn();
$links->save(11, null, 10, $actor);
$db->commit();
$check($links->links([10, 11]) === [], 'Unlinking the second shift must clear both directions.');
echo "Native MariaDB swap candidate, pair, conflict, audit and unlink checks passed against isolated temporary tables.\n";
