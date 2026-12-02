<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/ColourProfilePreferencesRepository.php';

use ERCHub\ColourProfilePreferencesRepository;

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejects(callable $action, string $message): void
{
    try {
        $action();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException($message);
}

$db = new class ('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(str_replace(' FOR UPDATE', '', $query), $options);
    }
};
$db->exec('PRAGMA foreign_keys = ON');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
$db->exec('INSERT INTO users VALUES (1), (2), (3)');
$db->exec('CREATE TABLE hub_user_preferences (user_id INTEGER REFERENCES users(id), preference_key TEXT,
    preference_value TEXT, PRIMARY KEY (user_id, preference_key))');
$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, updated_by_user_id INTEGER REFERENCES users(id))');
$db->exec('CREATE TABLE hub_site_edit_audit (action TEXT, target_key TEXT, previous_value TEXT, new_value TEXT, actor_user_id INTEGER, actor_username TEXT)');
$db->exec("INSERT INTO hub_user_preferences VALUES (1, 'rota_day_colour', '#123456'),
    (1, 'other_preference', 'keep'), (2, 'countries_green_colour', '#345678')");
$repo = new ColourProfilePreferencesRepository($db);
$rota = $repo->forUser(1, 'rota');
$defaults = $repo->forUser(1, 'countries');
check($rota['colours']['day'] === '#123456', 'Existing rota colour keys must still work.');
check($defaults['colours'] === $defaults['defaults'] && array_filter($defaults['overrides']) === [], 'An untouched Countries profile must use the site defaults.');
$palette = [
    'green' => '#006400', 'green_text' => '#FFFFFF',
    'yellow' => '#594A00', 'yellow_text' => '#FFF1B0',
    'red' => '#8B0000', 'red_text' => '#FFE4E1',
    'local_intel_header' => null, 'embassy_header' => null, 'country_intel_header' => null,
];
$input = array_map(static fn (?string $value): ?string => $value === null ? null : ' ' . strtolower($value) . ' ', $palette);
$saved = $repo->saveForUser(1, 'countries', $input);
check($saved['colours'] === $palette && $saved['overrides'] === $palette, 'All three backgrounds and independent text colours must save, normalized.');
check($repo->forUser(1, 'rota') === $rota, 'Countries saving must not alter the rota profile.');
check($repo->forUser(2, 'countries')['colours']['green'] === '#345678', 'Saving must not alter another account.');
$second = array_replace($palette, ['red' => '#770000', 'green_text' => '#FFFFDD']);
check($repo->saveForUser(1, 'countries', $second)['colours'] === $second, 'A second save must work without a refresh.');
foreach ([['red' => 'red'], ['green_text' => '#abc'], ['yellow' => 'url(javascript:alert(1))'], ['green' => ['#123456']], ['red_text' => null]] as $invalid) {
    rejects(fn () => $repo->saveForUser(1, 'countries', array_replace($palette, $invalid)), 'Invalid colour values must be rejected.');
    check($repo->forUser(1, 'countries')['colours'] === $second, 'Invalid input must not partially change a profile.');
}
rejects(fn () => $repo->saveForUser(1, 'countries', ['green' => '#123456']), 'Missing colours must be rejected.');
rejects(fn () => $repo->saveForUser(1, 'unknown', ['reset' => true]), 'Unknown profiles must be rejected before touching data.');
rejects(fn () => $repo->forUser(0, 'countries'), 'Invalid accounts must be rejected.');
rejects(fn () => $repo->saveForUser(0, 'countries', ['reset' => true]), 'Invalid account saves must be rejected.');
$db->exec("CREATE TRIGGER colour_save_failure BEFORE INSERT ON hub_user_preferences
    WHEN NEW.preference_key = 'countries_red_colour' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try {
    $repo->saveForUser(1, 'countries', $palette);
    throw new RuntimeException('The failure trigger did not fire.');
} catch (PDOException) {
    check(!$db->inTransaction() && $repo->forUser(1, 'countries')['colours'] === $second, 'Failed saves must roll back all changes.');
}
$db->exec('DROP TRIGGER colour_save_failure');
$reset = $repo->saveForUser(1, 'countries', ['reset' => true]);
check($reset['colours'] === $defaults['colours'] && array_filter($reset['overrides']) === [], 'Reset must clear all Countries overrides.');
check($repo->forUser(1, 'rota') === $rota && $repo->forUser(2, 'countries')['colours']['green'] === '#345678', 'Reset must affect only the selected profile and account.');
check($db->query("SELECT preference_value FROM hub_user_preferences WHERE preference_key = 'other_preference'")->fetchColumn() === 'keep', 'Unrelated preferences must survive.');
$repo->saveForUser(1, 'countries', $defaults['colours']);
check((int) $db->query("SELECT COUNT(*) FROM hub_user_preferences WHERE user_id = 1 AND preference_key LIKE 'countries_%'")->fetchColumn() === 0, 'Default colours do not need duplicate overrides.');
$db->exec("INSERT INTO hub_user_preferences VALUES (1, 'countries_red_colour', 'invalid'), (1, 'countries_yellow_text_colour', '#abcdef')");
$read = $repo->forUser(1, 'countries');
check($read['overrides']['red'] === null && $read['colours']['red'] === $defaults['colours']['red'], 'Invalid stored colours must be ignored.');
check($read['colours']['yellow_text'] === '#ABCDEF', 'Valid stored colours must be normalized.');
$rotaReset = $repo->saveForUser(1, 'rota', ['reset' => true]);
check($rotaReset['colours'] === $rotaReset['defaults'] && $repo->forUser(1, 'countries') === $read, 'The shared rota reset must leave Countries intact.');

$siteActor = ['id' => 1, 'username' => 'site-admin', 'position' => 'ERC', 'can_site_admin' => true];
foreach ([['id' => 1, 'username' => 'ordinary-admin', 'position' => 'Administrator'],
    ['id' => 2, 'username' => 'observer', 'position' => 'Observer', 'can_site_admin' => true]] as $unassigned) {
    try {
        $repo->saveForSite('countries', $palette, $unassigned);
        throw new LogicException('Unassigned accounts must not set site defaults.');
    } catch (RuntimeException $error) {
        if ($error instanceof LogicException) throw $error;
    }
}
$preferencesBefore = $db->query('SELECT * FROM hub_user_preferences ORDER BY user_id, preference_key')->fetchAll();
$sitePalette = array_replace($palette, ['green' => '#112233', 'yellow' => '#554433', 'red' => '#881111']);
check($repo->saveForSite('countries', array_map(static fn (?string $value): ?string => $value === null ? null : strtolower($value), $sitePalette), $siteActor)['colours'] === $sitePalette, 'Site defaults must save with shared colour validation.');
check($repo->forUser(3, 'countries')['colours'] === $sitePalette, 'Untouched accounts must inherit the new defaults.');
check($repo->forUser(2, 'countries')['colours'] === array_replace($sitePalette, ['green' => '#345678']), 'Only explicit personal overrides may replace site defaults.');
check($db->query('SELECT * FROM hub_user_preferences ORDER BY user_id, preference_key')->fetchAll() === $preferencesBefore, 'Site changes must not rewrite anyone’s personal preferences.');
check($repo->forSite()['countries']['colours'] === $sitePalette, 'The Site Admin editor must read saved defaults.');
check((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === 1, 'Site colour changes must be audited.');
$repo->saveForSite('countries', $sitePalette, $siteActor);
check((int) $db->query('SELECT COUNT(*) FROM hub_site_edit_audit')->fetchColumn() === 1, 'Unchanged saves must not create duplicate audit entries.');
rejects(fn () => $repo->saveForSite('countries', array_replace($sitePalette, ['red_text' => '#abc']), $siteActor), 'Invalid global colours must be rejected.');
rejects(fn () => $repo->saveForSite('unknown', ['reset' => true], $siteActor), 'Unknown global profiles must be rejected.');
check($repo->forSite()['countries']['colours'] === $sitePalette, 'Invalid saves must leave global colours intact.');
$db->exec("CREATE TRIGGER default_save_failure BEFORE INSERT ON hub_portal_settings
    WHEN NEW.setting_key = 'colour_profile_defaults_countries' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try {
    $repo->saveForSite('countries', $palette, $siteActor);
    throw new RuntimeException('The global-colour failure trigger did not fire.');
} catch (PDOException) {
    check(!$db->inTransaction() && (new ColourProfilePreferencesRepository($db))->forSite()['countries']['colours'] === $sitePalette, 'Failed global saves must restore the previous settings.');
}
$db->exec('DROP TRIGGER default_save_failure');
$repo->saveForUser(1, 'countries', $palette);
check($repo->saveForUser(1, 'countries', ['reset' => true])['colours'] === $sitePalette, 'Use site defaults must reset to the current site palette, not the built-in palette.');
check(array_filter($repo->forUser(1, 'countries')['overrides']) === [], 'Reset must leave users following future default changes.');
$siteRota = ['day' => '#224466', 'night' => '#332244', 'today' => '#775533'];
$repo->saveForSite('rota', $siteRota, $siteActor);
check($repo->forUser(3, 'rota')['colours'] === $siteRota, 'Rota defaults must inherit too.');
check($repo->forSite()['countries']['colours'] === $sitePalette, 'Rota and Countries defaults must remain independent.');
check($repo->saveForSite('countries', ['reset' => true], $siteActor)['colours'] === $defaults['defaults'], 'Restore original defaults must restore only the chosen site palette.');
check($repo->forSite()['rota']['colours'] === $siteRota, 'Restoring Countries must not reset the Rota.');
$db->exec("UPDATE hub_portal_settings SET setting_value = '{\"day\":\"red;position:fixed\",\"night\":\"#abcdef\"}' WHERE setting_key = 'colour_profile_defaults_rota'");
$safe = (new ColourProfilePreferencesRepository($db))->forSite()['rota'];
check($safe['colours']['day'] === $safe['defaults']['day'] && $safe['colours']['night'] === '#ABCDEF', 'Invalid stored defaults must be ignored without losing valid fields.');
echo "Colour profiles: legacy rota compatibility, per-user isolation, validation, independent resets and transactional saves passed.\n";
echo "Site defaults: explicit permission, inheritance, preserved personal overrides, independent resets, audits and transactional saves passed.\n";
$headers = ['local_intel_header' => '#112233', 'embassy_header' => '#445566', 'country_intel_header' => '#778899'];
$headerPalette = array_replace($palette, $headers);
check($repo->saveForUser(1, 'countries', $headerPalette)['colours'] === $headerPalette, 'The three heading colours must save independently.');
$legacyPalette = array_diff_key($palette, $headers);
check(array_intersect_key($repo->saveForUser(1, 'countries', $legacyPalette)['colours'], $headers) === $headers, 'Older six-colour clients must not erase saved heading choices.');
rejects(fn () => $repo->saveForUser(1, 'countries', array_replace($headerPalette, ['embassy_header' => 'red;position:fixed'])), 'Heading colours require the same strict validation.');
$repo->saveForSite('countries', $headerPalette, $siteActor);
check(array_intersect_key($repo->forUser(3, 'countries')['colours'], $headers) === $headers, 'Site heading defaults must be inherited by untouched accounts.');
check(array_intersect_key($repo->saveForUser(1, 'countries', $palette)['colours'], $headers) === $headers, 'Clearing personal heading overrides must use the current site defaults.');
$repo->saveForSite('countries', ['reset' => true], $siteActor);
check(array_intersect_key($repo->forUser(1, 'countries')['colours'], $headers) === array_fill_keys(array_keys($headers), null), 'Original heading defaults must inherit status text colours.');
check(strlen(json_encode($headerPalette)) <= 255, 'Site profiles must fit the existing settings column.');
echo "Country headings: per-component overrides, inherited defaults, reset, validation and legacy-client preservation passed.\n";

$reading = $repo->siteProfile('reading-list');
check(count($reading['colours']) === 30 && $reading['colours'] === $reading['defaults'], 'Reading List needs five colours for each of its six statuses, including a separate Open reading button.');
check(isset(ColourProfilePreferencesRepository::sections(true)['reading-list']) && !isset(ColourProfilePreferencesRepository::sections()['reading-list']), 'Reading List controls must appear in Site Admin only.');
$personalBefore = $db->query('SELECT * FROM hub_user_preferences ORDER BY user_id, preference_key')->fetchAll();
rejects(fn () => $repo->forUser(1, 'reading-list'), 'Personal Reading List profiles must not be available yet.');
rejects(fn () => $repo->saveForUser(1, 'reading-list', $reading['colours']), 'Personal profile writes must be blocked.');
rejects(fn () => $repo->saveForUser(1, 'reading-list', ['reset' => true]), 'Personal resets must also be blocked.');
$readingPalette = array_replace($reading['colours'], ['overdue' => '#172D4F', 'overdue_text' => '#FFFFFF', 'overdue_trim' => '#00FADD', 'overdue_button' => '#FFEA00', 'overdue_open_button' => '#503090']);
foreach ([['id' => 1, 'username' => 'admin', 'position' => 'Administrator'], ['id' => 2, 'username' => 'observer', 'position' => 'Observer', 'can_site_admin' => true]] as $denied) {
    try { $repo->saveForSite('reading-list', $readingPalette, $denied); throw new LogicException('A non-site-administrator changed the Reading List profile.'); }
    catch (RuntimeException $error) { if ($error instanceof LogicException) throw $error; }
}
$otherProfiles = array_diff_key($repo->forSite(), ['reading-list' => true]);
$stored = $repo->saveForSite('reading-list', array_map('strtolower', $readingPalette), $siteActor);
check($stored['colours'] === $readingPalette && strlen(json_encode($readingPalette)) > 255, 'The full status palette must be persisted without the old 255-character truncation.');
check((new ColourProfilePreferencesRepository($db))->siteProfile('reading-list')['colours'] === $readingPalette, 'Reading List colours must survive a fresh request.');
$legacyReadingPalette = array_diff_key($readingPalette, array_fill_keys(ColourProfilePreferencesRepository::sections(true)['reading-list']['optional_fields'], true));
check(count($legacyReadingPalette) === 24, 'The previous editor sent only the original 24 fields.');
check($repo->saveForSite('reading-list', $legacyReadingPalette, $siteActor)['colours'] === $readingPalette, 'An older open editor must preserve the separately saved Open reading colours.');
check(array_diff_key($repo->forSite(), ['reading-list' => true]) === $otherProfiles, 'Other colour profiles must not be changed.');
check($db->query('SELECT * FROM hub_user_preferences ORDER BY user_id, preference_key')->fetchAll() === $personalBefore, 'Global Reading List colours must never create or alter personal overrides.');
rejects(fn () => $repo->saveForSite('reading-list', array_replace($readingPalette, ['current_trim' => 'red;position:fixed']), $siteActor), 'Reject invalid colours.');
rejects(fn () => $repo->saveForSite('reading-list', array_replace($readingPalette, ['overdue_open_button' => 'purple']), $siteActor), 'New Open reading colours must be validated too.');
check($repo->siteProfile('reading-list')['colours'] === $readingPalette, 'Invalid saves must preserve the palette.');
$db->exec("CREATE TEMP TRIGGER reading_colour_failure BEFORE INSERT ON hub_portal_settings WHEN NEW.setting_key = 'colour_profile_defaults_reading-list' BEGIN SELECT RAISE(ABORT, 'test failure'); END");
try { $repo->saveForSite('reading-list', $reading['defaults'], $siteActor); throw new LogicException('The failure trigger did not fire.'); }
catch (PDOException) { check(!$db->inTransaction(), 'A failed colour write must roll back.'); }
check((new ColourProfilePreferencesRepository($db))->siteProfile('reading-list')['colours'] === $readingPalette, 'Failed saves must retain the previous full palette.');
$db->exec('DROP TRIGGER reading_colour_failure');
check($repo->saveForSite('reading-list', ['reset' => true], $siteActor)['colours'] === $reading['defaults'], 'Reset must restore the original Reading List palette.');
check(array_diff_key($repo->forSite(), ['reading-list' => true]) === $otherProfiles, 'Reading List reset must leave Rota and Countries intact.');
echo "Reading List profiles: six statuses, full palette storage, Site Admin only, blocked personal access, persistence, independent reset, validation, permission checks and transactional rollback passed.\n";
