<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/HubSearchRepository.php';

use ERCHub\HubSearchRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public bool $readOnly = false;
    public int $reads = 0;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if ($this->readOnly && !str_starts_with($query, 'SELECT ')) throw new LogicException('Search attempted a write.');
        if ($this->readOnly) ++$this->reads;
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
@$db->sqliteCreateFunction('CONCAT_WS', static fn ($separator, ...$values): string => implode((string) $separator, array_filter($values, static fn ($value): bool => $value !== null)), -1);
@$db->sqliteCreateFunction('CONCAT', static fn (...$values): string => implode('', $values), -1);
@$db->sqliteCreateFunction('LOWER', static fn ($value): string => mb_strtolower((string) $value), 1);
// Reuse real table/column definitions, ignoring MySQL-only indexes and constraints.
$schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+) \(\n(.*?)\n\) ENGINE=/s', $schema, $tables, PREG_SET_ORDER);
$usedTables = ['hub_notice_posts','hub_notice_replies','hub_message_conversations','hub_message_participants','hub_private_messages','hub_private_message_images','hub_school_reports',
    'hub_it_faults','hub_call_logs','hub_training_staff','hub_training_items','hub_training_assignments','hub_tests','hub_test_assignments',
    'hub_question_bank','hub_countries','hub_country_staff','hub_country_components','hub_appraisals','hub_leave_requests',
    'hub_leave_hours_entries','hub_wording_templates','hub_brew_fund_entries','hub_threat_level_checks','rota_shift_types','rota_staff',
    'rota_staff_assignments','rota_entries','rota_private_notes','rota_day_notes','rota_day_note_rows','rota_supplementary_day_notes',
    'rota_cell_notes','hub_custom_notification_schedules','rota_audit_log','hub_sentryp_tracker_entries','hub_sentryp_trip_data_entries','hub_event_calendar_events','hub_development_entries'];
foreach ($tables as $table) {
    if (!in_array($table[1], $usedTables, true)) continue;
    $columns = [];
    foreach (explode("\n", $table[2]) as $line) {
        $line = trim(rtrim(trim($line), ','));
        if ($line === '' || preg_match('/^(?:INDEX|UNIQUE|CONSTRAINT|PRIMARY KEY|KEY|FOREIGN|REFERENCES|CHECK)\b/', $line)) continue;
        if (!preg_match('/^(\w+)\s+/', $line)) continue;
        $line = preg_replace('/\b(?:AUTO_INCREMENT|UNSIGNED|NOT NULL)\b|ON UPDATE CURRENT_TIMESTAMP/', '', $line);
        $columns[] = $line;
    }
    $db->exec('CREATE TABLE ' . $table[1] . ' (' . implode(', ', $columns) . ')');
}
preg_match_all('/ALTER TABLE (\w+)\s+ADD COLUMN IF NOT EXISTS (\w+) ([^\n,;]+)/', $schema, $added, PREG_SET_ORDER);
foreach ($added as $column) {
    $existing = array_column($db->query('PRAGMA table_info(' . $column[1] . ')')->fetchAll(), 'name');
    if (!$existing || in_array($column[2], $existing, true)) continue;
    $definition = preg_replace('/\s+AFTER\s+\w+|\s+FIRST\b|\b(?:UNSIGNED|NOT NULL)\b/', '', $column[3]);
    $db->exec('ALTER TABLE ' . $column[1] . ' ADD COLUMN ' . $column[2] . ' ' . $definition);
}
$db->exec('CREATE TABLE users (id INTEGER, username TEXT, display_name TEXT, initials TEXT, position TEXT, active INTEGER, password_hash TEXT)');
$db->exec("INSERT INTO users VALUES (1,'admin','Admin','AD','Administrator',1,'NeverSearchThisPassword'),
    (2,'alice','Alice Müller','AM','ERC',1,''),(3,'bob','Bob','BB','ERC',1,''),(4,'observer','Observer','OB','Observer',1,'')");
$insert = static function (string $table, array $row) use ($db): void {
    $query = $db->prepare('INSERT INTO ' . $table . ' (' . implode(',', array_keys($row)) . ') VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
    $query->execute(array_values($row));
};
$date = '2026-10-13';
$insert('hub_event_calendar_events',['id'=>1,'title'=>'Needle calendar event','description'=>'Needle agenda','location'=>'Office','start_date'=>$date]);
$insert('hub_event_calendar_events',['id'=>2,'title'=>'Needle deleted event','description'=>'Needle','start_date'=>$date,'deleted_at'=>$date]);
foreach ([1 => 'published', 2 => 'draft', 3 => 'archived'] as $id => $status) $insert('hub_notice_posts', ['id' => $id, 'title' => 'Needle notice ' . $id, 'body' => '<b>Needle content</b>', 'status' => $status, 'kind' => 'standard', 'created_at' => $date]);
$insert('hub_notice_replies', ['id' => 1, 'notice_id' => 1, 'body' => 'Needle reply']);
$insert('hub_notice_replies', ['id' => 2, 'notice_id' => 2, 'body' => 'Needle hidden draft reply']);
foreach ([10, 20] as $id) $insert('hub_message_conversations', ['id' => $id, 'direct_key' => 'test:' . $id]);
foreach ([[10, 2, 50, 70], [10, 3, 0, 0], [20, 3, 0, 0], [20, 4, 0, 0]] as [$conversation, $user, $clear, $deleted]) {
    $insert('hub_message_participants', ['conversation_id' => $conversation, 'user_id' => $user, 'cleared_through_message_id' => $clear, 'deleted_through_message_id' => $deleted]);
}
foreach ([[1, 10, null], [60, 10, null], [80, 10, $date], [90, 10, null], [100, 20, null]] as [$id, $conversation, $deleted]) {
    $insert('hub_private_messages', ['id' => $id, 'conversation_id' => $conversation, 'body' => 'Needle message ' . $id, 'deleted_at' => $deleted, 'created_at' => $date]);
}
foreach ([[1, 'published', 3], [2, 'draft', 2], [3, 'draft', 3], [4, 'archived', 3]] as [$id, $status, $creator]) {
    $insert('hub_school_reports', ['id' => $id, 'country' => 'UK', 'incident_title' => 'Needle report ' . $id, 'incident_report' => 'Needle incident', 'status' => $status, 'created_by_user_id' => $creator, 'incident_date' => $date]);
}
foreach ([[1, 2, null], [2, 3, 2], [3, 3, 3]] as [$id, $reporter, $assigned]) $insert('hub_it_faults', ['id' => $id, 'title' => 'Needle IT ' . $id, 'description' => 'Needle issue', 'reporter_user_id' => $reporter, 'assigned_to_user_id' => $assigned, 'created_at' => $date]);
$insert('hub_call_logs', ['id' => 1, 'subject' => 'Needle call', 'caller_number' => '447700900000', 'message' => 'Needle call text', 'received_at' => $date]);
$insert('hub_call_logs', ['id' => 2, 'subject' => 'Needle deleted call', 'message' => 'Needle call text', 'received_at' => $date, 'deleted_at' => $date]);
$insert('hub_it_faults', ['id' => 4, 'title' => 'Needle deleted IT', 'description' => 'Needle issue', 'reporter_user_id' => 2, 'assigned_to_user_id' => 2, 'created_at' => $date, 'deleted_at' => $date]);
$insert('hub_training_staff', ['id' => 1, 'name' => 'Alice', 'deleted_at' => null]);
foreach ([1, 2] as $id) $insert('hub_training_items', ['id' => $id, 'title' => 'Needle reading ' . $id, 'category' => 'General', 'active' => 1]);
$insert('hub_training_assignments', ['id' => 1, 'item_id' => 1, 'staff_id' => 1, 'user_id' => 2, 'active' => 1]);
$insert('hub_training_assignments', ['id' => 2, 'item_id' => 2, 'staff_id' => 1, 'user_id' => 3, 'active' => 1]);
foreach ([1, 2, 3] as $id) $insert('hub_tests', ['id' => $id, 'title' => 'Needle test ' . $id, 'description' => 'Needle test description']);
foreach ([[1, 2, 'assigned'], [2, 3, 'assigned'], [3, 2, 'revoked']] as [$id, $user, $status]) $insert('hub_test_assignments', ['id' => $id, 'test_id' => $id, 'user_id' => $user, 'status' => $status]);
$insert('hub_question_bank', ['id' => 1, 'question_text' => 'Needle question', 'category' => 'General', 'correct_answer_json' => 'SecretCorrectAnswerOnly']);
foreach ([1 => 2, 2 => 3] as $id => $user) {
    $insert('hub_countries', ['id' => $id, 'name' => 'Needle country ' . $id, 'assignee_user_id' => $user, 'active' => 1]);
    $insert('hub_country_components', ['country_id' => $id, 'component_key' => 'local_intel', 'review_note' => 'Needle country note']);
}
foreach ([[1, 2, 'shared'], [2, 2, 'draft'], [3, 3, 'shared']] as [$id, $user, $status]) $insert('hub_appraisals', ['id' => $id, 'subject_user_id' => $user, 'subject_name' => 'Needle subject ' . $id, 'status' => $status, 'summary' => 'Needle appraisal', 'private_notes' => 'PrivateAppraisalNoteOnly', 'period_start' => $date, 'period_end' => $date]);
foreach ([1 => 2, 2 => 3] as $id => $user) $insert('hub_leave_requests', ['id' => $id, 'user_id' => $user, 'reason' => 'Needle leave', 'start_date' => $date, 'end_date' => $date, 'leave_year' => 2026]);
foreach ([[1, 2, null], [2, 3, 2], [3, 3, null]] as [$id, $creditor, $debtor]) $insert('hub_leave_hours_entries', ['id' => $id, 'creditor_user_id' => $creditor, 'debtor_user_id' => $debtor, 'note' => 'Needle hours ' . $id, 'occurred_on' => $date]);
foreach ([1 => 'active', 2 => 'archived'] as $id => $status) $insert('hub_wording_templates', ['id' => $id, 'title' => 'Needle template ' . $id, 'content' => 'Needle wording', 'status' => $status]);
$insert('hub_brew_fund_entries', ['id' => 1, 'description' => 'Needle coffee', 'notes' => 'Needle receipt', 'occurred_at' => $date]);
$insert('hub_threat_level_checks', ['id' => 1, 'note' => 'Needle check', 'check_date' => $date, 'shift' => 'day']);
$insert('rota_shift_types', ['id' => 1, 'code' => 'D', 'name' => 'Day shift']);
foreach ([10 => 2, 11 => 3] as $staff => $user) {
    $insert('rota_staff', ['id' => $staff, 'display_name' => 'Needle staff ' . $staff, 'active' => 1]);
    $insert('rota_staff_assignments', ['id' => $staff, 'staff_id' => $staff, 'user_id' => $user, 'display_name' => 'Needle person ' . $user, 'starts_on' => '2020-01-01', 'is_vacant' => 0]);
    $insert('rota_entries', ['id' => $staff, 'staff_id' => $staff, 'shift_date' => $date, 'shift_type_id' => 1, 'display_code' => 'D', 'note' => 'Needle shift']);
    $insert('rota_private_notes', ['id' => $staff, 'staff_id' => $staff, 'shift_date' => $date, 'content' => 'Needle private rota ' . $staff]);
}
$insert('rota_day_notes', ['shift_date' => $date, 'note' => 'Needle day details']);
$insert('rota_day_note_rows', ['id' => 1, 'display_name' => 'Notes 1']);
$insert('rota_supplementary_day_notes', ['row_id' => 1, 'shift_date' => $date, 'note' => 'Needle supplementary notes']);
$insert('rota_cell_notes', ['id' => 1, 'staff_id' => 10, 'shift_date' => $date, 'content' => 'Needle text note']);
$insert('hub_custom_notification_schedules', ['id' => 1, 'title' => 'Needle reminder', 'message' => 'Needle reminder body']);
$insert('rota_audit_log', ['id' => 1, 'action' => 'rota_hours_deducted', 'actor_username' => 'admin', 'summary' => 'Needle audit', 'shift_date' => $date]);
$insert('hub_sentryp_tracker_entries', ['id'=>1, 'school_name'=>'Needle school trip', 'destination'=>'Example destination', 'notes'=>'Needle tracker note', 'start_date'=>$date, 'end_date'=>$date, 'deleted_at'=>null, 'tracking_url'=>'https://trip.sentryp.com/SecretTrackerTokenOnly', 'leader_email'=>'SecretTrackerEmailOnly@example.test']);
$insert('hub_sentryp_tracker_entries', ['id'=>2, 'school_name'=>'Needle deleted trip', 'start_date'=>$date, 'end_date'=>$date, 'deleted_at'=>$date]);
$db->readOnly = true;
$repo = new HubSearchRepository($db);
$alice = ['id' => 2, 'position' => 'ERC'];
$admin = ['id' => 1, 'position' => 'Administrator', 'can_manage_tests' => true, 'can_manage_training' => true,
    'can_manage_countries' => true, 'can_manage_appraisals' => true, 'can_manage_school_reports' => true, 'can_manage_it_faults' => true, 'can_review_leave' => true, 'can_edit_rota' => true];
$check = static function (bool $valid, string $message): void { if (!$valid) throw new RuntimeException($message); };
$keys = static function (array $response, string $group): array {
    foreach ($response['groups'] as $source) if ($source['key'] === $group) return array_column($source['items'], 'key');
    return [];
};
$mine = $repo->search('NEEDLE', $alice);
$check($keys($mine,'event_calendar')===['event_calendar:1'],'Calendar search missed an event or included deleted events.');
$calendarObserver=$repo->search('needle',['id'=>4,'position'=>'Observer','observer_modules'=>['event_calendar']]);
$check($keys($calendarObserver,'event_calendar')===['event_calendar:1'],'Granted Observer calendar search failed.');
$check(str_contains($calendarObserver['groups'][0]['items'][0]['url'],'date=2026-10-13&event=1'),'Calendar search did not open the matching event date.');
foreach (['notices' => ['notices:1'], 'notice_replies' => ['notice_replies:1'], 'messages' => ['messages:90'],
    'reports' => ['reports:2', 'reports:1'], 'it_faults' => ['it_faults:3', 'it_faults:2', 'it_faults:1'], 'reading' => ['reading:1'],
    'tests' => ['tests:1'], 'countries' => ['countries:1'], 'appraisals' => ['appraisals:1'], 'leave' => ['leave:1'],
    'hours' => ['hours:2', 'hours:1'], 'rota_private_notes' => ['rota_private_notes:10'], 'templates' => ['templates:1'], 'sentryp_tracker'=>['sentryp_tracker:1']] as $group => $expected) {
    $check($keys($mine, $group) === $expected, 'Search violated the visibility rule for ' . $group);
}
foreach (['calls', 'brew_fund', 'threat_levels', 'rota_shifts', 'rota_days', 'rota_notes', 'rota_cell_notes'] as $group) $check($keys($mine, $group) !== [], 'Search missed ' . $group);
foreach (['reading_catalogue', 'test_library', 'questions', 'reminders', 'hours_audit'] as $group) $check($keys($mine, $group) === [], 'Search leaked manager-only content.');
$managed = $repo->search('needle', $admin);
$check($keys($mine,'calls')===['calls:1'] && $keys($managed,'calls')===['calls:1'],'Deleted calls appeared in site search.');
$check($keys($managed, 'messages') === [], 'Administrators searched other people’s private chats.');
foreach (['reading_catalogue', 'test_library', 'questions', 'reminders', 'hours_audit'] as $group) $check($keys($managed, $group) !== [], 'Manager source missing: ' . $group);
$check(count($keys($managed, 'reports')) === 4 && count($keys($managed, 'it_faults')) === 3, 'Manager-visible reports or IT faults were excluded.');
foreach (['NeverSearchThisPassword', 'SecretCorrectAnswerOnly', 'PrivateAppraisalNoteOnly', 'SecretTrackerTokenOnly', 'SecretTrackerEmailOnly'] as $secret) $check($repo->search($secret, $admin)['groups'] === [], 'A sensitive non-searchable field leaked.');
$trackerObserver=$repo->search('needle',['id'=>4,'position'=>'Observer','observer_modules'=>['sentryp_tracker']]);
$check($keys($trackerObserver,'sentryp_tracker')===['sentryp_tracker:1'],'Granted Observer Tracker search was missing or included deleted trips.');
$check(str_starts_with($trackerObserver['groups'][0]['items'][0]['url'],'/tools/sentryp/tracker?month=all&'),'A tracker search result did not reveal trips outside this month.');
$db->readOnly = false;
$db->exec("UPDATE hub_training_staff SET archived_at = '2026-10-28 12:00:00' WHERE id = 1");
$db->readOnly = true;
$check($keys($repo->search('needle', $alice), 'reading') === [], 'Archived trainees must be excluded from personal reading search.');
$db->readOnly = false;
$db->exec('UPDATE hub_training_staff SET archived_at = NULL WHERE id = 1');
$db->readOnly = true;
$check($keys($repo->search('needle', $alice), 'reading') === ['reading:1'], 'Restored trainees must return to personal reading search.');
$reads = $db->reads;
$check($repo->search('needle', ['id' => 4, 'position' => 'Observer', 'observer_modules' => []])['groups'] === [] && $db->reads === $reads, 'Disabled Observer modules were queried.');
$check($repo->search('needle', $alice + ['disabled_modules' => ['notices']], 'notices')['groups'] === []
    && $db->reads === $reads, 'A module set to Off must not be queried by search.');
$observer = $repo->search('needle', ['id' => 4, 'position' => 'Observer', 'observer_modules' => ['countries', 'it_faults', 'rota']]);
$check(count($keys($observer, 'countries')) === 2 && count($keys($observer, 'it_faults')) === 3, 'Granted read-only Observer module views were narrowed incorrectly.');
$check($keys($observer, 'messages') === [] && $keys($observer, 'rota_private_notes') === [] && $keys($observer, 'appraisals') === [], 'Observer search exposed private or disabled content.');
$check($keys($repo->search('müller', $alice), 'people') === ['people:2'], 'Unicode name search failed.');
$check($keys($repo->search('447700900000', $alice), 'calls') === ['calls:1'], 'Phone-number search failed.');
$check($repo->search("' OR 1=1 --", $alice)['groups'] === [], 'Query text was treated as SQL.');
$db->readOnly = false;
$insert('hub_it_faults', ['id' => 8, 'title' => '10% issue a_b', 'description' => 'Literal punctuation', 'reporter_user_id' => 2, 'created_at' => $date]);
for ($id = 20; $id <= 30; ++$id) $insert('hub_notice_posts', ['id' => $id, 'title' => 'Pagination needle', 'body' => 'Page records', 'status' => 'published', 'kind' => 'standard', 'created_at' => $date]);
$db->readOnly = true;
$check($keys($repo->search('10% a_b', $alice), 'it_faults') === ['it_faults:8'], 'LIKE wildcards were not literal search text.');
$first = $repo->search('pagination', $alice)['groups'][0];
$second = $repo->search('pagination', $alice, 'notices', $first['before'])['groups'][0];
$check(count($first['items']) === 8 && $first['more'] && count($second['items']) === 3 && !$second['more'], 'Result pagination lost or duplicated rows.');
$check(array_intersect(array_column($first['items'], 'key'), array_column($second['items'], 'key')) === [], 'Search pages overlapped.');
foreach ($mine['groups'] as $group) foreach ($group['items'] as $item) {
    $check(str_starts_with($item['url'], '/') && !str_starts_with($item['url'], '//') && mb_strlen($item['excerpt']) <= 192, 'Unsafe URL or unbounded excerpt.');
}
foreach ([[str_repeat('x', 121), $alice], [['array'], $alice], ['needle', ['id' => 0]]] as [$query, $actor]) {
    try { $repo->search($query, $actor); throw new RuntimeException('Invalid search accepted.'); } catch (InvalidArgumentException) {}
}
$db->readOnly = false;
$insert('hub_development_entries',['id'=>1,'title'=>'Development visibility test','description'=>'Shared development content','created_at'=>$date]);
$insert('hub_development_entries',['id'=>2,'title'=>'Development visibility test archived','description'=>'Archived content','created_at'=>$date,'archived_at'=>$date]);
$db->readOnly = true;
$check($keys($repo->search('Development visibility',$alice),'development_tracker')===[],'Tracker search leaked to a user without powers.');
foreach ([array_replace($alice,['can_submit_development_requests'=>true]),array_replace($admin,['can_manage_development_tracker'=>true]),['id'=>4,'position'=>'Observer','observer_modules'=>['development_tracker']]] as $viewer) {
    $found=$repo->search('Development visibility',$viewer);
    $check($keys($found,'development_tracker')===['development_tracker:1'],'Tracker search lost authorised results or exposed the archive.');
    $check(str_contains($found['groups'][0]['items'][0]['url'],'/tools/development-tracker?entry=1'),'Tracker search does not open the selected entry.');
}
$db->readOnly = false;
$insert('hub_sentryp_trip_data_entries',['id'=>1,'category'=>'hotels','label'=>'Trip reference lookup','details'=>'Reception 0123456789','country'=>'UK']);
$insert('hub_sentryp_trip_data_entries',['id'=>2,'category'=>'hotels','label'=>'Trip reference lookup deleted','details'=>'0123456789','deleted_at'=>$date]);
$db->readOnly = true;
foreach ([$alice,['id'=>4,'position'=>'Observer','observer_modules'=>['sentryp_trip_data']]] as $viewer) {
    $found=$repo->search('0123456789',$viewer,'sentryp_trip_data');
    $check($keys($found,'sentryp_trip_data')===['sentryp_trip_data:1'],'Trip Data search must include active shared contacts only.');
    $check(str_contains($found['groups'][0]['items'][0]['url'],'/tools/sentryp/trip-data?entry=1'),'Trip Data result must open its entry.');
}
$check($repo->search('0123456789',array_replace($alice,['disabled_modules'=>['sentryp_trip_data']]),'sentryp_trip_data')['groups']===[],'Trip Data Off must also restrict search.');
echo "Hub search: all sources, ownership, managers, Observer grants, private/deleted messages, drafts, sensitive fields, Unicode, phone numbers, literal wildcards, read-only queries and pagination passed.\n";
