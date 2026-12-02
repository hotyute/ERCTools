<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$calendarIsStripped = !empty($calendarData['stripped']);
$eventAddIcon = '<svg class="event-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg>';
?>
<?php if (!$calendarIsStripped) require __DIR__ . '/_text-colour-palette-template.php'; ?>
<div class="page-content event-calendar-page<?= $calendarIsStripped ? ' is-stripped' : '' ?>" data-event-calendar data-live-module="event-calendar" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <div class="workspace-navigation-host" data-event-navigation-host hidden aria-hidden="true"></div>
  <section class="page-intro event-calendar-intro">
    <div><?php if (!$calendarIsStripped): ?><span class="status-pill"><i></i>Event Planning</span><?php endif; ?><h2>Event Calendar</h2><p><?= $calendarIsStripped ? 'View titles and dates for events linked to the Rota.' : 'One schedule for the team. Linked events stay in step with the Rota.' ?></p><small class="live-status" data-live-status><i></i><span>Live updates on</span></small></div>
    <div class="page-intro-actions">
      <button class="button ghost small" type="button" data-event-navigation aria-pressed="true"><?= ERCHub\HubIcon::svg('layout', 'event-icon') ?><span>Horizontal navigation</span></button>
      <?php if (!$calendarIsStripped): ?><a class="button ghost small" data-event-export href="<?= e(hub_url('/api/event-calendar/export')) ?>"><?= ERCHub\HubIcon::svg('download-simple', 'event-icon') ?><span>Export .ics</span></a><?php endif; ?>
      <button class="button ghost small" type="button" data-event-print><?= ERCHub\HubIcon::svg('printer', 'event-icon') ?><span>Print</span></button>
      <?php if ($calendarData['can_manage']): ?><button class="button ghost small" type="button" data-event-categories><?= ERCHub\HubIcon::svg('tag', 'event-icon') ?><span>Categories</span></button><?php endif; ?>
      <?php if ($calendarData['can_write'] ?? $calendarData['can_manage']): ?><button class="button primary" type="button" data-event-new><?= $eventAddIcon ?><span>New event</span></button><?php endif; ?>
    </div>
  </section>
  <section class="panel event-calendar-panel">
    <header class="event-calendar-toolbar">
      <div class="event-calendar-period-row">
        <nav class="module-month-nav" aria-label="Calendar dates"><button class="month-step" type="button" data-event-step="-1" aria-label="Previous period"><span class="ui-chevron left" aria-hidden="true"></span></button><label class="event-date-picker"><?= ERCHub\HubIcon::svg('calendar-star', 'event-icon') ?><span data-event-period></span><input type="date" data-event-date aria-label="Select calendar date" value="<?= e($calendarData['selected_date']) ?>"></label><button class="month-step" type="button" data-event-step="1" aria-label="Next period"><span class="ui-chevron right" aria-hidden="true"></span></button><button class="button ghost small" type="button" data-event-today>Today</button></nav>
        <div class="event-view-tabs" role="tablist" aria-label="Calendar view" data-event-view-tabs><span class="event-view-indicator" data-event-view-indicator aria-hidden="true"></span><button type="button" id="event-view-month" role="tab" data-event-set-view="month" aria-selected="true" aria-controls="event-calendar-content">Month</button><button type="button" id="event-view-week" role="tab" data-event-set-view="week" aria-selected="false" aria-controls="event-calendar-content" tabindex="-1">Week</button><button type="button" id="event-view-agenda" role="tab" data-event-set-view="agenda" aria-selected="false" aria-controls="event-calendar-content" tabindex="-1">Agenda</button></div>
      </div>
      <div class="event-calendar-filters">
        <label class="search-field"><?= ERCHub\HubIcon::svg('magnifying-glass', 'event-icon') ?><input type="search" data-event-search placeholder="<?= $calendarIsStripped ? 'Search event titles' : 'Search events' ?>" aria-label="Search events"></label>
        <?php if (!$calendarIsStripped): ?>
          <label class="category-filter"><span class="sr-only">Category</span><select data-event-category aria-label="Event category"><option value="all">All categories</option></select></label><label class="category-filter"><span class="sr-only">Status</span><select data-event-status aria-label="Event status"><option value="all">All statuses</option><option value="confirmed">Confirmed</option><option value="tentative">Tentative</option><option value="cancelled">Cancelled</option><option value="rota">Linked to Rota</option><?php if ($calendarData['can_manage']): ?><option value="deleted">Deleted events</option><?php endif; ?></select></label>
        <?php endif; ?>
      </div>
    </header>
    <div class="event-calendar-meta"><?php if (!$calendarIsStripped): ?><div class="event-calendar-legend" data-event-legend aria-label="Category colours"></div><?php endif; ?><p class="event-calendar-result" data-event-result role="status" aria-live="polite"></p></div>
    <div class="event-calendar-workspace" data-event-workspace>
      <div class="event-calendar-content" id="event-calendar-content" role="tabpanel" aria-labelledby="event-view-month" data-event-content></div>
      <aside class="event-day-panel" aria-label="Selected date"><header class="event-day-panel-head"><div class="event-day-stamp" aria-hidden="true"><small data-event-day-month></small><strong data-event-day-number></strong></div><div><span class="event-side-label">Selected day</span><h3 data-event-day-title></h3><span class="event-day-total" data-event-day-total></span></div></header><div data-event-day-list></div><button class="button ghost small" type="button" data-event-day-new <?= !($calendarData['can_write'] ?? $calendarData['can_manage']) ? 'hidden' : '' ?>><?= $eventAddIcon ?><span>Add event on this day</span></button></aside>
    </div>
    <?php if (!$calendarIsStripped): ?><p class="event-calendar-footnote">Times use Europe/London. Repeating events are edited as a series. Only authorised calendar managers can make changes.</p><?php endif; ?>
  </section>
</div>
<?php if (!$calendarIsStripped): ?>
<dialog class="overlay-dialog event-detail-dialog" data-event-detail aria-labelledby="event-detail-title"><div class="dialog-shell">
  <header class="dialog-head"><div><span class="dialog-kicker">Event Calendar</span><h2 id="event-detail-title">Event details</h2></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close event">×</button></header>
  <div class="dialog-body" data-event-detail-body></div><footer class="dialog-foot"><div data-event-detail-actions></div><button class="button ghost" type="button" data-dialog-close>Close</button></footer>
</div></dialog>
<?php endif; ?>
<?php if ($calendarData['can_write'] ?? $calendarData['can_manage']): ?>
<dialog class="overlay-dialog event-editor-dialog" data-event-editor aria-labelledby="event-editor-title"><form class="dialog-shell" data-event-form>
  <header class="dialog-head"><div><span class="dialog-kicker">Event Calendar</span><h2 id="event-editor-title" data-event-editor-title>New event</h2><p>Saved events are visible to everyone with calendar access.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close event editor">×</button></header>
  <div class="dialog-body"><p class="event-form-error" data-event-error role="alert" hidden></p>
    <label class="stacked-field event-title-field">Event title<input name="title" maxlength="200" required autocomplete="off" placeholder="Give this event a clear name"></label>
    <?php $eventTextFormatting = static function(string $scope, bool $bold = false): void {
        $textFormatControl = ['label'=>ucfirst($scope).' Text','names'=>[
            'colour'=>"event_{$scope}_text_color",'size'=>"event_{$scope}_font_size_px",'bold'=>"event_{$scope}_bold",
            'italic'=>"event_{$scope}_italic",'underline'=>"event_{$scope}_underline",'align'=>"event_{$scope}_align"],
            'defaults'=>['text_color'=>'','is_bold'=>$bold]];
        ?><details class="event-disclosure event-text-format" data-event-text-format="<?= e($scope) ?>"><summary><span><b aria-hidden="true">Aa</b> <?= e(ucfirst($scope)) ?> Formatting</span><i class="ui-chevron" aria-hidden="true"></i></summary><div><?php require __DIR__.'/_text-format-controls.php'; ?></div></details><?php
    }; $eventTextFormatting('title', true); ?>
    <div class="form-grid two-columns"><label>Category<select name="category_id" data-event-editor-category><option value="">Uncategorised</option></select></label><label>Status<select name="status"><option value="confirmed">Confirmed</option><option value="tentative">Tentative</option><option value="cancelled">Cancelled</option></select></label></div>
    <section class="event-editor-schedule" data-event-schedule><header><h3><?= ERCHub\HubIcon::svg('calendar-star', 'event-icon') ?>Schedule</h3><label class="event-check"><input type="checkbox" name="all_day" checked> All day</label></header>
    <div class="form-grid two-columns"><label>Start date<input type="date" name="start_date" required></label><label>End date<input type="date" name="end_date" required><small>Inclusive for all-day events</small></label></div>
    <div class="form-grid two-columns" data-event-times hidden><label>Start time<input type="time" name="start_time" value="09:00"></label><label>End time<input type="time" name="end_time" value="10:00"></label></div>
    <details class="event-disclosure" data-event-repeat-details>
      <summary><span><?= ERCHub\HubIcon::svg('repeat', 'event-icon') ?>Repeat schedule</span> <i class="ui-chevron" aria-hidden="true"></i></summary>
      <div>
        <div class="form-grid two-columns">
          <label>Repeat<select name="repeat_rule"><option value="none">Does not repeat</option><option value="daily">Daily</option><option value="weekly">Weekly</option><option value="monthly">Monthly</option><option value="yearly">Yearly</option></select></label>
          <label data-event-repeat-until hidden>Repeat Through<input type="date" name="repeat_until"></label>
        </div>
        <div class="event-repeat-exclusions" data-event-repeat-exclusions hidden>
          <div class="event-repeat-exclusion-flags">
            <label class="event-check"><input type="checkbox" name="avoid_weekends" aria-controls="event-repeat-move-settings" disabled> Do Not Fall on Weekends</label>
            <label class="event-check"><input type="checkbox" name="avoid_bank_holidays" aria-controls="event-repeat-move-settings" disabled> Do Not Fall on Bank Holidays</label>
            <div data-event-missing-dates hidden>
              <label class="event-check"><input type="checkbox" name="shift_missing_dates" aria-controls="event-repeat-move-settings" disabled> Adjust for Missing Dates</label>
            </div>
          </div>
          <div id="event-repeat-move-settings" data-event-repeat-move-settings hidden>
            <div class="form-grid two-columns">
              <label>Move Direction<select name="repeat_weekend_direction" disabled><option value="forward">Forward</option><option value="backward">Backward</option></select></label>
              <label data-event-repeat-move-weekday hidden>Move To<select name="repeat_weekend_weekday" disabled><option value="">Nearest Weekday</option><option value="1">Monday</option><option value="2">Tuesday</option><option value="3">Wednesday</option><option value="4">Thursday</option><option value="5">Friday</option></select></label>
            </div>
            <p class="event-help" data-event-repeat-move-example aria-live="polite"></p>
            <p class="event-help">Repeat Through uses the dates before they move.</p>
          </div>
        </div>
        <p class="event-help">Missing dates are skipped unless shifted. Non-existent clock times are skipped. Changes apply to the whole series.</p>
      </div>
    </details></section>
    <label class="stacked-field"><span>Location <small>Optional</small></span><input name="location" maxlength="300" autocomplete="off" placeholder="Where is it happening?"></label>
    <label class="stacked-field"><span>Description <small>Optional</small></span><textarea name="description" rows="3" maxlength="10000" placeholder="Details the team needs to know"></textarea></label>
    <?php $eventTextFormatting('description'); ?>
    <div class="event-rota-settings" data-event-rota-settings>
      <label class="switch-card event-rota-switch" data-event-rota-link <?= !$calendarData['can_link_rota'] ? 'hidden' : '' ?>><input name="linked_rota" type="checkbox" aria-controls="event-rota-title-field" <?= !$calendarData['can_link_rota'] ? 'disabled' : '' ?>><span class="switch-control"></span><span><strong>Link to Rota Day Settings</strong><small>Shows on every event day. Changes stay synchronised without replacing daily notes.</small></span></label>
      <div class="event-rota-title" id="event-rota-title-field" data-event-rota-title hidden>
        <div class="event-rota-title-heading">
          <label for="event-rota-title">Rota Title</label>
          <label class="event-check event-rota-title-same"><input type="checkbox" data-event-rota-title-same checked> Same as Event Title</label>
        </div>
        <input id="event-rota-title" name="rota_title" maxlength="200" autocomplete="off" disabled>
      </div>
      <p class="event-help" data-event-rota-link-help <?= $calendarData['can_link_rota'] ? 'hidden' : '' ?>>Your current permissions allow you to save events. Changing Rota links requires separate access.</p>
    </div>
  </div><footer class="dialog-foot"><span class="event-editor-meta" data-event-series-warning></span><div class="event-dialog-actions"><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-event-save><?= ERCHub\HubIcon::svg('check', 'event-icon') ?><span data-event-save-label>Save event</span></button></div></footer>
</form></dialog>
<?php endif; ?>
<?php if ($calendarData['can_manage']): ?>
<dialog class="overlay-dialog event-categories-dialog" data-event-categories-dialog aria-labelledby="event-categories-title"><div class="dialog-shell"><header class="dialog-head"><div><span class="dialog-kicker">Event Calendar</span><h2 id="event-categories-title">Categories & colours</h2><p>Retiring a category keeps its existing events and history.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close categories">×</button></header><div class="dialog-body" data-event-category-list></div><footer class="dialog-foot"><span data-event-category-feedback role="status"></span><button class="button ghost" type="button" data-dialog-close>Close</button></footer></div></dialog>
<?php endif; ?>
<script type="application/json" id="event-calendar-initial-data"><?= json_encode($calendarData, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
