<?php
putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';
$db = hub_db();
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $query = $db->prepare(
        "SELECT shift_date AS original_date, created_at AS cancelled_at, summary
         FROM rota_audit_log
         WHERE action = 'position_change_cancelled' AND LOWER(summary) LIKE ?
         ORDER BY created_at DESC, id DESC LIMIT 20"
    );
    $query->execute(['%jeff%']);
    echo json_encode($query->fetchAll(), JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $db->rollBack();
}