<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$reminderState = is_array($reminderData ?? null) ? $reminderData : [
    'users' => [], 'schedules' => [], 'timezone' => 'Europe/London',
];
$reminderJson = json_encode(
    $reminderState,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
);
?>
<div class="page-content admin-reminders-page" data-reminders-root>
  <template data-reminders-state><?= e($reminderJson) ?></template>
  <nav class="admin-breadcrumbs" aria-label="Admin location">
    <a href="<?= e(hub_url('/admin')) ?>">Admin</a><?= ERCHub\HubIcon::svg('caret-right') ?>
    <strong>Accounts</strong><?= ERCHub\HubIcon::svg('caret-right') ?><em>Reminders</em>
  </nav>

  <section class="page-intro">
    <div><span class="status-pill"><i></i>Administrator only</span><h2>Custom notifications</h2><p>Send a personal reminder into a colleague’s normal notification inbox.</p></div>
    <span class="reminders-timezone">Times shown in <?= e(str_replace('_', ' ', $reminderState['timezone'])) ?></span>
  </section>

  <div class="reminders-workspace">
    <section class="panel reminders-compose">
      <header class="reminders-panel-head"><span class="eyebrow">PERSONAL DELIVERY</span><h3 data-reminder-form-title>Schedule a reminder</h3><p>Choose the recipients and dates on which the reminder should appear. To link a shift or day setting, start from its <a href="<?= e(hub_url('/rota')) ?>">rota</a> details.</p></header>
      <form data-reminder-form>
        <input type="hidden" name="id" value="">
        <input type="hidden" name="source_date" value=""><input type="hidden" name="source_staff_id" value="">
        <div class="reminders-rota-source" data-reminder-source hidden>
          <span class="reminders-rota-source-icon"><?= ERCHub\HubIcon::svg('calendar-dots') ?></span>
          <span><strong data-reminder-source-label></strong><small data-reminder-source-description></small></span>
          <a href="<?= e(hub_url('/rota')) ?>" data-reminder-source-link target="_blank" rel="noopener">View rota <?= ERCHub\HubIcon::svg('arrow-up-right') ?></a>
          <button type="button" data-reminder-source-remove aria-label="Remove rota link" title="Remove rota link"><?= ERCHub\HubIcon::svg('x') ?></button>
        </div>
        <section class="reminders-recipient-editor" aria-label="Reminder recipients">
          <strong>Send to</strong>
          <div class="reminders-recipient-lines" data-reminder-recipient-lines></div>
          <button class="inline-add-line" type="button" data-reminder-add-recipient><?= ERCHub\HubIcon::svg('plus') ?> Add another recipient</button>
        </section>
        <label class="stacked-field">Heading <small data-reminder-title-help>Optional · defaults to “Reminder”</small>
          <input name="title" type="text" maxlength="180" placeholder="Reminder">
        </label>
        <label class="stacked-field">Reminder text
          <textarea name="message" rows="5" maxlength="1000" required placeholder="Type the reminder your selected people will receive…"></textarea>
          <small><span data-reminder-character-count>0</span> / 1000 characters</small>
        </label>
        <div class="reminders-date-grid">
          <label class="stacked-field">First notification
            <input name="start_at_local" type="datetime-local" required>
          </label>
          <label class="stacked-field">Stop after
            <input name="end_on" type="date" required>
          </label>
        </div>
        <div class="reminders-frequency-grid">
          <label class="stacked-field">Frequency
            <select name="frequency" required>
              <option value="once">Once</option>
              <option value="daily">Daily</option>
              <option value="weekly">Weekly</option>
              <option value="monthly">Monthly</option>
              <option value="yearly">Yearly</option>
              <option value="every_n_days">Every N days</option>
            </select>
          </label>
          <label class="stacked-field" data-reminder-interval-field hidden>Repeat every (days)
            <input name="interval_days" type="number" min="2" max="365" step="1" value="2" disabled>
          </label>
        </div>
        <p class="reminders-help">The stop date is inclusive. Monthly and yearly repeats use the last day of the month if the scheduled day is missing. Reminders appear in the Hub’s notification bell and inbox. If deliveries are missed, the Hub sends one reminder when service resumes.</p>
        <footer class="reminders-form-actions">
          <button class="button ghost" type="button" data-reminder-clear>Clear</button>
          <button class="button primary" type="submit" data-reminder-submit><span data-reminder-submit-label>Schedule reminder</span><?= ERCHub\HubIcon::svg('arrow-right') ?></button>
        </footer>
      </form>
    </section>

    <section class="panel reminders-directory">
      <header class="reminders-panel-head"><span class="eyebrow">DELIVERY SCHEDULES</span><h3>Current reminders</h3><p>Active and paused reminders appear here. Use the status filter to review completed or cancelled schedules.</p></header>
      <div class="reminders-directory-tools">
        <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" data-reminders-search placeholder="Find a reminder or person" aria-label="Search reminders"></label>
        <label class="reminders-status-filter">Status <select data-reminders-filter><option value="open">Active and paused</option><option value="all">All statuses</option><option value="active">Active</option><option value="paused">Paused</option><option value="completed">Completed</option><option value="cancelled">Cancelled</option></select></label>
      </div>
      <div class="reminders-list" data-reminders-list></div>
    </section>
  </div>
</div>
