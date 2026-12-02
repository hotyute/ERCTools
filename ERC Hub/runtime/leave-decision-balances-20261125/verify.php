<?php
putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';
$db = hub_db();
$leave = hub_leave();
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $requests = (new ReflectionMethod($leave, 'allRequests'))->invoke($leave, 150);
    $found = ['approved' => 0, 'cancelled' => 0];
    foreach ($requests as $request) {
        if (isset($found[$request['status']]) && $request['decision_balances'] !== []) {
            ++$found[$request['status']];
        }
    }
    if (min($found) === 0) {
        throw new RuntimeException('Expected at least one recorded approval and cancellation.');
    }
    printf("Live review loaded archived balance snapshots for %d approvals and %d cancellations.\n", $found['approved'], $found['cancelled']);
} finally {
    $db->rollBack();
}