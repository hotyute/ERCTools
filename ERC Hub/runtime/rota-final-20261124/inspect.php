<?php
declare(strict_types=1);

require '/var/www/erc/src/Database.php';

$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();

$months = $db->query(
    "SELECT m.month_start, m.status, m.published_at, m.updated_at,
            (SELECT COUNT(*) FROM rota_entries e
             WHERE e.shift_date >= m.month_start AND e.shift_date < m.month_start + INTERVAL 1 MONTH) AS shift_count
     FROM rota_months m WHERE m.month_start BETWEEN '2026-08-01' AND '2027-03-01'
     ORDER BY m.month_start"
)->fetchAll();
$publicationEvents = $db->query(
    "SELECT shift_date, action, created_at FROM rota_audit_log
     WHERE action IN ('month_published', 'month_draft')
     ORDER BY id DESC LIMIT 6"
)->fetchAll();
echo json_encode(['months' => $months, 'publication_events' => $publicationEvents], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;