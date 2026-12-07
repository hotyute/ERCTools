<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/ObserverAccess.php';
require dirname(__DIR__) . '/src/PermissionRepository.php';

use ERCHub\ObserverAccess;
use ERCHub\PermissionRepository;

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE hub_observer_module_access (user_id INTEGER NOT NULL, module_key TEXT NOT NULL, granted_by_user_id INTEGER, PRIMARY KEY (user_id, module_key))');
$access = new ObserverAccess($db);
foreach (['training', 'tests'] as $module) {
    if (ObserverAccess::MODULES[$module]['group'] !== 'Training') {
        throw new RuntimeException('Observer learning access controls are not grouped under Training.');
    }
}

$selected = ObserverAccess::normaliseModules(['call_log', 'rota', 'call_log', 'overview']);
if ($selected !== ['overview', 'rota', 'call_log']) {
    throw new RuntimeException('Observer module selection was not validated, de-duplicated and ordered.');
}
if (ObserverAccess::normaliseModules(['messages', 'notices', 'messages']) !== ['notices', 'messages']) {
    throw new RuntimeException('Private Messaging was not included as an Observer module.');
}
if (ObserverAccess::normaliseMessageActions(['delete', 'send', 'delete']) !== ['send', 'delete']) {
    throw new RuntimeException('Observer messaging actions were not validated, de-duplicated and ordered.');
}
foreach ([['unknown'], ['start']] as $actions) {
    try {
        ObserverAccess::normaliseMessageActions($actions);
        throw new RuntimeException('An invalid Observer messaging action was accepted.');
    } catch (InvalidArgumentException $error) {
        if ($error->getMessage() === 'An invalid Observer messaging action was accepted.') throw $error;
    }
}

$access->replaceForUser(7, ['overview', 'rota', 'call_log'], 1);
if ($access->modulesForUser(7) !== ['call_log', 'overview', 'rota']) {
    throw new RuntimeException('Observer grants were not saved.');
}
$access->replaceForUser(7, ['notices', 'it_faults'], 1);
if ($access->modulesForUser(7) !== ['it_faults', 'notices']) {
    throw new RuntimeException('Replacing Observer grants left stale access in place.');
}
$access->replaceForUser(7, ['messages'], 1, ['start', 'send', 'edit', 'delete']);
if ($access->modulesForUser(7) !== ['messages']
    || $access->messageActionsForUser(7) !== ['start', 'send', 'edit', 'delete']) {
    throw new RuntimeException('Observer messaging grants were not saved separately from module viewing access.');
}
$access->replaceForUser(7, ['messages'], 1);
if ($access->messageActionsForUser(7) !== []) {
    throw new RuntimeException('Replacing Observer messaging grants left stale action access in place.');
}
try {
    $access->replaceForUser(7, [], 1, ['send']);
    throw new RuntimeException('Messaging actions were granted without access to the module.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'Messaging actions were granted without access to the module.') throw $error;
}

$none = ['position' => 'Observer', 'observer_modules' => []];
$some = ['position' => 'Observer', 'observer_modules' => ['notices', 'it_faults']];
$countriesViewer = ['position' => 'Observer', 'observer_modules' => ['countries']];
$viewMessages = ['id' => 7, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => []];
$sendMessages = ['id' => 7, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => ['send']];
$editMessages = ['id' => 7, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => ['edit']];
$deleteMessages = ['id' => 7, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => ['delete']];
$fullMessages = ['id' => 7, 'position' => 'Observer', 'observer_modules' => ['messages'], 'observer_message_actions' => ['start', 'send', 'edit', 'delete']];
$cases = [
    [$viewMessages, '/api/messages/9/selection/forward', 'POST', [], false],
    [$viewMessages, '/api/messages/9/selection/delete', 'POST', [], false],
    [$sendMessages, '/api/messages/9/selection/forward', 'POST', [], true],
    [$sendMessages, '/api/messages/9/selection/delete', 'POST', [], false],
    [$deleteMessages, '/api/messages/9/selection/forward', 'POST', [], false],
    [$deleteMessages, '/api/messages/9/selection/delete', 'POST', [], true],
    [$none, '/tools/sentryp/tracker', 'GET', [], false],
    [['position'=>'Observer','observer_modules'=>['sentryp_tracker']], '/tools/sentryp/tracker', 'GET', [], true],
    [['position'=>'Observer','observer_modules'=>['sentryp_tracker']], '/api/sentryp-tracker/12', 'GET', [], true],
    [['position'=>'Observer','observer_modules'=>['sentryp_tracker']], '/api/sentryp-tracker/12/tracking-status', 'GET', [], true],
    [$none, '/api/sentryp-tracker/12/tracking-status', 'GET', [], false],
    [['position'=>'Observer','observer_modules'=>['sentryp_tracker']], '/api/sentryp-tracker/12', 'POST', [], false],
    [['position'=>'Observer','observer_modules'=>['sentryp_tracker']], '/api/sentryp-tracker/12/archive', 'POST', [], false],
    [['position'=>'Observer','observer_modules'=>['sentryp_tracker']], '/api/live/revision', 'GET', ['channel'=>'sentryp-tracker'], true],
    [$none, '/api/live/stream', 'GET', ['channel'=>'sentryp-tracker'], false],
    [$none, '/tools/notice-board', 'GET', [], false],
    [$none, '/dashboard', 'GET', [], false],
    [$none, '/training', 'GET', [], false],
    [$none, '/tests', 'GET', [], false],
    [$none, '/resources/training', 'GET', [], false],
    [['position' => 'Observer', 'observer_modules' => ['tests']], '/tests', 'GET', [], true],
    [['position' => 'Observer', 'observer_modules' => ['training']], '/resources/training', 'GET', [], true],
    [$none, '/api/session/status', 'GET', [], true],
    [$none, '/api/session/activity', 'POST', [], true],
    [$none, '/logout', 'POST', [], true],
    [$some, '/tools/notice-board', 'GET', [], true],
    [$some, '/api/notices', 'GET', [], true],
    [$some, '/api/notices/4/replies/seen', 'POST', [], true],
    [$none, '/api/notices/4/replies/seen', 'POST', [], false],
    [$some, '/api/notices/4/replies', 'POST', [], false],
    [$some, '/api/notices/attachments/12', 'GET', [], true],
    [$none, '/api/notices/attachments/12', 'GET', [], false],
    [$some, '/api/link-previews', 'GET', [], true],
    [$some, '/api/live/stream', 'GET', ['channel' => 'notices'], true],
    [$some, '/api/live/stream', 'GET', ['channel' => 'messages-7'], false],
    [$some, '/tools/it-faults/summary', 'GET', [], true],
    [$some, '/tools/call-log', 'GET', [], false],
    [$some, '/messages', 'GET', [], false],
    [$some, '/admin', 'GET', [], false],
    [$some, '/leave', 'GET', [], false],
    [$some, '/api/notices', 'POST', [], false],
    [$some, '/api/notices/5/read', 'POST', [], false],
    [$some, '/api/it-faults/5', 'DELETE', [], false],
    [$some, '/api/it-faults/selection', 'POST', [], false],
    [['position'=>'Observer','observer_modules'=>['call_log']], '/api/call-log/selection', 'POST', [], false],
    [['position'=>'Observer','observer_modules'=>['call_log']], '/tools/call-log/summary', 'GET', ['ids'=>'1,2'], true],
    [$countriesViewer, '/tools/countries', 'GET', [], true],
    [$countriesViewer, '/api/countries', 'GET', [], true],
    [$countriesViewer, '/api/live/revision', 'GET', ['channel' => 'countries'], true],
    [$countriesViewer, '/api/countries/5/components/local_intel', 'POST', [], false],
    [$viewMessages, '/messages', 'GET', [], true],
    [$viewMessages, '/api/messages', 'GET', [], true],
    [$viewMessages, '/api/messages/presence', 'GET', [], true],
    [$none, '/api/messages/presence', 'GET', [], false],
    [$viewMessages, '/api/messages/presence', 'POST', [], false],
    [$viewMessages, '/api/messages/9', 'GET', [], true],
    [$viewMessages, '/api/messages/attachments/12', 'GET', [], true],
    [$viewMessages, '/api/live/stream', 'GET', ['channel' => 'messages-7'], true],
    [$viewMessages, '/api/live/stream', 'GET', ['channel' => 'messages-8'], false],
    [$viewMessages, '/api/link-previews', 'GET', [], true],
    [$viewMessages, '/api/messages/9/read', 'POST', [], true],
    [$viewMessages, '/api/messages/9/presence', 'POST', [], true],
    [$viewMessages, '/api/messages', 'POST', [], false],
    [$viewMessages, '/api/messages/9', 'POST', [], false],
    [$viewMessages, '/api/messages/9/typing', 'POST', [], false],
    [$viewMessages, '/api/messages/9/messages/12/edit', 'POST', [], false],
    [$viewMessages, '/api/messages/9/messages/12/delete', 'POST', [], false],
    [$viewMessages, '/api/messages/9/clear', 'POST', [], false],
    [$viewMessages, '/api/messages/9/delete', 'POST', [], false],
    [$sendMessages, '/api/messages', 'POST', [], false],
    [$sendMessages, '/api/messages/9', 'POST', [], true],
    [$sendMessages, '/api/messages/9/typing', 'POST', [], true],
    [$editMessages, '/api/messages/9/messages/12/edit', 'POST', [], true],
    [$editMessages, '/api/messages/9', 'POST', [], false],
    [$deleteMessages, '/api/messages/9/messages/12/delete', 'POST', [], true],
    [$deleteMessages, '/api/messages/9/clear', 'POST', [], true],
    [$deleteMessages, '/api/messages/9/delete', 'POST', [], true],
    [$fullMessages, '/api/messages', 'POST', [], true],
    [$fullMessages, '/api/messages/9', 'POST', [], true],
    [$fullMessages, '/api/messages/9/messages/12/edit', 'POST', [], true],
    [$fullMessages, '/api/messages/9/messages/12/delete', 'POST', [], true],
];
foreach ($cases as [$user, $path, $method, $query, $expected]) {
    if (ObserverAccess::allows($user, $path, $method, $query) !== $expected) {
        throw new RuntimeException("Unexpected Observer access for $method $path.");
    }
}

$flags = (new PermissionRepository($db))->flagsFor(['id' => 7, 'position' => 'Observer']);
if ($flags['capabilities'] !== [] || $flags['can_manage_portal'] || $flags['can_edit_rota'] || $flags['can_manage_notices']) {
    throw new RuntimeException('Observer inherited elevated powers.');
}

// Existing view grants must never be upgraded by a deployment.
$access->replaceForUser(7, array_keys(ObserverAccess::MODULES), 1);
if ($access->writeModulesForUser(7) !== []) throw new RuntimeException('Existing grants were upgraded to Write.');
$writeKeys = array_keys(ObserverAccess::WRITE_SCOPES);
$access->replaceForUser(7, array_keys(ObserverAccess::MODULES), 1, ['send'], $writeKeys);
$writer = ['id'=>7, 'position'=>'Observer', 'observer_modules'=>$access->modulesForUser(7),
    'observer_write_modules'=>$access->writeModulesForUser(7), 'observer_message_actions'=>['send']];
foreach ($writeKeys as $key) if (!ObserverAccess::canWriteModule($writer, $key)) throw new RuntimeException('Write grant lost: ' . $key);
if (ObserverAccess::canMessageAction($writer, 'delete') || ObserverAccess::canMessageAction($writer, 'start')) throw new RuntimeException('Module writing overrode granular messaging actions.');
foreach ([[['rota'], []], [['overview'], ['overview']], [['unknown'], ['unknown']], [['rota'=>'write'], ['rota']], ['rota', ['rota']]] as [$invalid, $modules]) {
    try { ObserverAccess::normaliseWriteModules($invalid, $modules); throw new LogicException('Invalid write grants accepted.'); }
    catch (InvalidArgumentException) {}
}
$personalHeight = '/api/rota/day-note-rows/height';
$rotaViewer = ['id' => 7, 'position' => 'Observer', 'observer_modules' => ['rota']];
if (!ObserverAccess::allows($rotaViewer, $personalHeight, 'POST') || ObserverAccess::allows($none, $personalHeight, 'POST')
    || !PermissionRepository::allowsRankWrite(['read_only_modules' => ['rota']], $personalHeight, 'POST')
    || PermissionRepository::allowsRankAccess(['disabled_modules' => ['rota']], $personalHeight)
    || PermissionRepository::allowsRankWrite(['read_only_modules' => ['rota']], '/api/rota/day-note-rows/shared-height', 'POST')
    || PermissionRepository::allowsRankWrite(['read_only_modules' => ['rota']], '/api/rota/day', 'POST')) {
    throw new RuntimeException('Personal heights should follow the Rota view grant without enabling shared edits.');
}
$writeRoutes = [
    'rota'=>[['POST','/api/rota/cell'],['POST','/api/rota/day'],['POST','/api/rota/day-note-rows/shared-height'],['POST','/api/rota/day-note-rows/4/remove'],['POST','/api/rota/month'],['POST','/api/rota/staff/4/position-change/cancel'],['GET','/api/rota/staff/temporary']],
    'notices'=>[['POST','/api/notices'],['POST','/api/notices/4'],['POST','/api/notices/4/read'],['POST','/api/notices/preferences'],['POST','/api/notices/4/replies'],['POST','/api/notices/4/replies/8'],['DELETE','/api/notices/4/replies/8']],
    'training'=>[['POST','/api/training/4/read']],
    'tests'=>[['POST','/api/tests/assignments/4/start'],['POST','/api/tests/attempts/4/answer'],['POST','/api/tests/attempts/4/event'],['POST','/api/tests/attempts/4/submit'],['GET','/tests/attempt/4'],['GET','/api/tests/attempts/4']],
    'templates'=>[['POST','/api/templates'],['POST','/api/templates/4/versions/5/restore'],['DELETE','/api/templates/categories/4']],
    'school_reports'=>[['POST','/api/school-reports'],['POST','/api/school-reports/4']],
    'countries'=>[['POST','/api/countries/4/components/local_intel']],
    'event_calendar'=>[['POST','/api/event-calendar'],['POST','/api/event-calendar/4/rota'],['POST','/api/event-calendar/categories/4']],
    'sentryp_tracker'=>[['POST','/api/sentryp-tracker'],['POST','/api/sentryp-tracker/4/archive']],
    'brew_fund'=>[['GET','/api/brew-fund/receipt-number'],['POST','/api/brew-fund/entries'],['POST','/api/brew-fund/checks/4/verify']],
    'threat_levels'=>[['POST','/api/threat-levels'],['DELETE','/api/threat-levels/4']],
    'call_log'=>[['POST','/api/call-log'],['POST','/api/call-log/4/notes'],['POST','/api/call-log/selection']],
    'it_faults'=>[['POST','/api/it-faults'],['POST','/api/it-faults/4/comments']],
];
foreach ($writeRoutes as $module=>$routes) {
    $one = ['id'=>7,'position'=>'Observer','observer_modules'=>[$module],'observer_write_modules'=>[$module]];
    foreach ($routes as [$method,$route]) {
        if (!ObserverAccess::allows($one,$route,$method)) throw new RuntimeException("Write denied: $method $route");
        foreach ([$none, array_replace($one,['observer_write_modules'=>[]]), array_replace($one,['observer_modules'=>[]]),
            array_replace($one,['observer_modules'=>['messages'],'observer_write_modules'=>['messages']])] as $denied) {
            if (ObserverAccess::allows($denied,$route,$method)) throw new RuntimeException("Off/View/cross-module access leaked: $method $route");
        }
    }
}
$rotaWriter = $rotaViewer + ['observer_write_modules' => ['rota']];
foreach ([['GET','/api/rota/staff/4/temporary-cover'], ['GET','/api/rota/staff/4/temporary-cover/12'],
    ['POST','/api/rota/staff/4/temporary-cover/12'], ['POST','/api/rota/staff/4/temporary-cover/12/remove'],
    ['POST','/api/rota/staff/4/temporary-cover/remove']] as [$method, $route]) {
    if (ObserverAccess::allows($rotaWriter, $route, $method)) throw new RuntimeException("Observer accessed a cover action involving private notes: $route");
}
foreach (['/admin','/admin/site-settings','/account','/api/admin/accounts','/api/admin/permissions','/api/leave/hours',
    '/api/leave/sick','/api/rota/private-note','/api/rota/private-note/replies','/api/rota/days-owed',
    '/api/brew-fund/manager','/api/countries/staff','/api/notices/taxonomy','/api/site-editor/menu',
    '/api/rota/new-admin-action','/api/school-reports/categories','/api/messages/reports'] as $route) {
    foreach (['GET','POST','DELETE'] as $method) {
        // Existing scoped read routes may be allowed; new writes must not be.
        if ($method === 'GET' && ObserverAccess::routeModule($route) !== null) continue;
        if (ObserverAccess::allows($writer,$route,$method)) throw new RuntimeException("Unrelated authority leaked: $method $route");
    }
}
$flags = (new PermissionRepository($db))->flagsFor($writer);
foreach (['can_edit_rota','can_manage_templates','can_manage_event_calendar'] as $key) if (!$flags[$key]) throw new RuntimeException('Missing in-module editor: '.$key);
foreach (['can_manage_portal','can_site_admin','can_manage_permissions','can_manage_countries','can_manage_tests','can_manage_training',
    'can_manage_school_reports','can_manage_notices','can_manage_calls','can_manage_it_faults','can_manage_sentryp_tracker',
    'can_review_leave','can_manage_leave_balances','can_assign_brew_fund_manager'] as $key) if ($flags[$key]) throw new RuntimeException('Unexpected admin power: '.$key);
$access->replaceForUser(7, ['rota'], 1);
if ($access->writeModulesForUser(7) !== [] || ObserverAccess::allows(array_replace($writer, ['observer_modules'=>['rota'],
    'observer_write_modules'=>$access->writeModulesForUser(7)]), '/api/rota/cell', 'POST')) throw new RuntimeException('Downgrade did not revoke writing.');
$access->replaceForUser(7, [], 1);
if ($access->modulesForUser(7) !== [] || $access->writeModulesForUser(7) !== []) throw new RuntimeException('Off left stale permissions.');
$db->exec("CREATE TABLE users(id INTEGER PRIMARY KEY, position TEXT);
    INSERT INTO users VALUES(1,'ERC'),(7,'Observer'),(8,'Observer'),(9,'Observer');
    INSERT INTO hub_observer_module_access(user_id,module_key) VALUES(7,'notices'),(7,'write:notices'),(8,'notices'),(9,'write:notices')");
$eligible = $db->query('SELECT u.id FROM users u WHERE ' . ObserverAccess::writableAccountSql('u','notices') . ' ORDER BY u.id')->fetchAll(PDO::FETCH_COLUMN);
if (array_map('intval',$eligible)!==[1,7]) throw new RuntimeException('Module audiences included a view-only or ungranted Observer.');

echo "Observer access checks passed.\n";
