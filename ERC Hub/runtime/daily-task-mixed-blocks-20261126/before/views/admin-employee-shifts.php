<?php require_once dirname(__DIR__) . '/src/HubIcon.php'; ?>
<?php if(!empty($user['can_manage_employee_shifts'])):?>
<section class="admin-tab-panel employee-shifts" data-admin-panel="shifts" data-employee-shifts <?= $activeTab!=='shifts'?'hidden':'' ?>>
  <div class="admin-section-head"><div><span class="eyebrow">EMPLOYEE SHIFTS</span><h3>Shifts</h3><p>Assign each person’s normal shift. Leave uses their shift’s weekend rules.</p></div></div>
  <div class="employee-shift-key"><span><b>Office · 9h</b> Monday–Friday</span><span><b>Shift Work · 12h</b> Working Days on the Rota</span><small>Only working days use leave.</small></div>
  <form class="panel employee-shift-defaults" aria-labelledby="employee-shift-defaults-title" data-employee-shift-defaults>
    <div class="employee-shift-defaults-head">
      <h4 id="employee-shift-defaults-title">Default Working Hours</h4>
      <button class="button primary small" type="submit" disabled>Save Defaults</button>
    </div>
    <div class="employee-shift-defaults-grid">
      <?php foreach (['day' => 'Day', 'night' => 'Night', 'office_weekday' => 'Office Weekday'] as $preset => $label):
          $hours = $adminData['employee_shifts']['working_hours_defaults'][$preset] ?? []; ?>
        <div role="group" aria-labelledby="employee-shift-default-<?= e($preset) ?>">
          <strong id="employee-shift-default-<?= e($preset) ?>"><?= e($label) ?></strong>
          <div class="employee-shift-default-times">
            <input type="time" name="<?= e($preset) ?>_start" aria-label="<?= e($label) ?> Start Time" value="<?= e($hours['start'] ?? '') ?>" required>
            <span aria-hidden="true">–</span>
            <input type="time" name="<?= e($preset) ?>_end" aria-label="<?= e($label) ?> End Time" value="<?= e($hours['end'] ?? '') ?>" required>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <p class="employee-shift-defaults-status" data-employee-shift-defaults-status role="status"></p>
  </form>
  <form class="panel employee-shift-defaults" aria-labelledby="employee-shift-block-title" data-employee-shift-blocks>
    <div class="employee-shift-defaults-head">
      <div><h4 id="employee-shift-block-title">Shift Blocks</h4><small>Usual block lengths for new recurring Daily Tasks schedules.</small></div>
      <button class="button primary small" type="submit" disabled>Save Block Lengths</button>
    </div>
    <div class="employee-shift-defaults-grid employee-shift-block-grid">
      <?php foreach (['day' => 'Shift Work - Day', 'night' => 'Shift Work - Night', 'office' => 'Office - Day'] as $kind => $label): ?>
        <label>
          <strong><?= e($label) ?></strong>
          <input type="number" name="<?= e($kind) ?>" min="1" max="<?= ERCHub\PortalSettingsRepository::MAX_SHIFT_BLOCK_LENGTH ?>" step="1"
                 value="<?= e($adminData['employee_shifts']['shift_block_lengths'][$kind]) ?>" required aria-label="<?= e($label) ?> Shifts per Block">
          <span>shifts</span>
        </label>
      <?php endforeach; ?>
    </div>
    <p class="employee-shift-defaults-status" data-employee-shift-block-status role="status"></p>
  </form>
  <section class="panel"><div class="admin-table-toolbar"><label class="search-field"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" data-employee-shift-search placeholder="Search People" aria-label="Search Employee Shifts"></label><label><span class="sr-only">Account Status</span><select data-employee-shift-scope><option value="active">Active Accounts</option><option value="all">All Accounts</option><option value="unassigned">Not Assigned</option></select></label><button class="button ghost small" type="button" data-employee-shift-refresh>↻ Refresh</button></div>
    <p class="employee-shift-status" data-employee-shift-status role="status"></p>
    <div class="responsive-table-wrap"><table class="data-table employee-shift-table"><thead><tr><th>Person</th><th>Shift</th><th>Leave Rule</th><th></th></tr></thead><tbody data-employee-shift-people></tbody></table></div>
  </section>
  <dialog class="overlay-dialog employee-shift-dialog" data-employee-shift-dialog><header class="dialog-head"><div><span class="dialog-kicker">Employee Shifts</span><h2 data-employee-shift-title></h2></div><button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button></header><div class="dialog-body" data-employee-shift-body></div><footer class="dialog-footer"><button type="button" class="button ghost" data-dialog-close>Close</button></footer></dialog>
</section>
<?php endif;?>
