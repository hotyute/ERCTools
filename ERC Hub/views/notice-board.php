<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require __DIR__ . '/_text-colour-palette-template.php';
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
$notices = $noticeData['notices'];
$stickyNotices = $noticeData['sticky_notices'] ?? [];
$stats = $noticeData['stats'];
$people = $noticeData['people'];
$displayPeriodOptions = [
    '24' => ['label' => '24 hours', 'stat_label' => 'Last 24 hours'],
    '48' => ['label' => '48 hours', 'stat_label' => 'Last 48 hours'],
    '72' => ['label' => '72 hours', 'stat_label' => 'Last 72 hours'],
    'week' => ['label' => 'Last week', 'stat_label' => 'Last week'],
    'all' => ['label' => 'Month', 'stat_label' => 'This month'],
];
$displayPeriod = (string) ($noticeData['display_period'] ?? 'week');
$noticePlayground = !empty($noticePlayground);
$observerReadOnly = !ERCHub\ObserverAccess::canWriteModule($user, 'notices');
$canConfirmNoticeRead = ($user['position'] ?? '') !== 'Observer' || !$observerReadOnly;
$noticeLayout = $noticeLayout ?? 'classic';
$noticeLiveLayout = $noticeLiveLayout ?? 'classic';
$noticeLayout = in_array($noticeLayout, ['classic', 'combined-v1', 'combined-v2', 'combined-v3', 'columns-v1'], true) ? $noticeLayout : 'classic';
$noticeLiveLayout = in_array($noticeLiveLayout, ['classic', 'combined-v1', 'combined-v2', 'combined-v3', 'columns-v1'], true) ? $noticeLiveLayout : 'classic';
$classicColumnViewAvailable = $noticePlayground || $noticeLayout === 'columns-v1';
$noticeBaseLayout = $noticeLayout === 'columns-v1' ? 'combined-v3' : $noticeLayout;
$combinedNoticeLayout = in_array($noticeBaseLayout, ['combined-v1', 'combined-v2', 'combined-v3'], true);
$compactHeaderLayout = in_array($noticeBaseLayout, ['combined-v2', 'combined-v3'], true);
$countdownLayout = $noticeBaseLayout === 'combined-v3';
$noticeLayoutNames = ['classic' => 'Original design', 'combined-v1' => 'Combined read control', 'combined-v2' => 'Compact header actions', 'combined-v3' => 'Compact header + countdown', 'columns-v1' => 'Classic column view'];
$noticeBasePath = $noticePlayground ? '/admin/playground/notice-board-lab' : '/tools/notice-board';
$isAdministrator = strcasecmp(trim((string) ($user['position'] ?? '')), 'Administrator') === 0;
$noticeBoardSettings = is_array($noticeBoardSettings ?? null) ? $noticeBoardSettings : [];
$noticeTitleDisplayLength = max(10, min(120, (int) ($noticeBoardSettings['notice_title_display_length'] ?? 30)));
$noticeBodyFontSize = max(13, min(20, (int) ($noticeBoardSettings['notice_body_font_size'] ?? 15)));
$noticePostsBold = (string) ($noticeBoardSettings['notice_posts_bold'] ?? '1') === '1';
$noticeDefaultAudience = (string) ($noticeBoardSettings['notice_default_audience'] ?? 'all') === 'none' ? 'none' : 'all';
$noticeLinkPreviews = (string) ($noticeBoardSettings['notice_link_previews'] ?? '1') === '1';
$noticeAttachmentsEnabled = (string) ($noticeBoardSettings['notice_attachments_enabled'] ?? '1') === '1';
$noticeAttachmentMaxMb = max(0.5, min(30, (float) ($noticeBoardSettings['notice_attachment_max_mb'] ?? 5)));
$noticeAttachmentExpiryHours = max(1, min(720, (int) ($noticeBoardSettings['notice_attachment_expiry_hours'] ?? 720)));
$noticeCardDensity = (string) ($noticeBoardSettings['notice_card_density'] ?? 'compact');
if (!in_array($noticeCardDensity, ['tight', 'compact', 'comfortable'], true)) {
    $noticeCardDensity = 'compact';
}
$noticeState = json_encode(
    ['notices' => $notices, 'sticky_notices' => $stickyNotices, 'people' => $people, 'taxonomy' => $noticeData['taxonomy'] ?? [], 'month' => $noticeData['month'], 'current_month' => $noticeData['current_month'], 'display_period' => $displayPeriod],
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
);
$noticeTaxonomy = $noticeData['taxonomy'] ?? ['categories' => [], 'priorities' => []];
$categoryDefinitions = array_column($noticeTaxonomy['categories'], null, 'name');
$priorityDefinitions = array_column($noticeTaxonomy['priorities'], null, 'code');
$priorityLabels = array_map(static fn (array $definition): string => $definition['name'], $priorityDefinitions);
?>
<div class="page-content notice-board-page notice-density-<?= e($noticeCardDensity) ?> notice-layout-<?= e($noticeBaseLayout) ?><?= $noticeLayout === 'columns-v1' ? ' notice-layout-columns-v1' : '' ?><?= $noticePlayground ? ' notice-board-lab' : '' ?><?= !$noticePlayground && $noticeLayout === 'columns-v1' ? ' notice-view-classic' : '' ?>" data-notice-board data-notice-layout="<?= e($noticeLayout) ?>" <?= $noticePlayground ? 'data-notice-playground="1" data-notice-live-layout="' . e($noticeLiveLayout) . '" data-live-local="1"' : '' ?> data-live-module="<?= $noticePlayground ? 'notice-lab' : 'notices' ?>" data-live-revision="<?= e($liveRevision ?? 0) ?>" data-user-id="<?= e($user['id']) ?>" data-can-manage="<?= $noticePlayground || !empty($user['can_manage_notices']) ? '1' : '0' ?>" data-default-audience="<?= e($noticeDefaultAudience) ?>" data-link-previews="<?= $noticeLinkPreviews ? '1' : '0' ?>" data-posts-bold="<?= $noticePostsBold ? '1' : '0' ?>" data-attachments-enabled="<?= $noticeAttachmentsEnabled ? '1' : '0' ?>" data-attachment-max-mb="<?= e($noticeAttachmentMaxMb) ?>" data-attachment-expiry-hours="<?= e($noticeAttachmentExpiryHours) ?>" style="--notice-body-font-size:<?= e($noticeBodyFontSize) ?>px;--notice-body-font-weight:<?= $noticePostsBold ? '700' : '400' ?>;">
  <template data-notice-state><?= e($noticeState) ?></template>
  <?php if ($noticePlayground): ?>
    <nav class="admin-breadcrumbs" aria-label="Admin location"><a href="<?= e(hub_url('/admin')) ?>">Admin</a><span>›</span><strong>Playground</strong><span>›</span><em>Notice Board Lab</em></nav>
    <div class="notice-lab-banner" role="note">
      <span class="notice-lab-mark">LAB</span>
      <div><strong data-notice-lab-banner-title><?= $noticeLiveLayout === $noticeLayout ? 'This Notice Board design is live' : 'Preview the next Notice Board design' ?></strong><small data-notice-lab-banner-copy>Only you can see these sample and test notices. Publishing changes the design only—posts, replies and read marks stay here and never notify anyone.</small></div>
      <span class="notice-lab-live-design"><small>LIVE NOW</small><strong><?= e($noticeLayoutNames[$noticeLiveLayout]) ?></strong></span>
      <?php if ($isAdministrator): ?><button class="button primary notice-lab-publish" type="button" data-notice-lab-publish <?= $noticeLiveLayout === $noticeLayout ? 'disabled' : '' ?>><?= $noticeLiveLayout === $noticeLayout ? 'Design is live' : 'Publish design to live' ?></button><?php endif; ?>
      <button class="button ghost" type="button" data-notice-lab-reset>Reset samples</button>
      <a class="button ghost" href="<?= e(hub_url('/tools/notice-board')) ?>">Open live board</a>
      <span class="sr-only" role="status" aria-live="polite" data-notice-lab-publish-status></span>
    </div>
  <?php endif; ?>
  <section class="page-intro notice-board-intro">
    <div><span class="status-pill"><i></i><?= $noticePlayground ? 'Interactive playground' : 'Official workplace channel' ?></span><h2<?= $noticePlayground ? '' : ' data-site-edit-key="notices.heading"' ?>><?= $noticePlayground ? 'Notice Board Lab' : 'Notice Board' ?></h2><p<?= $noticePlayground ? '' : ' data-site-edit-key="notices.introduction"' ?>><?= $noticePlayground ? 'Try notices and sticky strips before using the live board.' : 'Read company updates and share an announcement with everyone.' ?></p><span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span><?= $noticePlayground ? 'Practice mode' : 'Connecting live…' ?></span></span></div>
    <?php if (!$observerReadOnly): ?><div class="notice-intro-actions"><?php if (!$noticePlayground && !empty($user['can_manage_notices'])): ?><button class="button ghost" type="button" data-manage-notice-taxonomy>Categories &amp; priorities</button><?php endif; ?><button class="button ghost" type="button" data-new-sticky-notice>Sticky notice <span>+</span></button><button class="button primary" type="button" data-new-notice>Post a notice <span>+</span></button></div><?php endif; ?>
  </section>

  <section class="notice-sticky-dock" id="notice-sticky-dock" aria-label="Sticky notices" <?= $stickyNotices === [] ? 'hidden' : '' ?>>
    <h3 class="sr-only">Sticky notices</h3>
    <div class="notice-sticky-list" data-notice-sticky-list>
      <?php foreach ($stickyNotices as $notice): ?>
        <?php $canChangeSticky = !$observerReadOnly && ($noticePlayground || (int) $notice['author_user_id'] === (int) $user['id'] || !empty($user['can_manage_notices'])); ?>
        <article id="notice-<?= e($notice['id']) ?>" class="notice-sticky-item" data-notice-sticky data-notice-id="<?= e($notice['id']) ?>" data-live-animate style="--sticky-bg:<?= e($notice['sticky_background']) ?>;--sticky-fg:<?= e($notice['sticky_text_color']) ?>;" aria-label="Sticky notice by <?= e($notice['author_name']) ?>">
          <div class="notice-sticky-copy notice-rich-content" data-sticky-text-input><?= $notice['body_html'] ?></div>
          <div class="notice-sticky-actions" data-sticky-actions>
            <button class="notice-sticky-collapse" type="button" data-sticky-collapse aria-label="Hide this sticky notice" title="Hide this sticky notice"><span class="ui-chevron" aria-hidden="true"></span></button>
            <?php if ($canChangeSticky): ?>
              <div class="notice-sticky-edit-options" id="sticky-options-<?= e($notice['id']) ?>" data-sticky-edit-options hidden>
                <button type="button" data-sticky-edit-text aria-label="Edit sticky notice text" title="Edit text">T</button>
                <button type="button" data-sticky-edit-colours aria-label="Edit sticky notice colours" title="Edit colours">◉</button>
              </div>
              <button class="notice-sticky-edit-trigger" type="button" data-sticky-edit-toggle aria-label="Edit sticky notice" aria-expanded="false" aria-controls="sticky-options-<?= e($notice['id']) ?>" title="Edit sticky notice">✎</button>
              <button type="button" data-archive-notice="<?= e($notice['id']) ?>" data-sticky-remove aria-label="Archive sticky notice" title="Archive sticky notice">×</button>
            <?php endif; ?>
          </div>
          <?php if ($canChangeSticky): ?>
            <div class="notice-sticky-inline-panel" data-sticky-inline-panel hidden>
              <div class="notice-sticky-text-panel" data-sticky-text-panel hidden>
                <div class="notice-format-toolbar notice-sticky-format-toolbar" role="toolbar" aria-label="Sticky notice text formatting" data-sticky-toolbar>
                  <label class="notice-format-select" title="Text style"><span class="sr-only">Text style</span><select data-sticky-block-format aria-label="Text style"><option value="p">Paragraph</option><option value="h3">Heading</option><option value="h4">Subheading</option><option value="blockquote">Quote</option></select></label>
                  <label class="notice-format-size" title="Text size (12–24 px)"><span>Size</span><input type="number" min="12" max="24" step="1" value="14" data-sticky-font-size aria-label="Text size in pixels, 12 to 24"><span>px</span></label>
                  <span class="notice-format-divider" aria-hidden="true"></span>
                  <button class="notice-format-button format-bold" type="button" data-sticky-format="bold" aria-label="Bold" title="Bold (Ctrl+B)"><strong>B</strong></button>
                  <button class="notice-format-button format-italic" type="button" data-sticky-format="italic" aria-label="Italic" title="Italic (Ctrl+I)"><em>I</em></button>
                  <button class="notice-format-button format-underline" type="button" data-sticky-format="underline" aria-label="Underline" title="Underline (Ctrl+U)"><u>U</u></button>
                  <span class="notice-format-divider" aria-hidden="true"></span>
                  <button class="notice-format-button format-list" type="button" data-sticky-format="insertUnorderedList" aria-label="Bulleted list" title="Bulleted list">•≡</button>
                  <button class="notice-format-button format-list" type="button" data-sticky-format="insertOrderedList" aria-label="Numbered list" title="Numbered list">1≡</button>
                  <span class="notice-format-divider" aria-hidden="true"></span>
                  <button class="notice-format-button format-align" type="button" data-sticky-format="justifyLeft" aria-label="Align left" title="Align left">≡</button>
                  <button class="notice-format-button format-align centre" type="button" data-sticky-format="justifyCenter" aria-label="Align centre" title="Align centre">≡</button>
                  <button class="notice-format-button format-align right" type="button" data-sticky-format="justifyRight" aria-label="Align right" title="Align right">≡</button>
                  <span class="notice-format-divider" aria-hidden="true"></span>
                  <button class="notice-format-button format-link" type="button" data-sticky-link aria-label="Add or edit link" title="Add or edit link">↗</button>
                  <span class="notice-text-colour-control"><input type="color" value="#17324d" data-sticky-format-colour aria-label="Text colour" data-text-colour></span>
                  <button class="notice-format-button format-clear" type="button" data-sticky-clear-format aria-label="Clear formatting" title="Clear formatting">Tx</button>
                </div>
                <div class="notice-sticky-panel-foot"><small><span data-sticky-text-count>0</span> / 5,000</small><button type="button" data-sticky-cancel>Cancel</button><button type="button" class="notice-sticky-save" data-sticky-save-text>Save text</button></div>
              </div>
              <div class="notice-sticky-colour-panel" data-sticky-colour-panel hidden>
                <label>Strip colour<input type="color" data-sticky-background value="<?= e($notice['sticky_background']) ?>"></label>
                <span class="notice-text-colour-field"><span>Text colour</span><input type="color" data-sticky-text-colour value="<?= e($notice['sticky_text_color']) ?>" aria-label="Sticky notice text colour" data-text-colour data-text-colour-default="#172b3d"></span>
                <button type="button" data-sticky-cancel>Cancel</button><button type="button" class="notice-sticky-save" data-sticky-save-colours>Save colours</button>
              </div>
            </div>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  </section>
  <button class="notice-show-all-stickies" type="button" data-sticky-show-all hidden>Show All Stickies <span data-sticky-hidden-count></span></button>

  <nav class="module-month-nav notice-month-nav panel" aria-label="Notice Board month">
    <a class="month-step" href="<?= e(hub_url($noticeBasePath . '?month=' . $noticeData['previous_month'])) ?>" aria-label="Previous month"><span class="ui-chevron left" aria-hidden="true"></span></a>
    <label class="module-month-picker"><input type="month" value="<?= e($noticeData['month']) ?>" max="<?= e($noticeData['current_month']) ?>" data-notice-month aria-label="Choose Notice Board month"></label>
    <?php if ($noticeData['next_month']): ?><a class="month-step" href="<?= e(hub_url($noticeBasePath . '?month=' . $noticeData['next_month'])) ?>" aria-label="Next month"><span class="ui-chevron right" aria-hidden="true"></span></a><?php else: ?><span class="month-step disabled" aria-hidden="true"><span class="ui-chevron right"></span></span><?php endif; ?>
    <?php if ($noticeData['month'] !== $noticeData['current_month']): ?><a class="button ghost button-link" href="<?= e(hub_url($noticeBasePath . '?month=' . $noticeData['current_month'])) ?>">This month</a><?php endif; ?>
    <label class="notice-period-control"><span>Show</span><select data-notice-display-period data-live-preserve="notice-display-period" aria-label="Notices to display"><?php foreach ($displayPeriodOptions as $value => $option): ?><option value="<?= e($value) ?>" data-stat-label="<?= e($option['stat_label']) ?>" <?= $displayPeriod === $value ? 'selected' : '' ?>><?= e($option['label']) ?></option><?php endforeach; ?></select></label>
    <strong><?= e($noticeData['month_label']) ?></strong>
  </nav>

  <section class="notice-stat-grid" aria-label="Notice Board summary">
    <article class="panel"><span><?= ERCHub\HubIcon::svg('megaphone') ?></span><div><strong data-notice-stat="active"><?= e($stats['active']) ?></strong><small data-notice-stat-period><?= e($displayPeriodOptions[$displayPeriod]['stat_label'] ?? 'Last week') ?></small></div></article>
    <button class="panel notice-stat-filter" type="button" data-notice-stat-filter="pinned" data-notice-pinned-filter aria-pressed="false" aria-controls="notice-card-list" aria-label="Show only pinned notices" title="Show only pinned notices"><span><?= ERCHub\HubIcon::svg('push-pin') ?></span><div><strong data-notice-stat="pinned"><?= e($stats['pinned']) ?></strong><small>Pinned</small></div></button>
    <button class="panel unread-stat notice-stat-filter" type="button" data-notice-stat-filter="awaiting" data-notice-awaiting-filter aria-pressed="false" aria-controls="notice-card-list" aria-label="Show only notices awaiting your acknowledgement" title="Show only notices awaiting your acknowledgement"><span><?= ERCHub\HubIcon::svg('clipboard-text') ?></span><div><strong data-notice-stat="unread"><?= e($stats['unread']) ?></strong><small>Awaiting your tick</small></div></button>
    <button class="panel notice-stat-filter" type="button" data-notice-stat-filter="yours" data-notice-yours-filter aria-pressed="false" aria-controls="notice-card-list" aria-label="Show only notices posted by you" title="Show only notices posted by you"><span><?= ERCHub\HubIcon::svg('pencil-simple') ?></span><div><strong data-notice-stat="yours"><?= e($stats['yours']) ?></strong><small>Posted by you</small></div></button>
  </section>

  <section class="panel notice-board-shell">
    <header class="notice-board-toolbar">
      <div><span class="eyebrow"><?= e(mb_strtoupper($noticeData['month_label'])) ?> ANNOUNCEMENTS</span><h3>What everyone needs to know</h3><?php if ($classicColumnViewAvailable): ?><label class="notice-lab-view-picker">View <select data-notice-lab-view data-live-preserve="notice-lab-view" aria-label="Notice Board view"><option value="standard">Standard</option><option value="classic" <?= !$noticePlayground ? 'selected' : '' ?>>Classic</option></select></label><?php endif; ?></div>
      <div class="notice-filter-bar">
        <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search notices" data-notice-search data-live-preserve="notice-search"></label>
        <label class="category-filter"><span class="sr-only">Category</span><select data-notice-category data-live-preserve="notice-category"><option value="">All categories</option><?php foreach ($noticeData['categories'] as $category): ?><option value="<?= e(mb_strtolower($category)) ?>"><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label class="category-filter"><span class="sr-only">Priority</span><select data-notice-priority data-live-preserve="notice-priority"><option value="">All priorities</option><?php foreach ($noticeData['priorities'] as $priority): ?><option value="<?= e($priority) ?>"><?= e($priorityLabels[$priority] ?? ucfirst($priority)) ?></option><?php endforeach; ?></select></label>
        <button class="notice-favourites-filter" type="button" data-notice-favourites-filter aria-pressed="false" aria-controls="notice-card-list" title="Show your favourite notices in this month"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('star') ?></span> Favourites</button>
      </div>
    </header>

    <?php if (!$noticePlayground): ?><div id="notice-composing" class="notice-composing" data-notice-composing role="status" aria-live="polite" hidden><span class="notice-composing-dots" aria-hidden="true"><i></i><i></i><i></i></span><span data-notice-composing-label></span></div><?php endif; ?>

    <?php if ($classicColumnViewAvailable): ?><div class="notice-classic-column-head" aria-hidden="true"><span></span><span>Message</span><span>Posted by</span><span>Posted</span><span>Category</span><span>Priority</span><span>Expires</span><span>Activity</span><span></span></div><?php endif; ?>
    <div class="notice-card-list" id="notice-card-list" data-notice-list>
      <?php if ($notices === []): ?>
        <div class="empty-state notice-empty" data-notice-empty><span><?= ERCHub\HubIcon::svg('megaphone') ?></span><strong>No notices in <?= e($noticeData['month_label']) ?></strong><p>Use another month or post an announcement when there is news to share.</p></div>
      <?php endif; ?>
      <?php foreach ($notices as $index => $notice): ?>
        <?php
          $canChange = !$observerReadOnly && ($noticePlayground || (int) $notice['author_user_id'] === (int) $user['id'] || !empty($user['can_manage_notices']));
          $requiresReading = $notice['is_required'] && !$notice['is_read'];
          $audienceCount = (int) ($notice['audience_count'] ?? 0);
          $readCount = (int) ($notice['read_count'] ?? 0);
          $replyCount = (int) ($notice['reply_count'] ?? 0);
          $unreadReplyCount = (int) ($notice['unread_reply_count'] ?? 0);
          $unreadReplyMarker = $unreadReplyCount > 0 ? ' data-unread-replies="' . e($unreadReplyCount) . '"' : '';
          $readerCountLabel = $readCount . ' of ' . $audienceCount . ' read';
          $readerDisplayLabel = $combinedNoticeLayout ? $readCount . '/' . $audienceCount . ' read' : $readerCountLabel;
          $replyCountLabel = $replyCount . ' ' . ($replyCount === 1 ? 'reply' : 'replies')
            . ($unreadReplyCount > 0 ? ', ' . $unreadReplyCount . ' unread' : '');
          $attachments = !$noticePlayground && is_array($notice['attachments'] ?? null) ? $notice['attachments'] : [];
          $attachmentCount = count($attachments);
          $canViewReadership = $audienceCount > 0 && ($notice['is_read'] || $canChange);
          $noticeTitle = trim((string) ($notice['title'] ?? ''));
          $isFavourite = !empty($notice['is_favourite']);
          $noticeTitleDisplay = mb_strlen($noticeTitle) > $noticeTitleDisplayLength
            ? mb_substr($noticeTitle, 0, $noticeTitleDisplayLength - 3) . '...'
            : $noticeTitle;
          $search = mb_strtolower(implode(' ', [$notice['title'], $notice['body'], $notice['category'], $notice['author_name']]));
          $created = (new DateTimeImmutable($notice['created_at']))->setTimezone(new DateTimeZone(date_default_timezone_get()));
          $expiryTitle = !empty($notice['expires_time'])
            ? ' · expires ' . (new DateTimeImmutable($notice['expires_at']))->setTimezone(new DateTimeZone('Europe/London'))->format('d/m/Y H:i') . ' UK time'
            : '';
          $noticeDisplayPeriods = is_array($notice['display_periods'] ?? null) ? $notice['display_periods'] : ['all'];
          $shownInDisplayPeriod = in_array($displayPeriod, $noticeDisplayPeriods, true);
          $categoryDefinition = $categoryDefinitions[$notice['category']] ?? ['background' => '#EDF2F4', 'text' => '#466174'];
          $priorityDefinition = $priorityDefinitions[$notice['priority']] ?? ['background' => '#E9F7F3', 'text' => '#287565', 'accent' => '#8EB9AD'];
          $noticeColours = '--notice-category-bg:' . $categoryDefinition['background'] . ';--notice-category-text:' . $categoryDefinition['text']
            . ';--notice-priority-bg:' . $priorityDefinition['background'] . ';--notice-priority-text:' . $priorityDefinition['text']
            . ';--notice-priority-accent:' . $priorityDefinition['accent'] . ';';
        ?>
        <article id="notice-<?= e($notice['id']) ?>" class="notice-card priority-<?= e($notice['priority']) ?><?= $notice['pinned'] ? ' pinned' : '' ?><?= $isFavourite ? ' favourite' : '' ?><?= $requiresReading ? ' unread' : '' ?><?= $notice['expired'] ? ' expired' : '' ?>" data-notice-card data-notice-id="<?= e($notice['id']) ?>" data-search="<?= e($search) ?>" data-category="<?= e(mb_strtolower($notice['category'])) ?>" data-priority="<?= e($notice['priority']) ?>" data-display-periods="<?= e(implode(' ', $noticeDisplayPeriods)) ?>" style="<?= e($noticeColours) ?>" <?= $shownInDisplayPeriod ? '' : 'hidden' ?>>
          <div class="notice-priority-rail"><span></span></div>
          <?php if ($classicColumnViewAvailable): ?>
          <div class="notice-classic-row" data-notice-classic-row>
            <?php if (!$observerReadOnly): ?><button class="notice-favourite-button notice-classic-favourite" type="button" data-notice-favourite aria-pressed="<?= $isFavourite ? 'true' : 'false' ?>" aria-label="<?= $isFavourite ? 'Remove from favourites' : 'Add to favourites' ?>" title="<?= $isFavourite ? 'Remove from favourites' : 'Add to favourites' ?>"><?= ERCHub\HubIcon::svg($isFavourite ? 'star-fill' : 'star') ?></button><?php endif; ?>
            <div class="notice-classic-summary">
              <button class="notice-classic-details-toggle" type="button" data-notice-classic-expand aria-expanded="false" aria-controls="notice-classic-details-<?= e($notice['id']) ?>" aria-label="Notice details"></button>
              <div class="notice-classic-message notice-rich-content"><?= trim((string) $notice['body']) !== '' ? $notice['body_html'] : 'Empty notice' ?></div>
              <?php if ($notice['pinned']): ?><small class="notice-classic-pinned">◆ Pinned</small><?php endif; ?>
              <?php if ($attachmentCount > 0): ?><small class="notice-classic-attachments">⌁ <?= e($attachmentCount) ?> <?= $attachmentCount === 1 ? 'attachment' : 'attachments' ?></small><?php endif; ?>
              <small class="notice-classic-awaiting">Needs your tick</small>
            </div>
            <span class="notice-classic-author"><span class="person-avatar" style="<?= e(hub_avatar_style($notice)) ?>"><?= e($notice['author_initials'] ?: hub_initials(['display_name' => $notice['author_name'], 'username' => $notice['author_name']])) ?></span><strong><?= e($notice['author_name']) ?></strong></span>
            <time class="notice-classic-posted" datetime="<?= e($notice['created_at']) ?>"><strong><?= e($created->format('d/m/Y')) ?></strong><small data-notice-classic-relative>Posted recently</small></time>
            <span class="notice-classic-category"><?= e($notice['category']) ?></span>
            <span class="notice-classic-priority"><?= e($priorityLabels[$notice['priority']] ?? ucfirst($notice['priority'])) ?></span>
            <span class="notice-classic-expiry"><?php if ($notice['expires_on']): ?><strong><?= e((new DateTimeImmutable($notice['expires_on']))->format('d/m/Y')) ?><?= !empty($notice['expires_time']) ? ' ' . e($notice['expires_time']) : '' ?></strong><small data-notice-expires-at="<?= e($notice['expires_at']) ?>">Time left…</small><?php else: ?><span>No expiry</span><?php endif; ?></span>
            <span class="notice-classic-engagement">
              <?php if ($audienceCount > 0): ?>
                <span class="notice-classic-read-line" role="group" aria-label="Read confirmations">
                  <button class="notice-classic-readers" type="button" data-notice-readers="<?= e($notice['id']) ?>" data-read-count="<?= e($readCount) ?>" data-audience-count="<?= e($audienceCount) ?>" data-owner-view="<?= $canChange ? '1' : '0' ?>" aria-label="<?= e($canViewReadership ? 'View required readers: ' . $readerCountLabel : $readerCountLabel . '. Mark as read to view required readers') ?>" aria-haspopup="dialog" title="<?= $canViewReadership ? 'View required readers' : 'Mark as read to view required readers' ?>" <?= $canViewReadership ? '' : 'disabled' ?>><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2.5 12s3.5-5.5 9.5-5.5 9.5 5.5 9.5 5.5-3.5 5.5-9.5 5.5S2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="2.5"/></svg><strong id="notice-classic-reader-count-<?= e($notice['id']) ?>" data-notice-reader-count><?= e($readCount) ?>/<?= e($audienceCount) ?></strong></button>
                  <?php if ($notice['is_required'] && $canConfirmNoticeRead): ?><label class="notice-classic-read-toggle" title="<?= $notice['is_read'] ? 'Click to mark this notice as unread' : 'Confirm that you have read this notice' ?>"><input type="checkbox" data-notice-read="<?= e($notice['id']) ?>" aria-label="<?= $notice['is_read'] ? 'Mark this notice as unread' : 'Mark this notice as read' ?>" aria-describedby="notice-classic-reader-count-<?= e($notice['id']) ?>" <?= $notice['is_read'] ? 'checked' : '' ?>><span aria-hidden="true">✓</span></label><?php endif; ?>
                </span>
              <?php endif; ?>
              <button class="notice-classic-reply" type="button" data-notice-replies="<?= e($notice['id']) ?>" data-reply-count="<?= e($replyCount) ?>"<?= $unreadReplyMarker ?> data-can-reply="<?= !$observerReadOnly && !empty($notice['can_reply']) ? '1' : '0' ?>" aria-label="Open discussion: <?= e($replyCountLabel) ?>" aria-haspopup="dialog"><?php require __DIR__ . '/_reply-symbol.php'; ?><strong><?= e($replyCount) ?></strong></button>
            </span>
            <span class="notice-classic-actions"><button class="notice-classic-more" type="button" data-notice-classic-more aria-label="Notice actions" aria-expanded="false" aria-controls="notice-classic-menu-<?= e($notice['id']) ?>">⋮</button><span class="notice-classic-menu" id="notice-classic-menu-<?= e($notice['id']) ?>" hidden><?php if ($canChange): ?><button type="button" data-edit-notice="<?= e($notice['id']) ?>">Edit notice</button><button type="button" data-archive-notice="<?= e($notice['id']) ?>">Archive notice</button><?php endif; ?><button type="button" data-notice-classic-expand>View full notice</button></span></span>
          </div>
          <?php endif; ?>
          <div class="notice-card-main"<?= $classicColumnViewAvailable ? ' id="notice-classic-details-' . e($notice['id']) . '"' : '' ?>>
            <section class="notice-message-frame" aria-label="Notice posted by <?= e($notice['author_name']) ?>">
              <header class="notice-message-letterhead">
                <div class="notice-letterhead-primary">
                  <?php if (!empty($notice['author_is_placeholder']) && $isAdministrator): ?>
                    <button class="notice-author notice-author-placeholder is-linkable" type="button" data-link-notice-author="<?= e($notice['legacy_author_id']) ?>" data-imported-author-name="<?= e($notice['author_name']) ?>" title="Link this imported author to a Hub account">
                      <span class="person-avatar" style="<?= e(hub_avatar_style($notice)) ?>"><?= e($notice['author_initials'] ?: '?') ?></span>
                      <span><strong><?= e($notice['author_name']) ?></strong><small><span class="notice-unlinked-label">Unlinked</span></small></span>
                    </button>
                  <?php else: ?>
                    <span class="notice-author<?= !empty($notice['author_is_placeholder']) ? ' notice-author-placeholder' : '' ?>">
                      <span class="person-avatar" style="<?= e(hub_avatar_style($notice)) ?>"><?= e($notice['author_initials'] ?: hub_initials(['display_name' => $notice['author_name'], 'username' => $notice['author_name']])) ?></span>
                      <span><strong><?= e($notice['author_name']) ?></strong><?php if (!empty($notice['author_is_placeholder'])): ?><small><span class="notice-unlinked-label">Unlinked</span></small><?php endif; ?></span>
                    </span>
                  <?php endif; ?>
                  <?php if ($noticeTitle !== ''): ?><h3 class="notice-letterhead-title"<?php if ($noticeTitleDisplay !== $noticeTitle): ?> title="<?= e($noticeTitle) ?>" aria-label="<?= e($noticeTitle) ?>"<?php endif; ?>><?= e($noticeTitleDisplay) ?></h3><?php endif; ?>
                  <time class="notice-posted-date" datetime="<?= e($notice['created_at']) ?>" data-notice-posted-time data-hard-date="<?= e($created->format('d/m/Y')) ?>" <?= $countdownLayout && !empty($notice['expires_at']) ? 'data-notice-expires-at="' . e($notice['expires_at']) . '"' : '' ?> title="Posted <?= e($created->format('d/m/Y H:i') . $expiryTitle) ?>"><?= e($created->format('d/m/Y')) ?></time>
                </div>
                <span class="notice-letterhead-meta">
                  <span class="notice-labels"><?php if ($notice['pinned']): ?><span class="notice-pin">◆ Pinned</span><?php endif; ?><span class="notice-category"><?= e($notice['category']) ?></span><span class="notice-priority"><?= e($priorityLabels[$notice['priority']] ?? ucfirst($notice['priority'])) ?></span><?php if (!$countdownLayout && $notice['expired']): ?><span class="notice-expired">Expired</span><?php endif; ?><?php if (!$countdownLayout && $requiresReading): ?><span class="notice-new">Needs reading</span><?php endif; ?></span>
                  <?php if (!$observerReadOnly): ?><button class="notice-favourite-button notice-header-favourite" type="button" data-notice-favourite aria-pressed="<?= $isFavourite ? 'true' : 'false' ?>" aria-label="<?= $isFavourite ? 'Remove from favourites' : 'Add to favourites' ?>" title="<?= $isFavourite ? 'Remove from favourites' : 'Add to favourites' ?>"><?= ERCHub\HubIcon::svg($isFavourite ? 'star-fill' : 'star') ?></button><?php endif; ?>
                  <?php if (!$countdownLayout): ?><?php if ($notice['expires_on']): ?><span class="notice-expiry">Until <strong><?= e((new DateTimeImmutable($notice['expires_on']))->format('j M Y')) ?><?= !empty($notice['expires_time']) ? ' at ' . e($notice['expires_time']) : '' ?></strong><span class="notice-expiry-countdown" data-notice-expires-at="<?= e($notice['expires_at']) ?>"><?= $notice['expired'] ? 'Expired' : 'Time left…' ?></span></span><?php else: ?><span class="notice-expiry">No expiry</span><?php endif; ?><?php endif; ?>
                  <?php if ($compactHeaderLayout): ?><span class="notice-header-engagement"><?php include __DIR__ . '/_notice-engagement.php'; ?></span><?php endif; ?>
                  <?php if ($canChange): ?><span class="notice-actions"><button class="text-button" type="button" data-edit-notice="<?= e($notice['id']) ?>">Edit</button><button class="text-button danger-text" type="button" data-archive-notice="<?= e($notice['id']) ?>">Archive</button></span><?php endif; ?>
                </span>
              </header>
              <div class="notice-message-content">
                <div class="notice-copy notice-rich-content"><?= $notice['body_html'] ?></div>
                <?php if ($attachmentCount > 0): ?>
                  <div class="notice-attachments" data-notice-attachments>
                    <button class="notice-attachment-toggle" type="button" data-notice-attachments-toggle aria-expanded="false" aria-controls="notice-attachments-<?= e($notice['id']) ?>"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('paperclip') ?></span><span><?= e($attachmentCount) ?> <?= $attachmentCount === 1 ? 'attachment' : 'attachments' ?></span><span class="notice-attachment-chevron ui-chevron" aria-hidden="true"></span></button>
                    <div class="notice-attachment-panel" id="notice-attachments-<?= e($notice['id']) ?>" data-notice-attachment-panel hidden>
                      <?php foreach ($attachments as $attachment): ?>
                        <?php $attachmentUrl = hub_url($attachment['url']); ?>
                        <?php if ($attachment['kind'] === 'photo'): ?>
                          <a class="notice-attachment-photo" href="<?= e($attachmentUrl) ?>" target="_blank" rel="noopener" title="Open <?= e($attachment['name']) ?>"><img src="<?= e($attachmentUrl) ?>" alt="<?= e($attachment['name']) ?>" loading="lazy"><span><?= e($attachment['name']) ?></span></a>
                        <?php elseif ($attachment['kind'] === 'audio'): ?>
                          <div class="notice-attachment-audio"><span title="<?= e($attachment['name']) ?>">♫ <?= e($attachment['name']) ?></span><audio controls preload="none" src="<?= e($attachmentUrl) ?>" aria-label="Play <?= e($attachment['name']) ?>"></audio></div>
                        <?php elseif ($attachment['kind'] === 'video'): ?>
                          <div class="notice-attachment-video"><span title="<?= e($attachment['name']) ?>">▶ <?= e($attachment['name']) ?></span><video controls playsinline preload="none" src="<?= e($attachmentUrl) ?>" aria-label="Play <?= e($attachment['name']) ?>"></video></div>
                        <?php else: ?>
                          <a class="notice-attachment-file" href="<?= e($attachmentUrl) ?>" download="<?= e($attachment['name']) ?>"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('file-text') ?></span><span title="<?= e($attachment['name']) ?>"><?= e($attachment['name']) ?></span><small><?= e(round($attachment['byte_size'] / 1024)) ?> KB</small></a>
                        <?php endif; ?>
                      <?php endforeach; ?>
                    </div>
                  </div>
                <?php endif; ?>
              </div>
              <?php if (!$compactHeaderLayout): ?><footer class="notice-acknowledgement"><?php include __DIR__ . '/_notice-engagement.php'; ?></footer><?php endif; ?>
            </section>
          </div>
        </article>
      <?php endforeach; ?>
      <div class="empty-state notice-empty" data-notice-filter-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong data-notice-filter-empty-title>No matching notices</strong><p data-notice-filter-empty-copy>Try changing the search or filters.</p></div>
    </div>
  </section>
  <?php if (!$observerReadOnly): ?><div class="notice-intro-actions notice-board-bottom-actions" role="group" aria-label="Create a notice">
    <button class="button ghost" type="button" data-new-sticky-notice>Sticky notice <span>+</span></button>
    <button class="button primary" type="button" data-new-notice>Post a notice <span>+</span></button>
  </div><?php endif; ?>
</div>

<?php if (!$noticePlayground && !empty($user['can_manage_notices'])): ?>
<dialog class="overlay-dialog notice-taxonomy-dialog" data-notice-taxonomy-dialog aria-labelledby="notice-taxonomy-title">
  <form data-notice-taxonomy-form>
    <header class="dialog-head"><div><span class="dialog-kicker">NOTICE BOARD</span><h2 id="notice-taxonomy-title">Categories &amp; priorities</h2><p>Set names and colours for everyone using the board.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body notice-taxonomy-body">
      <section class="notice-taxonomy-section"><header><div><h3>Categories</h3><p>Reorder with the arrows. Removing a category moves its notices to the first remaining category.</p></div><button class="button ghost small" type="button" data-add-notice-category>Add category +</button></header><div class="notice-taxonomy-list" data-notice-category-list></div></section>
      <section class="notice-taxonomy-section"><header><div><h3>Priorities</h3><p>Edit their names and colours. The three underlying levels stay fixed so notice order and alerts remain reliable.</p></div></header><div class="notice-taxonomy-list" data-notice-priority-list></div></section>
    </div>
    <footer class="dialog-foot"><span>Changes also update existing notices.</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save changes</button></footer>
  </form>
</dialog>
<?php endif; ?>

<?php if ($isAdministrator && !$noticePlayground): ?>
<dialog class="overlay-dialog notice-author-link-dialog" data-notice-author-link-dialog aria-labelledby="notice-author-link-title">
  <form data-notice-author-link-form>
    <input type="hidden" name="legacy_author_id">
    <header class="dialog-head"><div><span class="dialog-kicker">IMPORTED AUTHOR</span><h2 id="notice-author-link-title">Link this stand-in</h2><p>Replace the grey workbook author with an existing Hub account.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body notice-author-link-body">
      <div class="notice-author-link-source"><span class="person-avatar">?</span><span><small>Imported as</small><strong data-imported-author-label>Unidentified spreadsheet author</strong></span></div>
      <label class="stacked-field">Hub account<select name="user_id" required><option value="">Choose an account</option><?php foreach ($people as $person): ?><option value="<?= e($person['id']) ?>"><?= e($person['display_name']) ?> · <?= e($person['position']) ?></option><?php endforeach; ?></select></label>
      <aside class="form-information"><span>i</span><p>Linking updates every imported notice carrying this exact stand-in. The original workbook attribution remains stored as history.</p></aside>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Link account</button></footer>
  </form>
</dialog>
<?php endif; ?>

<dialog class="overlay-dialog notice-editor-dialog" data-notice-dialog aria-labelledby="notice-dialog-title" style="--notice-body-font-size:<?= e($noticeBodyFontSize) ?>px;--notice-body-font-weight:<?= $noticePostsBold ? '700' : '400' ?>;">
  <form data-notice-form>
    <input type="hidden" name="notice_id">
    <header class="dialog-head"><div><span class="dialog-kicker" data-notice-kicker>NEW ANNOUNCEMENT</span><h2 id="notice-dialog-title" data-notice-title>Post a workplace notice</h2><p data-notice-dialog-description><?= $noticePlayground ? 'Test who would need to acknowledge it. Nobody will be notified.' : 'Choose who must acknowledge it, or leave the audience empty.' ?></p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body notice-form-body">
      <div class="notice-kind-picker" data-notice-kind-picker role="group" aria-label="Notice type">
        <label><input type="radio" name="kind" value="standard" checked><span><strong>Standard notice</strong><small>In the dated board; optional acknowledgements.</small></span></label>
        <label><input type="radio" name="kind" value="sticky"><span><strong>Sticky notice</strong><small>A coloured strip that stays visible while scrolling.</small></span></label>
      </div>
      <label class="stacked-field" data-standard-only>Title <em>optional</em><input type="text" name="title" maxlength="180" placeholder="Add a headline if useful"></label>
      <div class="form-grid notice-expiry-grid no-margin" data-standard-only>
        <label>Category<select name="category"><?php foreach ($noticeData['categories'] as $category): ?><?php $optionColours = $categoryDefinitions[$category] ?? ['background' => '#EDF2F4', 'text' => '#466174']; ?><option value="<?= e($category) ?>" style="background-color:<?= e($optionColours['background']) ?>;color:<?= e($optionColours['text']) ?>"><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label>Priority<select name="priority"><?php foreach ($noticeData['priorities'] as $priority): ?><?php $optionColours = $priorityDefinitions[$priority] ?? ['background' => '#E9F7F3', 'text' => '#287565']; ?><option value="<?= e($priority) ?>" style="background-color:<?= e($optionColours['background']) ?>;color:<?= e($optionColours['text']) ?>"><?= e($priorityLabels[$priority] ?? ucfirst($priority)) ?></option><?php endforeach; ?></select></label>
        <label>Expiry date <em>optional</em><input type="date" name="expires_on" min="<?= e(date('Y-m-d')) ?>"></label>
        <label>Time <em>optional</em><input type="time" name="expires_time" step="60" disabled><small>UK time · blank keeps the date-only cutoff</small></label>
      </div>
      <section class="notice-audience-picker" data-notice-audience data-standard-only>
        <header><div><h3>Required readers</h3><p>Choose who must acknowledge this notice. An empty selection is allowed.</p></div><strong data-notice-audience-count>Everyone</strong></header>
        <div class="notice-audience-toolbar">
          <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a person" data-notice-audience-search></label>
          <div><button class="text-button" type="button" data-notice-audience-all>Select everyone</button><button class="text-button" type="button" data-notice-audience-clear>Clear</button></div>
        </div>
        <div class="notice-audience-list" data-notice-audience-list aria-label="Choose required readers">
          <?php foreach ($people as $personIndex => $person): ?>
            <label data-audience-person data-search="<?= e(mb_strtolower(implode(' ', [$person['display_name'], $person['username'], $person['position']]))) ?>">
              <span class="person-avatar" style="<?= e(hub_avatar_style($person)) ?>"><?= e($person['initials'] ?: hub_initials($person)) ?></span>
              <span><strong><?= e($person['display_name']) ?></strong><small><?= e($person['position']) ?> · <?= e($person['username']) ?></small></span>
              <input class="notice-audience-check" type="checkbox" name="required_user_ids[]" value="<?= e($person['id']) ?>" aria-label="Require <?= e($person['display_name']) ?> to read this notice">
            </label>
          <?php endforeach; ?>
        </div>
        <p class="notice-audience-empty" data-notice-audience-empty hidden>No people match that search.</p>
      </section>
      <section class="notice-sticky-options" data-sticky-only hidden>
        <div class="notice-sticky-colours">
          <label>Strip colour<input type="color" name="sticky_background" value="#fff4a3" aria-label="Sticky notice strip colour"></label>
          <span class="notice-text-colour-field"><span>Text colour</span><input type="color" name="sticky_text_color" value="#172b3d" aria-label="Sticky notice text colour" data-text-colour></span>
        </div>
        <div class="notice-sticky-editor-preview" data-sticky-preview>Sticky notice preview</div>
        <small>Sticky notices stay above the dated board across months. They have no read receipts or replies.</small>
      </section>
      <div class="notice-rich-field">
        <div class="notice-rich-field-head">
          <strong data-notice-body-label>Announcement</strong>
          <small><span data-notice-body-count>0</span> / 5,000 characters</small>
        </div>
        <div class="notice-rich-editor" data-notice-rich-editor>
          <div class="notice-format-toolbar" role="toolbar" aria-label="Announcement text formatting">
            <label class="notice-format-select" title="Text style">
              <span class="sr-only">Text style</span>
              <select data-notice-block-format aria-label="Text style">
                <option value="p">Paragraph</option>
                <option value="h3">Heading</option>
                <option value="h4">Subheading</option>
                <option value="blockquote">Quote</option>
              </select>
            </label>
            <label class="notice-format-size" title="Text size (12–24 px)"><span>Size</span><input type="number" min="12" max="24" step="1" value="<?= e($noticeBodyFontSize) ?>" data-notice-font-size aria-label="Text size in pixels, 12 to 24"><span>px</span></label>
            <span class="notice-format-divider" aria-hidden="true"></span>
            <button class="notice-format-button format-bold" type="button" data-notice-format="bold" aria-label="Bold" title="Bold (Ctrl+B)"><strong>B</strong></button>
            <button class="notice-format-button format-italic" type="button" data-notice-format="italic" aria-label="Italic" title="Italic (Ctrl+I)"><em>I</em></button>
            <button class="notice-format-button format-underline" type="button" data-notice-format="underline" aria-label="Underline" title="Underline (Ctrl+U)"><u>U</u></button>
            <span class="notice-format-divider" aria-hidden="true"></span>
            <button class="notice-format-button format-list" type="button" data-notice-format="insertUnorderedList" aria-label="Bulleted list" title="Bulleted list"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('list-bullets') ?></span></button>
            <button class="notice-format-button format-list" type="button" data-notice-format="insertOrderedList" aria-label="Numbered list" title="Numbered list"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('list-numbers') ?></span></button>
            <span class="notice-format-divider" aria-hidden="true"></span>
            <button class="notice-format-button format-align" type="button" data-notice-format="justifyLeft" aria-label="Align left" title="Align left"><?= ERCHub\HubIcon::svg('text-align-left') ?></button>
            <button class="notice-format-button format-align centre" type="button" data-notice-format="justifyCenter" aria-label="Align centre" title="Align centre"><?= ERCHub\HubIcon::svg('text-align-center') ?></button>
            <button class="notice-format-button format-align right" type="button" data-notice-format="justifyRight" aria-label="Align right" title="Align right"><?= ERCHub\HubIcon::svg('text-align-right') ?></button>
            <span class="notice-format-divider" aria-hidden="true"></span>
            <button class="notice-format-button format-link" type="button" data-notice-link aria-label="Add or edit link" title="Add or edit link"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('link') ?></span></button>
            <span class="notice-text-colour-control"><input type="color" value="#17324d" data-notice-colour aria-label="Text colour" data-text-colour></span>
            <button class="notice-format-button format-clear" type="button" data-notice-clear-format aria-label="Clear formatting" title="Clear formatting"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('eraser') ?></span></button>
          </div>
          <div class="notice-rich-surface" contenteditable="true" role="textbox" aria-multiline="true" aria-label="Announcement" data-notice-rich-surface data-placeholder="Write the full announcement here" spellcheck="true"></div>
        </div>
        <input type="hidden" name="body">
        <input type="hidden" name="body_html">
      </div>
      <?php if (!$noticePlayground): ?>
      <section class="notice-attachment-editor" data-notice-attachment-editor data-standard-only>
        <div><strong>Attachments <em>optional</em></strong><small id="notice-attachment-hint" data-notice-attachment-hint><?= $noticeAttachmentsEnabled ? 'Select multiple files at once · Up to 5 photos, audio, videos or files · ' . e($noticeAttachmentMaxMb) . ' MB each · 30 MB total · removed after ' . e($noticeAttachmentExpiryHours) . ' hours' : 'New attachments are currently disabled. Existing files can still be removed.' ?></small></div>
        <button class="button ghost small" type="button" data-notice-add-attachments aria-describedby="notice-attachment-hint" <?= $noticeAttachmentsEnabled ? '' : 'hidden' ?>><?= ERCHub\HubIcon::svg('paperclip') ?> Select files</button>
        <input id="notice-attachment-input" name="attachments[]" type="file" multiple accept="image/jpeg,image/png,image/gif,image/webp,audio/mpeg,audio/mp4,audio/ogg,audio/wav,video/mp4,video/webm,video/ogg,.mp3,.m4a,.ogg,.wav,.mp4,.webm,.ogv,.pdf,.txt,.csv,.rtf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.odt,.ods,.odp" data-notice-attachment-input hidden <?= $noticeAttachmentsEnabled ? '' : 'disabled' ?>>
        <div class="notice-attachment-editor-list" data-notice-attachment-editor-list aria-live="polite"></div>
      </section>
      <?php endif; ?>
      <?php if ($noticePlayground || !empty($user['can_manage_notices'])): ?><label class="notice-pin-choice" data-standard-only><input type="checkbox" name="pinned"><span><?= ERCHub\HubIcon::svg('push-pin') ?></span><span><strong>Pin this notice</strong><small>Keep it ahead of newer announcements.</small></span></label><?php endif; ?>
      <aside class="form-information" data-standard-only><span>i</span><p><?= $noticePlayground ? 'This is practice data only. Required readers are sample people; no notifications will be sent.' : 'You can edit the required-reader list later. Newly added people are notified; removed people stop counting as outstanding. ' . (!empty($user['can_manage_notices']) ? 'Your moderation power also lets you manage notices posted by others.' : 'Administrators and people granted moderation power can manage the whole board.') ?></p></aside>
    </div>
    <footer class="dialog-foot"><span data-notice-audience-footer aria-live="polite"></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-notice-submit>Publish notice</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog notice-replies-dialog" data-notice-replies-dialog data-notice-replies-readonly="<?= $observerReadOnly ? '1' : '0' ?>" aria-labelledby="notice-replies-title">
  <div class="notice-replies-shell">
    <header class="dialog-head"><div><span class="dialog-kicker">NOTICE DISCUSSION</span><h2 id="notice-replies-title">Replies</h2><p data-notice-replies-subtitle>Loading the discussion…</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body notice-replies-body" data-notice-replies-body><div class="notice-replies-loading"><span></span><strong>Loading replies</strong></div></div>
    <section class="notice-reply-composer" data-notice-reply-composer hidden>
      <form data-notice-reply-form>
        <label for="notice-reply-message"><span data-notice-reply-label>Reply to this notice</span><textarea id="notice-reply-message" name="reply" maxlength="2000" required placeholder="Write a clear reply…"></textarea></label>
        <div><small><span data-notice-reply-characters>0</span> / 2,000</small><span class="notice-reply-actions"><button class="button ghost" type="button" data-notice-reply-cancel-edit hidden>Cancel</button><button class="button primary" type="submit">Post reply</button></span></div>
      </form>
    </section>
    <aside class="notice-reply-restricted" data-notice-reply-restricted hidden><span aria-hidden="true">i</span><p>Only the author and people selected as required readers can reply to this notice.</p></aside>
    <footer class="dialog-foot"><span></span><span></span><button class="button primary" type="button" data-dialog-close>Done</button></footer>
  </div>
</dialog>

<dialog class="overlay-dialog notice-readers-dialog" data-notice-readers-dialog aria-labelledby="notice-readers-title">
  <div class="notice-readers-shell">
    <header class="dialog-head"><div><span class="dialog-kicker">NOTICE READERSHIP</span><h2 id="notice-readers-title">Acknowledgements</h2><p data-notice-readers-subtitle>Loading the latest read confirmations…</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body notice-readers-body" data-notice-readers-body><div class="notice-readers-loading"><span></span><strong>Loading acknowledgements</strong></div></div>
    <footer class="dialog-foot"><span></span><span></span><button class="button primary" type="button" data-dialog-close>Done</button></footer>
  </div>
</dialog>
