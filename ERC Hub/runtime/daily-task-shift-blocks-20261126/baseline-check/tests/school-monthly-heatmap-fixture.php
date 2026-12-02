<?php
declare(strict_types=1);

// PHP's test server serves the real assets; all page headers come from bootstrap.
if (str_starts_with((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/assets/')) return false;
require dirname(__DIR__) . '/src/bootstrap.php';

$schoolSummary = [
    'month' => '2026-09', 'label' => 'September 2026',
    'stats' => [
        'reports' => 4, 'schools' => 5,
        'primary_incidents' => array_fill_keys(array_keys(ERCHub\SchoolReportRepository::INCIDENT_TYPES), 0) + ['unclassified' => 4],
        'school_phases' => array_fill_keys(array_keys(ERCHub\SchoolReportRepository::SCHOOL_PHASES), 0) + ['unclassified' => 4],
        'lockdowns' => array_replace(array_fill_keys(array_keys(ERCHub\SchoolReportRepository::LOCKDOWN_TYPES), 0), ['lockdown' => 4]),
    ],
    'schoolList' => [
        ['report_id' => 1, 'incident_date' => '2026-09-01', 'name' => 'Example school', 'address' => 'Example Road, BL3 5NA'],
        ['report_id' => 2, 'incident_date' => '2026-09-02', 'name' => 'Example college', 'address' => 'Example Road, BL3 5NA'],
        ['report_id' => 2, 'incident_date' => '2026-09-02', 'name' => 'Second campus', 'address' => 'Example Road, SW1A 1AA'],
        ['report_id' => 3, 'incident_date' => '2026-09-03', 'name' => 'No postcode school', 'address' => 'Example Road'],
        ['report_id' => 4, 'incident_date' => '2026-09-04', 'name' => 'Shetland example', 'address' => 'Example Road, ZE1 0AA'],
    ],
];
$generatedLabel = 'Test fixture';
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/school-monthly.css"></head><body>
<?php if (hub_path() === '/tools/reports/summary'): ?>
<?php require dirname(__DIR__) . '/views/school-reports-summary.php'; ?>
<script src="/assets/map-callouts.js"></script><script src="/assets/school-monthly.js"></script>
<?php else: ?><p>Security policy fixture</p><?php endif; ?>
</body></html>
