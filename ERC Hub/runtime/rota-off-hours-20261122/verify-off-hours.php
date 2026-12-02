<?php

declare(strict_types=1);

[$script, $release, $target, $configPath] = $argv;
require $target . '/src/Database.php';
require $target . '/src/NotificationRepository.php';
require $release . '/src/HoursTrackerRepository.php';

$mode = ERCHub\HoursTrackerRepository::rotaHoursModes()['rota_off'];
if ($mode['codes'] !== ['OFF'] || $mode['deduct'] !== 'rota_off' || $mode['increase'] !== null) {
    throw new RuntimeException('OFF must expose a fixed Rota deduction.');
}

$config = require $configPath;
$db = (new ERCHub\Database($config['database']))->pdo();
$db->exec('START TRANSACTION READ ONLY');
try {
    $active = $db->query("SELECT COUNT(*) FROM rota_shift_types WHERE code = 'OFF' AND active = 1")->fetchColumn();
    if ((int) $active !== 1) throw new RuntimeException('The OFF shift type is unavailable.');
    $compatible = $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('hub_leave_hours_entries', 'hub_rota_hours_deductions')
          AND COLUMN_NAME = 'entry_type' AND DATA_TYPE = 'varchar' AND CHARACTER_MAXIMUM_LENGTH >= 8")->fetchColumn();
    if ((int) $compatible !== 2) throw new RuntimeException('The existing ledger cannot store OFF deductions.');
    $tracker = new ERCHub\HoursTrackerRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
    $tracker->reviewCount(['position' => 'Administrator']);
} finally {
    $db->exec('ROLLBACK');
}
echo "Live OFF shift, ledger schema and approvals query passed using read-only checks.\n";
