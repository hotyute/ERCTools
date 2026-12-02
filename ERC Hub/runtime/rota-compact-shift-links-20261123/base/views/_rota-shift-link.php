<?php
[$linkTitle, $linkDateLabel] = $linkKind === 'do' ? ['Shift this DO is for', 'Shift date'] : ['Linked shift', 'Swap date'];
$linkId = 'rota-' . $linkKind;
?>
<section class="rota-shift-link" id="<?= e($linkId) ?>-link" data-rota-shift-link="<?= e($linkKind) ?>" aria-labelledby="<?= e($linkId) ?>-link-title" hidden>
  <div class="rota-shift-link-heading">
    <strong id="<?= e($linkId) ?>-link-title"><?= e($linkTitle) ?></strong>
    <?php if ($canWriteRota): ?><button class="text-button" type="button" data-unlink-shift hidden>Unlink</button><?php endif; ?>
  </div>
  <a class="rota-shift-link-partner" data-linked-shift hidden></a>
  <?php if ($canWriteRota): ?>
  <div class="rota-shift-link-fields">
    <label><span><?= e($linkDateLabel) ?></span><input type="date" name="<?= e($linkKind) ?>_date"></label>
    <label><span>Shift to link</span><select name="<?= e($linkKind) ?>_target" aria-describedby="<?= e($linkId) ?>-status"></select></label>
  </div>
  <small id="<?= e($linkId) ?>-status" role="status"></small>
  <?php endif; ?>
</section>
