<?php
$developmentOptions = static function (array $options): void {
    foreach ($options as $value => $label) echo '<option value="' . e($value) . '">' . e($label) . '</option>';
};
?>
<div class="page-content"><section class="dev-tracker" data-development-tracker data-live-module="development-tracker" data-live-mode="event" data-live-revision="<?= (int) $liveRevision ?>">
  <svg class="dev-symbols" aria-hidden="true"><defs>
    <symbol id="dev-icon-check" viewBox="0 0 24 24"><path d="m5 12 4 4L19 6"/></symbol>
    <symbol id="dev-icon-bug" viewBox="0 0 24 24"><rect x="7" y="7" width="10" height="13" rx="5"/><path d="M9 7V5a3 3 0 0 1 6 0v2M3 8l4 3m10 0 4-3M2 15h5m10 0h5M4 22l4-4m8 0 4 4M12 10v7"/></symbol>
    <symbol id="dev-icon-tweak" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/><rect x="7" y="3" width="4" height="6" rx="1"/><rect x="14" y="9" width="4" height="6" rx="1"/><rect x="7" y="15" width="4" height="6" rx="1"/></symbol>
    <symbol id="dev-icon-fix" viewBox="0 0 24 24"><path d="M14 6a5 5 0 0 0-6 6l-5 5a2.8 2.8 0 0 0 4 4l5-5a5 5 0 0 0 6-6l-3 3-4-4 3-3Z"/></symbol>
    <symbol id="dev-icon-feature" viewBox="0 0 24 24"><path d="m12 2 2.8 6.5L22 11l-7.2 2.5L12 20l-2.8-6.5L2 11l7.2-2.5L12 2ZM20 18v5m-2.5-2.5h5"/></symbol>
    <symbol id="dev-icon-comment" viewBox="0 0 24 24"><path d="M5 3h14a2 2 0 0 1 2 2v11a2 2 0 0 1-2 2H9l-6 4V5a2 2 0 0 1 2-2Z"/><path d="M7 8h10M7 12h7"/></symbol>
    <symbol id="dev-icon-arrow" viewBox="0 0 24 24"><path d="M4 12h16m-6-6 6 6-6 6"/></symbol>
  </defs></svg>
  <header class="dev-heading">
    <div><span class="dev-heading-label">ERC / Product Development</span><h1>Development Tracker<span class="dev-heading-rule" aria-hidden="true"></span></h1><p>One place to raise it. One place to get it done.</p></div>
    <div class="dev-heading-actions"><span class="live-status" data-live-status><i></i><span>Live Updates On</span></span><?php if ($developmentData['can_submit']): ?><button type="button" class="button primary" data-dev-new>New Request <span aria-hidden="true">＋</span></button><?php endif; ?></div>
  </header>
  <div class="stats-grid compact-stats dev-stats" aria-label="Development Summary">
    <?php $statCards = []; foreach (['active' => ['Open Work', '☷'], 'new' => ['New', '＋'], 'in_progress' => ['In Progress', '↗'], 'ready' => ['Ready to Check', '◎'], 'done' => ['Done', '✓']] as $key => [$label, $icon]) $statCards[] = ['key' => $key, 'label' => $label, 'value' => $developmentData['stats'][$key], 'icon' => $icon, 'class' => 'dev-stat dev-stat-' . $key, 'attrs' => ['data-dev-stat' => $key]]; require __DIR__ . '/_compact-stats.php'; ?>
  </div>
  <div class="dev-workspace" data-dev-workspace>
    <aside class="dev-queue" aria-label="Development Requests">
      <div class="dev-queue-head"><div><span class="dev-section-label">Work Queue</span><strong data-dev-result-count>Requests</strong></div><button type="button" class="dev-icon-button" data-dev-filter-toggle aria-expanded="false" aria-controls="dev-extra-filters" title="More Filters"><svg class="dev-icon" aria-hidden="true"><use href="#dev-icon-tweak"/></svg><span class="sr-only">More Filters</span></button></div>
      <label class="dev-search"><span aria-hidden="true">⌕</span><input type="search" maxlength="200" placeholder="Search Requests or #Number" aria-label="Search Requests" data-dev-filter="q"></label>
      <div class="dev-scope" role="group" aria-label="Request List"><button type="button" data-dev-scope="active" aria-pressed="true">Open</button><button type="button" data-dev-scope="mine" aria-pressed="false">Raised by Me</button><button type="button" data-dev-scope="done" aria-pressed="false">Done</button><button type="button" data-dev-scope="all" aria-pressed="false">All</button></div>
      <div class="dev-extra-filters" id="dev-extra-filters" hidden>
        <label>Product<select data-dev-filter="product"><option value="">All Products</option><?php $developmentOptions($developmentData['products']); ?></select></label>
        <label>Type<select data-dev-filter="kind"><option value="">All Types</option><?php $developmentOptions($developmentData['kinds']); ?></select></label>
        <label>Status<select data-dev-filter="status"><option value="">All Statuses</option><?php $developmentOptions($developmentData['statuses']); ?></select></label>
        <label>Priority<select data-dev-filter="priority"><option value="">All Priorities</option><?php $developmentOptions($developmentData['priorities']); ?></select></label>
        <div class="dev-filter-actions"><?php if ($developmentData['can_manage']): ?><button type="button" data-dev-scope="assigned" aria-pressed="false">Assigned to Me</button><button type="button" data-dev-scope="archived" aria-pressed="false">Archive</button><?php endif; ?><button type="button" data-dev-reset>Reset Filters</button></div>
      </div>
      <p class="dev-list-order">Newest Requests First</p>
      <div class="dev-list" data-dev-list role="list" tabindex="-1"></div>
      <div class="dev-pagination" data-dev-pagination></div>
    </aside>
    <section class="dev-detail" aria-label="Selected Request" data-dev-detail>
      <button type="button" class="dev-back" data-dev-back>← Back to Requests</button>
      <div data-dev-detail-content></div>
      <section class="dev-discussion" data-dev-discussion hidden>
        <div class="dev-section-heading"><h3>Discussion &amp; Activity</h3></div>
        <?php if ($developmentData['can_submit']): ?><form class="dev-comment-form" data-dev-comment-form><label for="dev-comment">Add an Update or Comment</label><textarea id="dev-comment" name="body" maxlength="4000" rows="3" placeholder="Add context, ask a question or leave a progress update…" required></textarea><div><small>Comments are shared with everyone who can access this tracker.</small><button type="submit" class="button secondary">Post Comment</button></div><p class="dev-form-error" role="alert" hidden></p></form><?php endif; ?>
        <details class="dev-history" data-dev-history>
          <summary><span>Request History</span><span class="dev-history-count" data-dev-history-count aria-live="polite"></span><svg class="dev-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg></summary>
          <div class="dev-history-body" data-dev-history-body><p class="dev-history-order">Newest First</p><div class="dev-activity" data-dev-activity></div><button type="button" class="dev-load-more" data-dev-more hidden>Load Earlier Activity</button></div>
        </details>
      </section>
    </section>
  </div>
  <p class="dev-readonly-note"><?= $developmentData['can_manage'] ? 'Tracker Manager · You can organise, assign, complete and archive any request.' : ($developmentData['can_submit'] ? 'You can raise requests and edit your own while they are New. Tracker managers update progress and complete the work.' : 'View Access · Ask an Administrator if you need to submit requests.') ?></p>
  <noscript><p>Enable JavaScript to use this interactive tracker.</p></noscript>
</section></div>
<?php if ($developmentData['can_submit']): ?>
<dialog class="dev-editor dialog" data-dev-editor aria-labelledby="dev-editor-title"><form class="dialog-shell" data-dev-form>
  <header class="dialog-head"><div><span class="dialog-kicker">Development Tracker</span><h2 id="dev-editor-title">New Request</h2><p>A clear request makes the next step easy.</p></div><button type="button" class="dialog-close" data-dev-close aria-label="Close Request Editor">×</button></header>
  <div class="dialog-body dev-editor-body">
    <p class="dev-form-error" data-dev-error role="alert" hidden></p>
    <label class="dev-title-field">Request Title<input name="title" type="text" maxlength="200" placeholder="What needs changing?" required></label>
    <div class="dev-form-grid dev-form-thirds"><label>Product<select name="product"><?php $developmentOptions($developmentData['products']); ?></select></label><label>Type<select name="kind"><?php $developmentOptions($developmentData['kinds']); ?></select></label><label>Priority<select name="priority"><?php $developmentOptions($developmentData['priorities']); ?></select></label></div>
    <div class="dev-form-grid"><label>Affected Area <small>Optional</small><input name="affected_area" type="text" maxlength="160" placeholder="e.g. Rota / Shift Popup"></label><label>Reference Link <small>Optional</small><input name="reference_url" type="text" maxlength="1000" placeholder="https://… or /page"></label></div>
    <label>Description<textarea name="description" maxlength="10000" rows="4" placeholder="Describe the issue or the idea. What happens now, and what needs to change?" required></textarea></label>
    <div class="dev-form-grid"><label>Expected Result <small>Optional</small><textarea name="expected_result" maxlength="4000" rows="3" placeholder="What should the finished result look like?"></textarea></label><label>Steps to Reproduce <small>Optional</small><textarea name="reproduce_steps" maxlength="4000" rows="3" placeholder="For a bug: how can we make it happen again?"></textarea></label></div>
    <section class="dev-checklist-editor"><div class="dev-section-heading"><div><h3>Checklist</h3><small>Break the request into clear, tickable pieces.</small></div><button type="button" class="button ghost small" data-dev-add-item>＋ Add Item</button></div><div data-dev-checklist-editor></div></section>
    <?php if ($developmentData['can_manage']): ?><fieldset class="dev-management"><legend>Work Planning</legend><div class="dev-form-grid dev-form-thirds"><label>Status<select name="status"><?php $developmentOptions($developmentData['statuses']); ?></select></label><label>Assigned To<select name="assigned_to_user_id"><option value="">Unassigned</option><?php foreach ($developmentData['managers'] as $manager): ?><option value="<?= (int) $manager['id'] ?>"><?= e($manager['name']) ?></option><?php endforeach; ?></select></label><label><span>Target Date <small>Optional</small></span><input name="target_date" type="date" min="2000-01-01" max="2100-12-31"></label></div></fieldset><?php endif; ?>
  </div>
  <footer class="dialog-foot"><span data-dev-editor-caption>Shared with Tracker Users</span><div><button type="button" class="button ghost" data-dev-close>Cancel</button><button type="submit" class="button primary" data-dev-save>Create Request</button></div></footer>
</form></dialog>
<?php endif; ?>
<script type="application/json" id="development-tracker-data"><?= json_encode($developmentData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
