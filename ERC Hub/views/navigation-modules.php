<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$navigationModules = is_array($navigationModules ?? null) ? $navigationModules : [];
?>
<section class="large-tool-grid navigation-module-grid" aria-label="<?= e($moduleAriaLabel ?? 'Available modules') ?>">
  <?php foreach ($navigationModules as $module): ?>
    <a class="large-tool-card ready navigation-module-card" data-site-module-id="<?= e($module['id']) ?>" href="<?= e(hub_url((string) $module['url'])) ?>">
      <span class="large-tool-icon" aria-hidden="true"><?= $module['state'] === 'CUSTOM' ? ERCHub\HubIcon::custom($module) : ERCHub\HubIcon::svg($module['icon']) ?></span>
      <span class="tool-state"><?= e($module['state']) ?></span>
      <h3 data-site-edit-key="<?= e($module['label_key']) ?>"><?= e($module['label']) ?></h3>
      <p data-site-edit-key="<?= e($module['description_key']) ?>"><?= e($module['description']) ?></p>
      <div><span><?= e($module['action']) ?></span><?= ERCHub\HubIcon::svg('arrow-right') ?></div>
    </a>
  <?php endforeach; ?>

  <?php if ($navigationModules === []): ?>
    <article class="large-tool-card navigation-module-empty">
      <span class="large-tool-icon" aria-hidden="true"><?= ERCHub\HubIcon::module($moduleEmptyIcon ?? '') ?></span>
      <span class="tool-state planned">EMPTY</span>
      <h3><?= e($moduleEmptyTitle ?? 'Nothing is grouped here') ?></h3>
      <p><?= e($moduleEmptyText ?? 'An Administrator can organise this area in site edit mode.') ?></p>
      <div><span>Sidebar controlled</span><b aria-hidden="true">·</b></div>
    </article>
  <?php endif; ?>
</section>
