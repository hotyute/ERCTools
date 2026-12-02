<?php
$leaveRotaPreview = is_array($request['rota_preview'] ?? null) ? $request['rota_preview'] : ['days' => []];
$leaveRotaDays = is_array($leaveRotaPreview['days'] ?? null) ? $leaveRotaPreview['days'] : [];
$leaveRotaAdmin = ($leaveRotaPreviewVariant ?? '') === 'admin';
$leaveRotaShowBlock = !$leaveRotaAdmin || count($request['periods'] ?? []) > 1;
?>
<?php if ($leaveRotaDays !== []): ?>
<?php if ($leaveRotaAdmin): ?>
<details class="leave-rota-preview admin-preview" <?= ($leaveRotaPreviewOpen ?? true) ? 'open' : '' ?>>
  <summary class="leave-rota-preview-head">
    <strong><i class="ui-chevron" aria-hidden="true"></i>Rota snapshot</strong><span>Shift &amp; team coverage</span>
  </summary>
<?php else: ?>
<div class="leave-rota-preview">
  <div class="leave-rota-preview-head"><strong>Rota snapshot</strong><span>Current shift · whole-team D/N coverage</span></div>
<?php endif; ?>
  <div class="leave-rota-preview-track" tabindex="0" role="region" aria-label="Current rota across the requested leave periods">
    <?php foreach ($leaveRotaDays as $leaveRotaIndex => $leaveRotaDay): ?>
      <?php
      $leaveRotaShift = is_array($leaveRotaDay['shift'] ?? null) ? $leaveRotaDay['shift'] : null;
      $leaveRotaContextOnly = empty($leaveRotaDay['is_requested_leave_day']);
      $leaveRotaTitle = sprintf(
          '%s · %s · %d day / %d night on duty%s',
          (new DateTimeImmutable((string) $leaveRotaDay['date']))->format('D j M Y'),
          $leaveRotaShift ? $leaveRotaShift['code'] . ' — ' . $leaveRotaShift['name'] : 'No rota shift',
          (int) $leaveRotaDay['days_on_duty'],
          (int) $leaveRotaDay['nights_on_duty'],
          $leaveRotaContextOnly ? ' · contextual date (does not use leave)' : ''
      );
      ?>
      <span class="leave-rota-preview-day<?= !empty($leaveRotaDay['starts_block']) && $leaveRotaIndex > 0 ? ' starts-block' : '' ?><?= $leaveRotaContextOnly ? ' context-only' : '' ?>" title="<?= e($leaveRotaTitle) ?>">
        <span class="leave-rota-preview-date"><b><?= e($leaveRotaDay['weekday']) ?></b><strong><?= e($leaveRotaDay['day_number']) ?></strong><small><?= e($leaveRotaDay['month']) ?></small><?php if ($leaveRotaShowBlock): ?><i>B<?= e($leaveRotaDay['block_number']) ?></i><?php endif; ?></span>
        <span class="leave-rota-preview-shift" style="--leave-preview-bg:<?= e($leaveRotaShift['color'] ?? '#EEF2F4') ?>;--leave-preview-fg:<?= e($leaveRotaShift['text_color'] ?? '#657382') ?>">
          <b><?= e($leaveRotaShift['code'] ?? '—') ?></b><small><?= e($leaveRotaShift['name'] ?? 'No shift') ?></small>
          <?php if (!empty($leaveRotaShift['has_note'])): ?><i class="leave-rota-preview-note" aria-label="Shift has a note"></i><?php endif; ?>
        </span>
        <span class="leave-rota-preview-coverage"><b><i>D</i><?= e($leaveRotaDay['days_on_duty']) ?></b><b><i>N</i><?= e($leaveRotaDay['nights_on_duty']) ?></b></span>
        <?php if (!empty($leaveRotaDay['bank_holiday_title'])): ?><span class="leave-rota-preview-flag bank-holiday" title="<?= e($leaveRotaDay['bank_holiday_title']) ?>">BH</span><?php elseif ($leaveRotaContextOnly): ?><span class="leave-rota-preview-flag">Not charged</span><?php endif; ?>
      </span>
    <?php endforeach; ?>
  </div>
  <?php if ((int) ($leaveRotaPreview['truncated_days'] ?? 0) > 0): ?><small class="leave-rota-preview-more">+<?= e($leaveRotaPreview['truncated_days']) ?> later calendar date<?= (int) $leaveRotaPreview['truncated_days'] === 1 ? '' : 's' ?> not shown in this compact preview</small><?php endif; ?>
<?php if ($leaveRotaAdmin): ?></details><?php else: ?></div><?php endif; ?>
<?php endif; ?>
<?php unset($leaveRotaPreview, $leaveRotaDays, $leaveRotaAdmin, $leaveRotaShowBlock, $leaveRotaPreviewVariant, $leaveRotaPreviewOpen, $leaveRotaIndex, $leaveRotaDay, $leaveRotaShift, $leaveRotaContextOnly, $leaveRotaTitle); ?>
