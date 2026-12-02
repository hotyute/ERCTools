<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/AccountPreferencesRepository.php';

use ERCHub\AccountPreferencesRepository;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}
function rejects(callable $action): void
{
    try { $action(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Invalid preferences must be rejected.');
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE hub_user_preferences (user_id INTEGER, preference_key TEXT, preference_value TEXT, PRIMARY KEY(user_id, preference_key))');
$db->exec("INSERT INTO hub_user_preferences VALUES (1, 'auth_password_version', 'keep-password-version'), (1, 'rota_day_colour', '#123456')");
$preferences = new AccountPreferencesRepository($db);
check($preferences->forUser(1)['appraisal_font'] === 'tahoma' && $preferences->forUser(2)['appraisal_font'] === 'tahoma', 'Accounts must default to Tahoma.');
check($preferences->saveForUser(1, ['appraisal_font' => 'formal'])['appraisal_font'] === 'formal', 'Saving must update cached preferences.');
check((new AccountPreferencesRepository($db))->forUser(1)['appraisal_font'] === 'formal', 'A new session must load the saved style.');
check($preferences->forUser(2)['appraisal_font'] === 'tahoma', 'A personal preference must not change another account.');
foreach (['Georgia', '', null, [], '<script>', 1] as $font) rejects(fn () => $preferences->saveForUser(1, ['appraisal_font' => $font]));
rejects(fn () => $preferences->saveForUser(1, ['appraisal_font' => 'tahoma', 'user_id' => 2]));
rejects(fn () => $preferences->saveForUser(0, ['appraisal_font' => 'formal']));
check((new AccountPreferencesRepository($db))->forUser(1)['appraisal_font'] === 'formal', 'Rejected requests must not change a saved choice.');
check($preferences->saveForUser(1, ['appraisal_font' => 'tahoma'])['appraisal_font'] === 'tahoma', 'Switching back to the company default must work.');
check((int) $db->query("SELECT COUNT(*) FROM hub_user_preferences WHERE user_id=1 AND preference_key='appraisal_font'")->fetchColumn() === 0, 'The default needs no override.');
check($db->query("SELECT preference_value FROM hub_user_preferences WHERE user_id=1 AND preference_key='auth_password_version'")->fetchColumn() === 'keep-password-version', 'Appearance must not touch authentication preferences.');
check($db->query("SELECT preference_value FROM hub_user_preferences WHERE user_id=1 AND preference_key='rota_day_colour'")->fetchColumn() === '#123456', 'Appearance must preserve colour profiles.');
$db->exec("INSERT INTO hub_user_preferences VALUES (2, 'appraisal_font', 'invalid-value')");
check((new AccountPreferencesRepository($db))->forUser(2)['appraisal_font'] === 'tahoma', 'Unknown saved values must safely use Tahoma.');
check($preferences->forUser(1)['hours_shift_units'] && $preferences->forUser(2)['hours_shift_units'], 'Shift Units must default to on.');
check($preferences->saveForUser(1, ['hours_shift_units' => false])['hours_shift_units'] === false, 'Account can turn Shift Units off.');
check((new AccountPreferencesRepository($db))->forUser(1)['hours_shift_units'] === false, 'Reloading the account must retain its saved Shift Units choice.');
check($preferences->forUser(2)['hours_shift_units'], 'Changing Shift Units must be scoped to the signed-in account.');
check($preferences->saveForUser(1, ['appraisal_font' => 'formal'])['hours_shift_units'] === false, 'Changing font must preserve Shift Units.');
foreach (['false', 0, null, []] as $enabled) rejects(fn () => $preferences->saveForUser(1, ['hours_shift_units' => $enabled]));
rejects(fn () => $preferences->saveForUser(1, ['hours_shift_units' => true, 'user_id' => 2]));
check($preferences->saveForUser(1, ['hours_shift_units' => true]) === ['appraisal_font' => 'formal', 'hours_shift_units' => true],
    'Switching Shift Units on must restore the default and preserve the font.');
check((new AccountPreferencesRepository($db))->forUser(1)['hours_shift_units'], 'A new session must retain the enabled choice.');
echo "Account preferences passed: defaults, persistence, isolation, validation and unrelated preferences.\n";
