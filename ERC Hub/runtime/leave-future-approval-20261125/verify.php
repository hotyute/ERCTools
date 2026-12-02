<?php

declare(strict_types=1);

putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';

$db = hub_db();
$leave = hub_leave();
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $accountId = 6;
    $current = $leave->balanceHistory($accountId, 2026);
    $future = $leave->balanceHistory($accountId, 2027);
    if ($current['year'] !== 2026 || $future['year'] !== 2027 || !array_key_exists('balance', $future)) {
        throw new RuntimeException('Year-specific history or balance is missing.');
    }

    $records = $db->prepare("SELECT id, status FROM hub_leave_requests WHERE user_id = ? AND id IN (18, 20)");
    $records->execute([$accountId]);
    $requestStatus = $records->fetchAll(PDO::FETCH_KEY_PAIR);
    $changes = $db->prepare("SELECT leave_request_id, SUM(restored_at IS NOT NULL) AS restored, COUNT(*) AS days
        FROM hub_leave_rota_changes WHERE leave_request_id IN (18, 20) AND staff_id = 207 GROUP BY leave_request_id");
    $changes->execute();
    $audit = static function (array $yearView): array {
        $entries = array_filter($yearView['history'], static fn (array $entry): bool => in_array($entry['leave_request_id'], [18, 20], true));
        return array_values(array_map(static fn (array $entry): array => [
            'request' => $entry['leave_request_id'],
            'action' => $entry['action'],
            'days' => $entry['amount_days'],
        ], $entries));
    };
    echo json_encode([
        '2026_audit_for_requests' => $audit($current),
        '2027_audit_for_requests' => $audit($future),
        '2027_remaining_days' => $future['balance']['remaining_days'] ?? null,
        'request_status' => $requestStatus,
        'rota_links' => $changes->fetchAll(),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $db->rollBack();
}
