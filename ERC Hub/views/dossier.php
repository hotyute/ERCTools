<?php
use ERCHub\HubIcon;
use ERCHub\DossierFields;

$section = $dossier['section'];
$query = $dossier['query'];
$archive = $section === 'archive';
$types = $dossier['types'];
$path = $dossier['path'];
$parent = $dossier['current'];
$parentId = $parent === null ? null : (int) $parent['id'];
$sections = $dossier['sections'];
if (!$canManageDossier) {
    unset($sections['archive']);
}
$sectionIcons = ['all' => 'folder-open', 'archive' => 'tray'] + array_column($types, 'icon_name', 'type_key');
$searchScope = $parent === null ? strtolower($sections[$section]) : 'this branch';
$dossierLink = static function (string $section, string $query = '', int $page = 1, ?int $parent = null): string {
    $parameters = [];
    if ($section !== 'all') $parameters['section'] = $section;
    if ($query !== '') $parameters['q'] = $query;
    if ($page > 1) $parameters['page'] = $page;
    if ($parent !== null) $parameters['parent'] = $parent;
    return hub_url('/tools/dossier' . ($parameters ? '?' . http_build_query($parameters) : ''));
};
$renderTabs = static function (array $records, string $label, ?int $active = null) use ($dossierLink, $archive): void {
    if (!$records) return;
    $items = [];
    foreach ($records as $record) {
        $items[(int) $record['id']] = ['label' => $record['title'], 'href' => $dossierLink($archive ? 'archive' : 'all', parent: (int) $record['id'])];
    }
    $sectionTabs = ['current' => $active, 'label' => $label, 'items' => $items];
    require __DIR__ . '/_section-tabs.php';
};
$renderValues = static function (array $fields): void {
    if (!$fields) return; ?>
    <dl class="dossier-values">
      <?php foreach ($fields as $field): ?>
        <div>
          <dt><?= e($field['label']) ?></dt>
          <?php $value = $field['value']; ?>
          <dd><?php if ($field['type'] === 'url'): ?>
                <a href="<?= e($value) ?>" target="_blank" rel="noopener noreferrer"><?= e($value) ?></a>
              <?php elseif (is_bool($value)): ?><?= $value ? 'Yes' : 'No' ?>
              <?php else: ?><?= e($value) ?><?php endif; ?></dd>
        </div>
      <?php endforeach; ?>
    </dl>
<?php };
$renderActions = static function (array $entry) use ($canWriteDossier, $canManageDossier, $archive): void { ?>
    <?php if ($canWriteDossier && !$archive): ?>
      <button type="button" class="dossier-action" data-dossier-edit="<?= e(json_encode($entry, JSON_THROW_ON_ERROR)) ?>"
              aria-label="Edit <?= e($entry['title']) ?>">
        <?= HubIcon::svg('pencil-simple') ?> Edit
      </button>
    <?php endif; ?>
    <?php if ($canManageDossier && (!$archive || !empty($entry['can_restore']))): ?>
      <button type="button" class="dossier-action" data-dossier-move="<?= $archive ? 'restore' : 'archive' ?>"
              data-entry-id="<?= e($entry['id']) ?>" data-version="<?= e($entry['version']) ?>"
              aria-label="<?= $archive ? 'Restore' : 'Archive' ?> <?= e($entry['title']) ?>">
        <?= HubIcon::svg($archive ? 'arrow-counter-clockwise' : 'tray') ?> <?= $archive ? 'Restore' : 'Archive' ?>
      </button>
    <?php endif; ?>
<?php };
?>
<div class="page-content dossier-page" data-dossier data-section="<?= e($section) ?>"
     data-parent-id="<?= e($parentId ?? '') ?>" data-parent-title="<?= e($parent['title'] ?? '') ?>"
     data-up-id="<?= e($parent['parent_id'] ?? '') ?>" data-url="<?= e($dossierLink('all')) ?>">
  <section class="dossier-folder" aria-labelledby="dossier-title">
    <aside class="dossier-cover">
      <header class="dossier-cover-label">
        <span class="dossier-cover-mark" aria-hidden="true"><?= HubIcon::module('dossier') ?></span>
        <h2 id="dossier-title">Dossier</h2>
        <p>Shared reference files</p>
      </header>
      <nav class="dossier-tabs" aria-label="Dossier sections">
        <?php foreach ($sections as $key => $label): ?>
          <a href="<?= e($dossierLink($key, $key === 'archive' || $archive ? '' : $query)) ?>"
             class="dossier-tab dossier-tab--<?= e($key) ?>" <?= $key === $section ? 'aria-current="page"' : '' ?>>
            <span aria-hidden="true"><?= HubIcon::svg($sectionIcons[$key]) ?></span>
            <?= e($label) ?>
          </a>
        <?php endforeach; ?>
      </nav>
    </aside>

    <section class="dossier-paper" aria-labelledby="dossier-section-title">
      <div class="dossier-fastener" aria-hidden="true"></div>
      <?php if ($parent !== null): ?>
        <nav class="dossier-path" aria-label="Dossier filing path">
          <ol>
            <li><a href="<?= e($dossierLink($archive ? 'archive' : 'all')) ?>"><?= $archive ? 'Archive' : 'All entries' ?></a></li>
            <?php $ancestorSection = 'all'; ?>
            <?php foreach (array_slice($path, 0, -1) as $ancestor): ?>
              <?php if ($ancestor['archived_at'] !== null) $ancestorSection = 'archive'; ?>
              <li><a href="<?= e($dossierLink($ancestorSection, parent: (int) $ancestor['id'])) ?>"><?= e($ancestor['title']) ?></a></li>
            <?php endforeach; ?>
            <li aria-current="location"><?= e($parent['title']) ?></li>
          </ol>
        </nav>
        <?php if ($dossier['siblings'] !== []): ?>
          <div class="dossier-file-tabs" data-dossier-file-tabs>
            <?php $renderTabs($dossier['siblings'], $parent['parent_title'] === null ? 'Dossier files' : 'Tabs in ' . $parent['parent_title'], $parentId); ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>
      <header class="dossier-paper-head">
        <h3 id="dossier-section-title"><?= e($parent['title'] ?? $sections[$section]) ?></h3>
        <div class="dossier-paper-actions">
          <?php if ($canManageDossier): ?>
            <button class="button ghost dossier-types-button" type="button" data-dossier-types>
              <?= HubIcon::svg('text-aa') ?> Entry types
            </button>
          <?php endif; ?>
          <?php if ($parent !== null): ?><?php $renderActions($parent); ?><?php endif; ?>
          <?php if ($parent === null && $canWriteDossier && !$archive): ?>
            <button class="button primary dossier-add" type="button" data-dossier-new="entry">
              <span class="dossier-plus" aria-hidden="true">+</span> Add entry
            </button>
          <?php endif; ?>
        </div>
      </header>
      <?php if ($parent !== null): ?>
        <?php if ($parent['expansion'] !== null || $parent['body'] !== '' || $parent['fields'] !== []): ?>
          <section class="dossier-parent-copy" aria-label="Entry details">
            <?php if ($parent['expansion'] !== null): ?><strong><?= e($parent['expansion']) ?></strong><?php endif; ?>
            <?php if ($parent['body'] !== ''): ?><div class="dossier-entry-copy"><?= e($parent['body']) ?></div><?php endif; ?>
            <?php $renderValues($parent['fields']); ?>
          </section>
        <?php endif; ?>
        <?php if ($dossier['tabs'] !== [] || ($canWriteDossier && !$archive)): ?>
          <section class="dossier-child-tabs" aria-labelledby="dossier-child-tabs-title">
            <div class="dossier-child-tabs-head">
              <h4 id="dossier-child-tabs-title">Tabs</h4>
              <?php if ($canWriteDossier && !$archive): ?>
                <button class="button ghost small dossier-add-tab" type="button" data-dossier-new="tab"><span class="dossier-plus" aria-hidden="true">+</span> Add tab</button>
              <?php endif; ?>
            </div>
            <?php if ($dossier['tabs'] !== []): ?>
              <div class="dossier-file-tabs"><?php $renderTabs($dossier['tabs'], 'Tabs in ' . $parent['title']); ?></div>
            <?php endif; ?>
          </section>
        <?php endif; ?>
        <?php if ($dossier['total'] > 0 || ($canWriteDossier && !$archive)): ?>
          <div class="dossier-entries-head">
            <h4>Entries</h4>
            <?php if ($canWriteDossier && !$archive): ?>
              <button class="button primary small dossier-add" type="button" data-dossier-new="entry">
                <span class="dossier-plus" aria-hidden="true">+</span> Add entry
              </button>
            <?php endif; ?>
          </div>
        <?php endif; ?>
      <?php endif; ?>

      <?php if ($parent === null || $dossier['tabs'] !== [] || $dossier['total'] > 0 || $query !== ''): ?>
      <form class="dossier-search" action="<?= e($dossierLink('all')) ?>" method="get" role="search" aria-label="Search this section">
        <?php if ($section !== 'all'): ?><input type="hidden" name="section" value="<?= e($section) ?>"><?php endif; ?>
        <?php if ($parentId !== null): ?><input type="hidden" name="parent" value="<?= e($parentId) ?>"><?php endif; ?>
        <label class="dossier-search-field">
          <span aria-hidden="true"><?= HubIcon::svg('magnifying-glass') ?></span>
          <span class="sr-only">Search <?= e($searchScope) ?></span>
          <input type="search" name="q" value="<?= e($query) ?>" maxlength="160" placeholder="Search <?= e($searchScope) ?>">
        </label>
        <button class="button ghost dossier-search-submit" type="submit">Search</button>
        <?php if ($query !== ''): ?><a class="dossier-clear" href="<?= e($dossierLink($section, parent: $parentId)) ?>">Clear</a><?php endif; ?>
      </form>
      <?php endif; ?>
      <p class="dossier-error" role="alert" data-dossier-error hidden></p>

      <?php if ($dossier['entries'] === []): ?>
        <?php if ($parent === null || $query !== ''): ?>
          <div class="dossier-empty">
            <span class="dossier-empty-icon" aria-hidden="true"><?= HubIcon::svg($sectionIcons[$section]) ?></span>
            <p><?= e($query !== '' ? 'No matching entries.' : ($archive ? 'The archive is empty.' : 'Nothing has been filed in this section yet.')) ?></p>
          </div>
        <?php elseif ($canWriteDossier && !$archive): ?>
          <p class="dossier-result-count">No entries filed here yet.</p>
        <?php endif; ?>
      <?php else: ?>
        <p class="dossier-result-count"><?= e(number_format($dossier['total'])) ?> <?= $dossier['total'] === 1 ? 'entry' : 'entries' ?></p>
        <div class="dossier-register">
          <?php foreach ($dossier['entries'] as $entry): ?>
            <?php
            $abbreviation = $entry['entry_type'] === 'abbreviation';
            $hasDetails = $entry['body'] !== '' || $entry['fields'] !== [];
            $headingTag = $hasDetails ? 'summary' : 'div';
            $entryParent = $entry['parent_id'] !== null ? (int) $entry['parent_id'] : null;
            $showParent = $entryParent !== null && $entryParent !== $parentId;
            $parentSection = $entry['parent_is_live'] ? 'all' : 'archive';
            ?>
            <article class="dossier-record" id="dossier-entry-<?= e($entry['id']) ?>">
              <div class="dossier-record-main">
                <?php if ($hasDetails): ?><details <?= $query !== '' ? 'open' : '' ?>><?php endif; ?>
                <<?= $headingTag ?> class="dossier-record-heading">
                  <?php if ($abbreviation): ?>
                    <span class="dossier-term"><?= e($entry['title']) ?></span>
                    <span class="dossier-expansion"><?= e($entry['expansion']) ?></span>
                  <?php else: ?>
                    <span class="dossier-note-icon" aria-hidden="true"><?= HubIcon::svg($types[$entry['entry_type']]['icon_name'] ?? 'file-text') ?></span>
                    <span class="dossier-note-title"><?= e($entry['title']) ?></span>
                  <?php endif; ?>
                  <?php if ($hasDetails): ?><span class="dossier-note-toggle" aria-hidden="true"><?= HubIcon::svg('caret-down') ?></span><?php endif; ?>
                </<?= $headingTag ?>>
                <?php if ($hasDetails): ?>
                  <?php if ($entry['body'] !== ''): ?><div class="dossier-entry-copy"><?= e($entry['body']) ?></div><?php endif; ?>
                  <?php $renderValues($entry['fields']); ?>
                  </details>
                <?php endif; ?>
                  <div class="dossier-record-links">
                    <a href="<?= e($dossierLink($archive ? 'archive' : 'all', parent: (int) $entry['id'])) ?>"
                       aria-label="Open <?= e($entry['title']) ?>">
                      <?= HubIcon::svg('folder-open') ?> Open
                    </a>
                    <?php if ((int) $entry['child_count'] > 0): ?>
                      <span><?= e($entry['child_count']) ?> <?= (int) $entry['child_count'] === 1 ? 'item' : 'items' ?></span>
                    <?php endif; ?>
                    <?php if ($showParent): ?>
                      <a href="<?= e($dossierLink($parentSection, parent: $entryParent)) ?>">Filed under <?= e($entry['parent_title']) ?></a>
                    <?php endif; ?>
                  </div>
              </div>
              <?php if (($canWriteDossier && !$archive) || ($canManageDossier && !empty($entry['can_restore']))): ?>
                <div class="dossier-record-actions">
                  <?php $renderActions($entry); ?>
                </div>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>

      <?php if ($dossier['pages'] > 1): ?>
        <nav class="dossier-pagination" aria-label="Dossier results pages">
          <?php if ($dossier['page'] > 1): ?>
            <a class="button ghost small" href="<?= e($dossierLink($section, $query, $dossier['page'] - 1, $parentId)) ?>"><?= HubIcon::svg('caret-left') ?> Previous</a>
          <?php endif; ?>
          <span>Page <?= e($dossier['page']) ?> of <?= e($dossier['pages']) ?></span>
          <?php if ($dossier['page'] < $dossier['pages']): ?>
            <a class="button ghost small" href="<?= e($dossierLink($section, $query, $dossier['page'] + 1, $parentId)) ?>">Next <?= HubIcon::svg('caret-right') ?></a>
          <?php endif; ?>
        </nav>
      <?php endif; ?>
    </section>
  </section>

  <?php if ($canWriteDossier): ?>
    <script type="application/json" data-dossier-type-data><?= json_encode($types, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <dialog class="overlay-dialog dossier-dialog" aria-labelledby="dossier-editor-title" data-dossier-dialog>
      <form method="dialog" data-dossier-form>
        <header class="dialog-head">
          <div><h2 id="dossier-editor-title">Add entry</h2></div>
          <button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body">
          <p class="dossier-editor-context" data-dossier-parent-note hidden></p>
          <input type="hidden" name="parent_id">
          <label class="stacked-field"><span id="dossier-entry-type-label">Entry type</span>
            <select name="entry_type" aria-labelledby="dossier-entry-type-label">
              <?php foreach ($types as $key => $type): ?>
                <option value="<?= e($key) ?>"><?= e($type['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label class="dossier-placement" data-dossier-placement hidden>
            <input type="checkbox" name="is_tab" disabled> Show as a tab
          </label>
          <label class="stacked-field"><span data-dossier-title-label>Abbreviation</span>
            <input name="title" maxlength="40" required>
          </label>
          <label class="stacked-field" data-dossier-expansion><span>Meaning</span>
            <input name="expansion" maxlength="200" required>
          </label>
          <label class="stacked-field" data-dossier-body><span data-dossier-body-label>Notes <em>Optional</em></span>
            <textarea name="body" rows="6" maxlength="8000"></textarea>
          </label>
          <div class="dossier-custom-fields" data-dossier-custom-fields></div>
          <p class="dossier-error" role="alert" data-dossier-form-error hidden></p>
        </div>
        <footer class="dialog-foot">
          <?php if ($canManageDossier): ?>
            <button class="button ghost dossier-delete" type="button" data-dossier-delete-entry hidden><?= HubIcon::svg('trash') ?> Delete</button>
          <?php endif; ?>
          <button class="button ghost" type="button" data-dialog-close>Cancel</button>
          <button class="button primary" type="submit">Save entry</button>
        </footer>
      </form>
    </dialog>
  <?php endif; ?>

  <?php if ($canManageDossier): ?>
    <dialog class="overlay-dialog dossier-dialog" aria-labelledby="dossier-type-title" data-dossier-type-dialog>
      <form method="dialog" data-dossier-type-form>
        <header class="dialog-head">
          <div><h2 id="dossier-type-title">Entry types</h2></div>
          <button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body">
          <ul class="dossier-type-list" data-dossier-type-list>
            <?php foreach ($types as $key => $type): ?>
              <li>
                <span class="dossier-type-icon" aria-hidden="true"><?= HubIcon::svg($type['icon_name']) ?></span>
                <span><?= e($type['name']) ?></span>
                <?php if (str_starts_with($key, 'custom-')): ?>
                  <button type="button" class="dossier-action" data-dossier-edit-type="<?= e(json_encode($type, JSON_THROW_ON_ERROR)) ?>"
                          aria-label="Edit entry type <?= e($type['name']) ?>">
                    <?= HubIcon::svg('pencil-simple') ?> Edit
                  </button>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
          <div class="dossier-type-editor" data-dossier-type-editor hidden>
            <label class="stacked-field"><span>Type name</span><input name="name" maxlength="64"></label>
            <div data-dossier-icon-picker></div>
            <label class="stacked-field"><span>Title field label</span>
              <input name="title_label" maxlength="64" placeholder="Title">
            </label>
            <fieldset class="dossier-field-builder">
              <legend>Fields</legend>
              <div class="dossier-field-list" data-dossier-field-list></div>
              <button class="button ghost small dossier-add-tab" type="button" data-dossier-add-field>
                <span class="dossier-plus" aria-hidden="true">+</span> Add field
              </button>
            </fieldset>
            <p class="dossier-error" role="alert" data-dossier-type-error hidden></p>
          </div>
        </div>
        <footer class="dialog-foot">
          <button class="button ghost dossier-delete" type="button" data-dossier-delete-type hidden><?= HubIcon::svg('trash') ?> Delete</button>
          <button class="button ghost" type="button" data-dialog-close data-dossier-type-list-action>Close</button>
          <button class="button primary" type="button" data-dossier-new-type data-dossier-type-list-action><span class="dossier-plus" aria-hidden="true">+</span> New entry type</button>
          <button class="button ghost" type="button" data-dossier-type-back data-dossier-type-edit-action hidden>Back</button>
          <button class="button primary" type="submit" data-dossier-type-edit-action hidden>Save entry type</button>
        </footer>
      </form>
    </dialog>
    <template data-dossier-field-template data-max-fields="<?= DossierFields::MAX_FIELDS ?>">
      <fieldset class="dossier-field-row" data-dossier-field-row>
        <legend class="sr-only" data-dossier-field-legend>Field</legend>
        <div class="dossier-field-row-main">
          <label class="stacked-field"><span>Label</span><input data-dossier-field-label maxlength="64" required></label>
          <label class="stacked-field"><span>Input type</span>
            <select data-dossier-field-type>
              <?php foreach (DossierFields::INPUT_TYPES as $type => $label): ?>
                <option value="<?= e($type) ?>"><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        </div>
        <label class="stacked-field" data-dossier-choice-group hidden><span>Choices (one per line)</span>
          <textarea rows="3" data-dossier-choices disabled></textarea>
        </label>
        <div class="dossier-field-row-actions">
          <label class="dossier-required"><input type="checkbox" data-dossier-required> Required</label>
          <div>
            <button class="dossier-action" type="button" data-dossier-field-move="-1" aria-label="Move field up" title="Move field up"><?= HubIcon::svg('caret-down') ?></button>
            <button class="dossier-action" type="button" data-dossier-field-move="1" aria-label="Move field down" title="Move field down"><?= HubIcon::svg('caret-down') ?></button>
            <button class="dossier-action dossier-remove-field" type="button" data-dossier-remove-field aria-label="Remove field" title="Remove field"><?= HubIcon::svg('trash') ?></button>
          </div>
        </div>
      </fieldset>
    </template>
  <?php endif; ?>
</div>
