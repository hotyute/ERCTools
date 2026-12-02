<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
$faults = $faultData['faults'];
$priorityLabels = ['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'critical' => 'Critical'];
$statusLabels = ['open' => 'Open', 'investigating' => 'Investigating', 'waiting' => 'Waiting', 'resolved' => 'Resolved', 'closed' => 'Closed'];
$localZone = new DateTimeZone($faultData['timezone'] ?? date_default_timezone_get());
$logSelection = ['prefix'=>'fault','path'=>'/tools/it-faults','endpoint'=>'/api/it-faults/selection','month'=>$faultData['month'],
    'deleted'=>!empty($faultData['deleted']),'start'=>!empty($faultData['deleted']) || ($_GET['select'] ?? '')==='1',
    'can_update'=>ERCHub\OperationalLogSelection::manager('faults',$user),'can_delete'=>ERCHub\OperationalLogSelection::manager('faults',$user),
    'users'=>[],'statuses'=>$statusLabels,'priorities'=>$priorityLabels];
$logScopeQuery=$logSelection['deleted']?'&deleted=1':'';
?>
<div class="page-content it-fault-page" data-it-faults data-fault-timezone="<?= e($localZone->getName()) ?>" data-live-module="it-faults" data-live-revision="<?= e($liveRevision ?? 0) ?>" data-log-selection-month="<?= e($faultData['month']) ?>" data-can-manage="<?= !empty($faultData['can_manage']) ? '1' : '0' ?>">
  <section class="page-intro it-fault-intro">
    <div><span class="status-pill"><i></i>IT support log</span><h2 data-site-edit-key="it_faults.heading">IT Log</h2><p data-site-edit-key="it_faults.introduction">Report an issue or suggestion, follow its progress and keep the full history together.</p><span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span></div>
    <div class="page-intro-actions"><a class="button ghost button-link" href="<?= e(hub_url('/tools/it-faults/summary?month=' . rawurlencode($faultData['month']).$logScopeQuery)) ?>">Printable summary</a><?php if (ERCHub\ObserverAccess::canWriteModule($user, 'it_faults') && !$logSelection['deleted']): ?><button class="button primary" type="button" data-new-fault>Add IT entry <span>+</span></button><?php endif; ?></div>
  </section>

  <nav class="module-month-nav fault-month-nav panel" aria-label="IT Log month">
    <a class="month-step" href="<?= e(hub_url('/tools/it-faults?month=' . $faultData['previous_month'].$logScopeQuery)) ?>" aria-label="Previous month"><span class="ui-chevron left" aria-hidden="true"></span></a>
    <label class="module-month-picker"><input type="month" value="<?= e($faultData['month']) ?>" max="<?= e($faultData['current_month']) ?>" data-fault-month aria-label="Choose IT Log month"></label>
    <?php if ($faultData['next_month']): ?><a class="month-step" href="<?= e(hub_url('/tools/it-faults?month=' . $faultData['next_month'].$logScopeQuery)) ?>" aria-label="Next month"><span class="ui-chevron right" aria-hidden="true"></span></a><?php else: ?><span class="month-step disabled" aria-hidden="true"><span class="ui-chevron right"></span></span><?php endif; ?>
    <?php if ($faultData['month'] !== $faultData['current_month']): ?><a class="button ghost button-link" href="<?= e(hub_url('/tools/it-faults?month=' . $faultData['current_month'].$logScopeQuery)) ?>">This month</a><?php endif; ?>
    <strong><?= e($faultData['month_label']) ?></strong>
  </nav>

  <section class="fault-stat-grid compact-stats" aria-label="IT Log summary">
    <?php $statCards = [];
    foreach (['active' => ['Active this month', 'desktop-tower', 'active'], 'open' => ['Awaiting triage', 'tray', ''], 'investigating' => ['Investigating', 'magnifying-glass', ''], 'resolved' => ['Resolved', 'check-circle', '']] as $statKey => [$statLabel, $statIcon, $statTone]) {
        $statCards[] = ['label' => $statLabel, 'value' => $faultData['stats'][$statKey], 'icon_name' => $statIcon, 'class' => 'panel ' . $statTone];
    }
    include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <section class="panel fault-log-shell operational-log-register">
    <header class="fault-log-toolbar">
      <div><span class="eyebrow"><?= e(mb_strtoupper($faultData['month_label'])) ?> · COMPANY IT LOG</span><h3>IT Issues and Suggestions</h3></div>
      <div class="fault-filter-bar">
        <?php $logSelectionPart='toggle'; include __DIR__.'/_log-selection.php'; ?>
        <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search IT entries" data-fault-search data-live-preserve="fault-search"></label>
        <label class="category-filter"><span class="sr-only">Status</span><select data-fault-status data-live-preserve="fault-status"><option value="">All statuses</option><?php foreach ($faultData['statuses'] as $status): ?><option value="<?= e($status) ?>"><?= e($statusLabels[$status] ?? ucfirst($status)) ?></option><?php endforeach; ?></select></label>
        <label class="category-filter"><span class="sr-only">Priority</span><select data-fault-priority data-live-preserve="fault-priority"><option value="">All priorities</option><?php foreach ($faultData['priorities'] as $priority): ?><option value="<?= e($priority) ?>"><?= e($priorityLabels[$priority] ?? ucfirst($priority)) ?></option><?php endforeach; ?></select></label>
      </div>
    </header>
    <?php $logSelectionPart='toolbar'; include __DIR__.'/_log-selection.php'; ?>
    <?php if ($logSelection['deleted']): ?><p class="log-deleted-banner">Deleted IT entries — select entries to restore them. Their progress and history have been retained.</p><?php endif; ?>

    <div class="fault-list-head" aria-hidden="true"><span>Entry / details</span><span>Category</span><span>Device / component</span><span>Entered by</span><span>Progress</span><span>Date / time</span><span></span></div>
    <div class="fault-list" data-fault-list>
      <?php if ($faults === []): ?><div class="empty-state fault-empty" data-fault-empty><span>✓</span><strong>No <?= $logSelection['deleted']?'deleted ':'' ?>IT entries in <?= e($faultData['month_label']) ?></strong><p><?= $logSelection['deleted']?'Deleted entries can be restored here by a log manager.':'Use Add IT entry to report an issue or suggestion.' ?></p></div><?php endif; ?>
      <?php foreach ($faults as $fault): ?>
        <?php
          $assetLabel = $fault['asset_label'] ?? $fault['asset_name'];
          $search = mb_strtolower(implode(' ', [$fault['reference'], $fault['title'], $fault['description'], $fault['category'], $fault['component'] ?? '', $fault['location'] ?? '', $fault['asset_name'] ?? '', $assetLabel, $fault['reporter_name']]));
          $occurredAt = $fault['occurred_at'] ?? null;
          $workbookDate = $occurredAt ? null : $fault['source_reported_on'];
          $timestamp = $occurredAt ?? ($workbookDate ?: $fault['created_at']);
          $localTime = (new DateTimeImmutable($timestamp, $localZone))->setTimezone($localZone);
          $timeLabel = $occurredAt ? 'Occurred' : 'Reported';
          $descriptionPreview = preg_replace('/\s+/', ' ', trim((string) $fault['description']));
          $titleLead = rtrim(preg_replace('/\s+/', ' ', trim((string) $fault['title'])), '…');
        ?>
        <div class="log-select-entry" data-log-selection-entry data-live-key="fault-selection:<?= e($fault['id']) ?>">
        <?php $logSelectionRow=$fault; $logSelectionPart='checkbox'; include __DIR__.'/_log-selection.php'; ?>
        <button id="fault-<?= e($fault['id']) ?>" class="fault-row status-<?= e($fault['status']) ?> category-<?= e(strtolower($fault['category'])) ?>" type="button" data-fault-row data-fault-id="<?= e($fault['id']) ?>" data-log-select-row data-log-revision="<?= e($fault['revision'] ?? 1) ?>" data-log-can-update="<?= $logSelection['can_update'] && !$logSelection['deleted'] ? '1':'0' ?>" data-status="<?= e($fault['status']) ?>" data-priority="<?= e($fault['priority']) ?>" data-search="<?= e($search) ?>">
          <span class="fault-row-main"><span class="fault-row-ref"><b><?= e($fault['reference']) ?></b><em class="fault-priority priority-<?= e($fault['priority']) ?>"><?= e($priorityLabels[$fault['priority']] ?? ucfirst($fault['priority'])) ?></em></span><strong><?= e($fault['title']) ?></strong><?php if ($descriptionPreview !== $titleLead && !str_starts_with($descriptionPreview, $titleLead)): ?><small><?= e(mb_strimwidth($descriptionPreview, 0, 115, '…')) ?></small><?php endif; ?></span>
          <span class="fault-row-category"><span class="fault-cell-label">Category</span><em class="fault-category category-<?= e(strtolower($fault['category'])) ?>"><?= e($fault['category']) ?></em></span>
          <span class="fault-row-device"><span class="fault-cell-label">Device</span><strong class="fault-asset-list"><?= e($assetLabel ?: 'Not specified') ?></strong><?php if ($fault['component'] || $fault['location']): ?><small><?= e(implode(' · ', array_filter([$fault['component'] ?? '', $fault['location'] ?? '']))) ?></small><?php endif; ?></span>
          <span class="fault-row-people"><span class="fault-cell-label">Entered by</span><strong title="<?= e($fault['reporter_name']) ?>"><?= e($fault['reporter_name']) ?></strong></span>
          <span class="fault-row-progress"><span class="fault-cell-label">Progress</span><em class="fault-status status-<?= e($fault['status']) ?>"><?= e($statusLabels[$fault['status']] ?? ucfirst($fault['status'])) ?></em></span>
          <time datetime="<?= e($timestamp) ?>" title="<?= e($timeLabel . ' ' . $localTime->format($workbookDate ? 'j M Y' : 'j M Y, H:i')) ?>"><span class="fault-cell-label"><?= e($timeLabel) ?></span><strong><?= e($localTime->format($workbookDate ? 'j M' : 'H:i')) ?></strong><small><?= e($localTime->format($workbookDate ? 'Y' : 'D j M Y')) ?><?= $workbookDate ? ' · workbook' : '' ?></small></time>
          <span class="fault-row-arrow"><i class="ui-chevron right" aria-hidden="true"></i></span>
        </button>
        </div>
      <?php endforeach; ?>
      <div class="empty-state fault-empty" data-fault-filter-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong>No matching entries</strong><p>Try changing the search or filters.</p></div>
    </div>
  </section>
</div>
<?php $logSelectionPart='dialog'; include __DIR__.'/_log-selection.php'; ?>

<dialog class="overlay-dialog fault-report-dialog" data-fault-report-dialog aria-labelledby="fault-report-title">
  <form data-fault-report-form>
    <header class="dialog-head"><div><span class="dialog-kicker" data-fault-report-kicker>NEW IT ENTRY</span><h2 id="fault-report-title">Issue or suggestion?</h2><p data-fault-report-help>Give enough detail for the team to understand and follow it up.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body fault-report-body">
      <div class="form-grid fault-report-heading no-margin">
        <label>Short title<input type="text" name="title" maxlength="180" required placeholder="For example: Pod 3 cannot connect to Wi-Fi"></label>
        <div>
          <label>Occurred At<input type="datetime-local" name="occurred_at" required aria-describedby="fault-occurrence-zone"></label>
          <small id="fault-occurrence-zone"><?= e($localZone->getName() === 'Europe/London' ? 'UK time' : str_replace('_', ' ', $localZone->getName())) ?></small>
        </div>
      </div>
      <div class="form-grid two-columns no-margin">
        <label>Category<select name="category"><?php foreach ($faultData['categories'] as $category): ?><option value="<?= e($category) ?>"><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label>Impact<select name="priority"><?php foreach ($faultData['priorities'] as $priority): ?><option value="<?= e($priority) ?>" <?= $priority === 'normal' ? 'selected' : '' ?>><?= e($priorityLabels[$priority] ?? ucfirst($priority)) ?></option><?php endforeach; ?></select></label>
        <label>Component <em>optional</em><select name="component"><option value="">Not specified</option><?php foreach ($faultData['components'] as $component): ?><option value="<?= e($component) ?>"><?= e($component) ?></option><?php endforeach; ?></select></label>
        <label>Location <em>optional</em><input type="text" name="location" maxlength="160" placeholder="Station, office or room"></label>
      </div>
      <fieldset class="fault-pod-picker" data-fault-pods aria-describedby="fault-pod-help">
        <legend>Affected Pods</legend>
        <div class="fault-pod-caption">
          <p id="fault-pod-help" data-fault-pod-help>Select one or more Pods.</p>
          <div class="fault-pod-summary">
            <label class="fault-pod-option fault-pod-select-all">
              <input type="checkbox" value="All Pods" data-fault-all-pods>
              <span class="fault-pod-chip">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path class="fault-pod-check" d="m3.5 8 3 3 6-6"/><path class="fault-pod-mixed" d="M4 8h8"/></svg>
                All Pods
              </span>
            </label>
            <span class="fault-pod-count" role="status" data-fault-pod-count>0 selected</span>
          </div>
        </div>
        <div class="fault-pod-options">
          <?php foreach ($faultData['assets'] as $asset): ?>
            <label class="fault-pod-option">
              <input type="checkbox" value="<?= e($asset) ?>" data-fault-pod>
              <span class="fault-pod-chip">
                <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3.5 8 3 3 6-6"/></svg>
                <?= e($asset) ?>
              </span>
            </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <label class="stacked-field">Details<textarea name="description" maxlength="5000" required placeholder="Describe the issue or the improvement you are suggesting."></textarea></label>
      <aside class="form-information"><span>i</span><p data-fault-report-information>Do not include passwords. Administrators and anyone granted IT management power will be alerted automatically.</p></aside>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Add to IT Log</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog fault-detail-dialog" data-fault-detail-dialog aria-labelledby="fault-detail-title">
  <div class="fault-detail-shell">
    <header class="dialog-head"><div><span class="dialog-kicker" data-fault-reference>IT LOG</span><h2 id="fault-detail-title" data-fault-detail-title>Entry details</h2><p data-fault-detail-subtitle>Loading the complete IT log…</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body fault-detail-body" data-fault-detail><div class="fault-detail-loading"><span></span><strong>Loading fault history</strong></div></div>
  </div>
</dialog>
