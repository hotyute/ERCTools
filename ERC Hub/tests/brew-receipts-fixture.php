<?php
declare(strict_types=1);

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_avatar_style(array $person): string { return 'background:#e5f5f1;color:#126e60'; }
function hub_initials(array $person): string { return 'M'; }
$brewTab = $brewTab ?? (($argv[1] ?? '') === 'ledger' ? 'ledger' : 'overview');
$user = ['id' => 1, 'username' => 'manager', 'display_name' => 'Manager', 'position' => 'ERC', 'active' => true];
$entry = ['id' => 10, 'occurred_at' => '2026-10-04T11:00:00Z', 'scenario' => 'tin_purchase', 'member_id' => null,
    'person_name' => '', 'description' => 'Coffee', 'vendor' => '', 'category' => 'Coffee', 'payment_method' => 'Cash',
    'receipt_reference' => '041', 'cash_delta' => -3, 'contribution_credit' => 0, 'expense_amount' => 3, 'notes' => '',
    'allocation_complete' => true, 'allocated_amount' => 0, 'status' => 'active', 'void_reason' => '', 'source_key' => null,
    'items' => [['item_name' => 'Coffee', 'quantity' => 2, 'unit_amount' => 1.5, 'line_total' => 3]], 'editor_name' => 'Manager'];
$brewFundData = ['can_manage' => true, 'can_edit_counts' => true, 'can_assign_manager' => false, 'can_verify_counts' => false,
    'manager' => $user, 'assignment_users' => [$user], 'members' => [['id' => 1, 'display_name' => 'Manager', 'active' => true, 'monthly_due' => 3]],
    'entries' => [$entry], 'checks' => [], 'latest_check' => null, 'tracker' => [], 'audit' => [], 'revision' => 0,
    'stats' => ['last_check_variance' => null], 'activity_period' => '2026-10', 'activity_label' => 'October 2026',
    'activity_short_label' => 'Oct 2026', 'previous_activity_period' => '2026-09', 'next_activity_period' => '2026-11',
    'activity_is_current' => true, 'activity_entry_count' => 1, 'activity_check_count' => 0, 'period_start' => '2026-08',
    'previous_period' => '2026-02', 'next_period' => '2027-02', 'periods' => [], 'denominations' => ['1' => 1],
    'categories' => ['Coffee'], 'payment_methods' => ['Cash', 'Receipt'], 'next_receipt_reference' => '043'];
for ($index = 0; $index < 6; $index++) {
    $month = (new DateTimeImmutable('2026-08-01'))->modify('+' . $index . ' months');
    $brewFundData['periods'][] = ['value' => $month->format('Y-m'), 'date' => $month->format('Y-m-d'), 'label' => $month->format('M'), 'year' => $month->format('Y')];
}
include dirname(__DIR__) . '/views/brew-fund.php';
