<?php foreach ($customSubmenuItems as $customNavigationItem): ?>
  <?php if (in_array(($customNavigationItem['kind'] ?? 'link'), ['heading', 'break'], true)): ?>
    <span data-site-nav-id="<?= e($customNavigationItem['id']) ?>" data-site-nav-custom="true" data-site-nav-deletable="true" data-nav-divider="<?= ($customNavigationItem['kind'] ?? '') === 'break' ? 'true' : 'false' ?>" data-nav-section-break="<?= ($customNavigationItem['kind'] ?? '') === 'break' && ($customNavigationItem['ends_section'] ?? true) ? 'true' : 'false' ?>" data-site-nav-label="<?= e($customNavigationItem['label']) ?>"><span data-site-edit-key="nav.custom.<?= e($customNavigationItem['id']) ?>"><?= e($customNavigationItem['label']) ?></span></span>
  <?php else: ?>
    <a data-site-nav-id="<?= e($customNavigationItem['id']) ?>" data-site-nav-portable="true" data-site-nav-custom="true" data-site-nav-deletable="true" data-site-nav-label="<?= e($customNavigationItem['label']) ?>" class="<?= $layoutCustomNavigationActive($customNavigationItem) ? 'active' : '' ?>" href="<?= e(hub_url((string) $customNavigationItem['url'])) ?>"><i><?= e($customNavigationItem['icon']) ?></i><span data-site-edit-key="nav.custom.<?= e($customNavigationItem['id']) ?>"><?= e($customNavigationItem['label']) ?></span></a>
  <?php endif; ?>
<?php endforeach; ?>
