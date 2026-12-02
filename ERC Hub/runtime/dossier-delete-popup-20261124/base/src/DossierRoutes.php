<?php

declare(strict_types=1);

function hub_dossier_api(string $path, string $method, array $user): never
{
    $typeRequest = preg_match('#^/api/dossier/types(?:/(custom-[a-f0-9]{16}))?$#D', $path, $typeMatch) === 1;
    if ($method !== 'POST' || (!$typeRequest && !preg_match('#^/api/dossier/entries(?:/([1-9]\d*)(?:/(archive|restore))?)?$#D', $path, $match))) {
        hub_json(['ok' => false, 'error' => 'Dossier endpoint not found.'], 404);
    }
    $action = $match[2] ?? '';
    $allowed = $typeRequest || $action !== '' ? !empty($user['can_manage_dossier']) : !empty($user['can_write_dossier']);
    if (!$allowed) {
        hub_json(['ok' => false, 'error' => 'You do not have permission to make this Dossier change.'], 403);
    }

    $id = isset($match[1]) ? (int) $match[1] : null;
    $payload = hub_json_input();
    try {
        if ($typeRequest) {
            $key = $typeMatch[1] ?? null;
            $savedType = hub_dossier()->saveType($key, $payload);
            hub_flash('success', $key === null ? 'Dossier entry type added.' : 'Dossier entry type updated.');
            hub_json(['ok' => true, 'type_key' => $savedType], $key === null ? 201 : 200);
        }
        if ($action === '') {
            $savedId = hub_dossier()->save($id, $payload, (int) $user['id']);
            hub_flash('success', $id === null ? 'Dossier entry added.' : 'Dossier entry updated.');
            hub_json(['ok' => true, 'id' => $savedId], $id === null ? 201 : 200);
        } else {
            hub_dossier()->setArchived($id, $payload, $action === 'archive', (int) $user['id']);
            hub_flash('success', $action === 'archive' ? 'Dossier entry archived.' : 'Dossier entry restored.');
        }
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 409) throw $error;
        hub_json(['ok' => false, 'error' => $error->getMessage()], 409);
    }
    hub_json(['ok' => true]);
}

function hub_dossier_page(array $query, array $user, array $common): never
{
    $section = is_string($query['section'] ?? null) ? $query['section'] : 'all';
    $search = is_string($query['q'] ?? null) ? $query['q'] : '';
    $page = filter_var($query['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
    $parentId = isset($query['parent']) ? filter_var($query['parent'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : null;
    $canManage = !empty($user['can_manage_dossier']);
    if ($section === 'archive' && !$canManage) {
        hub_render('not-found', $common + [
            'pageTitle' => 'Access denied', 'activePage' => 'tools-dossier',
            'message' => 'The Dossier archive is available to Dossier managers.',
        ], 403);
    }
    header('Cache-Control: private, no-store');
    try {
        if ($parentId === false) throw new RuntimeException('This Dossier entry could not be found.', 404);
        $dossier = hub_dossier()->browse($section, $search, $page, $parentId);
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 404) throw $error;
        hub_render('not-found', $common + [
            'pageTitle' => 'Entry not found', 'activePage' => 'tools-dossier', 'message' => $error->getMessage(),
        ], 404);
    }
    hub_render('dossier', $common + [
        'pageTitle' => 'Dossier',
        'activePage' => 'tools-dossier',
        'dossier' => $dossier,
        'canWriteDossier' => !empty($user['can_write_dossier']),
        'canManageDossier' => $canManage,
        'enableIconPicker' => $canManage,
        'pageStyles' => ['dossier.css'],
        'pageScripts' => ['dossier.js'],
    ]);
}
