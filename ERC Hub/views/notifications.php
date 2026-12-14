<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$messagesInbox = ($notificationInbox ?? '') === 'messages';
$notificationHistoryUrl = $messagesInbox ? '/notifications?inbox=messages' : '/notifications';
?>
<div class="page-content narrow-content notifications-page">
  <section class="page-intro">
    <?php if ($messagesInbox): ?>
      <a class="button ghost" href="<?= e(hub_url('/messages')) ?>">Open Messages</a>
    <?php else: ?>
      <div>
        <span class="status-pill"><i></i>Activity inbox</span>
        <h2 data-site-edit-key="notifications.heading">Notifications</h2>
        <p data-site-edit-key="notifications.introduction">Reminders and workplace activity from across the hub.</p>
      </div>
    <?php endif; ?>
    <div class="page-intro-actions">
      <button class="button ghost" type="button" data-page-mark-all-read <?= array_filter($notifications, static fn (array $item): bool => !$item['is_read']) ? '' : 'hidden' ?>>Mark all read</button>
      <button class="button danger" type="button" data-page-delete-all-notifications <?= $notifications === [] ? 'hidden' : '' ?>>Delete all</button>
    </div>
  </section>
  <section class="panel notification-page-list">
    <div class="notification-selection-toolbar" data-notification-selection-toolbar <?= $notifications === [] ? 'hidden' : '' ?>>
      <label class="notification-selection-control"><input type="checkbox" data-notification-select-all aria-label="Select all shown notifications"><span>Select all</span></label>
      <span class="notification-selection-count" data-notification-selection-count aria-live="polite">0 selected</span>
      <button class="text-button" type="button" data-notification-selection-clear aria-label="Clear selection" title="Clear selection" hidden>Clear</button>
      <div class="notification-selection-actions" data-notification-selection-actions hidden>
        <button class="button ghost small" type="button" data-notification-selected-read>Mark read</button>
        <button class="button danger small" type="button" data-notification-selected-delete>Delete selected</button>
      </div>
    </div>
    <div data-notification-page-list="<?= $messagesInbox ? 'messages' : 'activity' ?>">
    <?php if ($notifications === []): ?><div class="empty-state test-empty"><span><?= ERCHub\HubIcon::svg('check-circle') ?></span><strong>You’re all caught up</strong><p><?= $messagesInbox ? 'New message notifications will appear here.' : 'New activity will appear here.' ?></p></div><?php endif; ?>
    <?php foreach ($notifications as $notification): ?>
      <article class="notification-page-item <?= !$notification['is_read'] ? 'unread' : '' ?>" data-page-notification-row>
        <label class="notification-selection-control notification-row-select"><input type="checkbox" value="<?= e($notification['id']) ?>" data-notification-select="<?= e($notification['id']) ?>" aria-label="Select notification: <?= e($notification['title']) ?>"></label>
        <a href="<?= e(hub_url($notification['link_url'] ?: $notificationHistoryUrl)) ?>" data-page-notification-id="<?= e($notification['id']) ?>">
          <i><?= ERCHub\HubIcon::svg($notification['icon'] ?? 'bell') ?></i>
          <span><strong><?= e($notification['title']) ?></strong><p><?= e($notification['message']) ?></p><small><time datetime="<?= e($notification['created_at']) ?>" data-relative-time><?= e($notification['created_at']) ?></time></small></span>
          <?php if (!$notification['is_read']): ?><b aria-label="Unread"></b><?php endif; ?>
          <em><?= ERCHub\HubIcon::svg('arrow-right') ?></em>
        </a>
        <button type="button" data-delete-notification="<?= e($notification['id']) ?>" aria-label="Delete notification: <?= e($notification['title']) ?>" title="Delete notification"><?= ERCHub\HubIcon::svg('x') ?></button>
      </article>
    <?php endforeach; ?>
    </div>
  </section>
</div>
