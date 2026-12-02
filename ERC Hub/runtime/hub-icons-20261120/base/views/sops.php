<?php
declare(strict_types=1);

$topics = ERCHub\SopRepository::TOPICS;
$topicIcons = [
    'operations' => 'M4 5h7v5H4z M13 14h7v5h-7z M11 7.5h5v6.5 M7.5 10v6.5H13',
    'systems' => 'M3 5h18v12H3z M8 21h8 M12 17v4 M6 12h3l2-3 2 5 2-2h3',
    'setup' => 'M6 3v18 M12 3v18 M18 3v18 M3 8h6 M9 15h6 M15 10h6',
];
?>
<div class="page-content sop-library training-library" data-sop-library>
  <section class="training-library-hero" aria-labelledby="sop-heading">
    <div class="training-library-hero-copy" data-sop-intro>
      <span class="training-library-overline"><i aria-hidden="true"></i> ERC Training <span aria-hidden="true">/</span> Reference Library</span>
      <h2 id="sop-heading">Standard Operating<br class="training-library-hero-break"> Procedures</h2>
      <p>Find the right procedure, check what it covers and open the original slides.</p>
      <div class="training-library-hero-index"><strong><?= count($procedures) ?></strong><span>Procedures</span><i aria-hidden="true"></i><strong><?= count($topics) ?></strong><span>Topics</span></div>
    </div>
    <div class="training-library-hero-art" aria-hidden="true" data-sop-intro>
      <svg viewBox="0 0 400 240" fill="none" xmlns="http://www.w3.org/2000/svg">
        <g class="training-library-hero-guides" stroke="currentColor" stroke-width="1">
          <path d="M20 47V22h25m310 0h25v25M20 193v25h25m310 0h25v-25M20 120h360M200 22v196" />
          <circle cx="200" cy="120" r="92" stroke-dasharray="3 5" /><circle cx="200" cy="120" r="71" />
          <path d="M28 173h42l32-30h25m146-43h32l25-25h42M28 182h32m280-116h32" />
          <circle cx="28" cy="173" r="3" /><circle cx="372" cy="75" r="3" />
        </g>
        <g class="training-library-hero-back" data-sop-sheet>
          <path d="M158 64h113v110H158z" transform="rotate(15 214 119)" />
          <path d="M130 64h113v110H130z" transform="rotate(-15 186 119)" />
        </g>
        <g class="training-library-hero-front" data-sop-sheet>
          <rect x="144" y="54" width="112" height="132" rx="6" />
          <path d="M161 77h49m-49 18h78m-78 53h78m-78 15h54" />
          <path class="training-library-hero-signal" d="M161 124h16l8-13 12 23 12-16 5 6h25" />
        </g>
      </svg>
      <span>ERC <i></i> STANDARD OPERATING PROCEDURES</span>
    </div>
  </section>

  <section class="sop-collection" aria-labelledby="sop-collection-heading">
    <div class="training-library-heading">
      <div>
        <span class="training-library-index-label">Field Reference</span>
        <h2 id="sop-collection-heading">Procedure Library</h2>
      </div>
      <div class="sop-collection-actions">
        <label class="training-library-search" data-sop-controls hidden>
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="5.5"/><path d="m15 15 5 5"/></svg>
          <input type="search" placeholder="Find a procedure…" aria-label="Find a procedure" data-sop-search>
        </label>
        <?php if ((!empty($user['can_write_sops']) || !empty($user['can_manage_sops']))): ?>
          <button class="button ghost sop-manage-button" type="button" data-sop-manage aria-haspopup="dialog">Manage SOPs</button>
        <?php endif; ?>
      </div>
    </div>
    <div class="sop-toolbar" data-sop-controls hidden>
      <div class="sop-filters" role="group" aria-label="Filter by topic">
        <button type="button" data-sop-filter="" aria-pressed="true">All Procedures</button>
        <?php foreach ($topics as $key => $topic): ?>
          <button type="button" data-sop-filter="<?= e($key) ?>" aria-pressed="false"><i aria-hidden="true"></i><?= e($topic) ?></button>
        <?php endforeach; ?>
      </div>
      <p class="sop-result-count" role="status" data-sop-count><?= count($procedures) ?> procedures</p>
    </div>

    <div class="sop-grid">
      <?php foreach ($procedures as $index => $procedure): ?>
        <?php
        $category = $procedure['topic'];
        $title = $procedure['title'];
        $number = sprintf('%02d', $index + 1);
        ?>
        <article class="sop-card" data-sop-card data-topic="<?= e($category) ?>">
          <div class="training-library-cover">
            <span class="sop-card-number">SOP<span aria-hidden="true"> / </span><?= e($number) ?></span>
            <span class="training-library-glyph" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round" stroke-linejoin="round"><path d="<?= e($topicIcons[$category]) ?>"/></svg>
            </span>
            <span class="sop-card-format">Google Slides</span>
          </div>
          <div class="sop-card-body">
            <span class="sop-card-topic training-library-meta" data-sop-topic><?= e($topics[$category]) ?></span>
            <h3 data-sop-title><?= e($title) ?></h3>
            <p data-sop-summary<?= $procedure['summary'] === '' ? ' hidden' : '' ?>><?= e($procedure['summary']) ?></p>
            <div class="sop-card-actions">
              <a class="sop-preview-button" href="<?= e($procedure['preview_url']) ?>" target="_blank" rel="noopener noreferrer" data-sop-preview aria-label="<?= e('Preview ' . $title) ?>">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m10 9 5 3-5 3z" stroke-linejoin="round"/></svg>
                Preview
              </a>
              <a class="sop-open-button" href="<?= e($procedure['url']) ?>" target="_blank" rel="noopener noreferrer" data-sop-original aria-label="<?= e('Open ' . $title . ' in Google Slides') ?>">Open Slides <span aria-hidden="true">↗</span></a>
            </div>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <div class="sop-empty" data-sop-empty<?= $procedures ? ' hidden' : '' ?>>
      <h3><?= $procedures ? 'No procedures found' : 'No procedures are currently published' ?></h3>
      <?php if ($procedures): ?><p>Try a different search or clear the filters.</p><?php endif; ?>
      <button class="button ghost" type="button" data-sop-reset<?= $procedures ? '' : ' hidden' ?>>Clear Filters</button>
    </div>
  </section>

  <dialog class="overlay-dialog sop-dialog" data-sop-dialog aria-labelledby="sop-preview-heading">
    <div class="sop-dialog-shell">
      <header class="dialog-head">
        <div>
          <span class="dialog-kicker" data-sop-preview-topic></span>
          <h2 id="sop-preview-heading" data-sop-preview-title></h2>
          <p data-sop-preview-summary></p>
        </div>
        <button class="dialog-close" type="button" aria-label="Close preview" data-dialog-close autofocus>×</button>
      </header>
      <div class="dialog-body sop-dialog-body">
        <div class="sop-slide-stage" data-sop-stage></div>
        <p class="sop-viewer-note">Slides use your Google account. <a target="_blank" rel="noopener noreferrer" data-sop-popout>Open preview in a new tab</a></p>
      </div>
      <footer class="dialog-foot sop-dialog-footer">
        <div class="sop-preview-nav" aria-label="Browse matching procedures" role="group">
          <button class="button ghost" type="button" data-sop-previous aria-label="Previous procedure"><span aria-hidden="true">‹</span></button>
          <span role="status" data-sop-position></span>
          <button class="button ghost" type="button" data-sop-next aria-label="Next procedure"><span aria-hidden="true">›</span></button>
        </div>
        <a class="button primary" target="_blank" rel="noopener noreferrer" data-sop-open-original>Open in Google Slides <span aria-hidden="true">↗</span></a>
      </footer>
    </div>
  </dialog>
  <?php if ((!empty($user['can_write_sops']) || !empty($user['can_manage_sops']))) require __DIR__ . '/sops-manage.php'; ?>
</div>
