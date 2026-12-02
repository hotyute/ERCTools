<?php
use ERCHub\DossierRepository;
use ERCHub\HubIcon;

$section = $dossier['section'];
$query = $dossier['query'];
$archive = $section === 'archive';
$sections = DossierRepository::SECTIONS;
if (!$canManageDossier) {
    unset($sections['archive']);
}
$sectionIcons = ['all' => 'folder-open', 'abbreviation' => 'text-aa', 'reference' => 'file-text', 'archive' => 'tray'];
$dossierLink = static function (string $section, string $query = '', int $page = 1): string {
    $parameters = [];
    if ($section !== 'all') $parameters['section'] = $section;
    if ($query !== '') $parameters['q'] = $query;
    if ($page > 1) $parameters['page'] = $page;
    return hub_url('/tools/dossier' . ($parameters ? '?' . http_build_query($parameters) : ''));
};
?>
<div class="page-content dossier-page" data-dossier data-section="<?= e($section) ?>" data-url="<?= e($dossierLink('all')) ?>">
  <section class="dossier-folder" aria-labelledby="dossier-title">
    <aside class="dossier-cover">
      <header class="dossier-cover-label">
        <span class="dossier-cover-mark" aria-hidden="true"><?= HubIcon::module('dossier') ?></span>
        <h2 id="dossier-title">Dossier</h2>
        <p>Abbreviations and reference notes</p>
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
      <header class="dossier-paper-head">
        <h3 id="dossier-section-title"><?= e($sections[$section]) ?></h3>
        <?php if ($canWriteDossier && !$archive): ?>
          <button class="button primary dossier-add" type="button" data-dossier-new>
            <?= HubIcon::svg('plus') ?> Add entry
          </button>
        <?php endif; ?>
      </header>

      <form class="dossier-search" action="<?= e($dossierLink('all')) ?>" method="get" role="search" aria-label="Search this section">
        <?php if ($section !== 'all'): ?><input type="hidden" name="section" value="<?= e($section) ?>"><?php endif; ?>
        <label class="dossier-search-field">
          <span aria-hidden="true"><?= HubIcon::svg('magnifying-glass') ?></span>
          <span class="sr-only">Search <?= e(strtolower($sections[$section])) ?></span>
          <input type="search" name="q" value="<?= e($query) ?>" maxlength="160" placeholder="Search <?= e(strtolower($sections[$section])) ?>">
        </label>
        <button class="button ghost dossier-search-submit" type="submit">Search</button>
        <?php if ($query !== ''): ?><a class="dossier-clear" href="<?= e($dossierLink($section)) ?>">Clear</a><?php endif; ?>
      </form>
      <p class="dossier-error" role="alert" data-dossier-error hidden></p>

      <?php if ($dossier['entries'] === []): ?>
        <div class="dossier-empty">
          <span class="dossier-empty-icon" aria-hidden="true"><?= HubIcon::svg($sectionIcons[$section]) ?></span>
          <p><?= e($query !== '' ? 'No matching entries.' : ($archive ? 'The archive is empty.' : 'Nothing has been filed in this section yet.')) ?></p>
        </div>
      <?php else: ?>
        <p class="dossier-result-count"><?= e(number_format($dossier['total'])) ?> <?= $dossier['total'] === 1 ? 'entry' : 'entries' ?></p>
        <div class="dossier-register">
          <?php foreach ($dossier['entries'] as $entry): ?>
            <?php
            $abbreviation = $entry['entry_type'] === 'abbreviation';
            $hasBody = $entry['body'] !== '';
            $headingTag = $hasBody ? 'summary' : 'div';
            ?>
            <article class="dossier-record" id="dossier-entry-<?= e($entry['id']) ?>">
              <div class="dossier-record-main">
                <?php if ($hasBody): ?><details <?= $query !== '' ? 'open' : '' ?>><?php endif; ?>
                <<?= $headingTag ?> class="dossier-record-heading">
                  <?php if ($abbreviation): ?>
                    <span class="dossier-term"><?= e($entry['title']) ?></span>
                    <span class="dossier-expansion"><?= e($entry['expansion']) ?></span>
                  <?php else: ?>
                    <span class="dossier-note-icon" aria-hidden="true"><?= HubIcon::svg('file-text') ?></span>
                    <span class="dossier-note-title"><?= e($entry['title']) ?></span>
                  <?php endif; ?>
                  <?php if ($hasBody): ?><span class="dossier-note-toggle" aria-hidden="true"><?= HubIcon::svg('caret-down') ?></span><?php endif; ?>
                </<?= $headingTag ?>>
                <?php if ($hasBody): ?><div class="dossier-entry-copy"><?= e($entry['body']) ?></div></details><?php endif; ?>
              </div>
              <?php if ($canWriteDossier || $canManageDossier): ?>
                <div class="dossier-record-actions">
                  <?php if ($canWriteDossier && !$archive): ?>
                    <button type="button" class="dossier-action" data-dossier-edit="<?= e(json_encode($entry, JSON_THROW_ON_ERROR)) ?>"
                            aria-label="Edit <?= e($entry['title']) ?>">
                      <?= HubIcon::svg('pencil-simple') ?> Edit
                    </button>
                  <?php endif; ?>
                  <?php if ($canManageDossier): ?>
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
            <a class="button ghost small" href="<?= e($dossierLink($section, $query, $dossier['page'] - 1)) ?>"><?= HubIcon::svg('caret-left') ?> Previous</a>
          <?php endif; ?>
          <span>Page <?= e($dossier['page']) ?> of <?= e($dossier['pages']) ?></span>
          <?php if ($dossier['page'] < $dossier['pages']): ?>
            <a class="button ghost small" href="<?= e($dossierLink($section, $query, $dossier['page'] + 1)) ?>">Next <?= HubIcon::svg('caret-right') ?></a>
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
          <label class="stacked-field"><span id="dossier-entry-type-label">Entry type</span>
            <select name="entry_type" aria-labelledby="dossier-entry-type-label">
              <?php foreach (DossierRepository::ENTRY_TYPES as $key => $label): ?>
                <option value="<?= e($key) ?>"><?= e($label) ?></option>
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
          <button class="button ghost" type="button" data-dialog-close>Cancel</button>
          <button class="button primary" type="submit">Save entry</button>
        </footer>
      </form>
    </dialog>
  <?php endif; ?>
</div>
