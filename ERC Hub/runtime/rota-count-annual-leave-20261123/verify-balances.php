<?php
declare(strict_types=1);

require '/var/www/erc/src/Database.php';
$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();
$fields = ['allowance_days', 'adjustment_days', 'used_days'];
$rows = [];
foreach ($db->query('SELECT user_id, leave_year, allowance_days, adjustment_days, used_days FROM hub_leave_entitlements') as $row) {
    $rows[$row['user_id'] . ':' . $row['leave_year']] = array_map(static fn ($field) => (float) $row[$field], $fields);
}
$backup = fopen($argv[1], 'rb');
if (!$backup) throw new RuntimeException('Unable to open the release backup.');
$prefix = 'INSERT INTO ' . chr(96) . 'hub_leave_entitlements' . chr(96) . ' VALUES';
$verified = 0; $readingEntitlements = false;
while (($line = fgets($backup)) !== false) {
    if (str_starts_with($line, $prefix)) $readingEntitlements = true;
    if (!$readingEntitlements) continue;
    if (str_ends_with(rtrim($line), ';')) $readingEntitlements = false;
    preg_match_all('/\((\d+),(\d+),(-?\d+\.\d+),(-?\d+\.\d+),(-?\d+\.\d+),/', $line, $matches, PREG_SET_ORDER);
    foreach ($matches as [, $user, $year, $allowance, $adjustment, $used]) {
        if (($rows[$user . ':' . $year] ?? null) !== [(float) $allowance, (float) $adjustment, (float) $used]) {
            throw new RuntimeException('An entitlement changed since the release backup.');
        }
        $verified++;
    }
}
fclose($backup);
if (!$verified) throw new RuntimeException('No existing entitlements were found in the backup.');
printf("Verified %d existing annual leave balances against their pre-release values.\n", $verified);