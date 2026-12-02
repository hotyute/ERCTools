<?php

declare(strict_types=1);

function hub_dossier_api(string $path, string $method, array $user): never
{
    if ($method !== 'POST' || !preg_match('#^/api/dossier/entries(?:/([1-9]\d*)(?:/(archive|restore))?)?$#D', $path, $match)) {
        hub_json(['ok' => false, 'error' => 'Dossier endpoint not found.'], 404);
    }
    $action = $match[2] ?? '';
    $allowed = $action === '' ? !empty($user['can_write_dossier']) : !empty($user['can_manage_dossier']);
    if (!$allowed) {
        hub_json(['ok' => false, 'error' => 'You do not have permission to make this Dossier change.'], 403);
    }

    $id = isset($match[1]) ? (int) $match[1] : null;
    $payload = hub_json_input();
    try {
        if ($action === '') {
            hub_dossier()->save($id, $payload, (int) $user['id']);
            hub_flash('success', $id === null ? 'Dossier entry added.' : 'Dossier entry updated.');
        } else {
            hub_dossier()->setArchived($id, $payload, $action === 'archive', (int) $user['id']);
            hub_flash('success', $action === 'archive' ? 'Dossier entry archived.' : 'Dossier entry restored.');
        }
    } catch (RuntimeException $error) {
        if ($error->getCode() !== 409) throw $error;
        hub_json(['ok' => false, 'error' => $error->getMessage()], 409);
    }
    hub_json(['ok' => true], $id === null ? 201 : 200);
}

function hub_dossier_page(array $query, array $user, array $common): never
{
    $section = is_string($query['section'] ?? null) ? $query['section'] : 'all';
    $search = is_string($query['q'] ?? null) ? $query['q'] : '';
    $page = filter_var($query['page'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
    $canManage = !empty($user['can_manage_dossier']);
    if ($section === 'archive' && !$canManage) {
        hub_render('not-found', $common + [
            'pageTitle' => 'Access denied', 'activePage' => 'tools-dossier',
            'message' => 'The Dossier archive is available to Dossier managers.',
        ], 403);
    }
    header('Cache-Control: private, no-store');
    hub_render('dossier', $common + [
        'pageTitle' => 'Dossier',
        'activePage' => 'tools-dossier',
        'dossier' => hub_dossier()->browse($section, $search, $page),
        'canWriteDossier' => !empty($user['can_write_dossier']),
        'canManageDossier' => $canManage,
        'pageStyles' => ['dossier.css'],
        'pageScripts' => ['dossier.js'],
    ]);
}
