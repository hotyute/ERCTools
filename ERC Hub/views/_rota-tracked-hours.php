<template data-rota-hours-template>
  <div class="rota-hours-line" data-rota-hours-line role="group">
    <label class="rota-hours-picker"><span class="sr-only">Hours type</span>
      <select data-rota-hours-mode>
        <?php foreach ($hoursModes as $kind => $mode): ?>
        <option value="<?= e($kind) ?>" data-flag="<?= e($mode['flag'] ?? '') ?>" data-codes="<?= e(implode(',', $mode['codes'] ?? [])) ?>"
          data-direction="<?= $mode['increase'] === null ? 'remove' : ($mode['deduct'] === null ? 'add' : 'choice') ?>"><?= e($kind === 'rota_cs' ? 'Pattern change' : $mode['label']) ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <label class="rota-hours-balance"><span class="sr-only" data-rota-hours-source-label>Hours owed by</span><select data-rota-hours-source></select></label>
    <div class="rota-hours-amount">
      <fieldset class="rota-hours-sign" data-rota-hours-direction>
        <legend class="sr-only">Hours action</legend>
        <label title="Increase hours"><input type="radio" value="add" aria-label="Increase hours" checked><span aria-hidden="true">+</span></label>
        <label title="Deduct hours"><input type="radio" value="remove" aria-label="Deduct hours"><span aria-hidden="true">−</span></label>
      </fieldset>
      <span class="rota-hours-fixed-sign" data-rota-hours-fixed-sign aria-hidden="true" hidden></span>
      <label class="rota-hours-unit"><span class="sr-only">Hours</span><input data-rota-hours-hours type="text" inputmode="numeric" maxlength="2" value="0" autocomplete="off"><span class="rota-hours-suffix" aria-hidden="true">h</span></label>
      <label class="rota-hours-unit"><span class="sr-only">Minutes</span><input data-rota-hours-minutes type="text" inputmode="numeric" maxlength="2" value="0" autocomplete="off"><span class="rota-hours-suffix" aria-hidden="true">m</span></label>
      <button class="button rota-hours-remove" type="button" data-rota-hours-remove aria-label="Remove line" title="Remove line"><span aria-hidden="true">×</span></button>
    </div>
    <span class="badge rota-hours-line-status" data-rota-hours-line-status hidden></span>
  </div>
</template>
