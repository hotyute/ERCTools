<?php
$rotaStatsMetrics = [
    'day' => ['label' => 'Day Shifts', 'icon' => 'D'],
    'night' => ['label' => 'Night Shifts', 'icon' => 'N'],
    'leave' => ['label' => 'Rota Leave Days', 'icon' => 'L'],
    'sick' => ['label' => 'Counted Sick Days', 'icon' => 'S'],
];
$rotaStatsShiftFlags = [
    'extra_duty' => ['label' => 'Extra Duty', 'heading' => 'Extra', 'icon' => '+'],
    'shift_swap' => ['label' => 'Shift Swaps', 'heading' => 'Swaps', 'icon' => 'SS'],
    'pattern_changed' => ['label' => 'Pattern Changes', 'heading' => 'Cover', 'icon' => 'CS'],
];
?>
<dialog class="overlay-dialog rota-stats-dialog" data-rota-stats-dialog aria-labelledby="rota-stats-title">
  <div class="rota-stats-shell">
    <header class="dialog-head">
      <div><span class="dialog-kicker">Annual Rota Record</span><h2 id="rota-stats-title">Rota Stats</h2><p>See each linked person’s Rota across a leave year.</p></div>
      <button type="button" class="dialog-close" data-rota-stats-close aria-label="Close">×</button>
    </header>
    <div class="dialog-body rota-stats-body" data-rota-stats-body>
      <div class="rota-stats-controls" data-rota-stats-controls hidden>
        <label class="stacked-field"><span>Person</span><select data-rota-stats-person></select></label>
        <label class="stacked-field rota-stats-period"><span data-rota-stats-period-type>Leave Renewal Period</span>
          <select data-rota-stats-period aria-describedby="rota-stats-period-note"></select>
        </label>
        <small id="rota-stats-period-note" class="rota-stats-period-note" data-rota-stats-period-note hidden>Earlier periods use the configured renewal date.</small>
      </div>
      <div class="empty-state" data-rota-stats-message>
        <strong role="status" data-rota-stats-status>Loading Rota Stats…</strong>
        <button type="button" class="button ghost" data-rota-stats-retry hidden>Try Again</button>
      </div>
      <div data-rota-stats-results hidden>
        <details class="rota-stats-picker" data-rota-stats-picker>
          <summary>Choose Stats <span data-rota-stats-choice-count></span></summary>
          <div id="rota-stats-choices">
            <div class="rota-stats-picker-tools"><span>Choose the figures to show in this report.</span><button type="button" class="button ghost small" data-rota-stats-reset>Reset Display</button></div>
            <?php foreach ([
                'Summary Metrics' => $rotaStatsMetrics + ['pending_confirmation' => ['label' => 'Pending Confirmation']],
                'Shift Flags' => $rotaStatsShiftFlags,
            ] as $heading => $metrics): ?>
              <fieldset><legend><?= e($heading) ?></legend>
                <div class="rota-stats-choice-grid">
                  <?php foreach ($metrics as $key => $definition): ?>
                    <label><input type="checkbox" value="<?= e($key) ?>" data-rota-stat-choice data-heading="<?= e($definition['heading'] ?? '') ?>" checked><span><?= e($definition['label']) ?></span></label>
                  <?php endforeach; ?>
                </div>
              </fieldset>
            <?php endforeach; ?>
            <fieldset><legend>Rota Key</legend>
              <p>Counts individual shift codes, including Days Owed (DO).</p>
              <div class="rota-stats-choice-grid" data-rota-stats-key-choices></div>
            </fieldset>
          </div>
        </details>
        <p class="rota-stats-empty-display" data-rota-stats-empty-display role="status" hidden>Choose at least one stat to display.</p>
        <div class="compact-stats rota-stats-totals" aria-label="Leave Year Totals">
          <?php
          $statCards = [];
          foreach ($rotaStatsMetrics as $metric => $definition) {
              $card = [
                  'key' => $metric, 'label' => $definition['label'], 'label_first' => true, 'icon' => $definition['icon'],
                  'class' => 'rota-stats-metric-' . $metric, 'value' => 0, 'attrs' => ['data-rota-stats-item' => $metric],
              ];
              if ($metric === 'sick') {
                  $card += ['detail' => '', 'detail_tag' => 'small', 'detail_attrs' => ['data-rota-stats-sick-detail' => '']];
              }
              $statCards[] = $card;
          }
          require __DIR__ . '/_compact-stats.php';
          ?>
        </div>
        <dl class="rota-stats-flags">
          <div data-rota-stats-item="pending_confirmation"><dt>Pending Confirmation</dt><dd data-stat-value-key="pending_confirmation">0</dd></div>
        </dl>
        <details class="rota-stats-months rota-stats-disclosure" data-rota-stats-monthly open>
          <summary><span>Month by Month</span><i class="ui-chevron" aria-hidden="true"></i></summary>
          <div id="rota-stats-month-body">
            <div class="rota-view-switch rota-stats-month-switch" role="group" aria-label="Monthly Rota Stats">
              <button type="button" class="active" data-rota-stats-view="rota-key" aria-pressed="true">Rota Key</button>
              <button type="button" data-rota-stats-view="shift-flags" aria-pressed="false">Shift Flags</button>
            </div>
            <div class="rota-stats-table-scroll" role="region" aria-label="Monthly counts" tabindex="0">
              <table>
                <thead><tr data-rota-stats-headings></tr></thead>
                <tbody data-rota-stats-months></tbody>
              </table>
            </div>
          </div>
        </details>
        <details class="rota-stats-types rota-stats-flag-breakdown rota-stats-disclosure" data-rota-stats-flag-breakdown>
          <summary><span>Shift Flag Breakdown</span><small>Leave Year Totals</small><i class="ui-chevron" aria-hidden="true"></i></summary>
          <div id="rota-stats-flag-body">
            <ul>
              <?php foreach ($rotaStatsShiftFlags as $key => $definition): ?>
                <li data-rota-stats-item="<?= e($key) ?>"><b aria-hidden="true"><?= e($definition['icon']) ?></b><span><?= e($definition['label']) ?></span><strong data-stat-value-key="<?= e($key) ?>">0</strong></li>
              <?php endforeach; ?>
            </ul>
          </div>
        </details>
        <details class="rota-stats-types" data-rota-stats-types hidden>
          <summary>Shift Type Breakdown</summary>
          <ul data-rota-stats-type-list></ul>
        </details>
        <p class="rota-stats-note">Annual day and night totals group shifts by their effect on the Rota. Leave is counted once per date and sick days use counted sick-leave records. The Rota Key counts individual shift codes. Totals include future entries already on the Rota.</p>
      </div>
    </div>
    <footer class="dialog-foot"><button class="button ghost" type="button" data-rota-stats-close>Close</button></footer>
  </div>
</dialog>
