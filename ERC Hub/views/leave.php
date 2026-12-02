<?php
$balance = $leaveData['balance'];
$leaveYear = $leaveData['year'];
$leaveYears = $leaveData['years'] ?? [$leaveYear];
$replenishment = $leaveData['replenishment'] ?? null;
$requests = $leaveData['requests'];
$pending = array_values(array_filter($requests, static fn (array $item): bool => $item['status'] === 'pending'));
$tomorrow = (new DateTimeImmutable('tomorrow'))->format('Y-m-d');
$formatDays = static fn (float $days): string => rtrim(rtrim(number_format($days, 2), '0'), '.');
$hoursCanViewAll = ERCHub\HoursTrackerRepository::canViewAllBalances($user);
?>
<div class="page-content leave-page" data-live-module="leave" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <?php if(!empty($leaveData['employee_shift'])):$employeeShift=$leaveData['employee_shift'];?><div class="leave-employee-shift"><strong><?= e($employeeShift['label']) ?><?= $employeeShift['minutes_per_shift']?' · '.e($employeeShift['minutes_per_shift']/60).'h':'' ?></strong><span><?= $employeeShift['code']==='office'?'Weekends Are Not Deducted':($employeeShift['code']==='shift'?'Working Days on the Rota':'Existing Booking Rules') ?></span></div><?php endif;?>
  <section class="page-intro leave-intro">
    <div><h2 data-site-edit-key="leave.heading">Plan time away</h2><p data-site-edit-key="leave.introduction">Request leave • Track approvals • View remaining days</p><span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span></div>
    <div class="hero-actions"><?php if (!empty($user['can_review_leave'])): ?><a class="button ghost button-link" href="<?= e(hub_url('/admin?tab=leave')) ?>">Review requests <span>→</span></a><?php endif; ?><button class="button ghost hours-open-button" type="button" data-open-hours-tracker>Hours tracker <?php include __DIR__ . '/_hours-review-count.php'; ?></button><button class="button primary" type="button" data-open-leave-request>Request leave <span>+</span></button></div>
  </section>

  <section class="leave-balance-card panel">
    <div class="leave-balance-main">
      <span class="eyebrow">AVAILABLE TO REQUEST IN <?= e($leaveYear) ?></span>
      <strong><?= e($formatDays($balance['available_days'])) ?><small>days</small></strong>
      <p>Pending requests are reserved until a decision is made.</p>
      <form class="leave-year-picker" method="get" action="<?= e(hub_url('/leave')) ?>">
        <label>Leave year
          <select name="year">
            <?php foreach ($leaveYears as $yearOption): ?>
              <option value="<?= e($yearOption) ?>" <?= $yearOption === $leaveYear ? 'selected' : '' ?>><?= e($yearOption) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <button class="button small ghost" type="submit">View</button>
      </form>
    </div>
    <div class="leave-balance-breakdown compact-stats compact-stats-five">
      <?php $statCards = [
        ['tag' => 'span', 'attrs' => ['data-stat-cell' => ''], 'label' => 'Annual allowance', 'label_first' => true, 'value' => $formatDays($balance['allowance_days']), 'detail_tag' => 'small', 'detail_attrs' => ['data-leave-renewal' => ''],
          'detail' => $replenishment === null ? 'Renewal not scheduled' : ['text' => 'Renews', 'datetime' => substr($replenishment['run_at'], 0, 10), 'title' => $replenishment['run_at_label'], 'label' => (new DateTimeImmutable($replenishment['run_at']))->format('j M Y')]],
        ['tag' => 'span', 'attrs' => ['data-stat-cell' => ''], 'label' => 'Adjustments', 'label_first' => true, 'value' => ($balance['adjustment_days'] > 0 ? '+' : '') . $formatDays($balance['adjustment_days'])],
        ['tag' => 'span', 'attrs' => ['data-stat-cell' => ''], 'label' => 'Approved / used', 'label_first' => true, 'value' => $formatDays($balance['used_days'])],
        ['tag' => 'span', 'attrs' => ['data-stat-cell' => ''], 'label' => 'Pending', 'label_first' => true, 'value' => $formatDays($balance['pending_days'])],
        ['tag' => 'span', 'attrs' => ['data-stat-cell' => ''], 'label' => 'Balance before pending', 'label_first' => true, 'value' => $formatDays($balance['remaining_days'])],
      ]; include __DIR__ . '/_compact-stats.php'; ?>
    </div>
    <div class="leave-meter"><span style="--leave-used:<?= e($balance['allowance_days'] + $balance['adjustment_days'] > 0 ? min(100, (($balance['used_days'] + $balance['pending_days']) / ($balance['allowance_days'] + $balance['adjustment_days'])) * 100) : 100) ?>%"></span></div>
  </section>

  <?php if (!empty($leaveData['sick_leave'])): $sickLeave = $leaveData['sick_leave']; ?>
  <section class="panel sick-leave-summary" data-live-animate>
    <div><span class="eyebrow">SICK LEAVE</span><h3>Within Your Leave Renewal Period:</h3><p><?= e($sickLeave['label']) ?><?= !$sickLeave['uses_renewal_date'] ? ' · Calendar year (renewal not scheduled)' : '' ?></p></div>
    <div class="sick-leave-summary-actions"><button class="sick-leave-total" type="button" data-sick-leave-user="<?= e($user['id']) ?>" data-sick-leave-name="Your sick leave" aria-label="View your counted sick-leave days"><strong><?= e($sickLeave['used_days']) ?></strong><span>day<?= $sickLeave['used_days'] === 1 ? '' : 's' ?> used</span></button><?php if ($sickLeave['scheduled_days']): ?><span class="badge warning"><?= e($sickLeave['scheduled_days']) ?> scheduled</span><?php endif; ?><button class="button ghost small" type="button" data-sick-leave-user="<?= e($user['id']) ?>" data-sick-leave-name="Your sick leave">View days</button></div>
  </section>
  <?php endif; ?>

  <section class="panel leave-requests-panel">
    <div class="panel-head"><div><span class="eyebrow">REQUEST HISTORY</span><h3>Your leave requests</h3></div><span><?= e(count($pending)) ?> awaiting review</span></div>
    <div class="leave-request-list">
      <?php if ($requests === []): ?>
        <div class="empty-state test-empty"><span>◷</span><strong>No leave requests yet</strong><p>Choose Request leave to send your first request.</p></div>
      <?php endif; ?>
      <?php foreach ($requests as $request): ?>
        <?php $leaveStatusLabel = $request['status'] === 'conditional' ? 'Conditional approval' : ucwords(str_replace('_', ' ', $request['status'])); ?>
        <article class="leave-request-row <?= e($request['status']) ?>" data-leave-request="<?= e($request['id']) ?>">
          <span class="leave-date-block"><strong><?= e((new DateTimeImmutable($request['start_date']))->format('d')) ?></strong><small><?= e(strtoupper((new DateTimeImmutable($request['start_date']))->format('M'))) ?></small></span>
          <div><h3><?= e($request['date_summary']) ?></h3><?php include __DIR__ . '/_leave-rota-preview.php'; ?><p><?= e(count($request['periods'])) ?> date block<?= count($request['periods']) === 1 ? '' : 's' ?> · <?= e($formatDays($request['requested_days'])) ?> leave day<?= $request['requested_days'] === 1.0 ? '' : 's' ?><?php if ($request['booked_bank_holidays'] !== []): ?> · <?= e(count($request['booked_bank_holidays'])) ?> Bank Holiday<?= count($request['booked_bank_holidays']) === 1 ? '' : 's' ?> booked<?php endif; ?><?= $request['reason'] ? ' · ' . e($request['reason']) : '' ?></p>
            <span class="leave-request-balance"><?= e($request['leave_year']) ?> balance · <b><?= e($formatDays($request['balance_available_days'])) ?></b> days available · <?= e($formatDays($request['balance_remaining_days'])) ?> before reservations</span>
            <?php if (!empty($request['next_year_days'])): ?>
              <span class="leave-advance-badge">Allowance split · <?= e($formatDays($request['leave_year_days'])) ?> days from <?= e($request['leave_year']) ?> · <?= e($formatDays($request['next_year_days'])) ?> days from <?= e($request['leave_year'] + 1) ?></span>
            <?php endif; ?>
            <?php if ($request['supervisor_note']): ?><small class="review-note"><?= $request['status'] === 'conditional' ? 'Conditions' : 'Reviewer note' ?>: <?= e($request['supervisor_note']) ?></small><?php endif; ?><?php if ($request['status'] === 'conditional'): ?><div class="conditional-leave-actions"><button class="button primary small" type="button" data-leave-condition-response="accept" data-request-id="<?= e($request['id']) ?>">Accept conditions</button><button class="button ghost small" type="button" data-leave-condition-response="decline" data-request-id="<?= e($request['id']) ?>">Decline</button></div><?php endif; ?>
          </div>
          <span class="leave-status <?= e($request['status']) ?>"><?= e($leaveStatusLabel) ?></span>
          <span class="rota-link-state <?= $request['rota_linked'] ? 'linked' : '' ?>"><?= $request['rota_linked'] ? 'Rota linked' : 'No rota link' ?></span>
          <?php if ($request['status'] === 'pending'): ?><button class="text-button danger-text" type="button" data-withdraw-leave="<?= e($request['id']) ?>">Withdraw</button><?php else: ?><span></span><?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
  </section>

  <div class="leave-help-grid">
    <article class="panel"><span>1</span><div><strong>Bank Holidays are your choice</strong><p>If your dates include a Bank Holiday, you will be asked whether it should use leave or be treated as a free day.</p></div></article>
    <article class="panel"><span>2</span><div><strong>Approval updates the rota</strong><p>If your user account is linked to rota staff, approved dates become confirmed Leave cells immediately.</p></div></article>
    <article class="panel"><span>3</span><div><strong>Safe cancellations</strong><p>An administrator can cancel approved leave, return the balance and restore the previous rota entries.</p></div></article>
  </div>
</div>

<dialog class="overlay-dialog leave-request-dialog" data-leave-dialog aria-labelledby="leave-dialog-title">
  <form data-leave-form>
    <header class="dialog-head"><div><span class="dialog-kicker">NEW LEAVE REQUEST</span><h2 id="leave-dialog-title">Choose your date blocks</h2><p>Separate periods are kept together as one request and one approval.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body">
      <div class="leave-period-list" data-leave-period-list data-default-date="<?= e($tomorrow) ?>">
        <section class="leave-period" data-leave-period>
          <header><strong>Date block <span data-period-number>1</span></strong><button class="text-button danger-text" type="button" data-remove-period hidden>Remove</button></header>
          <div class="form-grid two-columns no-margin"><label>First day<input type="date" min="<?= e(date('Y-m-d')) ?>" value="<?= e($tomorrow) ?>" data-period-start required></label><label>Last day<input type="date" min="<?= e(date('Y-m-d')) ?>" value="<?= e($tomorrow) ?>" data-period-end required></label></div>
        </section>
      </div>
      <button class="button ghost add-leave-period" type="button" data-add-period>Add another date block <span>+</span></button>
      <label class="stacked-field leave-reason-field">Reason or note <em>optional</em><textarea name="reason" maxlength="1000" placeholder="Add anything the reviewer should know"></textarea></label>
      <aside class="form-information"><span>i</span><p>All blocks must be in the same leave year and cannot overlap. Weekend days are included. If a block contains a Bank Holiday, you will choose whether to book it before the request is sent.</p></aside>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Send request</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog small-dialog bank-holiday-booking-dialog" data-bank-holiday-dialog aria-labelledby="bank-holiday-dialog-title">
  <form data-bank-holiday-form>
    <header class="dialog-head"><div><span class="dialog-kicker">BANK HOLIDAY CHECK</span><h2 id="bank-holiday-dialog-title">Which holidays use leave?</h2><p>Your date blocks contain one or more company Bank Holidays.</p></div><button class="dialog-close" type="button" data-bank-holiday-cancel aria-label="Back to dates">×</button></header>
    <div class="dialog-body">
      <aside class="bank-holiday-policy-note"><span>BH</span><p><strong>Selected means booked leave.</strong> Leave each holiday selected when it should deduct one day and update the rota. Untick it when the company is granting that day free.</p></aside>
      <div class="leave-shift-review-label" data-leave-shift-label hidden></div>
      <div class="leave-shift-review" data-leave-shift-breakdown hidden></div>
      <div class="bank-holiday-booking-list" data-bank-holiday-options></div>
      <p class="bank-holiday-booking-summary" data-bank-holiday-summary></p>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-bank-holiday-cancel>Back to dates</button><button class="button primary" type="submit">Continue request</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog small-dialog leave-advance-dialog" data-leave-advance-dialog aria-labelledby="leave-advance-title">
  <form method="dialog" data-leave-advance-form>
    <header class="dialog-head">
      <div><span class="dialog-kicker">LEAVE ALLOWANCE</span><h2 id="leave-advance-title">Use next year’s leave?</h2><p>This request will use your next renewal leave allotment balance. Do you wish to continue?</p></div>
      <button class="dialog-close" type="button" data-dialog-close aria-label="Back to dates">×</button>
    </header>
    <div class="dialog-body leave-advance-body">
      <p class="leave-advance-summary" data-leave-advance-summary></p>
      <fieldset class="leave-advance-options">
        <legend>Choose an allowance</legend>
        <label><input type="radio" name="leave_allowance" value="regular" checked><span data-leave-advance-regular>Use this year only</span></label>
        <label><input type="radio" name="leave_allowance" value="advance"><span data-leave-advance-option>Use next year for the extra days</span></label>
      </fieldset>
    </div>
    <footer class="dialog-foot">
      <span></span><span></span>
      <button class="button ghost" type="button" data-dialog-close>Back to dates</button>
      <button class="button primary" type="submit" value="advance" disabled>Continue request</button>
    </footer>
  </form>
</dialog>

<dialog class="overlay-dialog hours-tracker-dialog" data-hours-dialog data-user-id="<?= e($user['id']) ?>" aria-labelledby="hours-tracker-title">
  <div class="hours-tracker-shell">
    <header class="dialog-head"><div><span class="dialog-kicker">TIME OWED &amp; TIME RETURNED</span><h2 id="hours-tracker-title">Hours tracker</h2><p>A clear record of who owes time, and when that time is taken back.</p></div><svg class="hours-head-clock" viewBox="0 0 100 100" fill="none" stroke="currentColor" aria-hidden="true"><circle cx="50" cy="50" r="43"/><circle cx="50" cy="50" r="36" stroke-dasharray="1 18" stroke-linecap="round" stroke-width="3"/><path d="M50 25v25l18 11" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/><circle cx="50" cy="50" r="3" fill="currentColor"/></svg><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <nav class="hours-tracker-tabs" aria-label="Hours tracker sections">
      <button type="button" class="is-active" data-hours-tab="mine" aria-selected="true">My hours</button>
      <?php if (($user['position'] ?? '') === 'Administrator'): ?>
        <button type="button" data-hours-tab="review" aria-selected="false">Approvals <?php include __DIR__ . '/_hours-review-count.php'; ?></button>
        <button type="button" data-hours-tab="adjust" aria-selected="false">Adjust balances</button>
        <button type="button" data-hours-tab="audit" aria-selected="false">Audit Log</button>
      <?php endif; ?>
      <?php if ($hoursCanViewAll): ?>
        <button type="button" data-hours-tab="scheduled" aria-selected="false">Scheduled</button>
        <button type="button" data-hours-tab="all" aria-selected="false">All Balances</button>
      <?php endif; ?>
    </nav>
    <div class="dialog-body hours-tracker-body">
      <p class="hours-tracker-loading" data-hours-loading role="status">Loading tracked hours…</p>
      <section data-hours-panel="mine" hidden>
        <div class="hours-tracker-subtabs" role="tablist" aria-label="My Hours Relationships" data-hours-mine-tabs><button type="button" id="hours-peers-tab" role="tab" data-hours-mine-tab="peers" aria-selected="true" aria-controls="hours-mine-content">Peers</button><button type="button" id="hours-company-tab" role="tab" data-hours-mine-tab="company" aria-selected="false" aria-controls="hours-mine-content" tabindex="-1">Company</button></div>
        <div id="hours-mine-content" role="tabpanel" aria-labelledby="hours-peers-tab" data-hours-mine-content>
        <div class="hours-balance-heading"><span class="hours-now-label">Balance now</span><small>Approved hours only · pending and future entries are not included<span data-hours-shift-basis></span></small><button class="button ghost small hours-record-shortcut" type="button" data-hours-record>+ Record a change</button></div>
        <div class="hours-tracker-overview compact-stats compact-stats-two"><?php $statCards = [
          ['key' => 'owed_to_me', 'class' => 'hours-summary-credit', 'icon_name' => 'arrow-circle-down', 'label' => 'Hours owed to you', 'label_first' => true, 'value' => '0h', 'value_attrs' => ['data-hours-owed-to-me' => ''], 'detail' => 'Time the company or colleagues still owe you'],
          ['key' => 'i_owe', 'class' => 'hours-summary-debt', 'icon_name' => 'arrow-circle-up', 'label' => 'Hours you owe back', 'label_first' => true, 'value' => '0h', 'value_attrs' => ['data-hours-i-owe' => ''], 'detail' => 'Time you still owe the company or colleagues'],
        ]; include __DIR__ . '/_compact-stats.php'; ?></div>
        <details class="hours-reading-guide" data-hours-guide><summary>How to read your hours <i class="ui-chevron" aria-hidden="true"></i></summary><div class="hours-reading-guide-body"><p><strong>A balance is what is still owed.</strong> An entry records a change to that balance. Approval is a separate step, not an indication that hours are being added.</p><div class="hours-guide-key"><span class="hours-addition"><b>+ Hours added</b>More time is owed</span><span class="hours-reduction"><b>− Hours used / repaid</b>Less time is owed</span></div><div class="hours-guide-example"><strong>Example: taking time back from the company</strong><div><span>Company owes you <b>6h</b></span><i aria-hidden="true">→</i><span>You take back <b>3h</b></span><i aria-hidden="true">→</i><span>Company still owes you <b>3h</b></span></div><small>The entry is −3h. It does not earn another 3h.</small></div><p>Only approved entries whose effective date has arrived count now. Corrections and Rota deductions can take a balance below zero; that reverses who owes whom.</p></div></details>
        <div class="hours-tracker-columns">
          <section class="hours-tracker-balances"><div class="hours-section-title"><span class="eyebrow">STILL OWED</span><h3 data-hours-balances-title>Your Peer Balances</h3><p>These are balances, not hours being added.</p></div><div data-hours-balances></div></section>
          <form class="hours-tracker-form" data-hours-form>
            <div class="hours-section-title"><span class="eyebrow">RECORD A CHANGE</span><h3>What would you like to record?</h3></div>
            <fieldset class="hours-entry-choice"><legend class="sr-only">Type of hours entry</legend><label class="hours-addition"><input type="radio" name="entry_type" value="earned" checked required><span aria-hidden="true" class="hours-choice-sign">+</span><span><strong>More time owed</strong><small>Add hours to a balance</small></span></label><label class="hours-reduction"><input type="radio" name="entry_type" value="repaid" required><span aria-hidden="true" class="hours-choice-sign">−</span><span><strong>Time taken / paid back</strong><small>Use or repay hours already owed</small></span></label></fieldset>
            <div class="form-grid two-columns"><label>Who owes the time?<select name="relationship" required><option value="colleague_owes_me">A colleague owes me</option><option value="i_owe_colleague">I owe a colleague</option><option value="company_owes_me">The company owes me</option></select></label><label data-hours-colleague-field>Which colleague?<select name="counterparty_id" data-hours-people required><option value="">Choose a person</option></select></label></div>
            <div class="hours-duration-fields"><label>Hours<input type="number" name="hours" min="0" max="1000" step="1" value="0" required></label><label>Minutes<input type="number" name="minutes" min="0" max="59" step="1" value="0" required></label><label>Counts from<input type="date" name="occurred_on" value="<?= e(date('Y-m-d')) ?>" required><small>The date this change should count</small></label></div>
            <label class="stacked-field hours-tracker-note">What was this for?<textarea name="note" maxlength="1000" placeholder="For example, covered a colleague's evening shift" required></textarea></label>
            <aside class="hours-impact-preview" data-hours-preview role="status" aria-live="polite" aria-atomic="true"></aside>
            <div class="hours-tracker-submit"><small>Administrator approval is required. Future dates apply on that date.</small><button class="button primary" type="submit">Submit for approval</button></div>
          </form>
        </div>
        <section class="hours-tracker-activity"><div class="hours-section-title"><span class="eyebrow">HISTORY OF CHANGES</span><h3 data-hours-entries-title>Peer Entries</h3><p><span class="hours-addition">+ Added</span> · <span class="hours-reduction">− Used / repaid</span> · A change is not your remaining balance.</p></div><div class="hours-all-balances-groups" data-hours-entries></div></section>
        </div>
      </section>
      <?php if (($user['position'] ?? '') === 'Administrator'): ?>
        <section data-hours-panel="review" hidden>
          <div class="hours-tracker-subtabs" role="tablist" aria-label="Approvals">
            <button type="button" id="hours-approval-queue-tab" role="tab" data-hours-approval-tab="queue" aria-controls="hours-approval-queue" aria-selected="true">Awaiting Approval</button>
            <button type="button" id="hours-approval-audit-tab" role="tab" data-hours-approval-tab="audit" aria-controls="hours-approval-audit" aria-selected="false" tabindex="-1">Audit Log</button>
          </div>
          <section id="hours-approval-queue" role="tabpanel" aria-labelledby="hours-approval-queue-tab" data-hours-approval-panel="queue">
            <div class="hours-section-title"><span class="eyebrow">ADMINISTRATOR REVIEW</span><h3>Entries awaiting approval</h3><div class="hours-change-legend"><span class="hours-addition">+ Adds hours</span><span class="hours-reduction">− Uses / repays hours</span><small>Not counted until approved.</small></div></div>
            <div data-hours-review-list></div>
          </section>
          <section id="hours-approval-audit" role="tabpanel" aria-labelledby="hours-approval-audit-tab" data-hours-approval-panel="audit" hidden>
            <div class="hours-approval-audit-list" data-hours-approval-audit-list></div>
            <p class="hours-tracker-empty" data-hours-approval-status role="status" hidden></p>
            <button class="button ghost small hours-approval-older" type="button" data-hours-approval-older hidden>Load Older Decisions</button>
          </section>
        </section>
      <?php endif; ?>
      <?php if (($user['position'] ?? '') === 'Administrator'): ?>
        <section class="hours-tracker-admin-panel" data-hours-panel="adjust" hidden>
          <form class="hours-tracker-form" data-hours-adjust-form>
            <div class="hours-section-title"><span class="eyebrow">ADMINISTRATOR CORRECTION</span><h3>Adjust hours owed</h3><p>Corrections take effect on the selected date and remain visible in the ledger with your reason.</p></div>
            <div class="form-grid two-columns no-margin"><label>Person<select name="creditor_user_id" data-hours-adjust-creditor required><option value="">Choose a person</option></select></label><label>Company / colleague<select name="debtor_user_id" data-hours-adjust-debtor><option value="">Company</option></select></label></div>
            <div class="hours-current-balance">Currently owed for this pair: <strong data-hours-current-balance>0h</strong></div>
            <div class="form-grid two-columns"><label>Adjustment<select name="direction" required><option value="add">Increase hours owed</option><option value="remove">Reduce hours owed</option></select></label><label>Effective date<input type="date" name="occurred_on" value="<?= e(date('Y-m-d')) ?>" required></label></div>
            <div class="form-grid two-columns"><label>Hours<input type="number" name="hours" min="0" max="999" step="1" value="0" required></label><label>Minutes<input type="number" name="minutes" min="0" max="59" step="1" value="0" required></label></div>
            <label class="stacked-field hours-tracker-note">Reason for adjustment<textarea name="reason" maxlength="1000" placeholder="Explain what is being corrected" required></textarea></label>
            <aside class="hours-impact-preview" data-hours-adjust-preview role="status" aria-live="polite" aria-atomic="true"></aside>
            <div class="hours-tracker-submit"><small>Below zero, the selected person owes the company or colleague.</small><button class="button primary" type="submit">Apply adjustment</button></div>
          </form>
        </section>
        <section class="hours-tracker-activity" data-hours-panel="audit" hidden>
          <div class="hours-tracker-subtabs" role="tablist" aria-label="Audit Log sources">
            <button type="button" id="hours-audit-tracker-tab" role="tab" data-hours-audit-tab="tracker" aria-selected="true" aria-controls="hours-audit-tracker">In Hours Tracker</button>
            <button type="button" id="hours-audit-rota-tab" role="tab" data-hours-audit-tab="rota" aria-selected="false" aria-controls="hours-audit-rota" tabindex="-1">In Rota</button>
          </div>
          <section id="hours-audit-tracker" role="tabpanel" aria-labelledby="hours-audit-tracker-tab" data-hours-audit-panel="tracker" tabindex="0"></section>
          <section id="hours-audit-rota" role="tabpanel" aria-labelledby="hours-audit-rota-tab" data-hours-audit-panel="rota" tabindex="0" hidden></section>
        </section>
      <?php endif; ?>
      <?php if ($hoursCanViewAll): foreach ([
          ['tab' => 'scheduled', 'title' => 'Scheduled changes', 'description' => 'Approved, but not counted yet. + adds hours owed; − uses or reduces hours owed. Each change takes effect on its stated date.', 'search' => 'Find a person or company'],
          ['tab' => 'all', 'title' => 'All current balances', 'description' => 'Brackets show the projected balance after all approved scheduled hours are applied. Expand a person to see the breakdown.', 'search' => 'Find a person'],
      ] as $balancePanel): ?>
        <section class="hours-all-balances" data-hours-panel="<?= e($balancePanel['tab']) ?>" hidden>
          <?php if ($balancePanel['tab'] === 'all'): ?>
            <div class="hours-tracker-subtabs" role="tablist" aria-label="All Balances relationships">
              <button type="button" id="hours-all-company-tab" role="tab" data-hours-all-tab="company" aria-selected="true" aria-controls="hours-all-content">Company</button>
              <button type="button" id="hours-all-peers-tab" role="tab" data-hours-all-tab="peers" aria-selected="false" aria-controls="hours-all-content" tabindex="-1">Peers</button>
            </div>
            <div id="hours-all-content" role="tabpanel" aria-labelledby="hours-all-company-tab" data-hours-all-content>
          <?php endif; ?>
            <div class="hours-all-balances-head">
              <div class="hours-section-title"><span class="eyebrow">ALL ACCOUNTS</span><h3><?= e($balancePanel['title']) ?></h3><p><?= e($balancePanel['description']) ?></p></div>
              <label class="hours-all-balances-filter"><span class="sr-only"><?= e($balancePanel['search']) ?></span><input type="search" data-hours-<?= e($balancePanel['tab']) ?>-filter placeholder="<?= e($balancePanel['search']) ?>"></label>
            </div>
            <div class="hours-all-balances-groups" data-hours-<?= e($balancePanel['tab']) ?>-balances></div>
          <?php if ($balancePanel['tab'] === 'all'): ?></div><?php endif; ?>
        </section>
      <?php endforeach; endif; ?>
    </div>
    <footer class="hours-tracker-foot">
      <label class="switch-card hours-shift-units">
        <input type="checkbox" role="switch" data-hours-shift-units autocomplete="off" <?= ($accountPreferences['hours_shift_units'] ?? true) ? 'checked' : '' ?>>
        <span class="switch-control" aria-hidden="true"></span><strong>Shift Units</strong>
      </label>
      <span>Hours are tracked separately and do not adjust leave days.</span><button class="button ghost" type="button" data-dialog-close>Close</button>
    </footer>
  </div>
</dialog>

<template data-leave-period-template>
  <section class="leave-period" data-leave-period>
    <header><strong>Date block <span data-period-number></span></strong><button class="text-button danger-text" type="button" data-remove-period>Remove</button></header>
    <div class="form-grid two-columns no-margin"><label>First day<input type="date" min="<?= e(date('Y-m-d')) ?>" data-period-start required></label><label>Last day<input type="date" min="<?= e(date('Y-m-d')) ?>" data-period-end required></label></div>
  </section>
</template>
<?php include __DIR__ . '/_sick-leave-dialog.php'; ?>
