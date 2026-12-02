<?php
declare(strict_types=1);

// Render the real Overview template with isolated example data, never the live database.
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_initials(array $person): string { return (string) ($person['initials'] ?? 'TA'); }
function hub_avatar_style(array $person): string { return '--avatar-colour: #d9f0ea; --avatar-text: #147363;'; }

date_default_timezone_set('Europe/London');
$personal = getenv('ERC_DASHBOARD_PERSONAL_TRAIL') === '1';
$user = ['id' => 1, 'display_name' => 'Test Account', 'username' => 'test-account', 'position' => $personal ? 'ERC' : 'Administrator', 'can_edit_rota' => !$personal, 'can_manage_portal' => !$personal];
$todaysShifts = [];
$recentChanges = [];
if (getenv('ERC_DASHBOARD_EMPTY_ROTA') !== '1') {
    $codes = ['D', 'N', 'DO', 'D/SS', 'N/CS', 'TRAINING/ON-CALL', 'AT DOC', 'L', 'N', 'D/E'];
    foreach ($codes as $index => $code) {
        $todaysShifts[] = ['display_name' => $index === 5 ? 'A Longer Example Staff Name' : 'Staff Member ' . ($index + 1), 'team_label' => $index === 9 ? 'Temporary · Additional cover' : 'ERC team', 'initials' => 'T' . ($index + 1), 'display_code' => $code, 'color' => $code === 'N' ? '#ff0000' : '#ffff00', 'text_color' => '#101010', 'confirmed' => $index % 2];
    }
    $auditDates = [null, '2026-11-01', '2026-11-03', '2025-10-28', '2026-10-01', '2026-10-28', '2027-01-02', '2026-12-25'];
    $auditActions = ['calendar_category_updated', 'month_published', 'entry_saved', 'entry_saved', 'day_note_row_resized', 'entry_saved', 'entry_cleared', 'day_settings_saved'];
    for ($index = 0; $index < 8; $index++) {
        $recentChanges[] = ['action' => $auditActions[$index], 'shift_date' => $auditDates[$index],
            'summary' => match ($index) { 0 => 'Calendar category updated: Visit', 1 => 'Published rota', 4 => 'Notes row height updated',
                default => ($index === 2 ? 'Updated additional cover and shift notes for ' : 'Set the day shift for ') . 'Staff Member ' . ($index + 1) },
            'actor_username' => 'test-editor', 'created_at' => '2026-10-12T08:' . str_pad((string) (59 - $index), 2, '0', STR_PAD_LEFT) . ':00Z'];
    }
}
$latestNotices = [];
$noticeCount = filter_var(getenv('ERC_DASHBOARD_NOTICE_COUNT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 6]]);
$noticeCount = $noticeCount === false ? 6 : $noticeCount;
$noticeMonth = getenv('ERC_DASHBOARD_NOTICE_MONTH') ?: '2026-10';
for ($index = 0; $index < $noticeCount; $index++) {
    $latestNotices[] = ['id' => $index + 1, 'month' => $noticeMonth, 'created_at' => $noticeMonth . '-12T07:00:00Z', 'category' => 'General', 'priority' => 'standard', 'is_required' => false, 'is_read' => true, 'pinned' => false, 'title' => 'Example notice ' . ($index + 1), 'body' => 'An example workplace update used only to check the existing Notice Board layout.'];
}
if (getenv('ERC_DASHBOARD_NOTICE_STYLES') === '1') {
    foreach ($latestNotices as $index => &$notice) {
        $notice['id'] = 1530 - $index;
        $notice['category'] = 'Health & Safety';
        $notice['priority'] = ['normal', 'important', 'urgent'][$index % 3];
        $notice['is_required'] = true;
        $notice['is_read'] = false;
    }
    unset($notice);
}
$noticeTaxonomy = [];
if (getenv('ERC_DASHBOARD_OBSERVER') === '1') {
    require_once dirname(__DIR__) . '/src/ObserverAccess.php';
    $user['position'] = 'Observer';
    $user['observer_modules'] = ['overview', 'notices'];
    $overviewMode = true;
    require dirname(__DIR__) . '/views/observer.php';
    exit;
}
require dirname(__DIR__) . '/views/dashboard.php';
