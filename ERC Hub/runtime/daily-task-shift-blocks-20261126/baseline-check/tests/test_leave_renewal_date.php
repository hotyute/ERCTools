<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/NotificationRepository.php';
require_once dirname(__DIR__) . '/src/HoursTrackerRepository.php';
require_once dirname(__DIR__) . '/src/LeaveRepository.php';

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function checkRenewal(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function renderRenewal(array $leaveData): string {
    $user = ['id' => 1, 'position' => 'ERC'];
    ob_start();
    include dirname(__DIR__) . '/views/leave.php';
    return ob_get_clean();
}

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('DATE_FORMAT', static fn ($value, $format) => $value);
@$db->sqliteCreateFunction('FIELD', static function ($value, ...$choices): int {
    $position = array_search($value, $choices, true);
    return $position === false ? 0 : $position + 1;
});
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, initials TEXT, avatar_colour TEXT, position TEXT, active INTEGER);
    INSERT INTO users VALUES (1, 'first', 'First', '', '', 'ERC', 1), (2, 'second', 'Second', '', '', 'ERC', 1), (3, 'third', 'Third', '', '', 'ERC', 1);
    CREATE TABLE rota_staff (user_id INTEGER, active INTEGER);
    CREATE TABLE hub_leave_entitlements (user_id INTEGER, leave_year INTEGER, allowance_days REAL DEFAULT 28,
        adjustment_days REAL DEFAULT 0, used_days REAL DEFAULT 0, advance_used_days REAL DEFAULT 0, PRIMARY KEY (user_id, leave_year));
    CREATE TABLE hub_leave_requests (id INTEGER PRIMARY KEY, user_id INTEGER, leave_year INTEGER, start_date TEXT, end_date TEXT,
        requested_days REAL, next_year_days REAL DEFAULT 0, reason TEXT, status TEXT, supervisor_note TEXT, reviewed_by_user_id INTEGER,
        reviewed_at TEXT, condition_responded_at TEXT, created_at TEXT, updated_at TEXT);
    CREATE TABLE hub_leave_replenishment_schedules (user_id INTEGER PRIMARY KEY, allowance_days REAL, next_run_at TEXT,
        carry_over INTEGER, recurring_annually INTEGER, status TEXT, note TEXT);");
$year = (int) (new DateTimeImmutable('now', new DateTimeZone('Europe/London')))->format('Y');
$renewalYear = $year + 1;
$add = $db->prepare('INSERT INTO hub_leave_replenishment_schedules VALUES (?, 28, ?, 0, 1, ?, ?)');
$add->execute([1, $renewalYear . '-07-01 23:30:00', 'active', 'First account schedule']);
$add->execute([2, $renewalYear . '-01-05 09:00:00', 'active', 'Second account schedule']);
$repo = new ERCHub\LeaveRepository($db, new ERCHub\NotificationRepository($db), 'Europe/London');
$overview = $repo->overview(1, $year);
checkRenewal($overview['replenishment']['run_at'] === $renewalYear . '-07-02T00:30', 'Renewal dates must use the Hub timezone, not the UTC calendar date.');
checkRenewal($overview['balance']['allowance_days'] === 28.0, 'Showing the renewal date must not change the allowance.');
checkRenewal($repo->overview(2, $year)['replenishment']['run_at'] === $renewalYear . '-01-05T09:00', 'Renewal dates must belong to the requested account.');
$adminBalances = $repo->adminOverview($year)['balances'];
$firstAdminBalance = array_values(array_filter($adminBalances, static fn ($balance) => $balance['id'] === 1))[0];
checkRenewal($overview['replenishment'] === $firstAdminBalance['replenishment'], 'Personal and admin views must use the same scheduled renewal data.');
$html = renderRenewal($overview);
checkRenewal(str_contains($html, 'Annual allowance') && str_contains($html, 'Renews <time datetime="' . $renewalYear . '-07-02"'), 'The annual allowance stat must include a semantic renewal date.');
checkRenewal(str_contains($html, '>2 Jul ' . $renewalYear . '</time>'), 'The compact renewal date must render correctly.');
checkRenewal(!str_contains($html, 'Second account schedule'), 'The personal view must not show another account’s schedule.');

$unscheduled = $repo->overview(3, $year);
checkRenewal($unscheduled['replenishment'] === null, 'An account without a schedule must not be given an invented renewal date.');
checkRenewal(str_contains(renderRenewal($unscheduled), 'Renewal not scheduled'), 'The stat must explain when no renewal date has been set.');
foreach (['cancelled', 'completed'] as $status) {
    $db->prepare('UPDATE hub_leave_replenishment_schedules SET status = ? WHERE user_id = 1')->execute([$status]);
    checkRenewal($repo->overview(1, $year)['replenishment'] === null, 'Inactive schedules must not appear as forthcoming renewal dates.');
}

if (in_array('--render', $argv, true)) {
    echo in_array('--unscheduled', $argv, true) ? renderRenewal($unscheduled) : $html;
} else {
    echo "Leave renewal date, account scoping, shared admin data, timezone and empty-state checks passed.\n";
}
