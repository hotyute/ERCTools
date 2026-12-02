<dialog class="command-dialog" data-command-dialog aria-labelledby="command-title"
  data-command-disabled="<?= e(json_encode(array_values($layoutDisabledNavigation ?? []), JSON_THROW_ON_ERROR)) ?>">
  <h2 id="command-title" class="sr-only">Search ERC Hub</h2>
  <div class="command-search">
    <span data-command-loader aria-hidden="true"><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span>
    <input type="search" placeholder="Search Hub content…" maxlength="120" autocomplete="off" data-command-input
      aria-labelledby="command-title" aria-controls="hub-search-results" aria-autocomplete="list" aria-expanded="false" role="combobox">
    <button type="button" class="command-close" data-dialog-close aria-label="Close search"><kbd>ESC</kbd></button>
  </div>
  <div id="hub-search-results" class="command-results" data-command-results role="listbox" aria-label="Search results">
    <div data-command-content></div>
    <section class="command-group" data-command-sections role="group" aria-labelledby="command-sections-title">
      <h3 id="command-sections-title">Sections</h3><div data-command-section-list></div>
    </section>
  </div>
  <footer class="command-foot"><span role="status" aria-live="polite" data-command-status>Search content or choose a section.</span><span><kbd>↑</kbd><kbd>↓</kbd><kbd>↵</kbd></span></footer>
</dialog>
