<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/ObserverAccess.php';
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_path(): string { return '/observer'; }
function hub_asset_url(string $name): string { return '/assets/' . $name; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return 'TO'; }
$user = ['id' => 7, 'username' => 'test-observer', 'display_name' => 'Test Observer', 'position' => 'Observer', 'observer_modules' => [], 'observer_message_actions' => []];
$activePage = 'observer';
$pageTitle = 'Observer';
$csrfToken = 'test-token';
$content = '<div class="page-content"><h2>Observer workspace</h2></div>';
require dirname(__DIR__) . '/views/observer-layout.php';
