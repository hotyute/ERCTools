<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/HubIcon.php';
require_once __DIR__ . '/DossierFields.php';

final class DossierRepository
{
    private const PAGE_SIZE = 24;
    private const LIVE_TREE = 'WITH RECURSIVE dossier_live (id, root_is_dossier) AS (
        SELECT id, is_dossier FROM hub_dossier_entries WHERE parent_id IS NULL AND archived_at IS NULL
        UNION ALL
        SELECT child.id, live.root_is_dossier FROM hub_dossier_entries child JOIN dossier_live live ON child.parent_id = live.id
        WHERE child.archived_at IS NULL
    )';
    private const LIVE_PARENT = '(e.parent_id IS NULL OR e.parent_id IN (SELECT id FROM dossier_live))';
    // Older root papers also had is_tab=1. Keep the ones that actually contain files as tabs.
    private const FILE_TAB = "(e.is_dossier = 0 AND e.is_tab = 1 AND (e.parent_id IS NOT NULL OR e.entry_type = 'section'
        OR EXISTS (SELECT 1 FROM hub_dossier_entries contents WHERE contents.parent_id = e.id)))";

    public function __construct(private readonly PDO $db)
    {
    }

    public function dossiers(): array
    {
        return $this->db->query('SELECT id, title, body FROM hub_dossier_entries
            WHERE is_dossier = 1 AND parent_id IS NULL AND archived_at IS NULL ORDER BY title, id')->fetchAll(PDO::FETCH_ASSOC);
    }

    public function entryTypes(): array
    {
        $statement = $this->db->query(
            "SELECT type_key, name, icon_name, version, fields_json FROM hub_dossier_entry_types
             ORDER BY CASE type_key WHEN 'section' THEN 0 WHEN 'abbreviation' THEN 1 WHEN 'reference' THEN 2 ELSE 3 END, name, type_key"
        );
        $types = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $schema = DossierFields::schema($row['fields_json']);
            unset($row['fields_json']);
            $types[$row['type_key']] = $row + $schema;
        }
        return $types;
    }

    public function saveType(?string $key, array $input): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', self::field($input, 'name')) ?? '');
        $icon = self::field($input, 'icon_name');
        if ($name === '' || mb_strlen($name) > 64) {
            throw new InvalidArgumentException('Enter an entry type name of up to 64 characters.');
        }
        if (in_array(mb_strtolower($name), ['all entries', 'sections', 'abbreviations', 'reference notes', 'archive'], true)) {
            throw new InvalidArgumentException('An entry type with that name already exists.');
        }
        if (!HubIcon::has($icon)) {
            throw new InvalidArgumentException('Choose an icon from the Icon Picker.');
        }

        $version = $key === null ? null : self::version($input);
        $existing = null;
        if ($key !== null) {
            $find = $this->db->prepare("SELECT fields_json FROM hub_dossier_entry_types WHERE type_key = ? AND type_key LIKE 'custom-%' AND version = ?");
            $find->execute([$key, $version]);
            $existing = $find->fetch(PDO::FETCH_ASSOC);
            if (!$existing) throw new RuntimeException('This entry type has changed. Refresh the Dossier and try again.', 409);
        }
        $schema = DossierFields::configure($input, DossierFields::schema($existing['fields_json'] ?? null));
        $schemaJson = json_encode($schema, JSON_THROW_ON_ERROR);
        try {
            if ($key === null) {
                $key = 'custom-' . bin2hex(random_bytes(8));
                $this->db->prepare('INSERT INTO hub_dossier_entry_types (type_key, name, icon_name, fields_json) VALUES (?, ?, ?, ?)')
                    ->execute([$key, $name, $icon, $schemaJson]);
            } else {
                $update = $this->db->prepare(
                    "UPDATE hub_dossier_entry_types SET name = ?, icon_name = ?, fields_json = ?, version = version + 1
                     WHERE type_key = ? AND type_key LIKE 'custom-%' AND version = ?"
                );
                $update->execute([$name, $icon, $schemaJson, $key, $version]);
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

    public function browse(string $section, string $query, int $page, ?int $parentId = null, bool $general = false): array
    {
        $types = $this->entryTypes();
        $sections = ['all' => 'All entries'];
        foreach ($types as $key => $type) {
            $sections[$key] = match ($key) {
                'section' => 'Sections',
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
        $dossierId = empty($path[0]['is_dossier']) ? null : (int) $path[0]['id'];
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
            $conditions[] = 'e.parent_id = ? AND e.is_tab = 0';
            $parameters[] = $parentId;
        }

        if ($archived && $parentId === null && $query === '') {
            $conditions[] = 'e.archived_at IS NOT NULL AND ' . self::LIVE_PARENT;
        } elseif ($archived && $query !== '') {
            $conditions[] = 'e.id NOT IN (SELECT id FROM dossier_live)';
        } elseif (!$archived && $query === '' && ($parentId !== null || $section === 'all')) {
            $conditions[] = 'e.archived_at IS NULL';
            if ($parentId === null) $conditions[] = 'e.parent_id IS NULL AND e.is_dossier = 0 AND NOT ' . self::FILE_TAB;
        } elseif (!$archived) {
            $scope = $general && $parentId === null ? ' WHERE root_is_dossier = 0' : '';
            $conditions[] = "e.id IN (SELECT id FROM dossier_live$scope)";
        }
        if (isset($types[$section])) {
            $conditions[] = 'e.entry_type = ?';
            if ($section === 'section') $conditions[] = 'e.is_dossier = 0';
            $parameters[] = $section;
        }
        if ($query !== '') {
            $pattern = '%' . strtr(mb_strtolower($query), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = "(LOWER(e.title) LIKE ? ESCAPE '!' OR LOWER(e.expansion) LIKE ? ESCAPE '!'
                OR LOWER(e.body) LIKE ? ESCAPE '!' OR LOWER(e.field_search) LIKE ? ESCAPE '!')";
            array_push($parameters, $pattern, $pattern, $pattern, $pattern);
        }
        $where = implode(' AND ', $conditions);
        $count = $this->db->prepare("$tree SELECT COUNT(*) FROM hub_dossier_entries e WHERE $where");
        $count->execute($parameters);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * self::PAGE_SIZE;
        $order = match (true) {
            $archived && $parentId === null => 'e.archived_at DESC, e.id DESC',
            !$archived && $section === 'all' && $query === '' => 'e.id DESC',
            default => 'e.title, e.expansion, e.id',
        };
        $childVisibility = $archived ? '' : 'AND child.archived_at IS NULL';
        $canRestore = $archived && $parentId === null ? '(e.archived_at IS NOT NULL AND ' . self::LIVE_PARENT . ')' : '0';
        $fileTab = self::FILE_TAB;
        $entries = $this->db->prepare(
            "$tree SELECT e.id, e.entry_type, e.title, e.expansion, e.body, e.field_values_json, e.version, e.parent_id,
                   e.is_tab, e.is_dossier, $fileTab AS is_file, parent.title AS parent_title,
                   parent.id IN (SELECT id FROM dossier_live) AS parent_is_live, $canRestore AS can_restore,
                   (SELECT COUNT(*) FROM hub_dossier_entries child WHERE child.parent_id = e.id $childVisibility) AS child_count
             FROM hub_dossier_entries e LEFT JOIN hub_dossier_entries parent ON parent.id = e.parent_id
             WHERE $where ORDER BY $order LIMIT " . self::PAGE_SIZE . " OFFSET $offset"
        );
        $entries->execute($parameters);
        $records = array_map(static fn (array $entry): array => self::withAnswers($entry, $types), $entries->fetchAll(PDO::FETCH_ASSOC));
        $current = null;
        $siblings = [];
        $tabs = [];
        $rootTabs = $archived ? [] : $this->fileTabs($dossierId, 'live');
        if ($path !== []) {
            $current = self::withAnswers($path[array_key_last($path)], $types);
            $ancestors = array_slice($path, 0, -1);
            $parentArchived = (bool) array_filter($ancestors, static fn (array $entry): bool => $entry['archived_at'] !== null);
            $current['parent_title'] = $path[count($path) - 2]['title'] ?? null;
            $current['can_restore'] = $current['archived_at'] !== null && !$parentArchived;
            $within = $current['parent_id'] === null ? null : (int) $current['parent_id'];
            $siblings = $within === $dossierId && !$archived ? $rootTabs
                : $this->fileTabs($within, $archived ? ($parentArchived ? 'all' : 'archived') : 'live');
            $tabs = !$archived && $parentId === $dossierId ? $rootTabs : $this->fileTabs($parentId, $archived ? 'all' : 'live');
        }
        return [
            'section' => $section,
            'sections' => $sections,
            'types' => $types,
            'path' => $path,
            'current' => $current,
            'dossier_id' => $dossierId,
            'root_tabs' => $rootTabs,
            'siblings' => $siblings,
            'tabs' => $tabs,
            'query' => $query,
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'entries' => $records,
        ];
    }

    private function fileTabs(?int $parentId, string $visibility): array
    {
        $parent = $parentId === null ? 'e.parent_id IS NULL' : 'e.parent_id = ?';
        $filter = match ($visibility) {
            'live' => ' AND archived_at IS NULL',
            'archived' => ' AND archived_at IS NOT NULL',
            default => '',
        };
        $query = $this->db->prepare("SELECT e.id, e.title FROM hub_dossier_entries e WHERE $parent AND "
            . self::FILE_TAB . "$filter ORDER BY e.title, e.id");
        $query->execute($parentId === null ? [] : [$parentId]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public function filingTabs(): array
    {
        $rows = $this->db->query(self::LIVE_TREE . ' SELECT e.id, e.parent_id, e.title, e.is_dossier, ' . self::FILE_TAB . ' AS is_file
            FROM dossier_live live JOIN hub_dossier_entries e ON e.id = live.id ORDER BY e.title, e.id');
        $children = [];
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $children[(int) $row['parent_id']][] = $row;
        }
        $tabs = [];
        $collect = static function (int $parent, string $path) use (&$collect, &$tabs, $children): void {
            foreach ($children[$parent] ?? [] as $entry) {
                $label = ($parent === 0 && !$entry['is_dossier'] ? 'General / ' : $path) . $entry['title'];
                if ($entry['is_file'] || $entry['is_dossier']) $tabs[(int) $entry['id']] = $label;
                $collect((int) $entry['id'], $label . ' / ');
            }
        };
        $collect(0, '');
        return $tabs;
    }

    private static function withAnswers(array $entry, array $types): array
    {
        $entry['fields'] = DossierFields::display(
            $types[$entry['entry_type']]['fields'] ?? [], DossierFields::answers($entry['field_values_json'])
        );
        unset($entry['field_values_json']);
        return $entry;
    }

    public function save(?int $id, array $input, int $actorId): int
    {
        $type = self::field($input, 'entry_type');
        $abbreviation = $type === 'abbreviation';
        $title = self::field($input, 'title');
        $expansion = $abbreviation ? self::field($input, 'expansion') : null;
        if ($title === '' || mb_strlen($title) > ($abbreviation ? 40 : 160)) {
            throw new InvalidArgumentException($abbreviation
                ? 'Enter an abbreviation of up to 40 characters.'
                : 'Enter a title of up to 160 characters.');
        }
        if ($abbreviation && ($expansion === '' || mb_strlen($expansion) > 200)) {
            throw new InvalidArgumentException('Enter the meaning in up to 200 characters.');
        }
        $isTab = null;
        if (isset($input['is_tab'])) {
            $isTab = filter_var($input['is_tab'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($isTab === null) throw new InvalidArgumentException('Choose whether to show this entry as a tab.');
            $isTab = (int) $isTab;
        }
        if ($type === 'section') $isTab = 1;
        $isDossier = null;
        if (array_key_exists('is_dossier', $input)) {
            $isDossier = filter_var($input['is_dossier'], FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($isDossier === null) throw new InvalidArgumentException('Choose whether to create a dossier.');
        }
        $refiling = $id !== null && array_key_exists('file_parent_id', $input);
        $parent = $id === null ? ($input['parent_id'] ?? '') : ($input['file_parent_id'] ?? '');
        $parentId = $parent === '' ? null : filter_var($parent, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($parentId === false) throw new InvalidArgumentException('Choose a valid filing location.');
        if ($isDossier && ($type !== 'section' || $parentId !== null)) {
            throw new InvalidArgumentException('Create dossiers on the shelf.');
        }
        $version = $id === null ? null : self::version($input);
        return $this->changeInBranch($id ?? $parentId, false, function () use ($input, $id, $version, $parentId, $refiling, $isTab, $isDossier, $type, $title, $expansion, $actorId): int {
            $typeQuery = $this->db->prepare('SELECT fields_json, version FROM hub_dossier_entry_types WHERE type_key = ? FOR UPDATE');
            $typeQuery->execute([$type]);
            $entryType = $typeQuery->fetch(PDO::FETCH_ASSOC);
            if (!$entryType) throw new InvalidArgumentException('Choose an entry type.');
            if (isset($input['type_version']) && self::version(['version' => $input['type_version']]) !== (int) $entryType['version']) {
                throw new RuntimeException('The entry type fields have changed. Refresh the Dossier and try again.', 409);
            }
            $previous = [];
            if ($id !== null) {
                $find = $this->db->prepare('SELECT body, field_values_json, is_dossier FROM hub_dossier_entries WHERE id = ? AND version = ?');
                $find->execute([$id, $version]);
                $previous = $find->fetch(PDO::FETCH_ASSOC);
                if (!$previous) self::requireChanged(0);
                if (($isDossier !== null && $isDossier !== (bool) $previous['is_dossier'])
                    || ($previous['is_dossier'] && ($type !== 'section' || $parentId !== null))) {
                    throw new InvalidArgumentException('Dossiers stay on the shelf.');
                }
            }
            $body = array_key_exists('body', $input) ? self::field($input, 'body') : ($previous['body'] ?? '');
            if (($type === 'reference' && $body === '') || mb_strlen($body) > 8000) {
                throw new InvalidArgumentException('Enter a note of up to 8,000 characters.');
            }
            $fields = DossierFields::schema($entryType['fields_json'])['fields'];
            $answers = DossierFields::saveAnswers($fields, $input['fields'] ?? [], DossierFields::answers($previous['field_values_json'] ?? null));
            $answerJson = $answers ? json_encode($answers, JSON_THROW_ON_ERROR) : null;
            $values = [$type, $title, $expansion, $body, $answerJson, DossierFields::searchText($answers), $actorId];
            if ($id === null) {
                $this->db->prepare(
                    'INSERT INTO hub_dossier_entries (parent_id, is_tab, is_dossier, entry_type, title, expansion, body, field_values_json, field_search,
                         updated_by_user_id, created_by_user_id)
                     VALUES (?, COALESCE(?, 1), ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$parentId, $isTab, (int) $isDossier, ...$values, $actorId]);
                return (int) $this->db->lastInsertId();
            }
            $update = $this->db->prepare(
                'UPDATE hub_dossier_entries
                 SET entry_type = ?, title = ?, expansion = ?, body = ?, field_values_json = ?, field_search = ?, updated_by_user_id = ?,
                     parent_id = CASE WHEN ? THEN ? ELSE parent_id END,
                     is_tab = COALESCE(?, is_tab), updated_at = CURRENT_TIMESTAMP, version = version + 1
                 WHERE id = ? AND version = ? AND archived_at IS NULL'
            );
            $update->execute([...$values, (int) $refiling, $parentId, $isTab, $id, $version]);
            self::requireChanged($update->rowCount());
            return $id;
        }, $refiling ? $parentId : null);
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
        $fileTab = self::FILE_TAB;
        $query = $this->db->prepare(
            "WITH RECURSIVE dossier_path (id, parent_id, hops) AS (
                SELECT id, parent_id, 0 FROM hub_dossier_entries WHERE id = ?
                UNION ALL
                SELECT parent.id, parent.parent_id, path.hops + 1
                FROM hub_dossier_entries parent JOIN dossier_path path ON parent.id = path.parent_id
            )
            SELECT e.id, e.parent_id, e.is_tab, e.is_dossier, $fileTab AS is_file, e.entry_type, e.title, e.expansion, e.body, e.field_values_json, e.version, e.archived_at
            FROM dossier_path path JOIN hub_dossier_entries e ON e.id = path.id ORDER BY path.hops DESC"
        );
        $query->execute([$id]);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    private function changeInBranch(?int $id, bool $restoring, callable $change, ?int $destinationId = null): mixed
    {
        $branch = $id === null ? [] : $this->ancestry($id);
        $destination = $destinationId === null ? [] : $this->ancestry($destinationId);
        if ($id !== null && $branch === []) throw new RuntimeException('This Dossier entry could not be found.', 409);
        if ($destinationId !== null && $destination === []) throw new RuntimeException('The filing location could not be found.', 409);
        $expected = [...$branch, ...$destination];
        $ids = array_values(array_unique(array_column($expected, 'id')));
        $this->db->beginTransaction();
        try {
            if ($ids !== []) {
                // Lock both branches in the same order for filing, edits and archive changes.
                $placeholders = implode(', ', array_fill(0, count($ids), '?'));
                $lock = $this->db->prepare("SELECT id, parent_id, archived_at FROM hub_dossier_entries WHERE id IN ($placeholders) ORDER BY id FOR UPDATE");
                $lock->execute($ids);
                $locked = array_column($lock->fetchAll(PDO::FETCH_ASSOC), null, 'id');
                if (count($locked) !== count($ids)) throw new RuntimeException('This Dossier entry could not be found.', 409);
                foreach ($expected as $row) {
                    if ($locked[$row['id']]['parent_id'] !== $row['parent_id']) {
                        throw new RuntimeException('The filing location has changed. Refresh the Dossier and try again.', 409);
                    }
                }
                foreach ($locked as $row) {
                    if ($row['archived_at'] !== null && (!$restoring || (int) $row['id'] !== $id)) {
                        throw new RuntimeException('Restore the archived entry or its parent before making changes.', 409);
                    }
                }
            }
            if ($destinationId !== null && in_array($id, array_map('intval', array_column($destination, 'id')), true)) {
                throw new InvalidArgumentException('Choose a filing location outside this entry.');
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
