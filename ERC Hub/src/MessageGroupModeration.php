<?php
declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use PDO;
use Throwable;

/** Administrator metadata access never grants conversation or attachment access. */
trait MessageGroupModeration
{
    private function assertGroupAdministrator(array $actor): int
    {
        $id = (int) ($actor['id'] ?? 0);
        if ($this->activeUser($id)['position'] !== 'Administrator') throw new InvalidArgumentException('Only Administrators can moderate groups.');
        return $id;
    }

    private function groupAdministratorIds(): array
    {
        return array_map('intval', $this->db->query("SELECT id FROM users WHERE active = 1 AND position = 'Administrator'")->fetchAll(PDO::FETCH_COLUMN));
    }

    public function groupsForAdmin(array $actor): array
    {
        $this->assertGroupAdministrator($actor);
        $accounts = $this->db->query("SELECT id, username, COALESCE(NULLIF(display_name, ''), username) AS display_name,
            initials, avatar_colour, position, active FROM users ORDER BY display_name, id")->fetchAll();
        $grants = [];
        foreach ($this->db->query("SELECT user_id, module_key FROM hub_observer_module_access WHERE module_key IN ('messages','messages:start','messages:send')")->fetchAll() as $grant) {
            $grants[(int) $grant['user_id']][] = $grant['module_key'];
        }
        foreach ($accounts as &$account) {
            $account['id'] = (int) $account['id'];
            $account['active'] = (bool) $account['active'];
            $access = $grants[$account['id']] ?? [];
            $account['can_receive'] = $account['active'] && ($account['position'] !== 'Observer' || in_array('messages', $access, true));
            $account['can_own'] = $account['can_receive'] && ($account['position'] !== 'Observer'
                || (in_array('messages:start', $access, true) && in_array('messages:send', $access, true)));
        }
        unset($account);
        return ['groups' => $this->groupManagementRecords(), 'accounts' => $accounts];
    }

    private function groupManagementRecords(?int $groupId = null): array
    {
        $read = $this->db->prepare("SELECT c.id, c.group_name, c.created_by_user_id, c.closed_at,
            DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
            DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
            COALESCE(NULLIF(u.display_name, ''), u.username, 'Former Account') AS owner_name,
            (SELECT COUNT(*) FROM hub_private_messages m WHERE m.conversation_id = c.id) AS message_count
            FROM hub_message_conversations c LEFT JOIN users u ON u.id = c.created_by_user_id
            WHERE c.group_name IS NOT NULL" . ($groupId === null ? '' : ' AND c.id = ?') . ' ORDER BY c.group_name, c.id');
        $read->execute($groupId === null ? [] : [$groupId]);
        $groups = $read->fetchAll();
        if (!$groups) return [];
        $ids = array_column($groups, 'id');
        $read = $this->db->prepare("SELECT p.conversation_id, u.id, u.username,
            COALESCE(NULLIF(u.display_name, ''), u.username) AS display_name, u.active
            FROM hub_message_participants p JOIN users u ON u.id = p.user_id
            WHERE p.left_at IS NULL AND p.conversation_id IN (" . implode(',', array_fill(0, count($ids), '?')) . ') ORDER BY u.id');
        $read->execute($ids);
        $members = [];
        foreach ($read->fetchAll() as $member) {
            $member['id'] = (int) $member['id'];
            $member['active'] = (bool) $member['active'];
            $members[(int) $member['conversation_id']][] = $member;
        }
        foreach ($groups as &$group) {
            $group['id'] = (int) $group['id'];
            $group['created_by_user_id'] = $group['created_by_user_id'] === null ? null : (int) $group['created_by_user_id'];
            $group['is_group'] = true;
            $group['is_closed'] = $group['closed_at'] !== null;
            $group['members'] = $members[$group['id']] ?? [];
            $group['member_count'] = count($group['members']);
            $group['message_count'] = (int) $group['message_count'];
            // Read receipts and new messages must not invalidate a metadata edit.
            $group['management_token'] = hash('sha256', json_encode([$group['group_name'], $group['created_by_user_id'],
                $group['closed_at'], array_column($group['members'], 'id')], JSON_THROW_ON_ERROR));
        }
        unset($group);
        return $groups;
    }

    private function groupManagementMeta(int $groupId): array
    {
        return $this->groupManagementRecords($groupId)[0] ?? throw new InvalidArgumentException('This group could not be found.');
    }

    public function moderateGroup(int $groupId, array $payload, array $actor): array
    {
        $userId = $this->assertGroupAdministrator($actor);
        if (!in_array($payload['action'] ?? 'update', ['update', 'close', 'reopen', 'delete'], true)) throw new InvalidArgumentException('Choose a valid group moderation action.');
        if (($payload['action'] ?? '') === 'delete') return $this->deleteModeratedGroup($groupId, $payload, $userId);
        return $this->changeGroup($groupId, $userId, $payload, $actor, true);
    }

    private function assertGroupManagementToken(array $group, array $payload): void
    {
        if (!is_string($payload['management_token'] ?? null) || !hash_equals($group['management_token'], $payload['management_token'])) {
            throw new InvalidArgumentException('This group changed since you opened it. Reload the latest details before making changes.');
        }
    }

    private function auditGroupModeration(array $before, ?array $after, int $actorId): void
    {
        $snapshot = static fn (array $group): string => json_encode(['name' => $group['group_name'],
            'owner_user_id' => $group['created_by_user_id'], 'member_user_ids' => array_column($group['members'], 'id'),
            'closed' => $group['is_closed'], 'message_count' => $group['message_count']], JSON_THROW_ON_ERROR);
        $actor = $this->activeUser($actorId);
        $this->db->prepare('INSERT INTO hub_site_edit_audit (action, target_key, previous_value, new_value, actor_user_id, actor_username) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$after === null ? 'private_message_group_deleted' : 'private_message_group_moderated',
                'private-message-group:' . $before['id'], $snapshot($before), $after === null ? 'permanently_deleted' : $snapshot($after), $actorId, $actor['username']]);
    }

    private function deleteModeratedGroup(int $groupId, array $payload, int $userId): array
    {
        $paths = [];
        $this->db->beginTransaction();
        try {
            $this->lockConversation($groupId);
            $group = $this->groupManagementMeta($groupId);
            $this->assertGroupManagementToken($group, $payload);
            if (!is_string($payload['confirm_name'] ?? null) || $payload['confirm_name'] !== $group['group_name']) {
                throw new InvalidArgumentException('Type the exact group name to confirm permanent deletion.');
            }
            $read = $this->db->prepare('SELECT user_id FROM hub_message_participants WHERE conversation_id = ?');
            $read->execute([$groupId]);
            $recipients = array_map('intval', $read->fetchAll(PDO::FETCH_COLUMN));
            $read = $this->db->prepare('SELECT i.storage_name FROM hub_private_message_images i JOIN hub_private_messages m ON m.id = i.message_id WHERE m.conversation_id = ?');
            $read->execute([$groupId]);
            foreach ($read->fetchAll(PDO::FETCH_COLUMN) as $storageName) {
                $path = $this->imagePath((string) $storageName);
                if ($path === null || is_link($path)) throw new InvalidArgumentException('An attachment path could not be safely validated. Nothing was deleted.');
                if (is_file($path)) {
                    $resolved = realpath($path);
                    if (!$resolved || dirname($resolved) !== realpath($this->imageStoragePath)) throw new InvalidArgumentException('An attachment path could not be safely validated. Nothing was deleted.');
                    $paths[] = $resolved;
                }
            }
            // Explicitly scoped child deletes also work when repairing legacy data.
            foreach (['hub_private_message_likes', 'hub_private_message_reports', 'hub_private_message_images'] as $table) {
                $this->db->prepare("DELETE FROM $table WHERE message_id IN (SELECT id FROM hub_private_messages WHERE conversation_id = ?)")->execute([$groupId]);
            }
            foreach (['hub_message_presence', 'hub_private_messages', 'hub_message_participants'] as $table) {
                $this->db->prepare("DELETE FROM $table WHERE conversation_id = ?")->execute([$groupId]);
            }
            $this->db->prepare("DELETE FROM hub_notifications WHERE type IN ('private_message','private_message_group_review') AND (link_url = ? OR link_url LIKE ?)")
                ->execute($this->conversationNotificationLinks($groupId));
            $this->db->prepare('UPDATE hub_message_group_requests SET conversation_id = NULL WHERE conversation_id = ?')->execute([$groupId]);
            $delete = $this->db->prepare('DELETE FROM hub_message_conversations WHERE id = ? AND group_name IS NOT NULL');
            $delete->execute([$groupId]);
            if ($delete->rowCount() !== 1) throw new InvalidArgumentException('This group could not be deleted. Nothing was changed.');
            $this->auditGroupModeration($group, null, $userId);
            foreach ($group['members'] as $member) if ((int) $member['id'] !== $userId) {
                $this->notifications->create((int) $member['id'], 'private_message_group_moderated', 'Group Permanently Deleted',
                    $this->groupMemberName($userId) . ' permanently deleted the group “' . $group['group_name'] . '” and its messages.', '/messages', $userId);
            }
            foreach ($recipients as $recipient) $this->notifications->touchUser($recipient);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        $cleanupPending = 0;
        foreach ($paths as $path) if (is_file($path) && !@unlink($path)) {
            $cleanupPending++;
            error_log('Deleted private group ' . $groupId . ' has an orphaned attachment requiring cleanup: ' . $path);
        }
        return ['deleted' => true, 'group_id' => $groupId, 'message_count' => $group['message_count'], 'attachment_cleanup_pending' => $cleanupPending,
            'recipient_user_ids' => array_values(array_unique([...$recipients, ...$this->groupAdministratorIds()]))];
    }

    private function moderationMemberIds(array $payload): array
    {
        if (!is_array($payload['member_user_ids'] ?? null)) throw new InvalidArgumentException('Choose the group members.');
        $ids = $this->recipientIds($payload['member_user_ids'], 0, 46);
        if (count($ids) < 2) throw new InvalidArgumentException('Keep at least two members in the group, or close it instead.');
        return $ids;
    }
}
