<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/SiteEditorRepository.php';
require dirname(__DIR__) . '/src/HoursTrackerRepository.php';

use ERCHub\HubIcon;
use ERCHub\SiteEditorRepository;

$db = new class ('sqlite::memory:') extends PDO {
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(' FOR UPDATE', '', $query);
        $query = preg_replace('/ON DUPLICATE KEY UPDATE.*$/s',
            'ON CONFLICT(setting_key) DO UPDATE SET setting_json = excluded.setting_json, '
                . 'updated_by_user_id = excluded.updated_by_user_id, updated_at = CURRENT_TIMESTAMP', $query);
        return parent::prepare($query, $options);
    }
};
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec('CREATE TABLE hub_site_editor_settings (setting_key TEXT PRIMARY KEY, setting_json TEXT NOT NULL, updated_by_user_id INTEGER, updated_at TEXT)');
$db->exec('CREATE TABLE hub_site_content_overrides (content_key TEXT PRIMARY KEY, content_value TEXT NOT NULL, updated_by_user_id INTEGER, updated_at TEXT)');
$db->exec('CREATE TABLE hub_site_edit_audit (action TEXT, target_key TEXT, previous_value TEXT, new_value TEXT, actor_user_id INTEGER, actor_username TEXT)');
$repository = new SiteEditorRepository($db);
$admin = ['id' => 1, 'username' => 'test-admin', 'display_name' => 'Test Admin', 'position' => 'Administrator'];
$headings = ['tools-workplace', 'tools-people', 'logs-ag-workplace', 'admin-accounts-heading', 'admin-site-heading', 'admin-tests-heading', 'admin-training-heading', 'admin-leave-heading', 'admin-playground-heading'];

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$initial = $repository->state($admin);
check(in_array('dossier', array_column($repository->navigationModulesFor('tools', $admin), 'id'), true), 'Dossier must be available under Tools.');
$legacyTools = $initial['navigation'];
$legacyTools['tools'] = array_values(array_diff($legacyTools['tools'], ['dossier']));
$db->prepare('INSERT OR REPLACE INTO hub_site_editor_settings (setting_key, setting_json) VALUES (?, ?)')
    ->execute(['primary_navigation_v1', json_encode($legacyTools, JSON_THROW_ON_ERROR)]);
$migratedTools = (new SiteEditorRepository($db))->navigation()['tools'];
check($migratedTools[array_search('wording-templates', $migratedTools, true) + 1] === 'dossier',
    'Saved Tools menus must gain Dossier next to Templates.');
check(!in_array('dossier', array_column($repository->navigationModulesFor('tools', $admin + ['disabled_modules' => ['dossier']]), 'id'), true),
    'Dossier access set to Off must hide its Tools card.');
$schematicViewer = $admin + ['can_view_schematics' => true];
$schematicOff = $schematicViewer + ['disabled_modules' => ['schematics']];
check(in_array('schematic-viewer', array_column($repository->navigationModulesFor('tools', $schematicViewer), 'id'), true)
    && !in_array('schematic-viewer', array_column($repository->navigationModulesFor('tools', $schematicOff), 'id'), true)
    && in_array('schematic-viewer', $repository->state($schematicOff)['hidden_navigation'], true),
    'Disabling Schematic Viewer must hide its Tools card and sidebar link for authorised viewers.');
$calendarOff = ['id' => 2, 'position' => 'ERC', 'disabled_modules' => ['event_calendar']];
check(in_array('event-calendar', $repository->state($calendarOff)['hidden_navigation'], true), 'Calendar Off must hide the full-calendar link.');
$strippedCalendarViewer = $calendarOff + ['can_view_stripped_event_calendar' => true];
check(!in_array('event-calendar', $repository->state($strippedCalendarViewer)['hidden_navigation'], true), 'The sidebar must show the stripped-calendar link.');
$calendarCard = array_column($repository->navigationModulesFor('tools', $strippedCalendarViewer), null, 'id')['event-calendar'] ?? [];
check(($calendarCard['state'] ?? '') === 'VIEW ONLY' && ($calendarCard['url'] ?? '') === '/tools/event-calendar',
    'The Tools card must open the view-only calendar.');
$db->exec("DELETE FROM hub_site_editor_settings WHERE setting_key = 'primary_navigation_v1'");
check($initial['navigation']['sentryp'] === ['sentryp-tracker', 'sentryp-trip-data'], 'Tracker and Trip Data must start inside SenTryp.');
check(in_array('sentryp-tracker', $initial['deletable_navigation_ids'], true), 'Tracker must use the shared navigation controls.');
$legacySentryp = $initial['navigation'];
unset($legacySentryp['sentryp']);
$legacySentryp['main'] = ['overview', 'rota', 'resources', 'training-menu', 'logs', 'tools', 'admin'];
array_splice($legacySentryp['tools'], 3, 0, ['tools-sentryp', 'sentryp-trip-data', 'sentryp-tracker']);
$db->prepare('INSERT OR REPLACE INTO hub_site_editor_settings (setting_key, setting_json) VALUES (?, ?)')
    ->execute(['primary_navigation_v1', json_encode($legacySentryp, JSON_THROW_ON_ERROR)]);
$sentrypRepository = new SiteEditorRepository($db);
$migratedSentryp = $sentrypRepository->navigation();
check($migratedSentryp['main'] === ['overview', 'rota', 'resources', 'training-menu', 'logs', 'tools', 'sentryp'],
    'SenTryp must appear after Tools without reordering the main menu.');
check($migratedSentryp['sentryp'] === ['sentryp-trip-data', 'sentryp-tracker'] && $migratedSentryp['tools'] === $initial['navigation']['tools'],
    'The old SenTryp links must move together in their saved order.');
array_shift($migratedSentryp['sentryp']);
$migratedSentryp['resources'][] = 'sentryp-trip-data';
$sentrypRepository->saveNavigation($migratedSentryp, false, $admin);
$sentrypRepository = new SiteEditorRepository($db);
check($sentrypRepository->navigation()['sentryp'] === ['sentryp-tracker']
    && in_array('sentryp-trip-data', $sentrypRepository->navigation()['resources'], true),
    'Moving a SenTryp link in Site Settings must survive a reload.');
$sentrypRepository->saveNavigation([], true, $admin);
check($initial['navigation']['admin'][array_search('admin-site-settings', $initial['navigation']['admin'], true) + 1] === 'admin-site-admin', 'Site Admin must start next to Site Settings in SITE.');
check(in_array('admin-site-admin', $initial['deletable_navigation_ids'], true), 'Site Admin must use the shared navigation controls.');
$legacySite = $initial['navigation'];
$legacySite['admin'] = array_values(array_diff($legacySite['admin'], ['admin-site-admin', 'admin-people', 'admin-powers', 'admin-shifts', 'admin-logs-heading', 'admin-call-settings']));
$legacySite['admin'] = array_map(static fn (string $id): string => $id === 'admin-notice-board-lab' ? 'admin-rota-lab' : $id, $legacySite['admin']);
$db->prepare('INSERT OR REPLACE INTO hub_site_editor_settings (setting_key, setting_json) VALUES (?, ?)')->execute(['primary_navigation_v1', json_encode($legacySite, JSON_THROW_ON_ERROR)]);
$migratedSite = (new SiteEditorRepository($db))->navigation();
check($migratedSite['admin'][array_search('admin-site-settings', $migratedSite['admin'], true) + 1] === 'admin-site-admin', 'Existing saved navigation must acquire Site Admin within SITE.');
check(array_slice($migratedSite['admin'], array_search('admin-site-heading', $migratedSite['admin'], true) - 3, 3)
    === ['admin-people', 'admin-powers', 'admin-shifts'], 'Older saved layouts must acquire the Account tools in Admin Mode.');
check(!in_array('admin-rota-lab', $migratedSite['admin'], true)
    && $migratedSite['admin'][array_search('admin-playground-heading', $migratedSite['admin'], true) + 1] === 'admin-notice-board-lab',
    'Older layouts must drop Rota Lab and keep Notice Board Lab under Playground.');
$db->exec("DELETE FROM hub_site_editor_settings WHERE setting_key = 'primary_navigation_v1'");
check($initial['navigation']['main'] === ['overview', 'rota', 'resources', 'training-menu', 'tools', 'sentryp', 'logs'], 'The default Hub navigation must have no Admin group.');
check($initial['navigation']['training-menu'] === ['test-centre', 'training', 'sops'], 'Training does not contain Test Centre, Reading List and SOPs.');
check($initial['navigation']['resources'] === ['leave', 'hours-tracker', 'appraisals', 'daily-tasks'], 'Resources has an unexpected default order.');
check(array_column($repository->navigationModulesFor('training-menu', $admin), 'id') === ['test-centre', 'training', 'sops'], 'The Training landing page does not follow its submenu.');
$staffWithSopsOff = ['id' => 2, 'position' => 'ERC', 'disabled_modules' => ['sops']];
check(in_array('sops', $repository->state($staffWithSopsOff)['hidden_navigation'], true)
    && array_column($repository->navigationModulesFor('training-menu', $staffWithSopsOff), 'id') === ['test-centre', 'training'],
    'Off must hide the module from navigation and its landing page.');
check($initial['navigation']['resources'][array_search('leave', $initial['navigation']['resources'], true) + 1] === 'hours-tracker', 'Hours Tracker is not immediately below Leave.');
check(in_array('hours-tracker', $initial['deletable_navigation_ids'], true), 'Hours Tracker is not integrated with navigation controls.');
foreach ($headings as $id) {
    check(in_array($id, $initial['deletable_navigation_ids'], true), "$id has no delete permission.");
    $repository->setNavigationItemEnabled($id, false, $admin);
    $repository->deleteNavigationItem($id, $admin);
    $fresh = (new SiteEditorRepository($db))->state($admin);
    check(in_array($id, $fresh['hidden_navigation'], true), "$id deletion was not persisted.");
    check(!in_array($id, array_merge(...array_values($fresh['navigation'])), true), "$id returned after refresh.");
    check(!in_array($id, $fresh['disabled_navigation'], true), "$id retained its disabled state.");
    foreach (array_diff(array_merge(...array_values($initial['navigation'])), $headings) as $link) {
        check(in_array($link, array_merge(...array_values($fresh['navigation'])), true), "$link was deleted with a heading.");
    }
}
$repository->saveNavigation([], true, $admin);
$restored = (new SiteEditorRepository($db))->state($admin);
check($restored['hidden_navigation'] === [], 'Restore default layout did not clear deleted headings.');
foreach ($headings as $id) check(in_array($id, array_merge(...array_values($restored['navigation'])), true), "$id was not restored.");

foreach (['overview', 'resources', 'training-menu', 'tools', 'sentryp', 'logs', 'admin'] as $id) {
    try {
        $repository->deleteNavigationItem($id, $admin);
        throw new RuntimeException("The protected $id container was deletable.");
    } catch (InvalidArgumentException) { }
}
try {
    $repository->deleteNavigationItem('admin-training-heading', ['id' => 2, 'username' => 'reader', 'position' => 'ERC']);
    throw new LogicException('A non-administrator deleted a heading.');
} catch (RuntimeException $error) {
    if ($error instanceof LogicException) throw $error;
}
$orders = $initial['navigation'];
$orders['main'][] = 'admin-training-heading';
$orders['admin'] = array_values(array_diff($orders['admin'], ['admin-training-heading']));
$repository->saveNavigation($orders, false, $admin);
check(!in_array('admin-training-heading', $repository->navigation()['main'], true), 'Deleting headings accidentally made them portable between groups.');
$repository->saveNavigation([], true, $admin);

// Existing site layouts move learning links once, retaining all other ordering.
$legacyTrainingOrders = $initial['navigation'];
unset($legacyTrainingOrders['training-menu']);
$legacyTrainingOrders['main'] = ['overview', 'rota', 'tools', 'sentryp', 'resources', 'logs', 'admin'];
$legacyTrainingOrders['resources'] = ['training', 'leave', 'hours-tracker', 'test-centre', 'appraisals'];
$db->prepare('INSERT OR REPLACE INTO hub_site_editor_settings (setting_key, setting_json) VALUES (?, ?)')
    ->execute(['primary_navigation_v1', json_encode($legacyTrainingOrders, JSON_THROW_ON_ERROR)]);
$trainingRepository = new SiteEditorRepository($db);
$trainingOrders = $trainingRepository->navigation();
check($trainingOrders['main'] === ['overview', 'rota', 'tools', 'sentryp', 'resources', 'training-menu', 'logs'], 'Migrating Training reordered the existing main menu.');
check($trainingOrders['training-menu'] === ['training', 'test-centre', 'sops'], 'Migrating Training lost the existing relative learning order.');
check($trainingOrders['resources'] === ['leave', 'hours-tracker', 'appraisals', 'daily-tasks'], 'Migrating Training changed the remaining Resources items.');
foreach (['test-centre', 'training'] as $id) {
    check(count(array_keys(array_merge(...array_values($trainingOrders)), $id, true)) === 1, "$id was duplicated by Training migration.");
}
check($trainingOrders['tools'] === $legacyTrainingOrders['tools'] && $trainingOrders['admin'] === $legacyTrainingOrders['admin'], 'Training migration changed an unrelated submenu.');
$trainingRepository->setNavigationItemEnabled('training', false, $admin);
$trainingRepository->deleteNavigationItem('test-centre', $admin);
$db->prepare('UPDATE hub_site_editor_settings SET setting_json = ? WHERE setting_key = ?')
    ->execute([json_encode($legacyTrainingOrders, JSON_THROW_ON_ERROR), 'primary_navigation_v1']);
$trainingRepository = new SiteEditorRepository($db);
check($trainingRepository->navigation()['training-menu'] === ['training', 'sops'], 'A deleted Test Centre returned during Training migration.');
check(array_column($trainingRepository->navigationModulesFor('training-menu', $admin), 'id') === ['sops'], 'A disabled Reading List was enabled by Training migration.');
$trainingRepository->saveNavigation([], true, $admin);

// Once migrated, intentional moves still control the sidebar and landing cards.
$modernOrders = $initial['navigation'];
$modernOrders['training-menu'] = ['test-centre'];
$modernOrders['resources'][] = 'training';
$trainingRepository->saveNavigation($modernOrders, false, $admin);
$modernRepository = new SiteEditorRepository($db);
check($modernRepository->navigation()['training-menu'] === ['test-centre', 'sops'], 'A modern Reading List move was overwritten or SOPs was not added.');
check(in_array('training', array_column($modernRepository->navigationModulesFor('resources', $admin), 'id'), true), 'A relocated Reading List is missing from its landing page.');
$modernRepository->saveNavigation([], true, $admin);

// Training supports the same custom links, section toggles and deletion controls.
$trainingRepository = new SiteEditorRepository($db);
$heading = $trainingRepository->createNavigationItem(['list' => 'training-menu', 'kind' => 'heading', 'label' => 'Extra learning'], $admin)['item'];
$link = $trainingRepository->createNavigationItem(['list' => 'training-menu', 'label' => 'Learning link', 'url' => '/tests', 'icon' => '✓'], $admin)['item'];
$trainingRepository->setNavigationItemEnabled($heading['id'], false, $admin);
check(in_array($link['id'], $trainingRepository->effectiveDisabledNavigation(), true), 'Training section toggles do not affect their children.');
check(!in_array($link['id'], array_column($trainingRepository->navigationModulesFor('training-menu', $admin), 'id'), true), 'A disabled Training section still appears on its landing page.');
$trainingRepository->deleteNavigationItem($heading['id'], $admin);
check(in_array($link['id'], array_column($trainingRepository->navigationModulesFor('training-menu', $admin), 'id'), true), 'Deleting a Training heading removed its child link.');
$trainingRepository->deleteNavigationItem($link['id'], $admin);
$trainingRepository->saveNavigation([], true, $admin);
$repository = new SiteEditorRepository($db);

// Existing layouts gain the shortcut beside Leave, without overriding later moves.
$legacyOrders = array_map(static fn (array $ids): array => array_values(array_diff($ids, ['hours-tracker'])), $initial['navigation']);
$legacyOrders['resources'] = array_values(array_diff($legacyOrders['resources'], ['leave']));
array_splice($legacyOrders['tools'], 2, 0, ['leave']);
$db->prepare('INSERT OR REPLACE INTO hub_site_editor_settings (setting_key, setting_json) VALUES (?, ?)')
    ->execute(['primary_navigation_v1', json_encode($legacyOrders, JSON_THROW_ON_ERROR)]);
$migratedRepository = new SiteEditorRepository($db);
$migratedOrders = $migratedRepository->navigation();
check($migratedOrders['tools'][array_search('leave', $migratedOrders['tools'], true) + 1] === 'hours-tracker', 'Older saved layouts did not put Hours Tracker after a relocated Leave item.');
check(array_values(array_diff($migratedOrders['tools'], ['hours-tracker'])) === $legacyOrders['tools'], 'Introducing Hours Tracker changed existing menu order.');
$migratedOrders['tools'] = array_values(array_diff($migratedOrders['tools'], ['hours-tracker']));
array_unshift($migratedOrders['resources'], 'hours-tracker');
$migratedRepository->saveNavigation($migratedOrders, false, $admin);
check((new SiteEditorRepository($db))->navigation()['resources'][0] === 'hours-tracker', 'A saved Hours Tracker move was overwritten.');
$migratedRepository->setNavigationItemEnabled('hours-tracker', false, $admin);
check(!in_array('hours-tracker', array_column($migratedRepository->navigationModulesFor('resources', $admin), 'id'), true), 'Disabling Hours Tracker did not hide its module shortcut.');
$migratedRepository->deleteNavigationItem('hours-tracker', $admin);
check(!in_array('hours-tracker', array_merge(...array_values((new SiteEditorRepository($db))->navigation())), true), 'A deleted Hours Tracker item returned during layout migration.');
$migratedRepository->saveNavigation([], true, $admin);
$repository = new SiteEditorRepository($db);

$schema = file_get_contents(dirname(__DIR__) . '/database/schema.sql');
preg_match('/-- Rename the established reading module once,[\s\S]*?(?=-- Brew Fund:)/', $schema, $migration);
check(isset($migration[0]), 'Reading List label migration is missing.');
$db->exec("INSERT INTO hub_site_content_overrides (content_key, content_value) VALUES ('nav.training', 'Training'), ('nav.admin.training', 'Training'), ('nav.heading.training', 'LEARNING'), ('unrelated.label', 'Training')");
$labelMigration = str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $migration[0]);
$db->exec($labelMigration);
$content = (new SiteEditorRepository($db))->content();
check($content['nav.training'] === 'Reading List' && $content['nav.admin.training'] === 'Reading List', 'Saved Training labels were not renamed.');
check($content['nav.heading.training'] === 'LEARNING' && $content['unrelated.label'] === 'Training', 'Label migration changed unrelated wording.');
$db->exec("UPDATE hub_site_content_overrides SET content_value = 'Training' WHERE content_key = 'nav.training'");
$db->exec($labelMigration);
check((new SiteEditorRepository($db))->content()['nav.training'] === 'Training', 'A repeated deployment overwrote later administrator wording.');
$db->exec("DELETE FROM hub_site_content_overrides WHERE content_key IN ('nav.training', 'nav.admin.training')");

function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function hub_url(string $path): string { return $path; }
function hub_path(): string { return '/admin/site-settings'; }
function hub_asset_url(string $name): string { return '/assets/' . $name; }
function hub_avatar_style(array $person): string { return ''; }
function hub_initials(array $person): string { return 'TA'; }

function renderNavigation(SiteEditorRepository $repository, array $admin, string $view = 'site-settings', bool $hoursTrackerOpen = false, ?string $navigationPage = null, array $accountPreferences = []): string
{
    $user = $admin + array_fill_keys(['can_manage_portal', 'can_manage_tests', 'can_manage_training', 'can_review_leave', 'can_manage_leave_balances', 'can_manage_initials', 'can_manage_permissions'], true);
    $siteEditorState = $repository->state($user);
    $siteSettings = [];
    $activePage = $navigationPage ?? ($view === 'site-settings' ? 'admin-site-settings' : $view);
    $pageScripts = $view === 'site-settings' ? ['site-settings.js'] : [];
    if (in_array($view, ['training-menu', 'resources', 'sentryp', 'tools'], true)) {
        $navigationModules = $repository->navigationModulesFor($view, $user);
    }
    if ($view === 'admin-overview') {
        $adminSections = $repository->adminSectionsFor($user);
    }
    $pageTitle = match ($activePage) {
        'admin-overview' => 'Admin Overview',
        'admin-reminders' => 'Custom Notifications',
        'resources' => 'Resources',
        default => 'Site Settings',
    };
    $csrfToken = 'test-token';
    $hoursReviewCount = max(0, (int) (getenv('ERC_HOURS_REVIEW_COUNT') ?: 0));
    $leaveData = [
        'year' => 2026, 'requests' => [],
        'balance' => ['available_days' => 28.0, 'allowance_days' => 28.0, 'adjustment_days' => 0.0, 'used_days' => 0.0, 'pending_days' => 0.0, 'remaining_days' => 28.0],
    ];
    ob_start();
    include dirname(__DIR__) . '/views/' . $view . '.php';
    $content = ob_get_clean();
    ob_start();
    include dirname(__DIR__) . '/views/layout.php';
    return ob_get_clean();
}

$markup = renderNavigation(new SiteEditorRepository($db), $admin);
check(!str_contains($markup, 'data-site-nav-id="admin-site-admin"'), 'Ordinary Administrators must not see the Site Admin link.');
$siteAdminMarkup = renderNavigation(new SiteEditorRepository($db), $admin + ['can_site_admin' => true], 'resources', false, 'admin-site-admin');
check((bool) preg_match('/data-site-nav-id="admin-site-admin"[^>]*class="active"/', $siteAdminMarkup), 'The assigned Site Administrator must see the active SITE link.');
$siteOnlyActor = ['id' => 3, 'username' => 'site-only', 'display_name' => 'Site Only', 'position' => 'ERC', 'can_site_admin' => true, 'can_manage_portal' => true]
    + array_fill_keys(['can_manage_tests', 'can_manage_training', 'can_review_leave', 'can_manage_leave_balances', 'can_manage_initials', 'can_manage_permissions'], false);
$siteOnlyMarkup = renderNavigation(new SiteEditorRepository($db), $siteOnlyActor, 'resources', false, 'admin-site-admin');
check(str_contains($siteOnlyMarkup, 'data-site-nav-id="admin-site-admin"') && str_contains($siteOnlyMarkup, 'data-site-nav-id="admin-site-heading"'), 'A Site Admin-only account must still have a SITE submenu.');
check(!str_contains($siteOnlyMarkup, 'data-site-nav-id="admin-site-settings"') && !str_contains($siteOnlyMarkup, 'data-site-nav-id="admin-account-creator"'), 'Site Admin must not expose unrelated Administrator-only links.');
$unprivilegedActor = array_replace($siteOnlyActor, [
    'id' => 4, 'username' => 'staff', 'display_name' => 'Staff', 'can_site_admin' => false, 'can_manage_portal' => false,
]);
$callOnlyActor = array_replace($unprivilegedActor, ['can_manage_portal' => true, 'can_manage_calls' => true]);
$filesOnlyActor = array_replace($unprivilegedActor, ['can_manage_portal' => true, 'can_view_personal_files' => true]);
$modeRepository = new SiteEditorRepository($db);
foreach ([
    [$siteOnlyActor, 'admin-site-admin'],
    [$callOnlyActor, 'admin-call-settings'],
    [$filesOnlyActor, 'admin-p-files'],
] as [$actor, $moduleId]) {
    $sections = $modeRepository->adminSectionsFor($actor);
    check(count($sections) === 1 && array_column($sections[0]['items'], 'id') === [$moduleId],
        'A delegated account must see only the areas covered by its powers in Admin Mode.');
}
check(!SiteEditorRepository::canUseAdminMode(['position' => 'Observer', 'can_manage_portal' => true]), 'Observer cannot enter Admin Mode.');
$staffMarkup = renderNavigation($modeRepository, $unprivilegedActor, 'resources');
check(!str_contains($staffMarkup, 'data-enter-admin-mode') && !str_contains($staffMarkup, 'id="admin-mode-navigation"'),
    'Ordinary staff must have no Admin Mode switch or navigation.');
$hubMarkup = renderNavigation($modeRepository, $admin, 'resources');
check(str_contains($hubMarkup, 'data-hub-mode="hub"') && str_contains($hubMarkup, 'data-enter-admin-mode')
    && !str_contains($hubMarkup, 'data-site-nav-id="admin"')
    && (bool) preg_match('/id="admin-mode-navigation"[^>]* hidden>/', $hubMarkup), 'The Hub must offer a switch without showing an Admin menu.');
$adminModeMarkup = renderNavigation($modeRepository, $admin + ['can_manage_employee_shifts' => true], 'admin-overview');
check(str_contains($adminModeMarkup, 'data-hub-mode="admin"') && str_contains($adminModeMarkup, 'data-exit-admin-mode')
    && (bool) preg_match('/data-site-nav-list="main"[^>]* hidden>/', $adminModeMarkup)
    && str_contains($adminModeMarkup, 'data-site-module-id="admin-powers"')
    && str_contains($adminModeMarkup, 'data-site-module-id="admin-shifts"'), 'Admin Overview must replace Hub navigation and show the permitted tools.');
foreach ($headings as $id) {
    check((bool) preg_match('/data-site-nav-id="' . $id . '"[^>]*data-site-nav-deletable="true"/', $markup), "$id is protected in the interactive sidebar.");
    check((bool) preg_match('/data-nav-id="' . $id . '"[\s\S]*?data-site-navigation-delete/', $markup), "$id has no delete control in Site Settings.");
}
check(str_contains($markup, 'data-site-edit-key="nav.training">Reading List</span>'), 'The Reading List link has the wrong wording.');
check(str_contains($markup, 'data-site-navigation-group="training-menu"'), 'Training has no Site Settings group.');
check(str_contains($markup, '<option value="training-menu">Training submenu</option>'), 'Custom menu links cannot be added to Training in Site Settings.');
$trainingMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'training-menu');
check(str_contains($markup, 'data-site-navigation-group="sentryp"')
    && str_contains($markup, '<option value="sentryp">SenTryp submenu</option>'),
    'Site Settings must manage the SenTryp submenu.');
$sentrypMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'sentryp');
check(str_contains($sentrypMarkup, 'data-site-edit-key="nav.heading.sentryp">SenTryp</span>'), 'The main menu must retain its editable SenTryp label.');
foreach (['tracker', 'trip-data'] as $page) {
    check(str_contains($sentrypMarkup, 'data-site-module-id="sentryp-' . $page . '"'), "The SenTryp page is missing its $page card.");
    $activeMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'resources', false, 'tools-sentryp-' . $page);
    check((bool) preg_match('/data-site-nav-id="sentryp"[^>]*data-nav-pinned="true"/', $activeMarkup)
        && (bool) preg_match('/data-site-nav-id="sentryp-' . $page . '"[^>]*class="active"/', $activeMarkup)
        && (bool) preg_match('/data-site-nav-id="tools"[^>]*data-nav-pinned="false"/', $activeMarkup),
        "SenTryp and its $page link must be active together.");
}
$toolsMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'tools');
check(!str_contains($toolsMarkup, 'data-site-nav-id="tools-sentryp"') && !str_contains($toolsMarkup, 'data-site-module-id="sentryp-'),
    'The old SenTryp section and cards must leave Tools.');
$tripDataOnly = ['id' => 2, 'position' => 'ERC', 'disabled_modules' => ['sentryp_tracker']] + $admin;
$restrictedSentrypMarkup = renderNavigation(new SiteEditorRepository($db), $tripDataOnly, 'sentryp');
check(!str_contains($restrictedSentrypMarkup, 'data-site-nav-id="sentryp-tracker"')
    && !str_contains($restrictedSentrypMarkup, 'data-site-module-id="sentryp-tracker"')
    && str_contains($restrictedSentrypMarkup, 'data-site-module-id="sentryp-trip-data"'),
    'The SenTryp menu and landing page must respect rank access to each module.');
foreach (['test-centre', 'training', 'sops'] as $moduleId) {
    check(str_contains($trainingMarkup, 'data-site-module-id="' . $moduleId . '"'), "Training does not render the $moduleId module card.");
}
check(!str_contains($trainingMarkup, 'data-site-module-id="leave"'), 'Training includes an unrelated Resources card.');
$resourcesMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'resources', false, 'resources');
check(!str_contains($resourcesMarkup, 'data-site-module-id="test-centre"') && !str_contains($resourcesMarkup, 'data-site-module-id="training"'), 'Resources still contains the learning module cards.');
foreach (['training-menu', 'tests', 'training', 'sops'] as $navigationPage) {
    $activeMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'training-menu', false, $navigationPage);
    check((bool) preg_match('/data-site-nav-id="training-menu"[^>]*class="[^"]*section-active"[^>]*data-nav-pinned="true"/', $activeMarkup), "Training is not active on $navigationPage.");
    check((bool) preg_match('/data-site-nav-id="resources"[^>]*data-nav-pinned="false"/', $activeMarkup), "Resources remains active on $navigationPage.");
}
check(str_contains($markup, 'data-site-edit-key="nav.admin.training">Reading List</span>'), 'Admin navigation still says Training.');
check(str_contains($markup, 'data-site-nav-id="hours-tracker"'), 'Hours Tracker is missing from the sidebar.');
check(str_contains($markup, 'href="/leave?hours=1"'), 'Hours Tracker does not link to the existing Leave popup.');
check((bool) preg_match('/data-nav-id="hours-tracker"[\s\S]*?data-site-navigation-delete/', $markup), 'Hours Tracker has no Site Settings navigation controls.');
$hoursMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'leave', true);
check((bool) preg_match('/data-hours-shift-units[^>]*\bchecked\b/', $hoursMarkup), 'Shift Units must start enabled.');
$hoursOffMarkup = renderNavigation(new SiteEditorRepository($db), $admin, 'leave', accountPreferences: ['hours_shift_units' => false]);
check(str_contains($hoursOffMarkup, 'data-hours-shift-units') && !preg_match('/data-hours-shift-units[^>]*\bchecked\b/', $hoursOffMarkup),
    'A saved off choice must render the Hours Tracker switch off.');
check((bool) preg_match('/data-site-nav-id="hours-tracker"[^>]*class="active"/', $hoursMarkup), 'The Hours Tracker deep link is not marked active.');
check((bool) preg_match('/data-site-nav-id="leave"[^>]*class=""/', $hoursMarkup), 'Leave and Hours Tracker are both marked active for a deep link.');
check(substr_count($hoursMarkup, 'data-hours-dialog ') === 1, 'The Hours Tracker popup has been duplicated.');
check(str_contains($hoursMarkup, 'class="button ghost hours-open-button"'), 'The original Hours Tracker button was removed.');
preg_match_all('/data-hours-tab="([^"]+)"/', $hoursMarkup, $hoursTabs);
check($hoursTabs[1] === ['mine', 'review', 'adjust', 'audit', 'scheduled', 'all'], 'Audit Log must have its own Hours Tracker tab.');
check(str_contains($hoursMarkup, 'data-hours-audit-panel="tracker"') && str_contains($hoursMarkup, 'data-hours-audit-panel="rota"'),
    'Audit Log needs separate Hours Tracker and Rota panels.');
check(str_contains($hoursMarkup, 'data-hours-panel="scheduled"') && str_contains($hoursMarkup, 'data-hours-scheduled-filter')
    && str_contains($hoursMarkup, 'data-hours-scheduled-balances'), 'Scheduled needs its own searchable balance panel.');
check(str_contains($hoursMarkup, 'hours-all-balances-groups'), 'All Balances does not use nested groups.');
$managerActor = $admin;
$managerActor['position'] = 'ERC';
$managerActor['can_manage_leave_balances'] = true;
$managerMarkup = renderNavigation(new SiteEditorRepository($db), $managerActor, 'leave');
check(str_contains($managerMarkup, 'data-hours-tab="scheduled"') && str_contains($managerMarkup, 'data-hours-tab="all"')
    && !str_contains($managerMarkup, 'data-hours-tab="adjust"') && !str_contains($managerMarkup, 'data-hours-tab="audit"')
    && !str_contains($managerMarkup, 'data-hours-tab="review"'), 'Leave-balance managers did not receive read-only Scheduled and All Balances tabs.');
$ordinaryActor = $managerActor;
$ordinaryActor['can_manage_leave_balances'] = false;
foreach (['all', 'scheduled'] as $balanceTab) {
    check(!str_contains(renderNavigation(new SiteEditorRepository($db), $ordinaryActor, 'leave'), 'data-hours-tab="' . $balanceTab . '"'), 'An all-account balance tab is rendered for an unprivileged account.');
}
$repository->deleteNavigationItem('admin-training-heading', $admin);
$deletedMarkup = renderNavigation(new SiteEditorRepository($db), $admin);
check(!str_contains($deletedMarkup, 'data-site-nav-id="admin-training-heading"'), 'A deleted heading returned in the server-rendered sidebar.');
check(str_contains($deletedMarkup, 'data-site-nav-id="admin-training"'), 'Deleting a section removed its Reading List link.');

check(HubIcon::has(HubIcon::DEFAULT_PICKER_ICON) && HubIcon::has('custom-envelope'), 'The picker catalogue is missing icons from the Hub sprite.');
$menu = ['label' => 'Policies', 'url' => '/resources/policies'];
$iconRepository = new SiteEditorRepository($db);
$mainIconLink = $iconRepository->createNavigationItem($menu + ['list' => 'main', 'icon_name' => 'custom-envelope'], $admin)['item'];
$resourcesIconLink = $iconRepository->createNavigationItem($menu + ['list' => 'resources', 'icon_name' => 'folder-lock'], $admin)['item'];
$adminIconLink = $iconRepository->createNavigationItem($menu + ['list' => 'admin', 'icon_name' => 'globe-hemisphere-west'], $admin)['item'];
$legacyIconLink = $iconRepository->createNavigationItem($menu + ['list' => 'tools', 'icon' => '★'], $admin)['item'];
$iconRepository = new SiteEditorRepository($db);
$savedIcons = array_column($iconRepository->customNavigation(), null, 'id');
check($savedIcons[$mainIconLink['id']]['icon_name'] === 'custom-envelope', 'A picked custom icon name did not survive reloading the repository.');
check($savedIcons[$legacyIconLink['id']]['icon'] === '★' && !isset($savedIcons[$legacyIconLink['id']]['icon_name']), 'An existing custom glyph was changed.');
foreach (['unknown-symbol', ['book-open-text']] as $invalidIcon) {
    try {
        $iconRepository->createNavigationItem($menu + ['list' => 'main', 'icon_name' => $invalidIcon], $admin);
        throw new RuntimeException('A value outside the picker catalogue was saved.');
    } catch (InvalidArgumentException $error) {
        check($error->getMessage() === 'Choose an icon from the picker.', 'Invalid picker values must get a clear error.');
    }
}
check($savedIcons === array_column((new SiteEditorRepository($db))->customNavigation(), null, 'id'), 'A rejected icon changed the navigation records.');
$pickerResources = renderNavigation($iconRepository, $admin, 'resources');
$pickerAdmin = renderNavigation($iconRepository, $admin, 'admin-overview');
foreach ([
    [$pickerResources, 'nav', $mainIconLink],
    [$pickerResources, 'nav', $resourcesIconLink],
    [$pickerResources, 'module', $resourcesIconLink],
    [$pickerAdmin, 'nav', $adminIconLink],
    [$pickerAdmin, 'module', $adminIconLink],
] as [$html, $surface, $link]) {
    check(preg_match('/data-site-' . $surface . '-id="' . $link['id'] . '"[^>]*>\s*<(?:span|i)[^>]*><svg[^>]*data-hub-icon="' . $link['icon_name'] . '"/', $html) === 1,
        'The picked icon did not render on a saved navigation link or card.');
}

foreach ([$mainIconLink, $resourcesIconLink, $adminIconLink, $legacyIconLink] as $link) {
    $iconRepository->deleteNavigationItem($link['id'], $admin);
}
if (getenv('ERC_ICON_PICKER_FIXTURE')) {
    foreach (json_decode((string) (getenv('ERC_ICON_PICKER_ITEMS') ?: '[]'), true, 512, JSON_THROW_ON_ERROR) as $item) {
        $iconRepository->createNavigationItem($item, $admin);
    }
    echo renderNavigation($iconRepository, $admin, getenv('ERC_ICON_PICKER_FIXTURE') === 'resources' ? 'resources' : 'site-settings');
} elseif (getenv('ERC_HOURS_TRACKER_FIXTURE') === '1') {
    echo getenv('ERC_HOURS_TRACKER_MANAGER') === '1' ? $managerMarkup : (getenv('ERC_HOURS_TRACKER_OPEN') === '1'
        ? $hoursMarkup : renderNavigation(new SiteEditorRepository($db), $admin, 'leave'));
} elseif (getenv('ERC_TRAINING_MENU_FIXTURE') === '1') {
    echo renderNavigation(new SiteEditorRepository($db), $admin, 'training-menu', false, getenv('ERC_TRAINING_ACTIVE_PAGE') ?: null);
} elseif (getenv('ERC_ADMIN_MODE_FIXTURE') === 'hub') {
    echo $hubMarkup;
} elseif (getenv('ERC_ADMIN_MODE_FIXTURE') === 'overview') {
    echo $adminModeMarkup;
} elseif (getenv('ERC_ADMIN_MODE_FIXTURE') === 'reminders') {
    echo renderNavigation($modeRepository, $admin, 'admin-reminders');
} elseif (getenv('ERC_ADMIN_MODE_FIXTURE') === 'staff') {
    echo $staffMarkup;
} elseif (getenv('ERC_SITE_NAVIGATION_FIXTURE') === '1') {
    echo $markup;
} else {
    echo "Site navigation deletion, restoration, permissions, rendering and menu migration checks passed.\n";
}
