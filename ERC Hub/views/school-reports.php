<?php
$reportData = $schoolReportData;
$canManageReports = !empty($reportData['can_manage']);
$canCreateReports = !empty($reportData['can_create']);
$canManageCategories = ($user['position'] ?? '') === 'Administrator';
?>
<div class="page-content school-reports-page" data-school-reports data-can-manage="<?= $canManageReports ? '1' : '0' ?>">
  <section class="page-intro school-reports-intro">
    <div><span class="status-pill"><i></i> INCIDENT RECORDS</span><h2>Reports</h2><p>School and general incidents, kept together by month.</p></div>
    <?php if ($canCreateReports || $canManageCategories): ?><div class="hero-actions"><?php if ($canManageCategories): ?><button class="button ghost" type="button" data-manage-report-categories>Categories</button><?php endif; ?><?php if ($canManageReports): ?><a class="button ghost button-link" data-summary-link href="<?= e(hub_url('/tools/reports/summary?month=' . $reportData['month'])) ?>">Generate UK school summary ↗</a><?php endif; ?><?php if ($canCreateReports): ?><button class="button primary" type="button" data-report-new>New report +</button><?php endif; ?></div><?php endif; ?>
  </section>

  <section class="school-report-stats compact-stats" aria-label="This month's report totals">
    <?php $statCards = [];
    foreach (['total' => 'Reports', 'uk' => 'UK reports', 'non_uk' => 'Non-UK reports', 'general' => 'General reports'] as $statKey => $statLabel) {
        $statCards[] = ['label' => $statLabel, 'label_tag' => 'span', 'label_first' => true, 'value' => $reportData['stats'][$statKey]];
    }
    include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <?php if ($canCreateReports): ?>
  <section class="panel school-report-editor" data-report-editor hidden aria-label="Report editor">
    <div class="school-report-editor-heading"><div><span class="eyebrow">STRUCTURED REPORT</span><h3 data-report-editor-title>New report</h3><p><span data-report-draft-hint>Save a draft as you go. </span>Published school reports appear in the UK school monthly summary.</p></div><button class="button ghost small" type="button" data-report-close>Close</button></div>
    <form data-report-form>
      <div class="school-report-form-grid">
        <label class="stacked-field">Category<select name="category_code"><?php foreach ($reportData['categories'] as $category): ?><option value="<?= e($category['code']) ?>" data-school-related="<?= $category['school_related'] ? '1' : '0' ?>" data-region="<?= e($category['region']) ?>"><?= e($category['name']) ?></option><?php endforeach; ?></select></label>
        <label class="stacked-field" data-report-country-field hidden>Country<input name="country" maxlength="100" placeholder="Country"></label>
        <label class="stacked-field">Incident date<input type="date" name="incident_date" required value="<?= e(date('Y-m-d')) ?>"></label>
        <label class="stacked-field">Source<input name="source_name" maxlength="255" placeholder="News outlet, official statement or other source"></label>
        <label class="stacked-field">Source link <small>optional</small><input name="source_url" type="url" maxlength="1000" placeholder="https://"></label>
        <label class="stacked-field school-report-wide">Incident<input name="incident_title" maxlength="255" placeholder="Short incident heading"></label>
        <label class="stacked-field">Local time<input name="local_time" maxlength="80" placeholder="e.g. 14:45 local time"></label>
        <label class="stacked-field">UK time<input name="uk_time" maxlength="80" placeholder="e.g. 14:45 UK time"></label>
        <label class="stacked-field">Date / time of source<input name="source_date_time" maxlength="120" placeholder="e.g. 16:39, 2 September 2026"></label>
      </div>

      <fieldset class="school-report-classifications"><legend data-response-legend>Lockdown classification</legend><div class="school-report-choice-grid school-report-choice-four">
        <?php foreach ($reportData['lockdown_types'] as $key => $label): ?><label><input type="radio" name="lockdown_type" value="<?= e($key) ?>"><span><?= e($label) ?></span></label><?php endforeach; ?>
      </div></fieldset>
      <fieldset class="school-report-classifications"><legend>Incident classification <small>select all that apply</small></legend><div class="school-report-choice-grid">
        <?php foreach ($reportData['incident_types'] as $key => $label): ?><label><input type="checkbox" name="incident_types" value="<?= e($key) ?>"><span><?= e($label) ?></span></label><?php endforeach; ?>
      </div></fieldset>
      <div class="school-report-form-grid school-report-chart-fields" data-school-chart-fields>
        <label class="stacked-field">Primary category for monthly chart <small>Choose one of the selected classifications</small><select name="primary_incident_type"><option value="">Not assigned</option><?php foreach ($reportData['incident_types'] as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
        <label class="stacked-field">School type for monthly chart <small>For mixed-age schools, select the main school phase</small><select name="school_phase"><option value="">Not assigned</option><?php foreach ($reportData['school_phases'] as $key => $label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
      </div>

      <section class="school-report-repeatable"><div class="school-report-section-heading"><div><span class="eyebrow" data-address-kicker>SCHOOL DETAILS / COUNTRY</span><h4 data-address-heading>School addresses</h4></div><span data-school-count>0 schools</span></div><div class="school-report-rows" data-school-rows></div><button class="school-report-add-row" type="button" data-add-school><span>+</span> <span data-add-address-label>Add new school address</span></button></section>

      <div class="school-report-form-grid school-report-numbers"><label class="stacked-field">Casualties · amount<input name="casualties_amount" type="number" min="0" max="100000" value="0"></label><label class="stacked-field">Injured<input name="casualties_injured" type="number" min="0" max="100000" value="0"></label><label class="stacked-field">Dead<input name="casualties_dead" type="number" min="0" max="100000" value="0"></label><label class="stacked-field">Police · reported<input name="police_reported" maxlength="120" placeholder="Time or not known"></label><label class="stacked-field">Police · arrived<input name="police_arrived" maxlength="120" placeholder="Time or not known"></label></div>

      <label class="stacked-field school-report-narrative">Incident report<textarea name="incident_report" rows="8" maxlength="30000" placeholder="Record the incident clearly and chronologically"></textarea></label>
      <section class="school-report-repeatable"><div class="school-report-section-heading"><div><span class="eyebrow">FOLLOW-UP</span><h4>Incident updates</h4></div><span data-update-count>0 updates</span></div><div class="school-report-rows" data-update-rows></div><button class="school-report-add-row" type="button" data-add-update><span>+</span> Add incident update</button></section>

      <div class="school-report-savebar"><p data-report-version-note>New report</p><div><button class="button ghost" type="submit" value="draft" data-save-status="draft">Save draft</button><button class="button primary" type="submit" value="published" data-save-status="published">Publish report</button><button class="button ghost danger-text" type="button" data-report-archive hidden>Archive</button></div></div>
    </form>
  </section>
  <?php endif; ?>

  <section class="panel school-reports-index"><header class="panel-head"><div><span class="eyebrow">REPORT REGISTER</span><h3><?= $reportData['view'] === 'archived' ? 'Archived incidents' : 'Incident reports' ?></h3></div><div class="school-report-filters"><label><span class="sr-only">Month</span><input type="month" data-report-month value="<?= e($reportData['month']) ?>"></label><label><span class="sr-only">Category</span><select data-report-category-filter><option value="all">All categories</option><?php foreach ($reportData['categories'] as $category): ?><option value="<?= e($category['code']) ?>" <?= $reportData['category'] === $category['code'] ? 'selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></label><label><span class="sr-only">Area</span><select data-report-region><option value="all" <?= $reportData['region'] === 'all' ? 'selected' : '' ?>>All areas</option><option value="uk" <?= $reportData['region'] === 'uk' ? 'selected' : '' ?>>UK</option><option value="non_uk" <?= $reportData['region'] === 'non_uk' ? 'selected' : '' ?>>Non-UK</option><option value="general" <?= $reportData['region'] === 'general' ? 'selected' : '' ?>>General</option></select></label><?php if ($canManageReports): ?><label><span class="sr-only">Status</span><select data-report-view><option value="active" <?= $reportData['view'] === 'active' ? 'selected' : '' ?>>Current reports</option><option value="archived" <?= $reportData['view'] === 'archived' ? 'selected' : '' ?>>Archived</option></select></label><?php endif; ?><label><span class="sr-only">Find a report</span><input type="search" data-report-search placeholder="Search reports or addresses" value="<?= e($reportSearch ?? '') ?>"></label><button class="button ghost school-report-print-all" type="button" data-report-print-all <?= $reportData['reports'] === [] ? 'disabled' : '' ?>>Print All <span data-report-print-count>(<?= count($reportData['reports']) ?>)</span></button></div></header>
    <div class="school-report-list" data-report-list>
      <?php if ($reportData['reports'] === []): ?><div class="empty-state" data-report-empty><strong>No reports for this selection</strong><p>Choose another month or region<?= $canCreateReports ? ', or start a new report' : '' ?>.</p></div><?php endif; ?>
      <?php foreach ($reportData['reports'] as $report): ?>
      <article class="school-report-list-row" data-report-card data-search="<?= e(ERCHub\SchoolReportRepository::registerSearchText($report)) ?>">
        <div class="school-report-date"><strong><?= e((new DateTimeImmutable($report['incident_date']))->format('d')) ?></strong><span><?= e((new DateTimeImmutable($report['incident_date']))->format('M Y')) ?></span></div>
        <div class="school-report-list-main"><span class="eyebrow"><?= e(mb_strtoupper($report['category_name'])) ?><?= $report['country'] && $report['region'] !== 'uk' ? ' · ' . e($report['country']) : '' ?></span><h4><a href="<?= e(hub_url('/tools/reports/' . $report['id'])) ?>"><?= e($report['incident_title'] ?: 'Untitled draft') ?></a></h4><p><?= e(implode(', ', array_filter(array_map(static fn (array $location): string => $location['name'] ?: $location['address'], $report['schools']))) ?: ($report['school_related'] ? 'No school added yet' : 'No location added yet')) ?></p></div>
        <div class="school-report-list-meta"><span class="school-report-status <?= e($report['status']) ?>"><?= e(ucfirst($report['status'])) ?></span><small><?= e($report['source_name'] ?: 'Source not added') ?></small></div>
        <div class="school-report-list-actions"><a class="button ghost small button-link" href="<?= e(hub_url('/tools/reports/' . $report['id'])) ?>">Open</a><?php if (!empty($report['can_edit'])): ?><button class="button ghost small" type="button" data-edit-report="<?= e($report['id']) ?>">Edit</button><?php endif; ?></div>
      </article>
      <?php endforeach; ?>
    </div>
    <p class="school-report-filter-empty" data-filter-empty hidden>No reports match that search.</p>
  </section>
</div>

<?php if ($canManageCategories): ?>
<dialog class="overlay-dialog report-categories-dialog" data-report-categories-dialog aria-labelledby="report-categories-title">
  <form data-report-categories-form>
    <header class="dialog-head"><div><span class="dialog-kicker">REPORTS</span><h2 id="report-categories-title">Manage categories</h2><p>Name each category and select School only where school-specific fields apply.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body report-categories-body"><div class="report-categories-list" data-report-categories-list></div><button class="button ghost small" type="button" data-add-report-category>Add category +</button><p>UK Schools, Non-UK Schools and General incidents are permanent starting categories. Other categories can be removed when no reports use them.</p></div>
    <footer class="dialog-foot"><span>Changes apply to the report register and new reports.</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save changes</button></footer>
  </form>
</dialog>
<?php endif; ?>
