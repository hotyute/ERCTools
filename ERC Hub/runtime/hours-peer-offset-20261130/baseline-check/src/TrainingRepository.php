<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class TrainingRepository
{
    private bool $prepared = false;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        private readonly DateTimeZone $timezone,
        private readonly string $importPath
    ) {
    }

    public function forUser(int $userId): array
    {
        $this->prepareReadingList();
        $statement = $this->db->prepare($this->assignmentSql() .
            ' WHERE a.user_id = ? AND s.deleted_at IS NULL AND s.archived_at IS NULL AND a.active = 1 AND i.active = 1
              ORDER BY i.category, i.sort_order, i.title');
        $statement->execute([$userId]);
        $assignments = $this->withHistory($statement->fetchAll());
        return ['assignments' => $assignments, 'stats' => $this->stats($assignments)];
    }

    public function adminOverview(): array
    {
        $this->prepareReadingList();
        $items = $this->db->query(
            'SELECT id, category, title, url, edition, source_date, renewal_months, active, sort_order
             FROM hub_training_items ORDER BY category, sort_order, title'
        )->fetchAll();
        foreach ($items as &$item) {
            $item['id'] = (int) $item['id'];
            $item['renewal_months'] = (int) $item['renewal_months'];
            $item['active'] = (bool) $item['active'];
        }
        unset($item);
        $allAssignments = $this->withHistory($this->db->query(
            $this->assignmentSql() . ' WHERE s.deleted_at IS NULL ORDER BY s.name, i.category, i.sort_order, i.title'
        )->fetchAll());
        $assignments = array_values(array_filter($allAssignments, static fn (array $row): bool => $row['staff_archived_at'] === null));
        $archivedAssignments = array_values(array_filter($allAssignments, static fn (array $row): bool => $row['staff_archived_at'] !== null));
        $users = $this->db->query(
            'SELECT id, display_name, username FROM users WHERE active = 1 ORDER BY display_name, username'
        )->fetchAll();
        foreach ($users as &$account) {
            $account['id'] = (int) $account['id'];
        }
        unset($account);
        $staff = $this->db->query(
            'SELECT s.id, s.name, s.user_id, s.archived_at, s.archived_by_user_id, u.display_name AS account_name, u.username,
                    u.active AS account_active, COUNT(a.id) AS assignment_count
             FROM hub_training_staff s LEFT JOIN users u ON u.id = s.user_id
             LEFT JOIN hub_training_assignments a ON a.staff_id = s.id
             WHERE s.deleted_at IS NULL
             GROUP BY s.id, s.name, s.user_id, s.archived_at, s.archived_by_user_id, u.display_name, u.username, u.active ORDER BY s.name, s.id'
        )->fetchAll();
        foreach ($staff as &$person) {
            $person['id'] = (int) $person['id'];
            $person['user_id'] = $person['user_id'] === null ? null : (int) $person['user_id'];
            $person['archived_by_user_id'] = $person['archived_by_user_id'] === null ? null : (int) $person['archived_by_user_id'];
            $person['account_active'] = (bool) $person['account_active'];
            $person['assignment_count'] = (int) $person['assignment_count'];
        }
        unset($person);
        return [
            'items' => $items,
            'assignments' => $assignments,
            'archived_assignments' => $archivedAssignments,
            'users' => $users,
            'staff' => array_values(array_filter($staff, static fn (array $person): bool => $person['archived_at'] === null)),
            'archived_staff' => array_values(array_filter($staff, static fn (array $person): bool => $person['archived_at'] !== null)),
            'stats' => $this->stats(array_values(array_filter($assignments, static fn (array $row): bool => $row['active'] && $row['item_active']))),
        ];
    }

    public function saveItem(?int $itemId, array $input): int
    {
        $title = trim((string) ($input['title'] ?? ''));
        $category = trim((string) ($input['category'] ?? 'General'));
        $url = trim((string) ($input['url'] ?? ''));
        $edition = trim((string) ($input['edition'] ?? ''));
        $renewal = filter_var($input['renewal_months'] ?? 0, FILTER_VALIDATE_INT);
        if ($title === '' || mb_strlen($title) > 300 || $category === '' || mb_strlen($category) > 120) {
            throw new InvalidArgumentException('Enter a title (up to 300 characters) and a category.');
        }
        if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['https', 'http'], true))) {
            throw new InvalidArgumentException('Enter a valid http or https reading link.');
        }
        if ($edition !== '' && mb_strlen($edition) > 120) {
            throw new InvalidArgumentException('The edition must be at most 120 characters.');
        }
        if ($renewal === false || $renewal < 0 || $renewal > 120) {
            throw new InvalidArgumentException('The reread period must be between 0 and 120 months.');
        }
        $sourceDate = $this->validDate($input['source_date'] ?? null);
        $active = filter_var($input['active'] ?? true, FILTER_VALIDATE_BOOL) ? 1 : 0;
        if ($itemId === null) {
            $order = (int) $this->db->query('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM hub_training_items')->fetchColumn();
            $statement = $this->db->prepare(
                'INSERT INTO hub_training_items (category, title, url, edition, source_date, renewal_months, active, sort_order)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([$category, $title, $url ?: null, $edition ?: null, $sourceDate, $renewal, $active, $order]);
            return (int) $this->db->lastInsertId();
        }
        $statement = $this->db->prepare(
            'UPDATE hub_training_items SET category = ?, title = ?, url = ?, edition = ?, source_date = ?, renewal_months = ?, active = ? WHERE id = ?'
        );
        $statement->execute([$category, $title, $url ?: null, $edition ?: null, $sourceDate, $renewal, $active, $itemId]);
        if (!$statement->rowCount() && !$this->itemExists($itemId)) {
            throw new InvalidArgumentException('Reading material not found.');
        }
        return $itemId;
    }

    public function assign(int $itemId, array $staffIds, ?string $dueOn, array $actor): int
    {
        return $this->assignMaterials($itemId, $staffIds, $dueOn, $actor);
    }

    public function assignAll(array $staffIds, ?string $dueOn, array $actor): int
    {
        return $this->assignMaterials(null, $staffIds, $dueOn, $actor);
    }

    /** Single and bulk assignment share validation, locking and notifications. */
    private function assignMaterials(?int $itemId, array $staffIds, ?string $dueOn, array $actor): int
    {
        $this->requireManager($actor);
        $this->prepareReadingList();
        $dueOn = $this->validDate($dueOn);
        $ids = [];
        foreach ($staffIds as $id) {
            $id = filter_var($id, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) throw new InvalidArgumentException('Choose valid trainees.');
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        if (!$ids) throw new InvalidArgumentException('Choose at least one trainee.');
        if (count($ids) > 500) throw new InvalidArgumentException('Assign no more than 500 trainees at once.');
        sort($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $this->db->beginTransaction();
        try {
            $materialQuery = $this->db->prepare('SELECT id, title FROM hub_training_items WHERE active = 1'
                . ($itemId === null ? '' : ' AND id = ?') . ' ORDER BY id');
            $materialQuery->execute($itemId === null ? [] : [$itemId]);
            $materials = $materialQuery->fetchAll();
            if (!$materials) throw new InvalidArgumentException('No active reading material is available.');
            // Serialise roster operations and assignments for the same trainees.
            $peopleQuery = $this->db->prepare(
                'SELECT s.id, s.user_id, u.active AS account_active FROM hub_training_staff s
                 LEFT JOIN users u ON u.id = s.user_id WHERE s.deleted_at IS NULL AND s.archived_at IS NULL
                 AND s.id IN (' . $placeholders . ') ORDER BY s.id FOR UPDATE'
            );
            $peopleQuery->execute($ids);
            $people = $peopleQuery->fetchAll();
            if (count($people) !== count($ids)) throw new InvalidArgumentException('One of the selected trainees is no longer on the roster.');
            foreach ($people as $person) {
                if ($person['user_id'] !== null && !(bool) $person['account_active']) {
                    throw new InvalidArgumentException('One of the selected trainees is linked to an inactive account. Unlink it or choose an active account.');
                }
            }
            $existingQuery = $this->db->prepare('SELECT id, item_id, staff_id, active, due_on
                FROM hub_training_assignments WHERE staff_id IN (' . $placeholders . ')');
            $existingQuery->execute($ids);
            $existingByPerson = [];
            foreach ($existingQuery->fetchAll() as $assignment) {
                $existingByPerson[(int) $assignment['staff_id']][(int) $assignment['item_id']] = $assignment;
            }
            $insert = $this->db->prepare('INSERT INTO hub_training_assignments
                (item_id, staff_id, user_id, due_on, assigned_by_user_id) VALUES (?, ?, ?, ?, ?)');
            $update = $this->db->prepare('UPDATE hub_training_assignments SET due_on = ?, active = 1 WHERE id = ?');
            $count = 0;
            foreach ($people as $person) {
                $newForPerson = 0;
                foreach ($materials as $material) {
                    $existing = $existingByPerson[(int) $person['id']][(int) $material['id']] ?? null;
                    if ($existing) {
                        // Assign All is strictly additive, including inactive assignments.
                        if ($itemId === null) continue;
                        $update->execute([$dueOn ?? $existing['due_on'], (int) $existing['id']]);
                        if (!(bool) $existing['active']) $newForPerson++;
                    } else {
                        $insert->execute([(int) $material['id'], (int) $person['id'], $person['user_id'], $dueOn, (int) $actor['id']]);
                        $newForPerson++;
                    }
                    $count++;
                }
                if ($newForPerson && $person['user_id'] !== null) {
                    $message = $itemId === null ? $newForPerson . ' new reading materials have been assigned to you.' : (string) $materials[0]['title'];
                    $this->notifications->create((int) $person['user_id'], 'training_assigned', 'New reading assigned',
                        $message, '/resources/training', (int) $actor['id']);
                }
            }
            $this->db->commit();
            return $count;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function saveAssignment(int $assignmentId, array $input): void
    {
        $this->prepareReadingList();
        if (!$this->assignmentExists($assignmentId)) throw new InvalidArgumentException('Assignment not found.');
        $dueOn = $this->validDate($input['due_on'] ?? null);
        $active = filter_var($input['active'] ?? true, FILTER_VALIDATE_BOOL) ? 1 : 0;
        $statement = $this->db->prepare('UPDATE hub_training_assignments SET due_on = ?, active = ? WHERE id = ?
            AND staff_id IN (SELECT id FROM hub_training_staff WHERE deleted_at IS NULL AND archived_at IS NULL)');
        $statement->execute([$dueOn, $active, $assignmentId]);
        if (!$statement->rowCount() && !$this->assignmentExists($assignmentId)) {
            throw new InvalidArgumentException('Assignment not found.');
        }
    }

    public function saveStaff(?int $staffId, array $input, array $actor): int
    {
        $this->requireManager($actor);
        $this->prepareReadingList();
        $this->db->beginTransaction();
        try {
            $staff = ['name' => '', 'user_id' => null];
            if ($staffId !== null) {
                $find = $this->db->prepare('SELECT name, user_id FROM hub_training_staff WHERE id = ? AND deleted_at IS NULL AND archived_at IS NULL FOR UPDATE');
                $find->execute([$staffId]);
                $staff = $find->fetch();
                if (!$staff) throw new InvalidArgumentException('Trainee not found.');
            }
            if (array_key_exists('name', $input) && !is_string($input['name'])) throw new InvalidArgumentException('Enter a trainee name.');
            $name = trim($input['name'] ?? $staff['name']);
            if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Enter a trainee name (up to 120 characters).');
            if ($staffId === null || $name !== $staff['name']) {
                $uniqueName = $this->db->prepare('SELECT id FROM hub_training_staff WHERE LOWER(name) = LOWER(?) AND deleted_at IS NULL AND id <> ?');
                $uniqueName->execute([$name, $staffId ?? 0]);
                if ($uniqueName->fetchColumn()) throw new InvalidArgumentException('That trainee name is already on the roster.');
            }
            $oldUserId = $staff['user_id'] === null ? null : (int) $staff['user_id'];
            $userId = $oldUserId;
            if (array_key_exists('user_id', $input)) {
                $value = $input['user_id'];
                $userId = $value === null || $value === '' ? null : filter_var($value, FILTER_VALIDATE_INT);
                if ($userId === false || ($userId !== null && $userId < 1)) throw new InvalidArgumentException('Choose a valid Hub account.');
            }
            if ($userId !== null && ($staffId === null || $userId !== $oldUserId)) {
                $account = $this->db->prepare('SELECT id FROM users WHERE id = ? AND active = 1');
                $account->execute([$userId]);
                if (!$account->fetchColumn()) throw new InvalidArgumentException('Choose an active Hub account.');
                $linked = $this->db->prepare('SELECT id FROM hub_training_staff WHERE user_id = ? AND id <> ?');
                $linked->execute([$userId, $staffId ?? 0]);
                if ($linked->fetchColumn()) throw new InvalidArgumentException('That account is already linked to another trainee.');
            }
            if ($staffId === null) {
                $this->db->prepare('INSERT INTO hub_training_staff (name, user_id) VALUES (?, ?)')->execute([$name, $userId]);
                $staffId = (int) $this->db->lastInsertId();
            } else {
                $this->db->prepare('UPDATE hub_training_staff SET name = ?, user_id = ? WHERE id = ?')->execute([$name, $userId, $staffId]);
                if ($userId !== $oldUserId) {
                    $this->db->prepare('UPDATE hub_training_assignments SET user_id = ? WHERE staff_id = ?')->execute([$userId, $staffId]);
                }
            }
            $this->db->commit();
            return $staffId;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    /** Archiving preserves the account link, assignments and dated reading history. */
    public function setStaffArchived(int $staffId, bool $archived, array $actor): void
    {
        $this->requireManager($actor);
        $this->prepareReadingList();
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT id, archived_at FROM hub_training_staff WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $find->execute([$staffId]);
            $staff = $find->fetch();
            if (!$staff) throw new InvalidArgumentException('Trainee not found.');
            if (($staff['archived_at'] !== null) !== $archived) {
                $this->db->prepare('UPDATE hub_training_staff SET archived_at = ' . ($archived ? 'NOW()' : 'NULL')
                    . ', archived_by_user_id = ? WHERE id = ?')->execute([$archived ? (int) $actor['id'] : null, $staffId]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function deleteStaff(int $staffId, array $actor): void
    {
        $this->requireManager($actor);
        $this->prepareReadingList();
        $this->db->beginTransaction();
        try {
            $find = $this->db->prepare('SELECT id FROM hub_training_staff WHERE id = ? AND deleted_at IS NULL FOR UPDATE');
            $find->execute([$staffId]);
            if (!$find->fetchColumn()) throw new InvalidArgumentException('Trainee not found.');
            // Removal releases the account link; dated readings remain retained.
            $this->db->prepare('UPDATE hub_training_assignments SET active = 0, user_id = NULL WHERE staff_id = ?')->execute([$staffId]);
            $this->db->prepare('UPDATE hub_training_staff SET user_id = NULL, deleted_at = NOW(), deleted_by_user_id = ? WHERE id = ?')
                ->execute([(int) $actor['id'], $staffId]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function recordRead(int $assignmentId, ?string $date, int $actorId, bool $manager): void
    {
        $this->prepareReadingList();
        $statement = $this->db->prepare(
            'SELECT a.user_id, a.active, i.active AS item_active
             FROM hub_training_assignments a JOIN hub_training_items i ON i.id = a.item_id
             JOIN hub_training_staff s ON s.id = a.staff_id WHERE a.id = ? AND s.deleted_at IS NULL AND s.archived_at IS NULL'
        );
        $statement->execute([$assignmentId]);
        $assignment = $statement->fetch();
        if (!$assignment || ((!(bool) $assignment['active'] || !(bool) $assignment['item_active']) && !$manager)) {
            throw new InvalidArgumentException('Training assignment not found.');
        }
        if (!$manager && (int) $assignment['user_id'] !== $actorId) {
            throw new InvalidArgumentException('Training assignment not found.');
        }
        $today = (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d');
        $date = $manager ? ($this->validDate($date) ?: $today) : $today;
        if ($date > $today) {
            throw new InvalidArgumentException('A completion date cannot be in the future.');
        }
        $duplicate = $this->db->prepare(
            'SELECT id FROM hub_training_completions WHERE assignment_id = ? AND completed_on = ? AND voided_at IS NULL'
        );
        $duplicate->execute([$assignmentId, $date]);
        if ($duplicate->fetchColumn()) {
            throw new InvalidArgumentException('This reading date is already recorded.');
        }
        $insert = $this->db->prepare(
            'INSERT INTO hub_training_completions (assignment_id, completed_on, source, recorded_by_user_id)
             SELECT a.id, ?, ?, ? FROM hub_training_assignments a JOIN hub_training_staff s ON s.id = a.staff_id
             WHERE a.id = ? AND s.deleted_at IS NULL AND s.archived_at IS NULL'
        );
        $insert->execute([$date, $manager ? 'admin' : 'self', $actorId, $assignmentId]);
        if (!$insert->rowCount()) throw new InvalidArgumentException('Training assignment not found.');
    }

    public function voidRead(int $completionId, int $actorId): void
    {
        $statement = $this->db->prepare('UPDATE hub_training_completions SET voided_at = NOW(), voided_by_user_id = ? WHERE id = ? AND voided_at IS NULL
            AND assignment_id IN (SELECT a.id FROM hub_training_assignments a JOIN hub_training_staff s ON s.id = a.staff_id
                WHERE s.deleted_at IS NULL AND s.archived_at IS NULL)');
        $statement->execute([$actorId, $completionId]);
        if (!$statement->rowCount()) {
            throw new InvalidArgumentException('Reading record not found.');
        }
    }

    private function assignmentSql(): string
    {
        return 'SELECT a.id, a.item_id, a.user_id, a.staff_id, s.name AS staff_name, s.archived_at AS staff_archived_at, a.legacy_staff_name, a.due_on, a.active,
                       i.category, i.title, i.url, i.edition, i.source_date, i.renewal_months,
                       i.active AS item_active, i.sort_order,
                       u.display_name AS user_name, u.username
                FROM hub_training_assignments a
                JOIN hub_training_items i ON i.id = a.item_id
                JOIN hub_training_staff s ON s.id = a.staff_id
                LEFT JOIN users u ON u.id = a.user_id';
    }

    private function withHistory(array $rows): array
    {
        if ($rows === []) return [];
        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare(
            'SELECT id, assignment_id, completed_on, source FROM hub_training_completions
             WHERE voided_at IS NULL AND assignment_id IN (' . $placeholders . ')
             ORDER BY completed_on DESC, id DESC'
        );
        $statement->execute($ids);
        $history = [];
        foreach ($statement->fetchAll() as $read) {
            $history[(int) $read['assignment_id']][] = [
                'id' => (int) $read['id'], 'date' => (string) $read['completed_on'], 'source' => (string) $read['source'],
            ];
        }
        $today = (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d');
        $soon = (new DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['item_id'] = (int) $row['item_id'];
            $row['staff_id'] = (int) $row['staff_id'];
            $row['user_id'] = $row['user_id'] === null ? null : (int) $row['user_id'];
            $row['renewal_months'] = (int) $row['renewal_months'];
            $row['active'] = (bool) $row['active'];
            $row['item_active'] = (bool) $row['item_active'];
            $row['readings'] = $history[$row['id']] ?? [];
            $last = $row['readings'][0]['date'] ?? null;
            $due = $last !== null
                ? ($row['renewal_months'] > 0 ? $this->addMonths($last, $row['renewal_months']) : null)
                : $row['due_on'];
            $row['next_due_on'] = ($last && $row['renewal_months'] === 0) ? null : $due;
            $row['status'] = !$row['active'] || !$row['item_active'] ? 'inactive'
                : ($row['next_due_on'] !== null && $row['next_due_on'] < $today ? 'overdue'
                : ($row['next_due_on'] !== null && $row['next_due_on'] <= $soon ? 'due_soon'
                : ($last === null ? 'to_read' : ($row['renewal_months'] > 0 ? 'current' : 'read'))));
        }
        unset($row);
        return $rows;
    }

    private function stats(array $rows): array
    {
        $stats = ['total' => 0, 'to_read' => 0, 'due_soon' => 0, 'overdue' => 0, 'current' => 0, 'read' => 0];
        foreach ($rows as $row) {
            if (!$row['active'] || !$row['item_active']) continue;
            $stats['total']++;
            $stats[$row['status']]++;
        }
        return $stats;
    }

    private function addMonths(string $date, int $months): string
    {
        $day = (int) substr($date, 8, 2);
        $target = (new DateTimeImmutable(substr($date, 0, 7) . '-01'))->modify('+' . $months . ' months');
        return $target->format('Y-m-') . str_pad((string) min($day, (int) $target->format('t')), 2, '0', STR_PAD_LEFT);
    }

    private function validDate(mixed $date): ?string
    {
        if ($date === null || trim((string) $date) === '') return null;
        $date = trim((string) $date);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$parsed || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Enter a valid date.');
        }
        return $date;
    }

    private function itemExists(int $id): bool
    {
        $statement = $this->db->prepare('SELECT id FROM hub_training_items WHERE id = ?');
        $statement->execute([$id]);
        return (bool) $statement->fetchColumn();
    }

    private function assignmentExists(int $id): bool
    {
        $statement = $this->db->prepare('SELECT a.id FROM hub_training_assignments a JOIN hub_training_staff s ON s.id = a.staff_id WHERE a.id = ? AND s.deleted_at IS NULL AND s.archived_at IS NULL');
        $statement->execute([$id]);
        return (bool) $statement->fetchColumn();
    }

    private function requireManager(array $actor): void
    {
        if (empty($actor['can_manage_training'])) throw new RuntimeException('Reading List management is not available.');
    }

    private function prepareReadingList(): void
    {
        if ($this->prepared) return;
        $this->seedReadingList();
        // Only pre-roster records are backfilled. Archived staff retain their ID,
        // so refreshes and repeat deployments cannot resurrect a removed trainee.
        if ($this->db->query('SELECT id FROM hub_training_assignments WHERE staff_id IS NULL LIMIT 1')->fetchColumn()) {
            $this->db->beginTransaction();
            try {
                $missing = $this->db->query(
                    "SELECT a.id, a.user_id, a.legacy_staff_name, COALESCE(u.display_name, u.username, 'Unlinked trainee') AS account_name
                     FROM hub_training_assignments a LEFT JOIN users u ON u.id = a.user_id
                     WHERE a.staff_id IS NULL ORDER BY a.id FOR UPDATE"
                )->fetchAll();
                $byAccount = $this->db->prepare('SELECT id FROM hub_training_staff WHERE user_id = ? AND deleted_at IS NULL');
                $byName = $this->db->prepare('SELECT id FROM hub_training_staff WHERE LOWER(name) = LOWER(?) AND user_id IS NULL AND deleted_at IS NULL');
                $insert = $this->db->prepare('INSERT INTO hub_training_staff (name, user_id) VALUES (?, ?)');
                $update = $this->db->prepare('UPDATE hub_training_assignments SET staff_id = ? WHERE id = ?');
                foreach ($missing as $row) {
                    $userId = $row['user_id'] === null ? null : (int) $row['user_id'];
                    $name = trim((string) ($row['legacy_staff_name'] ?: $row['account_name'])) ?: 'Unlinked trainee';
                    $find = $userId === null ? $byName : $byAccount;
                    $find->execute([$userId ?? $name]);
                    $staffId = $find->fetchColumn();
                    if (!$staffId) {
                        $insert->execute([mb_substr($name, 0, 120), $userId]);
                        $staffId = (int) $this->db->lastInsertId();
                    }
                    $update->execute([(int) $staffId, (int) $row['id']]);
                }
                $this->db->commit();
            } catch (Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
        }
        $this->prepared = true;
    }

    private function seedReadingList(): void
    {
        if (!is_file($this->importPath)) return;
        $count = (int) $this->db->query("SELECT COUNT(*) FROM hub_training_items WHERE legacy_key LIKE 'erc-reading-list:%'")->fetchColumn();
        if ($count > 0) return;
        $payload = json_decode((string) file_get_contents($this->importPath), true);
        if (!is_array($payload) || !is_array($payload['items'] ?? null)) {
            throw new RuntimeException('The training import file is invalid.');
        }
        $users = $this->db->query('SELECT id, display_name, username FROM users WHERE active = 1')->fetchAll();
        $nameMatches = [];
        foreach ($users as $account) {
            foreach ([$account['display_name'], $account['username']] as $label) {
                $key = mb_strtolower(trim((string) $label));
                if ($key !== '') $nameMatches[$key][] = (int) $account['id'];
            }
        }
        $itemInsert = $this->db->prepare(
            'INSERT IGNORE INTO hub_training_items
             (legacy_key, category, title, url, edition, source_date, renewal_months, active, sort_order)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $itemFind = $this->db->prepare('SELECT id FROM hub_training_items WHERE legacy_key = ?');
        $assignmentInsert = $this->db->prepare(
            'INSERT IGNORE INTO hub_training_assignments (legacy_key, item_id, user_id, legacy_staff_name)
             VALUES (?, ?, ?, ?)'
        );
        $assignmentFind = $this->db->prepare('SELECT id FROM hub_training_assignments WHERE legacy_key = ?');
        $completionFind = $this->db->prepare(
            'SELECT id FROM hub_training_completions WHERE assignment_id = ? AND completed_on = ? AND voided_at IS NULL'
        );
        $completionInsert = $this->db->prepare(
            "INSERT INTO hub_training_completions (assignment_id, completed_on, source) VALUES (?, ?, 'import')"
        );
        $this->db->beginTransaction();
        try {
            foreach ($payload['items'] as $order => $item) {
                $itemInsert->execute([
                    $item['key'], $item['category'], $item['title'], $item['url'], $item['edition'], $item['source_date'],
                    (int) $item['renewal_months'], $item['active'] ? 1 : 0, $order + 1,
                ]);
                $itemFind->execute([$item['key']]);
                $itemId = (int) $itemFind->fetchColumn();
                foreach ($item['assignments'] as $assigned) {
                    $name = (string) $assigned['staff'];
                    $matchingIds = array_unique($nameMatches[mb_strtolower($name)] ?? []);
                    $userId = count($matchingIds) === 1 ? (int) reset($matchingIds) : null;
                    $legacyKey = $item['key'] . ':' . mb_strtolower($name);
                    $assignmentInsert->execute([$legacyKey, $itemId, $userId, $name]);
                    $assignmentFind->execute([$legacyKey]);
                    $assignmentId = (int) $assignmentFind->fetchColumn();
                    if ($assignmentId > 0 && $assigned['read_on']) {
                        $completionFind->execute([$assignmentId, $assigned['read_on']]);
                        if (!$completionFind->fetchColumn()) {
                            $completionInsert->execute([$assignmentId, $assigned['read_on']]);
                        }
                    }
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }
}
