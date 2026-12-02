<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require_once dirname(__DIR__) . '/src/RotaTextSizes.php';
$navigation = is_array($siteEditorState['navigation'] ?? null) ? $siteEditorState['navigation'] : [];
$customNavigation = is_array($siteEditorState['custom_navigation'] ?? null) ? $siteEditorState['custom_navigation'] : [];
$disabledNavigation = is_array($siteEditorState['disabled_navigation'] ?? null) ? $siteEditorState['disabled_navigation'] : [];
$effectiveDisabledNavigation = is_array($siteEditorState['effective_disabled_navigation'] ?? null) ? $siteEditorState['effective_disabled_navigation'] : [];
$toggleableNavigationIds = is_array($siteEditorState['toggleable_navigation_ids'] ?? null) ? $siteEditorState['toggleable_navigation_ids'] : [];
$deletableNavigationIds = is_array($siteEditorState['deletable_navigation_ids'] ?? null) ? $siteEditorState['deletable_navigation_ids'] : [];
$navigationColours = is_array($siteEditorState['navigation_colours'] ?? null) ? $siteEditorState['navigation_colours'] : [];
$customLabels = [];
$customKinds = [];
$customEndsSection = [];
foreach ($customNavigation as $customItem) {
    if (is_array($customItem)) {
        $customLabels[(string) ($customItem['id'] ?? '')] = (string) ($customItem['label'] ?? 'Custom link');
        $customKinds[(string) ($customItem['id'] ?? '')] = (string) ($customItem['kind'] ?? 'link');
        $customEndsSection[(string) ($customItem['id'] ?? '')] = (bool) ($customItem['ends_section'] ?? true);
    }
}
$navigationLabels = [
    'overview' => 'Overview', 'rota' => 'Rota', 'resources' => 'Resources', 'training-menu' => 'Training', 'tools' => 'Tools', 'sentryp' => 'SenTryp', 'logs' => 'Logs',
    'sentryp-tracker' => 'Tracker', 'sentryp-trip-data' => 'Trip Data',
    'test-centre' => 'Test Centre', 'training' => 'Reading List', 'leave' => 'Leave', 'messages' => 'Messages', 'notice-board' => 'Notice Board',
    'brew-fund' => 'Brew Fund', 'team' => 'Team', 'wording-templates' => 'Templates', 'threat-level-log' => 'Threat Level Log', 'call-log' => 'Call Log', 'it-faults' => 'IT Faults',
    'dossier' => 'Dossier',
    'tools-workplace' => 'WORKPLACE', 'tools-people' => 'PEOPLE', 'logs-ag-workplace' => 'AG WORKPLACE',
    'admin-accounts-heading' => 'ACCOUNTS', 'admin-account-creator' => 'Account Creator', 'admin-reminders' => 'Reminders', 'admin-site-heading' => 'SITE', 'admin-site-settings' => 'Site Settings',
    'admin-people' => 'Initials & Colours', 'admin-powers' => 'Powers', 'admin-shifts' => 'Shifts',
    'admin-tests-heading' => 'TESTS', 'admin-tests' => 'Tests', 'admin-questions' => 'Question Bank', 'admin-assignments' => 'Assignments',
    'admin-training-heading' => 'TRAINING', 'admin-training' => 'Reading List',
    'admin-leave-heading' => 'LEAVE', 'admin-leave-review' => 'Leave Review', 'admin-balances' => 'Balances',
    'admin-logs-heading' => 'LOGS', 'admin-call-settings' => 'Call Log Settings',
    'admin-playground-heading' => 'PLAYGROUND', 'admin-notice-board-lab' => 'Notice Board Lab',
];
$groupLabels = ['main' => 'Main sidebar', 'resources' => 'Resources', 'training-menu' => 'Training', 'tools' => 'Tools', 'logs' => 'Logs', 'admin' => 'Admin Mode', 'sentryp' => 'SenTryp'];
$noticeBoardSettings = is_array($noticeBoardSettings ?? null)
    ? $noticeBoardSettings
    : (is_array($siteSettings ?? null) ? $siteSettings : []);
$noticeDisplayPeriod = (string) ($noticeBoardSettings['notice_default_display_period'] ?? 'week');
$noticeDefaultAudience = (string) ($noticeBoardSettings['notice_default_audience'] ?? 'all');
$noticeCardDensity = (string) ($noticeBoardSettings['notice_card_density'] ?? 'compact');
$privateMessageSettings = is_array($privateMessageSettings ?? null)
    ? $privateMessageSettings
    : (is_array($siteSettings ?? null) ? $siteSettings : []);
$attachmentStores = [
    'notice-board' => ['module' => 'notice-board', 'label' => 'STORED NOTICE ATTACHMENTS', 'summary' => $noticeAttachmentStorage ?? []],
    'private-messages' => ['module' => 'private-messages', 'label' => 'STORED PRIVATE ATTACHMENTS', 'summary' => $messageImageStorage ?? []],
];
$rotaBadgeSettings = is_array($rotaBadgeSettings ?? null) ? $rotaBadgeSettings : [];
$rotaBadgeControls = [
    ['shift_note', 'Shift note dot', 'The amber dot on a shift with a public note.', 11, 9],
    ['private_note', 'Private note P', 'The private-note marker at the top of a rota cell.', 13, 9],
    ['position_change', 'Position IN / OUT', 'The move labels at the top of a rota cell.', 18, 12],
    ['shift_flags', 'Shift flags', 'Bottom-right markers such as SS, E, CS and pending.', 18, 13],
    ['confirmed', 'Confirmed tick', 'The separate confirmation circle at the bottom-right.', 18, 13],
    ['day_header', 'Day header markers', 'Bank Holiday and position-change markers above the dates.', 20, 14],
];
$rotaTextSizeLimits = ERCHub\RotaTextSizes::normalise($rotaTextSizeLimits ?? []);
$rotaBadgeGroups = [
    'Notes & headers' => ['shift_note', 'private_note', 'day_header'],
    'Shift markers' => ['position_change', 'shift_flags', 'confirmed'],
];
?>
<div class="page-content site-settings-page" data-site-settings-page>
  <nav class="admin-breadcrumbs" aria-label="Admin location"><a href="<?= e(hub_url('/admin')) ?>">Admin</a><span>›</span><em>Site Settings</em></nav>
  <section class="page-intro site-settings-intro">
    <div><span class="status-pill"><i></i>Administrator only</span><h2>Site Settings</h2><p>Configure the Hub's shared identity, navigation and session security from one auditable place.</p></div>
  </section>

  <section class="site-settings-grid">
    <form class="panel site-settings-card" data-site-identity-form>
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('text-aa') ?></span><div><span class="eyebrow">WORKSPACE IDENTITY</span><h3>Names and shared wording</h3><p>These values update the browser title, header, Logs category and connection message across the site.</p></div></header>
      <div class="site-settings-fields">
        <label>Portal name<input name="portal_name" maxlength="50" value="<?= e($siteSettings['portal_name'] ?? 'ERC Hub') ?>" required><small>Used in browser tabs and accessible labels.</small></label>
        <label>Workspace label<input name="workspace_label" maxlength="50" value="<?= e($siteSettings['workspace_label'] ?? 'MANAGEMENT HUB') ?>" required><small>Displayed beside the logo and above page titles.</small></label>
        <label>Organisation label<input name="organisation_label" maxlength="50" value="<?= e($siteSettings['organisation_label'] ?? 'AG WORKPLACE') ?>" required><small>Used to group the shared operational logs.</small></label>
        <label>Connection message<input name="status_message" maxlength="80" value="<?= e($siteSettings['status_message'] ?? 'Hub connected') ?>" required><small>Shown below “Systems online”.</small></label>
      </div>
      <footer><span>Changes apply to every account.</span><button class="button primary" type="submit">Save Site Identity</button></footer>
    </form>

    <section class="panel site-settings-card site-navigation-card">
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('list-bullets') ?></span><div><span class="eyebrow">NAVIGATION</span><h3>Menus and submenus</h3><p>Drag a grip to reorder links or move them between menus, including empty menus. Hover for edit and delete controls; click to switch a link or section on or off. Dividers can end a section or stay inside it; click their mode to switch.</p></div></header>
      <div class="site-navigation-groups">
        <?php foreach ($groupLabels as $group => $label): ?>
          <?php $groupItems = $navigation[$group] ?? []; $groupToggleable = array_values(array_intersect($groupItems, $toggleableNavigationIds)); ?>
          <article data-site-navigation-group="<?= e($group) ?>"><header><strong><?= e($label) ?></strong><small data-site-navigation-count><?= e(count(array_diff($groupToggleable, $effectiveDisabledNavigation))) ?> / <?= e(count($groupToggleable)) ?> visible</small></header><div data-site-navigation-list>
          <?php foreach (($navigation[$group] ?? []) as $id): ?>
            <?php $rawItemLabel = $customLabels[$id] ?? $navigationLabels[$id] ?? ucwords(str_replace('-', ' ', (string) $id)); $toggleable = in_array($id, $toggleableNavigationIds, true); $deletable = in_array($id, $deletableNavigationIds, true); $isBreak = ($customKinds[$id] ?? '') === 'break'; $isHeading = in_array($id, ['tools-workplace', 'tools-people', 'logs-ag-workplace', 'admin-accounts-heading', 'admin-site-heading', 'admin-tests-heading', 'admin-training-heading', 'admin-leave-heading', 'admin-playground-heading'], true) || ($customKinds[$id] ?? '') === 'heading'; $itemLabel = $isBreak && $rawItemLabel === '' ? 'Divider' : $rawItemLabel; $enabled = !in_array($id, $disabledNavigation, true); $visible = !in_array($id, $effectiveDisabledNavigation, true); $inheritedOff = $enabled && !$visible; $itemColour = $navigationColours[$id] ?? ''; ?>
              <div class="site-navigation-item<?= $enabled ? '' : ' is-disabled' ?><?= $inheritedOff ? ' is-inherited-disabled' : '' ?><?= $isHeading ? ' is-heading' : '' ?><?= $isBreak ? ' is-break' : '' ?><?= $toggleable ? '' : ' is-fixed' ?><?= $itemColour ? ' has-custom-nav-colour' : '' ?>" data-site-navigation-item data-nav-id="<?= e($id) ?>" data-nav-label="<?= e($itemLabel) ?>" data-nav-raw-label="<?= e($rawItemLabel) ?>" data-nav-kind="<?= $isBreak ? 'break' : ($isHeading ? 'heading' : 'link') ?>" data-nav-custom="<?= isset($customLabels[$id]) ? 'true' : 'false' ?>" data-nav-toggleable="<?= $toggleable ? 'true' : 'false' ?>" data-nav-enabled="<?= $enabled ? 'true' : 'false' ?>" data-nav-effective-enabled="<?= $visible ? 'true' : 'false' ?>"<?= $itemColour ? ' style="--site-nav-accent:' . e($itemColour) . '"' : '' ?>>
                <button class="site-navigation-drag" type="button" data-site-navigation-drag aria-label="Drag to reorder <?= e($itemLabel) ?>" title="Drag to reorder">⠿</button>
                <?php if ($toggleable): ?>
                  <button class="site-navigation-toggle" type="button" data-site-navigation-toggle aria-label="Toggle <?= e($itemLabel) ?> <?= $isBreak ? 'break' : ($isHeading ? 'section' : 'menu link') ?>" aria-pressed="<?= $enabled ? 'true' : 'false' ?>"<?= $isBreak ? ' title="' . e($itemLabel) . '"' : '' ?>><?php if ($isBreak): ?><svg class="site-navigation-symbol" data-site-navigation-divider-icon viewBox="0 0 24 24" aria-hidden="true"<?= $rawItemLabel !== '' ? ' hidden' : '' ?>><path d="M4 12h16"/></svg><?php endif; ?><span data-site-navigation-label<?= $isBreak && $rawItemLabel === '' ? ' hidden' : '' ?>><?= e($isBreak ? $rawItemLabel : $itemLabel) ?></span><small data-site-navigation-state><?= $inheritedOff ? 'Hidden' : ($enabled ? 'On' : 'Off') ?></small></button>
                <?php else: ?>
                  <span class="site-navigation-fixed-label" data-site-navigation-label><?= e($itemLabel) ?></span>
                <?php endif; ?>
                <?php if ($isBreak): ?><button class="site-navigation-toggle" type="button" data-site-navigation-break-mode aria-label="End preceding section for <?= e($itemLabel) ?>" aria-pressed="<?= ($customEndsSection[$id] ?? true) ? 'true' : 'false' ?>" title="<?= ($customEndsSection[$id] ?? true) ? 'Ends section — click to keep the divider and following links inside the preceding section' : 'Inside section — click to end the preceding section at this divider' ?>"><svg class="site-navigation-symbol" viewBox="0 0 24 24" aria-hidden="true"><path data-divider-ends-symbol d="M5 3v12h14V3M8 21h8"/><path data-divider-inside-symbol d="M5 3v18h14V3M8 12h8"/></svg><span class="sr-only" data-site-divider-mode-label><?= ($customEndsSection[$id] ?? true) ? 'Ends section' : 'Inside section' ?></span></button><?php endif; ?>
                <span class="site-navigation-edit" data-site-navigation-edit>
                  <button class="site-navigation-pencil" type="button" data-site-navigation-pencil aria-label="Edit <?= e($itemLabel) ?>" aria-expanded="false" title="Edit <?= e($itemLabel) ?>">✎</button>
                  <span class="site-navigation-edit-options" data-site-navigation-edit-options hidden>
                    <button type="button" data-site-navigation-text aria-label="Edit <?= e($itemLabel) ?> text" title="Edit text">T</button>
                    <button type="button" data-site-navigation-colour-open aria-label="Change <?= e($itemLabel) ?> colour" title="Change colour">◉</button>
                    <span class="site-navigation-colour-tools" data-site-navigation-colour-tools hidden><input type="color" data-site-navigation-colour-input aria-label="<?= e($itemLabel) ?> colour" value="<?= e($itemColour ?: '#168B7A') ?>"><button type="button" data-site-navigation-colour-reset aria-label="Reset <?= e($itemLabel) ?> colour" title="Reset colour">↺</button></span>
                  </span>
                </span>
                <?php if ($deletable): ?><button class="site-navigation-delete" type="button" data-site-navigation-delete aria-label="Delete <?= e($itemLabel) ?> <?= $isBreak ? 'break' : ($isHeading ? 'section heading' : 'menu link') ?>" title="Delete <?= e($itemLabel) ?>">×</button><?php endif; ?>
                <form class="site-navigation-rename" data-site-navigation-rename hidden><input type="text" maxlength="60" required aria-label="New name for <?= e($itemLabel) ?>"><button type="submit" aria-label="Save name" title="Save name">✓</button><button type="button" data-site-navigation-rename-cancel aria-label="Cancel rename" title="Cancel">×</button></form>
              </div>
          <?php endforeach; ?>
          </div></article>
        <?php endforeach; ?>
      </div>
      <footer><button class="text-button danger" type="button" data-reset-site-navigation>Restore default layout</button><span></span><button class="button ghost" type="button" data-open-interactive-edit>Open Interactive Editing</button><button class="button ghost" type="button" data-add-site-heading>Add Section Heading <span>+</span></button><button class="button primary" type="button" data-add-site-menu>Add Menu Link <span>+</span></button></footer>
    </section>

    <form class="panel site-settings-card" data-site-session-form>
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('clock') ?></span><div><span class="eyebrow">SESSION SECURITY</span><h3>Inactivity sign-out</h3><p>Automatically sign people out when they stop using the Hub. Background live updates do not count as activity.</p></div></header>
      <div class="site-settings-fields">
        <label>Sign out after (minutes)<input type="number" name="session_idle_minutes" min="1" max="720" step="1" value="<?= e($sessionSettings['session_idle_minutes'] ?? '10') ?>" required><small>Default: 10 minutes. Choose between 1 and 720 minutes; this applies to every account.</small></label>
      </div>
      <footer><span>Active sessions use the new limit on their next check.</span><button class="button primary" type="submit">Save Session Settings</button></footer>
    </form>

    <form class="panel site-settings-card site-rota-settings-card" data-site-rota-form>
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('calendar-dots') ?></span><div><span class="eyebrow">ROTA</span><h3>Display &amp; text limits</h3><p>Sizes in pixels. Badge sizes are separate for Standard and Fit Month.</p></div></header>
      <div class="site-rota-feature-settings">
        <label class="switch-card"><input type="checkbox" name="rota_temporary_staff_enabled" <?= !empty($rotaTemporaryEnabled) ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Temporary staff</strong><small>Hide or restore temporary cover without deleting its history.</small></span></label>
        <label class="switch-card"><input type="checkbox" name="rota_custom_text_scaling_enabled" <?= !empty($rotaTextScalingEnabled) ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Custom text scaling</strong><small>Fit Month: on = proportional sizes; off = fitted minimum.</small></span></label>
        <label class="site-rota-minimum-setting"><strong>Minimum fitted text</strong><span><input name="rota_custom_text_min_px" type="number" min="<?= ERCHub\RotaTextSizes::FITTED_MINIMUM_LOWEST ?>" max="<?= ERCHub\RotaTextSizes::HIGHEST ?>" step="1" value="<?= e($rotaTextMinimumPx ?? ERCHub\RotaTextSizes::FITTED_MINIMUM_DEFAULT) ?>" required><em>px</em></span><small>Used when scaling is off.</small></label>
      </div>
      <div class="site-rota-settings-grid">
        <details class="site-rota-size-group" data-rota-size-group="text" open>
          <summary>Text limits <span><small><?= ERCHub\RotaTextSizes::LOWEST ?>–<?= ERCHub\RotaTextSizes::HIGHEST ?> px</small><span class="disclosure-chevron" aria-hidden="true"><span class="ui-chevron"></span></span></span></summary>
          <div id="rota-text-size-fields">
          <div class="site-rota-size-head"><span>Text</span><span>Min</span><span>Max</span></div>
          <?php foreach (ERCHub\RotaTextSizes::CONTROLS as $kind => $control): ?>
          <div class="site-rota-size-row" data-rota-text-limit-pair>
            <strong><?= e($control['label']) ?></strong>
            <?php foreach (['min', 'max'] as $bound): ?>
              <label><span class="sr-only"><?= e($control['label']) ?> <?= $bound === 'min' ? 'minimum' : 'maximum' ?> in pixels</span><input type="number" name="rota_text_<?= e($kind) ?>_<?= e($bound) ?>" data-limit-bound="<?= e($bound) ?>" min="<?= ERCHub\RotaTextSizes::LOWEST ?>" max="<?= ERCHub\RotaTextSizes::HIGHEST ?>" step="1" value="<?= e($rotaTextSizeLimits[$kind][$bound]) ?>" required></label>
            <?php endforeach; ?>
          </div>
          <?php endforeach; ?>
          </div>
        </details>
        <?php foreach ($rotaBadgeGroups as $groupLabel => $groupKinds): ?>
        <details class="site-rota-size-group" data-rota-size-group="badges" open>
          <summary><?= e($groupLabel) ?> <span><small>px</small><span class="disclosure-chevron" aria-hidden="true"><span class="ui-chevron"></span></span></span></summary>
          <div id="rota-<?= e($groupKinds[0]) ?>-size-fields">
          <div class="site-rota-size-head"><span>Badge</span><span>Standard</span><span>Fit Month</span></div>
          <?php foreach ($rotaBadgeControls as [$kind, $label, $description, $standardDefault, $fitDefault]): ?>
            <?php if (!in_array($kind, $groupKinds, true)) continue; ?>
            <?php $standardKey = 'rota_badge_' . $kind . '_standard'; $fitKey = 'rota_badge_' . $kind . '_fit'; ?>
            <div class="site-rota-size-row">
              <strong title="<?= e($description) ?>"><?= e($label) ?></strong>
              <label><span class="sr-only"><?= e($label) ?>, standard rota size in pixels</span><input type="number" name="<?= e($standardKey) ?>" min="10" max="28" step="1" value="<?= e($rotaBadgeSettings[$standardKey] ?? $standardDefault) ?>" required></label>
              <label><span class="sr-only"><?= e($label) ?>, Fit Month size in pixels</span><input type="number" name="<?= e($fitKey) ?>" min="8" max="20" step="1" value="<?= e($rotaBadgeSettings[$fitKey] ?? $fitDefault) ?>" required></label>
            </div>
          <?php endforeach; ?>
          </div>
        </details>
        <?php endforeach; ?>
      </div>
      <footer><span>Limits apply to new size changes; existing entries keep their sizes.</span><button class="button primary" type="submit">Save Rota Settings</button></footer>
    </form>

    <?php $allowStrippedCalendar = ($eventCalendarSettings['event_calendar_allow_stripped_access'] ?? '0') === '1'; ?>
    <form class="panel site-settings-card site-settings-paired-card" data-site-event-calendar-form>
      <header><span class="site-settings-icon" aria-hidden="true"><?= ERCHub\HubIcon::svg('calendar-star') ?></span><div><span class="eyebrow">EVENT CALENDAR</span><h3>Rota Integration</h3><p>Control access to linked events and who can change Rota links.</p></div></header>
      <div class="site-settings-fields site-settings-paired-fields">
        <label class="switch-card site-settings-switch"><input type="checkbox" name="event_calendar_allow_stripped_access" <?= $allowStrippedCalendar ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Allow Stripped Calendar Access</strong><small>People with Rota access and Event Calendar set to Off can open a calendar of linked event titles from their Rota badges.</small></span></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="event_calendar_show_rota_badges_without_access" <?= !$allowStrippedCalendar && ($eventCalendarSettings['event_calendar_show_rota_badges_without_access'] ?? '1') === '1' ? 'checked' : '' ?> <?= $allowStrippedCalendar ? 'disabled' : '' ?>><span class="switch-control"></span><span><strong>Show Rota Badges Without Calendar Access</strong><small>Show linked event titles and times on the Rota while Stripped Calendar Access is off.</small></span></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="event_calendar_allow_manager_rota_links" <?= ($eventCalendarSettings['event_calendar_allow_manager_rota_links'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Allow Event Calendar Writers to Link to the Rota</strong><small>Write access covers your own events. Manage access covers all events. Administrators can always link and unlink events.</small></span></label>
      </div>
      <footer><button class="button primary" type="submit">Save Event Calendar Settings</button></footer>
    </form>

    <form class="panel site-settings-card" data-site-hours-tracker-form>
      <header>
        <span class="site-settings-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('hours-tracker') ?></span>
        <div><span class="eyebrow">HOURS TRACKER</span><h3>Peer Balances</h3></div>
      </header>
      <div class="site-settings-fields site-settings-paired-fields">
        <label class="switch-card site-settings-switch" style="grid-column:1/-1">
          <input type="checkbox" name="hours_tracker_offset_peer_balances" <?= ($hoursTrackerSettings['hours_tracker_offset_peer_balances'] ?? '1') === '1' ? 'checked' : '' ?>>
          <span class="switch-control"></span>
          <span><strong>Offset Peer Hours</strong><small>If one colleague owes 15h and the other owes 12h back, the balance is 3h. Both entries stay in the history.</small></span>
        </label>
      </div>
      <footer><button class="button primary" type="submit">Save Hours Tracker Settings</button></footer>
    </form>

    <form class="panel site-settings-card site-notice-settings-card site-attachment-settings-card" data-site-notice-form>
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('megaphone') ?></span><div><span class="eyebrow">NOTICE BOARD</span><h3>Display and posting defaults</h3><p>Control how notices are presented and which choices a new notice starts with.</p></div></header>
      <div class="site-settings-fields site-notice-settings-fields">
        <label>Displayed title length<input type="number" name="notice_title_display_length" min="10" max="120" step="1" value="<?= e($noticeBoardSettings['notice_title_display_length'] ?? '30') ?>" required><small>Longer titles show an ellipsis; their full wording is retained for editing and search.</small></label>
        <label>Notice content size<input type="number" name="notice_body_font_size" min="13" max="20" step="1" value="<?= e($noticeBoardSettings['notice_body_font_size'] ?? '15') ?>" required><small>Sets the default readable size for notice text and the editor.</small></label>
        <label>Default time window<select name="notice_default_display_period" required><option value="24" <?= $noticeDisplayPeriod === '24' ? 'selected' : '' ?>>24 hours</option><option value="48" <?= $noticeDisplayPeriod === '48' ? 'selected' : '' ?>>48 hours</option><option value="72" <?= $noticeDisplayPeriod === '72' ? 'selected' : '' ?>>72 hours</option><option value="week" <?= $noticeDisplayPeriod === 'week' ? 'selected' : '' ?>>Last week</option><option value="all" <?= $noticeDisplayPeriod === 'all' ? 'selected' : '' ?>>Month</option></select><small>Used until an individual chooses and saves their own time filter.</small></label>
        <label>New-notice audience<select name="notice_default_audience" required><option value="all" <?= $noticeDefaultAudience === 'all' ? 'selected' : '' ?>>Everyone selected</option><option value="none" <?= $noticeDefaultAudience === 'none' ? 'selected' : '' ?>>Nobody selected</option></select><small>Authors can still change the required-reader list before publishing.</small></label>
        <label>Card spacing<select name="notice_card_density" required><option value="tight" <?= $noticeCardDensity === 'tight' ? 'selected' : '' ?>>Tight</option><option value="compact" <?= $noticeCardDensity === 'compact' ? 'selected' : '' ?>>Compact</option><option value="comfortable" <?= $noticeCardDensity === 'comfortable' ? 'selected' : '' ?>>Comfortable</option></select><small>Changes vertical spacing without reducing the notice text size.</small></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="notice_posts_bold" <?= (string) ($noticeBoardSettings['notice_posts_bold'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Posts always bold</strong><small>Use bold as the default style in published notices and in the editor.</small></span></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="notice_link_previews" <?= (string) ($noticeBoardSettings['notice_link_previews'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Hover link previews</strong><small>Show the page preview card when someone rests over a link.</small></span></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="notice_priority_ordering" <?= (string) ($noticeBoardSettings['notice_priority_ordering'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Priority affects post order</strong><small>Keep pinned notices first, then show Urgent, Important and Standard notices; each priority remains newest first. Turn this off for simple date order.</small></span></label>
        <div class="site-notice-attachment-heading"><strong>Notice attachments</strong><small>Set the limits for photos, audio, videos and files added to new notices.</small></div>
        <label>Maximum attachment size (MB)<input type="number" name="notice_attachment_max_mb" min="0.5" max="30" step="0.5" value="<?= e($noticeBoardSettings['notice_attachment_max_mb'] ?? '5') ?>" required><small>Per file, up to 30 MB. A notice can still hold five files and 30 MB in total.</small></label>
        <label>Attachment expiry (hours)<input type="number" name="notice_attachment_expiry_hours" min="1" max="720" step="1" value="<?= e($noticeBoardSettings['notice_attachment_expiry_hours'] ?? '720') ?>" required><small>New files are permanently removed after this time. Default: 720 hours (30 days).</small></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="notice_attachments_disabled" <?= (string) ($noticeBoardSettings['notice_attachments_enabled'] ?? '1') !== '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Disable attachments</strong><small>Existing files remain available until they expire; nobody can add new ones.</small></span></label>
        <?php $attachmentStorage = $attachmentStores['notice-board']; include __DIR__ . '/_attachment-storage.php'; ?>
      </div>
      <footer><button class="button danger" type="button" data-delete-attachments="notice-board" <?= $attachmentStorageCount === 0 ? 'disabled' : '' ?>>Delete All Attachments</button><span>Changes apply to everyone. Size and expiry changes affect only new uploads.</span><button class="button primary" type="submit">Save Notice Board Settings</button></footer>
    </form>

    <form class="panel site-settings-card site-message-settings-card site-attachment-settings-card" data-site-message-form>
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('chats-circle') ?></span><div><span class="eyebrow">PRIVATE MESSAGES</span><h3>Messages, Links and Attachments</h3><p>Set shared message permissions, link previews and attachment limits.</p></div></header>
      <div class="site-settings-fields site-message-settings-fields">
        <fieldset class="site-message-action-settings">
          <legend>Messages</legend>
          <p>Shared controls for messages and new groups. Individual account permissions still apply.</p>
          <label class="switch-card site-settings-switch"><input type="checkbox" name="message_allow_delete" <?= (string) ($privateMessageSettings['message_allow_delete'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Allow Delete</strong><small>Allow people to delete their own sent messages, individually or in a selection. This does not affect private Clear chat or Delete chat.</small></span></label>
          <label class="switch-card site-settings-switch"><input type="checkbox" name="message_allow_edit" <?= (string) ($privateMessageSettings['message_allow_edit'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Allow Edit</strong><small>Allow people to edit their own sent messages.</small></span></label>
          <label class="switch-card site-settings-switch site-message-group-policy"><input type="checkbox" name="message_groups_on_approval" <?= (string) ($privateMessageSettings['message_groups_on_approval'] ?? '0') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Groups on Approval</strong><small>On: staff can request groups for an Administrator to approve. Off: only Administrators can create groups. Existing groups are unaffected.</small></span></label>
        </fieldset>
        <div class="site-notice-attachment-heading"><strong>Links and Attachments</strong><small>Control previews, upload limits and automatic attachment expiry.</small></div>
        <label>Maximum attachment size (MB)<input type="number" name="message_image_max_mb" min="0.5" max="30" step="0.5" value="<?= e($privateMessageSettings['message_image_max_mb'] ?? '5') ?>" required><small>Choose up to 30 MB per attachment. The current default is 5 MB.</small></label>
        <label>Attachment expiry (hours)<input type="number" name="message_image_expiry_hours" min="1" max="720" step="1" value="<?= e($privateMessageSettings['message_image_expiry_hours'] ?? '48') ?>" required><small>New attachments are permanently removed after this time; 48 hours is two days.</small></label>
        <label class="switch-card site-settings-switch site-message-disable"><input type="checkbox" name="message_image_uploads_disabled" <?= (string) ($privateMessageSettings['message_image_uploads_enabled'] ?? '1') !== '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Disable attachments</strong><small>Existing unexpired attachments remain visible, but nobody can attach a new one.</small></span></label>
        <label class="switch-card site-settings-switch"><input type="checkbox" name="message_link_previews" <?= (string) ($privateMessageSettings['message_link_previews'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Clickable links and previews</strong><small>Show a page card beneath the first web link in each message. Turn off to display URLs as plain text.</small></span></label>
        <?php $attachmentStorage = $attachmentStores['private-messages']; include __DIR__ . '/_attachment-storage.php'; ?>
      </div>
      <footer><button class="button danger" type="button" data-delete-attachments="private-messages" <?= $attachmentStorageCount === 0 ? 'disabled' : '' ?>>Delete All Attachments</button><span>Size and expiry changes apply to newly uploaded attachments.</span><button class="button primary" type="submit">Save Private Message Settings</button></footer>
    </form>

    <form class="panel site-settings-card site-settings-paired-card" data-site-brew-form>
      <header><span class="site-settings-icon"><?= ERCHub\HubIcon::svg('coins') ?></span><div><span class="eyebrow">BREW FUND</span><h3>Guide and count history</h3><p>Choose which guidance appears beside the fund and how many monthly tin counts show initially.</p></div></header>
      <div class="site-settings-fields site-settings-paired-fields">
        <label class="switch-card site-settings-switch"><input type="checkbox" name="brew_quick_entry_model_enabled" <?= (string) ($brewFundSettings['brew_quick_entry_model_enabled'] ?? '1') === '1' ? 'checked' : '' ?>><span class="switch-control"></span><span><strong>Show Quick Entry Model</strong><small>Display the explanation of cash, receipts, purchases and mixed entries beside the Brew Fund.</small></span></label>
        <label>Counts shown before View More<input type="number" name="brew_visible_check_count" min="1" max="50" step="1" value="<?= e($brewFundSettings['brew_visible_check_count'] ?? '5') ?>" required><small>Default: 5. Choose between 1 and 50 tin counts for the selected month.</small></label>
      </div>
      <footer><span>Changes apply to the Brew Fund for everyone.</span><button class="button primary" type="submit">Save Brew Fund Settings</button></footer>
    </form>
  </section>
</div>

<dialog class="overlay-dialog small-dialog site-settings-menu-dialog" data-site-settings-menu-dialog aria-labelledby="site-settings-menu-title">
  <form data-site-settings-menu-form>
    <header class="dialog-head"><div><span class="dialog-kicker">SITE NAVIGATION</span><h2 id="site-settings-menu-title" data-site-menu-title>Add a menu link</h2><p data-site-menu-description>Add it to the top level or directly inside an existing submenu.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body site-settings-menu-fields">
      <label class="stacked-field"><span data-site-menu-name-label>Menu name</span><input name="label" maxlength="60" required placeholder="For example: Policies"></label>
      <label class="site-menu-break-option" data-site-menu-break hidden><input name="break" type="checkbox"><span><strong>Make this a divider</strong><small>Leave the name blank for a plain divider line.</small></span></label>
      <label class="site-menu-break-option" data-site-menu-ends-section hidden><input name="ends_section" type="checkbox" checked><span><strong>End the preceding collapsible section</strong><small>Turn off to keep the divider and following links inside that section.</small></span></label>
      <label class="stacked-field" data-site-menu-destination>Hub destination<input name="url" maxlength="255" required placeholder="/resources/policies"><small>Use an internal address beginning with /.</small></label>
      <div class="form-grid two-columns no-margin"><label>Location<select name="list"><?php foreach ($groupLabels as $value => $label): ?><option value="<?= e($value) ?>"><?= e($label) ?><?= in_array($value, ['main', 'admin'], true) ? '' : ' submenu' ?></option><?php endforeach; ?></select></label><div data-site-menu-icon></div></div>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-site-menu-submit>Add Menu Link</button></footer>
  </form>
</dialog>
