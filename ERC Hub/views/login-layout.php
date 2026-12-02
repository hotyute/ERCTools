<?php
$loginSiteSettings = is_array($siteSettings ?? null) ? $siteSettings : [];
$loginPortalName = trim((string) ($loginSiteSettings['portal_name'] ?? 'ERC Hub')) ?: 'ERC Hub';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#102a43">
  <meta name="description" content="Sign in to the ERC management hub.">
  <title><?= e($pageTitle ?? 'Sign in') ?> · <?= e($loginPortalName) ?></title>
  <link rel="icon" type="image/x-icon" href="<?= e(hub_url('/favicon.ico?v=ag-lockdown')) ?>">
  <link rel="apple-touch-icon" href="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>">
  <link rel="stylesheet" href="<?= e(hub_asset_url('app.css')) ?>">
  <script src="<?= e(hub_asset_url('app.js')) ?>" defer></script>
  <script src="<?= e(hub_asset_url('session-recovery.js')) ?>" defer></script>
</head>
<body class="login-body" data-base-url="<?= e(rtrim(hub_url('/'), '/')) ?>">
  <?= $content ?>
</body>
</html>
