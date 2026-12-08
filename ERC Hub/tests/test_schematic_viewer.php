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
    CREATE TABLE hub_schematic_sets (id INTEGER PRIMARY KEY, name TEXT NOT NULL, archive_sha256 TEXT NOT NULL UNIQUE,
        imported_by_user_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP, archived_at TEXT, version INTEGER NOT NULL DEFAULT 1);
    CREATE TABLE hub_schematic_sheets (id INTEGER PRIMARY KEY, set_id INTEGER NOT NULL REFERENCES hub_schematic_sets(id),
        sort_order INTEGER NOT NULL, name TEXT NOT NULL, width INTEGER NOT NULL, height INTEGER NOT NULL, png BLOB NOT NULL,
        UNIQUE(set_id, sort_order));
    CREATE TABLE hub_schematic_cameras (id INTEGER PRIMARY KEY, set_id INTEGER NOT NULL REFERENCES hub_schematic_sets(id),
        camera_number TEXT NOT NULL, asset_id TEXT NOT NULL, maintenance_status TEXT NOT NULL, version INTEGER NOT NULL DEFAULT 1,
        UNIQUE(set_id, camera_number));');
$db->exec("INSERT INTO hub_user_capabilities (user_id, capability, effect) VALUES
    (2, 'read_schematics', 'allow'), (3, 'write_schematics', 'allow'), (5, 'off_schematics', 'allow')");
$db->exec("INSERT INTO hub_position_capabilities VALUES ('Supervisor', 'read_schematics')");
$permissions = new PermissionRepository($db);
$account = static function (int $id, string $position) use ($permissions): array {
    $identity = ['id' => $id, 'position' => $position];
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
    && !PermissionRepository::allowsRankWrite($reader, '/api/schematics/sets/1/cameras', 'POST'), 'A restricted role reached a schematic route.');

$repository = new SchematicRepository($db);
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
try {
    if (getenv('ERC_SCHEMATIC_VIEWER_FIXTURE') === '1') {
        $set = $repository->importZip($admin, 'Example college', $valid);
        $repository->saveCamera($admin, $set['id'], null, [
            'camera_number' => '012', 'asset_id' => 'EQ-120', 'maintenance_status' => 'scheduled',
        ]);
        $repository->saveCamera($admin, $set['id'], null, ['camera_number' => '7', 'asset_id' => 'EQ-007']);
        $user = $admin;
        $schematics = $repository->library($user);
        for ($number = 3; $number <= 43; $number++) {
            $schematics['sheets'][] = ['id' => $number, 'name' => 'Example drawing ' . $number, 'width' => 640, 'height' => 420];
        }
        echo json_encode(['html' => renderViewer($schematics, $user), 'png' => base64_encode($png), 'zip' => base64_encode(file_get_contents($valid))], JSON_THROW_ON_ERROR);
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

    $readOnlyHtml = renderViewer($repository->library($reader, false, $setId), $reader);
    check(str_contains($readOnlyHtml, 'Camera register') && str_contains($readOnlyHtml, 'C-012')
        && !str_contains($readOnlyHtml, 'data-schematic-camera-add')
        && !str_contains($readOnlyHtml, 'data-schematic-camera-dialog'), 'The register exposed edit controls to a reader.');

    $repository->updateSet($writer, $added['id'], 'rename', ['version' => 1, 'name' => 'Updated title']);
    mustReject(fn () => $repository->updateSet($admin, $added['id'], 'archive', ['version' => 1]), 409, 'An outdated archive overwrote a newer edit.');
    mustReject(fn () => $repository->updateSet($writer, $added['id'], 'archive', ['version' => 2]), 403, 'A writer could archive a set.');
    $repository->updateSet($admin, $added['id'], 'archive', ['version' => 2]);
    check($repository->library($reader)['sets'] === [], 'An archived set remained in the active library.');
    mustReject(fn () => $repository->drawing($reader, $added['id'], $sheetId), 404, 'Archived drawing bytes were still accessible to a reader.');
    mustReject(fn () => $repository->library($reader, true), 403, 'Readers could browse the archive.');
    check($repository->drawing($admin, $added['id'], $sheetId) === $png, 'A manager could not open an archived drawing.');
    check($repository->library($admin, true, $setId)['cameras'] === [$updatedCamera], 'Archiving lost the camera register.');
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

    if (isset($argv[1])) {
        $source = $repository->importZip($admin, 'Cambridge Regional College', $argv[1]);
        $college = $repository->library($reader, false, $source['id']);
        check($source['sheet_count'] === 43 && count($college['sheets']) === 43, 'The Cambridge export did not yield all 43 sheets.');
        foreach ($college['sheets'] as $drawing) {
            check(str_starts_with($repository->drawing($reader, $source['id'], $drawing['id']), "\x89PNG\r\n"), 'A Cambridge drawing was unavailable.');
        }
        echo "Cambridge export checked in isolated storage. All 43 drawings imported and opened.\n";
    }
    echo "Schematic viewer imports, rollback, permissions, ordering, archive, restore and camera records passed.\n";
} finally {
    foreach ([$valid, $badPath, $badImage] as $path) unlink($path);
}
