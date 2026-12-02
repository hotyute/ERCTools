<?php
declare(strict_types=1);

putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';

$rotaPlaygroundPath = '/admin/playground/rota-lab';
$navigation = hub_site_editor();
$matchingLinks = array_filter($navigation->customNavigation(), static function (array $item) use ($rotaPlaygroundPath): bool {
    $path = (string) parse_url($item['url'], PHP_URL_PATH);
    return rtrim(rawurldecode($path), '/') === $rotaPlaygroundPath;
});
$legacyIds = array_filter(
    array_merge(...array_values($navigation->navigation())),
    static fn (string $id): bool => $id === 'admin-rota-lab'
);
echo json_encode([
    'matching_custom_links' => count($matchingLinks),
    'matching_menu_items' => count($legacyIds),
    'notice_board_lab' => isset(ERCHub\SiteEditorRepository::adminNavigationItems([
        'position' => 'Administrator', 'can_manage_permissions' => true, 'can_manage_portal' => true,
    ])['admin-notice-board-lab']),
], JSON_THROW_ON_ERROR), PHP_EOL;
