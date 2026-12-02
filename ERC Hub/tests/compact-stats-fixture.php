<?php
declare(strict_types=1);
function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
$module = getenv('ERC_COMPACT_STATS_MODULE');
$creatorState = ['stats' => ['total' => 27, 'active' => 23, 'inactive' => 4, 'administrators' => 3]];
$callSettings = ['stats' => ['total_calls' => 1234, 'active_categories' => 12, 'active_priorities' => 3]];
$threatData = ['stats' => ['completed' => 33, 'expected' => 62, 'missing_due' => 2, 'changes' => 1]];
$reportData = ['stats' => ['total' => 32, 'uk' => 24, 'non_uk' => 6, 'general' => 2]];
$faultData = ['stats' => ['active' => 14, 'open' => 5, 'investigating' => 6, 'resolved' => 3]];
$assignmentGroups = [[], []]; $assignmentOutstanding = 8; $assignmentCompleted = 24; $assignmentResultCount = 31;
$cases = [
    'tests' => ['tests.php', '<section class="test-summary-strip', '</section>'],
    'accounts' => ['account-creator.php', '<section class="account-creator-stats', '</section>'],
    'call-settings' => ['call-log-settings.php', '<div class="call-admin-summary', '</div>'],
    'it' => ['it-faults.php', '<section class="fault-stat-grid', '</section>'],
    'threat' => ['threat-levels.php', '<section class="threat-stat-grid', '</section>'],
    'reports' => ['school-reports.php', '<section class="school-report-stats', '</section>'],
    'test-assignments' => ['admin.php', '<div class="assignment-admin-summary', '</div>'],
];
$outstanding = array_fill(0, 8, []); $completed = array_fill(0, 24, []);
if (!isset($cases[$module])) throw new RuntimeException('Choose a known isolated stats fixture.');
[$file, $marker, $closing] = $cases[$module];
$source = file_get_contents(dirname(__DIR__) . '/views/' . $file);
$start = strpos($source, $marker);
$end = strpos($source, $closing, $start);
if ($start === false || $end === false) throw new RuntimeException('Stats markup not found.');
// Render only the trusted repository template fragment; other page data is irrelevant.
$snippet = substr($source, $start, $end + strlen($closing) - $start);
$snippet = str_replace("__DIR__ . '/_compact-stats.php'", "dirname(__DIR__) . '/views/_compact-stats.php'", $snippet);
eval('?>' . $snippet);
