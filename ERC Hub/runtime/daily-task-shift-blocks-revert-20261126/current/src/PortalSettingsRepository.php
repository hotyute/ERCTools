<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/RotaTextSizes.php';

final class PortalSettingsRepository
{
    private const ROTA_LAYOUT_KEY = 'rota_live_layout';
    private const ROTA_LAYOUTS = ['classic', 'sticky'];
    private const NOTICE_LAYOUT_KEY = 'notice_board_live_layout';
    // Keep published revisions supported when the Playground moves to a new candidate.
    public const NOTICE_BOARD_CANDIDATE_LAYOUT = 'combined-v3';
    public const NOTICE_BOARD_CLASSIC_COLUMNS_LAYOUT = 'columns-v1';
    private const NOTICE_LAYOUTS = ['classic', 'combined-v1', 'combined-v2', self::NOTICE_BOARD_CANDIDATE_LAYOUT, self::NOTICE_BOARD_CLASSIC_COLUMNS_LAYOUT];
    private const NOTICE_PUBLISHABLE_LAYOUTS = [self::NOTICE_BOARD_CANDIDATE_LAYOUT, self::NOTICE_BOARD_CLASSIC_COLUMNS_LAYOUT];
    private const SITE_DEFAULTS = [
        'portal_name' => 'ERC Hub',
        'workspace_label' => 'MANAGEMENT HUB',
        'organisation_label' => 'AG WORKPLACE',
        'status_message' => 'Hub connected',
    ];
    private const SESSION_DEFAULTS = [
        'session_idle_minutes' => '10',
    ];
    private const NOTICE_BOARD_DEFAULTS = [
        'notice_title_display_length' => '30',
        'notice_default_display_period' => 'week',
        'notice_default_audience' => 'all',
        'notice_body_font_size' => '15',
        'notice_posts_bold' => '1',
        'notice_card_density' => 'compact',
        'notice_link_previews' => '1',
        'notice_priority_ordering' => '1',
        'notice_attachments_enabled' => '1',
        'notice_attachment_max_mb' => '5',
        'notice_attachment_expiry_hours' => '720',
    ];
    private const PRIVATE_MESSAGE_DEFAULTS = [
        'message_allow_delete' => '1',
        'message_allow_edit' => '1',
        'message_groups_on_approval' => '0',
        'message_image_uploads_enabled' => '1',
        'message_image_max_mb' => '5',
        'message_image_expiry_hours' => '48',
        'message_link_previews' => '1',
    ];
    private const BREW_FUND_DEFAULTS = [
        'brew_quick_entry_model_enabled' => '1',
        'brew_visible_check_count' => '5',
    ];
    private const EVENT_CALENDAR_DEFAULTS = [
        'event_calendar_show_rota_badges_without_access' => '1',
        'event_calendar_allow_manager_rota_links' => '1',
    ];
    private const ROTA_WORKING_HOURS_PREFIX = 'rota_working_hours_';
    private const ROTA_WORKING_HOURS_DEFAULTS = [
        'rota_working_hours_day' => '05:30/17:30',
        'rota_working_hours_night' => '17:30/05:30',
        'rota_working_hours_office_weekday' => '08:30/17:30',
    ];
    private const SHIFT_BLOCK_PREFIX = 'rota_shift_block_';
    private const SHIFT_BLOCK_DEFAULTS = [
        'rota_shift_block_shift' => '4',
        'rota_shift_block_office' => '5',
    ];
    public const MAX_SHIFT_BLOCK_LENGTH = 31;
    private const ROTA_BADGE_DEFAULTS = [
        'rota_badge_shift_note_standard' => '11',
        'rota_badge_shift_note_fit' => '9',
        'rota_badge_private_note_standard' => '13',
        'rota_badge_private_note_fit' => '9',
        'rota_badge_position_change_standard' => '18',
        'rota_badge_position_change_fit' => '12',
        'rota_badge_shift_flags_standard' => '18',
        'rota_badge_shift_flags_fit' => '13',
        'rota_badge_confirmed_standard' => '18',
        'rota_badge_confirmed_fit' => '13',
        'rota_badge_day_header_standard' => '20',
        'rota_badge_day_header_fit' => '14',
    ];
    private const ROTA_FEATURE_DEFAULTS = [
        'rota_temporary_staff_enabled' => '1',
        'rota_custom_text_scaling_enabled' => '0',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    public function rotaLiveLayout(): string
    {
        $statement = $this->db->prepare(
            'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? LIMIT 1'
        );
        $statement->execute([self::ROTA_LAYOUT_KEY]);
        $layout = (string) ($statement->fetchColumn() ?: 'classic');

        return in_array($layout, self::ROTA_LAYOUTS, true) ? $layout : 'classic';
    }

    public function noticeBoardLiveLayout(): string
    {
        $statement = $this->db->prepare(
            'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? LIMIT 1'
        );
        $statement->execute([self::NOTICE_LAYOUT_KEY]);
        $layout = (string) ($statement->fetchColumn() ?: 'classic');

        return in_array($layout, self::NOTICE_LAYOUTS, true) ? $layout : 'classic';
    }

    public function siteSettings(): array
    {
        return array_merge(
            $this->readSettings(self::SITE_DEFAULTS),
            $this->sessionSettings(),
            $this->noticeBoardSettings(),
            $this->privateMessageSettings(),
            $this->brewFundSettings(),
            $this->rotaSettings()
        );
    }

    public function noticeBoardSettings(): array
    {
        return $this->readSettings(self::NOTICE_BOARD_DEFAULTS);
    }

    public function sessionSettings(): array
    {
        return $this->readSettings(self::SESSION_DEFAULTS);
    }

    public function sessionIdleMinutes(): int
    {
        $minutes = filter_var($this->sessionSettings()['session_idle_minutes'], FILTER_VALIDATE_INT);
        return $minutes !== false && $minutes >= 1 && $minutes <= 720 ? $minutes : 10;
    }

    public function privateMessageSettings(): array
    {
        return $this->readSettings(self::PRIVATE_MESSAGE_DEFAULTS);
    }

    public function brewFundSettings(): array
    {
        return $this->readSettings(self::BREW_FUND_DEFAULTS);
    }

    public function eventCalendarSettings(): array
    {
        return $this->readSettings(self::EVENT_CALENDAR_DEFAULTS);
    }

    public function rotaBadgeSettings(): array
    {
        return $this->readSettings(self::ROTA_BADGE_DEFAULTS);
    }

    public function rotaWorkingHoursDefaults(): array
    {
        $hours = [];
        foreach ($this->readSettings(self::ROTA_WORKING_HOURS_DEFAULTS) as $key => $value) {
            [$start, $end] = explode('/', $value, 2);
            $hours[substr($key, strlen(self::ROTA_WORKING_HOURS_PREFIX))] = ['start' => $start, 'end' => $end];
        }
        return $hours;
    }

    public function rotaShiftBlockLengths(): array
    {
        $lengths = [];
        $defaults = array_fill_keys(array_keys(self::SHIFT_BLOCK_DEFAULTS), '') + [
            'rota_shift_block_day' => '', 'rota_shift_block_night' => '',
        ];
        foreach ($this->readSettings($defaults) as $key => $value) {
            if ($value !== '') {
                $lengths[substr($key, strlen(self::SHIFT_BLOCK_PREFIX))] = (int) $value;
            }
        }
        return self::normaliseRotaShiftBlockLengths($lengths);
    }

    public static function normaliseRotaShiftBlockLengths(array $lengths): array
    {
        // An older rule may have saved separate Day and Night lengths.
        $legacyShift = isset($lengths['day'], $lengths['night']) && $lengths['day'] === $lengths['night']
            ? $lengths['day'] : null;
        return [
            'shift' => max(1, min(self::MAX_SHIFT_BLOCK_LENGTH, (int) ($lengths['shift'] ?? $legacyShift ?? self::SHIFT_BLOCK_DEFAULTS['rota_shift_block_shift']))),
            'office' => max(1, min(self::MAX_SHIFT_BLOCK_LENGTH, (int) ($lengths['office'] ?? self::SHIFT_BLOCK_DEFAULTS['rota_shift_block_office']))),
        ];
    }

    public function saveRotaShiftBlockLengths(array $payload, array $actor): array
    {
        if (!EmployeeShiftRepository::canManage($actor)) {
            throw new RuntimeException('You do not have permission to manage employee shifts.', 403);
        }
        $settings = [];
        foreach ($payload as $kind => $value) {
            $key = self::SHIFT_BLOCK_PREFIX . $kind;
            if (!isset(self::SHIFT_BLOCK_DEFAULTS[$key]) || !is_int($value)
                || $value < 1 || $value > self::MAX_SHIFT_BLOCK_LENGTH) {
                throw new InvalidArgumentException('Enter a block length between 1 and 31 shifts.');
            }
            $settings[$key] = (string) $value;
        }
        if ($settings) {
            ksort($settings);
            $previous = [];
            foreach ($this->rotaShiftBlockLengths() as $kind => $value) {
                $previous[self::SHIFT_BLOCK_PREFIX . $kind] = (string) $value;
            }
            $this->saveAuditedSettings(
                $settings, $previous, 'rota_shift_blocks_updated', $actor,
                rotaAuditSummary: 'Shift block lengths updated'
            );
        }
        return $this->rotaShiftBlockLengths();
    }

    public static function validateRotaWorkingHours(mixed $start, mixed $end): array
    {
        $timePattern = '/^(?:[01]\d|2[0-3]):[0-5]\d$/D';
        if (!is_string($start) || !is_string($end) || !preg_match($timePattern, $start) || !preg_match($timePattern, $end)) {
            throw new InvalidArgumentException('Enter both a valid shift start time and end time.');
        }
        if ($start === $end) {
            throw new InvalidArgumentException('The shift start and end times must be different.');
        }
        return [$start, $end];
    }

    public function rotaSettings(): array
    {
        return $this->readSettings(array_merge(
            self::ROTA_BADGE_DEFAULTS, self::ROTA_FEATURE_DEFAULTS, RotaTextSizes::settingsDefaults()
        ));
    }

    public function rotaTextSizeLimits(): array
    {
        return RotaTextSizes::fromSettings($this->readSettings(RotaTextSizes::settingsDefaults()));
    }

    public function temporaryRotaStaffEnabled(): bool
    {
        return $this->readSettings(self::ROTA_FEATURE_DEFAULTS)['rota_temporary_staff_enabled'] === '1';
    }

    public function rotaCustomTextScalingEnabled(): bool
    {
        return $this->readSettings(self::ROTA_FEATURE_DEFAULTS)['rota_custom_text_scaling_enabled'] === '1';
    }

    public function rotaCustomTextMinimumPx(): int
    {
        return RotaTextSizes::normaliseFittedMinimum($this->readSettings(RotaTextSizes::settingsDefaults())['rota_custom_text_min_px']);
    }

    private function readSettings(array $defaults): array
    {
        $keys = array_keys($defaults);
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $statement = $this->db->prepare(
            "SELECT setting_key, setting_value FROM hub_portal_settings WHERE setting_key IN ($placeholders)"
        );
        $statement->execute($keys);
        $settings = $defaults;
        foreach ($statement->fetchAll() as $row) {
            $key = (string) $row['setting_key'];
            $value = trim((string) $row['setting_value']);
            if (isset($settings[$key]) && $value !== '') {
                $settings[$key] = $value;
            }
        }
        return $settings;
    }

    public function saveSessionSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        $minutes = filter_var($payload['session_idle_minutes'] ?? null, FILTER_VALIDATE_INT);
        if ($minutes === false || $minutes < 1 || $minutes > 720) {
            throw new InvalidArgumentException('Choose an inactivity timeout between 1 and 720 minutes.');
        }

        $key = 'session_idle_minutes';
        $value = (string) $minutes;
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $select->execute([$key]);
            $before = $select->fetchColumn();
            $before = $before === false ? self::SESSION_DEFAULTS[$key] : (string) $before;
            $this->db->prepare(
                'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by_user_id = VALUES(updated_by_user_id),
                                         updated_at = CURRENT_TIMESTAMP'
            )->execute([$key, $value, (int) $actor['id']]);
            if ($before !== $value) {
                $this->db->prepare(
                    'INSERT INTO hub_site_edit_audit
                        (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute([
                    'session_setting_updated', $key, $before, $value,
                    (int) $actor['id'], (string) $actor['username'],
                ]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [$key => $value];
    }

    public function saveNoticeBoardSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);

        $titleLength = filter_var($payload['notice_title_display_length'] ?? null, FILTER_VALIDATE_INT);
        if ($titleLength === false || $titleLength < 10 || $titleLength > 120) {
            throw new InvalidArgumentException('Choose a displayed title length between 10 and 120 characters.');
        }

        $bodyFontSize = filter_var($payload['notice_body_font_size'] ?? null, FILTER_VALIDATE_INT);
        if ($bodyFontSize === false || $bodyFontSize < 13 || $bodyFontSize > 20) {
            throw new InvalidArgumentException('Choose a notice text size between 13 and 20.');
        }

        $displayPeriod = strtolower(trim((string) ($payload['notice_default_display_period'] ?? '')));
        if (!in_array($displayPeriod, ['24', '48', '72', 'week', 'all'], true)) {
            throw new InvalidArgumentException('Choose a valid default Notice Board time period.');
        }

        $defaultAudience = strtolower(trim((string) ($payload['notice_default_audience'] ?? '')));
        if (!in_array($defaultAudience, ['all', 'none'], true)) {
            throw new InvalidArgumentException('Choose whether new notices start with everyone or nobody selected.');
        }

        $density = strtolower(trim((string) ($payload['notice_card_density'] ?? '')));
        if (!in_array($density, ['tight', 'compact', 'comfortable'], true)) {
            throw new InvalidArgumentException('Choose a valid Notice Board spacing.');
        }

        $currentNoticeSettings = $this->noticeBoardSettings();
        $maxMegabytes = filter_var(
            $payload['notice_attachment_max_mb'] ?? $currentNoticeSettings['notice_attachment_max_mb'],
            FILTER_VALIDATE_FLOAT
        );
        if ($maxMegabytes === false || $maxMegabytes < 0.5 || $maxMegabytes > 30
            || round((float) $maxMegabytes * 2) / 2 !== (float) $maxMegabytes) {
            throw new InvalidArgumentException('Choose a notice attachment limit from 0.5 MB to 30 MB in half-megabyte steps.');
        }
        $expiryHours = filter_var(
            $payload['notice_attachment_expiry_hours'] ?? $currentNoticeSettings['notice_attachment_expiry_hours'],
            FILTER_VALIDATE_INT
        );
        if ($expiryHours === false || $expiryHours < 1 || $expiryHours > 720) {
            throw new InvalidArgumentException('Choose a notice attachment expiry between 1 and 720 hours.');
        }

        $settings = [
            'notice_title_display_length' => (string) $titleLength,
            'notice_default_display_period' => $displayPeriod,
            'notice_default_audience' => $defaultAudience,
            'notice_body_font_size' => (string) $bodyFontSize,
            'notice_posts_bold' => filter_var(
                $payload['notice_posts_bold'] ?? false,
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
            'notice_card_density' => $density,
            'notice_link_previews' => filter_var(
                $payload['notice_link_previews'] ?? false,
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
            'notice_priority_ordering' => filter_var(
                $payload['notice_priority_ordering'] ?? false,
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
            'notice_attachments_enabled' => filter_var(
                $payload['notice_attachments_enabled'] ?? $currentNoticeSettings['notice_attachments_enabled'],
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
            'notice_attachment_max_mb' => rtrim(rtrim(number_format($maxMegabytes, 1, '.', ''), '0'), '.'),
            'notice_attachment_expiry_hours' => (string) $expiryHours,
        ];

        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $write = $this->db->prepare(
                'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by_user_id = VALUES(updated_by_user_id),
                                         updated_at = CURRENT_TIMESTAMP'
            );
            $audit = $this->db->prepare(
                'INSERT INTO hub_site_edit_audit
                    (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($settings as $key => $value) {
                $select->execute([$key]);
                $before = $select->fetchColumn();
                $before = $before === false ? self::NOTICE_BOARD_DEFAULTS[$key] : (string) $before;
                $write->execute([$key, $value, (int) $actor['id']]);
                if ($before !== $value) {
                    $audit->execute([
                        'notice_board_setting_updated', $key, $before, $value,
                        (int) $actor['id'], (string) $actor['username'],
                    ]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $settings;
    }

    public function savePrivateMessageSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);

        $maxMegabytes = filter_var($payload['message_image_max_mb'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($maxMegabytes === false || $maxMegabytes < 0.5 || $maxMegabytes > 30) {
            throw new InvalidArgumentException('Choose an attachment limit between 0.5 MB and 30 MB.');
        }
        $maxMegabytes = round((float) $maxMegabytes * 2) / 2;

        $expiryHours = filter_var($payload['message_image_expiry_hours'] ?? null, FILTER_VALIDATE_INT);
        if ($expiryHours === false || $expiryHours < 1 || $expiryHours > 720) {
            throw new InvalidArgumentException('Choose an attachment expiry between 1 and 720 hours.');
        }

        $settings = [
            'message_image_uploads_enabled' => filter_var(
                $payload['message_image_uploads_enabled'] ?? false,
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
            'message_image_max_mb' => rtrim(rtrim(number_format($maxMegabytes, 1, '.', ''), '0'), '.'),
            'message_image_expiry_hours' => (string) $expiryHours,
            'message_link_previews' => filter_var(
                $payload['message_link_previews'] ?? false,
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
        ];
        foreach (['message_allow_delete', 'message_allow_edit', 'message_groups_on_approval'] as $key) {
            // Older open settings pages must not reset the new message policy.
            if (!array_key_exists($key, $payload)) continue;
            $value = filter_var($payload[$key], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($value === null || $payload[$key] === null) {
                throw new InvalidArgumentException('Choose valid on/off options for the message settings.');
            }
            $settings[$key] = $value ? '1' : '0';
        }

        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $write = $this->db->prepare(
                'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by_user_id = VALUES(updated_by_user_id),
                                         updated_at = CURRENT_TIMESTAMP'
            );
            $audit = $this->db->prepare(
                'INSERT INTO hub_site_edit_audit
                    (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($settings as $key => $value) {
                $select->execute([$key]);
                $before = $select->fetchColumn();
                $before = $before === false ? self::PRIVATE_MESSAGE_DEFAULTS[$key] : (string) $before;
                $write->execute([$key, $value, (int) $actor['id']]);
                if ($before !== $value) {
                    $audit->execute([
                        'private_message_setting_updated', $key, $before, $value,
                        (int) $actor['id'], (string) $actor['username'],
                    ]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->privateMessageSettings();
    }

    public function saveBrewFundSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        $visibleChecks = filter_var($payload['brew_visible_check_count'] ?? null, FILTER_VALIDATE_INT);
        if ($visibleChecks === false || $visibleChecks < 1 || $visibleChecks > 50) {
            throw new InvalidArgumentException('Choose between 1 and 50 visible tin counts.');
        }
        $settings = [
            'brew_quick_entry_model_enabled' => filter_var(
                $payload['brew_quick_entry_model_enabled'] ?? false,
                FILTER_VALIDATE_BOOL
            ) ? '1' : '0',
            'brew_visible_check_count' => (string) $visibleChecks,
        ];
        return $this->saveAuditedSettings($settings, self::BREW_FUND_DEFAULTS, 'brew_fund_setting_updated', $actor);
    }

    public function saveEventCalendarSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        $settings = [];
        foreach (array_keys(self::EVENT_CALENDAR_DEFAULTS) as $key) {
            $value = $payload[$key] ?? null;
            $enabled = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($value === null || $enabled === null) {
                throw new InvalidArgumentException('Choose valid on/off options for the Event Calendar settings.');
            }
            $settings[$key] = $enabled ? '1' : '0';
        }
        return $this->saveAuditedSettings($settings, self::EVENT_CALENDAR_DEFAULTS, 'event_calendar_setting_updated', $actor);
    }

    public function saveRotaWorkingHoursDefaults(array $payload, array $actor): array
    {
        if (!EmployeeShiftRepository::canManage($actor)) {
            throw new RuntimeException('You do not have permission to manage employee shifts.', 403);
        }
        $settings = [];
        foreach ($payload as $preset => $pair) {
            $key = self::ROTA_WORKING_HOURS_PREFIX . $preset;
            if (!isset(self::ROTA_WORKING_HOURS_DEFAULTS[$key]) || !is_array($pair)) {
                throw new InvalidArgumentException('Choose Day, Night or Office Weekday working hours.');
            }
            $settings[$key] = implode('/', self::validateRotaWorkingHours($pair['start'] ?? null, $pair['end'] ?? null));
        }
        if ($settings) {
            ksort($settings);
            $this->saveAuditedSettings(
                $settings, self::ROTA_WORKING_HOURS_DEFAULTS, 'rota_working_hours_updated', $actor,
                rotaAuditSummary: 'Default working hours updated'
            );
        }
        return $this->rotaWorkingHoursDefaults();
    }

    private function saveAuditedSettings(
        array $settings, array $defaults, string $action, array $actor, ?string $rotaAuditSummary = null
    ): array
    {
        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $write = $this->db->prepare(
                'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by_user_id = VALUES(updated_by_user_id),
                                         updated_at = CURRENT_TIMESTAMP'
            );
            $audit = $this->db->prepare(
                'INSERT INTO hub_site_edit_audit
                    (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $changed = false;
            foreach ($settings as $key => $value) {
                $select->execute([$key]);
                $before = $select->fetchColumn();
                $before = $before === false ? $defaults[$key] : (string) $before;
                $write->execute([$key, $value, (int) $actor['id']]);
                if ($before !== $value) {
                    $changed = true;
                    $audit->execute([
                        $action, $key, $before, $value,
                        (int) $actor['id'], (string) $actor['username'],
                    ]);
                }
            }
            if ($changed && $rotaAuditSummary !== null) {
                $this->db->prepare(
                    'INSERT INTO rota_audit_log (action, summary, actor_user_id, actor_username) VALUES (?, ?, ?, ?)'
                )->execute([$action, $rotaAuditSummary, (int) $actor['id'], (string) $actor['username']]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
        return $settings;
    }

    public function saveRotaBadgeSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        $currentFeatures = $this->readSettings(self::ROTA_FEATURE_DEFAULTS);
        $settings = [];
        foreach ($currentFeatures as $key => $current) {
            $enabled = filter_var($payload[$key] ?? $current, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($enabled === null) throw new InvalidArgumentException('Choose on or off for the Rota feature switches.');
            $settings[$key] = $enabled ? '1' : '0';
        }
        foreach (self::ROTA_BADGE_DEFAULTS as $key => $default) {
            $size = filter_var($payload[$key] ?? null, FILTER_VALIDATE_INT);
            $fit = str_ends_with($key, '_fit');
            $minimum = $fit ? 8 : 10;
            $maximum = $fit ? 20 : 28;
            if ($size === false || $size < $minimum || $size > $maximum) {
                throw new InvalidArgumentException("Choose rota badge sizes between $minimum and $maximum pixels.");
            }
            $settings[$key] = (string) $size;
        }

        // Preserve these settings when an older client submits only badge sizes.
        $currentTextSettings = $this->readSettings(RotaTextSizes::settingsDefaults());
        $minimum = filter_var($payload['rota_custom_text_min_px'] ?? $currentTextSettings['rota_custom_text_min_px'], FILTER_VALIDATE_INT);
        if ($minimum === false || $minimum < RotaTextSizes::FITTED_MINIMUM_LOWEST || $minimum > RotaTextSizes::HIGHEST) {
            throw new InvalidArgumentException('Choose a minimum fitted text size between 1px and 72px.');
        }
        $settings['rota_custom_text_min_px'] = (string) $minimum;
        foreach (RotaTextSizes::CONTROLS as $kind => $control) {
            $minimumKey = "rota_text_{$kind}_min";
            $maximumKey = "rota_text_{$kind}_max";
            $minimum = filter_var($payload[$minimumKey] ?? $currentTextSettings[$minimumKey], FILTER_VALIDATE_INT);
            $maximum = filter_var($payload[$maximumKey] ?? $currentTextSettings[$maximumKey], FILTER_VALIDATE_INT);
            if ($minimum === false || $maximum === false || $minimum < RotaTextSizes::LOWEST
                || $maximum > RotaTextSizes::HIGHEST || $minimum > $maximum) {
                throw new InvalidArgumentException("Choose {$control['label']} limits between 6px and 72px, with the minimum no higher than the maximum.");
            }
            $settings[$minimumKey] = (string) $minimum;
            $settings[$maximumKey] = (string) $maximum;
        }

        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $write = $this->db->prepare(
                'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by_user_id = VALUES(updated_by_user_id),
                                         updated_at = CURRENT_TIMESTAMP'
            );
            $audit = $this->db->prepare(
                'INSERT INTO hub_site_edit_audit
                    (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($settings as $key => $value) {
                $select->execute([$key]);
                $before = $select->fetchColumn();
                $before = $before === false
                    ? (self::ROTA_BADGE_DEFAULTS[$key] ?? self::ROTA_FEATURE_DEFAULTS[$key] ?? $currentTextSettings[$key])
                    : (string) $before;
                $write->execute([$key, $value, (int) $actor['id']]);
                if ($before !== $value) {
                    $audit->execute([
                        'rota_setting_updated', $key, $before, $value,
                        (int) $actor['id'], (string) $actor['username'],
                    ]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $settings;
    }

    public function saveSiteSettings(array $payload, array $actor): array
    {
        $this->assertAdministrator($actor);
        $settings = [];
        foreach (self::SITE_DEFAULTS as $key => $fallback) {
            $value = trim((string) ($payload[$key] ?? ''));
            $limit = $key === 'status_message' ? 80 : 50;
            if ($value === '' || mb_strlen($value) > $limit || preg_match('/[\x00-\x1F\x7F]/u', $value)) {
                throw new InvalidArgumentException('Check the site-wide wording and keep every field concise.');
            }
            $settings[$key] = $value;
        }

        $this->db->beginTransaction();
        try {
            $select = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $write = $this->db->prepare(
                'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id)
                 VALUES (?, ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value),
                                         updated_by_user_id = VALUES(updated_by_user_id),
                                         updated_at = CURRENT_TIMESTAMP'
            );
            $audit = $this->db->prepare(
                'INSERT INTO hub_site_edit_audit
                    (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($settings as $key => $value) {
                $select->execute([$key]);
                $before = $select->fetchColumn();
                $before = $before === false ? self::SITE_DEFAULTS[$key] : (string) $before;
                $write->execute([$key, $value, (int) $actor['id']]);
                if ($before !== $value) {
                    $audit->execute([
                        'site_setting_updated', $key, $before, $value,
                        (int) $actor['id'], (string) $actor['username'],
                    ]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $settings;
    }

    /** Publish only an approved design revision; playground notices never leave session storage. */
    public function publishNoticeBoardDesign(string $expectedLiveLayout, string $expectedCandidateLayout, array $actor): array
    {
        $this->assertAdministrator($actor);
        if (!in_array($expectedLiveLayout, self::NOTICE_LAYOUTS, true)) {
            throw new InvalidArgumentException('The expected live Notice Board design is not valid.');
        }
        if (!in_array($expectedCandidateLayout, self::NOTICE_PUBLISHABLE_LAYOUTS, true)) {
            throw new RuntimeException('The Playground design changed since this page opened. Refresh it before publishing.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value) VALUES (?, ?)'
            )->execute([self::NOTICE_LAYOUT_KEY, 'classic']);
            $statement = $this->db->prepare(
                'SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE'
            );
            $statement->execute([self::NOTICE_LAYOUT_KEY]);
            $current = (string) ($statement->fetchColumn() ?: 'classic');
            if (!in_array($current, self::NOTICE_LAYOUTS, true)) {
                $current = 'classic';
            }
            if ($current !== $expectedLiveLayout) {
                throw new RuntimeException('The live Notice Board design changed in another session. Refresh Playground and try again.');
            }
            if ($current === $expectedCandidateLayout) {
                throw new RuntimeException('This design is already live.');
            }

            $this->db->prepare(
                'UPDATE hub_portal_settings
                 SET setting_value = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE setting_key = ?'
            )->execute([$expectedCandidateLayout, (int) $actor['id'], self::NOTICE_LAYOUT_KEY]);
            $this->db->prepare(
                'INSERT INTO hub_site_edit_audit
                    (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([
                'notice_board_design_published', self::NOTICE_LAYOUT_KEY,
                $current, $expectedCandidateLayout,
                (int) $actor['id'], (string) $actor['username'],
            ]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return ['live_layout' => $expectedCandidateLayout];
    }

    private function assertAdministrator(array $actor): void
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new RuntimeException('Only Administrators can change global site settings.');
        }
    }
}
