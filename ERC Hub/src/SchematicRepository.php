<?php

declare(strict_types=1);

namespace ERCHub;

use InvalidArgumentException;
use JsonException;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;
use ZipArchive;

final class SchematicRepository
{
    public const MAX_UPLOAD_BYTES = 30 * 1024 * 1024;
    public const CAMERA_MAINTENANCE_STATUSES = [
        'unrecorded' => 'Not recorded',
        'due' => 'Maintenance due',
        'scheduled' => 'Maintenance scheduled',
        'complete' => 'Maintenance complete',
    ];
    private const MAX_MANIFEST_BYTES = 8 * 1024 * 1024;
    private const MAX_IMAGE_BYTES = 8 * 1024 * 1024;
    private const MAX_DRAWING_BYTES = 120 * 1024 * 1024;
    private const MAX_SHEETS = 250;

    public function __construct(private readonly PDO $db)
    {
    }

    public static function canView(array $actor): bool
    {
        return (int) ($actor['id'] ?? 0) > 0 && ($actor['position'] ?? '') !== 'Observer'
            && !empty($actor['can_view_schematics']);
    }

    private function requireAccess(array $actor, string $capability = 'can_view_schematics'): void
    {
        if (!self::canView($actor) || empty($actor[$capability])) {
            throw new RuntimeException('You do not have access to this schematic action.', 403);
        }
    }

    public function library(array $actor, bool $archived = false, ?int $setId = null, ?int $sheetId = null): array
    {
        $this->requireAccess($actor, $archived ? 'can_manage_schematics' : 'can_view_schematics');
        $status = $archived ? 'IS NOT NULL' : 'IS NULL';
        $sets = $this->db->query(
            "SELECT s.id, s.name, s.version, COUNT(d.id) AS sheet_count
             FROM hub_schematic_sets s LEFT JOIN hub_schematic_sheets d ON d.set_id = s.id
             WHERE s.archived_at $status GROUP BY s.id, s.name, s.version ORDER BY s.name, s.id"
        )->fetchAll();
        $sets = array_map(static fn (array $set): array => array_replace($set, [
            'id' => (int) $set['id'], 'version' => (int) $set['version'], 'sheet_count' => (int) $set['sheet_count'],
        ]), $sets);
        $selected = $setId === null ? ($sets[0] ?? null) : (array_column($sets, null, 'id')[$setId] ?? null);
        if ($selected === null && ($setId !== null || $sheetId !== null)) {
            throw new RuntimeException('That schematic set is unavailable.', 404);
        }
        $sheets = [];
        $sheet = null;
        if ($selected !== null) {
            $query = $this->db->prepare('SELECT id, name, width, height FROM hub_schematic_sheets WHERE set_id = ? ORDER BY sort_order, id');
            $query->execute([$selected['id']]);
            $sheets = array_map(static fn (array $sheet): array => array_replace($sheet, [
                'id' => (int) $sheet['id'], 'width' => (int) $sheet['width'], 'height' => (int) $sheet['height'],
            ]), $query->fetchAll());
            $sheet = $sheetId === null ? ($sheets[0] ?? null) : (array_column($sheets, null, 'id')[$sheetId] ?? null);
            if ($sheet === null && $sheetId !== null) throw new RuntimeException('That drawing is unavailable in this set.', 404);
        }
        return [
            'sets' => $sets, 'set' => $selected, 'sheets' => $sheets, 'sheet' => $sheet, 'archived' => $archived,
            'cameras' => $selected === null ? [] : $this->camerasInSet($selected['id']),
        ];
    }

    private function camerasInSet(int $setId): array
    {
        $query = $this->db->prepare(
            'SELECT id, camera_number, asset_id, maintenance_status, version
             FROM hub_schematic_cameras WHERE set_id = ? ORDER BY camera_number'
        );
        $query->execute([$setId]);
        return array_map(static fn (array $camera): array => array_replace($camera, [
            'id' => (int) $camera['id'], 'version' => (int) $camera['version'],
        ]), $query->fetchAll());
    }

    public function saveCamera(array $actor, int $setId, ?int $cameraId, array $input): array
    {
        $this->requireAccess($actor, 'can_write_schematics');
        $number = is_string($input['camera_number'] ?? null) ? strtoupper(trim($input['camera_number'])) : '';
        if (!preg_match('/\A[A-Z0-9][A-Z0-9._-]{0,31}\z/', $number)) {
            throw new InvalidArgumentException('Enter the camera number using up to 32 letters, digits, dots, hyphens or underscores.');
        }
        $assetId = $input['asset_id'] ?? '';
        if (!is_string($assetId) || !preg_match('/\A(?:[A-Za-z0-9][A-Za-z0-9 ._\/:-]{0,79})?\z/', trim($assetId))) {
            throw new InvalidArgumentException('Enter an asset ID of up to 80 characters using letters, digits, spaces or . _ / : -');
        }
        $assetId = trim($assetId);
        $status = $input['maintenance_status'] ?? 'unrecorded';
        if (!is_string($status) || !isset(self::CAMERA_MAINTENANCE_STATUSES[$status])) {
            throw new InvalidArgumentException('Choose a maintenance status.');
        }
        $version = 1;
        if ($cameraId === null) {
            $save = $this->db->prepare(
                'INSERT INTO hub_schematic_cameras (set_id, camera_number, asset_id, maintenance_status)
                 SELECT id, ?, ?, ? FROM hub_schematic_sets WHERE id = ? AND archived_at IS NULL'
            );
            $params = [$number, $assetId, $status, $setId];
        } else {
            $expectedVersion = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($expectedVersion === false) throw new InvalidArgumentException('Reopen the camera record before making changes.');
            $version = $expectedVersion + 1;
            $save = $this->db->prepare(
                'UPDATE hub_schematic_cameras SET camera_number = ?, asset_id = ?, maintenance_status = ?, version = ?
                 WHERE id = ? AND set_id = ? AND version = ?
                   AND EXISTS (SELECT 1 FROM hub_schematic_sets WHERE id = ? AND archived_at IS NULL)'
            );
            $params = [$number, $assetId, $status, $version, $cameraId, $setId, $expectedVersion, $setId];
        }
        try {
            $save->execute($params);
        } catch (PDOException $error) {
            if ($error->getCode() !== '23000') throw $error;
            throw new RuntimeException('That camera number is already in this set.', 409, $error);
        }
        if ($save->rowCount() !== 1) {
            if ($cameraId === null) throw new RuntimeException('That schematic set is unavailable for editing.', 404);
            throw new RuntimeException('This camera record changed or is unavailable. Reload the viewer and try again.', 409);
        }
        return [
            'id' => $cameraId ?? (int) $this->db->lastInsertId(),
            'camera_number' => $number, 'asset_id' => $assetId, 'maintenance_status' => $status, 'version' => $version,
        ];
    }

    public function drawing(array $actor, int $setId, int $sheetId): string
    {
        $this->requireAccess($actor);
        $query = $this->db->prepare(
            'SELECT d.png FROM hub_schematic_sheets d JOIN hub_schematic_sets s ON s.id = d.set_id
             WHERE d.set_id = ? AND d.id = ? AND (s.archived_at IS NULL OR ? = 1)'
        );
        $query->bindValue(1, $setId, PDO::PARAM_INT);
        $query->bindValue(2, $sheetId, PDO::PARAM_INT);
        $query->bindValue(3, (int) !empty($actor['can_manage_schematics']), PDO::PARAM_INT);
        $query->execute();
        $png = $query->fetchColumn();
        if ($png === false) throw new RuntimeException('That drawing is unavailable.', 404);
        return $png;
    }

    public function importZip(array $actor, mixed $name, string $path): array
    {
        $this->requireAccess($actor, 'can_write_schematics');
        $name = $this->title($name, 150, 'Enter a school or site name of up to 150 characters.');
        $bytes = is_file($path) ? filesize($path) : false;
        if ($bytes === false || $bytes < 1 || $bytes > self::MAX_UPLOAD_BYTES) {
            throw new InvalidArgumentException('Choose a Ubitrac ZIP of up to 30 MB.');
        }
        $checksum = hash_file('sha256', $path);
        if ($checksum === false) throw new RuntimeException('The ZIP could not be read.');
        if ($existing = $this->existingImport($checksum)) return $existing;

        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new InvalidArgumentException('The upload could not be opened as a ZIP archive.');
        }
        try {
            $sheets = $this->manifest($zip);
            $this->db->beginTransaction();
            $set = $this->db->prepare('INSERT INTO hub_schematic_sets (name, archive_sha256, imported_by_user_id) VALUES (?, ?, ?)');
            $set->execute([$name, $checksum, (int) $actor['id']]);
            $setId = (int) $this->db->lastInsertId();
            $save = $this->db->prepare(
                'INSERT INTO hub_schematic_sheets (set_id, sort_order, name, width, height, png) VALUES (?, ?, ?, ?, ?, ?)'
            );
            foreach ($sheets as $sheet) {
                $png = $zip->getFromName($sheet['path'], $sheet['bytes']);
                $image = $png === false ? false : @getimagesizefromstring($png);
                if ($image === false || $image[2] !== IMAGETYPE_PNG || $image[0] !== $sheet['width']
                    || $image[1] !== $sheet['height'] || strlen($png) !== $sheet['bytes']
                    || !str_ends_with($png, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")) {
                    throw new InvalidArgumentException('One of the drawing images is corrupt or does not match the Ubitrac index.');
                }
                $save->bindValue(1, $setId, PDO::PARAM_INT);
                $save->bindValue(2, $sheet['sequence'], PDO::PARAM_INT);
                $save->bindValue(3, $sheet['name']);
                $save->bindValue(4, $sheet['width'], PDO::PARAM_INT);
                $save->bindValue(5, $sheet['height'], PDO::PARAM_INT);
                $save->bindValue(6, $png, PDO::PARAM_LOB);
                $save->execute();
            }
            $this->db->commit();
            return ['id' => $setId, 'sheet_count' => count($sheets), 'existing' => false];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($error instanceof PDOException && $error->getCode() === '23000' && ($existing = $this->existingImport($checksum))) {
                return $existing;
            }
            throw $error;
        } finally {
            $zip->close();
        }
    }

    public function updateSet(array $actor, int $id, string $action, array $input): void
    {
        $this->requireAccess($actor, $action === 'rename' ? 'can_write_schematics' : 'can_manage_schematics');
        $values = [];
        $assignment = match ($action) {
            'rename' => 'name = ?',
            'archive' => 'archived_at = CURRENT_TIMESTAMP',
            'restore' => 'archived_at = NULL',
            default => throw new InvalidArgumentException('Choose a valid schematic action.'),
        };
        if ($action === 'rename') $values[] = $this->title($input['name'] ?? null, 150, 'Enter a school or site name of up to 150 characters.');
        $version = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($version === false) throw new InvalidArgumentException('Reopen the schematic set before making changes.');
        $status = $action === 'restore' ? 'IS NOT NULL' : 'IS NULL';
        $save = $this->db->prepare("UPDATE hub_schematic_sets SET $assignment, version = version + 1
                                    WHERE id = ? AND version = ? AND archived_at $status");
        $save->execute([...$values, $id, $version]);
        if ($save->rowCount() !== 1) throw new RuntimeException('This set changed. Reopen the viewer and try again.', 409);
    }

    private function existingImport(string $checksum): ?array
    {
        $existing = $this->db->prepare(
            'SELECT id, archived_at, (SELECT COUNT(*) FROM hub_schematic_sheets d WHERE d.set_id = s.id) AS sheet_count
             FROM hub_schematic_sets s WHERE archive_sha256 = ?'
        );
        $existing->execute([$checksum]);
        $set = $existing->fetch();
        if (!$set) return null;
        if ($set['archived_at'] !== null) throw new InvalidArgumentException('This ZIP is already in Archived sets. Ask a manager to restore it.');
        return ['id' => (int) $set['id'], 'sheet_count' => (int) $set['sheet_count'], 'existing' => true];
    }

    private function manifest(ZipArchive $zip): array
    {
        $manifest = $zip->statName('schematics.json');
        if ($manifest === false || $manifest['size'] < 1 || $manifest['size'] > self::MAX_MANIFEST_BYTES) {
            throw new InvalidArgumentException('The ZIP needs a valid Ubitrac schematics.json index.');
        }
        try {
            $contents = $zip->getFromName('schematics.json', $manifest['size']);
            $data = $contents === false ? null : json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The Ubitrac drawing index could not be read.');
        }
        $records = $data['schematics'] ?? null;
        if (($data['version'] ?? null) !== 1 || !is_array($records) || !array_is_list($records)
            || count($records) < 1 || count($records) > self::MAX_SHEETS) {
            throw new InvalidArgumentException('Choose a version 1 Ubitrac export containing between 1 and 250 drawings.');
        }

        $sheets = [];
        $paths = [];
        $total = 0;
        foreach ($records as $record) {
            $sequence = $record['sequence'] ?? null;
            $path = $record['image'] ?? null;
            $width = $record['width'] ?? null;
            $height = $record['height'] ?? null;
            if (!is_int($sequence) || $sequence < 0 || $sequence > 65535 || isset($sheets[$sequence])
                || !is_int($width) || !is_int($height) || $width < 1 || $height < 1
                || $width > 12000 || $height > 12000 || $width * $height > 40000000
                || !is_string($path) || !preg_match('~\Adrawings/[^/\\\\\x00-\x1F\x7F]+\.png\z~i', $path)
                || isset($paths[$path])) {
                throw new InvalidArgumentException('The drawing index contains an invalid or repeated sheet.');
            }
            $entry = $zip->statName($path);
            if ($entry === false || $entry['size'] < 1 || $entry['size'] > self::MAX_IMAGE_BYTES
                || $entry['encryption_method'] !== ZipArchive::EM_NONE || !$this->regularEntry($zip, $entry['index'])) {
                throw new InvalidArgumentException('A drawing image is missing or cannot be imported.');
            }
            $total += $entry['size'];
            if ($total > self::MAX_DRAWING_BYTES) throw new InvalidArgumentException('The ZIP contains too much drawing data.');
            $paths[$path] = true;
            $sheets[$sequence] = [
                'name' => $this->title($record['name'] ?? null, 180, 'A sheet name in the drawing index is missing or too long.'),
                'sequence' => $sequence, 'path' => $path, 'width' => $width, 'height' => $height, 'bytes' => $entry['size'],
            ];
        }
        return $sheets;
    }

    private function regularEntry(ZipArchive $zip, int $index): bool
    {
        if (!$zip->getExternalAttributesIndex($index, $system, $attributes) || $system !== ZipArchive::OPSYS_UNIX) return true;
        $type = ($attributes >> 16) & 0170000;
        return $type === 0 || $type === 0100000;
    }

    private function title(mixed $value, int $limit, string $error): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > $limit || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            throw new InvalidArgumentException($error);
        }
        return $name;
    }
}
