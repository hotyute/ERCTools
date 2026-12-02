<?php require_once dirname(__DIR__) . '/src/ObserverAccess.php'; ?>
<div class="page-content training-page training-library reading-library" data-training-root data-mode="mine" data-read-only="<?= ERCHub\ObserverAccess::canWriteModule($user, 'training') ? '0' : '1' ?>" data-live-module="training" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <section class="training-library-hero reading-hero" aria-labelledby="reading-library-title">
    <div class="training-library-hero-copy" data-reading-intro>
      <span class="training-library-overline"><i aria-hidden="true"></i> ERC Training <span aria-hidden="true">/</span> Reading Library</span>
      <h2 id="reading-library-title">Reading List</h2>
      <p>Find your assigned material, reading history and upcoming rereads.</p>
      <?php if (!empty($user['can_manage_training'])): ?>
        <a class="button ghost reading-manage" href="<?= e(hub_url('/admin/training')) ?>">Manage team reading <span aria-hidden="true">→</span></a>
      <?php endif; ?>
    </div>
    <div class="training-library-hero-art" aria-hidden="true" data-reading-intro>
      <svg viewBox="0 0 400 224" fill="none" xmlns="http://www.w3.org/2000/svg">
        <g class="training-library-hero-guides" stroke="currentColor" stroke-width="1">
          <path d="M20 44V20h24m312 0h24v24M20 180v24h24m312 0h24v-24M20 112h360M200 20v184" />
          <circle cx="200" cy="112" r="88" stroke-dasharray="3 5"/><circle cx="200" cy="112" r="71"/>
          <path d="M30 146h39l28-25h21m165-9h26l29-26h31M30 155h29m282-78h28"/>
          <circle cx="30" cy="146" r="3"/><circle cx="369" cy="86" r="3"/>
        </g>
        <path class="training-library-hero-back" d="M112 69c29-5 62 0 88 12 26-12 59-17 88-12v96c-30-5-61 0-88 13-27-13-58-18-88-13z"/>
        <g class="training-library-hero-front">
          <path d="M119 59c28-4 56 0 81 14 25-14 53-18 81-14v96c-28-4-56 0-81 14-25-14-53-18-81-14z"/>
          <path d="M200 73v96m-65-84c15-1 31 1 46 7m-46 11c15-1 31 1 46 7m-46 11c15-1 31 1 46 7m-46 11c11-1 22 1 33 4m48-51c11-4 22-7 33-8m-33 25c15-6 31-8 47-7m-47 25c8-3 16-5 24-6"/>
        </g>
        <path d="M257 58v35l7-5 7 5V58" fill="#247667" stroke="#71f1cd" stroke-linejoin="round" />
        <circle cx="273" cy="146" r="19" fill="#164a54" stroke="#8bdcdd" />
        <path class="training-library-hero-signal" d="m265 146 5 5 10-11" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
      <span>ERC <i></i> READING LISTS</span>
    </div>
  </section>
  <div data-training-stats class="training-stats compact-stats compact-stats-six" aria-label="Reading List summary"><?php include __DIR__ . '/_reading-stat-cards.php'; ?></div>
  <section class="reading-collection" aria-labelledby="reading-collection-title">
    <div class="training-library-heading">
      <div>
        <span class="training-library-index-label">Personal Reading</span>
        <h3 id="reading-collection-title">Assigned to You</h3>
      </div>
      <div class="training-filters reading-filters">
        <label class="training-library-search">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><circle cx="10.5" cy="10.5" r="5.5"/><path d="m15 15 5 5"/></svg>
          <input id="training-search" type="search" placeholder="Find a reading…" aria-label="Search reading list" data-training-search>
        </label>
        <label class="sr-only" for="training-status">Reading status</label>
        <select id="training-status" data-training-status>
          <option value="all">All statuses</option>
          <option value="attention">Needs attention</option>
          <option value="to_read">To read</option>
          <option value="due_soon">Due soon</option>
          <option value="overdue">Overdue</option>
          <option value="current">Current</option>
          <option value="read">Read</option>
        </select>
      </div>
    </div>
    <div data-training-list></div>
  </section>
</div>
<script type="application/json" id="training-initial-data"><?= json_encode($trainingData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
