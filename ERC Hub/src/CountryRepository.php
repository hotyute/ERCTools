<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** Assignments and review state for work carried out in the separate country profiles. */
final class CountryRepository
{
    public const COMPONENTS = [
        'local_intel' => 'Local Intel',
        'embassy' => 'Embassies',
        'country_intel' => 'Country Intel',
    ];

    public function __construct(private readonly PDO $db, private readonly string $importPath)
    {
    }

    public function overview(array $actor, bool $manage = false): array
    {
        $this->seed();
        $this->seedStaff();
        $this->seedSets();
        $canManage = !empty($actor['can_manage_countries']);
        $observerReadAll = ($actor['position'] ?? '') === 'Observer'
            && in_array('countries', $actor['observer_modules'] ?? [], true)
            && !ObserverAccess::canWriteModule($actor, 'countries');
        if ($manage && !$canManage) {
            throw new InvalidArgumentException('You do not have permission to manage Countries.');
        }
        $rows = $this->assignmentRows(($manage || $observerReadAll) ? null : (int) $actor['id'], $manage);
        $byId = [];
        foreach ($rows as $index => &$row) {
            $row['components'] = [];
            $byId[$row['id']] = $index;
        }
        unset($row);

        if ($rows !== []) {
            $ids = array_keys($byId);
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $components = $this->db->prepare(
                "SELECT country_id, component_key, updated_on, submitted, signed_off, changes_requested, signed_off_on,
                        review_note, changes_note, actioned_on, legacy_staff_checked
                 FROM hub_country_components WHERE country_id IN ($placeholders)"
            );
            $components->execute($ids);
            foreach ($components->fetchAll() as $component) {
                $country = &$rows[$byId[(int) $component['country_id']]];
                $key = (string) $component['component_key'];
                $component['submitted'] = (bool) $component['submitted'];
                $component['signed_off'] = (bool) $component['signed_off'];
                $component['changes_requested'] = (bool) $component['changes_requested'];
                $component['legacy_staff_checked'] = $component['legacy_staff_checked'] === null
                    ? null : (bool) $component['legacy_staff_checked'];
                $component['due_on'] = $this->dueOn($component['updated_on'], $country['cycle_months']);
                $component['status'] = $this->status($component, $country['cycle_months']);
                unset($component['country_id'], $component['component_key']);
                $country['components'][$key] = $component;
                unset($country);
            }
        }
        $stats = ['countries' => 0, 'overdue' => 0, 'due_soon' => 0, 'awaiting_review' => 0, 'unassigned' => 0];
        foreach ($rows as &$row) {
            foreach (array_keys(self::COMPONENTS) as $key) {
                $row['components'][$key] ??= [
                    'updated_on' => null, 'submitted' => false, 'signed_off' => false, 'changes_requested' => false,
                    'signed_off_on' => null, 'review_note' => null, 'changes_note' => null, 'actioned_on' => null,
                    'legacy_staff_checked' => null, 'due_on' => null, 'status' => 'not_started',
                ];
            }
            if (!$row['active']) continue;
            $stats['countries']++;
            if ($row['assignee_user_id'] === null) $stats['unassigned']++;
            foreach ($row['components'] as $component) {
                if ($component['status'] === 'overdue') $stats['overdue']++;
                elseif ($component['status'] === 'due_soon') $stats['due_soon']++;
                if ($component['submitted'] && !$component['signed_off'] && !$component['changes_requested']) $stats['awaiting_review']++;
            }
        }
        unset($row, $byId);

        $users = $manage ? $this->eligibleAccounts() : [];
        foreach ($users as &$account) $account['id'] = (int) $account['id'];
        unset($account);
        $staff = $manage ? $this->db->query(
            'SELECT s.id, s.name, s.user_id, COALESCE(u.display_name, u.username) AS account_name,
                    (SELECT COUNT(*) FROM hub_countries c WHERE c.staff_id = s.id) AS country_count
             FROM hub_country_staff s LEFT JOIN users u ON u.id = s.user_id
             ORDER BY s.name, s.id'
        )->fetchAll() : [];
        foreach ($staff as &$person) {
            $person['id'] = (int) $person['id'];
            $person['user_id'] = $person['user_id'] === null ? null : (int) $person['user_id'];
            $person['country_count'] = (int) $person['country_count'];
        }
        unset($person);
        $sets = $this->countrySets();
        $sourceConflicts = [];
        if ($manage && is_file($this->importPath)) {
            $source = json_decode((string) file_get_contents($this->importPath), true);
            $sourceConflicts = is_array($source['source_conflicts'] ?? null) ? $source['source_conflicts'] : [];
        }
        return [
            'countries' => $rows, 'stats' => $stats, 'users' => $users, 'staff' => $staff, 'sets' => $sets,
            'source_conflicts' => $sourceConflicts,
            'can_manage' => $canManage, 'manage' => $manage,
        ];
    }

    /** Everyone with Countries access may look up assignments, not others' work. */
    public function assignmentDirectory(array $actor): array
    {
        if (empty($actor['id']) || (($actor['position'] ?? '') === 'Observer'
            && !in_array('countries', $actor['observer_modules'] ?? [], true))) {
            throw new InvalidArgumentException('You do not have access to Countries.');
        }
        $this->seed();
        $this->seedStaff();
        $this->seedSets();
        // Explicit projection: never include component dates, notes, review
        // state, account details or management data in this public-to-staff view.
        $countries = array_map(static fn (array $row): array => [
            'id' => $row['id'], 'name' => $row['name'], 'owner_label' => $row['owner_label'],
            'set_code' => $row['set_code'],
        ], $this->assignmentRows());
        return [
            'countries' => $countries, 'sets' => $this->countrySets(),
            'stats' => [], 'users' => [], 'staff' => [], 'source_conflicts' => [],
            'can_manage' => !empty($actor['can_manage_countries']), 'manage' => false, 'directory' => true,
        ];
    }

    /** Shared assignment query/owner labels for personal, manager and directory views. */
    private function assignmentRows(?int $userId = null, bool $includeInactive = false): array
    {
        $sql = 'SELECT c.id, c.name, c.staff_id, c.assignee_user_id, c.legacy_owner_name, c.cycle_months, c.set_code, c.active,
                       COALESCE(u.display_name, u.username) AS owner_name, s.name AS staff_name
                FROM hub_countries c LEFT JOIN users u ON u.id = c.assignee_user_id
                LEFT JOIN hub_country_staff s ON s.id = c.staff_id';
        $conditions = [];
        if (!$includeInactive) $conditions[] = 'c.active = 1';
        if ($userId !== null) $conditions[] = 'c.assignee_user_id = ?';
        if ($conditions) $sql .= ' WHERE ' . implode(' AND ', $conditions);
        $statement = $this->db->prepare($sql . ' ORDER BY c.name, c.id');
        $statement->execute($userId === null ? [] : [$userId]);
        $rows = $statement->fetchAll();
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            foreach (['staff_id', 'assignee_user_id', 'cycle_months'] as $field) {
                $row[$field] = $row[$field] === null ? null : (int) $row[$field];
            }
            $row['set_code'] = (string) $row['set_code'];
            $row['active'] = (bool) $row['active'];
            $row['owner_label'] = $row['staff_name'] ?: ($row['owner_name'] ?: ($row['legacy_owner_name'] ?: 'Unassigned'));
        }
        unset($row);
        return $rows;
    }

    private function countrySets(): array
    {
        $sets = $this->db->query('SELECT code, name, sort_order FROM hub_country_sets ORDER BY sort_order, name')->fetchAll();
        foreach ($sets as &$set) $set['sort_order'] = (int) $set['sort_order'];
        unset($set);
        return $sets;
    }

    public function saveCountry(?int $countryId, array $input, array $actor): int
    {
        $this->requireManager($actor);
        $this->seed();
        $this->seedStaff();
        $this->seedSets();
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 180) throw new InvalidArgumentException('Enter a country name (up to 180 characters).');
        $rawCycle = $input['cycle_months'] ?? null;
        if ($rawCycle !== '' && $rawCycle !== null && !in_array($rawCycle, [3, 6, '3', '6'], true)) {
            throw new InvalidArgumentException('Choose a three- or six-month cycle.');
        }
        $cycle = $rawCycle === '' || $rawCycle === null ? null : (int) $rawCycle;
        // Accept the previous API's cycle-only payload while older clients
        // finish refreshing. Named sets and update frequency are independent.
        $setCode = trim((string) ($input['set_code'] ?? match ($cycle) {
            3 => 'A', 6 => 'B', default => 'N',
        }));
        if ($setCode === '' || mb_strlen($setCode) > 32) throw new InvalidArgumentException('Choose a country set or no set.');
        if ($setCode !== 'N') {
            $setQuery = $this->db->prepare('SELECT code FROM hub_country_sets WHERE code = ?');
            $setQuery->execute([$setCode]);
            if (!$setQuery->fetchColumn()) throw new InvalidArgumentException('Choose an existing country set.');
        }
        $active = filter_var($input['active'] ?? true, FILTER_VALIDATE_BOOL) ? 1 : 0;
        $duplicate = $this->db->prepare('SELECT id FROM hub_countries WHERE name = ? AND (? IS NULL OR id <> ?) LIMIT 1');
        $duplicate->execute([$name, $countryId, $countryId]);
        if ($duplicate->fetchColumn()) throw new InvalidArgumentException('That country already exists.');
        $this->db->beginTransaction();
        try {
            if ($countryId === null) {
                [$staffId, $userId, $legacyName] = $this->resolveStaff($input);
                $statement = $this->db->prepare(
                    'INSERT INTO hub_countries (name, staff_id, assignee_user_id, legacy_owner_name, cycle_months, set_code, active)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([$name, $staffId, $userId, $legacyName, $cycle, $setCode, $active]);
                $countryId = (int) $this->db->lastInsertId();
                $componentInsert = $this->db->prepare(
                    'INSERT INTO hub_country_components (country_id, component_key) VALUES (?, ?)'
                );
                foreach (array_keys(self::COMPONENTS) as $key) $componentInsert->execute([$countryId, $key]);
                $action = 'created';
            } else {
                $currentStatement = $this->db->prepare('SELECT staff_id, assignee_user_id, legacy_owner_name FROM hub_countries WHERE id = ? FOR UPDATE');
                $currentStatement->execute([$countryId]);
                $current = $currentStatement->fetch();
                if (!$current) throw new InvalidArgumentException('Country not found.');
                [$staffId, $userId, $legacyName] = $this->resolveStaff($input, $current);
                $statement = $this->db->prepare(
                    'UPDATE hub_countries SET name = ?, staff_id = ?, assignee_user_id = ?, legacy_owner_name = ?,
                     cycle_months = ?, set_code = ?, active = ? WHERE id = ?'
                );
                $statement->execute([$name, $staffId, $userId, $legacyName, $cycle, $setCode, $active, $countryId]);
                $action = 'updated';
            }
            $this->event($countryId, null, $action, $name . ' assignment/settings ' . $action, $actor);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $countryId;
    }

    public function deleteCountry(int $countryId, array $actor): void
    {
        $this->requireManager($actor);
        $this->seed();
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT id FROM hub_countries WHERE id = ? FOR UPDATE');
            $statement->execute([$countryId]);
            if (!$statement->fetchColumn()) throw new InvalidArgumentException('Country not found.');
            // Delete children explicitly as well as supporting the production schema's cascades.
            $this->db->prepare('DELETE FROM hub_country_components WHERE country_id = ?')->execute([$countryId]);
            $this->db->prepare('DELETE FROM hub_country_events WHERE country_id = ?')->execute([$countryId]);
            $this->db->prepare('DELETE FROM hub_countries WHERE id = ?')->execute([$countryId]);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function resolveStaff(array $input, ?array $current = null): array
    {
        if (array_key_exists('staff_id', $input)) {
            $staffId = (int) ($input['staff_id'] ?? 0);
            if ($staffId <= 0) return [null, null, null];
            $statement = $this->db->prepare('SELECT id, name, user_id FROM hub_country_staff WHERE id = ?');
            $statement->execute([$staffId]);
            $staff = $statement->fetch();
            if (!$staff) throw new InvalidArgumentException('Choose a Countries staff member from the roster.');
            $userId = $staff['user_id'] === null ? null : (int) $staff['user_id'];
            if ($userId !== null) $this->requireActiveAccount($userId);
            $legacyName = $userId === null ? (string) $staff['name'] : null;
            if ($userId !== null && $current && (int) ($current['staff_id'] ?? 0) === $staffId) {
                $legacyName = $current['legacy_owner_name'];
            }
            return [$staffId, $userId, $legacyName];
        }
        if (!array_key_exists('assignee_user_id', $input)) {
            return $current ? [
                $current['staff_id'] === null ? null : (int) $current['staff_id'],
                $current['assignee_user_id'] === null ? null : (int) $current['assignee_user_id'],
                $current['legacy_owner_name'],
            ] : [null, null, null];
        }
        $userId = (int) ($input['assignee_user_id'] ?? 0);
        if ($userId <= 0) return [null, null, null];
        $this->requireActiveAccount($userId);
        $statement = $this->db->prepare('SELECT id FROM hub_country_staff WHERE user_id = ?');
        $statement->execute([$userId]);
        $staffId = (int) $statement->fetchColumn();
        if ($staffId === 0) {
            $nameQuery = $this->db->prepare('SELECT COALESCE(display_name, username) FROM users WHERE id = ?');
            $nameQuery->execute([$userId]);
            $name = (string) $nameQuery->fetchColumn();
            $this->db->prepare('INSERT IGNORE INTO hub_country_staff (name, user_id) VALUES (?, ?)')
                ->execute([mb_substr($name, 0, 120), $userId]);
            $statement->execute([$userId]);
            $staffId = (int) $statement->fetchColumn();
        }
        if ($staffId === 0) throw new RuntimeException('Could not create a Countries staff roster entry.');
        $legacyName = $current && (int) ($current['staff_id'] ?? 0) === $staffId
            ? $current['legacy_owner_name'] : null;
        return [$staffId, $userId, $legacyName];
    }

    public function saveComponent(int $countryId, string $key, array $input, array $actor): void
    {
        if (!ObserverAccess::canWriteModule($actor, 'countries')) throw new InvalidArgumentException('Your Countries access is view-only.');
        if (!isset(self::COMPONENTS[$key])) throw new InvalidArgumentException('Unknown country component.');
        $action = (string) ($input['action'] ?? '');
        if (!in_array($action, ['save_update', 'request_check', 'confirm_complete', 'approve_check', 'request_changes', 'cancel_check'], true)) {
            throw new InvalidArgumentException('Choose a Countries update or review action.');
        }
        if (array_intersect(['submitted', 'signed_off', 'signed_off_on', 'changes_requested'], array_keys($input))) {
            throw new InvalidArgumentException('Check status is controlled by the review actions.');
        }
        $this->seed();
        $manager = !empty($actor['can_manage_countries']);
        $reviewAction = in_array($action, ['approve_check', 'request_changes', 'cancel_check'], true);
        if ($reviewAction && !$manager) throw new InvalidArgumentException('Only a Countries manager can review work.');
        if ($reviewAction && array_key_exists('review_note', $input)) {
            throw new InvalidArgumentException('Use Save update to save the general Note.');
        }
        if (array_key_exists('changes_note', $input) && $action !== 'request_changes') {
            throw new InvalidArgumentException('Reviewer notes can only accompany a request for changes.');
        }
        if (array_key_exists('actioned_on', $input) && $action !== 'confirm_complete') {
            throw new InvalidArgumentException('Actioned on is recorded when you confirm requested changes are complete.');
        }
        if ($reviewAction && array_key_exists('updated_on', $input)) {
            throw new InvalidArgumentException('Review actions cannot change the staff update date.');
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'SELECT c.assignee_user_id, x.updated_on, x.submitted, x.signed_off, x.changes_requested,
                        x.signed_off_on, x.review_note, x.changes_note, x.actioned_on, x.updated_by_user_id, x.reviewed_by_user_id
                 FROM hub_country_components x
                 JOIN hub_countries c ON c.id = x.country_id
                 WHERE x.country_id = ? AND x.component_key = ? AND c.active = 1 FOR UPDATE'
            );
            $statement->execute([$countryId, $key]);
            $current = $statement->fetch();
            if (!$current) throw new InvalidArgumentException('Country component not found.');
            if (!$manager && (int) $current['assignee_user_id'] !== (int) $actor['id']) {
                throw new InvalidArgumentException('You can update only your assigned countries.');
            }
            if ($action === 'confirm_complete' && !$current['changes_requested']) {
                throw new InvalidArgumentException('Only requested changes can be confirmed complete.');
            }
            if ($action === 'request_check' && $current['changes_requested']) {
                throw new InvalidArgumentException('Use Confirm complete to return requested changes for checking.');
            }
            $updatedOn = $reviewAction ? $current['updated_on'] : (array_key_exists('updated_on', $input)
                ? $this->date($input['updated_on']) : $current['updated_on']);
            $submitted = (bool) $current['submitted'];
            $signedOff = (bool) $current['signed_off'];
            $changesRequested = (bool) $current['changes_requested'];
            $signedOffOn = $current['signed_off_on'];
            $note = !$reviewAction && array_key_exists('review_note', $input)
                ? trim((string) $input['review_note']) : (string) ($current['review_note'] ?? '');
            $changesNote = $action === 'request_changes'
                ? trim((string) ($input['changes_note'] ?? '')) : (string) ($current['changes_note'] ?? '');
            $actionedOn = $action === 'confirm_complete'
                ? $this->date($input['actioned_on'] ?? date('Y-m-d')) : $current['actioned_on'];
            if ($action === 'confirm_complete' && ($actionedOn === null || $actionedOn > date('Y-m-d'))) {
                throw new InvalidArgumentException('Choose the date you completed the changes, no later than today.');
            }
            if (mb_strlen($note) > 4000) throw new InvalidArgumentException('Notes must be at most 4,000 characters.');
            if (mb_strlen($changesNote) > 4000) throw new InvalidArgumentException('Reviewer notes must be at most 4,000 characters.');
            $workChanged = !$reviewAction && $updatedOn !== $current['updated_on'];
            if ($workChanged) {
                $submitted = false;
                $signedOff = false;
                $signedOffOn = null;
            }
            if ($action === 'request_check' || $action === 'confirm_complete') {
                if ($updatedOn === null) throw new InvalidArgumentException('Set the last updated date before requesting a check.');
                if ($submitted && !$signedOff && !$changesRequested && !$workChanged) {
                    throw new InvalidArgumentException('This component is already awaiting a check.');
                }
                $submitted = true;
                $signedOff = false;
                $changesRequested = false;
                $signedOffOn = null;
            } elseif ($action === 'approve_check' || $action === 'request_changes') {
                if (!$submitted || $signedOff || $changesRequested) {
                    throw new InvalidArgumentException('Only a pending check can be reviewed.');
                }
                $submitted = $action === 'approve_check';
                $signedOff = $action === 'approve_check';
                $changesRequested = $action === 'request_changes';
                $signedOffOn = $signedOff ? date('Y-m-d') : null;
                if ($changesRequested) $actionedOn = null;
            } elseif ($action === 'cancel_check') {
                if ($signedOff || (!$submitted && !$changesRequested)) {
                    throw new InvalidArgumentException('Only an awaiting check or changes request can be cancelled.');
                }
                $submitted = false;
                $changesRequested = false;
                $signedOffOn = null;
            }
            $updatedBy = $reviewAction ? $current['updated_by_user_id'] : (int) $actor['id'];
            $reviewedBy = $reviewAction && $action !== 'cancel_check' ? (int) $actor['id'] : $current['reviewed_by_user_id'];
            $update = $this->db->prepare(
                'UPDATE hub_country_components SET updated_on = ?, submitted = ?, signed_off = ?, changes_requested = ?, signed_off_on = ?,
                        review_note = ?, changes_note = ?, actioned_on = ?, updated_by_user_id = ?, reviewed_by_user_id = ?
                 WHERE country_id = ? AND component_key = ?'
            );
            $update->execute([
                $updatedOn, $submitted ? 1 : 0, $signedOff ? 1 : 0, $changesRequested ? 1 : 0, $signedOffOn,
                $note !== '' ? $note : null, $changesNote !== '' ? $changesNote : null, $actionedOn, $updatedBy, $reviewedBy,
                $countryId, $key,
            ]);
            $summary = self::COMPONENTS[$key] . ': ' . match ($action) {
                'save_update' => 'update saved',
                'request_check' => 'check requested',
                'confirm_complete' => 'requested changes completed; check requested',
                'approve_check' => 'check approved',
                'request_changes' => 'changes requested',
                'cancel_check' => $current['changes_requested'] ? 'changes request cancelled' : 'check request cancelled',
            } . ($updatedOn ? '; updated ' . $updatedOn : '') . ($actionedOn ? '; actioned ' . $actionedOn : '');
            $this->event($countryId, $key, $action, $summary, $actor);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function addStaff(string $name, ?int $userId, array $actor): int
    {
        $this->requireManager($actor);
        $this->seed();
        $this->seedStaff();
        $name = $this->staffName($name);
        $this->requireUniqueStaffName($name);
        if ($userId !== null) {
            $this->requireActiveAccount($userId);
            $linked = $this->db->prepare('SELECT id FROM hub_country_staff WHERE user_id = ?');
            $linked->execute([$userId]);
            if ($linked->fetchColumn()) throw new InvalidArgumentException('That account is already linked to a Countries staff member.');
        }
        $statement = $this->db->prepare('INSERT INTO hub_country_staff (name, user_id) VALUES (?, ?)');
        $statement->execute([$name, $userId]);
        return (int) $this->db->lastInsertId();
    }

    public function addSet(string $name, array $actor): string
    {
        $this->requireManager($actor);
        $this->seed();
        $this->seedSets();
        $name = $this->setName($name);
        $this->requireUniqueSetName($name);
        $code = 's_' . bin2hex(random_bytes(8));
        $order = (int) $this->db->query('SELECT COALESCE(MAX(sort_order), 0) + 10 FROM hub_country_sets')->fetchColumn();
        $this->db->prepare('INSERT INTO hub_country_sets (code, name, sort_order) VALUES (?, ?, ?)')
            ->execute([$code, $name, $order]);
        return $code;
    }

    public function renameSet(string $code, string $name, array $actor): void
    {
        $this->requireManager($actor);
        $name = $this->setName($name);
        $statement = $this->db->prepare('SELECT name FROM hub_country_sets WHERE code = ?');
        $statement->execute([$code]);
        $oldName = $statement->fetchColumn();
        if ($oldName === false) throw new InvalidArgumentException('Country set not found.');
        if ($oldName === $name) return;
        $this->requireUniqueSetName($name, $code);
        $this->db->prepare('UPDATE hub_country_sets SET name = ? WHERE code = ?')->execute([$name, $code]);
    }

    public function deleteSet(string $code, array $actor): int
    {
        $this->requireManager($actor);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT name FROM hub_country_sets WHERE code = ? FOR UPDATE');
            $statement->execute([$code]);
            $name = $statement->fetchColumn();
            if ($name === false) throw new InvalidArgumentException('Country set not found.');
            $countries = $this->db->prepare('SELECT id, name FROM hub_countries WHERE set_code = ? FOR UPDATE');
            $countries->execute([$code]);
            $affected = $countries->fetchAll();
            $this->db->prepare("UPDATE hub_countries SET set_code = 'N' WHERE set_code = ?")->execute([$code]);
            foreach ($affected as $country) {
                $this->event((int) $country['id'], null, 'set_removed',
                    (string) $country['name'] . ' moved out of removed set ' . $name, $actor);
            }
            $this->db->prepare('DELETE FROM hub_country_sets WHERE code = ?')->execute([$code]);
            $this->db->commit();
            return count($affected);
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function setName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) throw new InvalidArgumentException('Enter a set name (up to 100 characters).');
        return $name;
    }

    private function requireUniqueSetName(string $name, ?string $exceptCode = null): void
    {
        $sql = 'SELECT code FROM hub_country_sets WHERE LOWER(name) = LOWER(?)';
        if ($exceptCode !== null) $sql .= ' AND code <> ?';
        $statement = $this->db->prepare($sql . ' LIMIT 1');
        $statement->execute($exceptCode === null ? [$name] : [$name, $exceptCode]);
        if ($statement->fetchColumn()) throw new InvalidArgumentException('That set name already exists.');
    }

    public function renameStaff(int $staffId, string $name, array $actor): int
    {
        $this->requireManager($actor);
        $this->seed();
        $this->seedStaff();
        $name = $this->staffName($name);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT name FROM hub_country_staff WHERE id = ? FOR UPDATE');
            $statement->execute([$staffId]);
            $oldName = $statement->fetchColumn();
            if ($oldName === false) throw new InvalidArgumentException('Countries staff member not found.');
            if ($oldName === $name) {
                $this->db->commit();
                return 0;
            }
            $this->requireUniqueStaffName($name, $staffId);
            $countries = $this->db->prepare('SELECT id FROM hub_countries WHERE staff_id = ?');
            $countries->execute([$staffId]);
            $countryIds = $countries->fetchAll(PDO::FETCH_COLUMN);
            $this->db->prepare('UPDATE hub_country_staff SET name = ? WHERE id = ?')->execute([$name, $staffId]);
            foreach ($countryIds as $countryId) {
                $this->event((int) $countryId, null, 'staff_renamed',
                    'Countries staff renamed from ' . $oldName . ' to ' . $name, $actor);
            }
            $this->db->commit();
            return count($countryIds);
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function staffName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) throw new InvalidArgumentException('Enter a staff name (up to 120 characters).');
        return $name;
    }

    private function requireUniqueStaffName(string $name, ?int $exceptId = null): void
    {
        $sql = 'SELECT id FROM hub_country_staff WHERE LOWER(name) = LOWER(?)';
        if ($exceptId !== null) $sql .= ' AND id <> ?';
        $statement = $this->db->prepare($sql . ' LIMIT 1');
        $statement->execute($exceptId === null ? [$name] : [$name, $exceptId]);
        if ($statement->fetchColumn()) throw new InvalidArgumentException('That Countries staff name is already on the roster.');
    }

    public function setStaffAccount(int $staffId, ?int $userId, array $actor): int
    {
        $this->requireManager($actor);
        $this->seed();
        $this->seedStaff();
        if ($userId !== null) $this->requireActiveAccount($userId);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT id, name, user_id FROM hub_country_staff WHERE id = ? FOR UPDATE');
            $statement->execute([$staffId]);
            $staff = $statement->fetch();
            if (!$staff) throw new InvalidArgumentException('Countries staff member not found.');
            if (($staff['user_id'] === null ? null : (int) $staff['user_id']) === $userId) {
                $this->db->commit();
                return 0;
            }
            if ($userId !== null) {
                $duplicate = $this->db->prepare('SELECT id FROM hub_country_staff WHERE user_id = ? AND id <> ?');
                $duplicate->execute([$userId, $staffId]);
                if ($duplicate->fetchColumn()) throw new InvalidArgumentException('That account is already linked to another Countries staff member.');
            }
            $countries = $this->db->prepare('SELECT id, name FROM hub_countries WHERE staff_id = ? FOR UPDATE');
            $countries->execute([$staffId]);
            $affected = $countries->fetchAll();
            $this->db->prepare('UPDATE hub_country_staff SET user_id = ? WHERE id = ?')->execute([$userId, $staffId]);
            if ($userId === null) {
                $this->db->prepare('UPDATE hub_countries SET assignee_user_id = NULL, legacy_owner_name = ? WHERE staff_id = ?')
                    ->execute([(string) $staff['name'], $staffId]);
            } else {
                $this->db->prepare('UPDATE hub_countries SET assignee_user_id = ? WHERE staff_id = ?')->execute([$userId, $staffId]);
            }
            foreach ($affected as $country) {
                $this->event((int) $country['id'], null, $userId === null ? 'staff_unlinked' : 'staff_linked',
                    (string) $country['name'] . ($userId === null ? ' unlinked from account' : ' linked to account ' . $userId), $actor);
            }
            $this->db->commit();
            return count($affected);
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    public function deleteStaff(int $staffId, array $actor): int
    {
        $this->requireManager($actor);
        $this->seed();
        $this->seedStaff();
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT id, name FROM hub_country_staff WHERE id = ? FOR UPDATE');
            $statement->execute([$staffId]);
            $staff = $statement->fetch();
            if (!$staff) throw new InvalidArgumentException('Countries staff member not found.');
            $countries = $this->db->prepare('SELECT id, name FROM hub_countries WHERE staff_id = ? FOR UPDATE');
            $countries->execute([$staffId]);
            $affected = $countries->fetchAll();
            $this->db->prepare('UPDATE hub_countries SET staff_id = NULL, assignee_user_id = NULL, legacy_owner_name = NULL WHERE staff_id = ?')
                ->execute([$staffId]);
            foreach ($affected as $country) {
                $this->event((int) $country['id'], null, 'staff_removed',
                    (string) $country['name'] . ' unassigned when Countries staff member ' . $staff['name'] . ' was removed', $actor);
            }
            $this->db->prepare('DELETE FROM hub_country_staff WHERE id = ?')->execute([$staffId]);
            $this->db->commit();
            return count($affected);
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function seedStaff(): void
    {
        $missing = $this->db->query(
            "SELECT c.id, c.assignee_user_id, c.legacy_owner_name,
                    COALESCE(u.display_name, u.username) AS account_name
             FROM hub_countries c LEFT JOIN users u ON u.id = c.assignee_user_id
             WHERE c.staff_id IS NULL AND (c.assignee_user_id IS NOT NULL OR
                    (c.legacy_owner_name IS NOT NULL AND c.legacy_owner_name <> ''))"
        )->fetchAll();
        if ($missing === []) return;
        $findUser = $this->db->prepare('SELECT id FROM hub_country_staff WHERE user_id = ?');
        $findLegacy = $this->db->prepare('SELECT id, user_id FROM hub_country_staff WHERE legacy_name = ?');
        $insert = $this->db->prepare('INSERT IGNORE INTO hub_country_staff (name, user_id, legacy_name) VALUES (?, ?, ?)');
        $assign = $this->db->prepare('UPDATE hub_countries SET staff_id = ?, assignee_user_id = ? WHERE id = ? AND staff_id IS NULL');
        $this->db->beginTransaction();
        try {
            foreach ($missing as $country) {
                $userId = $country['assignee_user_id'] === null ? null : (int) $country['assignee_user_id'];
                if ($userId !== null) {
                    $findUser->execute([$userId]);
                    $staffId = (int) $findUser->fetchColumn();
                    if ($staffId === 0) {
                        $name = trim((string) ($country['account_name'] ?: $country['legacy_owner_name'] ?: 'Account ' . $userId));
                        $insert->execute([mb_substr($name, 0, 120), $userId, null]);
                        $findUser->execute([$userId]);
                        $staffId = (int) $findUser->fetchColumn();
                    }
                } else {
                    $legacyName = trim((string) $country['legacy_owner_name']);
                    $findLegacy->execute([$legacyName]);
                    $staff = $findLegacy->fetch();
                    $staffId = $staff ? (int) $staff['id'] : 0;
                    if ($staffId === 0) {
                        $insert->execute([$legacyName, null, $legacyName]);
                        $findLegacy->execute([$legacyName]);
                        $staff = $findLegacy->fetch();
                        $staffId = $staff ? (int) $staff['id'] : 0;
                    }
                    $userId = $staff && $staff['user_id'] !== null ? (int) $staff['user_id'] : null;
                }
                if ($staffId === 0) throw new RuntimeException('Could not link a country to its staff roster entry.');
                $assign->execute([$staffId, $userId, (int) $country['id']]);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function seedSets(): void
    {
        $find = $this->db->prepare('SELECT code FROM hub_country_sets WHERE code = ?');
        $hasCountries = $this->db->prepare('SELECT 1 FROM hub_countries WHERE set_code = ? LIMIT 1');
        $insert = $this->db->prepare('INSERT IGNORE INTO hub_country_sets (code, name, sort_order) VALUES (?, ?, ?)');
        foreach ([['A', '3-month updates', 10], ['B', '6-month updates', 20]] as [$code, $name, $order]) {
            $find->execute([$code]);
            if ($find->fetchColumn()) continue;
            $hasCountries->execute([$code]);
            if (!$hasCountries->fetchColumn()) continue;
            $duplicateName = $this->db->prepare('SELECT code FROM hub_country_sets WHERE LOWER(name) = LOWER(?)');
            $duplicateName->execute([$name]);
            if ($duplicateName->fetchColumn()) $name = 'Imported ' . $name;
            $insert->execute([$code, $name, $order]);
        }
    }

    private function seed(): void
    {
        if (!is_file($this->importPath)) return;
        $existing = (int) $this->db->query(
            "SELECT COUNT(*) FROM hub_countries WHERE legacy_key LIKE 'country-profiles-2026:%'"
        )->fetchColumn();
        if ($existing > 0) return;
        $payload = json_decode((string) file_get_contents($this->importPath), true);
        if (!is_array($payload) || count($payload['countries'] ?? []) !== 249) {
            throw new RuntimeException('The Countries import file is incomplete.');
        }
        $users = $this->db->query(
            "SELECT id, display_name, username FROM users WHERE active = 1 AND position <> 'Observer'"
        )->fetchAll();
        $nameMatches = [];
        foreach ($users as $user) {
            foreach ([$user['display_name'], $user['username'], strtok((string) $user['display_name'], ' ')] as $name) {
                $name = mb_strtolower(trim((string) $name));
                if ($name !== '') $nameMatches[$name][(int) $user['id']] = true;
            }
        }
        $legacyAliases = ['xxx' => 'jon', 'xx' => 'nat', 'samuel' => 'sam', 'stewart n' => 'stewart'];
        $countryInsert = $this->db->prepare(
            'INSERT IGNORE INTO hub_countries (legacy_key, name, assignee_user_id, legacy_owner_name, cycle_months, set_code)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $countryFind = $this->db->prepare('SELECT id FROM hub_countries WHERE legacy_key = ?');
        $componentInsert = $this->db->prepare(
            'INSERT IGNORE INTO hub_country_components
             (country_id, component_key, updated_on, submitted, signed_off, signed_off_on,
              review_note, actioned_on, legacy_staff_checked) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $this->db->beginTransaction();
        try {
            foreach ($payload['countries'] as $country) {
                $owner = (string) ($country['legacy_owner'] ?? '');
                $ownerKey = mb_strtolower($owner);
                $ownerKey = $legacyAliases[$ownerKey] ?? $ownerKey;
                $ids = array_keys($nameMatches[$ownerKey] ?? []);
                $userId = count($ids) === 1 ? (int) $ids[0] : null;
                $legacyKey = 'country-profiles-2026:' . (int) $country['source_row'];
                $countryInsert->execute([
                    $legacyKey, $country['name'], $userId, $owner ?: null,
                    in_array($country['cycle_months'], [3, 6], true) ? $country['cycle_months'] : null,
                    in_array(($country['set_code'] ?? ''), ['A', 'B'], true) ? $country['set_code'] : 'N',
                ]);
                $countryFind->execute([$legacyKey]);
                $countryId = (int) $countryFind->fetchColumn();
                if ($countryId <= 0) throw new RuntimeException('Could not seed a country.');
                foreach (array_keys(self::COMPONENTS) as $key) {
                    $component = $country['components'][$key] ?? [];
                    $checked = !empty($component['checked']);
                    $componentInsert->execute([
                        $countryId, $key, $component['updated_on'] ?: null,
                        ($checked || !empty($component['updated_on'])) ? 1 : 0,
                        $checked ? 1 : 0, $component['checked_on'] ?: null,
                        $component['review_note'] ?: null, $component['actioned_on'] ?: null,
                        ($component['legacy_staff_checked'] ?? null) === null ? null : (!empty($component['legacy_staff_checked']) ? 1 : 0),
                    ]);
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    private function dueOn(?string $date, ?int $cycle): ?string
    {
        if (!$date || !$cycle) return null;
        $days = match ($cycle) { 3 => 90, 6 => 180, default => null };
        return $days ? (new DateTimeImmutable($date))->modify('+' . $days . ' days')->format('Y-m-d') : null;
    }

    private function status(array $component, ?int $cycle): string
    {
        if (!$component['updated_on']) return 'not_started';
        $days = match ($cycle) { 3 => 90, 6 => 180, default => null };
        if ($days === null) return 'updated';
        $today = new DateTimeImmutable('today');
        if ($component['updated_on'] < $today->modify('-' . $days . ' days')->format('Y-m-d')) return 'overdue';
        if ($component['updated_on'] <= $today->modify('-' . ($days - 30) . ' days')->format('Y-m-d')) return 'due_soon';
        return 'up_to_date';
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') return null;
        $value = trim((string) $value);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) throw new InvalidArgumentException('Enter a valid date.');
        return $value;
    }

    private function requireManager(array $actor): void
    {
        if (empty($actor['can_manage_countries'])) throw new InvalidArgumentException('You do not have permission to manage Countries.');
    }

    private function requireActiveAccount(int $userId): void
    {
        $statement = $this->db->prepare('SELECT id, position FROM users WHERE id = ? AND active = 1');
        $statement->execute([$userId]);
        $account = $statement->fetch(PDO::FETCH_ASSOC);
        if (!$account || !$this->canAssignAccount($account)) throw new InvalidArgumentException('Choose an active staff account or an Observer with Countries write access.');
    }

    private function canAssignAccount(array $account): bool
    {
        return ($account['position'] ?? '') !== 'Observer'
            || in_array('countries', (new ObserverAccess($this->db))->writeModulesForUser((int) $account['id']), true);
    }

    private function eligibleAccounts(): array
    {
        $accounts = $this->db->query('SELECT id, display_name, username, position FROM users WHERE active = 1 ORDER BY display_name, username')->fetchAll(PDO::FETCH_ASSOC);
        $accounts = array_values(array_filter($accounts, fn (array $account): bool => $this->canAssignAccount($account)));
        foreach ($accounts as &$account) unset($account['position']);
        return $accounts;
    }

    private function event(int $countryId, ?string $key, string $action, string $summary, array $actor): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO hub_country_events (country_id, component_key, action, summary, actor_user_id) VALUES (?, ?, ?, ?, ?)'
        );
        $statement->execute([$countryId, $key, $action, mb_substr($summary, 0, 500), (int) $actor['id']]);
    }
}
