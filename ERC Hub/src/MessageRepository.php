<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/AttachmentFile.php';
require_once __DIR__ . '/AttachmentStorage.php';
require_once __DIR__ . '/AccountPresenceRepository.php';
require_once __DIR__ . '/MessageGroupApproval.php';
require_once __DIR__ . '/MessageGroupModeration.php';

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

final class MessageRepository
{
    use MessageGroupApproval;
    use MessageGroupModeration;

    private const MAX_IMAGE_BYTES = 30 * 1024 * 1024;
    private const MAX_FILES = 10;
    private const IMAGE_LIFETIME_SECONDS = 2 * 24 * 60 * 60;
    private const MAX_IMAGE_LIFETIME_SECONDS = 30 * 24 * 60 * 60;

    private readonly PDO $db;
    private readonly NotificationRepository $notifications;
    private readonly string $imageStoragePath;
    private readonly bool $imageUploadsEnabled;
    private readonly int $imageMaxBytes;
    private readonly int $imageLifetimeSeconds;
    private readonly bool $linkPreviewsEnabled;
    private readonly bool $allowDelete;
    private readonly bool $allowEdit;
    private readonly bool $groupsOnApproval;

    public function __construct(
        PDO $db,
        NotificationRepository $notifications,
        array $config = [],
        private readonly ?AccountPresenceRepository $presence = null
    ) {
        $this->db = $db;
        $this->notifications = $notifications;
        $defaultStorage = DIRECTORY_SEPARATOR === '/'
            ? '/var/tmp/erc-hub-message-images'
            : sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'erc-hub-message-images';
        $configuredStorage = trim((string) ($config['image_upload_path'] ?? ''));
        $this->imageStoragePath = rtrim($configuredStorage !== '' ? $configuredStorage : $defaultStorage, '/\\');
        $this->imageUploadsEnabled = filter_var(
            $config['image_uploads_enabled'] ?? true,
            FILTER_VALIDATE_BOOL
        );
        $this->imageMaxBytes = min(
            self::MAX_IMAGE_BYTES,
            max(1, (int) ($config['image_max_bytes'] ?? self::MAX_IMAGE_BYTES))
        );
        $this->imageLifetimeSeconds = min(
            self::MAX_IMAGE_LIFETIME_SECONDS,
            max(60, (int) ($config['image_lifetime_seconds'] ?? self::IMAGE_LIFETIME_SECONDS))
        );
        $this->linkPreviewsEnabled = filter_var($config['link_previews_enabled'] ?? true, FILTER_VALIDATE_BOOL);
        $this->allowDelete = filter_var($config['allow_delete'] ?? true, FILTER_VALIDATE_BOOL);
        $this->allowEdit = filter_var($config['allow_edit'] ?? true, FILTER_VALIDATE_BOOL);
        $this->groupsOnApproval = filter_var($config['groups_on_approval'] ?? false, FILTER_VALIDATE_BOOL);
    }

    public function overview(int $userId, bool $includeRecipients = true): array
    {
        $statement = $this->db->prepare(
            "SELECT c.id, c.group_name, c.created_by_user_id,
                    DATE_FORMAT(c.closed_at, '%Y-%m-%dT%H:%i:%sZ') AS closed_at,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    other_user.id AS other_user_id,
                    other_user.username AS other_username,
                    COALESCE(NULLIF(other_user.display_name, ''), other_user.username) AS other_name,
                    COALESCE(other_user.initials, '') AS other_initials,
                    COALESCE(other_user.avatar_colour, '') AS other_avatar_colour,
                    other_user.position AS other_position,
                    (other_user.active = 1 AND (other_user.position <> 'Observer' OR EXISTS (
                        SELECT 1 FROM hub_observer_module_access observer_access
                        WHERE observer_access.user_id = other_user.id AND observer_access.module_key = 'messages'
                    ))) AS other_active,
                    EXISTS(SELECT 1 FROM hub_message_blocks block_me
                           WHERE block_me.blocker_user_id = me.user_id AND block_me.blocked_user_id = other_user.id) AS blocked_by_me,
                    EXISTS(SELECT 1 FROM hub_message_blocks block_other
                           WHERE block_other.blocker_user_id = other_user.id AND block_other.blocked_user_id = me.user_id) AS blocked_for_me,
                    latest.id AS last_message_id,
                    latest.sender_user_id AS last_sender_user_id,
                    latest.system_event AS last_system_event,
                    CASE
                      WHEN latest.deleted_at IS NOT NULL THEN ''
                      WHEN TRIM(latest.body) <> '' THEN latest.body
                      WHEN latest_image.id IS NOT NULL
                           AND latest_image.purged_at IS NULL
                           AND latest_image.expires_at > UTC_TIMESTAMP()
                        THEN CASE WHEN latest_image.mime_type LIKE 'image/%' THEN 'Photo'
                                  WHEN latest_image.mime_type LIKE 'audio/%' THEN 'Audio'
                                  WHEN latest_image.mime_type LIKE 'video/%' THEN 'Video'
                                  ELSE CONCAT('File: ', LEFT(latest_image.original_name, 100)) END
                      WHEN latest_image.id IS NOT NULL
                        THEN CASE WHEN latest_image.mime_type LIKE 'image/%' THEN 'Expired image'
                                  WHEN latest_image.mime_type LIKE 'audio/%' THEN 'Expired audio'
                                  WHEN latest_image.mime_type LIKE 'video/%' THEN 'Expired video'
                                  ELSE 'Expired file' END
                      ELSE ''
                    END AS last_message,
                    latest.deleted_at IS NOT NULL AS last_message_deleted,
                    DATE_FORMAT(latest.created_at, '%Y-%m-%dT%H:%i:%sZ') AS last_message_at,
                    me.last_read_message_id,
                    me.cleared_through_message_id,
                    me.deleted_through_message_id,
                    other_participant.last_read_message_id AS other_last_read_message_id,
                    (latest.id IS NULL AND COALESCE(me.cleared_through_message_id, 0) > 0) AS history_cleared,
                    EXISTS(
                        SELECT 1 FROM hub_message_presence presence
                        WHERE presence.conversation_id = c.id
                          AND presence.user_id = other_user.id
                          AND presence.is_typing = 1
                          AND presence.updated_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 SECOND)
                    ) AS other_typing,
                    (SELECT COUNT(*)
                     FROM hub_private_messages unread
                     WHERE unread.conversation_id = c.id
                       AND unread.id > GREATEST(COALESCE(me.last_read_message_id, 0), COALESCE(me.cleared_through_message_id, 0))
                       AND unread.deleted_at IS NULL
                       AND COALESCE(unread.sender_user_id, 0) <> me.user_id) AS unread_count
             FROM hub_message_participants me
             JOIN hub_message_conversations c ON c.id = me.conversation_id
             LEFT JOIN hub_message_participants other_participant
               ON other_participant.conversation_id = c.id AND other_participant.user_id = (
                   SELECT MIN(peer.user_id) FROM hub_message_participants peer
                   WHERE peer.conversation_id = c.id AND peer.user_id <> me.user_id AND peer.left_at IS NULL)
             LEFT JOIN users other_user ON other_user.id = other_participant.user_id
             LEFT JOIN hub_private_messages latest
               ON latest.id = (
                   SELECT MAX(last_message.id)
                   FROM hub_private_messages last_message
                   WHERE last_message.conversation_id = c.id
                     AND last_message.id > COALESCE(me.cleared_through_message_id, 0)
               )
             LEFT JOIN hub_private_message_images latest_image ON latest_image.message_id = latest.id
             WHERE me.user_id = ? AND me.left_at IS NULL
               AND ((c.group_name IS NOT NULL AND me.deleted_through_message_id IS NULL) OR EXISTS (
                   SELECT 1
                   FROM hub_private_messages visible_message
                   WHERE visible_message.conversation_id = c.id
                     AND visible_message.id > COALESCE(me.deleted_through_message_id, 0)
               ) OR EXISTS (
                   SELECT 1 FROM hub_message_blocks retained_block
                   WHERE retained_block.blocker_user_id = me.user_id
                     AND retained_block.blocked_user_id = other_user.id
               ))
             ORDER BY COALESCE(latest.created_at, me.last_read_at, c.updated_at) DESC, c.id DESC
             LIMIT 250"
        );
        $statement->execute([$userId]);
        $conversations = $this->decorateConversations($statement->fetchAll(), $userId);

        $users = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users
             WHERE active = 1 AND id <> ?
               AND (position <> 'Observer' OR EXISTS (
                   SELECT 1 FROM hub_observer_module_access observer_access
                   WHERE observer_access.user_id = users.id AND observer_access.module_key = 'messages'
               ))
             ORDER BY FIELD(position, 'Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'), display_name, username"
        );
        $recipients = [];
        if ($includeRecipients) {
            $users->execute([$userId]);
            $recipients = $users->fetchAll();
        }
        foreach ($recipients as &$recipient) {
            $recipient['id'] = (int) $recipient['id'];
        }
        unset($recipient);

        $statuses = $this->presence ? array_column($this->presence->statusesFor($userId,
            [...array_column($conversations, 'other_user_id'), ...array_column($recipients, 'id')]), null, 'user_id') : [];
        foreach ($conversations as &$conversation) {
            $status = $statuses[$conversation['other_user_id']] ?? [];
            $conversation['other_online'] = (bool) ($status['online'] ?? false);
            $conversation['other_online_for'] = (int) ($status['expires_in'] ?? 0);
        }
        unset($conversation);
        foreach ($recipients as &$recipient) {
            $status = $statuses[$recipient['id']] ?? [];
            $recipient['online'] = (bool) ($status['online'] ?? false);
            $recipient['online_for'] = (int) ($status['expires_in'] ?? 0);
        }
        unset($recipient);

        return [
            'conversations' => $conversations,
            'users' => $recipients,
            'unread_count' => array_sum(array_column($conversations, 'unread_count')),
            'image_settings' => $this->imageSettings(),
            'link_previews_enabled' => $this->linkPreviewsEnabled,
            'action_settings' => ['allow_delete' => $this->allowDelete, 'allow_edit' => $this->allowEdit],
            'group_creation' => ['requests_enabled' => $this->groupsOnApproval],
            'group_requests' => $this->groupRequests($userId),
        ];
    }

    public function imageSettings(): array
    {
        return [
            'enabled' => $this->imageUploadsEnabled,
            'max_bytes' => $this->imageMaxBytes,
            'max_files' => self::MAX_FILES,
            'max_total_bytes' => self::MAX_IMAGE_BYTES,
            'lifetime_seconds' => $this->imageLifetimeSeconds,
        ];
    }

    public function summary(int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*)
             FROM hub_private_messages message
             JOIN hub_message_participants participant
               ON participant.conversation_id = message.conversation_id AND participant.user_id = ?
             WHERE message.id > GREATEST(COALESCE(participant.last_read_message_id, 0), COALESCE(participant.cleared_through_message_id, 0))
               AND participant.left_at IS NULL
               AND message.deleted_at IS NULL
               AND COALESCE(message.sender_user_id, 0) <> participant.user_id'
        );
        $statement->execute([$userId]);
        return ['unread_count' => (int) $statement->fetchColumn()];
    }

    public function legacyNotificationDestination(int $userId, int $conversationId, int $notificationId): string
    {
        $chatLink = $this->conversationNotificationLink($conversationId);
        $alert = $this->db->prepare("SELECT actor_user_id, title, message, created_at FROM hub_notifications
            WHERE id = ? AND user_id = ? AND type = 'private_message' AND link_url = ? AND actor_user_id <> user_id");
        $alert->execute([$notificationId, $userId, $chatLink]);
        $notification = $alert->fetch();
        if (!$notification) return $chatLink;

        $preview = trim((string) $notification['message']);
        // Group invitations, deletion alerts and batch summaries lead to the conversation.
        if (in_array($preview, ['', 'The group is ready to use.', 'This message was deleted by its sender.'], true)
            || ($preview === 'New messages in this group will appear in your inbox.' && str_starts_with($notification['title'], 'Added to group: '))
            || preg_match('/^(?:Sent \d+ attachments|\d+ forwarded messages)$/D', $preview)) {
            return $chatLink;
        }

        // Old alerts were written just after the message and only stored its preview.
        $candidates = $this->db->prepare('SELECT message.id, message.body, image.id IS NOT NULL AS has_image
            FROM hub_private_messages message
            JOIN hub_message_participants me
              ON me.conversation_id = message.conversation_id AND me.user_id = ? AND me.left_at IS NULL
            LEFT JOIN hub_private_message_images image ON image.message_id = message.id
            WHERE message.conversation_id = ? AND message.sender_user_id = ?
              AND message.id > GREATEST(COALESCE(me.cleared_through_message_id, 0), COALESCE(me.deleted_through_message_id, 0))
              AND message.deleted_at IS NULL AND message.system_event IS NULL
              AND message.created_at BETWEEN DATE_SUB(?, INTERVAL 5 SECOND) AND ?');
        $candidates->execute([$userId, $conversationId, $notification['actor_user_id'], $notification['created_at'], $notification['created_at']]);

        $match = null;
        while ($candidate = $candidates->fetch()) {
            $candidatePreview = $this->messagePreview((string) $candidate['body'], (bool) $candidate['has_image']);
            if (trim(mb_substr($candidatePreview, 0, 220)) !== $preview) continue;
            if ($match !== null) return $chatLink;
            $match = (int) $candidate['id'];
        }
        return $this->conversationNotificationLink($conversationId, $match);
    }

    public function conversation(int $conversationId, int $userId, ?int $focusMessageId = null): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        $clearedThrough = (int) ($conversation['cleared_through_message_id'] ?? 0);
        $windowEnd = null;
        if ($focusMessageId !== null) {
            $clearedThrough = max($clearedThrough, (int) ($conversation['deleted_through_message_id'] ?? 0));
            $target = $this->db->prepare('SELECT id FROM hub_private_messages WHERE conversation_id=? AND id=? AND id>?');
            $target->execute([$conversationId, $focusMessageId, $clearedThrough]);
            if (!$target->fetchColumn()) throw new InvalidArgumentException('This message is no longer available to your account.');
            $next = $this->db->prepare('SELECT id FROM hub_private_messages WHERE conversation_id=? AND id>=? AND id>? ORDER BY id ASC LIMIT 75');
            $next->execute([$conversationId, $focusMessageId, $clearedThrough]);
            $ids = $next->fetchAll(PDO::FETCH_COLUMN);
            $windowEnd = (int) $ids[array_key_last($ids)];
        }
        $statement = $this->db->prepare(
            "SELECT * FROM (
                SELECT message.id, message.conversation_id, message.sender_user_id,
                       message.reply_to_message_id, message.is_forwarded, message.system_event,
                       CASE WHEN message.deleted_at IS NULL THEN message.body ELSE '' END AS body,
                       message.deleted_at IS NOT NULL AS is_deleted,
                       DATE_FORMAT(message.edited_at, '%Y-%m-%dT%H:%i:%sZ') AS edited_at,
                       DATE_FORMAT(message.deleted_at, '%Y-%m-%dT%H:%i:%sZ') AS deleted_at,
                       DATE_FORMAT(message.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                       COALESCE(NULLIF(sender.display_name, ''), sender.username, 'Former user') AS sender_name,
                       COALESCE(sender.initials, '') AS sender_initials,
                       COALESCE(sender.avatar_colour, '') AS sender_avatar_colour,
                       image.id AS image_id,
                       image.original_name AS image_original_name,
                       image.mime_type AS image_mime_type,
                       image.byte_size AS image_byte_size,
                       image.width AS image_width,
                       image.height AS image_height,
                       DATE_FORMAT(image.expires_at, '%Y-%m-%dT%H:%i:%sZ') AS image_expires_at,
                       image.id IS NOT NULL AS has_image,
                       (image.id IS NOT NULL
                         AND image.purged_at IS NULL
                         AND image.expires_at > UTC_TIMESTAMP()) AS image_available,
                       (image.id IS NOT NULL
                         AND (image.purged_at IS NOT NULL OR image.expires_at <= UTC_TIMESTAMP())) AS image_expired,
                       (SELECT COUNT(*) FROM hub_private_message_likes likes WHERE likes.message_id = message.id) AS like_count,
                       EXISTS(SELECT 1 FROM hub_private_message_likes my_like
                              WHERE my_like.message_id = message.id AND my_like.user_id = ?) AS liked_by_me,
                       EXISTS(SELECT 1 FROM hub_private_message_reports my_report
                              WHERE my_report.message_id = message.id AND my_report.reporter_user_id = ?) AS reported_by_me,
                       reply_message.sender_user_id AS reply_sender_user_id,
                       CASE
                         WHEN message.reply_to_message_id IS NULL THEN NULL
                         WHEN reply_message.id IS NULL OR reply_message.deleted_at IS NOT NULL THEN ''
                         ELSE LEFT(reply_message.body, 280)
                       END AS reply_body,
                       (message.reply_to_message_id IS NOT NULL
                         AND (reply_message.id IS NULL OR reply_message.deleted_at IS NOT NULL)) AS reply_is_deleted,
                       reply_image.id IS NOT NULL AS reply_has_image,
                       reply_image.original_name AS reply_image_original_name,
                       reply_image.mime_type AS reply_image_mime_type,
                       (reply_image.id IS NOT NULL
                         AND (reply_image.purged_at IS NOT NULL OR reply_image.expires_at <= UTC_TIMESTAMP())) AS reply_image_expired,
                       COALESCE(NULLIF(reply_sender.display_name, ''), reply_sender.username, 'Former user') AS reply_sender_name
                FROM hub_private_messages message
                LEFT JOIN users sender ON sender.id = message.sender_user_id
                LEFT JOIN hub_private_message_images image ON image.message_id = message.id
                LEFT JOIN hub_private_messages reply_message
                  ON reply_message.id = message.reply_to_message_id
                 AND reply_message.conversation_id = message.conversation_id AND reply_message.id > ?
                LEFT JOIN hub_private_message_images reply_image ON reply_image.message_id = reply_message.id
                LEFT JOIN users reply_sender ON reply_sender.id = reply_message.sender_user_id
                WHERE message.conversation_id = ?
                  AND message.id > ?" . ($windowEnd === null ? '' : ' AND message.id <= ?') . "
                ORDER BY message.id DESC
                LIMIT 150
             ) recent
             ORDER BY recent.id ASC"
        );
        $parameters = [$userId, $userId, $clearedThrough, $conversationId, $clearedThrough];
        if ($windowEnd !== null) $parameters[] = $windowEnd;
        $statement->execute($parameters);
        $messages = $statement->fetchAll();
        foreach ($messages as &$message) {
            $message['id'] = (int) $message['id'];
            $message['conversation_id'] = (int) $message['conversation_id'];
            $message['sender_user_id'] = $message['sender_user_id'] === null ? null : (int) $message['sender_user_id'];
            $message['reply_to_message_id'] = $message['reply_to_message_id'] === null ? null : (int) $message['reply_to_message_id'];
            $message['reply_sender_user_id'] = $message['reply_sender_user_id'] === null ? null : (int) $message['reply_sender_user_id'];
            foreach (['image_id', 'image_byte_size', 'image_width', 'image_height'] as $imageKey) {
                $message[$imageKey] = $message[$imageKey] === null ? null : (int) $message[$imageKey];
            }
            $message['is_system'] = $message['system_event'] !== null;
            $message['is_mine'] = !$message['is_system'] && $message['sender_user_id'] === $userId;
            $message['is_deleted'] = (bool) $message['is_deleted'];
            $message['is_forwarded'] = !$message['is_deleted'] && (bool) $message['is_forwarded'];
            $message['reply_is_deleted'] = (bool) $message['reply_is_deleted'];
            $message['has_image'] = (bool) $message['has_image'];
            $message['image_available'] = (bool) $message['image_available'];
            $message['image_expired'] = (bool) $message['image_expired'];
            $message['reply_has_image'] = (bool) $message['reply_has_image'];
            $message['reply_image_expired'] = (bool) $message['reply_image_expired'];
            $message['like_count'] = (int) $message['like_count'];
            $message['liked_by_me'] = (bool) $message['liked_by_me'];
            $message['reported_by_me'] = (bool) $message['reported_by_me'];
            $message['selection_token'] = $this->messageSelectionToken($message);
        }
        unset($message);

        return [
            'conversation' => $conversation,
            'messages' => $messages,
            'last_message_id' => $messages === [] ? 0 : (int) $messages[count($messages) - 1]['id'],
        ];
    }

    public function start(
        int $senderId,
        int $recipientId,
        string $rawBody,
        array $actor,
        ?array $imageUpload = null
    ): array
    {
        return $this->startMany($senderId, [$recipientId], $rawBody, $actor, $imageUpload);
    }

    /** Deliver separately, using the same direct conversations, permissions and attachments. */
    public function startMany(
        int $senderId,
        array $recipientIds,
        string $rawBody,
        array $actor,
        ?array $imageUpload = null
    ): array
    {
        $this->assertCanStart($actor);
        $recipientIds = $this->recipientIds($recipientIds, $senderId);
        $images = $this->normaliseAttachmentUploads($imageUpload);
        $body = $this->normaliseBody($rawBody, $images !== []);

        $storedImagePaths = [];
        $deliveries = [];
        $this->db->beginTransaction();
        try {
            $this->lockUsers([$senderId, ...$recipientIds]);
            $this->assertRateLimit($senderId, count($recipientIds) * max(1, count($images)));
            $recipients = [];
            // Check the entire selection before writing anything: retries cannot duplicate a partial send.
            $this->assertRecipients($senderId, $recipientIds);
            foreach ($recipientIds as $recipientId) {
                $recipient = $this->activeUser($recipientId);
                $recipients[] = $recipient;
            }
            foreach ($recipients as $recipient) {
                $recipientId = (int) $recipient['id'];
                $conversationId = $this->directConversationId($senderId, $recipientId);
                $this->ensureParticipant($conversationId, $senderId);
                $this->ensureParticipant($conversationId, $recipientId);
                $messageIds = $this->insertAttachmentBatch($conversationId, $senderId, $body, $images,
                    $storedImagePaths, count($recipients) > 1);
                $this->notifyRecipient($recipientId, $conversationId, $messageIds[0], $this->batchPreview($body, count($images)), $actor, $images !== []);
                $deliveries[] = ['conversation_id' => $conversationId, 'message_id' => $messageIds[0], 'message_ids' => $messageIds,
                    'recipient' => $this->normaliseUser($recipient)];
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            foreach ($storedImagePaths as $path) if (is_file($path)) @unlink($path);
            throw $throwable;
        }

        return $deliveries[0] + [
            'recipient_user_ids' => $recipientIds,
            'deliveries' => $deliveries,
            'data' => $this->conversation($deliveries[0]['conversation_id'], $senderId),
        ];
    }

    /** One shared conversation, unlike startMany's separate private deliveries. */
    public function startGroup(int $senderId, array $recipientIds, string $name, string $rawBody,
        array $actor, ?array $upload = null): array
    {
        $this->assertCanStart($actor);
        $recipientIds = $this->recipientIds($recipientIds, $senderId);
        if (count($recipientIds) < 2) throw new InvalidArgumentException('Choose at least two other people for a group.');
        $name = $this->groupName($name);
        if ($this->activeUser($senderId)['position'] !== 'Administrator') {
            if (!$this->groupsOnApproval) throw new InvalidArgumentException('Only Administrators can create groups. Groups on Approval is switched off.');
            if (trim($rawBody) !== '' || $this->normaliseAttachmentUploads($upload) !== []) {
                throw new InvalidArgumentException('Request the group first, without messages or attachments. Messaging starts once an Administrator approves it.');
            }
            return $this->requestGroup($senderId, $recipientIds, $name);
        }
        $images = $this->normaliseAttachmentUploads($upload);
        $body = $this->normaliseBody($rawBody, $images !== []);
        $paths = [];
        $this->db->beginTransaction();
        try {
            $id = $this->createGroupRecord($senderId, $recipientIds, $name, $body, $images, $actor, $paths);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            foreach ($paths as $path) if (is_file($path)) @unlink($path);
            throw $error;
        }
        return ['conversation_id' => $id, 'recipient_user_ids' => $recipientIds, 'moderation_user_ids' => $this->groupAdministratorIds(), 'data' => $this->conversation($id, $senderId)];
    }

    /** Called only inside a transaction, by direct admin creation or an admin approval. */
    private function createGroupRecord(int $senderId, array $recipientIds, string $name, string $body, array $images, array $actor, array &$paths): int
    {
        $this->lockUsers([$senderId, ...$recipientIds]);
        $this->assertGroupRecipients($senderId, $recipientIds);
        $this->assertRateLimit($senderId, max(1, count($images)));
        $this->db->prepare('INSERT INTO hub_message_conversations (direct_key, created_by_user_id, group_name) VALUES (?, ?, ?)')
            ->execute(['group:' . bin2hex(random_bytes(20)), $senderId, $name]);
        $id = (int) $this->db->lastInsertId();
        foreach ([$senderId, ...$recipientIds] as $member) $this->ensureParticipant($id, $member);
        $this->insertGroupEvent($id, $senderId, 'group_created', $this->groupMemberName($senderId) . ' created the group “' . $name . '”.');
        $messageIds = $body !== '' || $images !== [] ? $this->insertAttachmentBatch($id, $senderId, $body, $images, $paths) : [];
        $preview = $messageIds === [] ? 'The group is ready to use.' : $this->batchPreview($body, count($images));
        foreach ($recipientIds as $member) $this->notifyRecipient($member, $id, $messageIds[0] ?? null, $preview, $actor, $images !== [], $name);
        return $id;
    }

    private function assertGroupRecipients(int $senderId, array $recipientIds): void
    {
        $this->assertRecipients($senderId, $recipientIds);
        // Do not use groups to get around a block between two invited people.
        foreach ($recipientIds as $index => $left) foreach (array_slice($recipientIds, $index + 1) as $right) $this->assertCanDeliver($left, $right);
    }

    /** Members see only messages after joining; leaving/removal revokes access immediately. */
    public function updateGroup(int $conversationId, int $userId, array $payload, array $actor): array
    {
        return $this->changeGroup($conversationId, $userId, $payload, $actor);
    }

    private function changeGroup(int $conversationId, int $userId, array $payload, array $actor, bool $moderating = false): array
    {
        $leaving = ($payload['action'] ?? '') === 'leave';
        $closing = ($payload['action'] ?? '') === 'close';
        $reopening = ($payload['action'] ?? '') === 'reopen';
        if ($reopening && !$moderating) throw new InvalidArgumentException('Only Administrators can reopen a group.');
        if (!$leaving) $this->assertCanStart($actor);
        $this->db->beginTransaction();
        try {
            $this->lockConversation($conversationId);
            $conversation = $moderating ? $this->groupManagementMeta($conversationId) : $this->conversationMeta($conversationId, $userId);
            if (!$conversation['is_group']) throw new InvalidArgumentException('This is not a group conversation.');
            if ($moderating) $this->assertGroupManagementToken($conversation, $payload);
            $before = array_column($conversation['members'], 'id');
            $actorName = $this->groupMemberName($userId);
            if ($closing) {
                if (!$moderating && (int) $conversation['created_by_user_id'] !== $userId) throw new InvalidArgumentException('Only the group owner can close this group.');
                if (!$conversation['is_closed']) {
                    $this->db->prepare('UPDATE hub_message_conversations SET closed_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$conversationId]);
                    $this->db->prepare('DELETE FROM hub_message_presence WHERE conversation_id = ?')->execute([$conversationId]);
                    $this->insertGroupEvent($conversationId, $userId, 'group_closed', $actorName . ' closed the group. The history is kept, but no new messages can be sent.');
                }
            } elseif ($reopening) {
                if ($conversation['is_closed']) {
                    $this->db->prepare('UPDATE hub_message_conversations SET closed_at = NULL WHERE id = ?')->execute([$conversationId]);
                    $this->insertGroupEvent($conversationId, $userId, 'group_reopened', $actorName . ' reopened the group. Members can send messages again.');
                }
            } elseif ($leaving) {
                $this->db->prepare('UPDATE hub_message_participants SET left_at = UTC_TIMESTAMP() WHERE conversation_id = ? AND user_id = ?')
                    ->execute([$conversationId, $userId]);
                $this->clearPresence($conversationId, $userId);
                $remaining = array_values(array_diff($before, [$userId]));
                $this->insertGroupEvent($conversationId, $userId, 'member_left', $actorName . ' left the group.');
                if ((int) $conversation['created_by_user_id'] === $userId) {
                    $this->db->prepare('UPDATE hub_message_conversations SET created_by_user_id = ? WHERE id = ?')
                        ->execute([$remaining[0] ?? null, $conversationId]);
                    if ($remaining !== []) $this->insertGroupEvent($conversationId, $userId, 'owner_changed',
                        $this->groupMemberName((int) $remaining[0]) . ' became the group owner after ' . $actorName . ' left.');
                }
            } else {
                if ($conversation['is_closed']) throw new InvalidArgumentException('This group is closed. Its name and members cannot be changed.');
                if (!$moderating && (int) $conversation['created_by_user_id'] !== $userId) throw new InvalidArgumentException('Only the group owner can change its name or members.');
                $name = $this->groupName((string) ($payload['name'] ?? ''));
                if (!is_array($payload['member_user_ids'] ?? null)) throw new InvalidArgumentException('Choose the group members.');
                $after = $moderating ? $this->moderationMemberIds($payload) : [$userId, ...$this->recipientIds($payload['member_user_ids'], $userId)];
                $nextOwnerId = (int) $conversation['created_by_user_id'];
                if ($moderating) {
                    $nextOwnerId = filter_var($payload['owner_user_id'] ?? null, FILTER_VALIDATE_INT);
                    if (!$nextOwnerId || !in_array($nextOwnerId, $after, true)) throw new InvalidArgumentException('Choose a group owner from the selected members.');
                    if ($nextOwnerId !== (int) $conversation['created_by_user_id']) {
                        $this->lockUsers([$nextOwnerId]);
                        $this->assertCanStart($this->groupActor($nextOwnerId));
                    }
                }
                $added = array_values(array_diff($after, $before));
                if ($added !== []) {
                    $this->lockUsers($after);
                    if ($moderating) foreach ($added as $new) {
                        $anchor = (int) array_values(array_diff($after, [$new]))[0];
                        $this->assertRecipients($anchor, [$new]);
                    } else $this->assertRecipients($userId, $added);
                    foreach ($added as $new) foreach ($after as $existing) if ($new !== $existing) $this->assertCanDeliver($new, $existing);
                    $maximum = $this->db->prepare('SELECT COALESCE(MAX(id), 0) FROM hub_private_messages WHERE conversation_id = ?');
                    $maximum->execute([$conversationId]);
                    $floor = (int) $maximum->fetchColumn();
                    foreach ($added as $new) {
                        $this->ensureParticipant($conversationId, $new);
                        $this->db->prepare('UPDATE hub_message_participants SET left_at = NULL, cleared_through_message_id = ?, deleted_through_message_id = NULL, last_read_message_id = ? WHERE conversation_id = ? AND user_id = ?')
                            ->execute([$floor, $floor, $conversationId, $new]);
                        $this->notifications->create($new, 'private_message', 'Added to group: ' . $name,
                            'New messages in this group will appear in your inbox.', '/messages?conversation=' . $conversationId, $userId);
                    }
                }
                foreach (array_diff($before, $after) as $removed) {
                    $this->db->prepare('UPDATE hub_message_participants SET left_at = UTC_TIMESTAMP() WHERE conversation_id = ? AND user_id = ?')
                        ->execute([$conversationId, $removed]);
                    $this->clearPresence($conversationId, (int) $removed);
                }
                $this->db->prepare('UPDATE hub_message_conversations SET group_name = ?, updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$name, $conversationId]);
                if ($name !== $conversation['group_name']) $this->insertGroupEvent($conversationId, $userId, 'group_renamed',
                    $actorName . ' changed the group name from “' . $conversation['group_name'] . '” to “' . $name . '”.');
                if ($added !== []) $this->insertGroupEvent($conversationId, $userId, 'members_added',
                    $actorName . ' added ' . implode(', ', array_map(fn (int $id): string => $this->groupMemberName($id), $added)) . ' to the group.');
                $removedIds = array_values(array_diff($before, $after));
                if ($removedIds !== []) $this->insertGroupEvent($conversationId, $userId, 'members_removed',
                    $actorName . ' removed ' . implode(', ', array_map(fn (int $id): string => $this->groupMemberName($id), $removedIds)) . ' from the group.');
                if ($moderating && $nextOwnerId !== (int) $conversation['created_by_user_id']) {
                    $this->db->prepare('UPDATE hub_message_conversations SET created_by_user_id = ? WHERE id = ?')->execute([$nextOwnerId, $conversationId]);
                    $this->insertGroupEvent($conversationId, $userId, 'owner_changed', $actorName . ' made ' . $this->groupMemberName($nextOwnerId) . ' the group owner.');
                }
            }
            $this->db->prepare("UPDATE hub_notifications SET is_read = 1, read_at = COALESCE(read_at, UTC_TIMESTAMP())
                WHERE type = 'private_message' AND (link_url = ? OR link_url LIKE ?) AND user_id IN (
                    SELECT user_id FROM hub_message_participants WHERE conversation_id = ? AND left_at IS NOT NULL)")
                ->execute([...$this->conversationNotificationLinks($conversationId), $conversationId]);
            foreach (array_unique([...$before, ...($after ?? [])]) as $id) $this->notifications->touchUser((int) $id);
            if ($moderating) {
                $current = $this->groupManagementMeta($conversationId);
                if ($current['management_token'] !== $conversation['management_token']) $this->auditGroupModeration($conversation, $current, $userId);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
        return ['recipient_user_ids' => array_values(array_unique([...$before, ...($after ?? []), ...$this->groupAdministratorIds()])), 'left' => $leaving,
            'group' => $moderating ? $this->groupManagementMeta($conversationId) : null,
            'data' => $leaving || $moderating ? null : $this->conversation($conversationId, $userId)];
    }

    /** Forward a snapshot, never a link granting access to the original private chat. */
    public function forward(int $sourceId, int $messageId, int $senderId, array $recipientIds,
        array $conversationIds, array $actor): array
    {
        return $this->forwardMessages($sourceId, [$messageId], $senderId, $recipientIds, $conversationIds, $actor);
    }

    /** Single and selected forwards share one atomic snapshot/copy operation. */
    private function forwardMessages(int $sourceId, array $messageIds, int $senderId, array $recipientIds,
        array $conversationIds, array $actor, array $expectedTokens = []): array
    {
        if (!ObserverAccess::canMessageAction($actor, 'send')) throw new InvalidArgumentException('This account cannot forward messages.');
        $recipients = $recipientIds === [] ? [] : $this->recipientIds($recipientIds, $senderId);
        if ($recipients !== []) $this->assertCanStart($actor);
        $targets = [];
        foreach ($conversationIds as $id) {
            if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int) $id < 1) throw new InvalidArgumentException('Choose valid conversations.');
            $targets[(int) $id] = (int) $id;
        }
        if ($recipients === [] && $targets === []) throw new InvalidArgumentException('Choose where to forward this message.');
        if (count($recipients) + count($targets) > 45) throw new InvalidArgumentException('Select up to 45 destinations.');
        $paths = [];
        $this->db->beginTransaction();
        try {
            $this->lockUsers([$senderId, ...$recipients]);
            $this->assertRecipients($senderId, $recipients);
            $this->lockConversation($sourceId);
            $source = $this->conversationMeta($sourceId, $senderId);
            $messages = $this->selectedMessages($sourceId, $messageIds, $source, $expectedTokens);
            $imageQuery = $this->db->prepare('SELECT * FROM hub_private_message_images WHERE message_id = ?');
            $attachments = [];
            $bytes = 0;
            foreach ($messages as $message) {
                $imageQuery->execute([$message['id']]);
                $image = $imageQuery->fetch();
                $attachments[(int) $message['id']] = [];
                if ($image) {
                    if (!$this->imageUploadsEnabled) throw new InvalidArgumentException('Private message attachments are currently disabled.');
                    $file = $this->imageForUser((int) $image['id'], $senderId);
                    if ($file['byte_size'] > $this->imageMaxBytes) throw new InvalidArgumentException('This attachment exceeds the current attachment size limit.');
                    $bytes += $file['byte_size'];
                    if ($bytes > self::MAX_IMAGE_BYTES) throw new InvalidArgumentException('Forward attachments totalling no more than 30 MB at once.');
                    $attachments[(int) $message['id']][] = $image + ['temporary_path' => $file['path']]; // Retain the original expiry.
                }
            }
            foreach ($recipients as $recipient) {
                $id = $this->directConversationId($senderId, $recipient);
                $this->ensureParticipant($id, $senderId);
                $this->ensureParticipant($id, $recipient);
                $targets[$id] = $id;
            }
            sort($targets, SORT_NUMERIC);
            $this->assertRateLimit($senderId, count($targets) * count($messages));
            $notified = [$senderId];
            foreach ($targets as $id) {
                if ($id === $sourceId) throw new InvalidArgumentException('Choose a different conversation to forward to.');
                $this->lockConversation($id);
                $destination = $this->conversationMeta($id, $senderId);
                $ids = $this->deliveryRecipients($destination, $senderId);
                $firstForwardedId = null;
                foreach ($messages as $message) {
                    $images = $attachments[(int) $message['id']];
                    $copies = $this->insertAttachmentBatch($id, $senderId, (string) $message['body'], $images, $paths, true);
                    $firstForwardedId ??= $copies[0];
                    $this->db->prepare('UPDATE hub_private_messages SET is_forwarded = 1 WHERE id = ?')->execute([$copies[0]]);
                }
                $preview = count($messages) > 1 ? count($messages) . ' forwarded messages' : (string) $messages[0]['body'];
                foreach ($ids as $recipient) $this->notifyRecipient($recipient, $id, $firstForwardedId, $preview, $actor, $bytes > 0, $destination['group_name']);
                $notified = [...$notified, ...$ids];
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            foreach ($paths as $path) if (is_file($path)) @unlink($path);
            throw $error;
        }
        return ['conversation_ids' => array_values($targets), 'recipient_user_ids' => array_values(array_unique($notified)), 'message_count' => count($messages)];
    }

    /** Validate the entire selection before either action can write anything. */
    public function applySelection(int $conversationId, string $action, array $payload, array $actor): array
    {
        $entries = $payload['messages'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) < 1 || count($entries) > 150) {
            throw new InvalidArgumentException('Select between 1 and 150 loaded messages.');
        }
        $tokens = [];
        foreach ($entries as $entry) {
            $id = is_array($entry) ? ($entry['id'] ?? null) : null;
            $token = is_array($entry) ? ($entry['token'] ?? null) : null;
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9]\d{0,17}$/D', (string) $id)
                || !is_string($token) || !preg_match('/^[a-f0-9]{64}$/D', $token) || isset($tokens[(int) $id])) {
                throw new InvalidArgumentException('Refresh and select valid messages again.');
            }
            $tokens[(int) $id] = $token;
        }
        $userId = (int) $actor['id'];
        if ($action === 'delete') {
            if (!ObserverAccess::canMessageAction($actor, 'delete')) throw new InvalidArgumentException('This account cannot delete messages.');
            return $this->deleteMessages($conversationId, array_keys($tokens), $userId, $tokens);
        }
        if ($action !== 'forward') throw new InvalidArgumentException('Choose a valid message selection action.');
        if (!is_array($payload['recipient_user_ids'] ?? []) || !is_array($payload['conversation_ids'] ?? [])) throw new InvalidArgumentException('Choose forwarding destinations.');
        return $this->forwardMessages($conversationId, array_keys($tokens), $userId,
            $payload['recipient_user_ids'] ?? [], $payload['conversation_ids'] ?? [], $actor, $tokens);
    }

    private function messageSelectionToken(array $message): string
    {
        return hash('sha256', json_encode([(int) $message['id'], (int) $message['sender_user_id'], (string) $message['body'],
            substr(str_replace('T', ' ', (string) ($message['edited_at'] ?? '')), 0, 19)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function selectedMessages(int $conversationId, array $ids, array $conversation, array $tokens): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->db->prepare("SELECT message.id, message.sender_user_id, message.body, message.edited_at, message.deleted_at, message.created_at,
            image.id IS NOT NULL AS has_image FROM hub_private_messages message
            LEFT JOIN hub_private_message_images image ON image.message_id = message.id
            WHERE message.conversation_id = ? AND message.id IN ($marks) AND message.id > ? AND message.system_event IS NULL ORDER BY message.id FOR UPDATE");
        $query->execute([$conversationId, ...$ids, (int) ($conversation['cleared_through_message_id'] ?? 0)]);
        $rows = $query->fetchAll();
        if (count($rows) !== count($ids)) throw new InvalidArgumentException('A selected message is no longer available to your account. Nothing was changed.');
        foreach ($rows as $row) {
            if ($row['deleted_at'] !== null) throw new InvalidArgumentException('A selected message is no longer available; it has already been deleted. Nothing was changed.');
            if (isset($tokens[(int) $row['id']]) && !hash_equals($this->messageSelectionToken($row), $tokens[(int) $row['id']])) {
                throw new InvalidArgumentException('A selected message changed. Nothing was changed. Refresh and select it again.');
            }
        }
        return $rows;
    }

    public function reply(
        int $conversationId,
        int $senderId,
        string $rawBody,
        ?int $replyToMessageId,
        array $actor,
        ?array $imageUpload = null
    ): array
    {
        if (!ObserverAccess::canMessageAction($actor, 'send')) {
            throw new InvalidArgumentException('This account cannot send private messages.');
        }
        $images = $this->normaliseAttachmentUploads($imageUpload);
        $body = $this->normaliseBody($rawBody, $images !== []);
        $storedImagePaths = [];
        $this->db->beginTransaction();
        try {
            $this->lockConversation($conversationId);
            $conversation = $this->conversationMeta($conversationId, $senderId);
            $recipients = $this->deliveryRecipients($conversation, $senderId);
            if ($replyToMessageId) $this->visibleMessage($conversationId, $replyToMessageId, $conversation);
            $replyToMessageId = $this->replyTargetId($conversationId, $replyToMessageId);
            $this->assertRateLimit($senderId, max(1, count($images)));
            $this->clearTyping($conversationId, $senderId);
            $messageIds = $this->insertAttachmentBatch($conversationId, $senderId, $body, $images,
                $storedImagePaths, false, $replyToMessageId);
            foreach ($recipients as $recipient) $this->notifyRecipient(
                $recipient,
                $conversationId,
                $messageIds[0],
                $this->batchPreview($body, count($images)),
                $actor,
                $images !== [], $conversation['group_name']
            );
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            foreach ($storedImagePaths as $path) if (is_file($path)) @unlink($path);
            throw $throwable;
        }

        return [
            'message_id' => $messageIds[0],
            'message_ids' => $messageIds,
            'data' => $this->conversation($conversationId, $senderId),
        ];
    }

    public function markRead(int $conversationId, int $userId): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        $maximum = $this->db->prepare(
            'SELECT COALESCE(MAX(id), 0) FROM hub_private_messages WHERE conversation_id = ?'
        );
        $maximum->execute([$conversationId]);
        $messageId = (int) $maximum->fetchColumn();
        if ($messageId > 0) {
            $this->db->beginTransaction();
            try {
                $statement = $this->db->prepare(
                    'UPDATE hub_message_participants
                     SET last_read_message_id = CASE
                            WHEN last_read_message_id IS NULL OR last_read_message_id < ? THEN ?
                            ELSE last_read_message_id
                         END,
                         last_read_at = UTC_TIMESTAMP()
                     WHERE conversation_id = ? AND user_id = ?'
                );
                $statement->execute([$messageId, $messageId, $conversationId, $userId]);
                $this->markConversationNotificationsRead($conversationId, $userId);
                $this->notifications->touchUser($userId);
                $this->db->commit();
            } catch (Throwable $throwable) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $throwable;
            }
        }

        return [
            'last_read_message_id' => $messageId,
            'recipient_user_ids' => $conversation['recipient_user_ids'],
            'other_user_id' => (int) $conversation['other_user_id'],
        ] + $this->summary($userId);
    }

    public function clearConversation(int $conversationId, int $userId): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        $maximum = $this->db->prepare(
            'SELECT COALESCE(MAX(id), 0) FROM hub_private_messages WHERE conversation_id = ?'
        );
        $maximum->execute([$conversationId]);
        $messageId = (int) $maximum->fetchColumn();

        $this->db->beginTransaction();
        try {
            $this->clearPresence($conversationId, $userId);
            $this->db->prepare(
                'UPDATE hub_message_participants
                 SET cleared_through_message_id = ?,
                     last_read_message_id = CASE
                        WHEN last_read_message_id IS NULL OR last_read_message_id < ? THEN ?
                        ELSE last_read_message_id
                     END,
                     last_read_at = UTC_TIMESTAMP()
                 WHERE conversation_id = ? AND user_id = ?'
            )->execute([$messageId, $messageId, $messageId, $conversationId, $userId]);
            $this->markConversationNotificationsRead($conversationId, $userId);
            $this->notifications->touchUser($userId);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'cleared_through_message_id' => $messageId,
            'other_user_id' => (int) $conversation['other_user_id'],
        ] + $this->summary($userId);
    }

    public function deleteConversation(int $conversationId, int $userId): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        $maximum = $this->db->prepare(
            'SELECT COALESCE(MAX(id), 0) FROM hub_private_messages WHERE conversation_id = ?'
        );
        $maximum->execute([$conversationId]);
        $messageId = (int) $maximum->fetchColumn();

        $this->db->beginTransaction();
        try {
            $this->clearPresence($conversationId, $userId);
            $this->db->prepare(
                'UPDATE hub_message_participants
                 SET cleared_through_message_id = ?,
                     deleted_through_message_id = ?,
                     last_read_message_id = CASE
                        WHEN last_read_message_id IS NULL OR last_read_message_id < ? THEN ?
                        ELSE last_read_message_id
                     END,
                     last_read_at = UTC_TIMESTAMP()
                 WHERE conversation_id = ? AND user_id = ?'
            )->execute([$messageId, $messageId, $messageId, $messageId, $conversationId, $userId]);
            $this->markConversationNotificationsRead($conversationId, $userId);
            $this->notifications->touchUser($userId);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        return [
            'deleted_through_message_id' => $messageId,
            'other_user_id' => (int) $conversation['other_user_id'],
        ] + $this->summary($userId);
    }

    public function setTyping(int $conversationId, int $userId, bool $isTyping): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        if ($isTyping && (!$conversation['other_active'] || $conversation['blocked_by_me'] || $conversation['blocked_for_me'])) {
            throw new InvalidArgumentException('This person is not currently receiving messages');
        }

        if ($isTyping) {
            $this->db->prepare(
                'INSERT INTO hub_message_presence (conversation_id, user_id, is_typing, updated_at)
                 VALUES (?, ?, 1, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE is_typing = 1, updated_at = UTC_TIMESTAMP()'
            )->execute([$conversationId, $userId]);
        } else {
            $this->clearTyping($conversationId, $userId);
        }

        return [
            'conversation_id' => $conversationId,
            'is_typing' => $isTyping,
            'recipient_user_ids' => $conversation['recipient_user_ids'],
            'other_user_id' => (int) $conversation['other_user_id'],
        ];
    }

    public function setViewing(int $conversationId, int $userId, bool $isViewing): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        if ($isViewing) {
            $this->db->prepare(
                'INSERT INTO hub_message_presence (conversation_id, user_id, is_typing, updated_at)
                 VALUES (?, ?, 0, UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE updated_at = UTC_TIMESTAMP()'
            )->execute([$conversationId, $userId]);
        } else {
            $this->clearPresence($conversationId, $userId);
        }

        return [
            'conversation_id' => $conversationId,
            'is_viewing' => $isViewing,
            'other_user_id' => (int) $conversation['other_user_id'],
        ];
    }

    public function setBlock(int $conversationId, int $userId, bool $blocked): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        if ($conversation['is_group']) throw new InvalidArgumentException('Block people from their individual private chat, not the whole group.');
        $otherUserId = (int) $conversation['other_user_id'];
        $this->db->beginTransaction();
        try {
            $this->lockUserPair($userId, $otherUserId);
            if ($blocked) {
                $this->db->prepare(
                    'INSERT IGNORE INTO hub_message_blocks (blocker_user_id, blocked_user_id) VALUES (?, ?)'
                )->execute([$userId, $otherUserId]);
                $this->clearTyping($conversationId, $userId);
                $this->clearTyping($conversationId, $otherUserId);
            } else {
                $this->db->prepare(
                    'DELETE FROM hub_message_blocks WHERE blocker_user_id = ? AND blocked_user_id = ?'
                )->execute([$userId, $otherUserId]);
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
        return ['other_user_id' => $otherUserId, 'data' => $this->conversation($conversationId, $userId)];
    }

    public function setLike(int $conversationId, int $messageId, int $userId, bool $liked): array
    {
        $conversation = $this->conversationMeta($conversationId, $userId);
        $this->visibleMessage($conversationId, $messageId, $conversation);
        if ($liked) {
            $this->db->prepare(
                'INSERT IGNORE INTO hub_private_message_likes (message_id, user_id) VALUES (?, ?)'
            )->execute([$messageId, $userId]);
        } else {
            $this->db->prepare(
                'DELETE FROM hub_private_message_likes WHERE message_id = ? AND user_id = ?'
            )->execute([$messageId, $userId]);
        }
        return ['other_user_id' => (int) $conversation['other_user_id'], 'data' => $this->conversation($conversationId, $userId)];
    }

    public function reportMessage(int $conversationId, int $messageId, int $userId, string $rawReason): array
    {
        $reason = trim($rawReason);
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 1000) {
            throw new InvalidArgumentException('Please describe the concern in 3 to 1,000 characters.');
        }
        $conversation = $this->conversationMeta($conversationId, $userId);
        $message = $this->visibleMessage($conversationId, $messageId, $conversation);
        if ((int) $message['sender_user_id'] === $userId) {
            throw new InvalidArgumentException('You cannot report your own message.');
        }
        $snapshot = trim((string) $message['body']);
        if (!empty($message['attachment_name'])) {
            $snapshot .= ($snapshot === '' ? '' : "\n") . '[Attachment: ' . $message['attachment_name'] . ']';
        }
        $this->db->beginTransaction();
        try {
            $statement = $this->db->prepare(
                'INSERT IGNORE INTO hub_private_message_reports
                 (conversation_id, message_id, reporter_user_id, sender_user_id, message_snapshot, reason)
                 VALUES (?, ?, ?, ?, ?, ?)'
            );
            $statement->execute([$conversationId, $messageId, $userId, $message['sender_user_id'], $snapshot, $reason]);
            $created = $statement->rowCount() > 0;
            if ($created) {
                $admins = $this->db->query("SELECT id FROM users WHERE active = 1 AND position = 'Administrator'")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($admins as $adminId) {
                    if ((int) $adminId === $userId) continue;
                    $this->notifications->create(
                        (int) $adminId,
                        'private_message_report',
                        'Private message reported',
                        'A private message needs review.',
                        '/messages?reports=1',
                        $userId
                    );
                }
            }
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $throwable;
        }
        return ['created' => $created, 'data' => $this->conversation($conversationId, $userId)];
    }

    public function openReportCount(array $actor): int
    {
        $this->assertAdministrator($actor);
        return (int) $this->db->query("SELECT COUNT(*) FROM hub_private_message_reports WHERE status = 'open'")->fetchColumn();
    }

    public function reportsForAdmin(array $actor): array
    {
        $this->assertAdministrator($actor);
        $rows = $this->db->query(
            "SELECT report.id, report.conversation_id, report.message_id, report.message_snapshot,
                    report.reason, report.status,
                    DATE_FORMAT(report.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    COALESCE(NULLIF(reporter.display_name, ''), reporter.username) AS reporter_name,
                    COALESCE(NULLIF(sender.display_name, ''), sender.username, 'Former user') AS sender_name
             FROM hub_private_message_reports report
             JOIN users reporter ON reporter.id = report.reporter_user_id
             LEFT JOIN users sender ON sender.id = report.sender_user_id
             WHERE report.status = 'open'
             ORDER BY report.created_at DESC, report.id DESC
             LIMIT 100"
        )->fetchAll();
        foreach ($rows as &$row) {
            foreach (['id', 'conversation_id', 'message_id'] as $key) $row[$key] = (int) $row[$key];
        }
        unset($row);
        return $rows;
    }

    public function reviewReport(int $reportId, array $actor): array
    {
        $this->assertAdministrator($actor);
        $statement = $this->db->prepare(
            "UPDATE hub_private_message_reports
             SET status = 'reviewed', reviewed_by_user_id = ?, reviewed_at = UTC_TIMESTAMP()
             WHERE id = ? AND status = 'open'"
        );
        $statement->execute([(int) $actor['id'], $reportId]);
        if ($statement->rowCount() === 0) throw new InvalidArgumentException('This report is no longer awaiting review.');
        return ['open_count' => $this->openReportCount($actor)];
    }

    private function assertAdministrator(array $actor): void
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only Administrators can review private message reports.');
        }
    }

    private function visibleMessage(int $conversationId, int $messageId, array $conversation): array
    {
        $statement = $this->db->prepare(
            'SELECT message.id, message.sender_user_id, message.body, image.original_name AS attachment_name
             FROM hub_private_messages message
             LEFT JOIN hub_private_message_images image ON image.message_id = message.id
             WHERE message.id = ? AND message.conversation_id = ?
               AND message.id > ? AND message.deleted_at IS NULL AND message.system_event IS NULL LIMIT 1'
        );
        $statement->execute([$messageId, $conversationId, (int) ($conversation['cleared_through_message_id'] ?? 0)]);
        $message = $statement->fetch();
        if (!$message) throw new InvalidArgumentException('That message is no longer available.');
        return $message;
    }

    private function lockUserPair(int $firstUserId, int $secondUserId): void
    {
        $this->lockUsers([$firstUserId, $secondUserId]);
    }

    private function lockUsers(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $this->db->prepare("SELECT id FROM users WHERE id IN ($placeholders) ORDER BY id FOR UPDATE")->execute($ids);
    }

    private function assertCanDeliver(int $senderId, int $recipientId): void
    {
        $statement = $this->db->prepare(
            'SELECT 1 FROM hub_message_blocks
             WHERE (blocker_user_id = ? AND blocked_user_id = ?)
                OR (blocker_user_id = ? AND blocked_user_id = ?)
             LIMIT 1'
        );
        $statement->execute([$senderId, $recipientId, $recipientId, $senderId]);
        if ($statement->fetchColumn()) {
            throw new InvalidArgumentException('This person is not currently receiving messages');
        }
    }

    public function imageForUser(int $imageId, int $userId): array
    {
        $statement = $this->db->prepare(
            'SELECT image.id, image.storage_name, image.original_name, image.mime_type,
                    image.byte_size, image.expires_at, image.purged_at
             FROM hub_private_message_images image
             JOIN hub_private_messages message ON message.id = image.message_id
             JOIN hub_message_participants participant
               ON participant.conversation_id = message.conversation_id AND participant.user_id = ?
             WHERE image.id = ? AND message.deleted_at IS NULL AND participant.left_at IS NULL
               AND message.id > GREATEST(COALESCE(participant.cleared_through_message_id, 0), COALESCE(participant.deleted_through_message_id, 0))
             LIMIT 1'
        );
        $statement->execute([$userId, $imageId]);
        $image = $statement->fetch();
        if (!$image) {
            throw new InvalidArgumentException('That private attachment is not available to your account.');
        }

        $expired = !empty($image['purged_at'])
            || strtotime((string) $image['expires_at'] . ' UTC') <= time();
        if ($expired) {
            if (empty($image['purged_at'])) {
                $this->purgeImageRecord($image);
            }
            throw new InvalidArgumentException('That attachment has expired and has been removed.');
        }

        $path = $this->imagePath((string) $image['storage_name']);
        if ($path === null || !is_file($path) || !is_readable($path)) {
            $this->markImagePurged((int) $image['id']);
            throw new InvalidArgumentException('That attachment is no longer available.');
        }

        return [
            'id' => (int) $image['id'],
            'path' => $path,
            'original_name' => (string) $image['original_name'],
            'mime_type' => (string) $image['mime_type'],
            'byte_size' => (int) $image['byte_size'],
        ];
    }

    public function purgeExpiredImages(int $limit = 500): int
    {
        $limit = max(1, min(2000, $limit));
        $records = $this->db->query(
            'SELECT id, storage_name
             FROM hub_private_message_images
             WHERE purged_at IS NULL AND expires_at <= UTC_TIMESTAMP()
             ORDER BY expires_at, id
             LIMIT ' . $limit
        )->fetchAll();

        $purged = 0;
        foreach ($records as $record) {
            if ($this->purgeImageRecord($record)) {
                $purged++;
            }
        }
        return $purged;
    }

    public function imageStorageSummary(): array
    {
        return $this->attachmentStorage()->summary();
    }

    public function purgeAllImages(array $actor): array
    {
        return $this->attachmentStorage()->purgeAll($actor);
    }

    private function attachmentStorage(): AttachmentStorage
    {
        return new AttachmentStorage($this->db, $this->imageStoragePath, AttachmentStorage::MESSAGES);
    }

    public function deleteMessage(int $conversationId, int $messageId, int $userId): array
    {
        return ['message_id' => $messageId] + $this->deleteMessages($conversationId, [$messageId], $userId);
    }

    private function deleteMessages(int $conversationId, array $messageIds, int $userId, array $tokens = []): array
    {
        if (!$this->allowDelete) throw new InvalidArgumentException('Message deletion has been turned off in Site Settings.');
        $this->db->beginTransaction();
        try {
            $this->lockConversation($conversationId);
            $conversation = $this->conversationMeta($conversationId, $userId);
            $messages = $this->selectedMessages($conversationId, $messageIds, $conversation, $tokens);
            foreach ($messages as $message) {
                if ((int) ($message['sender_user_id'] ?? 0) !== $userId) throw new InvalidArgumentException('You can only delete messages that you sent. Nothing was changed.');
            }
            $marks = implode(',', array_fill(0, count($messageIds), '?'));
            $this->db->prepare(
                "UPDATE hub_private_messages
                 SET body = '', deleted_at = UTC_TIMESTAMP(), deleted_by_user_id = ?
                 WHERE id IN ($marks) AND conversation_id = ? AND sender_user_id = ? AND deleted_at IS NULL"
            )->execute([$userId, ...$messageIds, $conversationId, $userId]);
            $this->db->prepare(
                'UPDATE hub_message_conversations SET updated_at = UTC_TIMESTAMP() WHERE id = ?'
            )->execute([$conversationId]);
            foreach ($messages as $message) {
                $preview = $this->messagePreview((string) $message['body'], (bool) $message['has_image']);
                $this->updateNotificationPreview($conversation, $userId, $message, $preview, 'This message was deleted by its sender.', false);
            }
            foreach ($conversation['recipient_user_ids'] as $recipientId) $this->notifications->touchUser($recipientId);
            $this->db->commit();
        } catch (Throwable $throwable) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $throwable;
        }

        foreach ($messageIds as $messageId) try {
            $this->purgeImageForMessage($messageId);
        } catch (Throwable $throwable) {
            // The deleted message can no longer serve its image. Leave an
            // unpurged row for the expiry cleanup to retry rather than failing
            // an otherwise successful delete action.
            error_log('Could not immediately purge private message image: ' . $throwable->getMessage());
        }

        return [
            'message_ids' => $messageIds,
            'deleted_count' => count($messageIds),
            'other_user_id' => (int) $conversation['other_user_id'],
            'data' => $this->conversation($conversationId, $userId),
        ];
    }

    public function editMessage(int $conversationId, int $messageId, int $userId, string $rawBody): array
    {
        if (!$this->allowEdit) throw new InvalidArgumentException('Message editing has been turned off in Site Settings.');
        $conversation = $this->conversationMeta($conversationId, $userId);
        $statement = $this->db->prepare(
            'SELECT message.id, message.sender_user_id, message.body, message.deleted_at, message.created_at, message.system_event,
                    image.id IS NOT NULL AS has_image
             FROM hub_private_messages message
             LEFT JOIN hub_private_message_images image ON image.message_id = message.id
             WHERE message.id = ? AND message.conversation_id = ? AND message.id > ?
             LIMIT 1'
        );
        $statement->execute([$messageId, $conversationId, (int) ($conversation['cleared_through_message_id'] ?? 0)]);
        $message = $statement->fetch();
        if (!$message) {
            throw new InvalidArgumentException('That message could not be found in this conversation.');
        }
        if ($message['system_event'] !== null) throw new InvalidArgumentException('System notices cannot be edited.');
        if ((int) ($message['sender_user_id'] ?? 0) !== $userId) {
            throw new InvalidArgumentException('You can only edit messages that you sent.');
        }
        if (!empty($message['deleted_at'])) {
            throw new InvalidArgumentException('A deleted message cannot be edited.');
        }

        $hasImage = (bool) $message['has_image'];
        $body = $this->normaliseBody($rawBody, $hasImage);
        $changed = $body !== (string) $message['body'];
        if ($changed) {
            $oldPreview = $this->messagePreview((string) $message['body'], $hasImage);
            $newPreview = $this->messagePreview($body, $hasImage);
            $this->db->beginTransaction();
            try {
                $this->db->prepare(
                    'UPDATE hub_private_messages
                     SET body = ?, edited_at = UTC_TIMESTAMP()
                     WHERE id = ? AND conversation_id = ? AND sender_user_id = ? AND deleted_at IS NULL'
                )->execute([$body, $messageId, $conversationId, $userId]);
                $this->updateNotificationPreview($conversation, $userId, $message, $oldPreview, $newPreview);
                $this->db->commit();
            } catch (Throwable $throwable) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $throwable;
            }
        }

        return [
            'message_id' => $messageId,
            'changed' => $changed,
            'other_user_id' => (int) $conversation['other_user_id'],
            'data' => $this->conversation($conversationId, $userId),
        ];
    }

    private function conversationMeta(int $conversationId, int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT c.id, c.group_name, c.created_by_user_id,
                    DATE_FORMAT(c.closed_at, '%Y-%m-%dT%H:%i:%sZ') AS closed_at,
                    DATE_FORMAT(c.created_at, '%Y-%m-%dT%H:%i:%sZ') AS created_at,
                    DATE_FORMAT(c.updated_at, '%Y-%m-%dT%H:%i:%sZ') AS updated_at,
                    me.last_read_message_id,
                    me.cleared_through_message_id,
                    me.deleted_through_message_id,
                    other_participant.last_read_message_id AS other_last_read_message_id,
                    EXISTS(
                        SELECT 1 FROM hub_message_presence presence
                        WHERE presence.conversation_id = c.id
                          AND presence.user_id = other_user.id
                          AND presence.is_typing = 1
                          AND presence.updated_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 SECOND)
                    ) AS other_typing,
                    other_user.id AS other_user_id,
                    other_user.username AS other_username,
                    COALESCE(NULLIF(other_user.display_name, ''), other_user.username) AS other_name,
                    COALESCE(other_user.initials, '') AS other_initials,
                    COALESCE(other_user.avatar_colour, '') AS other_avatar_colour,
                    other_user.position AS other_position,
                    (other_user.active = 1 AND (other_user.position <> 'Observer' OR EXISTS (
                        SELECT 1 FROM hub_observer_module_access observer_access
                        WHERE observer_access.user_id = other_user.id AND observer_access.module_key = 'messages'
                    ))) AS other_active,
                    EXISTS(SELECT 1 FROM hub_message_blocks block_me
                           WHERE block_me.blocker_user_id = me.user_id AND block_me.blocked_user_id = other_user.id) AS blocked_by_me,
                    EXISTS(SELECT 1 FROM hub_message_blocks block_other
                           WHERE block_other.blocker_user_id = other_user.id AND block_other.blocked_user_id = me.user_id) AS blocked_for_me
             FROM hub_message_conversations c
             JOIN hub_message_participants me
               ON me.conversation_id = c.id AND me.user_id = ? AND me.left_at IS NULL
             LEFT JOIN hub_message_participants other_participant
               ON other_participant.conversation_id = c.id AND other_participant.user_id = (
                   SELECT MIN(peer.user_id) FROM hub_message_participants peer
                   WHERE peer.conversation_id = c.id AND peer.user_id <> me.user_id AND peer.left_at IS NULL)
             LEFT JOIN users other_user ON other_user.id = other_participant.user_id
             WHERE c.id = ?
             LIMIT 1"
        );
        $statement->execute([$userId, $conversationId]);
        $conversation = $statement->fetch();
        if (!$conversation) {
            throw new InvalidArgumentException('That private conversation is not available to your account.');
        }
        $conversation = $this->decorateConversations([$conversation], $userId)[0];
        $status = $this->presence?->statusesFor($userId, [(int) $conversation['other_user_id']])[0] ?? [];
        $conversation['other_online'] = (bool) ($status['online'] ?? false);
        $conversation['other_online_for'] = (int) ($status['expires_in'] ?? 0);
        return $conversation;
    }

    private function directConversationId(int $leftUserId, int $rightUserId): int
    {
        $ids = [$leftUserId, $rightUserId];
        sort($ids, SORT_NUMERIC);
        $key = $ids[0] . ':' . $ids[1];
        $statement = $this->db->prepare(
            'INSERT INTO hub_message_conversations (direct_key, created_by_user_id)
             VALUES (?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)'
        );
        $statement->execute([$key, $leftUserId]);
        return (int) $this->db->lastInsertId();
    }

    private function assertCanStart(array $actor): void
    {
        if (!ObserverAccess::canMessageAction($actor, 'start') || !ObserverAccess::canMessageAction($actor, 'send')) {
            throw new InvalidArgumentException('This account cannot start private conversations.');
        }
    }

    private function recipientIds(array $raw, int $senderId, int $limit = 45): array
    {
        $ids = [];
        foreach ($raw as $id) {
            if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int) $id < 1) throw new InvalidArgumentException('Choose valid recipients.');
            if ((int) $id === $senderId) throw new InvalidArgumentException('Choose somebody else to message.');
            $ids[(int) $id] = (int) $id;
        }
        if ($ids === []) throw new InvalidArgumentException('Choose at least one recipient.');
        if (count($ids) > $limit) throw new InvalidArgumentException('Select up to ' . $limit . ' recipients at once.');
        return array_values($ids);
    }

    private function groupName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 100) throw new InvalidArgumentException('Enter a group name of 1 to 100 characters.');
        return $name;
    }

    private function assertRecipients(int $senderId, array $ids): void
    {
        foreach ($ids as $id) {
            $user = $this->activeUser($id);
            if ($user['position'] === 'Observer' && !$this->observerCanReceive($id)) throw new InvalidArgumentException('This Observer cannot receive private messages right now.');
            $this->assertCanDeliver($senderId, $id);
        }
    }

    private function lockConversation(int $id): void
    {
        $this->db->prepare('SELECT id FROM hub_message_conversations WHERE id = ? FOR UPDATE')->execute([$id]);
    }

    private function deliveryRecipients(array $conversation, int $senderId): array
    {
        if (!empty($conversation['is_closed'])) throw new InvalidArgumentException('This group is closed. No new messages can be sent.');
        $ids = [];
        foreach ($conversation['members'] as $member) {
            if ((int) $member['id'] === $senderId || !$member['active']) continue;
            $ids[] = (int) $member['id'];
        }
        if ($ids === []) throw new InvalidArgumentException('No other active members can receive messages in this conversation.');
        $this->lockUsers([$senderId, ...$ids]);
        $this->assertRecipients($senderId, $ids);
        return $ids;
    }

    /** Batch-load members once, never multiply inbox/search rows by group size. */
    private function decorateConversations(array $rows, int $userId): array
    {
        if ($rows === []) return [];
        $ids = array_column($rows, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $query = $this->db->prepare("SELECT p.conversation_id, p.last_read_message_id,
            u.id, u.username, COALESCE(NULLIF(u.display_name, ''), u.username) AS display_name,
            u.initials, u.avatar_colour, u.position,
            (u.active = 1 AND (u.position <> 'Observer' OR EXISTS (SELECT 1 FROM hub_observer_module_access a
                WHERE a.user_id = u.id AND a.module_key = 'messages'))) AS active,
            EXISTS(SELECT 1 FROM hub_message_presence presence WHERE presence.conversation_id = p.conversation_id
                AND presence.user_id = u.id AND presence.is_typing = 1
                AND presence.updated_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 SECOND)) AS is_typing,
            EXISTS(SELECT 1 FROM hub_message_blocks b WHERE
                (b.blocker_user_id = ? AND b.blocked_user_id = u.id) OR
                (b.blocker_user_id = u.id AND b.blocked_user_id = ?)) AS blocked
            FROM hub_message_participants p JOIN users u ON u.id = p.user_id
            WHERE p.conversation_id IN ($marks) AND p.left_at IS NULL ORDER BY u.id");
        $query->execute([$userId, $userId, ...$ids]);
        $members = [];
        foreach ($query->fetchAll() as $member) {
            $member['id'] = (int) $member['id'];
            $member['last_read_message_id'] = (int) ($member['last_read_message_id'] ?? 0);
            foreach (['active', 'is_typing', 'blocked'] as $key) $member[$key] = (bool) $member[$key];
            $members[(int) $member['conversation_id']][] = $member;
        }
        return array_map(function (array $row) use ($members, $userId): array {
            $row['members'] = $members[(int) $row['id']] ?? [];
            $row['is_group'] = $row['group_name'] !== null;
            $row['is_closed'] = $row['is_group'] && !empty($row['closed_at']);
            $row['member_count'] = count($row['members']);
            $others = array_values(array_filter($row['members'], static fn (array $m): bool => $m['id'] !== $userId));
            $row['recipient_user_ids'] = array_column($others, 'id');
            if ($row['is_group']) {
                // Account deletion must not leave remaining members with an ownerless group.
                if ($row['created_by_user_id'] === null) $row['created_by_user_id'] = $row['members'][0]['id'] ?? null;
                $row['other_name'] = $row['group_name'];
                $row['other_username'] = '';
                $row['other_user_id'] = 0;
                $row['other_initials'] = 'GR';
                $row['other_avatar_colour'] = '#305779';
                $row['other_position'] = $row['member_count'] . ' members';
                $row['other_active'] = count(array_filter($others, static fn (array $m): bool => $m['active'])) > 0;
                if ($row['is_closed']) $row['other_active'] = false;
                $row['blocked_by_me'] = false;
                $row['blocked_for_me'] = count(array_filter($others, static fn (array $m): bool => $m['blocked'])) > 0;
                $row['other_typing'] = count(array_filter($others, static fn (array $m): bool => $m['is_typing'] && $m['active'] && !$m['blocked'])) > 0;
                $row['other_last_read_message_id'] = $others === [] ? 0 : min(array_column($others, 'last_read_message_id'));
            }
            return $this->normaliseConversation($row);
        }, $rows);
    }

    private function ensureParticipant(int $conversationId, int $userId): void
    {
        $this->db->prepare(
            'INSERT IGNORE INTO hub_message_participants (conversation_id, user_id) VALUES (?, ?)'
        )->execute([$conversationId, $userId]);
    }

    /** Immutable, server-authored notices use the same ordering and membership fences as messages. */
    private function insertGroupEvent(int $conversationId, int $actorId, string $event, string $body): int
    {
        $this->db->prepare('INSERT INTO hub_private_messages (conversation_id, sender_user_id, body, system_event) VALUES (?, ?, ?, ?)')
            ->execute([$conversationId, $actorId, $body, $event]);
        $id = (int) $this->db->lastInsertId();
        $this->db->prepare('UPDATE hub_message_conversations SET updated_at = UTC_TIMESTAMP() WHERE id = ?')->execute([$conversationId]);
        return $id;
    }

    private function groupMemberName(int $userId): string
    {
        $query = $this->db->prepare("SELECT COALESCE(NULLIF(display_name, ''), username) FROM users WHERE id = ?");
        $query->execute([$userId]);
        return (string) ($query->fetchColumn() ?: 'Former user');
    }

    private function insertMessage(
        int $conversationId,
        int $senderId,
        string $body,
        ?int $replyToMessageId = null
    ): int
    {
        $statement = $this->db->prepare(
            'INSERT INTO hub_private_messages (conversation_id, sender_user_id, reply_to_message_id, body)
             VALUES (?, ?, ?, ?)'
        );
        $statement->execute([$conversationId, $senderId, $replyToMessageId, $body]);
        $messageId = (int) $this->db->lastInsertId();
        $this->db->prepare(
            'UPDATE hub_message_conversations SET updated_at = UTC_TIMESTAMP() WHERE id = ?'
        )->execute([$conversationId]);
        $this->db->prepare(
            'UPDATE hub_message_participants
             SET last_read_message_id = ?, last_read_at = UTC_TIMESTAMP()
             WHERE conversation_id = ? AND user_id = ?'
        )->execute([$messageId, $conversationId, $senderId]);
        return $messageId;
    }

    private function replyTargetId(int $conversationId, ?int $messageId): ?int
    {
        if ($messageId === null || $messageId <= 0) {
            return null;
        }
        $statement = $this->db->prepare(
            'SELECT id
             FROM hub_private_messages
             WHERE id = ? AND conversation_id = ? AND deleted_at IS NULL AND system_event IS NULL
             LIMIT 1'
        );
        $statement->execute([$messageId, $conversationId]);
        if (!$statement->fetchColumn()) {
            throw new InvalidArgumentException('That message is no longer available to reply to.');
        }
        return $messageId;
    }

    private function clearTyping(int $conversationId, int $userId): void
    {
        $this->db->prepare(
            'UPDATE hub_message_presence
             SET is_typing = 0, updated_at = UTC_TIMESTAMP()
             WHERE conversation_id = ? AND user_id = ?'
        )->execute([$conversationId, $userId]);
    }

    private function clearPresence(int $conversationId, int $userId): void
    {
        $this->db->prepare(
            'DELETE FROM hub_message_presence WHERE conversation_id = ? AND user_id = ?'
        )->execute([$conversationId, $userId]);
    }

    private function conversationNotificationLink(int $conversationId, ?int $messageId = null): string
    {
        $link = '/messages?conversation=' . $conversationId;
        return $messageId === null ? $link : $link . '&message=' . $messageId;
    }

    private function conversationNotificationLinks(int $conversationId): array
    {
        $link = $this->conversationNotificationLink($conversationId);
        return [$link, $link . '&message=%'];
    }

    private function markConversationNotificationsRead(int $conversationId, int $userId): void
    {
        $this->db->prepare(
            "UPDATE hub_notifications SET is_read = 1, read_at = COALESCE(read_at, UTC_TIMESTAMP())
             WHERE user_id = ? AND type = 'private_message' AND (link_url = ? OR link_url LIKE ?) AND is_read = 0"
        )->execute([$userId, ...$this->conversationNotificationLinks($conversationId)]);
    }

    private function notifyRecipient(
        int $recipientId,
        int $conversationId,
        ?int $messageId,
        string $body,
        array $actor,
        bool $hasImage = false,
        ?string $groupName = null
    ): void
    {
        $sender = trim((string) (($actor['display_name'] ?? '') ?: ($actor['username'] ?? 'A colleague')));
        $preview = $this->messagePreview($body, $hasImage);
        $link = $this->conversationNotificationLink($conversationId, $messageId);
        $viewing = $this->db->prepare(
            'SELECT 1
             FROM hub_message_presence
             WHERE conversation_id = ? AND user_id = ?
               AND updated_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 35 SECOND)
             LIMIT 1'
        );
        $viewing->execute([$conversationId, $recipientId]);
        if ($viewing->fetchColumn()) {
            $this->notifications->touchUser($recipientId);
            return;
        }

        $title = mb_substr($groupName === null ? 'New private message from ' . $sender : $sender . ' in ' . $groupName, 0, 180);
        $latestPreview = mb_substr($preview, 0, 220);
        $existing = $this->db->prepare(
            "SELECT id FROM hub_notifications
             WHERE user_id = ? AND type = 'private_message' AND (link_url = ? OR link_url LIKE ?) AND is_read = 0
             ORDER BY id DESC LIMIT 1"
        );
        $existing->execute([$recipientId, ...$this->conversationNotificationLinks($conversationId)]);
        $existingId = (int) ($existing->fetchColumn() ?: 0);
        if ($existingId > 0) {
            $this->db->prepare(
                'UPDATE hub_notifications
                 SET title = ?, message = ?, link_url = ?, actor_user_id = ?, created_at = UTC_TIMESTAMP()
                 WHERE id = ? AND user_id = ?'
            )->execute([
                $title,
                $latestPreview,
                $link,
                (int) ($actor['id'] ?? 0) ?: null,
                $existingId,
                $recipientId,
            ]);
            $this->notifications->touchUser($recipientId);
            return;
        }

        $this->notifications->create(
            $recipientId,
            'private_message',
            $title,
            $latestPreview,
            $link,
            (int) ($actor['id'] ?? 0) ?: null
        );
    }

    /** The same edit/delete notification behaviour for direct and group recipients. */
    private function updateNotificationPreview(array $conversation, int $senderId, array $message, string $old, string $new, bool $touch = true): void
    {
        $conversationId = (int) $conversation['id'];
        $statement = $this->db->prepare("UPDATE hub_notifications SET message = ?
            WHERE user_id = ? AND actor_user_id = ? AND type = 'private_message'
              AND (link_url = ? OR (link_url = ? AND message = ?
                AND created_at BETWEEN DATE_SUB(?, INTERVAL 5 SECOND) AND DATE_ADD(?, INTERVAL 5 SECOND)))
            ORDER BY id DESC LIMIT 1");
        foreach ($conversation['recipient_user_ids'] as $id) {
            $statement->execute([mb_substr($new, 0, 220), $id, $senderId,
                $this->conversationNotificationLink($conversationId, (int) $message['id']), $this->conversationNotificationLink($conversationId),
                mb_substr($old, 0, 220), $message['created_at'], $message['created_at']]);
            if ($touch) $this->notifications->touchUser($id);
        }
    }

    private function messagePreview(string $body, bool $hasImage): string
    {
        $preview = preg_replace('/\s+/u', ' ', trim($body)) ?: trim($body);
        return $preview !== '' ? $preview : ($hasImage ? 'Sent an attachment' : '');
    }

    private function normaliseBody(string $rawBody, bool $allowEmpty = false): string
    {
        $body = trim(str_replace("\0", '', $rawBody));
        if ($body === '' && !$allowEmpty) {
            throw new InvalidArgumentException('Write a message before sending it.');
        }
        if (mb_strlen($body) > 4000) {
            throw new InvalidArgumentException('Keep each message under 4,000 characters.');
        }
        return $body;
    }

    private function batchPreview(string $body, int $attachmentCount): string
    {
        return $body !== '' || $attachmentCount < 2 ? $body : 'Sent ' . $attachmentCount . ' attachments';
    }

    private function normaliseAttachmentUploads(?array $upload): array
    {
        $uploads = AttachmentFile::uploads($upload);
        if ($uploads === []) return [];
        if (!$this->imageUploadsEnabled) {
            throw new InvalidArgumentException('Private message attachments are currently disabled.');
        }
        if (count($uploads) > self::MAX_FILES) throw new InvalidArgumentException('Select up to 10 attachments at once.');
        $images = [];
        $total = 0;
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->imageLifetimeSeconds);
        foreach ($uploads as $file) {
            $image = AttachmentFile::prepare($file, $this->imageMaxBytes, true);
            $total += $image['byte_size'];
            if ($total > self::MAX_IMAGE_BYTES) throw new InvalidArgumentException('Choose attachments totalling no more than 30 MB.');
            $images[] = $image + ['expires_at' => $expiresAt];
        }
        return $images;
    }

    /** Keep the established per-file chat previews; the whole selection shares one transaction. */
    private function insertAttachmentBatch(int $conversationId, int $senderId, string $body, array $images,
        array &$storedPaths, bool $preserveUploads = false, ?int $replyToMessageId = null): array
    {
        $ids = [];
        foreach ($images === [] ? [null] : $images as $index => $image) {
            $messageId = $this->insertMessage($conversationId, $senderId, $index === 0 ? $body : '', $replyToMessageId);
            if ($image !== null) $storedPaths[] = $this->storeImage($messageId, $image, $preserveUploads);
            $ids[] = $messageId;
        }
        return $ids;
    }

    private function storeImage(int $messageId, array $image, bool $preserveUpload = false): string
    {
        $this->ensureImageStorage();
        // Separate files keep deletion/expiry in one private chat from affecting another.
        if ($preserveUpload) {
            $image['storage_name'] = bin2hex(random_bytes(24)) . '.' . pathinfo($image['storage_name'], PATHINFO_EXTENSION);
        }
        $path = $this->imagePath((string) $image['storage_name']);
        if ($path === null) {
            throw new RuntimeException('The private attachment filename was not safe.');
        }
        $stored = $preserveUpload
            ? copy((string) $image['temporary_path'], $path)
            : move_uploaded_file((string) $image['temporary_path'], $path);
        if (!$stored) {
            if (is_file($path)) @unlink($path);
            throw new RuntimeException('The private attachment could not be stored.');
        }
        @chmod($path, 0600);

        try {
            $this->db->prepare(
                'INSERT INTO hub_private_message_images
                    (message_id, storage_name, original_name, mime_type, byte_size, width, height, expires_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $messageId,
                $image['storage_name'],
                $image['original_name'],
                $image['mime_type'],
                $image['byte_size'],
                $image['width'],
                $image['height'],
                $image['expires_at'],
            ]);
        } catch (Throwable $throwable) {
            @unlink($path);
            throw $throwable;
        }
        return $path;
    }

    private function ensureImageStorage(): void
    {
        AttachmentFile::ensureDirectory($this->imageStoragePath);
    }

    private function imagePath(string $storageName): ?string
    {
        return AttachmentFile::path($this->imageStoragePath, $storageName);
    }

    private function purgeImageForMessage(int $messageId): void
    {
        $statement = $this->db->prepare(
            'SELECT id, storage_name FROM hub_private_message_images WHERE message_id = ? AND purged_at IS NULL LIMIT 1'
        );
        $statement->execute([$messageId]);
        $image = $statement->fetch();
        if ($image) {
            $this->purgeImageRecord($image);
        }
    }

    private function purgeImageRecord(array $image): bool
    {
        $path = $this->imagePath((string) ($image['storage_name'] ?? ''));
        if ($path !== null && is_file($path) && !@unlink($path)) {
            error_log('Could not remove expired private message image: ' . $path);
            return false;
        }
        $this->markImagePurged((int) ($image['id'] ?? 0));
        return true;
    }

    private function markImagePurged(int $imageId): void
    {
        if ($imageId <= 0) {
            return;
        }
        $this->db->prepare(
            'UPDATE hub_private_message_images SET purged_at = COALESCE(purged_at, UTC_TIMESTAMP()) WHERE id = ?'
        )->execute([$imageId]);
    }

    private function assertRateLimit(int $senderId, int $pendingMessages = 1): void
    {
        $statement = $this->db->prepare(
            'SELECT COUNT(*) FROM hub_private_messages
             WHERE sender_user_id = ? AND system_event IS NULL AND created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)'
        );
        $statement->execute([$senderId]);
        if ((int) $statement->fetchColumn() + $pendingMessages > 45) {
            throw new InvalidArgumentException('You are sending messages too quickly. Wait a moment and try again.');
        }
    }

    private function activeUser(int $userId): array
    {
        $statement = $this->db->prepare(
            "SELECT id, username, display_name, COALESCE(initials, '') AS initials,
                    COALESCE(avatar_colour, '') AS avatar_colour, position
             FROM users WHERE id = ? AND active = 1 LIMIT 1"
        );
        $statement->execute([$userId]);
        $user = $statement->fetch();
        if (!$user) {
            throw new InvalidArgumentException('Choose an active ERC account to message.');
        }
        return $user;
    }

    private function observerCanReceive(int $userId): bool
    {
        $statement = $this->db->prepare(
            "SELECT 1 FROM hub_observer_module_access WHERE user_id = ? AND module_key = 'messages' LIMIT 1"
        );
        $statement->execute([$userId]);
        return $statement->fetchColumn() !== false;
    }

    private function normaliseUser(array $user): array
    {
        $user['id'] = (int) $user['id'];
        return $user;
    }

    private function normaliseConversation(array $conversation): array
    {
        foreach (['id', 'other_user_id', 'last_message_id', 'last_sender_user_id', 'last_read_message_id', 'cleared_through_message_id', 'deleted_through_message_id', 'other_last_read_message_id'] as $key) {
            if (array_key_exists($key, $conversation)) {
                $conversation[$key] = $conversation[$key] === null ? null : (int) $conversation[$key];
            }
        }
        if (array_key_exists('unread_count', $conversation)) {
            $conversation['unread_count'] = (int) $conversation['unread_count'];
        }
        if (array_key_exists('other_active', $conversation)) {
            $conversation['other_active'] = (bool) $conversation['other_active'];
        }
        foreach (['blocked_by_me', 'blocked_for_me'] as $key) {
            if (array_key_exists($key, $conversation)) $conversation[$key] = (bool) $conversation[$key];
        }
        if (array_key_exists('other_typing', $conversation)) {
            $conversation['other_typing'] = (bool) $conversation['other_typing'];
        }
        if (array_key_exists('last_message_deleted', $conversation)) {
            $conversation['last_message_deleted'] = (bool) $conversation['last_message_deleted'];
        }
        if (array_key_exists('history_cleared', $conversation)) {
            $conversation['history_cleared'] = (bool) $conversation['history_cleared'];
        }
        return $conversation;
    }
}
