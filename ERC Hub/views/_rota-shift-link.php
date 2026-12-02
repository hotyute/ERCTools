<?php
[$linkTitle, $linkDateLabel] = $linkKind === 'do' ? ['Shift this DO is for', 'Shift date'] : ['Linked shift', 'Swap date'];
$linkId = 'rota-' . $linkKind;
?>
<section class="rota-shift-link" id="<?= e($linkId) ?>-link" data-rota-shift-link="<?= e($linkKind) ?>" aria-labelledby="<?= e($linkId) ?>-link-title" hidden>
  <div class="rota-shift-link-summary">
    <span id="<?= e($linkId) ?>-link-title" class="sr-only"><?= e($linkTitle) ?></span>
    <?= ERCHub\HubIcon::svg('link', 'rota-shift-link-icon') ?>
    <a class="rota-shift-link-partner" data-linked-shift hidden></a>
    <?php if ($canWriteRota): ?>
    <span class="rota-shift-link-preview" data-shift-link-preview hidden></span>
    <button class="text-button rota-shift-link-toggle" type="button" data-toggle-shift-link aria-expanded="false" aria-controls="<?= e($linkId) ?>-editor"><span data-shift-link-toggle-label>Link shift</span><span class="ui-chevron" aria-hidden="true"></span></button>
    <button class="text-button rota-shift-link-unlink" type="button" data-unlink-shift hidden>Unlink</button>
    <?php endif; ?>
  </div>
  <?php if ($canWriteRota): ?>
  <div class="rota-shift-link-editor" data-shift-link-editor id="<?= e($linkId) ?>-editor" hidden>
    <div class="rota-shift-link-fields">
      <label><span><?= e($linkDateLabel) ?></span><input type="date" name="<?= e($linkKind) ?>_date"></label>
      <label><span>Shift to link</span><select name="<?= e($linkKind) ?>_target" aria-describedby="<?= e($linkId) ?>-status"></select></label>
    </div>
    <small class="sr-only" id="<?= e($linkId) ?>-status" role="status"></small>
  </div>
  <?php endif; ?>
</section>
