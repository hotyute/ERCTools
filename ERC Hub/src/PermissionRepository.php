<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class PermissionRepository
{
    private const CAPABILITIES = [
        'site_admin' => [
            'label' => 'Site Administrator',
            'description' => 'Open Site Admin and set the default colour profiles for everyone. Assigned to individual accounts only; not inherited by other Administrators.',
            'area' => 'Site',
            'individual_only' => true,
        ],
        'view_personal_files' => ['label' => 'P-File Access', 'description' => 'Open employee Personal Files, standard records and documents. Does not include restricted records.', 'area' => 'Personal Files'],
        'manage_employee_shifts' => ['label'=>'Employee Shifts','description'=>'Assign Office or Shift Work to each employee and review pending leave calculations.','area'=>'People'],
        'manage_personal_files' => ['label' => 'P-File Editing', 'description' => 'Create and amend employee files, records, documents, checklists and reviews. Restricted records require their own power.', 'area' => 'Personal Files'],
        'view_restricted_personal_files' => ['label' => 'Restricted P-Files', 'description' => 'In addition to P-File access, open sensitive health, welfare, conduct, vetting and pay records and their documents.', 'area' => 'Personal Files'],
        'edit_rota' => [
            'label' => 'Rota',
            'description' => 'Create, change and publish rota entries, day settings and rota team records.',
            'area' => 'Rota',
        ],
        'manage_daily_tasks' => [
            'label' => 'Daily Tasks',
            'description' => 'Assign tasks to Rota shifts, manage recurring assignments and review team completion.',
            'area' => 'Rota',
        ],
        'manage_tests' => [
            'label' => 'Test Centre',
            'description' => 'Create tests and questions, assign assessments and view assignment results.',
            'area' => 'Testing',
        ],
        'manage_training' => [
            'label' => 'Reading List',
            'description' => 'Manage reading materials, assignments, due dates and completion records for other people.',
            'area' => 'Reading List',
        ],
        'manage_sops' => [
            'label' => 'SOPs',
            'description' => 'Add, edit, reorder, archive and restore procedures in Training.',
            'area' => 'SOPs',
        ],
        'manage_event_calendar' => [
            'label' => 'Event Calendar',
            'description' => 'Create, edit, delete and restore shared calendar events and manage their categories. Rota linking follows the Event Calendar site setting.',
            'area' => 'Event Calendar',
        ],
        'submit_development_requests' => [
            'label' => 'Submit Development Requests',
            'description' => 'View the Development Tracker, submit bugs, tweaks, fixes and features, edit their own New requests and add comments.',
            'area' => 'Development Tracker',
        ],
        'manage_development_tracker' => [
            'label' => 'Development Tracker',
            'description' => 'Manage all development requests, assign work, update status, tick checklists, complete requests and archive or restore them.',
            'area' => 'Development Tracker',
        ],
        'manage_sentryp_tracker' => [
            'label' => 'SenTryp Tracker',
            'description' => 'Manage any trip, restore deleted records and manage shared SenTryp abbreviations. Staff can create, update and delete their own entries.',
            'area' => 'SenTryp',
        ],
        'manage_sentryp_trip_data' => [
            'label' => 'SenTryp Trip Data',
            'description' => 'Maintain shared trip contacts and reference information. Manage access also allows deletion and restoration.',
            'area' => 'SenTryp',
        ],
        'manage_countries' => [
            'label' => 'Countries',
            'description' => 'Allocate country profiles, review Local Intel, Embassy and Country Intel updates, and sign off the work.',
            'area' => 'Countries',
        ],
        'manage_appraisals' => [
            'label' => 'Appraisals',
            'description' => 'Create, grade, share, finalise and configure private employee appraisals.',
            'area' => 'People',
        ],
        'review_leave' => [
            'label' => 'Leave Request Review',
            'description' => 'Approve, decline and cancel leave requests, including their linked rota changes.',
            'area' => 'Leave',
        ],
        'manage_leave_balances' => [
            'label' => 'Leave Balances',
            'description' => 'View balance history, adjust individual entitlements and replenish annual allowances.',
            'area' => 'Leave',
        ],
        'manage_initials' => [
            'label' => 'Avatar Identities',
            'description' => 'Change the fixed avatar colour and initials displayed for user accounts throughout the Hub.',
            'area' => 'People',
        ],
        'manage_notices' => [
            'label' => 'Notice Board',
            'description' => 'Pin, edit or archive any workplace announcement, and manage Notice Board categories and priority colours. Everyone can still create and manage their own posts.',
            'area' => 'Communications',
        ],
        'manage_it_faults' => [
            'label' => 'IT Faults',
            'description' => 'Edit everyone’s IT reports, change priorities and record resolutions. Everyone with IT Log access can view the shared entries.',
            'area' => 'IT',
        ],
        'manage_calls' => [
            'label' => 'Call Log',
            'description' => 'Manage every call, configure categories and priorities, and receive urgent-call alerts.',
            'area' => 'Calls',
        ],
        'manage_threat_levels' => [
            'label' => 'Threat Level Log',
            'description' => 'Correct historic threat-level checks recorded by other people. Everyone can record a new check.',
            'area' => 'Logs',
        ],
        'manage_dossier' => [
            'label' => 'Dossier',
            'description' => 'Manage Dossier entry types and archive, restore or delete shared entries.',
            'area' => 'Tools',
        ],
        'manage_schematics' => [
            'label' => 'Schematic Viewer',
            'description' => 'Import, rename, archive and restore schematic sets and maintain camera records.',
            'area' => 'Tools',
        ],
        'manage_templates' => [
            'label' => 'Templates',
            'description' => 'Create, edit, delete and reorder wording cards and their categories. Everyone can still view, favourite and copy templates.',
            'area' => 'Tools',
        ],
        'manage_school_reports' => [
            'label' => 'School Reports',
            'description' => 'Write and publish UK and Non-UK school lockdown reports and generate monthly UK summaries.',
            'area' => 'Reports',
        ],
        'assign_brew_fund_manager' => [
            'label' => 'Brew Fund Manager Assignment',
            'description' => 'Choose the single person who can change the Brew Fund ledger and tin records.',
            'area' => 'Brew Fund',
        ],
    ];

    private const INDIVIDUAL_CAPABILITIES = ['site_admin'];

    // Existing management keys remain the top tier so saved grants keep their meaning.
    private const TIERS = [
        'edit_rota' => ['rota', 'Edit shifts and their cell notes.'],
        'manage_daily_tasks' => ['daily_tasks', 'Check off tasks assigned to this account.'],
        'manage_tests' => ['tests', 'Take assigned tests.'],
        'manage_training' => ['training', 'Record completion of assigned reading.'],
        'manage_sops' => ['sops', 'Add and edit active procedures.'],
        'manage_dossier' => ['dossier', 'Add and edit active Dossier entries.'],
        'manage_schematics' => ['schematics', 'Import and rename schematic sets and maintain camera records.'],
        'manage_event_calendar' => ['event_calendar', 'Create and edit your own events. Rota linking follows the Event Calendar site setting.'],
        'manage_development_tracker' => ['development_tracker', 'Submit and comment on requests, and edit your own new requests.', 'submit_development_requests'],
        'manage_sentryp_tracker' => ['sentryp_tracker', 'Add, update and delete your own trips.'],
        'manage_sentryp_trip_data' => ['sentryp_trip_data', 'Add and edit shared trip contacts and reference information.'],
        'manage_countries' => ['countries', 'Update assigned country work and request checks.'],
        'manage_notices' => ['notices', 'Post notices, reply and manage your own contributions.'],
        'manage_it_faults' => ['it_faults', 'Report issues and comment on accessible entries.'],
        'manage_calls' => ['call_log', 'Log calls, add notes and follow up calls you created or are assigned to.'],
        'manage_threat_levels' => ['threat_levels', 'Record checks and maintain your own entries.'],
        'manage_school_reports' => ['school_reports', 'Create, publish and edit your own reports.'],
    ];

    private const RANK_WRITE_ROUTES = [
        'rota' => '#^/api/rota(?:/|$)#',
        'daily_tasks' => '#^/api/daily-tasks(?:/|$)#',
        'tests' => '#^/api/(?:(?:tests|questions|test-assignments)|admin/(?:tests|questions|assignments|attempts))(?:/|$)#',
        'training' => '#^/api/(?:admin/)?training(?:/|$)#',
        'sops' => '#^/api/admin/sops(?:/|$)#',
        'dossier' => '#^/api/dossier(?:/|$)#',
        'schematics' => '#^/api/schematics(?:/|$)#',
        'event_calendar' => '#^/api/event-calendar(?:/|$)#',
        'development_tracker' => '#^/api/development-tracker(?:/|$)#',
        'sentryp_tracker' => '#^/api/sentryp-tracker(?:/|$)#',
        'sentryp_trip_data' => '#^/api/sentryp-trip-data(?:/|$)#',
        'countries' => '#^/api/countries(?:/|$)#',
        'notices' => '#^/api/notices(?:/|$)#',
        'it_faults' => '#^/api/it-faults(?:/|$)#',
        'call_log' => '#^/api/(?:admin/)?call-log(?:/|$)#',
        'threat_levels' => '#^/api/threat-levels(?:/|$)#',
        'school_reports' => '#^/api/school-reports(?:/|$)#',
    ];

    private const BASE_CAPABILITIES = [
        'Administrator' => [
            'manage_employee_shifts',
            'view_personal_files', 'manage_personal_files', 'view_restricted_personal_files',
            'edit_rota', 'manage_daily_tasks', 'manage_tests', 'manage_training', 'manage_sops', 'manage_countries', 'manage_appraisals', 'review_leave', 'manage_leave_balances', 'manage_initials',
            'manage_notices', 'manage_it_faults', 'manage_calls', 'manage_threat_levels', 'manage_templates', 'manage_dossier', 'manage_schematics', 'manage_school_reports',
            'assign_brew_fund_manager', 'manage_sentryp_tracker', 'manage_sentryp_trip_data', 'manage_event_calendar', 'submit_development_requests', 'manage_development_tracker',
        ],
    ];

    private const MANAGED_POSITIONS = ['Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'];

    public function __construct(private readonly PDO $db)
    {
    }

    public function flagsFor(array $user): array
    {
        $position = trim((string) ($user['position'] ?? ''));
        $effective = $this->baseForPosition($position);
        // These modules have no ordinary staff editor. Their explicit module
        // write grant enables that editor, without opening the Admin portal.
        if ($position === 'Observer') {
            foreach (['rota' => 'edit_rota', 'templates' => 'manage_templates', 'event_calendar' => 'manage_event_calendar', 'development_tracker' => 'submit_development_requests'] as $module => $capability) {
                if (ObserverAccess::canWriteModule($user, $module)) $effective[] = $capability;
            }
        }

        if ($position !== 'Observer') {
            $positionStatement = $this->db->prepare(
                'SELECT capability FROM hub_position_capabilities WHERE position_name = ?'
            );
            $positionStatement->execute([$position]);
            $effective = array_merge($effective, $this->positionCapabilities($positionStatement->fetchAll(PDO::FETCH_COLUMN)));
        }

        $userId = (int) ($user['id'] ?? 0);
        if ($userId > 0 && $position !== 'Observer') {
            $userStatement = $this->db->prepare(
                'SELECT capability, effect FROM hub_user_capabilities WHERE user_id = ?'
            );
            $userStatement->execute([$userId]);
            foreach ($userStatement->fetchAll() as $override) {
                $capability = (string) $override['capability'];
                if ((string) $override['effect'] === 'deny') {
                    $effective = array_values(array_diff($effective, [$capability]));
                } else {
                    $effective[] = $capability;
                }
            }
        }

        $disabled = [];
        $readOnly = [];
        foreach (self::TIERS as $manage => $definition) {
            [$module] = $definition;
            $off = 'off_' . $module;
            $read = 'read_' . $module;
            $write = $definition[2] ?? 'write_' . $module;
            if (in_array($off, $effective, true)) {
                if ($position === 'Administrator') {
                    $effective = array_diff($effective, [$off]);
                } else {
                    $disabled[] = $module;
                    $effective = array_diff($effective, [$read, $write, $manage]);
                }
            } elseif (in_array($read, $effective, true) && !in_array($write, $effective, true) && !in_array($manage, $effective, true)) {
                $readOnly[] = $module;
            }
        }
        $effective = $this->orderedCapabilities($effective);
        $has = static fn (string $capability): bool => in_array($capability, $effective, true);
        $canManagePortal = $has('manage_tests')
            || $has('manage_employee_shifts')
            || $has('view_personal_files') || $has('manage_personal_files')
            || $has('manage_training')
            || $has('review_leave')
            || $has('manage_leave_balances')
            || $has('manage_initials')
            || $has('manage_calls')
            || $has('site_admin');

        return [
            'capabilities' => $effective,
            'disabled_modules' => $disabled,
            'read_only_modules' => $readOnly,
            'can_write_rota' => $has('write_rota') || $has('edit_rota'),
            'can_write_sops' => $has('write_sops') || $has('manage_sops'),
            'can_write_dossier' => $has('write_dossier') || $has('manage_dossier'),
            'can_view_schematics' => $has('read_schematics') || $has('write_schematics') || $has('manage_schematics'),
            'can_write_schematics' => $has('write_schematics') || $has('manage_schematics'),
            'can_manage_schematics' => $has('manage_schematics'),
            'can_write_event_calendar' => $has('write_event_calendar') || $has('manage_event_calendar'),
            'can_view_development_tracker' => $has('read_development_tracker') || $has('submit_development_requests') || $has('manage_development_tracker'),
            'can_site_admin' => $has('site_admin'),
            'can_manage_employee_shifts' => $has('manage_employee_shifts'),
            'can_view_personal_files' => $has('view_personal_files') || $has('manage_personal_files'),
            'can_manage_personal_files' => $has('manage_personal_files'),
            'can_view_restricted_personal_files' => $has('view_restricted_personal_files'),
            'can_manage_portal' => $canManagePortal,
            'can_edit_rota' => $has('edit_rota'),
            'can_manage_daily_tasks' => $has('manage_daily_tasks'),
            'can_review_leave' => $has('review_leave'),
            'can_manage_leave_balances' => $has('manage_leave_balances'),
            'can_manage_tests' => $has('manage_tests'),
            'can_manage_training' => $has('manage_training'),
            'can_manage_sops' => $has('manage_sops'),
            'can_manage_countries' => $has('manage_countries'),
            'can_manage_sentryp_tracker' => $has('manage_sentryp_tracker'),
            'can_manage_sentryp_trip_data' => $has('manage_sentryp_trip_data'),
            'can_write_sentryp_trip_data' => $has('write_sentryp_trip_data') || $has('manage_sentryp_trip_data'),
            'can_manage_event_calendar' => $has('manage_event_calendar'),
            'can_submit_development_requests' => $has('submit_development_requests'),
            'can_manage_development_tracker' => $has('manage_development_tracker'),
            'can_manage_appraisals' => $has('manage_appraisals'),
            'can_manage_initials' => $has('manage_initials'),
            'can_manage_notices' => $has('manage_notices'),
            'can_manage_it_faults' => $has('manage_it_faults'),
            'can_manage_calls' => $has('manage_calls'),
            'can_manage_threat_levels' => $has('manage_threat_levels'),
            'can_manage_templates' => $has('manage_templates'),
            'can_manage_dossier' => $has('manage_dossier'),
            'can_manage_school_reports' => $has('manage_school_reports'),
            'can_assign_brew_fund_manager' => $has('assign_brew_fund_manager'),
            'can_review_test_answers' => $position === 'Administrator',
            'can_manage_permissions' => $position === 'Administrator',
        ];
    }

    public static function allowsRankAccess(array $actor, string $path, array $query = []): bool
    {
        $disabled = $actor['disabled_modules'] ?? [];
        if ($disabled === []) return true;

        $module = ObserverAccess::routeModule($path, $query);
        if ($module !== null) return !in_array($module, $disabled, true);

        $module = match (true) {
            $path === '/resources/daily-tasks' => 'daily_tasks',
            $path === '/training/sops' => 'sops',
            $path === '/admin/training' => 'training',
            $path === '/tools/reports/summary' => 'school_reports',
            str_starts_with($path, '/admin/tests/') => 'tests',
            $path === '/admin' && in_array($query['tab'] ?? '', ['tests', 'questions', 'assignments'], true) => 'tests',
            default => null,
        };
        if (in_array($module, $disabled, true)) return false;

        // API endpoints outside the Observer read allowlist still belong to their modules.
        foreach ($disabled as $module) {
            if (isset(self::RANK_WRITE_ROUTES[$module]) && preg_match(self::RANK_WRITE_ROUTES[$module], $path)) return false;
        }
        return true;
    }

    public static function allowsRankLink(array $actor, string $link): bool
    {
        if (empty($actor['disabled_modules']) || !str_starts_with($link, '/') || str_starts_with($link, '//')) return true;
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        return self::allowsRankAccess($actor, (string) parse_url($link, PHP_URL_PATH), $query);
    }

    public static function allowsRankWrite(array $actor, string $path, string $method): bool
    {
        $readOnly = $actor['read_only_modules'] ?? [];
        if (in_array('tests', $readOnly, true) && preg_match('#^/(?:api/tests/attempts|tests/attempt)/#', $path)) {
            return false;
        }
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) return true;
        foreach ($readOnly as $module) {
            if (isset(self::RANK_WRITE_ROUTES[$module]) && preg_match(self::RANK_WRITE_ROUTES[$module], $path)) {
                // Read receipts and display preferences belong to the reader.
                if ($module === 'notices' && preg_match('#^/api/notices/(?:preferences|read|\d+/(?:read|replies/seen))$#D', $path)) return true;
                if ($module === 'rota' && $method === 'POST' && $path === '/api/rota/day-note-rows/height') return true;
                return false;
            }
        }
        return true;
    }

    private static function tierOptions(string $manage): array
    {
        if (!isset(self::TIERS[$manage])) return [];
        [$module, $writeDescription] = self::TIERS[$manage];
        return [
            ['label' => 'Off', 'key' => 'off_' . $module, 'description' => 'No access to this module.'],
            ['label' => 'Read', 'key' => 'read_' . $module, 'description' => 'View records available to this account.'],
            ['label' => 'Write', 'key' => self::TIERS[$manage][2] ?? 'write_' . $module, 'description' => $writeDescription],
            ['label' => 'Manage', 'key' => $manage, 'description' => self::CAPABILITIES[$manage]['description']],
        ];
    }

    private static function capabilityKeys(): array
    {
        $keys = array_keys(self::CAPABILITIES);
        foreach (array_keys(self::TIERS) as $manage) {
            $keys = [...$keys, ...array_column(self::tierOptions($manage), 'key')];
        }
        return array_values(array_unique($keys));
    }

    public function adminOverview(): array
    {
        $capabilities = [];
        $labels = [];
        foreach (self::CAPABILITIES as $key => $details) {
            if ($key === 'submit_development_requests') continue;
            $levels = self::tierOptions($key);
            $capabilities[] = ['key' => $key, 'levels' => $levels] + $details;
            $labels[$key] = $details['label'];
            foreach ($levels as $level) {
                $labels[$level['key']] = $details['label'] . ' · ' . $level['label'];
            }
        }

        $positionGrants = [];
        foreach ($this->db->query(
            'SELECT position_name, capability FROM hub_position_capabilities ORDER BY position_name, capability'
        )->fetchAll() as $grant) {
            $positionGrants[(string) $grant['position_name']][] = (string) $grant['capability'];
        }

        $positionNames = array_values(array_filter(array_map('strval', $this->db->query(
            "SELECT DISTINCT position FROM users WHERE position IS NOT NULL AND TRIM(position) <> ''"
        )->fetchAll(PDO::FETCH_COLUMN))));
        foreach (self::MANAGED_POSITIONS as $position) {
            if (!in_array($position, $positionNames, true)) {
                $positionNames[] = $position;
            }
        }
        $positionOrder = ['Administrator' => 0, 'Supervisor' => 1, 'Manager' => 2, 'ERC' => 3, 'Observer' => 4];
        usort($positionNames, static function (string $left, string $right) use ($positionOrder): int {
            return ($positionOrder[$left] ?? 100) <=> ($positionOrder[$right] ?? 100)
                ?: strnatcasecmp($left, $right);
        });

        $positions = [];
        foreach ($positionNames as $position) {
            $baseline = $this->baseForPosition($position);
            $grants = $position === 'Observer' ? [] : $this->positionCapabilities($positionGrants[$position] ?? []);
            $positions[] = [
                'name' => $position,
                'protected' => $position === 'Observer',
                'baseline' => $baseline,
                'grants' => $grants,
                'effective' => $this->orderedCapabilities([...$baseline, ...$grants]),
            ];
        }

        $userGrants = [];
        $userDenials = [];
        foreach ($this->db->query(
            'SELECT user_id, capability, effect FROM hub_user_capabilities ORDER BY user_id, capability'
        )->fetchAll() as $override) {
            $userId = (int) $override['user_id'];
            if ((string) $override['effect'] === 'deny') {
                $userDenials[$userId][] = (string) $override['capability'];
            } else {
                $userGrants[$userId][] = (string) $override['capability'];
            }
        }
        $positionByName = [];
        foreach ($positions as $position) {
            $positionByName[$position['name']] = $position['effective'];
        }

        $users = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE active = 1
             ORDER BY FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name, username"
        )->fetchAll();
        foreach ($users as &$user) {
            $user['id'] = (int) $user['id'];
            $observer = (string) $user['position'] === 'Observer';
            $inherited = $observer ? [] : ($positionByName[(string) $user['position']] ?? $this->baseForPosition((string) $user['position']));
            $grants = $observer ? [] : $this->orderedCapabilities($userGrants[$user['id']] ?? []);
            $denials = $observer ? [] : $this->orderedCapabilities($userDenials[$user['id']] ?? []);
            $user['position_effective'] = $inherited;
            $user['grants'] = $grants;
            $user['denials'] = $denials;
            $user['effective'] = $this->orderedCapabilities([...array_diff($inherited, $denials), ...$grants]);
            $user['protected'] = (string) $user['position'] === 'Observer';
        }
        unset($user);

        return [
            'capabilities' => $capabilities,
            'capability_labels' => $labels,
            'positions' => $positions,
            'users' => $users,
        ];
    }

    public function savePosition(string $position, mixed $rawCapabilities, array $actor): array
    {
        $this->assertAdministrator($actor);
        $position = mb_substr(trim($position), 0, 100);
        if ($position === '') {
            throw new InvalidArgumentException('Choose a valid position.');
        }
        if ($position === 'Observer') {
            throw new InvalidArgumentException('Observer access is configured per account in Account Creator.');
        }
        $exists = $this->db->prepare('SELECT COUNT(*) FROM users WHERE position = ?');
        $exists->execute([$position]);
        if ((int) $exists->fetchColumn() < 1 && !in_array($position, self::MANAGED_POSITIONS, true)) {
            throw new InvalidArgumentException('That position is no longer available.');
        }
        $selected = $this->normaliseCapabilities($rawCapabilities);
        if ($position === 'Administrator' && array_filter($selected, static fn (string $key): bool => str_starts_with($key, 'off_'))) {
            throw new InvalidArgumentException('Administrator module access is built in.');
        }
        if (array_intersect($selected, self::INDIVIDUAL_CAPABILITIES) !== []) {
            throw new InvalidArgumentException('Site Administrator must be assigned to an individual account, not a position.');
        }
        $requested = array_values(array_diff(
            $selected,
            $this->baseForPosition($position)
        ));
        $this->replacePositionGrants($position, $requested, $actor);
        return $this->positionRecord($position);
    }

    public function saveUser(int $userId, mixed $rawCapabilities, array $actor): array
    {
        $this->assertAdministrator($actor);
        $statement = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE id = ? AND active = 1 LIMIT 1"
        );
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user) {
            throw new InvalidArgumentException('That active user account could not be found.');
        }
        if ((string) $user['position'] === 'Observer') {
            throw new InvalidArgumentException('Observer access is configured in Account Creator, not Powers.');
        }

        $position = $this->positionRecord((string) $user['position']);
        $requested = $this->normaliseCapabilities($rawCapabilities);
        $administrator = (string) $user['position'] === 'Administrator';
        $grants = $administrator ? array_values(array_intersect($requested, self::INDIVIDUAL_CAPABILITIES))
            : array_values(array_diff($requested, $position['effective']));
        $denials = $administrator ? [] : array_values(array_diff($position['effective'], $requested));
        $this->replaceUserOverrides($userId, $grants, $denials, $actor, $administrator);
        $overview = $this->adminOverview();
        foreach ($overview['users'] as $record) {
            if ($record['id'] === $userId) {
                return $record;
            }
        }
        throw new InvalidArgumentException('That user account could not be refreshed.');
    }

    private function replacePositionGrants(string $position, array $requested, array $actor): void
    {
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT capability FROM hub_position_capabilities WHERE position_name = ? FOR UPDATE'
            );
            $statement->execute([$position]);
            $before = $this->orderedCapabilities(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
            $this->db->prepare('DELETE FROM hub_position_capabilities WHERE position_name = ?')->execute([$position]);
            $insert = $this->db->prepare(
                'INSERT INTO hub_position_capabilities (position_name, capability, granted_by_user_id) VALUES (?, ?, ?)'
            );
            foreach ($requested as $capability) {
                $insert->execute([$position, $capability, (int) $actor['id']]);
            }
            $this->auditChanges('position', $position, $before, $requested, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function replaceUserOverrides(int $userId, array $grants, array $denials, array $actor, bool $individualOnly = false): void
    {
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT capability, effect FROM hub_user_capabilities WHERE user_id = ? FOR UPDATE'
            );
            $statement->execute([$userId]);
            $beforeGrants = [];
            $beforeDenials = [];
            foreach ($statement->fetchAll() as $override) {
                if ((string) $override['effect'] === 'deny') {
                    $beforeDenials[] = (string) $override['capability'];
                } else {
                    $beforeGrants[] = (string) $override['capability'];
                }
            }
            $beforeGrants = $this->orderedCapabilities($beforeGrants);
            $beforeDenials = $this->orderedCapabilities($beforeDenials);
            // Administrator management powers remain protected. This editor may
            // change only their explicit, non-inherited Site Administrator grant.
            if ($individualOnly) {
                $grants = $this->orderedCapabilities([...array_diff($beforeGrants, self::INDIVIDUAL_CAPABILITIES), ...$grants]);
                $denials = $this->orderedCapabilities([...array_diff($beforeDenials, self::INDIVIDUAL_CAPABILITIES), ...$denials]);
            }
            $this->db->prepare('DELETE FROM hub_user_capabilities WHERE user_id = ?')->execute([$userId]);
            $insert = $this->db->prepare(
                'INSERT INTO hub_user_capabilities (user_id, capability, effect, granted_by_user_id) VALUES (?, ?, ?, ?)'
            );
            foreach ($grants as $capability) {
                $insert->execute([$userId, $capability, 'grant', (int) $actor['id']]);
            }
            foreach ($denials as $capability) {
                $insert->execute([$userId, $capability, 'deny', (int) $actor['id']]);
            }
            $this->auditChanges('user', (string) $userId, $beforeGrants, $grants, $actor);
            $this->auditDenialChanges($userId, $beforeDenials, $denials, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function auditDenialChanges(int $userId, array $before, array $after, array $actor): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO hub_power_audit
                (subject_type, subject_value, capability, action, actor_user_id, actor_username)
             VALUES ("user", ?, ?, ?, ?, ?)'
        );
        foreach (array_diff($after, $before) as $capability) {
            $insert->execute([(string) $userId, $capability, 'denied', (int) $actor['id'], $actor['username']]);
        }
        foreach (array_diff($before, $after) as $capability) {
            $insert->execute([(string) $userId, $capability, 'restored', (int) $actor['id'], $actor['username']]);
        }
    }

    private function auditChanges(string $subjectType, string $subjectValue, array $before, array $after, array $actor): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO hub_power_audit
                (subject_type, subject_value, capability, action, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach (array_diff($after, $before) as $capability) {
            $insert->execute([$subjectType, $subjectValue, $capability, 'granted', (int) $actor['id'], $actor['username']]);
        }
        foreach (array_diff($before, $after) as $capability) {
            $insert->execute([$subjectType, $subjectValue, $capability, 'revoked', (int) $actor['id'], $actor['username']]);
        }
    }

    private function positionRecord(string $position): array
    {
        $statement = $this->db->prepare(
            'SELECT capability FROM hub_position_capabilities WHERE position_name = ? ORDER BY capability'
        );
        $statement->execute([$position]);
        $baseline = $this->baseForPosition($position);
        $grants = $this->positionCapabilities($statement->fetchAll(PDO::FETCH_COLUMN));
        return [
            'name' => $position,
            'baseline' => $baseline,
            'grants' => $grants,
            'effective' => $this->orderedCapabilities([...$baseline, ...$grants]),
        ];
    }

    private function normaliseCapabilities(mixed $rawCapabilities): array
    {
        if (!is_array($rawCapabilities)) {
            throw new InvalidArgumentException('Choose valid powers.');
        }
        $capabilities = array_values(array_unique(array_map('strval', $rawCapabilities)));
        if (array_diff($capabilities, self::capabilityKeys()) !== []) {
            throw new InvalidArgumentException('One or more selected powers are not available.');
        }
        return $this->orderedCapabilities($capabilities);
    }

    private function orderedCapabilities(array $capabilities): array
    {
        $selected = array_fill_keys(array_map('strval', $capabilities), true);
        return array_values(array_filter(
            self::capabilityKeys(),
            static fn (string $capability): bool => isset($selected[$capability])
        ));
    }

    private function positionCapabilities(array $capabilities): array
    {
        return $this->orderedCapabilities(array_values(array_diff($capabilities, self::INDIVIDUAL_CAPABILITIES)));
    }

    private function baseForPosition(string $position): array
    {
        $base = self::BASE_CAPABILITIES[$position] ?? [];
        return in_array($position, ['Administrator', 'Observer'], true) ? $base : [...$base, 'read_sentryp_trip_data'];
    }

    private function assertAdministrator(array $actor): void
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new RuntimeException('Only Administrators can grant or remove powers.');
        }
    }
}
