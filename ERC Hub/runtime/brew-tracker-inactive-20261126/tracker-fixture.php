<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/src/ColourProfilePreferencesRepository.php';

function hub_avatar_text_colour(string $colour): string { return '#17354A'; }

ob_start();
require dirname(__DIR__, 2) . '/tests/brew-receipts-fixture.php';
ob_end_clean();

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT)');
$mode = $argv[1] ?? 'initial';
if ($mode === 'archived') {
    $db->prepare('INSERT INTO hub_portal_settings VALUES (?, ?)')->execute([
        'colour_profile_defaults_countries', '{"yellow":"#EEC833"}',
    ]);
}
$brewTrackerColours = (new ERCHub\ColourProfilePreferencesRepository($db))->siteProfile('countries')['colours'];
$people = [
    ['id' => 1, 'user_id' => 1, 'display_name' => 'Active Person', 'active' => $mode !== 'empty', 'monthly_due' => 3],
    ['id' => 2, 'user_id' => null, 'display_name' => 'Former Member', 'active' => $mode === 'active-only', 'monthly_due' => 3],
    ['id' => 3, 'user_id' => null, 'display_name' => 'Current Volunteer', 'active' => !in_array($mode, ['archived', 'empty'], true), 'monthly_due' => 3],
];
$periods = $brewFundData['periods'];
$statusSets = [
    ['paid', 'partial', 'overdue', 'due', 'exempt', 'due'],
    ['paid', 'overdue', 'partial', 'not_applicable', 'not_applicable', 'exempt'],
    ['partial', 'overdue', 'paid', 'due', 'due', 'due'],
];
$brewFundData['members'] = $people;
$brewFundData['revision'] = $mode === 'archived' ? 2 : 1;
$brewFundData['can_manage'] = $mode !== 'readonly';
foreach ($people as $index => $person) {
    $cells = [];
    foreach ($statusSets[$index] as $position => $status) {
        $paid = match ($status) { 'paid' => 3, 'partial' => 1.5, default => 0 };
        $cells[] = [
            'period' => $periods[$position]['value'], 'status' => $status,
            'amount_due' => 3, 'amount_paid' => $paid, 'remaining' => 3 - $paid, 'notes' => 'Original record',
        ];
    }
    $brewFundData['tracker'][] = ['member' => $person, 'cells' => $cells];
}
?>
<!doctype html>
<html lang="en"><head><meta name="viewport" content="width=device-width, initial-scale=1"><title>Brew Fund fixture</title></head>
<body data-notifications-live="0" data-session-idle-minutes="0">
<?php include dirname(__DIR__, 2) . '/views/brew-fund.php'; ?>
</body></html>
