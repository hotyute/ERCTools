<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) return false;
if ($path === '/tools/reports/summary') require $root . '/tests/school-monthly-branding-fixture.php';
require $root . '/src/bootstrap.php';

$observer = ($_GET['observer'] ?? '') === '1';
$user = [
    'id' => 1, 'username' => 'test-reporter', 'display_name' => 'Test Reporter',
    'position' => $observer ? 'Observer' : 'Administrator', 'observer_modules' => ['school_reports'],
];
$common = ['user' => $user, 'sessionIdleMinutes' => 0, 'activePage' => 'tools-reports'];
if ($path === '/generic') {
    hub_render('not-found', $common + ['pageTitle' => 'Example Generic Page', 'message' => 'Example printable Hub content.']);
}
$report = [
    'id' => 71, 'incident_title' => 'First incident example', 'incident_date' => '2026-11-28',
    'lockdown_type' => 'precautionary', 'school_related' => true, 'category_name' => 'UK Schools',
    'region' => 'uk', 'country' => 'United Kingdom', 'status' => 'published', 'source_url' => 'https://example.org/incident',
    'source_name' => 'Example school statement', 'local_time' => '13:20', 'uk_time' => '13:20', 'source_date_time' => '',
    'incident_types' => ['misc'], 'primary_incident_type' => 'misc', 'school_phase' => 'secondary',
    'schools' => [['name' => 'Example Academy', 'address' => 'Example Road']],
    'casualties_amount' => 0, 'casualties_injured' => 0, 'casualties_dead' => 0, 'police_reported' => '', 'police_arrived' => '',
    'incident_report' => 'Example narrative first line. Operations returned to normal.',
    'updates' => [['when' => '28 November 2026', 'body' => 'Final status confirmed.']],
];
$common += ['pageStyles' => ['school-report-print.css'], 'pageScripts' => ['reports.js']];
if ($path === '/tools/reports/71') {
    hub_render('school-report-detail', $common + ['pageTitle' => $report['incident_title'], 'schoolReport' => $report]);
}
$paragraphs = array_map(static fn (int $index): string => "Narrative paragraph $index. " .
    str_repeat('The incident details for this synthetic print example are recorded in chronological order. ', 4), range(1, 15));
$long = array_replace($report, ['id' => 72, 'incident_title' => 'Multi-page incident example', 'incident_report' => implode("\n\n", $paragraphs)]);
$final = array_replace($report, ['id' => 73, 'incident_title' => 'Final incident example']);
hub_render('school-report-detail', $common + [
    'pageTitle' => 'Print Reports', 'schoolReportBatch' => [
        'reports' => [$report, $long, $final], 'month' => '2026-11', 'register_url' => '/tools/reports?month=2026-11',
    ],
]);
