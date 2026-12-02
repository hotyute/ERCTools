<?php
$hoursReviewBadgeCount = ($user['position'] ?? '') === 'Administrator' ? max(0, (int) ($hoursReviewCount ?? 0)) : 0;
$hoursReviewBadgeLabel = $hoursReviewBadgeCount . ' ' . ($hoursReviewBadgeCount === 1 ? 'entry' : 'entries') . ' awaiting approval';
?>
<b class="hours-review-badge" data-hours-review-count aria-label="<?= e($hoursReviewBadgeLabel) ?>" title="<?= e($hoursReviewBadgeLabel) ?>" <?= $hoursReviewBadgeCount === 0 ? 'hidden' : '' ?>><?= e($hoursReviewBadgeCount) ?></b>
