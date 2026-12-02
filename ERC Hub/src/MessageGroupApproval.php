<?php
declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use Throwable;

/** Shared with MessageRepository so approvals use the same group creation rules. */
trait MessageGroupApproval
{
    private function groupActor(int $userId): array
    {
        $actor = $this->activeUser($userId);
        if ($actor['position'] === 'Observer') {
            $access = new ObserverAccess($this->db);
            $actor['observer_modules'] = $access->modulesForUser($userId);
            $actor['observer_message_actions'] = $access->messageActionsForUser($userId);
        }
        return $actor;
    }

    public function groupRequests(int $userId): array
    {
        $administrator = $this->activeUser($userId)['position'] === 'Administrator';
        $read = $this->db->prepare("SELECT r.id, r.group_name, r.requested_by_user_id, r.recipient_user_ids,
            COALESCE(NULLIF(u.display_name, ''), u.username) AS requester_name,
            DATE_FORMAT(r.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at
            FROM hub_message_group_requests r JOIN users u ON u.id = r.requested_by_user_id
            WHERE r.status = 'pending'" . ($administrator ? '' : ' AND r.requested_by_user_id = ?') . ' ORDER BY r.id');
        $read->execute($administrator ? [] : [$userId]);
        $requests = $read->fetchAll();
        $ids = [];
        foreach ($requests as &$request) {
            $request['id'] = (int) $request['id'];
            $request['requested_by_user_id'] = (int) $request['requested_by_user_id'];
            $request['recipient_user_ids'] = json_decode($request['recipient_user_ids'], true, 64, JSON_THROW_ON_ERROR);
            $ids = array_merge($ids, $request['recipient_user_ids']);
        }
        unset($request);
        $names = [];
        if ($ids !== []) {
            $ids = array_values(array_unique($ids));
            $users = $this->db->prepare("SELECT id, COALESCE(NULLIF(display_name, ''), username) AS name FROM users WHERE id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')');
            $users->execute($ids);
            foreach ($users->fetchAll() as $user) $names[(int) $user['id']] = $user['name'];
        }
        foreach ($requests as &$request) $request['recipient_names'] = array_map(static fn ($id) => $names[$id] ?? 'Former Account', $request['recipient_user_ids']);
        unset($request);
        return $requests;
    }

    private function requestGroup(int $senderId, array $recipientIds, string $name): array
    {
        if (!$this->groupsOnApproval) throw new InvalidArgumentException('Only Administrators can create groups. Groups on Approval is switched off.');
        $this->db->beginTransaction();
        try {
            $this->lockUsers([$senderId, ...$recipientIds]);
            $this->assertCanStart($this->groupActor($senderId));
            $this->assertGroupRecipients($senderId, $recipientIds);
            $pending = $this->db->prepare("SELECT group_name FROM hub_message_group_requests WHERE requested_by_user_id = ? AND status = 'pending' FOR UPDATE");
            $pending->execute([$senderId]);
            $existing = $pending->fetchAll(PDO::FETCH_COLUMN);
            if (count($existing) >= 5) throw new InvalidArgumentException('You already have five groups awaiting approval. Please wait for an Administrator to review them.');
            foreach ($existing as $previous) if (mb_strtolower($previous) === mb_strtolower($name)) throw new InvalidArgumentException('You already have a group with this name awaiting approval.');
            $this->db->prepare('INSERT INTO hub_message_group_requests (requested_by_user_id, group_name, recipient_user_ids) VALUES (?, ?, ?)')
                ->execute([$senderId, $name, json_encode($recipientIds, JSON_THROW_ON_ERROR)]);
            $id = (int) $this->db->lastInsertId();
            $administrators = array_map('intval', $this->db->query("SELECT id FROM users WHERE active = 1 AND position = 'Administrator'")->fetchAll(PDO::FETCH_COLUMN));
            foreach ($administrators as $administrator) $this->notifications->create($administrator, 'private_message_group_request', 'Group Approval Requested',
                $this->groupMemberName($senderId) . ' requested the group “' . $name . '”.', '/messages?group-requests=1', $senderId);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return ['approval_pending' => true, 'group_request_id' => $id, 'recipient_user_ids' => [$senderId, ...$administrators]];
    }

    public function reviewGroupRequest(int $requestId, string $decision, array $actor): array
    {
        $reviewerId = (int) ($actor['id'] ?? 0);
        if ($this->activeUser($reviewerId)['position'] !== 'Administrator') throw new InvalidArgumentException('Only Administrators can review group requests.');
        if (!in_array($decision, ['approve', 'reject'], true)) throw new InvalidArgumentException('Choose Approve or Reject.');
        $this->db->beginTransaction();
        try {
            $read = $this->db->prepare('SELECT * FROM hub_message_group_requests WHERE id = ? FOR UPDATE');
            $read->execute([$requestId]);
            $request = $read->fetch();
            if (!$request || $request['status'] !== 'pending') throw new InvalidArgumentException('This group request is no longer awaiting approval.');
            $requesterId = (int) $request['requested_by_user_id'];
            $recipientIds = $this->recipientIds(json_decode($request['recipient_user_ids'], true, 64, JSON_THROW_ON_ERROR), $requesterId);
            $conversationId = null;
            if ($decision === 'approve') {
                $requester = $this->groupActor($requesterId);
                $this->assertCanStart($requester);
                $paths = [];
                $conversationId = $this->createGroupRecord($requesterId, $recipientIds, $request['group_name'], '', [], $requester, $paths);
                $this->insertGroupEvent($conversationId, $reviewerId, 'group_approved', $this->groupMemberName($reviewerId) . ' approved the creation of this group.');
            }
            $this->db->prepare('UPDATE hub_message_group_requests SET status = ?, reviewed_by_user_id = ?, reviewed_at = UTC_TIMESTAMP(), conversation_id = ? WHERE id = ?')
                ->execute([$decision === 'approve' ? 'approved' : 'rejected', $reviewerId, $conversationId, $requestId]);
            $this->notifications->create($requesterId, 'private_message_group_review', $decision === 'approve' ? 'Group Approved' : 'Group Request Declined',
                'Your request for “' . $request['group_name'] . '” was ' . ($decision === 'approve' ? 'approved. You can now message the group.' : 'declined by an Administrator.'),
                $conversationId ? '/messages?conversation=' . $conversationId : '/messages?group-requests=1', $reviewerId);
            $administrators = array_map('intval', $this->db->query("SELECT id FROM users WHERE active = 1 AND position = 'Administrator'")->fetchAll(PDO::FETCH_COLUMN));
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return ['conversation_id' => $conversationId, 'recipient_user_ids' => array_values(array_unique([$requesterId, ...$recipientIds, ...$administrators]))];
    }
}
