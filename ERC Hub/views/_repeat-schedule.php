<?php $repeatMoveId = $repeatScheduleContext . '-repeat-move-settings'; ?>
<details class="repeat-schedule" data-repeat-schedule <?= $repeatScheduleContext === 'event' ? 'data-event-repeat-details' : '' ?>>
  <summary><span><?= ERCHub\HubIcon::svg('repeat') ?>Repeat Schedule</span><i class="ui-chevron" aria-hidden="true"></i></summary>
  <div data-repeat-schedule-body>
    <div class="form-grid two-columns">
      <label>Repeat<select name="repeat_rule"><option value="none">Does not repeat</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></label>
      <label data-repeat-until hidden>Repeat Through<input type="date" name="repeat_until" disabled></label>
    </div>
    <div class="repeat-schedule-exclusions" data-repeat-exclusions hidden>
      <div class="repeat-schedule-flags">
        <label><input type="checkbox" name="avoid_weekends" aria-controls="<?= e($repeatMoveId) ?>" disabled> Do Not Fall on Weekends</label>
        <label><input type="checkbox" name="avoid_bank_holidays" aria-controls="<?= e($repeatMoveId) ?>" disabled> Do Not Fall on Bank Holidays</label>
        <div data-repeat-missing-dates hidden><label><input type="checkbox" name="shift_missing_dates" aria-controls="<?= e($repeatMoveId) ?>" disabled> Adjust for Missing Dates</label></div>
      </div>
      <div id="<?= e($repeatMoveId) ?>" data-repeat-move-settings hidden>
        <div class="form-grid two-columns">
          <label>Move Direction<select name="repeat_weekend_direction" disabled><option value="forward">Forward</option><option value="backward">Backward</option></select></label>
          <label data-repeat-move-weekday hidden>Move To<select name="repeat_weekend_weekday" disabled><option value="">Nearest Weekday</option><option value="1">Monday</option><option value="2">Tuesday</option><option value="3">Wednesday</option><option value="4">Thursday</option><option value="5">Friday</option></select></label>
        </div>
        <p data-repeat-move-example aria-live="polite"></p>
        <p>Repeat Through uses the dates before they move.</p>
      </div>
    </div>
    <p>Missing dates are skipped unless shifted. <?= $repeatScheduleContext === 'event' ? 'Non-existent clock times are skipped. ' : 'Existing entries take priority on shared dates. Bank Holiday markings apply to the selected date. ' ?>Changes apply to the whole series.</p>
  </div>
</details>
