<?php
$summary = $schoolSummary;
$stats = $summary['stats'];
$monthQuery = rawurlencode($summary['month']);
$count = (int) $stats['reports'];
$percent = static fn (int $value): int => $count ? (int) round($value * 100 / $count) : 0;
$categoryLabels = ERCHub\SchoolReportRepository::INCIDENT_TYPES + ['unclassified' => 'Not assigned'];
$phaseLabels = ERCHub\SchoolReportRepository::SCHOOL_PHASES + ['unclassified' => 'Not assigned'];
$categoryColours = ['shooting' => '#2865e8', 'bombing' => '#e02229', 'stabbing' => '#9b49da', 'fighting' => '#d84ea4', 'siege' => '#2293a3', 'vehicle_weapon' => '#e1aa20', 'malicious_email' => '#ff8118', 'misc' => '#18bb4c', 'unclassified' => '#a9b4c4'];
$responseColours = ['partial' => '#2865e8', 'precautionary' => '#16bc4a', 'lockdown' => '#f11b24', 'evacuation' => '#ff8118'];
$phaseColours = ['primary' => '#0969ff', 'secondary' => '#ff1a23', 'further' => '#ff8a00', 'higher' => '#18bf49', 'unclassified' => '#9baabb'];
$categoryChartCounts = $stats['primary_incidents'];
$phaseChartCounts = $stats['school_phases'];
if (!$categoryChartCounts['unclassified']) unset($categoryChartCounts['unclassified']);
if (!$phaseChartCounts['unclassified']) unset($phaseChartCounts['unclassified']);
$schoolPages = array_chunk($summary['schoolList'], 15) ?: [[]];
$donut = static function (array $counts, array $colours) use ($count): string {
    $stops = [];
    $start = 0.0;
    foreach ($counts as $key => $value) {
        if ($value < 1) continue;
        $end = $start + $value * 100 / max(1, $count);
        $stops[] = ($colours[$key] ?? '#9baabb') . ' ' . $start . '% ' . $end . '%';
        $start = $end;
    }
    return 'conic-gradient(' . ($stops ? implode(', ', $stops) : '#dbe4ee 0 100%') . ')';
};
$logo = hub_asset_url('ag-lockdown-logo.png');
$watermark = hub_asset_url('ag-lockdown-watermark.png');
?>
<div class="page-content school-reports-page school-monthly-page" data-report-page data-monthly-summary>
  <header class="panel school-report-document-bar screen-only"><div class="school-report-document-brand"><img src="<?= e($logo) ?>" alt="AG Lockdown"><div><span class="eyebrow">UK SCHOOL LOCKDOWN · MONTHLY PRINT SET</span><h2><?= e($summary['label']) ?></h2><p><?= e($count) ?> published incident reports · <?= e($stats['schools']) ?> schools</p></div></div><div class="hero-actions"><a class="button ghost button-link" href="<?= e(hub_url('/tools/reports?month=' . $monthQuery)) ?>">← Register</a><button class="button primary" type="button" data-print-report>Print / Save PDF</button></div></header>
  <nav class="monthly-print-order panel screen-only" aria-label="Monthly report pages"><span>PRINT ORDER</span><a href="#monthly-cover">Cover</a><a href="#monthly-schools">School list</a><a href="#monthly-category">Category</a><a href="#monthly-response">Response type</a><a href="#monthly-phase">School type</a><a href="#monthly-map">Heat map</a></nav>
  <main class="monthly-sheets">
    <section class="monthly-sheet monthly-cover" id="monthly-cover" aria-label="Cover page">
      <div class="monthly-cover-stripes" aria-hidden="true"><i></i><i></i><i></i><i></i></div><div class="monthly-cover-dots" aria-hidden="true"></div>
      <div class="monthly-cover-content">
        <div class="monthly-cover-lock" aria-hidden="true"><svg viewBox="0 0 128 128" fill="none"><path d="M64 9.5c18.2 14.2 34.8 16.1 47 18.2v23.5c0 32-19.7 54.2-47 67.3-27.3-13.1-47-35.3-47-67.3V27.7c12.2-2.1 28.8-4 47-18.2z" stroke="currentColor" stroke-width="7" stroke-linejoin="round"/><path d="M49.5 62.5V50a14.5 14.5 0 0 1 29 0v12.5" stroke="currentColor" stroke-width="7" stroke-linecap="round"/><rect x="42" y="59" width="44" height="38" rx="8" fill="currentColor"/><path d="M64 72v13" stroke="white" stroke-width="7" stroke-linecap="round"/><circle cx="64" cy="72" r="5.8" fill="white"/></svg></div>
        <h1>UK School Lockdown</h1><div class="monthly-cover-rule" aria-hidden="true"><i></i><i></i><i></i><i></i></div><p>Incident Report Summary</p>
        <strong class="monthly-cover-month"><svg viewBox="0 0 64 64" fill="none" aria-hidden="true"><rect x="10" y="14" width="44" height="42" rx="7" stroke="currentColor" stroke-width="5"/><path d="M10 26h44M22 8v12M42 8v12" stroke="currentColor" stroke-width="5" stroke-linecap="round"/><path d="M21 36h6M31 36h6M41 36h6M21 46h6M31 46h6M41 46h6" stroke="currentColor" stroke-width="4" stroke-linecap="round"/></svg><span class="monthly-cover-date-divider" aria-hidden="true"></span><span><?= e($summary['label']) ?></span></strong>
      </div>
      <img class="monthly-cover-watermark" src="<?= e($watermark) ?>" alt="" aria-hidden="true"><img class="monthly-cover-logo" src="<?= e($logo) ?>" alt="AG Lockdown">
    </section>
    <?php foreach ($schoolPages as $pageNumber => $schoolsOnPage): ?>
    <section class="monthly-sheet monthly-school-list" id="<?= $pageNumber === 0 ? 'monthly-schools' : 'monthly-schools-' . ($pageNumber + 1) ?>" aria-labelledby="monthly-schools-title-<?= e($pageNumber) ?>">
      <div class="monthly-list-content"><h2 id="monthly-schools-title-<?= e($pageNumber) ?>">School List</h2>
      <p><?= e($summary['label']) ?> · <?= e($stats['schools']) ?> schools in <?= e($count) ?> incident reports<span data-school-page-label><?= count($schoolPages) > 1 ? ' · Page ' . ($pageNumber + 1) . ' of ' . count($schoolPages) : '' ?></span></p>
      <?php if ($summary['schoolList'] === []): ?><div class="monthly-empty">No published UK school reports for this month.</div><?php endif; ?>
      <div class="monthly-schools-rows"><?php foreach ($schoolsOnPage as $school): ?><div class="monthly-school-row"><time datetime="<?= e($school['incident_date']) ?>"><?= e((new DateTimeImmutable($school['incident_date']))->format('d.m.Y')) ?></time><strong><?= e($school['name']) ?></strong><a class="screen-only" href="<?= e(hub_url('/tools/reports/' . $school['report_id'])) ?>" aria-label="Open report for <?= e($school['name']) ?>">↗</a></div><?php endforeach; ?></div></div>
      <img class="monthly-list-watermark" src="<?= e($watermark) ?>" alt="" aria-hidden="true"><img class="monthly-list-logo" src="<?= e($logo) ?>" alt="AG Lockdown">
    </section>
    <?php endforeach; ?>
    <?php foreach ([
        ['category', 'School / College Incidents by Category', $categoryChartCounts, $categoryLabels, $categoryColours, 'Category Breakdown', 'One primary category is counted per incident report. For multiple classifications, choose the primary category in the report editor.'],
        ['response', 'School / College Incidents by Response Type', $stats['lockdowns'], ERCHub\SchoolReportRepository::LOCKDOWN_TYPES, $responseColours, 'Response Breakdown', 'One response type is counted per incident report. Mixed procedures use the selected lockdown classification.'],
    ] as [$slug, $title, $values, $labels, $colours, $breakdownTitle, $method]): ?>
    <section class="monthly-sheet monthly-chart-sheet" id="monthly-<?= e($slug) ?>" aria-labelledby="monthly-<?= e($slug) ?>-title"><div class="monthly-chart-heading"><h2 id="monthly-<?= e($slug) ?>-title"><?= e($title) ?></h2><p>Based on <b><?= e($count) ?></b> Incident Reports for the period of <b><?= e($summary['label']) ?></b></p><?php require __DIR__ . '/_school-report-total.php'; ?></div><div class="monthly-category-grid"><div class="monthly-chart-graphic"><div class="monthly-donut" style="--donut:<?= e($donut($values, $colours)) ?>"><div><strong><?= e($count) ?></strong><span>INCIDENTS</span></div></div><div class="monthly-chart-legend"><?php foreach ($values as $key => $value): if (!$value) continue; ?><div><i style="background:<?= e($colours[$key]) ?>"></i><span><?= e($labels[$key]) ?><small><?= e($value) ?> (<?= e($percent($value)) ?>%)</small></span></div><?php endforeach; ?></div></div><div class="monthly-breakdown"><h3><span>◕</span> <?= e($breakdownTitle) ?></h3><div class="monthly-table-head"><span><?= $slug === 'category' ? 'Category' : 'Response type' ?></span><span>Incidents</span><span>%</span></div><?php foreach ($values as $key => $value): ?><div class="monthly-breakdown-row"><span><i style="background:<?= e($colours[$key]) ?>"></i><?= e($labels[$key]) ?></span><strong><?= e($value) ?></strong><b><?= e($percent($value)) ?>%</b></div><?php endforeach; ?></div></div><?php if ($slug === 'response') require __DIR__ . '/_school-response-cards.php'; ?><p class="monthly-method"><?= e($method) ?></p></section>
    <?php endforeach; ?>
    <section class="monthly-sheet monthly-chart-sheet" id="monthly-phase" aria-labelledby="monthly-phase-title"><div class="monthly-chart-heading"><h2 id="monthly-phase-title">School / College Incidents by School Type</h2><p>Classified from <b><?= e($count) ?></b> Incident Reports for the period of <b><?= e($summary['label']) ?></b></p><?php require __DIR__ . '/_school-report-total.php'; ?></div><div class="monthly-bars" style="--school-phase-count:<?= count($phaseChartCounts) ?>" role="img" aria-label="Incidents by school type"><?php foreach ($phaseChartCounts as $key => $value): ?><div class="monthly-bar-column"><strong><?= e($value) ?> (<?= e($percent($value)) ?>%)</strong><div class="monthly-bar-track"><i style="height:<?= e($count ? max(1, $value * 100 / $count) : 1) ?>%;background:<?= e($phaseColours[$key]) ?>"></i></div><span><?= e($phaseLabels[$key]) ?></span></div><?php endforeach; ?></div><div class="monthly-phase-footer"><div><b>Total incidents</b><strong><?= e($count) ?></strong></div><div><b>Methodology</b><p>One school phase per incident report. Mixed-age schools should use their main phase.</p></div><div><b>Breakdown</b><p><?php foreach ($stats['school_phases'] as $key => $value): if (!$value) continue; ?><span style="color:<?= e($phaseColours[$key]) ?>"><?= e($phaseLabels[$key]) ?>: <?= e($value) ?>. </span><?php endforeach; ?></p></div></div></section>
    <section class="monthly-sheet monthly-heatmap" id="monthly-map" aria-labelledby="monthly-map-title" data-monthly-map><h2 id="monthly-map-title">Heat Map of School / College Incidents</h2><p><?= e($summary['label']) ?> · <?= e($count) ?> reports at school postcode locations</p><div class="monthly-map-body"><div class="monthly-map-tools screen-only" data-map-tools hidden><small>Zoom in to read labels; drag or scroll to explore.</small><div role="group" aria-label="Heatmap Zoom"><button type="button" data-map-zoom="out" aria-label="Zoom Out">−</button><button type="button" data-map-zoom="fit" aria-label="Fit Whole Map">Fit</button><button type="button" data-map-zoom="in" aria-label="Zoom In">＋</button></div></div><div class="monthly-map-plot" data-map-plot data-map-land-url="<?= e(hub_asset_url('british-isles-land.json')) ?>"><div class="monthly-map-placeholder">Locating school postcodes…</div></div><div class="monthly-map-key"><b>Incident density</b><i aria-hidden="true"></i><span><small>Lower</small><small>Higher</small></span></div></div><p class="monthly-map-note" data-map-note>Location markers use postcodes from published school addresses. Schools without a valid postcode are listed but not plotted.</p><script type="application/json" data-map-schools><?= json_encode($summary['schoolList'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script></section>
  </main><p class="monthly-generated-note screen-only">Generated <?= e($generatedLabel) ?> from published UK reports. Drafts, archived reports and Non-UK reports are excluded.</p>
</div>
