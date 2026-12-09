<?php

declare(strict_types=1);

function hub_schematic_api(string $path, string $method, array $user, bool $head = false): never
{
    header('Cache-Control: private, no-store, max-age=0');
    try {
        if (!ERCHub\SchematicRepository::canView($user)) {
            hub_json(['ok' => false, 'error' => 'Schematic Viewer access is required.'], 403);
        }
        if (!hub_portal_settings()->schematicViewerEnabled()) {
            hub_json(['ok' => false, 'error' => 'Schematic Viewer is disabled site-wide.'], 403);
        }
        if ($method === 'GET' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/sheets/([1-9]\d*)\z#', $path, $ids)) {
            $png = hub_schematics()->drawing($user, (int) $ids[1], (int) $ids[2]);
            header('Content-Type: image/png');
            header('Content-Length: ' . strlen($png));
            header('X-Content-Type-Options: nosniff');
            header('Cross-Origin-Resource-Policy: same-origin');
            header('Content-Security-Policy: sandbox');
            if (!$head) echo $png;
            exit;
        }
        if ($method === 'GET' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/sheets/([1-9]\d*)/annotations\z#', $path, $ids)) {
            $setId = (int) $ids[1];
            hub_json([
                'ok' => true, 'annotations' => hub_schematics()->annotations($user, $setId, (int) $ids[2]),
                'last_seen' => hub_schematics()->lastSeen($user, $setId),
                'categories' => hub_schematics()->annotationCategories($user, $setId),
            ]);
        }
        if ($method === 'POST' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/annotation-categories(?:/([1-9]\d*)(/delete)?)?\z#', $path, $ids)) {
            $categoryId = isset($ids[2]) ? (int) $ids[2] : null;
            $deleting = ($ids[3] ?? '') === '/delete';
            $category = hub_schematics()->changeAnnotationCategory($user, (int) $ids[1], $categoryId, hub_json_input(), $deleting);
            hub_json(['ok' => true, 'category' => $category], $categoryId === null ? 201 : 200);
        }
        if ($method === 'POST' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/sheets/([1-9]\d*)/annotations/([1-9]\d*)/last-seen\z#', $path, $ids)) {
            $marked = hub_json_input()['marked'] ?? null;
            if (!is_bool($marked)) throw new InvalidArgumentException('Choose to set or clear Last Seen.');
            $lastSeen = hub_schematics()->setLastSeen($user, (int) $ids[1], (int) $ids[2], (int) $ids[3], $marked);
            hub_json(['ok' => true, 'last_seen' => $lastSeen]);
        }
        if ($method === 'POST' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/sheets/([1-9]\d*)/annotations(?:/([1-9]\d*)(/delete)?)?\z#', $path, $match)) {
            if (($user['position'] ?? '') !== 'Administrator') {
                hub_json(['ok' => false, 'error' => 'Only Administrators can modify schematic annotations.'], 403);
            }
            $annotationId = isset($match[3]) ? (int) $match[3] : null;
            $deleting = ($match[4] ?? '') === '/delete';
            if ($annotationId === null && $deleting) hub_json(['ok' => false, 'error' => 'Schematic annotation action not found.'], 404);
            if ($deleting) {
                hub_schematics()->deleteAnnotation($user, (int) $match[1], (int) $match[2], $annotationId, hub_json_input());
                hub_json(['ok' => true]);
            }
            $annotation = hub_schematics()->saveAnnotation($user, (int) $match[1], (int) $match[2], $annotationId, hub_json_input());
            hub_json(['ok' => true, 'annotation' => $annotation], $annotationId === null ? 201 : 200);
        }
        if ($method === 'POST' && ($path === '/api/schematics/sheets'
            || preg_match('#\A/api/schematics/sets/([1-9]\d*)/sheets(?:/([1-9]\d*))?\z#', $path, $drawingIds))) {
            if (empty($user['can_write_schematics'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to change schematic drawings.'], 403);
            }
            $upload = $_FILES['drawing'] ?? [];
            if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
                || !is_string($upload['name'] ?? null) || !is_uploaded_file($upload['tmp_name'])) {
                throw new InvalidArgumentException('Choose a PNG up to 8 MB or a DXF up to 30 MB.');
            }
            $setId = isset($drawingIds[1]) ? (int) $drawingIds[1] : null;
            $sheetId = isset($drawingIds[2]) ? (int) $drawingIds[2] : null;
            $drawing = hub_schematics()->saveDrawing($user, $setId, $sheetId, $_POST, $upload['tmp_name'], $upload['name']);
            hub_flash('success', $sheetId === null ? 'Drawing added.' : 'Drawing replaced.');
            hub_json(['ok' => true, 'drawing' => $drawing], $sheetId === null ? 201 : 200);
        }
        if ($path === '/api/schematics/sets' && $method === 'POST') {
            if (empty($user['can_write_schematics'])) {
                hub_json(['ok' => false, 'error' => 'You do not have permission to import schematic sets.'], 403);
            }
            $upload = $_FILES['archive'] ?? [];
            if (in_array($upload['error'] ?? UPLOAD_ERR_NO_FILE, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
                throw new InvalidArgumentException('Choose a Ubitrac ZIP of up to 30 MB.');
            }
            if (($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($upload['tmp_name'] ?? null)
                || !is_uploaded_file($upload['tmp_name'])) {
                throw new InvalidArgumentException('Choose a Ubitrac ZIP to import.');
            }
            $set = hub_schematics()->importZip($user, $_POST['name'] ?? null, $upload['tmp_name']);
            hub_flash('success', $set['existing'] ? 'This schematic set was already imported.' : 'Schematic set imported.');
            hub_json(['ok' => true, 'set' => $set], $set['existing'] ? 200 : 201);
        }
        if ($method === 'POST' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/cameras(?:/([1-9]\d*))?\z#', $path, $match)) {
            $cameraId = isset($match[2]) ? (int) $match[2] : null;
            $camera = hub_schematics()->saveCamera($user, (int) $match[1], $cameraId, hub_json_input());
            hub_json(['ok' => true, 'camera' => $camera], $cameraId === null ? 201 : 200);
        }
        if ($method === 'POST' && preg_match('#\A/api/schematics/sets/([1-9]\d*)/(rename|archive|restore)\z#', $path, $match)) {
            hub_schematics()->updateSet($user, (int) $match[1], $match[2], hub_json_input());
            hub_flash('success', match ($match[2]) {
                'rename' => 'Schematic set renamed.',
                'archive' => 'Schematic set archived.',
                'restore' => 'Schematic set restored.',
            });
            hub_json(['ok' => true]);
        }
    } catch (RuntimeException $error) {
        if (!in_array($error->getCode(), [403, 404, 409, 503], true)) throw $error;
        hub_json(['ok' => false, 'error' => $error->getMessage()], $error->getCode());
    }
    hub_json(['ok' => false, 'error' => 'Schematic Viewer action not found.'], 404);
}

function hub_schematic_page(array $query, array $user, array $common): never
{
    header('Cache-Control: private, no-store, max-age=0');
    header('Referrer-Policy: no-referrer');
    $archived = ($query['view'] ?? null) === 'archive';
    try {
        if (!ERCHub\SchematicRepository::canView($user)) throw new RuntimeException('Schematic Viewer access is required.', 403);
        if (($common['siteSettings']['schematic_viewer_enabled'] ?? '1') !== '1') {
            throw new RuntimeException('Schematic Viewer is disabled site-wide.', 403);
        }
        $set = isset($query['set']) ? filter_var($query['set'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
        $sheet = isset($query['sheet']) ? filter_var($query['sheet'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
        if ($set === false || $sheet === false) throw new RuntimeException('That schematic could not be found.', 404);
        $schematics = hub_schematics()->library($user, $archived, $set, $sheet);
    } catch (RuntimeException $error) {
        if (!in_array($error->getCode(), [403, 404], true)) throw $error;
        hub_render('not-found', $common + [
            'pageTitle' => $error->getCode() === 403 ? 'Access denied' : 'Schematic not found',
            'activePage' => 'tools-schematics',
            'message' => $error->getMessage(),
        ], $error->getCode());
    }
    hub_render('schematics', $common + [
        'pageTitle' => 'Schematic Viewer',
        'activePage' => 'tools-schematics',
        'schematics' => $schematics,
        'pageStyles' => ['schematics.css'],
        'pageScripts' => ['schematics.js'],
    ]);
}
