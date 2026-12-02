<?php
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
// Effective site defaults and personal overrides affect only the summary cells.
$countryColourStyle = [];
foreach (['green', 'yellow', 'red'] as $statusColour) {
    foreach ([$statusColour => 'bg', $statusColour . '_text' => 'ink'] as $field => $property) {
        $override = $countryColours['colours'][$field] ?? $countryColours['overrides'][$field] ?? null;
        if (is_string($override) && preg_match('/^#[0-9A-F]{6}$/i', $override)) {
            $countryColourStyle[] = '--countries-cell-' . $statusColour . '-' . $property . ':' . $override;
        }
    }
}
foreach (['local_intel_header' => 'local-intel', 'embassy_header' => 'embassy', 'country_intel_header' => 'country-intel'] as $field => $component) {
    $colour = $countryColours['colours'][$field] ?? $countryColours['overrides'][$field] ?? null;
    if (is_string($colour) && preg_match('/^#[0-9A-F]{6}$/i', $colour)) {
        $countryColourStyle[] = '--countries-header-' . $component . ':' . $colour;
    }
}
$countryActiveView = $countryView ?? (!empty($countryData['manage']) ? 'manage' : 'mine');
$countryActiveSection = in_array($countryActiveView, ['mine', 'all'], true) ? 'countries' : 'manage';
$countrySections = ['countries' => ['mine' => 'My countries', 'all' => 'All countries']];
if (!empty($countryData['can_manage'])) {
    $countrySections['manage'] = ['manage' => 'Manage all', 'staff' => 'Countries staff', 'sets' => 'Manage sets'];
}
?>
<div class="page-content countries-page" data-countries-root style="<?= e(implode(';', $countryColourStyle)) ?>" data-country-user-id="<?= e($user['id'] ?? 0) ?>" data-country-initial-view="<?= e($countryView ?? (!empty($countryData['manage']) ? 'manage' : 'mine')) ?>" data-read-only="<?= ERCHub\ObserverAccess::canWriteModule($user, 'countries') ? '0' : '1' ?>" data-live-module="countries" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <section class="page-intro countries-intro">
    <div>
      <span class="status-pill"><i></i>Country profile register</span>
      <h2>Countries</h2>
      <p>Track profile updates here; the country intelligence itself stays in its existing workspace.</p>
      <small class="live-status" data-live-status><i></i><span>Live updates on</span></small>
    </div>
    <?php if (isset($countrySections['manage'])):
      $sectionTabs = [
          'mode' => 'group',
          'label' => 'Countries sections',
          'current' => $countryActiveSection,
          'controls' => 'countries-workspace',
          'items' => [
              'countries' => ['label' => 'Countries', 'data' => ['country-section' => 'countries']],
              'manage' => ['label' => 'Manage', 'data' => ['country-section' => 'manage']],
          ],
      ];
      require __DIR__ . '/_section-tabs.php';
    endif; ?>
  </section>

  <section id="countries-workspace" class="panel countries-workspace" aria-label="Country workspace" data-country-workspace>
    <?php foreach ($countrySections as $section => $tabs):
      $sectionTabs = [
          'mode' => 'tablist',
          'label' => $section === 'countries' ? 'Countries' : 'Manage countries',
          'current' => $countryActiveView,
          'controls' => 'countries-content',
          'hidden' => $countryActiveSection !== $section,
          'data' => ['country-tabs' => $section],
          'items' => [],
      ];
      foreach ($tabs as $view => $label) {
          $sectionTabs['items'][$view] = ['label' => $label, 'id' => 'country-tab-' . $view, 'data' => ['country-view' => $view]];
      }
      require __DIR__ . '/_section-tabs.php';
    endforeach; ?>
    <div id="countries-content" role="tabpanel" aria-labelledby="country-tab-<?= e($countryActiveView) ?>" tabindex="0" data-country-content>
  <div class="countries-stats" data-country-stats <?= in_array($countryView ?? '', ['all', 'staff', 'sets'], true) ? 'hidden' : '' ?>></div>

  <section class="countries-register" data-country-register <?= in_array($countryView ?? '', ['staff', 'sets'], true) ? 'hidden' : '' ?>>
    <div class="countries-toolbar">
      <div class="countries-toolbar-title">
        <span class="eyebrow" data-country-eyebrow><?= ($countryView ?? '') === 'all' ? 'ASSIGNMENT DIRECTORY' : (!empty($countryData['manage']) ? 'TEAM REGISTER' : 'MY ASSIGNMENTS') ?></span>
        <h3 data-country-title><?= ($countryView ?? '') === 'all' ? 'All country assignments' : (!empty($countryData['manage']) ? 'All country profiles' : 'Assigned to you') ?></h3>
        <?php if (!empty($countryData['can_manage'])): ?><label class="view-picker countries-view-picker" data-country-layout-picker <?= ($countryView ?? (!empty($countryData['manage']) ? 'manage' : 'mine')) === 'manage' ? '' : 'hidden' ?>>View <select data-country-layout aria-label="Manage All country view"><option value="grouped">Grouped</option><option value="alphabetical">Alphabetical</option></select></label><?php endif; ?>
      </div>
      <div class="countries-controls">
        <label class="sr-only" for="country-search">Search countries</label>
        <input id="country-search" type="search" placeholder="Search country or owner" data-country-search>
        <label class="sr-only" for="country-filter" <?= ($countryView ?? '') === 'all' ? 'hidden' : '' ?>>Filter country status</label>
        <select id="country-filter" data-country-filter <?= ($countryView ?? '') === 'all' ? 'hidden' : '' ?>>
          <option value="all">All statuses</option>
          <option value="attention">Needs attention</option>
          <option value="awaiting_review">Awaiting check</option>
          <option value="changes_requested">Changes requested</option>
          <option value="overdue">Overdue</option>
          <option value="due_soon">Due soon</option>
          <option value="unlinked">Unlinked owner</option>
        </select>
        <label class="sr-only" for="country-set">Filter country set</label>
        <select id="country-set" data-country-set-filter>
          <option value="all">All sets</option>
          <option value="N">No set</option>
        </select>
        <button type="button" class="button primary" data-country-add <?= empty($countryData['manage']) ? 'hidden' : '' ?>>New country +</button>
      </div>
    </div>
    <div data-country-source-conflicts></div>
    <div data-country-create></div>
    <div class="countries-list-scroll">
      <div class="countries-list" data-country-list></div>
    </div>
  </section>
  <?php if (!empty($countryData['can_manage'])): ?>
    <section class="countries-staff-page" data-country-staff-page <?= ($countryView ?? '') === 'staff' ? '' : 'hidden' ?>>
      <div class="countries-staff-page-head">
        <div><span class="eyebrow">STAFF ROSTER</span><h3>Countries staff</h3>
          <p>Manage who holds each country assignment and which Hub account can access their work.</p></div>
        <div class="countries-staff-page-count" data-country-staff-count></div>
      </div>
      <div data-country-manager-tools></div>
    </section>
    <section class="countries-staff-page countries-set-page" data-country-sets-page <?= ($countryView ?? '') === 'sets' ? '' : 'hidden' ?>>
      <div class="countries-staff-page-head">
        <div><span class="eyebrow">COUNTRY SETS</span><h3>Manage sets</h3>
          <p>Organise countries into named sets, assign them to staff, and manage each country in place.</p></div>
      </div>
      <div data-country-set-tools></div>
    </section>
  <?php endif; ?>
    </div>
  </section>
</div>
<script type="application/json" id="countries-initial-data"><?= json_encode($countryData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
