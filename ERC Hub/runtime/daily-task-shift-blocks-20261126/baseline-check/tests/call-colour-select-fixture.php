<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/OperationalLogSelection.php';
require_once dirname(__DIR__) . '/src/CallLogSearch.php';
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
$user = ['id' => 1, 'position' => 'Administrator', 'can_manage_call_logs' => true];
$callSettings = null;
$callData = [
    'calls' => [], 'stats' => ['total' => 0, 'action' => 0, 'overdue' => 0, 'completed' => 0], 'users' => [],
    'categories' => ['Office', 'Support'], 'priorities' => ['low', 'normal', 'high'],
    'statuses' => ['open', 'follow_up', 'waiting', 'completed'], 'month' => '2026-10', 'current_month' => '2026-10',
    'previous_month' => '2026-09', 'next_month' => null, 'month_label' => 'October 2026',
    'category_options' => [['id' => 1, 'name' => 'Office', 'colour' => '#336699', 'active' => true],
        ['id' => 2, 'name' => 'Support', 'colour' => '#A63346', 'active' => true]],
    'priority_options' => [['code' => 'low', 'name' => 'Low', 'colour' => '#397C91', 'active' => true],
        ['code' => 'normal', 'name' => 'Normal', 'colour' => '#526B78', 'active' => true],
        ['code' => 'high', 'name' => 'High', 'colour' => '#B86F18', 'active' => true]],
];
include dirname(__DIR__) . '/views/call-log.php';
