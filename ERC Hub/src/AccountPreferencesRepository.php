<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use Throwable;

/** Per-account display preferences. */
final class AccountPreferencesRepository
{
    public const APPRAISAL_FONTS = [
        'tahoma' => 'Tahoma (Company Default)',
        'formal' => 'Georgia',
    ];
    private const FONT_KEY = 'appraisal_font';
    private const SHIFT_UNITS_KEY = 'hours_shift_units';
    private array $cache = [];

    public function __construct(private readonly PDO $db)
    {
    }

    public function forUser(int $userId): array
    {
        if ($userId < 1) throw new InvalidArgumentException('Choose a valid account.');
        if (isset($this->cache[$userId])) return $this->cache[$userId];
        $statement = $this->db->prepare(
            'SELECT preference_key, preference_value FROM hub_user_preferences WHERE user_id = ? AND preference_key IN (?, ?)'
        );
        $statement->execute([$userId, self::FONT_KEY, self::SHIFT_UNITS_KEY]);
        $stored = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
        $font = $stored[self::FONT_KEY] ?? '';
        return $this->cache[$userId] = [
            self::FONT_KEY => isset(self::APPRAISAL_FONTS[$font]) ? $font : 'tahoma',
            self::SHIFT_UNITS_KEY => ($stored[self::SHIFT_UNITS_KEY] ?? '') !== '0',
        ];
    }

    public function saveForUser(int $userId, array $input): array
    {
        if ($userId < 1) throw new InvalidArgumentException('Choose a valid account.');
        if (array_keys($input) === [self::SHIFT_UNITS_KEY]) {
            if (!is_bool($input[self::SHIFT_UNITS_KEY])) {
                throw new InvalidArgumentException('Switch Shift Units on or off.');
            }
            $key = self::SHIFT_UNITS_KEY;
            $storedValue = $input[$key] ? null : '0';
        } else {
            $font = $input[self::FONT_KEY] ?? null;
            if (array_keys($input) !== [self::FONT_KEY] || !is_string($font) || !isset(self::APPRAISAL_FONTS[$font])) {
                throw new InvalidArgumentException('Choose Tahoma or Georgia.');
            }
            $key = self::FONT_KEY;
            $storedValue = $font === 'tahoma' ? null : $font;
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM hub_user_preferences WHERE user_id = ? AND preference_key = ?')
                ->execute([$userId, $key]);
            if ($storedValue !== null) {
                $this->db->prepare('INSERT INTO hub_user_preferences (user_id, preference_key, preference_value) VALUES (?, ?, ?)')
                    ->execute([$userId, $key, $storedValue]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        unset($this->cache[$userId]);
        return $this->forUser($userId);
    }
}
