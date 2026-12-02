<?php

declare(strict_types=1);

ob_start();
require __DIR__ . '/test_site_navigation.php';
ob_end_clean();

$repository = new ERCHub\SiteEditorRepository($db);
$repository->saveNavigation([], true, $admin);
$custom = $repository->createNavigationItem(['list' => 'tools', 'label' => 'Cross-menu policy', 'url' => '/resources/policy', 'icon' => '◇'], $admin)['item'];
$before = $repository->state($admin);
$orders = $before['navigation'];
$move = static function (string $id, string $destination) use (&$orders): void {
    foreach ($orders as &$ids) $ids = array_values(array_diff($ids, [$id]));
    unset($ids);
    $orders[$destination][] = $id;
};
$move('test-centre', 'resources');
$move('training', 'resources');
$move('sops', 'resources');
$move($custom['id'], 'main');
$saved = $repository->saveNavigation($orders, false, $admin);
check($saved['navigation'] === $orders && $orders['training-menu'] === [], 'Moving the last links out of a menu was not saved.');
$repository = new ERCHub\SiteEditorRepository($db);
check($repository->navigation() === $orders, 'Cross-menu locations changed on refresh.');
$move('leave', 'training-menu');
$repository->saveNavigation($orders, false, $admin);
$repository = new ERCHub\SiteEditorRepository($db);
check($repository->navigation()['training-menu'] === ['leave'], 'A link could not move into an empty menu.');
check(array_column($repository->navigationModulesFor('training-menu', $admin), 'id') === ['leave'], 'Landing-page modules did not follow the saved location.');
check(count(array_merge(...array_values($repository->navigation()))) === count(array_unique(array_merge(...array_values($before['navigation'])))), 'Cross-menu moves lost or duplicated an item.');
$repository->setNavigationItemEnabled('tools-workplace', false, $admin);
$move('leave', 'tools');
$orders['tools'] = array_values(array_diff($orders['tools'], ['leave']));
array_splice($orders['tools'], array_search('tools-workplace', $orders['tools'], true) + 1, 0, ['leave']);
$saved = $repository->saveNavigation($orders, false, $admin);
check(in_array('leave', $saved['effective_disabled_navigation'], true), 'A moved link did not inherit its destination section visibility.');
$move('leave', 'resources');
$saved = $repository->saveNavigation($orders, false, $admin);
check(!in_array('leave', $saved['effective_disabled_navigation'], true), 'A link retained the old section visibility after moving out.');
$snapshot = $repository->navigation();
try {
    $repository->saveNavigation($before['navigation'], false, ['id' => 2, 'username' => 'staff', 'position' => 'ERC']);
    throw new LogicException('Staff changed shared navigation.');
} catch (RuntimeException $error) {
    if ($error instanceof LogicException) throw $error;
}
check($repository->navigation() === $snapshot && !$db->inTransaction(), 'A permission failure changed the menu layout.');
$repository->saveNavigation([], true, $admin);
if (getenv('ERC_NAVIGATION_CROSS_MENU_FIXTURE') === '1') {
    echo renderNavigation($repository, $admin);
} else {
    echo "Cross-menu navigation persistence, empty menus, custom links, visibility inheritance and permissions passed.\n";
}
