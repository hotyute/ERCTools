<?php

declare(strict_types=1);

use ERCHub\RotaStatsRepository;
use ERCHub\SickLeaveRepository;

require dirname(__DIR__) . '/src/SickLeaveRepository.php';
require dirname(__DIR__) . '/src/RotaStatsRepository.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec("
    CREATE TABLE users (id INTEGER PRIMARY KEY, display_name TEXT, username TEXT, active INTEGER);
    CREATE TABLE rota_staff_assignments (id INTEGER PRIMARY KEY, staff_id INTEGER, user_id INTEGER,
        is_vacant INTEGER, starts_on TEXT, ends_on TEXT);
    CREATE TABLE rota_shift_types (id INTEGER PRIMARY KEY, code TEXT, name TEXT, color TEXT, text_color TEXT, rota_effect TEXT, active INTEGER DEFAULT 1);
    CREATE TABLE rota_entries (staff_id INTEGER, shift_date TEXT, shift_type_id INTEGER, extra_duty INTEGER,
        shift_swap INTEGER, pattern_changed INTEGER, pending_confirmation INTEGER);
    CREATE TABLE hub_rota_sick_leave (staff_id INTEGER, shift_date TEXT, user_id INTEGER);
    CREATE TABLE hub_leave_replenishment_schedules (user_id INTEGER PRIMARY KEY, next_run_at TEXT, status TEXT);
    INSERT INTO users VALUES (1, 'Admin', 'admin', 1), (2, 'Alice', 'alice', 1), (3, 'Bob', 'bob', 0),
        (4, 'Former Link', 'former', 1), (5, 'No Shifts Yet', 'no-shifts', 1);
    INSERT INTO rota_staff_assignments VALUES
        (1, 10, 2, 0, '2024-01-01', '2026-08-07'), (2, 10, 3, 0, '2026-08-08', NULL),
        (3, 11, NULL, 1, '2026-01-01', '2026-08-07'), (4, 11, 2, 0, '2026-08-08', NULL),
        (5, 12, 2, 0, '2026-09-05', '2026-09-05'), (6, 13, 4, 0, '2025-11-25', '2025-12-31'),
        (7, 14, NULL, 0, '2026-01-01', NULL), (8, 15, 5, 0, '2025-01-01', NULL);
    INSERT INTO hub_leave_replenishment_schedules VALUES (2, '2027-04-10 23:00:00', 'active');
    INSERT INTO rota_shift_types (id, code, name, color, text_color, rota_effect) VALUES
        (1, 'D', 'Day', '#fff0ae', '#624300', 'day'), (2, 'DN', 'Custom Night', '#fae0df', '#962f35', 'night'),
        (3, 'L', 'Leave', '#e3edf5', '#305370', 'leave'), (4, 'S', 'Sick', '#ece3f3', '#633878', 'none'),
        (5, 'XX', 'Vacant', '#ece3f3', '#633878', 'vacancy'), (6, 'DO', 'Days Owed', '#69a7e8', '#173f66', 'none');
    INSERT INTO rota_shift_types VALUES
        (7, 'T', 'Training', '#fff0ae', '#624300', 'none', 1), (8, 'R', 'Retired', '#fff0ae', '#624300', 'none', 0);
    UPDATE rota_shift_types SET active = 0 WHERE code = 'DN';
    INSERT INTO rota_entries VALUES
        (10, '2024-09-10', 5, 0, 0, 0, 0),
        (10, '2026-04-10', 1, 0, 0, 0, 0), (10, '2026-04-11', 1, 0, 0, 1, 0),
        (10, '2026-04-08', 4, 0, 0, 0, 0), (13, '2025-12-25', 1, 0, 0, 0, 0),
        (10, '2026-08-07', 1, 1, 0, 0, 0), (10, '2026-08-08', 1, 0, 0, 0, 0),
        (11, '2026-08-07', 2, 0, 0, 0, 0), (11, '2026-08-08', 2, 0, 1, 1, 1),
        (10, '2026-04-09', 6, 0, 0, 0, 0), (10, '2026-08-06', 6, 0, 0, 0, 0),
        (10, '2026-08-09', 6, 0, 0, 0, 0), (11, '2027-03-05', 6, 0, 0, 0, 0),
        (11, '2026-09-05', 3, 0, 0, 0, 0), (12, '2026-09-05', 3, 0, 0, 0, 0),
        (11, '2026-11-02', 4, 0, 0, 0, 0), (11, '2026-11-05', 4, 0, 0, 0, 0),
        (11, '2026-11-06', 4, 0, 0, 0, 0), (11, '2026-11-07', 5, 0, 0, 0, 0),
        (11, '2027-04-10', 1, 0, 0, 0, 0), (11, '2027-04-11', 1, 0, 0, 0, 0),
        (14, '2026-08-08', 1, 0, 0, 0, 0);
    INSERT INTO hub_rota_sick_leave VALUES
        (11, '2026-11-02', 2), (11, '2026-11-05', 2), (11, '2026-09-05', 2), (10, '2026-04-08', 2);
");
$repo = new RotaStatsRepository($db, new SickLeaveRepository($db, 'Europe/London'), 'Europe/London');
$admin = ['id' => 1, 'position' => 'Administrator'];
$manager = ['id' => 2, 'position' => 'Manager', 'can_edit_rota' => true];
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$data = $repo->overview($admin, '2026-11-04');
$check($repo->overview($manager, '2026-11-04') === $data, 'Delegated Rota managers need the same stats.');
foreach ([['id' => 2, 'position' => 'Manager'], ['id' => 2, 'position' => 'Observer', 'can_edit_rota' => true], []] as $denied) {
    try {
        $repo->overview($denied, '2026-11-04');
        throw new LogicException('Stats exposed to an unauthorized account.');
    } catch (RuntimeException $error) {
        $check($error->getCode() === 403, 'Stats denial did not use 403.');
    }
}
$check(array_column($data['people'], 'id') === [2, 4, 5, 3], 'People linked only in prior periods with data should still appear.');
[$alice, $former, $empty, $bob] = $data['people'];
$check($alice['period']['start_date'] === '2026-04-11' && $alice['period']['end_date'] === '2027-04-10'
    && count($alice['months']) === 13, 'Renewal bounds should use local time and include both partial months.');
$check($bob['period']['start_date'] === '2026-01-01' && !$bob['period']['uses_renewal_date'] && !$bob['active'],
    'Calendar fallback and historical inactive accounts should be distinguished.');
$check(array_column($alice['periods'], 'start_date') === ['2026-04-11', '2025-04-11']
    && array_column($alice['periods'], 'current') === [true, false], 'Show leave years newest first and omit empty or vacancy-only history.');
$check(count($empty['periods']) === 1 && $empty['period']['current'] && $empty['shift_types'] === [],
    'Keep the current period when no shifts have been entered.');
$check(array_column($former['periods'], 'start_date') === ['2025-01-01'] && !$former['period']['current']
    && $former['totals']['day'] === 1, 'Earlier calendar years should retain historical linked people.');
$historicalData = $repo->overview($manager, '2026-11-04', 2, '2025-04-11');
$historical = $historicalData['people'][0];
$check(count($historicalData['people']) === 1 && $historical['period']['end_date'] === '2026-04-10'
    && $historical['totals']['day'] === 1 && $historical['totals']['sick'] === 1 && $historical['sick_used'] === 1
    && $historical['sick_scheduled'] === 0, 'Historical queries must use the selected boundaries and classify sick days against today.');
foreach ([[2, '2025-01-01'], [2, '2024-04-11'], [5, '2025-01-01'], [3, '2025-04-11'], [2, '2027-04-11'],
    [1, '2025-04-11'], [null, '2025-04-11']] as [$person, $period]) {
    try {
        $repo->overview($manager, '2026-11-04', $person, $period);
        throw new LogicException('An unavailable leave period was accepted.');
    } catch (InvalidArgumentException) {
    }
}
$check($alice['totals'] === ['day' => 3, 'night' => 1, 'leave' => 1, 'sick' => 2, 'extra_duty' => 1, 'shift_swap' => 1, 'pattern_changed' => 2]
    && $bob['totals']['day'] === 1 && $bob['totals']['extra_duty'] === 0 && $bob['totals']['shift_swap'] === 0 && $bob['totals']['pattern_changed'] === 0,
    'Date boundaries, moves, vacancies, custom shift effects and unique leave dates must be respected.');
$months = array_column($alice['months'], null, 'month');
$check($months['2026-08']['day'] === 1 && $months['2026-08']['night'] === 1 && $months['2026-11']['sick'] === 2
    && $months['2026-10']['day'] === 0 && $months['2027-04']['day'] === 1, 'Monthly breakdown does not reconcile.');
foreach (['extra_duty', 'shift_swap', 'pattern_changed'] as $metric) {
    $check($months['2026-08'][$metric] === 1 && array_sum(array_column($months, $metric)) === $alice['totals'][$metric],
        'Extra duty, swaps and pattern changes must land in the right months and reconcile to the year.');
}
$key = array_column($data['rota_key'], null, 'code');
$check(isset($key['T']) && !$key['T']['recorded'] && !$key['DN']['active'] && $key['DN']['recorded']
    && !isset($key['R']) && !isset($key['XX']), 'Rota Key should include active types and archived types with records.');
$doId = $key['DO']['id'];
$check($months['2026-08']['shift_types'][$doId] === 1 && $months['2027-03']['shift_types'][$doId] === 1
    && array_column($bob['shift_types'], 'count', 'code')['DO'] === 1, 'Days Owed must follow its exact shift code and dated occupant.');
foreach ($alice['shift_types'] as $type) {
    $total = array_sum(array_map(static fn (array $month): int => $month['shift_types'][$type['id']] ?? 0, $months));
    $check($total === $type['count'], 'Monthly shift-type counts must match the annual breakdown.');
}
$check($alice['sick_used'] === 1 && $alice['sick_scheduled'] === 1
    && array_column($alice['shift_types'], 'count', 'code') === ['D' => 3, 'S' => 3, 'DO' => 2, 'L' => 2, 'DN' => 1],
    'Counted and raw sick entries should stay distinct, and stale marks should be ignored.');
$check($alice['flags'] === ['pending_confirmation' => 1] && array_sum($bob['flags']) === 0,
    'Flags should follow the person who occupied the shift.');

if (getenv('ERC_ROTA_STATS_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $url): string { return $url; }
    require dirname(__DIR__) . '/src/HoursTrackerRepository.php';
    $render = static function (array $user): string {
        $canViewRotaStats = RotaStatsRepository::canView($user);
        $month = '2026-11';
        $accounts = [];
        ob_start();
        require dirname(__DIR__) . '/views/rota.php';
        return ob_get_clean();
    };
    $html = $render($manager);
    $readOnly = $render(['id' => 3, 'position' => 'ERC', 'can_edit_rota' => false]);
    $observer = $render(['id' => 3, 'position' => 'Observer', 'can_edit_rota' => true]);
    $check(str_contains($html, 'data-open-rota-stats') && str_contains($html, 'data-rota-stats-dialog'), 'Manager button or popup missing.');
    foreach ([$readOnly, $observer] as $hidden) {
        $check(!str_contains($hidden, 'data-open-rota-stats') && !str_contains($hidden, 'data-rota-stats-dialog'), 'Rota Stats markup exposed without access.');
    }
    echo json_encode(['data' => $data, 'historicalData' => $historicalData, 'html' => $html], JSON_THROW_ON_ERROR);
} else {
    echo "Rota Stats permissions, renewal dates, historical occupants, recorded shift types, flags, and counted sick days passed.\n";
}
