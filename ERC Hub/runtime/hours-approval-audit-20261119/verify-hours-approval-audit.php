<?php
declare(strict_types=1);

[$script, $root, $configPath, $adminConfigPath, $mode] = $argv;
foreach (['Database', 'NotificationRepository', 'HoursTrackerRepository'] as $class) {
    require_once $root . '/src/' . $class . '.php';
}
$config = require $configPath;
$timezone = (string) ($config['app']['timezone'] ?? 'Europe/London');
[$schema, $backfill] = explode(';', file_get_contents($root . '/database/migrations/20261119-hours-approval-audit.sql'), 3);
$check = static function (bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
};

if ($mode === 'installed') {
    $db = (new ERCHub\Database($config['database']))->pdo();
    // Catch decisions recorded by the previous code between migration and reload.
    $db->exec($backfill);
    $actor = $db->query("SELECT id, position FROM users WHERE position = 'Administrator' AND active = 1 ORDER BY id LIMIT 1")->fetch();
    $check($actor !== false, 'No active Administrator was available for the installed read check.');
    $repo = new ERCHub\HoursTrackerRepository($db, new ERCHub\NotificationRepository($db), $timezone);
    $count = (int) $db->query('SELECT COUNT(*) FROM hub_leave_hours_approval_log')->fetchColumn();
    $history = $repo->approvalAudit($actor);
    $check(count($history['entries']) === min(25, $count) && $count >= 5, 'The installed audit could not read the restored decisions.');
    echo "The installed approval audit returned $count recorded decisions.\n";
    return;
}

$admin = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($adminConfigPath)), true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', $admin['databaseConnectionString']) as $item) {
    if (str_contains($item, '=')) {
        [$key, $value] = array_map('trim', explode('=', $item, 2));
        $parts[strtoupper($key)] = $value;
    }
}
$db = (new ERCHub\Database(array_replace($config['database'], ['username' => $parts['UID'], 'password' => $parts['PWD']])))->pdo();
$db->exec("CREATE TEMPORARY TABLE users (id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(128), display_name VARCHAR(255),
    position VARCHAR(40), active TINYINT NOT NULL)");
$db->exec("INSERT INTO users VALUES (1,'admin','Fixture Admin','Administrator',1),(2,'worker','Fixture Staff','ERC',1)");
$db->exec("CREATE TEMPORARY TABLE hub_leave_hours_entries (
    id BIGINT UNSIGNED PRIMARY KEY, creditor_user_id BIGINT UNSIGNED NOT NULL, debtor_user_id BIGINT UNSIGNED NULL,
    entry_type VARCHAR(16), minutes INT, occurred_on DATE, note VARCHAR(1000), status VARCHAR(16), submitted_by_user_id BIGINT UNSIGNED,
    reviewed_by_user_id BIGINT UNSIGNED NULL, reviewed_at DATETIME NULL, review_note VARCHAR(1000), created_at TIMESTAMP NOT NULL
) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE hub_leave_hours_cancellations
    (hours_entry_id BIGINT UNSIGNED PRIMARY KEY, cancelled_by_user_id BIGINT UNSIGNED, cancelled_at TIMESTAMP) ENGINE=InnoDB");
$db->exec("CREATE TEMPORARY TABLE hub_notifications
    (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, user_id BIGINT UNSIGNED, type VARCHAR(40), title VARCHAR(180),
     message VARCHAR(1000), link_url VARCHAR(500), actor_user_id BIGINT UNSIGNED) ENGINE=InnoDB");
$db->exec("INSERT INTO hub_leave_hours_entries VALUES
    (1,2,NULL,'earned',30,'2020-11-03','Legacy approval','cancelled',2,1,'2020-11-04 10:00:00','Prior note','2020-11-03 08:00:00'),
    (2,2,NULL,'rota_extra',30,'2020-11-03','Automatic Rota','approved',1,1,'2020-11-03 08:00:00',NULL,'2020-11-03 08:00:00'),
    (3,2,NULL,'rota_extra',30,'2020-11-03','Old Rota review','withdrawn',2,1,'2020-11-04 10:00:00','Later removal message','2020-11-03 08:00:00'),
    (4,2,NULL,'repaid',30,'2020-10-03','Legacy decline','declined',2,1,'2020-11-04 10:00:00','Previous decline','2020-11-03 08:00:00'),
    (5,2,NULL,'earned',30,'2020-11-03','Pending review','pending',2,NULL,NULL,NULL,'2020-11-03 08:00:00')");
$schema = str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $schema);
$schema = preg_replace('/,\s*CONSTRAINT fk_hub_hours_approval_entry[^\r\n]+/', '', $schema);
$db->exec($schema);
$db->exec($backfill);
$db->exec($backfill);
$repo = new ERCHub\HoursTrackerRepository($db, new ERCHub\NotificationRepository($db), $timezone);
$adminActor = ['id' => 1, 'position' => 'Administrator'];
$history = array_column($repo->approvalAudit($adminActor)['entries'], null, 'id');
$check(array_keys($history) === [4,3,1] && $history[1]['decision'] === 'approved' && $history[1]['review_note'] === 'Prior note'
    && $history[3]['review_note'] === null && $history[4]['decision'] === 'declined', 'Legacy MariaDB approvals were misclassified or duplicated.');
$check(array_column($repo->approvalAudit($adminActor, 3)['entries'], 'id') === [1], 'MariaDB pagination missed its cursor.');
$repo->review(5, 'declined', 'Fixture note', $adminActor);
$latest = $repo->approvalAudit($adminActor)['entries'][0];
$check($latest['id'] === 5 && $latest['reviewer_name'] === 'Fixture Admin' && $latest['review_note'] === 'Fixture note'
    && $latest['decision'] === 'declined', 'The real MariaDB review path did not record its decision.');
echo "MariaDB preflight passed for migration, repeat backfill, cursor ordering and review.\n";
