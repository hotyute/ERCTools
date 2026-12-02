<?php
declare(strict_types=1);

// Existing isolated in-memory schema and fixtures; never live rota records.
ob_start();
require __DIR__ . '/test_rota_position_accounts.php';
ob_end_clean();
$db->exec('DROP TRIGGER reject_position_audit');
$reset();
$payload = ['is_vacant' => true, 'starts_on' => $today, 'team_label' => 'New Response Team'];
$before = $snapshot();
$created = $repo->addStaff($payload, $manager);
$id = $created['id'];
$check($created['is_vacant'] === true && $created['user_id'] === null && $created['display_name'] === 'Vacant', 'Create a real vacant position without a placeholder person or account.');
$check($created['team_label'] === 'New Response Team' && $created['starts_on'] === $today, 'Retain the position label and exact start date.');
$check((bool) $position($id, $today)['is_vacant'] && $position($id, $offset(-1)) === [], 'A vacancy must only begin on its selected start date.');
$after = $snapshot();
foreach (['rota_entries', 'rota_cell_notes', 'rota_private_notes', 'hub_leave_rota_changes', 'hub_custom_notification_schedules'] as $table) {
    $check($before[$table] === $after[$table], 'Creating a vacancy changed existing data in ' . $table);
}
$check(array_slice($after['rota_staff'], 0, -1) === $before['rota_staff'] && array_slice($after['rota_staff_assignments'], 0, -1) === $before['rota_staff_assignments'], 'Existing people, positions and dated history must stay unchanged.');
$audit = $after['rota_audit_log'][array_key_last($after['rota_audit_log'])];
$check($audit['action'] === 'position_added' && (int) $audit['staff_id'] === $id && (int) $audit['actor_user_id'] === 1
    && str_contains($audit['summary'], 'New Response Team') && str_contains($audit['summary'], $today), 'Creation needs a dated, attributable audit entry.');
$repo->fillPosition($id, $fill(3, $offset(1)), $manager);
$check((bool) $position($id, $today)['is_vacant'] && (int) $position($id, $offset(1))['user_id'] === 3, 'A newly created vacant line must support account filling and preserve earlier vacancy history.');
$repo->cancelPositionChange($id, ['effective_date' => $offset(1)], $manager);
$check((bool) $position($id, $offset(1))['is_vacant'], 'Filling a newly created position must use existing cancellation support.');

$reset();
$repo->addStaff($payload, $manager);
$second = $repo->addStaff($payload, $manager);
$check((int) $db->query('SELECT COUNT(*) FROM rota_staff WHERE display_name = \'Vacant\'')->fetchColumn() === 3, 'Multiple distinct vacant positions must be allowed.');
$repo->fillPosition($second['id'], ['source_staff_id' => 101, 'effective_date' => $today, 'make_live' => false], $manager);
$check((int) $position($second['id'], $today)['user_id'] === 4 && (bool) $position(101, $today)['is_vacant'], 'Existing rota staff can move into a new vacancy using the same move system.');

$reset();
$futureStart = (new DateTimeImmutable('first day of next month', $zone))->modify('+12 days')->format('Y-m-d');
$future = $repo->addStaff(['starts_on' => $futureStart] + $payload, $manager);
$current = $repo->month(substr($today, 0, 7), $manager);
$futureMonth = $repo->month(substr($futureStart, 0, 7), $manager);
$check(!in_array($future['id'], array_column($current['staff'], 'id'), true), 'A future vacancy must not appear in earlier months.');
$check(in_array($future['id'], array_column($futureMonth['staff'], 'id'), true), 'A future vacancy must appear in its starting month.');
$check($position($future['id'], (new DateTimeImmutable($futureStart))->modify('-1 day')->format('Y-m-d')) === [], 'No assignment may be backfilled before the vacancy starts.');

$pastStart = (new DateTimeImmutable('first day of this month', $zone))->modify('-2 months +7 days')->format('Y-m-d');
$past = $repo->addStaff(['starts_on' => $pastStart] + $payload, $manager);
$check($position($past['id'], $pastStart)['starts_on'] === $pastStart && (bool) $position($past['id'], $today)['is_vacant'], 'Historical start dates must work too.');
$disabled = new ERCHub\RotaRepository($db, 'Europe/London', false);
$check($disabled->addStaff($payload, $manager)['is_vacant'], 'Vacancy creation must not depend on temporary staff being enabled.');
$ordinary = $repo->addStaff(['display_name' => 'New Rota Person', 'starts_on' => $today], $manager);
$check(!$ordinary['is_vacant'] && !(bool) $position($ordinary['id'], $today)['is_vacant'], 'Ordinary new people must remain occupied positions.');

foreach ([
    [['starts_on' => '2026-02-30'] + $payload, $manager, 'start date'],
    [['starts_on' => ''] + $payload, $manager, 'start date'],
    [['is_vacant' => 'invalid'] + $payload, $manager, 'position type'],
    [['user_id' => 3] + $payload, $manager, 'linked to an account'],
    [$payload, $reader, 'permission'],
] as [$input, $actor, $error]) {
    $frozen = $snapshot();
    $fails(fn () => $repo->addStaff($input, $actor), $error);
    $check($snapshot() === $frozen, 'Invalid/unauthorised requests must not change records.');
}
$frozen = $snapshot();
$db->exec("CREATE TRIGGER reject_vacancy_creation BEFORE INSERT ON rota_audit_log WHEN NEW.action = 'position_added'
    BEGIN SELECT RAISE(ABORT, 'fixture creation audit failure'); END");
try { $repo->addStaff($payload, $manager); throw new RuntimeException('Expected injected audit failure.'); } catch (PDOException) {}
$check($snapshot() === $frozen && !$db->inTransaction(), 'A failed audit must roll back the new line and assignment together.');
echo "Vacant position creation: dated history, real vacancies, distinct rows, current/future/past starts, account fills, moves, cancellation, audit, unchanged existing data, permissions and rollback passed.\n";
