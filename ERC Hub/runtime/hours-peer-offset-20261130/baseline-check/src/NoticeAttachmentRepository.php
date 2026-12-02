<?php

declare(strict_types=1);

namespace ERCHub;

require_once __DIR__ . '/AttachmentFile.php';
require_once __DIR__ . '/AttachmentStorage.php';

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/** Persistent files for standard notices; the caller owns the notice transaction. */
final class NoticeAttachmentRepository
{
    public const MAX_FILES = 5;
    public const MAX_TOTAL_BYTES = 30 * 1024 * 1024;
    private const MAX_IMAGE_DIMENSION = 12000;
    private const MAX_IMAGE_PIXELS = 40000000;

    public function __construct(
        private readonly PDO $db,
        private readonly string $storagePath,
        private readonly bool $uploadsEnabled = true,
        private readonly int $maxFileBytes = 5 * 1024 * 1024,
        private readonly int $expirySeconds = 720 * 60 * 60
    ) {
    }

    /** @return array<int, list<array<string, mixed>>> */
    public function forNotices(array $noticeIds): array
    {
        $noticeIds = array_values(array_unique(array_filter(array_map('intval', $noticeIds), static fn (int $id): bool => $id > 0)));
        if ($noticeIds === []) return [];
        $marks = implode(',', array_fill(0, count($noticeIds), '?'));
        $statement = $this->db->prepare(
            "SELECT id, notice_id, original_name, mime_type, byte_size, width, height, expires_at
             FROM hub_notice_attachments
             WHERE notice_id IN ($marks) AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP()) ORDER BY id"
        );
        $statement->execute($noticeIds);
        $map = [];
        foreach ($statement->fetchAll() as $row) {
            $map[(int) $row['notice_id']][] = $this->publicMetadata($row);
        }
        return $map;
    }

    public function forNotice(int $noticeId): array
    {
        return $this->forNotices([$noticeId])[$noticeId] ?? [];
    }

    public function fileForViewer(int $attachmentId): array
    {
        $statement = $this->db->prepare(
            "SELECT a.storage_name, a.original_name, a.mime_type, a.byte_size
             FROM hub_notice_attachments a
             JOIN hub_notice_posts n ON n.id = a.notice_id
             WHERE a.id = ? AND n.status = 'published' AND n.kind = 'standard'
               AND (a.expires_at IS NULL OR a.expires_at > UTC_TIMESTAMP()) LIMIT 1"
        );
        $statement->execute([$attachmentId]);
        $file = $statement->fetch();
        if (!$file) throw new InvalidArgumentException('That notice attachment is no longer available.');
        $path = $this->path((string) $file['storage_name']);
        if ($path === null || !is_file($path)) {
            throw new InvalidArgumentException('That notice attachment is no longer available.');
        }
        $file['path'] = $path;
        return $file;
    }

    /** @return list<array<string, mixed>> */
    public function prepare(array $files, int $existingCount, int $existingBytes): array
    {
        if ($files === []) return [];
        if (!$this->uploadsEnabled) {
            throw new InvalidArgumentException('Notice Board attachments are currently disabled.');
        }
        $names = $files['name'] ?? [];
        if (!is_array($names)) throw new InvalidArgumentException('Choose valid notice attachments.');
        $prepared = [];
        $total = $existingBytes;
        foreach (AttachmentFile::uploads($files) as $upload) {
            $file = AttachmentFile::prepare($upload, $this->maxFileBytes, true);
            $total += $file['byte_size'];
            if ($total > self::MAX_TOTAL_BYTES) {
                throw new InvalidArgumentException('Choose attachments totalling no more than 30 MB.');
            }
            $prepared[] = $file;
            if (count($prepared) + $existingCount > self::MAX_FILES) {
                throw new InvalidArgumentException('A notice can have up to five attachments.');
            }
        }
        return $prepared;
    }

    /** @return array{paths: list<string>, count: int, bytes: int} */
    public function removal(int $noticeId, array $rawIds): array
    {
        $ids = array_values(array_unique(array_map('intval', $rawIds)));
        if (count($ids) !== count($rawIds) || in_array(0, $ids, true) || count($ids) > self::MAX_FILES) {
            throw new InvalidArgumentException('Choose valid attachments to remove.');
        }
        $statement = $this->db->prepare(
            'SELECT id, storage_name, byte_size FROM hub_notice_attachments
             WHERE notice_id = ? AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())'
        );
        $statement->execute([$noticeId]);
        $paths = [];
        $count = 0;
        $bytes = 0;
        foreach ($statement->fetchAll() as $row) {
            if (in_array((int) $row['id'], $ids, true)) {
                $path = $this->path((string) $row['storage_name']);
                if ($path !== null) $paths[] = $path;
            } else {
                $count++;
                $bytes += (int) $row['byte_size'];
            }
        }
        if (count($paths) !== count($ids)) throw new InvalidArgumentException('An attachment to remove was not found on this notice.');
        return ['paths' => $paths, 'count' => $count, 'bytes' => $bytes];
    }

    public function deleteRows(int $noticeId, array $ids): void
    {
        if ($ids === []) return;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $this->db->prepare("DELETE FROM hub_notice_attachments WHERE notice_id = ? AND id IN ($marks)")
            ->execute(array_merge([$noticeId], array_map('intval', $ids)));
    }

    /** @param list<string> $storedPaths */
    public function store(int $noticeId, array $prepared, array &$storedPaths): void
    {
        if ($prepared === []) return;
        $this->ensureStorage();
        $statement = $this->db->prepare(
            'INSERT INTO hub_notice_attachments (notice_id, storage_name, original_name, mime_type, byte_size, width, height, expires_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $this->expirySeconds);
        foreach ($prepared as $file) {
            $path = $this->path($file['storage_name']);
            if ($path === null || !move_uploaded_file($file['temporary_path'], $path)) {
                throw new RuntimeException('The notice attachment could not be stored.');
            }
            $storedPaths[] = $path;
            @chmod($path, 0600);
            $statement->execute([$noticeId, $file['storage_name'], $file['original_name'], $file['mime_type'],
                $file['byte_size'], $file['width'], $file['height'], $expiresAt]);
        }
    }

    public function purgeExpired(int $limit = 500): int
    {
        $limit = max(1, min(2000, $limit));
        $records = $this->db->query(
            'SELECT id, storage_name FROM hub_notice_attachments
             WHERE expires_at IS NOT NULL AND expires_at <= UTC_TIMESTAMP()
             ORDER BY expires_at, id LIMIT ' . $limit
        )->fetchAll();
        $delete = $this->db->prepare('DELETE FROM hub_notice_attachments WHERE id = ? AND expires_at <= UTC_TIMESTAMP()');
        $purged = 0;
        foreach ($records as $record) {
            $path = $this->path((string) $record['storage_name']);
            if ($path !== null && is_file($path) && !@unlink($path)) {
                error_log('Could not remove expired notice attachment: ' . $path);
                continue;
            }
            $delete->execute([(int) $record['id']]);
            $purged += $delete->rowCount();
        }
        return $purged;
    }

    public function removeFiles(array $paths): void
    {
        foreach ($paths as $path) @unlink($path);
    }

    public function storageSummary(): array
    {
        return $this->attachmentStorage()->summary();
    }

    public function purgeAll(array $actor): array
    {
        return $this->attachmentStorage()->purgeAll($actor);
    }

    private function attachmentStorage(): AttachmentStorage
    {
        return new AttachmentStorage($this->db, $this->storagePath, AttachmentStorage::NOTICES);
    }

    private function ensureStorage(): void
    {
        AttachmentFile::ensureDirectory($this->storagePath);
    }

    private function path(string $name): ?string
    {
        return AttachmentFile::path($this->storagePath, $name);
    }

    private function publicMetadata(array $row): array
    {
        $mime = (string) $row['mime_type'];
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['original_name'],
            'mime_type' => $mime,
            'byte_size' => (int) $row['byte_size'],
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'expires_at' => !empty($row['expires_at']) ? str_replace(' ', 'T', (string) $row['expires_at']) . 'Z' : null,
            'kind' => str_starts_with($mime, 'image/') ? 'photo'
                : (str_starts_with($mime, 'audio/') ? 'audio' : (str_starts_with($mime, 'video/') ? 'video' : 'file')),
            'url' => '/api/notices/attachments/' . (int) $row['id'],
        ];
    }
}
