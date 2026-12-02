<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$isStickyPreview = ($previewLayout ?? 'sticky') === 'sticky';
$liveLayoutName = ($liveLayout ?? 'classic') === 'sticky' ? 'Sticky no-inner-scroll' : 'Classic inner-scroll';
$previewLayoutName = $isStickyPreview ? 'Sticky no-inner-scroll' : 'Classic inner-scroll';
$swapLabel = $isStickyPreview ? 'Make sticky design live' : 'Restore classic design live';
?>
<div class="page-content rota-lab-page rota-lab-preview-<?= e($previewLayout) ?>" data-rota-lab-root data-month="<?= e($month) ?>" data-live-layout="<?= e($liveLayout) ?>" data-preview-layout="<?= e($previewLayout) ?>" data-rota-day-colour="<?= e($rotaColours['colours']['day'] ?? $rotaColours['overrides']['day'] ?? '') ?>" data-rota-night-colour="<?= e($rotaColours['colours']['night'] ?? $rotaColours['overrides']['night'] ?? '') ?>" style="--rota-today-highlight:<?= e($rotaColours['colours']['today'] ?? '#C7E7DF') ?>;">
  <nav class="admin-breadcrumbs" aria-label="Admin location"><a href="<?= e(hub_url('/admin')) ?>">Admin</a><span>›</span><strong>Playground</strong><span>›</span><em>Rota Lab</em></nav>
  <section class="page-intro rota-lab-intro">
    <div><span class="status-pill"><i></i>Layout playground</span><h2><?= e($previewLayoutName) ?> rota</h2><p>This read-only side always holds the layout that is not currently live.</p></div>
    <div class="hero-actions rota-lab-hero-actions">
      <span class="rota-lab-live-layout"><small>LIVE NOW</small><strong><?= e($liveLayoutName) ?></strong></span>
      <button class="button primary rota-lab-swap" type="button" data-rota-lab-swap><span aria-hidden="true">⇄</span><span data-rota-lab-swap-label><?= e($swapLabel) ?></span></button>
      <a class="button ghost" href="<?= e(hub_url('/rota')) ?>">Open live rota</a>
      <span class="sr-only" role="status" aria-live="polite" data-rota-lab-swap-status></span>
    </div>
  </section>

  <div class="rota-lab-principles" aria-label="Prototype behaviour">
    <?php if ($isStickyPreview): ?>
      <article><span>01</span><div><strong>The page scrolls</strong><small>No vertical scrollbar inside the rota.</small></div></article>
      <article><span>02</span><div><strong>Controls and dates stay visible</strong><small>The frame follows the viewport while you move through staff.</small></div></article>
      <article><span>03</span><div><strong>Totals remain in place</strong><small>Duty coverage stays after the final staff row and never floats.</small></div></article>
    <?php else: ?>
      <article><span>01</span><div><strong>Classic frame parked here</strong><small>The currently replaced layout remains available for comparison.</small></div></article>
      <article><span>02</span><div><strong>Contained scrolling</strong><small>Dates stay inside the rota’s own vertical viewport.</small></div></article>
      <article><span>03</span><div><strong>One-click restoration</strong><small>Swap it back into production whenever you choose.</small></div></article>
    <?php endif; ?>
  </div>

  <section class="rota-lab-frame" data-rota-lab-frame aria-label="Read-only <?= e(strtolower($previewLayoutName)) ?> rota preview">
    <header class="rota-lab-toolbar">
      <div class="rota-lab-title"><span class="rota-lab-mark">LAB</span><span><strong data-rota-lab-label>Loading rota snapshot…</strong><small><i></i><span data-rota-lab-status>No live connection · no editing</span></small></span></div>
      <div class="rota-lab-month-controls" role="group" aria-label="Snapshot month"><button type="button" data-rota-lab-month="-1" aria-label="Previous month">‹</button><button type="button" data-rota-lab-today>Today</button><button type="button" data-rota-lab-month="1" aria-label="Next month">›</button></div>
      <label class="rota-lab-search"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a person" data-rota-lab-search aria-label="Filter team members"></label>
      <div class="rota-lab-pan" role="group" aria-label="Move across dates"><button type="button" data-rota-lab-pan="-1" aria-label="Earlier dates">←</button><input type="range" min="0" max="0" value="0" data-rota-lab-range aria-label="Horizontal rota position"><button type="button" data-rota-lab-pan="1" aria-label="Later dates">→</button></div>
      <button class="rota-lab-refresh" type="button" data-rota-lab-refresh title="Refresh the read-only snapshot" aria-label="Refresh snapshot">↻</button>
    </header>

    <div class="rota-lab-loading" data-rota-lab-loading><span class="loading-mark"><i></i><i></i><i></i><i></i></span><strong>Preparing the layout lab</strong><small>Taking a read-only snapshot of the rota…</small></div>
    <div class="rota-lab-schedule" data-rota-lab-schedule>
      <div class="rota-lab-grid-frame" data-rota-lab-grid hidden>
        <div class="rota-lab-name-grid" data-rota-lab-names></div>
        <div class="rota-lab-day-clip" data-rota-lab-clip tabindex="0" aria-label="Drag or use the arrow controls to move across dates"><div class="rota-lab-day-track" data-rota-lab-track></div></div>
      </div>
      <div class="rota-lab-total-slot" data-rota-lab-total-slot hidden>
        <div class="rota-lab-total-dock" data-rota-lab-total-dock>
          <div class="rota-lab-total-names"><strong>Days on duty</strong><strong>Nights on duty</strong></div>
          <div class="rota-lab-total-clip"><div class="rota-lab-total-track" data-rota-lab-totals></div></div>
        </div>
      </div>
    </div>
    <footer class="rota-lab-legend" data-rota-lab-legend hidden></footer>
  </section>
  <p class="rota-lab-footnote"><strong>The preview cannot change rota data.</strong> Only the Administrator swap button changes which complete layout is served on the live rota.</p>
</div>
