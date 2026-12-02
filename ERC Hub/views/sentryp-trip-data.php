<?php require_once dirname(__DIR__) . '/src/HubIcon.php'; ?>
<div class="page-content sentryp-page trip-data-page" data-trip-data-root data-live-module="sentryp-trip-data" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <section class="page-intro">
    <div><div class="sentryp-brand-heading"><img class="sentryp-logo" src="<?= e(hub_asset_url('sentryp-logo.png')) ?>" width="492" height="102" alt="SenTryp"><h2>Trip Data</h2></div><p>Contacts and reference information for trip support.</p><small class="live-status" data-live-status><i></i><span>Live updates on</span></small></div>
    <div class="page-intro-actions"><?php if ($tripData['can_write']): ?><button class="button primary" type="button" data-trip-new>New Entry +</button><?php endif; ?></div>
  </section>
  <section class="compact-stats trip-data-stats" aria-label="Directory Summary">
    <?php $statCards = [
      ['label'=>'Entries','value'=>$tripData['total'],'class'=>'panel','key'=>'entries'],
      ['label'=>'Countries','value'=>count($tripData['countries']),'class'=>'panel','key'=>'countries'],
      ['label'=>'Sections','value'=>count(array_filter($tripData['counts'])),'class'=>'panel','key'=>'sections'],
    ]; include __DIR__ . '/_compact-stats.php'; ?>
  </section>
  <section class="panel trip-data-register">
    <nav class="trip-data-sections" aria-label="Trip Data Sections">
      <button type="button" data-trip-section="all" aria-pressed="true"><?= ERCHub\HubIcon::svg('suitcase-rolling') ?> All <small data-trip-section-count="all"><?= e($tripData['total']) ?></small></button>
      <?php $tripGlyphs = ['hotels'=>'▥','agents'=>'♧','travel'=>'✈','experts'=>'♙','venues'=>'⌖']; foreach ($tripData['categories'] as $key=>$label): ?>
      <button type="button" data-trip-section="<?= e($key) ?>" aria-pressed="false">
        <?php if ($key === 'coaches'): ?>
          <?= ERCHub\HubIcon::svg('custom-coach') ?>
        <?php else: ?>
          <span aria-hidden="true"><?= e($tripGlyphs[$key]) ?></span>
        <?php endif; ?>
        <?= e($label) ?> <small data-trip-section-count="<?= e($key) ?>"><?= e($tripData['counts'][$key]) ?></small>
      </button>
      <?php endforeach; ?>
    </nav>
    <div class="trip-data-toolbar">
      <label class="search-field"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" data-trip-search placeholder="Name, contact, phone or details" aria-label="Search Trip Data"></label>
      <label><span class="sr-only">Country</span><select data-trip-country aria-label="Country"><option value="">All Countries</option></select></label>
      <label><span class="sr-only">Type</span><select data-trip-type aria-label="Type"><option value="">All Types</option></select></label>
      <?php if ($tripData['can_manage']): ?><label><span class="sr-only">Active or Deleted Entries</span><select data-trip-deleted aria-label="Active or Deleted Entries"><option value="0" <?= !$tripData['deleted'] ? 'selected' : '' ?>>Active Entries</option><option value="1" <?= $tripData['deleted'] ? 'selected' : '' ?>>Deleted Entries</option></select></label><?php endif; ?>
      <button type="button" class="button ghost small" data-trip-reset>Reset</button>
    </div>
    <div class="trip-data-country-tools"><div><h3>Browse By Country</h3><p class="trip-data-results" data-trip-count role="status" aria-live="polite"></p></div><div><button class="button ghost small" type="button" data-trip-expand>Expand All</button><button class="button ghost small" type="button" data-trip-collapse>Collapse All</button></div></div>
    <div class="trip-data-countries" data-trip-list><p class="trip-data-empty">Loading Trip Data…</p></div>
    <noscript><p class="trip-data-empty">Enable JavaScript to search and manage Trip Data.</p></noscript>
  </section>
</div>
<dialog class="overlay-dialog trip-data-dialog" data-trip-detail aria-labelledby="trip-detail-title"><div class="dialog-shell">
  <header class="dialog-head"><div><span class="dialog-kicker" data-trip-detail-kicker>SenTryp Trip Data</span><h2 id="trip-detail-title"></h2><p data-trip-detail-place></p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close Entry">×</button></header>
  <div class="dialog-body trip-data-detail-body" data-trip-detail-body></div>
  <footer class="dialog-foot"><div class="trip-data-detail-actions" data-trip-detail-actions></div><button class="button ghost" type="button" data-dialog-close>Close</button></footer>
</div></dialog>
<?php if ($tripData['can_write']): ?>
<dialog class="overlay-dialog trip-data-dialog" data-trip-editor aria-labelledby="trip-editor-title"><form class="dialog-shell" data-trip-form>
  <header class="dialog-head"><div><span class="dialog-kicker">SenTryp Trip Data</span><h2 id="trip-editor-title">New Entry</h2><p>Keep the useful details together, ready for the next trip.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close Editor">×</button></header>
  <div class="dialog-body trip-data-form-body">
    <p class="trip-data-error" data-trip-error role="alert" hidden></p>
    <div class="form-grid two-columns">
      <label>Section<select name="category" required><?php foreach ($tripData['categories'] as $key=>$label): ?><option value="<?= e($key) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
      <label>Country<input name="country" maxlength="120" list="trip-data-countries" autocomplete="off"></label>
      <label>Type<input name="subcategory" maxlength="120" list="trip-data-types" placeholder="Optional, e.g. Airlines"></label>
      <label>Name / Label<input name="label" maxlength="180" required></label>
      <label class="trip-data-wide">Details<textarea name="details" rows="6" maxlength="20000" placeholder="Contact names, phone numbers, addresses and useful information"></textarea></label>
    </div>
    <details class="trip-data-contact-fields"><summary>Contact Fields &amp; Notes <i class="ui-chevron" aria-hidden="true"></i></summary><div><div class="form-grid two-columns">
      <label>Phone<input name="phone" type="tel" maxlength="120"></label><label>Email<input name="email" type="email" maxlength="254"></label>
      <label class="trip-data-wide">Website<input name="website" type="url" maxlength="1500" placeholder="https://…"></label>
      <label class="trip-data-wide">Address<textarea name="address" rows="2" maxlength="1500"></textarea></label>
      <label class="trip-data-wide">Notes<textarea name="notes" rows="3" maxlength="5000"></textarea></label>
    </div></div></details>
    <datalist id="trip-data-countries"></datalist><datalist id="trip-data-types"></datalist>
  </div>
  <footer class="dialog-foot"><span data-trip-editor-source></span><div><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-trip-save>Save Entry</button></div></footer>
</form></dialog>
<?php endif; ?>
<script type="application/json" id="trip-data-initial"><?= json_encode($tripData, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_THROW_ON_ERROR) ?></script>
