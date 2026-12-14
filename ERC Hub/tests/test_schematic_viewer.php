<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/SchematicRepository.php';
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
require_once dirname(__DIR__) . '/src/PermissionRepository.php';

use ERCHub\ObserverAccess;
use ERCHub\PermissionRepository;
use ERCHub\SchematicRepository;

function check(bool $passed, string $message): void
{
    if (!$passed) throw new RuntimeException($message);
}

function mustReject(callable $action, int $code, string $message): void
{
    try {
        $action();
    } catch (Throwable $error) {
        check($error->getCode() === $code, $message . ' Unexpected error: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException($message);
}

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $url): string { return $url; }
function renderViewer(array $schematics, array $user): string
{
    ob_start();
    include dirname(__DIR__) . '/views/schematics.php';
    return ob_get_clean();
}

$db = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys = ON;
    CREATE TABLE hub_position_capabilities (position_name TEXT NOT NULL, capability TEXT NOT NULL);
    CREATE TABLE hub_user_capabilities (user_id INTEGER NOT NULL, capability TEXT NOT NULL, effect TEXT NOT NULL);
    CREATE TABLE hub_schematic_sets (id INTEGER PRIMARY KEY, name TEXT NOT NULL, archive_sha256 TEXT UNIQUE,
        imported_by_user_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP, archived_at TEXT, version INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE hub_schematic_sheets (id INTEGER PRIMARY KEY, set_id INTEGER NOT NULL REFERENCES hub_schematic_sets(id),
        sort_order INTEGER NOT NULL, name TEXT NOT NULL, width INTEGER NOT NULL, height INTEGER NOT NULL, png BLOB NOT NULL, version INTEGER NOT NULL DEFAULT 1,
        UNIQUE(set_id, sort_order));
    CREATE TABLE hub_schematic_cameras (id INTEGER PRIMARY KEY, set_id INTEGER NOT NULL REFERENCES hub_schematic_sets(id),
        camera_number TEXT NOT NULL, asset_id TEXT NOT NULL, maintenance_status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1,
        UNIQUE(set_id, camera_number));
    CREATE TABLE hub_schematic_annotation_categories (id INTEGER PRIMARY KEY AUTOINCREMENT,
        set_id INTEGER NOT NULL REFERENCES hub_schematic_sets(id) ON DELETE CASCADE,
        name TEXT NOT NULL COLLATE NOCASE, version INTEGER NOT NULL DEFAULT 1, UNIQUE(set_id, name));
    CREATE TABLE hub_schematic_annotations (id INTEGER PRIMARY KEY, sheet_id INTEGER NOT NULL REFERENCES hub_schematic_sheets(id),
        kind TEXT NOT NULL, label TEXT NOT NULL, area TEXT NOT NULL DEFAULT "", secondary_area TEXT NOT NULL DEFAULT "",
        category_id INTEGER REFERENCES hub_schematic_annotation_categories(id) ON DELETE SET NULL,
        colour TEXT NOT NULL, opacity REAL NOT NULL, border_width REAL NOT NULL,
        geometry_json TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1, created_by_user_id INTEGER, updated_by_user_id INTEGER,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP, updated_at TEXT DEFAULT CURRENT_TIMESTAMP, deleted_at TEXT);
    CREATE TABLE hub_schematic_last_seen (set_id INTEGER PRIMARY KEY REFERENCES hub_schematic_sets(id) ON DELETE CASCADE,
        annotation_id INTEGER NOT NULL REFERENCES hub_schematic_annotations(id) ON DELETE CASCADE,
        marked_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
    CREATE TABLE hub_site_edit_audit (id INTEGER PRIMARY KEY, action TEXT NOT NULL, target_key TEXT NOT NULL,
        previous_value TEXT, new_value TEXT, actor_user_id INTEGER, actor_username TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP);');
$db->exec("INSERT INTO hub_user_capabilities (user_id, capability, effect) VALUES
    (2, 'read_schematics', 'allow'), (3, 'write_schematics', 'allow'), (5, 'off_schematics', 'allow')");
$db->exec("INSERT INTO hub_position_capabilities VALUES ('Supervisor', 'read_schematics')");
$permissions = new PermissionRepository($db);
$account = static function (int $id, string $position) use ($permissions): array {
    $identity = ['id' => $id, 'username' => "synthetic-user-$id", 'position' => $position];
    return $identity + $permissions->flagsFor($identity);
};
$admin = $account(1, 'Administrator');
$reader = $account(2, 'ERC');
$writer = $account(3, 'ERC');
$unassigned = $account(4, 'ERC');
$off = $account(5, 'Supervisor');
$observer = $account(6, 'Observer');
check($admin['can_manage_schematics'] && $writer['can_write_schematics'] && !$writer['can_manage_schematics']
    && $reader['can_view_schematics'] && !$reader['can_write_schematics'] && !$unassigned['can_view_schematics']
    && !$off['can_view_schematics'] && !$observer['can_view_schematics'], 'Schematic Viewer power levels were resolved incorrectly.');
check(!ObserverAccess::allows($observer, '/api/schematics/sets/1/sheets/1', 'GET')
    && !PermissionRepository::allowsRankAccess($off, '/tools/schematics')
    && !PermissionRepository::allowsRankWrite($reader, '/api/schematics/sets', 'POST')
    && !PermissionRepository::allowsRankWrite($reader, '/api/schematics/sets/1/sheets/1', 'POST')
    && !PermissionRepository::allowsRankWrite($reader, '/api/schematics/sets/1/sheets/1/annotations/1/last-seen', 'POST')
    && !PermissionRepository::allowsRankWrite($reader, '/api/schematics/sets/1/cameras', 'POST'), 'A restricted role reached a schematic route.');

$dxfPython = getenv('ERC_SCHEMATIC_DXF_TEST_PYTHON') ?: null;
$repository = new SchematicRepository($db, $dxfPython);
$sampleImage = imagecreatetruecolor(640, 420);
$paper = imagecolorallocate($sampleImage, 249, 251, 252);
$ink = imagecolorallocate($sampleImage, 34, 69, 86);
$line = imagecolorallocate($sampleImage, 28, 134, 119);
imagefill($sampleImage, 0, 0, $paper);
imagerectangle($sampleImage, 60, 50, 580, 370, $ink);
imagestring($sampleImage, 5, 80, 69, 'SYNTHETIC DRAWING FOR VIEWER TEST', $ink);
for ($point = 100; $point <= 500; $point += 100) {
    imagerectangle($sampleImage, $point, 140, $point + 55, 190, $line);
    imageline($sampleImage, $point + 28, 190, $point + 28, 296, $ink);
}
imageline($sampleImage, 100, 296, 550, 296, $ink);
ob_start();
imagepng($sampleImage);
$png = ob_get_clean();
$sheet = static fn (int $sequence, string $name, string $image, int $width = 640): array =>
    ['id' => $sequence, 'sequence' => $sequence, 'name' => $name, 'width' => $width, 'height' => 420, 'image' => $image,
        'rooms' => [['name' => 'SYNTHETIC_METADATA_MUST_STAY_OUT_OF_THE_VIEWER']]];
$makeZip = static function (array $sheets, array $images): string {
    $path = tempnam(sys_get_temp_dir(), 'schematic-test-');
    $zip = new ZipArchive();
    check($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Could not create the ZIP fixture.');
    $zip->addFromString('schematics.json', json_encode(['version' => 1, 'schematics' => $sheets], JSON_THROW_ON_ERROR));
    foreach ($images as $entry => $data) $zip->addFromString($entry, $data);
    $zip->close();
    return $path;
};
$valid = $makeZip(
    [$sheet(2, 'Second sheet', 'drawings/two.png'), $sheet(1, 'First sheet', 'drawings/one.png')],
    ['drawings/one.png' => $png, 'drawings/two.png' => $png, 'drawings/one.dxf' => 'Ignored source fixture']
);
$badPath = $makeZip([$sheet(1, 'Wrong path', '../one.png')], ['../one.png' => $png]);
$badImage = $makeZip(
    [$sheet(1, 'Valid first sheet', 'drawings/first.png'), $sheet(2, 'Wrong dimensions', 'drawings/second.png', 641)],
    ['drawings/first.png' => $png, 'drawings/second.png' => $png]
);
$drawingFile = tempnam(sys_get_temp_dir(), 'schematic-drawing-test-');
try {
    if (getenv('ERC_SCHEMATIC_VIEWER_FIXTURE') === '1') {
        $empty = $repository->library($admin);
        $set = $repository->importZip($admin, 'Example college', $valid);
        $repository->saveCamera($admin, $set['id'], null, [
            'camera_number' => '012', 'asset_id' => 'EQ-120', 'maintenance_status' => 'scheduled',
        ]);
        $repository->saveCamera($admin, $set['id'], null, ['camera_number' => '7', 'asset_id' => 'EQ-007']);
        $category = $repository->changeAnnotationCategory($admin, $set['id'], null, ['name' => 'Checklist']);
        $user = $admin;
        $fixtureSheetId = $repository->library($user)['sheet']['id'];
        $repository->saveAnnotation($admin, $set['id'], $fixtureSheetId, null, [
            'kind' => 'crosshair', 'label' => 'Assembly point', 'colour' => '#d97706', 'opacity' => .8, 'border_width' => 3,
            'area' => 'Example hall', 'secondary_area' => 'Example entrance',
            'category_id' => $category['id'],
            'geometry' => ['x' => .12, 'y' => .16, 'width' => .18, 'height' => .22],
        ]);
        $repository->saveAnnotation($admin, $set['id'], $fixtureSheetId, null, [
            'kind' => 'oval', 'label' => 'Reception', 'colour' => '#0e7264', 'opacity' => .55, 'border_width' => 3,
            'geometry' => ['x' => .56, 'y' => .18, 'width' => .24, 'height' => .28],
        ]);
        $repository->saveAnnotation($admin, $set['id'], $fixtureSheetId, null, [
            'kind' => 'polygon', 'label' => 'Synthetic zone', 'colour' => '#7c3aed', 'opacity' => .65, 'border_width' => 2.5,
            'geometry' => ['points' => [['x' => .2, 'y' => .65], ['x' => .42, 'y' => .58], ['x' => .55, 'y' => .82], ['x' => .25, 'y' => .88]]],
        ]);
        $schematics = $repository->library($user);
        for ($number = 3; $number <= 43; $number++) {
            $schematics['sheets'][] = ['id' => $number, 'name' => 'Example drawing ' . $number, 'width' => 640, 'height' => 420, 'version' => 1];
        }
        echo json_encode([
            'html' => renderViewer($schematics, $user),
            'readerHtml' => renderViewer($repository->library($reader), $reader),
            'emptyHtml' => renderViewer($empty, $user),
            'annotations' => $schematics['annotations'],
            'categories' => $schematics['categories'],
            'sheetId' => $fixtureSheetId,
            'png' => base64_encode($png), 'zip' => base64_encode(file_get_contents($valid)),
        ], JSON_THROW_ON_ERROR);
        return;
    }

    mustReject(fn () => $repository->library($unassigned), 403, 'Ordinary staff could list restricted drawings.');
    mustReject(fn () => $repository->importZip($reader, 'Too much access', $valid), 403, 'A reader could import drawings.');
    mustReject(fn () => $repository->importZip($admin, 'Bad path', $badPath), 0, 'The import accepted a path outside the drawings folder.');
    mustReject(fn () => $repository->importZip($admin, 'Bad image', $badImage), 0, 'The import accepted a false drawing size.');
    check(!$db->inTransaction() && $repository->library($admin)['sets'] === [], 'A broken import left a partial set.');

    $added = $repository->importZip($writer, 'Example college', $valid);
    check($added['sheet_count'] === 2 && !$added['existing'], 'Import did not create the two indexed sheets.');
    $first = $repository->library($reader, false, $added['id']);
    check(array_column($first['sheets'], 'name') === ['First sheet', 'Second sheet']
        && !str_contains(json_encode($first, JSON_THROW_ON_ERROR), 'SYNTHETIC_METADATA'), 'The list lost the export order or retained extraneous metadata.');
    $sheetId = $first['sheet']['id'];
    check($repository->drawing($reader, $added['id'], $sheetId) === $png, 'The authorised image did not match its original.');
    mustReject(fn () => $repository->drawing($unassigned, $added['id'], $sheetId), 403, 'An unauthorised account could fetch a drawing directly.');
    mustReject(fn () => $repository->drawing($reader, $added['id'] + 1, $sheetId), 404, 'A sheet could be fetched through another set.');
    check($repository->importZip($admin, 'Duplicate import', $valid)['id'] === $added['id'], 'Retry created a duplicate set.');
    check($first['cameras'] === [], 'An imported set unexpectedly contained camera records.');
    $setId = $added['id'];
    $cameraInput = ['camera_number' => ' c-012 ', 'asset_id' => 'EQ/120', 'maintenance_status' => 'due'];
    mustReject(fn () => $repository->saveCamera($reader, $setId, null, $cameraInput), 403, 'A reader could add a camera record.');
    mustReject(fn () => $repository->saveCamera($writer, $setId, null, array_replace($cameraInput, ['maintenance_status' => 'invalid'])),
        0, 'An unsupported camera maintenance status was accepted.');
    $camera = $repository->saveCamera($writer, $setId, null, $cameraInput);
    check($camera['camera_number'] === 'C-012' && $camera['asset_id'] === 'EQ/120' && $camera['version'] === 1
        && $repository->library($reader, false, $setId, $sheetId)['cameras'] === [$camera],
        'A camera record did not save and load with its schematic set.');
    mustReject(fn () => $repository->saveCamera($writer, $setId, null, $cameraInput), 409, 'A duplicate camera number was accepted.');
    $cameraEdit = array_replace($camera, ['maintenance_status' => 'complete']);
    mustReject(fn () => $repository->saveCamera($reader, $setId, $camera['id'], $cameraEdit), 403, 'A reader could edit a camera record.');
    $updatedCamera = $repository->saveCamera($writer, $setId, $camera['id'], $cameraEdit);
    check($updatedCamera['version'] === 2 && $updatedCamera['maintenance_status'] === 'complete', 'The camera record did not update.');
    mustReject(fn () => $repository->saveCamera($writer, $setId, $camera['id'], $cameraEdit), 409, 'A stale camera edit overwrote a newer save.');

    $crosshairInput = [
        'kind' => 'crosshair', 'label' => 'Synthetic muster point', 'colour' => '#D97706', 'opacity' => .65, 'border_width' => 3,
        'geometry' => ['x' => .2, 'y' => .25, 'width' => .16, 'height' => .2],
    ];
    mustReject(fn () => $repository->saveAnnotation($writer, $setId, $sheetId, null, $crosshairInput), 403,
        'A schematic writer who was not an Administrator could add an annotation.');
    mustReject(fn () => $repository->saveAnnotation($reader, $setId, $sheetId, null, $crosshairInput), 403,
        'A schematic reader could add an annotation.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, array_replace($crosshairInput, ['colour' => 'red'])),
        0, 'An invalid annotation colour was accepted.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, array_replace($crosshairInput, ['unexpected' => true])),
        0, 'An unsupported annotation field was accepted.');
    foreach (['area', 'secondary_area'] as $field) {
        mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, array_replace($crosshairInput, [$field => str_repeat('a', 121)])),
            0, "An oversized $field name was accepted.");
    }
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, array_replace($crosshairInput,
        ['geometry' => ['x' => .95, 'y' => .2, 'width' => .2, 'height' => .2]])), 0, 'Out-of-drawing annotation geometry was accepted.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, array_replace($crosshairInput, ['opacity' => '.5'])),
        0, 'A string was accepted instead of a numeric annotation opacity.');
    $crosshair = $repository->saveAnnotation($admin, $setId, $sheetId, null, $crosshairInput);
    check($crosshair['version'] === 1 && $crosshair['colour'] === '#d97706' && $crosshair['area'] === '' && $crosshair['secondary_area'] === ''
        && $repository->annotations($reader, $setId, $sheetId) === [$crosshair], 'A crosshair did not persist for an authorised reader.');
    $annotationPayload = static fn (array $annotation): array => array_intersect_key(
        $annotation, array_flip(['kind', 'label', 'area', 'secondary_area', 'category_id', 'colour', 'opacity', 'border_width', 'geometry', 'version'])
    );
    $crosshairEdit = array_replace($crosshairInput, [
        'label' => 'Updated synthetic label', 'area' => '  Example workshop  ', 'secondary_area' => '  Example studio  ',
        'opacity' => .4, 'border_width' => 4.5,
        'geometry' => ['x' => .3, 'y' => .3, 'width' => .24, 'height' => .26], 'version' => 1,
    ]);
    $updatedCrosshair = $repository->saveAnnotation($admin, $setId, $sheetId, $crosshair['id'], $crosshairEdit);
    check($updatedCrosshair['version'] === 2 && $updatedCrosshair['geometry']['x'] === .3
        && $updatedCrosshair['border_width'] === 4.5 && $updatedCrosshair['area'] === 'Example workshop'
        && $updatedCrosshair['secondary_area'] === 'Example studio'
        && $repository->annotations($reader, $setId, $sheetId) === [$updatedCrosshair], 'Annotation edits did not persist.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, $crosshair['id'], $crosshairEdit), 409,
        'A stale annotation edit overwrote a newer save.');
    $audit = $db->query('SELECT action, previous_value, new_value, actor_username FROM hub_site_edit_audit ORDER BY id')->fetchAll();
    check(array_column($audit, 'action') === ['schematic_annotation_created', 'schematic_annotation_updated']
        && $audit[0]['previous_value'] === null && str_contains($audit[1]['previous_value'], 'Synthetic muster point')
        && str_contains($audit[1]['new_value'], 'Updated synthetic label')
        && $audit[1]['actor_username'] === 'synthetic-user-1',
        'Annotation creation and editing did not produce before/after audit records.');
    $auditedAnnotation = json_decode($audit[1]['new_value'], true, flags: JSON_THROW_ON_ERROR);
    check($auditedAnnotation['area'] === 'Example workshop' && $auditedAnnotation['secondary_area'] === 'Example studio',
        'The audit record did not include both area names.');
    $auditCount = count($audit);
    $legacyPayload = array_diff_key($annotationPayload($updatedCrosshair), ['area' => true, 'secondary_area' => true]);
    $unchanged = $repository->saveAnnotation($admin, $setId, $sheetId, $crosshair['id'], $legacyPayload);
    check($unchanged === $updatedCrosshair && (int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === $auditCount,
        'A no-op save without the area fields changed the annotation or created an audit entry.');
    $oval = $repository->saveAnnotation($admin, $setId, $sheetId, null, [
        'kind' => 'oval', 'label' => 'Synthetic oval', 'area' => 'Example gallery', 'secondary_area' => 'Example annex',
        'colour' => '#0e7264', 'opacity' => .5, 'border_width' => 2,
        'geometry' => ['x' => .55, 'y' => .2, 'width' => .2, 'height' => .3],
    ]);
    check($oval['area'] === 'Example gallery' && $oval['secondary_area'] === 'Example annex', 'A new annotation did not save both area names.');
    $clearSecondary = array_replace($annotationPayload($oval), ['secondary_area' => '']);
    $clearedSecondary = $repository->saveAnnotation($admin, $setId, $sheetId, $oval['id'], $clearSecondary);
    check($clearedSecondary['version'] === 2 && $clearedSecondary['area'] === 'Example gallery' && $clearedSecondary['secondary_area'] === '',
        'Clearing only the secondary area did not save a new version with the original area.');
    $clearedOval = $repository->saveAnnotation($admin, $setId, $sheetId, $oval['id'], array_replace($annotationPayload($clearedSecondary), ['area' => '']));
    check($clearedOval['area'] === '' && $clearedOval['version'] === 3, 'Clearing only the area did not save a new version.');
    $polygonInput = [
        'kind' => 'polygon', 'label' => 'Synthetic zone', 'area' => 'Example gallery', 'colour' => '#7c3aed', 'opacity' => .35, 'border_width' => 2.5,
        'geometry' => ['points' => [['x' => .1, 'y' => .65], ['x' => .35, 'y' => .6], ['x' => .4, 'y' => .85], ['x' => .15, 'y' => .9]]],
    ];
    $polygon = $repository->saveAnnotation($admin, $setId, $sheetId, null, $polygonInput);
    check(count($repository->annotations($reader, $setId, $sheetId)) === 3 && $oval['kind'] === 'oval' && $polygon['kind'] === 'polygon'
        && $polygon['area'] === 'Example gallery',
        'Oval and polygon annotations did not persist together.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, array_replace($polygonInput,
        ['geometry' => ['points' => [['x' => .1, 'y' => .1], ['x' => .2, 'y' => .2]]]])), 0, 'A polygon with fewer than three points was accepted.');
    $secondSheetId = $first['sheets'][1]['id'];
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $secondSheetId, $crosshair['id'], $annotationPayload($updatedCrosshair)), 409,
        'An annotation could be edited through another sheet.');
    mustReject(fn () => $repository->setLastSeen($reader, $setId, $sheetId, $crosshair['id'], true), 403,
        'A reader could set Last Seen.');
    mustReject(fn () => $repository->setLastSeen($writer, $setId, $secondSheetId, $crosshair['id'], true), 409,
        'A marker could be set through the wrong drawing.');
    $firstMark = $repository->setLastSeen($writer, $setId, $sheetId, $crosshair['id'], true);
    check($firstMark['annotation_id'] === $crosshair['id'] && $firstMark['sheet_id'] === $sheetId
        && str_ends_with($firstMark['marked_at'], 'Z')
        && $repository->library($reader, false, $setId, $secondSheetId)['last_seen'] === $firstMark,
        'Last Seen did not load across the drawings in the set.');
    $otherDrawingAnnotation = $repository->saveAnnotation($admin, $setId, $secondSheetId, null, $crosshairInput);
    $replacementMark = $repository->setLastSeen($writer, $setId, $secondSheetId, $otherDrawingAnnotation['id'], true);
    check($replacementMark['annotation_id'] === $otherDrawingAnnotation['id']
        && $repository->setLastSeen($writer, $setId, $sheetId, $crosshair['id'], false) === $replacementMark
        && $repository->setLastSeen($writer, $setId, $secondSheetId, $otherDrawingAnnotation['id'], true) === $replacementMark
        && (int) $db->query('SELECT COUNT(*) FROM hub_schematic_last_seen')->fetchColumn() === 1,
        'Replacing or retrying Last Seen left duplicate markers or cleared the wrong annotation.');
    check($repository->setLastSeen($writer, $setId, $secondSheetId, $otherDrawingAnnotation['id'], false) === null
        && $repository->lastSeen($reader, $setId) === null, 'A writer could not clear Last Seen.');
    $markerAudit = $db->query("SELECT action, previous_value, new_value, actor_username FROM hub_site_edit_audit
        WHERE action LIKE 'schematic_last_seen_%' ORDER BY id")->fetchAll();
    check(array_column($markerAudit, 'action') === ['schematic_last_seen_set', 'schematic_last_seen_set', 'schematic_last_seen_cleared']
        && $markerAudit[1]['actor_username'] === $writer['username']
        && json_decode($markerAudit[1]['previous_value'], true, flags: JSON_THROW_ON_ERROR) === $firstMark
        && json_decode($markerAudit[1]['new_value'], true, flags: JSON_THROW_ON_ERROR) === $replacementMark,
        'The audit did not record the actor and previous marker for the replacement.');

    mustReject(fn () => $repository->deleteAnnotation($writer, $setId, $sheetId, $polygon['id'], ['version' => 1]), 403,
        'A non-Administrator could delete an annotation.');
    $repository->setLastSeen($writer, $setId, $sheetId, $polygon['id'], true);
    $repository->deleteAnnotation($admin, $setId, $sheetId, $polygon['id'], ['version' => 1]);
    check(array_column($repository->annotations($reader, $setId, $sheetId), 'id') === [$crosshair['id'], $oval['id']],
        'A deleted annotation remained visible.');
    check((int) $db->query('SELECT COUNT(*) FROM hub_schematic_last_seen')->fetchColumn() === 0,
        'Deleting the marked annotation left a Last Seen marker.');
    mustReject(fn () => $repository->setLastSeen($writer, $setId, $sheetId, $polygon['id'], true), 409,
        'A deleted annotation could be marked Last Seen.');
    $deleteAudit = $db->query("SELECT previous_value, new_value FROM hub_site_edit_audit WHERE action = 'schematic_annotation_deleted'")->fetch();
    check(str_contains($deleteAudit['previous_value'], 'Synthetic zone') && $deleteAudit['new_value'] === null,
        'Annotation deletion did not retain its audited previous value.');

    $readOnlyHtml = renderViewer($repository->library($reader, false, $setId), $reader);
    check(str_contains($readOnlyHtml, 'Camera register') && str_contains($readOnlyHtml, 'C-012')
        && !str_contains($readOnlyHtml, 'data-schematic-camera-add')
        && !str_contains($readOnlyHtml, 'data-schematic-camera-dialog'), 'The register exposed edit controls to a reader.');
    check(str_contains($readOnlyHtml, 'data-annotation-layer') && str_contains($readOnlyHtml, 'data-annotation-tool="info"')
        && !preg_match('/data-annotation-tool="(?:select|crosshair|oval|polygon)"/', $readOnlyHtml)
        && !str_contains($readOnlyHtml, 'data-schematic-annotation-dialog') && !str_contains($readOnlyHtml, 'data-last-seen-action'),
        'The read-only viewer exposed annotation editing controls.');
    check(!str_contains($readOnlyHtml, 'data-schematic-add-drawing') && !str_contains($readOnlyHtml, 'data-schematic-replace-drawing'),
        'The read-only viewer exposed upload controls.');
    $writerHtml = renderViewer($repository->library($writer, false, $setId), $writer);
    check(str_contains($writerHtml, 'data-schematic-camera-add') && str_contains($writerHtml, 'data-last-seen-action')
        && !preg_match('/data-annotation-tool="(?:select|crosshair|oval|polygon)"/', $writerHtml)
        && !str_contains($writerHtml, 'data-annotation-edit'),
        'A non-Administrator schematic writer received annotation editing controls.');

    $repository->updateSet($writer, $added['id'], 'rename', ['version' => 1, 'name' => 'Updated title']);
    mustReject(fn () => $repository->updateSet($admin, $added['id'], 'archive', ['version' => 1]), 409, 'An outdated archive overwrote a newer edit.');
    mustReject(fn () => $repository->updateSet($writer, $added['id'], 'archive', ['version' => 2]), 403, 'A writer could archive a set.');
    $repository->updateSet($admin, $added['id'], 'archive', ['version' => 2]);
    check($repository->library($reader)['sets'] === [], 'An archived set remained in the active library.');
    mustReject(fn () => $repository->drawing($reader, $added['id'], $sheetId), 404, 'Archived drawing bytes were still accessible to a reader.');
    mustReject(fn () => $repository->library($reader, true), 403, 'Readers could browse the archive.');
    check($repository->drawing($admin, $added['id'], $sheetId) === $png, 'A manager could not open an archived drawing.');
    check($repository->library($admin, true, $setId)['cameras'] === [$updatedCamera], 'Archiving lost the camera register.');
    check(count($repository->library($admin, true, $setId)['annotations']) === 2, 'Archiving lost visible annotation history.');
    $archivedAuditCount = (int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn();
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null, $crosshairInput), 404,
        'An archived drawing accepted a new annotation.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, $crosshair['id'], $annotationPayload($updatedCrosshair)), 409,
        'An archived drawing accepted an annotation edit.');
    mustReject(fn () => $repository->deleteAnnotation($admin, $setId, $sheetId, $crosshair['id'], ['version' => $updatedCrosshair['version']]), 409,
        'An archived drawing accepted an annotation deletion.');
    mustReject(fn () => $repository->setLastSeen($admin, $setId, $sheetId, $crosshair['id'], true), 409,
        'An archived drawing accepted a Last Seen marker.');
    check((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === $archivedAuditCount
        && !$db->inTransaction(), 'A blocked archive edit wrote an audit record or left a transaction open.');
    mustReject(fn () => $repository->saveCamera($admin, $setId, $camera['id'], $updatedCamera), 409, 'An archived register accepted an edit.');
    mustReject(fn () => $repository->saveCamera($admin, $setId, null, $cameraInput), 404, 'An archived register accepted a new camera record.');
    $repository->updateSet($admin, $added['id'], 'restore', ['version' => 3]);
    $restored = $repository->library($reader, false, $setId);
    check($restored['set']['name'] === 'Updated title' && $restored['cameras'] === [$updatedCamera], 'Restore lost the updated title or register.');

    $db->exec("INSERT INTO hub_schematic_sets (name, archive_sha256) VALUES ('Other set', 'test-other-set')");
    $otherSet = (int) $db->lastInsertId();
    $otherCamera = $repository->saveCamera($writer, $otherSet, null, $cameraInput);
    mustReject(fn () => $repository->saveCamera($writer, $otherSet, $camera['id'], $updatedCamera), 409, 'A camera record could be edited through another set.');
    check($repository->library($reader, false, $otherSet)['cameras'] === [$otherCamera], 'Camera numbers were not isolated between sets.');

    $name = ['name' => 'Reference notes'];
    mustReject(fn () => $repository->changeAnnotationCategory($writer, $setId, null, $name), 403, 'A writer could manage categories.');
    mustReject(fn () => $repository->annotationCategories($unassigned, $setId), 403, 'An unauthorised account could list categories.');
    $category = $repository->changeAnnotationCategory($admin, $setId, null, $name);
    $otherCategory = $repository->changeAnnotationCategory($admin, $otherSet, null, $name);
    mustReject(fn () => $repository->changeAnnotationCategory($admin, $setId, null, ['name' => 'reference notes']), 409,
        'A duplicate category name was saved.');
    check($repository->library($reader, false, $setId, $secondSheetId)['categories'] === [$category],
        'Category definitions were not shared across drawings or isolated to the selected set.');
    mustReject(fn () => $repository->saveAnnotation($admin, $setId, $sheetId, null,
        $crosshairInput + ['category_id' => $otherCategory['id']]), 409, 'A category from another set could be assigned.');
    $assign = static fn (array $annotation): array => array_replace($annotationPayload($annotation), ['category_id' => $category['id']]);
    $assigned = $repository->saveAnnotation($admin, $setId, $sheetId, $crosshair['id'], $assign($updatedCrosshair));
    $assignedSecond = $repository->saveAnnotation($admin, $setId, $secondSheetId, $otherDrawingAnnotation['id'], $assign($otherDrawingAnnotation));
    check($repository->annotations($reader, $setId, $sheetId)[0] === $assigned
        && $repository->annotations($reader, $setId, $secondSheetId) === [$assignedSecond]
        && $assigned['category_id'] === $category['id'], 'An assigned category did not persist on both drawings.');
    check($repository->saveAnnotation($admin, $setId, $sheetId, $crosshair['id'], array_diff_key($annotationPayload($assigned), ['category_id' => true])) === $assigned,
        'An older annotation editor cleared a saved category.');
    $renamed = $repository->changeAnnotationCategory($admin, $setId, $category['id'], ['name' => 'Reference', 'version' => 1]);
    mustReject(fn () => $repository->changeAnnotationCategory($admin, $setId, $category['id'], ['version' => 1], true), 409,
        'A stale delete removed a renamed category.');
    check($renamed['version'] === 2 && $repository->annotationCategories($reader, $setId) === [$renamed], 'The renamed category did not persist.');
    $repository->changeAnnotationCategory($admin, $setId, $category['id'], ['version' => 2], true);
    check($repository->annotationCategories($reader, $setId) === [] && $repository->annotationCategories($reader, $otherSet) === [$otherCategory]
        && $repository->annotations($reader, $setId, $sheetId)[0] === array_replace($assigned, ['category_id' => null, 'version' => $assigned['version'] + 1])
        && $repository->annotations($reader, $setId, $secondSheetId) === [array_replace($assignedSecond, ['category_id' => null, 'version' => $assignedSecond['version'] + 1])],
        'Deleting a category should only remove its assignments and preserve the annotations.');
    $categoryAudit = $db->prepare('SELECT action, previous_value, new_value FROM hub_site_edit_audit WHERE target_key = ? ORDER BY id');
    $categoryAudit->execute(["schematic-set:$setId/annotation-category:{$category['id']}"]);
    $history = $categoryAudit->fetchAll();
    check(array_column($history, 'action') === ['schematic_annotation_category_created', 'schematic_annotation_category_updated', 'schematic_annotation_category_deleted']
        && json_decode($history[1]['new_value'], true, flags: JSON_THROW_ON_ERROR) === $renamed && $history[2]['new_value'] === null,
        'Category management did not record creation, renaming and removal in the audit.');

    file_put_contents($drawingFile, $png);
    $drawingData = ['name' => 'Added drawing'];
    mustReject(fn () => $repository->saveDrawing($reader, $setId, null, $drawingData, $drawingFile, 'page.png'), 403,
        'A reader could upload a drawing.');
    mustReject(fn () => $repository->saveDrawing($writer, null, null, $drawingData, $drawingFile, 'page.png'), 0,
        'A standalone drawing created a set without a name.');
    $db->exec("UPDATE hub_schematic_sheets SET sort_order = 65535 WHERE id = $secondSheetId");
    $extra = $repository->saveDrawing($writer, $setId, null, $drawingData, $drawingFile, 'page.PNG');
    check($extra['version'] === 1 && $extra['set_id'] === $setId && $repository->drawing($reader, $setId, $extra['id']) === $png
        && array_column($repository->library($reader, false, $setId)['sheets'], 'name') === ['First sheet', 'Second sheet', 'Added drawing'],
        'A single PNG did not append to the existing set in order.');
    $newSet = $repository->saveDrawing($writer, null, null, $drawingData + ['set_name' => 'Synthetic standalone set'], $drawingFile, 'page.png');
    $anotherSet = $repository->saveDrawing($writer, null, null, $drawingData + ['set_name' => 'Second standalone set'], $drawingFile, 'page.png');
    check($newSet['set_id'] !== $anotherSet['set_id'] && $repository->library($reader, false, $newSet['set_id'])['sheet']['id'] === $newSet['id'],
        'A drawing could not create a new set independently of a ZIP.');
    check($repository->importZip($admin, 'Duplicate import', $valid)['id'] === $setId, 'Standalone imports interfered with ZIP deduplication.');

    $annotationsBefore = $repository->annotations($reader, $setId, $sheetId);
    $markerBefore = $repository->setLastSeen($writer, $setId, $sheetId, $crosshair['id'], true);
    $replacementData = ['name' => 'Revised first sheet', 'version' => 1];
    mustReject(fn () => $repository->saveDrawing($writer, $newSet['set_id'], $sheetId, $replacementData, $drawingFile, 'page.png'), 409,
        'A drawing could be replaced through the wrong set.');
    file_put_contents($drawingFile, 'broken image');
    mustReject(fn () => $repository->saveDrawing($writer, $setId, $sheetId, $replacementData, $drawingFile, 'page.png'), 0,
        'A corrupt PNG replaced a valid drawing.');
    check($repository->drawing($reader, $setId, $sheetId) === $png, 'An unsuccessful replacement changed the original drawing.');
    $revisedImage = imagecreatetruecolor(320, 240);
    imagepng($revisedImage, $drawingFile);
    $revised = $repository->saveDrawing($writer, $setId, $sheetId, $replacementData, $drawingFile, 'page.png');
    check($revised['id'] === $sheetId && $revised['version'] === 2 && $revised['width'] === 320 && $revised['height'] === 240
        && $repository->drawing($reader, $setId, $sheetId) === file_get_contents($drawingFile)
        && $repository->annotations($reader, $setId, $sheetId) === $annotationsBefore && $repository->lastSeen($reader, $setId) === $markerBefore,
        'Replacing the drawing did not preserve its identity, annotations and Last Seen marker.');
    mustReject(fn () => $repository->saveDrawing($writer, $setId, $sheetId, $replacementData, $drawingFile, 'page.png'), 409,
        'A stale upload overwrote a newer drawing.');
    $repository->updateSet($admin, $newSet['set_id'], 'archive', ['version' => 1]);
    mustReject(fn () => $repository->saveDrawing($writer, $newSet['set_id'], null, $drawingData, $drawingFile, 'page.png'), 404,
        'An archived set accepted a new drawing.');
    $replacementAudit = $db->query("SELECT previous_value, new_value FROM hub_site_edit_audit WHERE action = 'schematic_drawing_replaced'")->fetch();
    check(str_contains($replacementAudit['previous_value'], 'First sheet') && str_contains($replacementAudit['new_value'], 'Revised first sheet'),
        'The audit omitted the previous and replacement drawing metadata.');

    if ($dxfPython !== null) {
        mustReject(fn () => $repository->saveDrawing($writer, $setId, $sheetId, ['name' => 'Invalid DXF', 'version' => 2], $drawingFile, 'example.dxf'), 0,
            'A file with a DXF extension was accepted without valid DXF content.');
        file_put_contents($drawingFile, "0\nSECTION\n2\nENTITIES\n0\nLINE\n8\n0\n10\n0\n20\n0\n11\n40\n21\n20\n0\nENDSEC\n0\nEOF\n");
        $cadDrawing = $repository->saveDrawing($writer, $setId, $sheetId, ['name' => 'Revised CAD sheet', 'version' => 2], $drawingFile, 'example.DXF');
        $cadImage = getimagesizefromstring($repository->drawing($reader, $setId, $sheetId));
        check($cadDrawing['version'] === 3 && $cadImage[2] === IMAGETYPE_PNG && $cadImage[0] === $cadDrawing['width']
            && $cadImage[1] === $cadDrawing['height'] && $repository->annotations($reader, $setId, $sheetId) === $annotationsBefore,
            'The real DXF renderer did not replace the image and preserve annotations.');
        echo "DXF conversion and replacement passed using the configured renderer.\n";
    }

    if (isset($argv[1])) {
        $source = $repository->importZip($admin, 'Cambridge Regional College', $argv[1]);
        $college = $repository->library($reader, false, $source['id']);
        check($source['sheet_count'] === 43 && count($college['sheets']) === 43, 'The Cambridge export did not yield all 43 sheets.');
        foreach ($college['sheets'] as $drawing) {
            check(str_starts_with($repository->drawing($reader, $source['id'], $drawing['id']), "\x89PNG\r\n"), 'A Cambridge drawing was unavailable.');
        }
        echo "Cambridge export checked in isolated storage. All 43 drawings imported and opened.\n";
    }
    echo "Schematic viewer ZIP and single PNG imports, replacement, permissions, audit, annotation preservation and categories passed.\n";
} finally {
    foreach ([$valid, $badPath, $badImage, $drawingFile] as $path) unlink($path);
}
