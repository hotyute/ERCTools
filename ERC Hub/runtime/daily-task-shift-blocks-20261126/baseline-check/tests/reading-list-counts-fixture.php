<?php
declare(strict_types=1);
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
$user = ['position' => 'Administrator', 'can_manage_training' => true];
$trainingData = ['assignments' => [], 'items' => [], 'users' => [['id' => 1, 'display_name' => 'Reader', 'username' => 'reader']],
    'staff' => [['id' => 1, 'name' => 'Reader', 'user_id' => 1, 'account_name' => 'Reader', 'account_active' => true, 'assignment_count' => 12]],
    'stats' => ['total' => 12, 'overdue' => 3, 'due_soon' => 3, 'to_read' => 3, 'current' => 3]];
foreach (['overdue', 'due_soon', 'to_read', 'current'] as $status) {
    for ($i = 0; $i < 3; $i++) {
        $trainingData['assignments'][] = ['id' => count($trainingData['assignments']) + 1, 'user_id' => 1, 'staff_id' => 1, 'staff_name' => 'Reader',
            'user_name' => 'Reader', 'title' => $status . ' reading ' . ($i + 1), 'category' => 'General',
            'status' => $status, 'sort_order' => $i, 'readings' => [], 'edition' => '', 'source_date' => null,
            'next_due_on' => null, 'first_due_on' => null, 'url' => '', 'renewal_months' => 12];
    }
}
include dirname(__DIR__) . '/views/' . (getenv('ERC_READING_COUNT_MODE') === 'admin' ? 'admin-training.php' : 'training.php');
