<?php
$layoutActivePage = (string) ($activePage ?? '');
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
    'admin-playground' => 'admin-rota-lab',
    'admin-notice-board-lab' => 'admin-notice-board-lab',
    'admin' => match ($layoutAdminTab) {
        'tests' => 'admin-tests',
        'questions' => 'admin-questions',
        'assignments' => 'admin-assignments',
        'leave' => 'admin-leave-review',
        'balances' => 'admin-balances',
        default => 'admin',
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
$layoutAdminMenuOpen = ($layoutActivePage === 'admin' && $layoutActiveNavigationId === 'admin')
    || $layoutActiveNavigationList === 'admin';
$layoutResourcesMenuOpen = $layoutActivePage === 'resources' || $layoutActiveNavigationList === 'resources';
$layoutTrainingMenuOpen = $layoutActivePage === 'training-menu' || $layoutActiveNavigationList === 'training-menu';
$layoutToolsMenuOpen = $layoutActivePage === 'tools' || $layoutActiveNavigationList === 'tools';
$layoutSentrypMenuOpen = $layoutActivePage === 'sentryp' || $layoutActiveNavigationList === 'sentryp';
$layoutLogsMenuOpen = $layoutActivePage === 'logs' || $layoutActiveNavigationList === 'logs';
$layoutHasAdminSubmenu = !empty($user['can_manage_tests'])
    || !empty($user['can_manage_employee_shifts'])
    || !empty($user['can_view_personal_files']) || !empty($user['can_manage_personal_files'])
    || !empty($user['can_manage_training'])
    || !empty($user['can_review_leave'])
    || !empty($user['can_manage_leave_balances'])
    || !empty($user['can_manage_initials'])
    || !empty($user['can_manage_permissions'])
    || !empty($user['can_site_admin'])
    || ($user['position'] ?? '') === 'Administrator';
$siteCanEdit = !empty($siteEditorState['can_edit']);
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
$layoutHasAdminSubmenu = $layoutHasAdminSubmenu || $layoutCustomNavigation['admin'] !== [];
$layoutCustomNavigationActive = static function (array $item) use ($layoutCurrentPath): bool {
    $itemPath = parse_url((string) ($item['url'] ?? ''), PHP_URL_PATH);
    return is_string($itemPath) && $itemPath === $layoutCurrentPath;
};
$layoutNotificationCounts = is_array($notificationSummary['module_counts'] ?? null)
    ? $notificationSummary['module_counts']
    : [];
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
  <?php foreach (($pageStyles ?? []) as $stylesheet): ?>
    <link rel="stylesheet" href="<?= e(hub_asset_url($stylesheet)) ?>">
  <?php endforeach; ?>
  <style data-site-navigation-visibility>
    <?php foreach ($layoutDisabledNavigation as $disabledNavigationId): ?>
    [data-site-nav-id="<?= e($disabledNavigationId) ?>"] { display: none !important; }
    <?php endforeach; ?>
  </style>
  <script src="<?= e(hub_asset_url('app.js')) ?>" defer></script>
  <script src="<?= e(hub_asset_url('session-recovery.js')) ?>" defer></script>
  <script src="<?= e(hub_asset_url('site-editor.js')) ?>" defer></script>
  <?php foreach (($pageScripts ?? []) as $script): ?>
    <script src="<?= e(hub_asset_url($script)) ?>" defer></script>
  <?php endforeach; ?>
</head>
<body data-appraisal-font="<?= e(($accountPreferences['appraisal_font'] ?? '') === 'formal' ? 'formal' : 'tahoma') ?>" data-base-url="<?= e(rtrim(hub_url('/'), '/')) ?>" data-csrf-token="<?= e($csrfToken ?? '') ?>" data-page="<?= e($activePage ?? '') ?>" data-user-id="<?= e($user['id']) ?>" data-notifications-live="<?= ($user['position'] ?? '') === 'Observer' ? '0' : '1' ?>" data-can-edit-site="<?= $siteCanEdit ? '1' : '0' ?>" data-session-idle-minutes="<?= e($sessionIdleMinutes ?? 10) ?>">
  <div class="app-shell">
    <aside class="sidebar" id="sidebar">
      <a class="brand" href="<?= e(hub_url('/dashboard')) ?>" aria-label="<?= e($layoutPortalName) ?> home">
        <img class="brand-logo" src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" width="288" height="220" alt="AG Lockdown">
        <span><strong>ERC</strong><small><?= e($layoutWorkspaceLabel) ?></small></span>
      </a>
      <nav class="main-nav" aria-label="Main navigation" data-site-nav-list="main">
        <a data-site-nav-id="overview" data-site-nav-label="Overview" class="<?= ($activePage ?? '') === 'dashboard' ? 'active' : '' ?>" href="<?= e(hub_url('/dashboard')) ?>"><span class="nav-icon">⌂</span><span data-site-edit-key="nav.overview">Overview</span></a>
        <?php if ($layoutNavigationVisible('rota')): ?><a data-site-nav-id="rota" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Rota" class="<?= ($activePage ?? '') === 'rota' ? 'active' : '' ?>" href="<?= e(hub_url('/rota')) ?>"><span class="nav-icon">▦</span><span data-site-edit-key="nav.rota">Rota</span><?= $layoutNotificationBadge('rota') ?></a><?php endif; ?>
        <div data-site-nav-id="resources" data-site-nav-label="Resources" class="main-nav-group nav-menu-group<?= $layoutResourcesMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutResourcesMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutResourcesMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/resources')) ?>"><span class="nav-icon">▧</span><span data-site-edit-key="nav.resources">Resources</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutResourcesMenuOpen ? 'true' : 'false' ?>" aria-controls="resources-submenu" aria-label="Toggle Resources submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="resources-submenu" data-nav-submenu data-site-nav-list="resources" <?= !$layoutResourcesMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('leave')): ?><a data-site-nav-id="leave" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Leave" class="<?= $layoutActiveNavigationId === 'leave' ? 'active' : '' ?>" href="<?= e(hub_url('/leave')) ?>"><i>◷</i><span data-site-edit-key="nav.leave">Leave</span><?= $layoutNotificationBadge('leave') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('hours-tracker')): ?><a data-site-nav-id="hours-tracker" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Hours Tracker" data-open-hours-tracker class="<?= $layoutActiveNavigationId === 'hours-tracker' ? 'active' : '' ?>" href="<?= e(hub_url('/leave?hours=1')) ?>"><i>◴</i><span data-site-edit-key="nav.hours_tracker">Hours Tracker</span><?php include __DIR__ . '/_hours-review-count.php'; ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('appraisals')): ?><a data-site-nav-id="appraisals" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Appraisals" class="<?= $layoutActivePage === 'appraisals' ? 'active' : '' ?>" href="<?= e(hub_url('/resources/appraisals')) ?>"><i>★</i><span data-site-edit-key="nav.appraisals">Appraisals</span><?= $layoutNotificationBadge('appraisals') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('daily-tasks')): ?>
              <a data-site-nav-id="daily-tasks" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Daily Tasks" class="<?= $layoutActiveNavigationId === 'daily-tasks' ? 'active' : '' ?>" href="<?= e(hub_url('/resources/daily-tasks')) ?>"><i>☑</i><span data-site-edit-key="nav.daily_tasks">Daily Tasks</span><?= $layoutNotificationBadge('daily-tasks') ?></a>
            <?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['resources']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="training-menu" data-site-nav-label="Training" class="main-nav-group nav-menu-group<?= $layoutTrainingMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutTrainingMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutTrainingMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/training')) ?>"><span class="nav-icon">▤</span><span data-site-edit-key="nav.training_menu">Training</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutTrainingMenuOpen ? 'true' : 'false' ?>" aria-controls="training-submenu" aria-label="Toggle Training submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="training-submenu" data-nav-submenu data-site-nav-list="training-menu" <?= !$layoutTrainingMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('test-centre')): ?><a data-site-nav-id="test-centre" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Test Centre" class="<?= $layoutActivePage === 'tests' ? 'active' : '' ?>" href="<?= e(hub_url('/tests')) ?>"><i>✓</i><span data-site-edit-key="nav.test_centre">Test Centre</span><?= $layoutNotificationBadge('test-centre') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('training')): ?><a data-site-nav-id="training" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Reading List" class="<?= $layoutActivePage === 'training' ? 'active' : '' ?>" href="<?= e(hub_url('/resources/training')) ?>"><i>▤</i><span data-site-edit-key="nav.training">Reading List</span><?= $layoutNotificationBadge('training') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('sops')): ?><a data-site-nav-id="sops" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="SOPs" class="<?= $layoutActivePage === 'sops' ? 'active' : '' ?>" href="<?= e(hub_url('/training/sops')) ?>"><i>▧</i><span data-site-edit-key="nav.sops">SOPs</span></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['training-menu']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="tools" data-site-nav-label="Tools" class="main-nav-group nav-menu-group<?= $layoutToolsMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutToolsMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutToolsMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/tools')) ?>"><span class="nav-icon">◇</span><span data-site-edit-key="nav.tools">Tools</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutToolsMenuOpen ? 'true' : 'false' ?>" aria-controls="tools-submenu" aria-label="Toggle Tools submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="tools-submenu" data-nav-submenu data-site-nav-list="tools" <?= !$layoutToolsMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('tools-workplace')): ?><span data-site-nav-id="tools-workplace" data-site-nav-deletable="true" data-site-nav-label="Workplace heading"><span data-site-edit-key="nav.heading.workplace">WORKPLACE</span></span><?php endif; ?>
            <?php if ($layoutNavigationVisible('messages')): ?><a data-site-nav-id="messages" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Messages" class="<?= $layoutActivePage === 'messages' ? 'active' : '' ?>" href="<?= e(hub_url('/messages')) ?>"><i>✉</i><span data-site-edit-key="nav.messages">Messages</span><b class="nav-notification-badge" data-sidebar-message-badge <?= empty($messageSummary['unread_count']) ? 'hidden' : '' ?>><?= e(min(99, (int) ($messageSummary['unread_count'] ?? 0))) ?></b></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('notice-board')): ?><a data-site-nav-id="notice-board" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Notice Board" class="<?= $layoutActivePage === 'tools-notices' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/notice-board')) ?>"><i>▤</i><span data-site-edit-key="nav.notice_board">Notice Board</span><?= $layoutNotificationBadge('notice-board') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('school-reports')): ?><a data-site-nav-id="school-reports" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Reports" class="<?= $layoutActivePage === 'tools-reports' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/reports')) ?>"><i>▣</i><span data-site-edit-key="nav.school_reports">Reports</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('countries')): ?><a data-site-nav-id="countries" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Countries" class="<?= $layoutActivePage === 'tools-countries' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/countries')) ?>"><i>◎</i><span data-site-edit-key="nav.countries">Countries</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('wording-templates')): ?><a data-site-nav-id="wording-templates" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Templates" class="<?= $layoutActivePage === 'tools-templates' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/templates')) ?>"><i>T</i><span data-site-edit-key="nav.wording_templates">Templates</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('brew-fund')): ?><a data-site-nav-id="brew-fund" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Brew Fund" class="<?= $layoutActivePage === 'tools-brew-fund' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/brew-fund')) ?>"><i>£</i><span data-site-edit-key="nav.brew_fund">Brew Fund</span><?= $layoutNotificationBadge('brew-fund') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('tools-people')): ?><span data-site-nav-id="tools-people" data-site-nav-deletable="true" data-site-nav-label="People heading"><span data-site-edit-key="nav.heading.people">PEOPLE</span></span><?php endif; ?>
            <?php if ($layoutNavigationVisible('team')): ?><a data-site-nav-id="team" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Team" class="<?= $layoutActivePage === 'team' ? 'active' : '' ?>" href="<?= e(hub_url('/team')) ?>"><i>◎</i><span data-site-edit-key="nav.team">Team</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('event-calendar')): ?><a data-site-nav-id="event-calendar" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Event Calendar" class="<?= $layoutActivePage === 'tools-event-calendar' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/event-calendar')) ?>"><i>▦</i><span data-site-edit-key="nav.event_calendar">Event Calendar</span><?= $layoutNotificationBadge('event-calendar') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('development-tracker') && (!empty($user['can_view_development_tracker']) || !empty($user['can_submit_development_requests']) || !empty($user['can_manage_development_tracker']) || (($user['position'] ?? '') === 'Observer' && in_array('development_tracker', $user['observer_modules'] ?? [], true)))): ?><a data-site-nav-id="development-tracker" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Development Tracker" class="<?= $layoutActivePage === 'tools-development-tracker' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/development-tracker')) ?>"><i>☷</i><span data-site-edit-key="nav.development_tracker">Development Tracker</span><?= $layoutNotificationBadge('development-tracker') ?></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['tools']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="sentryp" data-site-nav-label="SenTryp" class="main-nav-group nav-menu-group<?= $layoutSentrypMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutSentrypMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutSentrypMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/sentryp')) ?>" aria-labelledby="sentryp-nav-label"><span class="nav-icon" aria-hidden="true">⌖</span><span id="sentryp-nav-label" data-site-edit-key="nav.heading.sentryp">SenTryp</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutSentrypMenuOpen ? 'true' : 'false' ?>" aria-controls="sentryp-submenu" aria-label="Toggle SenTryp submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="sentryp-submenu" data-nav-submenu data-site-nav-list="sentryp" <?= !$layoutSentrypMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('sentryp-tracker')): ?><a data-site-nav-id="sentryp-tracker" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Tracker" class="<?= $layoutActiveNavigationId === 'sentryp-tracker' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/sentryp/tracker')) ?>"><i>⌖</i><span data-site-edit-key="nav.sentryp_tracker">Tracker</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('sentryp-trip-data')): ?><a data-site-nav-id="sentryp-trip-data" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Trip Data" class="<?= $layoutActiveNavigationId === 'sentryp-trip-data' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/sentryp/trip-data')) ?>"><i>▤</i><span data-site-edit-key="nav.sentryp_trip_data">Trip Data</span></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['sentryp']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <div data-site-nav-id="logs" data-site-nav-label="Logs" class="main-nav-group nav-menu-group<?= $layoutLogsMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutLogsMenuOpen ? 'true' : 'false' ?>">
          <div class="nav-menu-row">
            <a class="<?= $layoutLogsMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/logs')) ?>"><span class="nav-icon">≡</span><span data-site-edit-key="nav.logs">Logs</span></a>
            <button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutLogsMenuOpen ? 'true' : 'false' ?>" aria-controls="logs-submenu" aria-label="Toggle Logs submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button>
          </div>
          <div class="nav-menu-submenu" id="logs-submenu" data-nav-submenu data-site-nav-list="logs" <?= !$layoutLogsMenuOpen ? 'hidden' : '' ?>>
            <?php if ($layoutNavigationVisible('logs-ag-workplace')): ?><span data-site-nav-id="logs-ag-workplace" data-site-nav-deletable="true" data-site-nav-label="AG Workplace heading"><span data-site-edit-key="nav.heading.ag_workplace">AG WORKPLACE</span></span><?php endif; ?>
            <?php if ($layoutNavigationVisible('threat-level-log')): ?><a data-site-nav-id="threat-level-log" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Threat Level Log" class="<?= $layoutActivePage === 'logs-threat-levels' ? 'active' : '' ?>" href="<?= e(hub_url('/logs/threat-levels')) ?>"><i>◉</i><span data-site-edit-key="nav.threat_level_log">Threat Level Log</span></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('call-log')): ?><a data-site-nav-id="call-log" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Call Log" class="<?= $layoutActivePage === 'tools-calls' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/call-log')) ?>"><i>☎</i><span data-site-edit-key="nav.call_log">Call Log</span><?= $layoutNotificationBadge('call-log') ?></a><?php endif; ?>
            <?php if ($layoutNavigationVisible('it-faults')): ?><a data-site-nav-id="it-faults" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="IT Faults" class="<?= $layoutActivePage === 'tools-it' ? 'active' : '' ?>" href="<?= e(hub_url('/tools/it-faults')) ?>"><i>🖥</i><span data-site-edit-key="nav.it_faults">IT Faults</span><?= $layoutNotificationBadge('it-faults') ?></a><?php endif; ?>
            <?php $customSubmenuItems = $layoutCustomNavigation['logs']; require __DIR__ . '/navigation-custom-items.php'; ?>
          </div>
        </div>
        <?php if (!empty($user['can_manage_portal']) && $layoutHasAdminSubmenu): ?>
          <div data-site-nav-id="admin" data-site-nav-label="Admin" class="main-nav-group nav-menu-group<?= $layoutAdminMenuOpen ? ' section-active' : '' ?>" data-nav-submenu-group data-nav-pinned="<?= $layoutAdminMenuOpen ? 'true' : 'false' ?>">
            <div class="nav-menu-row">
              <a class="<?= $layoutAdminMenuOpen ? 'active' : '' ?>" href="<?= e(hub_url('/admin')) ?>"><span class="nav-icon">⚙</span><span data-site-edit-key="nav.admin">Admin</span></a>
              <?php if ($layoutHasAdminSubmenu): ?><button type="button" data-nav-submenu-toggle aria-expanded="<?= $layoutAdminMenuOpen ? 'true' : 'false' ?>" aria-controls="admin-submenu" aria-label="Toggle Admin submenu"><span class="ui-chevron nav-menu-chevron" aria-hidden="true"></span></button><?php endif; ?>
            </div>
            <?php if ($layoutHasAdminSubmenu): ?>
            <div class="nav-menu-submenu" id="admin-submenu" data-nav-submenu data-site-nav-list="admin" <?= !$layoutAdminMenuOpen ? 'hidden' : '' ?>>
              <?php if ((!empty($user['can_view_personal_files']) || !empty($user['can_manage_personal_files'])) && $layoutNavigationVisible('admin-p-files')): ?><a data-site-nav-id="admin-p-files" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="P-Files" class="<?= $layoutActivePage === 'admin-p-files' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/p-files')) ?>"><i>▣</i><span data-site-edit-key="nav.admin.p_files">P-Files</span></a><?php endif; ?>
              <?php if (($user['position'] ?? '') === 'Administrator'): ?>
              <?php if ($layoutNavigationVisible('admin-accounts-heading')): ?><span data-site-nav-id="admin-accounts-heading" data-site-nav-deletable="true" data-site-nav-label="Accounts heading"><span data-site-edit-key="nav.heading.accounts">ACCOUNTS</span></span><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-account-creator')): ?><a data-site-nav-id="admin-account-creator" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Account Creator" class="<?= $layoutActivePage === 'admin-account-creator' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/account-creator')) ?>"><i>+</i><span data-site-edit-key="nav.admin.account_creator">Account Creator</span><b>ADMIN</b></a><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-reminders')): ?><a data-site-nav-id="admin-reminders" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Reminders" class="<?= $layoutActivePage === 'admin-reminders' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/reminders')) ?>"><i>◷</i><span data-site-edit-key="nav.admin.reminders">Reminders</span><b>ADMIN</b></a><?php endif; ?>
              <?php endif; ?>
              <?php if (($user['position'] ?? '') === 'Administrator' || !empty($user['can_site_admin'])): ?>
              <?php if ($layoutNavigationVisible('admin-site-heading')): ?><span data-site-nav-id="admin-site-heading" data-site-nav-deletable="true" data-site-nav-label="Site heading"><span data-site-edit-key="nav.heading.site">SITE</span></span><?php endif; ?>
              <?php if (($user['position'] ?? '') === 'Administrator' && $layoutNavigationVisible('admin-site-settings')): ?><a data-site-nav-id="admin-site-settings" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Site Settings" class="<?= $layoutActivePage === 'admin-site-settings' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/site-settings')) ?>"><i>⚙</i><span data-site-edit-key="nav.admin.site_settings">Site Settings</span><b>ADMIN</b></a><?php endif; ?>
              <?php if (!empty($user['can_site_admin']) && $layoutNavigationVisible('admin-site-admin')): ?><a data-site-nav-id="admin-site-admin" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Site Admin" class="<?= $layoutActivePage === 'admin-site-admin' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/site-admin')) ?>"><i>◈</i><span data-site-edit-key="nav.admin.site_admin">Site Admin</span></a><?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($user['can_manage_tests'])): ?>
              <?php if ($layoutNavigationVisible('admin-tests-heading')): ?><span data-site-nav-id="admin-tests-heading" data-site-nav-deletable="true" data-site-nav-label="Tests heading"><span data-site-edit-key="nav.heading.tests">TESTS</span></span><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-tests')): ?><a data-site-nav-id="admin-tests" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Tests" class="<?= $layoutAdminTab === 'tests' ? 'active' : '' ?>" data-admin-nav-tab="tests" href="<?= e(hub_url('/admin?tab=tests')) ?>"><i>▣</i><span data-site-edit-key="nav.admin.tests">Tests</span></a><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-questions')): ?><a data-site-nav-id="admin-questions" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Question bank" class="<?= $layoutAdminTab === 'questions' ? 'active' : '' ?>" data-admin-nav-tab="questions" href="<?= e(hub_url('/admin?tab=questions')) ?>"><i>?</i><span data-site-edit-key="nav.admin.question_bank">Question bank</span></a><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-assignments')): ?><a data-site-nav-id="admin-assignments" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Assignments" class="<?= $layoutAdminTab === 'assignments' ? 'active' : '' ?>" data-admin-nav-tab="assignments" href="<?= e(hub_url('/admin?tab=assignments')) ?>"><i>→</i><span data-site-edit-key="nav.admin.assignments">Assignments</span></a><?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($user['can_manage_training'])): ?>
              <?php if ($layoutNavigationVisible('admin-training-heading')): ?><span data-site-nav-id="admin-training-heading" data-site-nav-deletable="true" data-site-nav-label="Training heading"><span data-site-edit-key="nav.heading.training">TRAINING</span></span><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-training')): ?><a data-site-nav-id="admin-training" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Reading List" class="<?= $layoutActivePage === 'admin-training' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/training')) ?>"><i>▤</i><span data-site-edit-key="nav.admin.training">Reading List</span></a><?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($user['can_review_leave']) || !empty($user['can_manage_leave_balances'])): ?>
              <?php if ($layoutNavigationVisible('admin-leave-heading')): ?><span data-site-nav-id="admin-leave-heading" data-site-nav-deletable="true" data-site-nav-label="Leave heading"><span data-site-edit-key="nav.heading.leave">LEAVE</span></span><?php endif; ?>
              <?php if (!empty($user['can_review_leave']) && $layoutNavigationVisible('admin-leave-review')): ?><a data-site-nav-id="admin-leave-review" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Leave review" class="<?= $layoutAdminTab === 'leave' ? 'active' : '' ?>" data-admin-nav-tab="leave" href="<?= e(hub_url('/admin?tab=leave')) ?>"><i>◷</i><span data-site-edit-key="nav.admin.leave_review">Leave review</span><?= $layoutNotificationBadge('admin-leave-review') ?></a><?php endif; ?>
              <?php if (!empty($user['can_manage_leave_balances']) && $layoutNavigationVisible('admin-balances')): ?><a data-site-nav-id="admin-balances" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Balances" class="<?= $layoutAdminTab === 'balances' ? 'active' : '' ?>" data-admin-nav-tab="balances" href="<?= e(hub_url('/admin?tab=balances')) ?>"><i>±</i><span data-site-edit-key="nav.admin.balances">Balances</span></a><?php endif; ?>
              <?php endif; ?>
              <?php if (!empty($user['can_manage_permissions'])): ?>
              <?php if ($layoutNavigationVisible('admin-playground-heading')): ?><span data-site-nav-id="admin-playground-heading" data-site-nav-deletable="true" data-site-nav-label="Playground heading"><span data-site-edit-key="nav.heading.playground">PLAYGROUND</span></span><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-rota-lab')): ?><a data-site-nav-id="admin-rota-lab" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Rota Lab" class="<?= $layoutActivePage === 'admin-playground' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/playground/rota-lab')) ?>"><i>▦</i><span data-site-edit-key="nav.admin.rota_lab">Rota Lab</span><b>LAB</b></a><?php endif; ?>
              <?php if ($layoutNavigationVisible('admin-notice-board-lab')): ?><a data-site-nav-id="admin-notice-board-lab" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="Notice Board Lab" class="<?= $layoutActivePage === 'admin-notice-board-lab' ? 'active' : '' ?>" href="<?= e(hub_url('/admin/playground/notice-board-lab')) ?>"><i>▤</i><span data-site-edit-key="nav.admin.notice_board_lab">Notice Board Lab</span><b>LAB</b></a><?php endif; ?>
              <?php endif; ?>
              <?php $customSubmenuItems = $layoutCustomNavigation['admin']; require __DIR__ . '/navigation-custom-items.php'; ?>
            </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>
        <?php foreach ($layoutCustomNavigation['main'] as $customNavigationItem): ?>
          <a data-site-nav-id="<?= e($customNavigationItem['id']) ?>" data-site-nav-portable="true" data-site-nav-custom="true" data-site-nav-deletable="true" data-site-nav-label="<?= e($customNavigationItem['label']) ?>" class="<?= $layoutCustomNavigationActive($customNavigationItem) ? 'active' : '' ?>" href="<?= e(hub_url((string) $customNavigationItem['url'])) ?>"><span class="nav-icon"><?= e($customNavigationItem['icon']) ?></span><span data-site-edit-key="nav.custom.<?= e($customNavigationItem['id']) ?>"><?= e($customNavigationItem['label']) ?></span></a>
        <?php endforeach; ?>
      </nav>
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
        <div class="topbar-title"><span class="eyebrow"><?= e($layoutWorkspaceLabel) ?></span><h1><?= e($pageTitle ?? $layoutPortalName) ?></h1></div>
        <div class="topbar-actions">
          <?php if ($siteCanEdit): ?><button class="site-editor-toggle" type="button" data-site-editor-toggle aria-label="Turn on interactive site edit mode" aria-pressed="false" title="Interactive site edit mode · Ctrl+Shift+E"><span aria-hidden="true">✎</span><span><strong>Edit site</strong><small>Administrator</small></span></button><?php endif; ?>
          <?php include __DIR__ . '/_hub-search-trigger.php'; ?>
          <a class="topbar-icon notification-trigger message-shortcut" href="<?= e(hub_url('/messages')) ?>" aria-label="Open private messages">
            <span aria-hidden="true"><svg class="topbar-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><rect x="2.5" y="4" width="19" height="16" rx="2"/><path d="m3.5 5.5 7 5.9a2.5 2.5 0 0 0 3 0l7-5.9M3.5 18.5l6-5.5M20.5 18.5l-6-5.5"/></svg></span>
            <b data-message-badge <?= empty($messageSummary['unread_count']) ? 'hidden' : '' ?>><?= e(min(99, (int) ($messageSummary['unread_count'] ?? 0))) ?></b>
          </a>
          <button class="topbar-icon notification-trigger" type="button" data-notification-trigger aria-label="Open notifications" aria-expanded="false">
            <span aria-hidden="true"><svg class="topbar-action-icon topbar-bell-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9Z"/><path d="M10 21h4"/></svg></span>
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
          <a href="<?= e(hub_url('/account')) ?>">My account <span>›</span></a>
          <?php include __DIR__ . '/_sign-out-options.php'; ?>
        </div>
        <div class="notification-popover overlay-popover" data-notification-menu hidden>
          <header><span><strong>Notifications</strong><small><b data-notification-count><?= e((int) ($notificationSummary['unread_count'] ?? 0)) ?></b> unread</small></span><button type="button" data-mark-all-read>Mark all read</button></header>
          <div class="notification-mini-list" data-notification-list>
            <?php if (empty($notificationSummary['items'])): ?>
              <div class="notification-empty"><span>✓</span><strong>You’re all caught up</strong><small>New workplace activity will appear here.</small></div>
            <?php else: ?>
              <?php foreach ($notificationSummary['items'] as $notification): ?>
                <article class="notification-mini-item">
                  <a class="<?= empty($notification['is_read']) ? 'unread' : '' ?>" href="<?= e(hub_url($notification['link_url'] ?: '/notifications')) ?>" data-notification-id="<?= e($notification['id']) ?>">
                    <i><?= e(match (true) { $notification['type'] === 'private_message' => '✉', $notification['type'] === 'custom_reminder' => '◷', str_starts_with((string) $notification['type'], 'test_') => '✓', str_starts_with((string) $notification['type'], 'leave_') => '◷', str_starts_with((string) $notification['type'], 'notice_') => '▤', str_starts_with((string) $notification['type'], 'event_calendar_') => '▦', str_starts_with((string) $notification['type'], 'it_fault_') => '!', str_starts_with((string) $notification['type'], 'brew_fund_') => '£', str_starts_with((string) $notification['type'], 'appraisal_') => '★', default => '·' }) ?></i>
                    <span><strong><?= e($notification['title']) ?></strong><small><?= e($notification['message']) ?></small><time datetime="<?= e($notification['created_at']) ?>" data-relative-time><?= e($notification['created_at']) ?></time></span>
                  </a>
                  <button type="button" data-delete-notification="<?= e($notification['id']) ?>" aria-label="Delete notification: <?= e($notification['title']) ?>" title="Delete notification">×</button>
                </article>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
          <footer><a href="<?= e(hub_url('/notifications')) ?>">View all notifications <span>→</span></a></footer>
        </div>
      </header>

      <?php if (!empty($flash)): ?>
        <div class="flash-banner <?= e($flash['type'] ?? 'info') ?>" data-auto-dismiss><span><?= e($flash['message'] ?? '') ?></span><button type="button" aria-label="Dismiss">×</button></div>
      <?php endif; ?>

      <?= $content ?>
    </main>
  </div>

  <template data-site-editor-state><?= e($siteEditorJson) ?></template>

  <?php require __DIR__ . '/_hub-search.php'; ?>

  <div class="toast-stack" aria-live="polite" aria-atomic="true" data-toast-stack></div>
</body>
</html>
