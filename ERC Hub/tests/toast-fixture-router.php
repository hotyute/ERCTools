<?php
declare(strict_types=1);

// Serve only this isolated UI harness and its shared assets on loopback.
if (PHP_SAPI !== 'cli-server') exit(64);
$root = dirname(__DIR__);
$allowed = [
    '/tests/toast-layer-harness.html' => ['tests/toast-layer-harness.html', 'text/html; charset=utf-8'],
    '/public/assets/app.css' => ['public/assets/app.css', 'text/css; charset=utf-8'],
    '/public/assets/app.js' => ['public/assets/app.js', 'application/javascript; charset=utf-8'],
];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($_SERVER['REQUEST_METHOD'] !== 'GET' || !isset($allowed[$path])) {
    http_response_code(404);
    exit;
}
[$file, $type] = $allowed[$path];
header('Content-Type: ' . $type);
header('Cache-Control: no-store');
readfile($root . '/' . $file);
