<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/ObserverAccess.php';

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return 'EO'; }

$user = ['id' => 1, 'position' => 'Administrator'];
$accountCreatorData = [
    'accounts' => [[
        'id' => 9,
        'username' => 'existing.observer',
        'display_name' => 'Existing Observer',
        'position' => 'Observer',
        'active' => true,
        'observer_modules' => ['messages'],
        'observer_message_actions' => ['send', 'edit'],
        'last_login_at' => null,
        'created_at' => '2026-09-28T09:00:00Z',
    ]],
    'history' => [],
    'stats' => ['total' => 1, 'active' => 1, 'inactive' => 0, 'administrators' => 0],
    'positions' => ['Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'],
    'observer_modules' => ERCHub\ObserverAccess::MODULES,
    'observer_message_actions' => ERCHub\ObserverAccess::MESSAGE_ACTIONS,
    'password_iterations' => 150000,
    'current_user_id' => 1,
];
include dirname(__DIR__) . '/views/account-creator.php';
