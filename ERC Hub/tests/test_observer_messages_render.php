<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/ObserverAccess.php';

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return 'LT'; }

function renderObserverMessages(array $actions, bool $observer = true, bool $administrator = false, array $recipients = []): string
{
    $user = [
        'id' => 7,
        'position' => $observer ? 'Observer' : ($administrator ? 'Administrator' : 'ERC'),
        'observer_modules' => $observer ? ['messages'] : [],
        'observer_message_actions' => $actions,
    ];
    $messageData = [
        'conversations' => [[
            'id' => 42,
            'other_initials' => 'LT',
            'other_name' => 'Leroy',
            'other_username' => 'leroy',
            'other_user_id' => 8,
            'other_position' => 'ERC',
            'other_avatar_colour' => '',
            'last_message' => 'Hello',
            'last_message_at' => '2026-09-28T09:00:00Z',
            'unread_count' => 0,
        ]],
        'users' => $recipients,
        'unread_count' => 0,
        'image_settings' => ['enabled' => true, 'max_bytes' => 5 * 1024 * 1024],
        'link_previews_enabled' => true,
        'open_report_count' => $administrator ? 1 : 0,
    ];
    $initialConversationId = 42;
    $messageLiveChannel = 'messages-7';
    $liveRevision = 1;
    ob_start();
    include dirname(__DIR__) . '/views/messages.php';
    return (string) ob_get_clean();
}

$fixture = getenv('ERC_OBSERVER_MESSAGE_FIXTURE');
if ($fixture !== false && $fixture !== '') {
    if ($fixture === 'bulk') {
        echo renderObserverMessages([], false, false, [
            ['id' => 8, 'username' => 'leroy', 'display_name' => 'Leroy', 'position' => 'ERC'],
            ['id' => 9, 'username' => 'mick', 'display_name' => 'Mick', 'position' => 'ERC'],
            ['id' => 10, 'username' => 'jeff', 'display_name' => 'Jeff Hall', 'position' => 'Administrator'],
        ]);
        exit;
    }
    if ($fixture === 'admin') {
        echo renderObserverMessages([], false, true);
        exit;
    }
    $actions = match ($fixture) {
        'view' => [],
        'send' => ['send'],
        'edit' => ['edit'],
        'delete' => ['delete'],
        'full' => ['start', 'send', 'edit', 'delete'],
        default => throw new RuntimeException('Unknown message fixture.'),
    };
    echo renderObserverMessages($actions);
    exit;
}

$view = renderObserverMessages([]);
if (str_contains($view, 'data-message-selection-toggle') || str_contains(renderObserverMessages(['edit']), 'data-message-selection-toggle')
    || !str_contains(renderObserverMessages(['send']), 'data-message-selection-toggle')
    || !str_contains(renderObserverMessages(['delete']), 'data-message-selection-toggle')) {
    throw new RuntimeException('Message selection controls do not follow Observer action permissions.');
}
if (str_contains($view, 'data-new-message') || str_contains($view, 'data-message-composer')
    || str_contains($view, 'data-compose-dialog') || str_contains($view, 'data-thread-delete')
    || !str_contains($view, 'data-message-can-send="0"')) {
    throw new RuntimeException('View-only Observer messaging exposes write controls.');
}
$send = renderObserverMessages(['send']);
if (!str_contains($send, 'data-message-composer') || str_contains($send, 'data-new-message')
    || str_contains($send, 'data-thread-delete')) {
    throw new RuntimeException('Send-only Observer messaging rendered the wrong controls.');
}
$edit = renderObserverMessages(['edit']);
if (!str_contains($edit, 'data-message-composer') || str_contains($edit, 'data-new-message')
    || str_contains($edit, 'data-thread-delete')) {
    throw new RuntimeException('Edit-only Observer messaging rendered the wrong controls.');
}
$delete = renderObserverMessages(['delete']);
if (!str_contains($delete, 'data-thread-delete') || !str_contains($delete, 'data-thread-clear')
    || str_contains($delete, 'data-message-composer')) {
    throw new RuntimeException('Delete-only Observer messaging rendered the wrong controls.');
}
$full = renderObserverMessages(['start', 'send', 'edit', 'delete']);
if (!str_contains($full, 'data-new-message') || !str_contains($full, 'data-compose-dialog')
    || !str_contains($full, 'data-message-composer') || !str_contains($full, 'data-thread-delete')) {
    throw new RuntimeException('Full Observer messaging did not render all enabled controls.');
}
$standard = renderObserverMessages([], false);
if (!str_contains($standard, 'data-new-message') || !str_contains($standard, 'data-message-composer')) {
    throw new RuntimeException('Ordinary user messaging controls regressed.');
}
$adminView = renderObserverMessages([], false, true);
if (!str_contains($adminView, 'data-open-message-admin') || !str_contains($adminView, 'data-message-admin-tab="group-requests"')
    || !str_contains($adminView, 'data-message-admin-tab="groups"') || !str_contains($adminView, 'data-group-delete-section')
    || !str_contains($adminView, 'data-message-admin-tab="reports"') || str_contains($adminView, 'data-open-group-requests')
    || str_contains($adminView, 'data-open-reports') || str_contains($adminView, 'data-reports-dialog')) {
    throw new RuntimeException('Private Messages admin tools were not consolidated into one tabbed popup.');
}
foreach ([$view, $send, $edit, $delete, $full, $standard] as $nonAdmin) {
    if (str_contains($nonAdmin, 'data-open-message-admin') || str_contains($nonAdmin, 'data-message-admin-dialog')
        || str_contains($nonAdmin, 'data-message-admin-tab') || str_contains($nonAdmin, 'data-reports-list') || str_contains($nonAdmin, 'data-group-delete-section')) {
        throw new RuntimeException('Private Messages admin controls leaked to a non-administrator.');
    }
    if (!str_contains($nonAdmin, 'My Group Requests')) throw new RuntimeException('Personal request status was removed.');
}

echo "Observer messaging render checks passed.\n";
