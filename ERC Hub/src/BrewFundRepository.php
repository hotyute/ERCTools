<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/ObserverAccess.php';

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;

final class BrewFundRepository
{
    private const SCENARIOS = [
        'cash_contribution',
        'personal_purchase',
        'tin_purchase',
        'mixed_contribution',
        'reimbursement',
        'refund',
        'adjustment',
    ];

    private const DENOMINATIONS = [
        '50' => 50.00,
        '20' => 20.00,
        '10' => 10.00,
        '5' => 5.00,
        '2' => 2.00,
        '1' => 1.00,
        '0.50' => 0.50,
        '0.20' => 0.20,
        '0.10' => 0.10,
        '0.05' => 0.05,
        '0.02' => 0.02,
        '0.01' => 0.01,
    ];

    public function __construct(
        private readonly PDO $db,
        private readonly NotificationRepository $notifications,
        private readonly string $timezone = 'Europe/London'
    ) {
    }

    public function canManage(array $actor): bool
    {
        if (($actor['position'] ?? '') === 'Observer') return ObserverAccess::canWriteModule($actor, 'brew_fund');
        $statement = $this->db->query('SELECT manager_user_id FROM hub_brew_fund_settings WHERE id = 1 LIMIT 1');
        $managerId = $statement->fetchColumn();
        return $managerId !== false
            && $managerId !== null
            && (int) $managerId === (int) ($actor['id'] ?? 0);
    }

    public function canEditCounts(array $actor): bool
    {
        return $this->canManage($actor)
            || strcasecmp(trim((string) ($actor['position'] ?? '')), 'Administrator') === 0;
    }

    public function canAssignManager(array $actor): bool
    {
        return ($actor['position'] ?? '') !== 'Observer' && !empty($actor['can_assign_brew_fund_manager']);
    }

    public function overview(array $actor, ?string $rawPeriod = null, ?string $rawActivityPeriod = null): array
    {
        $now = new DateTimeImmutable('now', new DateTimeZone($this->timezone));
        $rangeStart = $rawPeriod === null || trim($rawPeriod) === ''
            ? $now->modify('first day of this month')->sub(new DateInterval('P2M'))
            : $this->normalisePeriod($rawPeriod);
        $rangeStart = $rangeStart->modify('first day of this month');
        $periods = [];
        for ($index = 0; $index < 6; $index++) {
            $month = $rangeStart->add(new DateInterval('P' . $index . 'M'));
            $periods[] = [
                'value' => $month->format('Y-m'),
                'date' => $month->format('Y-m-01'),
                'label' => $month->format('M'),
                'year' => $month->format('Y'),
                'is_current' => $month->format('Y-m') === $now->format('Y-m'),
            ];
        }

        $activityPeriod = $rawActivityPeriod === null || trim($rawActivityPeriod) === ''
            ? $now->modify('first day of this month')->setTime(0, 0)
            : $this->normalisePeriod($rawActivityPeriod)->setTime(0, 0);
        $activityStart = $activityPeriod->setTimezone(new DateTimeZone('UTC'));
        $activityEnd = $activityPeriod->add(new DateInterval('P1M'))->setTimezone(new DateTimeZone('UTC'));
        $activityFrom = $activityStart->format('Y-m-d H:i:s');
        $activityTo = $activityEnd->format('Y-m-d H:i:s');

        $manager = $this->manager();
        $canManage = $this->canManage($actor);
        $canAssign = $this->canAssignManager($actor);
        $members = $this->members();
        $entries = $this->entries(500, $activityFrom, $activityTo);
        $checks = $this->checks(100, $activityFrom, $activityTo);
        $latestCheck = null;
        foreach ($this->checks(100) as $candidate) {
            if ((string) $candidate['status'] === 'active') {
                $latestCheck = $candidate;
                break;
            }
        }
        $tracker = $this->contributionTracker($members, $periods, $now);
        $monthTotals = $this->entryTotals($activityFrom, $activityTo);
        $currentBalance = $this->balanceAt((new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s'));
        $lastCheck = null;
        foreach ($checks as $candidate) {
            if ((string) $candidate['status'] === 'active') {
                $lastCheck = $candidate;
                break;
            }
        }

        $unallocated = (float) $this->db->query(
            "SELECT COALESCE(SUM(GREATEST(e.contribution_credit - COALESCE(a.allocated, 0), 0)), 0)
             FROM hub_brew_fund_entries e
             LEFT JOIN (
                 SELECT entry_id, SUM(amount) AS allocated
                 FROM hub_brew_fund_entry_allocations
                 GROUP BY entry_id
             ) a ON a.entry_id = e.id
             WHERE e.status = 'active' AND e.allocation_complete = 0"
        )->fetchColumn();

        return [
            'can_manage' => $canManage,
            'can_edit_counts' => $this->canEditCounts($actor),
            'can_assign_manager' => $canAssign,
            'can_verify_counts' => (string) ($actor['position'] ?? '') === 'Administrator',
            'manager' => $manager,
            'assignment_users' => $canAssign ? $this->activeUsers() : [],
            'members' => $members,
            'entries' => $entries,
            'checks' => $checks,
            'latest_check' => $latestCheck,
            'periods' => $periods,
            'period_start' => $rangeStart->format('Y-m'),
            'previous_period' => $rangeStart->sub(new DateInterval('P6M'))->format('Y-m'),
            'next_period' => $rangeStart->add(new DateInterval('P6M'))->format('Y-m'),
            'activity_period' => $activityPeriod->format('Y-m'),
            'activity_label' => $activityPeriod->format('F Y'),
            'activity_short_label' => $activityPeriod->format('M Y'),
            'previous_activity_period' => $activityPeriod->sub(new DateInterval('P1M'))->format('Y-m'),
            'next_activity_period' => $activityPeriod->add(new DateInterval('P1M'))->format('Y-m'),
            'activity_is_current' => $activityPeriod->format('Y-m') === $now->format('Y-m'),
            'activity_entry_count' => count($entries),
            'activity_check_count' => count($checks),
            'tracker' => $tracker,
            'stats' => [
                'current_balance' => $currentBalance,
                'month_contributions' => $monthTotals['contribution_credit'],
                'month_spend' => $monthTotals['expense_amount'],
                'month_cash_movement' => $monthTotals['cash_delta'],
                'unallocated_credit' => round($unallocated, 2),
                'last_check_variance' => $lastCheck === null || $lastCheck['variance'] === null
                    ? null
                    : (float) $lastCheck['variance'],
                'last_check_at' => $latestCheck['occurred_at'] ?? null,
            ],
            'audit' => ($canManage || $canAssign) ? $this->audit(30) : [],
            'denominations' => self::DENOMINATIONS,
            'scenarios' => self::SCENARIOS,
            'categories' => ['Tea', 'Coffee', 'Milk', 'Sugar', 'Biscuits', 'Soft drinks', 'Food', 'Supplies', 'Other'],
            'payment_methods' => ['Cash', 'Card', 'Receipt', 'Cash + receipt', 'Bank transfer', 'Other'],
            'next_receipt_reference' => $canManage ? $this->nextReceiptReference() : null,
        ];
    }

    public function receiptNumberOptions(array $actor, ?string $reference = null, ?int $entryId = null): array
    {
        $this->assertCanManage($actor);
        $reference = $this->normaliseReceiptReference($reference);
        $before = $entryId === null ? null : $this->rawEntry($entryId);
        return [
            'next_receipt_reference' => $this->nextReceiptReference(),
            'available' => $reference !== null && $this->receiptIsAvailable($reference, $before),
        ];
    }

    public function saveManager(int $managerUserId, array $actor): array
    {
        $this->assertCanAssign($actor);
        $target = $this->activeUser($managerUserId);
        $this->db->beginTransaction();
        try {
            $current = $this->db->query(
                'SELECT manager_user_id FROM hub_brew_fund_settings WHERE id = 1 FOR UPDATE'
            )->fetchColumn();
            $currentId = $current === false || $current === null ? null : (int) $current;
            if ($currentId !== $managerUserId) {
                $this->db->prepare(
                    'UPDATE hub_brew_fund_settings
                     SET manager_user_id = ?, updated_by_user_id = ?, updated_at = UTC_TIMESTAMP()
                     WHERE id = 1'
                )->execute([$managerUserId, (int) $actor['id']]);
                $this->addAudit('manager', 1, 'manager_changed', [
                    'previous_user_id' => $currentId,
                    'new_user_id' => $managerUserId,
                    'new_manager' => $this->accountName($target),
                ], $actor);
                if ($managerUserId !== (int) $actor['id']) {
                    $this->notifications->create(
                        $managerUserId,
                        'brew_fund_manager_assigned',
                        'You now manage the Brew Fund',
                        'You are the single person currently able to change Brew Fund records.',
                        '/tools/brew-fund',
                        (int) $actor['id']
                    );
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->manager() ?? throw new InvalidArgumentException('The Brew Fund manager could not be assigned.');
    }

    public function saveMember(?int $memberId, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $linkedUserId = filter_var($payload['user_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $linkedUser = $linkedUserId === null ? null : $this->activeUser($linkedUserId);
        $displayName = trim((string) ($payload['display_name'] ?? ''));
        if ($displayName === '' && $linkedUser !== null) {
            $displayName = $this->accountName($linkedUser);
        }
        if ($displayName === '' || mb_strlen($displayName) > 120) {
            throw new InvalidArgumentException('Enter a member name of up to 120 characters.');
        }
        $monthlyDue = $this->money($payload['monthly_due'] ?? 3, false, 'monthly amount');
        if ($monthlyDue <= 0 || $monthlyDue > 1000) {
            throw new InvalidArgumentException('The monthly amount must be more than £0 and no more than £1,000.');
        }
        $startPeriod = $this->optionalPeriodDate($payload['start_period'] ?? null);
        $endPeriod = $this->optionalPeriodDate($payload['end_period'] ?? null);
        if ($startPeriod !== null && $endPeriod !== null && $endPeriod < $startPeriod) {
            throw new InvalidArgumentException('The end month cannot be before the start month.');
        }
        $active = filter_var($payload['active'] ?? true, FILTER_VALIDATE_BOOL);
        $notes = $this->optionalText($payload['notes'] ?? null, 1000);
        if ($linkedUserId !== null) {
            $statement = $this->db->prepare(
                'SELECT id FROM hub_brew_fund_members WHERE user_id = ? AND (? IS NULL OR id <> ?) LIMIT 1'
            );
            $statement->execute([$linkedUserId, $memberId, $memberId]);
            if ($statement->fetchColumn()) {
                throw new InvalidArgumentException('That account is already linked to another Brew Fund member.');
            }
        }

        $this->db->beginTransaction();
        try {
            $before = null;
            if ($memberId === null) {
                $statement = $this->db->prepare(
                    'INSERT INTO hub_brew_fund_members
                        (user_id, display_name, monthly_due, start_period, end_period, active, notes, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $statement->execute([
                    $linkedUserId, $displayName, $monthlyDue, $startPeriod, $endPeriod, $active ? 1 : 0,
                    $notes, (int) $actor['id'], (int) $actor['id'],
                ]);
                $memberId = (int) $this->db->lastInsertId();
                $action = 'member_created';
            } else {
                $before = $this->member($memberId);
                $statement = $this->db->prepare(
                    'UPDATE hub_brew_fund_members
                     SET user_id = ?, display_name = ?, monthly_due = ?, start_period = ?, end_period = ?,
                         active = ?, notes = ?, updated_by_user_id = ?
                     WHERE id = ?'
                );
                $statement->execute([
                    $linkedUserId, $displayName, $monthlyDue, $startPeriod, $endPeriod, $active ? 1 : 0,
                    $notes, (int) $actor['id'], $memberId,
                ]);
                $action = 'member_updated';
            }
            $after = $this->member($memberId);
            $this->addAudit('member', $memberId, $action, ['before' => $before, 'after' => $after], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->member($memberId);
    }

    public function saveEntry(?int $entryId, array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $data = $this->normaliseEntry($payload);
        $this->db->beginTransaction();
        try {
            // Serialize receipt allocation for this fund, including concurrent
            // requests from separate tabs. The claim's primary key is a second
            // database-level guard against duplicate numbers.
            $lock = $this->db->prepare('SELECT manager_user_id FROM hub_brew_fund_settings WHERE id = 1 FOR UPDATE');
            $lock->execute();
            $lock->fetchColumn();
            if (!$this->canManage($actor)) {
                throw new InvalidArgumentException('Only the currently assigned Brew Fund manager can change these records.');
            }
            $before = $entryId === null ? null : $this->rawEntry($entryId);
            if ($before !== null && (string) $before['status'] !== 'active') {
                throw new InvalidArgumentException('A voided entry cannot be edited. Add a replacement entry instead.');
            }
            $mode = (string) ($payload['receipt_mode'] ?? (array_key_exists('receipt_reference', $payload)
                ? ($entryId === null && $data['receipt_reference'] === null ? 'automatic' : 'manual')
                : ($entryId === null ? 'automatic' : 'keep')));
            if (!in_array($mode, ['automatic', 'manual', 'keep'], true) || ($mode === 'keep' && $before === null)) {
                throw new InvalidArgumentException('Choose automatic numbering or enter a receipt number manually.');
            }
            if ($mode === 'keep') $data['receipt_reference'] = $before['receipt_reference'];
            elseif ($mode === 'automatic') {
                $data['receipt_reference'] = abs($data['expense_amount']) >= 0.005 ? $this->nextReceiptReference() : null;
                if ($data['receipt_reference'] === null && abs($data['expense_amount']) >= 0.005) {
                    throw new InvalidArgumentException('The automatic sequence is full. Enter an unused receipt reference manually.');
                }
            }
            elseif ($data['receipt_reference'] === null && abs($data['expense_amount']) >= 0.005) {
                throw new InvalidArgumentException('Enter a receipt number or use automatic numbering.');
            }
            if ($data['receipt_reference'] !== null && !$this->receiptIsAvailable($data['receipt_reference'], $before)) {
                throw new InvalidArgumentException('Receipt #' . $data['receipt_reference'] . ' already exists. Choose a different number or use automatic numbering.');
            }
            if ($entryId === null) {
                $statement = $this->db->prepare(
                    'INSERT INTO hub_brew_fund_entries
                        (occurred_at, scenario, member_id, person_name, description, vendor, category,
                         payment_method, receipt_reference, cash_delta, contribution_credit, expense_amount,
                         notes, allocation_complete, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
                );
                $statement->execute([
                    $data['occurred_at'], $data['scenario'], $data['member_id'], $data['person_name'],
                    $data['description'], $data['vendor'], $data['category'], $data['payment_method'],
                    $data['receipt_reference'], $data['cash_delta'], $data['contribution_credit'],
                    $data['expense_amount'], $data['notes'], (int) $actor['id'], (int) $actor['id'],
                ]);
                $entryId = (int) $this->db->lastInsertId();
                $action = 'entry_created';
            } else {
                $before['items'] = $this->entryItems([$entryId])[$entryId] ?? [];
                $this->db->prepare('DELETE FROM hub_brew_fund_entry_allocations WHERE entry_id = ?')->execute([$entryId]);
                $statement = $this->db->prepare(
                    'UPDATE hub_brew_fund_entries
                     SET occurred_at = ?, scenario = ?, member_id = ?, person_name = ?, description = ?,
                         vendor = ?, category = ?, payment_method = ?, receipt_reference = ?, cash_delta = ?,
                         contribution_credit = ?, expense_amount = ?, notes = ?, allocation_complete = 0,
                         updated_by_user_id = ?
                     WHERE id = ?'
                );
                $statement->execute([
                    $data['occurred_at'], $data['scenario'], $data['member_id'], $data['person_name'],
                    $data['description'], $data['vendor'], $data['category'], $data['payment_method'],
                    $data['receipt_reference'], $data['cash_delta'], $data['contribution_credit'],
                    $data['expense_amount'], $data['notes'], (int) $actor['id'], $entryId,
                ]);
                $action = 'entry_updated';
            }

            $receiptKey = $this->receiptKey($data['receipt_reference']);
            // A grandfathered duplicate may keep its existing number. New or
            // changed numbers always need their own unique claim.
            if ($receiptKey !== null && $receiptKey !== $this->receiptKey($before['receipt_reference'] ?? null)) {
                $this->db->prepare('INSERT INTO hub_brew_fund_receipts (receipt_key, entry_id) VALUES (?, ?)')
                    ->execute([$receiptKey, $entryId]);
            }

            $this->replaceEntryItems($entryId, $data['items']);

            if ($data['contribution_credit'] > 0 && $data['member_id'] !== null && $data['allocate']) {
                $allocated = $this->allocateContribution(
                    $entryId,
                    $data['member_id'],
                    $data['contribution_credit'],
                    $data['allocation_start_period']
                );
                $complete = $allocated >= $data['contribution_credit'] - 0.005;
                $this->db->prepare('UPDATE hub_brew_fund_entries SET allocation_complete = ? WHERE id = ?')
                    ->execute([$complete ? 1 : 0, $entryId]);
            } else {
                $this->db->prepare('UPDATE hub_brew_fund_entries SET allocation_complete = ? WHERE id = ?')
                    ->execute([$data['contribution_credit'] <= 0 ? 1 : 0, $entryId]);
            }
            $after = $this->rawEntry($entryId);
            $after['items'] = $this->entryItems([$entryId])[$entryId] ?? [];
            $this->addAudit('entry', $entryId, $action, ['before' => $before, 'after' => $after], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->entry($entryId);
    }

    public function voidEntry(int $entryId, string $reason, array $actor): void
    {
        $this->assertCanManage($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Give a void reason between 3 and 500 characters.');
        }
        $this->db->beginTransaction();
        try {
            $entry = $this->rawEntry($entryId);
            if ((string) $entry['status'] !== 'active') {
                throw new InvalidArgumentException('That entry is already void.');
            }
            $this->db->prepare(
                "UPDATE hub_brew_fund_entries
                 SET status = 'void', void_reason = ?, voided_by_user_id = ?, voided_at = UTC_TIMESTAMP(), updated_by_user_id = ?
                 WHERE id = ?"
            )->execute([$reason, (int) $actor['id'], (int) $actor['id'], $entryId]);
            $this->addAudit('entry', $entryId, 'entry_voided', ['reason' => $reason, 'entry' => $entry], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function saveContribution(array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $memberId = (int) ($payload['member_id'] ?? 0);
        $member = $this->member($memberId);
        $period = $this->normalisePeriod((string) ($payload['period'] ?? ''))->format('Y-m-01');
        $status = strtolower(trim((string) ($payload['status'] ?? 'due')));
        if (!in_array($status, ['due', 'partial', 'paid', 'exempt'], true)) {
            throw new InvalidArgumentException('Choose a valid contribution status.');
        }
        $due = $this->money($payload['amount_due'] ?? $member['monthly_due'], false, 'amount due');
        if ($due <= 0) {
            throw new InvalidArgumentException('The amount due must be more than £0.');
        }
        $targetPaid = $status === 'paid'
            ? $due
            : ($status === 'partial' ? $this->money($payload['amount_paid'] ?? 0, false, 'amount paid') : 0.0);
        if ($status === 'partial' && ($targetPaid <= 0 || $targetPaid >= $due)) {
            throw new InvalidArgumentException('A part payment must be more than £0 and less than the amount due.');
        }
        $allocated = $this->allocatedForMemberPeriod($memberId, $period);
        if ($status !== 'exempt' && $targetPaid + 0.005 < $allocated) {
            throw new InvalidArgumentException('Posted ledger entries already allocate more than that amount. Edit or void those entries first.');
        }
        $baselinePaid = $status === 'exempt' ? 0 : max(0, round($targetPaid - $allocated, 2));
        $paidAt = $this->optionalDate($payload['paid_at'] ?? null);
        $note = $this->optionalText($payload['notes'] ?? null, 1000);
        $override = $status === 'exempt' ? 'exempt' : null;

        $this->db->beginTransaction();
        try {
            $before = $this->contributionPeriod($memberId, $period);
            $statement = $this->db->prepare(
                'INSERT INTO hub_brew_fund_contribution_periods
                    (member_id, period_start, amount_due, baseline_paid, status_override, paid_at, notes, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE amount_due = VALUES(amount_due), baseline_paid = VALUES(baseline_paid),
                     status_override = VALUES(status_override), paid_at = VALUES(paid_at), notes = VALUES(notes),
                     updated_by_user_id = VALUES(updated_by_user_id)'
            );
            $statement->execute([
                $memberId, $period, $due, $baselinePaid, $override, $paidAt, $note, (int) $actor['id'],
            ]);
            $after = $this->contributionPeriod($memberId, $period);
            $this->addAudit('contribution', (int) $after['id'], 'contribution_updated', [
                'member' => $member['display_name'], 'period' => $period, 'before' => $before, 'after' => $after,
            ], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $after;
    }

    public function saveCheck(array $payload, array $actor): array
    {
        $this->assertCanManage($actor);
        $occurredAt = $this->normaliseOccurredAt((string) ($payload['occurred_at'] ?? ''));
        $rawCounts = is_array($payload['counts'] ?? null) ? $payload['counts'] : [];
        $counts = [];
        $total = 0.0;
        foreach (self::DENOMINATIONS as $key => $value) {
            $quantity = filter_var($rawCounts[$key] ?? 0, FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity < 0 || $quantity > 9999) {
                throw new InvalidArgumentException('Every denomination count must be a whole number from 0 to 9,999.');
            }
            $counts[$key] = $quantity;
            $total += $quantity * $value;
        }
        $total = round($total, 2);
        $expected = $this->balanceAt($occurredAt);
        $variance = round($total - $expected, 2);
        $notes = $this->optionalText($payload['notes'] ?? null, 1000);

        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT INTO hub_brew_fund_checks
                    (occurred_at, checked_by_user_id, checked_by_name, denominations_json,
                     total_amount, expected_amount, variance, notes, created_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([
                $occurredAt,
                (int) $actor['id'],
                $this->actorName($actor),
                json_encode($counts, JSON_THROW_ON_ERROR),
                $total,
                $expected,
                $variance,
                $notes,
                (int) $actor['id'],
            ]);
            $checkId = (int) $this->db->lastInsertId();
            $this->addAudit('check', $checkId, 'tin_counted', [
                'total' => $total, 'expected' => $expected, 'variance' => $variance, 'counts' => $counts,
            ], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->check($checkId);
    }

    public function updateCheck(int $checkId, array $payload, array $actor): array
    {
        if (!$this->canEditCounts($actor)) {
            throw new InvalidArgumentException('Only an Administrator or the current Brew Fund manager can edit a tin count.');
        }
        $occurredAt = $this->normaliseOccurredAt((string) ($payload['occurred_at'] ?? ''));
        $rawCounts = is_array($payload['counts'] ?? null) ? $payload['counts'] : [];
        $counts = [];
        $total = 0.0;
        foreach (self::DENOMINATIONS as $key => $value) {
            $quantity = filter_var($rawCounts[$key] ?? 0, FILTER_VALIDATE_INT);
            if ($quantity === false || $quantity < 0 || $quantity > 9999) {
                throw new InvalidArgumentException('Every denomination count must be a whole number from 0 to 9,999.');
            }
            $counts[$key] = $quantity;
            $total += $quantity * $value;
        }
        $total = round($total, 2);
        $expected = $this->balanceAt($occurredAt, $checkId);
        $variance = round($total - $expected, 2);
        $notes = $this->optionalText($payload['notes'] ?? null, 1000);

        $this->db->beginTransaction();
        try {
            $before = $this->rawCheck($checkId);
            if ((string) $before['status'] !== 'active') {
                throw new InvalidArgumentException('A voided tin count cannot be edited.');
            }
            $wasVerified = !empty($before['verified_at']);
            $this->db->prepare(
                'UPDATE hub_brew_fund_checks
                 SET occurred_at = ?, denominations_json = ?, total_amount = ?, expected_amount = ?, variance = ?,
                     notes = ?, verified_by_user_id = NULL, verified_at = NULL, updated_by_user_id = ?, updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            )->execute([
                $occurredAt,
                json_encode($counts, JSON_THROW_ON_ERROR),
                $total,
                $expected,
                $variance,
                $notes,
                (int) $actor['id'],
                $checkId,
            ]);
            $after = $this->rawCheck($checkId);
            $this->addAudit('check', $checkId, 'tin_count_updated', [
                'before' => $before,
                'after' => $after,
                'verification_cleared' => $wasVerified,
            ], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->check($checkId);
    }

    public function voidCheck(int $checkId, string $reason, array $actor): void
    {
        $this->assertCanManage($actor);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Give a void reason between 3 and 500 characters.');
        }
        $this->db->beginTransaction();
        try {
            $check = $this->rawCheck($checkId);
            if ((string) $check['status'] !== 'active') {
                throw new InvalidArgumentException('That tin check is already void.');
            }
            $this->db->prepare(
                "UPDATE hub_brew_fund_checks
                 SET status = 'void', void_reason = ?, voided_by_user_id = ?, voided_at = UTC_TIMESTAMP()
                 WHERE id = ?"
            )->execute([$reason, (int) $actor['id'], $checkId]);
            $this->addAudit('check', $checkId, 'tin_check_voided', ['reason' => $reason, 'check' => $check], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
    }

    public function verifyCheck(int $checkId, array $actor): array
    {
        if ((string) ($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only an Administrator can verify a physical tin count.');
        }
        $this->db->beginTransaction();
        try {
            $check = $this->rawCheck($checkId);
            if ((string) $check['status'] !== 'active') {
                throw new InvalidArgumentException('A voided tin count cannot be verified.');
            }
            if (!empty($check['verified_at'])) {
                throw new InvalidArgumentException('That tin count has already been verified.');
            }
            $this->db->prepare(
                'UPDATE hub_brew_fund_checks
                 SET verified_by_user_id = ?, verified_at = UTC_TIMESTAMP()
                 WHERE id = ? AND verified_at IS NULL'
            )->execute([(int) $actor['id'], $checkId]);
            $this->addAudit('check', $checkId, 'tin_count_verified', [
                'total' => (float) $check['total_amount'],
                'expected' => $check['expected_amount'] === null ? null : (float) $check['expected_amount'],
                'variance' => $check['variance'] === null ? null : (float) $check['variance'],
            ], $actor);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }
        return $this->check($checkId);
    }

    private function manager(): ?array
    {
        $record = $this->db->query(
            "SELECT u.id, u.username, u.display_name, COALESCE(u.initials, '') AS initials,
                    COALESCE(u.avatar_colour, '') AS avatar_colour, u.position, u.active,
                    DATE_FORMAT(s.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS assigned_at
             FROM hub_brew_fund_settings s
             LEFT JOIN users u ON u.id = s.manager_user_id
             WHERE s.id = 1 LIMIT 1"
        )->fetch();
        if (!$record || $record['id'] === null) {
            return null;
        }
        $record['id'] = (int) $record['id'];
        $record['active'] = (bool) $record['active'];
        return $record;
    }

    private function members(): array
    {
        $records = $this->db->query(
            "SELECT m.id, m.user_id, m.display_name, m.monthly_due, m.start_period, m.end_period,
                    m.active, m.notes, m.source_key, COALESCE(u.username, '') AS username,
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS account_name,
                    COALESCE(u.initials, '') AS initials, COALESCE(u.avatar_colour, '') AS avatar_colour,
                    COALESCE(u.position, '') AS position
             FROM hub_brew_fund_members m
             LEFT JOIN users u ON u.id = m.user_id
             ORDER BY m.active DESC, m.display_name, m.id"
        )->fetchAll();
        foreach ($records as &$record) {
            $record['id'] = (int) $record['id'];
            $record['user_id'] = $record['user_id'] === null ? null : (int) $record['user_id'];
            $record['monthly_due'] = (float) $record['monthly_due'];
            $record['active'] = (bool) $record['active'];
        }
        unset($record);
        return $records;
    }

    private function member(int $memberId): array
    {
        $statement = $this->db->prepare(
            "SELECT m.id, m.user_id, m.display_name, m.monthly_due, m.start_period, m.end_period,
                    m.active, m.notes, m.source_key, COALESCE(u.username, '') AS username,
                    COALESCE(NULLIF(u.display_name, ''), u.username, '') AS account_name,
                    COALESCE(u.initials, '') AS initials, COALESCE(u.avatar_colour, '') AS avatar_colour,
                    COALESCE(u.position, '') AS position
             FROM hub_brew_fund_members m
             LEFT JOIN users u ON u.id = m.user_id
             WHERE m.id = ? LIMIT 1"
        );
        $statement->execute([$memberId]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That Brew Fund member could not be found.');
        }
        $record['id'] = (int) $record['id'];
        $record['user_id'] = $record['user_id'] === null ? null : (int) $record['user_id'];
        $record['monthly_due'] = (float) $record['monthly_due'];
        $record['active'] = (bool) $record['active'];
        return $record;
    }

    private function activeUsers(): array
    {
        $records = $this->db->query(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE active = 1
             ORDER BY FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name, username"
        )->fetchAll();
        foreach ($records as &$record) {
            $record['id'] = (int) $record['id'];
        }
        unset($record);
        return $records;
    }

    private function entries(int $limit, ?string $from = null, ?string $to = null): array
    {
        $limit = max(1, min(500, $limit));
        $where = $from !== null && $to !== null ? 'WHERE e.occurred_at >= ? AND e.occurred_at < ?' : '';
        $statement = $this->db->prepare(
            "SELECT e.id, e.scenario, e.member_id, e.person_name, e.description, e.vendor, e.category,
                    e.payment_method, e.receipt_reference, e.cash_delta, e.contribution_credit,
                    e.expense_amount, e.notes, e.allocation_complete, e.status, e.void_reason, e.source_key,
                    DATE_FORMAT(e.occurred_at, '%Y-%m-%dT%H:%i:%sZ') AS occurred_at,
                    DATE_FORMAT(e.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(e.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(editor.display_name, ''), editor.username, 'System') AS editor_name,
                    COALESCE(a.allocated, 0) AS allocated_amount
             FROM hub_brew_fund_entries e
             LEFT JOIN users editor ON editor.id = e.updated_by_user_id
             LEFT JOIN (
                 SELECT entry_id, SUM(amount) AS allocated
                 FROM hub_brew_fund_entry_allocations GROUP BY entry_id
             ) a ON a.entry_id = e.id
             $where
             ORDER BY e.occurred_at DESC, e.id DESC
             LIMIT $limit"
        );
        $statement->execute($where === '' ? [] : [$from, $to]);
        $records = $statement->fetchAll();
        $records = array_map([$this, 'normaliseEntryRecord'], $records);
        $items = $this->entryItems(array_column($records, 'id'));
        foreach ($records as &$record) {
            $record['items'] = $this->itemsOrLegacyFallback($record, $items[(int) $record['id']] ?? []);
        }
        unset($record);
        return $records;
    }

    private function entry(int $entryId): array
    {
        $statement = $this->db->prepare(
            "SELECT e.id, e.scenario, e.member_id, e.person_name, e.description, e.vendor, e.category,
                    e.payment_method, e.receipt_reference, e.cash_delta, e.contribution_credit,
                    e.expense_amount, e.notes, e.allocation_complete, e.status, e.void_reason, e.source_key,
                    DATE_FORMAT(e.occurred_at, '%Y-%m-%dT%H:%i:%sZ') AS occurred_at,
                    DATE_FORMAT(e.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(e.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    COALESCE(NULLIF(editor.display_name, ''), editor.username, 'System') AS editor_name,
                    COALESCE(a.allocated, 0) AS allocated_amount
             FROM hub_brew_fund_entries e
             LEFT JOIN users editor ON editor.id = e.updated_by_user_id
             LEFT JOIN (SELECT entry_id, SUM(amount) AS allocated FROM hub_brew_fund_entry_allocations GROUP BY entry_id) a
                    ON a.entry_id = e.id
             WHERE e.id = ? LIMIT 1"
        );
        $statement->execute([$entryId]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That Brew Fund entry could not be found.');
        }
        $record = $this->normaliseEntryRecord($record);
        $items = $this->entryItems([$entryId]);
        $record['items'] = $this->itemsOrLegacyFallback($record, $items[$entryId] ?? []);
        return $record;
    }

    private function rawEntry(int $entryId): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_brew_fund_entries WHERE id = ? LIMIT 1');
        $statement->execute([$entryId]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That Brew Fund entry could not be found.');
        }
        return $record;
    }

    private function normaliseEntryRecord(array $record): array
    {
        $record['id'] = (int) $record['id'];
        $record['member_id'] = $record['member_id'] === null ? null : (int) $record['member_id'];
        foreach (['cash_delta', 'contribution_credit', 'expense_amount', 'allocated_amount'] as $key) {
            $record[$key] = (float) ($record[$key] ?? 0);
        }
        $record['allocation_complete'] = (bool) $record['allocation_complete'];
        return $record;
    }

    private function entryItems(array $entryIds): array
    {
        $entryIds = array_values(array_unique(array_filter(array_map('intval', $entryIds))));
        if ($entryIds === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($entryIds), '?'));
        $statement = $this->db->prepare(
            "SELECT id, entry_id, item_name, quantity, unit_amount, line_total, sort_order
             FROM hub_brew_fund_entry_items
             WHERE entry_id IN ($placeholders)
             ORDER BY entry_id, sort_order, id"
        );
        $statement->execute($entryIds);
        $grouped = [];
        foreach ($statement->fetchAll() as $item) {
            $item['id'] = (int) $item['id'];
            $item['entry_id'] = (int) $item['entry_id'];
            $item['quantity'] = (float) $item['quantity'];
            $item['unit_amount'] = (float) $item['unit_amount'];
            $item['line_total'] = (float) $item['line_total'];
            $item['sort_order'] = (int) $item['sort_order'];
            $item['legacy_fallback'] = false;
            $grouped[$item['entry_id']][] = $item;
        }
        return $grouped;
    }

    private function itemsOrLegacyFallback(array $entry, array $items): array
    {
        if ($items !== [] || abs((float) ($entry['expense_amount'] ?? 0)) < 0.005) {
            return $items;
        }
        return [[
            'id' => null,
            'entry_id' => (int) $entry['id'],
            'item_name' => (string) $entry['description'],
            'quantity' => 1.0,
            'unit_amount' => abs((float) $entry['expense_amount']),
            'line_total' => abs((float) $entry['expense_amount']),
            'sort_order' => 100,
            'legacy_fallback' => true,
        ]];
    }

    private function checks(int $limit, ?string $from = null, ?string $to = null): array
    {
        $limit = max(1, min(100, $limit));
        $where = $from !== null && $to !== null ? 'WHERE c.occurred_at >= ? AND c.occurred_at < ?' : '';
        $statement = $this->db->prepare(
            "SELECT c.id, c.checked_by_user_id, c.checked_by_name, c.denominations_json,
                    c.total_amount, c.expected_amount, c.variance, c.notes, c.status, c.void_reason, c.source_key,
                    c.verified_by_user_id, COALESCE(NULLIF(verifier.display_name, ''), verifier.username) AS verified_by_name,
                    DATE_FORMAT(c.verified_at, '%Y-%m-%dT%H:%i:%sZ') AS verified_at,
                    DATE_FORMAT(c.occurred_at, '%Y-%m-%dT%H:%i:%sZ') AS occurred_at,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
             FROM hub_brew_fund_checks c
             LEFT JOIN users verifier ON verifier.id = c.verified_by_user_id
             $where
             ORDER BY c.occurred_at DESC, c.id DESC
             LIMIT $limit"
        );
        $statement->execute($where === '' ? [] : [$from, $to]);
        $records = $statement->fetchAll();
        return array_map([$this, 'normaliseCheck'], $records);
    }

    private function check(int $checkId): array
    {
        $statement = $this->db->prepare(
            "SELECT c.id, c.checked_by_user_id, c.checked_by_name, c.denominations_json,
                    c.total_amount, c.expected_amount, c.variance, c.notes, c.status, c.void_reason, c.source_key,
                    c.verified_by_user_id, COALESCE(NULLIF(verifier.display_name, ''), verifier.username) AS verified_by_name,
                    DATE_FORMAT(c.verified_at, '%Y-%m-%dT%H:%i:%sZ') AS verified_at,
                    DATE_FORMAT(c.occurred_at, '%Y-%m-%dT%H:%i:%sZ') AS occurred_at,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
             FROM hub_brew_fund_checks c
             LEFT JOIN users verifier ON verifier.id = c.verified_by_user_id
             WHERE c.id = ? LIMIT 1"
        );
        $statement->execute([$checkId]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That tin check could not be found.');
        }
        return $this->normaliseCheck($record);
    }

    private function rawCheck(int $checkId): array
    {
        $statement = $this->db->prepare('SELECT * FROM hub_brew_fund_checks WHERE id = ? LIMIT 1');
        $statement->execute([$checkId]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('That tin check could not be found.');
        }
        return $record;
    }

    private function normaliseCheck(array $record): array
    {
        $record['id'] = (int) $record['id'];
        $record['checked_by_user_id'] = $record['checked_by_user_id'] === null ? null : (int) $record['checked_by_user_id'];
        $record['verified_by_user_id'] = $record['verified_by_user_id'] === null ? null : (int) $record['verified_by_user_id'];
        $record['verified'] = !empty($record['verified_at']);
        foreach (['total_amount', 'expected_amount', 'variance'] as $key) {
            $record[$key] = $record[$key] === null ? null : (float) $record[$key];
        }
        $decoded = json_decode((string) $record['denominations_json'], true);
        $record['counts'] = is_array($decoded) ? $decoded : [];
        unset($record['denominations_json']);
        return $record;
    }

    private function contributionTracker(array $members, array $periods, DateTimeImmutable $now): array
    {
        $first = (string) $periods[0]['date'];
        $last = (new DateTimeImmutable((string) $periods[count($periods) - 1]['date']))
            ->add(new DateInterval('P1M'))->format('Y-m-d');
        $statement = $this->db->prepare(
            "SELECT p.id, p.member_id, p.period_start, p.amount_due, p.baseline_paid,
                    p.status_override, p.paid_at, p.notes, p.source_key, COALESCE(a.allocated, 0) AS allocated
             FROM hub_brew_fund_contribution_periods p
             LEFT JOIN (
                 SELECT ea.contribution_period_id, SUM(ea.amount) AS allocated
                 FROM hub_brew_fund_entry_allocations ea
                 JOIN hub_brew_fund_entries e ON e.id = ea.entry_id AND e.status = 'active'
                 GROUP BY ea.contribution_period_id
             ) a ON a.contribution_period_id = p.id
             WHERE p.period_start >= ? AND p.period_start < ?"
        );
        $statement->execute([$first, $last]);
        $records = [];
        foreach ($statement->fetchAll() as $record) {
            $records[(int) $record['member_id']][(string) $record['period_start']] = $record;
        }

        $currentPeriod = $now->format('Y-m-01');
        $rows = [];
        foreach ($members as $member) {
            $cells = [];
            foreach ($periods as $period) {
                $periodDate = (string) $period['date'];
                $record = $records[$member['id']][$periodDate] ?? null;
                $inRange = ($member['start_period'] === null || $periodDate >= $member['start_period'])
                    && ($member['end_period'] === null || $periodDate <= $member['end_period']);
                $applicable = $record !== null || ($member['active'] && $inRange);
                $due = $record === null ? (float) $member['monthly_due'] : (float) $record['amount_due'];
                $baseline = $record === null ? 0.0 : (float) $record['baseline_paid'];
                $allocated = $record === null ? 0.0 : (float) $record['allocated'];
                $paid = round($baseline + $allocated, 2);
                $override = (string) ($record['status_override'] ?? '');
                if (!$applicable) {
                    $status = 'not_applicable';
                } elseif ($override === 'exempt') {
                    $status = 'exempt';
                } elseif ($paid >= $due - 0.005) {
                    $status = 'paid';
                } elseif ($paid > 0) {
                    $status = 'partial';
                } elseif ($periodDate < $currentPeriod) {
                    $status = 'overdue';
                } else {
                    $status = 'due';
                }
                $cells[] = [
                    'period' => substr($periodDate, 0, 7),
                    'period_start' => $periodDate,
                    'status' => $status,
                    'amount_due' => $due,
                    'amount_paid' => $paid,
                    'remaining' => max(0, round($due - $paid, 2)),
                    'paid_at' => $record['paid_at'] ?? null,
                    'notes' => $record['notes'] ?? null,
                    'source_key' => $record['source_key'] ?? null,
                ];
            }
            $rows[] = ['member' => $member, 'cells' => $cells];
        }
        return $rows;
    }

    private function contributionPeriod(int $memberId, string $period): ?array
    {
        $statement = $this->db->prepare(
            'SELECT id, member_id, period_start, amount_due, baseline_paid, status_override, paid_at, notes, source_key
             FROM hub_brew_fund_contribution_periods WHERE member_id = ? AND period_start = ? LIMIT 1'
        );
        $statement->execute([$memberId, $period]);
        $record = $statement->fetch();
        if (!$record) {
            return null;
        }
        $record['id'] = (int) $record['id'];
        $record['member_id'] = (int) $record['member_id'];
        $record['amount_due'] = (float) $record['amount_due'];
        $record['baseline_paid'] = (float) $record['baseline_paid'];
        return $record;
    }

    private function allocatedForMemberPeriod(int $memberId, string $period): float
    {
        $statement = $this->db->prepare(
            "SELECT COALESCE(SUM(a.amount), 0)
             FROM hub_brew_fund_entry_allocations a
             JOIN hub_brew_fund_entries e ON e.id = a.entry_id AND e.status = 'active'
             JOIN hub_brew_fund_contribution_periods p ON p.id = a.contribution_period_id
             WHERE p.member_id = ? AND p.period_start = ?"
        );
        $statement->execute([$memberId, $period]);
        return round((float) $statement->fetchColumn(), 2);
    }

    private function allocateContribution(int $entryId, int $memberId, float $amount, ?string $rawStartPeriod): float
    {
        $member = $this->member($memberId);
        $current = new DateTimeImmutable('first day of this month', new DateTimeZone($this->timezone));
        $start = $rawStartPeriod === null
            ? ($member['start_period'] === null ? $current : new DateTimeImmutable($member['start_period']))
            : new DateTimeImmutable($rawStartPeriod);
        $start = $start->modify('first day of this month');
        if ($member['start_period'] !== null && $start->format('Y-m-d') < $member['start_period']) {
            $start = new DateTimeImmutable($member['start_period']);
        }
        $remaining = round($amount, 2);
        $allocatedTotal = 0.0;
        for ($index = 0; $index < 60 && $remaining > 0.004; $index++) {
            $period = $start->add(new DateInterval('P' . $index . 'M'))->format('Y-m-01');
            if ($member['end_period'] !== null && $period > $member['end_period']) {
                break;
            }
            $this->db->prepare(
                'INSERT IGNORE INTO hub_brew_fund_contribution_periods
                    (member_id, period_start, amount_due, baseline_paid)
                 VALUES (?, ?, ?, 0)'
            )->execute([$memberId, $period, $member['monthly_due']]);
            $statement = $this->db->prepare(
                "SELECT p.id, p.amount_due, p.baseline_paid, p.status_override,
                        COALESCE(SUM(CASE WHEN e.status = 'active' THEN a.amount ELSE 0 END), 0) AS allocated
                 FROM hub_brew_fund_contribution_periods p
                 LEFT JOIN hub_brew_fund_entry_allocations a ON a.contribution_period_id = p.id
                 LEFT JOIN hub_brew_fund_entries e ON e.id = a.entry_id
                 WHERE p.member_id = ? AND p.period_start = ?
                 GROUP BY p.id, p.amount_due, p.baseline_paid, p.status_override"
            );
            $statement->execute([$memberId, $period]);
            $row = $statement->fetch();
            if (!$row || (string) ($row['status_override'] ?? '') === 'exempt') {
                continue;
            }
            $outstanding = max(0, round((float) $row['amount_due'] - (float) $row['baseline_paid'] - (float) $row['allocated'], 2));
            if ($outstanding <= 0.004) {
                continue;
            }
            $allocation = min($remaining, $outstanding);
            $this->db->prepare(
                'INSERT INTO hub_brew_fund_entry_allocations (entry_id, contribution_period_id, amount)
                 VALUES (?, ?, ?)'
            )->execute([$entryId, (int) $row['id'], $allocation]);
            $remaining = round($remaining - $allocation, 2);
            $allocatedTotal = round($allocatedTotal + $allocation, 2);
        }
        return $allocatedTotal;
    }

    private function balanceAt(string $cutoff, ?int $excludeCheckId = null): float
    {
        $exclude = $excludeCheckId === null ? '' : ' AND id <> ?';
        $check = $this->db->prepare(
            "SELECT total_amount, occurred_at
             FROM hub_brew_fund_checks
             WHERE status = 'active' AND occurred_at <= ?$exclude
             ORDER BY occurred_at DESC, id DESC LIMIT 1"
        );
        $parameters = [$cutoff];
        if ($excludeCheckId !== null) {
            $parameters[] = $excludeCheckId;
        }
        $check->execute($parameters);
        $anchor = $check->fetch();
        if ($anchor) {
            $statement = $this->db->prepare(
                "SELECT COALESCE(SUM(cash_delta), 0)
                 FROM hub_brew_fund_entries
                 WHERE status = 'active' AND occurred_at > ? AND occurred_at <= ?"
            );
            $statement->execute([$anchor['occurred_at'], $cutoff]);
            return round((float) $anchor['total_amount'] + (float) $statement->fetchColumn(), 2);
        }
        $statement = $this->db->prepare(
            "SELECT COALESCE(SUM(cash_delta), 0)
             FROM hub_brew_fund_entries WHERE status = 'active' AND occurred_at <= ?"
        );
        $statement->execute([$cutoff]);
        return round((float) $statement->fetchColumn(), 2);
    }

    private function entryTotals(string $from, string $to): array
    {
        $statement = $this->db->prepare(
            "SELECT COALESCE(SUM(cash_delta), 0) AS cash_delta,
                    COALESCE(SUM(contribution_credit), 0) AS contribution_credit,
                    COALESCE(SUM(expense_amount), 0) AS expense_amount
             FROM hub_brew_fund_entries
             WHERE status = 'active' AND occurred_at >= ? AND occurred_at < ?"
        );
        $statement->execute([$from, $to]);
        $record = $statement->fetch() ?: [];
        return [
            'cash_delta' => round((float) ($record['cash_delta'] ?? 0), 2),
            'contribution_credit' => round((float) ($record['contribution_credit'] ?? 0), 2),
            'expense_amount' => round((float) ($record['expense_amount'] ?? 0), 2),
        ];
    }

    private function audit(int $limit): array
    {
        $limit = max(1, min(100, $limit));
        $records = $this->db->query(
            "SELECT a.id, a.target_type, a.target_id, a.action, a.details_json,
                    a.actor_username, DATE_FORMAT(a.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    COALESCE(NULLIF(u.display_name, ''), u.username, a.actor_username) AS actor_name
             FROM hub_brew_fund_audit a
             LEFT JOIN users u ON u.id = a.actor_user_id
             ORDER BY a.created_at DESC, a.id DESC LIMIT $limit"
        )->fetchAll();
        foreach ($records as &$record) {
            $record['id'] = (int) $record['id'];
            $record['target_id'] = $record['target_id'] === null ? null : (int) $record['target_id'];
            $decoded = json_decode((string) ($record['details_json'] ?? ''), true);
            $record['details'] = is_array($decoded) ? $decoded : [];
            unset($record['details_json']);
        }
        unset($record);
        return $records;
    }

    private function normaliseEntry(array $payload): array
    {
        $scenario = strtolower(trim((string) ($payload['scenario'] ?? '')));
        if (!in_array($scenario, self::SCENARIOS, true)) {
            throw new InvalidArgumentException('Choose a valid Brew Fund entry type.');
        }
        $memberId = filter_var($payload['member_id'] ?? null, FILTER_VALIDATE_INT) ?: null;
        $member = $memberId === null ? null : $this->member($memberId);
        $personName = $member === null
            ? $this->optionalText($payload['person_name'] ?? null, 120)
            : (string) $member['display_name'];
        $items = $this->normaliseEntryItems($payload['items'] ?? []);
        $itemTotal = round(array_sum(array_column($items, 'line_total')), 2);
        $amount = 0.0;
        $cashDelta = 0.0;
        $contributionCredit = 0.0;
        $expenseAmount = 0.0;
        if ($scenario === 'mixed_contribution') {
            $purchase = $itemTotal > 0
                ? $itemTotal
                : $this->money($payload['purchase_amount'] ?? 0, false, 'receipt purchase amount');
            $cash = $this->money($payload['cash_amount'] ?? 0, true, 'cash amount');
            if ($cash < -$purchase) {
                throw new InvalidArgumentException('Cash taken from the tin cannot exceed the receipt total.');
            }
            if ($purchase <= 0 && $cash <= 0) {
                throw new InvalidArgumentException('Enter a receipt purchase amount, a cash amount, or both.');
            }
            $cashDelta = $cash;
            $contributionCredit = round($purchase + $cash, 2);
            $expenseAmount = $purchase;
        } elseif ($scenario === 'adjustment') {
            $cashDelta = $this->money($payload['cash_delta'] ?? 0, true, 'cash adjustment');
            $contributionCredit = $this->money($payload['contribution_credit'] ?? 0, true, 'contribution adjustment');
            $expenseAmount = $this->money($payload['expense_amount'] ?? 0, true, 'expense adjustment');
            if (abs($cashDelta) < 0.005 && abs($contributionCredit) < 0.005 && abs($expenseAmount) < 0.005) {
                throw new InvalidArgumentException('A correction must change cash, contribution credit or spending.');
            }
        } else {
            $amount = $itemTotal > 0 && in_array($scenario, ['personal_purchase', 'tin_purchase', 'reimbursement', 'refund'], true)
                ? $itemTotal
                : $this->money($payload['amount'] ?? 0, false, 'amount');
            if ($amount <= 0) {
                throw new InvalidArgumentException('Enter an amount greater than £0.');
            }
            if ($scenario === 'cash_contribution') {
                $cashDelta = $amount;
                $contributionCredit = $amount;
            } elseif ($scenario === 'personal_purchase') {
                $contributionCredit = $amount;
                $expenseAmount = $amount;
            } elseif (in_array($scenario, ['tin_purchase', 'reimbursement'], true)) {
                $cashDelta = -$amount;
                $expenseAmount = $amount;
            } elseif ($scenario === 'refund') {
                $cashDelta = $amount;
                $expenseAmount = -$amount;
            }
        }
        if ($contributionCredit > 0 && $memberId === null) {
            throw new InvalidArgumentException('Choose the member receiving contribution credit.');
        }
        $description = trim((string) ($payload['description'] ?? ''));
        if ($description === '') {
            $description = match ($scenario) {
                'cash_contribution' => 'Cash contribution',
                'personal_purchase' => 'Shop purchase contributed by receipt',
                'tin_purchase' => 'Purchase paid from the tin',
                'mixed_contribution' => $cashDelta < 0 ? 'Purchase with cash from the tin' : 'Receipt purchase plus cash contribution',
                'reimbursement' => 'Reimbursement from the tin',
                'refund' => 'Refund returned to the tin',
                default => 'Brew Fund correction',
            };
        }
        if (mb_strlen($description) > 500) {
            throw new InvalidArgumentException('Keep the description under 500 characters.');
        }
        $allocationStart = $this->optionalPeriodDate($payload['allocation_start_period'] ?? null);
        return [
            'occurred_at' => $this->normaliseOccurredAt((string) ($payload['occurred_at'] ?? '')),
            'scenario' => $scenario,
            'member_id' => $memberId,
            'person_name' => $personName,
            'description' => $description,
            'vendor' => $this->optionalText($payload['vendor'] ?? null, 160),
            'category' => $this->optionalText($payload['category'] ?? null, 80),
            'payment_method' => $this->optionalText($payload['payment_method'] ?? null, 60),
            'receipt_reference' => $this->normaliseReceiptReference($payload['receipt_reference'] ?? null),
            'cash_delta' => round($cashDelta, 2),
            'contribution_credit' => round($contributionCredit, 2),
            'expense_amount' => round($expenseAmount, 2),
            'notes' => $this->optionalText($payload['notes'] ?? null, 2000),
            'allocate' => filter_var($payload['allocate'] ?? true, FILTER_VALIDATE_BOOL),
            'allocation_start_period' => $allocationStart,
            'items' => $items,
        ];
    }

    private function normaliseReceiptReference(mixed $raw): ?string
    {
        $reference = trim(preg_replace('/^#\s*/u', '', trim((string) ($raw ?? ''))) ?? '');
        if (mb_strlen($reference) > 80) throw new InvalidArgumentException('Keep the receipt number to 80 characters or fewer.');
        return $reference === '' ? null : $reference;
    }

    private function receiptKey(?string $reference): ?string
    {
        $reference = $this->normaliseReceiptReference($reference);
        if ($reference === null) return null;
        return preg_match('/^[0-9]+$/D', $reference)
            ? 'n:' . (ltrim($reference, '0') ?: '0') : 't:' . mb_strtolower($reference);
    }

    private function receiptIsAvailable(string $reference, ?array $before = null): bool
    {
        $key = $this->receiptKey($reference);
        if ($key === $this->receiptKey($before['receipt_reference'] ?? null)) return true;
        $statement = $this->db->prepare('SELECT entry_id FROM hub_brew_fund_receipts WHERE receipt_key = ? LIMIT 1');
        $statement->execute([$key]);
        return $statement->fetchColumn() === false;
    }

    private function nextReceiptReference(): ?string
    {
        $largest = $this->db->query(
            "SELECT SUBSTRING(receipt_key, 3) FROM hub_brew_fund_receipts WHERE receipt_key LIKE 'n:%'
             ORDER BY CHAR_LENGTH(receipt_key) DESC, receipt_key DESC LIMIT 1"
        )->fetchColumn();
        // String arithmetic avoids precision loss for long manually entered
        // numbers. Never recycle a number after voiding or correcting a receipt.
        $digits = str_split($largest === false ? '0' : (string) $largest);
        for ($index = count($digits) - 1; $index >= 0; $index--) {
            if ($digits[$index] !== '9') {
                $digits[$index] = (string) ((int) $digits[$index] + 1);
                break;
            }
            $digits[$index] = '0';
        }
        if ($index < 0) array_unshift($digits, '1');
        $next = implode('', $digits);
        if (strlen($next) > 80) return null;
        return str_pad($next, 3, '0', STR_PAD_LEFT);
    }

    private function normaliseEntryItems(mixed $rawItems): array
    {
        if (!is_array($rawItems)) {
            throw new InvalidArgumentException('The item lines were not valid.');
        }
        if (count($rawItems) > 50) {
            throw new InvalidArgumentException('Keep each ledger entry to 50 item lines or fewer.');
        }
        $items = [];
        foreach ($rawItems as $index => $rawItem) {
            if (!is_array($rawItem)) {
                continue;
            }
            $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($rawItem['item_name'] ?? '')));
            $quantityRaw = $rawItem['quantity'] ?? 1;
            $unitRaw = $rawItem['unit_amount'] ?? 0;
            $hasValues = $name !== '' || (float) $unitRaw > 0;
            if (!$hasValues) {
                continue;
            }
            if ($name === '' || mb_strlen($name) > 255) {
                throw new InvalidArgumentException('Give every item line a name of up to 255 characters.');
            }
            $quantity = $this->money($quantityRaw, false, 'item quantity');
            $unitAmount = $this->money($unitRaw, false, 'item price');
            if ($quantity <= 0 || $quantity > 9999) {
                throw new InvalidArgumentException('Each item quantity must be between 0.01 and 9,999.');
            }
            if ($unitAmount < 0 || $unitAmount > 100000) {
                throw new InvalidArgumentException('Each item price must be between £0 and £100,000.');
            }
            $lineTotal = round($quantity * $unitAmount, 2);
            if ($lineTotal <= 0) {
                throw new InvalidArgumentException('Each item line must total more than £0.');
            }
            $items[] = [
                'item_name' => $name,
                'quantity' => $quantity,
                'unit_amount' => $unitAmount,
                'line_total' => $lineTotal,
                'sort_order' => ($index + 1) * 100,
            ];
        }
        return $items;
    }

    private function replaceEntryItems(int $entryId, array $items): void
    {
        $this->db->prepare('DELETE FROM hub_brew_fund_entry_items WHERE entry_id = ?')->execute([$entryId]);
        if ($items === []) {
            return;
        }
        $insert = $this->db->prepare(
            'INSERT INTO hub_brew_fund_entry_items
                (entry_id, item_name, quantity, unit_amount, line_total, sort_order)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        foreach ($items as $item) {
            $insert->execute([
                $entryId,
                $item['item_name'],
                $item['quantity'],
                $item['unit_amount'],
                $item['line_total'],
                $item['sort_order'],
            ]);
        }
    }

    private function activeUser(int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position, active
             FROM users WHERE id = ? AND active = 1 LIMIT 1"
        );
        $statement->execute([$userId]);
        $record = $statement->fetch();
        if (!$record) {
            throw new InvalidArgumentException('Choose an active ERC Tools account.');
        }
        $record['id'] = (int) $record['id'];
        $record['active'] = (bool) $record['active'];
        return $record;
    }

    private function addAudit(string $targetType, ?int $targetId, string $action, array $details, array $actor): void
    {
        $statement = $this->db->prepare(
            'INSERT INTO hub_brew_fund_audit
                (target_type, target_id, action, details_json, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $statement->execute([
            mb_substr($targetType, 0, 32),
            $targetId,
            mb_substr($action, 0, 40),
            json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            (int) ($actor['id'] ?? 0) ?: null,
            mb_substr((string) ($actor['username'] ?? 'system'), 0, 128),
        ]);
    }

    private function assertCanManage(array $actor): void
    {
        if (!$this->canManage($actor)) {
            throw new InvalidArgumentException('Only the currently assigned Brew Fund manager can change these records.');
        }
    }

    private function assertCanAssign(array $actor): void
    {
        if (!$this->canAssignManager($actor)) {
            throw new InvalidArgumentException('You do not have permission to assign the Brew Fund manager.');
        }
    }

    private function normaliseOccurredAt(string $raw): string
    {
        $raw = trim($raw);
        try {
            $date = $raw === ''
                ? new DateTimeImmutable('now', new DateTimeZone($this->timezone))
                : new DateTimeImmutable($raw, new DateTimeZone($this->timezone));
        } catch (Throwable) {
            throw new InvalidArgumentException('Choose a valid date and time.');
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private function normalisePeriod(string $raw): DateTimeImmutable
    {
        $raw = trim($raw);
        if (!preg_match('/^(\d{4})-(\d{2})(?:-01)?$/', $raw, $matches)) {
            throw new InvalidArgumentException('Choose a valid contribution month.');
        }
        $month = (int) $matches[2];
        if ($month < 1 || $month > 12) {
            throw new InvalidArgumentException('Choose a valid contribution month.');
        }
        return new DateTimeImmutable($matches[1] . '-' . $matches[2] . '-01', new DateTimeZone($this->timezone));
    }

    private function optionalPeriodDate(mixed $raw): ?string
    {
        $raw = trim((string) ($raw ?? ''));
        return $raw === '' ? null : $this->normalisePeriod($raw)->format('Y-m-01');
    }

    private function optionalDate(mixed $raw): ?string
    {
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw, new DateTimeZone($this->timezone));
        if (!$date || $date->format('Y-m-d') !== $raw) {
            throw new InvalidArgumentException('Choose a valid paid date.');
        }
        return $raw;
    }

    private function money(mixed $raw, bool $allowNegative, string $label): float
    {
        if (!is_numeric($raw)) {
            throw new InvalidArgumentException('Enter a valid ' . $label . '.');
        }
        $value = round((float) $raw, 2);
        if ((!$allowNegative && $value < 0) || abs($value) > 100000) {
            throw new InvalidArgumentException('The ' . $label . ' is outside the supported range.');
        }
        return $value;
    }

    private function optionalText(mixed $raw, int $limit): ?string
    {
        $value = trim((string) ($raw ?? ''));
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('One of the text fields is too long.');
        }
        return $value;
    }

    private function accountName(array $user): string
    {
        return trim((string) (($user['display_name'] ?? '') ?: ($user['username'] ?? 'Account')));
    }

    private function actorName(array $actor): string
    {
        return trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'ERC Hub user')));
    }
}
