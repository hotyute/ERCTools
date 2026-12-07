<main class="login-shell">
  <section class="login-brand-panel" aria-label="About ERC Hub">
    <a class="brand login-brand" href="<?= e(hub_url('/login')) ?>">
      <img class="brand-logo" src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" width="288" height="220" alt="AG Lockdown">
      <span><strong>ERC</strong><small><?= e($siteSettings['workspace_label'] ?? 'MANAGEMENT HUB') ?></small></span>
    </a>
    <div class="login-message">
      <h1>AG Lockdown</h1>
      <h2><?= e($siteSettings['portal_name'] ?? 'ERC Hub') ?></h2>
      <p>Rota • Leave Management • Templates • Testing Centre • And More</p>
    </div>
    <div class="login-preview-card" aria-hidden="true">
      <div class="mini-card-top"><span>Today’s rota [Example DIV]</span><b>[Date]</b></div>
      <div class="mini-shift"><span class="person-avatar teal">CT</span><span><strong>Control</strong><small>Day shift · Confirmed</small></span><b class="shift day">D</b></div>
      <div class="mini-shift"><span class="person-avatar violet">ER</span><span><strong>ERC</strong><small>Night cover</small></span><b class="shift night">N</b></div>
      <div class="mini-status"><span><i></i>Rota published</span><small>Updated moments ago</small></div>
    </div>
    <small class="login-copyright">AG Lockdown Ltd ©<?= date('Y') ?></small>
  </section>

  <section class="login-form-panel">
    <div class="login-form-wrap">
      <div class="mobile-login-brand"><img class="brand-logo" src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" width="288" height="220" alt="AG Lockdown"><strong><?= e($siteSettings['portal_name'] ?? 'ERC Hub') ?></strong></div>
      <span class="eyebrow">WELCOME BACK</span>
      <h2>Sign in to continue</h2>
      <p>Single Sign-On (SSO) Login System</p>
      <?php if (!empty($error)): ?>
        <div class="form-alert" role="alert"><span>!</span><p><?= e($error) ?></p></div>
      <?php endif; ?>
      <form class="login-form" action="<?= e(hub_url('/login')) ?>" method="post">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <label for="username">Username</label>
        <div class="input-wrap"><input id="username" name="username" type="text" value="<?= e($username ?? '') ?>" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus></div>
        <label for="password">Password</label>
        <div class="input-wrap"><input id="password" name="password" type="password" autocomplete="current-password" required><button type="button" data-toggle-password aria-label="Show password">Show</button></div>
        <button class="button primary login-submit" type="submit">
          <span class="login-submit-label">Sign in</span>
          <span class="login-submit-icon" aria-hidden="true"><?= \ERCHub\HubIcon::svg('arrow-right') ?></span>
        </button>
      </form>
      <p class="login-help">Having trouble signing in? Ask the Office Manager to check that your account is active.</p>
    </div>
  </section>
</main>
