<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$creatorState = is_array($accountCreatorData ?? null) ? $accountCreatorData : [
    'accounts' => [],
    'history' => [],
    'stats' => ['total' => 0, 'active' => 0, 'inactive' => 0, 'administrators' => 0],
    'positions' => ['Administrator', 'Supervisor', 'Manager', 'ERC', 'Observer'],
    'observer_modules' => ERCHub\ObserverAccess::MODULES,
    'observer_message_actions' => ERCHub\ObserverAccess::MESSAGE_ACTIONS,
    'password_iterations' => 150000,
    'current_user_id' => (int) ($user['id'] ?? 0),
];
$creatorJson = json_encode(
    $creatorState,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP
);
?>
<div class="page-content account-creator-page" data-account-creator-root>
  <template data-account-creator-state><?= e($creatorJson) ?></template>
  <nav class="admin-breadcrumbs" aria-label="Admin location"><a href="<?= e(hub_url('/admin')) ?>">Admin</a><span>›</span><strong>Accounts</strong><span>›</span><em>Account Creator</em></nav>

  <section class="page-intro account-creator-intro">
    <div><span class="status-pill"><i></i>Administrator only</span><h2 data-site-edit-key="account_creator.heading">Account Creator</h2><p data-site-edit-key="account_creator.introduction">Create and maintain the shared sign-ins used by ERC Tools and ERC Hub.</p></div>
    <span class="account-creator-format"><small>SECURITY FORMAT</small><strong>PBKDF2 · SHA-256</strong></span>
  </section>

  <section class="account-creator-stats compact-stats" aria-label="Account totals">
    <?php $statCards = [];
    foreach (['total' => ['Total accounts', 'users-three', 'all'], 'active' => ['Active accounts', 'user-check', 'active'], 'inactive' => ['Disabled accounts', 'user-minus', 'inactive'], 'administrators' => ['Active Administrators', 'shield-star', 'admin']] as $statKey => [$statLabel, $statIcon, $statTone]) {
        $statCards[] = ['key' => $statKey, 'label' => $statLabel, 'value' => $creatorState['stats'][$statKey], 'icon_name' => $statIcon,
            'icon_class' => 'account-stat-icon ' . $statTone, 'value_attrs' => ['data-account-stat' => $statKey]];
    }
    include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <div class="account-creator-workspace">
    <section class="panel account-creator-form-panel">
      <header class="account-creator-panel-head">
        <div><span class="eyebrow" data-account-form-kicker>NEW SHARED LOGIN</span><h3 data-account-form-title>Create an account</h3><p data-account-form-copy>Set the identity, access position and initial password. The account is available in ERC Tools and the Hub immediately.</p></div>
        <span class="account-mode-chip" data-account-mode>CREATE</span>
      </header>

      <form class="account-creator-form" data-account-form novalidate>
        <input type="hidden" name="user_id" value="">
        <div class="account-form-grid">
          <label class="stacked-field">Username
            <input name="username" type="text" maxlength="128" minlength="2" autocomplete="off" spellcheck="false" required aria-describedby="account-username-help">
            <small id="account-username-help">The permanent sign-in name. Letters, numbers, dots, underscores, hyphens and @ are accepted.</small>
          </label>
          <label class="stacked-field">Display name
            <input name="display_name" type="text" maxlength="255" autocomplete="off" placeholder="Defaults to the username">
            <small>Shown in the rota, messages and team directory.</small>
          </label>
          <label class="stacked-field">Position
            <select name="position" required>
              <?php foreach ($creatorState['positions'] as $position): ?><option value="<?= e($position) ?>" <?= $position === 'ERC' ? 'selected' : '' ?>><?= e($position) ?></option><?php endforeach; ?>
            </select>
            <small>Observer is below ERC and starts with no Hub modules.</small>
          </label>
          <label class="account-active-card">
            <input name="active" type="checkbox" checked>
            <span class="switch-control" aria-hidden="true"></span>
            <span><strong>Account active</strong><small>Allow this person to sign in as soon as the account is saved.</small></span>
          </label>
        </div>

        <fieldset class="account-observer-access" data-observer-access hidden>
          <legend>Observer module access</legend>
          <p>Set each module to Off, View or Write. Write enables the actions described on its card, not unrelated administration powers. Changes apply on their next request.</p>
          <div class="account-observer-module-grid">
            <?php foreach (($creatorState['observer_modules'] ?? ERCHub\ObserverAccess::MODULES) as $key => $module): ?>
              <?php $writeScope = ERCHub\ObserverAccess::WRITE_SCOPES[$key] ?? null; ?>
              <label class="account-observer-module account-observer-level" data-observer-level="off">
                <span><small><?= e($module['group']) ?></small><strong><?= e($module['label']) ?></strong></span>
                <select data-observer-module="<?= e($key) ?>" aria-label="<?= e($module['label']) ?> access" aria-describedby="observer-scope-<?= e($key) ?>">
                  <option value="off">Off</option><option value="view">View</option><?php if ($writeScope !== null): ?><option value="write">Write</option><?php endif; ?>
                </select>
                <small class="account-observer-scope" id="observer-scope-<?= e($key) ?>"><?= e($writeScope ?? 'Viewing only: this module has no editing actions.') ?></small>
              </label>
            <?php endforeach; ?>
          </div>
          <fieldset class="account-observer-message-actions" data-observer-message-actions hidden>
            <legend>Private Messaging actions</legend>
            <p>With Write enabled, choose which actions this Observer can take in their own conversations. View access does not allow sending, editing or deleting messages.</p>
            <div class="account-observer-message-grid">
              <?php foreach (($creatorState['observer_message_actions'] ?? ERCHub\ObserverAccess::MESSAGE_ACTIONS) as $key => $label): ?>
                <label class="account-observer-module account-observer-message-action"><input type="checkbox" name="observer_message_actions[]" value="<?= e($key) ?>"><span><strong><?= e($label) ?></strong></span><em class="account-observer-access-state" aria-hidden="true"></em></label>
              <?php endforeach; ?>
            </div>
            <small>Starting a conversation also enables Send and reply. Edit and Delete apply only to their own messages or their own view of a chat.</small>
          </fieldset>
        </fieldset>

        <section class="account-password-section">
          <header><div><span class="eyebrow">CREDENTIAL</span><h4 data-password-title>Initial password</h4></div><span class="password-strength-label" data-password-strength-label>Not entered</span></header>
          <div class="account-password-grid">
            <label class="stacked-field">Password
              <span class="password-input-shell"><input name="password" type="password" minlength="10" maxlength="1024" autocomplete="new-password" required><button type="button" data-password-reveal aria-label="Show password">Show</button></span>
            </label>
            <label class="stacked-field">Confirm password
              <span class="password-input-shell"><input name="password_confirmation" type="password" minlength="10" maxlength="1024" autocomplete="new-password" required><button type="button" data-confirmation-reveal aria-label="Show confirmation">Show</button></span>
            </label>
          </div>
          <div class="password-strength-track" aria-hidden="true"><span data-password-strength></span></div>
          <div class="account-password-tools"><span data-password-help>Use at least 10 characters. A generated 18-character password is safest.</span><button type="button" data-password-generate>Generate secure password</button><button type="button" data-password-copy disabled>Copy</button></div>
        </section>

        <aside class="account-creator-note"><span>i</span><p>Observer access is Hub-only. Observer accounts cannot sign into the older ERC Tools client. Viewing, writing and messaging action permissions are enforced on the server.</p></aside>

        <footer class="account-form-actions"><button class="button ghost" type="button" data-account-reset>Clear form</button><button class="button primary" type="submit" data-account-submit>Create account <span>→</span></button></footer>
      </form>
    </section>

    <aside class="account-creator-side">
      <section class="panel account-security-panel">
        <header><span class="account-security-mark">⌁</span><div><span class="eyebrow">CREDENTIAL SAFETY</span><h3>Compatible by design</h3></div></header>
        <ul><li><span>✓</span><p><strong>Same password record</strong><small><?= e(number_format((int) $creatorState['password_iterations'])) ?> PBKDF2-SHA256 iterations and a fresh random salt.</small></p></li><li><span>✓</span><p><strong>No plaintext storage</strong><small>The password is never returned by the server or written to the audit history.</small></p></li><li><span>✓</span><p><strong>Safe update mode</strong><small>Leaving password blank while editing preserves the current credential.</small></p></li><li><span>✓</span><p><strong>Current account protected</strong><small>The login running this session cannot be demoted or disabled here.</small></p></li></ul>
      </section>

      <section class="panel account-history-panel">
        <header><div><span class="eyebrow">AUDIT TRAIL</span><h3>Recent account activity</h3></div><span>Last 30</span></header>
        <div class="account-history-list" data-account-history>
          <?php if ($creatorState['history'] === []): ?>
            <div class="account-history-empty"><span>◎</span><strong>No Hub account changes yet</strong><small>New activity will appear here.</small></div>
          <?php else: ?>
            <?php foreach (array_slice($creatorState['history'], 0, 10) as $entry): ?>
              <article><i class="<?= $entry['action'] === 'created' ? 'created' : 'updated' ?>"></i><div><strong><?= e($entry['display_name']) ?></strong><small>@<?= e($entry['target_username']) ?> · <?= e(ucfirst($entry['action'])) ?> by <?= e($entry['actor_username']) ?></small><time datetime="<?= e($entry['created_at']) ?>" data-relative-time><?= e($entry['created_at']) ?></time><?php if ($entry['password_changed']): ?><em>Password changed</em><?php endif; ?></div></article>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </section>
    </aside>
  </div>

  <section class="panel account-directory-panel">
    <header class="account-directory-head"><div><span class="eyebrow">SHARED ACCOUNT DIRECTORY</span><h3>ERC Tools accounts</h3><p>Select another account to update its display name, position, Observer modules, status or password.</p></div><button class="button primary" type="button" data-new-account>New account <span>+</span></button></header>
    <div class="account-directory-toolbar"><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search name or username" data-account-search></label><label class="account-filter">Position<select data-account-position-filter><option value="all">All positions</option><?php foreach ($creatorState['positions'] as $position): ?><option value="<?= e($position) ?>"><?= e($position) ?></option><?php endforeach; ?></select></label><label class="account-filter">Status<select data-account-status-filter><option value="all">Any status</option><option value="active">Active</option><option value="inactive">Disabled</option></select></label></div>
    <div class="responsive-table-wrap">
      <table class="data-table account-directory-table"><thead><tr><th>Account</th><th>Position</th><th>Observer access</th><th>Status</th><th>Last sign-in</th><th>Created</th><th></th></tr></thead><tbody data-account-rows>
        <?php foreach ($creatorState['accounts'] as $index => $account): ?>
          <tr data-account-row data-search="<?= e(mb_strtolower($account['display_name'] . ' ' . $account['username'])) ?>" data-position="<?= e($account['position']) ?>" data-status="<?= $account['active'] ? 'active' : 'inactive' ?>">
            <td><span class="account-table-person"><span class="person-avatar" style="<?= e(hub_avatar_style($account)) ?>"><?= e(hub_initials($account)) ?></span><span><strong><?= e($account['display_name'] ?: $account['username']) ?></strong><small>@<?= e($account['username']) ?></small></span></span></td>
            <td><span class="role-badge role-<?= e(mb_strtolower($account['position'])) ?>"><?= e($account['position']) ?></span></td>
            <td><?php if ($account['position'] === 'Observer'): ?><span class="account-observer-count <?= empty($account['observer_modules']) ? 'none' : '' ?>"><?= count($account['observer_modules']) ?> module<?= count($account['observer_modules']) === 1 ? '' : 's' ?><?php if (!empty($account['observer_write_modules'])): ?> · <?= count($account['observer_write_modules']) ?> write<?php endif; ?></span><?php else: ?><span class="account-never">—</span><?php endif; ?></td>
            <td><span class="account-status-pill <?= $account['active'] ? 'active' : 'inactive' ?>"><?= $account['active'] ? 'Active' : 'Disabled' ?></span></td>
            <td><?= $account['last_login_at'] ? '<time datetime="' . e($account['last_login_at']) . '" data-relative-time>' . e($account['last_login_at']) . '</time>' : '<span class="account-never">Never</span>' ?></td>
            <td><time datetime="<?= e($account['created_at']) ?>" data-relative-time><?= e($account['created_at']) ?></time></td>
            <td><?php if ((int) $account['id'] === (int) $creatorState['current_user_id']): ?><span class="current-account-chip">Current session</span><?php else: ?><button class="tiny-button" type="button" data-edit-account="<?= e($account['id']) ?>">Edit</button><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody></table>
    </div>
    <div class="empty-state compact account-directory-empty" data-account-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong>No matching accounts</strong><p>Try another name, position or status.</p></div>
  </section>
</div>
