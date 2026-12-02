#!/usr/bin/env php
<?php

declare(strict_types=1);

if ($argc !== 2 || !is_file($argv[1])) {
    fwrite(STDERR, "Usage: verify-live.php SERVER_CONFIG_JSON\n");
    exit(64);
}

$rawConfig = (string) file_get_contents($argv[1]);
$rawConfig = preg_replace('/^\xEF\xBB\xBF/', '', $rawConfig) ?? $rawConfig;
$config = json_decode($rawConfig, true, 32, JSON_THROW_ON_ERROR);
$parts = [];
foreach (explode(';', (string) ($config['databaseConnectionString'] ?? '')) as $part) {
    if (str_contains($part, '=')) {
        [$key, $value] = array_map('trim', explode('=', $part, 2));
        $parts[strtoupper($key)] = $value;
    }
}
$database = $parts['DATABASE'] ?? '';
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $parts['SERVER'] ?? '', $parts['PORT'] ?? '3306', $database),
    $parts['UID'] ?? '',
    $parts['PWD'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$required = [
    'hub_position_capabilities', 'hub_user_capabilities', 'hub_power_audit', 'hub_portal_settings', 'hub_user_preferences',
    'hub_account_audit',
    'hub_notifications', 'hub_custom_notification_schedules', 'hub_custom_notification_recipients', 'hub_leave_entitlements', 'hub_leave_requests',
    'hub_leave_request_periods', 'hub_leave_request_days', 'hub_leave_balance_audit', 'hub_leave_rota_changes',
    'hub_leave_hours_entries', 'hub_leave_hours_cancellations', 'hub_rota_hours_deductions',
    'hub_sentryp_tracker_entries', 'hub_sentryp_tracker_events', 'hub_sentryp_tracker_codes',
    'hub_tests', 'hub_question_bank', 'hub_test_questions', 'hub_test_assignments',
    'hub_training_items', 'hub_training_staff', 'hub_training_assignments', 'hub_training_completions',
    'hub_test_attempts', 'hub_test_attempt_questions', 'hub_test_attempt_events', 'hub_test_integrity_rules',
    'hub_notice_posts', 'hub_notice_reads', 'hub_notice_favourites', 'hub_notice_required_readers', 'hub_notice_replies', 'hub_notice_import_authors', 'hub_notice_link_previews', 'hub_notice_taxonomy', 'hub_it_faults', 'hub_it_fault_events',
    'hub_call_logs', 'hub_call_log_events', 'hub_call_log_categories', 'hub_call_log_priorities',
    'hub_message_conversations', 'hub_message_participants', 'hub_private_messages', 'hub_private_message_images',
    'hub_message_blocks', 'hub_private_message_likes', 'hub_private_message_reports',
    'hub_threat_level_deleted_checks',
    'hub_brew_fund_settings', 'hub_brew_fund_members', 'hub_brew_fund_entries', 'hub_brew_fund_receipts', 'hub_brew_fund_entry_items',
    'hub_brew_fund_contribution_periods', 'hub_brew_fund_entry_allocations',
    'hub_brew_fund_checks', 'hub_brew_fund_audit',
    'hub_appraisal_grades', 'hub_appraisal_criteria', 'hub_appraisals',
    'hub_appraisal_ratings', 'hub_appraisal_objectives', 'hub_appraisal_events',
    'hub_wording_templates', 'hub_wording_template_categories', 'hub_wording_template_versions', 'hub_wording_template_favourites',
    'hub_live_revisions',
    'rota_staff_assignments', 'rota_private_notes', 'rota_private_note_replies', 'rota_private_note_reads',
    'hub_site_content_overrides', 'hub_site_editor_settings', 'hub_site_edit_audit',
];
$placeholders = implode(',', array_fill(0, count($required), '?'));
$tables = $pdo->prepare(
    "SELECT TABLE_NAME FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ($placeholders)"
);
$tables->execute([$database, ...$required]);
$found = $tables->fetchAll(PDO::FETCH_COLUMN);
$missing = array_values(array_diff($required, $found));
if ($missing !== []) {
    throw new RuntimeException('Missing tables: ' . implode(', ', $missing));
}

$hoursPrimary = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_rota_hours_deductions' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX");
$hoursPrimary->execute([$database]);
if ($hoursPrimary->fetchAll(PDO::FETCH_COLUMN) !== ['staff_id', 'shift_date', 'entry_type']) {
    throw new RuntimeException('The shared rota hours link migration is incomplete.');
}
$applicationRoot = dirname(__DIR__, 2);
$sourceRoot = is_file($applicationRoot . '/src/NotificationRepository.php')
    ? $applicationRoot . '/src'
    : __DIR__;
require_once $sourceRoot . '/HoursTrackerRepository.php';
$hoursLinkRules = [];
$hoursLinkParams = [];
foreach (ERCHub\HoursTrackerRepository::rotaHoursModes() as $kind => $mode) {
    $types = array_filter([$mode['increase'], $mode['deduct']]);
    $typePlaceholders = implode(', ', array_fill(0, count($types), '?'));
    $hoursLinkRules[] = "(link.entry_type = ? AND h.entry_type IN ($typePlaceholders))";
    array_push($hoursLinkParams, $kind, ...$types);
}
$hoursLinks = $pdo->prepare('SELECT COUNT(*) FROM hub_rota_hours_deductions link
    JOIN hub_leave_hours_entries h ON h.id = link.hours_entry_id WHERE NOT (' . implode(' OR ', $hoursLinkRules) . ')');
$hoursLinks->execute($hoursLinkParams);
if ((int) $hoursLinks->fetchColumn() !== 0) {
    throw new RuntimeException('A rota hours link does not match its existing ledger history.');
}

$activeUsers = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE active = 1')->fetchColumn();
$currentEntitlements = (int) $pdo->query(
    'SELECT COUNT(*) FROM hub_leave_entitlements WHERE leave_year = YEAR(CURDATE())'
)->fetchColumn();
$rotaEffect = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'rota_shift_types' AND COLUMN_NAME = 'rota_effect'"
);
$rotaEffect->execute([$database]);
$rotaEffectAvailable = (int) $rotaEffect->fetchColumn() === 1;
$rotaEntryTextSize = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'rota_entries' AND COLUMN_NAME = 'text_size_px'"
);
$rotaEntryTextSize->execute([$database]);
$rotaEntryTextSizeAvailable = (int) $rotaEntryTextSize->fetchColumn() === 1;
$noticeFormatting = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_notice_posts' AND COLUMN_NAME = 'body_html'"
);
$noticeFormatting->execute([$database]);
$noticeFormattingAvailable = (int) $noticeFormatting->fetchColumn() === 1;
$noticePreviewImage = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_notice_link_previews'
       AND COLUMN_NAME IN ('image_url', 'frame_blocked')"
);
$noticePreviewImage->execute([$database]);
$noticePreviewImageAvailable = (int) $noticePreviewImage->fetchColumn() === 2;
$rotaDayColour = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'rota_day_notes' AND COLUMN_NAME = 'background_color'"
);
$rotaDayColour->execute([$database]);
$rotaDayColourAvailable = (int) $rotaDayColour->fetchColumn() === 1;
$rotaDayBlock = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'rota_day_notes' AND COLUMN_NAME = 'note_ends_on'"
);
$rotaDayBlock->execute([$database]);
$rotaDayBlockAvailable = (int) $rotaDayBlock->fetchColumn() === 1;
$userCapabilityEffect = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_user_capabilities' AND COLUMN_NAME = 'effect'"
);
$userCapabilityEffect->execute([$database]);
$userCapabilityEffectAvailable = (int) $userCapabilityEffect->fetchColumn() === 1;
$leaveConditionResponse = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_leave_requests' AND COLUMN_NAME = 'condition_responded_at'"
);
$leaveConditionResponse->execute([$database]);
$leaveConditionResponseAvailable = (int) $leaveConditionResponse->fetchColumn() === 1;
$brewCountVerification = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_brew_fund_checks'
       AND COLUMN_NAME IN ('verified_by_user_id', 'verified_at')"
);
$brewCountVerification->execute([$database]);
$brewCountVerificationAvailable = (int) $brewCountVerification->fetchColumn() === 2;
$messageClear = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_message_participants' AND COLUMN_NAME = 'cleared_through_message_id'"
);
$messageClear->execute([$database]);
$messageClearAvailable = (int) $messageClear->fetchColumn() === 1;
$messageConversationDelete = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_message_participants' AND COLUMN_NAME = 'deleted_through_message_id'"
);
$messageConversationDelete->execute([$database]);
$messageConversationDeleteAvailable = (int) $messageConversationDelete->fetchColumn() === 1;
$messageDelete = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_private_messages'
       AND COLUMN_NAME IN ('deleted_at', 'deleted_by_user_id')"
);
$messageDelete->execute([$database]);
$messageDeleteAvailable = (int) $messageDelete->fetchColumn() === 2;
$messageImages = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_private_message_images'
       AND COLUMN_NAME IN ('message_id', 'storage_name', 'mime_type', 'byte_size', 'expires_at', 'purged_at')"
);
$messageImages->execute([$database]);
$messageImagesAvailable = (int) $messageImages->fetchColumn() === 6;
$leaveShift = $rotaEffectAvailable
    ? (int) $pdo->query("SELECT COUNT(*) FROM rota_shift_types WHERE rota_effect = 'leave' AND active = 1")->fetchColumn()
    : 0;
$questionCategory = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_question_bank' AND COLUMN_NAME = 'category'"
);
$questionCategory->execute([$database]);
$questionCategoryAvailable = (int) $questionCategory->fetchColumn() === 1;
$integrityEventClassification = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_test_attempt_events'
       AND COLUMN_NAME IN ('classification', 'counts_toward_limit')"
);
$integrityEventClassification->execute([$database]);
$integrityEventClassificationAvailable = (int) $integrityEventClassification->fetchColumn() === 2;
$userInitials = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'users' AND COLUMN_NAME = 'initials'"
);
$userInitials->execute([$database]);
$userInitialsAvailable = (int) $userInitials->fetchColumn() === 1;
$requestsWithoutPeriods = (int) $pdo->query(
    'SELECT COUNT(*) FROM hub_leave_requests r
     WHERE NOT EXISTS (SELECT 1 FROM hub_leave_request_periods p WHERE p.request_id = r.id)'
)->fetchColumn();

require_once $sourceRoot . '/NotificationRepository.php';
require_once $sourceRoot . '/AccountCreatorRepository.php';
require_once $sourceRoot . '/AppraisalRepository.php';
require_once $sourceRoot . '/BrewFundRepository.php';
require_once $sourceRoot . '/CallLogRepository.php';
require_once $sourceRoot . '/LiveUpdateRepository.php';
require_once $sourceRoot . '/LinkPreviewRepository.php';
require_once $sourceRoot . '/NoticeBoardRepository.php';
require_once $sourceRoot . '/ITFaultRepository.php';
require_once $sourceRoot . '/MessageRepository.php';
require_once $sourceRoot . '/SiteEditorRepository.php';
require_once $sourceRoot . '/PermissionRepository.php';
require_once $sourceRoot . '/PortalSettingsRepository.php';
require_once $sourceRoot . '/RotaRepository.php';
require_once $sourceRoot . '/LeaveRepository.php';
require_once $sourceRoot . '/TestCentreRepository.php';
require_once $sourceRoot . '/TrainingRepository.php';
require_once $sourceRoot . '/TemplateRepository.php';
$notifications = new ERCHub\NotificationRepository($pdo);
$training = new ERCHub\TrainingRepository($pdo, $notifications, new DateTimeZone('Europe/London'), $applicationRoot . '/database/imports/training-reading-list-2026.json');
$trainingCheck = $training->adminOverview();
if (!is_array($trainingCheck['staff'] ?? null)
    || (int) $pdo->query('SELECT COUNT(*) FROM hub_training_assignments WHERE staff_id IS NULL')->fetchColumn() !== 0) {
    throw new RuntimeException('Reading List trainee roster backfill is incomplete.');
}
$accountCreator = new ERCHub\AccountCreatorRepository($pdo);
$appraisals = new ERCHub\AppraisalRepository($pdo, $notifications, 'Europe/London');
$brewFund = new ERCHub\BrewFundRepository($pdo, $notifications, 'Europe/London');
$callLog = new ERCHub\CallLogRepository($pdo, $notifications, 'Europe/London');
$liveUpdates = new ERCHub\LiveUpdateRepository($pdo);
$notices = new ERCHub\NoticeBoardRepository($pdo, $notifications, 'Europe/London');
$itFaults = new ERCHub\ITFaultRepository($pdo, $notifications);
$messages = new ERCHub\MessageRepository($pdo, $notifications);
$siteEditor = new ERCHub\SiteEditorRepository($pdo);
$permissions = new ERCHub\PermissionRepository($pdo);
$portalSettings = new ERCHub\PortalSettingsRepository($pdo);
$leave = new ERCHub\LeaveRepository($pdo, $notifications, 'Europe/London');
$tests = new ERCHub\TestCentreRepository($pdo, $notifications, 'Europe/London');
$templates = new ERCHub\TemplateRepository($pdo);
$firstUserId = (int) $pdo->query('SELECT id FROM users WHERE active = 1 ORDER BY id LIMIT 1')->fetchColumn();
$notificationCheck = $firstUserId > 0 ? $notifications->summaryForUser($firstUserId, 1) : ['unread_count' => 0, 'items' => []];
$leaveCheck = $leave->adminOverview((int) date('Y'));
$leaveRotaPreviewAvailable = count(array_filter(
    $leaveCheck['requests'],
    static fn (array $request): bool => !is_array($request['rota_preview']['days'] ?? null)
)) === 0;
$testCheck = $tests->adminOverview();
$integrityRulesAvailable = count($testCheck['integrity_rules'] ?? []) === 15
    && count(array_filter(
        $testCheck['integrity_rules'] ?? [],
        static fn (array $rule): bool => !in_array(($rule['classification'] ?? ''), ['record', 'review', 'breach'], true)
    )) === 0
    && method_exists(ERCHub\TestCentreRepository::class, 'saveIntegrityRules')
    && method_exists(ERCHub\TestCentreRepository::class, 'restoreIntegrityRules');
$administrator = $pdo->query(
    "SELECT id, position FROM users WHERE active = 1 AND position = 'Administrator' ORDER BY id LIMIT 1"
)->fetch() ?: ['id' => 0, 'position' => 'Administrator'];
$permissionCheck = $permissions->flagsFor($administrator);
$administrator = array_merge($administrator, $permissionCheck);
$appraisalCheck = $appraisals->overview($administrator, (int) date('Y'));
$templateCheck = $templates->overview($administrator);
$templateReadOnlyCheck = $templates->overview(['id' => $firstUserId, 'can_manage_templates' => false]);
$templateManagementBoundaryAvailable = empty($templateReadOnlyCheck['can_manage'])
    && count(array_filter(
        $templateReadOnlyCheck['templates'] ?? [],
        static fn (array $template): bool => !empty($template['can_edit'])
    )) === 0;
try {
    $templates->create([], ['id' => $firstUserId, 'can_manage_templates' => false]);
    $templateManagementBoundaryAvailable = false;
} catch (RuntimeException $exception) {
    $templateManagementBoundaryAvailable = $templateManagementBoundaryAvailable
        && str_contains($exception->getMessage(), 'Manage templates power');
}
$permissionOverview = $permissions->adminOverview();
$positionPermissions = [];
foreach ($permissionOverview['positions'] as $positionPermission) {
    $positionPermissions[(string) $positionPermission['name']] = $positionPermission;
}
$positionPolicyAvailable = isset($positionPermissions['Supervisor'], $positionPermissions['Manager'])
    && ($positionPermissions['Supervisor']['baseline'] ?? null) === []
    && ($positionPermissions['Manager']['baseline'] ?? null) === [];
$accountCreatorCheck = $accountCreator->overview($administrator);
$brewFundCheck = $brewFund->overview($administrator, null, '2026-08');
$liveRevisionCheck = [];
foreach ($liveUpdates->channels() as $liveChannel) {
    $liveRevisionCheck[$liveChannel] = $liveUpdates->revision($liveChannel);
}
$noticeSettingsCheck = $portalSettings->noticeBoardSettings();
$sessionSettingsAvailable = method_exists(ERCHub\PortalSettingsRepository::class, 'saveSessionSettings')
    && $portalSettings->sessionIdleMinutes() >= 1
    && $portalSettings->sessionIdleMinutes() <= 720;
$noticeSettingsAvailable = method_exists(ERCHub\PortalSettingsRepository::class, 'saveNoticeBoardSettings')
    && (int) ($noticeSettingsCheck['notice_title_display_length'] ?? 0) >= 10
    && (int) ($noticeSettingsCheck['notice_body_font_size'] ?? 0) >= 13
    && in_array((string) ($noticeSettingsCheck['notice_posts_bold'] ?? ''), ['0', '1'], true)
    && in_array((string) ($noticeSettingsCheck['notice_priority_ordering'] ?? ''), ['0', '1'], true)
    && in_array((string) ($noticeSettingsCheck['notice_card_density'] ?? ''), ['tight', 'compact', 'comfortable'], true);
$noticeCheck = $firstUserId > 0
    ? $notices->overview(
        $firstUserId,
        null,
        (string) ($noticeSettingsCheck['notice_default_display_period'] ?? 'week')
    )
    : ['notices' => [], 'stats' => []];
$noticeLatestCheck = $firstUserId > 0 ? $notices->latestForUser($firstUserId, 4) : [];
$noticeReadershipAvailable = method_exists(ERCHub\NoticeBoardRepository::class, 'readership');
$noticeRepliesAvailable = method_exists(ERCHub\NoticeBoardRepository::class, 'replies')
    && method_exists(ERCHub\NoticeBoardRepository::class, 'addReply');
$noticeDisplayPeriodAvailable = method_exists(ERCHub\NoticeBoardRepository::class, 'saveDisplayPeriod');
$noticeLinkPreviewsAvailable = $noticePreviewImageAvailable
    && method_exists(ERCHub\LinkPreviewRepository::class, 'linkPreview');
$notificationDeleteAvailable = method_exists(ERCHub\NotificationRepository::class, 'deleteForUser');
$noticeFormattingRuntimeAvailable = false;
if ($noticeFormattingAvailable) {
    try {
        $formatMethod = new ReflectionMethod(ERCHub\NoticeBoardRepository::class, 'normaliseFormattedBody');
        $formatMethod->setAccessible(true);
        [$formattedText, $formattedHtml] = $formatMethod->invoke(
            $notices,
            'Fallback text',
            '<h3 style="color:#123456;text-align:center" onclick="alert(1)">Formatted <strong>notice</strong></h3><script>alert(1)</script>'
        );
        $noticeFormattingRuntimeAvailable = $formattedText === 'Formatted notice'
            && str_contains($formattedHtml, '<strong>notice</strong>')
            && str_contains($formattedHtml, 'color:#123456')
            && str_contains($formattedHtml, 'text-align:center')
            && !str_contains(strtolower($formattedHtml), 'script')
            && !str_contains(strtolower($formattedHtml), 'onclick');
    } catch (Throwable) {
        $noticeFormattingRuntimeAvailable = false;
    }
}
$noticeOptionalTitleAvailable = false;
$noticeZeroAudienceAvailable = false;
try {
    $noticePayloadMethod = new ReflectionMethod(ERCHub\NoticeBoardRepository::class, 'normalisePayload');
    $noticePayloadMethod->setAccessible(true);
    $flexibleNoticePayload = $noticePayloadMethod->invoke(
        $notices,
        [
            'title' => '',
            'body' => 'Deployment verification notice.',
            'body_html' => '',
            'required_user_ids' => [],
        ],
        null,
        false
    );
    $noticeOptionalTitleAvailable = ($flexibleNoticePayload['title'] ?? null) === '';
    $noticeZeroAudienceAvailable = ($flexibleNoticePayload['required_user_ids'] ?? null) === [];
} catch (Throwable) {
    $noticeOptionalTitleAvailable = false;
    $noticeZeroAudienceAvailable = false;
}
$publishedNoticesWithoutAudience = (int) $pdo->query(
    "SELECT COUNT(*)
     FROM hub_notice_posts n
     WHERE n.status = 'published'
       AND n.legacy_source_key IS NULL
       AND NOT EXISTS (
           SELECT 1
           FROM hub_notice_required_readers target
           JOIN users u ON u.id = target.user_id AND u.active = 1
           WHERE target.notice_id = n.id
       )"
)->fetchColumn();
$noticeBoardImportCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM hub_notice_posts
     WHERE legacy_source_key LIKE 'notice-board-2026:%'
       AND legacy_source_key NOT LIKE 'notice-board-2026:followup:%'"
)->fetchColumn();
$noticeBoardImportMarker = $pdo->query(
    "SELECT setting_value FROM hub_portal_settings WHERE setting_key = 'notice_board_2026_import_v1' LIMIT 1"
)->fetchColumn();
$noticeBoardFollowupCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM hub_notice_posts
     WHERE legacy_source_key LIKE 'notice-board-2026:followup:20260927:sep2026:%'"
)->fetchColumn();
$noticeBoardFollowupMarker = $pdo->query(
    "SELECT setting_value FROM hub_portal_settings
     WHERE setting_key = 'notice_board_2026_followup_20260927_v1' LIMIT 1"
)->fetchColumn();
$noticeBoardFollowupReplies = (int) $pdo->query(
    "SELECT COUNT(*) FROM hub_notice_replies
     WHERE legacy_source_key LIKE 'notice-board-2026:followup:20260927:reply:%'"
)->fetchColumn();
$noticeBoardFollowupParts = is_string($noticeBoardFollowupMarker)
    && preg_match('/^complete:(\d+):(\d+):(\d+):(\d+):(\d+)$/', $noticeBoardFollowupMarker, $followupMatches)
    ? array_map('intval', array_slice($followupMatches, 1))
    : null;
$noticeBoardPlaceholderCount = (int) $pdo->query(
    'SELECT COUNT(*)
     FROM hub_notice_posts
     WHERE legacy_author_id IS NOT NULL AND author_user_id IS NULL'
)->fetchColumn();
$noticeBoardImportAvailable = $noticeBoardImportCount === 1356
    && $noticeBoardImportMarker === 'complete:1356'
    && $noticeBoardFollowupCount === 79
    && is_array($noticeBoardFollowupParts)
    && $noticeBoardFollowupParts[0] === 79
    && $noticeBoardFollowupParts[1] === $noticeBoardFollowupReplies
    && $noticeBoardFollowupParts[1] + $noticeBoardFollowupParts[4] === 181
    && $noticeBoardFollowupParts[2] + $noticeBoardFollowupParts[3] === 129
    && method_exists(ERCHub\NoticeBoardRepository::class, 'linkImportedAuthor');
$callLogCheck = $callLog->overview($administrator, '2026-09');
$callLogAdminCheck = $callLog->adminSettings($administrator);
$callLogImportCount = (int) $pdo->query(
    "SELECT COUNT(*) FROM hub_call_logs WHERE legacy_source_key LIKE 'call-log-2025:%'"
)->fetchColumn();
$callLogImportMarker = $pdo->query(
    "SELECT setting_value FROM hub_portal_settings WHERE setting_key = 'call_log_2025_import_v1' LIMIT 1"
)->fetchColumn();
$faultCheck = $itFaults->overview($administrator, '2026-09');
$messageCheck = $firstUserId > 0 ? $messages->overview($firstUserId) : ['conversations' => [], 'users' => [], 'unread_count' => 0];
$messageSummaryCheck = $firstUserId > 0 ? $messages->summary($firstUserId) : ['unread_count' => 0];
$messageLiveRevision = $firstUserId > 0
    ? $liveUpdates->revision($liveUpdates->messageChannel($firstUserId))
    : 0;
$siteEditorCheck = $siteEditor->state($administrator);
$resourceModuleCheck = $siteEditor->navigationModulesFor('resources', $administrator);
$toolModuleCheck = $siteEditor->navigationModulesFor('tools', $administrator);
$brewFundModuleAvailable = in_array('brew-fund', array_column($toolModuleCheck, 'id'), true);
$templateModuleAvailable = in_array('wording-templates', array_column($toolModuleCheck, 'id'), true);
$appraisalModuleAvailable = in_array('appraisals', array_column($resourceModuleCheck, 'id'), true);
$allNavigationIds = array_merge(...array_values(array_filter(
    $siteEditorCheck['navigation'] ?? [],
    'is_array'
)));
$callLogNavigationAvailable = in_array('call-log', $allNavigationIds, true);
$callLogSettingsPopupAvailable = is_file(dirname(__DIR__, 2) . '/views/call-log-settings.php')
    && is_file(dirname(__DIR__, 2) . '/public/assets/call-log-settings.js')
    && !in_array('admin-calls', $allNavigationIds, true);
$mainNavigationCheck = is_array($siteEditorCheck['navigation']['main'] ?? null)
    ? $siteEditorCheck['navigation']['main']
    : [];
$navigationStructureAvailable = count(array_intersect(
    ['overview', 'resources', 'tools', 'admin'],
    $mainNavigationCheck
)) === 4;
$rotaLiveLayout = $portalSettings->rotaLiveLayout();
$rotaBatchClipboardAvailable = method_exists(ERCHub\RotaRepository::class, 'saveEntries');
$rotaPositionsAvailable = method_exists(ERCHub\RotaRepository::class, 'fillPosition')
    && method_exists(ERCHub\RotaRepository::class, 'vacatePosition')
    && method_exists(ERCHub\RotaRepository::class, 'cancelPositionChange');
$rotaPrivateNotesAvailable = method_exists(ERCHub\RotaRepository::class, 'savePrivateNote');
$leaveConditionalAvailable = method_exists(ERCHub\LeaveRepository::class, 'respondToConditional');
$brewCountVerifyActionAvailable = method_exists(ERCHub\BrewFundRepository::class, 'verifyCheck');
$brewCountEditAvailable = method_exists(ERCHub\BrewFundRepository::class, 'updateCheck')
    && method_exists(ERCHub\BrewFundRepository::class, 'canEditCounts');
$brewEntryItemsAvailable = count(array_filter(
    $brewFundCheck['entries'],
    static fn (array $entry): bool => !is_array($entry['items'] ?? null)
)) === 0;
$messageControlsAvailable = method_exists(ERCHub\MessageRepository::class, 'clearConversation')
    && method_exists(ERCHub\MessageRepository::class, 'deleteConversation')
    && method_exists(ERCHub\MessageRepository::class, 'deleteMessage');
$privateMessageSettingsCheck = $portalSettings->privateMessageSettings();
$privateMessageImageSettingsAvailable = $messageImagesAvailable
    && method_exists(ERCHub\MessageRepository::class, 'imageForUser')
    && method_exists(ERCHub\MessageRepository::class, 'purgeExpiredImages')
    && method_exists(ERCHub\MessageRepository::class, 'purgeAllImages')
    && method_exists(ERCHub\MessageRepository::class, 'imageStorageSummary')
    && method_exists(ERCHub\PortalSettingsRepository::class, 'savePrivateMessageSettings')
    && in_array((string) ($privateMessageSettingsCheck['message_image_uploads_enabled'] ?? ''), ['0', '1'], true)
    && (float) ($privateMessageSettingsCheck['message_image_max_mb'] ?? 0) >= 0.5
    && (float) ($privateMessageSettingsCheck['message_image_max_mb'] ?? 0) <= 30
    && (int) ($privateMessageSettingsCheck['message_image_expiry_hours'] ?? 0) >= 1
    && (int) ($privateMessageSettingsCheck['message_image_expiry_hours'] ?? 0) <= 720
    && in_array((string) ($privateMessageSettingsCheck['message_link_previews'] ?? ''), ['0', '1'], true)
    && is_array($messages->imageStorageSummary())
    && isset($messageCheck['image_settings']['enabled'], $messageCheck['image_settings']['max_bytes'], $messageCheck['image_settings']['lifetime_seconds'], $messageCheck['link_previews_enabled']);
$brewFundSettingsCheck = $portalSettings->brewFundSettings();
$brewFundSiteSettingsAvailable = method_exists(ERCHub\PortalSettingsRepository::class, 'saveBrewFundSettings')
    && in_array((string) ($brewFundSettingsCheck['brew_quick_entry_model_enabled'] ?? ''), ['0', '1'], true)
    && (int) ($brewFundSettingsCheck['brew_visible_check_count'] ?? 0) >= 1
    && (int) ($brewFundSettingsCheck['brew_visible_check_count'] ?? 0) <= 50;
$assignmentHistoryResetAvailable = method_exists(ERCHub\TestCentreRepository::class, 'clearAssignmentHistory');
$repeatTestAssignmentsAvailable = count(array_filter(
    $testCheck['assignments'],
    static fn (array $assignment): bool => isset($assignment['assignment_sequence'], $assignment['assignment_total'])
        && (int) $assignment['assignment_sequence'] >= 1
        && (int) $assignment['assignment_total'] >= (int) $assignment['assignment_sequence']
)) === count($testCheck['assignments']);
$countryNotes = $pdo->prepare(
    "SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'hub_country_components'
       AND COLUMN_NAME IN ('review_note', 'changes_note')"
);
$countryNotes->execute([$database]);
$countryNotesAvailable = (int) $countryNotes->fetchColumn() === 2;
$ok = $leaveShift >= 1
    && $countryNotesAvailable
    && $rotaEffectAvailable
    && $rotaEntryTextSizeAvailable
    && $noticeFormattingAvailable
    && $noticeFormattingRuntimeAvailable
    && $notificationDeleteAvailable
    && $rotaDayColourAvailable
    && $rotaDayBlockAvailable
    && $userCapabilityEffectAvailable
    && $leaveConditionResponseAvailable
    && $leaveConditionalAvailable
    && $leaveRotaPreviewAvailable
    && $brewCountVerificationAvailable
    && $brewCountVerifyActionAvailable
    && $brewCountEditAvailable
    && $brewEntryItemsAvailable
    && $brewFundSiteSettingsAvailable
    && $messageClearAvailable
    && $messageConversationDeleteAvailable
    && $messageDeleteAvailable
    && $messageControlsAvailable
    && $privateMessageImageSettingsAvailable
    && $assignmentHistoryResetAvailable
    && $repeatTestAssignmentsAvailable
    && $positionPolicyAvailable
    && $rotaPositionsAvailable
    && $rotaPrivateNotesAvailable
    && $currentEntitlements >= $activeUsers
    && $questionCategoryAvailable
    && $integrityEventClassificationAvailable
    && $integrityRulesAvailable
    && $userInitialsAvailable
    && $requestsWithoutPeriods === 0
    && !empty($permissionCheck['can_manage_permissions'])
    && !empty($permissionCheck['can_manage_calls'])
    && !empty($permissionCheck['can_assign_brew_fund_manager'])
    && !empty($permissionCheck['can_manage_appraisals'])
    && !empty($permissionCheck['can_manage_templates'])
    && is_array($accountCreatorCheck['accounts'])
    && is_array($accountCreatorCheck['history'])
    && (int) ($accountCreatorCheck['password_iterations'] ?? 0) === 150000
    && is_array($brewFundCheck['entries'])
    && is_array($brewFundCheck['checks'])
    && is_array($brewFundCheck['members'])
    && count($brewFundCheck['entries']) >= 8
    && count($brewFundCheck['checks']) >= 6
    && count($brewFundCheck['members']) >= 10
    && is_array($brewFundCheck['latest_check']['counts'] ?? null)
    && count($brewFundCheck['latest_check']['counts']) === 12
    && ($brewFundCheck['activity_period'] ?? '') === '2026-08'
    && !empty($brewFundCheck['can_assign_manager'])
    && array_keys($liveRevisionCheck) === ['brew-fund', 'tests', 'training', 'leave', 'notices', 'calls', 'it-faults', 'threat-levels', 'appraisals', 'templates']
    && count(array_filter($liveRevisionCheck, static fn (int $revision): bool => $revision >= 0)) === 10
    && $messageLiveRevision >= 0
    && is_array($noticeCheck['notices'])
    && is_array($noticeCheck['people'] ?? null)
    && isset($noticeCheck['month'], $noticeCheck['month_label'])
    && in_array($noticeCheck['display_period'] ?? '', ['24', '48', '72', 'week', 'all'], true)
    && is_array($noticeLatestCheck)
    && $noticeReadershipAvailable
    && $noticeRepliesAvailable
    && $noticeDisplayPeriodAvailable
    && $noticeLinkPreviewsAvailable
    && $noticeOptionalTitleAvailable
    && $noticeZeroAudienceAvailable
    && $noticeSettingsAvailable
    && $sessionSettingsAvailable
    && $noticeBoardImportAvailable
    && is_array($callLogCheck['calls'])
    && isset($callLogCheck['stats']['total'])
    && count($callLogCheck['categories']) >= 25
    && count($callLogCheck['category_options'] ?? []) >= 25
    && count($callLogCheck['priority_options'] ?? []) >= 3
    && array_diff(['Accidental', 'NST', 'Travel', 'Test, AG'], $callLogCheck['categories']) === []
    && count($callLogAdminCheck['categories'] ?? []) >= 25
    && count($callLogAdminCheck['priorities'] ?? []) >= 3
    && (int) ($callLogAdminCheck['stats']['total_calls'] ?? 0) >= 1322
    && $callLogImportCount === 1322
    && $callLogImportMarker === 'complete:1322'
    && is_array($faultCheck['faults'])
    && !empty($faultCheck['can_manage'])
    && ($faultCheck['month'] ?? '') === '2026-09'
    && isset($faultCheck['month_label'])
    && is_array($messageCheck['conversations'])
    && is_array($messageCheck['users'])
    && isset($messageSummaryCheck['unread_count'])
    && !empty($siteEditorCheck['can_edit'])
    && is_array($siteEditorCheck['content'])
    && is_array($siteEditorCheck['navigation_sizes'])
    && is_array($siteEditorCheck['text_sizes'])
    && is_array($siteEditorCheck['text_bold'])
    && method_exists(ERCHub\SiteEditorRepository::class, 'saveTextBold')
    && $navigationStructureAvailable
    && $callLogNavigationAvailable
    && $callLogSettingsPopupAvailable
    && is_array($resourceModuleCheck)
    && is_array($toolModuleCheck)
    && $brewFundModuleAvailable
    && $templateModuleAvailable
    && is_array($templateCheck['templates'] ?? null)
    && !empty($templateCheck['can_manage'])
    && $templateManagementBoundaryAvailable
    && method_exists(ERCHub\TemplateRepository::class, 'restoreVersion')
    && method_exists(ERCHub\TemplateRepository::class, 'recordUse')
    && method_exists(ERCHub\TemplateRepository::class, 'reorder')
    && method_exists(ERCHub\TemplateRepository::class, 'createCategory')
    && method_exists(ERCHub\TemplateRepository::class, 'deleteCategory')
    && method_exists(ERCHub\TemplateRepository::class, 'reorderCategories')
    && $appraisalModuleAvailable
    && is_array($appraisalCheck['records'] ?? null)
    && count($appraisalCheck['grades'] ?? []) >= 5
    && count($appraisalCheck['criteria'] ?? []) >= 6
    && method_exists(ERCHub\AppraisalRepository::class, 'transition')
    && method_exists(ERCHub\AppraisalRepository::class, 'respond')
    && method_exists(ERCHub\AppraisalRepository::class, 'saveGrade')
    && $rotaBatchClipboardAvailable
    && in_array($rotaLiveLayout, ['classic', 'sticky'], true);

echo json_encode([
    'ok' => $ok,
    'countries_separate_notes' => $countryNotesAvailable,
    'tables' => count($found),
    'active_users' => $activeUsers,
    'current_entitlements' => $currentEntitlements,
    'rota_effects_available' => $rotaEffectAvailable,
    'rota_position_history_available' => $rotaPositionsAvailable,
    'private_rota_notes_available' => $rotaPrivateNotesAvailable,
    'rota_entry_text_size_available' => $rotaEntryTextSizeAvailable,
    'notice_formatting_available' => $noticeFormattingAvailable && $noticeFormattingRuntimeAvailable,
    'individual_notification_delete_available' => $notificationDeleteAvailable,
    'rota_day_colour_available' => $rotaDayColourAvailable,
    'rota_day_blocks_available' => $rotaDayBlockAvailable,
    'inherited_power_overrides_available' => $userCapabilityEffectAvailable,
    'conditional_leave_available' => $leaveConditionResponseAvailable && $leaveConditionalAvailable,
    'leave_rota_preview_available' => $leaveRotaPreviewAvailable,
    'brew_count_verification_available' => $brewCountVerificationAvailable && $brewCountVerifyActionAvailable,
    'brew_count_editing_available' => $brewCountEditAvailable,
    'brew_entry_items_available' => $brewEntryItemsAvailable,
    'brew_fund_site_settings_available' => $brewFundSiteSettingsAvailable,
    'private_message_controls_available' => $messageClearAvailable && $messageConversationDeleteAvailable && $messageDeleteAvailable && $messageControlsAvailable,
    'private_message_images_available' => $privateMessageImageSettingsAvailable,
    'private_message_image_settings' => $privateMessageSettingsCheck,
    'session_inactivity_timeout_available' => $sessionSettingsAvailable,
    'leave_shift_available' => $leaveShift >= 1,
    'question_categories_available' => $questionCategoryAvailable,
    'configurable_test_integrity_available' => $integrityEventClassificationAvailable && $integrityRulesAvailable,
    'user_initials_available' => $userInitialsAvailable,
    'leave_requests_without_periods' => $requestsWithoutPeriods,
    'notification_query' => is_array($notificationCheck['items']),
    'leave_balance_rows' => count($leaveCheck['balances']),
    'test_bank_rows' => count($testCheck['tests']),
    'administrator_permission_baseline' => !empty($permissionCheck['can_manage_permissions']),
    'administrator_template_management_power' => !empty($permissionCheck['can_manage_templates'])
        && !empty($templateCheck['can_manage']),
    'template_management_power_boundary' => $templateManagementBoundaryAvailable,
    'lower_positions_have_no_builtin_powers' => $positionPolicyAvailable,
    'assignment_history_reset_available' => $assignmentHistoryResetAvailable,
    'repeat_test_assignments_available' => $repeatTestAssignmentsAvailable,
    'appraisal_system_available' => $appraisalModuleAvailable
        && !empty($permissionCheck['can_manage_appraisals'])
        && count($appraisalCheck['grades'] ?? []) >= 5
        && count($appraisalCheck['criteria'] ?? []) >= 6,
    'wording_template_system_available' => $templateModuleAvailable
        && is_array($templateCheck['templates'] ?? null)
        && !empty($templateCheck['can_manage'])
        && method_exists(ERCHub\TemplateRepository::class, 'restoreVersion')
        && method_exists(ERCHub\TemplateRepository::class, 'recordUse')
        && method_exists(ERCHub\TemplateRepository::class, 'reorder')
        && method_exists(ERCHub\TemplateRepository::class, 'createCategory')
        && method_exists(ERCHub\TemplateRepository::class, 'deleteCategory')
        && method_exists(ERCHub\TemplateRepository::class, 'reorderCategories'),
    'account_creator_query' => is_array($accountCreatorCheck['accounts'])
        && is_array($accountCreatorCheck['history'])
        && (int) ($accountCreatorCheck['password_iterations'] ?? 0) === 150000,
    'brew_fund_query' => is_array($brewFundCheck['entries'])
        && is_array($brewFundCheck['checks'])
        && is_array($brewFundCheck['members'])
        && count($brewFundCheck['entries']) >= 8
        && count($brewFundCheck['checks']) >= 6
        && count($brewFundCheck['members']) >= 10
        && is_array($brewFundCheck['latest_check']['counts'] ?? null)
        && count($brewFundCheck['latest_check']['counts']) === 12
        && ($brewFundCheck['activity_period'] ?? '') === '2026-08'
        && $brewFundModuleAvailable,
    'module_live_updates' => $liveRevisionCheck + ['messages_private' => $messageLiveRevision],
    'notice_board_query' => is_array($noticeCheck['notices'])
        && is_array($noticeCheck['people'] ?? null)
        && isset($noticeCheck['month'], $noticeCheck['month_label'])
        && is_array($noticeLatestCheck)
        && $noticeReadershipAvailable
        && $noticeRepliesAvailable
        && $noticeLinkPreviewsAvailable
        && $noticeOptionalTitleAvailable
        && $noticeZeroAudienceAvailable
        && $noticeBoardImportAvailable,
    'notice_optional_title' => $noticeOptionalTitleAvailable,
    'notice_zero_reader_audience' => $noticeZeroAudienceAvailable,
    'notice_board_settings' => $noticeSettingsAvailable,
    'published_notices_without_required_readers' => $publishedNoticesWithoutAudience,
    'notice_board_import_rows' => $noticeBoardImportCount,
    'notice_board_import_marker' => $noticeBoardImportMarker,
    'notice_board_followup_rows' => $noticeBoardFollowupCount,
    'notice_board_followup_marker' => $noticeBoardFollowupMarker,
    'notice_board_followup_replies' => $noticeBoardFollowupReplies,
    'unlinked_imported_notice_authors' => $noticeBoardPlaceholderCount,
    'call_log_query' => is_array($callLogCheck['calls'])
        && isset($callLogCheck['stats']['total'])
        && count($callLogCheck['categories']) >= 25
        && count($callLogCheck['category_options'] ?? []) >= 25
        && count($callLogCheck['priority_options'] ?? []) >= 3
        && array_diff(['Accidental', 'NST', 'Travel', 'Test, AG'], $callLogCheck['categories']) === []
        && count($callLogAdminCheck['categories'] ?? []) >= 25
        && count($callLogAdminCheck['priorities'] ?? []) >= 3
        && $callLogImportCount === 1322
        && $callLogImportMarker === 'complete:1322'
        && $callLogNavigationAvailable
        && $callLogSettingsPopupAvailable,
    'call_log_import_rows' => $callLogImportCount,
    'it_fault_query' => is_array($faultCheck['faults'])
        && !empty($faultCheck['can_manage'])
        && ($faultCheck['month'] ?? '') === '2026-09'
        && isset($faultCheck['month_label']),
    'private_message_query' => is_array($messageCheck['conversations'])
        && is_array($messageCheck['users'])
        && isset($messageSummaryCheck['unread_count']),
    'interactive_site_editor' => !empty($siteEditorCheck['can_edit'])
        && is_array($siteEditorCheck['content'])
        && is_array($siteEditorCheck['navigation_sizes'])
        && is_array($siteEditorCheck['text_sizes'])
        && is_array($siteEditorCheck['text_bold'])
        && method_exists(ERCHub\SiteEditorRepository::class, 'saveTextBold')
        && $navigationStructureAvailable,
    'navigation_module_pages' => is_array($resourceModuleCheck) && is_array($toolModuleCheck),
    'rota_batch_clipboard' => $rotaBatchClipboardAvailable,
    'rota_live_layout' => $rotaLiveLayout,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

exit($ok ? 0 : 1);
