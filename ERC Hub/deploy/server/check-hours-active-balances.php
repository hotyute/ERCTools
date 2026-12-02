<?php

declare(strict_types=1);

if (PHP_OS_FAMILY !== 'Linux' || posix_geteuid() !== 0 || !in_array($argc, [3, 4], true)) {
    throw new RuntimeException('Run as root with source and private app config paths.');
}
[$script, $source, $configPath] = $argv;
foreach ([$source . '/src/HoursTrackerRepository.php', $configPath] as $path) {
    if (!is_file($path) || is_link($path)) throw new RuntimeException('Unsafe verification input.');
}
$config = require $configPath;
$credentials = $config['database'];
$db = new PDO($credentials['dsn'], $credentials['username'], $credentials['password'], [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
require $source . '/src/NotificationRepository.php';
require $source . '/src/HoursTrackerRepository.php';

// All checks run inside a read-only snapshot, with no account or ledger changes.
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $actor = $db->query("SELECT id, position FROM users WHERE active = 1 AND position = 'Administrator' ORDER BY id LIMIT 1")->fetch();
    if (!$actor) throw new RuntimeException('An active administrator is required for verification.');
    $activeIds = array_map('intval', $db->query('SELECT id FROM users WHERE active = 1')->fetchAll(PDO::FETCH_COLUMN));
    $repo = new ERCHub\HoursTrackerRepository($db, new ERCHub\NotificationRepository($db), $config['app']['timezone'] ?? 'Europe/London');
    $data = $repo->overview($actor);
    $invalid = 0;
    foreach (['all_balances', 'admin_balances', 'all_scheduled_entries'] as $key) {
        $hidden = array_filter($data[$key], static fn (array $row): bool =>
            ($row['creditor_user_id'] !== null && !in_array($row['creditor_user_id'], $activeIds, true))
            || ($row['debtor_user_id'] !== null && !in_array($row['debtor_user_id'], $activeIds, true)));
        $invalid += count($hidden);
        printf("%s: %d rows, %d involving inactive accounts.\n", $key, count($data[$key]), count($hidden));
    }
    if ($invalid && ($argv[3] ?? '') !== '--report') throw new RuntimeException('Inactive accounts appeared in Hours Tracker balance summaries.');
    echo "Read-only Hours Tracker database verification completed.\n";
} finally {
    $db->rollBack();
}
