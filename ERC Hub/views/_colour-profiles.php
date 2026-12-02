<?php
$siteColourDefaults = !empty($siteColourDefaults);
?>
<section class="panel account-colour-profiles" id="colour-profiles">
  <div class="account-colour-profiles-head">
    <h3><?= $siteColourDefaults ? 'Default colour profiles' : 'Colour profiles' ?></h3>
    <p><?= $siteColourDefaults ? 'Set the starting colours for everyone. Saved personal colours take precedence; users can return to these defaults from My Account.' : 'Adjust how these modules look to you. Changes affect only your account.' ?></p>
  </div>
  <?php foreach (ERCHub\ColourProfilePreferencesRepository::sections($siteColourDefaults) as $profile => $section): ?>
    <section class="account-colour-profile" id="<?= e($profile) ?>-colours" aria-labelledby="<?= e($profile) ?>-colours-heading">
      <div class="account-colour-profile-head"><h4 id="<?= e($profile) ?>-colours-heading"><?= e($section['title']) ?></h4><p><?= e($section['description']) ?></p></div>
      <form data-colour-profile="<?= e($profile) ?>" data-colour-profile-title="<?= e($section['title']) ?>" data-colour-scope="<?= $siteColourDefaults ? 'site' : 'account' ?>">
        <div class="account-colour-grid">
          <?php foreach ($section['choices'] as $name => [$label, $meaning, $sample]):
              $textName = isset($section['keys'][$name . '_text']) ? $name . '_text' : null;
              $fields = [];
              foreach (($section['fields'] ?? ['' => 'Background', ...($textName === null ? [] : ['_text' => 'Text'])]) as $suffix => $fieldLabel) {
                  $fields[$name . $suffix] = $fieldLabel;
              }
          ?>
            <fieldset class="account-colour-choice">
              <legend class="sr-only"><?= e($label) ?></legend>
              <div class="account-colour-choice-head">
                <span class="account-colour-swatch" data-colour-swatch="<?= e($name) ?>" <?= $textName !== null ? 'data-colour-text="' . e($textName) . '"' : '' ?> <?= isset($section['keys'][$name . '_trim']) ? 'data-colour-trim="' . e($name . '_trim') . '"' : '' ?> aria-hidden="true"><?= e($sample) ?></span>
                <span class="account-colour-copy"><strong><?= e($label) ?></strong><small><?= e($meaning) ?></small></span>
                <?php if (!empty($section['button_previews'])): ?>
                  <span class="account-colour-button-previews" aria-hidden="true">
                    <?php foreach ($section['button_previews'] as $suffix => $caption): ?><span class="account-colour-button-swatch" data-colour-button="<?= e($name . $suffix) ?>" title="<?= e($section['fields'][$suffix]) ?>"><?= e($caption) ?></span><?php endforeach; ?>
                  </span>
                <?php endif; ?>
              </div>
              <div class="account-colour-fields">
                <?php foreach ($fields as $field => $fieldLabel): ?>
                  <label><span><?= e($fieldLabel) ?></span><input type="color" name="<?= e($field) ?>" value="<?= e($colourProfiles[$profile]['colours'][$field]) ?>" aria-label="<?= e($label . ' ' . strtolower($fieldLabel) . ' colour') ?>"><output data-colour-value="<?= e($field) ?>"><?= e($colourProfiles[$profile]['colours'][$field]) ?></output></label>
                <?php endforeach; ?>
              </div>
            </fieldset>
          <?php endforeach; ?>
        </div>
        <?php if (!empty($section['headers'])): ?>
          <h5 class="account-colour-header-heading">Cell heading text</h5>
          <p class="account-colour-header-help">Set LI, Embassy and Country independently. Other cell text and review symbols keep their own colours.</p>
          <div class="account-colour-grid">
            <?php foreach ($section['headers'] as $field => $label):
                $colour = $colourProfiles[$profile]['colours'][$field] ?? null;
                $inherited = $siteColourDefaults ? $colour === null : empty($colourProfiles[$profile]['overrides'][$field]);
                $defaultHeader = $siteColourDefaults ? null : ($colourProfiles[$profile]['defaults'][$field] ?? null);
            ?>
              <fieldset class="account-colour-choice">
                <legend class="sr-only"><?= e($label) ?> heading</legend>
                <div class="account-colour-choice-head"><span class="account-colour-swatch account-colour-header-swatch" data-colour-header-swatch="<?= e($field) ?>" aria-hidden="true"><?= e(strtoupper($label)) ?></span><span class="account-colour-copy"><strong><?= e($label) ?></strong><small>Heading text only</small></span></div>
                <div class="account-colour-fields"><label><span>Text</span><input type="color" name="<?= e($field) ?>" value="<?= e($colour ?: '#60788A') ?>" aria-label="<?= e($label) ?> heading text colour" data-colour-header-default="<?= e($defaultHeader ?? '') ?>" <?= $inherited ? 'disabled' : '' ?>><output data-colour-value="<?= e($field) ?>"><?= e($colour ?: '#60788A') ?></output></label></div>
                <label class="account-colour-inherit"><input type="checkbox" data-colour-inherit="<?= e($field) ?>" <?= $inherited ? 'checked' : '' ?>><?= $siteColourDefaults ? 'Use status text colour' : 'Use site default' ?></label>
              </fieldset>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <div class="account-colour-actions"><button class="button ghost" type="button" data-colour-reset><?= $siteColourDefaults ? 'Restore original defaults' : 'Use site defaults' ?></button><button class="button primary" type="submit" data-colour-save>Save <?= e($section['title']) ?> <?= $siteColourDefaults ? 'defaults' : 'colours' ?></button></div>
      </form>
    </section>
  <?php endforeach; ?>
</section>
