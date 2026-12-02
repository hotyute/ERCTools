<?php
declare(strict_types=1);

if (str_starts_with((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/assets/')) return false;
require dirname(__DIR__) . '/src/bootstrap.php';
$schoolList = [];
$names = ['Coombeshead Academy', 'Hob Moor Grouville School', 'Hamd House School', 'Hob Moor Community Primary', 'Three Rivers Academy'];
$dates = ['2026-07-01', '2026-07-09', '2026-07-14', '2026-07-14', '2026-07-21'];
$case = (string) ($_GET['case'] ?? 'reference');
$count = $case === 'many' ? 31 : ($case === 'long' ? 19 : ($case === 'empty' ? 0 : 5));
for ($index = 0; $index < $count; $index++) {
    $schoolList[] = ['report_id' => $index + 1, 'incident_date' => $dates[$index % 5],
        'name' => $case === 'long' ? str_repeat('W', 120) . ' Academy ' . ($index + 1)
            : $names[$index % 5] . ($case === 'many' ? ' ' . ($index + 1) : ''), 'address' => 'Example Road, BL3 5NA'];
}
$schoolSummary = ['month' => '2026-07', 'label' => 'July 2026', 'stats' => [
    'reports' => $count, 'schools' => $count,
    'primary_incidents' => array_fill_keys(array_keys(ERCHub\SchoolReportRepository::INCIDENT_TYPES), 0) + ['unclassified' => $count],
    'school_phases' => array_fill_keys(array_keys(ERCHub\SchoolReportRepository::SCHOOL_PHASES), 0) + ['unclassified' => $count],
    'lockdowns' => array_replace(array_fill_keys(array_keys(ERCHub\SchoolReportRepository::LOCKDOWN_TYPES), 0), $count === 5
        ? ['precautionary' => 2, 'lockdown' => 2, 'evacuation' => 1] : ['lockdown' => $count]),
], 'schoolList' => $schoolList];
$generatedLabel = 'Synthetic visual fixture';
if (($_GET['shell'] ?? '') === 'hub') {
    hub_render('school-reports-summary', [
        'pageTitle' => 'UK Schools · ' . $schoolSummary['label'],
        'activePage' => 'tools-reports',
        'schoolSummary' => $schoolSummary,
        'generatedLabel' => $generatedLabel,
        'user' => ['id' => 1, 'username' => 'report-editor', 'display_name' => 'Report Editor', 'position' => 'Administrator'],
        'sessionIdleMinutes' => 0,
        'pageStyles' => ['school-monthly.css'],
        'pageScripts' => ['reports.js', 'map-callouts.js', 'school-monthly.js'],
    ]);
}
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/school-monthly.css"></head><body>
<?php require dirname(__DIR__) . '/views/school-reports-summary.php'; ?>
<script src="/assets/map-callouts.js"></script><script src="/assets/school-monthly.js"></script></body></html>
