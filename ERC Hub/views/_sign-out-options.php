<?php foreach (['device' => ['Sign Out', 'Sign out on this device only'], 'everywhere' => ['Sign Out Everywhere', 'Sign out on all devices']] as $signOutScope => [$signOutLabel, $signOutDescription]): ?>
<form action="<?= e(hub_url('/logout')) ?>" method="post">
  <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
  <input type="hidden" name="scope" value="<?= e($signOutScope) ?>">
  <button class="sign-out-option" type="submit" title="<?= e($signOutDescription) ?>">
    <span class="sign-out-label"><?= ERCHub\HubIcon::svg('power', 'sign-out-power') ?><span><?= e($signOutLabel) ?></span></span>
  </button>
</form>
<?php endforeach; ?>
