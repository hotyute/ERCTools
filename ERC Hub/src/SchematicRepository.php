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
    private const DXF_RENDER_SECONDS = 25;
    private const MAX_ANNOTATIONS_PER_SHEET = 500;
    private const ANNOTATION_KINDS = ['crosshair', 'oval', 'polygon'];

    public function __construct(private readonly PDO $db, private readonly ?string $dxfPython = null)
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
            $query = $this->db->prepare('SELECT id, name, width, height, version FROM hub_schematic_sheets WHERE set_id = ? ORDER BY sort_order, id');
            $query->execute([$selected['id']]);
            $sheets = array_map($this->sheetRecord(...), $query->fetchAll());
            $sheet = $sheetId === null ? ($sheets[0] ?? null) : (array_column($sheets, null, 'id')[$sheetId] ?? null);
            if ($sheet === null && $sheetId !== null) throw new RuntimeException('That drawing is unavailable in this set.', 404);
        }
        return [
            'sets' => $sets, 'set' => $selected, 'sheets' => $sheets, 'sheet' => $sheet, 'archived' => $archived,
            'cameras' => $selected === null ? [] : $this->camerasInSet($selected['id']),
            'annotations' => $sheet === null ? [] : $this->annotations($actor, $selected['id'], $sheet['id']),
            'last_seen' => $sheet === null ? null : $this->lastSeen($actor, $selected['id']),
            'categories' => $selected === null ? [] : $this->annotationCategories($actor, $selected['id']),
        ];
    }

    public function annotations(array $actor, int $setId, int $sheetId): array
    {
        $this->requireAccess($actor);
        $query = $this->db->prepare(
            'SELECT a.id, a.sheet_id, a.kind, a.label, a.area, a.secondary_area, a.category_id, a.colour, a.opacity, a.border_width, a.geometry_json, a.version
             FROM hub_schematic_annotations a
             JOIN hub_schematic_sheets d ON d.id = a.sheet_id
             JOIN hub_schematic_sets s ON s.id = d.set_id
             WHERE d.set_id = ? AND a.sheet_id = ? AND a.deleted_at IS NULL
               AND (s.archived_at IS NULL OR ? = 1) ORDER BY a.id'
        );
        $query->bindValue(1, $setId, PDO::PARAM_INT);
        $query->bindValue(2, $sheetId, PDO::PARAM_INT);
        $query->bindValue(3, (int) !empty($actor['can_manage_schematics']), PDO::PARAM_INT);
        $query->execute();
        return array_map(fn (array $row): array => $this->annotationRecord($row), $query->fetchAll());
    }

    public function annotationCategories(array $actor, int $setId): array
    {
        $this->requireAccess($actor);
        $query = $this->db->prepare(
            'SELECT c.id, c.name, c.version FROM hub_schematic_annotation_categories c
             JOIN hub_schematic_sets s ON s.id = c.set_id
             WHERE s.id = ? AND (s.archived_at IS NULL OR ? = 1) ORDER BY c.name, c.id'
        );
        $query->bindValue(1, $setId, PDO::PARAM_INT);
        $query->bindValue(2, (int) !empty($actor['can_manage_schematics']), PDO::PARAM_INT);
        $query->execute();
        return array_map($this->categoryRecord(...), $query->fetchAll());
    }

    public function changeAnnotationCategory(array $actor, int $setId, ?int $categoryId, array $input, bool $deleting = false): ?array
    {
        $this->requireAnnotationAdministrator($actor);
        $version = $categoryId === null ? null : filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($version === false || ($deleting && $categoryId === null)) {
            throw new InvalidArgumentException('Reopen the annotation category before making changes.');
        }
        $name = $deleting ? null : $this->title($input['name'] ?? null, 80, 'Enter a category name of up to 80 characters.');

        $this->db->beginTransaction();
        try {
            // Share the set lock with annotation writes so removing a category and assigning it cannot overlap.
            $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
            $set = $this->db->prepare('SELECT id FROM hub_schematic_sets WHERE id = ? AND archived_at IS NULL' . $lock);
            $set->execute([$setId]);
            if ($set->fetchColumn() === false) throw new RuntimeException('That schematic set is unavailable for editing.', 404);

            $before = $categoryId === null ? null : $this->annotationCategory($setId, $categoryId);
            if ($categoryId !== null && ($before['version'] ?? null) !== $version) {
                throw new RuntimeException('This annotation category changed or is unavailable. Reload the viewer and try again.', 409);
            }

            $record = $before;
            if ($deleting) {
                $this->db->prepare(
                    'UPDATE hub_schematic_annotations SET category_id = NULL, version = version + 1, updated_by_user_id = ?
                     WHERE category_id = ? AND deleted_at IS NULL'
                )->execute([(int) $actor['id'], $categoryId]);
                $this->db->prepare('DELETE FROM hub_schematic_annotation_categories WHERE id = ? AND set_id = ?')
                    ->execute([$categoryId, $setId]);
                $record = null;
                $action = 'schematic_annotation_category_deleted';
            } elseif ($before === null) {
                $this->db->prepare('INSERT INTO hub_schematic_annotation_categories (set_id, name) VALUES (?, ?)')
                    ->execute([$setId, $name]);
                $categoryId = (int) $this->db->lastInsertId();
                $record = ['id' => $categoryId, 'name' => $name, 'version' => 1];
                $action = 'schematic_annotation_category_created';
            } elseif ($before['name'] !== $name) {
                $this->db->prepare('UPDATE hub_schematic_annotation_categories SET name = ?, version = version + 1 WHERE id = ? AND set_id = ?')
                    ->execute([$name, $categoryId, $setId]);
                $record = ['id' => $categoryId, 'name' => $name, 'version' => $version + 1];
                $action = 'schematic_annotation_category_updated';
            }
            if ($record !== $before) {
                $this->auditChange($action, "schematic-set:$setId/annotation-category:$categoryId", $before, $record, $actor);
            }
            $this->db->commit();
            return $record;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if (!$deleting && $error instanceof PDOException && $error->getCode() === '23000') {
                throw new RuntimeException('An annotation category with that name already exists in this set.', 409, $error);
            }
            throw $error;
        }
    }

    private function annotationCategory(int $setId, int $categoryId): ?array
    {
        $query = $this->db->prepare('SELECT id, name, version FROM hub_schematic_annotation_categories WHERE set_id = ? AND id = ?');
        $query->execute([$setId, $categoryId]);
        $row = $query->fetch();
        return $row ? $this->categoryRecord($row) : null;
    }

    private function categoryRecord(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => $row['name'], 'version' => (int) $row['version']];
    }

    public function lastSeen(array $actor, int $setId): ?array
    {
        $this->requireAccess($actor);
        $query = $this->db->prepare(
            'SELECT m.annotation_id, a.sheet_id, m.marked_at
             FROM hub_schematic_last_seen m
             JOIN hub_schematic_sets s ON s.id = m.set_id
             JOIN hub_schematic_annotations a ON a.id = m.annotation_id
             JOIN hub_schematic_sheets d ON d.id = a.sheet_id AND d.set_id = s.id
             WHERE s.id = ? AND a.deleted_at IS NULL AND (s.archived_at IS NULL OR ? = 1)'
        );
        $query->bindValue(1, $setId, PDO::PARAM_INT);
        $query->bindValue(2, (int) !empty($actor['can_manage_schematics']), PDO::PARAM_INT);
        $query->execute();
        $row = $query->fetch();
        return $row ? [
            'annotation_id' => (int) $row['annotation_id'], 'sheet_id' => (int) $row['sheet_id'],
            'marked_at' => str_replace(' ', 'T', (string) $row['marked_at']) . 'Z',
        ] : null;
    }

    public function setLastSeen(array $actor, int $setId, int $sheetId, int $annotationId, bool $marked): ?array
    {
        $this->requireAccess($actor, 'can_write_schematics');
        $this->db->beginTransaction();
        try {
            $this->lockActiveAnnotationSheet($setId, $sheetId, 409);
            $annotation = $this->db->prepare(
                'SELECT 1 FROM hub_schematic_annotations WHERE id = ? AND sheet_id = ? AND deleted_at IS NULL'
            );
            $annotation->execute([$annotationId, $sheetId]);
            if ($annotation->fetchColumn() === false) throw new RuntimeException('That annotation is no longer available.', 409);

            $before = $this->lastSeen($actor, $setId);
            $currentId = $before['annotation_id'] ?? null;
            $after = $before;
            if ($marked && $currentId !== $annotationId) {
                $this->db->prepare('REPLACE INTO hub_schematic_last_seen (set_id, annotation_id) VALUES (?, ?)')
                    ->execute([$setId, $annotationId]);
                $after = $this->lastSeen($actor, $setId);
            } elseif (!$marked && $currentId === $annotationId) {
                $this->clearLastSeen($setId, $annotationId);
                $after = null;
            }
            if ($after !== $before) {
                $this->auditChange($marked ? 'schematic_last_seen_set' : 'schematic_last_seen_cleared',
                    "schematic-sheet:$sheetId/annotation:$annotationId", $before, $after, $actor);
            }
            $this->db->commit();
            return $after;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function clearLastSeen(int $setId, int $annotationId): void
    {
        $this->db->prepare('DELETE FROM hub_schematic_last_seen WHERE set_id = ? AND annotation_id = ?')
            ->execute([$setId, $annotationId]);
    }

    public function saveAnnotation(array $actor, int $setId, int $sheetId, ?int $annotationId, array $input): array
    {
        $this->requireAnnotationAdministrator($actor);
        $annotation = $this->validateAnnotation($input);
        $expectedVersion = null;
        if ($annotationId !== null) {
            $expectedVersion = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($expectedVersion === false) throw new InvalidArgumentException('Reopen the annotation before making changes.');
        }

        $this->db->beginTransaction();
        try {
            $this->lockActiveAnnotationSheet($setId, $sheetId, $annotationId === null ? 404 : 409);
            if ($annotation['category_id'] !== null && $this->annotationCategory($setId, $annotation['category_id']) === null) {
                throw new RuntimeException('That annotation category is unavailable in this schematic set.', 409);
            }
            $before = null;
            if ($annotationId === null) {
                $count = $this->db->prepare('SELECT COUNT(*) FROM hub_schematic_annotations WHERE sheet_id = ? AND deleted_at IS NULL');
                $count->execute([$sheetId]);
                if ((int) $count->fetchColumn() >= self::MAX_ANNOTATIONS_PER_SHEET) {
                    throw new InvalidArgumentException('This drawing has reached its 500 annotation limit.');
                }
                $save = $this->db->prepare(
                    'INSERT INTO hub_schematic_annotations
                        (sheet_id, kind, label, area, secondary_area, category_id, colour, opacity, border_width, geometry_json, created_by_user_id, updated_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $save->execute([
                    $sheetId, $annotation['kind'], $annotation['label'], $annotation['area'], $annotation['secondary_area'], $annotation['category_id'],
                    $annotation['colour'], $annotation['opacity'], $annotation['border_width'], $this->annotationJson($annotation['geometry']),
                    (int) $actor['id'], (int) $actor['id'],
                ]);
                $annotationId = (int) $this->db->lastInsertId();
                $record = ['id' => $annotationId, 'sheet_id' => $sheetId] + $annotation + ['version' => 1];
                $action = 'schematic_annotation_created';
            } else {
                $current = $this->db->prepare(
                    'SELECT id, sheet_id, kind, label, area, secondary_area, category_id, colour, opacity, border_width, geometry_json, version
                     FROM hub_schematic_annotations WHERE id = ? AND sheet_id = ? AND deleted_at IS NULL'
                );
                $current->execute([$annotationId, $sheetId]);
                $row = $current->fetch();
                if (!$row) throw new RuntimeException('This annotation changed or is unavailable. Reload the drawing and try again.', 409);
                $before = $this->annotationRecord($row);
                if ((int) $before['version'] !== $expectedVersion) {
                    throw new RuntimeException('This annotation changed or is unavailable. Reload the drawing and try again.', 409);
                }
                foreach (['area', 'secondary_area', 'category_id'] as $field) {
                    if (!array_key_exists($field, $input)) {
                        $annotation[$field] = $before[$field];
                    }
                }
                $record = ['id' => $annotationId, 'sheet_id' => $sheetId] + $annotation + ['version' => $expectedVersion + 1];
                $changed = $this->annotationJson($this->annotationValues($before)) !== $this->annotationJson($annotation);
                if ($changed) {
                    $save = $this->db->prepare(
                        'UPDATE hub_schematic_annotations
                         SET kind = ?, label = ?, area = ?, secondary_area = ?, category_id = ?, colour = ?, opacity = ?, border_width = ?, geometry_json = ?,
                             version = version + 1, updated_by_user_id = ?
                         WHERE id = ? AND sheet_id = ? AND version = ? AND deleted_at IS NULL'
                    );
                    $save->execute([
                        $annotation['kind'], $annotation['label'], $annotation['area'], $annotation['secondary_area'], $annotation['category_id'],
                        $annotation['colour'], $annotation['opacity'], $annotation['border_width'],
                        $this->annotationJson($annotation['geometry']), (int) $actor['id'],
                        $annotationId, $sheetId, $expectedVersion,
                    ]);
                    if ($save->rowCount() !== 1) {
                        throw new RuntimeException('This annotation changed or is unavailable. Reload the drawing and try again.', 409);
                    }
                } else {
                    $record = $before;
                }
                $action = 'schematic_annotation_updated';
            }
            if ($before === null || $record !== $before) {
                $this->auditChange($action, "schematic-sheet:$sheetId/annotation:$annotationId", $before, $record, $actor);
            }
            $this->db->commit();
            return $record;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    public function deleteAnnotation(array $actor, int $setId, int $sheetId, int $annotationId, array $input): void
    {
        $this->requireAnnotationAdministrator($actor);
        $expectedVersion = filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($expectedVersion === false) throw new InvalidArgumentException('Reopen the annotation before making changes.');
        $this->db->beginTransaction();
        try {
            $this->lockActiveAnnotationSheet($setId, $sheetId, 409);
            $current = $this->db->prepare(
                'SELECT id, sheet_id, kind, label, area, secondary_area, category_id, colour, opacity, border_width, geometry_json, version
                 FROM hub_schematic_annotations WHERE id = ? AND sheet_id = ? AND deleted_at IS NULL'
            );
            $current->execute([$annotationId, $sheetId]);
            $row = $current->fetch();
            if (!$row || (int) $row['version'] !== $expectedVersion) {
                throw new RuntimeException('This annotation changed or is unavailable. Reload the drawing and try again.', 409);
            }
            $before = $this->annotationRecord($row);
            $delete = $this->db->prepare(
                'UPDATE hub_schematic_annotations SET deleted_at = CURRENT_TIMESTAMP, version = version + 1, updated_by_user_id = ?
                 WHERE id = ? AND sheet_id = ? AND version = ? AND deleted_at IS NULL'
            );
            $delete->execute([(int) $actor['id'], $annotationId, $sheetId, $expectedVersion]);
            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('This annotation changed or is unavailable. Reload the drawing and try again.', 409);
            }
            $this->clearLastSeen($setId, $annotationId);
            $this->auditChange('schematic_annotation_deleted', "schematic-sheet:$sheetId/annotation:$annotationId", $before, null, $actor);
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function requireAnnotationAdministrator(array $actor): void
    {
        $this->requireAccess($actor);
        if (($actor['position'] ?? '') !== 'Administrator') {
            throw new RuntimeException('Only Administrators can modify schematic annotations.', 403);
        }
    }

    private function lockActiveAnnotationSheet(int $setId, int $sheetId, int $unavailableStatus): void
    {
        // The locking read serialises annotation changes with changes to the set's archive status.
        $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $sheet = $this->db->prepare(
            'SELECT s.id FROM hub_schematic_sets s JOIN hub_schematic_sheets d ON d.set_id = s.id
             WHERE s.id = ? AND d.id = ? AND s.archived_at IS NULL' . $lock
        );
        $sheet->execute([$setId, $sheetId]);
        if ($sheet->fetchColumn() !== false) return;
        if ($unavailableStatus === 404) throw new RuntimeException('That drawing is unavailable for annotation.', 404);
        throw new RuntimeException('This annotation changed or is unavailable. Reload the drawing and try again.', 409);
    }

    private function validateAnnotation(array $input): array
    {
        if (array_diff(array_keys($input), ['kind', 'label', 'area', 'secondary_area', 'category_id', 'colour', 'opacity', 'border_width', 'geometry', 'version'])) {
            throw new InvalidArgumentException('The annotation contains unsupported fields.');
        }
        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::ANNOTATION_KINDS, true)) {
            throw new InvalidArgumentException('Choose a crosshair, oval or polygon annotation.');
        }
        $label = $this->annotationText($input['label'] ?? '', 'label');
        $area = $this->annotationText($input['area'] ?? '', 'area name');
        $secondaryArea = $this->annotationText($input['secondary_area'] ?? '', 'secondary area name');
        $categoryId = $input['category_id'] ?? null;
        if ($categoryId !== null && (!is_int($categoryId) || $categoryId < 1)) {
            throw new InvalidArgumentException('Choose a valid annotation category.');
        }
        $colour = $input['colour'] ?? null;
        if (!is_string($colour) || !preg_match('/\A#[0-9A-Fa-f]{6}\z/', $colour)) {
            throw new InvalidArgumentException('Choose an annotation colour in six-digit hex format.');
        }
        $opacity = $this->annotationNumber($input['opacity'] ?? null, 0, 1, 'Choose an opacity between 0 and 100%.');
        $borderWidth = $this->annotationNumber($input['border_width'] ?? null, .5, 20, 'Choose a border thickness between 0.5 and 20 pixels.');
        $geometry = $input['geometry'] ?? null;
        if (!is_array($geometry) || array_is_list($geometry)) throw new InvalidArgumentException('The annotation geometry is invalid.');
        if ($kind === 'polygon') {
            if (array_keys($geometry) !== ['points'] || !is_array($geometry['points']) || !array_is_list($geometry['points'])
                || count($geometry['points']) < 3 || count($geometry['points']) > 64) {
                throw new InvalidArgumentException('A polygon needs between 3 and 64 points.');
            }
            $points = [];
            $twiceSignedArea = 0.0;
            foreach ($geometry['points'] as $point) {
                if (!is_array($point) || array_keys($point) !== ['x', 'y']) {
                    throw new InvalidArgumentException('Each polygon point needs valid x and y coordinates.');
                }
                $points[] = [
                    'x' => $this->annotationNumber($point['x'], 0, 1, 'Polygon coordinates must stay within the drawing.'),
                    'y' => $this->annotationNumber($point['y'], 0, 1, 'Polygon coordinates must stay within the drawing.'),
                ];
            }
            foreach ($points as $index => $point) {
                $next = $points[($index + 1) % count($points)];
                $twiceSignedArea += $point['x'] * $next['y'] - $next['x'] * $point['y'];
            }
            if (abs($twiceSignedArea) < .000001) throw new InvalidArgumentException('A polygon must enclose a visible area.');
            $geometry = ['points' => $points];
        } else {
            if (array_keys($geometry) !== ['x', 'y', 'width', 'height']) {
                throw new InvalidArgumentException('The annotation needs a valid position and size.');
            }
            $geometry = [
                'x' => $this->annotationNumber($geometry['x'], 0, 1, 'Annotation coordinates must stay within the drawing.'),
                'y' => $this->annotationNumber($geometry['y'], 0, 1, 'Annotation coordinates must stay within the drawing.'),
                'width' => $this->annotationNumber($geometry['width'], .001, 1, 'The annotation width is invalid.'),
                'height' => $this->annotationNumber($geometry['height'], .001, 1, 'The annotation height is invalid.'),
            ];
            if ($geometry['x'] + $geometry['width'] > 1.000001 || $geometry['y'] + $geometry['height'] > 1.000001) {
                throw new InvalidArgumentException('The annotation must stay within the drawing.');
            }
            $geometry['width'] = min(1, 1 - $geometry['x'], $geometry['width']);
            $geometry['height'] = min(1, 1 - $geometry['y'], $geometry['height']);
        }
        return [
            'kind' => $kind, 'label' => $label, 'area' => $area, 'secondary_area' => $secondaryArea,
            'category_id' => $categoryId, 'colour' => strtolower($colour),
            'opacity' => round($opacity, 3), 'border_width' => round($borderWidth, 2), 'geometry' => $geometry,
        ];
    }

    private function annotationText(mixed $value, string $field): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > 120
            || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            throw new InvalidArgumentException("Enter an annotation $field of up to 120 characters without control characters.");
        }
        return trim($value);
    }

    private function annotationNumber(mixed $value, float $minimum, float $maximum, string $error): float
    {
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) throw new InvalidArgumentException($error);
        $number = (float) $value;
        if ($number < $minimum || $number > $maximum) throw new InvalidArgumentException($error);
        return $number;
    }

    private function annotationRecord(array $row): array
    {
        try {
            $geometry = json_decode((string) $row['geometry_json'], true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new RuntimeException('A stored annotation could not be read.', 0, $error);
        }
        return [
            'id' => (int) $row['id'], 'sheet_id' => (int) $row['sheet_id'], 'kind' => (string) $row['kind'],
            'label' => (string) $row['label'], 'area' => (string) $row['area'], 'secondary_area' => (string) $row['secondary_area'],
            'category_id' => $row['category_id'] === null ? null : (int) $row['category_id'], 'colour' => (string) $row['colour'],
            'opacity' => (float) $row['opacity'],
            'border_width' => (float) $row['border_width'], 'geometry' => $geometry, 'version' => (int) $row['version'],
        ];
    }

    private function annotationValues(array $annotation): array
    {
        return array_intersect_key($annotation, array_flip(['kind', 'label', 'area', 'secondary_area', 'category_id', 'colour', 'opacity', 'border_width', 'geometry']));
    }

    private function annotationJson(array $annotation): string
    {
        return json_encode($annotation, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    private function auditChange(string $action, string $target, ?array $before, ?array $after, array $actor): void
    {
        $this->db->prepare(
            'INSERT INTO hub_site_edit_audit (action, target_key, previous_value, new_value, actor_user_id, actor_username)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([
            $action, $target,
            $before === null ? null : $this->annotationJson($before), $after === null ? null : $this->annotationJson($after),
            (int) $actor['id'], (string) ($actor['username'] ?? ''),
        ]);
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

    public function saveDrawing(array $actor, ?int $setId, ?int $sheetId, array $input, string $path, string $filename): array
    {
        $this->requireAccess($actor, 'can_write_schematics');
        $name = $this->title($input['name'] ?? null, 180, 'Enter a drawing name of up to 180 characters.');
        $newSetName = $setId === null ? $this->title($input['set_name'] ?? null, 150, 'Enter a school or site name of up to 150 characters.') : null;
        $version = $sheetId === null ? null : filter_var($input['version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($sheetId !== null && ($version === false || $setId === null)) {
            throw new InvalidArgumentException('Reopen the drawing before replacing it.');
        }

        $format = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $size = is_file($path) ? filesize($path) : false;
        if (!in_array($format, ['png', 'dxf'], true) || $size === false || $size === 0
            || $size > ($format === 'png' ? self::MAX_IMAGE_BYTES : self::MAX_UPLOAD_BYTES)) {
            throw new InvalidArgumentException('Choose a PNG up to 8 MB or a DXF up to 30 MB.');
        }
        $png = $format === 'dxf' ? $this->renderDxf($path) : file_get_contents($path, false, null, 0, self::MAX_IMAGE_BYTES + 1);
        $dimensions = $png === false ? null : $this->pngDimensions($png);
        if ($dimensions === null) {
            throw new InvalidArgumentException($format === 'png'
                ? 'Choose a valid PNG no larger than 12,000 pixels on either side or 40 megapixels.'
                : 'The DXF preview could not be saved. Try a smaller drawing or export it as PNG.');
        }
        [$width, $height] = $dimensions;

        $this->db->beginTransaction();
        try {
            if ($setId === null) {
                $this->db->prepare('INSERT INTO hub_schematic_sets (name, imported_by_user_id) VALUES (?, ?)')
                    ->execute([$newSetName, (int) $actor['id']]);
                $setId = (int) $this->db->lastInsertId();
            } else {
                // Lock the set while choosing the next drawing position or replacing a file.
                $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
                $set = $this->db->prepare('SELECT id FROM hub_schematic_sets WHERE id = ? AND archived_at IS NULL' . $lock);
                $set->execute([$setId]);
                if ($set->fetchColumn() === false) throw new RuntimeException('That schematic set is unavailable for editing.', 404);
            }

            $before = null;
            if ($sheetId === null) {
                $order = $this->db->prepare('SELECT COUNT(*) AS sheet_count, COALESCE(MAX(sort_order) + 1, 0) AS next_order FROM hub_schematic_sheets WHERE set_id = ?');
                $order->execute([$setId]);
                $position = $order->fetch();
                if ((int) $position['sheet_count'] >= self::MAX_SHEETS) {
                    throw new InvalidArgumentException('This schematic set already contains 250 drawings.');
                }
                $save = $this->db->prepare('INSERT INTO hub_schematic_sheets (name, width, height, png, set_id, sort_order) VALUES (?, ?, ?, ?, ?, ?)');
                $parameters = [$setId, (int) $position['next_order']];
            } else {
                $current = $this->db->prepare('SELECT id, name, width, height, version FROM hub_schematic_sheets WHERE set_id = ? AND id = ?');
                $current->execute([$setId, $sheetId]);
                $row = $current->fetch();
                $before = $row ? $this->sheetRecord($row) : null;
                if (($before['version'] ?? null) !== $version) {
                    throw new RuntimeException('This drawing changed or is unavailable. Reload the viewer and try again.', 409);
                }
                $save = $this->db->prepare('UPDATE hub_schematic_sheets SET name = ?, width = ?, height = ?, png = ?, version = version + 1 WHERE set_id = ? AND id = ? AND version = ?');
                $parameters = [$setId, $sheetId, $version];
            }
            $save->bindValue(1, $name);
            $save->bindValue(2, $width, PDO::PARAM_INT);
            $save->bindValue(3, $height, PDO::PARAM_INT);
            $save->bindValue(4, $png, PDO::PARAM_LOB);
            foreach ($parameters as $index => $value) $save->bindValue($index + 5, $value, PDO::PARAM_INT);
            $save->execute();
            if ($save->rowCount() !== 1) throw new RuntimeException('This drawing changed or is unavailable. Reload the viewer and try again.', 409);

            $sheetId ??= (int) $this->db->lastInsertId();
            $record = ['id' => $sheetId, 'name' => $name, 'width' => $width, 'height' => $height, 'version' => ($version ?? 0) + 1];
            $this->auditChange($before === null ? 'schematic_drawing_imported' : 'schematic_drawing_replaced',
                "schematic-set:$setId/drawing:$sheetId", $before, $record + ['format' => $format], $actor);
            $this->db->commit();
            return $record + ['set_id' => $setId];
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $error;
        }
    }

    private function sheetRecord(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'name' => $row['name'], 'width' => (int) $row['width'],
            'height' => (int) $row['height'], 'version' => (int) $row['version'],
        ];
    }

    private function pngDimensions(string $png): ?array
    {
        if (strlen($png) > self::MAX_IMAGE_BYTES || !str_ends_with($png, "\x00\x00\x00\x00IEND\xae\x42\x60\x82")) return null;
        $image = @getimagesizefromstring($png);
        if ($image === false || $image[2] !== IMAGETYPE_PNG) return null;
        [$width, $height] = $image;
        return $width > 0 && $height > 0 && $width <= 12000 && $height <= 12000 && $width * $height <= 40000000
            ? [$width, $height] : null;
    }

    private function renderDxf(string $path): string
    {
        $unavailable = 'DXF rendering is unavailable on this Hub server. PNG uploads are available.';
        if (!function_exists('proc_open')) throw new RuntimeException($unavailable, 503);
        $output = tempnam(sys_get_temp_dir(), 'erc-dxf-');
        if ($output === false) throw new RuntimeException($unavailable, 503);

        $windows = PHP_OS_FAMILY === 'Windows';
        $defaultPython = is_executable('/opt/erc-hub-dxf/bin/python') ? '/opt/erc-hub-dxf/bin/python' : '/usr/bin/python3';
        $python = $this->dxfPython !== null ? [$this->dxfPython] : ($windows ? ['py', '-3'] : [$defaultPython]);
        $null = $windows ? 'NUL' : '/dev/null';
        $process = null;
        try {
            $process = @proc_open([...$python, '-I', '-B', __DIR__ . '/schematic-dxf/render.py', $path, $output],
                [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']], $pipes);
            if (!is_resource($process)) throw new RuntimeException($unavailable, 503);
            $deadline = hrtime(true) + self::DXF_RENDER_SECONDS * 1_000_000_000;
            while (($status = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new InvalidArgumentException('This DXF took too long to render. Try a simpler drawing or export it as PNG.');
                }
                usleep(50_000);
            }
            if (in_array($status['exitcode'], [3, 126, 127], true)) throw new RuntimeException($unavailable, 503);
            if ($status['exitcode'] !== 0) throw new InvalidArgumentException('The DXF could not be rendered. Choose a DXF with visible drawing content.');
            $png = file_get_contents($output, false, null, 0, self::MAX_IMAGE_BYTES + 1);
            if ($png === false) throw new RuntimeException($unavailable, 503);
            return $png;
        } finally {
            if (is_resource($process)) proc_close($process);
            unlink($output);
        }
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
                if ($png === false || strlen($png) !== $sheet['bytes']
                    || $this->pngDimensions($png) !== [$sheet['width'], $sheet['height']]) {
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
