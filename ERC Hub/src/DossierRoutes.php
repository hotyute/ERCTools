<?php

declare(strict_types=1);

function hub_dossier_api(string $path, string $method, array $user): never
{
    $typeRequest = preg_match('#^/api/dossier/types(?:/(custom-[a-f0-9]{16}))?$#D', $path, $typeMatch) === 1;
    $entryRequest = preg_match('#^/api/dossier/entries(?:/([1-9]\d*)(?:/(archive|restore))?)?$#D', $path, $match) === 1;
    $key = $typeMatch[1] ?? null;
    $id = isset($match[1]) ? (int) $match[1] : null;
    $action = $match[2] ?? '';
    $deleting = $method === 'DELETE' && ($key !== null || $id !== null) && $action === '';
    if ((!$typeRequest && !$entryRequest) || ($method !== 'POST' && !$deleting)) {
        hub_json(['ok' => false, 'error' => 'Dossier endpoint not found.'], 404);
    }
    $allowed = $typeRequest || $action !== '' || $deleting ? !empty($user['can_manage_dossier']) : !empty($user['can_write_dossier']);
    if (!$allowed) {
        hub_json(['ok' => false, 'error' => 'You do not have permission to make this Dossier change.'], 403);
    }

    $payload = hub_json_input();
    try {
        if ($deleting) {
            if ($key !== null) {
                hub_dossier()->deleteType($key, $payload);
                hub_flash('success', 'Dossier entry type deleted.');
            } else {
                hub_dossier()->deleteEntry($id, $payload);
                hub_flash('success', 'Dossier entry deleted.');
            }
            hub_json(['ok' => true]);
        }
        if ($typeRequest) {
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
    $general = ($query['view'] ?? '') === 'general'
        || ($parentId === null && $section === 'all' && trim($search) === '' && $page > 1);
    $canWrite = !empty($user['can_write_dossier']);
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
        $dossier = hub_dossier()->browse($section, $search, $page, $parentId, $general);
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 404) throw $error;
        hub_render('not-found', $common + [
            'pageTitle' => 'Entry not found', 'activePage' => 'tools-dossier', 'message' => $error->getMessage(),
        ], 404);
    }
    $showShelf = $parentId === null && $dossier['section'] === 'all' && $dossier['query'] === '' && !$general;
    hub_render('dossier', $common + [
        'pageTitle' => 'Dossier',
        'activePage' => 'tools-dossier',
        'dossier' => $dossier,
        'dossierShelf' => $showShelf ? hub_dossier()->dossiers() : null,
        'dossierGeneral' => $general,
        'canWriteDossier' => $canWrite,
        'canManageDossier' => $canManage,
        'dossierFilingTabs' => $canWrite && $dossier['section'] !== 'archive' ? hub_dossier()->filingTabs() : [],
        'enableIconPicker' => $canManage,
        'pageStyles' => ['dossier.css'],
        'pageScripts' => ['dossier.js'],
    ]);
}
