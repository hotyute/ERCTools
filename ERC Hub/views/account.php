<?php
$managementAreas = [];
if (!empty($user['can_manage_tests'])) $managementAreas[] = 'Test Centre';
if (!empty($user['can_review_leave'])) $managementAreas[] = 'leave review';
if (!empty($user['can_manage_leave_balances'])) $managementAreas[] = 'leave balances';
if (!empty($user['can_manage_initials'])) $managementAreas[] = 'account initials';
if (!empty($user['can_manage_permissions'])) $managementAreas[] = 'powers';
if (!empty($user['can_site_admin'])) $managementAreas[] = 'Site Admin';
if (!empty($user['can_manage_threat_levels'])) $managementAreas[] = 'historic threat-level checks';
if (($user['position'] ?? '') === 'Administrator') $managementAreas[] = 'Account Creator';
?>
<div class="page-content narrow-content">
  <section class="page-intro"><div><span class="status-pill"><i></i>Signed in</span><h2 data-site-edit-key="account.heading">My account</h2><p data-site-edit-key="account.introduction">Your hub identity comes directly from ERC Tools.</p></div></section>
  <section class="panel account-card">
    <div class="account-identity"><span class="avatar large-avatar" style="<?= e(hub_avatar_style($user)) ?>"><?= e(hub_initials($user)) ?></span><div><h3><?= e($user['display_name'] ?: $user['username']) ?></h3><p>@<?= e($user['username']) ?></p><span class="role-badge role-<?= e(mb_strtolower($user['position'])) ?>"><?= e($user['position']) ?></span></div></div>
    <dl class="account-details"><div><dt>Portal role</dt><dd><?= e($user['position']) ?></dd></div><div><dt>Rota access</dt><dd><?= $user['can_edit_rota'] ? 'View and edit' : 'View only' ?></dd></div><div><dt>Management access</dt><dd><?= $managementAreas === [] ? 'Personal tools only' : e(implode(', ', $managementAreas)) ?></dd></div><div><dt>Account source</dt><dd>ERC Tools database</dd></div></dl>
    <div class="account-note"><span>i</span><p>Account names, roles and passwords use the shared ERC Tools database. Changes made in the desktop tools<?= ($user['position'] ?? '') === 'Administrator' ? ' or the Hub Account Creator' : '' ?> apply everywhere automatically.</p></div>
  </section>
  <section class="panel account-appearance-card" id="my-profile" aria-labelledby="account-profile-title">
    <h3 id="account-profile-title">My Profile</h3>
    <p>Choose how Appraisals look for you.</p>
    <form data-account-preferences-form method="post" action="<?= e(hub_url('/account/preferences')) ?>">
      <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
      <div class="account-appearance-controls">
        <label for="account-appraisal-font">Appraisals Font</label>
        <select id="account-appraisal-font" name="appraisal_font" aria-describedby="account-appraisal-font-help">
          <?php foreach (($appraisalFontChoices ?? []) as $value => $label): ?>
          <option value="<?= e($value) ?>"<?= ($accountPreferences['appraisal_font'] ?? 'tahoma') === $value ? ' selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
        <button class="button primary" type="submit">Save Preference</button>
      </div>
      <div class="account-appraisal-font-preview" data-appraisal-font-preview data-appraisal-font="<?= e($accountPreferences['appraisal_font'] ?? 'tahoma') ?>">
        <strong>Performance Appraisal</strong><span>Your appraisal text will use this style.</span>
      </div>
      <small id="account-appraisal-font-help">This is your personal choice. Tahoma remains the company default.</small>
    </form>
  </section>
  <section class="panel account-password-card" id="change-password" aria-labelledby="account-password-title">
    <h3 id="account-password-title">Change password</h3>
    <p>This changes your ERC Hub and ERC Tools password. Your current Hub session stays signed in; other Hub sessions will need to sign in again.</p>
    <form class="account-password-form" data-account-password-form method="post" action="<?= e(hub_url('/account/password')) ?>">
      <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
      <input type="hidden" name="username" value="<?= e($user['username']) ?>" autocomplete="username">
      <div class="form-grid three-columns no-margin">
        <label>Current password<input type="password" name="current_password" autocomplete="current-password" maxlength="<?= e(ERCHub\PasswordCredentials::MAX_LENGTH) ?>" required></label>
        <label>New password<input type="password" name="new_password" autocomplete="new-password" minlength="<?= e(ERCHub\PasswordCredentials::MIN_LENGTH) ?>" maxlength="<?= e(ERCHub\PasswordCredentials::MAX_LENGTH) ?>" required></label>
        <label>Confirm new password<input type="password" name="password_confirmation" autocomplete="new-password" minlength="<?= e(ERCHub\PasswordCredentials::MIN_LENGTH) ?>" maxlength="<?= e(ERCHub\PasswordCredentials::MAX_LENGTH) ?>" required></label>
      </div>
      <div class="account-password-actions"><small>Use <?= e(ERCHub\PasswordCredentials::MIN_LENGTH) ?>–<?= e(number_format(ERCHub\PasswordCredentials::MAX_LENGTH)) ?> characters. Your current password is required.</small><button class="button primary" type="submit">Change password</button></div>
    </form>
  </section>
  <?php $siteColourDefaults = false; require __DIR__ . '/_colour-profiles.php'; ?>
</div>
