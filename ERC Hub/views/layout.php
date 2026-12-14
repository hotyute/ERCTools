<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require_once dirname(__DIR__) . '/src/SiteEditorRepository.php';

$layoutActivePage = (string) ($activePage ?? '');
$layoutCanUseAdminMode = ERCHub\SiteEditorRepository::canUseAdminMode($user);
$layoutInAdminMode = $layoutCanUseAdminMode
    && ($layoutActivePage === 'admin' || str_starts_with($layoutActivePage, 'admin-'));
$siteSettings = is_array($siteSettings ?? null) ? $siteSettings : [];
$layoutPortalName = trim((string) ($siteSettings['portal_name'] ?? 'ERC Hub')) ?: 'ERC Hub';
$layoutWorkspaceLabel = trim((string) ($siteSettings['workspace_label'] ?? 'MANAGEMENT HUB')) ?: 'MANAGEMENT HUB';
$layoutStatusMessage = trim((string) ($siteSettings['status_message'] ?? 'Hub connected')) ?: 'Hub connected';
$layoutAdminTab = $layoutActivePage === 'admin' ? (string) ($activeTab ?? '') : '';
$siteEditorState = is_array($siteEditorState ?? null) ? $siteEditorState : [
    'can_edit' => false,
    'content' => [],
    'navigation' => [],
    'navigation_defaults' => [],
    'custom_navigation' => [],
    'hidden_navigation' => [],
    'disabled_navigation' => [],
    'effective_disabled_navigation' => [],
    'navigation_sizes' => [],
    'navigation_colours' => [],
    'text_sizes' => [],
    'text_bold' => [],
];
$layoutNavigation = is_array($siteEditorState['navigation'] ?? null) ? $siteEditorState['navigation'] : [];
$layoutCurrentPath = hub_path();
$layoutActiveNavigationId = match ($layoutActivePage) {
    'dashboard' => 'overview',
    'rota' => 'rota',
    'resources' => 'resources',
    'training-menu' => 'training-menu',
    'tests' => 'test-centre',
    'training' => 'training',
    'sops' => 'sops',
    'leave' => !empty($hoursTrackerOpen) ? 'hours-tracker' : 'leave',
    'appraisals' => 'appraisals',
    'daily-tasks' => 'daily-tasks',
    'messages' => 'messages',
    'tools-notices' => 'notice-board',
    'tools-reports' => 'school-reports',
    'tools-countries' => 'countries',
    'tools-event-calendar' => 'event-calendar',
    'tools-development-tracker' => 'development-tracker',
    'sentryp' => 'sentryp',
    'tools-sentryp-tracker' => 'sentryp-tracker',
    'tools-sentryp-trip-data' => 'sentryp-trip-data',
    'tools-templates' => 'wording-templates',
    'tools-dossier' => 'dossier',
    'tools-schematics' => 'schematic-viewer',
    'tools-calls' => 'call-log',
    'tools-it' => 'it-faults',
    'tools-brew-fund' => 'brew-fund',
    'logs' => 'logs',
    'logs-threat-levels' => 'threat-level-log',
    'team' => 'team',
    'admin-account-creator' => 'admin-account-creator',
    'admin-reminders' => 'admin-reminders',
    'admin-p-files' => 'admin-p-files',
    'admin-training' => 'admin-training',
    'admin-site-settings' => 'admin-site-settings',
    'admin-site-admin' => 'admin-site-admin',
    'admin-notice-board-lab' => 'admin-notice-board-lab',
    'admin-call-settings' => 'admin-call-settings',
    'admin' => match ($layoutAdminTab) {
        'tests' => 'admin-tests',
        'questions' => 'admin-questions',
        'assignments' => 'admin-assignments',
        'leave' => 'admin-leave-review',
        'balances' => 'admin-balances',
        'people' => 'admin-people',
        'powers' => 'admin-powers',
        'shifts' => 'admin-shifts',
        default => null,
    },
    default => null,
};
if ($layoutActiveNavigationId === null) {
    foreach ((is_array($siteEditorState['custom_navigation'] ?? null) ? $siteEditorState['custom_navigation'] : []) as $layoutCandidateItem) {
        if (!is_array($layoutCandidateItem)) {
            continue;
        }
        $layoutCandidatePath = parse_url((string) ($layoutCandidateItem['url'] ?? ''), PHP_URL_PATH);
        if (is_string($layoutCandidatePath) && $layoutCandidatePath === $layoutCurrentPath) {
            $layoutActiveNavigationId = (string) ($layoutCandidateItem['id'] ?? '');
            break;
        }
    }
}
$layoutActiveNavigationList = null;
if (is_string($layoutActiveNavigationId)) {
    foreach ($layoutNavigation as $layoutCandidateList => $candidateIds) {
        if (is_array($candidateIds) && in_array($layoutActiveNavigationId, $candidateIds, true)) {
            $layoutActiveNavigationList = $layoutCandidateList;
            break;
        }
    }
}
// The saved, interactive hierarchy owns submenu state. A built-in page keeps
// following its item after Administrators drag it between groups or to root.
$layoutResourcesMenuOpen = $layoutActivePage === 'resources' || $layoutActiveNavigationList === 'resources';
$layoutTrainingMenuOpen = $layoutActivePage === 'training-menu' || $layoutActiveNavigationList === 'training-menu';
$layoutToolsMenuOpen = $layoutActivePage === 'tools' || $layoutActiveNavigationList === 'tools';
$layoutSentrypMenuOpen = $layoutActivePage === 'sentryp' || $layoutActiveNavigationList === 'sentryp';
$layoutLogsMenuOpen = $layoutActivePage === 'logs' || $layoutActiveNavigationList === 'logs';
$siteCanEdit = !empty($siteEditorState['can_edit']);
$layoutUsesIconPicker = $siteCanEdit || !empty($enableIconPicker);
$layoutHiddenNavigation = array_fill_keys(
    array_map('strval', is_array($siteEditorState['hidden_navigation'] ?? null) ? $siteEditorState['hidden_navigation'] : []),
    true
);
$layoutDisabledNavigation = array_map(
    'strval',
    is_array($siteEditorState['effective_disabled_navigation'] ?? null) ? $siteEditorState['effective_disabled_navigation'] : []
);
$layoutNavigationVisible = static function (string $id) use ($layoutHiddenNavigation): bool {
    return !isset($layoutHiddenNavigation[$id]);
};
$layoutCustomNavigation = ['main' => [], 'resources' => [], 'training-menu' => [], 'tools' => [], 'sentryp' => [], 'logs' => [], 'admin' => []];
foreach ((is_array($siteEditorState['custom_navigation'] ?? null) ? $siteEditorState['custom_navigation'] : []) as $customNavigationItem) {
    if (!is_array($customNavigationItem)) {
        continue;
    }
    $customNavigationList = (string) ($customNavigationItem['list'] ?? '');
    if (isset($layoutCustomNavigation[$customNavigationList])) {
        $layoutCustomNavigation[$customNavigationList][] = $customNavigationItem;
    }
}
$layoutCustomNavigationActive = static function (array $item) use ($layoutCurrentPath): bool {
    $itemPath = parse_url((string) ($item['url'] ?? ''), PHP_URL_PATH);
    return is_string($itemPath) && $itemPath === $layoutCurrentPath;
};
$layoutNotificationCounts = is_array($notificationSummary['module_counts'] ?? null)
    ? $notificationSummary['module_counts']
    : [];
$layoutCanOpenMessages = ERCHub\PermissionRepository::allowsRankAccess($user, '/messages');
$layoutMessageUnread = (int) ($messageSummary['unread_count'] ?? 0);
$layoutNotificationPopovers = ['notification' => $notificationSummary ?? []];
if ($layoutCanOpenMessages) {
    $layoutNotificationPopovers['message-notification'] = $notificationSummary['messages'] ?? [];
}
$layoutNotificationBadge = static function (string $moduleId) use ($layoutNotificationCounts): string {
    $count = max(0, (int) ($layoutNotificationCounts[$moduleId] ?? 0));
    $label = $count === 1 ? '1 unread notification' : $count . ' unread notifications';
    return '<b class="nav-notification-badge" data-module-notification-badge="' . e($moduleId) . '"'
        . ($count === 0 ? ' hidden' : '')
        . ' aria-label="' . e($label) . '">' . e(min(99, $count)) . '</b>';
};
$siteEditorJson = json_encode(
    $siteEditorState,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#102a43">
  <meta name="description" content="ERC workplace tools, rota, leave and training hub.">
  <title><?= e($pageTitle ?? $layoutPortalName) ?> · <?= e($layoutPortalName) ?></title>
  <link rel="icon" type="image/x-icon" href="<?= e(hub_url('/favicon.ico?v=ag-lockdown')) ?>">
  <link rel="apple-touch-icon" href="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>">
  <link rel="stylesheet" href="<?= e(hub_asset_url('app.css')) ?>">
  <?php if ($layoutCanUseAdminMode): ?><link rel="stylesheet" href="<?= e(hub_asset_url('admin-mode.css')) ?>"><?php endif; ?>
  <?php if ($layoutUsesIconPicker): ?><link rel="stylesheet" href="<?= e(hub_asset_url('icon-picker.css')) ?>"><?php endif; ?>
  <?php foreach (($pageStyles ?? []) as $stylesheet): ?>
    <link rel="stylesheet" href="<?= e(hub_asset_url($stylesheet)) ?>">
  <?php endforeach; ?>
  <style data-site-navigation-visibility>
    <?php foreach ($layoutDisabledNavigation as $disabledNavigationId): ?>
    [data-site-nav-id="<?= e($disabledNavigationId) ?>"] { display: none !important; }
    <?php endforeach; ?>
  </style>
  <script src="<?= e(hub_asset_url('app.js')) ?>" defer></script>
  <?php if ($layoutUsesIconPicker): ?><script src="<?= e(hub_asset_url('icon-picker.js')) ?>" defer></script><?php endif; ?>
  <script src="<?= e(hub_asset_url('session-recovery.js')) ?>" defer></script>
  <script src="<?= e(hub_asset_url('site-editor.js')) ?>" defer></script>
  <?php foreach (($pageScripts ?? []) as $script): ?>
    <script src="<?= e(hub_asset_url($script)) ?>" defer></script>
  <?php endforeach; ?>
</head>
<body data-hub-icon-sprite="<?= e(ERCHub\HubIcon::spriteUrl()) ?>" data-hub-mode="<?= $layoutInAdminMode ? 'admin' : 'hub' ?>" data-appraisal-font="<?= e(($accountPreferences['appraisal_font'] ?? '') === 'formal' ? 'formal' : 'tahoma') ?>" data-base-url="<?= e(rtrim(hub_url('/'), '/')) ?>" data-csrf-token="<?= e($csrfToken ?? '') ?>" data-page="<?= e($activePage ?? '') ?>" data-user-id="<?= e($user['id']) ?>" data-notifications-live="<?= ($user['position'] ?? '') === 'Observer' ? '0' : '1' ?>" data-can-edit-site="<?= $siteCanEdit ? '1' : '0' ?>" data-session-idle-minutes="<?= e($sessionIdleMinutes ?? 10) ?>">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar">
      <a class="brand" href="<?= e(hub_url($layoutInAdminMode ? '/admin' : '/dashboard')) ?>" aria-label="<?= e($layoutInAdminMode ? 'Admin Overview' : $layoutPortalName . ' home') ?>">
        <img class="brand-logo" src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" width="288" height="220" alt="AG Lockdown">
        <span><strong>ERC</strong><small><?= e($layoutInAdminMode ? 'ADMIN MODE' : $layoutWorkspaceLabel) ?></small></span>
      </a>
      <nav class="main-nav" aria-label="Main navigation" data-site-nav-list="main" <?= $layoutInAdminMode ? 'hidden' : '' ?>>
        <a data-site-nav-id="overview" data-site-nav-label="Overview" class="<?= ($activePage ?? '') === 'dashboard' ? 'active' : '' ?>" href="<?= e(hub_url('/dashboard')) ?>" aria-labelledby="hub-nav-label-overview"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('overview') ?></span><span id="hub-nav-label-overview" data-site-edit-key="nav.overview">Overview</span></a>
        <?php if ($layoutNavigationVisible('rota')): ?><a data-site-nav-id="rota" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Rota" class="<?= ($activePage ?? '') === 'rota' ? 'active' : '' ?>" href="<?= e(hub_url('/rota')) ?>" aria-labelledby="hub-nav-label-rota"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('rota') ?></span><span id="hub-nav-label-rota" data-site-edit-key="nav.rota">Rota</span><?= $layoutNotificationBadge('rota') ?></a><?php endif; ?>
        <div data-site-nav-id="resources" data-site-nav-label="Resources" class="main-nav-group nav-menu-group<?= $layoutResourcesMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutResourcesMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutResourcesMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/resources')) ?>" aria-labelledby="hub-nav-label-resources"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('resources') ?></span><span id="hub-nav-label-resources" data-site-edit-key="nav.resources">Resources</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutResourcesMenuOpen ? 'true' : 'false' ?>" aria-controls="resources-submenu" aria-label="Toggle Resources submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="resources-submenu" data-nav-submenu data-site-nav-list="resources" <?= !$layoutResourcesMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('leave')): ?><a data-site-nav-id="leave" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Leave" class="<?= $layoutActiveNavigationId === 'leave' ? 'active' : '' ?>" href="<?= e(hub_url('/leave')) ?>" aria-labelledby="hub-nav-label-leave"><i aria-hidden="true"><?= ERCHub\HubIcon::module('leave') ?></i><span id="hub-nav-label-leave" data-site-edit-key="nav.leave">Leave</span><?= $layoutNotificationBadge('leave') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('hours-tracker')): ?><a data-site-nav-id="hours-tracker" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Hours Tracker" data-open-hours-tracker class="<?= $layoutActiveNavigationId === 'hours-tracker' ? 'active' : '' ?>" href="<?= e(hub_url('/leave?hours=1')) ?>" aria-labelledby="hub-nav-label-hours-tracker"><i aria-hidden="true"><?= ERCHub\HubIcon::module('hours-tracker') ?></i><span id="hub-nav-label-hours-tracker" data-site-edit-key="nav.hours_tracker">Hours Tracker</span><?php include __DIR__ . '/_hours-review-count.php'; ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('appraisals')): ?><a data-site-nav-id="appraisals" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Appraisals" class="<?= $layoutActivePage === 'appraisals' ? 'active' : '' ?>" href="<?= e(hub_url('/resources/appraisals')) ?>" aria-labelledby="hub-nav-label-appraisals"><i aria-hidden="true"><?= ERCHub\HubIcon::module('appraisals') ?></i><span id="hub-nav-label-appraisals" data-site-edit-key="nav.appraisals">Appraisals</span><?= $layoutNotificationBadge('appraisals') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('daily-tasks')): ?>
              <a data-site-nav-id="daily-tasks" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Daily Tasks" class="<?= $layoutActiveNavigationId === 'daily-tasks' ? 'active' : '' ?>" href="<?= e(hub_url('/resources/daily-tasks')) ?>" aria-labelledby="hub-nav-label-daily-tasks"><i aria-hidden="true"><?= ERCHub\HubIcon::module('daily-tasks') ?></i><span id="hub-nav-label-daily-tasks" data-site-edit-key="nav.daily_tasks">Daily Tasks</span><?= $layoutNotificationBadge('daily-tasks') ?></a>
            <?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['resources']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="training-menu" data-site-nav-label="Training" class="main-nav-group nav-menu-group<?= $layoutTrainingMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutTrainingMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutTrainingMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/training')) ?>" aria-labelledby="hub-nav-label-training-menu"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('training-menu') ?></span><span id="hub-nav-label-training-menu" data-site-edit-key="nav.training_menu">Training</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutTrainingMenuOpen ? 'true' : 'false' ?>" aria-controls="training-submenu" aria-label="Toggle Training submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="training-submenu" data-nav-submenu data-site-nav-list="training-menu" <?= !$layoutTrainingMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('test-centre')): ?><a data-site-nav-id="test-centre" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Test Centre" class="<?= $layoutActivePage === 'tests' ? 'active' : '' ?>" href="<?= e(hub_url('/tests')) ?>" aria-labelledby="hub-nav-label-test-centre"><i aria-hidden="true"><?= ERCHub\HubIcon::module('test-centre') ?></i><span id="hub-nav-label-test-centre" data-site-edit-key="nav.test_centre">Test Centre</span><?= $layoutNotificationBadge('test-centre') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('training')): ?><a data-site-nav-id="training" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Reading List" class="<?= $layoutActivePage === 'training' ? 'active' : '' ?>" href="<?= e(hub_url('/resources/training')) ?>" aria-labelledby="hub-nav-label-training"><i aria-hidden="true"><?= ERCHub\HubIcon::module('training') ?></i><span id="hub-nav-label-training" data-site-edit-key="nav.training">Reading List</span><?= $layoutNotificationBadge('training') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('sops')): ?><a data-site-nav-id="sops" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="SOPs" class="<?= $layoutActivePage === 'sops' ? 'active' : '' ?>" href="<?= e(hub_url('/training/sops')) ?>" aria-labelledby="hub-nav-label-sops"><i aria-hidden="true"><?= ERCHub\HubIcon::module('sops') ?></i><span id="hub-nav-label-sops" data-site-edit-key="nav.sops">SOPs</span></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['training-menu']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="tools" data-site-nav-label="Tools" class="main-nav-group nav-menu-group<?= $layoutToolsMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutToolsMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutToolsMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/tools')) ?>" aria-labelledby="hub-nav-label-tools"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('tools') ?></span><span id="hub-nav-label-tools" data-site-edit-key="nav.tools">Tools</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutToolsMenuOpen ? 'true' : 'false' ?>" aria-controls="tools-submenu" aria-label="Toggle Tools submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="tools-submenu" data-nav-submenu data-site-nav-list="tools" <?= !$layoutToolsMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('tools-workplace')): ?><span data-site-nav-id="tools-workplace" data-site-nav-deletable="true" data-site-nav-label="Workplace heading"><span data-site-edit-key="nav.heading.workplace">WORKPLACE</span></span><?php endif; ?>
            <?php if ($layoutNavigationVisible('messages')): ?><a data-site-nav-id="messages" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Messages" class="<?= $layoutActivePage === 'messages' ? 'active' : '' ?>" href="<?= e(hub_url('/messages')) ?>" aria-labelledby="hub-nav-label-messages"><i aria-hidden="true"><?= ERCHub\HubIcon::module('messages') ?></i><span id="hub-nav-label-messages" data-site-edit-key="nav.messages">Messages</span><b class="nav-notification-badge" data-sidebar-message-badge <?= empty($messageSummary['unread_count']) ? 'hidden' : '' ?>><?= e(min(99, (int) ($messageSummary['unread_count'] ?? 0))) ?></b></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('notice-board')): ?><a data-site-nav-id="notice-board" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Notice Board" class="<?= $layoutActivePage === 'tools-notices' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/notice-board')) ?>" aria-labelledby="hub-nav-label-notice-board"><i aria-hidden="true"><?= ERCHub\HubIcon::module('notice-board') ?></i><span id="hub-nav-label-notice-board" data-site-edit-key="nav.notice_board">Notice Board</span><?= $layoutNotificationBadge('notice-board') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('school-reports')): ?><a data-site-nav-id="school-reports" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Reports" class="<?= $layoutActivePage === 'tools-reports' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/reports')) ?>" aria-labelledby="hub-nav-label-school-reports"><i aria-hidden="true"><?= ERCHub\HubIcon::module('school-reports') ?></i><span id="hub-nav-label-school-reports" data-site-edit-key="nav.school_reports">Reports</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('countries')): ?><a data-site-nav-id="countries" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Countries" class="<?= $layoutActivePage === 'tools-countries' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/countries')) ?>" aria-labelledby="hub-nav-label-countries"><i aria-hidden="true"><?= ERCHub\HubIcon::module('countries') ?></i><span id="hub-nav-label-countries" data-site-edit-key="nav.countries">Countries</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('wording-templates')): ?><a data-site-nav-id="wording-templates" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Templates" class="<?= $layoutActivePage === 'tools-templates' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/templates')) ?>" aria-labelledby="hub-nav-label-wording-templates"><i aria-hidden="true"><?= ERCHub\HubIcon::module('wording-templates') ?></i><span id="hub-nav-label-wording-templates" data-site-edit-key="nav.wording_templates">Templates</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('dossier')): ?><a data-site-nav-id="dossier" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Dossier" class="<?= $layoutActivePage === 'tools-dossier' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/dossier')) ?>" aria-labelledby="hub-nav-label-dossier"><i aria-hidden="true"><?= ERCHub\HubIcon::module('dossier') ?></i><span id="hub-nav-label-dossier" data-site-edit-key="nav.dossier">Dossier</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('schematic-viewer') && !empty($user['can_view_schematics'])): ?><a data-site-nav-id="schematic-viewer" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Schematic Viewer" class="<?= $layoutActivePage === 'tools-schematics' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/schematics')) ?>" aria-labelledby="hub-nav-label-schematic-viewer"><i aria-hidden="true"><?= ERCHub\HubIcon::module('schematic-viewer') ?></i><span id="hub-nav-label-schematic-viewer" data-site-edit-key="nav.schematic_viewer">Schematic Viewer</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('brew-fund')): ?><a data-site-nav-id="brew-fund" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Brew Fund" class="<?= $layoutActivePage === 'tools-brew-fund' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/brew-fund')) ?>" aria-labelledby="hub-nav-label-brew-fund"><i aria-hidden="true"><?= ERCHub\HubIcon::module('brew-fund') ?></i><span id="hub-nav-label-brew-fund" data-site-edit-key="nav.brew_fund">Brew Fund</span><?= $layoutNotificationBadge('brew-fund') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('tools-people')): ?><span data-site-nav-id="tools-people" data-site-nav-deletable="true" data-site-nav-label="People heading"><span data-site-edit-key="nav.heading.people">PEOPLE</span></span><?php endif; ?>
            <?php if ($layoutNavigationVisible('team')): ?><a data-site-nav-id="team" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Team" class="<?= $layoutActivePage === 'team' ? 'active' : '' ?>" href="<?= e(hub_url('/team')) ?>" aria-labelledby="hub-nav-label-team"><i aria-hidden="true"><?= ERCHub\HubIcon::module('team') ?></i><span id="hub-nav-label-team" data-site-edit-key="nav.team">Team</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('event-calendar')): ?><a data-site-nav-id="event-calendar" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Event Calendar" class="<?= $layoutActivePage === 'tools-event-calendar' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/event-calendar')) ?>" aria-labelledby="hub-nav-label-event-calendar"><i aria-hidden="true"><?= ERCHub\HubIcon::module('event-calendar') ?></i><span id="hub-nav-label-event-calendar" data-site-edit-key="nav.event_calendar">Event Calendar</span><?= $layoutNotificationBadge('event-calendar') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('development-tracker') && (!empty($user['can_view_development_tracker']) || !empty($user['can_submit_development_requests']) || !empty($user['can_manage_development_tracker']) || (($user['position'] ?? '') === 'Observer' && in_array('development_tracker', $user['observer_modules'] ?? [], true)))): ?><a data-site-nav-id="development-tracker" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Development Tracker" class="<?= $layoutActivePage === 'tools-development-tracker' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/development-tracker')) ?>" aria-labelledby="hub-nav-label-development-tracker"><i aria-hidden="true"><?= ERCHub\HubIcon::module('development-tracker') ?></i><span id="hub-nav-label-development-tracker" data-site-edit-key="nav.development_tracker">Development Tracker</span><?= $layoutNotificationBadge('development-tracker') ?></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['tools']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="sentryp" data-site-nav-label="SenTryp" class="main-nav-group nav-menu-group<?= $layoutSentrypMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutSentrypMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutSentrypMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/sentryp')) ?>" aria-labelledby="sentryp-nav-label"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('sentryp') ?></span><span id="sentryp-nav-label" data-site-edit-key="nav.heading.sentryp">SenTryp</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutSentrypMenuOpen ? 'true' : 'false' ?>" aria-controls="sentryp-submenu" aria-label="Toggle SenTryp submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="sentryp-submenu" data-nav-submenu data-site-nav-list="sentryp" <?= !$layoutSentrypMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('sentryp-tracker')): ?><a data-site-nav-id="sentryp-tracker" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Tracker" class="<?= $layoutActiveNavigationId === 'sentryp-tracker' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/sentryp/tracker')) ?>" aria-labelledby="hub-nav-label-sentryp-tracker"><i aria-hidden="true"><?= ERCHub\HubIcon::module('sentryp-tracker') ?></i><span id="hub-nav-label-sentryp-tracker" data-site-edit-key="nav.sentryp_tracker">Tracker</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('sentryp-trip-data')): ?><a data-site-nav-id="sentryp-trip-data" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Trip Data" class="<?= $layoutActiveNavigationId === 'sentryp-trip-data' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/sentryp/trip-data')) ?>" aria-labelledby="hub-nav-label-sentryp-trip-data"><i aria-hidden="true"><?= ERCHub\HubIcon::module('sentryp-trip-data') ?></i><span id="hub-nav-label-sentryp-trip-data" data-site-edit-key="nav.sentryp_trip_data">Trip Data</span></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['sentryp']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="logs" data-site-nav-label="Logs" class="main-nav-group nav-menu-group<?= $layoutLogsMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutLogsMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutLogsMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/logs')) ?>" aria-labelledby="hub-nav-label-logs"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('logs') ?></span><span id="hub-nav-label-logs" data-site-edit-key="nav.logs">Logs</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutLogsMenuOpen ? 'true' : 'false' ?>" aria-controls="logs-submenu" aria-label="Toggle Logs submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="logs-submenu" data-nav-submenu data-site-nav-list="logs" <?= !$layoutLogsMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('logs-ag-workplace')): ?><span data-site-nav-id="logs-ag-workplace" data-site-nav-deletable="true" data-site-nav-label="AG Workplace heading"><span data-site-edit-key="nav.heading.ag_workplace">AG WORKPLACE</span></span><?php endif; ?>
            <?php if ($layoutNavigationVisible('threat-level-log')): ?><a data-site-nav-id="threat-level-log" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Threat Level Log" class="<?= $layoutActivePage === 'logs-threat-levels' ? 'active' : '' ?>" href="<?= e(hub_url('/logs/threat-levels')) ?>" aria-labelledby="hub-nav-label-threat-level-log"><i aria-hidden="true"><?= ERCHub\HubIcon::module('threat-level-log') ?></i><span id="hub-nav-label-threat-level-log" data-site-edit-key="nav.threat_level_log">Threat Level Log</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('call-log')): ?><a data-site-nav-id="call-log" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Call Log" class="<?= $layoutActivePage === 'tools-calls' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/call-log')) ?>" aria-labelledby="hub-nav-label-call-log"><i aria-hidden="true"><?= ERCHub\HubIcon::module('call-log') ?></i><span id="hub-nav-label-call-log" data-site-edit-key="nav.call_log">Call Log</span><?= $layoutNotificationBadge('call-log') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('it-faults')): ?><a data-site-nav-id="it-faults" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="IT Faults" class="<?= $layoutActivePage === 'tools-it' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/it-faults')) ?>" aria-labelledby="hub-nav-label-it-faults"><i aria-hidden="true"><?= ERCHub\HubIcon::module('it-faults') ?></i><span id="hub-nav-label-it-faults" data-site-edit-key="nav.it_faults">IT Faults</span><?= $layoutNotificationBadge('it-faults') ?></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['logs']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <?php foreach ($layoutCustomNavigation['main'] as $customNavigationItem): ?>
          <a data-site-nav-id="<?= e($customNavigationItem['id']) ?>" data-site-nav-portable="true" data-site-nav-custom="true" data-site-nav-deletable="true" data-site-nav-label="<?= e($customNavigationItem['label']) ?>" class="<?= $layoutCustomNavigationActive($customNavigationItem) ? 'active' : '' ?>" href="<?= e(hub_url((string) $customNavigationItem['url'])) ?>" aria-labelledby="hub-nav-label-<?= e($customNavigationItem['id']) ?>"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::custom($customNavigationItem) ?></span><span id="hub-nav-label-<?= e($customNavigationItem['id']) ?>" data-site-edit-key="nav.custom.<?= e($customNavigationItem['id']) ?>"><?= e($customNavigationItem['label']) ?></span></a>
        <?php endforeach; ?>
      </nav>
      <?php if ($layoutCanUseAdminMode): require __DIR__ . '/_admin-navigation.php'; endif; ?>
      <button class="command-hint" type="button" data-open-command>
        <span>Search Hub</span><kbd>Ctrl K</kbd>
      </button>
      <div class="sidebar-foot">
        <span class="live-dot"></span>
        <span><strong>Systems online</strong><small><?= e($layoutStatusMessage) ?></small></span>
      </div>
    </aside>

    <main class="main-area">
      <div class="print-brand-header" aria-hidden="true">
        <img src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" width="315" height="227" alt="">
        <span><strong>AG Lockdown</strong><small><?= e($layoutPortalName) ?></small></span>
      </div>
      <header class="topbar">
        <div class="topbar-title">
          <?php if ($layoutCanUseAdminMode): ?>
            <div class="mode-switch-row">
              <span class="eyebrow"><?= e($layoutInAdminMode ? 'ADMIN MODE' : $layoutWorkspaceLabel) ?></span>
              <?php if ($layoutInAdminMode): ?>
                <a class="admin-mode-switch" href="<?= e(hub_url('/dashboard')) ?>" data-exit-admin-mode><?= ERCHub\HubIcon::svg('arrow-left') ?> Exit Admin Mode</a>
              <?php else: ?>
                <a class="admin-mode-switch" href="<?= e(hub_url('/admin')) ?>" data-enter-admin-mode><?= ERCHub\HubIcon::module('admin-mode') ?> Admin Mode</a>
              <?php endif; ?>
            </div>
          <?php else: ?>
            <span class="eyebrow"><?= e($layoutWorkspaceLabel) ?></span>
          <?php endif; ?>
          <h1><?= e($pageTitle ?? $layoutPortalName) ?></h1>
        </div>
        <div class="topbar-actions">
          <?php if ($siteCanEdit): ?><button class="site-editor-toggle" type="button" data-site-editor-toggle aria-label="Turn on interactive site edit mode" aria-pressed="false" title="Interactive site edit mode · Ctrl+Shift+E"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('pencil-simple') ?></span><span><strong>Edit site</strong><small>Administrator</small></span></button><?php endif; ?>
          <?php include __DIR__ . '/_hub-search-trigger.php'; ?>
          <?php if ($layoutCanOpenMessages): ?>
          <button class="topbar-icon notification-trigger message-shortcut" type="button" data-message-notification-trigger aria-label="Open private message notifications" aria-expanded="false" aria-controls="message-notification-popover" aria-describedby="private-messages-unread">
            <span aria-hidden="true"><?= ERCHub\HubIcon::svg('chats-circle', 'topbar-action-icon') ?></span>
            <b id="private-messages-unread" data-message-badge aria-label="<?= e($layoutMessageUnread . ($layoutMessageUnread === 1 ? ' unread message' : ' unread messages')) ?>" <?= $layoutMessageUnread === 0 ? 'hidden' : '' ?>><?= e(min(99, $layoutMessageUnread)) ?></b>
          </button>
          <?php endif; ?>
          <button class="topbar-icon notification-trigger" type="button" data-notification-trigger aria-label="Open notifications" aria-expanded="false" aria-controls="notification-popover">
            <span aria-hidden="true"><?= ERCHub\HubIcon::svg('bell', 'topbar-action-icon topbar-bell-icon') ?></span>
            <b data-notification-badge <?= empty($notificationSummary['unread_count']) ? 'hidden' : '' ?>><?= e(min(99, (int) ($notificationSummary['unread_count'] ?? 0))) ?></b>
          </button>
          <button class="profile-chip" type="button" data-profile-trigger aria-expanded="false">
            <span class="avatar" style="<?= e(hub_avatar_style($user)) ?>"><?= e(hub_initials($user)) ?></span>
            <span><strong><?= e($user['display_name'] ?: $user['username']) ?></strong><small><?= e($user['position']) ?></small></span>
            <span class="profile-chevron" aria-hidden="true"><span class="ui-chevron"></span></span>
          </button>
        </div>
        <div class="profile-menu overlay-popover" data-profile-menu hidden>
          <div class="profile-menu-head"><strong><?= e($user['display_name']) ?></strong><span>@<?= e($user['username']) ?></span></div>
          <a href="<?= e(hub_url('/account')) ?>">My account <span><?= ERCHub\HubIcon::svg('caret-right') ?></span></a>
          <?php include __DIR__ . '/_sign-out-options.php'; ?>
        </div>
        <?php foreach ($layoutNotificationPopovers as $prefix => $inboxSummary):
            $isMessagePopover = $prefix === 'message-notification';
            $unreadAlerts = (int) ($inboxSummary['unread_count'] ?? 0);
            $historyUrl = $isMessagePopover ? '/notifications?inbox=messages' : '/notifications';
        ?>
        <section id="<?= e($prefix) ?>-popover" class="notification-popover overlay-popover<?= $isMessagePopover ? ' message-notification-popover' : '' ?>" data-<?= e($prefix) ?>-menu aria-labelledby="<?= e($prefix) ?>-heading" hidden>
          <header>
            <span><strong id="<?= e($prefix) ?>-heading"><?= $isMessagePopover ? 'Private Messages' : 'Notifications' ?></strong><small><b data-<?= e($prefix) ?>-count><?= e($unreadAlerts) ?></b> unread</small></span>
            <button type="button" data-mark-all-read <?= $unreadAlerts === 0 ? 'disabled' : '' ?>>Mark all read</button>
          </header>
          <div class="notification-mini-list" data-<?= e($prefix) ?>-list>
            <?php if (empty($inboxSummary['items'])): ?>
              <div class="notification-empty"><span><?= ERCHub\HubIcon::svg('check-circle') ?></span><strong>You’re all caught up</strong><small><?= $isMessagePopover ? 'New message notifications will appear here.' : 'New workplace activity will appear here.' ?></small></div>
            <?php else: ?>
              <?php foreach ($inboxSummary['items'] as $notification): ?>
                <article class="notification-mini-item" data-live-key="notification:<?= e($notification['id']) ?>">
                  <a class="<?= empty($notification['is_read']) ? 'unread' : '' ?>" href="<?= e(hub_url($notification['link_url'] ?: $historyUrl)) ?>" data-notification-id="<?= e($notification['id']) ?>">
                    <i><?= ERCHub\HubIcon::svg($notification['icon'] ?? 'bell') ?></i>
                    <span><strong><?= e($notification['title']) ?></strong><small><?= e($notification['message']) ?></small><time datetime="<?= e($notification['created_at']) ?>" data-relative-time><?= e($notification['created_at']) ?></time></span>
                  </a>
                  <button type="button" data-delete-notification="<?= e($notification['id']) ?>" aria-label="Delete notification: <?= e($notification['title']) ?>" title="Delete notification"><?= ERCHub\HubIcon::svg('x') ?></button>
                </article>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <footer>
            <?php if ($isMessagePopover): ?><a href="<?= e(hub_url('/messages')) ?>">Open Messages</a><?php endif; ?>
            <a href="<?= e(hub_url($historyUrl)) ?>"><?= $isMessagePopover ? 'View all message alerts' : 'View all notifications' ?> <span><?= ERCHub\HubIcon::svg('arrow-right') ?></span></a>
          </footer>
        </section>
        <?php endforeach; ?>
      </header>

      <?php if (!empty($flash)): ?>
        <div class="flash-banner <?= e($flash['type'] ?? 'info') ?>" data-auto-dismiss><span><?= e($flash['message'] ?? '') ?></span><button type="button" aria-label="Dismiss"><?= ERCHub\HubIcon::svg('x') ?></button></div>
      <?php endif; ?>

      <?= $content ?>
    </main>
  </div>

  <template data-site-editor-state><?= e($siteEditorJson) ?></template>
  <?php if ($layoutUsesIconPicker): ?>
    <template data-hub-icon-catalogue data-default="<?= e(ERCHub\HubIcon::DEFAULT_PICKER_ICON) ?>"><?= e(json_encode(ERCHub\HubIcon::names(), JSON_THROW_ON_ERROR)) ?></template>
  <?php endif; ?>

  <?php require __DIR__ . '/_hub-search.php'; ?>

  <div class="toast-stack" aria-live="polite" aria-atomic="true" data-toast-stack></div>
</body>
</html>
