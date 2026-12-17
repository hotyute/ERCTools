<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$path = hub_path();
$requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$method = $requestMethod === 'HEAD' ? 'GET' : $requestMethod;

try {
    if ($path === '/internal/leave-replenishments' && $method === 'GET') {
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
            hub_json(['ok' => false, 'error' => 'Not found.'], 404);
        }
        $processed = hub_leave()->processDueReplenishments();
        if ($processed > 0) {
            hub_live_updates()->touch('leave');
        }
        hub_json(['ok' => true, 'processed' => $processed]);
    }

    if ($path === '/internal/message-image-cleanup' && $method === 'GET') {
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
            hub_json(['ok' => false, 'error' => 'Not found.'], 404);
        }
        $noticePurged = hub_notices()->purgeExpiredAttachments();
        if ($noticePurged > 0) {
            hub_live_updates()->touch('notices');
        }
        hub_json(['ok' => true, 'purged' => hub_messages()->purgeExpiredImages(), 'notice_purged' => $noticePurged]);
    }

    if ($path === '/internal/appraisal-meeting-reminders' && $method === 'GET') {
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
            hub_json(['ok' => false, 'error' => 'Not found.'], 404);
        }
        hub_json(['ok' => true, 'sent' => hub_appraisals()->processDueMeetingReminders()]);
    }

    if ($path === '/internal/custom-notifications' && $method === 'GET') {
        $remoteAddress = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (!in_array($remoteAddress, ['127.0.0.1', '::1'], true)) {
            hub_json(['ok' => false, 'error' => 'Not found.'], 404);
        }
        hub_json(['ok' => true, 'sent' => hub_custom_notifications()->processDue()]);
    }

    if ($path === '/health' && $method === 'GET') {
        hub_ip_access()->state();
        hub_db()->query('SELECT 1');
        hub_search()->validateSchema();
        hub_db()->query('SELECT id, body_html FROM hub_notice_posts LIMIT 0');
        hub_db()->query('SELECT notice_id FROM hub_notice_reads LIMIT 0');
        hub_db()->query('SELECT notice_id FROM hub_notice_favourites LIMIT 0');
        hub_db()->query('SELECT notice_id FROM hub_notice_required_readers LIMIT 0');
        hub_db()->query('SELECT notice_id, legacy_author_id, legacy_source_key FROM hub_notice_replies LIMIT 0');
        hub_db()->query('SELECT reply_id, user_id, seen_at FROM hub_notice_reply_reads LIMIT 0');
        hub_db()->query('SELECT reply_id, user_id FROM hub_notice_reply_likes LIMIT 0');
        hub_db()->query('SELECT id, config_json FROM hub_notice_taxonomy LIMIT 0');
        hub_db()->query('SELECT id, notice_id, expires_at FROM hub_notice_attachments LIMIT 0');
        hub_db()->query('SELECT image_url, favicon_url, frame_blocked FROM hub_notice_link_previews LIMIT 0');
        hub_db()->query('SELECT user_id, preference_key FROM hub_user_preferences LIMIT 0');
        hub_db()->query('SELECT id, revision, deleted_at, deleted_by_user_id FROM hub_it_faults LIMIT 0');
        hub_db()->query('SELECT id FROM hub_it_fault_events LIMIT 0');
        hub_db()->query('SELECT id, revision, deleted_at, deleted_by_user_id FROM hub_call_logs LIMIT 0');
        hub_db()->query('SELECT id FROM hub_call_log_events LIMIT 0');
        hub_db()->query('SELECT id FROM hub_threat_level_checks LIMIT 0');
        hub_db()->query('SELECT id FROM hub_threat_level_check_events LIMIT 0');
        hub_db()->query('SELECT id FROM hub_threat_level_deleted_checks LIMIT 0');
        hub_db()->query('SELECT id, version, status, sort_order FROM hub_wording_templates LIMIT 0');
        hub_db()->query('SELECT id, name, sort_order FROM hub_wording_template_categories LIMIT 0');
        hub_db()->query('SELECT id, parent_id, is_tab, entry_type, title, expansion, body, field_values_json, field_search, version, archived_at FROM hub_dossier_entries LIMIT 0');
        hub_db()->query('SELECT type_key, name, icon_name, fields_json, version FROM hub_dossier_entry_types LIMIT 0');
        hub_db()->query('SELECT template_id, version_no FROM hub_wording_template_versions LIMIT 0');
        hub_db()->query('SELECT template_id, user_id FROM hub_wording_template_favourites LIMIT 0');
        hub_db()->query('SELECT id, deleted_at, deleted_by_user_id FROM hub_call_log_categories LIMIT 0');
        hub_db()->query('SELECT code, deleted_at, deleted_by_user_id FROM hub_call_log_priorities LIMIT 0');
        hub_db()->query('SELECT id, group_name FROM hub_message_conversations LIMIT 0');
        hub_db()->query('SELECT id, status, conversation_id FROM hub_message_group_requests LIMIT 0');
        hub_db()->query('SELECT id, recipient_user_id, source_date, source_staff_id, source_label, next_run_at FROM hub_custom_notification_schedules LIMIT 0');
        hub_db()->query('SELECT conversation_id, left_at, cleared_through_message_id, deleted_through_message_id FROM hub_message_participants LIMIT 0');
        hub_db()->query('SELECT id, is_forwarded, reply_to_message_id, edited_at, deleted_at FROM hub_private_messages LIMIT 0');
        hub_db()->query('SELECT blocker_user_id, blocked_user_id FROM hub_message_blocks LIMIT 0');
        hub_db()->query('SELECT message_id, user_id FROM hub_private_message_likes LIMIT 0');
        hub_db()->query('SELECT id, status FROM hub_private_message_reports LIMIT 0');
        hub_db()->query('SELECT id, message_id, expires_at, purged_at FROM hub_private_message_images LIMIT 0');
        hub_db()->query('SELECT conversation_id, user_id, is_typing, updated_at FROM hub_message_presence LIMIT 0');
        hub_db()->query('SELECT session_key, user_id, auth_version, credential_fingerprint, last_seen_at FROM hub_account_presence LIMIT 0');
        hub_db()->query('SELECT content_key FROM hub_site_content_overrides LIMIT 0');
        hub_db()->query('SELECT effect FROM hub_user_capabilities LIMIT 0');
        hub_db()->query('SELECT setting_key FROM hub_site_editor_settings LIMIT 0');
        hub_db()->query('SELECT id FROM hub_site_edit_audit LIMIT 0');
        hub_db()->query('SELECT id FROM hub_account_audit LIMIT 0');
        hub_db()->query('SELECT user_id, module_key FROM hub_observer_module_access LIMIT 0');
        hub_db()->query('SELECT id FROM hub_brew_fund_settings LIMIT 0');
        hub_db()->query('SELECT id FROM hub_brew_fund_members LIMIT 0');
        hub_db()->query('SELECT id FROM hub_brew_fund_entries LIMIT 0');
        hub_db()->query('SELECT id FROM hub_brew_fund_contribution_periods LIMIT 0');
        hub_db()->query('SELECT entry_id FROM hub_brew_fund_entry_allocations LIMIT 0');
        hub_db()->query('SELECT id FROM hub_brew_fund_checks LIMIT 0');
        hub_db()->query('SELECT verified_at FROM hub_brew_fund_checks LIMIT 0');
        hub_db()->query('SELECT id FROM hub_brew_fund_audit LIMIT 0');
        hub_db()->query('SELECT id FROM hub_appraisal_grades LIMIT 0');
        hub_db()->query('SELECT id FROM hub_appraisal_criteria LIMIT 0');
        hub_db()->query('SELECT id FROM hub_appraisals LIMIT 0');
        hub_db()->query('SELECT id, revision FROM hub_personnel_files LIMIT 0');
        hub_db()->query('SELECT id, restricted FROM hub_personnel_records LIMIT 0');
        hub_db()->query('SELECT id FROM hub_personnel_versions LIMIT 0');
        hub_db()->query('SELECT id, sha256 FROM hub_personnel_documents LIMIT 0');
        hub_db()->query('SELECT id FROM hub_personnel_activity LIMIT 0');
        hub_db()->query('SELECT user_id,shift_code,revision FROM hub_employee_shifts LIMIT 0');
        hub_db()->query('SELECT id FROM hub_employee_shift_audit LIMIT 0');
        hub_db()->query('SELECT request_id FROM hub_leave_shift_snapshots LIMIT 0');
        hub_db()->query('SELECT id FROM hub_appraisal_ratings LIMIT 0');
        hub_db()->query('SELECT id FROM hub_appraisal_objectives LIMIT 0');
        hub_db()->query('SELECT id, staff_id, assignee_user_id, cycle_months, set_code FROM hub_countries LIMIT 0');
        hub_db()->query('SELECT code, name FROM hub_country_sets LIMIT 0');
        hub_db()->query('SELECT id, user_id FROM hub_country_staff LIMIT 0');
        hub_db()->query('SELECT id, user_id, deleted_at, archived_at, archived_by_user_id FROM hub_training_staff LIMIT 0');
        hub_db()->query('SELECT id, staff_id FROM hub_training_assignments LIMIT 0');
        hub_db()->query('SELECT country_id, component_key, signed_off FROM hub_country_components LIMIT 0');
        hub_db()->query('SELECT country_id, actor_user_id FROM hub_country_events LIMIT 0');
        hub_db()->query('SELECT id FROM hub_appraisal_events LIMIT 0');
        hub_db()->query('SELECT id, meeting_at, offset_minutes, sent_at FROM hub_appraisal_meeting_reminders LIMIT 0');
        hub_db()->query('SELECT id, dialogue, possible_answer FROM hub_appraisal_preparation_items LIMIT 0');
        hub_db()->query('SELECT id, name FROM hub_appraisal_interview_categories LIMIT 0');
        hub_db()->query('SELECT id, category_id, prompt, answer_type, options_json FROM hub_appraisal_interview_bank LIMIT 0');
        hub_db()->query('SELECT id, appraisal_id, response_json FROM hub_appraisal_interview_items LIMIT 0');
        hub_db()->query('SELECT event_type, classification, counts_toward_limit, auto_submit FROM hub_test_integrity_rules LIMIT 0');
        hub_db()->query('SELECT classification, counts_toward_limit FROM hub_test_attempt_events LIMIT 0');
        hub_db()->query('SELECT channel FROM hub_live_revisions LIMIT 0');
        hub_db()->query('SELECT user_id, updated_at FROM hub_notice_composing LIMIT 0');
        hub_db()->query('SELECT id FROM rota_staff_assignments LIMIT 0');
        hub_db()->query('SELECT text_size_px FROM rota_entries LIMIT 0');
        hub_db()->query('SELECT staff_id, shift_date, user_id FROM hub_rota_sick_leave LIMIT 0');
        hub_db()->query('SELECT note_ends_on, background_color, note_text_color, note_font_size_px, note_bold, note_italic, note_underline, note_align FROM rota_day_notes LIMIT 0');
        hub_db()->query('SELECT shift_date, repeat_until FROM rota_day_note_repeats LIMIT 0');
        hub_db()->query('SELECT scope_key, occurrence_date FROM hub_repeat_exceptions LIMIT 0');
        hub_db()->query('SELECT content, text_color, font_size_px, is_bold, is_italic, is_underline, text_align FROM rota_cell_notes LIMIT 0');
        hub_db()->query('SELECT id, content, created_by_user_id, updated_by_user_id FROM rota_private_notes LIMIT 0');
        hub_db()->query('SELECT note_id, user_id, last_read_reply_id FROM rota_private_note_reads LIMIT 0');
        hub_db()->query('SELECT condition_responded_at, next_year_days FROM hub_leave_requests LIMIT 0');
        hub_db()->query('SELECT advance_used_days FROM hub_leave_entitlements LIMIT 0');
        hub_db()->query('SELECT id, creditor_user_id, debtor_user_id, minutes, status FROM hub_leave_hours_entries LIMIT 0');
        hub_db()->query('SELECT id, staff_id, shift_date, entry_type, hours_entry_id FROM hub_rota_hours_deductions LIMIT 0');
        hub_db()->query('SELECT id, category_code, region, incident_date, status, version_no FROM hub_school_reports LIMIT 0');
        hub_db()->query('SELECT code, school_related FROM hub_report_categories LIMIT 0');
        hub_db()->query('SELECT report_id, version_no FROM hub_school_report_versions LIMIT 0');
        hub_db()->query('SELECT user_id, next_run_at, carry_over, recurring_annually FROM hub_leave_replenishment_schedules LIMIT 0');
        $healthReplenishments = hub_leave()->processDueReplenishments();
        if ($healthReplenishments > 0) {
            hub_live_updates()->touch('leave');
        }
        $healthActor = hub_db()->query(
            "SELECT * FROM users WHERE active = 1 AND position = 'Administrator' LIMIT 1"
        )->fetch();
        if (!$healthActor) {
            throw new RuntimeException('ERC Hub has no active Administrator account for its repository checks.');
        }
        $healthActor = array_merge($healthActor, hub_permissions()->flagsFor($healthActor));
        hub_account_presence()->statusesFor(0, [(int) $healthActor['id']]);
        $healthPresenceFingerprint = hub_db()->prepare('SELECT ' . ERCHub\PasswordCredentials::FINGERPRINT_SQL . ' FROM users WHERE id = ?');
        $healthPresenceFingerprint->execute([(int) $healthActor['id']]);
        if (!hash_equals(ERCHub\PasswordCredentials::fingerprint($healthActor), (string) $healthPresenceFingerprint->fetchColumn())) {
            throw new RuntimeException('The presence credential compatibility check failed.');
        }
        $healthChannels = hub_live_updates()->channels();
        $healthMessageRevision = hub_live_updates()->revision(
            hub_live_updates()->messageChannel((int) $healthActor['id'])
        );
        $healthCalls = hub_call_log()->overview($healthActor, date('Y-m'));
        $healthCallSettings = hub_call_log()->adminSettings($healthActor);
        $healthFaults = hub_it_faults()->overview($healthActor, date('Y-m'));
        $healthImportedItEntries = (int) hub_db()->query(
            "SELECT COUNT(*) FROM hub_it_faults WHERE legacy_source_key LIKE 'it-issues-2026:%'"
        )->fetchColumn();
        $healthThreatLevels = hub_threat_levels()->overview($healthActor, date('Y-m'));
        $healthTemplates = hub_templates()->overview($healthActor);
        $healthSchoolReports = hub_school_reports()->overview($healthActor, date('Y-m'));
        $healthCountries = hub_countries()->overview($healthActor, true);
        $healthTraining = hub_reading_list_data(hub_training()->adminOverview());
        $healthHoursTracker = hub_hours_tracker()->overview($healthActor);
        hub_sick_leave()->forUser((int) $healthActor['id']);
        $healthImportedThreatLevels = (int) hub_db()->query(
            "SELECT COUNT(*) FROM hub_threat_level_checks WHERE legacy_source_key LIKE 'threat-level-2026:%'"
        )->fetchColumn();
        $healthImportedCalls = (int) hub_db()->query(
            "SELECT COUNT(*) FROM hub_call_logs WHERE legacy_source_key LIKE 'call-log-2025:%'"
        )->fetchColumn();
        $healthNoticeSettings = hub_portal_settings()->noticeBoardSettings();
        $healthSessionIdleMinutes = hub_portal_settings()->sessionIdleMinutes();
        $healthPrivateMessageSettings = hub_portal_settings()->privateMessageSettings();
        $healthBrewFundSettings = hub_portal_settings()->brewFundSettings();
        $healthNotices = hub_notices()->overview(
            (int) $healthActor['id'],
            date('Y-m'),
            (string) ($healthNoticeSettings['notice_default_display_period'] ?? 'week'),
            (string) ($healthNoticeSettings['notice_priority_ordering'] ?? '1') === '1'
        );
        $healthAppraisals = hub_appraisals()->overview($healthActor, (int) date('Y'));
        $healthIntegrityRules = hub_tests()->integrityRules();
        $healthRota = hub_rota()->month(date('Y-m'), $healthActor);
        $healthCalendar = hub_event_calendar()->overview($healthActor, date('Y-m-01'), date('Y-m-t'));
        $healthTodaysShifts = hub_rota()->todaysShifts();
        $healthSiteEditor = hub_site_editor()->state($healthActor);
        $healthNavigation = array_merge(...array_values(array_filter(
            $healthSiteEditor['navigation'] ?? [],
            'is_array'
        )));
        if ($healthChannels !== ['brew-fund', 'tests', 'training', 'countries', 'sentryp-tracker', 'sentryp-trip-data', 'leave', 'notices', 'calls', 'it-faults', 'threat-levels', 'appraisals', 'templates', 'school-reports', 'event-calendar', 'development-tracker', 'daily-tasks']
            || !is_array($healthCalendar['events'] ?? null)
            || $healthMessageRevision < 0
            || !is_array($healthHoursTracker['all_balances'] ?? null)
            || !is_array($healthCalls['calls'] ?? null)
            || count(array_filter($healthCallSettings['categories'] ?? [], static fn (array $item): bool => !empty($item['active']))) < 1
            || count(array_filter($healthCallSettings['priorities'] ?? [], static fn (array $item): bool => !empty($item['active']))) < 1
            || $healthImportedCalls !== 1322
            || !is_array($healthFaults['faults'] ?? null)
            || $healthImportedItEntries !== 202
            || ($healthFaults['categories'] ?? []) !== ['Issue', 'Suggestion']
            || count($healthFaults['components'] ?? []) !== 4
            || count($healthFaults['assets'] ?? []) !== 10
            || !isset($healthFaults['month'], $healthFaults['month_label'])
            || !isset($healthThreatLevels['days'], $healthThreatLevels['stats'], $healthThreatLevels['levels'])
            || $healthImportedThreatLevels !== 311
            || !is_array($healthNotices['notices'] ?? null)
            || !is_array($healthNotices['people'] ?? null)
            || !in_array($healthNotices['display_period'] ?? '', ['24', '48', '72', 'week', 'all'], true)
            || (int) ($healthNoticeSettings['notice_title_display_length'] ?? 0) < 10
            || (int) ($healthNoticeSettings['notice_body_font_size'] ?? 0) < 13
            || $healthSessionIdleMinutes < 1
            || $healthSessionIdleMinutes > 720
            || !in_array((string) ($healthNoticeSettings['notice_posts_bold'] ?? ''), ['0', '1'], true)
            || !in_array((string) ($healthNoticeSettings['notice_priority_ordering'] ?? ''), ['0', '1'], true)
            || !in_array((string) ($healthNoticeSettings['notice_attachments_enabled'] ?? ''), ['0', '1'], true)
            || (float) ($healthNoticeSettings['notice_attachment_max_mb'] ?? 0) < 0.5
            || (float) ($healthNoticeSettings['notice_attachment_max_mb'] ?? 0) > 30
            || (int) ($healthNoticeSettings['notice_attachment_expiry_hours'] ?? 0) < 1
            || (int) ($healthNoticeSettings['notice_attachment_expiry_hours'] ?? 0) > 720
            || !in_array((string) ($healthNoticeSettings['notice_card_density'] ?? ''), ['tight', 'compact', 'comfortable'], true)
            || !method_exists(ERCHub\PortalSettingsRepository::class, 'saveNoticeBoardSettings')
            || !method_exists(ERCHub\NoticeBoardRepository::class, 'purgeExpiredAttachments')
            || !method_exists(ERCHub\NoticeBoardRepository::class, 'attachmentStorageSummary')
            || !method_exists(ERCHub\NoticeBoardRepository::class, 'purgeAllAttachments')
            || !is_array($healthRota['staff'] ?? null)
            || count(array_filter(
                $healthRota['staff'],
                static fn (array $member): bool => !isset($member['assignments']) || !is_array($member['assignments'])
            )) > 0
            || !isset($healthRota['counts']['XX'])
            || (int) $healthRota['counts']['XX'] !== count(array_filter(
                $healthRota['staff'],
                static fn (array $member): bool => !empty($member['month_end_is_vacant'])
            ))
            || !is_array($healthTodaysShifts)
            || !method_exists(ERCHub\RotaRepository::class, 'fillPosition')
             || !method_exists(ERCHub\RotaRepository::class, 'vacatePosition')
             || !method_exists(ERCHub\NoticeBoardRepository::class, 'readership')
             || !method_exists(ERCHub\NoticeBoardRepository::class, 'replies')
             || !method_exists(ERCHub\NoticeBoardRepository::class, 'addReply')
             || !method_exists(ERCHub\NoticeBoardRepository::class, 'saveDisplayPeriod')
             || !method_exists(ERCHub\NoticeBoardRepository::class, 'saveTaxonomy')
             || !method_exists(ERCHub\LinkPreviewRepository::class, 'linkPreview')
             || !method_exists(ERCHub\LeaveRepository::class, 'respondToConditional')
             || !method_exists(ERCHub\LeaveRepository::class, 'saveReplenishmentSchedule')
             || !method_exists(ERCHub\LeaveRepository::class, 'cancelReplenishmentSchedule')
             || !method_exists(ERCHub\LeaveRepository::class, 'processDueReplenishments')
             || !method_exists(ERCHub\BrewFundRepository::class, 'verifyCheck')
             || !method_exists(ERCHub\MessageRepository::class, 'clearConversation')
            || !method_exists(ERCHub\MessageRepository::class, 'deleteConversation')
            || !method_exists(ERCHub\MessageRepository::class, 'deleteMessage')
            || !method_exists(ERCHub\MessageRepository::class, 'imageForUser')
            || !method_exists(ERCHub\MessageRepository::class, 'purgeExpiredImages')
            || !method_exists(ERCHub\MessageRepository::class, 'purgeAllImages')
            || !method_exists(ERCHub\MessageRepository::class, 'imageStorageSummary')
            || !in_array((string) ($healthPrivateMessageSettings['message_image_uploads_enabled'] ?? ''), ['0', '1'], true)
            || (float) ($healthPrivateMessageSettings['message_image_max_mb'] ?? 0) < 0.5
            || (float) ($healthPrivateMessageSettings['message_image_max_mb'] ?? 0) > 30
            || (int) ($healthPrivateMessageSettings['message_image_expiry_hours'] ?? 0) < 1
            || (int) ($healthPrivateMessageSettings['message_image_expiry_hours'] ?? 0) > 720
            || !in_array((string) ($healthPrivateMessageSettings['message_link_previews'] ?? ''), ['0', '1'], true)
            || !in_array((string) ($healthPrivateMessageSettings['message_allow_delete'] ?? ''), ['0', '1'], true)
            || !in_array((string) ($healthPrivateMessageSettings['message_allow_edit'] ?? ''), ['0', '1'], true)
            || !in_array((string) ($healthPrivateMessageSettings['message_groups_on_approval'] ?? ''), ['0', '1'], true)
            || !method_exists(ERCHub\MessageRepository::class, 'reviewGroupRequest')
            || !method_exists(ERCHub\PortalSettingsRepository::class, 'savePrivateMessageSettings')
            || !in_array((string) ($healthBrewFundSettings['brew_quick_entry_model_enabled'] ?? ''), ['0', '1'], true)
            || (int) ($healthBrewFundSettings['brew_visible_check_count'] ?? 0) < 1
            || (int) ($healthBrewFundSettings['brew_visible_check_count'] ?? 0) > 50
            || !method_exists(ERCHub\PortalSettingsRepository::class, 'saveBrewFundSettings')
             || !method_exists(ERCHub\TestCentreRepository::class, 'clearAssignmentHistory')
             || !method_exists(ERCHub\TestCentreRepository::class, 'deleteAttemptResult')
             || !method_exists(ERCHub\TestCentreRepository::class, 'progression')
             || !method_exists(ERCHub\TestCentreRepository::class, 'saveIntegrityRules')
             || !method_exists(ERCHub\TestCentreRepository::class, 'restoreIntegrityRules')
             || count($healthIntegrityRules) !== 15
             || count(array_filter(
                 $healthIntegrityRules,
                 static fn (array $rule): bool => !in_array(($rule['classification'] ?? ''), ['record', 'review', 'breach'], true)
             )) > 0
             || !method_exists(ERCHub\RotaRepository::class, 'savePrivateNote')
             || !is_array($healthRota['private_notes'] ?? null)
             || !method_exists(ERCHub\CallLogRepository::class, 'deleteCategory')
             || !method_exists(ERCHub\CallLogRepository::class, 'deletePriority')
             || !method_exists(ERCHub\ThreatLevelRepository::class, 'create')
             || !method_exists(ERCHub\ThreatLevelRepository::class, 'delete')
             || !method_exists(ERCHub\MessageRepository::class, 'setBlock')
             || !method_exists(ERCHub\MessageRepository::class, 'setLike')
             || !method_exists(ERCHub\MessageRepository::class, 'reportMessage')
             || !method_exists(ERCHub\TemplateRepository::class, 'restoreVersion')
             || !method_exists(ERCHub\TemplateRepository::class, 'recordUse')
             || !method_exists(ERCHub\TemplateRepository::class, 'reorder')
             || !method_exists(ERCHub\TemplateRepository::class, 'createCategory')
             || !method_exists(ERCHub\TemplateRepository::class, 'reorderCategories')
             || !is_array($healthTemplates['templates'] ?? null)
             || !is_array($healthSchoolReports['reports'] ?? null)
            || count($healthCountries['countries'] ?? []) < 249
            || !is_array($healthTraining['staff'] ?? null)
            || !is_array($healthTraining['assignments'] ?? null)
            || empty($healthActor['can_manage_countries'])
             || empty($healthActor['can_manage_school_reports'])
             || empty($healthActor['can_manage_templates'])
             || empty($healthTemplates['can_manage'])
             || !method_exists(ERCHub\PortalSettingsRepository::class, 'saveSiteSettings')
             || !method_exists(ERCHub\ReportPdf::class, 'testProgression')
             || !method_exists(ERCHub\ReportPdf::class, 'appraisal')
             || !method_exists(ERCHub\ReportPdf::class, 'threatLevelLog')
             || !method_exists(ERCHub\ReportPdf::class, 'schoolIncident')
             || !method_exists(ERCHub\AppraisalRepository::class, 'transition')
             || !method_exists(ERCHub\AppraisalRepository::class, 'respond')
             || !method_exists(ERCHub\AppraisalRepository::class, 'processDueMeetingReminders')
             || !is_array($healthAppraisals['records'] ?? null)
             || count($healthAppraisals['grades'] ?? []) < 5
             || count($healthAppraisals['criteria'] ?? []) < 6
            || !is_array($healthSiteEditor['text_sizes'] ?? null)
            || !is_array($healthSiteEditor['text_bold'] ?? null)
            || !method_exists(ERCHub\SiteEditorRepository::class, 'saveTextBold')
            || !in_array('logs', $healthNavigation, true)
            || !in_array('threat-level-log', $healthNavigation, true)
             || !in_array('call-log', $healthNavigation, true)
             || !in_array('wording-templates', $healthNavigation, true)
            || !in_array('appraisals', $healthNavigation, true)) {
            throw new RuntimeException('An ERC Hub application repository check failed.');
        }
        hub_json(['ok' => true, 'service' => 'erc-hub']);
    }

    if ($path === '/login') {
        if ($method === 'GET') {
            if ($signedIn = hub_auth()->user()) {
                hub_redirect(($signedIn['position'] ?? '') === 'Observer' ? '/observer' : '/dashboard');
            }
            $retryUsername = (string) ($_SESSION['login_retry_username'] ?? '');
            unset($_SESSION['login_retry_username']);
            hub_render('login', [
                'pageTitle' => 'Sign in',
                'csrfToken' => hub_auth()->csrfToken(),
                'error' => match ((string) ($_GET['session'] ?? '')) {
                    'refreshed' => 'That sign-in page had been open too long, so it has been refreshed. Please try again.',
                    'inactive' => 'You were signed out after a period of inactivity. Please sign in again.',
                    'revoked' => 'This account was signed out on another device, or its sessions were reset. Please sign in again.',
                    default => null,
                },
                'username' => $retryUsername,
                'siteSettings' => hub_portal_settings()->siteSettings(),
            ]);
        }
        if ($method === 'POST') {
            hub_require_csrf('/login');
            $username = trim((string) ($_POST['username'] ?? ''));
            $result = hub_auth()->attempt(
                $username,
                (string) ($_POST['password'] ?? ''),
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 0, 45)
            );
            if (!$result['ok']) {
                hub_render('login', [
                    'pageTitle' => 'Sign in',
                    'csrfToken' => hub_auth()->csrfToken(),
                    'error' => $result['message'],
                    'username' => $username,
                    'siteSettings' => hub_portal_settings()->siteSettings(),
                ], 422);
            }
            hub_flash('success', 'Welcome back, ' . ($result['user']['display_name'] ?? $result['user']['username']) . '.');
            hub_redirect(($result['user']['position'] ?? '') === 'Observer' ? '/observer' : '/dashboard', 303);
        }
    }

    $user = hub_auth()->user();
    if (!$user) {
        if (str_starts_with($path, '/api/')) {
            hub_json([
                'ok' => false,
                'error' => hub_auth()->timedOut() ? 'Your session timed out after inactivity.' : 'Sign in to continue.',
                'reason' => hub_auth()->timedOut() ? 'session_inactive' : (hub_auth()->revoked() ? 'session_revoked' : 'sign_in_required'),
            ], 401);
        }
        hub_redirect(hub_auth()->timedOut() ? '/login?session=inactive' : (hub_auth()->revoked() ? '/login?session=revoked' : '/login'));
    }

    if ($path === '/logout' && $method === 'POST') {
        hub_require_csrf();
        $scope = $_POST['scope'] ?? 'device';
        if (!in_array($scope, ['device', 'everywhere'], true)) {
            hub_json(['ok' => false, 'error' => 'Choose a valid sign-out option.'], 422);
        }
        if ($scope === 'everywhere') hub_auth()->logoutEverywhere();
        else hub_auth()->logout();
        hub_redirect('/login', 303);
    }

    // Frequent authentication checks should not run the module schedulers.
    if ($path === '/api/session/status' && $method === 'GET') {
        hub_json(['ok' => true, 'data' => [
            'user_id' => (int) $user['id'],
            'timeout_seconds' => hub_auth()->idleTimeoutSeconds(),
            'remaining_seconds' => hub_auth()->secondsUntilTimeout(),
        ]]);
    }
    if ($path === '/api/session/activity' && $method === 'POST') {
        hub_require_csrf();
        hub_auth()->recordActivity();
        hub_json(['ok' => true, 'data' => [
            'user_id' => (int) $user['id'],
            'timeout_seconds' => hub_auth()->idleTimeoutSeconds(),
            'remaining_seconds' => hub_auth()->secondsUntilTimeout(),
        ]]);
    }

    // Search is a scoped read. Typing must not trigger imports or module schedulers.
    if ($path === '/api/search') {
        if ($method !== 'GET') hub_json(['ok' => false, 'error' => 'Search is read-only.'], 405);
        try {
            hub_json(['ok' => true, 'data' => hub_search()->search($_GET['q'] ?? '', $user, $_GET['group'] ?? '', $_GET['before'] ?? '')]);
        } catch (InvalidArgumentException $error) {
            hub_json(['ok' => false, 'error' => $error->getMessage()], 422);
        }
    }

    // Connectivity checks are lightweight reads, not module maintenance or idle activity.
    if ($path === '/api/messages/presence' && $method === 'GET') {
        if (!ERCHub\ObserverAccess::allows($user, $path, $method, $_GET)) {
            hub_json(['ok' => false, 'error' => 'Private Messaging is not available to this account.'], 403);
        }
        hub_json(['ok' => true, 'data' => hub_account_presence()->forMessaging(
            (int) $user['id'], ERCHub\ObserverAccess::canMessageAction($user, 'start')
        )]);
    }

    $user['can_view_stripped_event_calendar'] = in_array('event_calendar', $user['disabled_modules'] ?? [], true)
        && hub_event_calendar()->canViewStripped($user);
    $strippedCalendarRequest = $user['can_view_stripped_event_calendar']
        && ERCHub\EventCalendarRepository::isStrippedReadRequest($path, $method, $_GET);
    if (($user['position'] ?? '') === 'Observer') {
        if ($path === '/observer' && $method === 'GET') {
            hub_auth()->recordActivity();
            hub_render('observer', [
                'pageTitle' => 'Observer',
                'activePage' => 'observer',
                'user' => $user,
                'csrfToken' => hub_auth()->csrfToken(),
                'siteSettings' => hub_portal_settings()->siteSettings(),
                'sessionIdleMinutes' => intdiv(hub_auth()->idleTimeoutSeconds(), 60),
            ]);
        }
        if (!$strippedCalendarRequest && !ERCHub\ObserverAccess::allows($user, $path, $method, $_GET)) {
            if (str_starts_with($path, '/api/')) {
                hub_json(['ok' => false, 'error' => 'This module is not available to your Observer account, or it is read-only.'], 403);
            }
            hub_redirect('/observer');
        }
        if (($path === '/' || $path === '/dashboard') && $method === 'GET') {
            hub_auth()->recordActivity();
            hub_render('observer', [
                'pageTitle' => 'Overview',
                'activePage' => 'dashboard',
                'overviewMode' => true,
                'user' => $user,
                'csrfToken' => hub_auth()->csrfToken(),
                'siteSettings' => hub_portal_settings()->siteSettings(),
                'sessionIdleMinutes' => intdiv(hub_auth()->idleTimeoutSeconds(), 60),
                'todaysShifts' => in_array('rota', $user['observer_modules'], true) ? hub_rota()->todaysShifts() : [],
                'latestNotices' => in_array('notices', $user['observer_modules'], true)
                    ? hub_notices()->latestForUser((int) $user['id'], 3) : [],
            ]);
        }
    } elseif ($path === '/observer') {
        hub_redirect('/dashboard');
    }
    if (!$strippedCalendarRequest && !ERCHub\PermissionRepository::allowsRankAccess($user, $path, $_GET)) {
        $message = 'This module is turned off for your account.';
        if (str_starts_with($path, '/api/')) {
            hub_json(['ok' => false, 'error' => $message], 403);
        }
        hub_flash('error', $message);
        hub_redirect('/dashboard', 303);
    }
    if (!ERCHub\PermissionRepository::allowsRankWrite($user, $path, $method)) {
        if (str_starts_with($path, '/api/')) {
            hub_json(['ok' => false, 'error' => 'Your access to this module is read-only.'], 403);
        }
        hub_redirect('/tests');
    }

    if ($method === 'GET' && preg_match('#^/api/sentryp-tracker/(\d+)/tracking-status$#D', $path, $trackingMatch)) {
        try {
            $trip = hub_sentryp_tracker()->trackingLink((int) $trackingMatch[1], $user);
        } catch (InvalidArgumentException) {
            hub_json(['ok' => false, 'error' => 'This tracker entry is not available.'], 404);
        }
        // A slow parent map must never hold the user's Hub session lock.
        session_write_close();
        header('Cache-Control: private, no-store');
        require_once ERC_HUB_ROOT . '/src/SenTrypTrackingStatus.php';
        $status = new ERCHub\SenTrypTrackingStatus(sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-hub-sentryp-status-v1');
        hub_json(['ok' => true, 'data' => $status->status($trip['url'], $trip['current']) + ['entry_version' => $trip['version']]]);
    }

    // A full page visit is a user action. Background HTML refreshes, live
    // streams and API polling must not keep an otherwise idle session alive.
    if ($method === 'GET'
        && !str_starts_with($path, '/api/')
        && strcasecmp((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''), 'XMLHttpRequest') !== 0) {
        hub_auth()->recordActivity();
    }

    // Live-module reconnects keep this request-driven scheduler accurate to
    // roughly the minute without making page rendering wait on another worker.
    try {
        $processedReplenishments = hub_leave()->processDueReplenishments();
        if ($processedReplenishments > 0) {
            hub_live_updates()->touch('leave');
        }
    } catch (Throwable $throwable) {
        error_log('Leave replenishment scheduler failed: ' . $throwable->getMessage());
    }
    try {
        hub_appraisals()->processDueMeetingReminders();
    } catch (Throwable $throwable) {
        error_log('Appraisal meeting reminder scheduler failed: ' . $throwable->getMessage());
    }
    try {
        hub_custom_notifications()->processDue();
    } catch (Throwable $throwable) {
        error_log('Custom notification scheduler failed: ' . $throwable->getMessage());
    }

    if ($path === '/account/preferences' && $method === 'POST') {
        hub_require_csrf();
        try {
            hub_account_preferences()->saveForUser((int) $user['id'], ['appraisal_font' => $_POST['appraisal_font'] ?? null]);
            hub_flash('success', 'Appraisals font saved.');
        } catch (InvalidArgumentException $error) {
            hub_flash('error', $error->getMessage());
        }
        hub_redirect('/account#my-profile', 303);
    }

    if ($path === '/account/password' && $method === 'POST') {
        hub_require_csrf();
        try {
            hub_auth()->changePassword($_POST, (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            hub_flash('success', 'Password changed. Other Hub sessions will need to sign in again.');
        } catch (InvalidArgumentException $error) {
            hub_flash('error', $error->getMessage());
        }
        hub_redirect('/account#change-password', 303);
    }

    if (str_starts_with($path, '/api/')) {
        if ($method !== 'GET') {
            hub_require_csrf();
        }

        if (preg_match('#^/api/admin/p-files(?:/|$)#', $path)) hub_personal_file_api($path, $method, $user);
        if (preg_match('#^/api/admin/employee-shifts(?:/|$)#', $path)) hub_employee_shift_api($path, $method, $user);
        if (preg_match('#^/api/daily-tasks(?:/|$)#', $path)) hub_daily_task_api($path, $method, $user);
        if (preg_match('#^/api/dossier(?:/|$)#', $path)) hub_dossier_api($path, $method, $user);
        if (preg_match('#^/api/schematics(?:/|$)#', $path)) hub_schematic_api($path, $method, $user, $requestMethod === 'HEAD');

        if (preg_match('#^/api/admin/playground/notices(?:/|$)#', $path)) {
            if (empty($user['can_manage_permissions'])) {
                hub_json(['ok' => false, 'error' => 'Only Administrators can use the Notice Board Lab.'], 403);
            }
            $lab = new ERCHub\NoticeBoardPlayground(hub_notices(), $user, date_default_timezone_get());
            if ($path === '/api/admin/playground/notices' && $method === 'GET') {
                $noticeSettings = hub_portal_settings()->noticeBoardSettings();
                hub_json(['ok' => true, 'data' => $lab->overview(
                    (string) ($_GET['month'] ?? ''),
                    (string) ($noticeSettings['notice_default_display_period'] ?? 'week'),
                    (string) ($noticeSettings['notice_priority_ordering'] ?? '1') === '1'
                )]);
            }
            if ($path === '/api/admin/playground/notices' && $method === 'POST') {
                hub_json(['ok' => true, 'notice' => $lab->saveNotice(null, hub_json_input())], 201);
            }
            if ($path === '/api/admin/playground/notices/reset' && $method === 'POST') {
                $lab->reset();
                hub_json(['ok' => true]);
            }
            if ($path === '/api/admin/playground/notices/preferences' && $method === 'POST') {
                $payload = hub_json_input();
                hub_json(['ok' => true, 'data' => ['display_period' => $lab->saveDisplayPeriod((string) ($payload['display_period'] ?? ''))]]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/read$#', $path, $matches) && $method === 'POST') {
                $payload = hub_json_input();
                hub_json(['ok' => true, 'data' => $lab->setRead((int) $matches[1], filter_var($payload['read'] ?? false, FILTER_VALIDATE_BOOL))]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/favourite$#', $path, $matches) && $method === 'POST') {
                $payload = hub_json_input();
                hub_json(['ok' => true, 'favourite' => $lab->setFavourite(
                    (int) $matches[1],
                    filter_var($payload['favourite'] ?? false, FILTER_VALIDATE_BOOL)
                )]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/readers$#', $path, $matches) && $method === 'GET') {
                hub_json(['ok' => true, 'data' => $lab->readership((int) $matches[1])]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/replies$#', $path, $matches) && $method === 'GET') {
                hub_json(['ok' => true, 'data' => $lab->replies((int) $matches[1])]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/replies$#', $path, $matches) && $method === 'POST') {
                $payload = hub_json_input();
                hub_json(['ok' => true, 'data' => $lab->addReply((int) $matches[1], (string) ($payload['reply'] ?? ''))], 201);
            }
            if ($method === 'POST' && preg_match('#^/api/admin/playground/notices/([1-9]\d*)/replies/([1-9]\d*)/like$#D', $path, $matches)) {
                $liked = hub_json_input()['liked'] ?? null;
                if (!is_bool($liked)) throw new InvalidArgumentException('Choose whether to like this reply.');
                hub_json(['ok' => true, 'data' => $lab->setReplyLike((int) $matches[1], (int) $matches[2], $liked)]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/replies/(\d+)$#', $path, $matches) && $method === 'POST') {
                $payload = hub_json_input();
                hub_json(['ok' => true, 'data' => $lab->editReply((int) $matches[1], (int) $matches[2],
                    (string) ($payload['reply'] ?? ''), isset($payload['previous_reply']) ? (string) $payload['previous_reply'] : null)]);
            }
            if ($method === 'DELETE' && preg_match('#^/api/admin/playground/notices/(\d+)/replies/(\d+)$#D', $path, $matches)) {
                hub_json(['ok' => true, 'data' => $lab->deleteReply((int) $matches[1], (int) $matches[2])]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)/archive$#', $path, $matches) && $method === 'POST') {
                $lab->archive((int) $matches[1]);
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/admin/playground/notices/(\d+)$#', $path, $matches) && $method === 'POST') {
                hub_json(['ok' => true, 'notice' => $lab->saveNotice((int) $matches[1], hub_json_input())]);
            }
            hub_json(['ok' => false, 'error' => 'Playground action not found.'], 404);
        }


        if ($path === '/api/account/preferences' && $method === 'POST') {
            hub_json(['ok' => true, 'data' => hub_account_preferences()->saveForUser((int) $user['id'], hub_json_input())]);
        }

        if ($path === '/api/account/password' && $method === 'POST') {
            hub_auth()->changePassword(hub_json_input(), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
            hub_json(['ok' => true]);
        }

        if ($path === '/api/account/rota-colours' && $method === 'POST') {
            hub_json(['ok' => true, 'data' => hub_colour_profiles()->saveForUser((int) $user['id'], 'rota', hub_json_input())]);
        }
        if (preg_match('#^/api/account/colour-profiles/(rota|countries)$#', $path, $colourProfileMatch) && $method === 'POST') {
            hub_json(['ok' => true, 'data' => hub_colour_profiles()->saveForUser((int) $user['id'], $colourProfileMatch[1], hub_json_input())]);
        }

        if ($path === '/api/notifications' || str_starts_with($path, '/api/notifications/')) {
            $inbox = $_GET['inbox'] ?? ERCHub\NotificationRepository::ACTIVITY_INBOX;
            if (!in_array($inbox, [ERCHub\NotificationRepository::ACTIVITY_INBOX, ERCHub\NotificationRepository::MESSAGES_INBOX], true)) {
                throw new InvalidArgumentException('Choose a valid notification inbox.');
            }
            $canAccessMessages = ERCHub\PermissionRepository::allowsRankAccess($user, '/messages');
            if (!$canAccessMessages && $inbox === ERCHub\NotificationRepository::MESSAGES_INBOX) {
                hub_json(['ok' => false, 'error' => 'Private Messaging is not available to this account.'], 403);
            }
            $notificationUserId = (int) $user['id'];
            $notificationRepository = hub_notifications();
            $limit = (int) ($_GET['limit'] ?? 8);
            if ($path === '/api/notifications' && $method === 'GET') {
                $summary = $notificationRepository->inboxesForUser($notificationUserId, $limit, $user, $inbox);
                $summary['message_unread_count'] = $canAccessMessages ? hub_messages()->summary($notificationUserId)['unread_count'] : 0;
                $summary['hours_review_count'] = hub_hours_tracker()->reviewCount($user);
                hub_json(['ok' => true, 'data' => $summary]);
            }
            if ($path === '/api/notifications' && $method === 'DELETE') {
                $payload = hub_json_input();
                if (array_key_exists('ids', $payload)) {
                    if (!is_array($payload['ids'])) throw new InvalidArgumentException('Select valid notifications.');
                    $deleted = $notificationRepository->deleteSelectedForUser($notificationUserId, $payload['ids'], $inbox);
                } else {
                    if ($payload !== []) throw new InvalidArgumentException('Choose notifications to delete.');
                    $deleted = $notificationRepository->deleteAllForUser($notificationUserId, $inbox);
                }
                hub_json(['ok' => true, 'deleted_count' => $deleted, 'data' => $notificationRepository->inboxesForUser($notificationUserId, 100, $user, $inbox)]);
            }
            if ($path === '/api/notifications/read' && $method === 'POST') {
                $payload = hub_json_input();
                $updated = $notificationRepository->markRead(
                    $notificationUserId,
                    is_array($payload['ids'] ?? null) ? $payload['ids'] : [],
                    filter_var($payload['all'] ?? false, FILTER_VALIDATE_BOOL),
                    $inbox
                );
                hub_json(['ok' => true, 'updated' => $updated, 'data' => $notificationRepository->inboxesForUser($notificationUserId, $limit, $user, $inbox)]);
            }
            if (preg_match('#^/api/notifications/(\d+)$#D', $path, $matches) && $method === 'DELETE') {
                if (!$notificationRepository->deleteForUser($notificationUserId, (int) $matches[1], $inbox)) {
                    throw new InvalidArgumentException('That notification has already been removed.');
                }
                hub_json(['ok' => true, 'deleted' => true, 'data' => $notificationRepository->inboxesForUser($notificationUserId, 8, $user, $inbox)]);
            }
        }

        if ($path === '/api/admin/sops') {
            $manageSops = !empty($user['can_manage_sops']);
            if (!$manageSops && empty($user['can_write_sops'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to edit SOPs.'], 403);
            }
            if ($method === 'POST') {
                $input = hub_json_input();
                if (!$manageSops && ($input['action'] ?? null) !== 'save') {
                    hub_json(['ok' => false, 'error' => 'SOP management is required for this action.'], 403);
                }
                $id = isset($input['id']) ? filter_var($input['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
                if ($id === false || ($id === null && ($input['action'] ?? null) !== 'save')) {
                    throw new InvalidArgumentException('Choose a valid procedure.');
                }
                match ($input['action'] ?? '') {
                    'save' => hub_sops()->save($id, $input, $manageSops),
                    'archive' => hub_sops()->setArchived($id, true),
                    'restore' => hub_sops()->setArchived($id, false),
                    'up' => hub_sops()->move($id, -1),
                    'down' => hub_sops()->move($id, 1),
                    default => throw new InvalidArgumentException('Choose a valid SOP action.'),
                };
            } elseif ($method !== 'GET') {
                hub_json(['ok' => false, 'error' => 'Method not allowed.'], 405);
            }
            hub_json(['ok' => true, 'data' => hub_sops()->catalogue($manageSops)]);
        }

        if ($path === '/api/training' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->forUser((int) $user['id']))]);
        }
        if (preg_match('#^/api/training/(\d+)/read$#', $path, $matches) && $method === 'POST') {
            hub_training()->recordRead((int) $matches[1], null, (int) $user['id'], false);
            hub_live_updates()->touch('training');
            hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->forUser((int) $user['id']))]);
        }
        if (str_starts_with($path, '/api/admin/training')) {
            if (empty($user['can_manage_training'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage training.'], 403);
            }
            if ($path === '/api/admin/training' && $method === 'GET') {
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if ($path === '/api/admin/training/items' && $method === 'POST') {
                $id = hub_training()->saveItem(null, hub_json_input());
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'id' => $id, 'data' => hub_reading_list_data(hub_training()->adminOverview())], 201);
            }
            if (preg_match('#^/api/admin/training/items/(\d+)$#', $path, $matches) && $method === 'POST') {
                hub_training()->saveItem((int) $matches[1], hub_json_input());
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if ($path === '/api/admin/training/assignments' && $method === 'POST') {
                $input = hub_json_input();
                $count = hub_training()->assign(
                    (int) ($input['item_id'] ?? 0),
                    is_array($input['staff_ids'] ?? null) ? $input['staff_ids'] : [],
                    isset($input['due_on']) ? (string) $input['due_on'] : null,
                    $user
                );
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'count' => $count, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if ($path === '/api/admin/training/assignments/all' && $method === 'POST') {
                $input = hub_json_input();
                $count = hub_training()->assignAll(
                    is_array($input['staff_ids'] ?? null) ? $input['staff_ids'] : [],
                    isset($input['due_on']) ? (string) $input['due_on'] : null,
                    $user
                );
                if ($count > 0) hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'count' => $count, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if ($path === '/api/admin/training/staff' && $method === 'POST') {
                $id = hub_training()->saveStaff(null, hub_json_input(), $user);
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'id' => $id, 'data' => hub_reading_list_data(hub_training()->adminOverview())], 201);
            }
            if (preg_match('#^/api/admin/training/staff/(\d+)/(archive|restore)$#', $path, $matches) && $method === 'POST') {
                hub_training()->setStaffArchived((int) $matches[1], $matches[2] === 'archive', $user);
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if (preg_match('#^/api/admin/training/staff/(\d+)$#', $path, $matches) && in_array($method, ['POST', 'DELETE'], true)) {
                if ($method === 'DELETE') hub_training()->deleteStaff((int) $matches[1], $user);
                else hub_training()->saveStaff((int) $matches[1], hub_json_input(), $user);
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if (preg_match('#^/api/admin/training/assignments/(\d+)$#', $path, $matches) && $method === 'POST') {
                hub_training()->saveAssignment((int) $matches[1], hub_json_input());
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if (preg_match('#^/api/admin/training/assignments/(\d+)/read$#', $path, $matches) && $method === 'POST') {
                $input = hub_json_input();
                hub_training()->recordRead((int) $matches[1], isset($input['date']) ? (string) $input['date'] : null, (int) $user['id'], true);
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
            if (preg_match('#^/api/admin/training/readings/(\d+)$#', $path, $matches) && $method === 'DELETE') {
                hub_training()->voidRead((int) $matches[1], (int) $user['id']);
                hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => hub_reading_list_data(hub_training()->adminOverview())]);
            }
        }

        if ($path === '/api/development-tracker' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_development_tracker()->overview($user, $_GET)]);
        }
        if ($path === '/api/development-tracker' && $method === 'POST') {
            hub_json(['ok' => true, 'entry' => hub_development_tracker()->save(null, hub_json_input(), $user)], 201);
        }
        if (preg_match('#^/api/development-tracker/(\d+)$#D', $path, $developmentMatch)) {
            if ($method === 'GET') hub_json(['ok' => true, 'entry' => hub_development_tracker()->detail((int) $developmentMatch[1], $user)]);
            if ($method === 'POST') hub_json(['ok' => true, 'entry' => hub_development_tracker()->save((int) $developmentMatch[1], hub_json_input(), $user)]);
        }
        if (preg_match('#^/api/development-tracker/(\d+)/activity$#D', $path, $developmentMatch) && $method === 'GET') {
            hub_json(['ok' => true, 'activity' => hub_development_tracker()->activity((int) $developmentMatch[1], $user, (int) ($_GET['before'] ?? 0))]);
        }
        if (preg_match('#^/api/development-tracker/(\d+)/(status|tick|archive|restore|comment)$#D', $path, $developmentMatch) && $method === 'POST') {
            hub_json(['ok' => true, 'entry' => hub_development_tracker()->action((int) $developmentMatch[1], $developmentMatch[2], hub_json_input(), $user)]);
        }

        if ($path === '/api/event-calendar' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_event_calendar()->overview($user, (string) ($_GET['from'] ?? date('Y-m-01')), (string) ($_GET['to'] ?? date('Y-m-t')), ($_GET['deleted'] ?? '') === '1')]);
        }
        if ($path === '/api/event-calendar/export' && $method === 'GET') {
            $calendarFile = hub_event_calendar()->ical($user, (string) ($_GET['from'] ?? date('Y-m-01')), (string) ($_GET['to'] ?? date('Y-m-t')));
            header('Content-Type: text/calendar; charset=utf-8');
            header('Content-Disposition: attachment; filename="erc-hub-events.ics"');
            header('Cache-Control: private, no-store');
            echo $calendarFile;
            exit;
        }
        if ($path === '/api/event-calendar' && $method === 'POST') {
            hub_json(['ok' => true, 'event' => hub_event_calendar()->save(null, hub_json_input(), $user)], 201);
        }
        if (preg_match('#^/api/event-calendar/(\d+)$#D', $path, $calendarMatch)) {
            if ($method === 'GET') hub_json(['ok' => true, 'event' => hub_event_calendar()->detail((int) $calendarMatch[1], $user, $_GET['occurrence_date'] ?? null)]);
            if ($method === 'POST') hub_json(['ok' => true, 'event' => hub_event_calendar()->save((int) $calendarMatch[1], hub_json_input(), $user)]);
        }
        if (preg_match('#^/api/event-calendar/(\d+)/(delete|restore|rota)$#D', $path, $calendarMatch) && $method === 'POST') {
            $calendarEvent = $calendarMatch[2] === 'rota'
                ? hub_event_calendar()->linkRota((int) $calendarMatch[1], hub_json_input(), $user)
                : hub_event_calendar()->archive((int) $calendarMatch[1], hub_json_input(), $user, $calendarMatch[2] === 'restore');
            hub_json(['ok' => true, 'event' => $calendarEvent]);
        }
        if (preg_match('#^/api/event-calendar/categories(?:/(\d+))?$#D', $path, $calendarMatch) && $method === 'POST') {
            hub_json(['ok' => true, 'categories' => hub_event_calendar()->saveCategory(isset($calendarMatch[1]) ? (int) $calendarMatch[1] : null, hub_json_input(), $user)]);
        }
        if ($path === '/api/sentryp-trip-data' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_sentryp_trip_data()->overview($user, ($_GET['deleted'] ?? '') === '1')]);
        }
        if ($path === '/api/sentryp-trip-data' && $method === 'POST') {
            $entry = hub_sentryp_trip_data()->save(null, hub_json_input(), $user);
            hub_live_updates()->touch('sentryp-trip-data');
            hub_json(['ok' => true, 'entry' => $entry], 201);
        }
        if (preg_match('#^/api/sentryp-trip-data/(\d+)$#D', $path, $tripDataMatch)) {
            if ($method === 'GET') hub_json(['ok' => true] + hub_sentryp_trip_data()->detail((int) $tripDataMatch[1], $user));
            if ($method === 'POST') {
                $entry = hub_sentryp_trip_data()->save((int) $tripDataMatch[1], hub_json_input(), $user);
                hub_live_updates()->touch('sentryp-trip-data');
                hub_json(['ok' => true, 'entry' => $entry]);
            }
        }
        if (preg_match('#^/api/sentryp-trip-data/(\d+)/(archive|restore)$#D', $path, $tripDataMatch) && $method === 'POST') {
            $entry = hub_sentryp_trip_data()->archive((int) $tripDataMatch[1], hub_json_input(), $user, $tripDataMatch[2] === 'restore');
            hub_live_updates()->touch('sentryp-trip-data');
            hub_json(['ok' => true, 'entry' => $entry]);
        }
        if ($path === '/api/sentryp-tracker' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_sentryp_tracker()->overview($user, (string) ($_GET['month'] ?? ''), ($_GET['archived'] ?? '') === '1')]);
        }
        if ($path === '/api/sentryp-tracker' && $method === 'POST') {
            $entry = hub_sentryp_tracker()->save(null, hub_json_input(), $user);
            hub_live_updates()->touch('sentryp-tracker');
            hub_json(['ok' => true, 'entry' => $entry], 201);
        }
        if (preg_match('#^/api/sentryp-tracker/(\d+)$#D', $path, $sentrypMatch)) {
            if ($method === 'GET') hub_json(['ok' => true, 'entry' => hub_sentryp_tracker()->detail((int) $sentrypMatch[1], $user)]);
            if ($method === 'POST') {
                $entry = hub_sentryp_tracker()->save((int) $sentrypMatch[1], hub_json_input(), $user);
                hub_live_updates()->touch('sentryp-tracker');
                hub_json(['ok' => true, 'entry' => $entry]);
            }
        }
        if (preg_match('#^/api/sentryp-tracker/(\d+)/(archive|restore)$#D', $path, $sentrypMatch) && $method === 'POST') {
            $entry = hub_sentryp_tracker()->archive((int) $sentrypMatch[1], hub_json_input(), $user, $sentrypMatch[2] === 'restore');
            hub_live_updates()->touch('sentryp-tracker');
            hub_json(['ok' => true, 'entry' => $entry]);
        }
        if ($path === '/api/sentryp-tracker/codes' && $method === 'POST') {
            $payload = hub_json_input();
            hub_sentryp_tracker()->saveCode((string) ($payload['code'] ?? ''), $payload, $user, ($payload['remove'] ?? false) === true);
            hub_live_updates()->touch('sentryp-tracker');
            hub_json(['ok' => true]);
        }
        if ($path === '/api/countries' && $method === 'GET') {
            if ((string) ($_GET['view'] ?? '') === 'all') {
                hub_json(['ok' => true, 'data' => hub_countries()->assignmentDirectory($user)]);
            }
            $manage = in_array((string) ($_GET['view'] ?? ''), ['manage', 'staff', 'sets'], true);
            if ($manage && empty($user['can_manage_countries'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage Countries.'], 403);
            }
            hub_json(['ok' => true, 'data' => hub_countries()->overview($user, $manage)]);
        }
        if ($path === '/api/countries/sets' && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $input = hub_json_input();
            $code = hub_countries()->addSet((string) ($input['name'] ?? ''), $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'code' => $code, 'data' => hub_countries()->overview($user, true)], 201);
        }
        if (preg_match('#^/api/countries/sets/([A-Za-z0-9_]+)$#D', $path, $setMatches) && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $input = hub_json_input();
            hub_countries()->renameSet((string) $setMatches[1], (string) ($input['name'] ?? ''), $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'data' => hub_countries()->overview($user, true)]);
        }
        if (preg_match('#^/api/countries/sets/([A-Za-z0-9_]+)$#D', $path, $setMatches) && $method === 'DELETE') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $count = hub_countries()->deleteSet((string) $setMatches[1], $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'count' => $count, 'data' => hub_countries()->overview($user, true)]);
        }
        if ($path === '/api/countries/staff' && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $input = hub_json_input();
            $id = hub_countries()->addStaff((string) ($input['name'] ?? ''), !empty($input['user_id']) ? (int) $input['user_id'] : null, $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'id' => $id, 'data' => hub_countries()->overview($user, true)], 201);
        }
        if (preg_match('#^/api/countries/staff/(\d+)/account$#D', $path, $staffMatches) && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $input = hub_json_input();
            $count = hub_countries()->setStaffAccount((int) $staffMatches[1], !empty($input['user_id']) ? (int) $input['user_id'] : null, $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'count' => $count, 'data' => hub_countries()->overview($user, true)]);
        }
        if (preg_match('#^/api/countries/staff/(\d+)$#D', $path, $staffMatches) && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $input = hub_json_input();
            $count = hub_countries()->renameStaff((int) $staffMatches[1], (string) ($input['name'] ?? ''), $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'count' => $count, 'data' => hub_countries()->overview($user, true)]);
        }
        if (preg_match('#^/api/countries/staff/(\d+)$#D', $path, $staffMatches) && $method === 'DELETE') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $count = hub_countries()->deleteStaff((int) $staffMatches[1], $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'count' => $count, 'data' => hub_countries()->overview($user, true)]);
        }
        if ($path === '/api/countries' && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            $id = hub_countries()->saveCountry(null, hub_json_input(), $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'id' => $id, 'data' => hub_countries()->overview($user, true)], 201);
        }
        if (preg_match('#^/api/countries/(\d+)$#D', $path, $countryMatches) && $method === 'POST') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            hub_countries()->saveCountry((int) $countryMatches[1], hub_json_input(), $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'data' => hub_countries()->overview($user, true)]);
        }
        if (preg_match('#^/api/countries/(\d+)$#D', $path, $countryMatches) && $method === 'DELETE') {
            if (empty($user['can_manage_countries'])) hub_json(['ok' => false, 'error' => 'Countries management is not available.'], 403);
            hub_countries()->deleteCountry((int) $countryMatches[1], $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'data' => hub_countries()->overview($user, true)]);
        }
        if (preg_match('#^/api/countries/(\d+)/components/(local_intel|embassy|country_intel)$#D', $path, $countryMatches) && $method === 'POST') {
            hub_countries()->saveComponent((int) $countryMatches[1], (string) $countryMatches[2], hub_json_input(), $user);
            hub_live_updates()->touch('countries');
            hub_json(['ok' => true, 'data' => hub_countries()->overview($user, !empty($user['can_manage_countries']) && (string) ($_GET['view'] ?? '') === 'manage')]);
        }
        if ($path === '/api/messages' && $method === 'GET') {
            $messageOverview = hub_messages()->overview(
                (int) $user['id'], ERCHub\ObserverAccess::canMessageAction($user, 'start')
            );
            if (($user['position'] ?? '') === 'Administrator') {
                $messageOverview['open_report_count'] = hub_messages()->openReportCount($user);
            }
            hub_json(['ok' => true, 'data' => $messageOverview]);
        }
        if ($path === '/api/messages' && $method === 'POST') {
            $multipart = str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
            $payload = $multipart ? $_POST : hub_json_input();
            $recipientIds = $payload['recipient_user_ids'] ?? [$payload['recipient_user_id'] ?? 0];
            if (!is_array($recipientIds)) throw new InvalidArgumentException('Choose valid recipients.');
            $isGroup = ($payload['mode'] ?? 'separate') === 'group';
            $result = $isGroup ? hub_messages()->startGroup((int) $user['id'], $recipientIds,
                (string) ($payload['group_name'] ?? ''), (string) ($payload['message'] ?? ''), $user,
                $_FILES['attachments'] ?? $_FILES['attachment'] ?? $_FILES['image'] ?? null
            ) : hub_messages()->startMany(
                (int) $user['id'],
                $recipientIds,
                (string) ($payload['message'] ?? ''),
                $user,
                $_FILES['attachments'] ?? $_FILES['attachment'] ?? $_FILES['image'] ?? null
            );
            hub_live_updates()->touchMessageUsers(
                (int) $user['id'],
                ...array_values(array_unique([...$result['recipient_user_ids'], ...($result['moderation_user_ids'] ?? [])]))
            );
            hub_json(['ok' => true] + $result, 201);
        }
        if ($path === '/api/messages/admin/groups' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_messages()->groupsForAdmin($user)]);
        }
        if (preg_match('#^/api/messages/admin/groups/(\d+)$#D', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->moderateGroup((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touchMessageUsers(...$result['recipient_user_ids']);
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/group-requests/(\d+)/(approve|reject)$#D', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->reviewGroupRequest((int) $matches[1], $matches[2], $user);
            hub_live_updates()->touchMessageUsers(...$result['recipient_user_ids']);
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/group$#D', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->updateGroup((int) $matches[1], (int) $user['id'], hub_json_input(), $user);
            hub_live_updates()->touchMessageUsers(...$result['recipient_user_ids']);
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/selection/(forward|delete)$#D', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->applySelection((int) $matches[1], $matches[2], hub_json_input(), $user);
            hub_live_updates()->touchMessageUsers((int) $user['id'], ...($result['recipient_user_ids'] ?? $result['data']['conversation']['recipient_user_ids'] ?? []));
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/messages/(\d+)/forward$#D', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            if (!is_array($payload['recipient_user_ids'] ?? []) || !is_array($payload['conversation_ids'] ?? [])) throw new InvalidArgumentException('Choose forwarding destinations.');
            $result = hub_messages()->forward((int) $matches[1], (int) $matches[2], (int) $user['id'],
                $payload['recipient_user_ids'] ?? [], $payload['conversation_ids'] ?? [], $user);
            hub_live_updates()->touchMessageUsers(...$result['recipient_user_ids']);
            hub_json(['ok' => true] + $result, 201);
        }
        if ($path === '/api/messages/reports' && $method === 'GET') {
            hub_json([
                'ok' => true,
                'data' => hub_messages()->reportsForAdmin($user),
                'open_count' => hub_messages()->openReportCount($user),
            ]);
        }
        if (preg_match('#^/api/messages/reports/(\d+)/review$#', $path, $matches) && $method === 'POST') {
            hub_json(['ok' => true] + hub_messages()->reviewReport((int) $matches[1], $user));
        }
        if (preg_match('#^/api/messages/(?:images|attachments)/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_stream_attachment(hub_messages()->imageForUser((int) $matches[1], (int) $user['id']), $requestMethod === 'HEAD');
        }
        if (preg_match('#^/api/messages/(\d+)/read$#', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->markRead((int) $matches[1], (int) $user['id']);
            hub_live_updates()->touchMessageUsers(
                (int) $user['id'],
                ...($result['recipient_user_ids'] ?? [])
            );
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/clear$#', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->clearConversation((int) $matches[1], (int) $user['id']);
            hub_live_updates()->touch(hub_live_updates()->messageChannel((int) $user['id']));
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/delete$#', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->deleteConversation((int) $matches[1], (int) $user['id']);
            hub_live_updates()->touch(hub_live_updates()->messageChannel((int) $user['id']));
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/typing$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $result = hub_messages()->setTyping(
                (int) $matches[1],
                (int) $user['id'],
                filter_var($payload['is_typing'] ?? false, FILTER_VALIDATE_BOOL)
            );
            hub_live_updates()->touchMessageUsers(...($result['recipient_user_ids'] ?? []));
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/presence$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $result = hub_messages()->setViewing(
                (int) $matches[1],
                (int) $user['id'],
                filter_var($payload['is_viewing'] ?? false, FILTER_VALIDATE_BOOL)
            );
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/block$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $result = hub_messages()->setBlock(
                (int) $matches[1], (int) $user['id'],
                filter_var($payload['blocked'] ?? false, FILTER_VALIDATE_BOOL)
            );
            hub_live_updates()->touchMessageUsers((int) $user['id'], ...($result['data']['conversation']['recipient_user_ids'] ?? []));
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/messages/(\d+)/like$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $result = hub_messages()->setLike(
                (int) $matches[1], (int) $matches[2], (int) $user['id'],
                filter_var($payload['liked'] ?? false, FILTER_VALIDATE_BOOL)
            );
            hub_live_updates()->touchMessageUsers((int) $user['id'], ...($result['data']['conversation']['recipient_user_ids'] ?? []));
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/messages/(\d+)/report$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            hub_json(['ok' => true] + hub_messages()->reportMessage(
                (int) $matches[1], (int) $matches[2], (int) $user['id'],
                (string) ($payload['reason'] ?? '')
            ));
        }
        if (preg_match('#^/api/messages/(\d+)/messages/(\d+)/delete$#', $path, $matches) && $method === 'POST') {
            $result = hub_messages()->deleteMessage(
                (int) $matches[1],
                (int) $matches[2],
                (int) $user['id']
            );
            hub_live_updates()->touchMessageUsers(
                (int) $user['id'],
                ...($result['data']['conversation']['recipient_user_ids'] ?? [])
            );
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)/messages/(\d+)/edit$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $result = hub_messages()->editMessage(
                (int) $matches[1],
                (int) $matches[2],
                (int) $user['id'],
                (string) ($payload['message'] ?? '')
            );
            if (!empty($result['changed'])) {
                hub_live_updates()->touchMessageUsers(
                    (int) $user['id'],
                    ...($result['data']['conversation']['recipient_user_ids'] ?? [])
                );
            }
            hub_json(['ok' => true] + $result);
        }
        if (preg_match('#^/api/messages/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_messages()->conversation(
                (int) $matches[1],
                (int) $user['id'],
                isset($_GET['around']) ? (filter_var($_GET['around'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0) : null
            )]);
        }
        if (preg_match('#^/api/messages/(\d+)$#', $path, $matches) && $method === 'POST') {
            $multipart = str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data');
            $payload = $multipart ? $_POST : hub_json_input();
            $result = hub_messages()->reply(
                (int) $matches[1],
                (int) $user['id'],
                (string) ($payload['message'] ?? ''),
                (int) ($payload['reply_to_message_id'] ?? 0) ?: null,
                $user,
                $_FILES['attachments'] ?? $_FILES['attachment'] ?? $_FILES['image'] ?? null
            );
            hub_live_updates()->touchMessageUsers(
                (int) $user['id'],
                ...($result['data']['conversation']['recipient_user_ids'] ?? [])
            );
            hub_json(['ok' => true] + $result);
        }

        if ($path === '/api/site-editor/content' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_site_editor()->saveContent(
                (string) ($payload['key'] ?? ''),
                (string) ($payload['value'] ?? ''),
                filter_var($payload['reset'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            )]);
        }
        if ($path === '/api/site-editor/navigation' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_site_editor()->saveNavigation(
                $payload['orders'] ?? [],
                filter_var($payload['reset'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            )]);
        }
        if ($path === '/api/site-editor/navigation/size' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_site_editor()->saveNavigationSize(
                (string) ($payload['id'] ?? ''),
                $payload['size'] ?? 100,
                filter_var($payload['reset'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            )]);
        }
        if ($path === '/api/site-editor/navigation/colour' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_site_editor()->saveNavigationColour(
                (string) ($payload['id'] ?? ''),
                (string) ($payload['colour'] ?? ''),
                filter_var($payload['reset'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            )]);
        }
        if ($path === '/api/site-editor/text/size' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_site_editor()->saveTextSize(
                (string) ($payload['key'] ?? ''),
                $payload['size'] ?? 100,
                filter_var($payload['reset'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            )]);
        }
        if ($path === '/api/site-editor/text/bold' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_site_editor()->saveTextBold(
                (string) ($payload['key'] ?? ''),
                $payload['bold'] ?? false,
                filter_var($payload['reset'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            )]);
        }
        if ($path === '/api/site-editor/menu' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            hub_json([
                'ok' => true,
                'data' => hub_site_editor()->createNavigationItem(hub_json_input(), $user),
            ], 201);
        }
        if (preg_match('#^/api/site-editor/menu/([a-z0-9-]+)/enabled$#', $path, $matches) && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            $enabled = filter_var($payload['enabled'] ?? null, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) {
                hub_json(['ok' => false, 'error' => 'Choose whether the menu item is enabled.'], 422);
            }
            hub_json([
                'ok' => true,
                'data' => hub_site_editor()->setNavigationItemEnabled((string) $matches[1], $enabled, $user),
            ]);
        }
        if (preg_match('#^/api/site-editor/menu/([a-z0-9-]+)/break-mode$#', $path, $matches) && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            $payload = hub_json_input();
            $endsSection = filter_var($payload['ends_section'] ?? null, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if (!array_key_exists('ends_section', $payload) || $endsSection === null) {
                hub_json(['ok' => false, 'error' => 'Choose whether the divider ends the preceding section.'], 422);
            }
            hub_json([
                'ok' => true,
                'data' => hub_site_editor()->setNavigationBreakMode((string) $matches[1], $endsSection, $user),
            ]);
        }
        if (preg_match('#^/api/site-editor/menu/([a-z0-9-]+)/delete$#', $path, $matches) && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can edit the portal interface.'], 403);
            }
            hub_json([
                'ok' => true,
                'data' => hub_site_editor()->deleteNavigationItem((string) $matches[1], $user),
            ]);
        }

        if ($path === '/api/appraisals' && $method === 'GET') {
            $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: null;
            $appraisalView = (string) ($_GET['view'] ?? 'auto');
            if ($appraisalView === 'all' && empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to view all appraisals.'], 403);
            }
            hub_json(['ok' => true, 'data' => hub_appraisals()->overview($user, $year, $appraisalView)]);
        }
        if ($path === '/api/appraisals' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to create appraisals.'], 403);
            }
            $data = hub_appraisals()->save(null, hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if (preg_match('#^/api/appraisals/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_appraisals()->detail((int) $matches[1], $user)]);
        }
        if (preg_match('#^/api/appraisals/(\d+)$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to edit appraisals.'], 403);
            }
            $data = hub_appraisals()->save((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/(\d+)/preparation/(\d+)/answer$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to edit appraisal preparation.'], 403);
            }
            $payload = hub_json_input();
            $data = hub_appraisals()->savePreparationAnswer(
                (int) $matches[1], (int) $matches[2], $payload['possible_answer'] ?? '', $user
            );
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/(\d+)/interview/(\d+)/response$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to record interview answers.'], 403);
            $payload = hub_json_input();
            $data = hub_appraisals()->saveInterviewResponse((int) $matches[1], (int) $matches[2], $payload['response'] ?? null, $user);
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/appraisals/interview-bank' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview questions.'], 403);
            $data = hub_appraisals()->saveInterviewBankQuestion(null, hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if ($path === '/api/appraisals/interview-bank/order' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview questions.'], 403);
            $data = hub_appraisals()->reorderInterviewBank(hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/interview-bank/(\d+)$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview questions.'], 403);
            $data = hub_appraisals()->saveInterviewBankQuestion((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/interview-bank/(\d+)$#', $path, $matches) && $method === 'DELETE') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview questions.'], 403);
            $data = hub_appraisals()->deleteInterviewBankQuestion((int) $matches[1], $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/appraisals/interview-categories' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview categories.'], 403);
            $data = hub_appraisals()->saveInterviewCategory(null, hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if ($path === '/api/appraisals/interview-categories/order' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview categories.'], 403);
            $data = hub_appraisals()->reorderInterviewCategories(hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/interview-categories/(\d+)$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview categories.'], 403);
            $data = hub_appraisals()->saveInterviewCategory((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/interview-categories/(\d+)$#', $path, $matches) && $method === 'DELETE') {
            if (empty($user['can_manage_appraisals'])) hub_json(['ok' => false, 'error' => 'You do not have permission to manage interview categories.'], 403);
            $data = hub_appraisals()->deleteInterviewCategory((int) $matches[1], $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/(\d+)/transition$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage appraisal workflow.'], 403);
            }
            $payload = hub_json_input();
            $data = hub_appraisals()->transition((int) $matches[1], (string) ($payload['action'] ?? ''), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/(\d+)/response$#', $path, $matches) && $method === 'POST') {
            $data = hub_appraisals()->respond((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/appraisals/framework/grades' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to configure appraisal grades.'], 403);
            }
            $data = hub_appraisals()->saveGrade(null, hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if (preg_match('#^/api/appraisals/framework/grades/(\d+)$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to configure appraisal grades.'], 403);
            }
            $data = hub_appraisals()->saveGrade((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/framework/grades/(\d+)/active$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to configure appraisal grades.'], 403);
            }
            $payload = hub_json_input();
            $data = hub_appraisals()->setGradeActive(
                (int) $matches[1],
                filter_var($payload['active'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            );
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/appraisals/framework/criteria' && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to configure appraisal criteria.'], 403);
            }
            $data = hub_appraisals()->saveCriterion(null, hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if (preg_match('#^/api/appraisals/framework/criteria/(\d+)$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to configure appraisal criteria.'], 403);
            }
            $data = hub_appraisals()->saveCriterion((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/appraisals/framework/criteria/(\d+)/active$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_appraisals'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to configure appraisal criteria.'], 403);
            }
            $payload = hub_json_input();
            $data = hub_appraisals()->setCriterionActive(
                (int) $matches[1],
                filter_var($payload['active'] ?? false, FILTER_VALIDATE_BOOL),
                $user
            );
            hub_live_updates()->touch('appraisals');
            hub_json(['ok' => true, 'data' => $data]);
        }

        if ($path === '/api/notices' && $method === 'GET') {
            $noticeSettings = hub_portal_settings()->noticeBoardSettings();
            hub_json(['ok' => true, 'data' => hub_notices()->overview(
                (int) $user['id'],
                (string) ($_GET['month'] ?? ''),
                (string) ($noticeSettings['notice_default_display_period'] ?? 'week'),
                (string) ($noticeSettings['notice_priority_ordering'] ?? '1') === '1'
            )]);
        }
        if ($path === '/api/notices/composing' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_notices()->composingUsers((int) $user['id'])]);
        }
        if ($path === '/api/notices/composing' && $method === 'POST') {
            $payload = hub_json_input();
            hub_notices()->setComposing(
                (int) $user['id'],
                filter_var($payload['active'] ?? false, FILTER_VALIDATE_BOOL)
            );
            hub_json(['ok' => true]);
        }
        if ($path === '/api/notices/taxonomy' && $method === 'GET') {
            if (empty($user['can_manage_notices'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage the Notice Board.'], 403);
            }
            hub_json(['ok' => true, 'data' => hub_notices()->taxonomy()]);
        }
        if ($path === '/api/notices/taxonomy' && $method === 'POST') {
            if (empty($user['can_manage_notices'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage the Notice Board.'], 403);
            }
            $taxonomy = hub_notices()->saveTaxonomy(hub_json_input(), $user);
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'data' => $taxonomy]);
        }
        if ($path === '/api/link-previews' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_link_previews()->linkPreview(
                (string) ($_GET['url'] ?? '')
            )]);
        }
        if ($path === '/api/notices' && $method === 'POST') {
            $notice = hub_notices()->create(
                (int) $user['id'],
                hub_notice_submission(),
                $user,
                is_array($_FILES['attachments'] ?? null) ? $_FILES['attachments'] : []
            );
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'notice' => $notice], 201);
        }
        if ($path === '/api/notices/preferences' && $method === 'POST') {
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => [
                'display_period' => hub_notices()->saveDisplayPeriod(
                    (int) $user['id'],
                    (string) ($payload['display_period'] ?? '')
                ),
            ]]);
        }
        if (preg_match('#^/api/notices/imported-authors/(\d+)/link$#', $path, $matches) && $method === 'POST') {
            if (strcasecmp(trim((string) ($user['position'] ?? '')), 'Administrator') !== 0) {
                hub_json(['ok' => false, 'error' => 'Only an Administrator can link an imported notice author.'], 403);
            }
            $payload = hub_json_input();
            $data = hub_notices()->linkImportedAuthor(
                (int) $matches[1],
                (int) ($payload['user_id'] ?? 0),
                $user
            );
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/notices/read' && $method === 'POST') {
            $payload = hub_json_input();
            $updated = hub_notices()->markRead(
                (int) $user['id'],
                is_array($payload['ids'] ?? null) ? $payload['ids'] : []
            );
            if ($updated > 0) hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'updated' => $updated]);
        }
        if (preg_match('#^/api/notices/(\d+)/read$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_notices()->setRead(
                (int) $matches[1],
                (int) $user['id'],
                filter_var($payload['read'] ?? false, FILTER_VALIDATE_BOOL)
            );
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/notices/(\d+)/favourite$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            hub_json(['ok' => true, 'favourite' => hub_notices()->setFavourite(
                (int) $matches[1],
                (int) $user['id'],
                filter_var($payload['favourite'] ?? false, FILTER_VALIDATE_BOOL)
            )]);
        }
        if (preg_match('#^/api/notices/(\d+)/readers$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_notices()->readership(
                (int) $matches[1],
                (int) $user['id'],
                !empty($user['can_manage_notices'])
            )]);
        }
        if (preg_match('#^/api/notices/(\d+)/replies$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_notices()->replies(
                (int) $matches[1],
                (int) $user['id']
            )]);
        }
        if (preg_match('#^/api/notices/(\d+)/replies$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_notices()->addReply(
                (int) $matches[1],
                (string) ($payload['reply'] ?? ''),
                $user
            );
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if (preg_match('#^/api/notices/([1-9]\d*)/replies/seen$#D', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $updated = hub_notices()->markRepliesSeen(
                (int) $matches[1],
                (int) $user['id'],
                is_array($payload['ids'] ?? null) ? $payload['ids'] : []
            );
            if ($updated > 0) hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'updated' => $updated]);
        }
        if ($method === 'POST' && preg_match('#^/api/notices/([1-9]\d*)/replies/([1-9]\d*)/like$#D', $path, $matches)) {
            $liked = hub_json_input()['liked'] ?? null;
            if (!is_bool($liked)) throw new InvalidArgumentException('Choose whether to like this reply.');
            hub_json(['ok' => true, 'data' => hub_notices()->setReplyLike((int) $matches[1], (int) $matches[2], $liked, $user)]);
        }
        if (preg_match('#^/api/notices/(\d+)/replies/(\d+)$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_notices()->editReply((int) $matches[1], (int) $matches[2], (string) ($payload['reply'] ?? ''), $user,
                isset($payload['previous_reply']) ? (string) $payload['previous_reply'] : null);
            if ($data['updated']) hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($method === 'DELETE' && preg_match('#^/api/notices/(\d+)/replies/(\d+)$#D', $path, $matches)) {
            $data = hub_notices()->deleteReply((int) $matches[1], (int) $matches[2], $user);
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/notices/(\d+)/archive$#', $path, $matches) && $method === 'POST') {
            hub_notices()->archive((int) $matches[1], $user);
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true]);
        }
        if (preg_match('#^/api/notices/attachments/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_stream_attachment(hub_notices()->attachmentForViewer((int) $matches[1]), $requestMethod === 'HEAD');
        }
        if (preg_match('#^/api/notices/(\d+)$#', $path, $matches) && $method === 'POST') {
            $notice = hub_notices()->update(
                (int) $matches[1],
                hub_notice_submission(),
                $user,
                is_array($_FILES['attachments'] ?? null) ? $_FILES['attachments'] : []
            );
            hub_live_updates()->touch('notices');
            hub_json(['ok' => true, 'notice' => $notice]);
        }

        if ($path === '/api/templates' && $method === 'GET') {
            $archived = filter_var($_GET['archived'] ?? false, FILTER_VALIDATE_BOOL);
            hub_json(['ok' => true, 'data' => hub_templates()->overview($user, $archived)]);
        }
        if ($path === '/api/school-reports' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_school_reports()->overview(
                $user, (string) ($_GET['month'] ?? ''), (string) ($_GET['region'] ?? 'all'), (string) ($_GET['view'] ?? 'active'), (string) ($_GET['category'] ?? 'all')
            )]);
        }
        if ($path === '/api/school-reports/categories' && $method === 'GET') {
            if (($user['position'] ?? '') !== 'Administrator') throw new InvalidArgumentException('Only administrators can manage report categories.');
            hub_json(['ok' => true, 'categories' => hub_school_reports()->categories()]);
        }
        if ($path === '/api/school-reports/categories' && $method === 'POST') {
            $input = hub_json_input();
            $categories = hub_school_reports()->saveCategories($input['categories'] ?? [], $user);
            hub_live_updates()->touch('school-reports');
            hub_json(['ok' => true, 'categories' => $categories]);
        }
        if ($path === '/api/school-reports' && $method === 'POST') {
            $report = hub_school_reports()->save(null, hub_json_input(), $user);
            hub_live_updates()->touch('school-reports');
            hub_json(['ok' => true, 'report' => $report], 201);
        }
        if (preg_match('#^/api/school-reports/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'report' => hub_school_reports()->detail((int) $matches[1], $user)]);
        }
        if (preg_match('#^/api/school-reports/(\d+)$#', $path, $matches) && $method === 'POST') {
            $report = hub_school_reports()->save((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('school-reports');
            hub_json(['ok' => true, 'report' => $report]);
        }
        if ($path === '/api/templates' && $method === 'POST') {
            $template = hub_templates()->create(hub_json_input(), $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'template' => $template], 201);
        }
        if ($path === '/api/templates/reorder' && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_templates()->reorder(
                is_array($payload['groups'] ?? null) ? $payload['groups'] : [],
                $user
            );
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/templates/categories' && $method === 'POST') {
            $payload = hub_json_input();
            $category = hub_templates()->createCategory((string) ($payload['name'] ?? ''), $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'category' => $category], 201);
        }
        if ($path === '/api/templates/categories/reorder' && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_templates()->reorderCategories(
                is_array($payload['ids'] ?? null) ? $payload['ids'] : [],
                $user
            );
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/templates/categories/(\d+)/colour$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $category = hub_templates()->setCategoryColour(
                (int) $matches[1],
                (string) ($payload['colour'] ?? ''),
                $user
            );
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'category' => $category]);
        }
        if (preg_match('#^/api/templates/categories/(\d+)$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $category = hub_templates()->renameCategory((int) $matches[1], (string) ($payload['name'] ?? ''), $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'category' => $category]);
        }
        if (preg_match('#^/api/templates/categories/(\d+)$#', $path, $matches) && $method === 'DELETE') {
            $payload = hub_json_input();
            $category = hub_templates()->deleteCategory(
                (int) $matches[1],
                (int) ($payload['destination_category_id'] ?? 0),
                $user
            );
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'category' => $category]);
        }
        if (preg_match('#^/api/templates/(\d+)/archive$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $template = hub_templates()->setArchived(
                (int) $matches[1],
                filter_var($payload['archived'] ?? true, FILTER_VALIDATE_BOOL),
                $user
            );
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'template' => $template]);
        }
        if (preg_match('#^/api/templates/(\d+)/duplicate$#', $path, $matches) && $method === 'POST') {
            $template = hub_templates()->duplicate((int) $matches[1], $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'template' => $template], 201);
        }
        if (preg_match('#^/api/templates/(\d+)/favourite$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $favourite = hub_templates()->setFavourite(
                (int) $matches[1],
                filter_var($payload['favourite'] ?? true, FILTER_VALIDATE_BOOL),
                $user
            );
            hub_json(['ok' => true, 'favourite' => $favourite]);
        }
        if (preg_match('#^/api/templates/(\d+)/use$#', $path, $matches) && $method === 'POST') {
            $result = hub_templates()->recordUse((int) $matches[1], $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'data' => $result]);
        }
        if (preg_match('#^/api/templates/(\d+)/versions/(\d+)/restore$#', $path, $matches) && $method === 'POST') {
            $template = hub_templates()->restoreVersion((int) $matches[1], (int) $matches[2], $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'template' => $template]);
        }
        if (preg_match('#^/api/templates/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_templates()->detail((int) $matches[1], $user)]);
        }
        if (preg_match('#^/api/templates/(\d+)$#', $path, $matches) && $method === 'POST') {
            $template = hub_templates()->update((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'template' => $template]);
        }
        if (preg_match('#^/api/templates/(\d+)$#', $path, $matches) && $method === 'DELETE') {
            hub_templates()->delete((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('templates');
            hub_json(['ok' => true, 'deleted' => true]);
        }

        if ($path === '/api/call-log' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_call_log()->overview(
                $user,
                (string) ($_GET['month'] ?? ''), ($_GET['deleted'] ?? '') === '1', $_GET
            )]);
        }
        if (in_array($path, ['/api/call-log/selection','/api/it-faults/selection'], true) && $method === 'POST') {
            $callsSelection = $path === '/api/call-log/selection';
            $result = ($callsSelection ? hub_call_log() : hub_it_faults())->selection(hub_json_input(),$user);
            hub_live_updates()->touch($callsSelection ? 'calls' : 'it-faults');
            hub_json(['ok'=>true,'data'=>$result]);
        }
        if ($path === '/api/call-log' && $method === 'POST') {
            $data = hub_call_log()->create(hub_json_input(), $user);
            hub_live_updates()->touch('calls');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if (preg_match('#^/api/call-log/(\d+)/notes$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_call_log()->addNote((int) $matches[1], (string) ($payload['message'] ?? ''), $user);
            hub_live_updates()->touch('calls');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/call-log/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_call_log()->detail((int) $matches[1], $user)]);
        }
        if (preg_match('#^/api/call-log/(\d+)$#', $path, $matches) && $method === 'POST') {
            $data = hub_call_log()->update((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('calls');
            hub_json(['ok' => true, 'data' => $data]);
        }

        if ($path === '/api/it-faults' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_it_faults()->overview(
                $user,
                (string) ($_GET['month'] ?? ''), ($_GET['deleted'] ?? '') === '1'
            )]);
        }
        if ($path === '/api/it-faults' && $method === 'POST') {
            $fault = hub_it_faults()->create(
                (int) $user['id'],
                hub_json_input(),
                $user
            );
            hub_live_updates()->touch('it-faults');
            hub_json(['ok' => true, 'fault' => $fault], 201);
        }
        if (preg_match('#^/api/it-faults/(\d+)/comments$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $data = hub_it_faults()->comment(
                (int) $matches[1],
                (string) ($payload['message'] ?? ''),
                $user
            );
            hub_live_updates()->touch('it-faults');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/it-faults/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_it_faults()->detail((int) $matches[1], $user)]);
        }
        if (preg_match('#^/api/it-faults/(\d+)$#', $path, $matches) && $method === 'POST') {
            if (empty($user['can_manage_it_faults'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage IT faults.'], 403);
            }
            $data = hub_it_faults()->update(
                (int) $matches[1],
                hub_json_input(),
                $user
            );
            hub_live_updates()->touch('it-faults');
            hub_json(['ok' => true, 'data' => $data]);
        }

        if ($path === '/api/threat-levels/official' && $method === 'GET') {
            header('Cache-Control: no-store');
            hub_json(['ok' => true, 'data' => hub_threat_levels()->officialStatus()]);
        }
        if ($path === '/api/threat-levels' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_threat_levels()->overview(
                $user,
                (string) ($_GET['month'] ?? '')
            )]);
        }
        if ($path === '/api/threat-levels' && $method === 'POST') {
            $data = hub_threat_levels()->create(hub_json_input(), $user);
            hub_live_updates()->touch('threat-levels');
            hub_json(['ok' => true, 'data' => $data], 201);
        }
        if (preg_match('#^/api/threat-levels/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_threat_levels()->detail((int) $matches[1], $user)]);
        }
        if (preg_match('#^/api/threat-levels/(\d+)$#', $path, $matches) && $method === 'POST') {
            $data = hub_threat_levels()->update((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('threat-levels');
            hub_json(['ok' => true, 'data' => $data]);
        }
        if (preg_match('#^/api/threat-levels/(\d+)/delete$#', $path, $matches) && $method === 'POST') {
            $data = hub_threat_levels()->delete((int) $matches[1], $user);
            hub_live_updates()->touch('threat-levels');
            hub_json(['ok' => true, 'data' => $data]);
        }

        if ($method === 'GET' && in_array($path, ['/api/live/revision', '/api/live/stream'], true)) {
            $channel = hub_live_updates()->subscriptionChannel(
                (string) ($_GET['channel'] ?? ''),
                (int) $user['id']
            );
            if ($channel === 'development-tracker' && !ERCHub\DevelopmentTrackerRepository::canView($user)) {
                hub_json(['ok' => false, 'error' => 'Development Tracker access is required.'], 403);
            }
            if ($channel === 'daily-tasks' && !ERCHub\DailyTaskRepository::canUse($user)) {
                hub_json(['ok' => false, 'error' => 'Daily Tasks access is required.'], 403);
            }
            if ($path === '/api/live/revision') {
                hub_json(['ok' => true, 'channel' => $channel, 'revision' => hub_live_updates()->revision($channel)]);
            }
            $lastEventId = filter_var($_SERVER['HTTP_LAST_EVENT_ID'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $since = filter_var($_GET['since'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $since = max(0, $since, $lastEventId);
            // The channel is validated and private inbox ownership is checked
            // before switching from normal error responses to SSE.
            hub_live_updates()->revision($channel);

            session_write_close();
            @set_time_limit(55);
            ini_set('zlib.output_compression', '0');
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache, no-transform');
            header('X-Accel-Buffering: no');
            header('Connection: keep-alive');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            echo "retry: 1000\n\n";
            flush();

            $deadline = microtime(true) + 48;
            $nextHeartbeat = microtime(true) + 12;
            while (!connection_aborted() && microtime(true) < $deadline && hub_auth()->keepStreamAuthenticated()) {
                $revision = hub_live_updates()->revision($channel);
                if ($revision > $since) {
                    echo 'id: ' . $revision . "\n";
                    echo "event: module\n";
                    echo 'data: ' . json_encode(
                        ['channel' => $channel, 'revision' => $revision],
                        JSON_UNESCAPED_SLASHES
                    ) . "\n\n";
                    flush();
                    $since = $revision;
                }
                if (microtime(true) >= $nextHeartbeat) {
                    echo ': keep-alive ' . time() . "\n\n";
                    flush();
                    $nextHeartbeat = microtime(true) + 12;
                }
                usleep(400000);
            }
            exit;
        }
        if ($path === '/api/brew-fund/receipt-number' && $method === 'GET') {
            $reference = isset($_GET['reference']) ? (string) $_GET['reference'] : null;
            $entryId = filter_var($_GET['entry_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
            hub_json(['ok' => true, 'data' => hub_brew_fund()->receiptNumberOptions($user, $reference, $entryId)]);
        }
        if ($path === '/api/brew-fund' && $method === 'GET') {
            $period = isset($_GET['period']) ? (string) $_GET['period'] : null;
            $activityPeriod = isset($_GET['activity']) ? (string) $_GET['activity'] : null;
            $revision = hub_live_updates()->revision('brew-fund');
            $data = hub_brew_fund()->overview($user, $period, $activityPeriod);
            $data['settings'] = hub_portal_settings()->brewFundSettings();
            $data['revision'] = $revision;
            hub_json(['ok' => true, 'data' => $data]);
        }
        if ($path === '/api/brew-fund/manager' && $method === 'POST') {
            if (!hub_brew_fund()->canAssignManager($user)) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to assign the Brew Fund manager.'], 403);
            }
            $payload = hub_json_input();
            $manager = hub_brew_fund()->saveManager(
                (int) ($payload['manager_user_id'] ?? 0),
                $user
            );
            hub_live_updates()->touch('brew-fund');
            hub_json(['ok' => true, 'manager' => $manager]);
        }
        if (preg_match('#^/api/brew-fund/checks/(\d+)/verify$#', $path, $matches) && $method === 'POST') {
            $check = hub_brew_fund()->verifyCheck((int) $matches[1], $user);
            hub_live_updates()->touch('brew-fund');
            hub_json(['ok' => true, 'check' => $check]);
        }
        if (preg_match('#^/api/brew-fund/checks/(\d+)$#', $path, $matches) && $method === 'POST') {
            $check = hub_brew_fund()->updateCheck((int) $matches[1], hub_json_input(), $user);
            hub_live_updates()->touch('brew-fund');
            hub_json(['ok' => true, 'check' => $check]);
        }
        if (str_starts_with($path, '/api/brew-fund/') && $method === 'POST') {
            if (!hub_brew_fund()->canManage($user)) {
                hub_json(['ok' => false, 'error' => 'Only the currently assigned Brew Fund manager can change these records.'], 403);
            }
            $payload = hub_json_input();
            if ($path === '/api/brew-fund/entries') {
                $entry = hub_brew_fund()->saveEntry(null, $payload, $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'entry' => $entry], 201);
            }
            if (preg_match('#^/api/brew-fund/entries/(\d+)/void$#', $path, $matches)) {
                hub_brew_fund()->voidEntry((int) $matches[1], (string) ($payload['reason'] ?? ''), $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/brew-fund/entries/(\d+)$#', $path, $matches)) {
                $entry = hub_brew_fund()->saveEntry((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'entry' => $entry]);
            }
            if ($path === '/api/brew-fund/checks') {
                $check = hub_brew_fund()->saveCheck($payload, $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'check' => $check], 201);
            }
            if (preg_match('#^/api/brew-fund/checks/(\d+)/void$#', $path, $matches)) {
                hub_brew_fund()->voidCheck((int) $matches[1], (string) ($payload['reason'] ?? ''), $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true]);
            }
            if ($path === '/api/brew-fund/members') {
                $member = hub_brew_fund()->saveMember(null, $payload, $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'member' => $member], 201);
            }
            if (preg_match('#^/api/brew-fund/members/(\d+)$#', $path, $matches)) {
                $member = hub_brew_fund()->saveMember((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'member' => $member]);
            }
            if ($path === '/api/brew-fund/contributions') {
                $contribution = hub_brew_fund()->saveContribution($payload, $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'contribution' => $contribution]);
            }
        }

        if ($path === '/api/leave' && $method === 'GET') {
            $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: null;
            hub_json(['ok' => true, 'data' => hub_leave()->overview((int) $user['id'], $year)]);
        }
        if ($path === '/api/leave/sick' && $method === 'GET') {
            $target = filter_var($_GET['user_id'] ?? $user['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!$target || !ERCHub\SickLeaveRepository::canView($target, $user)) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to view that person’s sick leave.'], 403);
            }
            hub_json(['ok' => true, 'data' => hub_sick_leave()->forUser($target)]);
        }
        if ($path === '/api/leave/hours' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_hours_tracker()->overview($user,
                filter_var($_GET['focus'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null,
                filter_var($_GET['audit'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null)]);
        }
        if ($path === '/api/leave/hours/approval-audit' && $method === 'GET') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can view the approval audit.'], 403);
            }
            $before = filter_var($_GET['before'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (isset($_GET['before']) && $before === false) {
                throw new InvalidArgumentException('Choose a valid approval audit page.');
            }
            hub_json(['ok' => true, 'data' => hub_hours_tracker()->approvalAudit($user, $before ?: null)]);
        }
        if ($path === '/api/leave/hours' && $method === 'POST') {
            $entry = hub_hours_tracker()->create($user, hub_json_input());
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'entry' => $entry], 201);
        }
        if ($path === '/api/leave/hours/adjust' && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can adjust tracked hours.'], 403);
            }
            $entry = hub_hours_tracker()->adjust($user, hub_json_input());
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'entry' => $entry], 201);
        }
        if (preg_match('#^/api/leave/hours/(\d+)/withdraw$#', $path, $matches) && $method === 'POST') {
            hub_hours_tracker()->withdraw((int) $matches[1], $user);
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true]);
        }
        if (preg_match('#^/api/leave/hours/(\d+)/cancel$#', $path, $matches) && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can cancel scheduled hours.'], 403);
            }
            $entry = hub_hours_tracker()->cancelScheduled((int) $matches[1], $user);
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'entry' => $entry]);
        }
        if (preg_match('#^/api/leave/hours/(\d+)/rota-shifts$#D', $path, $matches) && $method === 'GET') {
            header('Cache-Control: private, no-store');
            hub_json(['ok' => true, 'shifts' => hub_hours_tracker()->approvalShiftOptions((int) $matches[1], $_GET['date'] ?? null, $user)]);
        }
        if (preg_match('#^/api/leave/hours/(\d+)/review$#', $path, $matches) && $method === 'POST') {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can approve tracked hours.'], 403);
            }
            $payload = hub_json_input();
            $rotaEntryId = $payload['rota_entry_id'] ?? null;
            if ($rotaEntryId !== null && (!is_int($rotaEntryId) || $rotaEntryId < 1)) {
                throw new InvalidArgumentException('Choose a valid Rota shift.');
            }
            $rotaHoursKind = $payload['rota_hours_kind'] ?? null;
            if ($rotaHoursKind !== null && !is_string($rotaHoursKind)) {
                throw new InvalidArgumentException('Choose a valid Rota hours type.');
            }
            $entry = hub_hours_tracker()->review(
                (int) $matches[1],
                (string) ($payload['decision'] ?? ''),
                (string) ($payload['note'] ?? ''),
                $user,
                $rotaEntryId,
                $rotaHoursKind
            );
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'entry' => $entry]);
        }
        if ($path === '/api/leave/preview' && $method === 'POST') {
            hub_json(['ok' => true, 'data' => hub_leave()->previewRequest(hub_json_input(),(int)$user['id'])]);
        }
        if ($path === '/api/leave' && $method === 'POST') {
            $request = hub_leave()->createRequest((int) $user['id'], hub_json_input());
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'request' => $request], 201);
        }
        if (preg_match('#^/api/leave/(\d+)/withdraw$#', $path, $matches) && $method === 'POST') {
            hub_leave()->withdraw((int) $matches[1], (int) $user['id']);
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true]);
        }
        if (preg_match('#^/api/leave/(\d+)/conditions$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $request = hub_leave()->respondToConditional(
                (int) $matches[1],
                (int) $user['id'],
                (string) ($payload['response'] ?? ''),
                $user
            );
            hub_live_updates()->touch('leave');
            hub_json(['ok' => true, 'request' => $request]);
        }

        if ($path === '/api/tests' && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_tests()->userOverview((int) $user['id'])]);
        }
        if (preg_match('#^/api/tests/assignments/(\d+)/start$#', $path, $matches) && $method === 'POST') {
            $started = hub_tests()->startAssignment((int) $matches[1], (int) $user['id']);
            if (empty($started['resumed']) || !empty($started['finished'])) {
                hub_live_updates()->touch('tests');
            }
            hub_json(['ok' => true] + $started);
        }
        if (preg_match('#^/api/tests/attempts/(\d+)$#', $path, $matches) && $method === 'GET') {
            hub_json(['ok' => true, 'data' => hub_tests()->attempt((int) $matches[1], (int) $user['id'])]);
        }
        if (preg_match('#^/api/tests/attempts/(\d+)/answer$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            hub_json(['ok' => true, 'data' => hub_tests()->saveAnswer(
                (int) $matches[1],
                (int) ($payload['question_id'] ?? 0),
                $payload['answer'] ?? [],
                (int) $user['id']
            )]);
        }
        if (preg_match('#^/api/tests/attempts/(\d+)/event$#', $path, $matches) && $method === 'POST') {
            $payload = hub_json_input();
            $event = hub_tests()->logEvent(
                (int) $matches[1],
                (string) ($payload['event_type'] ?? ''),
                $payload['details'] ?? null,
                (int) $user['id']
            );
            if (!empty($event['finished']) || !empty($event['forced_submit'])) {
                hub_live_updates()->touch('tests');
            }
            hub_json(['ok' => true, 'data' => $event]);
        }
        if (preg_match('#^/api/tests/attempts/(\d+)/submit$#', $path, $matches) && $method === 'POST') {
            $result = hub_tests()->submit((int) $matches[1], (int) $user['id']);
            hub_live_updates()->touch('tests');
            hub_json(['ok' => true, 'data' => $result]);
        }

        $rotaTrackedHoursKind = array_search($path,
            array_map(static fn (array $mode): string => $mode['api'], ERCHub\HoursTrackerRepository::rotaHoursModes()), true);
        if ($rotaTrackedHoursKind === false) $rotaTrackedHoursKind = null;
        if ($path === '/api/rota/stats' && $method === 'GET') {
            if (!ERCHub\RotaStatsRepository::canView($user)) {
                hub_json(['ok' => false, 'error' => 'Only rota managers can view annual Rota Stats.'], 403);
            }
            $personId = isset($_GET['person']) ? filter_var($_GET['person'], FILTER_VALIDATE_INT) : null;
            $periodStart = $_GET['period'] ?? null;
            if ($personId === false || ($periodStart !== null && (!is_string($periodStart) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $periodStart)))) {
                throw new InvalidArgumentException('Choose a person and a leave period.');
            }
            header('Cache-Control: private, no-store');
            hub_json(['ok' => true, 'data' => hub_rota_stats()->overview($user, userId: $personId, periodStart: $periodStart)]);
        }
        if ($path === '/api/rota/month' && $method === 'GET') {
            $month = (string) ($_GET['month'] ?? date('Y-m'));
            $rota = hub_rota();
            $data = $rota->month($month, $user);
            $data['note_row_heights'] = $rota->noteRowHeights($data['month'], (int) $user['id']);
            header('Cache-Control: private, no-store');
            hub_json(['ok' => true, 'data' => $data, 'can_edit' => $user['can_edit_rota']]);
        }
        if ($path === '/api/rota/shift-swap-options' && $method === 'GET') {
            if (empty($user['can_edit_rota']) && empty($user['can_write_rota'])) {
                hub_json(['ok' => false, 'error' => 'Only rota editors can link shifts.'], 403);
            }
            hub_json(['ok' => true, 'shifts' => hub_rota()->shiftSwapOptions((string) ($_GET['date'] ?? ''))]);
        }
        if (($path === '/api/rota/tracked-hours' || $rotaTrackedHoursKind !== null) && $method === 'GET') {
            if (empty($user['can_edit_rota'])) hub_json(['ok' => false, 'error' => 'Only rota editors can set tracked hours on rota shifts.'], 403);
            $staffId = (int) ($_GET['staff_id'] ?? 0);
            $date = (string) ($_GET['date'] ?? '');
            header('Cache-Control: private, no-store');
            $hours = $rotaTrackedHoursKind === null ? hub_hours_tracker()->rotaTrackedHours($staffId, $date, $user)
                : hub_hours_tracker()->rotaHours($staffId, $date, $user, $rotaTrackedHoursKind);
            hub_json(['ok' => true, 'data' => $hours]);
        }
        if ($path === '/api/rota/staff/temporary' && $method === 'GET') {
            if (empty($user['can_edit_rota'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage temporary rota staff.'], 403);
            }
            hub_json(['ok' => true, 'staff' => hub_rota()->temporaryStaff($user)]);
        }
        if ($method === 'GET' && preg_match('#^/api/rota/staff/(\d+)/temporary-cover(?:/(\d+))?$#D', $path, $matches)) {
            if (empty($user['can_edit_rota'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage temporary rota staff.'], 403);
            }
            header('Cache-Control: private, no-store');
            $month = is_string($_GET['month'] ?? null) ? $_GET['month'] : '';
            $periodId = isset($matches[2]) ? (int) $matches[2] : null;
            hub_json(['ok' => true, 'cover' => hub_rota()->temporaryCoverRemovalPreview((int) $matches[1], $month, $user, $periodId)]);
        }
        if ($path === '/api/rota/revision' && $method === 'GET') {
            $month = (string) ($_GET['month'] ?? date('Y-m'));
            hub_json(['ok' => true, 'revision' => hub_rota()->revision($month)]);
        }
        if ($path === '/api/rota/stream' && $method === 'GET') {
            $month = (string) ($_GET['month'] ?? date('Y-m'));
            $lastEventId = filter_var($_SERVER['HTTP_LAST_EVENT_ID'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $since = filter_var($_GET['since'] ?? null, FILTER_VALIDATE_INT) ?: 0;
            $since = max(0, $since, $lastEventId);
            // Validate the month before switching from normal error responses to SSE.
            hub_rota()->revision($month);

            session_write_close();
            @set_time_limit(55);
            ini_set('zlib.output_compression', '0');
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache, no-transform');
            header('X-Accel-Buffering: no');
            header('Connection: keep-alive');
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            echo "retry: 1000\n\n";
            flush();

            $deadline = microtime(true) + 48;
            $nextHeartbeat = microtime(true) + 12;
            while (!connection_aborted() && microtime(true) < $deadline && hub_auth()->keepStreamAuthenticated()) {
                $revision = hub_rota()->revision($month);
                if ($revision > $since) {
                    echo 'id: ' . $revision . "\n";
                    echo "event: rota\n";
                    echo 'data: ' . json_encode(['revision' => $revision], JSON_UNESCAPED_SLASHES) . "\n\n";
                    flush();
                    $since = $revision;
                }
                if (microtime(true) >= $nextHeartbeat) {
                    echo ': keep-alive ' . time() . "\n\n";
                    flush();
                    $nextHeartbeat = microtime(true) + 12;
                }
                usleep(400000);
            }
            exit;
        }

        if ($path === '/api/rota/private-note' && $method === 'POST') {
            hub_json(['ok' => true, 'note' => hub_rota()->savePrivateNote(hub_json_input(), $user)]);
        }

        if ($path === '/api/rota/private-note/replies') {
            if ($method === 'GET') {
                hub_json(['ok' => true, 'data' => hub_rota()->privateNoteReplies($_GET, $user)]);
            }
            if ($method === 'POST') {
                hub_json(['ok' => true, 'data' => hub_rota()->replyToPrivateNote(hub_json_input(), $user)], 201);
            }
        }

        if ($path === '/api/rota/private-note/replies/read' && $method === 'POST') {
            hub_json(['ok' => true, 'data' => hub_rota()->markPrivateNoteRepliesRead(hub_json_input(), $user)]);
        }

        if ($path === '/api/rota/day-note-rows/height' && $method === 'POST') {
            hub_json(['ok' => true] + hub_rota()->resizeDayNoteRow(hub_json_input(), $user));
        }

        if (str_starts_with($path, '/api/rota/') && $method === 'POST') {
            $shiftEdit = !empty($user['can_write_rota']) && in_array($path, [
                '/api/rota/entry', '/api/rota/cell', '/api/rota/cells/batch', '/api/rota/entries/batch',
            ], true);
            if (!$user['can_edit_rota'] && !$shiftEdit) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to edit the rota.'], 403);
            }
            $payload = hub_json_input();
            if ($path === '/api/rota/shift-types') {
                hub_json(['ok' => true, 'shift_type' => hub_rota()->saveShiftType(null, $payload, $user)], 201);
            }
            if (preg_match('#^/api/rota/shift-types/(\d+)/archive$#', $path, $matches)) {
                hub_rota()->archiveShiftType((int) $matches[1], $user);
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/rota/shift-types/(\d+)$#', $path, $matches)) {
                $shiftType = hub_rota()->saveShiftType((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'shift_type' => $shiftType]);
            }
            if ($path === '/api/rota/entry') {
                hub_json(['ok' => true, 'entry' => hub_rota()->saveEntry($payload, $user)]);
            }
            if ($path === '/api/rota/tracked-hours' || $rotaTrackedHoursKind !== null) {
                $hours = $rotaTrackedHoursKind === null ? hub_hours_tracker()->saveRotaTrackedHours($payload, $user)
                    : hub_hours_tracker()->saveRotaHours($payload, $user, $rotaTrackedHoursKind);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'data' => $hours]);
            }
            if ($path === '/api/rota/cell') {
                hub_json(['ok' => true, 'cell' => hub_rota()->saveCell($payload, $user)]);
            }
            if ($path === '/api/rota/cells/batch') {
                hub_json([
                    'ok' => true,
                    'cells' => hub_rota()->saveCells(
                        is_array($payload['cells'] ?? null) ? $payload['cells'] : [],
                        $user
                    ),
                ]);
            }
            if ($path === '/api/rota/entries/batch') {
                hub_json([
                    'ok' => true,
                    'entries' => hub_rota()->saveEntries(
                        is_array($payload['entries'] ?? null) ? $payload['entries'] : [],
                        $user
                    ),
                ]);
            }
            if (in_array($path, ['/api/rota/day', '/api/rota/day-note'], true)) {
                hub_json(['ok' => true] + hub_rota()->saveDaySettings($payload, $user));
            }
            if ($path === '/api/rota/day-note-rows') {
                hub_json(['ok' => true, 'row' => hub_rota()->addDayNoteRow($payload, $user)], 201);
            }
            if ($path === '/api/rota/day-note-rows/shared-height') {
                hub_json(['ok' => true] + hub_rota()->resizeSharedDayNoteRow($payload, $user));
            }
            if (preg_match('#^/api/rota/day-note-rows/(\d+)/rename$#', $path, $matches)) {
                hub_json(['ok' => true] + hub_rota()->renameDayNoteRow((int) $matches[1], $payload, $user));
            }
            if (preg_match('#^/api/rota/day-note-rows/(\d+)/remove$#', $path, $matches)) {
                hub_rota()->removeDayNoteRow((int) $matches[1], $user);
                hub_json(['ok' => true]);
            }
            if ($path === '/api/rota/month') {
                hub_json(['ok' => true, 'month_record' => hub_rota()->saveMonth($payload, $user)]);
            }
            if ($path === '/api/rota/staff') {
                hub_json(['ok' => true, 'staff' => hub_rota()->addStaff($payload, $user)], 201);
            }
            if ($path === '/api/rota/staff/temporary') {
                hub_json(['ok' => true, 'staff' => hub_rota()->addTemporaryStaff($payload, $user)], 201);
            }
            if (preg_match('#^/api/rota/staff/(\d+)/temporary-cover(?:/(\d+))?/remove$#D', $path, $matches)) {
                $periodId = isset($matches[2]) ? (int) $matches[2] : null;
                $cover = hub_rota()->removeTemporaryCoverMonth((int) $matches[1], $payload, $user, $periodId);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'cover' => $cover]);
            }
            if (preg_match('#^/api/rota/staff/(\d+)/temporary-cover/(\d+)$#D', $path, $matches)) {
                $period = hub_rota()->updateTemporaryCoverDates((int) $matches[1], (int) $matches[2], $payload, $user);
                hub_json(['ok' => true, 'period' => $period]);
            }
            if ($path === '/api/rota/staff/reorder') {
                hub_rota()->reorderStaff(is_array($payload['ids'] ?? null) ? $payload['ids'] : [], $user);
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/rota/staff/(\d+)/vacate$#', $path, $matches)) {
                $position = hub_rota()->vacatePosition((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'position' => $position]);
            }
            if (preg_match('#^/api/rota/staff/(\d+)/fill$#', $path, $matches)) {
                $position = hub_rota()->fillPosition((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'position' => $position]);
            }
            if (preg_match('#^/api/rota/staff/(\d+)/position-change/cancel$#', $path, $matches)) {
                $position = hub_rota()->cancelPositionChange((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'position' => $position]);
            }
            if (preg_match('#^/api/rota/staff/(\d+)$#', $path, $matches)) {
                $staff = hub_rota()->updateStaff((int) $matches[1], $payload, $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'staff' => $staff]);
            }
        }

        if (str_starts_with($path, '/api/admin/')) {
            if (empty($user['can_manage_portal'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to use the admin panel.'], 403);
            }
            if (str_starts_with($path, '/api/admin/accounts') && ($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can use the Account Creator.'], 403);
            }
            if (str_starts_with($path, '/api/admin/reminders') && ($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can manage reminders.'], 403);
            }
            if (str_starts_with($path, '/api/admin/site-settings') && ($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can change global site settings.'], 403);
            }
            if (str_starts_with($path, '/api/admin/site-admin') && empty($user['can_site_admin'])) {
                hub_json(['ok' => false, 'error' => 'Only the assigned Site Administrator can use Site Admin.'], 403);
            }
            if ($path === '/api/admin/site-admin/ip-access' && $method === 'POST') {
                try {
                    $policy = hub_ip_access()->save(hub_json_input(), (string) ($_SERVER['REMOTE_ADDR'] ?? ''));
                } catch (RuntimeException $error) {
                    if ($error->getCode() === 409) {
                        hub_json(['ok' => false, 'error' => $error->getMessage()], 409);
                    }
                    throw $error;
                }
                hub_json(['ok' => true, 'data' => $policy]);
            }
            if (preg_match('#^/api/admin/site-admin/colour-profiles/(rota|countries|reading-list)$#', $path, $colourProfileMatch) && $method === 'POST') {
                $colours = hub_colour_profiles()->saveForSite($colourProfileMatch[1], hub_json_input(), $user);
                if ($colourProfileMatch[1] === 'reading-list') hub_live_updates()->touch('training');
                hub_json(['ok' => true, 'data' => $colours]);
            }
            if (preg_match('#^/api/admin/(?:tests|questions|assignments|attempts)(?:/|$)#', $path) && empty($user['can_manage_tests'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage the Test Centre.'], 403);
            }
            if (str_starts_with($path, '/api/admin/call-log') && empty($user['can_manage_calls'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage Call Log settings.'], 403);
            }
            if ($path === '/api/admin/accounts' && $method === 'POST') {
                hub_json([
                    'ok' => true,
                    'data' => hub_account_creator()->create(hub_json_input(), $user),
                ], 201);
            }
            if (preg_match('#^/api/admin/accounts/(\d+)$#', $path, $matches) && $method === 'POST') {
                hub_json([
                    'ok' => true,
                    'data' => hub_account_creator()->update((int) $matches[1], hub_json_input(), $user),
                ]);
            }
            if ($path === '/api/admin/reminders' && $method === 'GET') {
                hub_json(['ok' => true, 'data' => hub_custom_notifications()->overview()]);
            }
            if ($path === '/api/admin/reminders/rota-source' && $method === 'GET') {
                $staffInput = trim((string) ($_GET['staff_id'] ?? ''));
                $staffId = $staffInput === '' ? null : filter_var($staffInput, FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]);
                if ($staffId === false) {
                    throw new InvalidArgumentException('Choose a valid rota position.');
                }
                hub_json(['ok' => true, 'source' => hub_custom_notifications()->rotaSource(
                    (string) ($_GET['date'] ?? ''), $staffId, $user
                )]);
            }
            if ($path === '/api/admin/reminders' && $method === 'POST') {
                hub_json(['ok' => true, 'schedule' => hub_custom_notifications()->save(null, hub_json_input(), $user)], 201);
            }
            if (preg_match('#^/api/admin/reminders/(\d+)$#', $path, $matches) && $method === 'POST') {
                hub_json(['ok' => true, 'schedule' => hub_custom_notifications()->save((int) $matches[1], hub_json_input(), $user)]);
            }
            if (preg_match('#^/api/admin/reminders/(\d+)/(pause|resume|cancel)$#', $path, $matches) && $method === 'POST') {
                hub_json(['ok' => true, 'schedule' => hub_custom_notifications()->setStatus((int) $matches[1], $matches[2], $user)]);
            }
            if (preg_match('#^/api/admin/reminders/(\d+)/delete$#', $path, $matches) && $method === 'POST') {
                hub_custom_notifications()->delete((int) $matches[1], $user);
                hub_json(['ok' => true]);
            }
            if ($path === '/api/admin/site-settings' && $method === 'POST') {
                hub_json([
                    'ok' => true,
                    'data' => hub_portal_settings()->saveSiteSettings(hub_json_input(), $user),
                ]);
            }
            if ($path === '/api/admin/site-settings/session' && $method === 'POST') {
                $settings = hub_portal_settings()->saveSessionSettings(hub_json_input(), $user);
                hub_auth()->recordActivity();
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/site-settings/notice-board' && $method === 'POST') {
                $settings = hub_portal_settings()->saveNoticeBoardSettings(hub_json_input(), $user);
                hub_live_updates()->touch('notices');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/site-settings/event-calendar' && $method === 'POST') {
                $settings = hub_portal_settings()->saveEventCalendarSettings(hub_json_input(), $user);
                hub_rota()->settingsChanged($user);
                hub_live_updates()->touch('event-calendar');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/site-settings/hours-tracker' && $method === 'POST') {
                $settings = hub_portal_settings()->saveHoursTrackerSettings(hub_json_input(), $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/site-settings/rota' && $method === 'POST') {
                $settings = hub_portal_settings()->saveRotaBadgeSettings(hub_json_input(), $user);
                hub_rota()->settingsChanged($user);
                hub_json([
                    'ok' => true,
                    'data' => $settings,
                ]);
            }
            if ($path === '/api/admin/site-settings/private-messages' && $method === 'POST') {
                $settings = hub_portal_settings()->savePrivateMessageSettings(hub_json_input(), $user);
                $messageUserIds = array_map(
                    'intval',
                    hub_db()->query('SELECT DISTINCT user_id FROM hub_message_participants')->fetchAll(PDO::FETCH_COLUMN)
                );
                if ($messageUserIds !== []) {
                    hub_live_updates()->touchMessageUsers(...$messageUserIds);
                }
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/site-settings/brew-fund' && $method === 'POST') {
                $settings = hub_portal_settings()->saveBrewFundSettings(hub_json_input(), $user);
                hub_live_updates()->touch('brew-fund');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($method === 'POST' && in_array($path, [
                '/api/admin/site-settings/private-messages/images/delete-all',
                '/api/admin/site-settings/notice-board/attachments/delete-all',
            ], true)) {
                if ($path === '/api/admin/site-settings/notice-board/attachments/delete-all') {
                    $result = hub_notices()->purgeAllAttachments($user);
                    hub_live_updates()->touch('notices');
                } else {
                    $result = hub_messages()->purgeAllImages($user);
                    $messageUserIds = array_map(
                        'intval',
                        hub_db()->query('SELECT DISTINCT user_id FROM hub_message_participants')->fetchAll(PDO::FETCH_COLUMN)
                    );
                    if ($messageUserIds !== []) {
                        hub_live_updates()->touchMessageUsers(...$messageUserIds);
                    }
                }
                hub_json(['ok' => true, 'data' => $result]);
            }
            if ($path === '/api/admin/notice-board-lab/publish-design' && $method === 'POST') {
                if (empty($user['can_manage_permissions'])) {
                    hub_json(['ok' => false, 'error' => 'Only Administrators can publish a Notice Board design.'], 403);
                }
                $payload = hub_json_input();
                $layout = hub_portal_settings()->publishNoticeBoardDesign(
                    (string) ($payload['expected_live_layout'] ?? ''),
                    (string) ($payload['expected_candidate_layout'] ?? ''),
                    $user
                );
                hub_live_updates()->touch('notices');
                hub_json(['ok' => true, 'layout' => $layout]);
            }
            if ($path === '/api/admin/overview' && $method === 'GET') {
                $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: null;
                $leaveAccounts = filter_var($_GET['accounts'] ?? null, FILTER_UNSAFE_RAW) ?: 'active';
                hub_json(['ok' => true, 'data' => hub_admin_data($user, $year, $leaveAccounts)]);
            }
            if ($path === '/api/admin/call-log/settings' && $method === 'GET') {
                hub_json(['ok' => true, 'data' => hub_call_log()->adminSettings($user)]);
            }
            if ($path === '/api/admin/call-log/categories' && $method === 'POST') {
                $settings = hub_call_log()->saveCategory(null, hub_json_input(), $user);
                hub_live_updates()->touch('calls');
                hub_json(['ok' => true, 'data' => $settings], 201);
            }
            if (preg_match('#^/api/admin/call-log/categories/(\d+)$#', $path, $matches) && $method === 'POST') {
                $settings = hub_call_log()->saveCategory((int) $matches[1], hub_json_input(), $user);
                hub_live_updates()->touch('calls');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if (preg_match('#^/api/admin/call-log/categories/(\d+)$#', $path, $matches) && $method === 'DELETE') {
                $settings = hub_call_log()->deleteCategory((int) $matches[1], $user);
                hub_live_updates()->touch('calls');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/call-log/priorities' && $method === 'POST') {
                $settings = hub_call_log()->savePriority(null, hub_json_input(), $user);
                hub_live_updates()->touch('calls');
                hub_json(['ok' => true, 'data' => $settings], 201);
            }
            if (preg_match('#^/api/admin/call-log/priorities/([a-z0-9][a-z0-9_-]{1,19})$#', $path, $matches) && $method === 'POST') {
                $settings = hub_call_log()->savePriority((string) $matches[1], hub_json_input(), $user);
                hub_live_updates()->touch('calls');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if (preg_match('#^/api/admin/call-log/priorities/([a-z0-9][a-z0-9_-]{1,19})$#', $path, $matches) && $method === 'DELETE') {
                $settings = hub_call_log()->deletePriority((string) $matches[1], $user);
                hub_live_updates()->touch('calls');
                hub_json(['ok' => true, 'data' => $settings]);
            }
            if ($path === '/api/admin/permissions' && $method === 'GET') {
                if (empty($user['can_manage_permissions'])) {
                    hub_json(['ok' => false, 'error' => 'Only Administrators can manage powers.'], 403);
                }
                hub_json(['ok' => true, 'data' => hub_permissions()->adminOverview()]);
            }
            if ($path === '/api/admin/permissions/position' && $method === 'POST') {
                if (empty($user['can_manage_permissions'])) {
                    hub_json(['ok' => false, 'error' => 'Only Administrators can manage powers.'], 403);
                }
                $payload = hub_json_input();
                hub_json(['ok' => true, 'position' => hub_permissions()->savePosition(
                    (string) ($payload['position'] ?? ''),
                    $payload['capabilities'] ?? [],
                    $user
                )]);
            }
            if (preg_match('#^/api/admin/permissions/users/(\d+)$#', $path, $matches) && $method === 'POST') {
                if (empty($user['can_manage_permissions'])) {
                    hub_json(['ok' => false, 'error' => 'Only Administrators can manage powers.'], 403);
                }
                $payload = hub_json_input();
                hub_json(['ok' => true, 'account' => hub_permissions()->saveUser(
                    (int) $matches[1],
                    $payload['capabilities'] ?? [],
                    $user
                )]);
            }
            if (preg_match('#^/api/admin/users/(\d+)/initials$#', $path, $matches) && $method === 'POST') {
                if (empty($user['can_manage_initials'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to change account initials.'], 403);
                }
                $payload = hub_json_input();
                hub_json(['ok' => true, 'user' => hub_users()->updateInitials(
                    (int) $matches[1],
                    $payload['initials'] ?? '',
                    $payload['avatar_colour'] ?? '',
                    $user
                )]);
            }
            if ((str_starts_with($path, '/api/admin/tests')
                    || str_starts_with($path, '/api/admin/questions')
                    || str_starts_with($path, '/api/admin/assignments')
                    || str_starts_with($path, '/api/admin/attempts'))
                && empty($user['can_manage_tests'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to manage the Test Centre.'], 403);
            }
            if ($path === '/api/admin/tests' && $method === 'POST') {
                $test = hub_tests()->saveTest(null, hub_json_input(), $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'test' => $test], 201);
            }
            if ($path === '/api/admin/tests/integrity-rules' && $method === 'POST') {
                $rules = hub_tests()->saveIntegrityRules(hub_json_input(), $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'rules' => $rules]);
            }
            if ($path === '/api/admin/tests/integrity-rules/restore-defaults' && $method === 'POST') {
                $rules = hub_tests()->restoreIntegrityRules($user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'rules' => $rules]);
            }
            if (preg_match('#^/api/admin/tests/(\d+)$#', $path, $matches) && $method === 'POST') {
                $test = hub_tests()->saveTest((int) $matches[1], hub_json_input(), $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'test' => $test]);
            }
            if (preg_match('#^/api/admin/tests/(\d+)/archive$#', $path, $matches) && $method === 'POST') {
                $test = hub_tests()->archiveTest((int) $matches[1], $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'test' => $test]);
            }
            if (preg_match('#^/api/admin/tests/(\d+)/questions$#', $path, $matches) && $method === 'POST') {
                $payload = hub_json_input();
                $test = hub_tests()->setTestQuestions(
                    (int) $matches[1],
                    is_array($payload['question_ids'] ?? null) ? $payload['question_ids'] : []
                );
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'test' => $test]);
            }
            if ($path === '/api/admin/questions/categories/reorder' && $method === 'POST') {
                $payload = hub_json_input();
                $categories = hub_tests()->reorderQuestionCategories(
                    is_array($payload['items'] ?? null) ? $payload['items'] : [],
                    $user
                );
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'categories' => $categories]);
            }
            if ($path === '/api/admin/questions/categories' && $method === 'POST') {
                $payload = hub_json_input();
                $parentId = filter_var($payload['parent_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                $categories = hub_tests()->createQuestionCategory(
                    (string) ($payload['name'] ?? ''),
                    $parentId === false ? null : (int) $parentId,
                    $user
                );
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'categories' => $categories], 201);
            }
            if (preg_match('#^/api/admin/questions/categories/(\d+)$#', $path, $matches) && $method === 'POST') {
                $payload = hub_json_input();
                $categories = hub_tests()->renameQuestionCategory(
                    (int) $matches[1],
                    (string) ($payload['name'] ?? ''),
                    $user
                );
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'categories' => $categories]);
            }
            if ($path === '/api/admin/questions/reorder' && $method === 'POST') {
                $payload = hub_json_input();
                $questionIds = hub_tests()->reorderQuestions(
                    (int) ($payload['category_id'] ?? 0),
                    is_array($payload['question_ids'] ?? null) ? $payload['question_ids'] : [],
                    $user
                );
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'question_ids' => $questionIds]);
            }
            if ($path === '/api/admin/questions' && $method === 'POST') {
                $question = hub_tests()->saveQuestion(null, hub_json_input(), $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'question' => $question], 201);
            }
            if (preg_match('#^/api/admin/questions/(\d+)$#', $path, $matches) && $method === 'POST') {
                $question = hub_tests()->saveQuestion((int) $matches[1], hub_json_input(), $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'question' => $question]);
            }
            if (preg_match('#^/api/admin/questions/(\d+)/archive$#', $path, $matches) && $method === 'POST') {
                hub_tests()->archiveQuestion((int) $matches[1], $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true]);
            }
            if ($path === '/api/admin/assignments' && $method === 'POST') {
                $payload = hub_json_input();
                $assignment = hub_tests()->assign(
                    (int) ($payload['test_id'] ?? 0),
                    is_array($payload['user_ids'] ?? null) ? $payload['user_ids'] : [],
                    isset($payload['due_at']) ? (string) $payload['due_at'] : null,
                    $user
                );
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'data' => $assignment], 201);
            }
            if (preg_match('#^/api/admin/assignments/(\d+)/revoke$#', $path, $matches) && $method === 'POST') {
                hub_tests()->revokeAssignment((int) $matches[1], $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true]);
            }
            if (preg_match('#^/api/admin/assignments/(\d+)/history/clear$#', $path, $matches) && $method === 'POST') {
                $result = hub_tests()->clearAssignmentHistory((int) $matches[1], $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'data' => $result]);
            }
            if (preg_match('#^/api/admin/attempts/(\d+)$#', $path, $matches) && $method === 'DELETE') {
                $result = hub_tests()->deleteAttemptResult((int) $matches[1], $user);
                hub_live_updates()->touch('tests');
                hub_json(['ok' => true, 'data' => $result]);
            }
            if (preg_match('#^/api/admin/leave/(\d+)/review$#', $path, $matches) && $method === 'POST') {
                if (empty($user['can_review_leave'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to review leave requests.'], 403);
                }
                $payload = hub_json_input();
                $request = hub_leave()->review(
                    (int) $matches[1],
                    (string) ($payload['decision'] ?? ''),
                    (string) ($payload['note'] ?? ''),
                    $user,
                    $payload['advance_token'] ?? null
                );
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'request' => $request]);
            }
            if (preg_match('#^/api/admin/leave/(\d+)/cancel$#', $path, $matches) && $method === 'POST') {
                if (empty($user['can_review_leave'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to review leave requests.'], 403);
                }
                $payload = hub_json_input();
                $request = hub_leave()->cancelApproved(
                    (int) $matches[1],
                    (string) ($payload['note'] ?? ''),
                    $user
                );
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'request' => $request]);
            }
            if (preg_match('#^/api/admin/leave/balances/(\d+)/history$#', $path, $matches) && $method === 'GET') {
                if (empty($user['can_manage_leave_balances'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to view leave balance history.'], 403);
                }
                $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: (int) date('Y');
                hub_json(['ok' => true, 'data' => hub_leave()->balanceHistory((int) $matches[1], $year)]);
            }
            if ($path === '/api/admin/leave/balances/adjust' && $method === 'POST') {
                if (empty($user['can_manage_leave_balances'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to adjust leave balances.'], 403);
                }
                $payload = hub_json_input();
                $balance = hub_leave()->adjustBalance(
                    (int) ($payload['user_id'] ?? 0),
                    (int) ($payload['year'] ?? date('Y')),
                    (float) ($payload['delta'] ?? 0),
                    (string) ($payload['note'] ?? ''),
                    $user
                );
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'balance' => $balance]);
            }
            if ($path === '/api/admin/leave/balances/replenishment' && $method === 'POST') {
                if (empty($user['can_manage_leave_balances'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to schedule leave replenishments.'], 403);
                }
                $payload = hub_json_input();
                $schedule = hub_leave()->saveReplenishmentSchedule(
                    (int) ($payload['user_id'] ?? 0),
                    (float) ($payload['allowance_days'] ?? 28),
                    (string) ($payload['run_at'] ?? ''),
                    filter_var($payload['carry_over'] ?? false, FILTER_VALIDATE_BOOL),
                    filter_var($payload['recurring_annually'] ?? false, FILTER_VALIDATE_BOOL),
                    (string) ($payload['note'] ?? ''),
                    $user
                );
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'schedule' => $schedule]);
            }
            if ($path === '/api/admin/leave/balances/replenishment/cancel' && $method === 'POST') {
                if (empty($user['can_manage_leave_balances'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to cancel leave replenishments.'], 403);
                }
                $payload = hub_json_input();
                hub_leave()->cancelReplenishmentSchedule((int) ($payload['user_id'] ?? 0), $user);
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true]);
            }
            if ($path === '/api/admin/leave/replenish' && $method === 'POST') {
                if (empty($user['can_manage_leave_balances'])) {
                    hub_json(['ok' => false, 'error' => 'You do not have permission to replenish leave balances.'], 403);
                }
                $payload = hub_json_input();
                $updated = hub_leave()->replenishEveryone(
                    (int) ($payload['year'] ?? date('Y')),
                    $user
                );
                hub_live_updates()->touch('leave');
                hub_json(['ok' => true, 'updated' => $updated]);
            }
        }
        hub_json(['ok' => false, 'error' => 'API route not found.'], 404);
    }

    if ($method === 'GET' && $path === '/messages' && isset($_GET['notification'])) {
        $notificationId = filter_var($_GET['notification'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $conversationId = filter_var($_GET['conversation'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($notificationId && $conversationId) {
            hub_redirect(hub_messages()->legacyNotificationDestination((int) $user['id'], $conversationId, $notificationId));
        }
    }

    if ($requestMethod === 'GET' && !$strippedCalendarRequest && ($user['position'] ?? '') !== 'Observer') {
        hub_notifications()->markReadForLocation((int) $user['id'], $path, $_GET);
    }

    $siteSettings = hub_portal_settings()->siteSettings();
    if ($siteSettings['schematic_viewer_enabled'] !== '1' && !in_array('schematics', $user['disabled_modules'] ?? [], true)) {
        $user['disabled_modules'][] = 'schematics';
    }
    $common = [
        'user' => $user,
        'accountPreferences' => hub_account_preferences()->forUser((int) $user['id']),
        'csrfToken' => hub_auth()->csrfToken(),
        'flash' => hub_take_flash(),
        'notificationSummary' => ($user['position'] ?? '') === 'Observer' ? [] : hub_notifications()->inboxesForUser((int) $user['id'], 6, $user),
        'messageSummary' => ($user['position'] ?? '') === 'Observer' || !ERCHub\PermissionRepository::allowsRankAccess($user, '/messages')
            ? [] : hub_messages()->summary((int) $user['id']),
        'hoursReviewCount' => hub_hours_tracker()->reviewCount($user),
        'siteEditorState' => ($user['position'] ?? '') === 'Observer' ? ['can_edit' => false] : hub_site_editor()->state($user),
        'siteSettings' => $siteSettings,
        'sessionIdleMinutes' => intdiv(hub_auth()->idleTimeoutSeconds(), 60),
    ];

    if (preg_match('#^/resources/appraisals/(\d+)/summary$#', $path, $matches) && $method === 'GET') {
        $appraisalDetail = hub_appraisals()->detail((int) $matches[1], $user);
        $generatedLabel = (new DateTimeImmutable('now', new DateTimeZone((string) hub_config('app.timezone'))))->format('j F Y, H:i');
        $pdfUrl = '/resources/appraisals/' . (int) $matches[1] . '/summary?format=pdf';
        if (($_GET['format'] ?? '') === 'pdf') {
            session_write_close();
            hub_pdf_response(
                ERCHub\ReportPdf::appraisal($appraisalDetail, $generatedLabel),
                'appraisal-' . preg_replace('/[^a-z0-9-]+/i', '-', (string) $appraisalDetail['appraisal']['subject_username']) . '-' . (int) $matches[1] . '.pdf'
            );
        }
        hub_render('report', $common + [
            'pageTitle' => 'Appraisal Summary',
            'activePage' => 'appraisals',
            'reportType' => 'appraisal',
            'appraisalDetail' => $appraisalDetail,
            'generatedLabel' => $generatedLabel,
            'backUrl' => '/resources/appraisals#appraisal-' . (int) $matches[1],
            'pdfUrl' => $pdfUrl,
            'pageScripts' => ['reports.js'],
        ]);
    }

    if (preg_match('#^/admin/tests/progression/(\d+)$#', $path, $matches) && $method === 'GET') {
        if (empty($user['can_manage_tests'])) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied',
                'activePage' => '',
                'message' => 'You do not have permission to view test progression reports.',
            ], 403);
        }
        $progression = hub_tests()->progression((int) $matches[1], $user);
        $pdfUrl = '/admin/tests/progression/' . (int) $matches[1] . '?format=pdf';
        if (($_GET['format'] ?? '') === 'pdf') {
            session_write_close();
            hub_pdf_response(
                ERCHub\ReportPdf::testProgression($progression),
                'test-progression-' . (string) $progression['person']['username'] . '.pdf'
            );
        }
        hub_render('report', $common + [
            'pageTitle' => 'Test Progression Summary',
            'activePage' => 'admin',
            'activeTab' => 'assignments',
            'reportType' => 'test-progression',
            'progression' => $progression,
            'backUrl' => '/admin?tab=assignments',
            'pdfUrl' => $pdfUrl,
            'pageScripts' => ['reports.js'],
        ]);
    }

    if ($path === '/logs/threat-levels/summary' && $method === 'GET') {
        $month = (string) ($_GET['month'] ?? '');
        $threatData = hub_threat_levels()->overview($user, $month);
        $generatedLabel = (new DateTimeImmutable('now', new DateTimeZone((string) hub_config('app.timezone'))))->format('j F Y, H:i');
        $pdfUrl = '/logs/threat-levels/summary?month=' . rawurlencode((string) $threatData['month']) . '&format=pdf';
        if (($_GET['format'] ?? '') === 'pdf') {
            session_write_close();
            hub_pdf_response(
                ERCHub\ReportPdf::threatLevelLog($threatData, $generatedLabel),
                'threat-level-log-' . (string) $threatData['month'] . '.pdf'
            );
        }
        hub_render('report', $common + [
            'pageTitle' => 'Threat Level Log Summary',
            'activePage' => 'logs-threat-levels',
            'reportType' => 'threat-levels',
            'threatData' => $threatData,
            'generatedLabel' => $generatedLabel,
            'backUrl' => '/logs/threat-levels?month=' . rawurlencode((string) $threatData['month']),
            'pdfUrl' => $pdfUrl,
            'pageScripts' => ['reports.js'],
        ]);
    }

    if ($path === '/tools/call-log/summary' && $method === 'GET') {
        $month = (string) ($_GET['month'] ?? '');
        $callData = ERCHub\OperationalLogSelection::report(hub_call_log()->overview($user,$month,($_GET['deleted'] ?? '') === '1', $_GET), $_GET['ids'] ?? null, 'calls');
        $generatedLabel = (new DateTimeImmutable('now', new DateTimeZone((string) hub_config('app.timezone'))))->format('j F Y, H:i');
        $pdfUrl = '/tools/call-log/summary?' . http_build_query(['month' => $callData['month']] + $callData['search']['query'] + ['format' => 'pdf']);
        if (isset($_GET['ids'])) $pdfUrl .= '&ids=' . rawurlencode(implode(',', ERCHub\OperationalLogSelection::ids($_GET['ids'])));
        if (!empty($callData['deleted'])) $pdfUrl .= '&deleted=1';
        if (($_GET['format'] ?? '') === 'pdf') {
            session_write_close();
            hub_pdf_response(
                ERCHub\ReportPdf::callLog($callData, $generatedLabel),
                'call-log-' . (string) $callData['month'] . '.pdf'
            );
        }
        hub_render('report', $common + [
            'pageTitle' => 'Call Log Summary',
            'activePage' => 'tools-calls',
            'reportType' => 'call-log',
            'callData' => $callData,
            'generatedLabel' => $generatedLabel,
            'backUrl' => '/tools/call-log?' . http_build_query(['month' => $callData['month']] + $callData['search']['query']) . (!empty($callData['deleted'])?'&deleted=1':''),
            'pdfUrl' => $pdfUrl,
            'pageScripts' => ['reports.js'],
        ]);
    }

    if ($path === '/tools/it-faults/summary' && $method === 'GET') {
        $month = (string) ($_GET['month'] ?? '');
        $faultData = ERCHub\OperationalLogSelection::report(hub_it_faults()->overview($user,$month,($_GET['deleted'] ?? '') === '1'), $_GET['ids'] ?? null, 'faults');
        $generatedLabel = (new DateTimeImmutable('now', new DateTimeZone((string) hub_config('app.timezone'))))->format('j F Y, H:i');
        $pdfUrl = '/tools/it-faults/summary?month=' . rawurlencode((string) $faultData['month']) . '&format=pdf';
        if (isset($_GET['ids'])) $pdfUrl .= '&ids=' . rawurlencode(implode(',', ERCHub\OperationalLogSelection::ids($_GET['ids'])));
        if (!empty($faultData['deleted'])) $pdfUrl .= '&deleted=1';
        if (($_GET['format'] ?? '') === 'pdf') {
            session_write_close();
            hub_pdf_response(
                ERCHub\ReportPdf::itFaultLog($faultData, $generatedLabel),
                'it-fault-log-' . (string) $faultData['month'] . '.pdf'
            );
        }
        hub_render('report', $common + [
            'pageTitle' => 'IT Log Summary',
            'activePage' => 'tools-it',
            'reportType' => 'it-faults',
            'faultData' => $faultData,
            'generatedLabel' => $generatedLabel,
            'backUrl' => '/tools/it-faults?month=' . rawurlencode((string) $faultData['month']) . (!empty($faultData['deleted'])?'&deleted=1':''),
            'pdfUrl' => $pdfUrl,
            'pageScripts' => ['reports.js'],
        ]);
    }

    if ($path === '/' || $path === '/dashboard') {
        $rotaAvailable = ERCHub\PermissionRepository::allowsRankAccess($user, '/rota');
        $noticesAvailable = ERCHub\PermissionRepository::allowsRankAccess($user, '/tools/notice-board');
        hub_render('dashboard', $common + [
            'pageTitle' => 'Overview',
            'activePage' => 'dashboard',
            'rotaAvailable' => $rotaAvailable,
            'testsAvailable' => ERCHub\PermissionRepository::allowsRankAccess($user, '/tests'),
            'todaysShifts' => $rotaAvailable ? hub_rota()->todaysShifts() : [],
            'recentChanges' => $rotaAvailable ? hub_rota()->recentChanges($user) : [],
            'latestNotices' => $noticesAvailable ? hub_notices()->latestForUser((int) $user['id'], 6) : [],
            'noticeTaxonomy' => $noticesAvailable ? hub_notices()->taxonomy() : [],
        ]);
    }

    if ($path === '/rota') {
        $month = (string) ($_GET['month'] ?? date('Y-m'));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }
        hub_render('rota', $common + [
            'pageTitle' => 'Rota',
            'activePage' => 'rota',
            'month' => $month,
            'accounts' => ($user['position'] ?? '') === 'Observer' && empty($user['can_edit_rota']) ? [] : hub_rota()->team(),
            'rotaLayout' => hub_portal_settings()->rotaLiveLayout(),
            'canViewRotaStats' => ERCHub\RotaStatsRepository::canView($user),
            'rotaBadgeSettings' => hub_portal_settings()->rotaBadgeSettings(),
            'rotaTextSizeLimits' => hub_portal_settings()->rotaTextSizeLimits(),
            'rotaTemporaryEnabled' => hub_portal_settings()->temporaryRotaStaffEnabled(),
            'rotaColours' => hub_colour_profiles()->forUser((int) $user['id'], 'rota'),
        ]);
    }

    if ($path === '/resources') {
        hub_render('resources', $common + [
            'pageTitle' => 'Resources',
            'activePage' => 'resources',
            'navigationModules' => hub_site_editor()->navigationModulesFor('resources', $user),
        ]);
    }

    if ($path === '/training') {
        hub_render('training-menu', $common + [
            'pageTitle' => 'Training',
            'activePage' => 'training-menu',
            'navigationModules' => hub_site_editor()->navigationModulesFor('training-menu', $user),
        ]);
    }

    if ($path === '/training/sops' && $method === 'GET') {
        hub_render('sops', $common + [
            'pageTitle' => 'SOPs',
            'activePage' => 'sops',
            'procedures' => hub_sops()->catalogue(),
            'pageStyles' => ['training-library.css', 'sops.css'],
            'pageScripts' => empty($user['can_write_sops']) && empty($user['can_manage_sops']) ? ['sops.js'] : ['sops.js', 'sops-manage.js'],
        ]);
    }

    if ($path === '/resources/training') {
        hub_render('training', $common + [
            'pageTitle' => 'Reading List',
            'activePage' => 'training',
            'trainingData' => hub_reading_list_data(hub_training()->forUser((int) $user['id'])),
            'liveRevision' => hub_live_updates()->revision('training'),
            'pageStyles' => ['training-library.css', 'reading-list.css'],
            'pageScripts' => ['live-module.js', 'rota-personal-colours.js', 'training.js'],
        ]);
    }

    if ($path === '/resources/daily-tasks' && $method === 'GET') {
        $view = $_GET['view'] ?? 'mine';
        if ($view !== 'mine' && !ERCHub\DailyTaskRepository::canManage($user)) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access Denied', 'activePage' => 'daily-tasks',
                'message' => 'Manage Daily Tasks access is required.',
            ], 403);
        }
        $liveRevision = hub_live_updates()->revision('daily-tasks');
        hub_render('daily-tasks', $common + [
            'pageTitle' => 'Daily Tasks', 'activePage' => 'daily-tasks',
            'dailyTasksData' => hub_daily_tasks()->board($user, $_GET['date'] ?? null, $view, $_GET['layout'] ?? 'day'),
            'liveRevision' => $liveRevision,
            'pageStyles' => ['daily-tasks.css'], 'pageScripts' => ['live-module.js', 'daily-tasks.js'],
        ]);
    }

    if ($path === '/resources/appraisals') {
        $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $appraisalView = (string) ($_GET['view'] ?? 'mine');
        if ($appraisalView === 'all' && empty($user['can_manage_appraisals'])) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied', 'activePage' => 'appraisals',
                'message' => 'You do not have permission to view all appraisals.',
            ], 403);
        }
        $liveRevision = hub_live_updates()->revision('appraisals');
        hub_render('appraisals', $common + [
            'pageTitle' => 'Appraisals',
            'activePage' => 'appraisals',
            'appraisalData' => hub_appraisals()->overview($user, $year, $appraisalView),
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'appraisals.js'],
        ]);
    }

    if ($path === '/tests') {
        $liveRevision = hub_live_updates()->revision('tests');
        $testData = hub_tests()->userOverview((int) $user['id']);
        hub_render('tests', $common + [
            'pageTitle' => 'Test Centre',
            'activePage' => 'tests',
            'testData' => $testData,
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'tests.js'],
        ]);
    }

    if (preg_match('#^/tests/attempt/(\d+)$#', $path, $matches)) {
        $attemptData = hub_tests()->attempt((int) $matches[1], (int) $user['id']);
        if (!empty($attemptData['finished'])) {
            hub_redirect((string) $attemptData['result_url']);
        }
        hub_render('test-attempt', $common + [
            'pageTitle' => 'Secure Test',
            'activePage' => 'tests',
            'attemptData' => $attemptData,
            'pageScripts' => ['test-attempt.js'],
        ]);
    }

    if (preg_match('#^/tests/result/(\d+)$#', $path, $matches)) {
        $result = hub_tests()->result((int) $matches[1], $user);
        $fromAdmin = !empty($result['viewer_is_manager']) && ($_GET['from'] ?? '') === 'admin';
        hub_render('test-result', $common + [
            'pageTitle' => 'Test Result',
            'activePage' => $fromAdmin ? 'admin' : 'tests',
            'activeTab' => $fromAdmin ? 'assignments' : null,
            'result' => $result,
        ]);
    }

    if ($path === '/leave') {
        $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $liveRevision = hub_live_updates()->revision('leave');
        $leaveData = hub_leave()->overview((int) $user['id'], $year);
        hub_render('leave', $common + [
            'pageTitle' => 'Leave Requests',
            'activePage' => 'leave',
            'hoursTrackerOpen' => ($_GET['hours'] ?? null) === '1',
            'pageStyles' => ['employee-shifts.css'],
            'leaveData' => $leaveData,
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'leave.js', 'hours-tracker.js', 'sick-leave.js'],
        ]);
    }

    if ($path === '/notifications') {
        $messagesInbox = ($_GET['inbox'] ?? null) === ERCHub\NotificationRepository::MESSAGES_INBOX;
        if ($messagesInbox && !ERCHub\PermissionRepository::allowsRankAccess($user, '/messages')) {
            hub_redirect('/notifications');
        }
        $inbox = $messagesInbox ? ERCHub\NotificationRepository::MESSAGES_INBOX : ERCHub\NotificationRepository::ACTIVITY_INBOX;
        hub_render('notifications', $common + [
            'pageTitle' => $messagesInbox ? 'Message Notifications' : 'Notifications',
            'activePage' => 'notifications',
            'notificationInbox' => $inbox,
            'notifications' => hub_notifications()->listForUser((int) $user['id'], 100, $user, $inbox),
        ]);
    }

    if ($path === '/admin/account-creator') {
        // Personal Files have dedicated powers; Account Creator stays Administrator-only.
        if (($user['position'] ?? '') !== 'Administrator') {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied',
                'activePage' => '',
                'message' => 'Only Administrators can open the Account Creator.',
            ], 403);
        }
        hub_render('account-creator', $common + [
            'pageTitle' => 'Account Creator',
            'activePage' => 'admin-account-creator',
            'accountCreatorData' => hub_account_creator()->overview($user),
            'pageScripts' => ['account-creator.js'],
        ]);
    }

    if ($path === '/admin/reminders') {
        if (($user['position'] ?? '') !== 'Administrator') {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied',
                'activePage' => '',
                'message' => 'Only Administrators can open Reminders.',
            ], 403);
        }
        hub_render('admin-reminders', $common + [
            'pageTitle' => 'Custom Notifications',
            'activePage' => 'admin-reminders',
            'reminderData' => hub_custom_notifications()->overview(),
            'pageScripts' => ['admin-reminders.js'],
        ]);
    }

    if ($path === '/admin/training') {
        if (empty($user['can_manage_training'])) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied', 'activePage' => '',
                'message' => 'You do not have permission to manage training.',
            ], 403);
        }
        hub_render('admin-training', $common + [
            'pageTitle' => 'Manage Reading List',
            'activePage' => 'admin-training',
            'trainingData' => hub_reading_list_data(hub_training()->adminOverview()),
            'liveRevision' => hub_live_updates()->revision('training'),
            'pageScripts' => ['live-module.js', 'rota-personal-colours.js', 'training.js'],
        ]);
    }

    if ($path === '/admin/site-admin') {
        if (empty($user['can_site_admin'])) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied', 'activePage' => '',
                'message' => 'Only the assigned Site Administrator can open Site Admin.',
            ], 403);
        }
        if ($method === 'POST') {
            hub_require_csrf();
            try {
                $enabled = hub_portal_settings()->saveSchematicViewerSetting($_POST['schematic_viewer_enabled'] ?? null, $user);
                hub_flash('success', $enabled ? 'Schematic Viewer enabled.' : 'Schematic Viewer disabled.');
            } catch (InvalidArgumentException $error) {
                hub_flash('error', $error->getMessage());
            }
            hub_redirect('/admin/site-admin#site-features', 303);
        }
        hub_render('site-admin', $common + [
            'pageTitle' => 'Site Admin', 'activePage' => 'admin-site-admin',
            'colourProfiles' => hub_colour_profiles()->forSite(),
            'ipAccessPolicy' => hub_ip_access()->state(),
            'currentIpAddress' => (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            'pageStyles' => ['site-ip-access.css'],
            'pageScripts' => ['rota-personal-colours.js', 'account.js', 'site-ip-access.js'],
        ]);
    }

    if ($path === '/admin/site-settings') {
        if (($user['position'] ?? '') !== 'Administrator') {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied',
                'activePage' => '',
                'message' => 'Only Administrators can open Site Settings.',
            ], 403);
        }
        hub_render('site-settings', $common + [
            'pageTitle' => 'Site Settings',
            'activePage' => 'admin-site-settings',
            'noticeBoardSettings' => hub_portal_settings()->noticeBoardSettings(),
            'eventCalendarSettings' => hub_portal_settings()->eventCalendarSettings(),
            'hoursTrackerSettings' => hub_portal_settings()->hoursTrackerSettings(),
            'sessionSettings' => hub_portal_settings()->sessionSettings(),
            'privateMessageSettings' => hub_portal_settings()->privateMessageSettings(),
            'brewFundSettings' => hub_portal_settings()->brewFundSettings(),
            'rotaBadgeSettings' => hub_portal_settings()->rotaBadgeSettings(),
            'rotaTextSizeLimits' => hub_portal_settings()->rotaTextSizeLimits(),
            'rotaTextScalingEnabled' => hub_portal_settings()->rotaCustomTextScalingEnabled(),
            'rotaTextMinimumPx' => hub_portal_settings()->rotaCustomTextMinimumPx(),
            'rotaTemporaryEnabled' => hub_portal_settings()->temporaryRotaStaffEnabled(),
            'messageImageStorage' => hub_messages()->imageStorageSummary(),
            'noticeAttachmentStorage' => hub_notices()->attachmentStorageSummary(),
            'pageScripts' => ['site-settings.js'],
        ]);
    }

    if ($path === '/admin/playground/notice-board-lab') {
        if (empty($user['can_manage_permissions'])) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied',
                'activePage' => '',
                'message' => 'Only Administrators can open the Playground.',
            ], 403);
        }
        $noticeBoardSettings = hub_portal_settings()->noticeBoardSettings();
        $noticeLiveLayout = hub_portal_settings()->noticeBoardLiveLayout();
        $lab = new ERCHub\NoticeBoardPlayground(hub_notices(), $user, date_default_timezone_get());
        hub_render('notice-board', $common + [
            'pageTitle' => 'Notice Board Lab',
            'activePage' => 'admin-notice-board-lab',
            'noticePlayground' => true,
            'noticeLayout' => ERCHub\PortalSettingsRepository::NOTICE_BOARD_CANDIDATE_LAYOUT,
            'noticeLiveLayout' => $noticeLiveLayout,
            'noticeData' => $lab->overview(
                (string) ($_GET['month'] ?? ''),
                (string) ($noticeBoardSettings['notice_default_display_period'] ?? 'week'),
                (string) ($noticeBoardSettings['notice_priority_ordering'] ?? '1') === '1'
            ),
            'noticeBoardSettings' => $noticeBoardSettings,
            'pageScripts' => ['live-module.js', 'link-previews.js', 'notice-board.js', 'notice-board-views.js'],
        ]);
    }

    if ($path === '/admin') {
        if (!ERCHub\SiteEditorRepository::canUseAdminMode($user)) {
            hub_render('not-found', $common + [
                'pageTitle' => 'Access denied',
                'activePage' => '',
                'message' => 'You do not have permission to enter Admin Mode.',
            ], 403);
        }
        $adminTab = $_GET['tab'] ?? '';
        if ($adminTab === 'calls' && !empty($user['can_manage_calls'])) {
            hub_redirect('/tools/call-log?settings=1&workspace=admin');
        }
        $adminTabs = array_column(ERCHub\SiteEditorRepository::adminNavigationItems($user), 'tab');
        if (!in_array($adminTab, $adminTabs, true)) {
            hub_render('admin-overview', $common + [
                'pageTitle' => 'Admin Overview',
                'activePage' => 'admin-overview',
                'adminSections' => hub_site_editor()->adminSectionsFor($user),
            ]);
        }
        $year = filter_var($_GET['year'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $leaveAccounts = filter_var($_GET['accounts'] ?? null, FILTER_UNSAFE_RAW) ?: 'active';
        hub_render('admin', $common + [
            'pageTitle' => 'Admin Tools',
            'activePage' => 'admin',
            'adminData' => hub_admin_data($user, $year, $leaveAccounts),
            'pageStyles' => ['employee-shifts.css'],
            'pageScripts' => ['admin.js', 'sick-leave.js', 'employee-shifts.js'],
        ]);
    }

    if ($path === '/team') {
        $accounts = hub_rota()->team();
        foreach ($accounts as &$account) {
            $account = array_merge($account, hub_permissions()->flagsFor($account));
        }
        unset($account);
        hub_render('team', $common + [
            'pageTitle' => 'Team',
            'activePage' => 'team',
            'accounts' => $accounts,
        ]);
    }

    if ($path === '/messages') {
        $messageLiveChannel = hub_live_updates()->messageChannel((int) $user['id']);
        $liveRevision = hub_live_updates()->revision($messageLiveChannel);
        $messageData = hub_messages()->overview(
            (int) $user['id'], ERCHub\ObserverAccess::canMessageAction($user, 'start')
        );
        if (($user['position'] ?? '') === 'Administrator') {
            $messageData['open_report_count'] = hub_messages()->openReportCount($user);
        }
        $availableConversationIds = array_map(
            static fn (array $conversation): int => (int) $conversation['id'],
            $messageData['conversations']
        );
        $requestedConversationId = filter_var($_GET['conversation'] ?? null, FILTER_VALIDATE_INT) ?: 0;
        $focusMessageId = filter_var($_GET['message'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
        $searchTarget = $_GET['_find'] ?? '';
        if ($focusMessageId === null && is_string($searchTarget) && preg_match('/^messages:([1-9]\d*)$/D', $searchTarget, $searchMessage)) {
            $focusMessageId = (int) $searchMessage[1];
        }
        // A message link can point to an authorised conversation outside the compact inbox list.
        if ($requestedConversationId > 0 && $focusMessageId !== null && !in_array($requestedConversationId, $availableConversationIds, true)) {
            try {
                $focused = hub_messages()->conversation($requestedConversationId, (int) $user['id'], $focusMessageId);
                $messageData['conversations'][] = $focused['conversation'];
                $availableConversationIds[] = $requestedConversationId;
            } catch (InvalidArgumentException) { /* Keep the authorised inbox selection. */ }
        }
        $initialConversationId = in_array($requestedConversationId, $availableConversationIds, true)
            ? $requestedConversationId
            : ($availableConversationIds[0] ?? 0);
        hub_render('messages', $common + [
            'pageTitle' => 'Messages',
            'activePage' => 'messages',
            'messageData' => $messageData,
            'initialConversationId' => $initialConversationId,
            'messageLiveChannel' => $messageLiveChannel,
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'link-previews.js', 'messages.js'],
        ]);
    }

    if ($path === '/logs/threat-levels') {
        $liveRevision = hub_live_updates()->revision('threat-levels');
        hub_render('threat-levels', $common + [
            'pageTitle' => 'Threat Level Log',
            'activePage' => 'logs-threat-levels',
            'threatData' => hub_threat_levels()->overview($user, (string) ($_GET['month'] ?? '')),
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'threat-levels.js'],
        ]);
    }

    if ($path === '/logs') {
        hub_render('logs', $common + [
            'pageTitle' => 'Logs',
            'activePage' => 'logs',
            'navigationModules' => hub_site_editor()->navigationModulesFor('logs', $user),
        ]);
    }

    if ($path === '/tools/notice-board') {
        $liveRevision = hub_live_updates()->revision('notices');
        $noticeBoardSettings = hub_portal_settings()->noticeBoardSettings();
        $noticeLayout = hub_portal_settings()->noticeBoardLiveLayout();
        $noticeData = hub_notices()->overview(
            (int) $user['id'],
            (string) ($_GET['month'] ?? ''),
            (string) ($noticeBoardSettings['notice_default_display_period'] ?? 'week'),
            (string) ($noticeBoardSettings['notice_priority_ordering'] ?? '1') === '1'
        );
        hub_render('notice-board', $common + [
            'pageTitle' => 'Notice Board',
            'activePage' => 'tools-notices',
            'noticeData' => $noticeData,
            'noticeBoardSettings' => $noticeBoardSettings,
            'noticeLayout' => $noticeLayout,
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'link-previews.js', 'notice-board.js', 'notice-board-taxonomy.js', 'notice-board-views.js'],
        ]);
    }

    if ($path === '/tools/development-tracker') {
        hub_render('development-tracker', $common + [
            'pageTitle' => 'Development Tracker', 'activePage' => 'tools-development-tracker',
            'developmentData' => hub_development_tracker()->overview($user),
            'liveRevision' => hub_live_updates()->revision('development-tracker'),
            'pageStyles' => ['development-tracker.css'], 'pageScripts' => ['live-module.js', 'development-tracker.js'],
        ]);
    }
    if ($path === '/admin/p-files' || preg_match('#^/admin/p-files/(\d+)/print$#D', $path, $personalMatch)) {
        if (!ERCHub\PersonalFileRepository::canView($user)) hub_render('not-found', $common + ['pageTitle'=>'Access Denied','message'=>'You do not have permission to view Personal Files.'],403);
        if ($path !== '/admin/p-files') {
            try { $personalFile = hub_personal_files()->export((int)$personalMatch[1],$user,'printed'); }
            catch (RuntimeException $error) { if ($error->getCode() !== 404) throw $error; hub_render('not-found',$common+['pageTitle'=>'File Not Found','message'=>'This Personal File is unavailable.'],404); }
            require ERC_HUB_ROOT . '/views/personal-file-print.php'; exit;
        }
        hub_render('personal-files', $common + ['pageTitle'=>'P-Files','activePage'=>'admin-p-files','personalData'=>hub_personal_files()->overview($user),'pageStyles'=>['personal-files.css'],'pageScripts'=>['personal-files.js']]);
    }
    if ($path === '/tools/event-calendar') {
        $calendarDate = (string) ($_GET['date'] ?? date('Y-m-d'));
        $calendarAnchor = DateTimeImmutable::createFromFormat('!Y-m-d', $calendarDate);
        if (!$calendarAnchor || $calendarAnchor->format('Y-m-d') !== $calendarDate) throw new InvalidArgumentException('Choose a valid calendar date.');
        $calendarStart = $calendarAnchor->modify('first day of this month')->modify('monday this week');
        $calendarEnd = $calendarAnchor->modify('last day of this month')->modify('sunday this week');
        $calendarData = hub_event_calendar()->overview($user, $calendarStart->format('Y-m-d'), $calendarEnd->format('Y-m-d'));
        $calendarData['selected_date'] = $calendarDate;
        hub_render('event-calendar', $common + [
            'pageTitle' => 'Event Calendar', 'activePage' => 'tools-event-calendar', 'calendarData' => $calendarData,
            'liveRevision' => hub_live_updates()->revision('event-calendar'),
            'pageStyles' => ['event-calendar.css'], 'pageScripts' => ['live-module.js', 'event-calendar-shared.js', 'repeat-schedule.js', 'event-calendar.js'],
        ]);
    }
    if ($path === '/sentryp') {
        hub_render('sentryp', $common + [
            'pageTitle' => 'SenTryp',
            'activePage' => 'sentryp',
            'navigationModules' => hub_site_editor()->navigationModulesFor('sentryp', $user),
        ]);
    }
    if ($path === '/tools/sentryp') hub_redirect('/tools/sentryp/tracker');
    if ($path === '/tools/sentryp/trip-data') {
        hub_render('sentryp-trip-data', $common + [
            'pageTitle' => 'SenTryp Trip Data', 'activePage' => 'tools-sentryp-trip-data',
            'tripData' => hub_sentryp_trip_data()->overview($user, ($_GET['deleted'] ?? '') === '1'),
            'liveRevision' => hub_live_updates()->revision('sentryp-trip-data'),
            'pageStyles' => ['sentryp-tracker.css', 'sentryp-trip-data.css'], 'pageScripts' => ['live-module.js', 'sentryp-trip-data.js'],
        ]);
    }
    if ($path === '/tools/sentryp/tracker') {
        hub_render('sentryp-tracker', $common + [
            'pageTitle' => 'SenTryp Tracker', 'activePage' => 'tools-sentryp-tracker',
            'trackerData' => hub_sentryp_tracker()->overview($user, (string) ($_GET['month'] ?? ''), ($_GET['archived'] ?? '') === '1'),
            'liveRevision' => hub_live_updates()->revision('sentryp-tracker'),
            'pageStyles' => ['sentryp-tracker.css'], 'pageScripts' => ['live-module.js', 'sentryp-tracker.js'],
        ]);
    }
    if ($path === '/tools/countries') {
        $requestedView = (string) ($_GET['view'] ?? 'manage');
        $countryView = $requestedView === 'all' ? 'all'
            : (!empty($user['can_manage_countries']) && in_array($requestedView, ['manage', 'staff', 'sets'], true)
                ? $requestedView : 'mine');
        hub_render('countries', $common + [
            'pageTitle' => 'Countries',
            'activePage' => 'tools-countries',
            'countryData' => $countryView === 'all' ? hub_countries()->assignmentDirectory($user)
                : hub_countries()->overview($user, $countryView !== 'mine'),
            'countryView' => $countryView,
            'countryColours' => hub_colour_profiles()->forUser((int) $user['id'], 'countries'),
            'liveRevision' => hub_live_updates()->revision('countries'),
            'pageStyles' => ['countries.css'],
            'pageScripts' => ['live-module.js', 'countries.js'],
        ]);
    }

    if ($path === '/tools/reports/summary' && $method === 'GET') {
        if (empty($user['can_manage_school_reports'])) {
            throw new InvalidArgumentException('You do not have permission to generate the school summary.');
        }
        $summary = hub_school_reports()->monthlyUkSummary((string) ($_GET['month'] ?? ''));
        $generatedLabel = (new DateTimeImmutable('now', new DateTimeZone((string) hub_config('app.timezone'))))->format('j F Y, H:i');
        hub_render('school-reports-summary', $common + [
            'pageTitle' => 'UK Schools · ' . $summary['label'],
            'activePage' => 'tools-reports',
            'schoolSummary' => $summary,
            'generatedLabel' => $generatedLabel,
            'pageStyles' => ['school-monthly.css'],
            'pageScripts' => ['reports.js', 'map-callouts.js', 'school-monthly.js'],
        ]);
    }

    if (preg_match('#^/tools/reports/(\d+)$#', $path, $reportMatches) && $method === 'GET') {
        $schoolReport = hub_school_reports()->detail((int) $reportMatches[1], $user);
        if (($_GET['format'] ?? '') === 'pdf') {
            session_write_close();
            hub_pdf_response(
                ERCHub\ReportPdf::schoolIncident($schoolReport, (new DateTimeImmutable())->format('j F Y, H:i')),
                'incident-report-' . $schoolReport['incident_date'] . '-' . $schoolReport['id'] . '.pdf'
            );
        }
        hub_render('school-report-detail', $common + [
            'pageTitle' => $schoolReport['incident_title'] ?: 'Incident draft',
            'activePage' => 'tools-reports',
            'schoolReport' => $schoolReport,
            'canManageReports' => !empty($user['can_manage_school_reports']),
            'pageStyles' => ['school-report-print.css'],
            'pageScripts' => ['reports.js'],
        ]);
    }

    if ($path === '/tools/reports' && $method === 'GET') {
        $reportParam = static fn (string $key, string $default = ''): string => is_string($_GET[$key] ?? null) ? $_GET[$key] : $default;
        $printReports = $reportParam('format') === 'print';
        $reportSearch = trim($reportParam('q'));
        $reportData = hub_school_reports()->overview(
            $user, $reportParam('month'), $reportParam('region', 'all'), $reportParam('view', 'active'),
            $reportParam('category', 'all'), $printReports ? $reportSearch : ''
        );
        if ($printReports) {
            $filters = array_intersect_key($reportData, array_flip(['month', 'region', 'view', 'category']));
            if ($reportSearch !== '') {
                $filters['q'] = $reportSearch;
            }
            hub_render('school-report-detail', $common + [
                'pageTitle' => 'Print Reports',
                'activePage' => 'tools-reports',
                'schoolReportBatch' => [
                    'reports' => $reportData['reports'],
                    'month' => $reportData['month'],
                    'register_url' => '/tools/reports?' . http_build_query($filters),
                ],
                'pageStyles' => ['school-report-print.css'],
                'pageScripts' => ['reports.js'],
            ]);
        }
        hub_render('school-reports', $common + [
            'pageTitle' => 'Reports',
            'activePage' => 'tools-reports',
            'schoolReportData' => $reportData,
            'reportSearch' => $reportSearch,
            'pageScripts' => ['school-reports.js'],
        ]);
    }

    if ($path === '/tools/call-log') {
        $liveRevision = hub_live_updates()->revision('calls');
        $callData = hub_call_log()->overview($user, (string) ($_GET['month'] ?? ''), ($_GET['deleted'] ?? '') === '1', $_GET);
        $callSettings = !empty($user['can_manage_portal']) && !empty($user['can_manage_calls'])
            ? hub_call_log()->adminSettings($user)
            : null;
        $adminCallWorkspace = $callSettings !== null && ($_GET['workspace'] ?? '') === 'admin';
        hub_render('call-log', $common + [
            'pageTitle' => 'Call Log',
            'activePage' => $adminCallWorkspace ? 'admin-call-settings' : 'tools-calls',
            'callData' => $callData,
            'callSettings' => $callSettings,
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'operational-log-selection.js', 'call-log.js', 'call-log-settings.js'],
        ]);
    }

    if ($path === '/tools/it-faults') {
        $liveRevision = hub_live_updates()->revision('it-faults');
        hub_render('it-faults', $common + [
            'pageTitle' => 'IT Log',
            'activePage' => 'tools-it',
            'faultData' => hub_it_faults()->overview($user, (string) ($_GET['month'] ?? ''), ($_GET['deleted'] ?? '') === '1'),
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'operational-log-selection.js', 'it-faults.js'],
        ]);
    }

    if ($path === '/tools/brew-fund') {
        $period = is_string($_GET['period'] ?? null) ? $_GET['period'] : null;
        $activityPeriod = is_string($_GET['activity'] ?? null) ? $_GET['activity'] : null;
        $find = $_GET['_find'] ?? null;
        $opensLedger = (is_string($find) && preg_match('/\Abrew_fund:[1-9][0-9]{0,18}\z/', $find))
            || ($activityPeriod !== null && $activityPeriod !== '' && $period === null);
        $brewTab = match ($_GET['tab'] ?? null) {
            'overview' => 'overview',
            'ledger' => 'ledger',
            default => $opensLedger ? 'ledger' : 'overview',
        };
        $liveRevision = hub_live_updates()->revision('brew-fund');
        $brewFundData = hub_brew_fund()->overview($user, $period, $activityPeriod);
        $brewFundData['settings'] = hub_portal_settings()->brewFundSettings();
        $brewFundData['revision'] = $liveRevision;
        hub_render('brew-fund', $common + [
            'pageTitle' => 'Brew Fund',
            'activePage' => 'tools-brew-fund',
            'brewTab' => $brewTab,
            'brewFundData' => $brewFundData,
            'brewTrackerColours' => hub_colour_profiles()->siteProfile('countries')['colours'],
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'brew-fund.js'],
        ]);
    }

    if ($path === '/tools/dossier' && $method === 'GET') {
        hub_dossier_page($_GET, $user, $common);
    }

    if ($path === '/tools/schematics' && $method === 'GET') {
        hub_schematic_page($_GET, $user, $common);
    }

    if ($path === '/tools/templates') {
        $archived = (string) ($_GET['view'] ?? '') === 'archived';
        $liveRevision = hub_live_updates()->revision('templates');
        hub_render('templates', $common + [
            'pageTitle' => 'Templates',
            'activePage' => 'tools-templates',
            'templateData' => hub_templates()->overview($user, $archived),
            'liveRevision' => $liveRevision,
            'pageScripts' => ['live-module.js', 'templates.js'],
        ]);
    }

    if ($path === '/tools') {
        hub_render('tools', $common + [
            'pageTitle' => 'Tools',
            'activePage' => 'tools',
            'navigationModules' => hub_site_editor()->navigationModulesFor('tools', $user),
        ]);
    }

    if ($path === '/account') {
        hub_render('account', $common + [
            'pageTitle' => 'My account',
            'activePage' => 'account',
            'appraisalFontChoices' => ERCHub\AccountPreferencesRepository::APPRAISAL_FONTS,
            'colourProfiles' => [
                'rota' => hub_colour_profiles()->forUser((int) $user['id'], 'rota'),
                'countries' => hub_colour_profiles()->forUser((int) $user['id'], 'countries'),
            ],
            'pageScripts' => ['rota-personal-colours.js', 'account.js'],
        ]);
    }

    hub_render('not-found', $common + [
        'pageTitle' => 'Page not found',
        'activePage' => '',
    ], 404);
} catch (ERCHub\ThreatLevelSourceUnavailable $exception) {
    if (str_starts_with($path, '/api/')) {
        hub_json(['ok' => false, 'error' => $exception->getMessage()], 503);
    }
    http_response_code(503);
    exit('MI5 threat levels are temporarily unavailable. Please try again.');
} catch (InvalidArgumentException $exception) {
    if (str_starts_with($path, '/api/')) {
        hub_json(['ok' => false, 'error' => $exception->getMessage()], 422);
    }
    hub_render('not-found', [
        'pageTitle' => 'Request could not be completed',
        'activePage' => '',
        'user' => $user ?? null,
        'csrfToken' => isset($user) ? hub_auth()->csrfToken() : '',
        'flash' => null,
        'message' => $exception->getMessage(),
    ], 422);
} catch (Throwable $exception) {
    error_log($exception->__toString());
    if (str_starts_with($path, '/api/')) {
        hub_json(['ok' => false, 'error' => 'The hub hit an unexpected problem. Please try again.'], 500);
    }
    http_response_code(500);
    exit(!empty(hub_config('app.debug')) ? e($exception->getMessage()) : 'ERC Hub is temporarily unavailable.');
}
