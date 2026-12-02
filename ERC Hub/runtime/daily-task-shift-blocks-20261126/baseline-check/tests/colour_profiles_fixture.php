<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/ColourProfilePreferencesRepository.php';
require dirname(__DIR__) . '/src/AccountPreferencesRepository.php';
require dirname(__DIR__) . '/src/PasswordCredentials.php';

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_avatar_style(array $user): string { return 'background:#147f73;color:#fff'; }
function hub_initials(array $user): string { return 'TS'; }
function hub_url(string $path): string { return $path; }

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->exec('CREATE TABLE hub_user_preferences (user_id INTEGER, preference_key TEXT, preference_value TEXT, PRIMARY KEY(user_id, preference_key))');
$db->exec('CREATE TABLE hub_portal_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT, updated_by_user_id INTEGER)');
$profiles = new ERCHub\ColourProfilePreferencesRepository($db);
$appraisalFontChoices = ERCHub\AccountPreferencesRepository::APPRAISAL_FONTS;
$siteDefaults = getenv('COLOUR_SITE_DEFAULTS') === '1';
$colourProfiles = $siteDefaults ? $profiles->forSite() : ['rota' => $profiles->forUser(1, 'rota'), 'countries' => $profiles->forUser(1, 'countries')];
$user = ['id' => 1, 'display_name' => 'Test account', 'username' => 'test', 'position' => 'ERC', 'can_edit_rota' => false];
require dirname(__DIR__) . ($siteDefaults ? '/views/site-admin.php' : '/views/account.php');
?>
<script type="application/json" id="colour-profiles-test-data"><?= json_encode($colourProfiles, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
