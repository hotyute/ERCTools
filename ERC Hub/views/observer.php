<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$observerModules = is_array($user['observer_modules'] ?? null) ? $user['observer_modules'] : [];
$observerHasMessagingActions = in_array('messages', $observerModules, true)
    && !empty($user['observer_message_actions']);
$overviewMode = !empty($overviewMode);
?>
<div class="page-content observer-page">
  <section class="observer-hero panel">
    <span class="eyebrow"><?= $overviewMode ? 'YOUR HUB OVERVIEW' : 'OBSERVER ACCESS' ?></span>
    <h2><?= $overviewMode ? 'Your permitted view' : 'Welcome, ' . e(explode(' ', trim($user['display_name'] ?: $user['username']))[0]) ?></h2>
    <p><?= $observerModules === []
        ? 'No Hub modules have been enabled for this account yet. Please ask an administrator to choose what you may view.'
        : 'The areas below have been enabled for your account. Each shows whether you have View or Write access; your administrator can change these permissions at any time.' ?></p>
  </section>

  <?php if ($observerModules !== []): ?>
    <section class="observer-available" aria-labelledby="observer-available-title">
      <div class="section-heading"><div><span class="eyebrow">AVAILABLE TO YOU</span><h3 id="observer-available-title">Modules</h3></div></div>
      <div class="observer-module-grid">
        <?php foreach (ERCHub\ObserverAccess::MODULES as $key => $module): ?>
          <?php $strippedCalendar = $key === 'event_calendar' && !empty($user['can_view_stripped_event_calendar']); ?>
          <?php if (in_array($key, $observerModules, true) || $strippedCalendar): ?>
            <a class="observer-module-card" href="<?= e(hub_url($module['path'])) ?>"><small><?= ERCHub\HubIcon::svg(ERCHub\HubIcon::observerName($key)) ?> <?= e($module['group']) ?></small><strong><?= e($module['label']) ?></strong><span><?= !$strippedCalendar && ERCHub\ObserverAccess::canWriteModule($user, $key) ? 'Write access' : 'View access' ?> <?= ERCHub\HubIcon::svg('arrow-right') ?></span></a>
          <?php endif; ?>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($overviewMode && in_array('rota', $observerModules, true)): ?>
    <section class="observer-summary panel"><div class="panel-head"><div><span class="eyebrow">TODAY</span><h3>Live schedule</h3></div><a href="<?= e(hub_url('/rota')) ?>">Full rota →</a></div>
      <div class="today-list">
        <?php if (empty($todaysShifts)): ?><div class="empty-state compact"><strong>No shifts entered today</strong></div><?php endif; ?>
        <?php foreach (($todaysShifts ?? []) as $shift): ?><article><span class="person-avatar" style="<?= e(hub_avatar_style($shift)) ?>"><?= e(hub_initials($shift)) ?></span><span><strong><?= e($shift['display_name']) ?></strong><small><?= e($shift['team_label']) ?></small></span><b class="dynamic-shift" style="--shift-bg:<?= e($shift['color']) ?>;--shift-fg:<?= e($shift['text_color']) ?>"><?= e($shift['display_code']) ?></b></article><?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>

  <?php if ($overviewMode && in_array('notices', $observerModules, true) && !empty($latestNotices)): ?>
    <section class="observer-summary panel"><div class="panel-head"><div><span class="eyebrow">LATEST UPDATES</span><h3>Notice Board</h3></div><a href="<?= e(hub_url('/tools/notice-board')) ?>">All notices →</a></div>
      <div class="observer-notice-list">
        <?php foreach ($latestNotices as $notice): ?>
          <a href="<?= e(hub_url('/tools/notice-board?month=' . rawurlencode((string) $notice['month']) . '&entry_alert=1#notice-' . (int) $notice['id'])) ?>"><strong><?= e(trim((string) ($notice['title'] ?? '')) ?: 'Notice') ?></strong><span><?= e(mb_strimwidth(preg_replace('/\s+/', ' ', (string) $notice['body']), 0, 180, '…')) ?></span></a>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endif; ?>
</div>
