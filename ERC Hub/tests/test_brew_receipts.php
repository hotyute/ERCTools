<?php
declare(strict_types=1);

require $argv[2] ?? dirname(__DIR__) . '/src/BrewFundRepository.php';
require $argv[3] ?? dirname(__DIR__) . '/src/NotificationRepository.php';

use ERCHub\BrewFundRepository;
use ERCHub\NotificationRepository;

// The optional MySQL configuration runs the same checks in temporary tables
// which shadow the live names for this connection only. No live records change.
$mysql = isset($argv[1]);
if ($mysql) {
    $config = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($argv[1])), true, 32, JSON_THROW_ON_ERROR);
    $parts = [];
    foreach (explode(';', $config['databaseConnectionString']) as $part) {
        if (str_contains($part, '=')) {
            [$key, $value] = array_map('trim', explode('=', $part, 2));
            $parts[strtoupper($key)] = $value;
        }
    }
    $db = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $parts['SERVER'], $parts['PORT'] ?? '3306', $parts['DATABASE']), $parts['UID'], $parts['PWD']);
} else {
    $db = new class ('sqlite::memory:') extends PDO {
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare(str_replace([' FOR UPDATE', 'UTC_TIMESTAMP()', 'INSERT IGNORE'], ['', 'CURRENT_TIMESTAMP', 'INSERT OR IGNORE'], $query), $options);
        }
    };
    @$db->sqliteCreateFunction('DATE_FORMAT', static fn ($date) => (new DateTimeImmutable($date))->format('Y-m-d\TH:i:s\Z'), 2);
    @$db->sqliteCreateFunction('CHAR_LENGTH', static fn ($value) => mb_strlen($value), 1);
    @$db->sqliteCreateFunction('CONCAT', static fn (...$values) => implode('', $values), -1);
    @$db->sqliteCreateFunction('REGEXP', static fn ($pattern, $value) => preg_match('/' . $pattern . '/uD', $value), 2);
    @$db->sqliteCreateFunction('REGEXP_REPLACE', static fn ($value, $pattern, $replacement) => preg_replace('/' . $pattern . '/u', $replacement, $value), 3);
}
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$create = $mysql ? 'CREATE TEMPORARY TABLE' : 'CREATE TABLE';
$id = $mysql ? 'BIGINT UNSIGNED PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$engine = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
foreach ([
    'users' => 'id INTEGER PRIMARY KEY, username VARCHAR(50), display_name VARCHAR(120), initials VARCHAR(10), avatar_colour VARCHAR(20), position VARCHAR(30), active INTEGER',
    'hub_brew_fund_settings' => 'id INTEGER PRIMARY KEY, manager_user_id INTEGER',
    'hub_brew_fund_members' => 'id INTEGER PRIMARY KEY, user_id INTEGER, display_name VARCHAR(120), monthly_due DECIMAL(10,2), start_period DATE, end_period DATE, active INTEGER, notes TEXT, source_key VARCHAR(100)',
    'hub_brew_fund_entries' => "id $id, occurred_at DATETIME, scenario VARCHAR(40), member_id INTEGER, person_name VARCHAR(120), description VARCHAR(500), vendor VARCHAR(160), category VARCHAR(80), payment_method VARCHAR(60), receipt_reference VARCHAR(80), cash_delta DECIMAL(10,2), contribution_credit DECIMAL(10,2), expense_amount DECIMAL(10,2), notes TEXT, allocation_complete INTEGER DEFAULT 0, status VARCHAR(20) DEFAULT 'active', source_key VARCHAR(100), void_reason VARCHAR(500), voided_by_user_id INTEGER, voided_at DATETIME, created_by_user_id INTEGER, updated_by_user_id INTEGER, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP",
    'hub_brew_fund_entry_items' => "id $id, entry_id INTEGER, item_name VARCHAR(255), quantity DECIMAL(10,2), unit_amount DECIMAL(10,2), line_total DECIMAL(10,2), sort_order INTEGER",
    'hub_brew_fund_contribution_periods' => "id $id, member_id INTEGER, period_start DATE, amount_due DECIMAL(10,2), baseline_paid DECIMAL(10,2), status_override VARCHAR(20), UNIQUE (member_id, period_start)",
    'hub_brew_fund_entry_allocations' => 'entry_id INTEGER, contribution_period_id INTEGER, amount DECIMAL(10,2)',
    'hub_brew_fund_audit' => "id $id, target_type VARCHAR(32), target_id INTEGER, action VARCHAR(40), details_json TEXT, actor_user_id INTEGER, actor_username VARCHAR(128)",
    'hub_brew_fund_receipts' => 'receipt_key VARCHAR(82)' . ($mysql ? '' : ' COLLATE NOCASE') . ' PRIMARY KEY, entry_id INTEGER, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP',
] as $table => $fields) $db->exec("$create $table ($fields)$engine");
$db->exec("INSERT INTO users VALUES (1, 'manager', 'Manager', 'M', '', 'ERC', 1), (2, 'reader', 'Reader', 'R', '', 'ERC', 1)");
$db->exec('INSERT INTO hub_brew_fund_settings VALUES (1, 1)');
$db->exec("INSERT INTO hub_brew_fund_members VALUES (1, 1, 'Manager', 3, NULL, NULL, 1, NULL, NULL)");
$seed = $db->prepare("INSERT INTO hub_brew_fund_entries (occurred_at, scenario, description, receipt_reference, cash_delta, contribution_credit, expense_amount, status) VALUES ('2020-01-01 12:00:00', 'tin_purchase', 'Historic receipt', ?, -3, 0, 3, ?)");
foreach ([['039', 'active'], ['040', 'void'], ['40', 'active'], ['# Vendor-1 ', 'active']] as [$reference, $status]) $seed->execute([$reference, $status]);
$old = $db->query('SELECT id, receipt_reference, status FROM hub_brew_fund_entries ORDER BY id')->fetchAll();
$schema = file_get_contents($argv[4] ?? dirname(__DIR__) . '/database/schema.sql');
preg_match('/INSERT IGNORE INTO hub_brew_fund_receipts \(receipt_key, entry_id\).*?GROUP BY receipt_key;/s', $schema, $migration);
if (!$mysql) $migration[0] = str_replace(['INSERT IGNORE', "TRIM(LEADING '0' FROM reference)"], ['INSERT OR IGNORE', "LTRIM(reference, '0')"], $migration[0]);
$db->exec($migration[0]);
$db->exec($migration[0]);
$check = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$check((int) $db->query('SELECT COUNT(*) FROM hub_brew_fund_receipts')->fetchColumn() === 3, 'The idempotent migration must reserve duplicates only once.');
$check($db->query('SELECT id, receipt_reference, status FROM hub_brew_fund_entries ORDER BY id')->fetchAll() === $old, 'The migration must not alter historic receipt references.');
$repo = new BrewFundRepository($db, new NotificationRepository($db));
$actor = ['id' => 1, 'username' => 'manager', 'position' => 'ERC'];
$purchase = ['scenario' => 'tin_purchase', 'occurred_at' => '2026-10-04T12:00', 'amount' => 3,
    'items' => [['item_name' => 'Coffee', 'quantity' => 2, 'unit_amount' => 1.5]], 'allocate' => false];
$rejected = static function (callable $operation, string $expected) use ($check): void {
    try { $operation(); } catch (InvalidArgumentException $error) {
        $check(str_contains($error->getMessage(), $expected), 'The rejection must explain the problem: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('An invalid receipt operation was accepted.');
};
$rejected(fn () => $repo->receiptNumberOptions(['id' => 2, 'position' => 'ERC']), 'currently assigned');
$rejected(fn () => $repo->receiptNumberOptions(['id' => 1, 'position' => 'Observer']), 'currently assigned');
$check($repo->receiptNumberOptions($actor)['next_receipt_reference'] === '041', 'Automatic numbering must continue above all historic receipts, including voided ones.');
foreach (['40', '00040', '# 040', 'vendor-1'] as $reference) {
    $check(!$repo->receiptNumberOptions($actor, $reference)['available'], 'Canonical duplicate variants must be unavailable.');
    $rejected(fn () => $repo->saveEntry(null, $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => $reference], $actor), 'already exists');
}
$check(!$db->inTransaction(), 'Failed duplicate saves must roll back their transaction.');
$check((int) $db->query('SELECT COUNT(*) FROM hub_brew_fund_entries')->fetchColumn() === 4, 'Duplicate rejection must not add an entry.');
$first = $repo->saveEntry(null, $purchase + ['receipt_mode' => 'automatic', 'receipt_reference' => 'stale browser number'], $actor);
$second = $repo->saveEntry(null, $purchase, $actor);
$check($first['receipt_reference'] === '041' && $second['receipt_reference'] === '042', 'Two saves must claim distinct sequential numbers instead of trusting a browser preview.');
$check($first['cash_delta'] === -3.0 && $first['expense_amount'] === 3.0 && count($first['items']) === 1, 'Numbering must not change item or financial effects.');
$check($repo->receiptNumberOptions($actor, '41', $first['id'])['available'], 'An entry may keep its own receipt.');
$kept = $repo->saveEntry($first['id'], $purchase + ['receipt_mode' => 'keep', 'description' => 'Updated description'], $actor);
$check($kept['receipt_reference'] === '041', 'Editing must not allocate a different receipt by default.');
$keptLegacy = $repo->saveEntry(3, $purchase + ['receipt_mode' => 'keep'], $actor);
$check($keptLegacy['receipt_reference'] === '40', 'An old duplicate may be corrected without forcing a historic renumber.');
$db->prepare('INSERT INTO hub_brew_fund_entry_allocations (entry_id, contribution_period_id, amount) VALUES (?, 1, 1)')->execute([$first['id']]);
$beforeFailure = $db->query('SELECT * FROM hub_brew_fund_entries WHERE id = ' . $first['id'])->fetch();
$auditCount = (int) $db->query('SELECT COUNT(*) FROM hub_brew_fund_audit')->fetchColumn();
$rejected(fn () => $repo->saveEntry($first['id'], $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => '42'], $actor), 'already exists');
$check($db->query('SELECT * FROM hub_brew_fund_entries WHERE id = ' . $first['id'])->fetch() === $beforeFailure, 'A failed correction must leave the original record intact.');
$check((int) $db->query('SELECT COUNT(*) FROM hub_brew_fund_entry_items WHERE entry_id = ' . $first['id'])->fetchColumn() === 1, 'A failed correction must keep the original item lines.');
$check((int) $db->query('SELECT COUNT(*) FROM hub_brew_fund_entry_allocations WHERE entry_id = ' . $first['id'])->fetchColumn() === 1, 'A failed correction must keep the original allocations.');
$check((int) $db->query('SELECT COUNT(*) FROM hub_brew_fund_audit')->fetchColumn() === $auditCount, 'A rejected correction must not create an audit change.');
$changed = $repo->saveEntry($first['id'], $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => '# 050'], $actor);
$check($changed['receipt_reference'] === '050', 'A manually entered # prefix must be normalised.');
$check(!$repo->receiptNumberOptions($actor, '041')['available'], 'Correcting a number must not release its old receipt for reuse.');
$repo->voidEntry($second['id'], 'Test void', $actor);
$check(!$repo->receiptNumberOptions($actor, '042')['available'], 'Voiding must not release a receipt for reuse.');
$check($repo->receiptNumberOptions($actor)['next_receipt_reference'] === '051', 'Manual higher numbers must advance the automatic sequence.');
$cash = $repo->saveEntry(null, ['scenario' => 'cash_contribution', 'member_id' => 1, 'occurred_at' => '2026-10-04T12:00', 'amount' => 3, 'allocate' => false, 'receipt_mode' => 'automatic'], $actor);
$check($cash['receipt_reference'] === null && $repo->receiptNumberOptions($actor)['next_receipt_reference'] === '051', 'Cash-only entries must not consume receipt numbers.');
$rejected(fn () => $repo->saveEntry(null, $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => ''], $actor), 'Enter a receipt number');
$rejected(fn () => $repo->saveEntry(null, $purchase + ['receipt_mode' => 'keep'], $actor), 'Choose automatic');
$text = $repo->saveEntry(null, $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => 'SHOP-51'], $actor);
$rejected(fn () => $repo->saveEntry(null, $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => 'shop-51'], $actor), 'already exists');
try {
    $db->prepare('INSERT INTO hub_brew_fund_receipts (receipt_key, entry_id) VALUES (?, ?)')->execute(['n:50', $cash['id']]);
    throw new RuntimeException('The database accepted a duplicate receipt claim.');
} catch (PDOException) { }
$long = '999999999999999999999';
$repo->saveEntry(null, $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => $long], $actor);
$check($repo->receiptNumberOptions($actor)['next_receipt_reference'] === '1000000000000000000000', 'Large receipt numbers must not lose integer precision.');
$rejected(fn () => $repo->saveEntry(null, $purchase + ['receipt_mode' => 'manual', 'receipt_reference' => str_repeat('9', 81)], $actor), '80');
$check(!$db->inTransaction(), 'The test must finish without an open transaction.');
$observerView=['id'=>2,'username'=>'reader','position'=>'Observer','observer_modules'=>['brew_fund']];
$observerWrite=$observerView+['observer_write_modules'=>['brew_fund']];
$check(!$repo->canManage($observerView) && !$repo->canEditCounts($observerView),'View-only Observer gained Brew Fund editing.');
$check($repo->canManage($observerWrite) && $repo->canEditCounts($observerWrite) && !$repo->canAssignManager($observerWrite),'Brew Fund Write was not limited to ledger/count operations.');
$observerEntry=$repo->saveEntry(null,['scenario'=>'cash_contribution','member_id'=>1,'occurred_at'=>'2026-10-04T12:00','amount'=>1,'allocate'=>false],$observerWrite);
$observerAudit=$db->prepare("SELECT actor_user_id FROM hub_brew_fund_audit WHERE target_type='entry' AND target_id=? ORDER BY id DESC LIMIT 1");
$observerAudit->execute([$observerEntry['id']]);
$check((int)$observerAudit->fetchColumn()===2,'An explicitly granted Observer cannot record an audited Brew Fund entry.');

$mixed = ['scenario' => 'mixed_contribution', 'occurred_at' => '2026-10-04T12:00', 'member_id' => 1,
    'cash_amount' => '-5.32', 'items' => [['item_name' => 'Supplies', 'quantity' => 1, 'unit_amount' => 12.45]],
    'allocate' => true, 'allocation_start_period' => '2026-10'];
$split = $repo->saveEntry(null, $mixed, $actor);
$check($split['cash_delta'] === -5.32 && $split['contribution_credit'] === 7.13 && $split['expense_amount'] === 12.45
    && $split['allocated_amount'] === 7.13 && $split['allocation_complete'] && $split['receipt_reference'] !== null,
    'A mixed purchase must deduct tin cash, record the whole receipt and allocate only the personal share.');
$corrected = $repo->saveEntry($split['id'], array_replace($mixed, ['cash_amount' => -6.83]), $actor);
$check($corrected['cash_delta'] === -6.83 && $corrected['contribution_credit'] === 5.62 && $corrected['allocated_amount'] === 5.62
    && $corrected['receipt_reference'] === $split['receipt_reference'], 'Correcting tin cash must replace the allocation and keep the receipt.');
$fullyFunded = $repo->saveEntry(null, array_replace($mixed, ['member_id' => null, 'cash_amount' => -12.45]), $actor);
$check($fullyFunded['expense_amount'] === 12.45 && $fullyFunded['contribution_credit'] === 0.0 && $fullyFunded['allocated_amount'] === 0.0,
    'A receipt paid wholly from the tin must record spending and zero contribution.');
$extraCash = $repo->saveEntry(null, array_replace($mixed, ['cash_amount' => 2.0, 'allocate' => false]), $actor);
$check($extraCash['cash_delta'] === 2.0 && $extraCash['contribution_credit'] === 14.45, 'Positive cash must still add to the receipt contribution.');
$rejected(fn () => $repo->saveEntry(null, array_replace($mixed, ['cash_amount' => -12.46]), $actor), 'cannot exceed the receipt total');
echo 'Brew Fund receipt numbering, duplicate prevention, audit, precision and split cash contributions passed (' . ($mysql ? 'MariaDB temporary tables' : 'SQLite') . ").\n";
