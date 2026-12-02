<?php foreach (['device' => ['Sign Out', 'Sign out on this device only'], 'everywhere' => ['Sign Out Everywhere', 'Sign out on all devices']] as $signOutScope => [$signOutLabel, $signOutDescription]): ?>
<form action="<?= e(hub_url('/logout')) ?>" method="post">
  <input type="hidden" name="_csrf" value="<?= e($csrfToken ?? '') ?>">
  <input type="hidden" name="scope" value="<?= e($signOutScope) ?>">
  <button class="sign-out-option" type="submit" title="<?= e($signOutDescription) ?>">
    <span class="sign-out-label"><svg class="sign-out-power" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 2v10M6.35 5.75a9 9 0 1 0 11.3 0"/></svg><span><?= e($signOutLabel) ?></span></span>
  </button>
</form>
<?php endforeach; ?>
