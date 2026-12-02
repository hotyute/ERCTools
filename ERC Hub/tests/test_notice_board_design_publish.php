<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/PortalSettingsRepository.php';

use ERCHub\PortalSettingsRepository;

// Translate MySQL-only syntax so the design-only transaction
// can be checked without a live database or any notice/content tables.
$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query);
        $query = str_replace(' FOR UPDATE', '', $query);
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE hub_portal_settings (
    setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL,
    updated_by_user_id INTEGER, updated_at TEXT
)');
$db->exec('CREATE TABLE hub_site_edit_audit (
    action TEXT, target_key TEXT, previous_value TEXT, new_value TEXT,
    actor_user_id INTEGER, actor_username TEXT
)');

$settings = new PortalSettingsRepository($db);
$admin = ['id' => 7, 'username' => 'test-admin', 'position' => 'Administrator'];
if ($settings->noticeBoardLiveLayout() !== 'classic') {
    throw new RuntimeException('The original design should be live by default.');
}
try {
    $settings->publishNoticeBoardDesign('classic', 'old-preview', $admin);
    throw new RuntimeException('An unreviewed candidate design was published.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'Playground design changed')) throw $error;
}
$result = $settings->publishNoticeBoardDesign('classic', PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT, $admin);
if ($result['live_layout'] !== PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT
    || $settings->noticeBoardLiveLayout() !== $result['live_layout']) {
    throw new RuntimeException('Publishing did not make the candidate design live.');
}
$audit = $db->query('SELECT action, previous_value, new_value FROM hub_site_edit_audit')->fetchAll(PDO::FETCH_ASSOC);
if (count($audit) !== 1 || $audit[0]['action'] !== 'notice_board_design_published'
    || $audit[0]['previous_value'] !== 'classic' || $audit[0]['new_value'] !== $result['live_layout']) {
    throw new RuntimeException('The design publication was not audited correctly.');
}

try {
    $settings->publishNoticeBoardDesign('classic', PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT, $admin);
    throw new RuntimeException('A stale publication was not rejected.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'changed in another session')) throw $error;
}
try {
    $settings->publishNoticeBoardDesign($result['live_layout'], PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT, ['id' => 8, 'position' => 'Staff']);
    throw new RuntimeException('A non-administrator published a design.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'Only Administrators')) throw $error;
}
if ((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() !== 1) {
    throw new RuntimeException('A rejected publication made a database change.');
}

// Sites that already published the first experiment must keep it until this revision is chosen.
$db->exec("UPDATE hub_portal_settings SET setting_value = 'combined-v1' WHERE setting_key = 'notice_board_live_layout'");
if ($settings->noticeBoardLiveLayout() !== 'combined-v1') {
    throw new RuntimeException('The previously published revision was not preserved.');
}
$upgraded = $settings->publishNoticeBoardDesign('combined-v1', PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT, $admin);
if ($upgraded['live_layout'] !== 'combined-v3' || $settings->noticeBoardLiveLayout() !== 'combined-v3') {
    throw new RuntimeException('The previous design could not be upgraded to the current candidate.');
}
$db->exec("UPDATE hub_portal_settings SET setting_value = 'combined-v2' WHERE setting_key = 'notice_board_live_layout'");
if ($settings->noticeBoardLiveLayout() !== 'combined-v2'
    || $settings->publishNoticeBoardDesign('combined-v2', PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT, $admin)['live_layout'] !== 'combined-v3') {
    throw new RuntimeException('The compact header design could not be upgraded to the current candidate.');
}

$columns = $settings->publishNoticeBoardDesign(
    'combined-v3', PortalSettingsRepository::NOTICE_BOARD_CLASSIC_COLUMNS_LAYOUT, $admin
);
if ($columns['live_layout'] !== 'columns-v1' || $settings->noticeBoardLiveLayout() !== 'columns-v1') {
    throw new RuntimeException('The Classic column view could not be published.');
}
try {
    $settings->publishNoticeBoardDesign('columns-v1', PortalSettingsRepository::NOTICE_BOARD_CLASSIC_COLUMNS_LAYOUT, $admin);
    throw new RuntimeException('The already-live Classic view was published again.');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), 'already live')) throw $error;
}
$standard = $settings->publishNoticeBoardDesign('columns-v1', PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT, $admin);
if ($standard['live_layout'] !== 'combined-v3' || $settings->noticeBoardLiveLayout() !== 'combined-v3') {
    throw new RuntimeException('Publishing the standard view did not restore it from Classic.');
}
$lastAudit = $db->query('SELECT previous_value, new_value FROM hub_site_edit_audit ORDER BY rowid DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
if ($lastAudit['previous_value'] !== 'columns-v1' || $lastAudit['new_value'] !== 'combined-v3') {
    throw new RuntimeException('The return from Classic to Standard was not audited.');
}

echo "Notice Board design publication checks passed.\n";
