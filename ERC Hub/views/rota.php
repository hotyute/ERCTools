<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require __DIR__ . '/_text-colour-palette-template.php';
require_once dirname(__DIR__) . '/src/RotaTextSizes.php';
$rotaTextSizeLimits = ERCHub\RotaTextSizes::normalise($rotaTextSizeLimits ?? []);
$pageScripts = ['rota-personal-colours.js', 'event-calendar-shared.js', 'repeat-schedule.js', 'rota.js'];
if (!empty($canViewRotaStats)) {
    $pageScripts[] = 'rota-stats.js';
    $pageStyles[] = 'rota-stats.css';
}
$canWriteRota = !empty($user['can_write_rota']) || !empty($user['can_edit_rota']);
$rotaLayout = $rotaLayout ?? 'classic';
$rotaLayout = in_array($rotaLayout, ['classic', 'sticky'], true) ? $rotaLayout : 'classic';
$rotaBadgeCss = '';
foreach (($rotaBadgeSettings ?? []) as $key => $value) {
    if (str_starts_with((string) $key, 'rota_badge_')) {
        $rotaBadgeCss .= '--' . str_replace('_', '-', (string) $key) . ':' . max(0, (int) $value) . 'px;';
    }
}
$rotaBadgeCss .= '--rota-today-highlight:' . ($rotaColours['colours']['today'] ?? '#C7E7DF') . ';';
$rotaScheduleDate = DateTimeImmutable::createFromFormat('!Y-m-d', $month . '-01');
$rotaScheduleTitle = $rotaScheduleDate && $rotaScheduleDate->format('Y-m') === $month
    ? $rotaScheduleDate->format('F Y') : 'Rota';
?>
<div class="page-content rota-page rota-layout-<?= e($rotaLayout) ?>" id="rotaApp" style="<?= e($rotaBadgeCss) ?>"
     data-rota-month="<?= e($month) ?>"
     data-rota-text-limits="<?= e(json_encode($rotaTextSizeLimits, JSON_THROW_ON_ERROR)) ?>"
     data-rota-layout="<?= e($rotaLayout) ?>"
     data-user-id="<?= e($user['id']) ?>"
     data-rota-day-colour="<?= e($rotaColours['colours']['day'] ?? $rotaColours['overrides']['day'] ?? '') ?>"
     data-rota-night-colour="<?= e($rotaColours['colours']['night'] ?? $rotaColours['overrides']['night'] ?? '') ?>"
     data-can-edit="<?= $canWriteRota ? 'true' : 'false' ?>"
     data-can-manage="<?= $user['can_edit_rota'] ? 'true' : 'false' ?>"
     data-observer="<?= ($user['position'] ?? '') === 'Observer' ? 'true' : 'false' ?>"
     data-start-edit="<?= $canWriteRota && isset($_GET['edit']) ? 'true' : 'false' ?>"
     data-manage-team="<?= !empty($user['can_edit_rota']) && ($_GET['manage'] ?? '') === 'team' ? 'true' : 'false' ?>">
  <div class="workspace-navigation-host" data-workspace-navigation-host hidden aria-hidden="true"></div>
  <section class="rota-hero">
    <div>
      <span class="status-pill draft" data-month-status><i></i><span>Loading rota</span></span>
      <h2 data-month-label>Rota</h2>
      <p data-month-subtitle>Everyone’s shifts, leave and cover in one place.</p>
    </div>
    <div class="hero-actions rota-hero-actions">
      <div class="month-switcher"><button class="button ghost square" type="button" data-month-previous aria-label="Previous month">‹</button><button class="button ghost" type="button" data-month-today>Today</button><button class="button ghost square" type="button" data-month-next aria-label="Next month">›</button></div>
      <?php if (!empty($canViewRotaStats)): ?><button class="button ghost" type="button" data-open-rota-stats aria-haspopup="dialog">Rota Stats</button><?php endif; ?>
      <?php if ($user['can_edit_rota']): ?>
        <button class="button ghost" type="button" data-manage-staff><span>◎</span> Team</button>
        <button class="button ghost" type="button" data-manage-shift-types><span><?= ERCHub\HubIcon::svg('calendar-dots') ?></span> Rota Key</button>
      <?php endif; ?>
      <?php if ($canWriteRota): ?>
        <button class="button primary" type="button" data-toggle-edit><span>✦</span> Edit Rota</button>
      <?php endif; ?>
    </div>
  </section>

  <section class="edit-console" data-edit-console hidden>
    <div class="edit-console-copy"><span class="edit-live-dot"></span><div><strong>Paint mode is on</strong><small><span data-paint-current aria-live="polite"></span> Click cells to paint; press <kbd>[</kbd> / <kbd>]</kbd> to switch shifts. <span data-copy-status>Shift-click two corners to select a block for copying.</span></small></div></div>
    <div class="paint-palette" data-paint-palette role="toolbar" aria-label="Paint shift"></div>
    <div class="edit-console-actions"><span class="rota-selection-actions" role="group" aria-label="Rota cell selection"><button type="button" class="button ghost small rota-selection-button" data-rota-select aria-pressed="false" title="Select cells without painting"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('calendar-dots') ?></span> Select</button><button type="button" class="button ghost small rota-selection-button" data-rota-copy-selection disabled title="Select one or more cells to copy"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('copy') ?></span> Copy</button><button type="button" class="button ghost small rota-selection-button" data-rota-paste-selection disabled title="Copy cells before pasting"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('clipboard') ?></span> Paste</button><small data-rota-selection-count>No cells selected</small></span><span class="rota-history-actions" role="group" aria-label="Rota edit history"><button type="button" class="button ghost small rota-history-button" data-rota-undo disabled title="Nothing to undo (Ctrl+Z)"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('arrow-counter-clockwise') ?></span> Undo</button><button type="button" class="button ghost small rota-history-button" data-rota-redo disabled title="Nothing to redo (Ctrl+Shift+Z)"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('arrow-clockwise') ?></span> Redo</button></span><?php if ($user['can_edit_rota']): ?><button type="button" class="text-button" data-open-publish>Publish & notes</button><?php endif; ?><button type="button" class="button dark small" data-finish-edit>Done editing</button></div>
  </section>

  <section class="summary-strip rota-summary" aria-label="Rota summary">
    <div><span class="summary-icon day">D</span><span><strong data-count-day>—</strong><small>Day shifts</small></span></div>
    <div><span class="summary-icon night">N</span><span><strong data-count-night>—</strong><small>Night shifts</small></span></div>
    <div><span class="summary-icon leave">L</span><span><strong data-count-leave>—</strong><small>Leave entries</small></span></div>
    <div><span class="summary-icon open">!</span><span><strong data-count-open>—</strong><small>Vacant</small></span></div>
  </section>

  <section class="rota-card interactive-rota-card" aria-busy="true" data-rota-card>
    <div class="rota-card-head interactive-head">
      <div><h3 data-schedule-title><?= e($rotaScheduleTitle) ?></h3><span data-rota-guidance>Drag horizontally to see the whole month</span><span class="live-sync-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span></div>
      <div class="rota-view-tools">
        <div class="rota-view-switch" role="group" aria-label="Rota time range"><button type="button" data-rota-view="day">Day</button><button type="button" data-rota-view="week">Week</button><button type="button" data-rota-view="month">Month</button></div>
        <label class="compact-search"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a person" data-staff-filter aria-label="Filter team members"></label>
        <button class="icon-button framed" type="button" data-jump-today aria-label="Scroll to today">Today</button>
        <button class="icon-button framed rota-fit-button" type="button" data-fit-month aria-label="Fit the whole month into the rota" aria-pressed="false" title="Fit every day into the available width"><?= ERCHub\HubIcon::svg('arrows-out-line-horizontal', 'fit-month-layout-icon') ?><span data-fit-month-label>Fit month</span></button>
        <button class="icon-button framed rota-fullscreen-button" type="button" data-rota-fullscreen aria-label="Enter rota full screen" aria-pressed="false" title="Enter full screen"><span class="fullscreen-icon" aria-hidden="true"><?= ERCHub\HubIcon::svg('corners-out') ?></span><span data-fullscreen-label>Full screen</span></button>
        <button class="icon-button framed" type="button" data-rota-more aria-label="More rota options">•••</button>
      </div>
    </div>
    <div class="rota-loading" data-rota-loading><span class="loading-mark"><i></i><i></i><i></i><i></i></span><strong>Preparing the rota</strong><small>Loading shifts and team members…</small></div>
    <div class="rota-scroll" data-rota-scroll hidden>
      <?php if ($rotaLayout === 'sticky'): ?>
        <div class="rota-sticky-shell" data-rota-sticky-shell role="grid" aria-label="Monthly rota">
          <div class="rota-fixed-grid" data-rota-fixed-grid role="rowgroup"></div>
          <div class="rota-day-pane">
            <div class="rota-day-head-clip" data-rota-day-head-clip><div class="rota-day-head-track" data-rota-day-head role="row"></div></div>
            <div class="rota-day-clip" data-rota-day-clip><div class="rota-grid rota-day-grid" data-rota-grid role="rowgroup"></div></div>
          </div>
        </div>
      <?php else: ?>
        <div class="rota-grid" data-rota-grid role="grid" aria-label="Monthly rota"></div>
      <?php endif; ?>
    </div>
    <details class="rota-legend-shell" data-rota-legend-shell open><summary>Rota Key <span class="disclosure-chevron" aria-hidden="true"><span class="ui-chevron"></span></span></summary><div class="legend interactive-legend" data-rota-legend></div></details>
  </section>

  <section class="rota-help-strip">
    <?php if (($user['position'] ?? '') !== 'Observer'): ?><div><a href="<?= e(hub_url('/account#rota-colours')) ?>">My rota colours</a><span>Adjust duty totals and today highlights for your account</span></div><?php endif; ?>
    <div><kbd>Drag</kbd><span>Move horizontally across the dates<?= $canWriteRota ? ' (Shift+drag while painting)' : '' ?></span></div>
    <div><kbd>Click</kbd><span><?= $canWriteRota ? 'Paint the selected shift' : 'See shift details' ?></span></div>
    <div><kbd>Double-click</kbd><span>Open the full shift editor</span></div>
    <div><kbd>Right-click</kbd><span>Open quick actions</span></div>
    <?php if ($canWriteRota): ?><div><kbd>[ / ]</kbd><span>Switch paint shift</span></div><div><kbd>Shift+click / Shift+arrows</kbd><span>Select a block of cells</span></div><div><kbd>Ctrl+C / Ctrl+V</kbd><span>Copy and paste selected cells</span></div><div><kbd>Ctrl+Z / Ctrl+Shift+Z</kbd><span>Undo or redo saved edits</span></div><?php endif; ?>
    <div><kbd>← ↑ ↓ →</kbd><span>Move around the grid</span></div>
  </section>

  <dialog class="overlay-dialog entry-dialog" data-entry-dialog aria-labelledby="entry-dialog-title">
    <form method="dialog" data-entry-form>
      <header class="dialog-head">
        <div><span class="dialog-kicker">ROTA CELL</span><h2 id="entry-dialog-title" data-entry-title>Edit Rota Cell</h2><p data-entry-subtitle></p></div>
        <button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button>
      </header>
      <div class="dialog-body">
        <input type="hidden" name="staff_id"><input type="hidden" name="date"><input type="hidden" name="type_code"><input type="hidden" name="entry_mode" value="shift">
        <div class="entry-mode-switch" role="group" aria-label="Rota cell content">
          <button type="button" data-entry-mode="shift" aria-pressed="true"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('calendar-dots') ?></span><strong>Shift or absence</strong><small>Uses the Rota Key and Rota Totals</small></button>
          <button type="button" data-entry-mode="text" aria-pressed="false"><span aria-hidden="true">T</span><strong>Text note</strong><small>Places formatted text directly in this cell</small></button>
        </div>
        <section data-entry-shift-panel>
          <fieldset class="shift-chooser"><legend>Shift or absence</legend><div data-shift-chooser></div></fieldset>
          <section class="rota-working-hours" data-rota-working-hours aria-labelledby="rota-working-hours-label" hidden>
            <label class="rota-work-shift-type" data-rota-work-shift-type hidden>
              <strong>Shift Type</strong>
              <select name="work_shift_type">
                <option value="">Employee Default</option>
                <option value="office">Office</option>
                <option value="shift">Shift Work</option>
              </select>
            </label>
            <strong id="rota-working-hours-label">Working Hours</strong>
            <div class="rota-working-hours-times">
              <label><span class="sr-only">Shift Start Time</span><input type="time" name="work_start_time" id="rota-work-start" step="60"></label>
              <span aria-hidden="true">–</span>
              <label><span class="sr-only">Shift End Time</span><input type="time" name="work_end_time" id="rota-work-end" step="60" aria-describedby="rota-working-hours-summary"></label>
            </div>
            <output id="rota-working-hours-summary" for="rota-work-start rota-work-end" data-rota-working-hours-summary aria-atomic="true"></output>
            <button class="text-button rota-working-hours-reset" type="button" data-reset-working-hours aria-label="Reset to Default Working Hours" hidden>Reset</button>
          </section>
          <?php if ($user['can_edit_rota']): ?>
          <section class="rota-leave-count" data-rota-sick-leave hidden>
            <label class="rota-leave-count-toggle"><input name="sick_leave_counted" type="checkbox" aria-describedby="rota-sick-leave-help"><span>Count towards sick leave</span></label>
            <small class="rota-leave-count-status" data-rota-sick-leave-status role="status" aria-atomic="true"></small>
            <small class="sr-only" id="rota-sick-leave-help" data-rota-sick-leave-help>Counts 1 day within this person’s leave renewal period. Annual leave is unchanged.</small>
          </section>
          <section class="rota-leave-count rota-annual-leave" data-rota-annual-leave hidden>
            <label class="rota-leave-count-toggle"><input name="leave_counted" type="checkbox" aria-describedby="rota-annual-leave-help"><span>Count Towards Leave</span></label>
            <small class="rota-leave-count-status" data-rota-annual-leave-status role="status" aria-atomic="true"></small>
            <small class="sr-only" id="rota-annual-leave-help">Deducts one day of annual leave when saved.</small>
          </section>
          <?php endif; ?>
          <?php $linkKind = 'do'; require __DIR__ . '/_rota-shift-link.php'; ?>
          <section class="rota-shift-link rota-shift-link-backlinks" data-rota-linked-dos aria-labelledby="rota-linked-dos-title" hidden>
            <?= ERCHub\HubIcon::svg('link', 'rota-shift-link-icon') ?>
            <strong id="rota-linked-dos-title">Linked DOs</strong>
            <ul></ul>
          </section>
          <?php if ($user['can_edit_rota']): ?>
          <?php $hoursModes = ERCHub\HoursTrackerRepository::rotaHoursModes(); ?>
          <details class="rota-do-hours" data-rota-hours-disclosure hidden>
            <summary class="rota-hours-heading"><strong>Tracked hours</strong><span class="badge" data-rota-hours-status hidden></span><span class="disclosure-chevron" aria-hidden="true"><span class="ui-chevron"></span></span></summary>
            <div class="rota-do-hours-content" id="rota-tracked-hours-body">
                <ul class="rota-hours-approvals" data-rota-hours-approvals aria-label="Linked Hours Tracker approvals" hidden></ul>
              <div class="rota-hours-columns" data-rota-hours-columns aria-hidden="true" hidden>
                <span>Hours type</span><span>Balance</span><span>Amount</span>
              </div>
              <div data-rota-hours-lines></div>
              <div class="rota-hours-footer">
                <div class="rota-hours-summary">
                  <div class="rota-hours-projection" data-rota-hours-projection hidden>
                    <span id="rota-hours-projection-label" data-rota-hours-projection-label></span>
                    <ul data-rota-hours-balances aria-labelledby="rota-hours-projection-label"></ul>
                  </div>
                  <p class="rota-hours-feedback" data-rota-hours-help role="status" hidden></p>
                </div>
                <div class="rota-do-hours-actions">
                  <button class="button" type="button" data-rota-hours-reload hidden>Reload hours</button>
                  <button class="button" type="button" data-rota-hours-add hidden><span aria-hidden="true">+</span> Add Line</button>
                  <button class="button primary" type="button" data-rota-hours-save hidden>Save hours</button>
                </div>
              </div>
              <?php require __DIR__ . '/_rota-tracked-hours.php'; ?>
            </div>
          </details>
          <?php endif; ?>
          <div class="form-grid two-columns">
            <label><span>Displayed code</span><input name="display_code" type="text" maxlength="12" placeholder="e.g. D/E" autocomplete="off"><small>Use suffixes such as /E, /SS, /CS or /?</small></label>
            <div class="shift-text-settings"><label><span>Shift text size</span><span class="pixel-input"><input name="text_size_px" data-rota-text-size="shift" type="number" min="<?= $rotaTextSizeLimits['shift']['min'] ?>" max="<?= $rotaTextSizeLimits['shift']['max'] ?>" step="1" inputmode="numeric" placeholder="Default"><b>px</b></span><small data-rota-text-size-hint="shift">Set only this cell, from <?= $rotaTextSizeLimits['shift']['min'] ?>px to <?= $rotaTextSizeLimits['shift']['max'] ?>px</small></label><label class="shift-wrap-toggle" title="Wrap the displayed code over multiple lines"><input name="wrap_text" type="checkbox" checked><span>Wrap</span></label></div>
            <label class="entry-note-field"><span>Shift note</span><span class="clearable-input"><input name="note" type="text" maxlength="1000" placeholder="Add cover or timing details" autocomplete="off"><button class="input-clear-button" type="button" data-clear-shift-note aria-label="Clear shift note" title="Clear shift note" hidden><svg width="16" height="16" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15"/></svg></button></span><small>Shown clearly when someone hovers over the shift</small></label>
          </div>
          <fieldset class="modifier-grid"><legend>Details and confirmations</legend>
            <label class="switch-card"><input name="confirmed" type="checkbox"><span class="switch-control"></span><span><strong>Confirmed</strong><small>The person has confirmed this shift</small></span></label>
            <label class="switch-card"><input name="extra_duty" type="checkbox"><span class="switch-control"></span><span><strong>Extra duty</strong><small>Adds the /E meaning</small></span></label>
            <label class="switch-card"><input name="shift_swap" type="checkbox" aria-controls="rota-swap-link"><span class="switch-control"></span><span><strong>Shift swap</strong><small>This is part of a swap</small></span></label>
            <label class="switch-card"><input name="pattern_changed" type="checkbox"><span class="switch-control"></span><span><strong>Pattern changed</strong><small>The normal pattern changed</small></span></label>
            <label class="switch-card"><input name="pending_confirmation" type="checkbox"><span class="switch-control"></span><span><strong>Awaiting reply</strong><small>The person has not been asked or confirmed</small></span></label>
          </fieldset>
          <?php $linkKind = 'swap'; require __DIR__ . '/_rota-shift-link.php'; ?>
        </section>
        <section class="cell-text-editor" data-entry-text-panel hidden>
          <label class="stacked-field"><span>Text shown in the rota cell</span><textarea name="cell_text" rows="4" maxlength="500" placeholder="Type a short note, name, time or reminder…"></textarea><small><span data-cell-text-count>0</span>/500 characters · This does not count as a working shift.</small></label>
          <fieldset class="text-format-panel" data-text-format-scope="cell">
            <legend>Text formatting</legend>
            <div class="text-format-controls">
              <div class="format-colour"><span>Text colour</span><span><input name="cell_text_color" type="color" value="#14263B" aria-label="Cell text colour" data-text-colour><output data-cell-text-colour-output>#14263B</output></span></div>
              <label><span>Size</span><span class="pixel-input"><input name="cell_text_size_px" data-rota-text-size="cell" type="number" min="<?= $rotaTextSizeLimits['cell']['min'] ?>" max="<?= $rotaTextSizeLimits['cell']['max'] ?>" step="1" value="<?= $rotaTextSizeLimits['cell']['default'] ?>" placeholder="Default"><b>px</b></span></label>
              <div class="format-toggle-group" role="group" aria-label="Cell text style">
                <label title="Bold"><input name="cell_text_bold" type="checkbox"><span><b>B</b></span></label>
                <label title="Italic"><input name="cell_text_italic" type="checkbox"><span><i>I</i></span></label>
                <label title="Underline"><input name="cell_text_underline" type="checkbox"><span><u>U</u></span></label>
              </div>
              <label><span>Alignment</span><select name="cell_text_align"><option value="left">Left</option><option value="center" selected>Centre</option><option value="right">Right</option></select></label>
            </div>
            <div class="text-format-preview" data-cell-text-preview>Text note preview</div>
          </fieldset>
        </section>
        <section class="entry-private-note-panel" data-entry-private-note-panel hidden>
          <span class="private-note-emblem" aria-hidden="true">P</span>
          <span><strong>Private note</strong><small data-entry-private-note-summary>Only you and rota managers can see this.</small></span>
          <div class="entry-private-note-actions">
            <button class="reply-count-control" type="button" data-open-private-note-replies aria-label="Open private note replies" aria-haspopup="dialog" title="Private note replies" hidden><?php require __DIR__ . '/_reply-symbol.php'; ?><strong>0</strong></button>
            <button class="button ghost small" type="button" data-open-private-note>Add private note</button>
          </div>
        </section>
        <?php if ($canWriteRota): ?><div class="entry-copy-actions"><button class="button ghost small" type="button" data-copy-entry>Copy this cell</button><button class="button ghost small" type="button" data-paste-entry>Paste copied cell</button><small data-entry-copy-status>Nothing copied yet</small></div><?php endif; ?>
      </div>
      <footer class="dialog-foot"><span class="rota-dialog-secondary"><button class="text-button danger-text" type="button" data-clear-entry>Clear this cell</button><?php if (($user['position'] ?? '') === 'Administrator'): ?><a class="text-button" href="<?= e(hub_url('/admin/reminders')) ?>" target="_blank" rel="noopener" data-entry-reminder>Set reminder</a><?php endif; ?></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" value="save"><span data-save-label>Save cell</span></button></footer>
    </form>
  </dialog>

  <dialog class="overlay-dialog small-dialog private-rota-note-dialog" data-private-note-dialog aria-labelledby="private-rota-note-title">
    <form method="dialog" data-private-note-form>
      <header class="dialog-head"><div><span class="dialog-kicker">PRIVATE ROTA NOTE</span><h2 id="private-rota-note-title">Private note</h2><p data-private-note-subtitle></p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
      <div class="dialog-body private-rota-note-body">
        <input type="hidden" name="staff_id"><input type="hidden" name="date">
        <div class="private-note-privacy"><span class="private-note-emblem" aria-hidden="true">P</span><span><strong>Kept between the employee and rota managers</strong><small>It is never shown to other colleagues or in the public rota activity feed.</small></span></div>
        <label class="stacked-field"><span>Note</span><textarea name="content" rows="7" maxlength="4000" placeholder="Add a private reminder or context for this date…" required></textarea><small><span data-private-note-count>0</span>/4000 characters</small></label>
        <small class="private-note-updated" data-private-note-updated hidden></small>
        <details class="private-note-replies" data-private-note-replies hidden>
          <summary class="reply-count-control" data-private-note-replies-toggle aria-label="Open private note replies"><?php require __DIR__ . '/_reply-symbol.php'; ?><strong>0</strong><span>Replies</span></summary>
          <div class="private-note-replies-body" id="private-note-replies-body">
            <div class="notice-reply-list private-note-reply-list" data-private-note-reply-list aria-label="Private note replies"></div>
            <p class="private-note-reply-status" data-private-note-reply-status role="status"></p>
            <button class="text-button" type="button" data-private-note-reply-retry hidden>Try again</button>
            <label class="stacked-field"><span>Your reply</span><textarea rows="3" maxlength="4000" data-private-note-reply-input placeholder="Reply privately to this note…"></textarea></label>
            <div class="private-note-reply-actions"><small>Only the employee and rota managers can see replies.</small><button class="button primary small" type="button" data-send-private-note-reply disabled>Send reply</button></div>
          </div>
        </details>
      </div>
      <footer class="dialog-foot"><button class="text-button danger-text" type="button" data-delete-private-note hidden>Delete note</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save private note</button></footer>
    </form>
  </dialog>

  <dialog class="overlay-dialog small-dialog day-note-dialog" data-day-note-dialog aria-labelledby="day-note-title">
    <form method="dialog" data-day-note-form>
      <header class="dialog-head"><div><span class="dialog-kicker" data-day-note-kicker>DAY SETTINGS</span><h2 id="day-note-title" data-day-note-title>Day settings</h2><p data-day-note-description>Mark a Bank Holiday, colour the date, and add information for the whole team.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
      <div class="dialog-body day-settings-body">
        <input type="hidden" name="date"><input type="hidden" name="row_id" value="">
        <?php require __DIR__ . '/_repeat-scope.php'; ?>
        <label class="switch-card bank-holiday-switch"><input name="bank_holiday" type="checkbox"><span class="switch-control"></span><span><strong>England Bank Holiday</strong><small>Marks this date for everyone on the rota</small></span></label>
        <label class="stacked-field" data-bank-holiday-title-wrap hidden><span>Holiday name</span><input name="bank_holiday_title" type="text" maxlength="160" placeholder="For example: Spring bank holiday" autocomplete="off"></label>
        <section class="day-colour-setting" data-day-colour-setting>
          <input type="hidden" name="background_color" value="">
          <div><span class="day-colour-swatch" data-day-colour-swatch aria-hidden="true"></span><span><strong data-day-colour-title>Custom day colour</strong><small data-day-colour-description>Tints this date’s header and rota column without covering shift colours.</small></span></div>
          <label class="day-colour-picker"><span>Pick colour</span><input type="color" value="#8ED8C8" data-day-colour-picker aria-label="Choose a custom colour for this day"><b data-day-colour-value>No colour set</b></label>
          <button class="text-button danger-text" type="button" data-clear-day-colour hidden>Remove colour</button>
        </section>
        <label class="stacked-field"><span>Daily note <em>Optional</em></span><textarea name="note" rows="5" maxlength="1000" placeholder="Add times, cover arrangements or reminders…"></textarea><small><span data-note-count>0</span>/1000 characters</small></label>
        <section class="day-note-range-setting" data-day-note-range-setting>
          <span class="day-note-range-icon" aria-hidden="true"><?= ERCHub\HubIcon::svg('arrows-left-right') ?></span>
          <span class="day-note-range-copy"><strong>Block entry</strong><small data-day-note-range-description>Show this one note across consecutive dates; each date keeps its own colour and holiday setting.</small></span>
          <label><span>Show through</span><input name="note_ends_on" type="date" required></label>
          <button class="button ghost small" type="button" data-day-note-single>One day</button>
          <small class="day-note-range-summary" data-day-note-range-summary>Single-day entry</small>
        </section>
        <?php $repeatScheduleContext = 'rota'; require __DIR__ . '/_repeat-schedule.php'; ?>
        <fieldset class="text-format-panel" data-text-format-scope="day">
          <legend>Daily note formatting</legend>
          <div class="text-format-controls">
            <div class="format-colour"><span>Text colour</span><span><input name="note_text_color" type="color" value="#7D6F4C" aria-label="Daily note text colour" data-text-colour><output data-day-note-colour-output>#7D6F4C</output></span></div>
            <label><span>Size</span><span class="pixel-input"><input name="note_font_size_px" data-rota-text-size="day" type="number" min="<?= $rotaTextSizeLimits['day']['min'] ?>" max="<?= $rotaTextSizeLimits['day']['max'] ?>" step="1" value="<?= $rotaTextSizeLimits['day']['default'] ?>" placeholder="Default"><b>px</b></span></label>
            <div class="format-toggle-group" role="group" aria-label="Daily note text style">
              <label title="Bold"><input name="note_bold" type="checkbox"><span><b>B</b></span></label>
              <label title="Italic"><input name="note_italic" type="checkbox"><span><i>I</i></span></label>
              <label title="Underline"><input name="note_underline" type="checkbox"><span><u>U</u></span></label>
            </div>
            <label><span>Alignment</span><select name="note_align"><option value="left">Left</option><option value="center" selected>Centre</option><option value="right">Right</option></select></label>
          </div>
          <div class="text-format-preview day-note-format-preview" data-day-note-preview>Daily note preview</div>
        </fieldset>
        <?php if (($user['position'] ?? '') !== 'Observer' || in_array('event_calendar', $user['observer_modules'] ?? [], true)): ?>
        <details class="rota-calendar-settings" data-rota-calendar-settings><summary>Calendar events <i class="ui-chevron" aria-hidden="true"></i></summary><div><p>Link shared events without replacing this day’s notes. Event changes stay synchronised.</p><div data-rota-calendar-list></div><nav><a class="button ghost small" data-rota-calendar-browse href="<?= e(hub_url('/tools/event-calendar')) ?>" target="_blank" rel="noopener">Open calendar ↗</a><a class="button ghost small" data-rota-calendar-new href="<?= e(hub_url('/tools/event-calendar?new=1')) ?>" target="_blank" rel="noopener" hidden>New event +</a></nav></div></details>
        <?php endif; ?>
      </div>
      <footer class="dialog-foot"><span class="rota-dialog-secondary"><button class="text-button danger-text" type="button" data-clear-note>Clear note</button><?php if (($user['position'] ?? '') === 'Administrator'): ?><a class="text-button" href="<?= e(hub_url('/admin/reminders')) ?>" target="_blank" rel="noopener" data-day-reminder>Set reminder</a><?php endif; ?></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" value="save">Save day</button></footer>
    </form>
  </dialog>

  <dialog class="overlay-dialog publish-dialog" data-publish-dialog aria-labelledby="publish-title">
    <form method="dialog" data-publish-form>
      <header class="dialog-head"><div><span class="dialog-kicker">MONTH SETTINGS</span><h2 id="publish-title">Publish the rota</h2><p>Control its status and add a message above the month.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
      <div class="dialog-body">
        <fieldset class="status-choice"><legend>Rota status</legend><label><input type="radio" name="status" value="draft"><span><i class="draft-dot"></i><strong>Draft</strong><small>Still being prepared</small></span></label><label><input type="radio" name="status" value="published"><span><i class="published-dot"></i><strong>Published</strong><small>Ready for the whole team</small></span></label></fieldset>
        <label class="stacked-field"><span>Message for the team <em>Optional</em></span><textarea name="announcement" rows="4" maxlength="1000" placeholder="For example: Please check your shifts and confirm any swaps."></textarea></label>
      </div>
      <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" value="save">Save month</button></footer>
    </form>
  </dialog>

  <?php if ($user['can_edit_rota']): ?>
  <dialog class="overlay-dialog shift-type-dialog" data-shift-type-dialog aria-labelledby="shift-type-title">
    <div class="shift-type-dialog-shell">
      <header class="dialog-head">
        <div><span class="dialog-kicker">ROTA KEY</span><h2 id="shift-type-title">Manage shift types</h2><p>Control the choices, colours and totals used throughout the rota.</p></div>
        <button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button>
      </header>
      <div class="shift-type-dialog-body">
        <section class="shift-type-list-panel">
          <div class="shift-type-list-head"><div><strong>Current Rota Key</strong><small>Select a type to edit it</small></div><button class="button ghost small" type="button" data-new-shift-type><span>＋</span> Add type</button></div>
          <div class="shift-type-list" data-shift-type-list></div>
        </section>
        <section class="shift-type-editor-panel">
          <form data-shift-type-form>
            <input type="hidden" name="id">
            <div class="shift-type-editor-heading"><span class="dialog-kicker" data-shift-type-form-kicker>ADD SHIFT TYPE</span><h3 data-shift-type-form-title>Create a new choice</h3></div>
            <div class="form-grid two-columns shift-type-fields">
              <label><span>Code</span><input name="code" type="text" maxlength="12" placeholder="e.g. WFH" autocomplete="off" required><small>Letters and numbers only</small></label>
              <label><span>Name</span><input name="name" type="text" maxlength="80" placeholder="e.g. Working from home" autocomplete="off" required><small>Shown in the Rota Key</small></label>
              <label><span>Effect on the rota</span><select name="rota_effect" required><option value="none">No coverage total</option><option value="day">Days on duty</option><option value="night">Nights on duty</option><option value="leave">Approved leave</option><option value="vacancy">Vacant</option></select><small data-shift-effect-help>Visible on the Rota without changing coverage totals.</small></label>
              <label><span>Display order</span><input name="sort_order" type="number" min="0" max="32000" step="1" required><small>Lower numbers appear first</small></label>
              <label class="colour-field"><span>Background colour</span><span class="colour-control"><input name="color" type="color" value="#DCE7F4"><output data-shift-colour-output>#DCE7F4</output></span></label>
              <label class="colour-field"><span>Text colour</span><span class="colour-control"><input name="text_color" type="color" value="#14263B"><output data-shift-text-colour-output>#14263B</output></span></label>
            </div>
            <div class="shift-type-preview-shell"><span>Live preview</span><div class="shift-type-preview" data-shift-type-preview><strong>CODE</strong><small>Shift type name</small></div></div>
            <footer class="shift-type-editor-actions"><button class="text-button danger-text" type="button" data-delete-shift-type hidden>Delete shift type</button><span></span><button class="button primary" type="submit" data-save-shift-type>Save shift type</button></footer>
          </form>
        </section>
      </div>
    </div>
  </dialog>
  <?php endif; ?>

  <dialog class="overlay-dialog staff-dialog" data-staff-dialog aria-labelledby="staff-title">
    <div class="staff-dialog-shell">
      <header class="dialog-head"><div><span class="dialog-kicker">ROTA POSITIONS</span><h2 id="staff-title">Manage people &amp; positions</h2><p>Move people, add temporary cover, keep vacancies, or reorder the rota.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
      <div class="staff-dialog-columns">
        <section class="staff-list-panel">
          <details class="staff-vacancy-creator" data-vacant-position-creator>
            <summary class="staff-list-head" aria-label="Add Vacant Position"><span class="staff-list-heading"><strong>Rota Positions</strong><small>Drag to reorder · temporary staff stay at the bottom</small></span><span class="staff-add-position-toggle" title="Add Vacant Position" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg></span></summary>
            <div class="staff-vacancy-body" id="rota-new-vacancy">
              <form class="staff-vacancy-form form-grid no-margin" data-add-vacant-position-form>
                <div class="staff-vacancy-title"><span aria-hidden="true">XX</span><div><strong>New Vacant Position</strong><small>Add an empty row to fill later.</small></div></div>
                <div class="staff-vacancy-fields"><label><span>Team Label</span><input name="team_label" type="text" maxlength="100" value="ERC team" placeholder="e.g. Response team"></label><label><span>Position Starts On</span><input name="position_starts_on" type="date" required></label></div>
                <div class="staff-vacancy-actions"><button class="button ghost" type="button" data-cancel-vacant-position>Cancel</button><button class="button primary" type="submit">Create Position</button></div>
              </form>
            </div>
          </details>
          <div class="sortable-staff-list" data-sortable-staff></div>
        </section>
        <section class="staff-add-panel"><span class="dialog-kicker">ADD A PERSON</span><h3>Who should appear?</h3><div class="add-method-tabs<?= empty($rotaTemporaryEnabled) ? ' no-temporary' : '' ?>" role="group" aria-label="New Rota Person Type"><button class="active" type="button" data-add-tab="account" aria-pressed="true">ERC Account</button><button type="button" data-add-tab="custom" aria-pressed="false">Rota Only</button><button type="button" data-add-tab="temporary" aria-pressed="false" <?= empty($rotaTemporaryEnabled) ? 'hidden' : '' ?>>Temporary</button></div>
          <form data-add-staff-form>
            <div class="temporary-person-fields" data-temporary-person-fields hidden>
              <label><span>Reuse previous staff</span><select name="reuse_staff_id" data-temporary-reuse><option value="">New temporary person</option></select><small data-temporary-catalog-status>Previous cover staff will appear here, including those from earlier months.</small></label>
              <aside class="temporary-reuse-card" data-temporary-reuse-card hidden><div><strong data-temporary-reuse-name></strong><small data-temporary-reuse-periods></small></div><button class="button ghost" type="button" data-edit-reused-temporary aria-label="Edit selected temporary staff">✎ Edit details</button></aside>
              <button class="text-link" type="button" data-refresh-temporary-staff hidden>Retry loading previous staff</button>
            </div>
            <label data-account-field><span>Existing account</span><select name="user_id"><option value="">Choose an active account…</option><?php foreach ($accounts as $account): ?><?php if ($account['active']): ?><option value="<?= e($account['id']) ?>" data-account-name="<?= e($account['display_name']) ?>" <?= !empty($account['on_rota']) ? 'disabled' : '' ?>><?= e($account['display_name']) ?> · <?= e($account['username']) ?><?= !empty($account['on_rota']) ? ' · Already on rota' : '' ?></option><?php endif; ?><?php endforeach; ?></select></label>
            <label data-custom-field hidden><span>Display name</span><input name="display_name" type="text" maxlength="255" placeholder="Person’s name" autocomplete="off"></label>
            <label><span>Team label</span><input name="team_label" type="text" maxlength="100" value="ERC team" placeholder="e.g. Response team"></label>
            <label class="stacked-field" data-temporary-description-field hidden><span>Description <em>Optional</em></span><textarea name="description" maxlength="1000" rows="2" placeholder="Help identify this person for future cover, e.g. role or location"></textarea></label>
            <div class="temporary-duplicate-hint" data-temporary-duplicate hidden><p>Temporary staff with this name already exist. Select them above to reuse their rota history.</p><label><input name="different_person" type="checkbox"><span>This is a different person with the same name</span></label><small>Add a description if this is a different person.</small></div>
            <label data-position-start-field><span>Position starts on</span><input name="position_starts_on" type="date" required><small>The new rota line will not appear before this date.</small></label>
            <div class="temporary-staff-fields" data-temporary-fields hidden>
              <div class="temporary-date-fields"><label><span>From</span><input name="starts_on" type="date"></label><label><span>Through</span><input name="ends_on" type="date"></label></div>
              <div class="temporary-shift-heading"><strong>Choose working shifts</strong><small>Tap D for a day or N for a night. Tap it again to clear.</small></div>
              <div class="temporary-shift-grid" data-temporary-shift-grid role="group" aria-label="Temporary day and night shifts"></div>
              <small class="temporary-shift-summary" data-temporary-shift-summary>Choose a period to plan shifts.</small>
            </div>
            <button class="button primary full-button" type="submit"><span>＋</span> <span data-add-staff-label>Add to rota</span></button>
          </form>
          <div class="staff-tip"><span>i</span><p data-add-staff-tip>Rota-only people do not get a login. Link an ERC account when the person needs to sign in.</p></div>
        </section>
      </div>
    </div>
  </dialog>

  <?php if ($user['can_edit_rota']): ?>
  <dialog class="overlay-dialog small-dialog position-dialog" data-vacate-position-dialog aria-labelledby="vacate-position-title">
    <form method="dialog" data-vacate-position-form>
      <header class="dialog-head"><div><span class="dialog-kicker">ROTA POSITION</span><h2 id="vacate-position-title">Make this position vacant</h2><p data-vacate-position-person></p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
      <div class="dialog-body position-dialog-body">
        <input type="hidden" name="staff_id">
        <label class="stacked-field"><span>Vacant from</span><input type="date" name="effective_date" required><small>Dates before this stay unchanged. Open the relevant rota month to make a historical correction.</small></label>
        <label class="stacked-field"><span>Vacant until <em>optional</em></span><input type="date" name="vacant_until"><small>Set an end date to keep this person's later rota intact. Leave blank for an ongoing vacancy; existing later position changes are always kept.</small></label>
        <aside class="position-change-preview danger"><span>XX</span><p><strong>The rota line stays; its occupant changes.</strong><span data-vacate-position-preview></span></p></aside>
      </div>
      <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button danger" type="submit">Make position vacant</button></footer>
    </form>
  </dialog>

  <dialog class="overlay-dialog position-dialog" data-fill-position-dialog aria-labelledby="fill-position-title">
    <form method="dialog" data-fill-position-form>
      <header class="dialog-head"><div><span class="dialog-kicker">ROTA POSITION</span><h2 id="fill-position-title">Fill this position</h2><p>Choose rota staff or a Hub account. Earlier position history is kept.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
      <div class="dialog-body position-dialog-body">
        <input type="hidden" name="target_staff_id">
        <div class="form-grid no-margin">
          <label><span>Choose from</span><select name="source_type"><option value="rota">Rota Staff</option><option value="account">Accounts</option></select></label>
        </div>
        <div class="form-grid two-columns no-margin">
          <label data-position-rota-field><span>Person to move</span><select name="source_staff_id" required></select><small>Their existing rota line becomes vacant.</small></label>
          <label data-position-account-field hidden><span>Account</span><select name="user_id" disabled></select><small>Automatically links this position to the account. Existing rota staff are reused.</small></label>
          <label><span>Fill from</span><input type="date" name="effective_date" required><small>Starts on this exact day; earlier position history stays unchanged.</small></label>
        </div>
        <label class="switch-card position-live-switch"><input name="make_live" type="checkbox" checked><span class="switch-control"></span><span><strong>Make the new position live</strong><small>Convert its day and night position-to-fill cells into actual day and night shifts.</small></span></label>
        <aside class="position-change-preview"><span>↔</span><p><strong data-position-move-summary>Move into this vacant position</strong><span data-position-move-help>The person moves to this rota line. Their former line becomes one vacant position.</span></p></aside>
      </div>
      <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-fill-position-submit>Move person</button></footer>
    </form>
  </dialog>
  <?php endif; ?>

  <?php if (!empty($canViewRotaStats)) require __DIR__ . '/_rota-stats.php'; ?>

  <div class="context-menu" data-rota-context hidden role="menu" aria-label="Rota quick actions"><div data-context-heading></div><div class="context-shifts" data-context-shifts></div><button type="button" data-context-copy><span><?= ERCHub\HubIcon::svg('copy') ?></span>Copy cell</button><button type="button" data-context-paste><span><?= ERCHub\HubIcon::svg('clipboard') ?></span>Paste copied cell</button><button type="button" data-context-private-note><span class="private-note-context-mark">P</span>Private note</button><button type="button" data-context-details><span>✎</span>Edit full details</button><?php if (($user['position'] ?? '') === 'Administrator'): ?><button type="button" data-context-reminder><span><?= ERCHub\HubIcon::module('admin-reminders') ?></span>Set reminder</button><?php endif; ?><button class="danger-text" type="button" data-context-clear><span>×</span>Clear cell</button></div>
  <?php if ($user['can_edit_rota']): ?>
    <div class="context-menu rota-note-resize-menu" data-note-resize-menu hidden role="menu" aria-label="Row height options">
      <div data-note-resize-heading></div>
      <button type="button" role="menuitem" data-note-resize-for-all>Resize for all</button>
    </div>
  <?php endif; ?>
  <div class="hover-card" data-hover-card hidden></div>
</div>
