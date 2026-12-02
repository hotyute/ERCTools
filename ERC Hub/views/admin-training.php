<div class="page-content training-page" data-training-root data-mode="admin" data-live-module="training" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <section class="page-intro training-intro">
    <div>
      <span class="status-pill"><i></i>People &amp; development</span>
      <h2>Manage Reading List</h2>
      <p>Assign reading, track dates and maintain the materials library. Spreadsheet reading history is kept separately from new completions.</p>
    </div>
    <a class="button ghost" href="<?= e(hub_url('/resources/training')) ?>">My reading list</a>
  </section>
  <div data-training-stats class="training-stats compact-stats compact-stats-six" aria-label="Team Reading List summary"><?php include __DIR__ . '/_reading-stat-cards.php'; ?></div>
  <nav class="training-tabs" aria-label="Reading list management">
    <button type="button" class="active" data-training-tab="assignments">Assignments</button>
    <button type="button" data-training-tab="library">Reading library</button>
    <button type="button" data-training-tab="unlinked">Trainees <span data-training-unlinked-count></span></button>
  </nav>
  <section class="panel training-panel" data-training-section="assignments">
    <div class="training-toolbar"><div><span class="eyebrow">TEAM READING</span><h3>Assignments</h3></div></div>
    <form data-training-assign-form class="training-form training-assign-form">
      <label>Material<select name="item_id" required data-training-item-select></select></label>
      <label>First due date <small>optional</small><input type="date" name="due_on"></label>
      <fieldset><legend>Assign to</legend><div class="training-user-choices" data-training-user-choices></div></fieldset>
      <div class="training-assign-actions">
        <button class="button primary" type="submit">Assign reading</button>
        <button class="button ghost" type="submit" data-training-assign-all formnovalidate>Assign All</button>
      </div>
      <p class="training-help training-assign-help">Assign All adds every active material the selected trainees have not yet been assigned. Existing assignments and dates are kept.</p>
    </form>
    <div class="training-filters training-admin-filters">
      <input type="search" placeholder="Search person or material" data-training-search aria-label="Search assignments">
      <select data-training-person aria-label="Filter by person"></select>
      <select data-training-status aria-label="Filter by status">
        <option value="all">All statuses</option><option value="attention">Needs attention</option>
        <option value="to_read">To read</option><option value="due_soon">Due soon</option>
        <option value="overdue">Overdue</option><option value="current">Current</option>
        <option value="read">Read</option><option value="inactive">Inactive</option>
      </select>
    </div>
    <div data-training-list></div>
  </section>
  <section class="panel training-panel" data-training-section="library" hidden>
    <div class="training-toolbar"><div><span class="eyebrow">MATERIALS</span><h3>Reading library</h3></div></div>
    <form data-training-item-form class="training-form training-library-form">
      <label>Title<input name="title" maxlength="300" required placeholder="Reading title"></label>
      <label>Category<input name="category" maxlength="120" required placeholder="General, Reports…"></label>
      <label>Reading link <small>optional</small><input name="url" type="url" placeholder="https://…"></label>
      <label>Edition <small>optional</small><input name="edition" maxlength="120"></label>
      <label>Publication date <small>optional</small><input name="source_date" type="date"></label>
      <label>Reread after (months) <small>0 = once only</small><input name="renewal_months" type="number" min="0" max="120" value="0"></label>
      <button class="button primary" type="submit">Add material</button>
    </form>
    <div data-training-library></div>
  </section>
  <section class="panel training-panel" data-training-section="unlinked" hidden>
    <div class="training-toolbar"><div><span class="eyebrow">READING LIST STAFF</span><h3>Trainees</h3></div>
      <div class="training-staff-view"><span data-training-staff-count aria-live="polite"></span>
        <label class="sr-only" for="training-staff-view">Trainee View</label>
        <select id="training-staff-view" data-training-staff-view><option value="active">Active Trainees</option><option value="archived">Archived Trainees</option></select>
      </div>
    </div>
    <p class="training-help">Archive trainees who no longer need reading assignments, including those with inactive accounts. Their account link and reading history are kept, ready to restore when needed.</p>
    <form class="staff-roster-new" data-training-staff-new>
      <label>Staff name<input name="name" maxlength="120" placeholder="Name" required></label>
      <label>Hub account <small>optional</small><select name="user_id" data-training-new-account></select></label>
      <button type="submit" class="button primary">Add staff +</button>
    </form>
    <div data-training-unlinked></div>
  </section>
</div>
<script type="application/json" id="training-initial-data"><?= json_encode($trainingData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
