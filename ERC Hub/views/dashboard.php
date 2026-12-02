<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require_once dirname(__DIR__) . '/src/SiteEditorRepository.php';
$todayLabel = (new DateTimeImmutable('today'))->format('l, j F');
$personalRotaTrail = ($user['position'] ?? '') !== 'Administrator' && empty($user['can_edit_rota']);
?>
<div class="page-content dashboard-page">
  <section class="welcome-row">
    <div><span class="status-pill"><i></i><?= e($todayLabel) ?></span><h2>Good <?= (int) date('G') < 12 ? 'morning' : ((int) date('G') < 18 ? 'afternoon' : 'evening') ?>, <?= e(explode(' ', trim($user['display_name'] ?: $user['username']))[0]) ?>.</h2><p data-site-edit-key="dashboard.introduction">Here’s what’s happening across the team today.</p></div>
  </section>

  <?php if ($rotaAvailable ?? true): ?>
  <section class="dashboard-feature-section dashboard-rota-section" aria-labelledby="dashboard-rota-title">
    <header class="dashboard-feature-heading">
      <span class="dashboard-feature-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('rota') ?></span>
      <div class="dashboard-feature-heading-copy"><span class="eyebrow">WORKPLACE SCHEDULE</span><h3 id="dashboard-rota-title">Rota</h3></div>
      <a class="dashboard-feature-link" href="<?= e(hub_url('/rota')) ?>">View full rota <span aria-hidden="true">→</span></a>
    </header>

    <div class="dashboard-feature-body">
      <div class="dashboard-grid">
      <section class="dashboard-feature-card panel today-panel">
        <div class="panel-head"><div><span class="eyebrow">LIVE SCHEDULE</span><h3 data-site-edit-key="dashboard.rota_today.heading">On rota today</h3></div><a href="<?= e(hub_url('/rota')) ?>">View month <span>→</span></a></div>
        <div class="today-list">
          <?php if ($todaysShifts === []): ?>
            <div class="empty-state compact"><span>○</span><strong>No shifts entered today</strong><p>The rota is ready for an editor to add cover.</p></div>
          <?php else: ?>
            <?php foreach ($todaysShifts as $index => $shift): ?>
              <article>
                <span class="person-avatar" style="<?= e(hub_avatar_style($shift)) ?>"><?= e(hub_initials($shift)) ?></span>
                <span><strong><?= e($shift['display_name']) ?></strong><small><?= e($shift['team_label']) ?></small></span>
                <b class="dynamic-shift" style="--shift-bg:<?= e($shift['color']) ?>;--shift-fg:<?= e($shift['text_color']) ?>"><?= e($shift['display_code']) ?></b>
                <?php if ((int) $shift['confirmed']): ?><i class="row-confirmed">✓</i><?php endif; ?>
              </article>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>

      <section class="dashboard-feature-card panel activity-panel">
        <div class="panel-head"><div><span class="eyebrow"><?= $personalRotaTrail ? 'YOUR AUDIT TRAIL' : 'AUDIT TRAIL' ?></span><h3 data-site-edit-key="dashboard.recent_changes.heading">Recent rota changes</h3></div></div>
        <div class="activity-list">
          <?php if ($recentChanges === []): ?>
            <div class="empty-state compact"><span>↻</span><strong>No changes yet</strong><p><?= $personalRotaTrail ? 'Changes to your rota will appear here.' : 'Rota edits will appear here automatically.' ?></p></div>
          <?php else: ?>
            <?php foreach ($recentChanges as $change): ?>
              <?php
                $affectedDateValue = (string) ($change['shift_date'] ?? '');
                $affectedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $affectedDateValue);
                if (!$affectedDate || $affectedDate->format('Y-m-d') !== $affectedDateValue) $affectedDate = null;
                $monthChange = str_starts_with((string) ($change['action'] ?? ''), 'month_')
                    || str_starts_with((string) ($change['action'] ?? ''), 'day_note_row_');
                $affectedDateLabel = $affectedDate?->format($monthChange ? 'M Y' : ($affectedDate->format('Y') === date('Y') ? 'j M' : 'j M Y'));
                $affectedDateDescription = $affectedDate ? ($monthChange ? 'Rota Month: ' . $affectedDate->format('F Y') : 'Rota Date: ' . $affectedDate->format('l, j F Y')) : '';
              ?>
              <article><span class="activity-dot" aria-hidden="true"></span><div>
                <?php if ($affectedDate): ?><time class="activity-rota-date" datetime="<?= e($affectedDate->format($monthChange ? 'Y-m' : 'Y-m-d')) ?>" title="<?= e($affectedDateDescription) ?>" aria-label="<?= e($affectedDateDescription) ?>"><svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><rect x="2" y="3.5" width="12" height="10.5" rx="2"/><path d="M5 2v3M11 2v3M2 7h12M5 10h2M9 10h2"/></svg><?= e($affectedDateLabel) ?></time><?php endif; ?>
                <strong><?= e($change['summary']) ?></strong><small><?= e($change['actor_username'] ?: 'System') ?> · <time datetime="<?= e($change['created_at']) ?>" data-relative-time><?= e($change['created_at']) ?></time></small>
              </div></article>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
      </div>
    </div>
  </section>

  <?php endif; ?>

  <?php if (!empty($latestNotices)): ?>
  <?php
    $dashboardNoticeCategories = array_column($noticeTaxonomy['categories'] ?? [], null, 'name');
    $dashboardNoticePriorities = array_column($noticeTaxonomy['priorities'] ?? [], null, 'code');
  ?>
  <section class="dashboard-feature-section" aria-labelledby="dashboard-notices-title">
    <header class="dashboard-feature-heading">
      <span class="dashboard-feature-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('notice-board') ?></span>
      <div class="dashboard-feature-heading-copy"><span class="eyebrow">LATEST UPDATES</span><h3 id="dashboard-notices-title">Notice Board</h3><p data-site-edit-key="dashboard.notices.heading">Company announcements</p></div>
      <a class="dashboard-feature-link" href="<?= e(hub_url('/tools/notice-board')) ?>">Open Notice Board <span aria-hidden="true">→</span></a>
    </header>
    <div class="dashboard-feature-body">
    <div class="dashboard-feature-card dashboard-notice-list<?= count($latestNotices) >= 3 ? ' has-feature-layout' : '' ?>">
      <?php foreach ($latestNotices as $noticeIndex => $notice): ?>
        <?php
          $noticeMonth = (string) $notice['month'];
          $noticeLink = '/tools/notice-board?month=' . rawurlencode($noticeMonth) . '&entry_alert=1#notice-' . $notice['id'];
          $noticeDate = (new DateTimeImmutable($notice['created_at']))->setTimezone(new DateTimeZone(date_default_timezone_get()));
          $categoryColours = $dashboardNoticeCategories[$notice['category']] ?? ['background' => '#EDF2F4', 'text' => '#466174'];
          $priorityColours = $dashboardNoticePriorities[$notice['priority']] ?? ['accent' => '#8EB9AD', 'background' => '#E9F7F3', 'text' => '#287565'];
          $noticeColours = '--notice-category-bg:' . $categoryColours['background'] . ';--notice-category-text:' . $categoryColours['text']
            . ';--notice-priority-bg:' . $priorityColours['background'] . ';--notice-priority-text:' . $priorityColours['text']
            . ';--notice-priority-accent:' . $priorityColours['accent'] . ';';
        ?>
        <a class="dashboard-notice priority-<?= e($notice['priority']) ?><?= $noticeIndex === 0 ? ' is-latest' : '' ?><?= $notice['is_required'] && !$notice['is_read'] ? ' unread' : '' ?>" href="<?= e(hub_url($noticeLink)) ?>" style="<?= e($noticeColours) ?>">
          <span class="dashboard-notice-icon"><?= $notice['pinned'] ? ERCHub\HubIcon::svg('push-pin') : ERCHub\HubIcon::module('notice-board') ?></span>
          <span class="dashboard-notice-copy"><span><?php if ($noticeIndex === 0): ?><em class="dashboard-notice-latest">Latest</em><?php endif; ?><em class="dashboard-notice-category"><?= e($notice['category']) ?></em><?php if ($notice['is_required'] && !$notice['is_read']): ?><b>Needs reading</b><?php endif; ?></span><?php if (trim((string) ($notice['title'] ?? '')) !== ''): ?><strong><?= e($notice['title']) ?></strong><?php endif; ?><small><?= e(mb_strimwidth(preg_replace('/\s+/', ' ', $notice['body']), 0, $noticeIndex === 0 ? 260 : 145, '…')) ?></small></span>
          <span class="dashboard-notice-meta"><span class="dashboard-notice-order"><span class="sr-only">Notice order </span><?= $noticeIndex + 1 ?></span><time datetime="<?= e($notice['created_at']) ?>"><?= e($noticeDate->format('j M')) ?></time><i class="ui-chevron right" aria-hidden="true"></i></span>
        </a>
      <?php endforeach; ?>
    </div>
    </div>
  </section>
  <?php endif; ?>

  <section class="tools-section">
    <div class="section-heading"><div><span class="eyebrow">WORKPLACE TOOLS</span><h3 data-site-edit-key="dashboard.tools.heading">Everything you need</h3></div><a href="<?= e(hub_url('/tools')) ?>">Browse all tools <span>→</span></a></div>
    <div class="tool-card-grid">
      <?php if ($rotaAvailable ?? true): ?><a class="tool-card available" href="<?= e(hub_url('/rota')) ?>"><span class="tool-glyph teal-tool"><?= ERCHub\HubIcon::module('rota') ?></span><span><strong>Team rota</strong><small>Shifts, leave, cover and notes</small></span><b>Open <?= ERCHub\HubIcon::svg('arrow-right') ?></b></a><?php endif; ?>
      <?php if ($testsAvailable ?? true): ?><a class="tool-card available" href="<?= e(hub_url('/tests')) ?>"><span class="tool-glyph amber-tool"><?= ERCHub\HubIcon::module('test-centre') ?></span><span><strong>Test Centre</strong><small>Assignments, attempts and results</small></span><b>Open <?= ERCHub\HubIcon::svg('arrow-right') ?></b></a><?php endif; ?>
      <a class="tool-card available" href="<?= e(hub_url('/leave')) ?>"><span class="tool-glyph blue-tool"><?= ERCHub\HubIcon::module('leave') ?></span><span><strong>Leave requests</strong><small>Balance, requests and decisions</small></span><b>Open <?= ERCHub\HubIcon::svg('arrow-right') ?></b></a>
      <?php if (ERCHub\SiteEditorRepository::canUseAdminMode($user)): ?><a class="tool-card available" href="<?= e(hub_url('/admin')) ?>" data-enter-admin-mode><span class="tool-glyph violet-tool"><?= ERCHub\HubIcon::module('admin-mode') ?></span><span><strong>Admin Mode</strong><small>Open your management workspace</small></span><b>Enter <?= ERCHub\HubIcon::svg('arrow-right') ?></b></a><?php else: ?><article class="tool-card"><span class="tool-glyph blue-tool"><?= ERCHub\HubIcon::module('logs') ?></span><span><strong>Handover log</strong><small>A shared operational record</small></span><b>Coming next</b></article><?php endif; ?>
    </div>
  </section>
</div>
