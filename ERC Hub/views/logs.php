<div class="page-content logs-page navigation-modules-page">
  <section class="page-intro logs-intro">
    <div>
      <span class="status-pill"><i></i><?= e($siteSettings['organisation_label'] ?? 'AG WORKPLACE') ?> records</span>
      <h2 data-site-edit-key="logs.heading">Logs</h2>
      <p data-site-edit-key="logs.introduction">Open the shared operational records used across AG Workplace.</p>
    </div>
  </section>

  <header class="navigation-category-head">
    <span class="eyebrow" data-site-edit-key="logs.category"><?= e($siteSettings['organisation_label'] ?? 'AG WORKPLACE') ?></span>
    <h3>Operational logs</h3>
    <p>Live registers for routine checks, incoming calls and technical faults.</p>
  </header>

  <?php
  $moduleAriaLabel = 'AG Workplace logs';
  $moduleEmptyIcon = 'logs';
  $moduleEmptyTitle = 'No logs are grouped here';
  $moduleEmptyText = 'An Administrator can add or move links into the Logs submenu while site edit mode is on.';
  require __DIR__ . '/navigation-modules.php';
  ?>
</div>
