<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/SchoolReportRepository.php';
require dirname(__DIR__) . '/src/ReportPdf.php';

use ERCHub\ReportPdf;
use ERCHub\SchoolReportRepository;

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_asset_url(string $name): string { return '/assets/' . $name; }
function hub_url(string $path): string { return $path; }

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT)");
$db->exec("INSERT INTO users VALUES (1, 'admin', 'Admin'), (2, 'reader', 'Reader'), (3, 'colleague', 'Colleague'), (4, 'observer', 'Observer')");
$db->exec("CREATE TABLE hub_report_categories (code TEXT PRIMARY KEY, name TEXT NOT NULL, region TEXT NOT NULL, school_related INTEGER NOT NULL, sort_order INTEGER NOT NULL)");
$db->exec("INSERT INTO hub_report_categories VALUES ('uk', 'UK Schools', 'uk', 1, 0), ('non_uk', 'Non-UK Schools', 'non_uk', 1, 1), ('general', 'General incidents', 'general', 0, 2)");
$db->exec("CREATE TABLE hub_school_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT, legacy_source_key TEXT, legacy_source_path TEXT,
    category_code TEXT NOT NULL DEFAULT 'uk', region TEXT NOT NULL, country TEXT NOT NULL, incident_date TEXT NOT NULL,
    source_name TEXT NOT NULL, source_url TEXT NOT NULL, incident_title TEXT NOT NULL, local_time TEXT NOT NULL,
    uk_time TEXT NOT NULL, source_date_time TEXT NOT NULL, lockdown_type TEXT NOT NULL, incident_types_json TEXT NOT NULL,
    primary_incident_type TEXT NOT NULL DEFAULT '', school_phase TEXT NOT NULL DEFAULT '',
    schools_json TEXT NOT NULL, casualties_amount INTEGER NOT NULL, casualties_injured INTEGER NOT NULL,
    casualties_dead INTEGER NOT NULL, police_reported TEXT NOT NULL, police_arrived TEXT NOT NULL,
    incident_report TEXT NOT NULL, updates_json TEXT NOT NULL, status TEXT NOT NULL, version_no INTEGER NOT NULL,
    created_by_user_id INTEGER, updated_by_user_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT DEFAULT CURRENT_TIMESTAMP
)");
$db->exec("CREATE TABLE hub_school_report_versions (
    id INTEGER PRIMARY KEY AUTOINCREMENT, report_id INTEGER NOT NULL, version_no INTEGER NOT NULL,
    snapshot_json TEXT NOT NULL, editor_user_id INTEGER, created_at TEXT DEFAULT CURRENT_TIMESTAMP,
    UNIQUE (report_id, version_no)
)");
$repo = new SchoolReportRepository($db);
$manager = ['id' => 1, 'position' => 'Administrator', 'can_manage_school_reports' => true];
$reader = ['id' => 2, 'position' => 'ERC', 'can_manage_school_reports' => false];
$colleague = ['id' => 3, 'position' => 'ERC', 'can_manage_school_reports' => false];
$observer = ['id' => 4, 'position' => 'Observer', 'can_manage_school_reports' => false];
$today = (new DateTimeImmutable('today', new DateTimeZone('Europe/London')))->format('Y-m-d');
$month = substr($today, 0, 7);
$base = [
    'category_code' => 'uk', 'incident_date' => $today, 'source_name' => 'Official source',
    'source_url' => 'https://example.org/incident', 'incident_title' => 'School lockdown',
    'local_time' => '14:45', 'uk_time' => '14:45', 'source_date_time' => '16:00',
    'lockdown_type' => 'lockdown', 'incident_types' => ['misc'],
    'primary_incident_type' => 'misc', 'school_phase' => 'secondary',
    'schools' => [['name' => 'Example Academy', 'address' => "1 School Road\nBolton"]],
    'casualties_amount' => 0, 'casualties_injured' => 0, 'casualties_dead' => 0,
    'police_reported' => '14:45', 'police_arrived' => '15:45',
    'incident_report' => 'School advised to lock down while police investigated.',
    'updates' => [['when' => '16:30', 'body' => 'Lockdown lifted.']],
];
$draft = $repo->save(null, $base + ['status' => 'draft'], $manager);
if (count($repo->overview($manager, $month)['reports']) !== 1
    || $repo->overview($reader, $month)['reports'] !== []
    || $repo->monthlyUkSummary($month)['stats']['reports'] !== 0) {
    throw new RuntimeException('Draft visibility or summary exclusion is incorrect.');
}
try {
    $repo->detail($draft['id'], $reader);
    throw new RuntimeException('A reader could see a draft.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A reader could see a draft.') throw $error;
}
$published = $repo->save($draft['id'], $base + ['status' => 'published', 'version' => 1], $manager);
if ($published['version'] !== 2 || $repo->detail($published['id'], $reader)['status'] !== 'published'
    || count($published['history']) !== 2) {
    throw new RuntimeException('Publishing, reading or version history failed.');
}
try {
    $repo->save($draft['id'], $base + ['status' => 'published', 'version' => 1], $manager);
    throw new RuntimeException('A stale report version was accepted.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A stale report version was accepted.') throw $error;
}
$nonUk = $repo->save(null, array_replace($base, [
    'category_code' => 'non_uk', 'country' => 'France', 'status' => 'published',
]), $manager);
$general = $repo->save(null, array_replace($base, [
    'category_code' => 'general', 'incident_title' => 'General incident', 'lockdown_type' => '',
    'school_phase' => 'secondary', 'schools' => [['name' => '', 'address' => '2 High Street']],
    'status' => 'published',
]), $manager);
if ($general['school_related'] || $general['school_phase'] !== '' || $general['schools'][0]['name'] !== '') {
    throw new RuntimeException('General incident fields were not generalized.');
}
$schoolReport = $general;
$canManageReports = true;
ob_start();
require dirname(__DIR__) . '/views/school-report-detail.php';
$generalHtml = ob_get_clean();
if (!str_contains($generalHtml, 'Incident locations') || !str_contains($generalHtml, 'LOCATION / COUNTRY')
    || str_contains($generalHtml, 'Affected schools') || str_contains($generalHtml, 'School type:')) {
    throw new RuntimeException('The general incident page still uses school-specific wording.');
}
$schoolReportData = $repo->overview($manager, $month);
$user = $manager;
ob_start();
require dirname(__DIR__) . '/views/school-reports.php';
$registerHtml = ob_get_clean();
if (!str_contains($registerHtml, 'data-report-categories-dialog')
    || !str_contains($registerHtml, 'data-report-category-filter')
    || !str_contains($registerHtml, 'data-report-print-all')
    || !str_contains($registerHtml, 'General incidents')) {
    throw new RuntimeException('The report category controls were not rendered.');
}
$summary = $repo->monthlyUkSummary($month);
if ($summary['stats']['reports'] !== 1 || $summary['stats']['schools'] !== 1
    || $summary['stats']['lockdowns']['lockdown'] !== 1
    || $summary['stats']['primary_incidents']['misc'] !== 1
    || $summary['stats']['school_phases']['secondary'] !== 1
    || count($summary['schoolList']) !== 1
    || count($repo->overview($reader, $month)['reports']) !== 3
    || count($repo->overview($reader, $month, 'all', 'active', 'general')['reports']) !== 1
    || count($repo->overview($reader, $month, 'non_uk')['reports']) !== 1) {
    throw new RuntimeException('Monthly UK filtering, counts or region filtering failed.');
}
$schoolSummary = $summary;
$generatedLabel = 'today';
ob_start();
require dirname(__DIR__) . '/views/school-reports-summary.php';
$monthlyHtml = ob_get_clean();
foreach (['School List', 'Incidents by Category', 'Incidents by Response Type', 'Incidents by School Type', 'Heat Map of School'] as $section) {
    if (!str_contains($monthlyHtml, $section)) throw new RuntimeException('Monthly print set is missing ' . $section);
}
if (!str_contains($monthlyHtml, $summary['schoolList'][0]['name'])) {
    throw new RuntimeException('Monthly school list did not include the published report.');
}
$pdf = ReportPdf::schoolIncident($published, 'today');
if (!str_starts_with($pdf, '%PDF-1.4') || str_contains($pdf, $published['source_url'])
    || !str_contains($pdf, $published['source_name'])
    || !str_contains($pdf, '(Incident report)') || !str_contains($pdf, '(Updates)')
    || !preg_match('/\/F2 12\.20 Tf[^\n]*\(Miscellaneous\) Tj/', $pdf)
    || !preg_match('/\/F2 11\.00 Tf[^\n]*\(Incident classification\) Tj/', $pdf)
    || !preg_match('/\/F2 9\.20 Tf[^\n]*\(Lockdown\) Tj/', $pdf)
    || !preg_match('/\/F2 7\.00 Tf[^\n]*\(Lockdown type\) Tj/', $pdf)
    || str_contains($pdf, '(Account of the incident)') || str_contains($pdf, '(Incident updates)')) {
    throw new RuntimeException('School incident PDF export failed.');
}
$generalPdf = ReportPdf::schoolIncident($general, 'today');
if (!str_starts_with($generalPdf, '%PDF-1.4') || str_contains($generalPdf, 'School details / country')) {
    throw new RuntimeException('General incident PDF export failed.');
}
if (!empty($argv[1]) && file_put_contents($argv[1], $generalPdf) === false) {
    throw new RuntimeException('The general incident PDF QA sample could not be written.');
}
try {
    $repo->saveCategories([['code' => 'uk', 'name' => 'UK Schools'], ['code' => 'non_uk', 'name' => 'Non-UK Schools'], ['code' => 'general', 'name' => 'General incidents']], ['id' => 2, 'position' => 'Manager', 'can_manage_school_reports' => true]);
    throw new RuntimeException('A report manager changed administrator-only categories.');
} catch (InvalidArgumentException $error) {
    if ($error->getMessage() === 'A report manager changed administrator-only categories.') throw $error;
}
$categories = $repo->saveCategories([
    ['code' => 'uk', 'name' => 'UK Schools', 'region' => 'uk', 'school_related' => true],
    ['code' => 'non_uk', 'name' => 'Non-UK Schools', 'region' => 'non_uk', 'school_related' => true],
    ['code' => 'general', 'name' => 'General incidents', 'region' => 'general', 'school_related' => false],
    ['code' => '', 'name' => 'Workplace', 'region' => 'general', 'school_related' => false],
], $manager);
if (count($categories) !== 4 || $categories[3]['name'] !== 'Workplace') {
    throw new RuntimeException('Report category management failed.');
}
$repo->save($published['id'], $base + ['status' => 'archived', 'version' => 2], $manager);
if ($repo->monthlyUkSummary($month)['stats']['reports'] !== 0) {
    throw new RuntimeException('Archiving did not remove the report from the summary.');
}
$archived = $repo->overview($manager, $month, 'all', 'archived');
if (count($archived['reports']) !== 1 || $archived['reports'][0]['id'] !== $published['id']
    || $repo->overview($reader, $month, 'all', 'archived')['view'] !== 'active') {
    throw new RuntimeException('Archived report retrieval or reader visibility failed.');
}
if (array_column($repo->overview($manager, $month, 'uk', 'archived', 'uk', ' BOLTON ')['reports'], 'id') !== [$published['id']]
    || $repo->overview($reader, $month, 'uk', 'archived', 'uk', 'BOLTON')['reports'] !== []
    || $repo->overview($manager, $month, 'non_uk', 'archived', 'uk', 'BOLTON')['reports'] !== []) {
    throw new RuntimeException('Print selection did not combine search, area, category and archive access.');
}
$repo->save($published['id'], $base + ['status' => 'published', 'version' => 3], $manager);
if ($repo->monthlyUkSummary($month)['stats']['reports'] !== 1) {
    throw new RuntimeException('Restoring a report did not return it to the monthly summary.');
}
$staffDraft = $repo->save(null, array_replace($base, [
    'category_code' => 'general', 'incident_title' => 'Staff report draft', 'lockdown_type' => '',
    'schools' => [['name' => '', 'address' => '3 High Street']], 'status' => 'draft',
]), $reader);
if (!$staffDraft['can_edit'] || !in_array($staffDraft['id'], array_column($repo->overview($reader, $month)['reports'], 'id'), true)
    || in_array($staffDraft['id'], array_column($repo->overview($colleague, $month)['reports'], 'id'), true)
    || in_array($staffDraft['id'], array_column($repo->overview($observer, $month)['reports'], 'id'), true)
    || $repo->detail($staffDraft['id'], $reader)['id'] !== $staffDraft['id']) {
    throw new RuntimeException('A report creator cannot continue their private draft, or it leaked to another user.');
}
$schoolReportData = $repo->overview($reader, $month);
$user = $reader;
ob_start();
require dirname(__DIR__) . '/views/school-reports.php';
$staffHtml = ob_get_clean();
if (!str_contains($staffHtml, 'data-report-new') || !str_contains($staffHtml, 'data-report-editor')
    || !str_contains($staffHtml, 'data-edit-report="' . $staffDraft['id'] . '"')
    || str_contains($staffHtml, 'data-summary-link') || str_contains($staffHtml, 'data-report-categories-dialog')) {
    throw new RuntimeException('The non-manager report creation controls are incorrect.');
}
$schoolReportData = $repo->overview($observer, $month);
$user = $observer;
ob_start();
require dirname(__DIR__) . '/views/school-reports.php';
$observerHtml = ob_get_clean();
if (str_contains($observerHtml, 'data-report-new') || str_contains($observerHtml, 'data-report-editor')) {
    throw new RuntimeException('An Observer was offered report creation controls.');
}
$staffDraft = $repo->save($staffDraft['id'], array_replace($base, [
    'category_code' => 'general', 'incident_title' => 'Staff report draft', 'lockdown_type' => '',
    'schools' => [['name' => '', 'address' => '3 High Street']], 'status' => 'draft', 'version' => 1,
]), $reader);
if ($staffDraft['version'] !== 2) throw new RuntimeException('A creator could not update their own draft.');
foreach ([
    static fn () => $repo->save(null, $base + ['status' => 'draft'], $observer),
    static fn () => $repo->save($staffDraft['id'], $base + ['status' => 'draft', 'version' => 2], $colleague),
    static fn () => $repo->save($staffDraft['id'], $base + ['status' => 'archived', 'version' => 2], $reader),
    static fn () => $repo->detail($staffDraft['id'], $colleague),
] as $forbiddenAction) {
    try {
        $forbiddenAction();
        throw new RuntimeException('A restricted report action was accepted.');
    } catch (InvalidArgumentException $error) {
        // The repository must reject this action.
    }
}
$staffPublished = $repo->save($staffDraft['id'], array_replace($base, [
    'category_code' => 'general', 'incident_title' => 'Staff report published', 'lockdown_type' => '',
    'schools' => [['name' => '', 'address' => '3 High Street']], 'status' => 'published', 'version' => 2,
]), $reader);
if ($staffPublished['status'] !== 'published' || !$staffPublished['can_edit']) {
    throw new RuntimeException('Staff publishing or access to their published report failed.');
}
$staffUpdate = array_replace($staffPublished, [
    'incident_title' => 'Staff report corrected', 'version' => $staffPublished['version'],
]);
$staffEdited = $repo->save($staffPublished['id'], $staffUpdate, $reader);
$staffReportHistory = $repo->detail($staffPublished['id'], $manager)['history'];
if ($staffEdited['id'] !== $staffPublished['id'] || $staffEdited['version'] !== 4
    || $staffEdited['status'] !== 'published' || $staffEdited['incident_title'] !== 'Staff report corrected'
    || $staffReportHistory[0]['editor_name'] !== 'Reader' || count($staffReportHistory) !== 4) {
    throw new RuntimeException('The author could not update a published report in place and record a revision.');
}
$readOnlyAuthor = array_replace($reader, ['read_only_modules' => ['school_reports']]);
$ownerEditControls = array_column($repo->overview($reader, $month)['reports'], 'can_edit', 'id');
if (empty($ownerEditControls[$staffEdited['id']]) || !empty($ownerEditControls[$published['id']])
    || $repo->detail($staffEdited['id'], $colleague)['can_edit']
    || $repo->detail($staffEdited['id'], $readOnlyAuthor)['can_edit']) {
    throw new RuntimeException('Published report editing was offered outside the correct author scope.');
}
$currentStaffUpdate = array_replace($staffUpdate, ['version' => $staffEdited['version']]);
foreach ([
    [$staffUpdate, $reader],
    [array_replace($currentStaffUpdate, ['status' => 'draft']), $reader],
    [array_replace($currentStaffUpdate, ['status' => 'archived']), $reader],
    [$currentStaffUpdate, $colleague],
    [$currentStaffUpdate, $readOnlyAuthor],
] as [$attempt, $actor]) {
    try {
        $repo->save($staffEdited['id'], $attempt, $actor);
        throw new RuntimeException('A stale or unauthorised published report update was accepted.');
    } catch (InvalidArgumentException $error) {
        // The repository must reject this action.
    }
}
$observerWriter=array_replace($observer,['observer_modules'=>['school_reports'],'observer_write_modules'=>['school_reports']]);
$observerDraft=$repo->save(null,array_replace($base,['incident_title'=>'Observer draft','status'=>'draft']),$observerWriter);
if (!$observerDraft['can_edit']) throw new RuntimeException('An Observer with Report writing cannot edit their own draft.');
$printReports = $repo->overview($observer, $month, 'all', 'active', 'all', ' BOLTON ')['reports'];
if (array_column($printReports, 'id') !== [$nonUk['id'], $published['id']]) {
    throw new RuntimeException('Print selection changed register order or included a private draft.');
}
$schoolReportBatch = ['reports' => $printReports, 'month' => $month, 'register_url' => '/tools/reports?q=BOLTON'];
ob_start();
require dirname(__DIR__) . '/views/school-report-detail.php';
$batchHtml = ob_get_clean();
if (substr_count($batchHtml, 'INCIDENT RECORD #') !== 2
    || substr_count($batchHtml, 'Lockdown lifted.') !== 2
    || str_contains($batchHtml, 'Observer draft')
    || !str_contains($batchHtml, '2 matching reports')
    || substr_count($batchHtml, 'class="school-report-print-only">Official source') !== 2
    || substr_count($batchHtml, 'class="school-report-print-only">UPDATES') !== 2
    || substr_count($batchHtml, 'class="screen-only"><a href="https://example.org/incident"') !== 2
    || !str_contains($batchHtml, 'data-print-report-batch')) {
    throw new RuntimeException('The print view did not render the full matching reports.');
}
foreach ([fn()=>$repo->save($observerDraft['id'],array_replace($base,['status'=>'draft','version'=>$observerDraft['version']]),$observer),
    fn()=>$repo->save($staffEdited['id'],$currentStaffUpdate,$observerWriter)] as $forbidden) {
    try { $forbidden(); throw new LogicException('Observer Report access exceeded its writing scope.'); } catch (InvalidArgumentException) {}
}
foreach ([
    ['https://example.org/story?utm_source=chatgpt.com', 'https://example.org/story'],
    ['https://example.org/story?id=10&utm_source=chatgpt.com#details', 'https://example.org/story?id=10#details'],
    ['https://example.org/story?x=a%20b&UTM%5FSource=chatgpt%2Ecom&x=2&utm_source=facebook#view', 'https://example.org/story?x=a%20b&x=2&utm_source=facebook#view'],
    ['https://example.org/story?utm_source=perplexity.ai&utm_source=claude.ai&utm_source=copilot.microsoft.com', 'https://example.org/story'],
    ['https://example.org/chatgpt?utm_source=newsletter&topic=ai#chatgpt', 'https://example.org/chatgpt?utm_source=newsletter&topic=ai#chatgpt'],
] as [$url, $expectedUrl]) {
    if (SchoolReportRepository::cleanSourceLink($url) !== $expectedUrl
        || SchoolReportRepository::cleanSourceLink($expectedUrl) !== $expectedUrl) {
        throw new RuntimeException('Report source link cleanup changed the destination or retained AI tracking.');
    }
}
$trackedUrl = 'https://example.org/story?edition=morning&utm_source=chatgpt.com';
$cleanUrl = 'https://example.org/story?edition=morning';
$sourceName = 'Example News (ChatGPT)';
$cleanReport = $repo->save(null, array_replace($base, [
    'status' => 'published', 'source_name' => $sourceName, 'source_url' => $trackedUrl,
]), $manager);
$stored = $db->query('SELECT source_name, source_url FROM hub_school_reports WHERE id = ' . $cleanReport['id'])->fetch(PDO::FETCH_ASSOC);
if ($stored !== ['source_name' => $sourceName, 'source_url' => $cleanUrl]) {
    throw new RuntimeException('Saving a report did not store clean source fields.');
}
$legacy = $db->prepare('UPDATE hub_school_reports SET source_url = ? WHERE id = ?');
$legacy->execute([$trackedUrl, $cleanReport['id']]);
$detail = $repo->detail($cleanReport['id'], $reader);
$register = $repo->overview($reader, $month, search: 'Example News')['reports'];
if ($detail['source_name'] !== $sourceName || $detail['source_url'] !== $cleanUrl
    || (array_column($register, 'source_url', 'id')[$cleanReport['id']] ?? null) !== $cleanUrl) {
    throw new RuntimeException('Older source fields were not cleaned in the report detail and register.');
}
echo "School report workflow, source cleanup and PDF checks passed.\n";
