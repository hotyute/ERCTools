<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli-server'||!getenv('ERC_PFILE_TEST_DB'))exit(1);
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);if(str_starts_with($path,'/assets/'))return false;
require __DIR__.'/personal-files-fixture.php';require dirname(__DIR__).'/src/PersonalFileRoutes.php';
$user=$actors[(int)($_SERVER['HTTP_X_TEST_USER']??1)]??$actors[4];
function hub_personal_files():ERCHub\PersonalFileRepository{return $GLOBALS['repo'];}
function hub_json(array $value,int $status=200):never{http_response_code($status);header('Content-Type: application/json');echo json_encode($value,JSON_THROW_ON_ERROR);exit;}
function hub_json_input():array{return json_decode(file_get_contents('php://input'),true,32,JSON_THROW_ON_ERROR)?:[];}
function e(mixed $value):string{return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function hub_url(string $path):string{return $path;}
function hub_asset_url(string $path):string{return '/assets/'.$path;}
try{
    if(str_starts_with($path,'/api/'))hub_personal_file_api($path,$_SERVER['REQUEST_METHOD'],$user);
    if(!ERCHub\PersonalFileRepository::canView($user)){http_response_code(403);exit('Access Denied');}
    if(preg_match('#^/admin/p-files/(\d+)/print$#',$path,$match)){$personalFile=$repo->export((int)$match[1],$user,'printed');require dirname(__DIR__).'/views/personal-file-print.php';exit;}
    $personalData=$repo->overview($user);
?><!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>P-Files</title><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/personal-files.css"></head><body data-user-id="<?= (int)$user['id'] ?>" data-notifications-live="0" data-session-idle-minutes="0"><div class="app-shell"><aside class="sidebar"><h2>ERC Hub</h2></aside><main class="main-area"><header class="topbar"><h1>P-Files</h1></header><?php require dirname(__DIR__).'/views/personal-files.php';?></main></div><div class="toast-stack" data-toast-stack></div><script src="/assets/app.js"></script><script src="/assets/personal-files.js"></script></body></html><?php
}catch(InvalidArgumentException $e){hub_json(['ok'=>false,'error'=>$e->getMessage()],422);}
