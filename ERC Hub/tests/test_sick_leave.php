<?php
declare(strict_types=1);

// Real repositories with the existing isolated MySQL-to-SQLite rota fixture.
ob_start(); require __DIR__ . '/test_rota_position_accounts.php'; ob_end_clean();
require_once dirname(__DIR__) . '/src/LiveUpdateRepository.php';
require_once dirname(__DIR__) . '/src/SickLeaveRepository.php';
$db->exec('DROP TRIGGER reject_position_audit');
$reset();
$db->exec("CREATE TABLE hub_rota_sick_leave (staff_id INTEGER, shift_date TEXT, user_id INTEGER,
    updated_by_user_id INTEGER, PRIMARY KEY(staff_id, shift_date));
    CREATE TABLE hub_leave_replenishment_schedules (user_id INTEGER PRIMARY KEY, next_run_at TEXT, status TEXT);
    CREATE TABLE hub_live_revisions (channel TEXT PRIMARY KEY, revision INTEGER, updated_at TEXT DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE hub_leave_entitlements (user_id INTEGER, allowance_days REAL, used_days REAL);
    INSERT INTO hub_leave_entitlements VALUES (4, 28, 3);
    INSERT INTO rota_shift_types (id,code,name,category,rota_effect,color,text_color)
    VALUES (3,'S','Sick','Absence','none','#35c767','#000000');");
$sick = new ERCHub\SickLeaveRepository($db, 'Europe/London', new ERCHub\LiveUpdateRepository($db));
$repo = new ERCHub\RotaRepository($db, 'Europe/London', sickLeave: $sick);
$year = (int) substr($today, 0, 4);
$schedule = ['status' => 'active', 'next_run_at' => ($year + 1) . '-06-30 23:00:00'];
$db->prepare('INSERT INTO hub_leave_replenishment_schedules VALUES (4, ?, ?)')->execute([$schedule['next_run_at'], 'active']);

$period = $sick->renewalPeriod($schedule, "$year-10-22");
$check($period['start_date'] === "$year-07-01" && $period['end_date'] === ($year + 1) . '-06-30', 'Use local renewal dates, not UTC dates or calendar years.');
$check($sick->renewalPeriod($schedule, "$year-06-30")['start_date'] === ($year - 1) . '-07-01', 'Before renewal, use the previous annual period.');
$check($sick->renewalPeriod($schedule, "$year-07-01")['start_date'] === "$year-07-01", 'The renewal day belongs to the new period.');
$leap = ['status'=>'active', 'next_run_at'=>'2028-02-29 00:00:00'];
$check($sick->renewalPeriod($leap, '2027-02-28')['start_date'] === '2027-02-28', 'Clamp leap-day renewal to February in ordinary years.');
$check($sick->renewalPeriod($leap, '2028-02-28')['end_date'] === '2028-02-28', 'Do not drift away from 29 February in leap years.');
$check($sick->renewalPeriod(null, "$year-10-22")['start_date'] === "$year-01-01", 'Use a labelled calendar-year fallback without a schedule.');
$check(!$sick->renewalPeriod(['status'=>'cancelled','next_run_at'=>$schedule['next_run_at']], "$year-10-22")['uses_renewal_date'], 'Cancelled schedules must not invent a renewal period.');

$saveSick = static fn (string $date, array $extra = []) => $repo->saveCell(array_replace([
    'staff_id'=>101, 'date'=>$date, 'kind'=>'shift', 'type_code'=>'S', 'note'=>'Unrelated shift note',
], $extra), $manager);
$legacy = $saveSick($today);
$check(!$legacy['sick_leave_counted'] && $sick->forUser(4)['used_days'] === 0, 'Old and quick-painted Sick entries must remain opt-in.');
$counted = $saveSick($today, ['sick_leave_counted'=>true]);
$check($counted['sick_leave_counted'] && $sick->forUser(4)['used_days'] === 1, 'Counting an S cell must produce one used day.');
$auditCount = (int) $db->query("SELECT COUNT(*) FROM rota_audit_log WHERE action='sick_leave_counted'")->fetchColumn();
$saveSick($today, ['sick_leave_counted'=>true]);
$saveSick($today);
$check((int) $db->query("SELECT COUNT(*) FROM rota_audit_log WHERE action='sick_leave_counted'")->fetchColumn() === $auditCount && $sick->forUser(4)['used_days'] === 1, 'Resaves and old clients must preserve the choice without double-counting or duplicate sick audit entries.');
$check($db->query('SELECT allowance_days,used_days FROM hub_leave_entitlements')->fetch() === ['allowance_days'=>28.0,'used_days'=>3.0], 'Sick leave must never deduct annual leave.');
$month = $repo->month(substr($today, 0, 7), $manager);
$check($month['entries']['101:'.$today]['sick_leave_counted'] === true, 'Reloads and live snapshots must retain the counted state for editors.');
$readerMonth = $repo->month(substr($today, 0, 7), ['id'=>2,'username'=>'reader','position'=>'ERC']);
$check(!isset($readerMonth['entries']['101:'.$today]['sick_leave_counted']), 'Do not expose extra sick tracking details to general rota viewers.');

$current = $sick->forUser(4);
$start = $current['start_date'];
$before = (new DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
$saveSick($before, ['sick_leave_counted'=>true]);
$check($sick->forUser(4)['used_days'] === 1, 'Days before renewal must not leak into this period.');
$weekend = (new DateTimeImmutable($today))->modify('last Sunday')->format('Y-m-d');
$saveSick($weekend, ['sick_leave_counted'=>true]);
$check($sick->forUser(4)['used_days'] === 2, 'A counted weekend shift is a sick day too.');
$tomorrow = $offset(1);
$saveSick($tomorrow, ['sick_leave_counted'=>true]);
$check($sick->forUser(4)['scheduled_days'] === ($tomorrow <= $current['end_date'] ? 1 : 0) && $sick->forUser(4)['used_days'] === 2, 'Future dates are scheduled, never prematurely used.');

// The immutable account link uses the dated occupant, not the staff row's cached/current account.
$db->exec('UPDATE rota_staff SET user_id=3 WHERE id=101');
$check($sick->forUser(4)['used_days'] === 2 && $sick->forUser(3)['used_days'] === 0, 'Staff moves cannot transfer an employee’s recorded sick days.');
$db->exec("UPDATE rota_staff_assignments SET is_vacant=0,user_id=4 WHERE staff_id=102");
$repo->saveCell(['staff_id'=>102,'date'=>$today,'type_code'=>'S','sick_leave_counted'=>true], $manager);
$check($sick->forUser(4)['used_days'] === 2, 'Two rota positions for one person on a date count as one sick day.');
$repo->saveCell(['staff_id'=>102,'date'=>$today,'kind'=>'clear'], $manager);
$db->exec('UPDATE rota_staff SET user_id=4 WHERE id=101');
$db->exec('UPDATE rota_staff_assignments SET user_id=NULL,is_vacant=1 WHERE staff_id=102');
$saveSick($today, ['sick_leave_counted'=>false]);
$check($sick->forUser(4)['used_days'] === 1, 'Unticking must remove the day.');
$saveSick($today, ['sick_leave_counted'=>true]);
$repo->saveCell(['staff_id'=>101,'date'=>$today,'type_code'=>'D'], $manager);
$check($sick->forUser(4)['used_days'] === 1, 'Changing away from S must remove the sick day.');
$saveSick($today, ['sick_leave_counted'=>true]);
$repo->saveCell(['staff_id'=>101,'date'=>$today,'kind'=>'text','text'=>'A note instead'], $manager);
$check($sick->forUser(4)['used_days'] === 1, 'Text replacements must remove sick usage.');
$saveSick($today, ['sick_leave_counted'=>true]);
$repo->saveCell(['staff_id'=>101,'date'=>$today,'kind'=>'clear'], $manager);
$check($sick->forUser(4)['used_days'] === 1, 'Clearing must remove sick usage.');
$saveSick($today, ['sick_leave_counted'=>true]);
$check($sick->forUser(4)['used_days'] === 2, 'Restoring a counted S snapshot must restore exactly one day.');

// Approved leave temporarily replaces a shift without discarding its previous state.
$db->exec("INSERT INTO rota_shift_types (id,code,name,rota_effect,color,text_color) VALUES (4,'L','Leave','leave','#666666','#FFFFFF')");
$db->prepare('UPDATE rota_entries SET shift_type_id=4 WHERE staff_id=101 AND shift_date=?')->execute([$today]);
$check($sick->forUser(4)['used_days'] === 1, 'Annual leave replacing an S cell must not remain in the sick total.');
$db->prepare('UPDATE rota_entries SET shift_type_id=3 WHERE staff_id=101 AND shift_date=?')->execute([$today]);
$check($sick->forUser(4)['used_days'] === 2, 'Restoring the previous S cell after annual-leave cancellation must restore its sick count.');

$db->prepare('UPDATE rota_staff_assignments SET ends_on=? WHERE staff_id=101')->execute([$offset(1)]);
$db->prepare("INSERT INTO rota_staff_assignments (staff_id,user_id,display_name,is_vacant,starts_on) VALUES (101,8,'Later occupant',0,?)")->execute([$offset(2)]);
$saveSick($offset(2), ['sick_leave_counted'=>true]);
$check($sick->forUser(8)['scheduled_days'] === 1 && $sick->forUser(4)['used_days'] === 2, 'Future sick shifts must use the dated occupant, not the person currently on that rota line.');
$repo->saveCell(['staff_id'=>101,'date'=>$offset(2),'kind'=>'clear'], $manager);
$db->exec('DELETE FROM rota_staff_assignments WHERE staff_id=101 AND user_id=8');
$db->exec('UPDATE rota_staff_assignments SET ends_on=NULL WHERE staff_id=101');

$beforeFailure = $db->query('SELECT * FROM rota_entries ORDER BY id')->fetchAll();
foreach ([['type_code'=>'D','sick_leave_counted'=>true], ['sick_leave_counted'=>'invalid'], ['sick_leave_counted'=>null]] as $invalid) {
    $fails(fn () => $saveSick($today, $invalid), $invalid['type_code'] ?? '' ? 'Only a Sick' : 'whether');
    $check($db->query('SELECT * FROM rota_entries ORDER BY id')->fetchAll() === $beforeFailure, 'Invalid choices must roll back the entry too.');
}
$fails(fn () => $repo->saveCell(['staff_id'=>103,'date'=>$today,'type_code'=>'S','sick_leave_counted'=>true], $manager), 'Link this rota person');
$fails(fn () => $repo->saveCells([
    ['staff_id'=>101,'date'=>$today,'type_code'=>'D'],
    ['staff_id'=>103,'date'=>$today,'type_code'=>'S','sick_leave_counted'=>true],
], $manager), 'Link this rota person');
$check($sick->forUser(4)['used_days'] === 2, 'An invalid bulk item must roll back the whole batch, including the sick mark.');
$db->exec("CREATE TRIGGER reject_sick_audit BEFORE INSERT ON rota_audit_log WHEN NEW.action='sick_leave_removed'
    BEGIN SELECT RAISE(ABORT,'sick audit failed'); END");
try { $repo->saveCell(['staff_id'=>101,'date'=>$today,'kind'=>'clear'], $manager); throw new RuntimeException('Expected injected sick-audit failure.'); } catch (PDOException) {}
$check($sick->forUser(4)['used_days'] === 2 && !$db->inTransaction(), 'Entry, sick mark and audit must roll back together.');
$db->exec('DROP TRIGGER reject_sick_audit');

$check(ERCHub\SickLeaveRepository::canView(4,['id'=>4,'position'=>'ERC']), 'People can see their own usage.');
$check(!ERCHub\SickLeaveRepository::canView(4,['id'=>3,'position'=>'ERC']), 'People cannot read someone else’s sick history.');
$check(ERCHub\SickLeaveRepository::canView(4,$manager), 'Administrators can see staff usage.');
$check(ERCHub\SickLeaveRepository::canView(4,['id'=>3,'position'=>'ERC','can_manage_leave_balances'=>true]), 'Authorised balance managers can see staff usage.');
$check(!ERCHub\SickLeaveRepository::canView(4,['id'=>3,'position'=>'ERC','can_edit_rota'=>true]), 'Rota edit power alone must not expose all sick histories.');
$check(!ERCHub\SickLeaveRepository::canView(4,['id'=>4,'position'=>'Observer','can_manage_leave_balances'=>true]), 'Observers cannot inspect sick histories.');
$check((int) $db->query("SELECT revision FROM hub_live_revisions WHERE channel='leave'")->fetchColumn() > 0, 'Count changes must refresh live leave totals.');

if (in_array('--fixture', $argv, true)) {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    $user = $manager;
    $month = substr($today, 0, 7);
    $rotaLayout = getenv('ERC_ROTA_FIXTURE_LAYOUT') ?: 'classic';
    ob_start(); include dirname(__DIR__) . '/views/rota.php'; $html = ob_get_clean();
    ob_start(); include dirname(__DIR__) . '/views/_sick-leave-dialog.php'; $sickDialog = ob_get_clean();
    $leaveData = ['year'=>$year,'requests'=>[],'balance'=>['available_days'=>25,'allowance_days'=>28,'adjustment_days'=>0,'used_days'=>3,'pending_days'=>0,'remaining_days'=>25], 'sick_leave'=>$sick->forUser(4)];
    $user = ['id'=>4,'position'=>'ERC'];
    ob_start(); include dirname(__DIR__) . '/views/leave.php'; $leaveHtml = ob_get_clean();
    echo json_encode(['html'=>$html,'dialog'=>$sickDialog,'leaveHtml'=>$leaveHtml,'data'=>$repo->month($month,$manager),'today'=>$today,'sick'=>$sick->forUser(4)], JSON_THROW_ON_ERROR);
} else {
    echo "Sick leave: local renewal periods/leap years, opt-in, used/scheduled/weekends, identity, deduplication, updates/clear/undo, annual-leave separation, permissions, atomic audits and live updates passed.\n";
}
