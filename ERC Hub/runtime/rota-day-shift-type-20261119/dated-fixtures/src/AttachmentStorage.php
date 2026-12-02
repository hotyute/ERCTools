<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/AttachmentFile.php';

use InvalidArgumentException;
use PDO;

/** Shared storage accounting and administrator cleanup for the two attachment stores. */
final class AttachmentStorage
{
    public const MESSAGES = 'private_messages';
    public const NOTICES = 'notices';

    // SQL identifiers and removal behaviour are internal, never supplied by a request.
    private const STORES = [
        self::MESSAGES => [
            'table' => 'hub_private_message_images',
            'where' => 'purged_at IS NULL',
            'count_key' => 'image_count',
            'remove' => 'UPDATE hub_private_message_images SET purged_at = UTC_TIMESTAMP() WHERE id = ? AND purged_at IS NULL',
            'audit_action' => 'private_message_images_deleted',
            'audit_target' => 'private_messages.images',
            'audit_count_key' => 'images',
            'label' => 'private-message',
        ],
        self::NOTICES => [
            'table' => 'hub_notice_attachments',
            'where' => '1 = 1',
            'count_key' => 'attachment_count',
            'remove' => 'DELETE FROM hub_notice_attachments WHERE id = ?',
            'audit_action' => 'notice_attachments_deleted',
            'audit_target' => 'notices.attachments',
            'audit_count_key' => 'attachments',
            'label' => 'Notice Board',
        ],
    ];

    private readonly array $store;

    public function __construct(
        private readonly PDO $db,
        private readonly string $storagePath,
        string $module
    ) {
        $this->store = self::STORES[$module] ?? throw new InvalidArgumentException('Unknown attachment store.');
    }

    public function summary(): array
    {
        $table = $this->store['table'];
        $where = $this->store['where'];
        $row = $this->db->query(
            "SELECT COUNT(*) AS attachment_count, COALESCE(SUM(byte_size), 0) AS byte_size
             FROM $table WHERE $where"
        )->fetch() ?: [];
        return [
            $this->store['count_key'] => (int) ($row['attachment_count'] ?? 0),
            'byte_size' => (int) ($row['byte_size'] ?? 0),
        ];
    }

    public function purgeAll(array $actor): array
    {
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new InvalidArgumentException('Only Administrators can delete every ' . $this->store['label'] . ' attachment.');
        }
        $table = $this->store['table'];
        $where = $this->store['where'];
        // Capture existing IDs, so a concurrent new upload is not removed accidentally.
        $records = $this->db->query(
            "SELECT id, storage_name, byte_size FROM $table WHERE $where ORDER BY id"
        )->fetchAll();
        $remove = $this->db->prepare($this->store['remove']);
        $purged = 0;
        $bytes = 0;
        foreach ($records as $record) {
            $path = AttachmentFile::path($this->storagePath, (string) $record['storage_name']);
            if ($path !== null && file_exists($path) && (!is_file($path) || !@unlink($path))) {
                error_log('Could not remove ' . $this->store['label'] . ' attachment: ' . $path);
                continue;
            }
            $remove->execute([(int) $record['id']]);
            if ($remove->rowCount() > 0) {
                $purged++;
                $bytes += (int) $record['byte_size'];
            }
        }
        $result = [
            'purged' => $purged,
            'bytes_released' => $bytes,
            'remaining' => $this->summary(),
        ];
        $this->db->prepare(
            'INSERT INTO hub_site_edit_audit
                (action, target_key, previous_value, new_value, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $this->store['audit_action'],
            $this->store['audit_target'],
            json_encode([$this->store['audit_count_key'] => count($records), 'bytes' => array_sum(array_column($records, 'byte_size'))], JSON_UNESCAPED_SLASHES),
            json_encode($result, JSON_UNESCAPED_SLASHES),
            (int) ($actor['id'] ?? 0) ?: null,
            (string) ($actor['username'] ?? 'administrator'),
        ]);
        return $result;
    }
}
