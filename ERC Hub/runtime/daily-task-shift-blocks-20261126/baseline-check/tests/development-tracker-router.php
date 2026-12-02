<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server' || !getenv('ERC_DEV_TEST_DB')) exit(1);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) return false;
require __DIR__ . '/development-tracker-fixture.php';
$user = $actors[(int) ($_SERVER['HTTP_X_TEST_USER'] ?? 1)] ?? $actors[3];
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$input = $post ? json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR) : [];
if (str_starts_with($path, '/api/')) {
    header('Content-Type: application/json');
    try {
        $result = match (true) {
            $path === '/api/development-tracker' => $post ? ['entry'=>$repo->save(null,$input,$user)] : ['data'=>$repo->overview($user,$_GET)],
            preg_match('#^/api/development-tracker/(\d+)$#D',$path,$m) === 1 => $post ? ['entry'=>$repo->save((int)$m[1],$input,$user)] : ['entry'=>$repo->detail((int)$m[1],$user)],
            preg_match('#^/api/development-tracker/(\d+)/activity$#D',$path,$m) === 1 => ['activity'=>$repo->activity((int)$m[1],$user,(int)($_GET['before']??0))],
            preg_match('#^/api/development-tracker/(\d+)/(status|tick|archive|restore|comment)$#D',$path,$m) === 1 && $post => ['entry'=>$repo->action((int)$m[1],$m[2],$input,$user)],
            default => throw new InvalidArgumentException('Unknown test route'),
        };
        echo json_encode(['ok'=>true]+$result, JSON_THROW_ON_ERROR);
    } catch (Throwable $error) { http_response_code(422); echo json_encode(['ok'=>false,'error'=>$error->getMessage()]); }
    return;
}
function e(mixed $value): string { return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function hub_url(string $path): string { return $path; }
$developmentData = $repo->overview($user); $liveRevision = 1;
?><!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><title>Development Tracker</title><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/development-tracker.css"></head><body data-user-id="<?= (int)$user['id'] ?>"><div class="app-shell"><aside class="sidebar"><a class="brand" href="/tools/development-tracker">ERC Hub</a><nav class="main-nav"><a class="active" href="/tools/development-tracker">Development Tracker</a></nav></aside><main class="main-area"><header class="topbar"><h1>Development Tracker</h1></header><?php require dirname(__DIR__).'/views/development-tracker.php'; ?></main></div><div class="toast-stack" data-toast-stack></div><script src="/assets/app.js"></script><script src="/assets/development-tracker.js"></script></body></html>
