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
        if (!in_array($error->getCode(), [403, 404, 409], true)) throw $error;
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
