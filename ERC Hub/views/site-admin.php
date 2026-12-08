<div class="page-content narrow-content">
  <section class="page-intro"><div><span class="status-pill"><i></i>Site Administrator</span><h2>Site Admin</h2><p>Site-wide defaults, restricted to accounts assigned the Site Administrator power.</p></div></section>
  <section class="panel site-admin-features" id="site-features" aria-labelledby="site-features-heading">
    <h3 id="site-features-heading">Site Features</h3>
    <form method="post" action="<?= e(hub_url('/admin/site-admin')) ?>">
      <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
      <input type="hidden" name="schematic_viewer_enabled" value="0">
      <label class="switch-card">
        <input type="checkbox" name="schematic_viewer_enabled" value="1" role="switch" aria-label="Enable Schematic Viewer"
               aria-describedby="schematic-viewer-setting-help" <?= ($siteSettings['schematic_viewer_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
        <span class="switch-control" aria-hidden="true"></span>
        <span><strong>Schematic Viewer</strong><small id="schematic-viewer-setting-help">Allow access through the Schematic Viewer power.</small></span>
      </label>
      <button class="button primary" type="submit">Save Site Features</button>
    </form>
  </section>
  <section class="panel site-ip-access" id="ip-access" aria-labelledby="site-ip-access-heading">
    <header>
      <span class="eyebrow">Site Security</span>
      <h3 id="site-ip-access-heading">IP Access</h3>
      <p>Set the default for unlisted addresses. The blacklist takes priority when an address matches both lists.</p>
    </header>
    <form method="post" action="<?= e(hub_url('/api/admin/site-admin/ip-access')) ?>" data-ip-access-form
          data-revision="<?= e($ipAccessPolicy['revision']) ?>" data-current-ip="<?= e($currentIpAddress) ?>">
      <div class="site-ip-access-controls">
        <label class="switch-card">
          <input type="checkbox" name="deny_unlisted" role="switch" aria-label="Deny Unlisted IP Addresses"
                 aria-describedby="ip-access-default-description" <?= $ipAccessPolicy['default'] === 'deny' ? 'checked' : '' ?>>
          <span class="switch-control" aria-hidden="true"></span>
          <span><strong>Default IP Access</strong>
            <small id="ip-access-default-description" data-ip-access-mode><?= $ipAccessPolicy['default'] === 'deny'
                ? 'Deny All Unlisted IPs' : 'Allow All Unlisted IPs' ?></small>
          </span>
        </label>
        <?php if ($currentIpAddress !== ''): ?>
          <div class="site-ip-access-current">
            <span><small>Your Current IP</small><code><?= e($currentIpAddress) ?></code></span>
            <button type="button" class="button ghost small" data-ip-access-add-current>Add My IP to Whitelist</button>
          </div>
        <?php endif; ?>
      </div>
      <p class="site-ip-access-help" id="ip-access-list-help">Enter one IPv4 or IPv6 address or CIDR range per line.</p>
      <div class="site-ip-access-lists">
        <label><strong>Whitelist</strong>
          <textarea name="whitelist" rows="5" maxlength="16384" spellcheck="false" autocomplete="off"
                    aria-describedby="ip-access-list-help"><?= e(implode("\n", $ipAccessPolicy['whitelist'])) ?></textarea>
        </label>
        <label><strong>Blacklist</strong>
          <textarea name="blacklist" rows="5" maxlength="16384" spellcheck="false" autocomplete="off"
                    aria-describedby="ip-access-list-help"><?= e(implode("\n", $ipAccessPolicy['blacklist'])) ?></textarea>
        </label>
      </div>
      <footer>
        <p class="site-ip-access-feedback" role="status" data-ip-access-feedback></p>
        <button type="submit" class="button primary">Save IP Access</button>
      </footer>
    </form>
  </section>
  <?php $siteColourDefaults = true; require __DIR__ . '/_colour-profiles.php'; ?>
</div>
