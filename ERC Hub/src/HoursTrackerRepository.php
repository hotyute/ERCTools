<?php

declare(strict_types=1);

namespace ERCHub;

use DateTimeImmutable;
use DateTimeZone;
use Closure;
use InvalidArgumentException;
use PDO;
use Throwable;

require_once __DIR__ . '/RotaShiftSwapRepository.php';

/** Approval-gated hours owed between colleagues or by the company. */
final class HoursTrackerRepository
{
    private const AWAITING_REPLY_NOTICE = 'These hours are on hold until the rota shift is confirmed.';
    private const APPROVAL_PAGE_SIZE = 25;
    private const AUDIT_RECENT_LIMIT = 100;
    private const ROTA_HOURS = [
        'rota_shift' => ['label' => 'Rota shift',
            'api' => '/api/rota/shift-hours', 'flag' => null, 'codes' => ['D', 'N', 'L'],
            'increase' => 'rota_shift_plus', 'deduct' => 'rota_shift_minus'],
        'rota_do' => ['label' => 'DO',
            'api' => '/api/rota/days-owed', 'flag' => null, 'codes' => ['DO'], 'increase' => null, 'deduct' => 'rota_do'],
        'rota_off' => ['label' => 'OFF',
            'api' => '/api/rota/off-hours', 'flag' => null, 'codes' => ['OFF'], 'increase' => null, 'deduct' => 'rota_off'],
        'rota_extra' => ['label' => 'Extra duty',
            'api' => '/api/rota/extra-duty-hours', 'flag' => 'extra_duty', 'increase' => 'rota_extra', 'deduct' => null],
        'rota_ss' => ['label' => 'Shift swap',
            'api' => '/api/rota/shift-swap-hours', 'flag' => 'shift_swap', 'increase' => 'rota_ss_add', 'deduct' => 'rota_ss_deduct'],
        'rota_cs' => ['label' => 'Pattern change (CS)', 'picker_label' => 'Pattern change',
            'api' => '/api/rota/pattern-change-hours', 'flag' => 'pattern_changed', 'increase' => 'rota_cs_add', 'deduct' => 'rota_cs_deduct'],
    ];
    private readonly DateTimeZone $timezone;
    private ?bool $offsetPeerBalances = null;

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        string $timezone,
        private readonly ?Closure $clock = null,
        private readonly ?LiveUpdateRepository $liveUpdates = null,
        private readonly ?PortalSettingsRepository $settings = null,
        private readonly ?EmployeeShiftRepository $employeeShifts = null
    ) {
        $this->timezone = new DateTimeZone($timezone);
    }

    /** Shared definitions for API routes, controls and shift eligibility. */
    public static function rotaHoursModes(): array
    {
        return self::ROTA_HOURS;
    }

    public static function rotaHoursKindsForEntry(array $entry): array
    {
        $code = strtoupper(trim((string) ($entry['type_code'] ?? '')));
        if ($code === '') return [];
        $kinds = [];
        foreach (self::ROTA_HOURS as $kind => $mode) {
            if (isset($mode['codes']) ? in_array($code, $mode['codes'], true)
                : filter_var($entry[$mode['flag']] ?? false, FILTER_VALIDATE_BOOL)) {
                $kinds[] = $kind;
            }
        }
        return $kinds;
    }

    public static function canViewAllBalances(array $actor): bool
    {
        return ($actor['position'] ?? '') === 'Administrator'
            || (($actor['position'] ?? '') !== 'Observer' && !empty($actor['can_manage_leave_balances']));
    }

    private static function canLinkApprovalToRota(array $actor): bool
    {
        return ($actor['position'] ?? '') === 'Administrator' && !empty($actor['can_edit_rota'])
            && !in_array('rota', $actor['disabled_modules'] ?? [], true)
            && !in_array('rota', $actor['read_only_modules'] ?? [], true);
    }

    public function reviewCount(array $actor): int
    {
        if (($actor['position'] ?? '') !== 'Administrator') return 0;
        return (int) $this->db->query(
            "SELECT COUNT(*) FROM hub_leave_hours_entries h WHERE h.status = 'pending' AND " . $this->validRotaHoursSql()
        )->fetchColumn();
    }

    public function approvalAudit(array $actor, ?int $beforeId = null): array
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only Administrators can view the approval audit.');
        }
        $where = '';
        $parameters = [];
        if ($beforeId !== null) {
            $cursor = $this->db->prepare('SELECT reviewed_at FROM hub_leave_hours_approval_log WHERE hours_entry_id = ?');
            $cursor->execute([$beforeId]);
            $time = $cursor->fetchColumn();
            if ($time === false) {
                throw new InvalidArgumentException('That approval audit page is unavailable.');
            }
            $where = 'WHERE a.reviewed_at < ? OR (a.reviewed_at = ? AND a.hours_entry_id < ?)';
            $parameters = [$time, $time, $beforeId];
        }
        $statement = $this->db->prepare(
            "SELECT h.id, h.entry_type, h.minutes, h.occurred_on, h.note, h.status,
                    a.decision, a.reviewed_by_user_id, a.reviewer_name, a.review_note,
                    rota_shift.staff_id AS linked_staff_id, rota_shift.shift_date AS linked_date, rota_shift.display_code AS linked_code,
                    link.hours_kind AS linked_hours_kind,
                    DATE_FORMAT(a.reviewed_at, '%Y-%m-%dT%H:%i:%sZ') AS reviewed_at,
                    COALESCE(NULLIF(c.display_name, ''), c.username) AS creditor_name,
                    COALESCE(NULLIF(d.display_name, ''), d.username, 'Company') AS debtor_name,
                    COALESCE(NULLIF(s.display_name, ''), s.username) AS submitter_name, "
            . $this->rotaPendingConfirmationSql() . " AS rota_pending_confirmation
             FROM hub_leave_hours_approval_log a
             JOIN hub_leave_hours_entries h ON h.id = a.hours_entry_id
             JOIN users c ON c.id = h.creditor_user_id
             LEFT JOIN users d ON d.id = h.debtor_user_id
             JOIN users s ON s.id = h.submitted_by_user_id
             LEFT JOIN hub_hours_approval_rota_links link ON link.hours_entry_id = a.hours_entry_id
             LEFT JOIN rota_entries rota_shift ON rota_shift.id = link.rota_entry_id
             $where
             ORDER BY a.reviewed_at DESC, a.hours_entry_id DESC LIMIT " . (self::APPROVAL_PAGE_SIZE + 1)
        );
        $statement->execute($parameters);
        $entries = $statement->fetchAll();
        $canLink = self::canLinkApprovalToRota($actor);
        $hasOlder = count($entries) > self::APPROVAL_PAGE_SIZE;
        if ($hasOlder) array_pop($entries);
        foreach ($entries as &$entry) {
            $entry['id'] = (int) $entry['id'];
            $entry['minutes'] = (int) $entry['minutes'];
            $entry['reviewed_by_user_id'] = $entry['reviewed_by_user_id'] === null ? null : (int) $entry['reviewed_by_user_id'];
            $entry['awaiting_reply'] = $entry['status'] === 'approved' && (bool) $entry['rota_pending_confirmation'];
            if ($canLink && $entry['linked_staff_id'] !== null) {
                $entry['rota_shift'] = ['staff_id' => (int) $entry['linked_staff_id'], 'shift_date' => $entry['linked_date'],
                    'display_code' => $entry['linked_code'], 'hours_label' => self::approvalHoursLabel($entry['linked_hours_kind'])];
            }
            unset($entry['rota_pending_confirmation'], $entry['linked_staff_id'], $entry['linked_date'], $entry['linked_code'], $entry['linked_hours_kind']);
        }
        unset($entry);
        return ['entries' => $entries, 'next_before' => $hasOlder ? $entries[array_key_last($entries)]['id'] : null];
    }

    public function overview(array $actor, ?int $focusEntryId = null, ?int $focusAuditId = null): array
    {
        $userId = (int) $actor['id'];
        $today = $this->today()->format('Y-m-d');
        $people = $this->db->prepare(
            "SELECT id, COALESCE(NULLIF(display_name, ''), username) AS name
             FROM users WHERE active = 1 AND position <> 'Observer'
             ORDER BY name, id"
        );
        $people->execute();
        $allPeople = array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $people->fetchAll()
        );

        $balanceRows = [];
        $owedToMe = 0;
        $iOwe = 0;
        foreach ($this->currentBalances($today, $userId) as $row) {
            $amount = (int) $row['minutes'];
            $mine = (int) $row['creditor_user_id'] === $userId;
            // A negative ledger balance reverses who is currently owed.
            $inMyFavour = $mine ? $amount > 0 : $amount < 0;
            if ($inMyFavour) $owedToMe += abs($amount);
            else $iOwe += abs($amount);
            $balanceRows[] = [
                'person' => $row['debtor_user_id'] === null ? 'Company' : ($mine ? $row['debtor_name'] : $row['creditor_name']),
                'company' => $row['debtor_user_id'] === null,
                'direction' => $inMyFavour ? 'owed_to_me' : 'i_owe',
                'minutes' => abs($amount),
            ];
        }

        $myEntries = $this->db->prepare($this->entrySelect() .
            ' WHERE h.creditor_user_id = ? OR h.debtor_user_id = ? ORDER BY h.id DESC LIMIT 300');
        $myEntries->execute([$userId, $userId]);
        $myRows = $myEntries->fetchAll();
        if ($focusEntryId && !in_array($focusEntryId, array_map('intval', array_column($myRows, 'id')), true)) {
            $focused = $this->db->prepare($this->entrySelect() . ' WHERE h.id = ? AND (h.creditor_user_id = ? OR h.debtor_user_id = ?)');
            $focused->execute([$focusEntryId, $userId, $userId]);
            if ($row = $focused->fetch()) $myRows[] = $row;
        }

        $canReview = ($actor['position'] ?? '') === 'Administrator';
        $canViewAll = self::canViewAllBalances($actor);
        $review = [];
        $reviewCount = 0;
        $adminBalances = [];
        $allBalances = [];
        $scheduledEntries = [];
        $adjustments = [];
        $auditTrail = [];
        if ($canViewAll) {
            foreach ($this->currentBalances($today) as $row) {
                $minutes = (int) $row['minutes'];
                $creditorName = (string) $row['creditor_name'];
                $debtorName = $row['debtor_user_id'] === null ? 'Company' : (string) $row['debtor_name'];
                $allBalances[] = [
                    'creditor_user_id' => $minutes < 0 ? ($row['debtor_user_id'] === null ? null : (int) $row['debtor_user_id']) : (int) $row['creditor_user_id'],
                    'creditor_name' => $minutes < 0 ? $debtorName : $creditorName,
                    'debtor_user_id' => $minutes < 0 ? (int) $row['creditor_user_id'] : ($row['debtor_user_id'] === null ? null : (int) $row['debtor_user_id']),
                    'debtor_name' => $minutes < 0 ? $creditorName : $debtorName,
                    'minutes' => abs($minutes),
                    'is_reversed' => $minutes < 0,
                ];
                if ($canReview) $adminBalances[] = [
                    'creditor_user_id' => (int) $row['creditor_user_id'],
                    'debtor_user_id' => $row['debtor_user_id'] === null ? null : (int) $row['debtor_user_id'],
                    'minutes' => $minutes,
                ];
            }
            $scheduledQuery = $this->db->prepare($this->entrySelect(true) .
                " WHERE h.status = 'approved' AND h.occurred_on > ? AND " . $this->activeBalancePeopleSql()
                . ' AND ' . $this->validRotaHoursSql() . ' ORDER BY h.occurred_on, h.id');
            $scheduledQuery->execute([$today]);
            $scheduledEntries = array_map(static function (array $row): array {
                return [
                    'id' => (int) $row['id'],
                    'creditor_user_id' => (int) $row['creditor_user_id'],
                    'creditor_name' => (string) $row['creditor_name'],
                    'debtor_user_id' => $row['debtor_user_id'] === null ? null : (int) $row['debtor_user_id'],
                    'debtor_name' => $row['debtor_user_id'] === null ? 'Company' : (string) $row['debtor_name'],
                    'entry_type' => (string) $row['entry_type'],
                    'minutes' => (int) $row['minutes'],
                    'occurred_on' => (string) $row['occurred_on'],
                    'awaiting_reply' => (bool) $row['rota_pending_confirmation'],
                ];
            }, $scheduledQuery->fetchAll());
        }
        if ($canReview) {
            $reviewCount = $this->reviewCount($actor);
            $pending = $this->db->query($this->entrySelect() .
                " WHERE h.status = 'pending' AND " . $this->validRotaHoursSql() . ' ORDER BY h.id ASC LIMIT 150');
            $review = array_map([$this, 'normaliseEntry'], $pending->fetchAll());
            $recentAdjustments = $this->db->query($this->entrySelect() .
                " WHERE h.status IN ('approved', 'cancelled') AND h.entry_type IN ('adjust_add', 'adjust_remove')
                  ORDER BY h.id DESC LIMIT " . self::AUDIT_RECENT_LIMIT);
            $adjustments = array_map([$this, 'normaliseEntry'], $recentAdjustments->fetchAll());
            $auditTrail = $this->hoursAuditTrail($adjustments, $focusAuditId);
        }

        return [
            'today' => $today,
            'timezone' => $this->timezone->getName(),
            'next_date_change_at' => $this->today()->modify('+1 day')->format(DateTimeImmutable::ATOM),
            'people' => array_values(array_filter($allPeople, static fn (array $person): bool => $person['id'] !== $userId)),
            'all_people' => $canReview ? $allPeople : [],
            'shift_unit_minutes' => $this->employeeShifts?->minutesPerShiftForUsers($canViewAll ? array_column($allPeople, 'id') : [$userId]) ?? [],
            'balances' => $balanceRows,
            'offset_peer_balances' => $this->offsetsPeerBalances(),
            'owed_to_me_minutes' => $owedToMe,
            'i_owe_minutes' => $iOwe,
            'entries' => array_map([$this, 'normaliseEntry'], $myRows),
            'can_review' => $canReview,
            'can_link_rota' => self::canLinkApprovalToRota($actor),
            'can_view_all_balances' => $canViewAll,
            'all_balances' => $allBalances,
            'all_scheduled_entries' => $scheduledEntries,
            'review_count' => $reviewCount,
            'review' => $review,
            'admin_balances' => $adminBalances,
            'adjustments' => $adjustments,
            'audit_trail' => $auditTrail,
        ];
    }

    /** Keep an independent recent window for each source. */
    private function hoursAuditTrail(array $adjustments, ?int $focusAuditId = null): array
    {
        $events = array_map(static fn (array $entry): array => [
            'key' => 'adjustment:' . $entry['id'], 'source' => 'adjustment', 'id' => $entry['id'],
            'recorded_at' => (new DateTimeImmutable($entry['created_at'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z'),
            'entry' => $entry,
        ], $adjustments);
        $cancelled = $this->db->query($this->entrySelect() .
            ' WHERE hc.hours_entry_id IS NOT NULL ORDER BY hc.cancelled_at DESC, h.id DESC LIMIT ' . self::AUDIT_RECENT_LIMIT);
        foreach ($cancelled->fetchAll() as $row) {
            $entry = $this->normaliseEntry($row);
            $events[] = ['key' => 'cancellation:' . $entry['id'], 'source' => 'cancellation', 'id' => $entry['id'],
                'recorded_at' => $entry['cancelled_at'], 'entry' => $entry];
        }
        $latestFirst = static fn (array $left, array $right): int => strcmp($right['recorded_at'], $left['recorded_at'])
            ?: strcmp($right['source'], $left['source']) ?: $right['id'] <=> $left['id'];
        usort($events, $latestFirst);
        $events = array_slice($events, 0, self::AUDIT_RECENT_LIMIT);

        $rotaSql = "SELECT id, action, summary, actor_user_id, actor_username,
                DATE_FORMAT(shift_date, '%Y-%m-%d') AS occurred_on,
                DATE_FORMAT(created_at, '%Y-%m-%dT%H:%i:%sZ') AS recorded_at
            FROM rota_audit_log
            WHERE action IN ('rota_hours_credited', 'rota_hours_deducted', 'rota_hours_cancelled')";
        $rotaRows = $this->db->query($rotaSql . ' ORDER BY created_at DESC, id DESC LIMIT ' . self::AUDIT_RECENT_LIMIT)->fetchAll();
        if ($focusAuditId && !in_array($focusAuditId, array_map('intval', array_column($rotaRows, 'id')), true)) {
            $focused = $this->db->prepare($rotaSql . ' AND id = ?');
            $focused->execute([$focusAuditId]);
            if ($row = $focused->fetch()) $rotaRows[] = $row;
        }
        foreach ($rotaRows as $event) {
            $event['id'] = (int) $event['id'];
            $event['actor_user_id'] = $event['actor_user_id'] === null ? null : (int) $event['actor_user_id'];
            $event['key'] = 'rota:' . $event['id'];
            $event['source'] = 'rota';
            $events[] = $event;
        }
        usort($events, $latestFirst);
        return $events;
    }

    public function create(array $actor, array $payload): array
    {
        $userId = (int) $actor['id'];
        $relationship = (string) ($payload['relationship'] ?? '');
        $type = (string) ($payload['entry_type'] ?? '');
        if (!in_array($relationship, ['colleague_owes_me', 'i_owe_colleague', 'company_owes_me'], true)
            || !in_array($type, ['earned', 'repaid'], true)) {
            throw new InvalidArgumentException('Choose who owes the hours and whether they were earned or repaid.');
        }
        $minutes = filter_var($payload['minutes'] ?? null, FILTER_VALIDATE_INT);
        if ($minutes === false || $minutes < 1 || $minutes > 60000) {
            throw new InvalidArgumentException('Enter between one minute and 1,000 hours.');
        }
        $occurredOn = $this->effectiveDate($payload['occurred_on'] ?? '');
        $note = trim((string) ($payload['note'] ?? ''));
        if ($note === '' || mb_strlen($note) > 1000) {
            throw new InvalidArgumentException('Add a short explanation for the approver (up to 1,000 characters).');
        }

        $counterpartyId = filter_var($payload['counterparty_id'] ?? null, FILTER_VALIDATE_INT);
        if ($relationship !== 'company_owes_me' && ($counterpartyId === false || $counterpartyId < 1 || $counterpartyId === $userId)) {
            throw new InvalidArgumentException('Choose another active colleague.');
        }
        $creditorId = $relationship === 'i_owe_colleague' ? (int) $counterpartyId : $userId;
        $debtorId = $relationship === 'company_owes_me' ? null
            : ($relationship === 'i_owe_colleague' ? $userId : (int) $counterpartyId);

        $this->db->beginTransaction();
        try {
            $this->lockPeople($creditorId, $debtorId);
            if ($type === 'repaid' && $this->remainingMinutes($creditorId, $debtorId, true, $occurredOn) < $minutes) {
                throw new InvalidArgumentException('That repayment exceeds the approved hours available on its effective date, including scheduled repayments.');
            }
            $insert = $this->db->prepare(
                'INSERT INTO hub_leave_hours_entries
                 (creditor_user_id, debtor_user_id, entry_type, minutes, occurred_on, note, submitted_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $insert->execute([$creditorId, $debtorId, $type, $minutes, $occurredOn, $note, $userId]);
            $id = (int) $this->db->lastInsertId();
            $this->notifyReviewers($userId, $id);
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $this->entry($id);
    }

    public function withdraw(int $entryId, array $actor): void
    {
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                "UPDATE hub_leave_hours_entries SET status = 'withdrawn'
                 WHERE id = ? AND submitted_by_user_id = ? AND status = 'pending' AND entry_type NOT IN (" . $this->sqlTypes($this->rotaEntryTypes()) . ')'
            );
            $statement->execute([$entryId, (int) $actor['id']]);
            if ($statement->rowCount() !== 1) {
                throw new InvalidArgumentException('Only your own pending hours entry can be withdrawn.');
            }
            $this->refreshReviewers();
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }

    /** Only an administrator may cancel approved hours that have not taken effect. */
    public function cancelScheduled(int $entryId, array $actor): array
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only Administrators can cancel scheduled hours.');
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_leave_hours_entries WHERE id = ? FOR UPDATE');
            $statement->execute([$entryId]);
            $row = $statement->fetch();
            $today = $this->today()->format('Y-m-d');
            if (!$row || $row['status'] !== 'approved' || $row['occurred_on'] <= $today) {
                throw new InvalidArgumentException('Only approved hours with a future effective date can be cancelled. This entry may already have changed or taken effect.');
            }
            $valid = $this->db->prepare('SELECT h.id FROM hub_leave_hours_entries h WHERE h.id = ? AND ' . $this->validRotaHoursSql());
            $valid->execute([$entryId]);
            if (!$valid->fetchColumn()) {
                throw new InvalidArgumentException('This tracked-hours shift is no longer on the rota for this account.');
            }
            $update = $this->db->prepare("UPDATE hub_leave_hours_entries SET status = 'cancelled'
                WHERE id = ? AND status = 'approved' AND occurred_on > ?");
            $update->execute([$entryId, $today]);
            if ($update->rowCount() !== 1) throw new InvalidArgumentException('This scheduled hours entry has changed. Reload the tracker.');
            $actorId = (int) $actor['id'];
            $this->db->prepare('INSERT INTO hub_leave_hours_cancellations (hours_entry_id, cancelled_by_user_id) VALUES (?, ?)')
                ->execute([$entryId, $actorId]);
            if (in_array($row['entry_type'], $this->rotaEntryTypes(), true)) {
                // The Rota's own stream follows its audit log for the affected dates.
                $link = $this->db->prepare('SELECT staff_id, shift_date FROM hub_rota_hours_deductions WHERE hours_entry_id = ?');
                $link->execute([$entryId]);
                if ($cell = $link->fetch()) {
                    $this->auditRotaHours((int) $cell['staff_id'], $cell['shift_date'], $actor, 'rota_scheduled_hours_cancelled',
                        'Scheduled tracked hours cancelled (' . (int) $row['minutes'] . ' minutes) · ' . $row['note']);
                }
            }
            $message = 'An Administrator cancelled the scheduled ' . intdiv((int) $row['minutes'], 60) . 'h '
                . ((int) $row['minutes'] % 60) . 'm entry effective ' . $row['occurred_on'] . '. It will not change your tracked balance.';
            foreach (array_unique(array_filter([(int) $row['creditor_user_id'], (int) ($row['debtor_user_id'] ?? 0), (int) $row['submitted_by_user_id']])) as $personId) {
                if ($personId !== $actorId) $this->notifications->create($personId, 'leave', 'Scheduled hours cancelled',
                    $message, '/leave?hours=1', $actorId);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return $this->entry($entryId);
    }

    /** Approved corrections count from their effective date, without a separate posting job. */
    public function adjust(array $actor, array $payload): array
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only Administrators can adjust tracked hours.');
        }
        $creditorId = filter_var($payload['creditor_user_id'] ?? null, FILTER_VALIDATE_INT);
        $rawDebtor = $payload['debtor_user_id'] ?? null;
        $debtorId = $rawDebtor === null || $rawDebtor === '' ? null : filter_var($rawDebtor, FILTER_VALIDATE_INT);
        if ($creditorId === false || $creditorId < 1 || $debtorId === false || ($debtorId !== null && ($debtorId < 1 || $debtorId === $creditorId))) {
            throw new InvalidArgumentException('Choose the person owed and a different colleague, or the company, as debtor.');
        }
        $direction = (string) ($payload['direction'] ?? '');
        if (!in_array($direction, ['add', 'remove'], true)) {
            throw new InvalidArgumentException('Choose Increase or Reduce.');
        }
        $minutes = filter_var($payload['minutes'] ?? null, FILTER_VALIDATE_INT);
        if ($minutes === false || $minutes < 1 || $minutes > 60000) {
            throw new InvalidArgumentException('Enter between one minute and 1,000 hours.');
        }
        $occurredOn = $this->effectiveDate($payload['occurred_on'] ?? '');
        $reason = trim((string) ($payload['reason'] ?? ''));
        if ($reason === '' || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('Explain the adjustment in up to 1,000 characters.');
        }

        $this->db->beginTransaction();
        try {
            $this->lockPeople((int) $creditorId, $debtorId === null ? null : (int) $debtorId);
            $insert = $this->db->prepare(
                'INSERT INTO hub_leave_hours_entries
                 (creditor_user_id, debtor_user_id, entry_type, minutes, occurred_on, note,
                  status, submitted_by_user_id, reviewed_by_user_id, reviewed_at)
                 VALUES (?, ?, ?, ?, ?, ?, \'approved\', ?, ?, CURRENT_TIMESTAMP)'
            );
            $actorId = (int) $actor['id'];
            $insert->execute([
                (int) $creditorId,
                $debtorId === null ? null : (int) $debtorId,
                $direction === 'add' ? 'adjust_add' : 'adjust_remove',
                $minutes,
                $occurredOn,
                $reason,
                $actorId,
                $actorId,
            ]);
            $id = (int) $this->db->lastInsertId();
            $scheduled = $occurredOn > $this->today()->format('Y-m-d');
            $message = 'An Administrator ' . ($scheduled ? 'scheduled an adjustment to' : ($direction === 'add' ? 'increased' : 'reduced')) .
                ' tracked hours by ' . intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm. Reason: ' . $reason;
            if ($scheduled) $message .= ' Effective ' . $occurredOn . ' (' . ($direction === 'add' ? 'increase' : 'reduction') . ').';
            foreach (array_unique(array_filter([(int) $creditorId, (int) ($debtorId ?? 0)])) as $participantId) {
                if ($participantId !== $actorId) {
                    $this->notifications->create($participantId, 'leave', $scheduled ? 'Hours adjustment scheduled' : 'Tracked hours adjusted', $message, '/leave?hours=1', $actorId);
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $this->entry($id);
    }

    public function approvalShiftOptions(int $entryId, mixed $date, array $actor): array
    {
        if (!self::canLinkApprovalToRota($actor)) {
            throw new InvalidArgumentException('Linking an approval requires Rota edit access.');
        }
        $query = $this->db->prepare("SELECT creditor_user_id, debtor_user_id, occurred_on, entry_type FROM hub_leave_hours_entries
            WHERE id = ? AND status = 'pending' AND entry_type IN ('earned', 'repaid')");
        $query->execute([$entryId]);
        $request = $query->fetch();
        if (!$request) throw new InvalidArgumentException('This request is no longer available to link.');
        return $this->approvalShifts($request, $this->effectiveDate($date ?? $request['occurred_on']));
    }

    private function approvalShifts(array $request, int|string $selection): array
    {
        $byId = is_int($selection);
        $query = $this->db->prepare('SELECT ' . RotaShiftSwapRepository::SHIFT_FIELDS . ', assignment.user_id,
                type.code AS type_code, entry.extra_duty, entry.shift_swap, entry.pattern_changed
            FROM ' . RotaShiftSwapRepository::ROSTERED_SHIFTS . '
            WHERE assignment.is_vacant = 0 AND assignment.user_id IN (?, ?) AND '
            . ($byId ? 'entry.id = ? FOR UPDATE' : 'entry.shift_date = ? ORDER BY assignment.display_name, entry.id'));
        $temporaryEnabled = ($this->settings?->rotaSettings()['rota_temporary_staff_enabled'] ?? '1') === '1';
        $query->execute([(int) $temporaryEnabled, (int) $request['creditor_user_id'], (int) $request['debtor_user_id'], $selection]);
        $shifts = $query->fetchAll();
        $direction = $request['entry_type'] === 'earned' ? 'increase' : 'deduct';
        foreach ($shifts as &$shift) {
            $shift['hours_types'] = [];
            foreach (self::rotaHoursKindsForEntry($shift) as $kind) {
                if (self::ROTA_HOURS[$kind][$direction] !== null) {
                    $shift['hours_types'][] = ['kind' => $kind, 'label' => self::approvalHoursLabel($kind)];
                }
            }
            unset($shift['type_code'], $shift['extra_duty'], $shift['shift_swap'], $shift['pattern_changed']);
        }
        unset($shift);
        return $shifts;
    }

    private static function approvalHoursLabel(?string $kind): ?string
    {
        $mode = self::ROTA_HOURS[$kind ?? ''] ?? [];
        return $mode['picker_label'] ?? $mode['label'] ?? null;
    }

    public function review(int $entryId, string $decision, string $note, array $actor, ?int $rotaEntryId = null, ?string $hoursKind = null): array
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only Administrators can approve tracked hours.');
        }
        if (!in_array($decision, ['approved', 'declined'], true)) {
            throw new InvalidArgumentException('Choose Approve or Decline.');
        }
        if ($rotaEntryId !== null && ($decision !== 'approved' || !self::canLinkApprovalToRota($actor))) {
            throw new InvalidArgumentException('You can link a shift when approving with Rota edit access.');
        }
        if ($hoursKind !== null && $rotaEntryId === null) {
            throw new InvalidArgumentException('Choose a Rota shift for this hours type.');
        }
        $note = trim($note);
        if (mb_strlen($note) > 1000 || ($decision === 'declined' && $note === '')) {
            throw new InvalidArgumentException('Add a reason when declining (up to 1,000 characters).');
        }
        $offsetPeers = $decision === 'approved' && $this->offsetsPeerBalances();
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare('SELECT * FROM hub_leave_hours_entries WHERE id = ? FOR UPDATE');
            $statement->execute([$entryId]);
            $row = $statement->fetch();
            if (!$row || $row['status'] !== 'pending') {
                throw new InvalidArgumentException('This hours entry is no longer awaiting approval.');
            }
            $rotaShift = null;
            if ($rotaEntryId !== null) {
                if (!in_array($row['entry_type'], ['earned', 'repaid'], true)) {
                    throw new InvalidArgumentException('Only requests submitted through the Hours Tracker can be linked here.');
                }
                $rotaShift = $this->approvalShifts($row, $rotaEntryId)[0] ?? null;
                if (!$rotaShift) throw new InvalidArgumentException('Choose a saved shift for someone on this hours request.');
                $this->effectiveDate($rotaShift['shift_date']);
                if ($hoursKind !== null && !in_array($hoursKind, array_column($rotaShift['hours_types'], 'kind'), true)) {
                    throw new InvalidArgumentException('Choose an hours type available for this request on the selected Rota shift.');
                }
                $rotaShift['hours_label'] = self::approvalHoursLabel($hoursKind);
                unset($rotaShift['hours_types']);
            }
            $awaitingReply = false;
            if (in_array($row['entry_type'], $this->rotaEntryTypes(), true)) {
                $confirmation = $this->db->prepare('SELECT ' . $this->rotaPendingConfirmationSql() . '
                    FROM hub_leave_hours_entries h WHERE h.id = ?');
                $confirmation->execute([$entryId]);
                $replyStatus = $confirmation->fetchColumn();
                if ($replyStatus === null || $replyStatus === false) {
                    throw new InvalidArgumentException('This tracked-hours shift is no longer on the rota for this account.');
                }
                $awaitingReply = (bool) $replyStatus;
            }
            $creditorId = (int) $row['creditor_user_id'];
            $debtorId = $row['debtor_user_id'] === null ? null : (int) $row['debtor_user_id'];
            $isRepayment = in_array($row['entry_type'], $this->repaymentTypes(), true);
            if ($decision === 'approved' && ($isRepayment || ($offsetPeers && $debtorId !== null))) {
                // An opposing credit can reduce the pair's balance just like a repayment.
                $this->lockPeople($creditorId, $debtorId, requireActive: $isRepayment);
                if ($row['entry_type'] === 'repaid'
                    && $this->remainingMinutes($creditorId, $debtorId, true, (string) $row['occurred_on'], $entryId) < (int) $row['minutes']) {
                    throw new InvalidArgumentException('The hours owed have changed. This repayment can no longer be approved.');
                }
            }
            $update = $this->db->prepare(
                'UPDATE hub_leave_hours_entries
                 SET status = ?, reviewed_by_user_id = ?, reviewed_at = NOW(), review_note = ?
                 WHERE id = ? AND status = \'pending\''
            );
            $update->execute([$decision, (int) $actor['id'], $note === '' ? null : $note, $entryId]);
            $audit = $this->db->prepare(
                "INSERT INTO hub_leave_hours_approval_log
                    (hours_entry_id, decision, reviewed_by_user_id, reviewer_name, reviewed_at, review_note)
                 SELECT h.id, h.status, h.reviewed_by_user_id,
                        COALESCE(NULLIF(r.display_name, ''), r.username, ''), h.reviewed_at, h.review_note
                 FROM hub_leave_hours_entries h
                 LEFT JOIN users r ON r.id = h.reviewed_by_user_id
                 WHERE h.id = ?"
            );
            $audit->execute([$entryId]);
            if ($rotaShift) {
                $this->db->prepare('INSERT INTO hub_hours_approval_rota_links (hours_entry_id, rota_entry_id, rota_user_id, hours_kind)
                    VALUES (?, ?, ?, ?)')->execute([$entryId, $rotaEntryId, $rotaShift['user_id'], $hoursKind]);
                $this->auditRotaHours((int) $rotaShift['staff_id'], $rotaShift['shift_date'], $actor,
                    'rota_hours_request_linked', 'Approved Hours Tracker request linked to ' . $rotaShift['display_name'] . '’s shift'
                    . ($hoursKind === null ? '' : ' · ' . $rotaShift['hours_label']));
            }
            $title = $decision === 'approved' ? 'Hours entry approved' : 'Hours entry declined';
            $message = 'Your tracked hours entry has been ' . $decision . '.' . ($note !== '' ? ' ' . $note : '');
            $effectiveMessage = '';
            if ($decision === 'approved') {
                if ($awaitingReply) $effectiveMessage = ' ' . self::AWAITING_REPLY_NOTICE;
                elseif ($row['occurred_on'] > $this->today()->format('Y-m-d')) $effectiveMessage = ' It will take effect on ' . $row['occurred_on'] . '.';
            }
            $message .= $effectiveMessage;
            if ((int) $row['submitted_by_user_id'] !== (int) $actor['id']) {
                $this->notifications->create((int) $row['submitted_by_user_id'], 'leave', $title, $message, '/leave?hours=1', (int) $actor['id']);
            }
            foreach ([(int) $row['creditor_user_id'], (int) ($row['debtor_user_id'] ?? 0)] as $participantId) {
                if ($participantId > 0 && $participantId !== (int) $row['submitted_by_user_id'] && $participantId !== (int) $actor['id']) {
                    $this->notifications->create($participantId, 'leave', $title, 'A tracked hours entry involving you was ' . $decision . '.' . $effectiveMessage, '/leave?hours=1', (int) $actor['id']);
                }
            }
            $this->refreshReviewers();
            $this->db->commit();
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
        return $this->entry($entryId) + ($rotaShift ? ['rota_shift' => $rotaShift] : []);
    }

    private function lockPeople(int $creditorId, ?int $debtorId, bool $requireActive = true): void
    {
        $this->lockHoursPeople([$creditorId, $debtorId], $requireActive);
    }

    private function lockHoursPeople(array $accountIds, bool $requireActive = true): void
    {
        $ids = array_unique(array_filter($accountIds));
        sort($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $statement = $this->db->prepare(
            "SELECT id, active, position FROM users WHERE id IN ($placeholders) ORDER BY id FOR UPDATE"
        );
        $statement->execute($ids);
        $rows = $statement->fetchAll();
        if (count($rows) !== count($ids)) {
            throw new InvalidArgumentException('The selected account could not be found.');
        }
        foreach ($rows as $row) {
            if ($requireActive && ((int) $row['active'] !== 1 || $row['position'] === 'Observer')) {
                throw new InvalidArgumentException('Choose an active colleague who can use Leave.');
            }
        }
    }

    private function today(): DateTimeImmutable
    {
        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', $this->timezone);
        return $now->setTimezone($this->timezone)->setTime(0, 0);
    }

    private function effectiveDate(mixed $rawDate): string
    {
        $value = is_string($rawDate) ? trim($rawDate, " \t\r\n") : '';
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            throw new InvalidArgumentException('Choose a valid effective date.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, $this->timezone);
        if (!$date || $date->format('Y-m-d') !== $value || $date < $this->today()->modify('-5 years')) {
            throw new InvalidArgumentException('Choose a valid effective date, no earlier than five years ago. Future dates are allowed.');
        }
        return $value;
    }

    /** Available on a date without spending hours committed to later repayments. */
    private function remainingMinutes(int $creditorId, ?int $debtorId, bool $includePendingRepayments, string $effectiveOn, ?int $excludeId = null): int
    {
        return $this->balanceProjection($creditorId, $debtorId, $includePendingRepayments, $effectiveOn,
            $excludeId === null ? [] : [$excludeId])['available_minutes'];
    }

    /** Signed balance for the chosen date, plus the separately reserved repayment allowance. */
    private function balanceProjection(int $creditorId, ?int $debtorId, bool $includePendingRepayments, string $effectiveOn, array $excludeIds = []): array
    {
        $offsetPeers = $debtorId !== null && $this->offsetsPeerBalances();
        $pair = '(h.creditor_user_id = ? AND h.debtor_user_id <=> ?)';
        $parties = [$creditorId, $debtorId];
        if ($offsetPeers) {
            $pair .= ' OR (h.creditor_user_id = ? AND h.debtor_user_id = ?)';
            array_push($parties, $debtorId, $creditorId);
        }
        $repaymentTypes = $this->repaymentTypes();
        $increaseTypes = $this->increaseTypes();
        $exclude = $excludeIds ? ' AND h.id NOT IN (' . implode(',', array_fill(0, count($excludeIds), '?')) . ')' : '';
        $statement = $this->db->prepare(
            "SELECT h.occurred_on, h.entry_type, h.minutes, h.creditor_user_id, h.status
             FROM hub_leave_hours_entries h
             WHERE ($pair)$exclude
               AND (h.status = 'approved' OR (CAST(? AS SIGNED) = 1 AND h.status = 'pending' AND h.entry_type IN (" . $this->sqlTypes($repaymentTypes) . ')))
               AND ' . $this->rotaPendingConfirmationSql() . ' = 0'
        );
        $statement->execute([...$parties, ...$excludeIds, $includePendingRepayments ? 1 : 0]);
        $today = $this->today()->format('Y-m-d');
        $effectiveOn = max($today, $effectiveOn);
        $changes = [];
        $repaymentDates = [];
        foreach ($statement->fetchAll() as $row) {
            $opposite = (int) $row['creditor_user_id'] !== $creditorId;
            // An unapproved repayment in the opposite direction cannot fund a new one.
            if ($opposite && $row['status'] !== 'approved') continue;
            $date = max($today, (string) $row['occurred_on']);
            $minutes = (int) $row['minutes'];
            $change = in_array($row['entry_type'], $increaseTypes, true) ? $minutes : -$minutes;
            $changes[$date] = ($changes[$date] ?? 0) + ($opposite ? -$change : $change);
            if (!$opposite && in_array($row['entry_type'], $repaymentTypes, true)) $repaymentDates[$date] = true;
        }
        ksort($changes);
        $balance = 0;
        foreach ($changes as $date => $change) {
            if ($date <= $effectiveOn) $balance += $change;
        }
        $balanceAtDate = $balance;
        $available = $balance;
        foreach ($changes as $date => $change) {
            if ($date <= $effectiveOn) continue;
            $balance += $change;
            // Net peer credits take effect on their date. Only later repayments reserve time now.
            if (!$offsetPeers || isset($repaymentDates[$date])) $available = min($available, $balance);
        }
        return ['balance_minutes' => $balanceAtDate, 'available_minutes' => max(0, $available)];
    }

    private function notifyReviewers(int $submitterId, int $entryId): void
    {
        $users = $this->db->query("SELECT id FROM users WHERE active = 1 AND position = 'Administrator'")->fetchAll();
        foreach ($users as $user) {
            if ((int) $user['id'] === $submitterId) {
                $this->notifications->touchUser($submitterId);
                continue;
            }
            $this->notifications->create((int) $user['id'], 'leave', 'Tracked hours to approve',
                'An hours entry is waiting for your approval.', '/leave?hours=1', $submitterId);
        }
    }

    /** Refresh every administrator's approval badge, without creating alerts. */
    private function refreshReviewers(): void
    {
        $reviewers = $this->db->query("SELECT id FROM users WHERE active = 1 AND position = 'Administrator'")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($reviewers as $id) $this->notifications->touchUser((int) $id);
    }

    private function entry(int $entryId): array
    {
        $statement = $this->db->prepare($this->entrySelect() . ' WHERE h.id = ?');
        $statement->execute([$entryId]);
        $row = $statement->fetch();
        if (!$row) throw new InvalidArgumentException('The hours entry could not be found.');
        return $this->normaliseEntry($row);
    }

    private function entrySelect(bool $balanceSummary = false): string
    {
        // Balance viewers need dates and amounts, not private approval notes or audit history.
        $fields = 'h.id, h.creditor_user_id, h.debtor_user_id, h.entry_type, h.minutes, h.occurred_on, '
            . $this->rotaPendingConfirmationSql() . ' AS rota_pending_confirmation';
        if (!$balanceSummary) $fields .= ', h.note, h.status, h.submitted_by_user_id,
                       h.reviewed_by_user_id, h.reviewed_at, h.review_note, h.created_at,
                       hc.cancelled_by_user_id, hc.cancelled_at,
                       COALESCE(NULLIF(canceller.display_name, \'\'), canceller.username) AS cancelled_by_name';
        return "SELECT $fields,
                       COALESCE(NULLIF(c.display_name, ''), c.username) AS creditor_name,
                       COALESCE(NULLIF(d.display_name, ''), d.username) AS debtor_name"
            . ($balanceSummary ? '' : ", COALESCE(NULLIF(s.display_name, ''), s.username) AS submitter_name") . "
                FROM hub_leave_hours_entries h
                JOIN users c ON c.id = h.creditor_user_id
                LEFT JOIN users d ON d.id = h.debtor_user_id"
            . ($balanceSummary ? '' : ' JOIN users s ON s.id = h.submitted_by_user_id
                LEFT JOIN hub_leave_hours_cancellations hc ON hc.hours_entry_id = h.id
                LEFT JOIN users canceller ON canceller.id = hc.cancelled_by_user_id');
    }

    /** Balance summaries only show relationships between currently active accounts. */
    private function activeBalancePeopleSql(): string
    {
        return 'c.active = 1 AND (h.debtor_user_id IS NULL OR d.active = 1)';
    }

    private function offsetsPeerBalances(): bool
    {
        return $this->offsetPeerBalances ??= ($this->settings?->hoursTrackerSettings()['hours_tracker_offset_peer_balances'] ?? '0') === '1';
    }

    private function currentBalances(string $today, ?int $userId = null): array
    {
        $statement = $this->db->prepare($this->balanceSelect($userId !== null));
        $statement->execute($userId === null ? [$today] : [$today, $userId, $userId]);
        $rows = $statement->fetchAll();
        if (!$this->offsetsPeerBalances()) return $rows;

        // Use one signed balance per pair of account IDs. A company balance keeps its own direction.
        $byPair = [];
        foreach ($rows as $row) {
            if ($row['debtor_user_id'] !== null && (int) $row['creditor_user_id'] > (int) $row['debtor_user_id']) {
                [$row['creditor_user_id'], $row['debtor_user_id']] = [$row['debtor_user_id'], $row['creditor_user_id']];
                [$row['creditor_name'], $row['debtor_name']] = [$row['debtor_name'], $row['creditor_name']];
                $row['minutes'] = -(int) $row['minutes'];
            }
            $key = $row['creditor_user_id'] . ':' . ($row['debtor_user_id'] ?? 'company');
            $row['minutes'] = (int) $row['minutes'] + ($byPair[$key]['minutes'] ?? 0);
            $byPair[$key] = $row;
        }
        $rows = array_values(array_filter($byPair, static fn (array $row): bool => $row['minutes'] !== 0));
        usort($rows, static fn (array $left, array $right): int => abs($right['minutes']) <=> abs($left['minutes'])
            ?: strcasecmp($left['creditor_name'], $right['creditor_name'])
            ?: strcasecmp((string) $left['debtor_name'], (string) $right['debtor_name']));
        return $rows;
    }

    /** Approved, effective directional totals before any peer offsets. */
    private function balanceSelect(bool $personal = false): string
    {
        $total = 'SUM(CASE WHEN h.entry_type IN (' . $this->sqlTypes($this->increaseTypes()) . ') THEN h.minutes ELSE -CAST(h.minutes AS SIGNED) END)';
        return "SELECT h.creditor_user_id, h.debtor_user_id,
                       COALESCE(NULLIF(c.display_name, ''), c.username) AS creditor_name,
                       COALESCE(NULLIF(d.display_name, ''), d.username) AS debtor_name,
                       $total AS minutes
                FROM hub_leave_hours_entries h
                JOIN users c ON c.id = h.creditor_user_id
                LEFT JOIN users d ON d.id = h.debtor_user_id
                WHERE h.status = 'approved' AND h.occurred_on <= ? AND " . $this->activeBalancePeopleSql()
            . ' AND ' . $this->rotaPendingConfirmationSql() . ' = 0'
            . ($personal ? ' AND (h.creditor_user_id = ? OR h.debtor_user_id = ?)' : '')
            . " GROUP BY h.creditor_user_id, h.debtor_user_id, c.display_name, c.username, d.display_name, d.username
                HAVING $total <> 0
                ORDER BY ABS($total) DESC, creditor_name, debtor_name";
    }

    private function normaliseEntry(array $row): array
    {
        foreach (['id', 'creditor_user_id', 'minutes', 'submitted_by_user_id'] as $key) $row[$key] = (int) $row[$key];
        foreach (['debtor_user_id', 'reviewed_by_user_id'] as $key) $row[$key] = $row[$key] === null ? null : (int) $row[$key];
        $row['cancelled_by_user_id'] = $row['cancelled_by_user_id'] === null ? null : (int) $row['cancelled_by_user_id'];
        if ($row['cancelled_at'] !== null) {
            $row['cancelled_at'] = (new DateTimeImmutable($row['cancelled_at'], new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        }
        $active = in_array($row['status'], ['pending', 'approved'], true);
        if ($row['rota_pending_confirmation'] === null && $active) {
            $row['status'] = 'withdrawn';
            $row['review_note'] = 'The tracked-hours shift was removed or this rota cell no longer belongs to this account.';
        }
        $row['awaiting_reply'] = $active && (bool) $row['rota_pending_confirmation'];
        unset($row['rota_pending_confirmation']);
        $row['is_scheduled'] = $row['status'] === 'approved' && $row['occurred_on'] > $this->today()->format('Y-m-d');
        return $row;
    }

    /** A DO is not a repayment until someone explicitly sets its hours. */
    public function rotaDaysOwed(int $staffId, string $date, array $actor): array
    {
        return $this->rotaHours($staffId, $date, $actor, 'rota_do');
    }

    /** All rota-linked changes share their ledger, approval, dates and lifecycle. */
    public function rotaHours(int $staffId, string $date, array $actor, string $kind): array
    {
        $this->assertRotaHoursAccess($actor);
        $mode = $this->rotaHoursMode($kind);
        $date = $this->effectiveDate($date);
        $cell = $this->rotaHoursCell($staffId, $date, $kind);
        $link = $this->rotaHoursLinks($staffId, $date, $kind)[0] ?? null;
        $eligible = $this->canSetRotaHours($cell);
        $active = $link && $this->rotaHoursLineApplies($link, $cell) && in_array($link['status'], ['approved', 'pending'], true);
        $direction = $mode['increase'] === null || ($link && $link['entry_type'] === $mode['deduct']) ? 'remove' : 'add';
        return [
            'staff_id' => $staffId, 'date' => $date, 'person_name' => $cell['display_name'],
            'kind' => $kind, 'direction' => $direction, 'can_set' => $eligible,
            'can_deduct' => $mode['deduct'] !== null && $eligible,
            'options' => $eligible ? $this->rotaHoursOptions((int) $cell['user_id'], $date, $active ? [(int) $link['id']] : []) : [],
            'entry_id' => $link ? (int) $link['id'] : 0,
            'minutes' => $active ? (int) $link['minutes'] : 0,
            'debtor_user_id' => $active && $link['debtor_user_id'] !== null ? (int) $link['debtor_user_id'] : null,
            'status' => $active ? $link['status'] : ($link ? ($link['status'] === 'declined' ? 'declined' : 'withdrawn') : 'none'),
            'is_scheduled' => $active && $link['status'] === 'approved' && $date > $this->today()->format('Y-m-d'),
            'awaiting_reply' => (bool) $cell['pending_confirmation'],
        ];
    }

    public function rotaTrackedHours(int $staffId, string $date, array $actor): array
    {
        $this->assertRotaHoursAccess($actor);
        $date = $this->effectiveDate($date);
        $cell = $this->rotaHoursCell($staffId, $date);
        $links = $this->editableRotaHoursLinks($staffId, $date, $cell);
        $eligible = $this->canSetRotaHours($cell);
        $lines = [];
        $scheduled = $date > $this->today()->format('Y-m-d');
        foreach ($links as $link) {
            $lines[] = [
                'entry_id' => (int) $link['id'], 'kind' => $link['kind'],
                'direction' => $link['entry_type'] === self::ROTA_HOURS[$link['kind']]['deduct'] ? 'remove' : 'add',
                'debtor_user_id' => $link['debtor_user_id'] === null ? null : (int) $link['debtor_user_id'],
                'minutes' => (int) $link['minutes'], 'status' => $link['status'],
                'is_scheduled' => $scheduled && $link['status'] === 'approved',
            ];
        }
        return [
            'staff_id' => $staffId, 'date' => $date, 'person_name' => $cell['display_name'],
            'can_set' => $eligible, 'awaiting_reply' => (bool) $cell['pending_confirmation'],
            'kinds' => self::rotaHoursKindsForEntry($cell), 'lines' => $lines,
            'linked_approvals' => $cell['is_vacant'] || $cell['user_id'] === null ? []
                : $this->linkedApprovalsForShift((int) $cell['shift_id'], (int) $cell['user_id']),
            'revision' => $this->rotaHoursRevision($cell, $links),
            'options' => $eligible ? $this->rotaHoursOptions((int) $cell['user_id'], $date, array_keys($links), array_column($lines, 'debtor_user_id')) : [],
        ];
    }

    private function linkedApprovalsForShift(int $shiftId, int $userId): array
    {
        $query = $this->db->prepare("SELECT h.id, h.entry_type, h.minutes, h.occurred_on, link.hours_kind,
                COALESCE(NULLIF(c.display_name, ''), c.username) AS creditor_name,
                COALESCE(NULLIF(d.display_name, ''), d.username, 'Company') AS debtor_name
            FROM hub_hours_approval_rota_links link
            JOIN hub_leave_hours_entries h ON h.id = link.hours_entry_id
            JOIN users c ON c.id = h.creditor_user_id
            LEFT JOIN users d ON d.id = h.debtor_user_id
            WHERE link.rota_entry_id = ? AND link.rota_user_id = ? AND h.status = 'approved'
            ORDER BY h.id");
        $query->execute([$shiftId, $userId]);
        $approvals = $query->fetchAll();
        foreach ($approvals as &$approval) {
            $approval['hours_label'] = self::approvalHoursLabel($approval['hours_kind']);
            unset($approval['hours_kind']);
        }
        unset($approval);
        return $approvals;
    }

    /** Save the editor's complete list against the version it opened, including explicit removals. */
    public function saveRotaTrackedHours(array $payload, array $actor): array
    {
        $this->assertRotaHoursAccess($actor);
        $staffId = filter_var($payload['staff_id'] ?? null, FILTER_VALIDATE_INT);
        $date = $this->effectiveDate($payload['date'] ?? '');
        $revision = $payload['revision'] ?? null;
        $lines = $payload['lines'] ?? null;
        if (!$staffId || !is_string($revision) || !is_array($lines) || !array_is_list($lines)) {
            throw new InvalidArgumentException('Choose a shift and its tracked hours lines.');
        }
        $this->db->beginTransaction();
        try {
            $cell = $this->rotaHoursCell($staffId, $date, lock: true);
            $existing = $this->editableRotaHoursLinks($staffId, $date, $cell, true);
            if ($this->rotaHoursRevision($cell, $existing) !== $revision) {
                throw new InvalidArgumentException('The tracked hours or shift details changed. Reload the hours before saving.');
            }
            $kinds = self::rotaHoursKindsForEntry($cell);
            $kept = [];
            $changes = [];
            foreach ($lines as $line) {
                $kind = is_array($line) ? ($line['kind'] ?? null) : null;
                if (!in_array($kind, $kinds, true)) {
                    throw new InvalidArgumentException('Choose a tracked hours type that applies to this saved shift.');
                }
                $values = $this->rotaHoursValues($line, $kind);
                $id = $values['entry_id'];
                $link = $existing[$id] ?? null;
                if ($id && (!$link || isset($kept[$id]))) {
                    throw new InvalidArgumentException('One of the tracked hours lines has changed. Reload the hours before saving.');
                }
                if ($id) $kept[$id] = true;
                if (!$this->sameRotaHoursLine($cell, $link, $values)) $changes[] = $values;
            }
            $removed = array_diff_key($existing, $kept);
            if ($changes || $removed) {
                $creditorId = $this->rotaHoursOwner($cell);
                $debtors = array_column($changes, 'debtor_user_id');
                if (in_array($creditorId, $debtors, true)) {
                    throw new InvalidArgumentException('Choose the company or another colleague for each tracked hours line.');
                }
                $this->lockHoursPeople([$creditorId, ...$debtors]);
                foreach ($removed as $link) {
                    $this->cancelRotaHoursEntry($link, $staffId, $date, $actor, $this->rotaHoursLabel($link['kind']) . ' hours removed');
                }
                // Each changed line keeps its position and receives its own ledger entry and audit history.
                foreach ($changes as $values) {
                    $this->replaceRotaHoursLine($staffId, $date, $cell, $existing[$values['entry_id']] ?? null, $values, $actor);
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return $this->rotaTrackedHours($staffId, $date, $actor);
    }

    public function saveRotaDaysOwed(array $payload, array $actor): array
    {
        return $this->saveRotaHours($payload, $actor, 'rota_do');
    }

    public function saveRotaHours(array $payload, array $actor, string $kind): array
    {
        $this->assertRotaHoursAccess($actor);
        $values = $this->rotaHoursValues($payload, $kind, allowZero: true);
        $staffId = filter_var($payload['staff_id'] ?? null, FILTER_VALIDATE_INT);
        if (!$staffId) throw new InvalidArgumentException('Choose a rota shift.');
        $date = $this->effectiveDate($payload['date'] ?? '');
        $this->db->beginTransaction();
        try {
            $cell = $this->rotaHoursCell($staffId, $date, $kind, true);
            $link = $this->rotaHoursLinks($staffId, $date, $kind, true)[0] ?? null;
            if ((int) ($link['id'] ?? 0) !== $values['entry_id']) {
                throw new InvalidArgumentException('The ' . $this->rotaHoursLabel($kind) . ' hours changed. Reload the hours before saving.');
            }
            if ($values['minutes'] > 0) {
                $creditorId = $this->rotaHoursOwner($cell);
                if ($creditorId === $values['debtor_user_id']) {
                    throw new InvalidArgumentException('Link this rota person to an active Hub account before using their tracked hours.');
                }
                $this->lockPeople($creditorId, $values['debtor_user_id']);
            }
            if (!$this->sameRotaHoursLine($cell, $link, $values)) {
                $this->replaceRotaHoursLine($staffId, $date, $cell, $link, $values, $actor);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return $this->rotaHours($staffId, $date, $actor, $kind);
    }

    private function rotaHoursValues(array $payload, string $kind, bool $allowZero = false): array
    {
        $mode = $this->rotaHoursMode($kind);
        $direction = $payload['direction'] ?? ($mode['increase'] === null ? 'remove' : 'add');
        $entryType = match ($direction) {
            'add' => $mode['increase'],
            'remove' => $mode['deduct'],
            default => null,
        };
        if ($entryType === null) {
            throw new InvalidArgumentException('Choose an allowed Increase or Deduct action for this ' . $mode['label'] . '.');
        }
        $minutes = filter_var($payload['minutes'] ?? null, FILTER_VALIDATE_INT);
        $id = filter_var($payload['entry_id'] ?? null, FILTER_VALIDATE_INT);
        $debtor = $payload['debtor_user_id'] ?? null;
        $debtorId = $debtor === null || $debtor === '' ? null : filter_var($debtor, FILTER_VALIDATE_INT);
        if ($minutes === false || $minutes < ($allowZero ? 0 : 1) || $minutes > 1440 || $id === false || $id < 0
            || $debtorId === false || ($debtorId !== null && $debtorId < 1)) {
            throw new InvalidArgumentException('Choose a balance and a valid amount of up to 24 hours for this ' . $mode['label'] . ' line.');
        }
        return ['kind' => $kind, 'entry_id' => $id, 'entry_type' => $entryType, 'direction' => $direction,
            'minutes' => $minutes, 'debtor_user_id' => $debtorId];
    }

    private function sameRotaHoursLine(array $cell, ?array $link, array $values): bool
    {
        return $link && in_array($link['status'], ['approved', 'pending'], true)
            && (int) $link['creditor_user_id'] === (int) $cell['user_id']
            && ($link['debtor_user_id'] === null ? null : (int) $link['debtor_user_id']) === $values['debtor_user_id']
            && $link['kind'] === $values['kind'] && $link['entry_type'] === $values['entry_type']
            && (int) $link['minutes'] === $values['minutes'];
    }

    private function replaceRotaHoursLine(int $staffId, string $date, array $cell, ?array $link, array $values, array $actor): void
    {
        if ($link) {
            $this->cancelRotaHoursEntry($link, $staffId, $date, $actor, $this->rotaHoursLabel($link['kind']) . ' hours replaced or removed');
        }
        $minutes = $values['minutes'];
        if ($minutes === 0) return;
        $kind = $values['kind'];
        $label = $this->rotaHoursLabel($kind);
        $credit = $values['direction'] === 'add';
        $change = $credit ? 'credit' : 'deduction';
        $creditorId = (int) $cell['user_id'];
        $debtorId = $values['debtor_user_id'];
        $approved = ($actor['position'] ?? '') === 'Administrator';
        $actorId = (int) $actor['id'];
        $this->db->prepare('INSERT INTO hub_leave_hours_entries
            (creditor_user_id, debtor_user_id, entry_type, minutes, occurred_on, note, status,
             submitted_by_user_id, reviewed_by_user_id, reviewed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
                $creditorId, $debtorId, $values['entry_type'], $minutes, $date,
                $label . ($credit ? ' hours increase' : ' hours deduction') . ' on rota: ' . $cell['display_name'] . ' · ' . $date,
                $approved ? 'approved' : 'pending', $actorId, $approved ? $actorId : null,
                $approved ? (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s') : null,
            ]);
        $id = (int) $this->db->lastInsertId();
        if ($link) {
            $this->db->prepare('UPDATE hub_rota_hours_deductions SET entry_type = ?, hours_entry_id = ? WHERE id = ?')
                ->execute([$kind, $id, $link['link_id']]);
        } else {
            $this->db->prepare('INSERT INTO hub_rota_hours_deductions (staff_id, shift_date, entry_type, hours_entry_id) VALUES (?, ?, ?, ?)')
                ->execute([$staffId, $date, $kind, $id]);
        }
        if (!$approved) $this->notifyReviewers($actorId, $id);
        $scheduled = $date > $this->today()->format('Y-m-d');
        $awaitingReply = (bool) $cell['pending_confirmation'];
        $effect = match (true) {
            !$approved => 'An Administrator must approve the ' . $change . '.' . ($awaitingReply ? ' ' . self::AWAITING_REPLY_NOTICE : ''),
            $awaitingReply => self::AWAITING_REPLY_NOTICE,
            $scheduled => 'The ' . $change . ' will apply on that date.',
            default => 'The tracked balance has been ' . ($credit ? 'increased.' : 'reduced.'),
        };
        foreach (array_unique(array_filter([$creditorId, $debtorId])) as $personId) {
            if ($personId !== $actorId) $this->notifications->create($personId, 'leave', $label . ($approved ? ' hours recorded' : ' hours awaiting approval'),
                $cell['display_name'] . ': ' . intdiv($minutes, 60) . 'h ' . ($minutes % 60) . 'm for ' . $label . ' on ' . $date . '. ' . $effect,
                '/leave?hours=1', $actorId);
        }
        $this->auditRotaHours($staffId, $date, $actor, $credit ? 'rota_hours_credited' : 'rota_hours_deducted',
            $cell['display_name'] . ' ' . $label . ': ' . $minutes . ' minutes ' . ($approved ? 'approved' : 'submitted for approval'));
    }

    /** Cancels incompatible hours and publishes changes to retained hours within the cell transaction. */
    public function cancelRotaHours(int $staffId, string $date, array $actor, array $keepKinds = [], ?bool $pendingConfirmation = null): void
    {
        if (!$this->db->inTransaction()) throw new \LogicException('Rota hours cancellation must be part of the rota transaction.');
        $lock = $this->db->prepare('SELECT pending_confirmation FROM rota_entries WHERE staff_id = ? AND shift_date = ? FOR UPDATE');
        $lock->execute([$staffId, $date]);
        $previousFlag = $lock->fetchColumn();
        $replyChanged = $pendingConfirmation !== null && $previousFlag !== false && (bool) $previousFlag !== $pendingConfirmation;
        $changed = false;
        foreach ($this->rotaHoursLinks($staffId, $date, lock: true) as $link) {
            $kind = $link['kind'];
            $keep = in_array($kind, $keepKinds, true);
            if ($keep && !$replyChanged) continue;
            if (($actor['position'] ?? '') === 'Observer') {
                throw new InvalidArgumentException('This shift has linked tracked hours. Ask an authorised rota editor to change it.');
            }
            if (!$keep) {
                $this->cancelRotaHoursEntry($link, $staffId, $date, $actor, $this->rotaHoursLabel($kind) . ' cleared or replaced on rota');
            }
            $changed = true;
        }
        if ($changed) $this->liveUpdates?->touch('leave');
    }

    private function cancelRotaHoursEntry(array $link, int $staffId, string $date, array $actor, string $reason): void
    {
        if (!in_array($link['status'], ['approved', 'pending'], true)) return;
        $this->db->prepare("UPDATE hub_leave_hours_entries SET status = 'withdrawn', review_note = ? WHERE id = ?")
            ->execute([mb_substr($reason . ' by ' . ($actor['username'] ?? 'rota manager') . '. ' . ($link['review_note'] ?? ''), 0, 1000), $link['id']]);
        $this->auditRotaHours($staffId, $date, $actor, 'rota_hours_cancelled',
            $reason . ' (' . (int) $link['minutes'] . ' minutes) · ' . $link['note']);
        if ($link['status'] === 'pending') $this->refreshReviewers();
    }

    private function assertRotaHoursAccess(array $actor): void
    {
        if (empty($actor['can_edit_rota']) || ($actor['position'] ?? '') === 'Observer') {
            throw new InvalidArgumentException('Only rota editors can set tracked hours on rota shifts.');
        }
    }

    private function rotaHoursLabel(string $kind): string
    {
        return $this->rotaHoursMode($kind)['label'];
    }

    private function rotaHoursMode(string $kind): array
    {
        return self::ROTA_HOURS[$kind] ?? throw new InvalidArgumentException('Choose a supported rota hours action.');
    }

    private function increaseTypes(): array
    {
        return ['earned', 'adjust_add', ...array_filter(array_column(self::ROTA_HOURS, 'increase'))];
    }

    private function repaymentTypes(): array
    {
        return ['repaid', ...array_filter(array_column(self::ROTA_HOURS, 'deduct'))];
    }

    private function rotaEntryTypes(): array
    {
        return [...array_filter(array_column(self::ROTA_HOURS, 'increase')), ...array_filter(array_column(self::ROTA_HOURS, 'deduct'))];
    }

    /** These SQL literals come only from the fixed ledger type definitions. */
    private function sqlTypes(array $types): string
    {
        return implode(', ', array_map(fn (string $type): string => $this->db->quote($type), $types));
    }

    private function rotaHoursPredicate(string $kind): string
    {
        $mode = $this->rotaHoursMode($kind);
        return isset($mode['codes']) ? 'st.code IN (' . $this->sqlTypes($mode['codes']) . ')'
            : 're.' . $mode['flag'] . ' = 1';
    }

    private function rotaHoursCell(int $staffId, string $date, ?string $kind = null, bool $lock = false): array
    {
        // Save operations lock participants together in ID order after loading the shift.
        $accountFields = $lock ? '' : ', owner.active AS account_active, owner.position AS account_position';
        $accountJoin = $lock ? '' : 'LEFT JOIN users owner ON owner.id = rsa.user_id';
        $statement = $this->db->prepare("SELECT rsa.user_id, rsa.display_name, rsa.is_vacant, re.pending_confirmation,
            re.id AS shift_id, st.code AS type_code, re.extra_duty, re.shift_swap, re.pattern_changed$accountFields
            FROM rota_entries re JOIN rota_shift_types st ON st.id = re.shift_type_id
            JOIN rota_staff rs ON rs.id = re.staff_id AND rs.active = 1
            JOIN rota_staff_assignments rsa ON rsa.id = (
                SELECT current_assignment.id FROM rota_staff_assignments current_assignment
                WHERE current_assignment.staff_id = re.staff_id AND current_assignment.starts_on <= re.shift_date
                  AND (current_assignment.ends_on IS NULL OR current_assignment.ends_on >= re.shift_date)
                ORDER BY current_assignment.starts_on DESC, current_assignment.id DESC LIMIT 1)
            $accountJoin
            WHERE re.staff_id = ? AND re.shift_date = ?" . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute([$staffId, $date]);
        $row = $statement->fetch();
        if (!$row || ($kind !== null && !in_array($kind, self::rotaHoursKindsForEntry($row), true))) {
            throw new InvalidArgumentException($kind === null ? 'Save this rota shift before setting its tracked hours.'
                : 'Set and save ' . $this->rotaHoursLabel($kind) . ' on this rota cell before choosing its hours.');
        }
        return $row;
    }

    private function rotaHoursOwner(array $cell): int
    {
        if ($cell['user_id'] === null || $cell['is_vacant']) {
            throw new InvalidArgumentException('Link this rota person to an active Hub account before using their tracked hours.');
        }
        return (int) $cell['user_id'];
    }

    private function canSetRotaHours(array $cell): bool
    {
        return $cell['user_id'] !== null && !$cell['is_vacant'] && !empty($cell['account_active']) && $cell['account_position'] !== 'Observer';
    }

    private function rotaHoursLinks(int $staffId, string $date, ?string $kind = null, bool $lock = false): array
    {
        // The older per-type editor reads one line. Prefer a current entry when there are several.
        $filter = $kind === null ? " AND h.status IN ('approved', 'pending') ORDER BY link.id"
            : " AND link.entry_type = ? ORDER BY CASE WHEN h.status IN ('approved', 'pending') THEN 0 ELSE 1 END, link.id DESC LIMIT 1";
        $statement = $this->db->prepare('SELECT h.*, link.id AS link_id, link.entry_type AS kind FROM hub_rota_hours_deductions link
            JOIN hub_leave_hours_entries h ON h.id = link.hours_entry_id WHERE link.staff_id = ? AND link.shift_date = ?'
            . $filter . ($lock ? ' FOR UPDATE' : ''));
        $statement->execute($kind === null ? [$staffId, $date] : [$staffId, $date, $kind]);
        return $statement->fetchAll();
    }

    private function rotaHoursLineApplies(array $link, array $cell): bool
    {
        return in_array($link['kind'], self::rotaHoursKindsForEntry($cell), true)
            && in_array($link['entry_type'], [self::ROTA_HOURS[$link['kind']]['increase'], self::ROTA_HOURS[$link['kind']]['deduct']], true)
            && !$cell['is_vacant'] && $cell['user_id'] !== null && (int) $link['creditor_user_id'] === (int) $cell['user_id'];
    }

    private function editableRotaHoursLinks(int $staffId, string $date, array $cell, bool $lock = false): array
    {
        $links = array_filter($this->rotaHoursLinks($staffId, $date, lock: $lock), fn (array $link): bool => $this->rotaHoursLineApplies($link, $cell));
        return array_column($links, null, 'id');
    }

    private function rotaHoursRevision(array $cell, array $links): string
    {
        return hash('sha256', json_encode([
            (int) $cell['shift_id'], (int) $cell['user_id'], (bool) $cell['is_vacant'], (bool) $cell['pending_confirmation'],
            $cell['type_code'], self::rotaHoursKindsForEntry($cell), array_keys($links), array_column($links, 'status'),
        ], JSON_THROW_ON_ERROR));
    }

    private function rotaHoursOptions(int $userId, string $date, array $excludeIds, array $existingDebtors = []): array
    {
        $active = "u.active = 1 AND u.position <> 'Observer'";
        $existingDebtors = array_values(array_unique(array_filter($existingDebtors)));
        $existing = $existingDebtors ? ' OR u.id IN (' . implode(',', array_fill(0, count($existingDebtors), '?')) . ')' : '';
        $people = $this->db->prepare("SELECT u.id, COALESCE(NULLIF(u.display_name, ''), u.username) AS name,
            ($active) AS selectable FROM users u WHERE u.id <> ? AND ($active$existing) ORDER BY name, u.id");
        $people->execute([$userId, ...$existingDebtors]);
        $options = [];
        foreach ([['id' => null, 'name' => 'Company', 'selectable' => true], ...$people->fetchAll()] as $person) {
            $debtorId = $person['id'] === null ? null : (int) $person['id'];
            $options[] = ['debtor_user_id' => $debtorId, 'name' => $person['name'], 'selectable' => (bool) $person['selectable'],
                ...$this->balanceProjection($userId, $debtorId, true, $date, $excludeIds)];
        }
        return $options;
    }

    private function validRotaHoursSql(): string
    {
        return $this->rotaPendingConfirmationSql() . ' IS NOT NULL';
    }

    /** Returns 1 while awaiting reply, 0 for confirmed and manual hours, or NULL when the link is invalid. */
    private function rotaPendingConfirmationSql(): string
    {
        $rules = [];
        foreach (self::ROTA_HOURS as $kind => $mode) {
            $rules[] = '(link.entry_type = ' . $this->db->quote($kind) . ' AND h.entry_type IN ('
                . $this->sqlTypes(array_filter([$mode['increase'], $mode['deduct']])) . ') AND ' . $this->rotaHoursPredicate($kind) . ')';
        }
        return '(CASE WHEN h.entry_type NOT IN (' . $this->sqlTypes($this->rotaEntryTypes()) . ') THEN 0 ELSE (
            SELECT re.pending_confirmation FROM hub_rota_hours_deductions link
            JOIN rota_entries re ON re.staff_id = link.staff_id AND re.shift_date = link.shift_date
            JOIN rota_shift_types st ON st.id = re.shift_type_id
            JOIN rota_staff rs ON rs.id = re.staff_id AND rs.active = 1
            JOIN rota_staff_assignments rsa ON rsa.id = (
                SELECT current_assignment.id FROM rota_staff_assignments current_assignment
                WHERE current_assignment.staff_id = re.staff_id AND current_assignment.starts_on <= re.shift_date
                  AND (current_assignment.ends_on IS NULL OR current_assignment.ends_on >= re.shift_date)
                ORDER BY current_assignment.starts_on DESC, current_assignment.id DESC LIMIT 1)
            WHERE link.hours_entry_id = h.id AND (' . implode(' OR ', $rules) . ')
              AND rsa.user_id = h.creditor_user_id AND rsa.is_vacant = 0) END)';
    }

    private function auditRotaHours(int $staffId, string $date, array $actor, string $action, string $summary): void
    {
        $this->db->prepare('INSERT INTO rota_audit_log (action, staff_id, shift_date, summary, actor_user_id, actor_username)
            VALUES (?, ?, ?, ?, ?, ?)')->execute([$action, $staffId, $date, mb_substr($summary, 0, 500), (int) $actor['id'], $actor['username'] ?? 'rota manager']);
    }
}
