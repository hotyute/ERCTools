<?php
putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';
$db = hub_db();
$db->exec('SET TRANSACTION READ ONLY');
$db->beginTransaction();
try {
    $accounts = $db->prepare("SELECT id, display_name, position FROM users
        WHERE LOWER(TRIM(display_name)) = 'mick' OR LOWER(TRIM(display_name)) LIKE 'mick %' OR LOWER(username) = 'mick'
        ORDER BY active DESC, id");
    $accounts->execute();
    $people = $accounts->fetchAll();
    if (count($people) !== 1) {
        echo json_encode(['matches' => $people], JSON_THROW_ON_ERROR), PHP_EOL;
        exit;
    }
    $id = (int) $people[0]['id'];
    $manager = $db->query("SELECT id, position FROM users WHERE active = 1 AND position = 'Administrator' ORDER BY id LIMIT 1")->fetch();
    $overview = hub_hours_tracker()->overview($manager);
    $related = static fn (array $row): bool => $row['creditor_user_id'] === $id || $row['debtor_user_id'] === $id;
    $narrow = static fn (array $row): array => array_intersect_key($row, array_flip([
        'id', 'entry_type', 'minutes', 'occurred_on', 'awaiting_reply', 'is_reversed', 'creditor_user_id', 'debtor_user_id',
    ]));
    $do = $db->prepare("SELECT h.id, h.occurred_on, h.minutes, h.status,
        re.display_code, re.pending_confirmation, linked.shift_date AS linked_shift_date
        FROM hub_leave_hours_entries h
        LEFT JOIN hub_rota_hours_deductions d ON d.hours_entry_id = h.id AND d.entry_type = 'rota_do'
        LEFT JOIN rota_entries re ON re.staff_id = d.staff_id AND re.shift_date = d.shift_date
        LEFT JOIN rota_days_owed_links dol ON dol.entry_id = re.id
        LEFT JOIN rota_entries linked ON linked.id = dol.linked_entry_id
        WHERE h.creditor_user_id = ? AND h.debtor_user_id IS NULL AND h.entry_type = 'rota_do'
        ORDER BY h.occurred_on DESC, h.id DESC LIMIT 8");
    $do->execute([$id]);
    echo json_encode([
        'account_id' => $id,
        'today' => $overview['today'],
        'current' => array_values(array_map($narrow, array_filter($overview['all_balances'], $related))),
        'scheduled' => array_values(array_map($narrow, array_filter($overview['all_scheduled_entries'], $related))),
        'recent_company_do' => $do->fetchAll(),
    ], JSON_THROW_ON_ERROR), PHP_EOL;
} finally {
    $db->rollBack();
}