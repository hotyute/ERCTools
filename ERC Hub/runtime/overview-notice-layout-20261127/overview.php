<?php

declare(strict_types=1);

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hub_url(string $path = '/'): string { return $path; }
function hub_path(): string { return '/dashboard'; }
function hub_asset_url(string $asset): string { return '/assets/' . $asset; }
function hub_initials(array $user): string { return $user['initials']; }
function hub_avatar_style(array $user): string { return ''; }

date_default_timezone_set('Europe/London');
$root = dirname(__DIR__, 2);
$user = ['id' => 1, 'username' => 'test', 'display_name' => 'Test User', 'initials' => 'TU', 'position' => 'ERC'];
$activePage = 'dashboard';
$pageTitle = 'Overview';
$todaysShifts = $recentChanges = [];
$sessionIdleMinutes = 0;
$noticeTaxonomy = [
    'categories' => [
        ['name' => 'Operations', 'background' => '#00479b', 'text' => '#ffffff'],
        ['name' => 'Travel', 'background' => '#4c4745', 'text' => '#ffffff'],
        ['name' => 'Team', 'background' => '#ff1818', 'text' => '#ffffff'],
    ],
    'priorities' => [
        ['code' => 'important', 'accent' => '#c58013', 'background' => '#b96b00', 'text' => '#ffffff'],
    ],
];
$notices = [
    ['category' => 'Operations', 'body' => 'Please check the current operational handover before starting the morning call. Add a note when there are outstanding actions so the incoming team can pick them up.'],
    ['category' => 'Travel', 'priority' => 'important', 'body' => 'The latest itinerary includes changes to the pickup points and the departure time. Check the updated details before sending confirmation to the team.'],
    ['category' => 'Operations', 'title' => 'Update for the night shift', 'body' => 'Check the details in the handover before making any changes. Add a brief note about anything that needs to carry over to the morning.'],
    ['category' => 'Operations', 'body' => 'Please have a look at the latest operational checklist before the end of the shift.'],
    ['category' => 'Team', 'title' => 'Travel update', 'body' => 'Travel guidance has been updated.'],
    ['category' => 'General', 'body' => 'The latest software updates are complete. Please report any issues using the usual form.'],
];
$latestNotices = [];
foreach (array_slice($notices, 0, (int) ($argv[1] ?? 6)) as $index => $notice) {
    $latestNotices[] = $notice + [
        'month' => '2026-11', 'id' => $index + 1, 'created_at' => sprintf('2026-11-%02d 12:00:00', 26 - $index),
        'title' => '', 'priority' => 'normal', 'is_required' => false, 'is_read' => false, 'pinned' => false,
    ];
}
ob_start();
require $root . '/views/dashboard.php';
$content = ob_get_clean();
require $root . '/views/layout.php';
