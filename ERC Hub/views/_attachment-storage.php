<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$attachmentStorageSummary = is_array($attachmentStorage['summary'] ?? null) ? $attachmentStorage['summary'] : [];
$attachmentStorageCount = max(0, (int) ($attachmentStorageSummary['attachment_count'] ?? $attachmentStorageSummary['image_count'] ?? 0));
$attachmentStorageBytes = max(0, (int) ($attachmentStorageSummary['byte_size'] ?? 0));
$attachmentStorageSize = $attachmentStorageBytes >= 1048576
    ? number_format($attachmentStorageBytes / 1048576, 1) . ' MB'
    : ($attachmentStorageBytes >= 1024 ? number_format($attachmentStorageBytes / 1024, 1) . ' KB' : $attachmentStorageBytes . ' B');
?>
<aside class="site-attachment-storage" data-attachment-storage="<?= e($attachmentStorage['module']) ?>" data-attachment-count="<?= e($attachmentStorageCount) ?>" aria-live="polite">
  <span aria-hidden="true"><?= ERCHub\HubIcon::svg('paperclip') ?></span>
  <div><small><?= e($attachmentStorage['label']) ?></small><strong data-attachment-storage-count><?= e($attachmentStorageCount) ?> attachment<?= $attachmentStorageCount === 1 ? '' : 's' ?></strong><em data-attachment-storage-size><?= e($attachmentStorageSize) ?> currently stored</em></div>
</aside>
