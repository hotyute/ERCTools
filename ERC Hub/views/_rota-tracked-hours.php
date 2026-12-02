<?php
// Amount editor for one tracked-hours type.
$hoursPrefix = $hoursMode['prefix'];
$extraHours = $hoursMode['increase'] !== null;
$hoursChoice = $extraHours && $hoursMode['deduct'] !== null;
$hoursDirection = $hoursChoice ? 'choice' : ($extraHours ? 'add' : 'remove');
?>
<section data-rota-hours-panel="<?= e($hoursPrefix) ?>" data-rota-hours-label="<?= e($hoursMode['label']) ?>" data-rota-hours-flag="<?= e($hoursMode['flag'] ?? '') ?>" data-rota-hours-codes="<?= e(implode(',', $hoursMode['codes'] ?? [])) ?>" data-rota-hours-direction="<?= e($hoursDirection) ?>" data-rota-hours-api="<?= e($hoursMode['api']) ?>" data-<?= e($hoursPrefix) ?>-hours-panel aria-label="<?= e($hoursMode['title']) ?>" hidden>
  <div class="rota-do-hours-fields" data-<?= e($hoursPrefix) ?>-hours-fields hidden>
    <label class="rota-hours-balance"><span data-<?= e($hoursPrefix) ?>-hours-source-label><?= $extraHours ? 'Hours owed by' : 'Deduct from' ?></span><select data-<?= e($hoursPrefix) ?>-hours-source aria-label="<?= e($hoursMode['label']) ?> hours balance"></select></label>
    <div class="rota-hours-amount">
      <?php if ($hoursChoice): ?>
      <fieldset class="rota-hours-sign" data-<?= e($hoursPrefix) ?>-hours-direction>
        <legend class="sr-only"><?= e($hoursMode['label']) ?> hours action</legend>
        <label title="Increase hours"><input type="radio" name="rota_<?= e($hoursPrefix) ?>_hours_direction" value="add" aria-label="Increase hours" checked><span aria-hidden="true">+</span></label>
        <label title="Deduct hours"><input type="radio" name="rota_<?= e($hoursPrefix) ?>_hours_direction" value="remove" aria-label="Deduct hours"><span aria-hidden="true">−</span></label>
      </fieldset>
      <?php endif; ?>
      <label><span>Hours</span><input data-<?= e($hoursPrefix) ?>-hours-hours type="text" inputmode="numeric" maxlength="2" value="0" autocomplete="off" aria-label="<?= e($hoursMode['label']) ?> hours"></label>
      <label><span>Minutes</span><input data-<?= e($hoursPrefix) ?>-hours-minutes type="text" inputmode="numeric" maxlength="2" value="0" autocomplete="off" aria-label="<?= e($hoursMode['label']) ?> minutes"></label>
    </div>
  </div>
  <div class="rota-hours-footer">
    <div class="rota-hours-feedback">
      <small data-<?= e($hoursPrefix) ?>-hours-available></small>
      <p data-<?= e($hoursPrefix) ?>-hours-help aria-live="polite">Loading tracked hours…</p>
    </div>
    <div class="rota-do-hours-actions"><button class="button primary" type="button" data-save-<?= e($hoursPrefix) ?>-hours disabled><?= $hoursChoice ? 'Increase hours' : ($extraHours ? 'Add hours' : 'Deduct hours') ?></button><button class="text-button danger-text" type="button" data-remove-<?= e($hoursPrefix) ?>-hours hidden><?= $hoursChoice ? 'Remove tracked hours' : ($extraHours ? 'Remove credit' : 'Remove deduction') ?></button><button class="text-button" type="button" data-retry-<?= e($hoursPrefix) ?>-hours hidden>Reload <?= $extraHours ? 'hours' : 'balances' ?></button></div>
  </div>
</section>
