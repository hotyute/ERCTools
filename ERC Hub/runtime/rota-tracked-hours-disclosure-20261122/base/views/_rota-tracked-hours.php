<?php
// One disclosure/amount editor, driven by the ledger's shared definitions.
$hoursPrefix = $hoursMode['prefix'];
$extraHours = $hoursMode['increase'] !== null;
$hoursChoice = $extraHours && $hoursMode['deduct'] !== null;
$hoursDirection = $hoursChoice ? 'choice' : ($extraHours ? 'add' : 'remove');
$hoursTitle = $hoursMode['title'];
?>
<details class="rota-do-hours" data-rota-hours-panel="<?= e($hoursPrefix) ?>" data-rota-hours-label="<?= e($hoursMode['label']) ?>" data-rota-hours-flag="<?= e($hoursMode['flag'] ?? '') ?>" data-rota-hours-codes="<?= e(implode(',', $hoursMode['codes'] ?? [])) ?>" data-rota-hours-direction="<?= e($hoursDirection) ?>" data-rota-hours-api="<?= e($hoursMode['api']) ?>" data-<?= e($hoursPrefix) ?>-hours-panel hidden aria-labelledby="rota-<?= e($hoursPrefix) ?>-hours-title">
  <summary class="rota-hours-heading rota-<?= e($hoursPrefix) ?>-hours-heading"><strong id="rota-<?= e($hoursPrefix) ?>-hours-title"><?= e($hoursTitle) ?></strong><span class="badge" data-<?= e($hoursPrefix) ?>-hours-status hidden></span><span class="disclosure-chevron" aria-hidden="true"><span class="ui-chevron"></span></span></summary>
  <div id="rota-<?= e($hoursPrefix) ?>-hours-body" data-<?= e($hoursPrefix) ?>-hours-body><div class="rota-do-hours-content">
    <p data-<?= e($hoursPrefix) ?>-hours-help aria-live="polite">Loading tracked hours…</p>
    <div class="rota-do-hours-fields" data-<?= e($hoursPrefix) ?>-hours-fields hidden>
      <?php if ($hoursChoice): ?><label class="rota-hours-direction"><span>Action</span><select data-<?= e($hoursPrefix) ?>-hours-direction aria-label="<?= e($hoursMode['label']) ?> hours action"><option value="add">Increase hours (+)</option><option value="remove">Deduct hours (−)</option></select></label><?php endif; ?>
      <label><span data-<?= e($hoursPrefix) ?>-hours-source-label><?= $extraHours ? 'Hours owed by' : 'Deduct from' ?></span><select data-<?= e($hoursPrefix) ?>-hours-source aria-label="<?= e($hoursMode['label']) ?> hours balance"></select></label>
      <label><span>Hours</span><input data-<?= e($hoursPrefix) ?>-hours-hours type="text" inputmode="numeric" maxlength="2" value="0" autocomplete="off" aria-label="<?= e($hoursMode['label']) ?> hours"></label>
      <label><span>Minutes</span><input data-<?= e($hoursPrefix) ?>-hours-minutes type="text" inputmode="numeric" maxlength="2" value="0" autocomplete="off" aria-label="<?= e($hoursMode['label']) ?> minutes"></label>
    </div>
    <small data-<?= e($hoursPrefix) ?>-hours-available></small>
    <div class="rota-do-hours-actions"><button class="button primary" type="button" data-save-<?= e($hoursPrefix) ?>-hours disabled><?= $hoursChoice ? 'Increase hours' : ($extraHours ? 'Add hours' : 'Deduct hours') ?></button><button class="text-button danger-text" type="button" data-remove-<?= e($hoursPrefix) ?>-hours hidden><?= $hoursChoice ? 'Remove tracked hours' : ($extraHours ? 'Remove credit' : 'Remove deduction') ?></button><button class="text-button" type="button" data-retry-<?= e($hoursPrefix) ?>-hours hidden>Reload <?= $extraHours ? 'hours' : 'balances' ?></button></div>
  </div></div>
</details>
