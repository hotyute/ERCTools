<?php
declare(strict_types=1);

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }

$reminderData = [
    'timezone' => 'Europe/London',
    'users' => [
        ['id' => 1, 'display_name' => 'First recipient', 'username' => 'first'],
        ['id' => 2, 'display_name' => 'Second recipient', 'username' => 'second'],
    ],
    'schedules' => [],
];
foreach (['once', 'daily', 'weekly', 'monthly', 'every_n_days', 'yearly'] as $index => $frequency) {
    $reminderData['schedules'][] = [
        'id' => $index + 1,
        'title' => ucfirst($frequency) . ' reminder',
        'message' => 'Original reminder text.',
        'recipient_user_id' => 1,
        'recipient_name' => 'First recipient',
        'recipient_active' => true,
        'recipients' => [['id' => 1, 'name' => 'First recipient', 'username' => 'first', 'active' => true]],
        'start_at_local' => '2099-06-01T09:00',
        'end_on' => $frequency === 'yearly' ? '2104-12-31' : '2099-12-31',
        'frequency' => $frequency,
        'interval_days' => $frequency === 'every_n_days' ? 7 : 1,
        'status' => $frequency === 'weekly' ? 'paused' : 'active',
        'next_run_at' => '2099-06-01T09:00',
        'sent_count' => 0,
        'source_date' => $index === 3 ? '2099-06-01' : null,
        'source_staff_id' => $index === 3 ? 10 : null,
        'source_label' => $index === 3 ? 'Rota training' : null,
        'source_url' => $index === 3 ? '/rota?month=2099-06&focus_date=2099-06-01' : null,
    ];
}
include dirname(__DIR__) . '/views/admin-reminders.php';
