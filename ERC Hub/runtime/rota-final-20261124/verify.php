<?php
declare(strict_types=1);

putenv('ERC_HUB_CONFIG=/etc/erc-hub/config.php');
require '/var/www/erc/src/bootstrap.php';

$admin = ['position' => 'Administrator', 'can_manage_permissions' => true, 'can_manage_portal' => true];
$default = ERCHub\SiteEditorRepository::adminNavigationItems($admin);
$saved = hub_site_editor()->navigation()['admin'];
if (isset($default['admin-rota-lab']) || in_array('admin-rota-lab', $saved, true)
    || !isset($default['admin-notice-board-lab']) || method_exists(ERCHub\PortalSettingsRepository::class, 'swapRotaLayout')) {
    throw new RuntimeException('Rota Playground retirement failed its navigation or settings checks.');
}
echo 'Admin navigation verified. Live Rota layout: ', hub_portal_settings()->rotaLiveLayout(), PHP_EOL;
