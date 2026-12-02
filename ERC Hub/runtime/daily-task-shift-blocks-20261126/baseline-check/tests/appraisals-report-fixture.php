<?php

declare(strict_types=1);

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_path(): string { return '/resources/appraisals'; }
function hub_asset_url(string $asset): string { return '/assets/' . $asset; }
function hub_avatar_style(array $person): string { return 'background:#e4ebf0;color:#294658'; }
function hub_initials(array $person): string { return 'JT'; }

$manager = getenv('APPRAISAL_FIXTURE_ROLE') !== 'employee';
$empty = getenv('APPRAISAL_FIXTURE_EMPTY') === '1';
$user = ['id' => $manager ? 1 : 2, 'username' => $manager ? 'example.appraiser' : 'example.employee',
    'display_name' => $manager ? 'Alex Morgan' : 'Jordan Taylor', 'position' => $manager ? 'Manager' : 'ERC',
    'can_manage_appraisals' => $manager, 'can_edit_rota' => false, 'can_review_leave' => false];
$siteSettings = ['organisation_label' => 'ERC MANAGEMENT HUB', 'portal_name' => 'ERC Hub'];
$grades = [
    ['id' => 1, 'code' => 'A+', 'name' => 'Exceptional', 'description' => 'Consistently exceeds expectations.', 'colour' => '#2F6B56', 'score' => 5, 'active' => true, 'display_order' => 10],
    ['id' => 2, 'code' => 'A', 'name' => 'Meets expectations', 'description' => 'Consistent, effective performance.', 'colour' => '#476B91', 'score' => 4, 'active' => true, 'display_order' => 20],
    ['id' => 3, 'code' => 'DEVELOPING', 'name' => 'Development required', 'description' => 'Further support is required.', 'colour' => '#89662D', 'score' => 2, 'active' => true, 'display_order' => 30],
    ['id' => 4, 'code' => 'B', 'name' => 'Historic grade', 'description' => 'A retained, retired grade.', 'colour' => '#6E6287', 'score' => 3, 'active' => false, 'display_order' => 40],
];
$criteria = [
    ['id' => 1, 'name' => 'Quality and accuracy', 'description' => 'Accuracy of records, attention to detail and adherence to procedure.', 'active' => true, 'display_order' => 10],
    ['id' => 2, 'name' => 'Communication and teamwork', 'description' => 'Clear handovers, constructive communication and support for colleagues.', 'active' => true, 'display_order' => 20],
    ['id' => 3, 'name' => 'Professional development', 'description' => 'Completion of required reading and application of learning.', 'active' => true, 'display_order' => 30],
    ['id' => 4, 'name' => 'Historical criterion', 'description' => 'Retained from the original review framework.', 'active' => false, 'display_order' => 40],
];
$appraisal = [
    'id' => 42, 'subject_user_id' => 2, 'subject_name' => 'Jordan Taylor', 'subject_username' => 'example.employee', 'subject_position' => 'ERC',
    'reviewer_user_id' => 1, 'reviewer_name' => 'Alex Morgan', 'period_start' => '2026-01-01', 'period_end' => '2026-09-30',
    'period_label' => '1 Jan – 30 Sept 2026', 'meeting_at' => '2026-10-07T10:30:00+01:00', 'meeting_reminder_offsets' => [1440, 60],
    'status' => 'acknowledged', 'status_label' => 'Acknowledged', 'overall_grade_id' => 1, 'overall_grade_code' => 'A+',
    'overall_grade_name' => 'Exceptional', 'overall_grade_colour' => '#2F6B56', 'overall_grade_score' => 5,
    'summary' => "Jordan has demonstrated consistent judgement and accuracy throughout the review period. Operational records have been completed to a high standard, with clear handovers and timely escalation of issues.\n\nThe overall assessment reflects sustained contribution and a constructive approach to improvement.",
    'achievements' => "Maintained accurate shift records and supported the introduction of revised handover guidance.\nCompleted all assigned reading within the agreed timescales.",
    'development_needs' => 'Continue developing confidence in incident review and complete the advanced reporting workshop. Protected time and mentoring will be provided.',
    'employee_comment' => 'I appreciate the feedback and the opportunity to develop my reporting skills. The agreed objectives are clear and achievable.',
    'employee_responded_at' => '2026-10-07T11:15:00+01:00', 'employee_acknowledged_at' => '2026-10-07T11:15:00+01:00',
    'updated_at' => '2026-10-07T11:15:00+01:00', 'version' => 3, 'objective_count' => 2,
];
$ratings = [];
foreach ($criteria as $index => $criterion) {
    $grade = $grades[$index];
    $ratings[] = ['id' => $index + 1, 'criterion_id' => $criterion['id'], 'criterion_name' => $criterion['name'], 'criterion_description' => $criterion['description'],
        'grade_id' => $grade['id'], 'grade_code' => $grade['code'], 'grade_name' => $grade['name'], 'grade_colour' => $grade['colour'],
        'manager_comment' => ['Records were accurate and complete. Sample checks found no material omissions.', 'Handovers provided clear context and colleagues reported constructive support.', 'Required reading is complete. The next priority is applying advanced reporting methods.', 'Evidence retained from the original assessment.'][ $index ], 'display_order' => $criterion['display_order']];
}
$objectives = [
    ['id' => 1, 'title' => 'Complete advanced incident reporting training', 'description' => 'Attend the workshop and produce two reviewed practice reports.', 'success_measure' => 'Both reports meet the agreed evidence and clarity standards.', 'due_date' => '2026-12-15', 'status' => 'in_progress', 'employee_update' => 'Workshop booked; first practice report is in preparation.', 'display_order' => 10],
    ['id' => 2, 'title' => 'Review and improve handover consistency', 'description' => 'Review a representative set of handovers and propose a short checklist.', 'success_measure' => 'Checklist agreed with the team and used consistently for four weeks.', 'due_date' => '2027-01-31', 'status' => 'planned', 'employee_update' => '', 'display_order' => 20],
];
$interviewBank = [['id' => 9, 'prompt' => 'Which aspect of the role would you most like to develop?', 'category_id' => 1, 'answer_type' => 'text', 'options' => [], 'active' => true, 'display_order' => 10]];
$detail = [
    'appraisal' => $appraisal, 'ratings' => $ratings, 'objectives' => $objectives,
    'events' => [['id' => 1, 'message' => 'Appraisal shared with employee', 'actor_name' => 'Alex Morgan', 'created_at' => '2026-10-07T10:50:00+01:00', 'old_value' => 'draft', 'new_value' => 'shared'],
        ['id' => 2, 'message' => 'Employee acknowledged the appraisal', 'actor_name' => 'Jordan Taylor', 'created_at' => '2026-10-07T11:15:00+01:00', 'old_value' => 'shared', 'new_value' => 'acknowledged']],
    'can_manage' => $manager, 'can_prepare' => $manager, 'can_edit' => $manager, 'can_respond' => !$manager,
    'grades' => $manager ? $grades : [], 'criteria' => $manager ? $criteria : [],
    'objective_statuses' => ['planned', 'in_progress', 'completed', 'deferred'], 'preparation' => [], 'interview_questions' => [],
];
if ($manager) {
    $detail['appraisal']['private_notes'] = 'Fixture manager-only note: arrange mentoring before the workshop.';
    $detail['interview_questions'] = [['id' => 9, 'bank_question_id' => 9, 'prompt' => $interviewBank[0]['prompt'], 'answer_type' => 'text', 'options' => [], 'response' => null, 'display_order' => 10]];
}
$draft = $detail;
$draft['appraisal'] = array_replace($detail['appraisal'], ['id' => 43, 'status' => 'draft', 'status_label' => 'Private draft',
    'overall_grade_id' => null, 'overall_grade_code' => null, 'overall_grade_name' => null, 'overall_grade_colour' => null,
    'summary' => '', 'employee_comment' => '', 'employee_acknowledged_at' => null, 'employee_responded_at' => null, 'objective_count' => 0]);
$draft['ratings'] = []; $draft['objectives'] = []; $draft['events'] = [];
$long = $detail;
$long['appraisal'] = array_replace($detail['appraisal'], ['id' => 44, 'subject_name' => 'Morgan <img src=x onerror=alert(1)> Avery', 'subject_position' => 'Senior operational development coordinator',
    'overall_grade_id' => 3, 'overall_grade_code' => 'DEVELOPING', 'overall_grade_name' => 'Development required', 'overall_grade_colour' => '#89662D',
    'summary' => str_repeat('A detailed, carefully recorded assessment with complete supporting context. ', 65)]);
$long['ratings'][0]['manager_comment'] = str_repeat('Supporting evidence retained in full. ', 80) . '<script>unsafe()</script>';
$records = $empty ? [] : ($manager ? [$appraisal, $draft['appraisal'], $long['appraisal']] : [$appraisal]);
$own = $detail;
$own['appraisal'] = array_replace($appraisal, ['id' => 45, 'subject_user_id' => 1, 'subject_name' => 'Alex Morgan', 'subject_username' => 'example.appraiser', 'subject_position' => 'Manager', 'reviewer_user_id' => 3, 'reviewer_name' => 'Casey Reid']);
$own['can_respond'] = $manager;
$own['can_prepare'] = false;
$own['interview_questions'] = [];
if (!$empty && $manager && getenv('APPRAISAL_FIXTURE_OWN_RECORD') === '1') $records[] = $own['appraisal'];
$view = $manager && getenv('APPRAISAL_FIXTURE_VIEW') === 'all' ? 'all' : 'mine';
if ($view === 'mine') $records = array_values(array_filter($records, static fn (array $record): bool => $record['subject_user_id'] === $user['id']));
$fixtureStats = ['total' => count($records), 'draft' => 0, 'awaiting_employee' => 0, 'acknowledged' => 0, 'finalised' => 0];
foreach ($records as $record) {
    $key = $record['status'] === 'shared' ? 'awaiting_employee' : $record['status'];
    if (isset($fixtureStats[$key])) $fixtureStats[$key]++;
}
$appraisalData = [
    'year' => (int) (getenv('APPRAISAL_FIXTURE_YEAR') ?: 2026), 'years' => [2026, 2025], 'view' => $view, 'can_manage' => $manager, 'records' => $records,
    'stats' => $fixtureStats,
    'people' => $manager ? [['id' => 2, 'name' => 'Jordan Taylor', 'position' => 'ERC']] : [],
    'grades' => $manager ? $grades : [], 'criteria' => $manager ? $criteria : [], 'objective_statuses' => $detail['objective_statuses'],
    'interview_bank' => $manager ? $interviewBank : [], 'interview_categories' => $manager ? [['id' => 1, 'name' => 'Development', 'display_order' => 10]] : [],
];
$liveRevision = 1;
ob_start();
if (getenv('APPRAISAL_FIXTURE_REPORT') === '1') {
    $reportType = 'appraisal'; $appraisalDetail = $detail; $generatedLabel = '7 October 2026, 11:30';
    $backUrl = '/resources/appraisals'; $pdfUrl = '/resources/appraisals/42/summary?format=pdf';
    require dirname(__DIR__) . '/views/report.php';
} else {
    require dirname(__DIR__) . '/views/appraisals.php';
}
$content = ob_get_clean();
$content .= '<script id="appraisal-test-details" type="application/json">' . json_encode([42 => $detail, 43 => $draft, 44 => $long, 45 => $own], JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
$pageTitle = 'Appraisals'; $activePage = 'appraisals'; $csrfToken = 'local-test-token';
$accountPreferences = ['appraisal_font' => getenv('APPRAISAL_FIXTURE_FONT') === 'formal' ? 'formal' : 'tahoma'];
require dirname(__DIR__) . '/views/layout.php';
