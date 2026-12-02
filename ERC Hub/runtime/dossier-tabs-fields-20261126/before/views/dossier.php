<?php
use ERCHub\HubIcon;

$section = $dossier['section'];
$query = $dossier['query'];
$archive = $section === 'archive';
$types = $dossier['types'];
$path = $dossier['path'];
$parent = $path[array_key_last($path)] ?? null;
$parentId = $parent === null ? null : (int) $parent['id'];
$sections = $dossier['sections'];
if (!$canManageDossier) {
    unset($sections['archive']);
}
$sectionIcons = ['all' => 'folder-open', 'archive' => 'tray'] + array_column($types, 'icon_name', 'type_key');
$searchScope = $parent === null ? strtolower($sections[$section]) : 'nested entries';
$dossierLink = static function (string $section, string $query = '', int $page = 1, ?int $parent = null): string {
    $parameters = [];
    if ($section !== 'all') $parameters['section'] = $section;
    if ($query !== '') $parameters['q'] = $query;
    if ($page > 1) $parameters['page'] = $page;
    if ($parent !== null) $parameters['parent'] = $parent;
    return hub_url('/tools/dossier' . ($parameters ? '?' . http_build_query($parameters) : ''));
};
?>
<div class="page-content dossier-page" data-dossier data-section="<?= e($section) ?>"
     data-parent-id="<?= e($parentId ?? '') ?>" data-parent-title="<?= e($parent['title'] ?? '') ?>" data-url="<?= e($dossierLink('all')) ?>">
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
          </ol>
        </nav>
      <?php endif; ?>
      <header class="dossier-paper-head">
        <h3 id="dossier-section-title"><?= e($parent['title'] ?? $sections[$section]) ?></h3>
        <div class="dossier-paper-actions">
          <?php if ($canManageDossier): ?>
            <button class="button ghost dossier-types-button" type="button" data-dossier-types>
              <?= HubIcon::svg('text-aa') ?> Entry types
            </button>
          <?php endif; ?>
          <?php if ($canWriteDossier && !$archive): ?>
            <button class="button primary dossier-add" type="button" data-dossier-new>
              <?= HubIcon::svg('plus') ?> <?= $parent === null ? 'Add entry' : 'Add nested entry' ?>
            </button>
          <?php endif; ?>
        </div>
      </header>
      <?php if ($parent !== null && ($parent['expansion'] !== null || $parent['body'] !== '')): ?>
        <section class="dossier-parent-copy" aria-label="Entry details">
          <?php if ($parent['expansion'] !== null): ?><strong><?= e($parent['expansion']) ?></strong><?php endif; ?>
          <?php if ($parent['body'] !== ''): ?><div class="dossier-entry-copy"><?= e($parent['body']) ?></div><?php endif; ?>
        </section>
      <?php endif; ?>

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
      <p class="dossier-error" role="alert" data-dossier-error hidden></p>

      <?php if ($dossier['entries'] === []): ?>
        <div class="dossier-empty">
          <span class="dossier-empty-icon" aria-hidden="true"><?= HubIcon::svg($sectionIcons[$section]) ?></span>
          <?php $emptyLabel = $parent !== null ? 'This entry has no nested entries yet.'
              : ($archive ? 'The archive is empty.' : 'Nothing has been filed in this section yet.'); ?>
          <p><?= e($query !== '' ? 'No matching entries.' : $emptyLabel) ?></p>
        </div>
      <?php else: ?>
        <p class="dossier-result-count"><?= e(number_format($dossier['total'])) ?> <?= $dossier['total'] === 1 ? 'entry' : 'entries' ?></p>
        <div class="dossier-register">
          <?php foreach ($dossier['entries'] as $entry): ?>
            <?php
            $abbreviation = $entry['entry_type'] === 'abbreviation';
            $hasBody = $entry['body'] !== '';
            $headingTag = $hasBody ? 'summary' : 'div';
            $entryParent = $entry['parent_id'] !== null ? (int) $entry['parent_id'] : null;
            $childCount = (int) $entry['child_count'];
            $showParent = $entryParent !== null && $entryParent !== $parentId;
            $parentSection = $entry['parent_is_live'] ? 'all' : 'archive';
            ?>
            <article class="dossier-record" id="dossier-entry-<?= e($entry['id']) ?>">
              <div class="dossier-record-main">
                <?php if ($hasBody): ?><details <?= $query !== '' ? 'open' : '' ?>><?php endif; ?>
                <<?= $headingTag ?> class="dossier-record-heading">
                  <?php if ($abbreviation): ?>
                    <span class="dossier-term"><?= e($entry['title']) ?></span>
                    <span class="dossier-expansion"><?= e($entry['expansion']) ?></span>
                  <?php else: ?>
                    <span class="dossier-note-icon" aria-hidden="true"><?= HubIcon::svg($types[$entry['entry_type']]['icon_name'] ?? 'file-text') ?></span>
                    <span class="dossier-note-title"><?= e($entry['title']) ?></span>
                  <?php endif; ?>
                  <?php if ($hasBody): ?><span class="dossier-note-toggle" aria-hidden="true"><?= HubIcon::svg('caret-down') ?></span><?php endif; ?>
                </<?= $headingTag ?>>
                <?php if ($hasBody): ?><div class="dossier-entry-copy"><?= e($entry['body']) ?></div></details><?php endif; ?>
                <?php if ($showParent || $childCount > 0): ?>
                  <div class="dossier-record-links">
                    <?php if ($showParent): ?>
                      <a href="<?= e($dossierLink($parentSection, parent: $entryParent)) ?>">Filed under <?= e($entry['parent_title']) ?></a>
                    <?php endif; ?>
                    <?php if ($childCount > 0): ?>
                      <a href="<?= e($dossierLink($archive ? 'archive' : 'all', parent: (int) $entry['id'])) ?>"
                         aria-label="<?= e($childCount) ?> nested <?= $childCount === 1 ? 'entry' : 'entries' ?> under <?= e($entry['title']) ?>">
                        <?= HubIcon::svg('folder-open') ?> <?= e(number_format($childCount)) ?> nested <?= $childCount === 1 ? 'entry' : 'entries' ?>
                      </a>
                    <?php endif; ?>
                  </div>
                <?php endif; ?>
              </div>
              <?php if (($canWriteDossier && !$archive) || ($canManageDossier && !empty($entry['can_restore']))): ?>
                <div class="dossier-record-actions">
                  <?php if ($canWriteDossier && !$archive): ?>
                    <button type="button" class="dossier-action" data-dossier-edit="<?= e(json_encode($entry, JSON_THROW_ON_ERROR)) ?>"
                            aria-label="Edit <?= e($entry['title']) ?>">
                      <?= HubIcon::svg('pencil-simple') ?> Edit
                    </button>
                    <button type="button" class="dossier-action" data-dossier-nest="<?= e($entry['id']) ?>"
                            data-parent-title="<?= e($entry['title']) ?>" aria-label="Add nested entry under <?= e($entry['title']) ?>">
                      <?= HubIcon::svg('plus') ?> Nested entry
                    </button>
                  <?php endif; ?>
                  <?php if ($canManageDossier && (!$archive || !empty($entry['can_restore']))): ?>
                    <button type="button" class="dossier-action" data-dossier-move="<?= $archive ? 'restore' : 'archive' ?>"
                            data-entry-id="<?= e($entry['id']) ?>" data-version="<?= e($entry['version']) ?>"
                            aria-label="<?= $archive ? 'Restore' : 'Archive' ?> <?= e($entry['title']) ?>">
                      <?= HubIcon::svg($archive ? 'arrow-counter-clockwise' : 'tray') ?> <?= $archive ? 'Restore' : 'Archive' ?>
                    </button>
                  <?php endif; ?>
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
          <label class="stacked-field"><span data-dossier-title-label>Abbreviation</span>
            <input name="title" maxlength="40" required>
          </label>
          <label class="stacked-field" data-dossier-expansion><span>Meaning</span>
            <input name="expansion" maxlength="200" required>
          </label>
          <label class="stacked-field"><span data-dossier-body-label>Notes <em>Optional</em></span>
            <textarea name="body" rows="6" maxlength="8000"></textarea>
          </label>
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
            <p class="dossier-error" role="alert" data-dossier-type-error hidden></p>
          </div>
        </div>
        <footer class="dialog-foot">
          <button class="button ghost dossier-delete" type="button" data-dossier-delete-type hidden><?= HubIcon::svg('trash') ?> Delete</button>
          <button class="button ghost" type="button" data-dialog-close data-dossier-type-list-action>Close</button>
          <button class="button primary" type="button" data-dossier-new-type data-dossier-type-list-action><?= HubIcon::svg('plus') ?> New entry type</button>
          <button class="button ghost" type="button" data-dossier-type-back data-dossier-type-edit-action hidden>Back</button>
          <button class="button primary" type="submit" data-dossier-type-edit-action hidden>Save entry type</button>
        </footer>
      </form>
    </dialog>
  <?php endif; ?>
</div>
