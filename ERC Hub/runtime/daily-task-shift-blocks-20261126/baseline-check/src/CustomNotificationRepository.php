<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class CustomNotificationRepository
{
    private const FREQUENCIES = ['once', 'daily', 'weekly', 'monthly', 'yearly', 'every_n_days'];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        private readonly DateTimeZone $timezone
    ) {
    }

    public function overview(): array
    {
        $users = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour
             FROM users WHERE active = 1 ORDER BY display_name, username"
        )->fetchAll();
        foreach ($users as &$user) {
            $user['id'] = (int) $user['id'];
        }
        unset($user);

        $schedules = $this->db->query(
            'SELECT s.*, u.username AS recipient_username, u.display_name AS recipient_name,
                    u.active AS recipient_active
             FROM hub_custom_notification_schedules s
             JOIN users u ON u.id = s.recipient_user_id
             ORDER BY FIELD(s.status, "active", "paused", "completed", "cancelled"),
                      s.next_run_at, s.created_at DESC, s.id DESC'
        )->fetchAll();
        $recipients = $this->recipientsForSchedules(array_map(static fn (array $row): int => (int) $row['id'], $schedules));
        return [
            'users' => $users,
            'schedules' => array_map(fn (array $row): array => $this->present($row, $recipients[(int) $row['id']] ?? []), $schedules),
            'timezone' => $this->timezone->getName(),
        ];
    }

    public function rotaSource(string $date, ?int $staffId, array $actor): array
    {
        $this->requireAdministrator($actor);
        $date = trim($date);
        $localDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date, $this->timezone);
        if (!$localDate || $localDate->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Choose a valid rota date.');
        }
        $displayDate = $localDate->format('d/m/Y');
        if ($staffId === null) {
            $statement = $this->db->prepare(
                'SELECT note FROM rota_day_notes
                 WHERE shift_date <= ? AND COALESCE(note_ends_on, shift_date) >= ?
                 ORDER BY shift_date DESC LIMIT 1'
            );
            $statement->execute([$date, $date]);
            return [
                'source_date' => $date,
                'source_staff_id' => null,
                'source_label' => 'Day settings · ' . $displayDate,
                'description' => mb_substr(trim((string) ($statement->fetchColumn() ?: '')), 0, 180),
                'recipient_user_id' => null,
                'source_url' => $this->rotaLink($date, null),
            ];
        }
        if ($staffId <= 0) {
            throw new InvalidArgumentException('Choose a valid rota position.');
        }
        $statement = $this->db->prepare(
            'SELECT a.display_name, a.is_vacant,
                    CASE WHEN u.active = 1 THEN u.id ELSE NULL END AS recipient_user_id,
                    e.display_code, e.note, c.content AS cell_text
             FROM rota_staff s
             JOIN rota_staff_assignments a ON a.staff_id = s.id
                 AND a.starts_on <= ? AND (a.ends_on IS NULL OR a.ends_on >= ?)
             LEFT JOIN users u ON u.id = a.user_id
             LEFT JOIN rota_entries e ON e.staff_id = s.id AND e.shift_date = ?
             LEFT JOIN rota_cell_notes c ON c.staff_id = s.id AND c.shift_date = ?
             WHERE s.id = ? ORDER BY a.starts_on DESC LIMIT 1'
        );
        $statement->execute([$date, $date, $date, $date, $staffId]);
        $row = $statement->fetch();
        if (!$row) {
            throw new InvalidArgumentException('That rota position is not active on the selected date.');
        }
        $person = trim((string) $row['display_name']) ?: 'Vacant position';
        $details = array_filter([
            trim((string) ($row['display_code'] ?? '')),
            trim((string) ($row['note'] ?? '')),
            trim((string) ($row['cell_text'] ?? '')),
        ], static fn (string $value): bool => $value !== '');
        return [
            'source_date' => $date,
            'source_staff_id' => $staffId,
            'source_label' => mb_substr($person, 0, 220) . ' · ' . $displayDate,
            'description' => mb_substr(implode(' · ', $details), 0, 180),
            'recipient_user_id' => $row['recipient_user_id'] === null ? null : (int) $row['recipient_user_id'],
            'source_url' => $this->rotaLink($date, $staffId),
        ];
    }

    public function save(?int $id, array $payload, array $actor): array
    {
        $this->requireAdministrator($actor);
        $rawRecipients = $payload['recipient_user_ids'] ?? [$payload['recipient_user_id'] ?? null];
        if (!is_array($rawRecipients) || count($rawRecipients) > 100) {
            throw new InvalidArgumentException('Choose 1 to 100 recipients.');
        }
        $recipientIds = [];
        foreach ($rawRecipients as $rawId) {
            $recipientId = filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($recipientId)) {
                throw new InvalidArgumentException('Choose an active account for every recipient.');
            }
            $recipientIds[] = $recipientId;
        }
        if ($recipientIds === [] || count(array_unique($recipientIds)) !== count($recipientIds)) {
            throw new InvalidArgumentException('Choose at least one recipient, without duplicates.');
        }
        $recipientId = $recipientIds[0];

        $sourceDate = trim((string) ($payload['source_date'] ?? ''));
        $sourceStaffInput = trim((string) ($payload['source_staff_id'] ?? ''));
        if ($sourceDate === '' && $sourceStaffInput !== '') {
            throw new InvalidArgumentException('Choose a rota date for that position.');
        }
        $sourceStaffId = null;
        if ($sourceStaffInput !== '') {
            $sourceStaffId = filter_var($sourceStaffInput, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]);
            if (!is_int($sourceStaffId)) {
                throw new InvalidArgumentException('Choose a valid rota position.');
            }
        }
        $source = $sourceDate === '' ? null : $this->rotaSource($sourceDate, $sourceStaffId, $actor);

        $title = trim((string) ($payload['title'] ?? ''));
        $title = $title === '' ? ($source ? 'Rota reminder' : 'Reminder') : $title;
        $message = trim((string) ($payload['message'] ?? ''));
        if (mb_strlen($title) > 180) {
            throw new InvalidArgumentException('The heading must be 180 characters or fewer.');
        }
        if ($message === '' || mb_strlen($message) > 1000) {
            throw new InvalidArgumentException('Write a reminder of 1 to 1000 characters.');
        }

        $frequency = (string) ($payload['frequency'] ?? 'once');
        if (!in_array($frequency, self::FREQUENCIES, true)) {
            throw new InvalidArgumentException('Choose a valid frequency.');
        }
        $intervalDays = 1;
        if ($frequency === 'every_n_days') {
            $intervalDays = filter_var($payload['interval_days'] ?? null, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 2, 'max_range' => 365],
            ]);
            if (!is_int($intervalDays)) {
                throw new InvalidArgumentException('Custom frequency must be every 2 to 365 days.');
            }
        }

        $startInput = trim((string) ($payload['start_at_local'] ?? ''));
        $startLocal = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $startInput, $this->timezone);
        if (!$startLocal || $startLocal->format('Y-m-d\TH:i') !== $startInput) {
            throw new InvalidArgumentException('Choose a valid start date and time.');
        }
        $endOn = trim((string) ($payload['end_on'] ?? ''));
        $endDate = DateTimeImmutable::createFromFormat('!Y-m-d', $endOn, $this->timezone);
        if (!$endDate || $endDate->format('Y-m-d') !== $endOn || $endOn < $startLocal->format('Y-m-d')) {
            throw new InvalidArgumentException('Choose a stop date on or after the start date.');
        }

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $startUtc = $startLocal->setTimezone($utc)->format('Y-m-d H:i:s');
        $actorId = (int) $actor['id'];

        $this->db->beginTransaction();
        try {
            $this->requireActiveRecipients($recipientIds);

            $existing = null;
            if ($id !== null) {
                $statement = $this->db->prepare('SELECT * FROM hub_custom_notification_schedules WHERE id = ? FOR UPDATE');
                $statement->execute([$id]);
                $existing = $statement->fetch();
                if (!$existing || $existing['status'] === 'cancelled') {
                    throw new InvalidArgumentException('That reminder can no longer be edited.');
                }
            }

            $scheduleChanged = !$existing
                || $this->sortedIds($this->recipientIdsForSchedule((int) $id, (int) $existing['recipient_user_id']))
                    !== $this->sortedIds($recipientIds)
                || (string) $existing['start_at'] !== $startUtc
                || (string) $existing['end_on'] !== $endOn
                || (string) $existing['frequency'] !== $frequency
                || (int) $existing['interval_days'] !== $intervalDays;
            $status = $existing ? (string) $existing['status'] : 'active';
            $next = $existing['next_run_at'] ?? null;
            if ($scheduleChanged) {
                // A newly saved current-minute start may be delivered now. Edits
                // to previously sent schedules never replay that same minute.
                $cutoff = !$existing || (int) $existing['sent_count'] === 0
                    ? $now->modify('-60 seconds') : $now;
                $next = $this->nextOccurrence($startLocal, $endOn, $frequency, $intervalDays, $cutoff);
                if ($next === null) {
                    throw new InvalidArgumentException('No delivery falls between the start and stop dates. Choose a future time or extend the stop date.');
                }
                if ($status === 'completed') {
                    $status = 'active';
                }
            }

            if ($existing) {
                $this->db->prepare(
                    'UPDATE hub_custom_notification_schedules
                     SET recipient_user_id = ?, title = ?, message = ?, source_date = ?, source_staff_id = ?, source_label = ?, start_at = ?, end_on = ?,
                         frequency = ?, interval_days = ?, status = ?, next_run_at = ?, updated_by_user_id = ?
                     WHERE id = ?'
                )->execute([$recipientId, $title, $message, $source['source_date'] ?? null,
                    $source['source_staff_id'] ?? null, $source['source_label'] ?? null, $startUtc, $endOn, $frequency,
                    $intervalDays, $status, $next, $actorId, $id]);
            } else {
                $this->db->prepare(
                    'INSERT INTO hub_custom_notification_schedules
                        (recipient_user_id, title, message, source_date, source_staff_id, source_label, start_at, end_on, frequency,
                         interval_days, status, next_run_at, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$recipientId, $title, $message, $source['source_date'] ?? null,
                    $source['source_staff_id'] ?? null, $source['source_label'] ?? null, $startUtc, $endOn, $frequency,
                    $intervalDays, $status, $next, $actorId, $actorId]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->db->prepare('DELETE FROM hub_custom_notification_recipients WHERE schedule_id = ?')->execute([$id]);
            $addRecipient = $this->db->prepare(
                'INSERT INTO hub_custom_notification_recipients (schedule_id, user_id) VALUES (?, ?)'
            );
            foreach ($recipientIds as $selectedId) {
                $addRecipient->execute([$id, $selectedId]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return $this->schedule((int) $id);
    }

    public function setStatus(int $id, string $action, array $actor): array
    {
        $this->requireAdministrator($actor);
        if (!in_array($action, ['pause', 'resume', 'cancel'], true)) {
            throw new InvalidArgumentException('Choose a valid reminder action.');
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_custom_notification_schedules WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            $row = $statement->fetch();
            if (!$row) {
                throw new InvalidArgumentException('That reminder no longer exists.');
            }

            $status = (string) $row['status'];
            $next = $row['next_run_at'];
            if ($action === 'pause' && $status !== 'active') {
                throw new InvalidArgumentException('Only an active reminder can be paused.');
            }
            if ($action === 'resume' && $status !== 'paused') {
                throw new InvalidArgumentException('Only a paused reminder can be resumed.');
            }
            if ($action === 'cancel' && $status === 'cancelled') {
                throw new InvalidArgumentException('That reminder has already been cancelled.');
            }
            if ($action === 'pause') {
                $status = 'paused';
            } elseif ($action === 'cancel') {
                $status = 'cancelled';
                $next = null;
            } else {
                $this->requireActiveRecipients($this->recipientIdsForSchedule($id, (int) $row['recipient_user_id']));
                $startLocal = (new DateTimeImmutable((string) $row['start_at'], new DateTimeZone('UTC')))
                    ->setTimezone($this->timezone);
                $next = $this->nextOccurrence($startLocal, (string) $row['end_on'],
                    (string) $row['frequency'], (int) $row['interval_days'], new DateTimeImmutable('now', new DateTimeZone('UTC')));
                if ($next === null) {
                    throw new InvalidArgumentException('The schedule has ended. Edit its dates before resuming.');
                }
                $status = 'active';
            }
            $this->db->prepare(
                'UPDATE hub_custom_notification_schedules
                 SET status = ?, next_run_at = ?, updated_by_user_id = ? WHERE id = ?'
            )->execute([$status, $next, (int) $actor['id'], $id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->schedule($id);
    }

    public function delete(int $id, array $actor): void
    {
        $this->requireAdministrator($actor);
        if ($id <= 0) {
            throw new InvalidArgumentException('Choose a valid reminder.');
        }
        $this->db->beginTransaction();
        try {
            // Serialise against a due delivery. Deleting the schedule never
            // deletes notifications that have already reached the recipient.
            $statement = $this->db->prepare('SELECT id FROM hub_custom_notification_schedules WHERE id = ? FOR UPDATE');
            $statement->execute([$id]);
            if (!$statement->fetch()) {
                throw new InvalidArgumentException('That reminder no longer exists.');
            }
            $this->db->prepare('DELETE FROM hub_custom_notification_schedules WHERE id = ?')->execute([$id]);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function processDue(): int
    {
        $lock = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute(['erc_hub_custom_notification_schedules']);
        if ((int) $lock->fetchColumn() !== 1) {
            return 0;
        }

        $sent = 0;
        try {
            $due = $this->db->query(
                'SELECT id FROM hub_custom_notification_schedules
                 WHERE status = "active" AND next_run_at IS NOT NULL AND next_run_at <= UTC_TIMESTAMP()
                 ORDER BY next_run_at, id LIMIT 50'
            );
            foreach (array_map('intval', $due->fetchAll(PDO::FETCH_COLUMN)) as $id) {
                $this->db->beginTransaction();
                try {
                    $statement = $this->db->prepare(
                        'SELECT s.*, u.active AS recipient_active
                         FROM hub_custom_notification_schedules s
                         JOIN users u ON u.id = s.recipient_user_id
                         WHERE s.id = ? FOR UPDATE'
                    );
                    $statement->execute([$id]);
                    $row = $statement->fetch();
                    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
                    if (!$row || $row['status'] !== 'active' || $row['next_run_at'] === null
                        || (string) $row['next_run_at'] > $now->format('Y-m-d H:i:s')) {
                        $this->db->commit();
                        continue;
                    }
                    $recipients = $this->recipientDetailsForSchedule($id, $row);
                    $activeRecipients = array_values(array_filter($recipients,
                        static fn (array $recipient): bool => (bool) $recipient['active']));
                    if ($activeRecipients === []) {
                        $this->db->prepare(
                            'UPDATE hub_custom_notification_schedules SET status = "paused" WHERE id = ?'
                        )->execute([$id]);
                        $this->db->commit();
                        continue;
                    }
                    if ($now->setTimezone($this->timezone)->format('Y-m-d') > (string) $row['end_on']) {
                        $this->db->prepare(
                            'UPDATE hub_custom_notification_schedules SET status = "completed", next_run_at = NULL WHERE id = ?'
                        )->execute([$id]);
                        $this->db->commit();
                        continue;
                    }

                    $actorId = $row['updated_by_user_id'] ?? $row['created_by_user_id'];
                    foreach ($activeRecipients as $recipient) {
                        $this->notifications->create((int) $recipient['id'], 'custom_reminder',
                            (string) $row['title'], (string) $row['message'],
                            $row['source_date'] === null ? '/notifications'
                                : $this->rotaLink((string) $row['source_date'], $row['source_staff_id'] === null ? null : (int) $row['source_staff_id']),
                            $actorId === null ? null : (int) $actorId);
                    }
                    $startLocal = (new DateTimeImmutable((string) $row['start_at'], new DateTimeZone('UTC')))
                        ->setTimezone($this->timezone);
                    $next = $this->nextOccurrence($startLocal, (string) $row['end_on'],
                        (string) $row['frequency'], (int) $row['interval_days'], $now);
                    $this->db->prepare(
                        'UPDATE hub_custom_notification_schedules
                         SET status = ?, next_run_at = ?, last_scheduled_at = ?,
                             last_sent_at = ?, sent_count = sent_count + 1 WHERE id = ?'
                    )->execute([$next === null ? 'completed' : 'active', $next,
                        (string) $row['next_run_at'], $now->format('Y-m-d H:i:s'), $id]);
                    $this->db->commit();
                    $sent += count($activeRecipients);
                } catch (Throwable $throwable) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }
                    error_log('Custom reminder ' . $id . ' failed: ' . $throwable->getMessage());
                }
            }
        } finally {
            $release = $this->db->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute(['erc_hub_custom_notification_schedules']);
        }
        return $sent;
    }

    private function schedule(int $id): array
    {
        $statement = $this->db->prepare(
            'SELECT s.*, u.username AS recipient_username, u.display_name AS recipient_name,
                    u.active AS recipient_active
             FROM hub_custom_notification_schedules s
             JOIN users u ON u.id = s.recipient_user_id WHERE s.id = ?'
        );
        $statement->execute([$id]);
        $row = $statement->fetch();
        if (!$row) {
            throw new RuntimeException('The saved reminder could not be loaded.');
        }
        return $this->present($row, $this->recipientDetailsForSchedule($id, $row));
    }

    private function present(array $row, array $recipients): array
    {
        if ($recipients === []) {
            $recipients = [[
                'id' => (int) $row['recipient_user_id'],
                'name' => (string) ($row['recipient_name'] ?: $row['recipient_username']),
                'username' => (string) $row['recipient_username'],
                'active' => (bool) $row['recipient_active'],
            ]];
        }
        $utc = new DateTimeZone('UTC');
        $start = (new DateTimeImmutable((string) $row['start_at'], $utc))->setTimezone($this->timezone);
        $next = $row['next_run_at'] === null ? null
            : (new DateTimeImmutable((string) $row['next_run_at'], $utc))->setTimezone($this->timezone);
        return [
            'id' => (int) $row['id'],
            'recipient_user_id' => (int) $recipients[0]['id'],
            'recipient_name' => (string) $recipients[0]['name'],
            'recipient_username' => (string) $recipients[0]['username'],
            'recipient_active' => count(array_filter($recipients,
                static fn (array $recipient): bool => !(bool) $recipient['active'])) === 0,
            'recipient_user_ids' => array_map(static fn (array $recipient): int => (int) $recipient['id'], $recipients),
            'recipients' => $recipients,
            'title' => (string) $row['title'],
            'message' => (string) $row['message'],
            'source_date' => $row['source_date'] === null ? null : (string) $row['source_date'],
            'source_staff_id' => $row['source_staff_id'] === null ? null : (int) $row['source_staff_id'],
            'source_label' => $row['source_label'] === null ? null : (string) $row['source_label'],
            'source_url' => $row['source_date'] === null ? null
                : $this->rotaLink((string) $row['source_date'], $row['source_staff_id'] === null ? null : (int) $row['source_staff_id']),
            'start_at_local' => $start->format('Y-m-d\TH:i'),
            'end_on' => (string) $row['end_on'],
            'frequency' => (string) $row['frequency'],
            'interval_days' => (int) $row['interval_days'],
            'status' => (string) $row['status'],
            'next_run_at' => $next?->format('Y-m-d\TH:i'),
            'last_sent_at' => $row['last_sent_at'] === null ? null
                : (new DateTimeImmutable((string) $row['last_sent_at'], $utc))
                    ->setTimezone($this->timezone)->format('Y-m-d\TH:i'),
            'sent_count' => (int) $row['sent_count'],
        ];
    }

    private function recipientsForSchedules(array $scheduleIds): array
    {
        if ($scheduleIds === []) {
            return [];
        }
        $placeholders = implode(', ', array_fill(0, count($scheduleIds), '?'));
        $statement = $this->db->prepare(
            'SELECT r.schedule_id, u.id, u.username, u.display_name, u.active
             FROM hub_custom_notification_recipients r
             JOIN users u ON u.id = r.user_id
             WHERE r.schedule_id IN (' . $placeholders . ')
             ORDER BY r.schedule_id, u.display_name, u.username'
        );
        $statement->execute($scheduleIds);
        $recipients = [];
        foreach ($statement->fetchAll() as $row) {
            $recipients[(int) $row['schedule_id']][] = [
                'id' => (int) $row['id'],
                'name' => (string) ($row['display_name'] ?: $row['username']),
                'username' => (string) $row['username'],
                'active' => (bool) $row['active'],
            ];
        }
        return $recipients;
    }

    private function recipientDetailsForSchedule(int $id, array $schedule): array
    {
        $recipients = $this->recipientsForSchedules([$id])[$id] ?? [];
        if ($recipients !== []) {
            return $recipients;
        }
        return [[
            'id' => (int) $schedule['recipient_user_id'],
            'name' => (string) ($schedule['recipient_name'] ?? $schedule['recipient_user_id']),
            'username' => (string) ($schedule['recipient_username'] ?? ''),
            'active' => (bool) ($schedule['recipient_active'] ?? false),
        ]];
    }

    private function recipientIdsForSchedule(int $id, int $fallbackId): array
    {
        $statement = $this->db->prepare(
            'SELECT user_id FROM hub_custom_notification_recipients WHERE schedule_id = ? ORDER BY user_id'
        );
        $statement->execute([$id]);
        $ids = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
        return $ids === [] ? [$fallbackId] : $ids;
    }

    private function requireActiveRecipients(array $ids): void
    {
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare(
            'SELECT id FROM users WHERE active = 1 AND id IN (' . $placeholders . ') FOR UPDATE'
        );
        $statement->execute($ids);
        if (count($statement->fetchAll(PDO::FETCH_COLUMN)) !== count($ids)) {
            throw new InvalidArgumentException('Every recipient must be an active account.');
        }
    }

    private function sortedIds(array $ids): array
    {
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    private function nextOccurrence(
        DateTimeImmutable $startLocal,
        string $endOn,
        string $frequency,
        int $intervalDays,
        DateTimeImmutable $afterUtc
    ): ?string {
        $utc = new DateTimeZone('UTC');
        $candidate = $startLocal;
        if ($candidate->setTimezone($utc) <= $afterUtc) {
            if ($frequency === 'once') {
                return null;
            }
            $afterLocal = $afterUtc->setTimezone($this->timezone);
            $stepMonths = match ($frequency) {
                'monthly' => 1, 'yearly' => 12,
                default => null,
            };
            if ($stepMonths !== null) {
                $months = ((int) $afterLocal->format('Y') - (int) $startLocal->format('Y')) * 12
                    + (int) $afterLocal->format('n') - (int) $startLocal->format('n');
                $steps = max(0, intdiv($months, $stepMonths));
                $candidate = $this->occurrenceInMonth($startLocal, $steps * $stepMonths);
                while ($candidate->setTimezone($utc) <= $afterUtc) {
                    $candidate = $this->occurrenceInMonth($startLocal, ++$steps * $stepMonths);
                }
            } else {
                $stepDays = match ($frequency) {
                    'daily' => 1, 'weekly' => 7, 'every_n_days' => $intervalDays,
                    default => throw new InvalidArgumentException('The saved frequency is not valid.'),
                };
                $startDate = new DateTimeImmutable($startLocal->format('Y-m-d'), $utc);
                $afterDate = new DateTimeImmutable($afterLocal->format('Y-m-d'), $utc);
                $days = (int) $startDate->diff($afterDate)->days;
                $steps = max(0, intdiv($days, $stepDays));
                $candidate = $startLocal->modify('+' . ($steps * $stepDays) . ' days');
                while ($candidate->setTimezone($utc) <= $afterUtc) {
                    $candidate = $startLocal->modify('+' . (++$steps * $stepDays) . ' days');
                }
            }
        }
        return $candidate->format('Y-m-d') <= $endOn
            ? $candidate->setTimezone($utc)->format('Y-m-d H:i:s') : null;
    }

    private function occurrenceInMonth(DateTimeImmutable $startLocal, int $months): DateTimeImmutable
    {
        $month = $startLocal->setDate((int) $startLocal->format('Y'), (int) $startLocal->format('n'), 1)
            ->modify('+' . $months . ' months');
        $day = min((int) $startLocal->format('j'), (int) $month->format('t'));
        return $month->setDate((int) $month->format('Y'), (int) $month->format('n'), $day)
            ->setTime((int) $startLocal->format('H'), (int) $startLocal->format('i'));
    }

    private function rotaLink(string $date, ?int $staffId): string
    {
        $link = '/rota?month=' . substr($date, 0, 7) . '&focus_date=' . $date;
        return $staffId === null ? $link : $link . '&focus_staff=' . $staffId;
    }

    private function requireAdministrator(array $actor): void
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new RuntimeException('Only Administrators can manage custom notifications.');
        }
    }
}
