<?php
$batchPrint = isset($schoolReportBatch);
$reports = $batchPrint ? $schoolReportBatch['reports'] : [$schoolReport];
?>
<div class="page-content school-reports-page school-report-detail-page<?= $batchPrint ? ' school-report-batch-page' : '' ?>"<?= $batchPrint ? ' data-print-report-batch' : '' ?>>
  <?php if ($batchPrint): ?>
    <?php $monthLabel = (new DateTimeImmutable($schoolReportBatch['month'] . '-01'))->format('F Y'); ?>
    <header class="panel school-report-document-bar">
      <div class="school-report-document-brand"><img src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" alt="AG Lockdown"><div><span class="eyebrow">REPORT REGISTER</span><h2>Print Reports</h2><p><?= count($reports) ?> matching <?= count($reports) === 1 ? 'report' : 'reports' ?> · <?= e($monthLabel) ?></p></div></div>
      <div class="hero-actions"><a class="button ghost button-link" href="<?= e(hub_url($schoolReportBatch['register_url'])) ?>">← Register</a><?php if ($reports !== []): ?><button class="button primary" type="button" data-print-report>Print / Save PDF</button><?php endif; ?></div>
    </header>
    <?php if ($reports === []): ?><div class="panel empty-state"><strong>No reports match these filters</strong><p>Return to the register to adjust your selection.</p></div><?php endif; ?>
  <?php endif; ?>
  <?php foreach ($reports as $report): ?>
<?php
$reportDate = (new DateTimeImmutable($report['incident_date']))->format('j F Y');
$lockdownLabel = ERCHub\SchoolReportRepository::LOCKDOWN_TYPES[$report['lockdown_type']] ?? 'Not classified';
$isSchool = !empty($report['school_related']);
$categoryLabel = $report['category_name'];
?>
  <?php if (!$batchPrint): ?>
  <?php $areaLabel = match ($report['region']) { 'uk' => 'UK', 'non_uk' => 'Non-UK' . ($report['country'] ? ' · ' . $report['country'] : ''), default => 'General' . ($report['country'] ? ' · ' . $report['country'] : '') }; ?>
  <header class="panel school-report-document-bar">
    <div class="school-report-document-brand"><img src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" alt="AG Lockdown"><div><span class="eyebrow"><?= e(mb_strtoupper($categoryLabel)) ?> REPORT</span><h2><?= e($report['incident_title'] ?: 'Untitled draft') ?></h2><p><?= e($areaLabel) ?> · <?= e($reportDate) ?></p></div></div>
    <div class="hero-actions"><a class="button ghost button-link" href="<?= e(hub_url('/tools/reports?month=' . substr($report['incident_date'], 0, 7) . ($report['status'] === 'archived' ? '&view=archived' : ''))) ?>">← Register</a><button class="button ghost" type="button" data-print-report>Print / Save PDF</button><a class="button primary button-link" href="<?= e(hub_url('/tools/reports/' . $report['id'] . '?format=pdf')) ?>">Download PDF ↓</a><?php if (!empty($report['can_edit'])): ?><a class="button ghost button-link" href="<?= e(hub_url('/tools/reports?month=' . substr($report['incident_date'], 0, 7) . ($report['status'] === 'archived' ? '&view=archived' : '') . '&edit=' . $report['id'])) ?>">Edit report</a><?php endif; ?></div>
  </header>
  <?php endif; ?>
  <article class="panel school-report-document">
    <div class="school-report-document-head">
      <img class="school-report-print-only school-report-print-logo" src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" alt="AG Lockdown">
      <div class="school-report-document-heading"><span class="eyebrow">INCIDENT RECORD #<?= e($report['id']) ?></span><h1><?= e($report['incident_title'] ?: 'Untitled draft') ?></h1><p><?= e($reportDate) ?><?= $report['country'] ? ' · ' . e($report['country']) : '' ?></p></div>
      <span class="school-report-status <?= e($report['status']) ?>"><?= e(ucfirst($report['status'])) ?></span>
    </div>
    <dl class="school-report-facts">
      <div><dt>Category</dt><dd><?= e($categoryLabel) ?></dd></div>
      <div><dt>Source</dt><dd>
        <span class="school-report-print-only"><?= e(ERCHub\SchoolReportRepository::printSourceLabel($report)) ?></span>
        <span class="screen-only"><?php if ($report['source_url']): ?><a href="<?= e($report['source_url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($report['source_name'] ?: $report['source_url']) ?> ↗</a><?php else: ?><?= e($report['source_name'] ?: 'Not recorded') ?><?php endif; ?></span>
      </dd></div>
      <div class="screen-only"><dt>Incident date</dt><dd><?= e($reportDate) ?></dd></div>
      <div><dt>Local time</dt><dd><?= e($report['local_time'] ?: 'Not recorded') ?></dd></div>
      <div><dt>UK time</dt><dd><?= e($report['uk_time'] ?: 'Not recorded') ?></dd></div>
      <div><dt>Date / time of source</dt><dd><?= e($report['source_date_time'] ?: 'Not recorded') ?></dd></div>
      <div>
        <dt><?php if ($isSchool): ?><span class="screen-only">Lockdown</span><span class="school-report-print-only">Lockdown type</span><?php else: ?>Response<?php endif; ?></dt>
        <dd><?php if ($isSchool): ?><span class="school-report-lockdown-value"><?= e($lockdownLabel) ?></span><?php else: ?><?= e($lockdownLabel) ?><?php endif; ?></dd>
      </div>
    </dl>
    <section class="school-report-document-section school-report-print-keep">
      <header><span class="eyebrow">INCIDENT CLASSIFICATION</span><h2>What happened</h2></header>
      <div class="school-report-tag-list"><?php if ($report['incident_types'] === []): ?><span class="muted">Not classified</span><?php endif; ?><?php foreach ($report['incident_types'] as $type): ?><span class="school-report-tag"><?= e(ERCHub\SchoolReportRepository::INCIDENT_TYPES[$type] ?? $type) ?></span><?php endforeach; ?></div>
      <?php if ($isSchool): ?><p class="school-report-classification-note">Monthly chart category: <?= e(ERCHub\SchoolReportRepository::INCIDENT_TYPES[$report['primary_incident_type']] ?? 'Not assigned') ?> · School type: <?= e(ERCHub\SchoolReportRepository::SCHOOL_PHASES[$report['school_phase']] ?? 'Not assigned') ?></p><?php endif; ?>
    </section>
    <section class="school-report-document-section">
      <header><span class="eyebrow"><?= $isSchool ? 'SCHOOL DETAILS / COUNTRY' : 'LOCATION / COUNTRY' ?></span><h2><?= $isSchool ? 'Affected schools' : 'Incident locations' ?></h2></header>
      <div class="school-report-school-list"><?php if ($report['schools'] === []): ?><p class="muted"><?= $isSchool ? 'No school recorded yet.' : 'No location recorded yet.' ?></p><?php endif; ?><?php foreach ($report['schools'] as $index => $school): ?><article><span><?= e($index + 1) ?></span><div><h3><?= e($school['name'] ?: ($isSchool ? 'Unnamed school' : 'Location ' . ($index + 1))) ?></h3><p><?= nl2br(e($school['address'] ?: 'Address not recorded')) ?></p></div></article><?php endforeach; ?></div>
    </section>
    <section class="school-report-document-section school-report-print-keep">
      <header><span class="eyebrow">RESPONSE AND IMPACT</span><h2>Casualties &amp; police</h2></header>
      <dl class="school-report-facts school-report-impact"><div><dt>Casualties</dt><dd><?= e($report['casualties_amount']) ?></dd></div><div><dt>Injured</dt><dd><?= e($report['casualties_injured']) ?></dd></div><div><dt>Dead</dt><dd><?= e($report['casualties_dead']) ?></dd></div><div><dt>Police reported</dt><dd><?= e($report['police_reported'] ?: 'Not recorded') ?></dd></div><div><dt>Police arrived</dt><dd><?= e($report['police_arrived'] ?: 'Not recorded') ?></dd></div></dl>
    </section>
    <section class="school-report-document-section">
      <header><span class="eyebrow">INCIDENT REPORT</span><h2>Account of the incident</h2></header>
      <div class="school-report-prose"><?php foreach (ERCHub\SchoolReportRepository::narrativeParagraphs($report['incident_report'] ?: 'No account recorded yet.') as $paragraph): ?><p><?= nl2br(e($paragraph)) ?></p><?php endforeach; ?></div>
    </section>
    <section class="school-report-document-section">
      <header><span class="eyebrow"><span class="screen-only">FOLLOW-UP</span><span class="school-report-print-only">UPDATES</span></span><h2>Incident updates</h2></header>
      <div class="school-report-updates">
        <?php if ($report['updates'] === []): ?><p class="muted">No updates recorded.</p><?php endif; ?>
        <?php foreach ($report['updates'] as $update): ?>
          <?php
          $updateBody = (string) ($update['body'] ?? '');
          $keepUpdateTogether = mb_strlen($updateBody) <= 1200 && substr_count($updateBody, "\n") <= 10;
          ?>
          <article<?= $keepUpdateTogether ? ' class="school-report-print-keep"' : '' ?>>
            <time><?= e($update['when'] ?: 'Update') ?></time>
            <?php foreach (ERCHub\SchoolReportRepository::narrativeParagraphs($updateBody) as $paragraph): ?><p><?= e($paragraph) ?></p><?php endforeach; ?>
          </article>
        <?php endforeach; ?>
      </div>
    </section>
    <?php if (!$batchPrint && !empty($canManageReports) && !empty($report['history'])): ?><details class="school-report-history"><summary>Version history · <?= e(count($report['history'])) ?> saved version<?= count($report['history']) === 1 ? '' : 's' ?></summary><ol><?php foreach ($report['history'] as $version): ?><li>Version <?= e($version['version']) ?> · <?= e($version['editor_name']) ?> · <?= e($version['edited_at']) ?></li><?php endforeach; ?></ol></details><?php endif; ?>
  </article>
  <?php endforeach; ?>
</div>
