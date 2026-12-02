<?php
// $textFormatControl: names/defaults supplied by the caller; no module-specific JS.
$formatNames = $textFormatControl['names'];
$formatDefault = $textFormatControl['defaults'] ?? [];
$formatColourLabel = $textFormatControl['colour_label'] ?? 'Category Colour';
?>
<fieldset class="text-format-panel" data-text-format-controls>
  <legend><?= e($textFormatControl['label']) ?></legend>
  <div class="text-format-controls">
    <div class="format-colour"><span>Text Colour</span><span><input name="<?= e($formatNames['colour']) ?>" type="color" value="<?= e($formatDefault['text_color'] ?: '#174F49') ?>" aria-label="<?= e($textFormatControl['label']) ?> Colour" data-text-colour><output data-text-format-colour><?= e($formatColourLabel) ?></output></span></div>
    <?php if ($textFormatControl['show_size'] ?? true): ?>
    <label><span>Size</span><span class="pixel-input"><input name="<?= e($formatNames['size']) ?>" type="number" min="8" max="32" step="1" placeholder="Default" aria-label="<?= e($textFormatControl['label']) ?> Size"><b>px</b></span></label>
    <?php endif; ?>
    <div class="format-toggle-group" role="group" aria-label="<?= e($textFormatControl['label']) ?> Style">
      <?php foreach (['bold'=>['Bold','<b>B</b>'],'italic'=>['Italic','<i>I</i>'],'underline'=>['Underline','<u>U</u>']] as $formatKey=>[$formatLabel,$formatSymbol]): ?>
      <label title="<?= e($formatLabel) ?>"><input name="<?= e($formatNames[$formatKey]) ?>" type="checkbox" aria-label="<?= e($textFormatControl['label'].' '.$formatLabel) ?>" <?= !empty($formatDefault['is_'.$formatKey]) ? 'checked' : '' ?>><span aria-hidden="true"><?= $formatSymbol ?></span></label>
      <?php endforeach; ?>
    </div>
    <label><span>Alignment</span><select name="<?= e($formatNames['align']) ?>" aria-label="<?= e($textFormatControl['label']) ?> Alignment"><option value="left">Left</option><option value="center">Centre</option><option value="right">Right</option></select></label>
  </div>
  <div class="text-format-actions"><label><input type="checkbox" data-format-inherit-colour checked> <?= e($textFormatControl['inherit_label'] ?? 'Use Category Colour') ?></label><button class="text-button" type="button" data-text-format-reset>Reset Formatting</button></div>
  <?php if ($textFormatControl['show_preview'] ?? true): ?>
  <div class="text-format-preview" data-text-format-preview aria-label="<?= e($textFormatControl['label']) ?> Preview"></div>
  <?php endif; ?>
</fieldset>
