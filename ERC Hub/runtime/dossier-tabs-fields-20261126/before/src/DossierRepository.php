<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/HubIcon.php';

final class DossierRepository
{
    private const PAGE_SIZE = 24;
    private const LIVE_TREE = 'WITH RECURSIVE dossier_live (id) AS (
        SELECT id FROM hub_dossier_entries WHERE parent_id IS NULL AND archived_at IS NULL
        UNION ALL
        SELECT child.id FROM hub_dossier_entries child JOIN dossier_live live ON child.parent_id = live.id
        WHERE child.archived_at IS NULL
    )';
    private const LIVE_PARENT = '(e.parent_id IS NULL OR e.parent_id IN (SELECT id FROM dossier_live))';

    public function __construct(private readonly PDO $db)
    {
    }

    public function entryTypes(): array
    {
        $statement = $this->db->query(
            "SELECT type_key, name, icon_name, version FROM hub_dossier_entry_types
             ORDER BY CASE type_key WHEN 'abbreviation' THEN 0 WHEN 'reference' THEN 1 ELSE 2 END, name, type_key"
        );
        return array_column($statement->fetchAll(PDO::FETCH_ASSOC), null, 'type_key');
    }

    public function saveType(?string $key, array $input): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', self::field($input, 'name')) ?? '');
        $icon = self::field($input, 'icon_name');
        if ($name === '' || mb_strlen($name) > 64) {
            throw new InvalidArgumentException('Enter an entry type name of up to 64 characters.');
        }
        if (in_array(mb_strtolower($name), ['all entries', 'abbreviations', 'reference notes', 'archive'], true)) {
            throw new InvalidArgumentException('An entry type with that name already exists.');
        }
        if (!HubIcon::has($icon)) {
            throw new InvalidArgumentException('Choose an icon from the Icon Picker.');
        }

        try {
            if ($key === null) {
                $key = 'custom-' . bin2hex(random_bytes(8));
                $this->db->prepare('INSERT INTO hub_dossier_entry_types (type_key, name, icon_name) VALUES (?, ?, ?)')
                    ->execute([$key, $name, $icon]);
            } else {
                $update = $this->db->prepare(
                    "UPDATE hub_dossier_entry_types SET name = ?, icon_name = ?, version = version + 1
                     WHERE type_key = ? AND type_key LIKE 'custom-%' AND version = ?"
                );
                $update->execute([$name, $icon, $key, self::version($input)]);
                if ($update->rowCount() !== 1) {
                    throw new RuntimeException('This entry type has changed. Refresh the Dossier and try again.', 409);
                }
            }
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000') throw $error;
            throw new InvalidArgumentException('An entry type with that name already exists.', 0, $error);
        }
        return $key;
    }

    public function deleteType(string $key, array $input): void
    {
        if (!preg_match('/^custom-[a-f0-9]{16}$/D', $key)) {
            throw new InvalidArgumentException('Choose a custom entry type.');
        }
        $version = self::version($input);
        $delete = $this->db->prepare('DELETE FROM hub_dossier_entry_types WHERE type_key = ? AND version = ?');
        try {
            $delete->execute([$key, $version]);
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000') throw $error;
            throw new RuntimeException('This type is still in use. Change the type of its entries before deleting it.', 409, $error);
        }
        if ($delete->rowCount() !== 1) {
            throw new RuntimeException('This entry type has changed. Refresh the Dossier and try again.', 409);
        }
    }

    public function browse(string $section, string $query, int $page, ?int $parentId = null): array
    {
        $types = $this->entryTypes();
        $sections = ['all' => 'All entries'];
        foreach ($types as $key => $type) {
            $sections[$key] = match ($key) {
                'abbreviation' => 'Abbreviations',
                'reference' => 'Reference notes',
                default => $type['name'],
            };
        }
        $sections['archive'] = 'Archive';
        $section = isset($sections[$section]) ? $section : 'all';
        $query = mb_substr(trim($query), 0, 160);
        $archived = $section === 'archive';
        $path = $parentId === null ? [] : $this->ancestry($parentId);
        if ($parentId !== null) {
            $pathArchived = count(array_filter($path, static fn (array $entry): bool => $entry['archived_at'] !== null)) > 0;
            if ($path === [] || $pathArchived !== $archived) {
                throw new RuntimeException('This Dossier entry could not be found.', 404);
            }
        }

        $tree = self::LIVE_TREE;
        $conditions = [];
        $parameters = [];
        if ($parentId !== null && $query !== '') {
            $tree .= ', dossier_scope (id) AS (
                SELECT id FROM hub_dossier_entries WHERE parent_id = ?
                UNION ALL
                SELECT child.id FROM hub_dossier_entries child JOIN dossier_scope subtree ON child.parent_id = subtree.id
            )';
            $conditions[] = 'e.id IN (SELECT id FROM dossier_scope)';
            $parameters[] = $parentId;
        } elseif ($parentId !== null) {
            $conditions[] = 'e.parent_id = ?';
            $parameters[] = $parentId;
        }

        if ($archived && $parentId === null && $query === '') {
            $conditions[] = 'e.archived_at IS NOT NULL AND ' . self::LIVE_PARENT;
        } elseif ($archived && $query !== '') {
            $conditions[] = 'e.id NOT IN (SELECT id FROM dossier_live)';
        } elseif (!$archived && $query === '' && ($parentId !== null || $section === 'all')) {
            $conditions[] = 'e.archived_at IS NULL';
            if ($parentId === null) $conditions[] = 'e.parent_id IS NULL';
        } elseif (!$archived) {
            $conditions[] = 'e.id IN (SELECT id FROM dossier_live)';
        }
        if (isset($types[$section])) {
            $conditions[] = 'e.entry_type = ?';
            $parameters[] = $section;
        }
        if ($query !== '') {
            $pattern = '%' . strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "(LOWER(e.title) LIKE ? ESCAPE '!' OR LOWER(e.expansion) LIKE ? ESCAPE '!' OR LOWER(e.body) LIKE ? ESCAPE '!')";
            array_push($parameters, $pattern, $pattern, $pattern);
        }
        $where = implode(' AND ', $conditions);
        $count = $this->db->prepare("$tree SELECT COUNT(*) FROM hub_dossier_entries e WHERE $where");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $order = $archived && $parentId === null ? 'e.archived_at DESC, e.id DESC' : 'e.title, e.expansion, e.id';
        $childVisibility = $archived ? '' : 'AND child.archived_at IS NULL';
        $canRestore = $archived && $parentId === null ? '(e.archived_at IS NOT NULL AND ' . self::LIVE_PARENT . ')' : '0';
        $entries = $this->db->prepare(
            "$tree SELECT e.id, e.entry_type, e.title, e.expansion, e.body, e.version, e.parent_id, parent.title AS parent_title,
                   parent.id IN (SELECT id FROM dossier_live) AS parent_is_live, $canRestore AS can_restore,
                   (SELECT COUNT(*) FROM hub_dossier_entries child WHERE child.parent_id = e.id $childVisibility) AS child_count
             FROM hub_dossier_entries e LEFT JOIN hub_dossier_entries parent ON parent.id = e.parent_id
             WHERE $where ORDER BY $order LIMIT " . self::PAGE_SIZE . " OFFSET $offset"
        );
        $entries->execute($parameters);
        return [
            'section' => $section,
            'sections' => $sections,
            'types' => $types,
            'path' => $path,
            'query' => $query,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'entries' => $entries->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    public function save(?int $id, array $input, int $actorId): int
    {
        $type = self::field($input, 'entry_type');
        if (!isset($this->entryTypes()[$type])) {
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
        if (($type === 'reference' && $body === '') || mb_strlen($body) > 8000) {
            throw new InvalidArgumentException('Enter a note of up to 8,000 characters.');
        }

        $values = [$type, $title, $expansion, $body, $actorId];
        if ($id === null) {
            $parent = $input['parent_id'] ?? '';
            $parentId = $parent === '' ? null : filter_var($parent, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parentId === false) throw new InvalidArgumentException('Choose a valid parent entry.');

            $insert = function () use ($parentId, $values, $actorId): int {
                $this->db->prepare(
                    'INSERT INTO hub_dossier_entries (parent_id, entry_type, title, expansion, body, updated_by_user_id, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([$parentId, ...$values, $actorId]);
                return (int) $this->db->lastInsertId();
            };
            return $parentId === null ? $insert() : $this->changeInBranch($parentId, false, $insert);
        }

        $version = self::version($input);
        $this->changeInBranch($id, false, function () use ($values, $id, $version): void {
            $update = $this->db->prepare(
                'UPDATE hub_dossier_entries
                 SET entry_type = ?, title = ?, expansion = ?, body = ?, updated_by_user_id = ?,
                     updated_at = CURRENT_TIMESTAMP, version = version + 1
                 WHERE id = ? AND version = ? AND archived_at IS NULL'
            );
            $update->execute([...$values, $id, $version]);
            self::requireChanged($update->rowCount());
        });
        return $id;
    }

    public function setArchived(int $id, array $input, bool $archived, int $actorId): void
    {
        $version = self::version($input);
        $this->changeInBranch($id, !$archived, function () use ($id, $archived, $actorId, $version): void {
            $timestamp = $archived ? 'CURRENT_TIMESTAMP' : 'NULL';
            $visibility = $archived ? 'archived_at IS NULL' : 'archived_at IS NOT NULL';
            $update = $this->db->prepare(
                "UPDATE hub_dossier_entries SET archived_at = $timestamp, updated_by_user_id = ?,
                     updated_at = CURRENT_TIMESTAMP, version = version + 1
                 WHERE id = ? AND version = ? AND $visibility"
            );
            $update->execute([$actorId, $id, $version]);
            self::requireChanged($update->rowCount());
        });
    }

    public function deleteEntry(int $id, array $input): void
    {
        $version = self::version($input);
        try {
            $this->changeInBranch($id, false, function () use ($id, $version): void {
                $delete = $this->db->prepare('DELETE FROM hub_dossier_entries WHERE id = ? AND version = ? AND archived_at IS NULL');
                $delete->execute([$id, $version]);
                self::requireChanged($delete->rowCount());
            });
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000') throw $error;
            throw new RuntimeException('This entry still contains nested entries. Delete those entries first.', 409, $error);
        }
    }

    private function ancestry(int $id): array
    {
        $query = $this->db->prepare(
            'WITH RECURSIVE dossier_path (id, parent_id, hops) AS (
                SELECT id, parent_id, 0 FROM hub_dossier_entries WHERE id = ?
                UNION ALL
                SELECT parent.id, parent.parent_id, path.hops + 1
                FROM hub_dossier_entries parent JOIN dossier_path path ON parent.id = path.parent_id
            )
            SELECT e.id, e.entry_type, e.title, e.expansion, e.body, e.archived_at
            FROM dossier_path path JOIN hub_dossier_entries e ON e.id = path.id ORDER BY path.hops DESC'
        );
        $query->execute([$id]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function changeInBranch(int $id, bool $restoring, callable $change): mixed
    {
        // Parent links are immutable. Lock ancestors in ID order so archiving
        // a parent and saving below it cannot pass the same visibility check.
        $ids = array_column($this->ancestry($id), 'id');
        if ($ids === []) throw new RuntimeException('This Dossier entry could not be found.', 409);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $this->db->beginTransaction();
        try {
            $lock = $this->db->prepare("SELECT id, archived_at FROM hub_dossier_entries WHERE id IN ($placeholders) ORDER BY id FOR UPDATE");
            $lock->execute($ids);
            $locked = $lock->fetchAll(PDO::FETCH_ASSOC);
            if (count($locked) !== count($ids)) throw new RuntimeException('This Dossier entry could not be found.', 409);
            foreach ($locked as $row) {
                if ($row['archived_at'] !== null && (!$restoring || (int) $row['id'] !== $id)) {
                    throw new RuntimeException('Restore the archived entry or its parent before making changes.', 409);
                }
            }
            $result = $change();
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private static function requireChanged(int $rows): void
    {
        if ($rows !== 1) throw new RuntimeException('This entry has changed. Refresh the Dossier and try again.', 409);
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
