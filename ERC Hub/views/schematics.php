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
$canAnnotate = ($user['position'] ?? '') === 'Administrator' && !$archived && !empty($user['can_view_schematics']);
$canMarkLastSeen = $canWrite && !$archived;
$canUseAnnotationMenu = $canAnnotate || $canMarkLastSeen;
$annotationState = [
    'annotations' => $schematics['annotations'], 'last_seen' => $schematics['last_seen'], 'categories' => $schematics['categories'],
];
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
     data-set-version="<?= e($set['version'] ?? '') ?>" data-library-url="<?= e(hub_url('/tools/schematics')) ?>"
     data-can-annotate="<?= $canAnnotate ? '1' : '0' ?>">
  <div class="workspace-navigation-host" data-workspace-navigation-host hidden aria-hidden="true"></div>
  <header class="schematic-page-heading">
    <div class="schematic-page-title">
      <span class="schematic-title-icon" aria-hidden="true"><?= ERCHub\HubIcon::module('schematic-viewer') ?></span>
      <h2>Schematic Viewer</h2>
    </div>
    <div class="schematic-header-actions">
      <button class="button ghost" type="button" data-schematic-open-demo>Camera demo</button>
      <?php if ($canWrite && !$archived): ?>
        <button class="button ghost" type="button" data-schematic-add-drawing>Add drawing</button>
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
      <?php if ($canWrite && !$archived): ?><p>Add a drawing or import a Ubitrac ZIP to get started.</p><?php endif; ?>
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
                   data-height="<?= e($drawing['height']) ?>" data-name="<?= e($drawing['name']) ?>" data-version="<?= e($drawing['version']) ?>"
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
            <?php if ($canWrite && !$archived): ?>
              <button class="button ghost small" type="button" data-schematic-replace-drawing>Replace drawing</button>
            <?php endif; ?>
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
        <div class="schematic-annotation-toolbar" data-annotation-toolbar>
          <div class="schematic-control-group" role="group" aria-label="Annotation tools">
            <button type="button" data-annotation-tool="pan" aria-pressed="true" title="Pan drawing">Pan</button>
            <?php if ($canAnnotate): ?>
              <button type="button" data-annotation-tool="select" aria-pressed="false" title="Select and edit annotations">Select</button>
            <?php endif; ?>
            <button type="button" data-annotation-tool="info" aria-pressed="false" title="View annotation details">Info</button>
            <?php if ($canAnnotate): ?>
              <button type="button" data-annotation-tool="crosshair" aria-pressed="false" title="Draw a crosshair">Crosshair</button>
              <button type="button" data-annotation-tool="oval" aria-pressed="false" title="Draw an oval or ellipse">Oval</button>
              <button type="button" data-annotation-tool="polygon" aria-pressed="false" title="Draw a custom polygon">Polygon</button>
            <?php endif; ?>
          </div>
          <?php if ($canAnnotate): ?>
            <div class="schematic-annotation-actions" data-annotation-draft-actions hidden>
              <button class="button primary small" type="button" data-annotation-finish>Finish polygon</button>
              <button class="button ghost small" type="button" data-annotation-cancel>Cancel</button>
            </div>
            <div class="schematic-annotation-actions" data-annotation-selection-actions hidden>
              <button class="button ghost small danger-text" type="button" data-annotation-delete>Delete</button>
            </div>
          <?php endif; ?>
          <?php if ($canUseAnnotationMenu): ?>
            <button class="button ghost small" type="button" data-annotation-menu-open aria-label="Annotation actions"
                    aria-haspopup="menu" aria-expanded="false" hidden>Actions</button>
          <?php endif; ?>
          <div class="schematic-annotation-actions schematic-category-controls" data-annotation-category-controls hidden>
            <select data-annotation-category-filter aria-label="Filter annotations by category" hidden>
              <option value="">All categories</option>
            </select>
            <?php if ($canAnnotate): ?>
              <button class="button ghost small" type="button" data-annotation-categories-open>Manage categories</button>
            <?php endif; ?>
          </div>
        </div>
        <div class="schematic-stage" data-schematic-stage tabindex="0" aria-label="Drawing viewer" aria-describedby="schematic-viewer-help">
          <div class="schematic-canvas" data-schematic-canvas>
            <img src="<?= e($imageUrl($set['id'], $sheet['id'])) ?>" width="<?= e($sheet['width']) ?>" height="<?= e($sheet['height']) ?>"
                 alt="<?= e($sheet['name']) ?>" draggable="false" data-schematic-image decoding="async">
            <svg class="schematic-annotation-layer" data-annotation-layer data-mode="pan" <?= $canUseAnnotationMenu ? 'data-annotation-menu-enabled' : '' ?>
                 viewBox="0 0 1000 1000" preserveAspectRatio="none" role="group" aria-label="Schematic annotations"></svg>
          </div>
          <span class="schematic-last-seen-badge" data-annotation-last-seen-badge hidden>Last Seen</span>
          <div class="schematic-annotation-info" role="status" aria-label="Annotation info">
            <dl class="schematic-annotation-details" data-schematic-annotation-info hidden>
              <div data-annotation-info-field="label"><dt>Label</dt> <dd></dd></div>
              <div data-annotation-info-field="category"><dt>Category</dt> <dd></dd></div>
              <div data-annotation-info-field="area"><dt>Area</dt> <dd></dd></div>
              <div data-annotation-info-field="secondary_area"><dt>Secondary Area</dt> <dd></dd></div>
              <div data-annotation-info-field="kind"><dt>Shape</dt> <dd></dd></div>
              <div data-annotation-info-field="last_seen"><dt>Last Seen</dt> <dd></dd></div>
            </dl>
          </div>
          <p class="schematic-drawing-status" data-schematic-drawing-status role="status" hidden></p>
        </div>
        <?php if ($canUseAnnotationMenu): ?>
          <div class="context-menu schematic-annotation-menu" data-annotation-menu role="menu" aria-label="Annotation actions" hidden>
            <div data-annotation-menu-label></div>
            <?php if ($canAnnotate): ?><button type="button" role="menuitem" data-annotation-edit>Edit annotation</button><?php endif; ?>
            <?php if ($canMarkLastSeen): ?><button type="button" role="menuitem" data-last-seen-action>Set as Last Seen</button><?php endif; ?>
          </div>
        <?php endif; ?>
        <p class="schematic-help" id="schematic-viewer-help" data-schematic-help>Drag to pan. Use +, − and 0 when the drawing is focused.</p>
        <template data-schematic-annotation-state><?= e(json_encode($annotationState, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR)) ?></template>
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
    <dialog class="overlay-dialog small-dialog" data-schematic-drawing-dialog aria-labelledby="schematic-drawing-upload-title">
      <form method="dialog" data-schematic-drawing-form>
        <header class="dialog-head">
          <h2 id="schematic-drawing-upload-title" data-schematic-drawing-upload-title>Add drawing</h2>
          <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body schematic-form-fields">
          <label class="stacked-field" data-schematic-drawing-destination><span>Add to</span>
            <select data-schematic-drawing-target>
              <?php if ($set !== null): ?><option value="current"><?= e($set['name']) ?></option><?php endif; ?>
              <option value="new">New schematic set</option>
            </select>
          </label>
          <label class="stacked-field" data-schematic-drawing-set-name hidden><span>School or site name</span>
            <input type="text" name="set_name" maxlength="150">
          </label>
          <label class="stacked-field"><span>Drawing name</span><input type="text" name="name" maxlength="180" required></label>
          <label class="stacked-field"><span>Drawing file</span>
            <input type="file" name="drawing" accept=".png,.dxf,image/png,application/dxf" required>
            <small>PNG up to 8 MB or DXF up to 30 MB</small>
          </label>
          <p data-schematic-drawing-replace-note hidden>Existing annotations keep their positions relative to the drawing.</p>
          <p data-schematic-drawing-upload-status role="status" hidden></p>
        </div>
        <footer class="dialog-foot">
          <span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button>
          <button class="button primary" type="submit">Add drawing</button>
        </footer>
      </form>
    </dialog>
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

  <?php if ($canAnnotate && $set !== null): ?>
    <dialog class="overlay-dialog small-dialog" data-schematic-annotation-dialog aria-labelledby="schematic-annotation-title">
      <form method="dialog" data-schematic-annotation-form>
        <header class="dialog-head">
          <h2 id="schematic-annotation-title">Edit annotation</h2>
          <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body schematic-form-fields">
          <label class="stacked-field"><span>Label</span><input type="text" name="label" maxlength="120" autocomplete="off"></label>
          <label class="stacked-field"><span>Category</span><select name="category_id"><option value="">Uncategorised</option></select></label>
          <label class="stacked-field"><span>Area</span><input type="text" name="area" maxlength="120" autocomplete="off"></label>
          <label class="stacked-field"><span>Secondary Area</span><input type="text" name="secondary_area" maxlength="120" autocomplete="off"></label>
          <label class="stacked-field"><span>Colour</span><input type="color" name="colour" value="#d97706" aria-label="Annotation colour"></label>
          <label class="stacked-field"><span>Opacity (%)</span><input type="number" name="opacity" min="0" max="100" step="1" value="65" required></label>
          <label class="stacked-field"><span>Border thickness (pixels)</span><input type="number" name="border_width" min="0.5" max="20" step="0.5" value="3" required></label>
          <p class="is-error" data-schematic-annotation-error role="alert" hidden></p>
        </div>
        <footer class="dialog-foot">
          <span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button>
          <button class="button primary" type="submit">Save annotation</button>
        </footer>
      </form>
    </dialog>
    <dialog class="overlay-dialog small-dialog" data-schematic-category-dialog aria-labelledby="schematic-category-title">
      <form method="dialog" data-schematic-category-form>
        <header class="dialog-head">
          <h2 id="schematic-category-title">Annotation categories</h2>
          <button type="button" class="dialog-close" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body schematic-form-fields">
          <p>Categories are shared across the drawings in this set.</p>
          <label class="stacked-field"><span>Category to edit</span><select name="category_id"><option value="">New category</option></select></label>
          <label class="stacked-field"><span>Category name</span><input type="text" name="name" maxlength="80" autocomplete="off" required></label>
          <p class="is-error" data-schematic-category-error role="alert" hidden></p>
        </div>
        <footer class="dialog-foot schematic-category-footer">
          <button class="button ghost danger-text" type="button" data-schematic-category-delete hidden>Delete category</button>
          <button class="button primary" type="submit">Save category</button>
        </footer>
      </form>
    </dialog>
  <?php endif; ?>
</div>
