<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/NotificationRepository.php';
require dirname(__DIR__) . '/src/AppraisalRepository.php';

function check(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }

$db = new Pdo\Sqlite('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->createFunction('FIELD', static fn ($value, ...$choices) => ($index = array_search($value, $choices, true)) === false ? 0 : $index + 1);
$db->createFunction('YEAR', static fn ($value) => (int) substr((string) $value, 0, 4));
$db->createFunction('DATE_FORMAT', static fn ($value, $format) => $value === null ? null : gmdate('Y-m-d\TH:i:s\Z', strtotime($value)));
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, position TEXT, active INTEGER, initials TEXT, avatar_colour TEXT)');
$db->exec("INSERT INTO users VALUES (1, 'admin', 'Administrator', 'Administrator', 1, 'AD', ''), (2, 'employee', 'Employee', 'ERC', 1, 'EM', ''), (3, 'other', 'Other', 'ERC', 1, 'OT', '')");
$db->exec('CREATE TABLE hub_appraisals (id INTEGER PRIMARY KEY, subject_user_id INTEGER, subject_name TEXT, subject_username TEXT, subject_position TEXT,
    reviewer_user_id INTEGER, reviewer_name TEXT, period_start TEXT, period_end TEXT, meeting_at TEXT, status TEXT,
    overall_grade_code TEXT, overall_grade_name TEXT, overall_grade_colour TEXT, overall_grade_score REAL,
    employee_acknowledged_at TEXT, shared_at TEXT, finalised_at TEXT, created_at TEXT, updated_at TEXT)');
$db->exec('CREATE TABLE hub_appraisal_objectives (id INTEGER PRIMARY KEY, appraisal_id INTEGER)');
$db->exec('CREATE TABLE hub_appraisal_ratings (id INTEGER PRIMARY KEY, appraisal_id INTEGER, grade_id INTEGER)');
$db->exec('CREATE TABLE hub_appraisal_grades (id INTEGER, code TEXT, name TEXT, description TEXT, score REAL, colour TEXT, display_order INTEGER, active INTEGER)');
$db->exec('CREATE TABLE hub_appraisal_criteria (id INTEGER, name TEXT, description TEXT, display_order INTEGER, active INTEGER)');
$db->exec('CREATE TABLE hub_appraisal_interview_categories (id INTEGER, name TEXT, display_order INTEGER)');
$db->exec('CREATE TABLE hub_appraisal_interview_bank (id INTEGER, category_id INTEGER, prompt TEXT, answer_type TEXT, options_json TEXT, active INTEGER, display_order INTEGER)');
$insert = $db->prepare('INSERT INTO hub_appraisals (id, subject_user_id, subject_name, subject_username, subject_position, reviewer_user_id, reviewer_name, period_start, period_end, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, ?, ?)');
$seed = static function (int $id, int $subject, string $status, int $year = 2026) use ($insert): void {
    $insert->execute([$id, $subject, 'Person ' . $subject, 'person-' . $subject, 'ERC', 'Administrator', "$year-01-01", "$year-12-31", $status, "$year-01-01 10:00:00", "$year-01-01 10:00:00"]);
};
$seed(1, 1, 'shared'); $seed(2, 2, 'shared'); $seed(3, 3, 'draft'); $seed(4, 2, 'draft');
$seed(5, 2, 'acknowledged', 2025); $seed(6, 3, 'finalised', 2024); $seed(7, 2, 'archived');
$repo = new ERCHub\AppraisalRepository($db, new ERCHub\NotificationRepository($db));
$admin = ['id' => 1, 'position' => 'Administrator', 'can_manage_appraisals' => true];
$employee = ['id' => 2, 'position' => 'ERC', 'can_manage_appraisals' => false];
$granted = $employee + []; $granted['can_manage_appraisals'] = true;
$ids = static fn (array $data): array => array_column($data['records'], 'id');
$my = $repo->overview($admin, 2026, 'mine');
check($ids($my) === [1], 'My appraisals must mean the subject, not reviews entered or conducted by this person.');
check($my['view'] === 'mine' && $my['stats']['total'] === 1 && $my['stats']['awaiting_employee'] === 1, 'The personal view must have personal counts.');
check($my['years'] === [2026], 'The personal year picker must not include other employees’ years.');
$all = $repo->overview($admin, 2026, 'all');
check(count($all['records']) === 5 && $all['stats']['draft'] === 2 && $all['view'] === 'all', 'The authorised All view must contain company records and counts.');
check($all['years'] === [2026, 2025, 2024], 'All appraisals must have the company year picker.');
check($repo->overview($admin, 2026)['view'] === 'all', 'Existing overview callers must retain their automatic authorised scope.');
check(count($repo->overview($granted, 2026, 'all')['records']) === 5, 'A granted non-Administrator must be able to use All.');
check($ids($repo->overview($employee, 2026, 'mine')) === [2], 'Employees must never see anyone else’s records, private drafts or archived appraisals.');
check($repo->overview($employee, 2026)['view'] === 'mine', 'Unassigned automatic callers must remain personal.');
try {
    $repo->overview($employee, 2026, 'all');
    throw new LogicException('Direct All requests must be rejected without the management power.');
} catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
try { $repo->overview($admin, 2026, 'unknown'); throw new RuntimeException('Unknown views must be rejected.'); } catch (InvalidArgumentException) { }
check($repo->overview($employee, 2024, 'mine')['records'] === [], 'An empty personal year must not fall back to company records.');

// A personal review must not disappear behind the company register's existing limit.
for ($id = 100; $id < 620; $id++) $seed($id, 3, 'shared');
$seed(9999, 1, 'finalised');
check(count($repo->overview($admin, 2026, 'mine')['records']) === 2, 'The subject filter must run before the existing record limit.');
echo "Appraisal registry: personal subject scope, authorised company scope, private drafts, own counts/years, grants and direct-access rejection passed.\n";
