<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;

/** Hub-only, per-account module access. Missing write grants always mean view-only. */
final class ObserverAccess
{
    public const MESSAGE_ACTIONS = [
        'start' => 'Start conversations',
        'send' => 'Send and reply',
        'edit' => 'Edit own messages',
        'delete' => 'Delete own messages or chats',
    ];

    public const MODULES = [
        'overview' => ['label' => 'Overview', 'path' => '/dashboard', 'group' => 'Hub'],
        'rota' => ['label' => 'Rota', 'path' => '/rota', 'group' => 'Hub'],
        'notices' => ['label' => 'Notice Board', 'path' => '/tools/notice-board', 'group' => 'Resources'],
        'messages' => ['label' => 'Private Messaging', 'path' => '/messages', 'group' => 'Communication'],
        'training' => ['label' => 'Reading List', 'path' => '/resources/training', 'group' => 'Training'],
        'tests' => ['label' => 'Test Centre', 'path' => '/tests', 'group' => 'Training'],
        'templates' => ['label' => 'Templates', 'path' => '/tools/templates', 'group' => 'Tools'],
        'dossier' => ['label' => 'Dossier', 'path' => '/tools/dossier', 'group' => 'Tools'],
        'school_reports' => ['label' => 'Reports', 'path' => '/tools/reports', 'group' => 'Tools'],
        'countries' => ['label' => 'Countries', 'path' => '/tools/countries', 'group' => 'Tools'],
        'event_calendar' => ['label' => 'Event Calendar', 'path' => '/tools/event-calendar', 'group' => 'Tools'],
        'development_tracker' => ['label' => 'Development Tracker', 'path' => '/tools/development-tracker', 'group' => 'Tools'],
        'sentryp_tracker' => ['label' => 'SenTryp Tracker', 'path' => '/tools/sentryp/tracker', 'group' => 'Tools'],
        'sentryp_trip_data' => ['label' => 'SenTryp Trip Data', 'path' => '/tools/sentryp/trip-data', 'group' => 'Tools'],
        'brew_fund' => ['label' => 'Brew Fund', 'path' => '/tools/brew-fund', 'group' => 'Tools'],
        'team' => ['label' => 'Team directory', 'path' => '/team', 'group' => 'Tools'],
        'threat_levels' => ['label' => 'Threat Level Log', 'path' => '/logs/threat-levels', 'group' => 'Logs'],
        'call_log' => ['label' => 'Call Log', 'path' => '/tools/call-log', 'group' => 'Logs'],
        'it_faults' => ['label' => 'IT Log', 'path' => '/tools/it-faults', 'group' => 'Logs'],
    ];

    /** Write means normal module actions, not unrelated administration powers. */
    public const WRITE_SCOPES = [
        'rota' => 'Edit shifts, day details and rota team records. Private notes, tracked hours and leave administration are not included.',
        'notices' => 'Post notices, reply, confirm reading and manage their own posts and replies.',
        'messages' => 'Choose the permitted messaging actions below.',
        'training' => 'Record completion of reading assigned to this account.',
        'tests' => 'Take tests assigned to this account.',
        'templates' => 'Create and manage templates and their categories.',
        'school_reports' => 'Create, publish and edit their own reports.',
        'countries' => 'Update assigned country work and request checks. Manager sign-off is not included.',
        'event_calendar' => 'Create and manage calendar events and their categories. Rota linking follows the Event Calendar site setting.',
        'development_tracker' => 'Submit development requests, edit their own New requests and add comments. Managing other requests and completing work are not included.',
        'sentryp_tracker' => 'Create, update and delete their own trips.',
        'sentryp_trip_data' => 'Add and edit shared trip contacts and reference information. Deletion and restoration are not included.',
        'brew_fund' => 'Maintain Brew Fund entries, counts and members. Assigning the manager is not included.',
        'threat_levels' => 'Record checks and manage their own log entries.',
        'call_log' => 'Log calls and follow up entries they created or are assigned to.',
        'it_faults' => 'Report IT issues and suggestions, and comment on accessible entries.',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<string> */
    public function modulesForUser(int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT module_key FROM hub_observer_module_access WHERE user_id = ? ORDER BY module_key'
        );
        $statement->execute([$userId]);
        return array_values(array_filter(
            array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)),
            static fn (string $key): bool => isset(self::MODULES[$key])
        ));
    }

    /** @return list<string> */
    public function messageActionsForUser(int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT module_key FROM hub_observer_module_access WHERE user_id = ? AND module_key LIKE 'messages:%'"
        );
        $statement->execute([$userId]);
        $selected = array_map(
            static fn (string $key): string => substr($key, strlen('messages:')),
            array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN))
        );
        return array_values(array_filter(
            array_keys(self::MESSAGE_ACTIONS),
            static fn (string $action): bool => in_array($action, $selected, true)
        ));
    }

    /** Legacy granular messaging grants retain their existing actions. No other grant is upgraded. */
    public function writeModulesForUser(int $userId): array
    {
        $statement = $this->db->prepare('SELECT module_key FROM hub_observer_module_access WHERE user_id = ?');
        $statement->execute([$userId]);
        return self::writeModulesFromKeys(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)));
    }

    public static function writeModulesFromKeys(array $keys): array
    {
        return array_values(array_filter(array_keys(self::WRITE_SCOPES), static function (string $module) use ($keys): bool {
            if (!in_array($module, $keys, true)) return false;
            if (in_array('write:' . $module, $keys, true)) return true;
            return $module === 'messages' && array_intersect($keys,
                array_map(static fn (string $action): string => 'messages:' . $action, array_keys(self::MESSAGE_ACTIONS))) !== [];
        }));
    }

    public static function normaliseWriteModules(mixed $raw, array $modules): array
    {
        $selected = self::normaliseModules($raw);
        if (array_diff($selected, array_keys(self::WRITE_SCOPES)) !== []) {
            throw new InvalidArgumentException('That module has no write actions. Choose View instead.');
        }
        if (array_diff($selected, $modules) !== []) {
            throw new InvalidArgumentException('Enable a module before granting write access.');
        }
        return $selected;
    }

    public static function canWriteModule(array $user, string $module): bool
    {
        if (!isset(self::WRITE_SCOPES[$module])) return false;
        if (($user['position'] ?? '') !== 'Observer') {
            return !in_array($module, $user['read_only_modules'] ?? [], true)
                && !in_array($module, $user['disabled_modules'] ?? [], true);
        }
        return in_array($module, $user['observer_modules'] ?? [], true)
            && (in_array($module, $user['observer_write_modules'] ?? [], true)
                || ($module === 'messages' && !empty($user['observer_message_actions'])));
    }

    /** For module-specific account pickers/audiences; aliases and modules are code-owned. */
    public static function writableAccountSql(string $alias, string $module): string
    {
        if (!preg_match('/^[a-z_][a-z0-9_]*$/D', $alias) || !isset(self::WRITE_SCOPES[$module])) {
            throw new InvalidArgumentException('Unknown module account scope.');
        }
        return "($alias.position <> 'Observer' OR (SELECT COUNT(*) FROM hub_observer_module_access observer_grant"
            . " WHERE observer_grant.user_id = $alias.id AND observer_grant.module_key IN ('$module', 'write:$module')) = 2)";
    }

    /** @return list<string> */
    public static function normaliseModules(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentException('Choose the Observer modules to allow.');
        }
        $selected = [];
        foreach ($raw as $key) {
            if (!is_string($key) || !isset(self::MODULES[$key])) {
                throw new InvalidArgumentException('An unknown Observer module was selected.');
            }
            $selected[$key] = true;
        }
        return array_values(array_filter(
            array_keys(self::MODULES),
            static fn (string $key): bool => isset($selected[$key])
        ));
    }

    /** @return list<string> */
    public static function normaliseMessageActions(mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentException('Choose the Observer messaging actions to allow.');
        }
        $selected = [];
        foreach ($raw as $action) {
            if (!is_string($action) || !isset(self::MESSAGE_ACTIONS[$action])) {
                throw new InvalidArgumentException('An unknown Observer messaging action was selected.');
            }
            $selected[$action] = true;
        }
        if (isset($selected['start']) && !isset($selected['send'])) {
            throw new InvalidArgumentException('Starting a conversation also requires Send and reply permission.');
        }
        return array_values(array_filter(
            array_keys(self::MESSAGE_ACTIONS),
            static fn (string $action): bool => isset($selected[$action])
        ));
    }

    /** Call inside the caller's account-update transaction. */
    public function replaceForUser(int $userId, array $modules, int $actorId, array $messageActions = [], array $writeModules = []): void
    {
        $modules = self::normaliseModules($modules);
        $messageActions = self::normaliseMessageActions($messageActions);
        if ($messageActions !== [] && !in_array('messages', $modules, true)) {
            throw new InvalidArgumentException('Enable Private Messaging before granting its actions.');
        }
        $writeModules = self::normaliseWriteModules($writeModules, $modules);
        $this->db->prepare('DELETE FROM hub_observer_module_access WHERE user_id = ?')->execute([$userId]);
        if ($modules === []) {
            return;
        }
        $insert = $this->db->prepare(
            'INSERT INTO hub_observer_module_access (user_id, module_key, granted_by_user_id) VALUES (?, ?, ?)'
        );
        foreach (array_merge($modules,
            array_map(static fn (string $module): string => 'write:' . $module, $writeModules),
            array_map(static fn (string $action): string => 'messages:' . $action, $messageActions)) as $module) {
            $insert->execute([$userId, $module, $actorId]);
        }
    }

    public static function canMessageAction(array $user, string $action): bool
    {
        if (!isset(self::MESSAGE_ACTIONS[$action])) return false;
        if (($user['position'] ?? '') !== 'Observer') return true;
        return in_array('messages', $user['observer_modules'] ?? [], true)
            && in_array($action, $user['observer_message_actions'] ?? [], true);
    }

    public static function allows(array $user, string $path, string $method, array $query = []): bool
    {
        if (($user['position'] ?? '') !== 'Observer') {
            return true;
        }
        if ($path === '/logout' && $method === 'POST') {
            return true;
        }
        if ($path === '/api/session/status' && $method === 'GET') {
            return true;
        }
        if ($path === '/api/search') return $method === 'GET'; // Each search source checks its module grant.
        if ($path === '/api/session/activity' && $method === 'POST') {
            return true;
        }
        $modules = $user['observer_modules'] ?? [];
        if ($method === 'POST' && $path === '/api/rota/day-note-rows/height') {
            return in_array('rota', $modules, true);
        }
        if ($method === 'POST' && preg_match('#^/api/notices/[1-9]\d*/replies/seen$#D', $path)) {
            return in_array('notices', $modules, true);
        }
        if ($method === 'POST' && in_array('messages', $modules, true)) {
            if (preg_match('#^/api/messages/\d+/selection/(forward|delete)$#D', $path, $selection)) {
                return self::canMessageAction($user, $selection[1] === 'forward' ? 'send' : 'delete');
            }
            if (preg_match('#^/api/messages/\d+/group$#D', $path)) return true; // Repository permits only leaving unless Start + Send are granted.
            if (preg_match('#^/api/messages/\d+/messages/\d+/forward$#D', $path)) return self::canMessageAction($user, 'send');
            if (preg_match('#^/api/messages/\d+/(?:read|presence)$#D', $path)) return true;
            if (preg_match('#^/api/messages/\d+/block$#D', $path)
                || preg_match('#^/api/messages/\d+/messages/\d+/report$#D', $path)) return true;
            if (preg_match('#^/api/messages/\d+/messages/\d+/like$#D', $path)) return self::canMessageAction($user, 'send');
            if (preg_match('#^/api/messages/\d+/typing$#D', $path)) return self::canMessageAction($user, 'send');
            if ($path === '/api/messages') {
                return self::canMessageAction($user, 'start') && self::canMessageAction($user, 'send');
            }
            if (preg_match('#^/api/messages/\d+$#D', $path)) return self::canMessageAction($user, 'send');
            if (preg_match('#^/api/messages/\d+/messages/\d+/edit$#D', $path)) return self::canMessageAction($user, 'edit');
            if (preg_match('#^/api/messages/\d+/(?:clear|delete)$#D', $path)
                || preg_match('#^/api/messages/\d+/messages/\d+/delete$#D', $path)) {
                return self::canMessageAction($user, 'delete');
            }
        }
        // Explicit action routes, not an open-ended API prefix: adding a new
        // admin endpoint must never silently widen an Observer's authority.
        $writeModule = self::writeRouteModule($path, $method);
        if ($writeModule !== null) return self::canWriteModule($user, $writeModule);
        if ($method !== 'GET') return false;
        if ($path === '/api/link-previews') {
            return in_array('notices', $modules, true) || in_array('messages', $modules, true);
        }
        if (($path === '/api/live/revision' || $path === '/api/live/stream')
            && (string) ($query['channel'] ?? '') === 'messages-' . (int) ($user['id'] ?? 0)) {
            return in_array('messages', $modules, true);
        }
        $module = self::routeModule($path, $query);
        return $module !== null && in_array($module, $modules, true);
    }

    private static function writeRouteModule(string $path, string $method): ?string
    {
        if ($method === 'GET') {
            if (preg_match('#^/(?:tests/attempt|api/tests/attempts)/\d+$#D', $path)) return 'tests';
            if (in_array($path, ['/api/rota/staff/temporary', '/api/rota/shift-swap-options'], true)) return 'rota';
            if ($path === '/api/brew-fund/receipt-number') return 'brew_fund';
            return null;
        }
        if ($method === 'POST') {
            $routes = [
                'rota' => '#^/api/rota/(?:entry|cell|cells/batch|entries/batch|day|day-note|day-note-rows(?:/shared-height|/\d+/remove)?|staff(?:/temporary|/reorder|/\d+(?:/(?:vacate|fill|position-change/cancel))?)?|shift-types(?:/\d+(?:/archive)?)?|month)$#D',
                'notices' => '#^/api/notices(?:/(?:composing|read|preferences|\d+(?:/(?:read|favourite|archive|replies(?:/\d+(?:/like)?)?))?))?$#D',
                'training' => '#^/api/training/\d+/read$#D',
                'tests' => '#^/api/tests/(?:assignments/\d+/start|attempts/\d+/(?:answer|event|submit))$#D',
                'templates' => '#^/api/templates(?:/(?:reorder|categories(?:/(?:reorder|\d+(?:/colour)?))?|\d+(?:/(?:archive|duplicate|favourite|use|versions/\d+/restore))?))?$#D',
                'school_reports' => '#^/api/school-reports(?:/\d+)?$#D',
                'countries' => '#^/api/countries/\d+/components/(?:local_intel|embassy|country_intel)$#D',
                'event_calendar' => '#^/api/event-calendar(?:/(?:categories(?:/\d+)?|\d+(?:/(?:delete|restore|rota))?))?$#D',
                'development_tracker' => '#^/api/development-tracker(?:/\d+(?:/comment)?)?$#D',
                'sentryp_tracker' => '#^/api/sentryp-tracker(?:/\d+(?:/archive)?)?$#D',
                'sentryp_trip_data' => '#^/api/sentryp-trip-data(?:/\d+)?$#D',
                'brew_fund' => '#^/api/brew-fund/(?:entries(?:/\d+(?:/void)?)?|checks(?:/\d+(?:/(?:void|verify))?)?|members(?:/\d+)?|contributions)$#D',
                'threat_levels' => '#^/api/threat-levels(?:/\d+)?$#D',
                'call_log' => '#^/api/call-log(?:/(?:selection|\d+(?:/notes)?))?$#D',
                'it_faults' => '#^/api/it-faults(?:/\d+/comments)?$#D',
            ];
            foreach ($routes as $module => $pattern) if (preg_match($pattern, $path)) return $module;
        }
        if ($method === 'DELETE') {
            if (preg_match('#^/api/templates/(?:categories/)?\d+$#D', $path)) return 'templates';
            if (preg_match('#^/api/notices/\d+/replies/\d+$#D', $path)) return 'notices';
            if (preg_match('#^/api/threat-levels/\d+$#D', $path)) return 'threat_levels';
        }
        return null;
    }

    public static function routeModule(string $path, array $query = []): ?string
    {
        if ($path === '/' || $path === '/dashboard') return 'overview';
        if ($path === '/rota' || preg_match('#^/api/rota/(?:month|revision|stream)$#D', $path)) return 'rota';
        if ($path === '/tools/notice-board' || $path === '/api/notices' || $path === '/api/notices/composing'
            || preg_match('#^/api/notices/\d+/(?:readers|replies)$#D', $path)
            || preg_match('#^/api/notices/attachments/\d+$#D', $path)) return 'notices';
        if ($path === '/messages' || $path === '/api/messages' || $path === '/api/messages/presence'
            || preg_match('#^/api/messages/\d+$#D', $path)
            || preg_match('#^/api/messages/(?:images|attachments)/\d+$#D', $path)) return 'messages';
        if ($path === '/resources/training' || $path === '/api/training') return 'training';
        if ($path === '/tests' || preg_match('#^/tests/(?:result|attempt)/\d+$#D', $path)
            || $path === '/api/tests') return 'tests';
        if ($path === '/tools/templates' || $path === '/api/templates'
            || preg_match('#^/api/templates/\d+$#D', $path)) return 'templates';
        if ($path === '/tools/dossier' || str_starts_with($path, '/api/dossier/')) return 'dossier';
        if ($path === '/tools/schematics' || $path === '/api/schematics' || str_starts_with($path, '/api/schematics/')) return 'schematics';
        if ($path === '/tools/reports' || preg_match('#^/tools/reports/\d+$#D', $path)
            || $path === '/api/school-reports'
            || preg_match('#^/api/school-reports/\d+$#D', $path)) return 'school_reports';
        if ($path === '/tools/countries' || $path === '/api/countries' || str_starts_with($path, '/api/countries/')) return 'countries';
        if (in_array($path, ['/tools/sentryp', '/tools/sentryp/tracker', '/api/sentryp-tracker'], true) || str_starts_with($path, '/api/sentryp-tracker/')) return 'sentryp_tracker';
        if (in_array($path, ['/tools/sentryp/trip-data', '/api/sentryp-trip-data'], true) || str_starts_with($path, '/api/sentryp-trip-data/')) return 'sentryp_trip_data';
        if ($path === '/tools/event-calendar' || $path === '/api/event-calendar' || str_starts_with($path, '/api/event-calendar/')) return 'event_calendar';
        if ($path === '/tools/development-tracker' || $path === '/api/development-tracker' || str_starts_with($path, '/api/development-tracker/')) return 'development_tracker';
        if ($path === '/tools/brew-fund' || $path === '/api/brew-fund') return 'brew_fund';
        if ($path === '/team') return 'team';
        if ($path === '/logs/threat-levels' || $path === '/logs/threat-levels/summary'
            || $path === '/api/threat-levels' || $path === '/api/threat-levels/official'
            || preg_match('#^/api/threat-levels/\d+$#D', $path)) return 'threat_levels';
        if ($path === '/tools/call-log' || $path === '/tools/call-log/summary'
            || $path === '/api/call-log' || preg_match('#^/api/call-log/\d+$#D', $path)) return 'call_log';
        if ($path === '/tools/it-faults' || $path === '/tools/it-faults/summary'
            || $path === '/api/it-faults' || preg_match('#^/api/it-faults/\d+$#D', $path)) return 'it_faults';
        if ($path === '/api/live/revision' || $path === '/api/live/stream') {
            return match (strtolower(trim((string) ($query['channel'] ?? '')))) {
                'notices' => 'notices',
                'training' => 'training',
                'tests' => 'tests',
                'templates' => 'templates',
                'school-reports' => 'school_reports',
                'countries' => 'countries',
                'sentryp-tracker' => 'sentryp_tracker',
                'sentryp-trip-data' => 'sentryp_trip_data',
                'event-calendar' => 'event_calendar',
                'development-tracker' => 'development_tracker',
                'daily-tasks' => 'daily_tasks',
                'brew-fund' => 'brew_fund',
                'threat-levels' => 'threat_levels',
                'calls' => 'call_log',
                'it-faults' => 'it_faults',
                default => null,
            };
        }
        return null;
    }
}
