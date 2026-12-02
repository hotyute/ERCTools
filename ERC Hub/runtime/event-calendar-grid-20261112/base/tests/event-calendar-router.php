<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server' || !getenv('ERC_EVENT_TEST_DB')) exit(1);
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
if(str_starts_with($path,'/assets/'))return false;
require __DIR__.'/event-calendar-fixture.php';
$actor=(int)($_SERVER['HTTP_X_TEST_USER']??1);
$user=match($actor){2=>$staff,3=>$observer,4=>array_replace($manager,['can_edit_rota'=>false]),5=>$staff+['can_write_event_calendar'=>true],default=>$manager};
$post=$_SERVER['REQUEST_METHOD']==='POST';
$input=$post?json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR):[];
if(str_starts_with($path,'/api/')){
    header('Content-Type: application/json');
    try{
        $from=(string)($_GET['from']??'2026-09-28');$to=(string)($_GET['to']??'2026-11-08');
        $response=match(true){
            $path==='/api/test/rota-days'=>['days'=>$repo->rotaDays($user,$from,$to)],
            $path==='/api/event-calendar'&&!$post=>['data'=>$repo->overview($user,$from,$to,($_GET['deleted']??'')==='1')],
            $path==='/api/event-calendar'&&$post=>['event'=>$repo->save(null,$input,$user)],
            preg_match('#^/api/event-calendar/(\d+)$#D',$path,$m)===1=>$post?['event'=>$repo->save((int)$m[1],$input,$user)]:['event'=>$repo->detail((int)$m[1],$user)],
            preg_match('#^/api/event-calendar/(\d+)/(delete|restore|rota)$#D',$path,$m)===1&&$post=>['event'=>$m[2]==='rota'?$repo->linkRota((int)$m[1],$input,$user):$repo->archive((int)$m[1],$input,$user,$m[2]==='restore')],
            preg_match('#^/api/event-calendar/categories(?:/(\d+))?$#D',$path,$m)===1&&$post=>['categories'=>$repo->saveCategory(isset($m[1])?(int)$m[1]:null,$input,$user)],
            default=>throw new InvalidArgumentException('Unknown fixture endpoint '.$path),
        };
        echo json_encode(['ok'=>true]+$response,JSON_THROW_ON_ERROR);
    }catch(Throwable $error){http_response_code(422);echo json_encode(['ok'=>false,'error'=>$error->getMessage()]);}
    return;
}
function e(mixed $v):string{return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hub_url(string $v):string{return $v;}
$selected=(string)($_GET['date']??'2026-10-22');
$first=(new DateTimeImmutable($selected))->modify('first day of this month')->modify('monday this week');
$last=(new DateTimeImmutable($selected))->modify('last day of this month')->modify('sunday this week');
$calendarData=$repo->overview($user,$first->format('Y-m-d'),$last->format('Y-m-d'));
$calendarData['today']='2026-10-22';$calendarData['selected_date']=$selected;$liveRevision=1;
?><!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Event Calendar fixture</title><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/event-calendar.css"></head><body data-user-id="<?= $user['id'] ?>" data-session-idle-minutes="0"><div class="app-shell"><aside class="sidebar"><a class="brand" href="/tools/event-calendar">ERC Hub</a><nav class="main-nav"><a href="/tools/event-calendar" class="active">Event Calendar</a></nav></aside><main class="main-area"><header class="topbar"><h1>Event Calendar</h1></header><?php require dirname(__DIR__).'/views/event-calendar.php'; ?></main></div><div class="toast-stack" data-toast-stack></div><script src="/assets/app.js"></script><script src="/assets/event-calendar-shared.js"></script><script src="/assets/event-calendar.js"></script></body></html>
