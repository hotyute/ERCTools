<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/PermissionRepository.php';
require_once __DIR__ . '/HubIcon.php';

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class SiteEditorRepository
{
    private const NAVIGATION_KEY = 'primary_navigation_v1';
    private const CUSTOM_NAVIGATION_KEY = 'custom_navigation_items_v1';
    private const HIDDEN_NAVIGATION_KEY = 'hidden_navigation_items_v1';
    private const DISABLED_NAVIGATION_KEY = 'disabled_navigation_items_v1';
    private const NAVIGATION_SIZE_KEY = 'navigation_item_sizes_v1';
    private const NAVIGATION_COLOUR_KEY = 'navigation_item_colours_v1';
    private const TEXT_SIZE_KEY = 'generated_text_sizes_v1';
    private const TEXT_BOLD_KEY = 'text_bold_styles_v1';
    private const NAVIGATION_SIZE_STEPS = [80, 90, 100, 110, 120, 130, 140];
    private const TEXT_SIZE_STEPS = [80, 90, 100, 110, 125, 140, 160, 180, 200];
    private const NAVIGATION_DEFAULTS = [
        'main' => ['overview', 'rota', 'resources', 'training-menu', 'tools', 'sentryp', 'logs'],
        'resources' => ['leave', 'hours-tracker', 'appraisals', 'daily-tasks'],
        'training-menu' => ['test-centre', 'training', 'sops'],
        'tools' => ['tools-workplace', 'messages', 'notice-board', 'event-calendar', 'development-tracker', 'school-reports', 'countries', 'wording-templates', 'dossier', 'schematic-viewer', 'brew-fund', 'tools-people', 'team'],
        'sentryp' => ['sentryp-tracker', 'sentryp-trip-data'],
        'logs' => ['logs-ag-workplace', 'threat-level-log', 'call-log', 'it-faults'],
        'admin' => [
            'admin-accounts-heading', 'admin-account-creator', 'admin-reminders', 'admin-p-files',
            'admin-people', 'admin-powers', 'admin-shifts',
            'admin-site-heading', 'admin-site-settings', 'admin-site-admin',
            'admin-tests-heading', 'admin-tests', 'admin-questions', 'admin-assignments',
            'admin-training-heading', 'admin-training',
            'admin-leave-heading', 'admin-leave-review', 'admin-balances',
            'admin-logs-heading', 'admin-call-settings',
            'admin-playground-heading', 'admin-notice-board-lab',
        ],
    ];
    private const ADMIN_NAVIGATION_HEADINGS = [
        'admin-accounts-heading' => ['label' => 'Accounts', 'label_key' => 'nav.heading.accounts'],
        'admin-site-heading' => ['label' => 'Site', 'label_key' => 'nav.heading.site'],
        'admin-tests-heading' => ['label' => 'Tests', 'label_key' => 'nav.heading.tests'],
        'admin-training-heading' => ['label' => 'Training', 'label_key' => 'nav.heading.training'],
        'admin-leave-heading' => ['label' => 'Leave', 'label_key' => 'nav.heading.leave'],
        'admin-logs-heading' => ['label' => 'Logs', 'label_key' => 'nav.heading.admin_logs'],
        'admin-playground-heading' => ['label' => 'Playground', 'label_key' => 'nav.heading.playground'],
    ];
    private const CORE_NAVIGATION_LINKS = [
        'rota', 'test-centre', 'training', 'sops', 'leave', 'hours-tracker', 'appraisals', 'messages', 'threat-level-log', 'call-log', 'notice-board', 'event-calendar', 'development-tracker', 'school-reports', 'countries', 'sentryp-tracker', 'sentryp-trip-data', 'wording-templates', 'dossier', 'schematic-viewer', 'it-faults', 'brew-fund', 'team',
        'admin-account-creator', 'admin-reminders', 'admin-p-files', 'admin-people', 'admin-powers', 'admin-shifts',
        'admin-tests', 'admin-questions', 'admin-assignments', 'admin-training', 'admin-leave-review', 'admin-call-settings',
        'admin-balances', 'admin-notice-board-lab', 'admin-site-settings', 'admin-site-admin', 'daily-tasks',
    ];
    private const TOGGLEABLE_NAVIGATION_HEADINGS = [
        'tools-workplace', 'tools-people', 'logs-ag-workplace',
        'admin-accounts-heading', 'admin-site-heading', 'admin-tests-heading',
        'admin-training-heading', 'admin-leave-heading', 'admin-logs-heading', 'admin-playground-heading',
    ];
    private const DELETABLE_CORE_NAVIGATION = [
        ...self::CORE_NAVIGATION_LINKS,
        ...self::TOGGLEABLE_NAVIGATION_HEADINGS,
    ];
    private const CUSTOM_NAVIGATION_LISTS = ['main', 'resources', 'training-menu', 'tools', 'sentryp', 'logs', 'admin'];
    private const NAVIGATION_MODULES = [
        'rota' => [
            'label' => 'Rota', 'label_key' => 'nav.rota', 'url' => '/rota',
            'description' => 'Plan shifts, leave, training, cover and daily notes in an interactive month view.',
            'description_key' => 'tools.rota.description', 'action' => 'Open rota',
        ],
        'test-centre' => [
            'label' => 'Test Centre', 'label_key' => 'nav.test_centre', 'url' => '/tests',
            'description' => 'Take assigned tests, review attempts and keep track of results.',
            'description_key' => 'tools.tests.description', 'action' => 'Open centre',
        ],
        'training' => [
            'label' => 'Reading List', 'label_key' => 'nav.training', 'url' => '/resources/training',
            'description' => 'Your assigned reading, completion dates and upcoming rereads in one place.',
            'description_key' => 'resources.training.description', 'action' => 'Open reading list',
        ],
        'sops' => [
            'label' => 'SOPs', 'label_key' => 'nav.sops', 'url' => '/training/sops',
            'description' => 'Browse and preview the team’s standard operating procedures.',
            'description_key' => 'training_menu.sops.description', 'action' => 'Open SOP Library',
        ],
        'leave' => [
            'label' => 'Leave', 'label_key' => 'nav.leave', 'url' => '/leave',
            'description' => 'Check your entitlement, submit flexible dates and follow each decision.',
            'description_key' => 'tools.leave.description', 'action' => 'Open leave',
        ],
        'hours-tracker' => [
            'label' => 'Hours Tracker', 'label_key' => 'nav.hours_tracker', 'url' => '/leave?hours=1',
            'description' => 'Track hours covered between colleagues and hours owed by the company.',
            'description_key' => 'resources.hours_tracker.description', 'action' => 'Open hours tracker',
        ],
        'appraisals' => [
            'label' => 'Appraisals', 'label_key' => 'nav.appraisals', 'url' => '/resources/appraisals',
            'description' => 'Review graded appraisals, objectives, employee responses and your complete appraisal history.',
            'description_key' => 'resources.appraisals.description', 'action' => 'Open appraisals',
        ],
        'daily-tasks' => [
            'label' => 'Daily Tasks', 'label_key' => 'nav.daily_tasks', 'url' => '/resources/daily-tasks',
            'description' => 'Open your Rota shift checklist and check off completed tasks.',
            'description_key' => 'resources.daily_tasks.description', 'action' => 'Open Daily Tasks',
        ],
        'messages' => [
            'label' => 'Messages', 'label_key' => 'nav.messages', 'url' => '/messages',
            'description' => 'Open private messages and shared group conversations with ERC Hub colleagues.',
            'description_key' => 'tools.messaging.description', 'action' => 'Open inbox',
        ],
        'call-log' => [
            'label' => 'Call Log', 'label_key' => 'nav.call_log', 'url' => '/tools/call-log',
            'description' => 'Record incoming calls, assign follow-ups and keep every action in one shared timeline.',
            'description_key' => 'tools.call_log.description', 'action' => 'Open call log',
        ],
        'threat-level-log' => [
            'label' => 'Threat Level Log', 'label_key' => 'nav.threat_level_log', 'url' => '/logs/threat-levels',
            'description' => 'Complete day and night threat-level checks with one-click no-change confirmations and a clear monthly record.',
            'description_key' => 'logs.threat_levels.description', 'action' => 'Open log',
        ],
        'notice-board' => [
            'label' => 'Notice Board', 'label_key' => 'nav.notice_board', 'url' => '/tools/notice-board',
            'description' => 'Publish, pin and track workplace announcements with priorities, expiry dates and read state.',
            'description_key' => 'tools.notices.description', 'action' => 'Open board',
        ],
        'event-calendar' => [
            'label' => 'Event Calendar', 'label_key' => 'nav.event_calendar', 'url' => '/tools/event-calendar',
            'description' => 'Plan shared events, meetings and training, with repeat schedules and linked Rota Day Settings.',
            'description_key' => 'tools.event_calendar.description', 'action' => 'Open calendar',
        ],
        'development-tracker' => [
            'label' => 'Development Tracker', 'label_key' => 'nav.development_tracker', 'url' => '/tools/development-tracker',
            'description' => 'Raise bugs, tweaks, fixes and new features across ERC products, and track the work through to completion.',
            'description_key' => 'tools.development_tracker.description', 'action' => 'Open Tracker',
        ],
        'school-reports' => [
            'label' => 'Reports', 'label_key' => 'nav.school_reports', 'url' => '/tools/reports',
            'description' => 'Browse UK and Non-UK school lockdown incidents and monthly reporting.',
            'description_key' => 'tools.school_reports.description', 'action' => 'Open reports',
        ],
        'sentryp-tracker' => [
            'label' => 'Tracker', 'label_key' => 'nav.sentryp_tracker', 'url' => '/tools/sentryp/tracker',
            'description' => 'Track SenTryp trip dates, destinations, team contacts and completion in one shared register.',
            'description_key' => 'tools.sentryp_tracker.description', 'action' => 'Open tracker',
        ],
        'sentryp-trip-data' => [
            'label' => 'Trip Data', 'label_key' => 'nav.sentryp_trip_data', 'url' => '/tools/sentryp/trip-data',
            'description' => 'Find and maintain hotels, agents, travel contacts, coaches, experts and venues.',
            'description_key' => 'tools.sentryp_trip_data.description', 'action' => 'Open Trip Data',
        ],
        'countries' => [
            'label' => 'Countries', 'label_key' => 'nav.countries', 'url' => '/tools/countries',
            'description' => 'Track assigned country profiles, update dates and manager sign-off in one compact register.',
            'description_key' => 'tools.countries.description', 'action' => 'Open countries',
        ],
        'wording-templates' => [
            'label' => 'Templates', 'label_key' => 'nav.wording_templates', 'url' => '/tools/templates',
            'description' => 'Keep reusable workplace wording in shared cards, fill placeholders and copy a finished version in seconds.',
            'description_key' => 'tools.wording_templates.description', 'action' => 'Open templates',
        ],
        'dossier' => [
            'label' => 'Dossier', 'label_key' => 'nav.dossier', 'url' => '/tools/dossier',
            'description' => 'Look up shared abbreviations and essential reference notes.',
            'description_key' => 'tools.dossier.description', 'action' => 'Open Dossier',
        ],
        'schematic-viewer' => [
            'label' => 'Schematic Viewer', 'label_key' => 'nav.schematic_viewer', 'url' => '/tools/schematics',
            'description' => 'Find and view drawings by school or site.',
            'description_key' => 'tools.schematic_viewer.description', 'action' => 'Open viewer',
        ],
        'it-faults' => [
            'label' => 'IT Log', 'label_key' => 'nav.it_faults', 'url' => '/tools/it-faults',
            'description' => 'Log issues and suggestions, assign owners and retain every update, comment and resolution.',
            'description_key' => 'tools.it.description', 'action' => 'Open IT Log',
        ],
        'brew-fund' => [
            'label' => 'Brew Fund', 'label_key' => 'nav.brew_fund', 'url' => '/tools/brew-fund',
            'description' => 'Track contributions, receipt purchases, tin spending and physical cash checks in one reconciled ledger.',
            'description_key' => 'tools.brew_fund.description', 'action' => 'Open fund',
        ],
        'team' => [
            'label' => 'Team', 'label_key' => 'nav.team', 'url' => '/team',
            'description' => 'Browse active ERC accounts, roles and workplace contact details.',
            'description_key' => 'tools.team.description', 'action' => 'Open directory',
        ],
        'admin-account-creator' => [
            'label' => 'Account Creator', 'label_key' => 'nav.admin.account_creator', 'url' => '/admin/account-creator',
            'description' => 'Create and update shared ERC Tools accounts.',
            'description_key' => 'navigation.module.admin-account-creator.description', 'action' => 'Open creator',
        ],
        'admin-p-files' => ['label'=>'P-Files','label_key'=>'nav.admin.p_files','url'=>'/admin/p-files','description'=>'Employee dossiers, service records, private documents and file reviews.','description_key'=>'navigation.module.admin-p-files.description','action'=>'Open Personal Files'],
        'admin-reminders' => [
            'label' => 'Reminders', 'label_key' => 'nav.admin.reminders', 'url' => '/admin/reminders',
            'description' => 'Schedule notifications for selected colleagues.',
            'description_key' => 'navigation.module.admin-reminders.description', 'action' => 'Open reminders',
        ],
        'admin-people' => [
            'label' => 'Initials & Colours', 'label_key' => 'nav.admin.people', 'url' => '/admin?tab=people', 'tab' => 'people',
            'description' => 'Set account initials and colours.',
            'description_key' => 'navigation.module.admin-people.description', 'action' => 'Open section',
        ],
        'admin-powers' => [
            'label' => 'Powers', 'label_key' => 'nav.admin.powers', 'url' => '/admin?tab=powers', 'tab' => 'powers',
            'description' => 'Manage access for ranks and individual accounts.',
            'description_key' => 'navigation.module.admin-powers.description', 'action' => 'Open section',
        ],
        'admin-shifts' => [
            'label' => 'Shifts', 'label_key' => 'nav.admin.shifts', 'url' => '/admin?tab=shifts', 'tab' => 'shifts',
            'description' => 'Set employee shift types and default working hours.',
            'description_key' => 'navigation.module.admin-shifts.description', 'action' => 'Open section',
        ],
        'admin-training' => [
            'label' => 'Reading List', 'label_key' => 'nav.admin.training', 'url' => '/admin/training',
            'description' => 'Manage reading materials, staff assignments, due dates and completion history.',
            'description_key' => 'navigation.module.admin-training.description', 'action' => 'Manage reading list',
        ],
        'admin-site-settings' => [
            'label' => 'Site Settings', 'label_key' => 'nav.admin.site_settings', 'url' => '/admin/site-settings',
            'description' => 'Configure workspace identity, status wording and the complete sidebar navigation.',
            'description_key' => 'navigation.module.admin-site-settings.description', 'action' => 'Open settings',
        ],
        'admin-site-admin' => [
            'label' => 'Site Admin', 'label_key' => 'nav.admin.site_admin', 'url' => '/admin/site-admin',
            'description' => 'Set site-wide colour profiles and IP access.',
            'description_key' => 'navigation.module.admin-site-admin.description', 'action' => 'Open Site Admin',
        ],
        'admin-tests' => [
            'label' => 'Tests', 'label_key' => 'nav.admin.tests', 'url' => '/admin?tab=tests', 'tab' => 'tests',
            'description' => 'Create tests, set timings and manage the assessment catalogue.',
            'description_key' => 'navigation.module.admin-tests.description', 'action' => 'Open section',
        ],
        'admin-questions' => [
            'label' => 'Question Bank', 'label_key' => 'nav.admin.question_bank', 'url' => '/admin?tab=questions', 'tab' => 'questions',
            'description' => 'Organise, filter and edit reusable questions by category and test.',
            'description_key' => 'navigation.module.admin-questions.description', 'action' => 'Open section',
        ],
        'admin-assignments' => [
            'label' => 'Assignments', 'label_key' => 'nav.admin.assignments', 'url' => '/admin?tab=assignments', 'tab' => 'assignments',
            'description' => 'Assign tests, review attempts and inspect detailed results.',
            'description_key' => 'navigation.module.admin-assignments.description', 'action' => 'Open section',
        ],
        'admin-leave-review' => [
            'label' => 'Leave Review', 'label_key' => 'nav.admin.leave_review', 'url' => '/admin?tab=leave', 'tab' => 'leave',
            'description' => 'Review leave requests and approve or decline requested dates.',
            'description_key' => 'navigation.module.admin-leave-review.description', 'action' => 'Open section',
        ],
        'admin-balances' => [
            'label' => 'Balances', 'label_key' => 'nav.admin.balances', 'url' => '/admin?tab=balances', 'tab' => 'balances',
            'description' => 'Adjust leave entitlements and inspect every balance change.',
            'description_key' => 'navigation.module.admin-balances.description', 'action' => 'Open section',
        ],
        'admin-notice-board-lab' => [
            'label' => 'Notice Board Lab', 'label_key' => 'nav.admin.notice_board_lab', 'url' => '/admin/playground/notice-board-lab',
            'description' => 'Try sample announcements and sticky notices without posting to the live board.',
            'description_key' => 'navigation.module.admin-notice-board-lab.description', 'action' => 'Open lab',
        ],
        'admin-call-settings' => [
            'label' => 'Call Log Settings', 'label_key' => 'nav.admin.call_settings', 'url' => '/admin?tab=calls',
            'description' => 'Manage Call Log categories and priorities.',
            'description_key' => 'navigation.module.admin-call-settings.description', 'action' => 'Open settings',
        ],
    ];

    private ?array $contentCache = null;
    private ?array $navigationCache = null;
    private ?array $customNavigationCache = null;
    private ?array $hiddenNavigationCache = null;
    private ?array $disabledNavigationCache = null;
    private ?array $navigationSizeCache = null;
    private ?array $navigationColourCache = null;
    private ?array $textSizeCache = null;
    private ?array $textBoldCache = null;

    public function __construct(private readonly PDO $db)
    {
    }

    public function state(array $user): array
    {
        $hidden = $this->hiddenNavigation();
        foreach (self::NAVIGATION_MODULES as $id => $module) {
            if (!self::allowsNavigationModuleLink($user, $id, $module['url'])) $hidden[] = $id;
        }
        return [
            'can_edit' => ($user['position'] ?? '') === 'Administrator',
            'content' => $this->content(),
            'navigation' => $this->navigation(),
            'navigation_defaults' => self::NAVIGATION_DEFAULTS,
            'custom_navigation' => array_values(array_filter(
                $this->customNavigation(),
                static fn (array $item): bool => PermissionRepository::allowsRankLink($user, $item['url'])
            )),
            'hidden_navigation' => $hidden,
            'disabled_navigation' => $this->disabledNavigation(),
            'effective_disabled_navigation' => $this->effectiveDisabledNavigation(),
            'toggleable_navigation_ids' => array_merge(
                self::DELETABLE_CORE_NAVIGATION,
                array_column($this->customNavigation(), 'id')
            ),
            'deletable_navigation_ids' => array_merge(
                self::DELETABLE_CORE_NAVIGATION,
                array_column($this->customNavigation(), 'id')
            ),
            'navigation_sizes' => $this->navigationSizes(),
            'navigation_colours' => $this->navigationColours(),
            'text_sizes' => $this->textSizes(),
            'text_bold' => $this->textBold(),
        ];
    }

    public function content(): array
    {
        if ($this->contentCache !== null) {
            return $this->contentCache;
        }
        $records = $this->db->query(
            'SELECT content_key, content_value FROM hub_site_content_overrides ORDER BY content_key'
        )->fetchAll();
        $content = [];
        foreach ($records as $record) {
            $content[(string) $record['content_key']] = (string) $record['content_value'];
        }
        return $this->contentCache = $content;
    }

    public function navigation(): array
    {
        if ($this->navigationCache !== null) {
            return $this->navigationCache;
        }
        $statement = $this->db->prepare(
            'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? LIMIT 1'
        );
        $statement->execute([self::NAVIGATION_KEY]);
        $raw = $statement->fetchColumn();
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->navigationCache = $this->normaliseNavigation(
            is_array($decoded) ? $decoded : [],
            $this->customNavigation(),
            $this->hiddenNavigation()
        );
    }

    public function customNavigation(): array
    {
        if ($this->customNavigationCache !== null) {
            return $this->customNavigationCache;
        }
        $raw = $this->setting(self::CUSTOM_NAVIGATION_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->customNavigationCache = $this->normaliseCustomNavigation(
            is_array($decoded) ? $decoded : []
        );
    }

    public function hiddenNavigation(): array
    {
        if ($this->hiddenNavigationCache !== null) {
            return $this->hiddenNavigationCache;
        }
        $raw = $this->setting(self::HIDDEN_NAVIGATION_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $hidden = is_array($decoded) ? array_values(array_unique(array_map('strval', $decoded))) : [];
        return $this->hiddenNavigationCache = array_values(array_intersect(
            $hidden,
            self::DELETABLE_CORE_NAVIGATION
        ));
    }

    public function disabledNavigation(): array
    {
        if ($this->disabledNavigationCache !== null) {
            return $this->disabledNavigationCache;
        }
        $raw = $this->setting(self::DISABLED_NAVIGATION_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->disabledNavigationCache = $this->normaliseDisabledNavigation(
            is_array($decoded) ? $decoded : []
        );
    }

    public function effectiveDisabledNavigation(): array
    {
        $disabled = array_fill_keys($this->disabledNavigation(), true);
        $effective = $disabled;
        $customHeadings = [];
        $customBreaks = [];
        foreach ($this->customNavigation() as $item) {
            if (($item['kind'] ?? 'link') === 'heading') {
                $customHeadings[(string) $item['id']] = true;
            } elseif (($item['kind'] ?? 'link') === 'break' && !empty($item['ends_section'])) {
                $customBreaks[(string) $item['id']] = true;
            }
        }
        foreach ($this->navigation() as $ids) {
            $sectionDisabled = false;
            foreach ($ids as $id) {
                $id = (string) $id;
                if (in_array($id, self::TOGGLEABLE_NAVIGATION_HEADINGS, true) || isset($customHeadings[$id])) {
                    $sectionDisabled = isset($disabled[$id]);
                } elseif (isset($customBreaks[$id])) {
                    $sectionDisabled = false;
                } elseif ($sectionDisabled) {
                    $effective[$id] = true;
                }
            }
        }
        return array_keys($effective);
    }

    public function navigationSizes(): array
    {
        if ($this->navigationSizeCache !== null) {
            return $this->navigationSizeCache;
        }
        $raw = $this->setting(self::NAVIGATION_SIZE_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->navigationSizeCache = $this->normaliseNavigationSizes(
            is_array($decoded) ? $decoded : []
        );
    }

    public function navigationColours(): array
    {
        if ($this->navigationColourCache !== null) {
            return $this->navigationColourCache;
        }
        $raw = $this->setting(self::NAVIGATION_COLOUR_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->navigationColourCache = $this->normaliseNavigationColours(
            is_array($decoded) ? $decoded : []
        );
    }

    public function textSizes(): array
    {
        if ($this->textSizeCache !== null) {
            return $this->textSizeCache;
        }
        $raw = $this->setting(self::TEXT_SIZE_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->textSizeCache = $this->normaliseTextSizes(
            is_array($decoded) ? $decoded : []
        );
    }

    public function textBold(): array
    {
        if ($this->textBoldCache !== null) {
            return $this->textBoldCache;
        }
        $raw = $this->setting(self::TEXT_BOLD_KEY);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return $this->textBoldCache = $this->normaliseTextBold(
            is_array($decoded) ? $decoded : []
        );
    }

    public function navigationModulesFor(string $rawList, array $user): array
    {
        $list = trim($rawList);
        if (!in_array($list, ['resources', 'training-menu', 'tools', 'sentryp', 'logs', 'admin'], true)) {
            throw new InvalidArgumentException('That navigation module group is not available.');
        }
        if ($list === 'admin' && !self::canUseAdminMode($user)) {
            return [];
        }

        $customById = [];
        foreach ($this->customNavigation() as $item) {
            $customById[(string) $item['id']] = $item;
        }

        $modules = [];
        $disabled = array_fill_keys($this->effectiveDisabledNavigation(), true);
        foreach (($this->navigation()[$list] ?? []) as $id) {
            $id = (string) $id;
            if (isset($disabled[$id])) {
                continue;
            }
            if (isset(self::NAVIGATION_MODULES[$id])) {
                $module = self::NAVIGATION_MODULES[$id];
                if (!self::canViewNavigationModule($id, null, $user) || !self::allowsNavigationModuleLink($user, $id, $module['url'])) {
                    continue;
                }
                $module['id'] = $id;
                $module['icon'] = HubIcon::moduleName($id);
                $module['state'] = str_starts_with($id, 'admin-') ? 'MANAGE' : 'READY';
                if ($id === 'event-calendar' && !empty($user['can_view_stripped_event_calendar'])) {
                    $module['description'] = 'Browse the calendar of events linked to the Rota.';
                    $module['state'] = 'VIEW ONLY';
                }
                $modules[] = $module;
                continue;
            }

            $custom = $customById[$id] ?? null;
            if (!is_array($custom) || in_array(($custom['kind'] ?? 'link'), ['heading', 'break'], true)
                || !self::canViewNavigationModule($id, (string) $custom['list'], $user)
                || !PermissionRepository::allowsRankLink($user, $custom['url'])) {
                continue;
            }
            $label = (string) $custom['label'];
            $modules[] = [
                'id' => $id,
                'label' => $label,
                'label_key' => 'nav.custom.' . $id,
                'icon' => (string) $custom['icon'],
                'icon_name' => $custom['icon_name'] ?? null,
                'url' => (string) $custom['url'],
                'description' => 'Open ' . $label . ' in ERC Hub.',
                'description_key' => 'navigation.module.' . $id . '.description',
                'action' => 'Open link',
                'state' => 'CUSTOM',
            ];
        }
        return $modules;
    }

    public static function canUseAdminMode(array $user): bool
    {
        $position = $user['position'] ?? '';
        return $position === 'Administrator' || ($position !== 'Observer' && !empty($user['can_manage_portal']));
    }

    public static function adminNavigationItems(array $user): array
    {
        if (!self::canUseAdminMode($user)) {
            return [];
        }
        $items = [];
        $heading = null;
        foreach (self::NAVIGATION_DEFAULTS['admin'] as $id) {
            if (isset(self::ADMIN_NAVIGATION_HEADINGS[$id])) {
                $heading = $id;
                continue;
            }
            $module = self::NAVIGATION_MODULES[$id];
            if (!self::canViewNavigationModule($id, null, $user) || !PermissionRepository::allowsRankLink($user, $module['url'])) {
                continue;
            }
            if ($heading !== null) {
                $items[$heading] = self::ADMIN_NAVIGATION_HEADINGS[$heading] + ['kind' => 'heading'];
                $heading = null;
            }
            $items[$id] = $module + ['kind' => 'link', 'icon' => HubIcon::moduleName($id)];
        }
        return $items;
    }

    public function adminSectionsFor(array $user): array
    {
        $modules = array_column($this->navigationModulesFor('admin', $user), null, 'id');
        $headings = self::ADMIN_NAVIGATION_HEADINGS;
        foreach ($this->customNavigation() as $item) {
            if ($item['kind'] === 'heading' || ($item['kind'] === 'break' && $item['ends_section'])) {
                $headings[$item['id']] = ['label' => $item['label'] ?: 'Other Tools', 'label_key' => 'nav.custom.' . $item['id']];
            }
        }
        $sections = [];
        $heading = '';
        foreach ($this->navigation()['admin'] as $id) {
            if (isset($headings[$id])) {
                $heading = $id;
            } elseif (isset($modules[$id])) {
                $sections[$heading] ??= $headings[$heading] ?? ['label' => 'Admin Tools', 'label_key' => null];
                $sections[$heading]['items'][] = $modules[$id];
            }
        }
        return array_values($sections);
    }

    public function saveContent(string $rawKey, string $rawValue, bool $reset, array $actor): array
    {
        $this->assertAdministrator($actor);
        $key = trim($rawKey);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,159}$/', $key)) {
            throw new InvalidArgumentException('That editable text field is not valid.');
        }
        $value = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $rawValue));
        $allowsEmptyBreakLabel = false;
        if (preg_match('/^nav\.custom\.(custom-[a-f0-9]{16})$/', $key, $matches)) {
            foreach ($this->customNavigation() as $item) {
                if ($item['id'] === $matches[1] && ($item['kind'] ?? 'link') === 'break') {
                    $allowsEmptyBreakLabel = true;
                    break;
                }
            }
        }
        if (!$reset && $value === '' && !$allowsEmptyBreakLabel) {
            throw new InvalidArgumentException('Editable text cannot be blank. Use Reset to restore its original wording.');
        }
        if (mb_strlen($value) > 2000) {
            throw new InvalidArgumentException('Keep editable text under 2,000 characters.');
        }
        if (!$reset && str_starts_with($key, 'nav.') && mb_strlen($value) > 60) {
            throw new InvalidArgumentException('Keep menu names under 60 characters.');
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT content_value FROM hub_site_content_overrides WHERE content_key = ? FOR UPDATE'
            );
            $current->execute([$key]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;

            if ($reset) {
                $this->db->prepare('DELETE FROM hub_site_content_overrides WHERE content_key = ?')->execute([$key]);
                $after = null;
                $action = 'content_reset';
            } else {
                $this->db->prepare(
                    'INSERT INTO hub_site_content_overrides (content_key, content_value, updated_by_user_id)
                     VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE content_value = VALUES(content_value),
                                             updated_by_user_id = VALUES(updated_by_user_id),
                                             updated_at = CURRENT_TIMESTAMP'
                )->execute([$key, $value, (int) $actor['id']]);
                $after = $value;
                $action = $before === null ? 'content_created' : 'content_updated';
            }
            if ($before !== $after) {
                $this->audit($action, $key, $before, $after, $actor);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->contentCache = null;
        return [
            'key' => $key,
            'value' => $reset ? null : $value,
            'has_override' => !$reset,
        ];
    }

    public function saveNavigation(mixed $rawOrders, bool $reset, array $actor): array
    {
        $this->assertAdministrator($actor);
        $hidden = $reset ? [] : $this->hiddenNavigation();
        $orders = $this->normaliseNavigation(
            $reset ? [] : (is_array($rawOrders) ? $rawOrders : []),
            $this->customNavigation(),
            $hidden
        );
        $encoded = json_encode($orders, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::NAVIGATION_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            if ($reset) {
                $hiddenCurrent = $this->db->prepare(
                    'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
                );
                $hiddenCurrent->execute([self::HIDDEN_NAVIGATION_KEY]);
                $beforeHidden = $hiddenCurrent->fetchColumn();
                $beforeHidden = $beforeHidden === false ? null : (string) $beforeHidden;
                $sizeCurrent = $this->db->prepare(
                    'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
                );
                $sizeCurrent->execute([self::NAVIGATION_SIZE_KEY]);
                $beforeSizes = $sizeCurrent->fetchColumn();
                $beforeSizes = $beforeSizes === false ? null : (string) $beforeSizes;
                $disabledCurrent = $this->db->prepare(
                    'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
                );
                $disabledCurrent->execute([self::DISABLED_NAVIGATION_KEY]);
                $beforeDisabled = $disabledCurrent->fetchColumn();
                $beforeDisabled = $beforeDisabled === false ? null : (string) $beforeDisabled;
                $this->db->prepare('DELETE FROM hub_site_editor_settings WHERE setting_key IN (?, ?, ?, ?)')
                    ->execute([self::NAVIGATION_KEY, self::HIDDEN_NAVIGATION_KEY, self::NAVIGATION_SIZE_KEY, self::DISABLED_NAVIGATION_KEY]);
                $after = null;
                if ($beforeHidden !== null) {
                    $this->audit(
                        'navigation_items_restored',
                        self::HIDDEN_NAVIGATION_KEY,
                        $beforeHidden,
                        null,
                        $actor
                    );
                }
                if ($beforeSizes !== null) {
                    $this->audit(
                        'navigation_sizes_reset',
                        self::NAVIGATION_SIZE_KEY,
                        $beforeSizes,
                        null,
                        $actor
                    );
                }
                if ($beforeDisabled !== null) {
                    $this->audit(
                        'navigation_visibility_reset',
                        self::DISABLED_NAVIGATION_KEY,
                        $beforeDisabled,
                        null,
                        $actor
                    );
                }
            } else {
                $this->writeSetting(self::NAVIGATION_KEY, $encoded, (int) $actor['id']);
                $after = $encoded;
            }
            if ($before !== $after) {
                $this->audit(
                    $reset ? 'navigation_reset' : 'navigation_updated',
                    self::NAVIGATION_KEY,
                    $before,
                    $after,
                    $actor
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->navigationCache = $orders;
        if ($reset) {
            $this->hiddenNavigationCache = [];
            $this->navigationSizeCache = [];
            $this->disabledNavigationCache = [];
        }
        return [
            'navigation' => $orders,
            'hidden_navigation' => $hidden,
            'disabled_navigation' => $reset ? [] : $this->disabledNavigation(),
            'effective_disabled_navigation' => $reset ? [] : $this->effectiveDisabledNavigation(),
            'navigation_sizes' => $reset ? [] : $this->navigationSizes(),
            'is_default' => $reset,
        ];
    }

    public function setNavigationItemEnabled(string $rawId, bool $enabled, array $actor): array
    {
        $this->assertAdministrator($actor);
        $id = trim($rawId);
        $toggleable = array_merge(
            self::DELETABLE_CORE_NAVIGATION,
            array_column($this->customNavigation(), 'id')
        );
        if (!in_array($id, $toggleable, true) || in_array($id, $this->hiddenNavigation(), true)) {
            throw new InvalidArgumentException('That menu item cannot be toggled.');
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::DISABLED_NAVIGATION_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            $decoded = is_string($before) ? json_decode($before, true) : null;
            $disabled = $this->normaliseDisabledNavigation(is_array($decoded) ? $decoded : []);
            $disabled = array_values(array_diff($disabled, [$id]));
            if (!$enabled) {
                $disabled[] = $id;
            }
            $after = json_encode($disabled, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($before !== $after) {
                $this->writeSetting(self::DISABLED_NAVIGATION_KEY, $after, (int) $actor['id']);
                $this->audit('navigation_item_visibility_changed', $id, $before, $after, $actor);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->disabledNavigationCache = $disabled;
        return [
            'id' => $id,
            'enabled' => $enabled,
            'disabled_navigation' => $disabled,
            'effective_disabled_navigation' => $this->effectiveDisabledNavigation(),
        ];
    }

    public function saveNavigationSize(
        string $rawId,
        mixed $rawSize,
        bool $reset,
        array $actor
    ): array {
        $this->assertAdministrator($actor);
        $id = trim($rawId);
        $known = $this->knownNavigationIds();
        if ($id === '' || !isset($known[$id])) {
            throw new InvalidArgumentException('That menu item is not available.');
        }

        $size = (int) $rawSize;
        if (!$reset && !in_array($size, self::NAVIGATION_SIZE_STEPS, true)) {
            throw new InvalidArgumentException('Choose a menu size between 80% and 140%.');
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::NAVIGATION_SIZE_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            $decoded = is_string($before) ? json_decode($before, true) : [];
            $sizes = $this->normaliseNavigationSizes(is_array($decoded) ? $decoded : []);
            if ($reset) {
                unset($sizes[$id]);
            } else {
                $sizes[$id] = $size;
            }
            ksort($sizes);
            $after = $sizes === []
                ? null
                : json_encode($sizes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($after === null) {
                $this->db->prepare('DELETE FROM hub_site_editor_settings WHERE setting_key = ?')
                    ->execute([self::NAVIGATION_SIZE_KEY]);
            } else {
                $this->writeSetting(self::NAVIGATION_SIZE_KEY, $after, (int) $actor['id']);
            }
            if ($before !== $after) {
                $this->audit(
                    $reset ? 'navigation_size_reset' : 'navigation_size_updated',
                    $id,
                    $before,
                    $after,
                    $actor
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->navigationSizeCache = $sizes;
        return [
            'id' => $id,
            'size' => $reset ? null : $size,
            'navigation_sizes' => $sizes,
        ];
    }

    public function saveNavigationColour(string $rawId, string $rawColour, bool $reset, array $actor): array
    {
        $this->assertAdministrator($actor);
        $id = trim($rawId);
        if (!isset($this->knownNavigationIds()[$id])) {
            throw new InvalidArgumentException('That menu item is not available.');
        }
        $colour = strtoupper(trim($rawColour));
        if (!$reset && !preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            throw new InvalidArgumentException('Choose a valid menu colour.');
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::NAVIGATION_COLOUR_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            $decoded = is_string($before) ? json_decode($before, true) : [];
            $colours = $this->normaliseNavigationColours(is_array($decoded) ? $decoded : []);
            if ($reset) {
                unset($colours[$id]);
            } else {
                $colours[$id] = $colour;
            }
            ksort($colours);
            $after = $colours === []
                ? null
                : json_encode($colours, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($after === null) {
                $this->db->prepare('DELETE FROM hub_site_editor_settings WHERE setting_key = ?')
                    ->execute([self::NAVIGATION_COLOUR_KEY]);
            } else {
                $this->writeSetting(self::NAVIGATION_COLOUR_KEY, $after, (int) $actor['id']);
            }
            if ($before !== $after) {
                $this->audit($reset ? 'navigation_colour_reset' : 'navigation_colour_updated', $id, $before, $after, $actor);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->navigationColourCache = $colours;
        return ['id' => $id, 'colour' => $reset ? null : $colour, 'navigation_colours' => $colours];
    }

    public function saveTextSize(
        string $rawKey,
        mixed $rawSize,
        bool $reset,
        array $actor
    ): array {
        $this->assertAdministrator($actor);
        $key = trim($rawKey);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,159}$/', $key)) {
            throw new InvalidArgumentException('That generated text group is not available.');
        }
        $size = (int) $rawSize;
        if (!$reset && !in_array($size, self::TEXT_SIZE_STEPS, true)) {
            throw new InvalidArgumentException('Choose a text size between 80% and 200%.');
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::TEXT_SIZE_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            $decoded = is_string($before) ? json_decode($before, true) : [];
            $sizes = $this->normaliseTextSizes(is_array($decoded) ? $decoded : []);
            if ($reset) {
                unset($sizes[$key]);
            } else {
                $sizes[$key] = $size;
            }
            ksort($sizes);
            $after = $sizes === []
                ? null
                : json_encode($sizes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($after === null) {
                $this->db->prepare('DELETE FROM hub_site_editor_settings WHERE setting_key = ?')
                    ->execute([self::TEXT_SIZE_KEY]);
            } else {
                $this->writeSetting(self::TEXT_SIZE_KEY, $after, (int) $actor['id']);
            }
            if ($before !== $after) {
                $this->audit(
                    $reset ? 'generated_text_size_reset' : 'generated_text_size_updated',
                    $key,
                    $before,
                    $after,
                    $actor
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->textSizeCache = $sizes;
        return [
            'key' => $key,
            'size' => $reset ? null : $size,
            'text_sizes' => $sizes,
        ];
    }

    public function saveTextBold(
        string $rawKey,
        mixed $rawBold,
        bool $reset,
        array $actor
    ): array {
        $this->assertAdministrator($actor);
        $key = trim($rawKey);
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,159}$/', $key)) {
            throw new InvalidArgumentException('That text group is not available.');
        }
        $bold = filter_var($rawBold, FILTER_VALIDATE_BOOL);

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::TEXT_BOLD_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            $decoded = is_string($before) ? json_decode($before, true) : [];
            $styles = $this->normaliseTextBold(is_array($decoded) ? $decoded : []);
            if ($reset || !$bold) {
                unset($styles[$key]);
            } else {
                $styles[$key] = true;
            }
            ksort($styles);
            $after = $styles === []
                ? null
                : json_encode($styles, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            if ($after === null) {
                $this->db->prepare('DELETE FROM hub_site_editor_settings WHERE setting_key = ?')
                    ->execute([self::TEXT_BOLD_KEY]);
            } else {
                $this->writeSetting(self::TEXT_BOLD_KEY, $after, (int) $actor['id']);
            }
            if ($before !== $after) {
                $this->audit(
                    $reset || !$bold ? 'text_bold_reset' : 'text_bold_updated',
                    $key,
                    $before,
                    $after,
                    $actor
                );
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->textBoldCache = $styles;
        return [
            'key' => $key,
            'bold' => $reset || !$bold ? null : true,
            'text_bold' => $styles,
        ];
    }

    public function createNavigationItem(mixed $rawItem, array $actor): array
    {
        $this->assertAdministrator($actor);
        $payload = is_array($rawItem) ? $rawItem : [];
        $list = trim((string) ($payload['list'] ?? ''));
        $kind = ($payload['kind'] ?? 'link') === 'heading'
            ? (filter_var($payload['break'] ?? false, FILTER_VALIDATE_BOOL) ? 'break' : 'heading')
            : 'link';
        if (!in_array($list, self::CUSTOM_NAVIGATION_LISTS, true)) {
            throw new InvalidArgumentException('Choose a valid menu location.');
        }
        if ($kind !== 'link' && $list === 'main') {
            throw new InvalidArgumentException('Section headings belong inside a submenu.');
        }
        $label = $this->singleLine((string) ($payload['label'] ?? ''), 60);
        if ($label === '' && $kind !== 'break') {
            throw new InvalidArgumentException('Enter a name for the menu item.');
        }
        $url = $kind !== 'link' ? '' : $this->normaliseInternalUrl((string) ($payload['url'] ?? ''));
        $icon = $kind !== 'link' ? '' : $this->singleLine((string) ($payload['icon'] ?? ''), 4);
        if ($icon === '' && $kind === 'link') $icon = '◇';
        $item = [
            'id' => 'custom-' . bin2hex(random_bytes(8)),
            'list' => $list,
            'kind' => $kind,
            'label' => $label,
            'url' => $url,
            'icon' => $icon,
        ];
        if ($kind === 'link' && array_key_exists('icon_name', $payload)) {
            $iconName = $payload['icon_name'];
            if (!is_string($iconName) || !HubIcon::has($iconName)) {
                throw new InvalidArgumentException('Choose an icon from the picker.');
            }
            $item['icon_name'] = $iconName;
        }
        if ($kind === 'break') {
            $endsSection = filter_var($payload['ends_section'] ?? true, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($endsSection === null) {
                throw new InvalidArgumentException('Choose whether the divider ends the preceding section.');
            }
            $item['ends_section'] = $endsSection;
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::CUSTOM_NAVIGATION_KEY]);
            $before = $current->fetchColumn();
            $before = $before === false ? null : (string) $before;
            $decoded = is_string($before) ? json_decode($before, true) : [];
            $items = $this->normaliseCustomNavigation(is_array($decoded) ? $decoded : []);
            $items[] = $item;
            $after = json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->writeSetting(self::CUSTOM_NAVIGATION_KEY, $after, (int) $actor['id']);
            $this->audit('navigation_item_created', $item['id'], null, json_encode($item, JSON_THROW_ON_ERROR), $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->customNavigationCache = null;
        $this->navigationCache = null;
        $this->navigationSizeCache = null;
        return [
            'item' => $item,
            'custom_navigation' => $this->customNavigation(),
            'hidden_navigation' => $this->hiddenNavigation(),
            'navigation' => $this->navigation(),
        ];
    }

    public function setNavigationBreakMode(string $rawId, bool $endsSection, array $actor): array
    {
        $this->assertAdministrator($actor);
        $id = trim($rawId);
        if (!preg_match('/^custom-[a-f0-9]{16}$/', $id)) {
            throw new InvalidArgumentException('Choose a custom navigation divider.');
        }

        $this->db->beginTransaction();
        try {
            $current = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $current->execute([self::CUSTOM_NAVIGATION_KEY]);
            $raw = $current->fetchColumn();
            $decoded = is_string($raw) ? json_decode($raw, true) : [];
            $items = $this->normaliseCustomNavigation(is_array($decoded) ? $decoded : []);
            $updated = null;
            foreach ($items as &$item) {
                if ($item['id'] !== $id) continue;
                if ($item['kind'] !== 'break') {
                    throw new InvalidArgumentException('Only dividers have a section-break setting.');
                }
                $before = json_encode($item, JSON_THROW_ON_ERROR);
                $item['ends_section'] = $endsSection;
                $updated = $item;
                break;
            }
            unset($item);
            if ($updated === null) {
                throw new InvalidArgumentException('That navigation divider no longer exists.');
            }
            $this->writeSetting(self::CUSTOM_NAVIGATION_KEY,
                json_encode($items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                (int) $actor['id']);
            $after = json_encode($updated, JSON_THROW_ON_ERROR);
            if ($before !== $after) {
                $this->audit('navigation_divider_mode_changed', $id, $before, $after, $actor);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }

        $this->customNavigationCache = null;
        return [
            'item' => $updated,
            'disabled_navigation' => $this->disabledNavigation(),
            'effective_disabled_navigation' => $this->effectiveDisabledNavigation(),
        ];
    }

    public function deleteNavigationItem(string $rawId, array $actor): array
    {
        $this->assertAdministrator($actor);
        $id = trim($rawId);
        if (!preg_match('/^[a-z0-9][a-z0-9-]{2,79}$/', $id)) {
            throw new InvalidArgumentException('That menu item is not valid.');
        }

        $this->db->beginTransaction();
        try {
            if (str_starts_with($id, 'custom-')) {
                $current = $this->db->prepare(
                    'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
                );
                $current->execute([self::CUSTOM_NAVIGATION_KEY]);
                $raw = $current->fetchColumn();
                $decoded = is_string($raw) ? json_decode($raw, true) : [];
                $items = $this->normaliseCustomNavigation(is_array($decoded) ? $decoded : []);
                $removed = null;
                $remaining = [];
                foreach ($items as $item) {
                    if ($item['id'] === $id) {
                        $removed = $item;
                    } else {
                        $remaining[] = $item;
                    }
                }
                if ($removed === null) {
                    throw new InvalidArgumentException('That custom menu item no longer exists.');
                }
                $encoded = json_encode($remaining, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $this->writeSetting(self::CUSTOM_NAVIGATION_KEY, $encoded, (int) $actor['id']);
                $this->db->prepare('DELETE FROM hub_site_content_overrides WHERE content_key = ?')
                    ->execute(['nav.custom.' . $id]);
                $colourCurrent = $this->db->prepare(
                    'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
                );
                $colourCurrent->execute([self::NAVIGATION_COLOUR_KEY]);
                $rawColours = $colourCurrent->fetchColumn();
                $decodedColours = is_string($rawColours) ? json_decode($rawColours, true) : null;
                $colours = $this->normaliseNavigationColours(is_array($decodedColours) ? $decodedColours : []);
                if (isset($colours[$id])) {
                    unset($colours[$id]);
                    if ($colours === []) {
                        $this->db->prepare('DELETE FROM hub_site_editor_settings WHERE setting_key = ?')
                            ->execute([self::NAVIGATION_COLOUR_KEY]);
                    } else {
                        $this->writeSetting(
                            self::NAVIGATION_COLOUR_KEY,
                            json_encode($colours, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                            (int) $actor['id']
                        );
                    }
                }
                $this->audit(
                    'navigation_item_deleted',
                    $id,
                    json_encode($removed, JSON_THROW_ON_ERROR),
                    null,
                    $actor
                );
                $mode = 'deleted';
            } else {
                if (!in_array($id, self::DELETABLE_CORE_NAVIGATION, true)) {
                    throw new InvalidArgumentException('That essential menu item is protected.');
                }
                $current = $this->db->prepare(
                    'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
                );
                $current->execute([self::HIDDEN_NAVIGATION_KEY]);
                $raw = $current->fetchColumn();
                $decoded = is_string($raw) ? json_decode($raw, true) : [];
                $hidden = is_array($decoded) ? array_values(array_unique(array_map('strval', $decoded))) : [];
                if (!in_array($id, $hidden, true)) {
                    $hidden[] = $id;
                }
                $hidden = array_values(array_intersect($hidden, self::DELETABLE_CORE_NAVIGATION));
                $encoded = json_encode($hidden, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $this->writeSetting(self::HIDDEN_NAVIGATION_KEY, $encoded, (int) $actor['id']);
                $this->audit('navigation_item_hidden', $id, null, $id, $actor);
                $mode = 'hidden';
            }
            $disabledCurrent = $this->db->prepare(
                'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? FOR UPDATE'
            );
            $disabledCurrent->execute([self::DISABLED_NAVIGATION_KEY]);
            $rawDisabled = $disabledCurrent->fetchColumn();
            if (is_string($rawDisabled)) {
                $decodedDisabled = json_decode($rawDisabled, true);
                $disabled = is_array($decodedDisabled)
                    ? array_values(array_unique(array_map('strval', $decodedDisabled)))
                    : [];
                if (in_array($id, $disabled, true)) {
                    $disabled = array_values(array_diff($disabled, [$id]));
                    $this->writeSetting(
                        self::DISABLED_NAVIGATION_KEY,
                        json_encode($disabled, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                        (int) $actor['id']
                    );
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        $this->contentCache = null;
        $this->customNavigationCache = null;
        $this->hiddenNavigationCache = null;
        $this->disabledNavigationCache = null;
        $this->navigationCache = null;
        $this->navigationSizeCache = null;
        $this->navigationColourCache = null;
        return [
            'id' => $id,
            'mode' => $mode,
            'custom_navigation' => $this->customNavigation(),
            'hidden_navigation' => $this->hiddenNavigation(),
            'disabled_navigation' => $this->disabledNavigation(),
            'effective_disabled_navigation' => $this->effectiveDisabledNavigation(),
            'navigation' => $this->navigation(),
        ];
    }

    private function normaliseDisabledNavigation(array $ids): array
    {
        $manageable = array_fill_keys(self::DELETABLE_CORE_NAVIGATION, true);
        foreach ($this->customNavigation() as $item) {
            $manageable[(string) $item['id']] = true;
        }
        $normalised = [];
        foreach ($ids as $rawId) {
            $id = (string) $rawId;
            if (isset($manageable[$id]) && !in_array($id, $normalised, true)) {
                $normalised[] = $id;
            }
        }
        return $normalised;
    }

    private function normaliseNavigation(
        array $orders,
        array $customNavigation = [],
        array $hiddenNavigation = []
    ): array {
        if ($orders === []) {
            $orders = self::NAVIGATION_DEFAULTS;
        }

        // Older saved layouts pre-date the Resources group and kept these links
        // directly in Main. Only migrate that legacy shape; a modern layout may
        // deliberately move either link back to Main.
        if (!array_key_exists('resources', $orders) && is_array($orders['main'] ?? null)) {
            $migratedMain = [];
            foreach ($orders['main'] as $requestedId) {
                $requestedId = (string) $requestedId;
                if (in_array($requestedId, ['test-centre', 'leave'], true)) {
                    $requestedId = 'resources';
                }
                if (!in_array($requestedId, $migratedMain, true)) {
                    $migratedMain[] = $requestedId;
                }
            }
            $orders['main'] = $migratedMain;
        }

        // Introduce the dedicated Logs group without discarding an
        // Administrator's existing layout. The two established logs move into
        // it once; subsequent drag-and-drop choices remain authoritative.
        if (!array_key_exists('logs', $orders)) {
            foreach (array_keys($orders) as $legacyList) {
                if (!is_array($orders[$legacyList])) {
                    continue;
                }
                $orders[$legacyList] = array_values(array_filter(
                    $orders[$legacyList],
                    static fn (mixed $id): bool => !in_array((string) $id, ['call-log', 'it-faults'], true)
                ));
            }
            $orders['logs'] = ['logs-ag-workplace', 'threat-level-log', 'call-log', 'it-faults'];
            $main = is_array($orders['main'] ?? null) ? array_values(array_map('strval', $orders['main'])) : [];
            if (!in_array('logs', $main, true)) {
                $insertAt = array_search('admin', $main, true);
                array_splice($main, $insertAt === false ? count($main) : $insertAt, 0, ['logs']);
            }
            $orders['main'] = $main;
        }

        // Move the established learning links into Training once. The new list
        // marks a migrated layout, so later Administrator moves remain final.
        if (!array_key_exists('training-menu', $orders)) {
            $trainingItems = [];
            foreach ($orders as $legacyList => $ids) {
                if (!is_array($ids)) continue;
                $orders[$legacyList] = array_values(array_filter($ids, static function (mixed $id) use (&$trainingItems): bool {
                    $id = (string) $id;
                    if (!in_array($id, ['test-centre', 'training'], true)) return true;
                    $trainingItems[] = $id;
                    return false;
                }));
            }
            $orders['training-menu'] = array_values(array_unique([...$trainingItems, ...self::NAVIGATION_DEFAULTS['training-menu']]));
            $main = is_array($orders['main'] ?? null) ? array_values(array_map('strval', $orders['main'])) : self::NAVIGATION_DEFAULTS['main'];
            if (!in_array('training-menu', $main, true)) {
                $resourcesAt = array_search('resources', $main, true);
                $insertAt = $resourcesAt === false ? array_search('tools', $main, true) : $resourcesAt + 1;
                array_splice($main, $insertAt === false ? count($main) : $insertAt, 0, ['training-menu']);
            }
            $orders['main'] = $main;
        }

        // Move the former Tools section once, keeping its link order and any
        // SenTryp links already placed elsewhere by an Administrator.
        if (!array_key_exists('sentryp', $orders)) {
            $tools = is_array($orders['tools'] ?? null) ? $orders['tools'] : [];
            $sentrypLinks = self::NAVIGATION_DEFAULTS['sentryp'];
            $orders['sentryp'] = array_values(array_intersect($tools, $sentrypLinks));
            $orders['tools'] = array_values(array_diff($tools, ['tools-sentryp', ...$sentrypLinks]));
            $main = is_array($orders['main'] ?? null) ? array_values($orders['main']) : self::NAVIGATION_DEFAULTS['main'];
            if (!in_array('sentryp', $main, true)) {
                $toolsAt = array_search('tools', $main, true);
                array_splice($main, $toolsAt === false ? count($main) : $toolsAt + 1, 0, ['sentryp']);
            }
            $orders['main'] = $main;
        }

        $originById = [];
        foreach (self::NAVIGATION_DEFAULTS as $list => $defaults) {
            foreach ($defaults as $id) {
                $originById[$id] = $list;
            }
        }
        $portable = array_fill_keys(self::CORE_NAVIGATION_LINKS, true);
        foreach ($customNavigation as $item) {
            $id = (string) ($item['id'] ?? '');
            $list = (string) ($item['list'] ?? '');
            if ($id !== '' && in_array($list, self::CUSTOM_NAVIGATION_LISTS, true)) {
                $originById[$id] = $list;
                if (($item['kind'] ?? 'link') === 'link') {
                    $portable[$id] = true;
                }
            }
        }

        $hidden = array_fill_keys(array_map('strval', $hiddenNavigation), true);
        $normalised = array_fill_keys(self::CUSTOM_NAVIGATION_LISTS, []);
        $placed = [];

        foreach (self::CUSTOM_NAVIGATION_LISTS as $list) {
            $requested = is_array($orders[$list] ?? null) ? $orders[$list] : [];
            $requested = array_values(array_unique(array_map('strval', $requested)));
            foreach ($requested as $id) {
                if (
                    isset($placed[$id])
                    || isset($hidden[$id])
                    || !isset($originById[$id])
                    || ($originById[$id] !== $list && !isset($portable[$id]))
                ) {
                    continue;
                }
                $normalised[$list][] = $id;
                $placed[$id] = true;
            }
        }

        // New protected account controls should arrive together at the top of
        // an older saved Admin layout without disturbing its existing order.
        foreach (array_reverse(['admin-accounts-heading', 'admin-account-creator']) as $newAdminId) {
            if (!isset($placed[$newAdminId]) && !isset($hidden[$newAdminId])) {
                array_unshift($normalised['admin'], $newAdminId);
                $placed[$newAdminId] = true;
            }
        }
        if (!isset($placed['admin-reminders']) && !isset($hidden['admin-reminders'])) {
            $accountInsertAt = array_search('admin-account-creator', $normalised['admin'], true);
            if ($accountInsertAt === false) {
                $accountInsertAt = array_search('admin-accounts-heading', $normalised['admin'], true);
            }
            array_splice($normalised['admin'], $accountInsertAt === false ? 0 : $accountInsertAt + 1, 0, ['admin-reminders']);
            $placed['admin-reminders'] = true;
        }

        foreach (['admin-training-heading', 'admin-training'] as $newTrainingId) {
            if (isset($placed[$newTrainingId]) || isset($hidden[$newTrainingId])) continue;
            $insertAt = array_search('admin-leave-heading', $normalised['admin'], true);
            array_splice($normalised['admin'], $insertAt === false ? count($normalised['admin']) : $insertAt, 0, [$newTrainingId]);
            $placed[$newTrainingId] = true;
        }
        if (!isset($placed['admin-notice-board-lab']) && !isset($hidden['admin-notice-board-lab'])) {
            $labInsertAt = array_search('admin-playground-heading', $normalised['admin'], true);
            array_splice($normalised['admin'], $labInsertAt === false ? count($normalised['admin']) : $labInsertAt + 1, 0, ['admin-notice-board-lab']);
            $placed['admin-notice-board-lab'] = true;
        }

        $siteInsertAt = array_search('admin-tests-heading', $normalised['admin'], true);
        $siteInsertAt = $siteInsertAt === false ? min(2, count($normalised['admin'])) : $siteInsertAt;
        foreach (['admin-site-heading', 'admin-site-settings'] as $newAdminId) {
            if (!isset($placed[$newAdminId]) && !isset($hidden[$newAdminId])) {
                array_splice($normalised['admin'], $siteInsertAt++, 0, [$newAdminId]);
                $placed[$newAdminId] = true;
            }
        }
        if (!isset($placed['admin-site-admin']) && !isset($hidden['admin-site-admin'])) {
            $insertAt = array_search('admin-site-settings', $normalised['admin'], true);
            if ($insertAt === false) $insertAt = array_search('admin-site-heading', $normalised['admin'], true);
            array_splice($normalised['admin'], $insertAt === false ? $siteInsertAt : $insertAt + 1, 0, ['admin-site-admin']);
            $placed['admin-site-admin'] = true;
        }
        foreach ([
            'admin-site-heading' => ['admin-people', 'admin-powers', 'admin-shifts'],
            'admin-playground-heading' => ['admin-logs-heading', 'admin-call-settings'],
        ] as $before => $items) {
            $insertAt = array_search($before, $normalised['admin'], true);
            $insertAt = $insertAt === false ? count($normalised['admin']) : $insertAt;
            foreach ($items as $id) {
                if (!isset($placed[$id]) && !isset($hidden[$id])) {
                    array_splice($normalised['admin'], $insertAt++, 0, [$id]);
                    $placed[$id] = true;
                }
            }
        }

        // Place the wording library with the other Workplace tools on older
        // saved layouts. Once present, interactive reordering remains final.
        if (!isset($placed['wording-templates']) && !isset($hidden['wording-templates'])) {
            $templateInsertAt = array_search('tools-people', $normalised['tools'], true);
            $templateInsertAt = $templateInsertAt === false ? count($normalised['tools']) : $templateInsertAt;
            array_splice($normalised['tools'], $templateInsertAt, 0, ['wording-templates']);
            $placed['wording-templates'] = true;
        }
        if (!isset($placed['school-reports']) && !isset($hidden['school-reports'])) {
            $reportInsertAt = array_search('wording-templates', $normalised['tools'], true);
            $reportInsertAt = $reportInsertAt === false ? count($normalised['tools']) : $reportInsertAt;
            array_splice($normalised['tools'], $reportInsertAt, 0, ['school-reports']);
            $placed['school-reports'] = true;
        }
        if (!isset($placed['countries']) && !isset($hidden['countries'])) {
            $countryInsertAt = array_search('school-reports', $normalised['tools'], true);
            array_splice($normalised['tools'], $countryInsertAt === false ? count($normalised['tools']) : $countryInsertAt + 1, 0, ['countries']);
            $placed['countries'] = true;
        }
        if (!isset($placed['dossier']) && !isset($hidden['dossier'])) {
            $dossierAt = array_search('wording-templates', $normalised['tools'], true);
            $dossierAt = $dossierAt === false ? array_search('tools-people', $normalised['tools'], true) : $dossierAt + 1;
            array_splice($normalised['tools'], $dossierAt === false ? count($normalised['tools']) : $dossierAt, 0, ['dossier']);
            $placed['dossier'] = true;
        }
        if (!isset($placed['schematic-viewer']) && !isset($hidden['schematic-viewer'])) {
            $schematicAt = array_search('dossier', $normalised['tools'], true);
            if ($schematicAt === false) $schematicAt = count($normalised['tools']);
            else $schematicAt++;
            array_splice($normalised['tools'], $schematicAt, 0, ['schematic-viewer']);
            $placed['schematic-viewer'] = true;
        }

        if (!isset($placed['event-calendar']) && !isset($hidden['event-calendar'])) {
            $calendarAt = array_search('notice-board', $normalised['tools'], true);
            if ($calendarAt !== false) $calendarAt++;
            else $calendarAt = array_search('school-reports', $normalised['tools'], true);
            array_splice($normalised['tools'], $calendarAt === false ? count($normalised['tools']) : $calendarAt, 0, ['event-calendar']);
            $placed['event-calendar'] = true;
        }
        if (!isset($placed['development-tracker']) && !isset($hidden['development-tracker'])) {
            $developmentAt = array_search('event-calendar', $normalised['tools'], true);
            array_splice($normalised['tools'], $developmentAt === false ? count($normalised['tools']) : $developmentAt + 1, 0, ['development-tracker']);
            $placed['development-tracker'] = true;
        }
        if (!isset($placed['admin-p-files']) && !isset($hidden['admin-p-files'])) {
            $personalAt = array_search('admin-reminders', $normalised['admin'], true);
            array_splice($normalised['admin'], $personalAt === false ? 0 : $personalAt + 1, 0, ['admin-p-files']);
            $placed['admin-p-files'] = true;
        }
        // Items omitted by a permission-limited browser, or by an older saved
        // layout, return safely to their original list. This also keeps protected
        // group containers and headings from being dragged into another level.
        foreach ($originById as $id => $originList) {
            if ($id !== 'hours-tracker' && !isset($placed[$id]) && !isset($hidden[$id])) {
                $normalised[$originList][] = $id;
                $placed[$id] = true;
            }
        }

        // Introduce the shortcut after Leave once omitted defaults are restored,
        // including relocated Leave items. Saved moves/deletions stay final.
        if (!isset($placed['hours-tracker']) && !isset($hidden['hours-tracker'])) {
            $hoursList = 'resources';
            $hoursInsertAt = count($normalised[$hoursList]);
            foreach ($normalised as $list => $ids) {
                $leaveAt = array_search('leave', $ids, true);
                if ($leaveAt !== false) {
                    $hoursList = $list;
                    $hoursInsertAt = $leaveAt + 1;
                    break;
                }
            }
            array_splice($normalised[$hoursList], $hoursInsertAt, 0, ['hours-tracker']);
        }

        return $normalised;
    }

    private function normaliseNavigationSizes(array $sizes): array
    {
        $known = $this->knownNavigationIds();
        $normalised = [];
        foreach ($sizes as $rawId => $rawSize) {
            $id = trim((string) $rawId);
            $size = (int) $rawSize;
            if (isset($known[$id]) && in_array($size, self::NAVIGATION_SIZE_STEPS, true)) {
                $normalised[$id] = $size;
            }
        }
        ksort($normalised);
        return $normalised;
    }

    private function normaliseNavigationColours(array $colours): array
    {
        $known = $this->knownNavigationIds();
        $normalised = [];
        foreach ($colours as $rawId => $rawColour) {
            $id = trim((string) $rawId);
            $colour = strtoupper(trim((string) $rawColour));
            if (isset($known[$id]) && preg_match('/^#[0-9A-F]{6}$/', $colour)) {
                $normalised[$id] = $colour;
            }
        }
        ksort($normalised);
        return $normalised;
    }

    private function normaliseTextSizes(array $sizes): array
    {
        $normalised = [];
        foreach ($sizes as $rawKey => $rawSize) {
            $key = trim((string) $rawKey);
            $size = (int) $rawSize;
            if (preg_match('/^[a-z0-9][a-z0-9._-]{2,159}$/', $key)
                && in_array($size, self::TEXT_SIZE_STEPS, true)) {
                $normalised[$key] = $size;
            }
        }
        ksort($normalised);
        return $normalised;
    }

    private function normaliseTextBold(array $styles): array
    {
        $normalised = [];
        foreach ($styles as $rawKey => $rawBold) {
            $key = trim((string) $rawKey);
            if (preg_match('/^[a-z0-9][a-z0-9._-]{2,159}$/', $key) && $rawBold === true) {
                $normalised[$key] = true;
            }
        }
        ksort($normalised);
        return $normalised;
    }

    private function knownNavigationIds(): array
    {
        $known = [];
        foreach (self::NAVIGATION_DEFAULTS as $ids) {
            foreach ($ids as $id) {
                $known[$id] = true;
            }
        }
        foreach ($this->customNavigation() as $item) {
            $known[(string) $item['id']] = true;
        }
        return $known;
    }

    private static function allowsNavigationModuleLink(array $user, string $id, string $link): bool
    {
        return ($id === 'event-calendar' && !empty($user['can_view_stripped_event_calendar']))
            || PermissionRepository::allowsRankLink($user, $link);
    }

    private static function canViewNavigationModule(string $id, ?string $customOrigin, array $user): bool
    {
        if ($customOrigin === 'admin') {
            return self::canUseAdminMode($user);
        }
        return match ($id) {
            'daily-tasks' => ($user['position'] ?? '') !== 'Observer',
            'schematic-viewer' => !empty($user['can_view_schematics']) && ($user['position'] ?? '') !== 'Observer',
            'admin-p-files' => !empty($user['can_view_personal_files']) || !empty($user['can_manage_personal_files']),
            'development-tracker' => !empty($user['can_view_development_tracker']) || !empty($user['can_submit_development_requests']) || !empty($user['can_manage_development_tracker'])
                || (($user['position'] ?? '') === 'Observer' && in_array('development_tracker', $user['observer_modules'] ?? [], true)),
            'admin-account-creator' => ($user['position'] ?? '') === 'Administrator',
            'admin-reminders' => ($user['position'] ?? '') === 'Administrator',
            'admin-site-settings' => ($user['position'] ?? '') === 'Administrator',
            'admin-site-admin' => !empty($user['can_site_admin']),
            'admin-people' => !empty($user['can_manage_initials']),
            'admin-powers' => !empty($user['can_manage_permissions']),
            'admin-shifts' => !empty($user['can_manage_employee_shifts']),
            'admin-call-settings' => !empty($user['can_manage_calls']),
            'admin-tests', 'admin-questions', 'admin-assignments' => !empty($user['can_manage_tests']),
            'admin-training' => !empty($user['can_manage_training']),
            'admin-leave-review' => !empty($user['can_review_leave']),
            'admin-balances' => !empty($user['can_manage_leave_balances']),
            'admin-notice-board-lab' => !empty($user['can_manage_permissions']),
            default => !str_starts_with($id, 'admin-') || !empty($user['can_manage_portal']),
        };
    }

    private function normaliseCustomNavigation(array $items): array
    {
        $normalised = [];
        $seen = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            $list = trim((string) ($item['list'] ?? ''));
            $kind = in_array(($item['kind'] ?? 'link'), ['heading', 'break'], true)
                ? (string) $item['kind']
                : 'link';
            $label = $this->singleLine((string) ($item['label'] ?? ''), 60);
            $icon = $kind !== 'link' ? '' : $this->singleLine((string) ($item['icon'] ?? ''), 4);
            if ($kind !== 'link') {
                $url = '';
            } else {
                try {
                    $url = $this->normaliseInternalUrl((string) ($item['url'] ?? ''));
                } catch (InvalidArgumentException) {
                    continue;
                }
            }
            if (
                !preg_match('/^custom-[a-f0-9]{16}$/', $id)
                || isset($seen[$id])
                || !in_array($list, self::CUSTOM_NAVIGATION_LISTS, true)
                || ($kind !== 'link' && $list === 'main')
                || ($label === '' && $kind !== 'break')
            ) {
                continue;
            }
            $seen[$id] = true;
            $normalisedItem = [
                'id' => $id,
                'list' => $list,
                'kind' => $kind,
                'label' => $label,
                'url' => $url,
                'icon' => $kind !== 'link' ? '' : ($icon === '' ? '◇' : $icon),
            ];
            $iconName = $item['icon_name'] ?? null;
            if ($kind === 'link' && is_string($iconName) && HubIcon::has($iconName)) {
                $normalisedItem['icon_name'] = $iconName;
            }
            if ($kind === 'break') {
                // Saved dividers from before this flag still end their section.
                $normalisedItem['ends_section'] = filter_var($item['ends_section'] ?? true, FILTER_VALIDATE_BOOL);
            }
            $normalised[] = $normalisedItem;
        }
        return $normalised;
    }

    private function normaliseInternalUrl(string $rawUrl): string
    {
        $url = $this->singleLine($rawUrl, 255);
        if ($url === '' || !str_starts_with($url, '/') || str_starts_with($url, '//')) {
            throw new InvalidArgumentException('Use an internal destination beginning with one slash, such as /rota.');
        }
        $parts = parse_url($url);
        if (
            $parts === false
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || !str_starts_with((string) ($parts['path'] ?? ''), '/')
        ) {
            throw new InvalidArgumentException('That menu destination is not a safe internal address.');
        }
        return $url;
    }

    private function singleLine(string $value, int $maximumLength): string
    {
        $value = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value));
        $value = (string) preg_replace('/\s+/u', ' ', $value);
        return mb_substr($value, 0, $maximumLength);
    }

    private function setting(string $key): ?string
    {
        $statement = $this->db->prepare(
            'SELECT setting_json FROM hub_site_editor_settings WHERE setting_key = ? LIMIT 1'
        );
        $statement->execute([$key]);
        $value = $statement->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    private function writeSetting(string $key, string $json, int $actorUserId): void
    {
        $this->db->prepare(
            'INSERT INTO hub_site_editor_settings (setting_key, setting_json, updated_by_user_id)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_json = VALUES(setting_json),
                                     updated_by_user_id = VALUES(updated_by_user_id),
                                     updated_at = CURRENT_TIMESTAMP'
        )->execute([$key, $json, $actorUserId]);
    }

    private function audit(
        string $action,
        string $target,
        ?string $before,
        ?string $after,
        array $actor
    ): void {
        $this->db->prepare(
            'INSERT INTO hub_site_edit_audit
             (action, target_key, previous_value, new_value, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $action,
            $target,
            $before,
            $after,
            (int) $actor['id'],
            (string) $actor['username'],
        ]);
    }

    private function assertAdministrator(array $actor): void
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new RuntimeException('Only Administrators can use interactive site edit mode.');
        }
    }
}
