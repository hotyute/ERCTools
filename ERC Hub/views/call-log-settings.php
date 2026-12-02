<?php
$callSettingsState = json_encode($callSettings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
?>
<dialog class="overlay-dialog call-settings-dialog" data-call-settings-dialog aria-labelledby="call-settings-title">
  <div class="call-settings-shell">
    <template data-call-settings-state><?= e($callSettingsState) ?></template>
    <header class="dialog-head"><div><span class="dialog-kicker">SHARED CALL REGISTER</span><h2 id="call-settings-title">Call Log settings</h2><p>Manage the categories, colours and priority rules used in the live Call Log.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-settings-body">
      <div class="call-admin-summary compact-stats compact-stats-three" aria-label="Call Log settings summary">
        <?php $statCards = [
          ['label' => 'Permanent call records', 'value' => $callSettings['stats']['total_calls'] ?? 0, 'class' => 'panel', 'value_attrs' => ['data-call-settings-total' => '']],
          ['label' => 'Active categories', 'value' => $callSettings['stats']['active_categories'] ?? 0, 'class' => 'panel', 'value_attrs' => ['data-call-settings-categories' => '']],
          ['label' => 'Active priorities', 'value' => $callSettings['stats']['active_priorities'] ?? 0, 'class' => 'panel', 'value_attrs' => ['data-call-settings-priorities' => '']],
        ]; include __DIR__ . '/_compact-stats.php'; ?>
      </div>
      <div class="call-definition-admin-grid">
        <section class="panel call-definition-manager">
          <header><div><span class="eyebrow">COLOUR-CODED TYPES</span><h3>Categories</h3><p>Renaming a category updates matching historical calls.</p></div><button class="button small primary" type="button" data-new-call-category>Add category</button></header>
          <div class="call-definition-list" data-call-settings-category-list></div>
        </section>
        <section class="panel call-definition-manager">
          <header><div><span class="eyebrow">WORKFLOW IMPORTANCE</span><h3>Priorities</h3><p>Names and colours can change while the stable code keeps existing calls reliable.</p></div><button class="button small primary" type="button" data-new-call-priority>Add priority</button></header>
          <div class="call-definition-list" data-call-settings-priority-list></div>
        </section>
      </div>
      <p class="call-definition-footnote"><span>i</span> Deleted choices remain colour-coded on historical records but cannot be selected for a new call. Urgent priorities alert people with Call Log management power.</p>
    </div>
    <footer class="dialog-foot"><span>Only people with Call Log management power can change these settings.</span><span></span><button class="button primary" type="button" data-dialog-close>Done</button></footer>
  </div>
</dialog>

<dialog class="overlay-dialog small-dialog call-definition-dialog" data-call-category-dialog>
  <form data-call-category-form>
    <header class="dialog-head"><div><span class="dialog-kicker">CALL LOG CATEGORY</span><h2 data-call-category-title>Add category</h2><p>Name, colour and order are reflected across the live register.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-definition-form-body">
      <input type="hidden" name="id">
      <label class="stacked-field">Category name<input name="name" maxlength="80" required autocomplete="off"></label>
      <div class="form-grid two-columns no-margin">
        <label>Colour<span class="call-colour-input"><input type="color" name="colour" value="#168B7A"><output data-category-colour-value>#168B7A</output></span></label>
        <label>Display order<input type="number" name="display_order" min="0" max="9999" step="1" value="0" required><small>Lower numbers appear first.</small></label>
      </div>
      <label class="switch-card call-definition-active"><input type="checkbox" name="active" checked><span class="switch-control"></span><span><strong>Available for new calls</strong><small>Turn off to archive without changing old records.</small></span></label>
      <div class="call-definition-preview"><span class="call-definition-pill" data-category-preview>Category preview</span><small data-category-impact>New category</small></div>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save category</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog small-dialog call-definition-dialog" data-call-priority-dialog>
  <form data-call-priority-form>
    <header class="dialog-head"><div><span class="dialog-kicker">CALL LOG PRIORITY</span><h2 data-call-priority-title>Add priority</h2><p>The code stays stable; the name, colour and behaviour remain editable.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-definition-form-body">
      <input type="hidden" name="existing_code">
      <div class="form-grid two-columns no-margin">
        <label>Priority name<input name="name" maxlength="60" required autocomplete="off"></label>
        <label>Stable code<input name="code" maxlength="20" pattern="[a-z0-9][a-z0-9_-]{1,19}" placeholder="Auto from name"><small data-priority-code-help>Optional; lowercase letters, numbers, dashes or underscores.</small></label>
        <label>Colour<span class="call-colour-input"><input type="color" name="colour" value="#D69A33"><output data-priority-colour-value>#D69A33</output></span></label>
        <label>Display order<input type="number" name="display_order" min="0" max="9999" step="1" value="0" required><small>Lower numbers appear first.</small></label>
      </div>
      <label class="stacked-field">Behaviour<select name="behaviour"><?php foreach ($callSettings['behaviours'] as $behaviour): ?><option value="<?= e($behaviour['code']) ?>"><?= e($behaviour['name']) ?> — <?= e($behaviour['description']) ?></option><?php endforeach; ?></select></label>
      <label class="switch-card call-definition-active"><input type="checkbox" name="active" checked><span class="switch-control"></span><span><strong>Available for new calls</strong><small>Archived priorities remain on historical records.</small></span></label>
      <div class="call-definition-preview"><span class="call-definition-pill" data-priority-preview>Priority preview</span><small data-priority-impact>New priority</small></div>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save priority</button></footer>
  </form>
</dialog>
