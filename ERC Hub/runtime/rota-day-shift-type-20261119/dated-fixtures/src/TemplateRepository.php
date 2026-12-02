<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class TemplateRepository
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function overview(array $actor, bool $includeArchived = false): array
    {
        $canManage = $this->canManage($actor);
        $status = $includeArchived ? 'archived' : 'active';
        $statement = $this->db->prepare(
            "SELECT t.id, t.title, t.purpose, t.content, t.category, t.sort_order, t.colour, t.tags_json,
                    t.status, t.owner_user_id, t.version, t.use_count,
                    DATE_FORMAT(t.last_used_at, '%Y-%m-%dT%H:%i:%sZ') AS last_used_at,
                    DATE_FORMAT(t.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(t.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(owner.display_name, ''), owner.username, 'Former account') AS owner_name,
                    CASE WHEN favourite.user_id IS NULL THEN 0 ELSE 1 END AS is_favourite
             FROM hub_wording_templates t
             LEFT JOIN users owner ON owner.id = t.owner_user_id
             LEFT JOIN hub_wording_template_favourites favourite
                    ON favourite.template_id = t.id AND favourite.user_id = ?
             WHERE t.status = ?
             ORDER BY t.sort_order, t.id"
        );
        $statement->execute([(int) $actor['id'], $status]);
        $templates = array_map(
            fn (array $record): array => $this->normaliseTemplate($record, $actor),
            $statement->fetchAll()
        );

        $categoryStatus = $includeArchived ? 'archived' : 'active';
        $categoryStatement = $this->db->prepare(
            "SELECT c.id, c.name, c.is_default, c.sort_order, c.created_by_user_id, COUNT(t.id) AS template_count
             FROM hub_wording_template_categories c
             LEFT JOIN hub_wording_templates t ON t.category = c.name AND t.status = ?
             GROUP BY c.id, c.name, c.is_default, c.sort_order, c.created_by_user_id
             HAVING ? = 'active' OR COUNT(t.id) > 0
             ORDER BY c.sort_order, c.id"
        );
        $categoryStatement->execute([$categoryStatus, $categoryStatus]);
        $categoryRows = $categoryStatement->fetchAll();
        $canDeleteCategory = $canManage && count($categoryRows) > 1;
        $stats = $this->db->prepare(
            "SELECT
                SUM(status = 'active') AS active_count,
                SUM(status = 'archived') AS archived_count,
                (SELECT COUNT(*) FROM hub_wording_template_categories) AS category_count,
                COALESCE(SUM(CASE WHEN status = 'active' THEN use_count ELSE 0 END), 0) AS use_count,
                (SELECT COUNT(*) FROM hub_wording_template_favourites WHERE user_id = ?) AS favourite_count
             FROM hub_wording_templates"
        );
        $stats->execute([(int) $actor['id']]);
        $summary = $stats->fetch() ?: [];

        return [
            'templates' => $templates,
            'categories' => array_map(static fn (array $row): array => [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'sort_order' => (int) $row['sort_order'],
                'count' => (int) $row['template_count'],
                'is_default' => (bool) $row['is_default'],
                'can_rename' => $canManage,
                'can_delete' => $canDeleteCategory,
            ], $categoryRows),
            'stats' => [
                'active' => (int) ($summary['active_count'] ?? 0),
                'archived' => (int) ($summary['archived_count'] ?? 0),
                'categories' => (int) ($summary['category_count'] ?? 0),
                'uses' => (int) ($summary['use_count'] ?? 0),
                'favourites' => (int) ($summary['favourite_count'] ?? 0),
            ],
            'view' => $includeArchived ? 'archived' : 'active',
            'can_manage' => $canManage,
        ];
    }

    public function detail(int $id, array $actor): array
    {
        $template = $this->template($id, $actor);
        $statement = $this->db->prepare(
            "SELECT v.id, v.version_no, v.title, v.purpose, v.content, v.category,
                    v.colour, v.tags_json, v.change_summary, v.editor_name,
                    DATE_FORMAT(v.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
             FROM hub_wording_template_versions v
             WHERE v.template_id = ? ORDER BY v.version_no DESC, v.id DESC"
        );
        $statement->execute([$id]);
        $versions = array_map(static function (array $version): array {
            $decoded = json_decode((string) ($version['tags_json'] ?? '[]'), true);
            $version['id'] = (int) $version['id'];
            $version['version_no'] = (int) $version['version_no'];
            $version['tags'] = is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
            unset($version['tags_json']);
            return $version;
        }, $statement->fetchAll());
        return ['template' => $template, 'versions' => $versions];
    }

    public function create(array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $data = $this->normalisePayload($payload);
        $actorId = (int) $actor['id'];
        $this->db->beginTransaction();
        try {
            $this->ensureCategory($data['category'], $actorId);
            $sortOrder = $this->nextSortOrder($data['category']);
            $this->db->prepare(
                "INSERT INTO hub_wording_templates
                    (title, purpose, content, category, sort_order, colour, tags_json, status,
                     owner_user_id, created_by_user_id, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'active', ?, ?, ?)"
            )->execute([
                $data['title'], $data['purpose'], $data['content'], $data['category'],
                $sortOrder, $data['colour'], $data['tags_json'], $actorId, $actorId, $actorId,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->insertVersion($id, 1, $data, 'Created template', $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->template($id, $actor);
    }

    public function update(int $id, array $payload, array $actor): array
    {
        $data = $this->normalisePayload($payload);
        $expectedVersion = max(0, (int) ($payload['expected_version'] ?? 0));
        $this->db->beginTransaction();
        try {
            $existing = $this->lockedTemplate($id);
            $this->assertCanManage($actor);
            if ($expectedVersion > 0 && (int) $existing['version'] !== $expectedVersion) {
                throw new RuntimeException('This template changed after you opened it. Reopen it before saving your version.');
            }
            $this->ensureCategory($data['category'], (int) $actor['id']);
            $version = (int) $existing['version'] + 1;
            $sortOrder = strcasecmp((string) $existing['category'], $data['category']) === 0
                ? (int) $existing['sort_order']
                : $this->nextSortOrder($data['category']);
            $this->db->prepare(
                'UPDATE hub_wording_templates
                 SET title = ?, purpose = ?, content = ?, category = ?, colour = ?, tags_json = ?,
                     sort_order = ?, version = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([
                $data['title'], $data['purpose'], $data['content'], $data['category'],
                $data['colour'], $data['tags_json'], $sortOrder, $version, (int) $actor['id'], $id,
            ]);
            $this->insertVersion($id, $version, $data, 'Updated wording or card details', $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->template($id, $actor);
    }

    public function setArchived(int $id, bool $archived, array $actor): array
    {
        $existing = $this->template($id, $actor);
        $this->assertCanManage($actor);
        $this->db->prepare(
            'UPDATE hub_wording_templates
             SET status = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute([$archived ? 'archived' : 'active', (int) $actor['id'], $id]);
        return $this->template($id, $actor);
    }

    public function duplicate(int $id, array $actor): array
    {
        $source = $this->template($id, $actor);
        return $this->create([
            'title' => $source['title'] === '' ? '' : mb_strimwidth('Copy of ' . (string) $source['title'], 0, 120, '…'),
            'purpose' => $source['purpose'],
            'content' => $source['content'],
            'category' => $source['category'],
            'colour' => $source['colour'],
            'tags' => $source['tags'],
        ], $actor);
    }

    public function setFavourite(int $id, bool $favourite, array $actor): bool
    {
        $this->template($id, $actor);
        if ($favourite) {
            $this->db->prepare(
                'INSERT IGNORE INTO hub_wording_template_favourites (template_id, user_id) VALUES (?, ?)'
            )->execute([$id, (int) $actor['id']]);
        } else {
            $this->db->prepare(
                'DELETE FROM hub_wording_template_favourites WHERE template_id = ? AND user_id = ?'
            )->execute([$id, (int) $actor['id']]);
        }
        return $favourite;
    }

    public function recordUse(int $id, array $actor): array
    {
        $template = $this->template($id, $actor);
        if ($template['status'] !== 'active') {
            throw new InvalidArgumentException('Restore this template before using it.');
        }
        $this->db->prepare(
            'UPDATE hub_wording_templates
             SET use_count = use_count + 1, last_used_at = CURRENT_TIMESTAMP, last_used_by_user_id = ?
             WHERE id = ?'
        )->execute([(int) $actor['id'], $id]);
        return ['content' => (string) $template['content'], 'use_count' => (int) $template['use_count'] + 1];
    }

    public function createCategory(string $rawName, array $actor): array
    {
        $this->assertCanManage($actor);
        $name = $this->singleLine($rawName, 60);
        if ($name === '') {
            throw new InvalidArgumentException('Give the category a name.');
        }
        $existing = $this->db->prepare(
            'SELECT id FROM hub_wording_template_categories WHERE name = ? LIMIT 1'
        );
        $existing->execute([$name]);
        if ($existing->fetchColumn() !== false) {
            throw new InvalidArgumentException('That template category already exists.');
        }
        $order = $this->nextCategoryOrder();
        try {
            $this->db->prepare(
                'INSERT INTO hub_wording_template_categories (name, sort_order, created_by_user_id)
                 VALUES (?, ?, ?)'
            )->execute([$name, $order, (int) $actor['id']]);
        } catch (Throwable $throwable) {
            if ((string) $throwable->getCode() === '23000') {
                throw new InvalidArgumentException('That template category already exists.');
            }
            throw $throwable;
        }
        return [
            'id' => (int) $this->db->lastInsertId(),
            'name' => $name,
            'sort_order' => $order,
            'count' => 0,
            'is_default' => false,
            'can_rename' => true,
            'can_delete' => true,
        ];
    }

    public function renameCategory(int $id, string $rawName, array $actor): array
    {
        $this->assertCanManage($actor);
        $name = $this->singleLine($rawName, 60);
        if ($name === '') {
            throw new InvalidArgumentException('Give the category a name.');
        }

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT id, name, is_default, sort_order FROM hub_wording_template_categories WHERE id = ? FOR UPDATE'
            );
            $statement->execute([$id]);
            $category = $statement->fetch();
            if (!$category) {
                throw new InvalidArgumentException('That template category could not be found.');
            }
            $oldName = (string) $category['name'];
            if ($oldName !== $name) {
                $duplicate = $this->db->prepare(
                    'SELECT id FROM hub_wording_template_categories WHERE name = ? AND id <> ? LIMIT 1'
                );
                $duplicate->execute([$name, $id]);
                if ($duplicate->fetchColumn() !== false) {
                    throw new InvalidArgumentException('That template category already exists.');
                }
                $this->db->prepare(
                    'UPDATE hub_wording_template_categories SET name = ? WHERE id = ?'
                )->execute([$name, $id]);
                $this->db->prepare(
                    'UPDATE hub_wording_templates SET category = ?, updated_at = CURRENT_TIMESTAMP WHERE category = ?'
                )->execute([$name, $oldName]);
                // A category rename is not a wording edit. Keep existing versions
                // pointing at the new category so restoring one cannot recreate it.
                $this->db->prepare(
                    'UPDATE hub_wording_template_versions SET category = ? WHERE category = ?'
                )->execute([$name, $oldName]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ((string) $throwable->getCode() === '23000') {
                throw new InvalidArgumentException('That template category already exists.');
            }
            throw $throwable;
        }

        return [
            'id' => $id,
            'name' => $name,
            'old_name' => $oldName,
            'sort_order' => (int) $category['sort_order'],
            'is_default' => (bool) $category['is_default'],
            'can_rename' => true,
            'can_delete' => (int) $this->db->query('SELECT COUNT(*) FROM hub_wording_template_categories')->fetchColumn() > 1,
        ];
    }

    public function setCategoryColour(int $id, string $rawColour, array $actor): array
    {
        $this->assertCanManage($actor);
        $colour = strtoupper(trim($rawColour));
        if (!preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            throw new InvalidArgumentException('Choose a valid card colour.');
        }

        $this->db->beginTransaction();
        try {
            $categoryStatement = $this->db->prepare(
                'SELECT name FROM hub_wording_template_categories WHERE id = ? FOR UPDATE'
            );
            $categoryStatement->execute([$id]);
            $name = $categoryStatement->fetchColumn();
            if ($name === false) {
                throw new InvalidArgumentException('That template category could not be found.');
            }

            $cards = $this->db->prepare(
                'SELECT id, title, purpose, content, category, colour, tags_json, version
                 FROM hub_wording_templates WHERE category = ? ORDER BY id FOR UPDATE'
            );
            $cards->execute([(string) $name]);
            $records = $cards->fetchAll();
            $update = $this->db->prepare(
                'UPDATE hub_wording_templates
                 SET colour = ?, version = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            );
            $changed = 0;
            foreach ($records as $record) {
                if (strcasecmp((string) $record['colour'], $colour) === 0) {
                    continue;
                }
                $version = (int) $record['version'] + 1;
                $update->execute([$colour, $version, (int) $actor['id'], (int) $record['id']]);
                $this->insertVersion((int) $record['id'], $version, [
                    'title' => (string) $record['title'],
                    'purpose' => $record['purpose'],
                    'content' => (string) $record['content'],
                    'category' => (string) $record['category'],
                    'colour' => $colour,
                    'tags_json' => (string) $record['tags_json'],
                ], 'Changed category card colour', $actor);
                $changed++;
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return ['id' => $id, 'name' => (string) $name, 'colour' => $colour,
            'total_cards' => count($records), 'changed_cards' => $changed];
    }

    public function deleteCategory(int $id, int $destinationId, array $actor): array
    {
        $this->assertCanManage($actor);
        if ($destinationId < 1 || $destinationId === $id) {
            throw new InvalidArgumentException('Choose another category to keep the cards.');
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT id, name, is_default, created_by_user_id
                 FROM hub_wording_template_categories WHERE id = ? FOR UPDATE'
            );
            $statement->execute([$id]);
            $category = $statement->fetch();
            if (!$category) {
                throw new InvalidArgumentException('That template category could not be found.');
            }
            $name = (string) $category['name'];
            $destinationStatement = $this->db->prepare(
                'SELECT id, name, is_default FROM hub_wording_template_categories WHERE id = ? FOR UPDATE'
            );
            $destinationStatement->execute([$destinationId]);
            $destination = $destinationStatement->fetch();
            if (!$destination) {
                throw new InvalidArgumentException('The destination category no longer exists. Reload the board and choose another.');
            }
            $destinationName = (string) $destination['name'];

            $countStatement = $this->db->prepare(
                'SELECT COUNT(*) FROM hub_wording_templates WHERE category = ?'
            );
            $countStatement->execute([$name]);
            $cardCount = (int) $countStatement->fetchColumn();
            if ((bool) $category['is_default']) {
                $this->db->prepare(
                    'UPDATE hub_wording_template_categories SET is_default = 0 WHERE id = ?'
                )->execute([$id]);
                $this->db->prepare(
                    'UPDATE hub_wording_template_categories SET is_default = 1 WHERE id = ?'
                )->execute([$destinationId]);
            }
            if ($cardCount > 0) {
                $this->db->prepare(
                    'UPDATE hub_wording_templates
                     SET category = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE category = ?'
                )->execute([$destinationName, (int) $actor['id'], $name]);
                $this->db->prepare(
                    'UPDATE hub_wording_template_versions SET category = ? WHERE category = ?'
                )->execute([$destinationName, $name]);
            }
            $this->db->prepare('DELETE FROM hub_wording_template_categories WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'id' => $id,
            'name' => $name,
            'moved_cards' => $cardCount,
            'destination_category' => $destinationName,
            'default_category' => $this->defaultCategoryName(),
        ];
    }

    public function reorder(array $rawGroups, array $actor): array
    {
        $this->assertCanManage($actor);
        if ($rawGroups === [] || count($rawGroups) > 100) {
            throw new InvalidArgumentException('The template order was incomplete. Reload the board and try again.');
        }

        $groups = [];
        $requestedIds = [];
        $seenCategories = [];
        foreach ($rawGroups as $rawGroup) {
            if (!is_array($rawGroup)) {
                throw new InvalidArgumentException('The template order was not valid.');
            }
            $category = $this->singleLine((string) ($rawGroup['category'] ?? ''), 60);
            $categoryKey = mb_strtolower($category);
            if ($category === '' || isset($seenCategories[$categoryKey])) {
                throw new InvalidArgumentException('Each reordered category must be included once.');
            }
            $seenCategories[$categoryKey] = true;
            $ids = [];
            foreach (($rawGroup['ids'] ?? []) as $rawId) {
                $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($id === false || isset($requestedIds[$id])) {
                    throw new InvalidArgumentException('Each template must be included once in the new order.');
                }
                $ids[] = (int) $id;
                $requestedIds[(int) $id] = true;
            }
            $groups[] = ['category' => $category, 'ids' => $ids];
        }
        if ($requestedIds === []) {
            throw new InvalidArgumentException('Move at least one template before saving the order.');
        }

        $this->db->beginTransaction();
        try {
            $categoryPlaceholders = implode(',', array_fill(0, count($groups), '?'));
            $statement = $this->db->prepare(
                "SELECT id FROM hub_wording_templates
                 WHERE status = 'active' AND category IN ($categoryPlaceholders)
                 FOR UPDATE"
            );
            $statement->execute(array_column($groups, 'category'));
            $storedIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
            sort($storedIds, SORT_NUMERIC);
            $submittedIds = array_keys($requestedIds);
            sort($submittedIds, SORT_NUMERIC);
            if ($storedIds !== $submittedIds) {
                throw new RuntimeException('The template board changed while you were moving a card. Reload it and try again.');
            }

            $update = $this->db->prepare(
                "UPDATE hub_wording_templates
                 SET category = ?, sort_order = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ? AND status = 'active'"
            );
            foreach ($groups as $group) {
                foreach ($group['ids'] as $index => $id) {
                    $update->execute([
                        $group['category'], ($index + 1) * 100,
                        (int) $actor['id'], $id,
                    ]);
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->overview($actor);
    }

    public function reorderCategories(array $rawIds, array $actor): array
    {
        $this->assertCanManage($actor);
        if ($rawIds === [] || count($rawIds) > 100) {
            throw new InvalidArgumentException('The category order was incomplete. Reload the board and try again.');
        }
        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || isset($ids[(int) $id])) {
                throw new InvalidArgumentException('Each category must be included once in the new order.');
            }
            $ids[(int) $id] = true;
        }

        $this->db->beginTransaction();
        try {
            $storedIds = array_map('intval', $this->db->query(
                'SELECT id FROM hub_wording_template_categories FOR UPDATE'
            )->fetchAll(PDO::FETCH_COLUMN));
            $submittedIds = array_keys($ids);
            sort($storedIds, SORT_NUMERIC);
            sort($submittedIds, SORT_NUMERIC);
            if ($storedIds !== $submittedIds) {
                throw new RuntimeException('The categories changed while you were moving one. Reload the board and try again.');
            }
            $update = $this->db->prepare(
                'UPDATE hub_wording_template_categories SET sort_order = ? WHERE id = ?'
            );
            foreach (array_keys($ids) as $index => $id) {
                $update->execute([($index + 1) * 100, $id]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->overview($actor);
    }

    public function restoreVersion(int $id, int $versionNumber, array $actor): array
    {
        $this->db->beginTransaction();
        try {
            $existing = $this->lockedTemplate($id);
            $this->assertCanManage($actor);
            $statement = $this->db->prepare(
                'SELECT * FROM hub_wording_template_versions WHERE template_id = ? AND version_no = ? LIMIT 1'
            );
            $statement->execute([$id, $versionNumber]);
            $version = $statement->fetch();
            if (!$version) {
                throw new InvalidArgumentException('That saved version could not be found.');
            }
            $nextVersion = (int) $existing['version'] + 1;
            $data = [
                'title' => (string) $version['title'],
                'purpose' => $version['purpose'] === null ? null : (string) $version['purpose'],
                'content' => (string) $version['content'],
                'category' => (string) $version['category'],
                'colour' => (string) $version['colour'],
                'tags_json' => (string) $version['tags_json'],
            ];
            $this->ensureCategory($data['category'], (int) $actor['id']);
            $sortOrder = strcasecmp((string) $existing['category'], $data['category']) === 0
                ? (int) $existing['sort_order']
                : $this->nextSortOrder($data['category']);
            $this->db->prepare(
                'UPDATE hub_wording_templates
                 SET title = ?, purpose = ?, content = ?, category = ?, colour = ?, tags_json = ?,
                     sort_order = ?, version = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute([
                $data['title'], $data['purpose'], $data['content'], $data['category'],
                $data['colour'], $data['tags_json'], $sortOrder, $nextVersion, (int) $actor['id'], $id,
            ]);
            $this->insertVersion($id, $nextVersion, $data, 'Restored version ' . $versionNumber, $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->template($id, $actor);
    }

    public function delete(int $id, array $payload, array $actor): void
    {
        $this->assertCanManage($actor);
        if ((string) ($payload['confirmation'] ?? '') !== 'DELETE ' . $id) {
            throw new InvalidArgumentException('Enter the exact card deletion confirmation to continue.');
        }
        $expectedVersion = (int) ($payload['expected_version'] ?? 0);
        if ($expectedVersion < 1) {
            throw new InvalidArgumentException('Reopen the card before deleting it.');
        }
        $this->db->beginTransaction();
        try {
            $template = $this->lockedTemplate($id);
            if ((int) $template['version'] !== $expectedVersion) {
                throw new RuntimeException('This card changed since you opened it. Refresh before deleting it.');
            }
            $this->db->prepare('DELETE FROM hub_wording_templates WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    private function template(int $id, array $actor): array
    {
        $statement = $this->db->prepare(
            "SELECT t.id, t.title, t.purpose, t.content, t.category, t.sort_order, t.colour, t.tags_json,
                    t.status, t.owner_user_id, t.version, t.use_count,
                    DATE_FORMAT(t.last_used_at, '%Y-%m-%dT%H:%i:%sZ') AS last_used_at,
                    DATE_FORMAT(t.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(t.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(owner.display_name, ''), owner.username, 'Former account') AS owner_name,
                    CASE WHEN favourite.user_id IS NULL THEN 0 ELSE 1 END AS is_favourite
             FROM hub_wording_templates t
             LEFT JOIN users owner ON owner.id = t.owner_user_id
             LEFT JOIN hub_wording_template_favourites favourite
                    ON favourite.template_id = t.id AND favourite.user_id = ?
             WHERE t.id = ? LIMIT 1"
        );
        $statement->execute([(int) $actor['id'], $id]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That wording template could not be found.');
        }
        return $this->normaliseTemplate($record, $actor);
    }

    private function lockedTemplate(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_wording_templates WHERE id = ? FOR UPDATE');
        $statement->execute([$id]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That wording template could not be found.');
        }
        return $record;
    }

    private function normaliseTemplate(array $record, array $actor): array
    {
        $tags = json_decode((string) ($record['tags_json'] ?? '[]'), true);
        $record['id'] = (int) $record['id'];
        $record['owner_user_id'] = $record['owner_user_id'] === null ? null : (int) $record['owner_user_id'];
        $record['version'] = (int) $record['version'];
        $record['sort_order'] = (int) $record['sort_order'];
        $record['use_count'] = (int) $record['use_count'];
        $record['is_favourite'] = !empty($record['is_favourite']);
        $record['tags'] = is_array($tags) ? array_values(array_map('strval', $tags)) : [];
        $record['can_edit'] = $this->canManage($actor);
        $record['button_ink'] = self::buttonInkFor((string) ($record['colour'] ?? '#168B7A'));
        unset($record['tags_json']);
        return $record;
    }

    private static function buttonInkFor(string $colour): string
    {
        if (!preg_match('/^#[0-9A-F]{6}$/i', $colour)) {
            return '#FFFFFF';
        }
        $linear = static function (int $channel): float {
            $value = $channel / 255;
            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };
        $luminance = static function (string $hex) use ($linear): float {
            return 0.2126 * $linear(hexdec(substr($hex, 1, 2)))
                + 0.7152 * $linear(hexdec(substr($hex, 3, 2)))
                + 0.0722 * $linear(hexdec(substr($hex, 5, 2)));
        };
        $background = $luminance($colour);
        $dark = $luminance('#142B40');
        return (1.05 / ($background + 0.05)) >= (($background + 0.05) / ($dark + 0.05))
            ? '#FFFFFF'
            : '#142B40';
    }

    private function normalisePayload(array $payload): array
    {
        $title = $this->singleLine((string) ($payload['title'] ?? ''), 120);
        $purpose = $this->singleLine((string) ($payload['purpose'] ?? ''), 240);
        $content = trim((string) preg_replace('/\r\n?/', "\n", (string) ($payload['content'] ?? '')));
        $category = $this->singleLine((string) ($payload['category'] ?? ''), 60);
        $colour = strtoupper(trim((string) ($payload['colour'] ?? '#168B7A')));
        if ($content === '') {
            throw new InvalidArgumentException('Add the wording that should be reused.');
        }
        if (mb_strlen($content) > 20000) {
            throw new InvalidArgumentException('Keep template wording under 20,000 characters.');
        }
        if ($category === '') {
            $category = $this->defaultCategoryName();
        }
        if (!preg_match('/^#[0-9A-F]{6}$/', $colour)) {
            throw new InvalidArgumentException('Choose a valid card colour.');
        }
        $rawTags = $payload['tags'] ?? [];
        if (is_string($rawTags)) {
            $rawTags = explode(',', $rawTags);
        }
        $tags = [];
        foreach (is_array($rawTags) ? $rawTags : [] as $rawTag) {
            $tag = $this->singleLine((string) $rawTag, 32);
            if ($tag !== '' && !in_array(mb_strtolower($tag), array_map('mb_strtolower', $tags), true)) {
                $tags[] = $tag;
            }
            if (count($tags) >= 8) {
                break;
            }
        }
        return [
            'title' => $title,
            'purpose' => $purpose === '' ? null : $purpose,
            'content' => $content,
            'category' => $category,
            'colour' => $colour,
            'tags_json' => json_encode($tags, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ];
    }

    private function insertVersion(int $id, int $version, array $data, string $summary, array $actor): void
    {
        $this->db->prepare(
            'INSERT INTO hub_wording_template_versions
                (template_id, version_no, title, purpose, content, category, colour, tags_json,
                 change_summary, editor_user_id, editor_name)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $id, $version, $data['title'], $data['purpose'], $data['content'], $data['category'],
            $data['colour'], $data['tags_json'], $summary, (int) $actor['id'],
            trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? ''))) ?: 'Unknown account',
        ]);
    }

    private function nextSortOrder(string $category): int
    {
        $statement = $this->db->prepare(
            "SELECT COALESCE(MAX(sort_order), 0) + 100
             FROM hub_wording_templates WHERE status = 'active' AND category = ?"
        );
        $statement->execute([$category]);
        return max(100, (int) $statement->fetchColumn());
    }

    private function ensureCategory(string $name, int $actorId): void
    {
        $statement = $this->db->prepare(
            'INSERT IGNORE INTO hub_wording_template_categories (name, sort_order, created_by_user_id)
             VALUES (?, ?, ?)'
        );
        $statement->execute([$name, $this->nextCategoryOrder(), $actorId]);
    }

    private function defaultCategoryName(): string
    {
        $name = $this->db->query(
            'SELECT name FROM hub_wording_template_categories WHERE is_default = 1 ORDER BY id LIMIT 1'
        )->fetchColumn();
        if ($name === false) {
            throw new RuntimeException('The default template category is missing. Ask an administrator to check the site database.');
        }
        return (string) $name;
    }

    private function nextCategoryOrder(): int
    {
        return max(100, (int) $this->db->query(
            'SELECT COALESCE(MAX(sort_order), 0) + 100 FROM hub_wording_template_categories'
        )->fetchColumn());
    }

    private function canManage(array $actor): bool
    {
        return !empty($actor['can_manage_templates']);
    }

    private function assertCanManage(array $actor): void
    {
        if (!$this->canManage($actor)) {
            throw new RuntimeException('You need the Manage templates power to change the shared template library.');
        }
    }

    private function singleLine(string $value, int $limit): string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', $value));
        return mb_substr($value, 0, $limit);
    }
}
