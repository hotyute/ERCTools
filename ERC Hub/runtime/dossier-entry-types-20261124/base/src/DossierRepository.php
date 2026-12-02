<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class DossierRepository
{
    public const SECTIONS = [
        'all' => 'All entries',
        'abbreviation' => 'Abbreviations',
        'reference' => 'Reference notes',
        'archive' => 'Archive',
    ];
    public const ENTRY_TYPES = ['abbreviation' => 'Abbreviation', 'reference' => 'Reference note'];
    private const PAGE_SIZE = 24;

    public function __construct(private readonly PDO $db)
    {
    }

    public function browse(string $section, string $query, int $page): array
    {
        $section = isset(self::SECTIONS[$section]) ? $section : 'all';
        $query = mb_substr(trim($query), 0, 160);
        $archived = $section === 'archive';
        $conditions = [$archived ? 'archived_at IS NOT NULL' : 'archived_at IS NULL'];
        $parameters = [];
        if (isset(self::ENTRY_TYPES[$section])) {
            $conditions[] = 'entry_type = ?';
            $parameters[] = $section;
        }
        if ($query !== '') {
            $pattern = '%' . strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "(LOWER(title) LIKE ? ESCAPE '!' OR LOWER(expansion) LIKE ? ESCAPE '!' OR LOWER(body) LIKE ? ESCAPE '!')";
            array_push($parameters, $pattern, $pattern, $pattern);
        }
        $where = implode(' AND ', $conditions);
        $count = $this->db->prepare("SELECT COUNT(*) FROM hub_dossier_entries WHERE $where");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $order = $archived ? 'archived_at DESC, id DESC' : 'title, expansion, id';
        $entries = $this->db->prepare(
            "SELECT id, entry_type, title, expansion, body, version
             FROM hub_dossier_entries WHERE $where ORDER BY $order LIMIT " . self::PAGE_SIZE . " OFFSET $offset"
        );
        $entries->execute($parameters);
        return [
            'section' => $section,
            'query' => $query,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'entries' => $entries->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function save(?int $id, array $input, int $actorId): void
    {
        $type = self::field($input, 'entry_type');
        if (!isset(self::ENTRY_TYPES[$type])) {
            throw new InvalidArgumentException('Choose an entry type.');
        }
        $abbreviation = $type === 'abbreviation';
        $title = self::field($input, 'title');
        $expansion = $abbreviation ? self::field($input, 'expansion') : null;
        $body = self::field($input, 'body');
        if ($title === '' || mb_strlen($title) > ($abbreviation ? 40 : 160)) {
            throw new InvalidArgumentException($abbreviation
                ? 'Enter an abbreviation of up to 40 characters.'
                : 'Enter a title of up to 160 characters.');
        }
        if ($abbreviation && ($expansion === '' || mb_strlen($expansion) > 200)) {
            throw new InvalidArgumentException('Enter the meaning in up to 200 characters.');
        }
        if ((!$abbreviation && $body === '') || mb_strlen($body) > 8000) {
            throw new InvalidArgumentException('Enter a note of up to 8,000 characters.');
        }

        $values = [$type, $title, $expansion, $body, $actorId];
        if ($id === null) {
            $this->db->prepare(
                'INSERT INTO hub_dossier_entries (entry_type, title, expansion, body, updated_by_user_id, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?)'
            )->execute([...$values, $actorId]);
            return;
        }
        $update = $this->db->prepare(
            'UPDATE hub_dossier_entries
             SET entry_type = ?, title = ?, expansion = ?, body = ?, updated_by_user_id = ?,
                 updated_at = CURRENT_TIMESTAMP, version = version + 1
             WHERE id = ? AND version = ? AND archived_at IS NULL'
        );
        $update->execute([...$values, $id, self::version($input)]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('This entry has changed. Refresh the Dossier and try again.', 409);
        }
    }

    public function setArchived(int $id, array $input, bool $archived, int $actorId): void
    {
        $timestamp = $archived ? 'CURRENT_TIMESTAMP' : 'NULL';
        $visibility = $archived ? 'archived_at IS NULL' : 'archived_at IS NOT NULL';
        $update = $this->db->prepare(
            "UPDATE hub_dossier_entries SET archived_at = $timestamp, updated_by_user_id = ?,
                 updated_at = CURRENT_TIMESTAMP, version = version + 1
             WHERE id = ? AND version = ? AND $visibility"
        );
        $update->execute([$actorId, $id, self::version($input)]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('This entry has changed. Refresh the Dossier and try again.', 409);
        }
    }

    private static function field(array $input, string $name): string
    {
        return is_string($input[$name] ?? null) ? trim($input[$name]) : '';
    }

    private static function version(array $input): int
    {
        $version = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($version === false) {
            throw new InvalidArgumentException('Refresh the Dossier before changing this entry.');
        }
        return $version;
    }
}
