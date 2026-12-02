<?php
declare(strict_types=1);

require '/var/www/erc/src/Database.php';
$config = require '/etc/erc-hub/config.php';
$db = (new ERCHub\Database($config['database']))->pdo();
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
$select = static function (string $sql, array $values = []) use ($db): array {
    $query = $db->prepare($sql);
    $query->execute($values);
    return $query->fetchAll();
};
$people = $select(
    "SELECT id, display_name, username, active FROM users
     WHERE LOWER(display_name) IN ('nick brookes','nicholas brookes','nick','nicholas')
        OR LOWER(username) IN ('nick','nickbrookes','nick.brookes','nbrookes')
        OR LOWER(display_name) REGEXP '(^|[[:space:]])(nick|nichol|brook)' OR LOWER(username) REGEXP '^(nick|nichol|nbrook)' ORDER BY id"
);
if (!$people) {
    echo json_encode(['accounts' => []], JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}
$report = [];
foreach ($people as $person) {
    $id = (int) $person['id'];
    $dates = ['2027-04-01', '2027-05-31'];
    $rows = $select(
        'SELECT r.id, r.leave_year, r.start_date, r.end_date, r.requested_days, r.status,
                reviewer.display_name AS reviewer, r.reviewed_at, r.created_at, r.updated_at
         FROM hub_leave_requests r LEFT JOIN users reviewer ON reviewer.id = r.reviewed_by_user_id
         WHERE r.user_id = ? AND r.start_date <= ? AND r.end_date >= ? ORDER BY r.start_date, r.id',
        [$id, ...array_reverse($dates)]
    );
    $requestIds = array_column($rows, 'id');
    $links = [];
    $periods = [];
    if ($requestIds) {
        $params = implode(',', array_fill(0, count($requestIds), '?'));
        $periods = $select("SELECT request_id, start_date, end_date FROM hub_leave_request_periods
             WHERE request_id IN ($params) ORDER BY request_id, sort_order", $requestIds);
        $links = $select("SELECT c.leave_request_id, c.staff_id, COUNT(*) AS rota_days,
             MIN(c.leave_date) AS first_day, MAX(c.leave_date) AS last_day,
             SUM(c.restored_at IS NOT NULL) AS restored_days, MAX(c.restored_at) AS last_restore,
             SUM(s.rota_effect = 'leave') AS current_leave_days
             FROM hub_leave_rota_changes c
             LEFT JOIN rota_entries e ON e.staff_id = c.staff_id AND e.shift_date = c.leave_date
             LEFT JOIN rota_shift_types s ON s.id = e.shift_type_id
             WHERE c.leave_request_id IN ($params)
             GROUP BY c.leave_request_id, c.staff_id ORDER BY c.leave_request_id", $requestIds);
    }
    $roster = $select(
        "SELECT e.shift_date, e.staff_id, e.display_code,
                CASE WHEN e.note REGEXP '^Approved leave #[0-9]+$' THEN e.note END AS request_marker,
                mark.counted, mark.charged_user_id IS NOT NULL AS manually_charged
         FROM rota_entries e JOIN rota_shift_types t ON t.id = e.shift_type_id AND t.rota_effect = 'leave'
         LEFT JOIN hub_rota_annual_leave mark ON mark.staff_id = e.staff_id AND mark.shift_date = e.shift_date
         WHERE e.shift_date BETWEEN ? AND ? AND EXISTS (
             SELECT 1 FROM rota_staff_assignments a WHERE a.staff_id = e.staff_id AND a.user_id = ?
               AND a.is_vacant = 0 AND a.starts_on <= e.shift_date AND (a.ends_on IS NULL OR a.ends_on >= e.shift_date)
         ) ORDER BY e.shift_date LIMIT 32", [...$dates, $id]
    );
    $balances = $select(
        'SELECT leave_year, allowance_days, adjustment_days, used_days, allowance_days + adjustment_days - used_days AS remaining_days
         FROM hub_leave_entitlements WHERE user_id = ? AND leave_year BETWEEN 2025 AND 2028 ORDER BY leave_year', [$id]
    );
    $audit = $select(
        'SELECT a.leave_year, a.action, a.amount_days, a.balance_before, a.balance_after,
                a.leave_request_id, actor.display_name AS actor, a.created_at
         FROM hub_leave_balance_audit a LEFT JOIN users actor ON actor.id = a.actor_user_id
         WHERE a.user_id = ? AND a.leave_year BETWEEN 2026 AND 2028 ORDER BY a.created_at DESC, a.id DESC LIMIT 35', [$id]
    );
    $schedule = $select(
        'SELECT allowance_days, next_run_at, carry_over, recurring_annually, status, last_run_at, last_run_leave_year
         FROM hub_leave_replenishment_schedules WHERE user_id = ?', [$id]
    );
    $report[] = ['account' => $person, 'requests' => $rows, 'periods' => $periods, 'rota_links' => $links,
        'leave_cells' => $roster, 'balances' => $balances, 'audit' => $audit, 'replenishment' => $schedule];
}
$db->commit();
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
