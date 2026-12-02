<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$records = is_array($appraisalData['records'] ?? null) ? $appraisalData['records'] : [];
$stats = is_array($appraisalData['stats'] ?? null) ? $appraisalData['stats'] : [];
$canManageAppraisals = !empty($appraisalData['can_manage']);
$appraisalView = $canManageAppraisals && ($appraisalData['view'] ?? '') === 'all' ? 'all' : 'mine';
$appraisalState = json_encode(
    $appraisalData,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
);
$statusClass = static fn (string $status): string => preg_replace('/[^a-z0-9_-]/', '', strtolower($status)) ?: 'draft';
?>
<div class="page-content appraisal-page" data-appraisals data-appraisal-view="<?= e($appraisalView) ?>" data-appraisal-organisation="<?= e($siteSettings['organisation_label'] ?? 'ERC MANAGEMENT HUB') ?>" data-live-module="appraisals" data-live-revision="<?= e($liveRevision ?? 0) ?>" data-can-manage="<?= $canManageAppraisals ? '1' : '0' ?>" data-user-id="<?= e($user['id']) ?>">
  <template data-appraisal-state><?= e($appraisalState) ?></template>

  <section class="page-intro appraisal-intro">
    <div>
      <span class="eyebrow appraisal-document-kicker">PERSONNEL RECORDS · PERFORMANCE REVIEW</span>
      <h2 data-site-edit-key="appraisals.heading">Appraisals</h2>
      <p data-site-edit-key="appraisals.introduction"><?= $canManageAppraisals ? 'Employee assessments, agreed objectives and the permanent record of each review.' : 'Your performance assessments, agreed objectives and employee statements.' ?></p>
      <span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span>
    </div>
    <?php if ($canManageAppraisals): ?>
      <div class="page-intro-actions"><button class="button ghost" type="button" data-appraisal-interview-bank>Interview question bank</button><button class="button ghost" type="button" data-appraisal-framework>Grades &amp; criteria</button><button class="button primary" type="button" data-new-appraisal>New appraisal <span>+</span></button></div>
    <?php endif; ?>
  </section>

  <nav class="appraisal-year-nav panel" aria-label="Appraisal year">
    <div><span class="eyebrow">REPORTING YEAR</span><strong><?= e($appraisalData['year']) ?></strong></div>
    <span class="appraisal-confidential-mark"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><rect x="5" y="10" width="14" height="11" rx="1"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>Private personnel records</span>
    <label class="category-filter"><span class="sr-only">Choose appraisal year</span><select data-appraisal-year><?php foreach ($appraisalData['years'] as $year): ?><option value="<?= e($year) ?>" <?= (int) $year === (int) $appraisalData['year'] ? 'selected' : '' ?>><?= e($year) ?></option><?php endforeach; ?></select></label>
  </nav>

  <section class="compact-stat-rail appraisal-compact-stats panel" aria-label="Appraisal summary">
    <article class="metric-total"><span class="compact-stat-mark">★</span><span><small><?= $appraisalView === 'all' ? 'All appraisals' : 'Your appraisals' ?></small><strong><?= e($stats['total'] ?? 0) ?></strong></span><em><?= e($appraisalData['year']) ?></em></article>
    <article class="metric-draft"><span class="compact-stat-mark">✎</span><span><small>Private drafts</small><strong><?= e($stats['draft'] ?? 0) ?></strong></span><em>Not shared</em></article>
    <article class="metric-waiting"><span class="compact-stat-mark">◷</span><span><small>Awaiting employee</small><strong><?= e($stats['awaiting_employee'] ?? 0) ?></strong></span><em>Needs response</em></article>
    <article class="metric-complete"><span class="compact-stat-mark">✓</span><span><small>Acknowledged / final</small><strong><?= e(($stats['acknowledged'] ?? 0) + ($stats['finalised'] ?? 0)) ?></strong></span><em>Complete</em></article>
  </section>

  <section class="panel appraisal-register">
    <nav class="appraisal-register-tabs" role="tablist" aria-label="Appraisal register view">
      <?php foreach ($canManageAppraisals ? ['mine' => 'My appraisals', 'all' => 'All appraisals'] : ['mine' => 'My appraisals'] as $scope => $label): ?>
        <a id="appraisal-view-<?= e($scope) ?>" class="<?= $appraisalView === $scope ? 'active' : '' ?>" role="tab" aria-selected="<?= $appraisalView === $scope ? 'true' : 'false' ?>" aria-controls="appraisal-register-panel" tabindex="<?= $appraisalView === $scope ? '0' : '-1' ?>" data-appraisal-view-tab="<?= e($scope) ?>" href="<?= e(hub_url('/resources/appraisals?year=' . (int) $appraisalData['year'] . '&view=' . $scope)) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
      <span class="appraisal-register-loading" role="status" data-appraisal-view-status hidden>Loading appraisals…</span>
    </nav>
    <div id="appraisal-register-panel" role="tabpanel" aria-labelledby="appraisal-view-<?= e($appraisalView) ?>">
    <header class="appraisal-toolbar">
      <div><span class="eyebrow"><?= $appraisalView === 'all' ? 'COMPANY APPRAISAL REGISTER' : 'YOUR PRIVATE RECORD' ?></span><h3><?= $appraisalView === 'all' ? 'Appraisal register' : 'Appraisal history' ?></h3></div>
      <div class="appraisal-filters">
        <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a person or review" data-appraisal-search data-live-preserve="appraisal-search"></label>
        <label class="category-filter"><span class="sr-only">Status</span><select data-appraisal-status data-live-preserve="appraisal-status"><option value="">All statuses</option><option value="draft">Private drafts</option><option value="shared">Awaiting employee</option><option value="acknowledged">Acknowledged</option><option value="finalised">Finalised</option><option value="archived">Archived</option></select></label>
      </div>
    </header>

    <div class="appraisal-register-columns" aria-hidden="true"><span>Employee / reference</span><span>Review period / appraiser</span><span>Overall assessment</span><span>Record status</span><span></span></div>
    <div class="appraisal-list" data-appraisal-list>
      <?php if ($records === []): ?><div class="empty-state appraisal-empty" data-appraisal-empty><span><?= ERCHub\HubIcon::svg('chart-line-up') ?></span><strong>No appraisals for <?= e($appraisalData['year']) ?></strong><p><?= $appraisalView === 'all' ? 'Create a private draft when the next review is ready to begin.' : 'No appraisal records are available for your account in this year.' ?></p></div><?php endif; ?>
      <?php foreach ($records as $record): ?>
        <?php $search = mb_strtolower(implode(' ', [$record['subject_name'], $record['subject_username'], $record['subject_position'], $record['reviewer_name'], $record['period_label'], $record['overall_grade_name'] ?? '', $record['status_label']])); ?>
        <button id="appraisal-<?= e($record['id']) ?>" class="appraisal-row status-<?= e($statusClass($record['status'])) ?>" type="button" data-appraisal-row data-appraisal-id="<?= e($record['id']) ?>" data-status="<?= e($record['status']) ?>" data-search="<?= e($search) ?>">
          <span class="appraisal-person"><span class="person-avatar" style="<?= e(hub_avatar_style($record)) ?>"><?= e(hub_initials(['display_name' => $record['subject_name'], 'username' => $record['subject_username']])) ?></span><span><strong><?= e($record['subject_name']) ?></strong><small><?= e($record['subject_position'] ?: '@' . $record['subject_username']) ?></small><small class="appraisal-record-reference">APP-<?= e(str_pad((string) $record['id'], 6, '0', STR_PAD_LEFT)) ?></small></span></span>
          <span class="appraisal-period"><small>Review period</small><strong><?= e($record['period_label']) ?></strong><em>Reviewer: <?= e($record['reviewer_name']) ?></em></span>
          <span class="appraisal-grade<?= $record['overall_grade_code'] ? (mb_strlen((string) $record['overall_grade_code']) > 2 ? ' is-long-code' : '') : ' is-ungraded' ?>"<?= $record['overall_grade_colour'] ? ' style="--grade-colour:' . e($record['overall_grade_colour']) . '"' : '' ?>><b><?= e($record['overall_grade_code'] ?: '—') ?></b><span><small>Overall grade</small><strong><?= e($record['overall_grade_name'] ?: 'Not graded') ?></strong></span></span>
          <span class="appraisal-row-status"><i class="appraisal-status status-<?= e($statusClass($record['status'])) ?>"><?= e($record['status_label']) ?></i><small><?= e($record['objective_count']) ?> objective<?= (int) $record['objective_count'] === 1 ? '' : 's' ?></small></span>
          <span class="appraisal-row-arrow">›</span>
        </button>
      <?php endforeach; ?>
      <div class="empty-state appraisal-empty" data-appraisal-filter-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong>No matching appraisals</strong><p>Try changing the search or status filter.</p></div>
    </div>
    </div>
  </section>
</div>

<dialog class="overlay-dialog appraisal-detail-dialog" data-appraisal-detail-dialog aria-labelledby="appraisal-detail-title">
  <div class="appraisal-detail-shell">
    <header class="dialog-head"><div><span class="dialog-kicker" data-appraisal-detail-kicker>APPRAISAL RECORD</span><h2 id="appraisal-detail-title" data-appraisal-detail-title>Appraisal details</h2><p data-appraisal-detail-subtitle>Loading the private review…</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-detail-body" data-appraisal-detail-body><div class="appraisal-loading"><span></span><strong>Loading appraisal</strong></div></div>
    <footer class="dialog-foot appraisal-detail-foot" data-appraisal-detail-foot><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Close</button></footer>
  </div>
</dialog>

<?php if ($canManageAppraisals): ?>
<dialog class="overlay-dialog appraisal-meeting-dialog" data-appraisal-meeting-dialog aria-labelledby="appraisal-meeting-title">
  <div class="appraisal-meeting-shell">
    <header class="dialog-head appraisal-meeting-head"><div><span class="dialog-kicker">APPRAISER-ONLY CUE SHEET</span><h2 id="appraisal-meeting-title" data-appraisal-meeting-title>Meeting guide</h2><p data-appraisal-meeting-subtitle>Private questions and answers for your meeting.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-meeting-body" data-appraisal-meeting-body></div>
    <footer class="dialog-foot appraisal-meeting-foot"><span data-appraisal-meeting-count></span><span></span><button class="button primary" type="button" data-dialog-close>Back to appraisal</button></footer>
  </div>
</dialog>

<dialog class="overlay-dialog appraisal-editor-dialog" data-appraisal-editor-dialog aria-labelledby="appraisal-editor-title">
  <form data-appraisal-form>
    <input type="hidden" name="appraisal_id">
    <header class="dialog-head"><div><span class="dialog-kicker" data-appraisal-editor-kicker>PRIVATE DRAFT</span><h2 id="appraisal-editor-title" data-appraisal-editor-title>New appraisal</h2><p>Review content stays private until shared; selected meeting reminders still notify both people.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-form-body">
      <section class="appraisal-form-section identity">
        <header><span>01</span><div><h3>Review particulars</h3><p>Employee, assessment period, overall grade and review meeting.</p></div></header>
        <div class="form-grid two-columns no-margin">
          <label>Employee<select name="subject_user_id" required><option value="">Choose a person</option><?php foreach ($appraisalData['people'] as $person): ?><option value="<?= e($person['id']) ?>"><?= e($person['name']) ?> · <?= e($person['position']) ?></option><?php endforeach; ?></select></label>
          <label>Overall grade<select name="overall_grade_id"><option value="">Not graded yet</option><?php foreach ($appraisalData['grades'] as $grade): ?><option value="<?= e($grade['id']) ?>" <?= !$grade['active'] ? 'disabled' : '' ?>><?= e($grade['code']) ?> · <?= e($grade['name']) ?><?= !$grade['active'] ? ' (retired)' : '' ?></option><?php endforeach; ?></select></label>
          <label>Period starts<input type="date" name="period_start" required></label>
          <label>Period ends<input type="date" name="period_end" required></label>
          <label class="wide-field">Meeting date and time <em>optional</em><input type="datetime-local" name="meeting_at"></label>
        </div>
        <fieldset class="appraisal-reminder-fieldset" data-appraisal-reminders>
          <legend>Meeting reminders <small>select any combination</small></legend>
          <div class="appraisal-reminder-options">
            <label><input type="checkbox" name="meeting_reminder_offsets" value="20160"><span>2 weeks before</span></label>
            <label><input type="checkbox" name="meeting_reminder_offsets" value="10080"><span>1 week before</span></label>
            <label><input type="checkbox" name="meeting_reminder_offsets" value="4320"><span>3 days before</span></label>
            <label><input type="checkbox" name="meeting_reminder_offsets" value="1440"><span>1 day before</span></label>
            <label><input type="checkbox" name="meeting_reminder_offsets" value="60"><span>1 hour before</span></label>
          </div>
          <p>Both people get an in-app reminder. Only the meeting date is disclosed while this appraisal is a private draft; past reminder times are skipped.</p>
          <div class="appraisal-reminder-preview" data-appraisal-reminder-preview aria-live="polite"></div>
        </fieldset>
      </section>

      <section class="appraisal-form-section ratings">
        <header><span>02</span><div><h3>Assessment of criteria</h3><p>Record each grade and the evidence supporting the assessment.</p></div></header>
        <div class="appraisal-rating-editor" data-appraisal-ratings></div>
      </section>

      <section class="appraisal-form-section narrative">
        <header><span>03</span><div><h3>Performance review</h3><p>Summary of performance, achievements and development requirements.</p></div></header>
        <label class="stacked-field">Performance summary<textarea name="summary" maxlength="20000" placeholder="Summarise performance across the review period…"></textarea></label>
        <div class="form-grid two-columns no-margin"><label>Achievements<textarea name="achievements" maxlength="20000" placeholder="Key contribution, progress and successes…"></textarea></label><label>Development and support<textarea name="development_needs" maxlength="20000" placeholder="Development needs, agreed support and next steps…"></textarea></label></div>
      </section>

      <section class="appraisal-form-section objectives">
        <header><span>04</span><div><h3>Agreed objectives</h3><p>Outcomes, success measures, target dates and recorded progress.</p></div><button class="button ghost compact" type="button" data-add-objective>Add objective +</button></header>
        <div class="appraisal-objective-editor" data-appraisal-objectives></div>
        <div class="appraisal-no-objectives" data-no-objectives>No objectives added yet.</div>
      </section>

      <section class="appraisal-form-section private-notes">
        <header><span>05</span><div><h3>Manager-only notes</h3><p>Internal working notes. Excluded from the employee view and printed report.</p></div></header>
        <label class="stacked-field"><span class="sr-only">Manager-only notes</span><textarea name="private_notes" maxlength="20000" placeholder="Optional confidential preparation notes…"></textarea></label>
      </section>

      <section class="appraisal-form-section appraisal-interview-selection" data-appraisal-interview-section>
        <header><span>06</span><div><h3>Interview questions</h3><p>Select the questions to retain on the appraiser’s private meeting guide.</p></div></header>
        <div class="appraisal-interview-picker-head"><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a bank question" data-interview-picker-search></label><strong data-interview-selected-count>0 selected</strong></div>
        <div class="appraisal-interview-picker" data-interview-picker></div>
      </section>
    </div>
    <footer class="dialog-foot"><span data-appraisal-save-state>Saved as a private draft</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-appraisal-save>Save draft</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog appraisal-interview-bank-dialog" data-appraisal-interview-bank-dialog aria-labelledby="appraisal-interview-bank-title">
  <div class="appraisal-interview-bank-shell">
    <header class="dialog-head"><div><span class="dialog-kicker">REUSABLE MEETING QUESTIONS</span><h2 id="appraisal-interview-bank-title">Interview question bank</h2><p>Build questions once, then choose them for any appraisal. Deleting a bank question removes it from the bank; copies already selected for appraisals remain available there.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-interview-bank-body">
      <div class="appraisal-interview-bank-toolbar"><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search questions or categories" data-interview-bank-search></label><button class="button ghost compact" type="button" data-interview-new-category>New category +</button><button class="button primary compact" type="button" data-interview-new>New question +</button></div>
      <p class="appraisal-interview-drag-hint">Drag the dotted handles to reorder categories or questions. Drop a question into another category to move it. Clear search before dragging.</p>
      <form class="appraisal-interview-category-create" data-interview-category-create hidden><label><span class="sr-only">New category name</span><input name="name" type="text" maxlength="120" required placeholder="Name the new category"></label><button class="button primary compact" type="submit">Add category</button><button class="button ghost compact" type="button" data-interview-category-cancel>Cancel</button></form>
      <div class="appraisal-interview-bank-list" data-interview-bank-list></div>
      <form class="appraisal-interview-bank-form" data-interview-bank-form hidden>
        <input type="hidden" name="question_id">
        <header><strong data-interview-form-title>New question</strong><button class="text-button" type="button" data-interview-form-cancel>Cancel</button></header>
        <label class="stacked-field">Question<textarea name="prompt" maxlength="1000" rows="3" required placeholder="What would you like to ask?"></textarea></label>
        <div class="form-grid three-columns no-margin"><label>Category<select name="category_id"><option value="">Uncategorised</option></select></label><label>Answer type<select name="answer_type"><option value="single">Single choice</option><option value="multiple">Multiple choice</option><option value="true_false">True / False</option><option value="text">Text answer</option></select></label><label>Display order<input type="number" name="display_order" min="-9999" max="99999" value="10"></label></div>
        <section class="question-answer-editor is-unmarked" data-interview-options-field>
          <div class="question-answer-editor-head"><span><strong>Choices</strong><small>Add 2–12 distinct answers.</small></span></div>
          <div class="question-answer-lines" data-interview-choice-lines></div>
          <button class="inline-add-line" type="button" data-interview-add-choice><span>+</span> Add new answer</button>
        </section>
        <p>These are conversation questions, not marked tests. Answers are private to the assigned appraiser.</p>
        <button class="button primary" type="submit" data-interview-form-save>Save question</button>
      </form>
    </div>
    <footer class="dialog-foot"><span data-interview-bank-count></span><span></span><button class="button ghost" type="button" data-dialog-close>Done</button></footer>
  </div>
</dialog>

<dialog class="overlay-dialog appraisal-framework-dialog" data-appraisal-framework-dialog aria-labelledby="appraisal-framework-title">
  <div class="appraisal-framework-shell">
    <header class="dialog-head"><div><span class="dialog-kicker">APPRAISAL FRAMEWORK</span><h2 id="appraisal-framework-title">Grades &amp; criteria</h2><p>Changes apply to future editing only. Completed appraisal snapshots stay unchanged.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-framework-body">
      <section><header><div><span class="eyebrow">GRADING SCALE</span><h3>Grades <small data-grade-count></small></h3></div><button class="button ghost compact" type="button" data-new-grade>Add grade +</button></header><div class="appraisal-framework-list" data-grade-list></div></section>
      <section><header><div><span class="eyebrow">REVIEW STRUCTURE</span><h3>Criteria</h3></div><button class="button ghost compact" type="button" data-new-criterion>Add criterion +</button></header><div class="appraisal-framework-list" data-criterion-list></div></section>
    </div>
    <footer class="dialog-foot"><span>Historic records retain their original wording and colour.</span><span></span><button class="button primary" type="button" data-dialog-close>Done</button></footer>
  </div>
</dialog>

<dialog class="overlay-dialog small-dialog appraisal-framework-edit-dialog" data-appraisal-framework-edit-dialog aria-labelledby="appraisal-framework-edit-title">
  <form data-framework-form>
    <input type="hidden" name="framework_type"><input type="hidden" name="framework_id">
    <header class="dialog-head"><div><span class="dialog-kicker" data-framework-kicker>NEW GRADE</span><h2 id="appraisal-framework-edit-title" data-framework-title>Add grade</h2><p data-framework-subtitle>Define how this grade appears in appraisal forms.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-framework-edit-body">
      <div data-grade-fields><div class="form-grid two-columns no-margin"><label>Code<input type="text" name="code" maxlength="12" placeholder="A, A+ or A-"></label><label>Score<input type="number" name="score" min="0" max="100" step="0.01" placeholder="5"></label></div><label class="stacked-field">Grade name<input type="text" name="grade_name" maxlength="80" placeholder="Exceptional"></label><label class="stacked-field">Description<textarea name="grade_description" maxlength="500"></textarea></label><div class="form-grid two-columns no-margin"><label>Colour<input type="color" name="colour" value="#168B7A"></label><label>Display order<input type="number" name="grade_order" min="-999" max="9999" value="10"></label></div></div>
      <div data-criterion-fields hidden><label class="stacked-field">Criterion name<input type="text" name="criterion_name" maxlength="120" placeholder="Quality and accuracy"></label><label class="stacked-field">Description<textarea name="criterion_description" maxlength="1000"></textarea></label><label class="stacked-field">Display order<input type="number" name="criterion_order" min="-999" max="9999" value="10"></label></div>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save</button></footer>
  </form>
</dialog>
<?php endif; ?>

<dialog class="overlay-dialog small-dialog appraisal-response-dialog" data-appraisal-response-dialog aria-labelledby="appraisal-response-title">
  <form data-appraisal-response-form>
    <input type="hidden" name="appraisal_id">
    <header class="dialog-head"><div><span class="dialog-kicker">YOUR RESPONSE</span><h2 id="appraisal-response-title">Comment and acknowledge</h2><p>Your response becomes part of the permanent appraisal record.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body appraisal-response-body">
      <label class="stacked-field">Your comments <em>optional</em><textarea name="comment" maxlength="10000" placeholder="Add context, feedback or anything you want recorded…"></textarea></label>
      <label class="appraisal-acknowledge-choice"><input type="checkbox" name="acknowledge"><span aria-hidden="true">✓</span><span><strong>I acknowledge this appraisal</strong><small>This confirms you have received and reviewed it; it does not prevent you recording a different view above.</small></span></label>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save response</button></footer>
  </form>
</dialog>
