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
$dossierId = $dossier['dossier_id'];
$onShelf = $dossierShelf !== null;
$inGeneral = $dossierId === null && !$archive && ($dossierGeneral || $parent !== null);
$index = $archive ? 'archive' : 'all';
$sections = array_replace($dossier['sections'], ['all' => 'Loose papers', 'section' => 'Tabs']);
$canFile = $canWriteDossier && !$archive;
$contextTitle = $parent['title'] ?? match (true) {
    $query !== '' => 'Search results',
    $inGeneral && $section === 'all' => 'General',
    default => $sections[$section],
};
$hasOwnPaper = $parent !== null && !$parent['is_dossier']
    && (!$parent['is_file'] || $parent['expansion'] !== null || $parent['body'] !== '' || $parent['fields'] !== []);
$directPaper = $hasOwnPaper && !$parent['is_file'] && $query === '' && !$dossier['tabs'] && !$dossier['entries'];

$dossierLink = static function (string $section = 'all', string $query = '', int $page = 1, ?int $parent = null, bool $general = false): string {
    $parameters = [];
    if ($general && $parent === null) $parameters['view'] = 'general';
    if ($section !== 'all') $parameters['section'] = $section;
    if ($query !== '') $parameters['q'] = $query;
    if ($page > 1) $parameters['page'] = $page;
    if ($parent !== null) $parameters['parent'] = $parent;
    return hub_url('/tools/dossier' . ($parameters ? '?' . http_build_query($parameters) : ''));
};
$renderTab = static function (string $label, string $url, string $current = '', bool $cover = false): void { ?>
    <a class="dossier-tab<?= $cover ? ' dossier-tab--cover' : '' ?>" href="<?= e($url) ?>" data-dossier-link
       <?= $current !== '' ? 'aria-current="' . e($current) . '"' : '' ?>>
      <?php if ($cover): ?><?= HubIcon::svg('folder-open') ?><?php endif; ?>
      <span><?= e($label) ?></span>
    </a>
<?php };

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

$renderActions = static function (array $entry, bool $compact = false) use ($canWriteDossier, $canManageDossier, $archive): void {
    $class = $compact ? 'dossier-action dossier-action--icon' : 'dossier-action';
    $kind = $entry['is_dossier'] ? 'dossier' : ($entry['is_file'] ? 'tab' : 'paper');
    $move = $archive ? 'Restore' : 'Archive'; ?>
    <?php if ($canWriteDossier && !$archive): ?>
      <button type="button" class="<?= $class ?>" data-dossier-edit="<?= e(json_encode($entry, JSON_THROW_ON_ERROR)) ?>"
              aria-label="Edit <?= e($entry['title']) ?>" title="Edit <?= e($entry['title']) ?>">
        <?= HubIcon::svg('pencil-simple') ?><?php if (!$compact): ?> Edit<?php endif; ?>
      </button>
    <?php endif; ?>
    <?php if ($canManageDossier && (!$archive || !empty($entry['can_restore']))): ?>
      <button type="button" class="<?= $class ?>" data-dossier-move="<?= strtolower($move) ?>"
              data-entry-id="<?= e($entry['id']) ?>" data-version="<?= e($entry['version']) ?>"
              data-entry-parent="<?= e($entry['parent_id'] ?? '') ?>" data-entry-kind="<?= $kind ?>"
              aria-label="<?= $move ?> <?= e($entry['title']) ?>" title="<?= $move ?> <?= e($entry['title']) ?>">
        <?= HubIcon::svg($archive ? 'arrow-counter-clockwise' : 'tray') ?><?php if (!$compact): ?> <?= $move ?><?php endif; ?>
      </button>
    <?php endif; ?>
<?php };

$paperType = static function (array $entry) use ($types): array {
    return $entry['entry_type'] === 'section' ? ['name' => 'Tab note', 'icon_name' => 'file-text'] : $types[$entry['entry_type']];
};
$renderPaper = static function (array $entry, bool $inReader, bool $showContents = false) use (
    $archive, $index, $dossierLink, $renderValues, $renderActions, $paperType
): void {
    $type = $paperType($entry); ?>
    <article class="dossier-paper-content">
      <header class="dossier-paper-heading">
        <span class="dossier-paper-type"><?= HubIcon::svg($type['icon_name']) ?> <?= e($type['name']) ?></span>
        <?php if ($inReader): ?><h2 id="dossier-reader-title"><?= e($entry['title']) ?></h2>
        <?php else: ?><h3><?= e($entry['title']) ?></h3><?php endif; ?>
        <p class="dossier-paper-filing">
          <?= $archive ? 'Archive' : ($entry['parent_title'] === null ? 'Loose papers' : 'Filed in ' . e($entry['parent_title'])) ?>
        </p>
      </header>
      <?php if ($entry['expansion'] !== null): ?><p class="dossier-paper-meaning"><?= e($entry['expansion']) ?></p><?php endif; ?>
      <?php if ($entry['body'] !== ''): ?><div class="dossier-paper-copy"><?= e($entry['body']) ?></div><?php endif; ?>
      <?php $renderValues($entry['fields']); ?>
      <?php if ($inReader): ?>
        <footer class="dossier-paper-foot">
          <?php if ($showContents): ?>
            <a class="dossier-action" href="<?= e($dossierLink($index, parent: (int) $entry['id'])) ?>" data-dossier-link>
              <?= HubIcon::svg('folder-open') ?> Open contained files
            </a>
          <?php endif; ?>
          <?php $renderActions($entry); ?>
        </footer>
      <?php endif; ?>
    </article>
<?php };
$rootLink = $dossierLink($index, parent: $archive ? null : $dossierId, general: $inGeneral);
$rootTitle = $archive ? 'Archive' : ($dossierId === null ? 'Loose papers' : 'Papers');
$topTab = $path[$dossierId === null ? 0 : 1]['id'] ?? null;
$paperCards = $dossier['entries'];
if ($hasOwnPaper && !$directPaper && $query === '') {
    array_unshift($paperCards, $parent + ['tab_note' => true]);
}
?>
<div class="page-content dossier-page" data-dossier data-url="<?= e($dossierLink()) ?>">
  <div class="dossier-workspace" data-dossier-workspace data-section="<?= e($section) ?>"
       data-parent-id="<?= e($parentId ?? '') ?>" data-parent-title="<?= e($parent['title'] ?? '') ?>"
       data-up-id="<?= e($parent['parent_id'] ?? '') ?>">
    <div class="dossier-toolbar">
      <?php if (!$onShelf): ?>
        <a class="dossier-action dossier-shelf-back" href="<?= e($dossierLink()) ?>" data-dossier-link>
          <?= HubIcon::svg('arrow-left') ?> All dossiers
        </a>
      <?php endif; ?>
      <form class="dossier-search" action="<?= e($dossierLink()) ?>" method="get" role="search" aria-label="Find in Dossiers">
        <?php if ($parentId !== null): ?><input type="hidden" name="parent" value="<?= e($parentId) ?>"><?php endif; ?>
        <?php if ($inGeneral && $parentId === null): ?><input type="hidden" name="view" value="general"><?php endif; ?>
        <?php if ($archive || $parentId !== null): ?>
          <?php if ($section !== 'all'): ?><input type="hidden" name="section" value="<?= e($section) ?>"><?php endif; ?>
        <?php endif; ?>
        <label class="dossier-search-field">
          <?= HubIcon::svg('magnifying-glass') ?>
          <?php $searchLabel = match (true) {
              $archive => 'Search archive',
              !empty($parent['is_dossier']) => 'Search this dossier',
              $parent !== null => 'Search this tab',
              $inGeneral => 'Search General',
              default => 'Search all dossiers',
          }; ?>
          <span class="sr-only"><?= $searchLabel ?></span>
          <input type="search" name="q" value="<?= e($query) ?>" maxlength="160" placeholder="<?= $searchLabel ?>">
        </label>
        <?php if (!$archive && !$onShelf && $parentId === null): ?>
          <label class="dossier-filter">
            <span class="sr-only">Filter by paper type</span>
            <select name="section" aria-label="Filter by paper type">
              <?php foreach ($sections as $key => $label): ?>
                <?php if ($key === 'archive') continue; ?>
                <option value="<?= e($key) ?>" <?= $section === $key ? 'selected' : '' ?>><?= e($key === 'all' ? 'All types' : $label) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        <?php endif; ?>
        <button class="dossier-search-submit" type="submit">Search</button>
      </form>
      <?php if ($canManageDossier): ?>
        <div class="dossier-tools">
          <button class="dossier-action" type="button" data-dossier-types><?= HubIcon::svg('text-aa') ?> Paper types</button>
          <?php if (!$archive): ?>
            <a class="dossier-action" href="<?= e($dossierLink('archive')) ?>" data-dossier-link><?= HubIcon::svg('tray') ?> Archive</a>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>

    <?php if ($onShelf): ?>
      <section class="dossier-shelf" aria-labelledby="dossier-location-title">
        <header class="dossier-pocket-head">
          <div class="dossier-location-heading"><h2 id="dossier-location-title" data-dossier-heading tabindex="-1">Dossiers</h2></div>
          <?php if ($canFile): ?>
            <div class="dossier-create">
              <button class="dossier-create-primary" type="button" data-dossier-new="dossier"><span class="dossier-plus" aria-hidden="true">+</span> New dossier</button>
            </div>
          <?php endif; ?>
        </header>
        <ul class="dossier-shelf-grid">
          <?php $shelfFolders = [['id' => null, 'title' => 'General', 'body' => 'Default dossier'], ...$dossierShelf]; ?>
          <?php foreach ($shelfFolders as $folder): ?>
            <?php $folderId = $folder['id'] === null ? null : (int) $folder['id']; ?>
            <li class="dossier-shelf-slot">
              <a class="dossier-shelf-folder" href="<?= e($dossierLink(parent: $folderId, general: $folderId === null)) ?>"
                 data-dossier-link aria-label="Open <?= e($folder['title']) ?>">
                <span class="dossier-shelf-icon" aria-hidden="true"><?= HubIcon::svg('folder-open') ?></span>
                <strong><?= e($folder['title']) ?></strong>
                <?php if ($folder['body'] !== ''): ?>
                  <span class="dossier-shelf-description"><?= e(mb_strimwidth($folder['body'], 0, 180, '…')) ?></span>
                <?php endif; ?>
                <span class="dossier-shelf-arrow" aria-hidden="true"><?= HubIcon::svg('arrow-right') ?></span>
              </a>
            </li>
          <?php endforeach; ?>
        </ul>
      </section>
    <?php else: ?>
    <section class="dossier-folder<?= $archive ? ' dossier-folder--archive' : '' ?>" aria-labelledby="dossier-location-title">
      <?php if ($archive || $parent !== null || $inGeneral): ?>
      <nav class="dossier-tab-rail" aria-label="<?= $archive ? 'Archive' : 'Dossier tabs' ?>" data-dossier-tab-rail>
        <?php $renderTab($rootTitle, $rootLink, $parentId === ($archive ? null : $dossierId) && $query === '' && $section === $index ? 'page' : '', true); ?>
        <?php foreach ($dossier['root_tabs'] as $tab): ?>
          <?php
          $tabId = (int) $tab['id'];
          $active = $topTab !== null && (int) $topTab === $tabId;
          $renderTab($tab['title'], $dossierLink(parent: $tabId), $active ? ($parentId === $tabId ? 'page' : 'location') : '');
          ?>
        <?php endforeach; ?>
      </nav>
      <?php endif; ?>

      <div class="dossier-pocket">
        <?php if ($parent !== null && ($archive || $inGeneral || $parentId !== $dossierId)): ?>
          <nav class="dossier-path" aria-label="Dossier filing path">
            <ol>
              <?php if ($archive || $inGeneral): ?>
                <li><a href="<?= e($rootLink) ?>" data-dossier-link><?= $archive ? 'Archive' : 'General' ?></a></li>
              <?php endif; ?>
              <?php $ancestorSection = 'all'; ?>
              <?php foreach (array_slice($path, 0, -1) as $ancestor): ?>
                <?php if ($ancestor['archived_at'] !== null) $ancestorSection = 'archive'; ?>
                <li><a href="<?= e($dossierLink($ancestorSection, parent: (int) $ancestor['id'])) ?>" data-dossier-link><?= e($ancestor['title']) ?></a></li>
              <?php endforeach; ?>
            </ol>
          </nav>
        <?php endif; ?>
        <header class="dossier-pocket-head">
          <div class="dossier-location">
            <div class="dossier-location-heading">
              <h2 id="dossier-location-title" data-dossier-heading tabindex="-1"><?= e($contextTitle) ?></h2>
              <?php if ($parent !== null): ?><?php $renderActions($parent, true); ?><?php endif; ?>
            </div>
            <?php if ($query !== ''): ?>
              <div class="dossier-search-context">
                <span><?= e($dossier['total']) ?> <?= $dossier['total'] === 1 ? 'result' : 'results' ?> for “<?= e($query) ?>”</span>
                <a href="<?= e($dossierLink($section, parent: $parentId, general: $inGeneral)) ?>" data-dossier-link>Clear search</a>
              </div>
            <?php endif; ?>
            <?php if (!empty($parent['is_dossier']) && $parent['body'] !== '' && $query === ''): ?>
              <p class="dossier-folder-description"><?= e($parent['body']) ?></p>
            <?php endif; ?>
          </div>
          <?php if ($canFile): ?>
            <div class="dossier-create">
              <button class="dossier-new-tab" type="button" data-dossier-new="tab"><span class="dossier-plus" aria-hidden="true">+</span> New tab</button>
              <button class="dossier-create-primary" type="button" data-dossier-new="paper"><span class="dossier-plus" aria-hidden="true">+</span> New paper</button>
            </div>
          <?php endif; ?>
        </header>

        <?php if ($dossier['tabs'] !== [] && ($archive || $parentId !== $dossierId)): ?>
          <nav class="dossier-inner-tabs" aria-label="Tabs in <?= e($parent['title']) ?>" data-dossier-tab-rail>
            <?php foreach ($dossier['tabs'] as $tab): ?>
              <?php $renderTab($tab['title'], $dossierLink($index, parent: (int) $tab['id'])); ?>
            <?php endforeach; ?>
          </nav>
        <?php endif; ?>

        <p class="dossier-error" role="alert" data-dossier-error hidden></p>
        <?php if ($directPaper): ?>
          <div class="dossier-direct-sheet" id="dossier-entry-<?= e($parentId) ?>"><?php $renderPaper($parent, false); ?></div>
        <?php elseif ($paperCards === []): ?>
          <div class="dossier-empty">
            <span class="dossier-empty-paper" aria-hidden="true"><?= HubIcon::svg($archive ? 'tray' : 'file-text') ?></span>
            <p><?= $query !== '' ? 'Nothing matched your search.' : ($archive ? 'Nothing filed here.' : 'No papers filed here yet.') ?></p>
          </div>
        <?php else: ?>
          <ul class="dossier-paper-grid" data-dossier-papers>
            <?php foreach ($paperCards as $position => $entry): ?>
              <?php
              $id = (int) $entry['id'];
              $tabNote = isset($entry['tab_note']);
              $file = !$tabNote && ($entry['is_file'] || $entry['is_dossier']);
              $kind = $entry['is_dossier'] ? 'Dossier' : 'Tab';
              $type = $paperType($entry);
              $cover = $entry['expansion'] ?? $entry['body'];
              if ($cover === '' && $entry['fields'] !== []) {
                  $firstField = reset($entry['fields']);
                  $value = $firstField['value'];
                  $cover = $firstField['label'] . ' · ' . (is_bool($value) ? ($value ? 'Yes' : 'No') : $value);
              }
              $cover = mb_strimwidth(trim(preg_replace('/\s+/u', ' ', $cover) ?? ''), 0, 220, '…');
              $title = $tabNote && $entry['is_file'] ? 'Tab note' : $entry['title'];
              ?>
              <li class="dossier-sheet-slot" id="dossier-entry-<?= e($id) ?>" style="--sheet-order:<?= min($position, 7) ?>">
                <a class="dossier-sheet-preview <?= $file ? 'dossier-file-preview' : 'dossier-paper-preview' ?>"
                   href="<?= e($dossierLink($index, parent: $id)) ?>"
                   <?= $file ? 'data-dossier-link' : 'data-dossier-read="' . e($id) . '" aria-haspopup="dialog"' ?>
                   aria-label="<?= e(($file ? 'Open ' . strtolower($kind) . ': ' : 'Read paper: ') . $title) ?>">
                  <span class="dossier-sheet-type"><?= HubIcon::svg($file ? 'folder-open' : $type['icon_name']) ?> <?= e($file ? $kind : $type['name']) ?></span>
                  <strong class="dossier-sheet-title"><?= e($title) ?></strong>
                  <?php if ($cover !== ''): ?><span class="dossier-sheet-excerpt"><?= e($cover) ?></span><?php endif; ?>
                  <span class="dossier-sheet-base">
                    <?php if ($entry['parent_id'] !== null && (int) $entry['parent_id'] !== $parentId && !$tabNote): ?>
                      <small><?= e($entry['parent_title']) ?></small>
                    <?php endif; ?>
                    <span aria-hidden="true"><?= HubIcon::svg($file ? 'arrow-right' : 'arrow-up-right') ?></span>
                  </span>
                </a>
                <?php if (!$file): ?>
                  <template data-dossier-paper="<?= e($id) ?>">
                    <?php $renderPaper($entry, true, !$tabNote && !empty($entry['child_count'])); ?>
                  </template>
                <?php endif; ?>
              </li>
            <?php endforeach; ?>
          </ul>
        <?php endif; ?>

        <?php if ($dossier['pages'] > 1): ?>
          <nav class="dossier-pagination" aria-label="Dossier results pages">
            <?php if ($dossier['page'] > 1): ?>
              <a class="dossier-action" href="<?= e($dossierLink($section, $query, $dossier['page'] - 1, $parentId, $inGeneral)) ?>" data-dossier-link><?= HubIcon::svg('caret-left') ?> Previous</a>
            <?php endif; ?>
            <span>Page <?= e($dossier['page']) ?> of <?= e($dossier['pages']) ?></span>
            <?php if ($dossier['page'] < $dossier['pages']): ?>
              <a class="dossier-action" href="<?= e($dossierLink($section, $query, $dossier['page'] + 1, $parentId, $inGeneral)) ?>" data-dossier-link>Next <?= HubIcon::svg('caret-right') ?></a>
            <?php endif; ?>
          </nav>
        <?php endif; ?>
      </div>
    </section>
    <?php endif; ?>

    <?php if ($canFile): ?>
      <template data-dossier-filing-options>
        <option value="">General / Loose papers</option>
        <?php foreach ($dossierFilingTabs as $id => $label): ?>
          <option value="<?= e($id) ?>"><?= e($label) ?></option>
        <?php endforeach; ?>
      </template>
    <?php endif; ?>
  </div>

  <dialog class="dossier-reader" aria-labelledby="dossier-reader-title" data-dossier-reader>
    <div class="dossier-reader-sheet" data-dossier-reader-sheet>
      <div class="dossier-reader-top">
        <button class="dossier-action" type="button" data-dossier-return autofocus><?= HubIcon::svg('arrow-bend-up-left') ?> Put back</button>
      </div>
      <div data-dossier-reader-content></div>
      <p class="dossier-error dossier-reader-error" role="alert" data-dossier-reader-error hidden></p>
    </div>
  </dialog>

  <?php if ($canWriteDossier): ?>
    <script type="application/json" data-dossier-type-data><?= json_encode($types, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
    <dialog class="overlay-dialog dossier-dialog dossier-editor" aria-labelledby="dossier-editor-title" data-dossier-dialog>
      <form method="dialog" data-dossier-form>
        <header class="dialog-head">
          <h2 id="dossier-editor-title">New paper</h2>
          <button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body">
          <p class="dossier-editor-context" data-dossier-parent-note hidden></p>
          <input type="hidden" name="parent_id">
          <div class="dossier-editor-details">
            <label class="stacked-field" data-dossier-type-field><span>Paper type</span>
              <select name="entry_type">
                <?php foreach ($types as $key => $type): ?>
                  <?php if ($key === 'section') continue; ?>
                  <option value="<?= e($key) ?>"><?= e($type['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="stacked-field" data-dossier-filing-field><span>File in</span>
              <select name="file_parent_id"></select>
            </label>
          </div>
          <label class="stacked-field"><span data-dossier-title-label>Title</span>
            <input name="title" maxlength="160" required>
          </label>
          <label class="stacked-field" data-dossier-expansion><span>Meaning</span>
            <input name="expansion" maxlength="200">
          </label>
          <label class="stacked-field" data-dossier-body><span data-dossier-body-label>Note</span>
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
          <button class="button primary" type="submit">File paper</button>
        </footer>
      </form>
    </dialog>
  <?php endif; ?>

  <?php if ($canManageDossier): ?>
    <dialog class="overlay-dialog dossier-dialog" aria-labelledby="dossier-type-title" data-dossier-type-dialog>
      <form method="dialog" data-dossier-type-form>
        <header class="dialog-head">
          <div><h2 id="dossier-type-title">Paper types</h2></div>
          <button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button>
        </header>
        <div class="dialog-body">
          <ul class="dossier-type-list" data-dossier-type-list>
            <?php foreach ($types as $key => $type): ?>
              <?php if ($key === 'section') continue; ?>
              <li>
                <span class="dossier-type-icon" aria-hidden="true"><?= HubIcon::svg($type['icon_name']) ?></span>
                <span><?= e($type['name']) ?></span>
                <?php if (str_starts_with($key, 'custom-')): ?>
                  <button type="button" class="dossier-action" data-dossier-edit-type="<?= e(json_encode($type, JSON_THROW_ON_ERROR)) ?>"
                          aria-label="Edit paper type <?= e($type['name']) ?>">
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
          <button class="button primary" type="button" data-dossier-new-type data-dossier-type-list-action><span class="dossier-plus" aria-hidden="true">+</span> New paper type</button>
          <button class="button ghost" type="button" data-dossier-type-back data-dossier-type-edit-action hidden>Back</button>
          <button class="button primary" type="submit" data-dossier-type-edit-action hidden>Save paper type</button>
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
