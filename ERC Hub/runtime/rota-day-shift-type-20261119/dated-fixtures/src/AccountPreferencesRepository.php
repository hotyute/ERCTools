<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use Throwable;

/** Personal appearance choices, stored alongside the existing colour profiles. */
final class AccountPreferencesRepository
{
    public const APPRAISAL_FONTS = [
        'tahoma' => 'Tahoma (Company Default)',
        'formal' => 'Georgia',
    ];
    private const FONT_KEY = 'appraisal_font';
    private array $cache = [];

    public function __construct(private readonly PDO $db)
    {
    }

    public function forUser(int $userId): array
    {
        if ($userId < 1) throw new InvalidArgumentException('Choose a valid account.');
        if (isset($this->cache[$userId])) return $this->cache[$userId];
        $statement = $this->db->prepare(
            'SELECT preference_value FROM hub_user_preferences WHERE user_id = ? AND preference_key = ?'
        );
        $statement->execute([$userId, self::FONT_KEY]);
        $value = $statement->fetchColumn();
        return $this->cache[$userId] = ['appraisal_font' => is_string($value) && isset(self::APPRAISAL_FONTS[$value]) ? $value : 'tahoma'];
    }

    public function saveForUser(int $userId, array $input): array
    {
        if ($userId < 1) throw new InvalidArgumentException('Choose a valid account.');
        $font = $input['appraisal_font'] ?? null;
        if (array_diff(array_keys($input), ['appraisal_font']) !== [] || !is_string($font) || !isset(self::APPRAISAL_FONTS[$font])) {
            throw new InvalidArgumentException('Choose Tahoma or Georgia.');
        }
        $this->db->beginTransaction();
        try {
            $this->db->prepare('DELETE FROM hub_user_preferences WHERE user_id = ? AND preference_key = ?')
                ->execute([$userId, self::FONT_KEY]);
            if ($font !== 'tahoma') {
                $this->db->prepare('INSERT INTO hub_user_preferences (user_id, preference_key, preference_value) VALUES (?, ?, ?)')
                    ->execute([$userId, self::FONT_KEY, $font]);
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
