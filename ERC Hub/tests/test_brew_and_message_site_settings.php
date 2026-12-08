<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/PortalSettingsRepository.php';

use ERCHub\PortalSettingsRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(' FOR UPDATE', '', $query);
        $query = preg_replace(
            '/ON DUPLICATE KEY UPDATE.*$/s',
            'ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, '
                . 'updated_by_user_id = excluded.updated_by_user_id, updated_at = CURRENT_TIMESTAMP',
            $query
        );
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
$admin = ['id' => 1, 'username' => 'admin', 'position' => 'Administrator'];
$reader = ['id' => 2, 'username' => 'reader', 'position' => 'ERC'];

if ($settings->brewFundSettings() !== [
    'brew_quick_entry_model_enabled' => '1', 'brew_visible_check_count' => '5',
]) {
    throw new RuntimeException('The Brew Fund site defaults changed unexpectedly.');
}
foreach ([0, 51] as $invalidCount) {
    try {
        $settings->saveBrewFundSettings(['brew_visible_check_count' => $invalidCount], $admin);
        throw new RuntimeException('An invalid count preview limit was accepted.');
    } catch (InvalidArgumentException) {
    }
}
try {
    $settings->saveBrewFundSettings(['brew_visible_check_count' => 5], $reader);
    throw new RuntimeException('A non-administrator changed Brew Fund site settings.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A non-administrator changed Brew Fund site settings.') throw $error;
}

$settings->saveBrewFundSettings([
    'brew_quick_entry_model_enabled' => false,
    'brew_visible_check_count' => 8,
], $admin);
if ($settings->brewFundSettings() !== [
    'brew_quick_entry_model_enabled' => '0', 'brew_visible_check_count' => '8',
]) {
    throw new RuntimeException('Brew Fund site settings were not persisted.');
}

$messagePayload = [
    'message_image_uploads_enabled' => true,
    'message_image_max_mb' => 30,
    'message_image_expiry_hours' => 48,
    'message_link_previews' => true,
];
$settings->savePrivateMessageSettings($messagePayload, $admin);
if ($settings->privateMessageSettings()['message_image_max_mb'] !== '30') {
    throw new RuntimeException('The 30 MB private attachment limit was not persisted.');
}
$noticeSettings = [
    'notice_title_display_length' => 30,
    'notice_body_font_size' => 15,
    'notice_default_display_period' => 'week',
    'notice_default_audience' => 'all',
    'notice_card_density' => 'compact',
    'notice_posts_bold' => true,
    'notice_link_previews' => true,
    'notice_priority_ordering' => true,
    'notice_attachments_enabled' => false,
    'notice_attachment_max_mb' => 10,
    'notice_attachment_expiry_hours' => 24,
];
$settings->saveNoticeBoardSettings($noticeSettings, $admin);
if ($settings->noticeBoardSettings()['notice_attachments_enabled'] !== '0'
    || $settings->noticeBoardSettings()['notice_attachment_max_mb'] !== '10'
    || $settings->noticeBoardSettings()['notice_attachment_expiry_hours'] !== '24') {
    throw new RuntimeException('Notice attachment settings were not persisted.');
}
try {
    $settings->saveNoticeBoardSettings(array_replace($noticeSettings, ['notice_attachment_max_mb' => 30.5]), $admin);
    throw new RuntimeException('An invalid Notice Board attachment size was accepted.');
} catch (InvalidArgumentException) {
}
try {
    $settings->savePrivateMessageSettings([
        'message_image_max_mb' => 30.5, 'message_image_expiry_hours' => 48,
    ], $admin);
    throw new RuntimeException('An attachment limit above 30 MB was accepted.');
} catch (InvalidArgumentException) {
}

if ((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() !== 6) {
    throw new RuntimeException('Brew Fund and attachment setting changes were not audited.');
}

$checkPolicy = static function (string $delete, string $edit) use ($settings): void {
    $policy = $settings->privateMessageSettings();
    if ($policy['message_allow_delete'] !== $delete || $policy['message_allow_edit'] !== $edit) {
        throw new RuntimeException('Message action switches did not persist independently.');
    }
};
$checkPolicy('1', '1');
$settings->savePrivateMessageSettings($messagePayload + ['message_allow_edit' => false], $admin);
$checkPolicy('1', '0');
$legacySave = $settings->savePrivateMessageSettings($messagePayload, $admin);
if ($legacySave['message_allow_edit'] !== '0') throw new RuntimeException('An older settings form reset the message policy.');
$settings->savePrivateMessageSettings($messagePayload + ['message_allow_delete' => false], $admin);
$checkPolicy('0', '0');
$settings->savePrivateMessageSettings($messagePayload + ['message_allow_edit' => true], $admin);
$checkPolicy('0', '1');
$settings->savePrivateMessageSettings($messagePayload + ['message_allow_delete' => true], $admin);
$checkPolicy('1', '1');
if ((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() !== 10) {
    throw new RuntimeException('Message policy changes should each be audited once; no-op saves should not be.');
}
foreach (['message_allow_edit', 'message_allow_delete'] as $key) {
    foreach (['invalid', [], null] as $invalid) {
        try {
            $settings->savePrivateMessageSettings($messagePayload + [$key => $invalid], $admin);
            throw new RuntimeException('An invalid message policy value was accepted.');
        } catch (InvalidArgumentException) {
        }
    }
}
try {
    $settings->savePrivateMessageSettings($messagePayload + ['message_allow_edit' => false], $reader);
    throw new RuntimeException('A non-administrator changed message policy.');
} catch (RuntimeException $error) {
    if ($error->getMessage() === 'A non-administrator changed message policy.') throw $error;
}
$db->exec("CREATE TRIGGER fail_policy_audit BEFORE INSERT ON hub_site_edit_audit
    WHEN NEW.target_key = 'message_allow_edit' BEGIN SELECT RAISE(ABORT, 'Audit failure'); END");
try {
    $settings->savePrivateMessageSettings($messagePayload + ['message_allow_delete' => false, 'message_allow_edit' => false], $admin);
    throw new RuntimeException('A failed policy save succeeded.');
} catch (PDOException $error) {
    if (!str_contains($error->getMessage(), 'Audit failure')) throw $error;
}
$checkPolicy('1', '1');
if ($db->inTransaction() || (int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() !== 10) {
    throw new RuntimeException('Rejected or failed policy saves left partial changes.');
}
if ($settings->privateMessageSettings()['message_groups_on_approval'] !== '0') throw new RuntimeException('Group requests must default to off.');
$settings->savePrivateMessageSettings($messagePayload + ['message_groups_on_approval' => true], $admin);
if ($settings->privateMessageSettings()['message_groups_on_approval'] !== '1') throw new RuntimeException('The group approval switch did not save.');
$settings->savePrivateMessageSettings($messagePayload, $admin);
if ($settings->privateMessageSettings()['message_groups_on_approval'] !== '1') throw new RuntimeException('An older settings form reset group approvals.');
$settings->savePrivateMessageSettings($messagePayload + ['message_groups_on_approval' => false], $admin);
if ($settings->privateMessageSettings()['message_groups_on_approval'] !== '0'
    || (int) $db->query("SELECT COUNT(*) FROM hub_site_edit_audit WHERE target_key = 'message_groups_on_approval'")->fetchColumn() !== 2) throw new RuntimeException('Group approval settings were not persisted/audited independently.');
echo "Brew Fund and private-message site settings checks passed.\n";

$badgeSetting = 'event_calendar_show_rota_badges_without_access';
$linkSetting = 'event_calendar_allow_manager_rota_links';
$strippedSetting = 'event_calendar_allow_stripped_access';
if ($settings->eventCalendarSettings() !== [$badgeSetting => '1', $linkSetting => '1', $strippedSetting => '0']) {
    throw new RuntimeException('Stripped access must start off and preserve the existing Calendar defaults.');
}
$settings->saveEventCalendarSettings([$badgeSetting => false, $linkSetting => true], $admin);
$settings->saveEventCalendarSettings([$badgeSetting => false, $linkSetting => false], $admin);
$settings->saveEventCalendarSettings([$badgeSetting => false, $linkSetting => false], $admin);
try {
    $settings->saveEventCalendarSettings([$badgeSetting => true, $linkSetting => 'invalid'], $admin);
    throw new LogicException('An invalid Event Calendar switch was accepted.');
} catch (InvalidArgumentException) {
}
try {
    $settings->saveEventCalendarSettings([$badgeSetting => true, $linkSetting => true], $reader);
    throw new LogicException('A non-administrator changed Event Calendar settings.');
} catch (RuntimeException) {
}
if ($settings->eventCalendarSettings() !== [$badgeSetting => '0', $linkSetting => '0', $strippedSetting => '0']
    || (int) $db->query("SELECT COUNT(*) FROM hub_site_edit_audit WHERE action = 'event_calendar_setting_updated'")->fetchColumn() !== 2) {
    throw new RuntimeException('Event Calendar settings did not persist and audit independently.');
}
$settings->saveEventCalendarSettings([$badgeSetting => true, $linkSetting => false, $strippedSetting => true], $admin);
$expected = [$badgeSetting => '0', $linkSetting => '0', $strippedSetting => '1'];
if ($settings->eventCalendarSettings() !== $expected
    || $settings->saveEventCalendarSettings([$badgeSetting => true, $linkSetting => false], $admin) !== $expected) {
    throw new RuntimeException('Stripped access must turn off the badges-only switch, including after an older form saves.');
}
$settings->saveEventCalendarSettings([$badgeSetting => true, $linkSetting => false, $strippedSetting => false], $admin);
if ($settings->eventCalendarSettings() !== [$badgeSetting => '1', $linkSetting => '0', $strippedSetting => '0']) {
    throw new RuntimeException('The badges-only switch must be usable again when stripped access is disabled.');
}
echo "Event Calendar site settings checks passed.\n";

$viewerKey = 'schematic_viewer_enabled';
$siteAdmin = $reader + ['can_site_admin' => true];
if (!$settings->schematicViewerEnabled() || $settings->siteSettings()[$viewerKey] !== '1') {
    throw new RuntimeException('Schematic Viewer must default to on.');
}
foreach ([$admin, $reader, array_replace($siteAdmin, ['position' => 'Observer'])] as $denied) {
    try {
        $settings->saveSchematicViewerSetting('0', $denied);
        throw new LogicException('An account without Site Admin access could switch off Schematic Viewer.');
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 403) throw $error;
    }
}
try {
    $settings->saveSchematicViewerSetting('invalid', $siteAdmin);
    throw new LogicException('An invalid Schematic Viewer setting was accepted.');
} catch (InvalidArgumentException) {
}
$settings->saveSchematicViewerSetting('0', $siteAdmin);
$settings->saveSchematicViewerSetting('0', $siteAdmin);
$settings->saveSiteSettings([
    'portal_name' => 'Test Hub', 'workspace_label' => 'Workspace', 'organisation_label' => 'Organisation', 'status_message' => 'Connected',
], $admin);
if ($settings->schematicViewerEnabled() || $settings->siteSettings()[$viewerKey] !== '0') {
    throw new RuntimeException('The Site Admin switch did not stay off across a Site Settings save.');
}
$settings->saveSchematicViewerSetting('1', $siteAdmin);
$viewerAudit = $db->query("SELECT previous_value, new_value, actor_user_id FROM hub_site_edit_audit
    WHERE target_key = 'schematic_viewer_enabled' ORDER BY rowid")->fetchAll(PDO::FETCH_NUM);
if (!$settings->schematicViewerEnabled() || $viewerAudit !== [['1', '0', 2], ['0', '1', 2]]) {
    throw new RuntimeException('The Site Admin switch did not restore access and audit only actual changes.');
}
echo "Schematic Viewer Site Admin switch checks passed.\n";

$offsetSetting = 'hours_tracker_offset_peer_balances';
if ($settings->hoursTrackerSettings() !== [$offsetSetting => '1']) {
    throw new RuntimeException('Peer offsets must start on.');
}
try {
    $settings->saveHoursTrackerSettings([$offsetSetting => false], $reader);
    throw new LogicException('A non-administrator changed the Hours Tracker switch.');
} catch (RuntimeException) {
}
foreach ([[], [$offsetSetting => 'invalid']] as $invalid) {
    try {
        $settings->saveHoursTrackerSettings($invalid, $admin);
        throw new LogicException('An invalid Hours Tracker switch was accepted.');
    } catch (InvalidArgumentException) {
    }
}
foreach ([false, false, true] as $enabled) {
    $settings->saveHoursTrackerSettings([$offsetSetting => $enabled], $admin);
    if ($settings->hoursTrackerSettings() !== [$offsetSetting => ($enabled ? '1' : '0')]) {
        throw new RuntimeException('The Hours Tracker switch did not persist.');
    }
}
if ((int) $db->query("SELECT COUNT(*) FROM hub_site_edit_audit WHERE action = 'hours_tracker_setting_updated'")->fetchColumn() !== 2) {
    throw new RuntimeException('The Hours Tracker switch did not audit changes only.');
}
echo "Hours Tracker site settings, permissions and audit checks passed.\n";
