<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class ColourProfilePreferencesRepository
{
    private const PROFILES = [
        'rota' => [
            'title' => 'Rota',
            'description' => 'Colours for the duty totals and current-day highlight. Shift tiles keep their shared colours.',
            'choices' => [
                'day' => ['Days on duty', 'Totals row', '5'],
                'night' => ['Nights on duty', 'Totals row', '2'],
                'today' => ['Current day', 'Today highlight', '14'],
            ],
            // Keep the existing keys so all saved rota profiles survive.
            'keys' => ['day' => 'rota_day_colour', 'night' => 'rota_night_colour', 'today' => 'rota_today_colour'],
            'defaults' => ['day' => '#FFF5B8', 'night' => '#FFD6D4', 'today' => '#C7E7DF'],
        ],
        'countries' => [
            'title' => 'Countries',
            'description' => 'Background and text colours for the three Local Intel, Embassy and Country Intel summary cells, including Manage all. Statistics, cards, review symbols and edit forms keep their standard colours.',
            'choices' => [
                'green' => ['Green', 'Up to date', 'Aa'],
                'yellow' => ['Yellow', 'Due soon', 'Aa'],
                'red' => ['Red', 'Overdue', 'Aa'],
            ],
            'keys' => [
                'green' => 'countries_green_colour', 'green_text' => 'countries_green_text_colour',
                'yellow' => 'countries_yellow_colour', 'yellow_text' => 'countries_yellow_text_colour',
                'red' => 'countries_red_colour', 'red_text' => 'countries_red_text_colour',
                'local_intel_header' => 'countries_local_intel_header_colour',
                'embassy_header' => 'countries_embassy_header_colour',
                'country_intel_header' => 'countries_country_intel_header_colour',
            ],
            'headers' => ['local_intel_header' => 'LI', 'embassy_header' => 'Embassy', 'country_intel_header' => 'Country'],
            'defaults' => [
                'green' => '#9EFFA9', 'green_text' => '#127A67',
                'yellow' => '#FFF694', 'yellow_text' => '#946B22',
                'red' => '#FFC6C2', 'red_text' => '#B1443B',
                'local_intel_header' => null, 'embassy_header' => null, 'country_intel_header' => null,
            ],
        ],
    ];

    private array $siteDefaultsCache = [];

    private static function readingListProfile(): array
    {
        $states = [
            'current' => ['Current', '#F2FAF7', '#0B6F63', '#168B7A', '#0C7466', '#E5F4F0'],
            'to_read' => ['To read', '#F2F6FC', '#365477', '#4C6C94', '#4C6C94', '#E8EFF8'],
            'due_soon' => ['Due soon', '#FFF9EB', '#805300', '#B77912', '#93600A', '#FFF0CF'],
            'overdue' => ['Overdue', '#FFF3F3', '#9F3432', '#B94342', '#B94342', '#FFE8E8'],
            'read' => ['Read', '#F3F8FA', '#3A6174', '#527D91', '#42697D', '#E7F0F5'],
            'inactive' => ['Inactive', '#F5F7F8', '#5E6D79', '#8795A0', '#5E6D79', '#E9EDF0'],
        ];
        $profile = [
            'title' => 'Reading List', 'personal' => false,
            'description' => 'Status colours for Reading List cards and Admin assignments. Statistics, category headings and the materials library keep their standard colours. These are site-wide defaults only for now.',
            'fields' => ['' => 'Background', '_text' => 'Text', '_trim' => 'Trim', '_open_button' => 'Open reading', '_button' => 'Read / reread'],
            'button_previews' => ['_open_button' => 'Open', '_button' => 'Read'],
            'choices' => [], 'keys' => [], 'defaults' => [], 'optional_fields' => [],
        ];
        foreach ($states as $status => [$label, $background, $text, $trim, $button, $openButton]) {
            $profile['choices'][$status] = [$label, 'Reading status', 'Aa'];
            foreach (['' => $background, '_text' => $text, '_trim' => $trim, '_button' => $button, '_open_button' => $openButton] as $suffix => $colour) {
                $field = $status . $suffix;
                $profile['keys'][$field] = 'reading_list_' . $field . '_colour';
                $profile['defaults'][$field] = $colour;
            }
            // Older open Site Admin pages do not send this newly added field.
            $profile['optional_fields'][] = $status . '_open_button';
        }
        return $profile;
    }

    public function __construct(private readonly PDO $db)
    {
    }

    public function forUser(int $userId, string $profile): array
    {
        if ($userId < 1) throw new InvalidArgumentException('Choose a valid account.');
        $definition = $this->profile($profile);
        if (($definition['personal'] ?? true) === false) throw new InvalidArgumentException('This colour profile is managed in Site Admin only.');
        $defaults = $this->siteDefaults($profile);
        $keys = $definition['keys'];
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));

        $statement = $this->db->prepare(
            'SELECT preference_key, preference_value FROM hub_user_preferences
             WHERE user_id = ? AND preference_key IN (' . $placeholders . ')'
        );
        $statement->execute([$userId, ...array_values($keys)]);
        $saved = array_column($statement->fetchAll(), 'preference_value', 'preference_key');
        $overrides = [];
        $colours = $defaults;
        foreach ($keys as $name => $key) {
            $colour = strtoupper((string) ($saved[$key] ?? ''));
            $overrides[$name] = self::isColour($colour) ? $colour : null;
            if ($overrides[$name] !== null) {
                $colours[$name] = $overrides[$name];
            }
        }

        return ['colours' => $colours, 'defaults' => $defaults, 'overrides' => $overrides];
    }

    public function saveForUser(int $userId, string $profile, array $input): array
    {
        if ($userId < 1) throw new InvalidArgumentException('Choose a valid account.');
        $definition = $this->profile($profile);
        if (($definition['personal'] ?? true) === false) throw new InvalidArgumentException('This colour profile is managed in Site Admin only.');
        $keys = $definition['keys'];
        if (filter_var($input['reset'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $values = [];
        } else {
            $values = [];
            $defaults = $this->siteDefaults($profile);
            $current = array_diff(array_keys($definition['headers'] ?? []), array_keys($input)) !== []
                ? $this->forUser($userId, $profile)['colours'] : [];
            foreach ($this->normaliseColours($definition, $input, $current) as $name => $colour) {
                if ($colour !== null && $colour !== $defaults[$name]) {
                    $values[$keys[$name]] = $colour;
                }
            }
        }

        $this->db->beginTransaction();
        try {
            $placeholders = implode(', ', array_fill(0, count($keys), '?'));
            $delete = $this->db->prepare(
                'DELETE FROM hub_user_preferences
                 WHERE user_id = ? AND preference_key IN (' . $placeholders . ')'
            );
            $delete->execute([$userId, ...array_values($keys)]);
            if ($values !== []) {
                $insert = $this->db->prepare(
                    'INSERT INTO hub_user_preferences (user_id, preference_key, preference_value)
                     VALUES (?, ?, ?)'
                );
                foreach ($values as $key => $colour) {
                    $insert->execute([$userId, $key, $colour]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->forUser($userId, $profile);
    }

    public static function sections(bool $siteDefaults = false): array
    {
        $profiles = self::PROFILES + ['reading-list' => self::readingListProfile()];
        return $siteDefaults ? $profiles : array_filter($profiles, static fn (array $profile): bool => ($profile['personal'] ?? true) !== false);
    }

    public function siteProfile(string $profile): array
    {
        return ['colours' => $this->siteDefaults($profile), 'defaults' => $this->profile($profile)['defaults']];
    }

    public function forSite(): array
    {
        $profiles = [];
        foreach (self::sections(true) as $name => $definition) {
            $profiles[$name] = $this->siteProfile($name);
        }
        return $profiles;
    }

    public function saveForSite(string $profile, array $input, array $actor): array
    {
        if (empty($actor['can_site_admin']) || ($actor['position'] ?? '') === 'Observer') {
            throw new RuntimeException('Only the assigned Site Administrator can change default colour profiles.');
        }
        $definition = $this->profile($profile);
        $reset = filter_var($input['reset'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $colours = $reset ? $definition['defaults'] : $this->normaliseColours($definition, $input, $this->siteDefaults($profile));
        $key = 'colour_profile_defaults_' . $profile;
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $statement->execute([$key]);
            $before = $statement->fetchColumn();
            $this->db->prepare('DELETE FROM hub_portal_settings WHERE setting_key = ?')->execute([$key]);
            $encoded = json_encode($colours, JSON_THROW_ON_ERROR);
            if (!$reset) {
                $this->db->prepare(
                    'INSERT INTO hub_portal_settings (setting_key, setting_value, updated_by_user_id) VALUES (?, ?, ?)'
                )->execute([$key, $encoded, (int) $actor['id']]);
            }
            $previous = $before === false ? json_encode($definition['defaults'], JSON_THROW_ON_ERROR) : (string) $before;
            if ($previous !== $encoded) {
                $this->db->prepare(
                    'INSERT INTO hub_site_edit_audit (action, target_key, previous_value, new_value, actor_user_id, actor_username)
                     VALUES (?, ?, ?, ?, ?, ?)'
                )->execute(['colour_defaults_updated', $key, $previous, $encoded, (int) $actor['id'], (string) $actor['username']]);
            }
            $this->db->commit();
            unset($this->siteDefaultsCache[$profile]);
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
        return ['colours' => $this->siteDefaults($profile), 'defaults' => $definition['defaults']];
    }

    private function siteDefaults(string $profile): array
    {
        if (isset($this->siteDefaultsCache[$profile])) return $this->siteDefaultsCache[$profile];
        $colours = $this->profile($profile)['defaults'];
        $statement = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ?');
        $statement->execute(['colour_profile_defaults_' . $profile]);
        $saved = json_decode((string) ($statement->fetchColumn() ?: '{}'), true);
        if (is_array($saved)) {
            foreach ($colours as $name => $default) {
                $colour = is_string($saved[$name] ?? null) ? strtoupper(trim($saved[$name])) : '';
                if (self::isColour($colour)) $colours[$name] = $colour;
            }
        }
        return $this->siteDefaultsCache[$profile] = $colours;
    }

    private function normaliseColours(array $definition, array $input, array $current = []): array
    {
        $colours = [];
        foreach ($definition['keys'] as $name => $key) {
            if (isset($definition['headers'][$name])) {
                $value = array_key_exists($name, $input) ? $input[$name] : ($current[$name] ?? null);
                if ($value === null) { $colours[$name] = null; continue; }
            } else {
                $value = array_key_exists($name, $input) ? $input[$name]
                    : (in_array($name, $definition['optional_fields'] ?? [], true) ? ($current[$name] ?? $definition['defaults'][$name]) : null);
            }
            $colour = is_string($value) ? strtoupper(trim($value)) : '';
            if (!self::isColour($colour)) {
                throw new InvalidArgumentException('Choose a valid colour for ' . str_replace('_', ' ', $name) . '.');
            }
            $colours[$name] = $colour;
        }
        return $colours;
    }

    private function profile(string $profile): array
    {
        $definitions = self::sections(true);
        if (!isset($definitions[$profile])) {
            throw new InvalidArgumentException('Choose a valid colour profile.');
        }
        return $definitions[$profile];
    }

    private static function isColour(string $value): bool
    {
        return (bool) preg_match('/^#[0-9A-F]{6}$/', $value);
    }
}
