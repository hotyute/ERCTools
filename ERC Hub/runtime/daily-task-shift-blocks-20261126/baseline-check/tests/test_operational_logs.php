<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/CallLogRepository.php';

use ERCHub\CallLogRepository;
use ERCHub\NotificationRepository;

set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
    throw new RuntimeException("$message at $file:$line");
});
date_default_timezone_set('Europe/London');

function checkLog(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE hub_call_log_categories (id INTEGER, name TEXT, colour TEXT, active INTEGER, display_order INTEGER, deleted_at TEXT)');
$db->exec('CREATE TABLE hub_call_log_priorities (code TEXT, name TEXT, colour TEXT, behaviour TEXT, active INTEGER, display_order INTEGER, deleted_at TEXT)');
$db->exec("INSERT INTO hub_call_log_categories VALUES (1, 'Admin', '#8067A5', 1, 0, NULL)");
$db->exec("INSERT INTO hub_call_log_priorities VALUES ('normal', 'Normal', '#607D98', 'standard', 1, 0, NULL)");
$repository = new CallLogRepository($db, new NotificationRepository($db));
$ownCallGuard = new ReflectionMethod(CallLogRepository::class, 'assertCanManage');
$observerWriter = ['id'=>99,'position'=>'Observer','observer_modules'=>['call_log'],'observer_write_modules'=>['call_log']];
$ownCallGuard->invoke($repository,['created_by_user_id'=>99,'assigned_to_user_id'=>null],$observerWriter);
foreach ([[$observerWriter,['created_by_user_id'=>98,'assigned_to_user_id'=>null]],
    [array_replace($observerWriter,['observer_write_modules'=>[]]),['created_by_user_id'=>99,'assigned_to_user_id'=>null]]] as [$actor,$row]) {
    try { $ownCallGuard->invoke($repository,$row,$actor); throw new LogicException('Observer Call Log permission was not scoped.'); }
    catch (InvalidArgumentException) {}
}
$normalise = new ReflectionMethod(CallLogRepository::class, 'normaliseCreate');
$payload = ['caller_name' => 'Casey Example', 'subject' => 'Call about a rota change', 'category' => 'Admin', 'priority' => 'normal'];
foreach ([[], ['caller_number' => null], ['caller_number' => ''], ['caller_number' => " \t\r\n "]] as $invalid) {
    try {
        $normalise->invoke($repository, $payload + $invalid);
        throw new LogicException('A new call accepted a missing or blank phone number.');
    } catch (InvalidArgumentException $error) {
        checkLog($error->getMessage() === 'Enter the caller’s phone number.', 'Wrong missing-phone validation message.');
    }
}
foreach (['020 7946 0018', '+44 (0)20 7946 0018 ext. 7', '301', '0', str_repeat('1', 80)] as $phone) {
    $normalised = $normalise->invoke($repository, $payload + ['caller_number' => "  $phone  "]);
    checkLog($normalised['caller_number'] === $phone, 'Phone numbers or extensions were changed or not trimmed.');
}
try {
    $normalise->invoke($repository, $payload + ['caller_number' => str_repeat('1', 81)]);
    throw new LogicException('An oversized phone number was accepted.');
} catch (InvalidArgumentException) { }

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_path(): string { return '/tools/call-log'; }
function hub_asset_url(string $name): string { return '/assets/' . $name; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return 'JT'; }

$call = [
    'id' => 1, 'reference' => 'CALL-2610-01644', 'received_at' => '2026-10-02T11:40:00Z',
    'caller_name' => 'Casey Example', 'caller_number' => '+44 (0)20 7946 0018 ext. 7',
    'caller_email' => 'casey@example.test', 'organisation' => 'A company with a long name',
    'category' => 'Admin', 'category_colour' => '#8067A5', 'priority' => 'normal',
    'priority_behaviour' => 'standard', 'priority_colour' => '#607D98', 'priority_label' => 'Normal',
    'subject' => 'Called about changes to next month’s rota and a planned site visit',
    'message' => 'The caller asked for a callback to confirm the arrangements.',
    'status' => 'follow_up', 'overdue' => true, 'action_required' => true,
    'assigned_to_user_id' => 4, 'assigned_to_name' => 'Sam Coordinator',
    'follow_up_at' => '2026-10-02T12:00:00Z', 'created_by_name' => 'Jordan Example',
    'month' => '2026-10', 'can_manage' => true, 'revision'=>1,
];
$callData = [
    'calls' => [$call, array_replace($call, ['id' => 2, 'reference' => 'CALL-2610-01645',
        'caller_number' => null, 'caller_email' => null, 'organisation' => null,
        'created_by_name' => 'Spreadsheet import', 'status' => 'completed', 'overdue' => false,
        'action_required' => false, 'follow_up_at' => null, 'assigned_to_name' => '',
        'assigned_to_user_id' => null, 'message' => ''])],
    'categories' => ['Admin'], 'priorities' => ['normal'],
    'category_options' => [['id' => 1, 'name' => 'Admin', 'colour' => '#8067A5', 'active' => true]],
    'priority_options' => [['code' => 'normal', 'name' => 'Normal', 'colour' => '#607D98', 'behaviour' => 'standard', 'active' => true]],
    'statuses' => ['open', 'follow_up', 'waiting', 'completed'],
    'users' => [['id' => 4, 'display_name' => 'Sam Coordinator', 'username' => 'sam', 'position' => 'Administrator']],
    'month' => '2026-10', 'current_month' => '2026-10', 'previous_month' => '2026-09',
    'next_month' => null, 'month_label' => 'October 2026',
    'stats' => ['total' => 2, 'action' => 1, 'overdue' => 1, 'completed' => 1],
];
$fault = [
    'id' => 1, 'reference' => 'IT-01644', 'title' => 'Pod 3 cannot connect to the network after restarting',
    'description' => 'Network connection has been intermittent since this morning.', 'category' => 'Issue',
    'priority' => 'normal', 'component' => 'Network', 'asset_name' => 'Pod 3', 'location' => 'Control room',
    'reporter_name' => 'Jordan Example', 'assignee_name' => 'Sam Coordinator', 'status' => 'investigating',
    'source_reported_on' => null, 'created_at' => '2026-10-02T11:40:00Z', 'created_label' => '2 Oct 2026, 12:40',
    'occurred_at' => '2026-10-02T09:15:00Z', 'occurred_label' => '2 Oct 2026, 10:15',
];
$faultData = [
    'faults' => [$fault, array_replace($fault, ['id' => 2, 'reference' => 'IT-01645', 'category' => 'Suggestion',
        'reporter_name' => 'Morgan & Team <import>', 'assignee_name' => '', 'status' => 'open',
        'source_reported_on' => '2026-09-30', 'description' => $fault['title'], 'occurred_at' => null, 'occurred_label' => null,
        'asset_name' => implode(', ', array_map(static fn (int $pod): string => "Pod $pod", range(1, 10))), 'asset_label' => 'All Pods'])],
    'can_manage' => true, 'categories' => ['Issue', 'Suggestion'],
    'timezone' => 'Europe/London',
    'statuses' => ['open', 'investigating', 'waiting', 'resolved', 'closed'],
    'priorities' => ['low', 'normal', 'high', 'critical'],
    'components' => ['Hardware', 'Software', 'Network', 'Headset'],
    'assets' => array_map(static fn (int $pod): string => "Pod $pod", range(1, 10)),
    'month' => '2026-10', 'current_month' => '2026-10', 'previous_month' => '2026-09',
    'next_month' => null, 'month_label' => 'October 2026',
    'stats' => ['active' => 2, 'open' => 1, 'investigating' => 1, 'resolved' => 0],
];

function renderLog(string $kind, array $data): string
{
    $user = ['id' => 3, 'username' => 'test-admin', 'display_name' => 'Test Admin', 'position' => 'Administrator', 'can_manage_calls'=>true, 'can_manage_it_faults'=>true];
    if (getenv('ERC_LOGS_ROLE')==='staff') $user = ['id'=>3,'username'=>'staff','display_name'=>'Colleague','position'=>'ERC'];
    if (getenv('ERC_LOGS_ROLE')==='observer') $user = ['id'=>3,'username'=>'observer','display_name'=>'Observer','position'=>'Observer'];
    if (getenv('ERC_LOGS_DELETED')==='1') $data['deleted']=true;
    $callSettings = null;
    $callData = $faultData = $data;
    $activePage = $kind === 'calls' ? 'tools-calls' : 'tools-it';
    $pageTitle = $kind === 'calls' ? 'Call Log' : 'IT Log';
    $csrfToken = 'test-token';
    ob_start();
    include dirname(__DIR__) . '/views/' . ($kind === 'calls' ? 'call-log.php' : 'it-faults.php');
    $content = ob_get_clean();
    ob_start();
    include dirname(__DIR__) . '/views/layout.php';
    return ob_get_clean();
}

$callMarkup = renderLog('calls', $callData);
$faultMarkup = renderLog('it', $faultData);
checkLog(str_contains($callMarkup, '<span>Phone number</span><span>Entered by</span>'), 'Call list headers do not match the new columns.');
checkLog(str_contains($callMarkup, 'call-row-creator'), 'Call entrant column is missing.');
checkLog(str_contains($callMarkup, 'Not recorded'), 'Historical calls without phone numbers cannot be rendered.');
checkLog((bool) preg_match('/data-call-create-form[\s\S]*?name="caller_number"[^>]*required/', $callMarkup), 'New call phone field is not mandatory.');
checkLog((bool) preg_match('/data-call-edit-form[\s\S]*?name="caller_number"([^>]*)>/', $callMarkup, $editPhone), 'Call correction phone field is missing.');
checkLog(!str_contains($editPhone[1], 'required'), 'Historical call corrections unnecessarily require a phone number.');
checkLog(str_contains($faultMarkup, '<span>Entered by</span>'), 'IT log entrant column is missing.');
checkLog(str_contains($faultMarkup, 'datetime="2026-10-02T09:15:00Z" title="Occurred 2 Oct 2026, 10:15"')
    && str_contains($faultMarkup, 'datetime="2026-09-30" title="Reported 30 Sep 2026"'), 'The list must show the local occurrence or the date-only workbook fallback.');
checkLog(str_contains($faultMarkup, 'class="fault-asset-list">All Pods</strong>')
    && str_contains($faultMarkup, 'all pods morgan'), 'All Pods should be displayed clearly and searchable.');
checkLog(str_contains($faultMarkup, 'Morgan &amp; Team &lt;import&gt;'), 'Entrant names are not escaped.');
checkLog(str_contains($faultMarkup, 'COMPANY IT LOG') && !str_contains($faultMarkup, 'Entries reported by or assigned to you'), 'IT entries should be presented as a shared company log.');
checkLog(!str_contains($faultMarkup, 'Owner:') && !str_contains($faultMarkup, 'name="assigned_to_user_id"'), 'IT list and bulk actions must not expose Owner.');
checkLog(str_contains($callMarkup, 'name="assigned_to_user_id"'), 'Call Log follow-up owners must remain available.');
foreach ([$callMarkup,$faultMarkup] as $selectionMarkup) {
    checkLog(str_contains($selectionMarkup,'data-log-selection-panel hidden'),'Selection controls should start hidden.');
    checkLog(str_contains($selectionMarkup,'data-log-selection-control hidden'),'Row checkboxes should start hidden.');
    checkLog(!preg_match('/<button[^>]*data-log-select-row[^>]*>(?:(?!<\/button>).)*<input/s',$selectionMarkup),'A selection checkbox was nested inside a row button.');
}

if (getenv('ERC_LOGS_FIXTURE') === '1') {
    echo json_encode(['calls' => $callMarkup, 'it' => $faultMarkup, 'call' => $call, 'fault' => $fault], JSON_THROW_ON_ERROR);
} else {
    echo "Call phone validation, historical compatibility, entrant attribution and rendered log checks passed.\n";
}
