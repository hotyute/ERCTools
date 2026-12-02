<dialog class="overlay-dialog call-search-dialog" data-call-search-dialog aria-labelledby="call-search-title">
  <form method="get" action="<?= e(hub_url('/tools/call-log')) ?>" data-call-search-form data-search-timezone="<?= e(date_default_timezone_get()) ?>">
    <input type="hidden" name="month" value="<?= e($callData['month']) ?>">
    <?php if (!empty($callData['deleted'])): ?><input type="hidden" name="deleted" value="1"><?php endif; ?>
    <header class="dialog-head"><div><span class="dialog-kicker">Call Log</span><h2 id="call-search-title">Advanced Search</h2><p>Search saved calls across the fields and period you choose.</p></div><button type="button" class="dialog-close" data-dialog-close aria-label="Close Advanced Search">×</button></header>
    <div class="dialog-body call-search-body">
      <fieldset class="call-search-section"><legend>Received Period</legend>
        <div class="call-search-periods">
          <?php foreach (['month' => 'Selected Month', 'all' => 'All Time', 'range' => 'Date & Time Range'] as $value => $label): ?>
            <label><input type="radio" name="call_period" value="<?= e($value) ?>" <?= $callSearch['period'] === $value ? 'checked' : '' ?>><span><?= e($label) ?></span></label>
          <?php endforeach; ?>
        </div>
        <div class="call-search-range" data-call-search-range <?= $callSearch['period'] !== 'range' ? 'hidden' : '' ?>>
          <div class="call-search-presets"><button type="button" data-call-search-days="1">Today</button><button type="button" data-call-search-days="7">Last 7 Days</button><button type="button" data-call-search-days="30">Last 30 Days</button></div>
          <div class="call-search-fields"><label>From<input type="datetime-local" name="call_from" value="<?= e($callSearch['query']['call_from'] ?? '') ?>"></label><label>Through<input type="datetime-local" name="call_to" value="<?= e($callSearch['query']['call_to'] ?? '') ?>"></label></div>
          <small>Either end can be left open. Times use <?= e(date_default_timezone_get()) ?>; the final minute is included.</small>
        </div>
      </fieldset>
      <fieldset class="call-search-section"><legend>Search Specific Fields</legend>
        <p>Fill only the fields you need. Text can be a partial match; all filled fields must match.</p>
        <div class="call-search-fields">
          <?php foreach (ERCHub\CallLogSearch::FIELDS as $field => $label): ?>
            <label><?= e($label) ?><input type="<?= $field === 'caller_number' ? 'tel' : 'search' ?>" name="find_<?= e($field) ?>" value="<?= e($callSearch['query']['find_' . $field] ?? '') ?>" maxlength="250" autocomplete="off" <?= $field === 'reference' ? 'placeholder="CALL-2610-00001 or 1"' : '' ?>></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <fieldset class="call-search-section"><legend>Call Classification</legend><div class="call-search-fields call-search-classification">
        <label>Status<select name="find_status"><option value="">All Statuses</option><?php foreach ($statusLabels as $code => $label): ?><option value="<?= e($code) ?>" <?= ($callSearch['query']['find_status'] ?? '') === $code ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
        <label>Category<select name="find_category"><option value="">All Categories</option><?php foreach ($callData['categories'] as $category): ?><option value="<?= e($category) ?>" <?= ($callSearch['query']['find_category'] ?? '') === $category ? 'selected' : '' ?>><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label>Priority<select name="find_priority"><option value="">All Priorities</option><?php foreach ($priorityOptions as $priority): ?><option value="<?= e($priority['code']) ?>" <?= ($callSearch['query']['find_priority'] ?? '') === $priority['code'] ? 'selected' : '' ?>><?= e($priority['name']) ?></option><?php endforeach; ?></select></label>
      </div></fieldset>
    </div>
    <footer class="dialog-foot call-search-foot"><button type="button" class="button ghost" data-call-search-reset>Reset Fields</button><div><button type="button" class="button ghost" data-dialog-close>Cancel</button><button type="submit" class="button primary">Search Calls <span aria-hidden="true">→</span></button></div></footer>
  </form>
</dialog>
