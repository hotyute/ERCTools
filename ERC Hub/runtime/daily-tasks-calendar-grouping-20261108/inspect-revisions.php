<?php
require '/var/www/erc/src/Database.php';
$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();
$query = $db->prepare('SELECT r.id, r.shift_type_id, r.starts_on, r.ends_on, r.created_at, r.version, r.schedule_json,
    CHAR_LENGTH(r.instructions) AS instructions_length,
    (SELECT COUNT(*) FROM hub_daily_tasks t WHERE t.rule_id = r.id) AS occurrences
    FROM hub_daily_task_rules r WHERE r.title = ? AND r.cancelled_at IS NULL ORDER BY r.id');
$query->execute(['Windows Updates']);
echo json_encode($query->fetchAll(), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;