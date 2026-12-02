<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class ThreatLevelRepository
{
    private const LEVELS = [
        'LOW' => 'An attack is highly unlikely.',
        'MODERATE' => 'An attack is possible but not likely.',
        'SUBSTANTIAL' => 'An attack is likely.',
        'SEVERE' => 'An attack is highly likely.',
        'CRITICAL' => 'An attack is highly likely in the near future.',
    ];
    private const SHIFTS = ['day', 'night'];
    private const LEGACY_IMPORT_KEY = 'threat_level_2026_import_v1';

    private readonly DateTimeZone $timezone;
    private bool $legacyImportChecked = false;

    public function __construct(
        private readonly PDO $db,
        string $timezone = 'Europe/London',
        private readonly Mi5ThreatLevelSource $officialSource = new Mi5ThreatLevelSource()
    )
    {
        $this->timezone = new DateTimeZone($timezone);
    }

    public function officialStatus(): array
    {
        $this->ensureLegacyImport();
        $official = $this->officialSource->current();
        $today = (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d');
        $comparison = [];
        $previousLevels = [];
        foreach (self::SHIFTS as $shift) {
            $previous = $this->latestBefore($today, $shift);
            $previousLevels[$shift] = $previous;
            $comparison[$shift] = $previous === null ? null
                : ($previous['national_level'] !== $official['national_level']
                    || $previous['ni_level'] !== $official['ni_level']);
        }
        return $official + ['today' => $today, 'comparison' => $comparison, 'previous' => $previousLevels];
    }

    public function overview(array $actor, ?string $rawMonth = null): array
    {
        $this->ensureLegacyImport();
        $period = $this->monthContext($rawMonth);
        $statement = $this->db->prepare(
            "SELECT c.id, c.check_date, c.shift, c.national_level, c.ni_level, c.note,
                    c.checker_user_id, c.checker_initials, c.updated_by_user_id, c.legacy_source_key,
                    DATE_FORMAT(c.checked_at, '%Y-%m-%dT%H:%i:%sZ') AS checked_at,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS checker_name
             FROM hub_threat_level_checks c
             LEFT JOIN users u ON u.id = c.checker_user_id
             WHERE c.check_date >= ? AND c.check_date < ?
             ORDER BY c.check_date, FIELD(c.shift, 'day', 'night'), c.id"
        );
        $statement->execute([$period['start_date'], $period['end_date']]);
        $checks = [];
        foreach ($statement->fetchAll() as $record) {
            $normalised = $this->normaliseCheck($record, $actor);
            $checks[$normalised['check_date']][$normalised['shift']] = $normalised;
        }

        $latest = $this->latestCheck($actor);
        $now = new DateTimeImmutable('now', $this->timezone);
        $today = $now->format('Y-m-d');
        $dueShiftCount = 0;
        $completedDueCount = 0;
        $days = [];
        $cursor = new DateTimeImmutable($period['start_date'], $this->timezone);
        $end = new DateTimeImmutable($period['end_date'], $this->timezone);
        while ($cursor < $end) {
            $date = $cursor->format('Y-m-d');
            $dayChecks = $checks[$date] ?? [];
            $slotState = [];
            foreach (self::SHIFTS as $shift) {
                $isDue = $date < $today
                    || ($date === $today && ($shift === 'day' || (int) $now->format('G') >= 18));
                $isFuture = $date > $today;
                $slotState[$shift] = [
                    'check' => $dayChecks[$shift] ?? null,
                    'due' => $isDue,
                    'future' => $isFuture,
                ];
                if ($isDue) {
                    $dueShiftCount++;
                    if (isset($dayChecks[$shift])) {
                        $completedDueCount++;
                    }
                }
            }
            $days[] = [
                'date' => $date,
                'day_number' => (int) $cursor->format('j'),
                'weekday' => $cursor->format('D'),
                'label' => $cursor->format('l j F'),
                'today' => $date === $today,
                'weekend' => in_array((int) $cursor->format('N'), [6, 7], true),
                'slots' => $slotState,
            ];
            $cursor = $cursor->add(new DateInterval('P1D'));
        }

        $completed = array_sum(array_map('count', $checks));
        $missingDue = max(0, $dueShiftCount - $completedDueCount);
        $suggestedShift = (int) $now->format('G') >= 18 || (int) $now->format('G') < 6 ? 'night' : 'day';
        if (isset($checks[$today][$suggestedShift])) {
            $otherShift = $suggestedShift === 'day' ? 'night' : 'day';
            if (!isset($checks[$today][$otherShift])) {
                $suggestedShift = $otherShift;
            }
        }

        $flatChecks = [];
        foreach ($checks as $dayChecks) {
            foreach ($dayChecks as $check) {
                $flatChecks[] = $check;
            }
        }

        return [
            'days' => $days,
            'checks' => $flatChecks,
            'latest' => $latest,
            'levels' => array_map(
                static fn (string $description, string $code): array => ['code' => $code, 'description' => $description],
                self::LEVELS,
                array_keys(self::LEVELS)
            ),
            'stats' => [
                'completed' => $completed,
                'expected' => count($days) * 2,
                'completed_due' => $completedDueCount,
                'due' => $dueShiftCount,
                'missing_due' => $missingDue,
                'changes' => $this->countChanges($period['start_date'], $period['end_date']),
            ],
            'month' => $period['month'],
            'month_label' => $period['label'],
            'previous_month' => $period['previous_month'],
            'next_month' => $period['next_month'],
            'current_month' => $period['current_month'],
            'today' => $today,
            'suggested_shift' => $suggestedShift,
            'suggested_slot_complete' => isset($checks[$today][$suggestedShift]),
            'can_manage' => !empty($actor['can_manage_threat_levels']),
        ];
    }

    public function create(array $payload, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'threat_levels')) throw new InvalidArgumentException('Your Threat Level Log access is view-only.');
        $this->ensureLegacyImport();
        $confirmOfficial = !empty($payload['confirm_official']) || !empty($payload['carry_forward']);
        $official = null;
        $previous = null;
        if ($confirmOfficial) {
            $today = (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d');
            $date = trim((string) ($payload['check_date'] ?? ''));
            $shift = strtolower(trim((string) ($payload['shift'] ?? '')));
            if ($date !== $today || !in_array($shift, self::SHIFTS, true)) {
                throw new InvalidArgumentException('MI5 confirmation is only available for a current day or night check. Enter historical levels manually.');
            }
            $expectedNational = strtoupper(trim((string) ($payload['expected_national_level'] ?? '')));
            $expectedNi = strtoupper(trim((string) ($payload['expected_ni_level'] ?? '')));
            if ($expectedNational === '' || $expectedNi === '') {
                throw new InvalidArgumentException('Refresh the page to verify MI5 levels before confirming this check.');
            }
            $official = $this->officialSource->current();
            if ((new DateTimeImmutable('now', $this->timezone))->format('Y-m-d') !== $date) {
                throw new InvalidArgumentException('The date changed while MI5 was being checked. Refresh the page and try again.');
            }
            if ($expectedNational !== $official['national_level'] || $expectedNi !== $official['ni_level']) {
                throw new InvalidArgumentException('MI5 levels changed since they were shown on this page. Review them and confirm again.');
            }
            $previous = $this->latestBefore($date, $shift);
            $payload['national_level'] = $official['national_level'];
            $payload['ni_level'] = $official['ni_level'];
            $payload['checked_at'] = (new DateTimeImmutable('now', $this->timezone))->format('Y-m-d\TH:i');
        }
        $data = $this->normalisePayload($payload);
        $changed = $confirmOfficial && $previous !== null
            && ($previous['national_level'] !== $data['national_level'] || $previous['ni_level'] !== $data['ni_level']);
        $actorId = (int) $actor['id'];
        $initials = $this->actorInitials($actor);
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO hub_threat_level_checks
                    (check_date, shift, national_level, ni_level, note, checked_at,
                     checker_user_id, checker_initials, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            try {
                $statement->execute([
                    $data['check_date'], $data['shift'], $data['national_level'], $data['ni_level'],
                    $data['note'], $data['checked_at'], $actorId, $initials, $actorId,
                ]);
            } catch (Throwable $throwable) {
                if ((string) $throwable->getCode() === '23000') {
                    throw new InvalidArgumentException('That day and shift have already been checked.');
                }
                throw $throwable;
            }
            $id = (int) $this->db->lastInsertId();
            $message = !$confirmOfficial ? 'Recorded the threat levels.'
                : ($previous === null ? 'Recorded the current MI5-published threat levels.'
                    : ($changed ? 'Confirmed a change in the MI5-published threat levels.'
                        : 'Confirmed the MI5-published threat levels with no change.'));
            $sourceEvidence = $official === null ? [] : [
                'source' => 'MI5 threat-level RSS feed',
                'source_url' => Mi5ThreatLevelSource::PAGE_URL,
                'source_feed_url' => Mi5ThreatLevelSource::FEED_URL,
                'source_fetched_at' => $official['fetched_at'],
            ];
            $this->addEvent($id, 'created', $message, null, $this->eventSnapshot($data, $sourceEvidence), $actorId);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        $check = $this->check($id, $actor);
        if ($confirmOfficial) {
            $check['official_change'] = $previous === null ? null : $changed;
            $check['official_source_url'] = Mi5ThreatLevelSource::PAGE_URL;
            $check['official_verified_at'] = $official['fetched_at'];
        }
        return $check;
    }

    public function update(int $id, array $payload, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'threat_levels')) throw new InvalidArgumentException('Your Threat Level Log access is view-only.');
        $this->ensureLegacyImport();
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_threat_level_checks WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            $existing = $statement->fetch();
            if (!$existing) {
                throw new InvalidArgumentException('That threat-level check could not be found.');
            }
            if ((int) ($existing['checker_user_id'] ?? 0) !== (int) $actor['id']
                && empty($actor['can_manage_threat_levels'])) {
                throw new RuntimeException('You can only edit checks you recorded yourself.');
            }
            $data = $this->normalisePayload($payload, $existing);
            try {
                $this->db->prepare(
                    'UPDATE hub_threat_level_checks
                     SET check_date = ?, shift = ?, national_level = ?, ni_level = ?, note = ?,
                         checked_at = ?, updated_by_user_id = ?, updated_at = CURRENT_TIMESTAMP
                     WHERE id = ?'
                )->execute([
                    $data['check_date'], $data['shift'], $data['national_level'], $data['ni_level'],
                    $data['note'], $data['checked_at'], (int) $actor['id'], $id,
                ]);
            } catch (Throwable $throwable) {
                if ((string) $throwable->getCode() === '23000') {
                    throw new InvalidArgumentException('Another check already occupies that day and shift.');
                }
                throw $throwable;
            }
            $this->addEvent(
                $id,
                'updated',
                'Updated the recorded threat-level check.',
                $this->eventSnapshot($existing),
                $this->eventSnapshot($data),
                (int) $actor['id']
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->check($id, $actor);
    }

    public function delete(int $id, array $actor): array
    {
        if (!ObserverAccess::canWriteModule($actor, 'threat_levels')) throw new InvalidArgumentException('Your Threat Level Log access is view-only.');
        $this->ensureLegacyImport();
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_threat_level_checks WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            $check = $statement->fetch();
            if (!$check) throw new InvalidArgumentException('That threat-level check could not be found.');
            if ((int) ($check['checker_user_id'] ?? 0) !== (int) $actor['id']) {
                throw new InvalidArgumentException('You can only delete a check that you recorded yourself.');
            }
            if (!empty($check['legacy_source_key'])) {
                throw new InvalidArgumentException('Imported checks cannot be deleted from the register.');
            }
            $history = $this->db->prepare(
                'SELECT * FROM hub_threat_level_check_events WHERE check_id = ? ORDER BY id'
            );
            $history->execute([$id]);
            $this->db->prepare(
                'INSERT INTO hub_threat_level_deleted_checks
                 (original_check_id, record_json, events_json, deleted_by_user_id)
                 VALUES (?, ?, ?, ?)'
            )->execute([
                $id,
                json_encode($check, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                json_encode($history->fetchAll(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                (int) $actor['id'],
            ]);
            $this->db->prepare('DELETE FROM hub_threat_level_checks WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
        return ['deleted_id' => $id, 'check_date' => (string) $check['check_date']];
    }

    public function detail(int $id, array $actor): array
    {
        $check = $this->check($id, $actor);
        $statement = $this->db->prepare(
            "SELECT e.id, e.event_type, e.message, e.before_json, e.after_json,
                    DATE_FORMAT(e.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, 'System') AS actor_name
             FROM hub_threat_level_check_events e
             LEFT JOIN users u ON u.id = e.actor_user_id
             WHERE e.check_id = ? ORDER BY e.created_at DESC, e.id DESC"
        );
        $statement->execute([$id]);
        return ['check' => $check, 'events' => $statement->fetchAll(), 'levels' => self::LEVELS];
    }

    private function check(int $id, array $actor): array
    {
        $statement = $this->db->prepare(
            "SELECT c.id, c.check_date, c.shift, c.national_level, c.ni_level, c.note,
                    c.checker_user_id, c.checker_initials, c.updated_by_user_id, c.legacy_source_key,
                    DATE_FORMAT(c.checked_at, '%Y-%m-%dT%H:%i:%sZ') AS checked_at,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS checker_name
             FROM hub_threat_level_checks c
             LEFT JOIN users u ON u.id = c.checker_user_id
             WHERE c.id = ? LIMIT 1"
        );
        $statement->execute([$id]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That threat-level check could not be found.');
        }
        return $this->normaliseCheck($record, $actor);
    }

    private function normaliseCheck(array $record, array $actor): array
    {
        $record['id'] = (int) $record['id'];
        $record['checker_user_id'] = $record['checker_user_id'] === null ? null : (int) $record['checker_user_id'];
        $record['checker_name'] = trim((string) $record['checker_name']) ?: 'Spreadsheet import';
        $record['can_edit'] = ObserverAccess::canWriteModule($actor, 'threat_levels') && ($record['checker_user_id'] === (int) $actor['id'] || !empty($actor['can_manage_threat_levels']));
        $record['can_delete'] = ObserverAccess::canWriteModule($actor, 'threat_levels') && $record['checker_user_id'] === (int) $actor['id'] && empty($record['legacy_source_key']);
        return $record;
    }

    private function normalisePayload(array $payload, ?array $fallback = null): array
    {
        $checkDate = trim((string) ($payload['check_date'] ?? ($fallback['check_date'] ?? '')));
        $shift = strtolower(trim((string) ($payload['shift'] ?? ($fallback['shift'] ?? ''))));
        $national = strtoupper(trim((string) ($payload['national_level'] ?? ($fallback['national_level'] ?? ''))));
        $ni = strtoupper(trim((string) ($payload['ni_level'] ?? ($fallback['ni_level'] ?? ''))));
        $note = trim((string) ($payload['note'] ?? ($fallback['note'] ?? '')));
        if (!$this->validDate($checkDate)) {
            throw new InvalidArgumentException('Choose a valid check date.');
        }
        if (!in_array($shift, self::SHIFTS, true)) {
            throw new InvalidArgumentException('Choose the day or night shift.');
        }
        if (!isset(self::LEVELS[$national]) || !isset(self::LEVELS[$ni])) {
            throw new InvalidArgumentException('Choose a recognised threat level for both areas.');
        }
        if (mb_strlen($note) > 1000) {
            throw new InvalidArgumentException('Keep the check note under 1,000 characters.');
        }
        $hasNewCheckedAt = array_key_exists('checked_at', $payload) && trim((string) $payload['checked_at']) !== '';
        $checkedAtInput = trim((string) ($payload['checked_at'] ?? ''));
        $storedCheckedAt = !$hasNewCheckedAt && $fallback !== null && !empty($fallback['checked_at'])
            ? (string) $fallback['checked_at']
            : ($checkedAtInput === '' ? new DateTimeImmutable('now', $this->timezone) : $this->parseLocalDateTime($checkedAtInput))
                ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        return [
            'check_date' => $checkDate,
            'shift' => $shift,
            'national_level' => $national,
            'ni_level' => $ni,
            'note' => $note === '' ? null : $note,
            'checked_at' => $storedCheckedAt,
        ];
    }

    private function parseLocalDateTime(string $value): DateTimeImmutable
    {
        $value = str_replace('T', ' ', trim($value));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i', substr($value, 0, 16), $this->timezone);
        if (!$date) {
            throw new InvalidArgumentException('Choose a valid check date and time.');
        }
        return $date;
    }

    private function validDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
        return $date !== false && $date->format('Y-m-d') === $value;
    }

    private function latestCheck(array $actor): ?array
    {
        $statement = $this->db->query('SELECT id FROM hub_threat_level_checks ORDER BY check_date DESC, FIELD(shift, \'day\', \'night\') DESC, checked_at DESC, id DESC LIMIT 1');
        $id = $statement->fetchColumn();
        return $id === false ? null : $this->check((int) $id, $actor);
    }

    private function latestBefore(string $date, string $shift): ?array
    {
        $order = $shift === 'night' ? 2 : 1;
        $statement = $this->db->prepare(
            "SELECT national_level, ni_level FROM hub_threat_level_checks
             WHERE check_date < ? OR (check_date = ? AND FIELD(shift, 'day', 'night') < ?)
             ORDER BY check_date DESC, FIELD(shift, 'day', 'night') DESC, id DESC LIMIT 1"
        );
        $statement->execute([$date, $date, $order]);
        $record = $statement->fetch();
        return $record ?: null;
    }

    private function countChanges(string $startDate, string $endDate): int
    {
        $statement = $this->db->prepare(
            "SELECT national_level, ni_level FROM hub_threat_level_checks
             WHERE check_date < ? ORDER BY check_date DESC, FIELD(shift, 'day', 'night') DESC, id DESC LIMIT 1"
        );
        $statement->execute([$startDate]);
        $previous = $statement->fetch() ?: null;
        $rows = $this->db->prepare(
            "SELECT national_level, ni_level FROM hub_threat_level_checks
             WHERE check_date >= ? AND check_date < ?
             ORDER BY check_date, FIELD(shift, 'day', 'night'), id"
        );
        $rows->execute([$startDate, $endDate]);
        $changes = 0;
        foreach ($rows->fetchAll() as $row) {
            if ($previous !== null
                && ($row['national_level'] !== $previous['national_level'] || $row['ni_level'] !== $previous['ni_level'])) {
                $changes++;
            }
            $previous = $row;
        }
        return $changes;
    }

    private function addEvent(int $id, string $type, string $message, ?string $before, ?string $after, ?int $actorId): void
    {
        $this->db->prepare(
            'INSERT INTO hub_threat_level_check_events
                (check_id, event_type, message, before_json, after_json, actor_user_id)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$id, $type, $message, $before, $after, $actorId]);
    }

    private function eventSnapshot(array $record, array $sourceEvidence = []): string
    {
        return json_encode([
            'check_date' => $record['check_date'] ?? null,
            'shift' => $record['shift'] ?? null,
            'national_level' => $record['national_level'] ?? null,
            'ni_level' => $record['ni_level'] ?? null,
            'note' => $record['note'] ?? null,
        ] + $sourceEvidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function actorInitials(array $actor): string
    {
        $custom = strtoupper(trim((string) ($actor['initials'] ?? '')));
        if ($custom !== '') {
            return mb_substr($custom, 0, 6);
        }
        $name = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? '')));
        $parts = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = count($parts) > 1
            ? mb_substr($parts[0], 0, 1) . mb_substr($parts[count($parts) - 1], 0, 1)
            : mb_substr($name, 0, 2);
        return strtoupper($initials ?: '—');
    }

    private function monthContext(?string $rawMonth): array
    {
        $now = new DateTimeImmutable('now', $this->timezone);
        $currentMonth = $now->format('Y-m');
        $month = trim((string) $rawMonth);
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = $currentMonth;
        }
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01', $this->timezone);
        if (!$start) {
            throw new InvalidArgumentException('Choose a valid month.');
        }
        $end = $start->modify('first day of next month');
        $nextMonth = $start->modify('first day of next month')->format('Y-m');
        return [
            'month' => $month,
            'label' => $start->format('F Y'),
            'start_date' => $start->format('Y-m-d'),
            'end_date' => $end->format('Y-m-d'),
            'previous_month' => $start->modify('first day of previous month')->format('Y-m'),
            'next_month' => $nextMonth <= $currentMonth ? $nextMonth : null,
            'current_month' => $currentMonth,
        ];
    }

    private function ensureLegacyImport(): void
    {
        if ($this->legacyImportChecked) {
            return;
        }
        $this->legacyImportChecked = true;
        $marker = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? LIMIT 1');
        $marker->execute([self::LEGACY_IMPORT_KEY]);
        $markerValue = $marker->fetchColumn();
        if (is_string($markerValue) && str_starts_with($markerValue, 'complete:')) {
            return;
        }
        $path = dirname(__DIR__) . '/database/imports/threat-level-2026.json';
        if (!is_file($path) || is_link($path)) {
            throw new RuntimeException('The historical Threat Level import file is missing or unsafe.');
        }
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $records = is_array($decoded['records'] ?? null) ? $decoded['records'] : [];
        $expected = (int) ($decoded['expected_rows'] ?? 0);
        if (($decoded['import_key'] ?? null) !== self::LEGACY_IMPORT_KEY || $expected !== 311 || count($records) !== $expected) {
            throw new RuntimeException('The historical Threat Level import file did not pass validation.');
        }

        $this->db->beginTransaction();
        try {
            $this->db->prepare("INSERT IGNORE INTO hub_portal_settings (setting_key, setting_value) VALUES (?, 'running')")
                ->execute([self::LEGACY_IMPORT_KEY]);
            $locked = $this->db->prepare('SELECT setting_value FROM hub_portal_settings WHERE setting_key = ? FOR UPDATE');
            $locked->execute([self::LEGACY_IMPORT_KEY]);
            if (str_starts_with((string) $locked->fetchColumn(), 'complete:')) {
                $this->db->commit();
                return;
            }
            $userByInitials = [];
            foreach ($this->db->query('SELECT id, username, display_name, initials FROM users')->fetchAll() as $account) {
                $key = $this->actorInitials($account);
                $userByInitials[$key] = array_key_exists($key, $userByInitials) ? null : (int) $account['id'];
            }
            $insert = $this->db->prepare(
                'INSERT IGNORE INTO hub_threat_level_checks
                    (check_date, shift, national_level, ni_level, checked_at, checker_user_id,
                     checker_initials, legacy_source_key, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $event = $this->db->prepare(
                "INSERT INTO hub_threat_level_check_events
                    (check_id, event_type, message, actor_user_id, created_at)
                 VALUES (?, 'imported', 'Imported from the previous Threat Level workbook.', NULL, ?)"
            );
            foreach ($records as $record) {
                $date = trim((string) ($record['check_date'] ?? ''));
                $shift = strtolower(trim((string) ($record['shift'] ?? '')));
                $national = strtoupper(trim((string) ($record['national_level'] ?? '')));
                $ni = strtoupper(trim((string) ($record['ni_level'] ?? '')));
                $initials = strtoupper(trim((string) ($record['checker_initials'] ?? '')));
                $row = (int) ($record['source_row'] ?? 0);
                $section = (int) ($record['source_section'] ?? 0);
                if (!$this->validDate($date) || !in_array($shift, self::SHIFTS, true)
                    || !isset(self::LEVELS[$national]) || !isset(self::LEVELS[$ni])
                    || $initials === '' || $row < 1 || $section < 1) {
                    throw new RuntimeException('The historical Threat Level import contains an invalid row.');
                }
                $localTime = new DateTimeImmutable($date . ($shift === 'day' ? ' 08:00:00' : ' 20:00:00'), $this->timezone);
                $storedTime = $localTime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                $userId = $userByInitials[$initials] ?? null;
                $insert->execute([
                    $date, $shift, $national, $ni, $storedTime,
                    $userId,
                    mb_substr($initials, 0, 6),
                    sprintf('threat-level-2026:%d:%d', $section, $row),
                    $storedTime, $storedTime,
                ]);
                if ($insert->rowCount() === 1) {
                    $event->execute([(int) $this->db->lastInsertId(), $storedTime]);
                }
            }
            $count = $this->db->query("SELECT COUNT(*) FROM hub_threat_level_checks WHERE legacy_source_key LIKE 'threat-level-2026:%'")->fetchColumn();
            if ((int) $count !== $expected) {
                throw new RuntimeException('The historical Threat Level import did not complete.');
            }
            $this->db->prepare('UPDATE hub_portal_settings SET setting_value = ? WHERE setting_key = ?')
                ->execute(['complete:' . $expected, self::LEGACY_IMPORT_KEY]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }
}
