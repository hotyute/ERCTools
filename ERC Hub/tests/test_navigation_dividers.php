<?php

declare(strict_types=1);

// Reuse the isolated navigation database and rendering helpers.
ob_start();
require __DIR__ . '/test_site_navigation.php';
ob_end_clean();

$repository = new ERCHub\SiteEditorRepository($db);
$repository->saveNavigation([], true, $admin);
$heading = $repository->createNavigationItem(['list' => 'resources', 'kind' => 'heading', 'label' => 'WORKSPACE'], $admin)['item'];
$visual = $repository->createNavigationItem(['list' => 'resources', 'kind' => 'heading', 'break' => true, 'label' => '', 'ends_section' => false], $admin)['item'];
$boundary = $repository->createNavigationItem(['list' => 'resources', 'kind' => 'heading', 'break' => true, 'label' => 'Outside section'], $admin)['item'];
check($visual['kind'] === 'break' && $visual['ends_section'] === false, 'A visual divider was not created with its explicit flag.');
check($boundary['ends_section'] === true, 'An omitted divider mode did not retain the old break behaviour.');

$orders = $repository->navigation();
$resourceIds = [$heading['id'], 'notice-board', 'messages', $visual['id'], 'leave', 'hours-tracker', 'appraisals', $boundary['id'], 'school-reports', 'daily-tasks'];
foreach ($orders as &$ids) $ids = array_values(array_diff($ids, $resourceIds));
unset($ids);
$orders['resources'] = $resourceIds;
$repository->saveNavigation($orders, false, $admin);

// An actual old JSON record has no flag; it must still end its section.
$legacyItems = $repository->customNavigation();
foreach ($legacyItems as &$item) {
    if ($item['id'] === $boundary['id']) unset($item['ends_section']);
}
unset($item);
$db->prepare('UPDATE hub_site_editor_settings SET setting_json = ? WHERE setting_key = ?')
    ->execute([json_encode($legacyItems, JSON_THROW_ON_ERROR), 'custom_navigation_items_v1']);
$repository = new ERCHub\SiteEditorRepository($db);
check(array_values(array_filter($repository->customNavigation(), static fn (array $item): bool => $item['id'] === $boundary['id']))[0]['ends_section'] === true, 'Legacy dividers changed meaning on refresh.');

// A visual line inherits its section's disabled state, including following links.
$repository->setNavigationItemEnabled($heading['id'], false, $admin);
$disabled = $repository->effectiveDisabledNavigation();
foreach (['notice-board', 'messages', $visual['id'], 'leave', 'hours-tracker', 'appraisals'] as $id) {
    check(in_array($id, $disabled, true), "$id escaped a disabled section across a visual divider.");
}
check(!in_array($boundary['id'], $disabled, true) && !in_array('school-reports', $disabled, true), 'A section-ending divider failed to end inherited disabling.');
check(array_column($repository->navigationModulesFor('resources', $admin), 'id') === ['school-reports', 'daily-tasks'], 'Landing cards ignored divider inheritance.');

$result = $repository->setNavigationBreakMode($visual['id'], true, $admin);
check($result['item']['ends_section'] === true, 'Editing a divider did not save its mode.');
check(!in_array('leave', $result['effective_disabled_navigation'], true), 'A newly section-ending divider did not release following links.');
check($repository->navigation() === $orders, 'Editing a divider reordered navigation.');
$repository = new ERCHub\SiteEditorRepository($db);
check(array_values(array_filter($repository->customNavigation(), static fn (array $item): bool => $item['id'] === $visual['id']))[0]['ends_section'] === true, 'A divider mode did not survive refresh.');
$repository->setNavigationBreakMode($visual['id'], false, $admin);
check(in_array('leave', $repository->effectiveDisabledNavigation(), true), 'Switching back to a visual line did not restore inherited section state.');
$repository->setNavigationItemEnabled($heading['id'], true, $admin);
$repository->setNavigationItemEnabled($visual['id'], false, $admin);
check(!in_array('leave', $repository->effectiveDisabledNavigation(), true), 'Disabling only a visual divider hid its following links.');
$repository->setNavigationItemEnabled($visual['id'], true, $admin);

$before = $repository->customNavigation();
foreach ([$heading['id'], 'leave', 'custom-0000000000000000'] as $invalidId) {
    try {
        $repository->setNavigationBreakMode($invalidId, false, $admin);
        throw new LogicException('A non-divider or missing item accepted a divider mode.');
    } catch (InvalidArgumentException) { }
    check(!$db->inTransaction() && $repository->customNavigation() === $before, 'An invalid divider update left partial changes.');
}
try {
    $repository->setNavigationBreakMode($visual['id'], true, ['id' => 2, 'position' => 'ERC']);
    throw new LogicException('A non-administrator changed a divider.');
} catch (RuntimeException $error) {
    if ($error instanceof LogicException) throw $error;
}
check($repository->customNavigation() === $before, 'A permission failure altered a divider.');

$markup = renderNavigation($repository, $admin);
check(str_contains($markup, 'data-site-menu-ends-section'), 'Divider creation has no section-break checkbox.');
check((bool) preg_match('/data-site-nav-id="' . $visual['id'] . '"[^>]*data-nav-divider="true"[^>]*data-nav-section-break="false"/', $markup), 'A visual divider is not marked correctly in the shared sidebar renderer.');
check((bool) preg_match('/data-site-nav-id="' . $boundary['id'] . '"[^>]*data-nav-divider="true"[^>]*data-nav-section-break="true"/', $markup), 'A legacy section boundary lost its sidebar flag.');
check(str_contains($markup, 'data-site-navigation-break-mode') && str_contains($markup, 'class="sr-only" data-site-divider-mode-label>Inside section</span>'), 'Existing divider modes lost their accessible labels.');
check(str_contains($markup, 'data-site-navigation-divider-icon') && str_contains($markup, 'data-divider-inside-symbol'), 'Compact divider symbols are missing.');

if (getenv('ERC_NAVIGATION_DIVIDER_FIXTURE') === '1') {
    echo renderNavigation($repository, $admin, 'site-settings', false, 'navigation-preview');
} else {
    echo "Navigation divider creation, editing, legacy defaults, inheritance, permissions and rendering checks passed.\n";
}
