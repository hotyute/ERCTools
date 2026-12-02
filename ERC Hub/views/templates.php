<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$templates = $templateData['templates'];
$templateState = json_encode([
    'templates' => $templates,
    'categories' => $templateData['categories'],
    'view' => $templateData['view'],
    'can_manage' => $templateData['can_manage'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$templateGroups = [];
$templateCategoriesByName = [];
$defaultCategoryName = 'General';
foreach ($templateData['categories'] as $category) {
    $templateGroups[(string) $category['name']] = [];
    $templateCategoriesByName[(string) $category['name']] = $category;
    if (!empty($category['is_default'])) {
        $defaultCategoryName = (string) $category['name'];
    }
}
foreach ($templates as $wordingTemplate) {
    $templateGroups[(string) $wordingTemplate['category']][] = $wordingTemplate;
}
?>
<div class="page-content template-library-page" data-template-library data-live-module="templates" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>" data-template-view="<?= e($templateData['view']) ?>">
  <div class="workspace-navigation-host template-workspace-navigation" data-workspace-navigation-host hidden aria-hidden="true"></div>
  <template data-template-state><?= e($templateState) ?></template>

  <section class="page-intro template-library-intro">
    <div>
      <span class="status-pill"><i></i>Shared wording library</span>
      <h2 data-site-edit-key="wording_templates.heading">Templates</h2>
      <p data-site-edit-key="wording_templates.introduction">Keep trusted wording ready to reuse, fill named placeholders, and copy a finished version without rebuilding it each time.</p>
      <span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span>
    </div>
    <div class="page-intro-actions">
      <a class="button ghost button-link" href="<?= e(hub_url('/tools/templates' . ($templateData['view'] === 'active' ? '?view=archived' : ''))) ?>"><?= $templateData['view'] === 'active' ? 'View archive' : 'Back to templates' ?></a>
      <?php if ($templateData['view'] === 'active' && $templateData['can_manage']): ?><button class="button primary" type="button" data-add-template-category>Add category <span>+</span></button><?php endif; ?>
    </div>
  </section>

  <section class="template-summary-strip" aria-label="Template library summary">
    <span><strong data-template-stat="active"><?= e($templateData['stats']['active']) ?></strong> active</span>
    <span><strong data-template-stat="categories"><?= e($templateData['stats']['categories']) ?></strong> categories</span>
    <span><strong data-template-stat="favourites"><?= e($templateData['stats']['favourites']) ?></strong> favourites</span>
    <span><strong data-template-stat="uses"><?= e($templateData['stats']['uses']) ?></strong> copies made</span>
  </section>

  <section class="panel template-board-shell">
    <header class="template-board-toolbar">
      <div><span class="eyebrow"><?= $templateData['view'] === 'archived' ? 'ARCHIVED CARDS' : 'WORDING BOARD' ?></span><h3><?= $templateData['view'] === 'archived' ? 'Templates kept out of everyday use' : 'Ready-to-use wording cards' ?></h3></div>
      <div class="template-filter-bar">
        <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search wording, title or tag" data-template-search data-live-preserve="template-search"></label>
        <label class="category-filter"><span class="sr-only">Category</span><select data-template-category data-live-preserve="template-category"><option value="">All categories</option><?php foreach (array_keys($templateGroups) as $category): ?><option value="<?= e(mb_strtolower($category)) ?>"><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label class="template-favourite-filter"><input type="checkbox" data-template-favourites><span>★</span> Favourites</label>
      </div>
    </header>

    <?php if ($templateData['view'] === 'archived' && $templates === []): ?>
      <div class="empty-state template-empty" data-template-empty><span>T</span><strong>The archive is empty</strong><p>Archived cards will be kept here until restored or permanently deleted.</p></div>
    <?php else: ?>
      <p class="sr-only" id="template-reorder-help">Drag this handle to move the card. With the handle focused, use the arrow keys to reorder it or move it between categories.</p>
      <p class="sr-only" id="template-category-reorder-help">Drag this handle to move the category. With the handle focused, use the arrow keys to change its position.</p>
      <div class="template-lanes" data-template-lanes>
        <?php foreach ($templateGroups as $category => $group): ?>
          <section class="template-lane" data-template-lane data-category-id="<?= e($templateCategoriesByName[$category]['id'] ?? 0) ?>" data-category="<?= e(mb_strtolower($category)) ?>" data-category-name="<?= e($category) ?>">
            <header><span class="template-lane-mark">T</span><div class="template-lane-heading"><h3 data-template-category-heading><?= e($category) ?></h3><?php if ($templateData['view'] === 'active' && !empty($templateCategoriesByName[$category]['can_rename'])): ?><form class="template-category-rename-form" data-template-category-rename-form hidden><label class="sr-only" for="template-category-rename-<?= e($templateCategoriesByName[$category]['id']) ?>">Category name</label><input id="template-category-rename-<?= e($templateCategoriesByName[$category]['id']) ?>" name="name" maxlength="60" required value="<?= e($category) ?>"><button type="submit" aria-label="Save category name" title="Save">✓</button><button type="button" data-template-cancel-rename aria-label="Cancel category rename" title="Cancel">×</button></form><?php endif; ?><small><b data-template-lane-count><?= e(count($group)) ?></b> card<?= count($group) === 1 ? '' : 's' ?></small></div><?php if ($templateData['view'] === 'active' && !empty($templateCategoriesByName[$category]['can_rename'])): ?><button class="template-category-rename" type="button" data-template-rename-category aria-label="Rename <?= e($category) ?> category" title="Rename category">✎</button><?php endif; ?><?php if ($templateData['view'] === 'active' && !empty($templateCategoriesByName[$category]['can_delete'])): ?><button class="template-category-delete" type="button" data-template-delete-category aria-label="Delete <?= e($category) ?> category" title="Delete category">×</button><?php endif; ?><?php if ($templateData['view'] === 'active' && $templateData['can_manage']): ?><button class="template-category-drag-handle" type="button" data-template-category-drag-handle aria-label="Move <?= e($category) ?> category" aria-describedby="template-category-reorder-help" title="Drag category"><i></i><i></i><i></i><i></i><i></i><i></i><i></i></button><?php endif; ?></header>
            <div class="template-card-stack<?= $group === [] ? ' is-empty' : '' ?>" data-template-card-stack>
              <?php foreach ($group as $wordingTemplate): ?>
                <?php $searchText = mb_strtolower(implode(' ', [$wordingTemplate['title'], $wordingTemplate['purpose'] ?? '', $wordingTemplate['content'], $wordingTemplate['category'], implode(' ', $wordingTemplate['tags']), $wordingTemplate['owner_name']])); ?>
                <article id="template-<?= e($wordingTemplate['id']) ?>" class="template-card<?= $templateData['view'] === 'active' && $templateData['can_manage'] ? ' reorderable' : '' ?><?= $wordingTemplate['is_favourite'] ? ' favourite' : '' ?>" style="--template-accent:<?= e($wordingTemplate['colour']) ?>;--template-button-ink:<?= e($wordingTemplate['button_ink']) ?>" data-template-card data-template-id="<?= e($wordingTemplate['id']) ?>" data-category="<?= e(mb_strtolower($category)) ?>" data-search="<?= e($searchText) ?>" data-favourite="<?= $wordingTemplate['is_favourite'] ? '1' : '0' ?>">
                  <header><?php if ($templateData['view'] === 'active' && $templateData['can_manage']): ?><button class="template-drag-handle" type="button" data-template-drag-handle aria-label="Move <?= e($wordingTemplate['title'] ?: 'wording card') ?>" aria-describedby="template-reorder-help" title="Drag to reorder"><i></i><i></i><i></i><i></i><i></i><i></i></button><?php endif; ?><span class="template-card-colour" aria-hidden="true"></span><div class="template-card-heading"><span data-template-card-category><?= e($wordingTemplate['category']) ?></span><?php if ($wordingTemplate['title'] !== ''): ?><h4><?= e($wordingTemplate['title']) ?></h4><?php endif; ?></div><div class="template-card-header-actions"><button class="template-favourite" type="button" data-template-favourite aria-label="<?= $wordingTemplate['is_favourite'] ? 'Remove from favourites' : 'Add to favourites' ?>" title="<?= $wordingTemplate['is_favourite'] ? 'Remove from favourites' : 'Add to favourites' ?>">★</button><?php if (!empty($wordingTemplate['can_edit'])): ?><button class="template-card-action" type="button" data-template-edit-card aria-label="Edit <?= e($wordingTemplate['title'] ?: 'wording card') ?>" title="Edit card">✎</button><button class="template-card-action danger-text" type="button" data-template-delete-card aria-label="Delete <?= e($wordingTemplate['title'] ?: 'wording card') ?>" title="Delete card">×</button><?php endif; ?></div></header>
                  <?php if ($wordingTemplate['purpose']): ?><p class="template-purpose"><?= e($wordingTemplate['purpose']) ?></p><?php endif; ?>
                  <p class="template-excerpt" data-template-message><?= e($wordingTemplate['content']) ?></p>
                  <?php if ($wordingTemplate['tags']): ?><div class="template-tags"><?php foreach ($wordingTemplate['tags'] as $tag): ?><span><?= e($tag) ?></span><?php endforeach; ?></div><?php endif; ?>
                  <footer>
                    <?php if ($wordingTemplate['status'] === 'active'): ?><button class="button primary" type="button" data-use-template>Use &amp; copy</button><?php endif; ?>
                    <button class="button ghost" type="button" data-open-template>Open card</button>
                  </footer>
                </article>
              <?php endforeach; ?>
            </div>
            <?php if ($templateData['view'] === 'active' && $templateData['can_manage']): ?>
              <div class="template-inline-create" data-template-inline-create>
                <button class="template-add-card" type="button" data-template-add-card><span>+</span> Add card</button>
                <form data-template-quick-form hidden>
                  <label><span>Card title <em>optional</em></span><input type="text" name="title" maxlength="120" placeholder="Add a title if useful"></label>
                  <label><span>Template wording</span><textarea name="content" maxlength="20000" required placeholder="Write the reusable wording…"></textarea></label>
                  <footer><button class="button primary small" type="submit">Add card</button><button class="template-inline-cancel" type="button" data-template-quick-cancel aria-label="Cancel">×</button></footer>
                </form>
              </div>
            <?php endif; ?>
          </section>
        <?php endforeach; ?>
        <?php if ($templateData['view'] === 'active' && $templateData['can_manage']): ?>
          <section class="template-add-lane" data-template-add-lane>
            <button type="button" data-template-add-category><span>+</span><strong>Add category</strong><small>Create another place for wording cards</small></button>
            <form data-template-category-form hidden><label><span>Category name</span><input type="text" name="name" maxlength="60" required placeholder="For example: Email replies"></label><footer><button class="button primary small" type="submit">Add category</button><button class="template-inline-cancel" type="button" data-template-category-cancel aria-label="Cancel">×</button></footer></form>
          </section>
        <?php endif; ?>
      </div>
      <div class="empty-state template-empty" data-template-filter-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong>No matching templates</strong><p>Try a different search, category or favourite filter.</p></div>
      <div class="sr-only" aria-live="polite" data-template-order-status></div>
    <?php endif; ?>
  </section>
</div>

<datalist id="template-category-options"><?php foreach ($templateData['categories'] as $category): ?><option value="<?= e($category['name']) ?>"></option><?php endforeach; ?></datalist>

<dialog class="overlay-dialog small-dialog template-category-delete-dialog" data-template-category-delete-dialog aria-labelledby="template-category-delete-title">
  <form data-template-category-delete-form>
    <header class="dialog-head"><div><span class="dialog-kicker">REMOVE CATEGORY</span><h2 id="template-category-delete-title" data-template-category-delete-title>Delete category?</h2><p data-template-category-delete-description></p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body">
      <label class="stacked-field">Move its cards to
        <select name="destination_category_id" required data-template-category-delete-destination></select>
      </label>
      <p class="template-category-delete-note">Cards and their version history will be kept. Only the category will be deleted.</p>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary danger-button" type="submit" data-template-category-delete-submit>Delete category</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog small-dialog template-category-colour-dialog" data-template-category-colour-dialog aria-labelledby="template-category-colour-title">
  <form data-template-category-colour-form>
    <header class="dialog-head"><div><span class="dialog-kicker">CATEGORY COLOUR</span><h2 id="template-category-colour-title" data-template-category-colour-title>Colour all cards</h2><p>Apply one colour to every card in this category, including archived cards.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body">
      <label class="template-colour-field">Card colour<input type="color" name="colour" value="#168B7A" required><span class="template-colour-presets" aria-label="Colour presets"><button type="button" style="--swatch:#168B7A" data-template-category-preset="#168B7A" aria-label="Teal"></button><button type="button" style="--swatch:#2F6FA3" data-template-category-preset="#2F6FA3" aria-label="Blue"></button><button type="button" style="--swatch:#7A5EA8" data-template-category-preset="#7A5EA8" aria-label="Purple"></button><button type="button" style="--swatch:#C27B24" data-template-category-preset="#C27B24" aria-label="Amber"></button><button type="button" style="--swatch:#B64D4D" data-template-category-preset="#B64D4D" aria-label="Red"></button></span></label>
      <p class="template-category-delete-note">This replaces each card’s current colour. Their wording and version history remain available.</p>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-template-category-colour-submit>Apply to all cards</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog template-editor-dialog" data-template-editor-dialog aria-labelledby="template-editor-title">
  <form data-template-editor-form>
    <header class="dialog-head"><div><span class="dialog-kicker" data-template-editor-kicker>NEW WORDING CARD</span><h2 id="template-editor-title" data-template-editor-title>Create a reusable template</h2><p>Use double braces for anything that should be filled later, such as <code>{{name}}</code> or <code>{{date}}</code>.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body template-editor-body">
      <input type="hidden" name="id"><input type="hidden" name="expected_version">
      <div class="form-grid two-columns no-margin">
        <label>Card title <em>optional</em><input type="text" name="title" maxlength="120" placeholder="For example: Appointment confirmation"></label>
        <label>Category<input type="text" name="category" maxlength="60" required list="template-category-options" placeholder="<?= e($defaultCategoryName) ?>"></label>
      </div>
      <label class="stacked-field">When should this be used? <em>optional</em><input type="text" name="purpose" maxlength="240" placeholder="A short reminder of the situation this wording is for"></label>
      <label class="stacked-field template-wording-field">Template wording<textarea name="content" maxlength="20000" required placeholder="Hello {{name}},&#10;&#10;Your appointment is confirmed for {{date}} at {{time}}."></textarea><small><span data-template-character-count>0</span> / 20,000 characters</small></label>
      <div class="form-grid two-columns no-margin">
        <label>Tags <em>optional</em><input type="text" name="tags" maxlength="300" placeholder="appointment, confirmation, customer"><small>Separate up to eight tags with commas.</small></label>
        <label class="template-colour-field">Card colour<input type="color" name="colour" value="#168B7A"><span class="template-colour-presets" aria-label="Colour presets"><button type="button" style="--swatch:#168B7A" data-template-colour="#168B7A" aria-label="Teal"></button><button type="button" style="--swatch:#2F6FA3" data-template-colour="#2F6FA3" aria-label="Blue"></button><button type="button" style="--swatch:#7A5EA8" data-template-colour="#7A5EA8" aria-label="Purple"></button><button type="button" style="--swatch:#C27B24" data-template-colour="#C27B24" aria-label="Amber"></button><button type="button" style="--swatch:#B64D4D" data-template-colour="#B64D4D" aria-label="Red"></button></span></label>
      </div>
    </div>
    <footer class="dialog-foot"><span data-template-editor-meta></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-template-save>Save template</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog template-detail-dialog" data-template-detail-dialog aria-labelledby="template-detail-title">
  <div class="template-detail-shell">
    <header class="dialog-head"><div><span class="dialog-kicker">WORDING TEMPLATE</span><h2 id="template-detail-title" data-template-detail-title>Template card</h2><p data-template-detail-purpose></p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body template-detail-body" data-template-detail-body></div>
    <footer class="dialog-foot template-detail-foot" data-template-detail-actions></footer>
  </div>
</dialog>

<dialog class="overlay-dialog template-use-dialog" data-template-use-dialog aria-labelledby="template-use-title">
  <form data-template-use-form>
    <header class="dialog-head"><div><span class="dialog-kicker">USE TEMPLATE</span><h2 id="template-use-title" data-template-use-title>Prepare the wording</h2><p>Fill any placeholders, check the result, then copy the finished text.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body template-use-body">
      <div class="template-placeholder-fields" data-template-placeholder-fields></div>
      <section class="template-output-preview"><header><span>FINISHED WORDING</span><button type="button" data-reset-template-values>Reset fields</button></header><pre data-template-output></pre></section>
    </div>
    <footer class="dialog-foot"><span data-template-use-meta></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Copy wording</button></footer>
  </form>
</dialog>
