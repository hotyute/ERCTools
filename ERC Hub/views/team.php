<?php require_once dirname(__DIR__) . '/src/HubIcon.php'; ?>
<div class="page-content">
  <section class="page-intro">
    <div><span class="status-pill"><i></i><?= count(array_filter($accounts, static fn ($account) => $account['active'])) ?> active accounts</span><h2 data-site-edit-key="team.heading">Team directory</h2><p data-site-edit-key="team.introduction">The people who can sign in with their ERC Tools account.</p></div>
    <?php if ($user['can_edit_rota']): ?><a class="button primary button-link" href="<?= e(hub_url('/rota?manage=team')) ?>">Manage Rota Team <span>→</span></a><?php endif; ?>
  </section>
  <section class="panel team-directory">
    <div class="directory-toolbar"><div class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search the team" data-directory-search></div><div class="filter-chips" data-directory-filter><button class="active" type="button" data-role="all">All</button><button type="button" data-role="Administrator">Administrators</button><button type="button" data-role="Supervisor">Supervisors</button><button type="button" data-role="Manager">Managers</button><button type="button" data-role="ERC">ERC</button><button type="button" data-role="Observer">Observers</button></div></div>
    <div class="directory-grid" data-directory-grid>
      <?php foreach ($accounts as $index => $account): ?>
        <article data-directory-card data-directory-id="<?= e($account['id']) ?>" data-search="<?= e(mb_strtolower($account['display_name'] . ' ' . $account['username'] . ' ' . $account['position'])) ?>" data-role="<?= e($account['position']) ?>">
          <span class="person-avatar" style="<?= e(hub_avatar_style($account)) ?>"><?= e(hub_initials($account)) ?></span>
          <div><strong><?= e($account['display_name'] ?: $account['username']) ?></strong><small>@<?= e($account['username']) ?></small></div>
          <span class="role-badge role-<?= e(mb_strtolower($account['position'])) ?>"><?= e($account['position']) ?></span>
          <dl><div><dt>Rota access</dt><dd><?= !empty($account['can_edit_rota']) ? 'Edit' : 'View only' ?></dd></div><div><dt>Account</dt><dd class="<?= $account['active'] ? 'active-text' : 'inactive-text' ?>"><?= $account['active'] ? 'Active' : 'Disabled' ?></dd></div></dl>
        </article>
      <?php endforeach; ?>
    </div>
    <div class="empty-state directory-empty" data-directory-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong>No matching team members</strong><p>Try another name or role.</p></div>
  </section>
</div>
