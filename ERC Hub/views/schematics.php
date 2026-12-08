<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$set = $schematics['set'];
$sheet = $schematics['sheet'];
$sheets = $schematics['sheets'];
$cameras = $schematics['cameras'];
$maintenanceStatuses = ERCHub\SchematicRepository::CAMERA_MAINTENANCE_STATUSES;
$archived = $schematics['archived'];
$canWrite = !empty($user['can_write_schematics']);
$canManage = !empty($user['can_manage_schematics']);
$pageUrl = static function (int $setId, ?int $sheetId = null) use ($archived): string {
    $query = ['set' => $setId];
    if ($sheetId !== null) $query['sheet'] = $sheetId;
    if ($archived) $query['view'] = 'archive';
    return hub_url('/tools/schematics?' . http_build_query($query));
};
$sheetNumber = $sheet === null ? 0 : array_search($sheet['id'], array_column($sheets, 'id'), true) + 1;
$imageUrl = static fn (int $setId, int $sheetId): string => hub_url("/api/schematics/sets/$setId/sheets/$sheetId");
$demoCameras = [
    ['x' => 50, 'y' => 34, 'angle' => 0, 'direction' => 'North', 'location' => 'Centre of the gallery', 'target' => 'Display wall'],
    ['x' => 19, 'y' => 56, 'angle' => 90, 'direction' => 'East', 'location' => 'West side of the gallery', 'target' => 'Model table'],
    ['x' => 78, 'y' => 32, 'angle' => 180, 'direction' => 'South', 'location' => 'East display aisle', 'target' => 'Seating area'],
    ['x' => 78, 'y' => 78, 'angle' => 270, 'direction' => 'West', 'location' => 'South display aisle', 'target' => 'Exhibit stand'],
    ['x' => 17, 'y' => 77, 'angle' => 0, 'direction' => 'North', 'location' => 'Welcome aisle', 'target' => 'Welcome desk'],
];
?>
<div class="page-content schematic-page" data-schematic-viewer data-set-id="<?= e($set['id'] ?? '') ?>"
     data-set-version="<?= e($set['version'] ?? '') ?>" data-library-url="<?= e(hub_url('/tools/schematics')) ?>">
  <div class="workspace-navigation-host" data-workspace-navigation-host hidden aria-hidden="true"></div>
  <header class="schematic-page-heading">
    <div class="schematic-page-title">
      <span class="schematic-title-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('schematic-viewer') ?></span>
      <h2>Schematic Viewer</h2>
    </div>
    <div class="schematic-header-actions">
      <button class="button ghost" type="button" data-schematic-open-demo>Camera demo</button>
      <?php if ($canWrite && !$archived): ?>
        <button class="button primary" type="button" data-schematic-dialog="import">Import set</button>
      <?php endif; ?>
    </div>
  </header>

  <?php if ($canManage):
      $sectionTabs = [
          'label' => 'Schematic sets',
          'current' => $archived ? 'archive' : 'active',
          'items' => [
              'active' => ['label' => 'Active sets', 'href' => hub_url('/tools/schematics')],
              'archive' => ['label' => 'Archived sets', 'href' => hub_url('/tools/schematics?view=archive')],
          ],
      ];
      include __DIR__ . '/_section-tabs.php';
  endif; ?>

  <?php if ($set === null || $sheet === null): ?>
    <section class="panel schematic-empty empty-state">
      <span aria-hidden="true"><?= ERCHub\HubIcon::module('schematic-viewer') ?></span>
      <strong><?= $archived ? 'No archived sets' : 'No schematic sets available' ?></strong>
      <?php if ($canWrite && !$archived): ?><p>Import a Ubitrac ZIP to add your first set.</p><?php endif; ?>
    </section>
  <?php else: ?>
    <div class="panel schematic-workspace" data-schematic-workspace>
      <aside class="schematic-index" aria-label="Drawing library">
        <div class="schematic-site">
          <label for="schematic-site-select">School or site</label>
          <form method="get" action="<?= e(hub_url('/tools/schematics')) ?>">
            <?php if ($archived): ?><input type="hidden" name="view" value="archive"><?php endif; ?>
            <select name="set" id="schematic-site-select" data-schematic-set>
              <?php foreach ($schematics['sets'] as $option): ?>
                <option value="<?= e($option['id']) ?>" <?= $option['id'] === $set['id'] ? 'selected' : '' ?>><?= e($option['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <noscript><button class="button ghost small" type="submit">Open set</button></noscript>
          </form>
          <?php if (($canWrite && !$archived) || $canManage): ?>
            <div class="schematic-set-actions">
              <?php if ($canWrite && !$archived): ?><button class="text-button" type="button" data-schematic-dialog="rename">Rename</button><?php endif; ?>
              <?php if ($canManage): ?>
                <button class="text-button<?= $archived ? '' : ' danger-text' ?>" type="button"
                        data-schematic-set-action="<?= $archived ? 'restore' : 'archive' ?>"><?= $archived ? 'Restore set' : 'Archive set' ?></button>
              <?php endif; ?>
            </div>
          <?php endif; ?>
        </div>

        <details class="schematic-disclosure schematic-camera-register" name="schematic-library" data-schematic-camera-register>
          <summary>Camera register <span data-schematic-camera-count><?= e(count($cameras)) ?></span><span class="ui-chevron" aria-hidden="true"></span></summary>
          <div class="schematic-drawing-browser">
            <div class="schematic-camera-search">
              <label class="schematic-search">
                <?= ERCHub\HubIcon::svg('magnifying-glass') ?>
                <input type="search" placeholder="Camera number or asset ID" aria-label="Find a camera" autocomplete="off" data-schematic-camera-filter>
              </label>
              <?php if ($canWrite && !$archived): ?>
                <button class="text-button" type="button" data-schematic-camera-add>Add camera</button>
              <?php endif; ?>
            </div>
            <div class="schematic-camera-results">
              <ul class="schematic-camera-list" data-schematic-camera-list></ul>
              <p data-schematic-camera-empty role="status" hidden></p>
            </div>
          </div>
          <template data-schematic-camera-state><?= e(json_encode(['cameras' => $cameras, 'statuses' => $maintenanceStatuses], JSON_THROW_ON_ERROR)) ?></template>
          <template data-schematic-camera-row>
            <li class="schematic-camera-record">
              <div class="schematic-camera-record-heading">
                <strong data-schematic-camera-number></strong>
                <?php if ($canWrite && !$archived): ?><button class="text-button" type="button" data-schematic-camera-edit>Edit</button><?php endif; ?>
              </div>
              <span class="schematic-camera-asset" data-schematic-camera-asset></span>
              <span class="schematic-camera-status" data-schematic-camera-status></span>
            </li>
          </template>
        </details>

        <details class="schematic-disclosure" name="schematic-library" data-schematic-browser open>
          <summary>Drawings <span><?= e(count($sheets)) ?></span><span class="ui-chevron" aria-hidden="true"></span></summary>
          <div class="schematic-drawing-browser">
            <label class="schematic-search">
              <?= ERCHub\HubIcon::svg('magnifying-glass') ?>
              <input type="search" placeholder="Find a drawing" aria-label="Find a drawing" data-schematic-filter>
            </label>
            <nav class="schematic-sheet-list" aria-label="Drawings" data-schematic-list>
              <?php foreach ($sheets as $index => $drawing): ?>
                <a href="<?= e($pageUrl($set['id'], $drawing['id'])) ?>" data-schematic-sheet="<?= e($drawing['id']) ?>"
                   data-image="<?= e($imageUrl($set['id'], $drawing['id'])) ?>" data-width="<?= e($drawing['width']) ?>"
                   data-height="<?= e($drawing['height']) ?>" data-name="<?= e($drawing['name']) ?>"
                   <?= $drawing['id'] === $sheet['id'] ? 'aria-current="true"' : '' ?>>
                  <span class="schematic-sheet-number"><?= e($index + 1) ?></span><span><?= e($drawing['name']) ?></span>
                </a>
              <?php endforeach; ?>
              <p data-schematic-no-match hidden>No drawings match your search.</p>
            </nav>
          </div>
        </details>
      </aside>

      <section class="schematic-panel" data-schematic-panel aria-labelledby="schematic-drawing-title">
        <header class="schematic-toolbar">
          <div class="schematic-drawing-label">
            <p data-schematic-counter>Drawing <?= e($sheetNumber) ?> of <?= e(count($sheets)) ?></p>
            <h3 id="schematic-drawing-title" data-schematic-title><?= e($sheet['name']) ?></h3>
          </div>
          <div class="schematic-controls">
            <div class="schematic-control-group" role="group" aria-label="Change drawing">
              <button type="button" data-schematic-step="-1" aria-label="Previous drawing" title="Previous drawing" <?= $sheetNumber === 1 ? 'disabled' : '' ?>>‹</button>
              <button type="button" data-schematic-step="1" aria-label="Next drawing" title="Next drawing" <?= $sheetNumber === count($sheets) ? 'disabled' : '' ?>>›</button>
            </div>
            <div class="schematic-control-group" role="group" aria-label="Drawing zoom">
              <button type="button" data-schematic-zoom="-1" aria-label="Zoom out" title="Zoom out" disabled>−</button>
              <output data-schematic-percent title="Zoom relative to fit">100%</output>
              <button type="button" data-schematic-zoom="1" aria-label="Zoom in" title="Zoom in">+</button>
              <button type="button" class="schematic-fit" data-schematic-fit title="Fit drawing to viewer">Fit</button>
            </div>
            <button type="button" class="schematic-expand" data-schematic-expand aria-label="Expand drawing" title="Expand drawing" aria-pressed="false"><?= ERCHub\HubIcon::svg('corners-out') ?></button>
          </div>
        </header>
        <div class="schematic-stage" data-schematic-stage tabindex="0" aria-label="Drawing viewer" aria-describedby="schematic-viewer-help">
          <img src="<?= e($imageUrl($set['id'], $sheet['id'])) ?>" width="<?= e($sheet['width']) ?>" height="<?= e($sheet['height']) ?>"
               alt="<?= e($sheet['name']) ?>" draggable="false" data-schematic-image decoding="async">
          <p class="schematic-drawing-status" data-schematic-drawing-status role="status" hidden></p>
        </div>
        <p class="schematic-help" id="schematic-viewer-help">Drag to pan. Use +, − and 0 when the drawing is focused.</p>
      </section>
    </div>
    <dialog class="overlay-dialog schematic-expanded" data-schematic-expanded aria-labelledby="schematic-drawing-title"></dialog>
  <?php endif; ?>

  <dialog class="overlay-dialog schematic-demo" data-schematic-demo aria-labelledby="schematic-demo-title">
    <header class="dialog-head">
      <div><h2 id="schematic-demo-title">Camera demo</h2><p>Fictional gallery layout</p></div>
      <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
    </header>
    <div class="dialog-body schematic-demo-body">
      <div class="schematic-demo-map" role="group" aria-label="Five demo cameras">
        <span class="schematic-demo-north" aria-label="North is up">↑ N</span>
        <span class="schematic-demo-place" style="--point-x:50%;--point-y:13%">Display wall</span>
        <span class="schematic-demo-place" style="--point-x:18%;--point-y:29%">Welcome desk</span>
        <span class="schematic-demo-place" style="--point-x:46%;--point-y:56%">Model table</span>
        <span class="schematic-demo-place" style="--point-x:79%;--point-y:55%">Seating area</span>
        <span class="schematic-demo-place" style="--point-x:49%;--point-y:79%">Exhibit stand</span>
        <?php foreach ($demoCameras as $index => $camera): ?>
          <button class="schematic-demo-camera" type="button" data-demo-camera="<?= e($index + 1) ?>"
                  data-direction="<?= e($camera['direction']) ?>" data-location="<?= e($camera['location']) ?>" data-target="<?= e($camera['target']) ?>"
                  style="--point-x:<?= e($camera['x']) ?>%;--point-y:<?= e($camera['y']) ?>%;--point-angle:<?= e($camera['angle']) ?>deg"
                  aria-label="Demo camera <?= e($index + 1) ?>" aria-pressed="<?= $index === 0 ? 'true' : 'false' ?>">
            <span aria-hidden="true">↑</span><?= e($index + 1) ?>
          </button>
        <?php endforeach; ?>
      </div>
      <section class="schematic-demo-details" data-demo-camera-details aria-live="polite">
        <h3 data-demo-camera-label>Camera 1</h3>
        <dl>
          <div><dt>Direction</dt><dd data-demo-direction><?= e($demoCameras[0]['direction']) ?></dd></div>
          <div><dt>Location</dt><dd data-demo-location><?= e($demoCameras[0]['location']) ?></dd></div>
          <div><dt>Points towards</dt><dd data-demo-target><?= e($demoCameras[0]['target']) ?></dd></div>
        </dl>
      </section>
    </div>
  </dialog>

  <?php if ($canWrite && !$archived): ?>
    <dialog class="overlay-dialog small-dialog" data-schematic-form-dialog="import" aria-labelledby="schematic-import-title">
      <form method="dialog" data-schematic-form="import">
        <header class="dialog-head">
          <h2 id="schematic-import-title">Import schematic set</h2>
          <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body schematic-form-fields">
          <label class="stacked-field"><span>School or site name</span><input type="text" name="name" maxlength="150" required></label>
          <label class="stacked-field"><span>Ubitrac ZIP</span><input type="file" name="archive" accept=".zip,application/zip" required><small>ZIP exports up to 30 MB</small></label>
          <p data-schematic-form-status role="status" hidden></p>
        </div>
        <footer class="dialog-foot">
          <span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button>
          <button class="button primary" type="submit">Import set</button>
        </footer>
      </form>
    </dialog>
    <?php if ($set !== null): ?>
      <dialog class="overlay-dialog small-dialog" data-schematic-form-dialog="rename" aria-labelledby="schematic-rename-title">
        <form method="dialog" data-schematic-form="rename">
          <header class="dialog-head">
            <h2 id="schematic-rename-title">Rename schematic set</h2>
            <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
          </header>
          <div class="dialog-body schematic-form-fields">
            <label class="stacked-field"><span>School or site name</span><input type="text" name="name" maxlength="150" value="<?= e($set['name']) ?>" required></label>
            <p data-schematic-form-status role="status" hidden></p>
          </div>
          <footer class="dialog-foot">
            <span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button>
            <button class="button primary" type="submit">Save name</button>
          </footer>
        </form>
      </dialog>
      <dialog class="overlay-dialog small-dialog" data-schematic-camera-dialog aria-labelledby="schematic-camera-title">
        <form method="dialog" data-schematic-camera-form>
          <header class="dialog-head">
            <h2 id="schematic-camera-title" data-schematic-camera-title>Add camera</h2>
            <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
          </header>
          <div class="dialog-body schematic-form-fields">
            <label class="stacked-field"><span>Camera number</span><input type="text" name="camera_number" maxlength="32" autocomplete="off" spellcheck="false" required autofocus></label>
            <label class="stacked-field"><span>Asset ID</span><input type="text" name="asset_id" maxlength="80" autocomplete="off" spellcheck="false"></label>
            <label class="stacked-field"><span>Maintenance status</span><select name="maintenance_status">
              <?php foreach ($maintenanceStatuses as $value => $label): ?><option value="<?= e($value) ?>"><?= e($label) ?></option><?php endforeach; ?>
            </select></label>
            <p class="is-error" data-schematic-camera-error role="alert" hidden></p>
          </div>
          <footer class="dialog-foot">
            <span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button>
            <button class="button primary" type="submit">Save camera</button>
          </footer>
        </form>
      </dialog>
    <?php endif; ?>
  <?php endif; ?>
</div>
