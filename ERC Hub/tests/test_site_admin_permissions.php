<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/PermissionRepository.php';

use ERCHub\PermissionRepository;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejects(callable $action, string $message): void
{
    try { $action(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException($message);
}

$db = new class ('sqlite::memory:') extends Pdo\Sqlite {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->createFunction('FIELD', static fn ($value, ...$choices) => ($index = array_search($value, $choices, true)) === false ? 0 : $index + 1);
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, initials TEXT, avatar_colour TEXT, position TEXT, active INTEGER)');
$db->exec("INSERT INTO users VALUES
    (1, 'admin-one', 'Admin One', 'AO', '', 'Administrator', 1),
    (2, 'admin-two', 'Admin Two', 'AT', '', 'Administrator', 1),
    (3, 'manager', 'Manager', 'MG', '', 'Manager', 1),
    (4, 'member', 'Member', 'MB', '', 'ERC', 1),
    (5, 'observer', 'Observer', 'OB', '', 'Observer', 1)");
$db->exec('CREATE TABLE hub_position_capabilities (position_name TEXT, capability TEXT, granted_by_user_id INTEGER, PRIMARY KEY(position_name, capability))');
$db->exec('CREATE TABLE hub_user_capabilities (user_id INTEGER, capability TEXT, effect TEXT, granted_by_user_id INTEGER, PRIMARY KEY(user_id, capability))');
$db->exec('CREATE TABLE hub_power_audit (subject_type TEXT, subject_value TEXT, capability TEXT, action TEXT, actor_user_id INTEGER, actor_username TEXT)');
$repo = new PermissionRepository($db);
$admin = ['id' => 1, 'username' => 'admin-one', 'position' => 'Administrator'];
$secondAdmin = ['id' => 2, 'position' => 'Administrator'];
check(!$repo->flagsFor($admin)['can_site_admin'] && !$repo->flagsFor($secondAdmin)['can_site_admin'], 'Administrator position alone must not grant Site Admin.');
rejects(fn () => $repo->savePosition('Administrator', ['site_admin'], $admin), 'Site Administrator must not be a position grant.');
$db->exec("INSERT INTO hub_position_capabilities VALUES ('Manager', 'site_admin', 1)");
check(!$repo->flagsFor(['id' => 3, 'position' => 'Manager'])['can_site_admin'], 'Even a stale or manually inserted position grant must not confer Site Admin.');
$overview = $repo->adminOverview();
check($overview['capabilities'][0]['key'] === 'site_admin' && $overview['capabilities'][0]['individual_only'], 'The individual grant must be available on Powers.');
check(!in_array('site_admin', $overview['positions'][2]['effective'], true), 'Position summaries must not imply inherited Site Admin.');

$baseline = $repo->flagsFor($secondAdmin)['capabilities'];
check($repo->flagsFor($secondAdmin)['can_manage_sentryp_tracker'], 'Administrators need the new Tracker management power.');
$repo->saveUser(4, ['manage_sentryp_tracker'], $admin);
check($repo->flagsFor(['id'=>4,'position'=>'ERC'])['can_manage_sentryp_tracker'], 'Tracker management could not be granted to staff.');
check(!$repo->flagsFor(['id'=>5,'position'=>'Observer'])['can_manage_sentryp_tracker'], 'Observer access gained Tracker management.');
$repo->saveUser(4, [], $admin);
$record = $repo->saveUser(2, ['site_admin'], $admin);
check(in_array('site_admin', $record['effective'], true) && !$record['protected'], 'Powers must allow assigning the grant to an Administrator.');
check($repo->flagsFor($secondAdmin)['can_site_admin'] && !$repo->flagsFor($admin)['can_site_admin'], 'Only the explicitly selected account may receive Site Admin.');
check(array_diff($baseline, $repo->flagsFor($secondAdmin)['capabilities']) === [], 'Granting Site Admin must preserve all Administrator management powers.');
$repo->saveUser(2, [], $admin);
check(!$repo->flagsFor($secondAdmin)['can_site_admin'] && $repo->flagsFor($secondAdmin)['capabilities'] === $baseline, 'Revoking the grant must not revoke protected Administrator powers.');
check((int) $db->query("SELECT COUNT(*) FROM hub_power_audit WHERE capability = 'site_admin' AND subject_value = '2'")->fetchColumn() === 2, 'Individual grants and removals must be audited.');
$db->exec("INSERT INTO hub_user_capabilities VALUES (2, 'manage_notices', 'grant', 1)");
$repo->saveUser(2, ['site_admin'], $admin);
check((int) $db->query("SELECT COUNT(*) FROM hub_user_capabilities WHERE user_id = 2 AND capability = 'manage_notices'")->fetchColumn() === 1, 'The protected Administrator editor must preserve unrelated existing overrides.');

$repo->saveUser(4, ['site_admin'], $admin);
$member = $repo->flagsFor(['id' => 4, 'position' => 'ERC']);
check($member['can_site_admin'] && $member['can_manage_portal'] && !$member['can_manage_permissions'] && !$member['can_manage_tests'], 'An individual grant must open only Site Admin, not unrelated management areas.');
try {
    $repo->saveUser(1, ['site_admin'], ['id' => 4, 'username' => 'member', 'position' => 'ERC']);
    throw new LogicException('A Site Administrator must not be able to grant Powers without being an Administrator.');
} catch (RuntimeException $error) {
    if ($error instanceof LogicException) throw $error;
}
rejects(fn () => $repo->saveUser(5, ['site_admin'], $admin), 'Observer management grants must remain forbidden.');
$db->exec("INSERT INTO hub_user_capabilities VALUES (5, 'site_admin', 'grant', 1)");
check(!$repo->flagsFor(['id' => 5, 'position' => 'Observer'])['can_site_admin'], 'Observers must ignore stale Site Admin grants.');
$repo->saveUser(4, [], $admin);
check(!$repo->flagsFor(['id' => 4, 'position' => 'ERC'])['can_manage_portal'], 'Revocation must remove Site Admin-only portal access.');
$erc = ['id' => 4, 'position' => 'ERC'];
$repo->savePosition('ERC', ['read_call_log', 'write_event_calendar', 'read_development_tracker', 'write_rota'], $admin);
$rank = $repo->flagsFor($erc);
check($rank['can_write_event_calendar'] && !$rank['can_manage_event_calendar'] && $rank['can_write_rota'] && !$rank['can_edit_rota'], 'Write must not grant management.');
check($rank['can_view_development_tracker'] && !$rank['can_submit_development_requests'], 'Development Tracker Read must not grant submissions.');
check(!ERCHub\ObserverAccess::canWriteModule($erc + $rank, 'call_log')
    && !PermissionRepository::allowsRankWrite($rank, '/api/call-log/13/notes', 'POST')
    && PermissionRepository::allowsRankWrite($rank, '/api/call-log/13', 'GET'), 'Read must block writes while preserving reads.');
$repo->saveUser(4, ['manage_calls', 'write_event_calendar', 'read_development_tracker', 'write_rota'], $admin);
$individual = $repo->flagsFor($erc);
check($individual['can_manage_calls'] && ERCHub\ObserverAccess::canWriteModule($erc + $individual, 'call_log'), 'Individual management overrides must remain effective.');
$repo->saveUser(4, ['read_event_calendar'], $admin);
check(!$repo->flagsFor($erc)['can_write_event_calendar'], 'An individual Read level must be able to replace an inherited Write level.');
$repo->savePosition('ERC', [], $admin);
$repo->saveUser(4, [], $admin);
check(ERCHub\ObserverAccess::canWriteModule($erc + $repo->flagsFor($erc), 'call_log'), 'Default must restore existing ordinary staff access.');
$repo->savePosition('ERC', ['off_event_calendar', 'off_sops', 'off_school_reports', 'off_tests'], $admin);
$off = $erc + $repo->flagsFor($erc);
foreach (['/tools/event-calendar', '/api/event-calendar/export', '/api/event-calendar/1/rota',
    '/api/live/revision?channel=event-calendar', '/training/sops', '/tools/reports/summary?format=pdf',
    '/admin?tab=questions', '/api/admin/assignments/1', '/tests/result/1'] as $link) {
    check(!PermissionRepository::allowsRankLink($off, $link), 'Off must block ' . $link);
}
check(!$off['can_manage_event_calendar'] && !ERCHub\ObserverAccess::canWriteModule($off, 'event_calendar')
    && PermissionRepository::allowsRankAccess($off, '/dashboard'), 'Off must block writes while preserving other modules.');
$repo->saveUser(4, ['write_event_calendar', 'off_sops', 'off_school_reports', 'off_tests'], $admin);
$individual = $erc + $repo->flagsFor($erc);
check($individual['can_write_event_calendar'] && PermissionRepository::allowsRankAccess($individual, '/tools/event-calendar')
    && !PermissionRepository::allowsRankAccess($individual, '/training/sops'), 'An individual level must be able to override rank Off.');
$repo->savePosition('ERC', ['manage_event_calendar'], $admin);
$repo->saveUser(4, ['off_event_calendar'], $admin);
$individual = $erc + $repo->flagsFor($erc);
check(!$individual['can_manage_event_calendar'] && !PermissionRepository::allowsRankAccess($individual, '/tools/event-calendar'),
    'Individual Off must override rank Manage.');
$repo->savePosition('ERC', [], $admin);
$repo->saveUser(4, [], $admin);
check(PermissionRepository::allowsRankAccess($erc + $repo->flagsFor($erc), '/tools/event-calendar'), 'Default must restore module access.');
if (getenv('SITE_ADMIN_POWERS_FIXTURE') === '1') {
    function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function hub_url(string $path): string { return $path; }
    function hub_avatar_style(array $person): string { return ''; }
    function hub_initials(array $person): string { return (string) ($person['initials'] ?? 'TA'); }
    $user = $admin + ['can_manage_permissions' => true];
    $user['can_manage_employee_shifts'] = getenv('EMPLOYEE_SHIFTS_FIXTURE') === '1';
    $adminData = [
        'tests' => ['tests' => [], 'questions' => [], 'assignments' => [], 'users' => [], 'categories' => [], 'integrity_rules' => []],
        'leave' => ['year' => 2026, 'balances' => [], 'requests' => []],
        'people' => [], 'permissions' => $repo->adminOverview(),
    ];
    $_GET['tab'] = 'powers';
    if ($user['can_manage_employee_shifts']) {
        require dirname(__DIR__) . '/src/EmployeeShiftRepository.php';
        $adminData['employee_shifts'] = ['types'=>ERCHub\EmployeeShiftRepository::TYPES,'people'=>[
            ['id'=>1,'username'=>'office','display_name'=>'Office Employee','position'=>'ERC','active'=>1,'initials'=>'OE','avatar_colour'=>'#ffe000','shift_code'=>'office','revision'=>1,'pending_requests'=>1],
            ['id'=>2,'username'=>'worker','display_name'=>'Shift Employee With a Longer Name','position'=>'ERC','active'=>1,'initials'=>'SW','avatar_colour'=>'#44aa77','shift_code'=>'shift','revision'=>2,'pending_requests'=>0],
            ['id'=>3,'username'=>'inactive','display_name'=>'Former Employee','position'=>'ERC','active'=>0,'initials'=>'FE','avatar_colour'=>'#cccccc','shift_code'=>null,'revision'=>0,'pending_requests'=>0],
        ]];
        $_GET['tab'] = 'shifts';
    }
    require dirname(__DIR__) . '/views/admin.php';
} else {
    echo "Site Admin Powers: explicit per-account grants, protected Administrator powers, revocation, audits and Observer isolation passed.\n";
}
