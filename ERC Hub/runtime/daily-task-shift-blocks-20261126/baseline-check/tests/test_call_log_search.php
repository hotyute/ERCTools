<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/CallLogSearch.php';
use ERCHub\CallLogSearch;
$db = new Pdo\Sqlite('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->createFunction('IF', static fn ($condition, $yes, $no) => $condition ? $yes : $no, 3);
$db->exec('CREATE TABLE users (id INTEGER, display_name TEXT, username TEXT)');
$db->exec("INSERT INTO users VALUES (1, 'Jordan', 'jordan'), (2, 'Sam', 'sam'), (3, '', 'former.staff')");
$db->exec('CREATE TABLE hub_call_logs (id INTEGER, received_at TEXT, caller_name TEXT, caller_number TEXT, caller_email TEXT, organisation TEXT, subject TEXT, message TEXT, outcome TEXT, category TEXT, status TEXT, priority TEXT, created_by_user_id INTEGER, assigned_to_user_id INTEGER, legacy_source_key TEXT, deleted_at TEXT)');
$insert = $db->prepare('INSERT INTO hub_call_logs VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$base = [1, '2025-11-14 09:00:00', 'Casey Jones', '+44 (0)20 7946 0018', 'casey@example.test', 'Acme', 'Rota Request', 'Please call back', '100% complete', 'Admin', 'completed', 'normal', 1, 2, null, null];
$insert->execute($base);
$insert->execute(array_replace($base, [0 => 2, 1 => '2026-11-05 12:30:59', 2 => 'Casey Smith', 3 => '07700 900123', 6 => 'Pod Fault', 7 => 'A_cable', 8 => '', 10 => 'open', 13 => null]));
$insert->execute(array_replace($base, [0 => 3, 1 => '2026-11-05 12:31:00', 2 => 'Alex', 3 => '020-7946-0018', 6 => 'Budget Review', 7 => '', 8 => '', 12 => null, 14 => 'import:3']));
$insert->execute(array_replace($base, [0 => 4, 1 => '2026-07-02 09:00:00', 2 => 'Taylor', 6 => 'Summer Call', 12 => 3]));
$insert->execute(array_replace($base, [0 => 5, 1 => '2026-11-05 10:00:00', 15 => '2026-11-06 10:00:00']));
$db->exec('CREATE TABLE hub_call_log_events (call_id INTEGER, message TEXT)');
$db->exec("INSERT INTO hub_call_log_events VALUES (3, 'Follow-up note about Project Falcon')");
$zone = new DateTimeZone('Europe/London');
$month = ['label' => 'November 2026', 'start_utc' => '2026-11-01 00:00:00', 'end_utc' => '2026-12-01 00:00:00'];
$find = static function (array $query) use ($db, $zone, $month): array {
    $context = CallLogSearch::context($query, $month, $zone);
    $statement = $db->prepare('SELECT c.id FROM hub_call_logs c LEFT JOIN users creator ON creator.id = c.created_by_user_id LEFT JOIN users assignee ON assignee.id = c.assigned_to_user_id WHERE c.deleted_at IS NULL AND ' . $context['where'] . ' ORDER BY c.id');
    $statement->execute($context['params']);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
};
$check = static function (bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); };
$check($find([]) === [2, 3], 'Default scope must remain the selected month.');
$check($find(['call_period' => 'all']) === [1, 2, 3, 4], 'All Time must include older months and exclude deleted calls.');
$check($find(['call_period' => 'all', 'find_caller_number' => '02079460018']) === [1, 3, 4], 'Phone punctuation must not hide matches.');
$check($find(['call_period' => 'all', 'find_caller_name' => 'casey', 'find_subject' => 'rota']) === [1], 'Independent field filters must combine and match case-insensitively.');
$check($find(['find_subject' => 'Casey']) === [], 'A subject search must not match the caller name.');
$check($find(['find_message' => 'Falcon']) === [3], 'Timeline notes must be searchable with call details.');
$check($find(['call_period' => 'all', 'find_outcome' => '%']) === [1, 4], 'Percent must be treated literally.');
$check($find(['find_message' => '_']) === [2], 'Underscore must be treated literally.');
$check($find(['call_period' => 'all', 'find_entered_by' => 'former.staff']) === [4], 'Former staff attribution must remain searchable.');
$check($find(['find_entered_by' => 'Spreadsheet import']) === [3], 'Imported calls must be searchable by their entrant label.');
$check($find(['call_period' => 'all', 'find_owner' => 'sam', 'find_category' => 'Admin', 'find_priority' => 'normal', 'find_status' => 'completed']) === [1, 3, 4], 'Owner and classification fields must combine.');
$check($find(['call_period' => 'all', 'find_reference' => 'CALL-2511-00001']) === [1], 'References must locate an older call.');
$check($find(['call_period' => 'all', 'find_reference' => '1']) === [1], 'Numeric call IDs must work without a reference prefix.');
$check($find(['call_period' => 'all', 'find_reference' => 'CALL-2611-00001']) === [], 'A full reference must match its month as well as its ID.');
$check($find(['call_period' => 'all', 'find_subject' => "%' OR 1=1 --"]) === [], 'Search text must never alter SQL conditions.');
$check($find(['call_period' => 'range', 'call_from' => '2026-11-05T12:30', 'call_to' => '2026-11-05T12:30']) === [2], 'The final selected minute must include its seconds and exclude the next minute.');
$check($find(['call_period' => 'range', 'call_from' => '2026-07-02T10:00', 'call_to' => '2026-07-02T10:00']) === [4], 'Summer UK time must convert to UTC correctly.');
$check($find(['call_period' => 'range', 'call_to' => '2026-01-01T00:00']) === [1], 'An open start must include older records.');
foreach ([['call_period' => 'range'], ['call_period' => 'bad'], ['find_caller_name' => []], ['find_reference' => 'not a reference'], ['find_caller_number' => '()-'], ['find_status' => 'bad'], ['call_period' => 'range', 'call_from' => '2026-02-30T10:00'], ['call_period' => 'range', 'call_from' => '2026-11-06T10:00', 'call_to' => '2026-11-05T10:00']] as $invalid) {
    try { $find($invalid); throw new RuntimeException('Invalid search accepted.'); } catch (InvalidArgumentException) {}
}
$canonical = CallLogSearch::context(['call_period' => 'all', 'call_from' => 'bad', 'find_subject' => '  Rota  ', 'unknown' => 'ignored'], $month, $zone);
$check($canonical['query'] === ['call_period' => 'all', 'find_subject' => 'Rota'], 'Links must preserve only the applied filters.');
echo "Call search: all-time and selected-month scope, independent/combined fields, phone formatting, timeline notes, attribution, escaped text, UK date boundaries and validation passed.\n";
