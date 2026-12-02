<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$observerModules = is_array($user['observer_modules'] ?? null) ? $user['observer_modules'] : [];
$observerSettings = is_array($siteSettings ?? null) ? $siteSettings : [];
$observerPortalName = trim((string) ($observerSettings['portal_name'] ?? 'ERC Hub')) ?: 'ERC Hub';
$observerMessageActions = array_values(array_filter(
    array_keys(ERCHub\ObserverAccess::MESSAGE_ACTIONS),
    static fn (string $action): bool => ERCHub\ObserverAccess::canMessageAction($user, $action)
));
$observerCanWriteMessages = ($activePage ?? '') === 'messages' && $observerMessageActions !== [];
$observerCurrentModule = ERCHub\ObserverAccess::routeModule(hub_path());
$observerCanWrite = $observerCanWriteMessages || ($observerCurrentModule !== null
    && !($observerCurrentModule === 'event_calendar' && !empty($user['can_view_stripped_event_calendar']))
    && ERCHub\ObserverAccess::canWriteModule($user, $observerCurrentModule));
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#102a43">
  <title><?= e($pageTitle ?? 'Observer') ?> · <?= e($observerPortalName) ?></title>
  <link rel="icon" type="image/x-icon" href="<?= e(hub_url('/favicon.ico?v=ag-lockdown')) ?>">
  <link rel="stylesheet" href="<?= e(hub_asset_url('app.css')) ?>">
  <?php foreach (($pageStyles ?? []) as $stylesheet): ?>
    <link rel="stylesheet" href="<?= e(hub_asset_url($stylesheet)) ?>">
  <?php endforeach; ?>
  <script src="<?= e(hub_asset_url('app.js')) ?>" defer></script>
  <script src="<?= e(hub_asset_url('session-recovery.js')) ?>" defer></script>
  <script src="<?= e(hub_asset_url('observer.js')) ?>" defer></script>
  <?php foreach (($pageScripts ?? []) as $script): ?>
    <script src="<?= e(hub_asset_url($script)) ?>" defer></script>
  <?php endforeach; ?>
</head>
<body data-hub-icon-sprite="<?= e(ERCHub\HubIcon::spriteUrl()) ?>" data-appraisal-font="<?= e(($accountPreferences['appraisal_font'] ?? '') === 'formal' ? 'formal' : 'tahoma') ?>" data-base-url="<?= e(rtrim(hub_url('/'), '/')) ?>" data-csrf-token="<?= e($csrfToken ?? '') ?>" data-page="<?= e($activePage ?? 'observer') ?>" data-user-id="<?= e($user['id']) ?>" data-can-edit-site="0" data-observer-readonly="<?= $observerCanWrite ? '0' : '1' ?>" data-session-idle-minutes="<?= e($sessionIdleMinutes ?? 10) ?>">
  <div class="app-shell observer-shell">
    <aside class="sidebar observer-sidebar" id="sidebar">
      <a class="brand" href="<?= e(hub_url('/observer')) ?>" aria-label="Observer home">
        <img class="brand-logo" src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" width="288" height="220" alt="AG Lockdown">
        <span><strong>ERC</strong><small>OBSERVER</small></span>
      </a>
      <nav class="main-nav observer-nav" aria-label="Available modules">
        <a class="<?= ($activePage ?? '') === 'observer' ? 'active' : '' ?>" href="<?= e(hub_url('/observer')) ?>"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('observer') ?></span><span>Observer</span></a>
        <?php foreach (ERCHub\ObserverAccess::MODULES as $key => $module): ?>
          <?php if (in_array($key, $observerModules, true) || ($key === 'event_calendar' && !empty($user['can_view_stripped_event_calendar']))): ?>
            <a class="<?= ERCHub\ObserverAccess::routeModule(hub_path()) === $key ? 'active' : '' ?>" href="<?= e(hub_url($module['path'])) ?>"><span class="nav-icon" aria-hidden="true"><?= ERCHub\HubIcon::svg(ERCHub\HubIcon::observerName($key)) ?></span><span><?= e($module['label']) ?></span></a>
          <?php endif; ?>
        <?php endforeach; ?>
      </nav>
      <div class="observer-sidebar-signout">
        <?php include __DIR__ . '/_sign-out-options.php'; ?>
      </div>
    </aside>
    <main class="main-area">
      <header class="topbar observer-topbar">
        <div class="topbar-title"><span class="eyebrow"><?= $observerCanWrite ? 'OBSERVER · WRITE ACCESS' : 'OBSERVER · VIEW ACCESS' ?></span><h1><?= e($pageTitle ?? 'Observer') ?></h1></div>
        <div class="observer-topbar-actions">
          <?php include __DIR__ . '/_hub-search-trigger.php'; ?>
          <button class="profile-chip" type="button" data-profile-trigger aria-expanded="false" aria-label="Open account and sign-out options">
            <span class="avatar" style="<?= e(hub_avatar_style($user)) ?>"><?= e(hub_initials($user)) ?></span>
            <span><strong><?= e($user['display_name'] ?: $user['username']) ?></strong><small>Observer</small></span>
            <span class="profile-chevron" aria-hidden="true"><span class="ui-chevron"></span></span>
          </button>
        </div>
        <div class="profile-menu overlay-popover" data-profile-menu hidden>
          <div class="profile-menu-head"><strong><?= e($user['display_name'] ?: $user['username']) ?></strong><span>@<?= e($user['username']) ?></span></div>
          <?php include __DIR__ . '/_sign-out-options.php'; ?>
        </div>
      </header>
      <?php if (($activePage ?? '') !== 'observer'): ?><div class="observer-readonly-banner" role="note"><?php if ($observerCanWriteMessages): ?><strong>Messaging access</strong><span>Your administrator has enabled: <?= e(implode(', ', array_map(static fn (string $action): string => ERCHub\ObserverAccess::MESSAGE_ACTIONS[$action], $observerMessageActions))) ?>.</span><?php elseif ($observerCanWrite): ?><strong>Write access</strong><span><?= e(ERCHub\ObserverAccess::WRITE_SCOPES[$observerCurrentModule]) ?></span><?php else: ?><strong>Viewing only</strong><span>You can browse this module. An administrator controls which modules appear here.</span><?php endif; ?></div><?php endif; ?>
      <?= $content ?>
    </main>
  </div>
  <div class="toast-stack" aria-live="polite" aria-atomic="true" data-toast-stack></div>
  <?php require __DIR__ . '/_hub-search.php'; ?>
</body>
</html>
