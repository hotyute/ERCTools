<?php

declare(strict_types=1);

namespace ERCHub;

final class HubIcon
{
    public const DEFAULT_PICKER_ICON = 'link';

    // IDs from the self-hosted Phosphor sprite in public/assets/hub-icons.svg.
    private const MODULES = [
        'overview' => 'house-line',
        'observer' => 'binoculars',
        'resources' => 'stack-simple',
        'training-menu' => 'graduation-cap',
        'tools' => 'toolbox',
        'sentryp' => 'compass-rose',
        'logs' => 'notebook',
        'rota' => 'calendar-dots',
        'event-calendar' => 'calendar-star',
        'daily-tasks' => 'list-checks',
        'leave' => 'calendar-minus',
        'hours-tracker' => 'timer',
        'notice-board' => 'megaphone',
        'messages' => 'chats-circle',
        'appraisals' => 'chart-line-up',
        'test-centre' => 'exam',
        'training' => 'books',
        'sops' => 'book-open-text',
        'call-log' => 'phone-incoming',
        'threat-level-log' => 'shield-warning',
        'development-tracker' => 'kanban',
        'school-reports' => 'chart-bar',
        'sentryp-tracker' => 'map-pin-line',
        'sentryp-trip-data' => 'suitcase-rolling',
        'countries' => 'globe-hemisphere-west',
        'wording-templates' => 'text-columns',
        'dossier' => 'folder-open',
        'schematic-viewer' => 'layout',
        'it-faults' => 'desktop-tower',
        'brew-fund' => 'coffee',
        'team' => 'users-three',
        'admin-overview' => 'squares-four',
        'admin-mode' => 'shield-star',
        'admin-account-creator' => 'user-plus',
        'admin-p-files' => 'folder-lock',
        'admin-reminders' => 'bell-ringing',
        'admin-people' => 'identification-badge',
        'admin-powers' => 'key',
        'admin-shifts' => 'clock-countdown',
        'admin-training' => 'books',
        'admin-site-settings' => 'sliders-horizontal',
        'admin-site-admin' => 'shield-chevron',
        'admin-tests' => 'exam',
        'admin-questions' => 'cards-three',
        'admin-assignments' => 'clipboard-text',
        'admin-leave-review' => 'calendar-check',
        'admin-balances' => 'scales',
        'admin-notice-board-lab' => 'chalkboard',
        'admin-call-settings' => 'phone-list',
    ];

    public static function moduleName(string $id, string $fallback = 'folder-open'): string
    {
        return self::MODULES[$id] ?? $fallback;
    }

    public static function observerName(string $id): string
    {
        $module = match ($id) {
            'notices' => 'notice-board',
            'tests' => 'test-centre',
            'templates' => 'wording-templates',
            'threat_levels' => 'threat-level-log',
            default => str_replace('_', '-', $id),
        };
        return self::moduleName($module);
    }

    public static function spriteUrl(): string
    {
        static $url;
        return $url ??= function_exists('hub_asset_url') ? \hub_asset_url('hub-icons.svg') : '/assets/hub-icons.svg';
    }

    /** @return list<string> */
    public static function names(): array
    {
        static $names;
        if ($names === null) {
            $path = dirname(__DIR__) . '/public/assets/hub-icons.svg';
            $sprite = is_readable($path) ? file_get_contents($path) : '';
            preg_match_all('/<symbol\b[^>]*\bid="([a-z][a-z0-9-]*)"/', (string) $sprite, $matches);
            $names = $matches[1];
        }
        return $names;
    }

    public static function has(string $name): bool
    {
        return in_array($name, self::names(), true);
    }

    public static function custom(array $item): string
    {
        $name = $item['icon_name'] ?? null;
        if (is_string($name) && self::has($name)) {
            return self::svg($name);
        }
        return htmlspecialchars((string) ($item['icon'] ?? '◇'), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function module(string $id, string $class = ''): string
    {
        return self::svg(self::moduleName($id), $class);
    }

    public static function svg(string $name, string $class = ''): string
    {
        if (!preg_match('/\A[a-z][a-z0-9-]*\z/', $name)) {
            return '';
        }

        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<svg class="' . $escape(trim('hub-icon ' . $class)) . '" data-hub-icon="' . $name
            . '" width="1em" height="1em" viewBox="0 0 256 256" fill="currentColor" aria-hidden="true" focusable="false">'
            . '<use href="' . $escape(self::spriteUrl()) . '#' . $name . '"></use></svg>';
    }
}
