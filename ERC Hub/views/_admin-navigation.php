<?php if ($layoutInAdminMode): ?>
  <div class="admin-mode-mobile">
    <button type="button" data-admin-sections-toggle aria-expanded="false" aria-controls="admin-mode-navigation">
      <?= ERCHub\HubIcon::svg('list') ?><strong>Admin Sections</strong><span class="ui-chevron" aria-hidden="true"></span>
    </button>
    <a href="<?= e(hub_url('/dashboard')) ?>" data-exit-admin-mode><?= ERCHub\HubIcon::svg('arrow-left') ?><strong>Exit Admin</strong></a>
  </div>
<?php endif; ?>
<nav class="main-nav nav-menu-submenu admin-mode-navigation" id="admin-mode-navigation" data-site-nav-list="admin" aria-label="Admin navigation" <?= $layoutInAdminMode ? '' : 'hidden' ?>>
  <a class="admin-mode-overview-link<?= $layoutActivePage === 'admin-overview' ? ' active' : '' ?>" href="<?= e(hub_url('/admin')) ?>"<?= $layoutActivePage === 'admin-overview' ? ' aria-current="page"' : '' ?>>
    <i aria-hidden="true"><?= ERCHub\HubIcon::module('admin-overview') ?></i><span>Overview</span>
  </a>
  <?php foreach (ERCHub\SiteEditorRepository::adminNavigationItems($user) as $id => $item): ?>
    <?php if (!$layoutNavigationVisible($id)) continue; ?>
    <?php if ($item['kind'] === 'heading'): ?>
      <span data-site-nav-id="<?= e($id) ?>" data-site-nav-deletable="true" data-site-nav-label="<?= e($item['label'] . ' heading') ?>">
        <span data-site-edit-key="<?= e($item['label_key']) ?>"><?= e($item['label']) ?></span>
      </span>
    <?php else: ?>
      <?php $current = $layoutActiveNavigationId === $id; ?>
      <a data-site-nav-id="<?= e($id) ?>" data-site-nav-portable="true" data-site-nav-deletable="true" data-site-nav-label="<?= e($item['label']) ?>"<?= isset($item['tab']) ? ' data-admin-nav-tab="' . e($item['tab']) . '"' : '' ?> class="<?= $current ? 'active' : '' ?>" href="<?= e(hub_url($item['url'])) ?>"<?= $current ? ' aria-current="page"' : '' ?>>
        <i aria-hidden="true"><?= ERCHub\HubIcon::svg($item['icon']) ?></i><span data-site-edit-key="<?= e($item['label_key']) ?>"><?= e($item['label']) ?></span>
        <?= $id === 'admin-leave-review' ? $layoutNotificationBadge($id) : '' ?>
      </a>
    <?php endif; ?>
  <?php endforeach; ?>
  <?php $customSubmenuItems = $layoutCustomNavigation['admin']; require __DIR__ . '/navigation-custom-items.php'; ?>
</nav>
