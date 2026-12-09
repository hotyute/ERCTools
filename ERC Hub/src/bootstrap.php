<?php

declare(strict_types=1);

use ERCHub\Auth;
use ERCHub\AccountCreatorRepository;
use ERCHub\AccountPreferencesRepository;
use ERCHub\AppraisalRepository;
use ERCHub\BrewFundRepository;
use ERCHub\CallLogRepository;
use ERCHub\CustomNotificationRepository;
use ERCHub\CountryRepository;
use ERCHub\SenTrypTrackerRepository;
use ERCHub\SenTrypTripDataRepository;
use ERCHub\EventCalendarRepository;
use ERCHub\DevelopmentTrackerRepository;
use ERCHub\DossierRepository;
use ERCHub\SchematicRepository;
use ERCHub\DailyTaskRepository;
use ERCHub\PersonalFileRepository;
use ERCHub\EmployeeShiftRepository;
use ERCHub\Database;
use ERCHub\LeaveRepository;
use ERCHub\SickLeaveRepository;
use ERCHub\HoursTrackerRepository;
use ERCHub\HubSearchRepository;
use ERCHub\IpAccessPolicy;
use ERCHub\LinkPreviewRepository;
use ERCHub\LiveUpdateRepository;
use ERCHub\MessageRepository;
use ERCHub\AccountPresenceRepository;
use ERCHub\Mi5ThreatLevelSource;
use ERCHub\NoticeBoardRepository;
use ERCHub\NotificationRepository;
use ERCHub\ObserverAccess;
use ERCHub\PermissionRepository;
use ERCHub\PortalSettingsRepository;
use ERCHub\RotaRepository;
use ERCHub\ColourProfilePreferencesRepository;
use ERCHub\SchoolReportRepository;
use ERCHub\ReportPdf;
use ERCHub\SiteEditorRepository;
use ERCHub\ITFaultRepository;
use ERCHub\TestCentreRepository;
use ERCHub\TrainingRepository;
use ERCHub\SopRepository;
use ERCHub\TemplateRepository;
use ERCHub\ThreatLevelRepository;
use ERCHub\UserRepository;

define('ERC_HUB_ROOT', dirname(__DIR__));

require ERC_HUB_ROOT . '/src/Database.php';
require ERC_HUB_ROOT . '/src/IpAccessPolicy.php';
require ERC_HUB_ROOT . '/src/PasswordCredentials.php';
require ERC_HUB_ROOT . '/src/AccountCreatorRepository.php';
require ERC_HUB_ROOT . '/src/ObserverAccess.php';
require ERC_HUB_ROOT . '/src/AppraisalRepository.php';
require ERC_HUB_ROOT . '/src/BrewFundRepository.php';
require ERC_HUB_ROOT . '/src/CallLogRepository.php';
require ERC_HUB_ROOT . '/src/CountryRepository.php';
require ERC_HUB_ROOT . '/src/SenTrypTrackerRepository.php';
require ERC_HUB_ROOT . '/src/SenTrypTripDataRepository.php';
require ERC_HUB_ROOT . '/src/EventCalendarRepository.php';
require ERC_HUB_ROOT . '/src/DevelopmentTrackerRepository.php';
require ERC_HUB_ROOT . '/src/DossierRepository.php';
require ERC_HUB_ROOT . '/src/DossierRoutes.php';
require ERC_HUB_ROOT . '/src/SchematicRepository.php';
require ERC_HUB_ROOT . '/src/SchematicRoutes.php';
require ERC_HUB_ROOT . '/src/PermissionRepository.php';
require ERC_HUB_ROOT . '/src/PortalSettingsRepository.php';
require ERC_HUB_ROOT . '/src/Auth.php';
require ERC_HUB_ROOT . '/src/NotificationRepository.php';
require ERC_HUB_ROOT . '/src/CustomNotificationRepository.php';
require ERC_HUB_ROOT . '/src/AttachmentFile.php';
require ERC_HUB_ROOT . '/src/PersonalFileRepository.php';
require ERC_HUB_ROOT . '/src/PersonalFileRoutes.php';
require ERC_HUB_ROOT . '/src/MessageRepository.php';
require ERC_HUB_ROOT . '/src/LinkPreviewRepository.php';
require ERC_HUB_ROOT . '/src/NoticeAttachmentRepository.php';
require ERC_HUB_ROOT . '/src/NoticeBoardRepository.php';
require ERC_HUB_ROOT . '/src/NoticeBoardPlayground.php';
require ERC_HUB_ROOT . '/src/ITFaultRepository.php';
require ERC_HUB_ROOT . '/src/RotaRepository.php';
require ERC_HUB_ROOT . '/src/DailyTaskRepository.php';
require ERC_HUB_ROOT . '/src/DailyTaskRoutes.php';
require ERC_HUB_ROOT . '/src/ColourProfilePreferencesRepository.php';
require ERC_HUB_ROOT . '/src/AccountPreferencesRepository.php';
require ERC_HUB_ROOT . '/src/ReportPdf.php';
require ERC_HUB_ROOT . '/src/SchoolReportRepository.php';
require ERC_HUB_ROOT . '/src/SiteEditorRepository.php';
require ERC_HUB_ROOT . '/src/LeaveRepository.php';
require ERC_HUB_ROOT . '/src/EmployeeShiftRepository.php';
require ERC_HUB_ROOT . '/src/EmployeeShiftRoutes.php';
require ERC_HUB_ROOT . '/src/SickLeaveRepository.php';
require_once ERC_HUB_ROOT . '/src/RotaDaysOwedLinkRepository.php';
require ERC_HUB_ROOT . '/src/RotaStatsRepository.php';
require ERC_HUB_ROOT . '/src/HoursTrackerRepository.php';
require ERC_HUB_ROOT . '/src/HubSearchRepository.php';
require ERC_HUB_ROOT . '/src/LiveUpdateRepository.php';
require ERC_HUB_ROOT . '/src/TestCentreRepository.php';
require ERC_HUB_ROOT . '/src/TrainingRepository.php';
require ERC_HUB_ROOT . '/src/SopRepository.php';
require ERC_HUB_ROOT . '/src/TemplateRepository.php';
require ERC_HUB_ROOT . '/src/Mi5ThreatLevelSource.php';
require ERC_HUB_ROOT . '/src/ThreatLevelRepository.php';
require ERC_HUB_ROOT . '/src/UserRepository.php';

$configPath = getenv('ERC_HUB_CONFIG') ?: ERC_HUB_ROOT . '/config/config.php';
if (!is_file($configPath)) {
    http_response_code(503);
    exit('ERC Hub is not configured.');
}

$GLOBALS['erc_hub_config'] = require $configPath;
$config = $GLOBALS['erc_hub_config'];
date_default_timezone_set($config['app']['timezone'] ?? 'Europe/London');
error_reporting(E_ALL);
ini_set('display_errors', !empty($config['app']['debug']) ? '1' : '0');
ini_set('log_errors', '1');

if (PHP_SAPI !== 'cli') {
    try {
        $ipAllowed = hub_ip_access()->allowsRequest((string) ($_SERVER['REMOTE_ADDR'] ?? ''), hub_path());
    } catch (RuntimeException $error) {
        error_log('ERC Hub IP access check failed: ' . $error->getMessage());
        $ipAllowed = null;
    }
    if ($ipAllowed !== true) {
        http_response_code($ipAllowed === false ? 403 : 503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit($ipAllowed === false ? 'This IP address cannot access ERC Hub.' : 'ERC Hub is temporarily unavailable.');
    }
}

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? null) === '443');
$sessionLifetime = max(43200, (int) ($config['session']['lifetime_seconds'] ?? 43200));
$sessionSavePath = trim((string) ($config['session']['save_path'] ?? ''));
ini_set('session.gc_maxlifetime', (string) $sessionLifetime);
ini_set('session.gc_probability', '1');
ini_set('session.gc_divisor', '100');
if ($sessionSavePath !== '') {
    if (!is_dir($sessionSavePath) && !@mkdir($sessionSavePath, 0700, true) && !is_dir($sessionSavePath)) {
        http_response_code(503);
        exit('ERC Hub cannot initialise its session store.');
    }
    if (!is_writable($sessionSavePath)) {
        http_response_code(503);
        exit('ERC Hub cannot access its session store.');
    }
    session_save_path($sessionSavePath);
}
session_name($config['session']['name'] ?? 'erc_hub_session');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => ($config['app']['base_path'] ?? '') ?: '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
$sameOriginLinkPreviewFrame = (string) ($_GET['link_preview'] ?? '') === '1'
    && strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'GET';
header('X-Frame-Options: ' . ($sameOriginLinkPreviewFrame ? 'SAMEORIGIN' : 'DENY'));
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), window-management=(self)');
$previewPagePath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '');
$browserLinkPreviews = (bool) preg_match('#/(?:messages|tools/notice-board|admin/playground/notice-board-lab)/?$#', $previewPagePath);
$previewImageSources = $browserLinkPreviews ? "'self' data: blob: https:" : "'self' data: blob:";
$previewMediaSources = $browserLinkPreviews ? "'self' blob: https:" : "'self' blob:";
$previewConnectSources = $browserLinkPreviews ? "'self' https:" : "'self'";
// Monthly heatmaps resolve school postcodes in the browser, not on the server.
if (hub_path() === '/tools/reports/summary') {
    $previewConnectSources .= ' https://api.postcodes.io';
}
$previewFrameSources = $browserLinkPreviews ? "'self' https:" : "'self'";
if (hub_path() === '/training/sops') {
    $previewFrameSources .= ' https://docs.google.com';
}
$previewFrameAncestors = $sameOriginLinkPreviewFrame ? "'self'" : "'none'";
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src {$previewImageSources}; media-src {$previewMediaSources}; connect-src {$previewConnectSources}; frame-src {$previewFrameSources}; font-src 'self'; frame-ancestors {$previewFrameAncestors}; base-uri 'self'; form-action 'self'");
if ($secure) {
    header('Strict-Transport-Security: max-age=31536000');
}
header('Cache-Control: no-store, private');

function hub_config(?string $path = null, mixed $fallback = null): mixed
{
    $value = $GLOBALS['erc_hub_config'];
    if ($path === null) {
        return $value;
    }
    foreach (explode('.', $path) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $fallback;
        }
        $value = $value[$part];
    }
    return $value;
}

function hub_ip_access(): IpAccessPolicy
{
    static $policy;
    return $policy ??= IpAccessPolicy::forSite(ERC_HUB_ROOT);
}

function hub_db(): PDO
{
    static $database;
    if (!$database instanceof Database) {
        $database = new Database(hub_config('database'));
    }
    return $database->pdo();
}

function hub_auth(): Auth
{
    static $auth;
    if (!$auth instanceof Auth) {
        $auth = new Auth(hub_db(), hub_permissions(), hub_portal_settings()->sessionIdleMinutes() * 60, hub_account_presence());
    }
    return $auth;
}

function hub_account_creator(): AccountCreatorRepository
{
    static $accountCreator;
    if (!$accountCreator instanceof AccountCreatorRepository) {
        $accountCreator = new AccountCreatorRepository(hub_db());
    }
    return $accountCreator;
}

function hub_observer_access(): ObserverAccess
{
    static $access;
    if (!$access instanceof ObserverAccess) {
        $access = new ObserverAccess(hub_db());
    }
    return $access;
}

function hub_appraisals(): AppraisalRepository
{
    static $appraisals;
    if (!$appraisals instanceof AppraisalRepository) {
        $appraisals = new AppraisalRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London')
        );
    }
    return $appraisals;
}

function hub_brew_fund(): BrewFundRepository
{
    static $brewFund;
    if (!$brewFund instanceof BrewFundRepository) {
        $brewFund = new BrewFundRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London')
        );
    }
    return $brewFund;
}

function hub_call_log(): CallLogRepository
{
    static $callLog;
    if (!$callLog instanceof CallLogRepository) {
        $callLog = new CallLogRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London')
        );
    }
    return $callLog;
}

function hub_school_reports(): SchoolReportRepository
{
    static $reports;
    if (!$reports instanceof SchoolReportRepository) {
        $reports = new SchoolReportRepository(hub_db(), (string) hub_config('app.timezone', 'Europe/London'));
    }
    return $reports;
}

function hub_live_updates(): LiveUpdateRepository
{
    static $liveUpdates;
    if (!$liveUpdates instanceof LiveUpdateRepository) {
        $liveUpdates = new LiveUpdateRepository(hub_db());
    }
    return $liveUpdates;
}

function hub_account_presence(): AccountPresenceRepository
{
    static $presence;
    return $presence ??= new AccountPresenceRepository(hub_db());
}

function hub_permissions(): PermissionRepository
{
    static $permissions;
    if (!$permissions instanceof PermissionRepository) {
        $permissions = new PermissionRepository(hub_db());
    }
    return $permissions;
}

function hub_portal_settings(): PortalSettingsRepository
{
    static $settings;
    if (!$settings instanceof PortalSettingsRepository) {
        $settings = new PortalSettingsRepository(hub_db());
    }
    return $settings;
}

function hub_rota(): RotaRepository
{
    static $rota;
    if (!$rota instanceof RotaRepository) {
        $rotaSettings = hub_portal_settings()->rotaSettings();
        $rota = new RotaRepository(
            hub_db(),
            (string) hub_config('app.timezone', 'Europe/London'),
            $rotaSettings['rota_temporary_staff_enabled'] === '1',
            hub_hours_tracker(),
            hub_notifications(),
            ERCHub\RotaTextSizes::fromSettings($rotaSettings),
            $rotaSettings['rota_custom_text_scaling_enabled'] === '1',
            ERCHub\RotaTextSizes::normaliseFittedMinimum($rotaSettings['rota_custom_text_min_px']),
            hub_event_calendar(),
            hub_sick_leave(),
            hub_leave(),
            new ERCHub\RotaDaysOwedLinkRepository(hub_db(), $rotaSettings['rota_temporary_staff_enabled'] === '1')
        );
    }
    return $rota;
}

function hub_daily_tasks(): DailyTaskRepository
{
    static $tasks;
    return $tasks ??= new DailyTaskRepository(hub_db(), hub_rota(), (string) hub_config('app.timezone', 'Europe/London'));
}

function hub_colour_profiles(): ColourProfilePreferencesRepository
{
    static $colours;
    if (!$colours instanceof ColourProfilePreferencesRepository) {
        $colours = new ColourProfilePreferencesRepository(hub_db());
    }
    return $colours;
}

function hub_account_preferences(): AccountPreferencesRepository
{
    static $preferences;
    if (!$preferences instanceof AccountPreferencesRepository) {
        $preferences = new AccountPreferencesRepository(hub_db());
    }
    return $preferences;
}

function hub_site_editor(): SiteEditorRepository
{
    static $editor;
    if (!$editor instanceof SiteEditorRepository) {
        $editor = new SiteEditorRepository(hub_db());
    }
    return $editor;
}

function hub_notifications(): NotificationRepository
{
    static $notifications;
    if (!$notifications instanceof NotificationRepository) {
        $notifications = new NotificationRepository(hub_db(), hub_live_updates());
    }
    return $notifications;
}

function hub_custom_notifications(): CustomNotificationRepository
{
    static $customNotifications;
    if (!$customNotifications instanceof CustomNotificationRepository) {
        $customNotifications = new CustomNotificationRepository(
            hub_db(),
            hub_notifications(),
            new DateTimeZone((string) hub_config('app.timezone', 'Europe/London'))
        );
    }
    return $customNotifications;
}

function hub_messages(): MessageRepository
{
    static $messages;
    if (!$messages instanceof MessageRepository) {
        $messageConfig = hub_config('messages', []);
        $messageConfig = is_array($messageConfig) ? $messageConfig : [];
        $messageSettings = hub_portal_settings()->privateMessageSettings();
        $messageConfig['allow_delete'] = (string) ($messageSettings['message_allow_delete'] ?? '1') === '1';
        $messageConfig['allow_edit'] = (string) ($messageSettings['message_allow_edit'] ?? '1') === '1';
        $messageConfig['groups_on_approval'] = (string) ($messageSettings['message_groups_on_approval'] ?? '0') === '1';
        $messageConfig['image_uploads_enabled'] = (string) ($messageSettings['message_image_uploads_enabled'] ?? '1') === '1';
        $messageConfig['image_max_bytes'] = (int) round(
            (float) ($messageSettings['message_image_max_mb'] ?? 5) * 1024 * 1024
        );
        $messageConfig['image_lifetime_seconds'] = (int) ($messageSettings['message_image_expiry_hours'] ?? 48) * 60 * 60;
        $messageConfig['link_previews_enabled'] = (string) ($messageSettings['message_link_previews'] ?? '1') === '1';
        $messages = new MessageRepository(
            hub_db(),
            hub_notifications(),
            $messageConfig,
            hub_account_presence()
        );
    }
    return $messages;
}

function hub_notices(): NoticeBoardRepository
{
    static $notices;
    if (!$notices instanceof NoticeBoardRepository) {
        $notices = new NoticeBoardRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London'),
            (string) hub_config('notices.attachment_path', ''),
            hub_portal_settings()->noticeBoardSettings()
        );
    }
    return $notices;
}

function hub_link_previews(): LinkPreviewRepository
{
    static $previews;
    if (!$previews instanceof LinkPreviewRepository) {
        $previews = new LinkPreviewRepository(hub_db());
    }
    return $previews;
}

function hub_it_faults(): ITFaultRepository
{
    static $faults;
    if (!$faults instanceof ITFaultRepository) {
        $faults = new ITFaultRepository(hub_db(), hub_notifications());
    }
    return $faults;
}

function hub_leave(): LeaveRepository
{
    static $leave;
    if (!$leave instanceof LeaveRepository) {
        $leave = new LeaveRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London'),
            hub_hours_tracker(),
            hub_sick_leave(),
            hub_employee_shifts(),
            hub_live_updates(),
            new ERCHub\RotaDaysOwedLinkRepository(hub_db())
        );
    }
    return $leave;
}

function hub_employee_shifts(): EmployeeShiftRepository
{
    static $shifts;
    return $shifts ??= new EmployeeShiftRepository(hub_db());
}

function hub_sick_leave(): SickLeaveRepository
{
    static $sickLeave;
    return $sickLeave ??= new SickLeaveRepository(hub_db(), (string) hub_config('app.timezone', 'Europe/London'), hub_live_updates());
}

function hub_rota_stats(): ERCHub\RotaStatsRepository
{
    static $stats;
    return $stats ??= new ERCHub\RotaStatsRepository(
        hub_db(), hub_sick_leave(), (string) hub_config('app.timezone', 'Europe/London')
    );
}

function hub_hours_tracker(): HoursTrackerRepository
{
    static $tracker;
    if (!$tracker instanceof HoursTrackerRepository) {
        $tracker = new HoursTrackerRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London'),
            liveUpdates: hub_live_updates(),
            settings: hub_portal_settings(),
            employeeShifts: hub_employee_shifts()
        );
    }
    return $tracker;
}

function hub_tests(): TestCentreRepository
{
    static $tests;
    if (!$tests instanceof TestCentreRepository) {
        $tests = new TestCentreRepository(
            hub_db(),
            hub_notifications(),
            (string) hub_config('app.timezone', 'Europe/London')
        );
    }
    return $tests;
}

function hub_reading_list_data(array $data): array
{
    $data['colour_profile'] = hub_colour_profiles()->siteProfile('reading-list');
    return $data;
}

function hub_training(): TrainingRepository
{
    static $training;
    if (!$training instanceof TrainingRepository) {
        $training = new TrainingRepository(
            hub_db(),
            hub_notifications(),
            new DateTimeZone((string) hub_config('app.timezone', 'Europe/London')),
            ERC_HUB_ROOT . '/database/imports/training-reading-list-2026.json'
        );
    }
    return $training;
}

function hub_sops(): SopRepository
{
    static $sops;
    return $sops ??= new SopRepository(hub_db());
}

function hub_search(): HubSearchRepository
{
    static $search;
    return $search ??= new HubSearchRepository(hub_db(), (string) hub_config('app.timezone', 'Europe/London'));
}

function hub_countries(): CountryRepository
{
    static $countries;
    if (!$countries instanceof CountryRepository) {
        $countries = new CountryRepository(hub_db(), ERC_HUB_ROOT . '/database/imports/country-profiles-2026.json');
    }
    return $countries;
}

function hub_sentryp_tracker(): SenTrypTrackerRepository
{
    static $tracker;
    if (!$tracker instanceof SenTrypTrackerRepository) {
        $tracker = new SenTrypTrackerRepository(hub_db(), ERC_HUB_ROOT . '/database/imports/sentryp-tracker-2026.json', (string) hub_config('app.timezone'));
    }
    return $tracker;
}

function hub_sentryp_trip_data(): SenTrypTripDataRepository
{
    static $directory;
    return $directory ??= new SenTrypTripDataRepository(hub_db(), ERC_HUB_ROOT . '/database/imports/sentryp-trip-data-lmt-2026.json');
}

function hub_event_calendar(): EventCalendarRepository
{
    static $calendar;
    if (!$calendar instanceof EventCalendarRepository) {
        $settings = hub_portal_settings()->eventCalendarSettings();
        $calendar = new EventCalendarRepository(
            hub_db(),
            (string) hub_config('app.timezone', 'Europe/London'),
            hub_notifications(),
            showRotaBadgesWithoutAccess: $settings['event_calendar_show_rota_badges_without_access'] === '1',
            // Keep the stored value from when the switch was limited to managers.
            allowWriterRotaLinks: $settings['event_calendar_allow_manager_rota_links'] === '1',
            allowStrippedCalendarAccess: $settings['event_calendar_allow_stripped_access'] === '1',
        );
    }
    return $calendar;
}

function hub_development_tracker(): DevelopmentTrackerRepository
{
    static $tracker;
    return $tracker ??= new DevelopmentTrackerRepository(hub_db(), hub_notifications());
}

function hub_personal_files(): PersonalFileRepository
{
    static $files;
    return $files ??= new PersonalFileRepository(hub_db(), (string) hub_config('personal_files.storage_path', ERC_HUB_ROOT . '/storage/personal-files'));
}

function hub_dossier(): DossierRepository
{
    static $dossier;
    return $dossier ??= new DossierRepository(hub_db());
}

function hub_schematics(): SchematicRepository
{
    static $schematics;
    return $schematics ??= new SchematicRepository(hub_db(), hub_config('schematics.dxf_python'));
}

function hub_templates(): TemplateRepository
{
    static $templates;
    if (!$templates instanceof TemplateRepository) {
        $templates = new TemplateRepository(hub_db());
    }
    return $templates;
}

function hub_threat_levels(): ThreatLevelRepository
{
    static $threatLevels;
    if (!$threatLevels instanceof ThreatLevelRepository) {
        $threatLevels = new ThreatLevelRepository(
            hub_db(),
            (string) hub_config('app.timezone', 'Europe/London'),
            new Mi5ThreatLevelSource()
        );
    }
    return $threatLevels;
}

function hub_users(): UserRepository
{
    static $users;
    if (!$users instanceof UserRepository) {
        $users = new UserRepository(hub_db());
    }
    return $users;
}

function hub_admin_data(array $user, ?int $year = null, string $leaveAccounts = 'active'): array
{
    $year ??= (int) date('Y');
    $canUseLeaveAdmin = !empty($user['can_review_leave']) || !empty($user['can_manage_leave_balances']);
    $leaveData = $canUseLeaveAdmin
        ? hub_leave()->adminOverview($year, $leaveAccounts)
        : ['year' => $year, 'balances' => [], 'requests' => []];
    if (empty($user['can_review_leave'])) {
        $leaveData['requests'] = [];
    }
    if (empty($user['can_manage_leave_balances'])) {
        $leaveData['balances'] = [];
    }
    return [
        'tests' => !empty($user['can_manage_tests'])
            ? hub_tests()->adminOverview()
            : ['tests' => [], 'questions' => [], 'assignments' => [], 'users' => []],
        'leave' => $leaveData,
        'people' => !empty($user['can_manage_initials']) ? hub_users()->all() : [],
        'permissions' => !empty($user['can_manage_permissions']) ? hub_permissions()->adminOverview() : null,
        'employee_shifts' => !empty($user['can_manage_employee_shifts']) ? hub_employee_shifts()->overview($user) : null,
    ];
}

function hub_initials(array|string $person, ?string $fallbackUsername = null): string
{
    if (is_array($person)) {
        $custom = trim((string) ($person['initials'] ?? ''));
        if ($custom !== '') {
            return mb_strtoupper(mb_substr($custom, 0, 6));
        }
        $name = trim((string) (($person['display_name'] ?? '') ?: ($person['username'] ?? $fallbackUsername ?? '')));
    } else {
        $name = trim($person !== '' ? $person : (string) $fallbackUsername);
    }
    if ($name === '') {
        return '—';
    }
    $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (count($parts) > 1) {
        return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[count($parts) - 1], 0, 1));
    }
    return mb_strtoupper(mb_substr($name, 0, 2));
}

function hub_avatar_palette(): array
{
    return ['#F5DFCF', '#D9F0EA', '#DCEAFA', '#E8E1F8', '#F8DFE5', '#E1EDF7', '#F6E8BB', '#D9ECE8'];
}

function hub_avatar_colour(array|string $person, ?string $fallbackUsername = null): string
{
    if (is_array($person)) {
        foreach (['avatar_colour', 'author_avatar_colour', 'sender_avatar_colour', 'other_avatar_colour', 'subject_avatar_colour'] as $field) {
            $custom = strtoupper(trim((string) ($person[$field] ?? '')));
            if (preg_match('/^#[0-9A-F]{6}$/', $custom)) {
                return $custom;
            }
        }
        $numericId = 0;
        foreach (['user_id', 'author_user_id', 'sender_user_id', 'other_user_id', 'subject_user_id', 'id'] as $field) {
            if ((int) ($person[$field] ?? 0) > 0) {
                $numericId = (int) $person[$field];
                break;
            }
        }
        $identity = $numericId > 0
            ? 'user:' . $numericId
            : mb_strtolower(trim((string) (($person['username'] ?? '') ?: ($person['display_name'] ?? $fallbackUsername ?? ''))));
    } else {
        $identity = mb_strtolower(trim($person !== '' ? $person : (string) $fallbackUsername));
    }

    $palette = hub_avatar_palette();
    $bytes = unpack('C*', $identity !== '' ? $identity : 'erc-user') ?: [];
    $hash = 2166136261;
    foreach ($bytes as $byte) {
        $hash ^= $byte;
        $hash = ($hash * 16777619) & 0xFFFFFFFF;
    }
    return $palette[$hash % count($palette)];
}

function hub_avatar_text_colour(string $background): string
{
    $hex = ltrim($background, '#');
    if (!preg_match('/^[0-9A-Fa-f]{6}$/', $hex)) {
        return '#17354A';
    }
    $red = hexdec(substr($hex, 0, 2));
    $green = hexdec(substr($hex, 2, 2));
    $blue = hexdec(substr($hex, 4, 2));
    $luminance = (($red * 299) + ($green * 587) + ($blue * 114)) / 255000;
    return $luminance > 0.58 ? '#17354A' : '#FFFFFF';
}

function hub_avatar_style(array|string $person, ?string $fallbackUsername = null): string
{
    $background = hub_avatar_colour($person, $fallbackUsername);
    return '--avatar-colour:' . $background . ';--avatar-text:' . hub_avatar_text_colour($background);
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function hub_url(string $path = '/'): string
{
    $base = rtrim((string) hub_config('app.base_path', ''), '/');
    return $base . '/' . ltrim($path, '/');
}

function hub_asset_url(string $asset): string
{
    $asset = ltrim($asset, '/');
    $file = ERC_HUB_ROOT . '/public/assets/' . $asset;
    $version = is_file($file)
        ? implode('-', [(string) filemtime($file), (string) filesize($file)])
        : '1';

    return hub_url('/assets/' . $asset) . '?v=' . rawurlencode($version);
}

function hub_path(): string
{
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $base = rtrim((string) hub_config('app.base_path', ''), '/');
    if ($base !== '' && str_starts_with($path, $base)) {
        $path = substr($path, strlen($base)) ?: '/';
    }
    return '/' . ltrim(rawurldecode($path), '/');
}

function hub_redirect(string $path, int $status = 302): never
{
    header('Location: ' . hub_url($path), true, $status);
    exit;
}

function hub_render(string $view, array $data = [], int $status = 200): never
{
    http_response_code($status);
    $viewFile = ERC_HUB_ROOT . '/views/' . $view . '.php';
    if (!is_file($viewFile)) {
        throw new RuntimeException('View not found: ' . $view);
    }
    extract($data, EXTR_SKIP);
    ob_start();
    require $viewFile;
    $content = (string) ob_get_clean();
    if ($view === 'login') {
        require ERC_HUB_ROOT . '/views/login-layout.php';
    } elseif (($data['user']['position'] ?? '') === 'Observer') {
        require ERC_HUB_ROOT . '/views/observer-layout.php';
    } else {
        require ERC_HUB_ROOT . '/views/layout.php';
    }
    exit;
}

function hub_json(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function hub_pdf_response(string $pdf, string $filename): never
{
    $filename = preg_replace('/[^A-Za-z0-9._-]+/', '-', trim($filename)) ?: 'erc-hub-report.pdf';
    if (!str_ends_with(strtolower($filename), '.pdf')) {
        $filename .= '.pdf';
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($pdf));
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
}

function hub_json_input(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $payload = json_decode($raw, true);
    if (!is_array($payload)) {
        throw new InvalidArgumentException('The request body is not valid JSON.');
    }
    return $payload;
}

function hub_notice_submission(): array
{
    if (!str_starts_with(strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? '')), 'multipart/form-data')) {
        return hub_json_input();
    }
    $payload = json_decode((string) ($_POST['notice_payload'] ?? ''), true);
    if (!is_array($payload)) {
        throw new InvalidArgumentException('The notice details could not be read. Please try again.');
    }
    return $payload;
}

/** Stream an authenticated attachment without exposing its private storage path. */
function hub_stream_attachment(array $attachment, bool $head = false): never
{
    $path = (string) ($attachment['path'] ?? '');
    $size = $path !== '' && is_file($path) ? filesize($path) : false;
    if ($size === false) throw new InvalidArgumentException('That attachment is no longer available.');
    $mime = (string) ($attachment['mime_type'] ?? 'application/octet-stream');
    $inline = in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp',
        'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav',
        'video/mp4', 'video/webm', 'video/ogg'], true);
    $originalName = (string) ($attachment['original_name'] ?? 'attachment');
    $fallbackName = (string) preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
    if ($fallbackName === '') $fallbackName = 'attachment';
    $start = 0;
    $end = max(0, $size - 1);
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($range !== '') {
        if (!preg_match('/\Abytes=(\d+)-(\d*)\z/', $range, $part)
            || (int) $part[1] >= $size
            || ($part[2] !== '' && (int) $part[2] < (int) $part[1])) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $start = (int) $part[1];
        if ($part[2] !== '') $end = min($end, (int) $part[2]);
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Type: ' . ($inline ? $mime : 'application/octet-stream'));
    header('Content-Length: ' . ($end - $start + 1));
    header('Accept-Ranges: bytes');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment')
        . '; filename="' . $fallbackName . '"; filename*=UTF-8\'\'' . rawurlencode($originalName));
    header('Cache-Control: private, no-store, max-age=0');
    header('X-Content-Type-Options: nosniff');
    header('Content-Security-Policy: sandbox');
    if (!$head) {
        $stream = fopen($path, 'rb');
        if ($stream === false) throw new InvalidArgumentException('That attachment is no longer available.');
        fseek($stream, $start);
        $remaining = $end - $start + 1;
        while ($remaining > 0 && !feof($stream)) {
            $chunk = fread($stream, min(65536, $remaining));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($stream);
    }
    exit;
}

function hub_require_csrf(?string $refreshPath = null): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_POST['_csrf'] ?? null;
    if (!hub_auth()->validCsrf(is_string($token) ? $token : null)) {
        if ($refreshPath !== null) {
            $username = trim((string) ($_POST['username'] ?? ''));
            $_SESSION = [];
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            if ($username !== '') {
                $_SESSION['login_retry_username'] = mb_substr($username, 0, 128);
            }
            hub_redirect($refreshPath . '?session=refreshed', 303);
        }
        if (str_starts_with(hub_path(), '/api/')) {
            hub_json(['ok' => false, 'error' => 'Your page session expired. Refresh and try again.'], 419);
        }
        http_response_code(419);
        exit('Your page session expired. Please go back and refresh.');
    }
}

function hub_flash(string $type, string $message): void
{
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function hub_take_flash(): ?array
{
    $flash = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return is_array($flash) ? $flash : null;
}
