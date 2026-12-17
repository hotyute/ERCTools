<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server' || !getenv('ERC_EVENT_TEST_DB')) exit(1);
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(str_starts_with($path,'/assets/'))return false;
require __DIR__.'/event-calendar-fixture.php';
require_once dirname(__DIR__) . '/src/PermissionRepository.php';
$actor=(int)($_SERVER['HTTP_X_TEST_USER']??1);
$user=match($actor){2=>$staff,3=>$observer,4=>array_replace($manager,['can_edit_rota'=>false]),5=>$staff+['can_write_event_calendar'=>true],
    6=>$staff+['disabled_modules'=>['event_calendar']],7=>$staff+['disabled_modules'=>['event_calendar','rota']],default=>$manager};
$user += ['display_name' => 'Calendar Tester'];
$method=$_SERVER['REQUEST_METHOD'];
$post=$method==='POST';
if (in_array($actor, [6, 7], true)) {
    $repo = new ERCHub\EventCalendarRepository($db, showRotaBadgesWithoutAccess: false, allowStrippedCalendarAccess: true);
}
$strippedRead = $repo->canViewStripped($user) && ERCHub\EventCalendarRepository::isStrippedReadRequest($path, $method, $_GET);
if (!$strippedRead && !ERCHub\PermissionRepository::allowsRankAccess($user, $path, $_GET)) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo '{"ok":false,"error":"Calendar access is turned off."}';
    return;
}
$input=$post?json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR):[];
$liveRevision = (int) $db->query("SELECT revision FROM hub_live_revisions WHERE channel = 'event-calendar'")->fetchColumn();
if ($path === '/api/live/stream') {
    header('Content-Type: text/event-stream');
    header('Cache-Control: no-cache');
    // The fixture server handles one request at a time, so return the revision and reconnect.
    echo "retry: 350\n\n";
    if (($_GET['channel'] ?? '') === 'event-calendar'
        && $liveRevision > max((int) ($_GET['since'] ?? 0), (int) ($_SERVER['HTTP_LAST_EVENT_ID'] ?? 0))) {
        echo "id: $liveRevision\nevent: module\ndata: " . json_encode(['revision' => $liveRevision]) . "\n\n";
    }
    return;
}
if(str_starts_with($path,'/api/')){
    header('Content-Type: application/json');
    try{
        $from=(string)($_GET['from']??'2026-09-28');$to=(string)($_GET['to']??'2026-11-08');
        $response=match(true){
            $path==='/api/live/revision'=>['revision'=>($_GET['channel'] ?? '') === 'event-calendar' ? $liveRevision : 0],
            $path==='/api/test/rota-days'=>['days'=>$repo->rotaDays($user,$from,$to)],
            $path==='/api/event-calendar'&&!$post=>['data'=>$repo->overview($user,$from,$to,($_GET['deleted']??'')==='1')],
            $path==='/api/event-calendar'&&$post=>['event'=>$repo->save(null,$input,$user)],
            preg_match('#^/api/event-calendar/(\d+)$#D',$path,$m)===1=>$post?['event'=>$repo->save((int)$m[1],$input,$user)]:['event'=>$repo->detail((int)$m[1],$user,$_GET['occurrence_date']??null)],
            preg_match('#^/api/event-calendar/(\d+)/(delete|restore|rota)$#D',$path,$m)===1&&$post=>['event'=>$m[2]==='rota'?$repo->linkRota((int)$m[1],$input,$user):$repo->archive((int)$m[1],$input,$user,$m[2]==='restore')],
            preg_match('#^/api/event-calendar/categories(?:/(\d+))?$#D',$path,$m)===1&&$post=>['categories'=>$repo->saveCategory(isset($m[1])?(int)$m[1]:null,$input,$user)],
            default=>throw new InvalidArgumentException('Unknown fixture endpoint '.$path),
        };
        echo json_encode(['ok'=>true]+$response,JSON_THROW_ON_ERROR);
    }catch(Throwable $error){http_response_code(422);echo json_encode(['ok'=>false,'error'=>$error->getMessage()]);}
    return;
}
function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hub_path(): string { return $GLOBALS['path']; }
function hub_url(string $v = '/'): string { return $v; }
function hub_asset_url(string $file): string { return '/assets/' . $file; }
function hub_avatar_style(array $user): string { return ''; }
function hub_initials(mixed ...$unused): string { return 'CT'; }
$selected=(string)($_GET['date']??'2026-10-22');
$first=(new DateTimeImmutable($selected))->modify('first day of this month')->modify('monday this week');
$last=(new DateTimeImmutable($selected))->modify('last day of this month')->modify('sunday this week');
$calendarData=$repo->overview($user,$first->format('Y-m-d'),$last->format('Y-m-d'));
$calendarData['today']='2026-10-22';$calendarData['selected_date']=$selected;
$siteEditorState = ['can_edit' => $actor === 1];
$activePage = 'tools-event-calendar';
$pageTitle = 'Event Calendar';
$pageStyles = ['event-calendar.css'];
$pageScripts = ['live-module.js', 'event-calendar-shared.js', 'repeat-schedule.js', 'event-calendar.js'];
$sessionIdleMinutes = 0;
ob_start();
require dirname(__DIR__) . '/views/event-calendar.php';
$content = ob_get_clean();
require dirname(__DIR__) . '/views/layout.php';
