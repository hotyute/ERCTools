<?php if ($notice['is_required'] || $audienceCount > 0): ?>
<span class="notice-reading-control" role="group" aria-label="Read confirmation and readership">
  <?php if ($notice['is_required'] && $canConfirmNoticeRead): ?>
    <label class="notice-read-confirmation" title="<?= $notice['is_read'] ? 'Click to mark this notice as unread' : 'Confirm that you have read this notice' ?>">
      <input type="checkbox" data-notice-read="<?= e($notice['id']) ?>" aria-label="<?= $notice['is_read'] ? 'Mark this notice as unread' : 'Mark this notice as read' ?>" <?= $combinedNoticeLayout ? 'aria-describedby="notice-reader-count-' . e($notice['id']) . '"' : '' ?> <?= $notice['is_read'] ? 'checked' : '' ?>>
      <span class="notice-read-box" aria-hidden="true">✓</span>
      <?php if (!$compactHeaderLayout): ?><strong data-notice-read-label><?= $notice['is_read'] ? 'Read confirmed' : 'Mark as read' ?></strong><?php endif; ?>
    </label>
  <?php endif; ?>
  <button class="notice-reader-summary" type="button" data-notice-readers="<?= e($notice['id']) ?>" data-read-count="<?= e($readCount) ?>" data-audience-count="<?= e($audienceCount) ?>" data-owner-view="<?= $canChange ? '1' : '0' ?>" aria-label="<?= e($canViewReadership ? 'View required readers: ' . $readerCountLabel : $readerCountLabel . '. Mark as read to view required readers') ?>" aria-haspopup="dialog" title="<?= $canViewReadership ? 'View required readers' : 'Mark as read to view required readers' ?>" <?= $combinedNoticeLayout && !$canViewReadership && $audienceCount > 0 ? 'disabled' : '' ?> <?= $combinedNoticeLayout ? ($audienceCount === 0 ? 'hidden' : '') : (!$canViewReadership ? 'hidden' : '') ?>>
    <span class="notice-reader-symbol" aria-hidden="true"><i></i><i></i></span>
    <strong id="notice-reader-count-<?= e($notice['id']) ?>" data-notice-reader-count><?= e($readerDisplayLabel) ?></strong>
    <span class="ui-chevron right" aria-hidden="true"></span>
  </button>
</span>
<?php endif; ?>
<button class="notice-reply-summary" type="button" data-notice-replies="<?= e($notice['id']) ?>" data-reply-count="<?= e($replyCount) ?>"<?= $unreadReplyMarker ?> data-can-reply="<?= !$observerReadOnly && !empty($notice['can_reply']) ? '1' : '0' ?>" aria-label="<?= !$observerReadOnly && !empty($notice['can_reply']) ? 'Open discussion and reply' : 'View discussion' ?>: <?= e($replyCountLabel) ?>" aria-haspopup="dialog">
  <span class="notice-reply-symbol" aria-hidden="true">↳</span>
  <strong><span data-notice-reply-count><?= e($replyCount) ?></span> <?= $replyCount === 1 ? 'reply' : 'replies' ?></strong>
  <span class="ui-chevron right" aria-hidden="true"></span>
</button>
