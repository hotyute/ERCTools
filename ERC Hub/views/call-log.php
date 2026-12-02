<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
$calls = $callData['calls'];
$statusLabels = ['open' => 'Open', 'follow_up' => 'Follow-up', 'waiting' => 'Waiting', 'completed' => 'Completed'];
$categoryOptions = $callData['category_options'] ?? [];
$priorityOptions = $callData['priority_options'] ?? [];
$priorityLabels = array_column($priorityOptions, 'name', 'code');
$callSearch = $callData['search'] ?? ['query' => [], 'period' => 'month', 'active' => false, 'chips' => []];
$callQuery = ['month' => $callData['month']] + $callSearch['query'] + (!empty($callData['deleted']) ? ['deleted' => '1'] : []);
$callQueryString = http_build_query($callQuery);
$callState = json_encode([
    'calls' => $calls,
    'categories' => $callData['categories'],
    'category_options' => $categoryOptions,
    'priorities' => $callData['priorities'],
    'priority_options' => $priorityOptions,
    'statuses' => $callData['statuses'],
    'users' => $callData['users'],
    'month' => $callData['month'],
    'current_month' => $callData['current_month'],
    'search' => $callSearch,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$localZone = new DateTimeZone(date_default_timezone_get());
$logSelection = ['prefix'=>'call','path'=>'/tools/call-log','endpoint'=>'/api/call-log/selection','month'=>$callData['month'],
    'deleted'=>!empty($callData['deleted']),'start'=>!empty($callData['deleted']) || ($_GET['select'] ?? '')==='1',
    'can_update'=>ERCHub\ObserverAccess::canWriteModule($user, 'call_log'),'can_delete'=>ERCHub\OperationalLogSelection::manager('calls',$user),
    'users'=>$callData['users'],'statuses'=>$statusLabels,
    'priorities'=>array_column(array_filter($priorityOptions,static fn(array $item):bool=>!empty($item['active'])),'name','code')];
$logScopeQuery=$logSelection['deleted']?'&deleted=1':'';
?>
<div class="page-content call-log-page" data-call-log data-live-module="calls" data-live-revision="<?= e($liveRevision ?? 0) ?>" data-log-selection-month="<?= e($callData['month']) ?>" data-log-selection-query="<?= e($callQueryString) ?>">
  <template data-call-log-state><?= e($callState) ?></template>
  <section class="page-intro call-log-intro">
    <div><span class="status-pill"><i></i>Shared incoming-call register</span><h2 data-site-edit-key="call_log.heading">Call Log</h2><p data-site-edit-key="call_log.introduction">Record every incoming call quickly, then keep ownership, follow-ups and outcomes in one reliable timeline.</p><span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span></div>
    <div class="page-intro-actions"><a class="button ghost button-link" href="<?= e(hub_url('/tools/call-log/summary?' . $callQueryString)) ?>">Printable summary</a><?php if ($callSettings !== null && !$logSelection['deleted']): ?><button class="button ghost" type="button" data-manage-call-settings aria-haspopup="dialog">Call Log settings</button><?php endif; ?><?php if (ERCHub\ObserverAccess::canWriteModule($user, 'call_log') && !$logSelection['deleted']): ?><button class="button primary" type="button" data-new-call>Log incoming call <span>+</span></button><?php endif; ?></div>
  </section>

  <nav class="module-month-nav call-month-nav panel" aria-label="Call Log month">
    <?php if ($callSearch['period'] !== 'month'): ?>
      <div class="call-search-period-label"><span class="eyebrow">Search Period</span><strong><?= e($callData['month_label']) ?></strong></div>
      <button class="button ghost" type="button" data-call-advanced-search aria-haspopup="dialog">Change Period</button>
      <a class="button ghost button-link" href="<?= e(hub_url('/tools/call-log?month=' . $callData['month'] . $logScopeQuery)) ?>">Back to Month</a>
    <?php else: ?>
    <a class="month-step" href="<?= e(hub_url('/tools/call-log?month=' . $callData['previous_month'].$logScopeQuery)) ?>" aria-label="Previous month"><span class="ui-chevron left" aria-hidden="true"></span></a>
    <label class="module-month-picker"><input type="month" value="<?= e($callData['month']) ?>" max="<?= e($callData['current_month']) ?>" data-call-month aria-label="Choose Call Log month"></label>
    <?php if ($callData['next_month']): ?><a class="month-step" href="<?= e(hub_url('/tools/call-log?month=' . $callData['next_month'].$logScopeQuery)) ?>" aria-label="Next month"><span class="ui-chevron right" aria-hidden="true"></span></a><?php else: ?><span class="month-step disabled" aria-hidden="true"><span class="ui-chevron right"></span></span><?php endif; ?>
    <?php if ($callData['month'] !== $callData['current_month']): ?><a class="button ghost button-link" href="<?= e(hub_url('/tools/call-log?month=' . $callData['current_month'].$logScopeQuery)) ?>">This month</a><?php endif; ?>
    <strong><?= e($callData['month_label']) ?></strong>
    <?php endif; ?>
  </nav>

  <section class="call-stat-grid compact-stats" aria-label="Call Log summary">
    <?php $statCards = [];
    foreach (['total' => [$callSearch['active'] ? 'Matching calls' : 'Calls this month', 'phone-incoming', ''], 'action' => ['Need action', 'arrow-bend-up-right', 'action'], 'overdue' => ['Overdue follow-ups', 'alarm', 'overdue'], 'completed' => ['Completed', 'check-circle', 'complete']] as $statKey => [$statLabel, $statIcon, $statTone]) {
        $statCards[] = ['label' => $statLabel, 'value' => $callData['stats'][$statKey], 'icon_name' => $statIcon, 'class' => 'panel ' . $statTone];
    }
    include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <section class="panel call-log-shell operational-log-register">
    <header class="call-log-toolbar">
      <div><span class="eyebrow"><?= e(mb_strtoupper($callData['month_label'])) ?> REGISTER</span><h3>Incoming calls and follow-ups</h3></div>
      <div class="call-filter-bar">
        <?php $logSelectionPart='toggle'; include __DIR__.'/_log-selection.php'; ?>
        <div class="search-field call-search-field"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" aria-label="Filter displayed calls" placeholder="Filter displayed calls" data-call-search data-live-preserve="call-search"><button class="call-advanced-toggle" type="button" data-call-advanced-search aria-label="Advanced Call Search" title="Advanced Search" aria-haspopup="dialog" aria-pressed="<?= $callSearch['active'] ? 'true' : 'false' ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9.5 3-.6 2.2-2 .9-2-.8-2.5 4.3L4 11v2l-1.6 1.4L4.9 19l2-.8 2 .9.6 2.2h5l.6-2.2 2-.9 2 .8 2.5-4.3L20 13v-2l1.6-1.4L19.1 5l-2 .8-2-.9-.6-2.2z"/><circle cx="12" cy="12" r="3.5"/></svg></button></div>
        <label class="category-filter"><span class="sr-only">Status</span><select data-call-status data-live-preserve="call-status"><option value="">All statuses</option><?php foreach ($callData['statuses'] as $status): ?><option value="<?= e($status) ?>"><?= e($statusLabels[$status] ?? ucfirst($status)) ?></option><?php endforeach; ?></select></label>
        <label class="category-filter"><span class="sr-only">Category</span><select data-call-category data-live-preserve="call-category"><option value="">All categories</option><?php foreach ($callData['categories'] as $category): ?><option value="<?= e(mb_strtolower($category)) ?>"><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label class="category-filter"><span class="sr-only">Owner</span><select data-call-owner data-live-preserve="call-owner"><option value="">All owners</option><option value="unassigned">Unassigned</option><?php foreach ($callData['users'] as $person): ?><option value="<?= e($person['id']) ?>"><?= e($person['display_name'] ?: $person['username']) ?></option><?php endforeach; ?></select></label>
      </div>
    </header>
    <?php if ($callSearch['active']): ?>
      <div class="call-search-applied" aria-label="Active search filters">
        <div><strong><?= number_format($callData['stats']['total']) ?> Matching Calls</strong><span>All filters below must match.</span></div>
        <div class="call-search-chips"><?php foreach ($callSearch['chips'] as $chip): ?><span><b><?= e($chip['label']) ?></b> <?= e($chip['value']) ?></span><?php endforeach; ?></div>
        <div class="call-search-actions"><button type="button" class="button ghost" data-call-advanced-search>Edit Search</button><a class="button ghost button-link" href="<?= e(hub_url('/tools/call-log?month=' . $callData['month'] . $logScopeQuery)) ?>">Clear Search</a></div>
      </div>
    <?php endif; ?>
    <?php if (!empty($callData['truncated'])): ?><p class="call-search-limit" role="status">Showing the first <?= number_format(count($calls)) ?> of <?= number_format($callData['stats']['total']) ?> matching calls. Narrow the advanced search to find other records.</p><?php endif; ?>
    <?php $logSelectionPart='toolbar'; include __DIR__.'/_log-selection.php'; ?>
    <?php if ($logSelection['deleted']): ?><p class="log-deleted-banner">Deleted calls — select entries to restore them. Their workflow and history have been retained.</p><?php endif; ?>
    <div class="call-list-head" aria-hidden="true"><span>Call / subject</span><span>Category</span><span>Caller</span><span>Phone number</span><span>Entered by</span><span>Follow-up</span><span>Received</span><span></span></div>
    <div class="call-list" data-call-list>
      <?php if ($calls === []): ?><div class="empty-state call-empty" data-call-empty><span>☎</span><strong><?= $callSearch['active'] ? 'No Matching Calls' : 'No ' . ($logSelection['deleted'] ? 'deleted calls' : 'calls recorded') . ' in ' . e($callData['month_label']) ?></strong><p><?= $callSearch['active'] ? 'Try changing the search fields or period, or clear the search.' : ($logSelection['deleted']?'Deleted entries can be restored here by a log manager.':'Use Log incoming call as soon as the phone rings.') ?></p></div><?php endif; ?>
      <?php foreach ($calls as $call): ?>
        <?php
          $search = mb_strtolower(implode(' ', [$call['reference'], $call['caller_name'], $call['caller_email'] ?? '', $call['caller_number'] ?? '', $call['organisation'] ?? '', $call['subject'], $call['message'] ?? '', $call['category'], $call['assigned_to_name'], $call['created_by_name']]));
          $received = (new DateTimeImmutable($call['received_at']))->setTimezone($localZone);
          $phoneNumber = trim((string) ($call['caller_number'] ?? ''));
          $contactParts = array_values(array_filter([
              $call['caller_email'] ?? null,
              $call['organisation'] ?? null,
          ], static fn ($value): bool => trim((string) $value) !== ''));
        ?>
        <div class="log-select-entry" data-log-selection-entry data-live-key="call-selection:<?= e($call['id']) ?>">
        <?php $logSelectionRow=$call; $logSelectionPart='checkbox'; include __DIR__.'/_log-selection.php'; ?>
        <button id="call-<?= e($call['id']) ?>" class="call-row status-<?= e($call['status']) ?> priority-<?= e($call['priority_behaviour']) ?><?= $call['overdue'] ? ' overdue' : '' ?>" type="button" data-call-row data-call-id="<?= e($call['id']) ?>" data-log-select-row data-log-revision="<?= e($call['revision'] ?? 1) ?>" data-log-can-update="<?= !empty($call['can_manage']) ? '1':'0' ?>" data-status="<?= e($call['status']) ?>" data-category="<?= e(mb_strtolower($call['category'])) ?>" data-owner="<?= e($call['assigned_to_user_id'] ?? 'unassigned') ?>" data-search="<?= e($search) ?>">
          <span class="call-row-main">
            <span class="call-row-ref"><b><?= e($call['reference']) ?></b><em class="call-priority call-definition-pill" style="--call-definition-colour:<?= e($call['priority_colour']) ?>"><?= e($call['priority_label']) ?></em></span>
            <strong><?= e($call['subject']) ?></strong>
            <?php if (trim((string) $call['message']) !== ''): ?><small><?= e(mb_strimwidth(preg_replace('/\s+/', ' ', $call['message']), 0, 108, '…')) ?></small><?php endif; ?>
          </span>
          <span class="call-row-category"><span class="call-cell-label">Category</span><em class="call-category call-definition-pill" style="--call-definition-colour:<?= e($call['category_colour']) ?>"><?= e($call['category']) ?></em></span>
          <span class="call-row-caller"><span class="call-cell-label">Caller</span><strong><?= e($call['caller_name']) ?></strong><?php if ($contactParts !== []): ?><small><?= e(implode(' · ', $contactParts)) ?></small><?php endif; ?></span>
          <span class="call-row-phone"><span class="call-cell-label">Phone number</span><strong title="<?= e($phoneNumber) ?>"><?= e($phoneNumber === '' ? 'Not recorded' : $phoneNumber) ?></strong></span>
          <span class="call-row-creator"><span class="call-cell-label">Entered by</span><strong title="<?= e($call['created_by_name']) ?>"><?= e($call['created_by_name']) ?></strong></span>
          <span class="call-row-owner"><span class="call-cell-label">Follow-up</span><span class="call-row-status-line"><em class="call-status status-<?= e($call['status']) ?>"><?= e($statusLabels[$call['status']] ?? ucfirst($call['status'])) ?></em><?php if ($call['overdue']): ?><em class="call-overdue">Overdue</em><?php endif; ?></span><strong><?= e($call['assigned_to_name'] ?: ($call['action_required'] ? 'Unassigned' : 'No action needed')) ?></strong><?php if ($call['follow_up_at'] || $call['action_required']): ?><small><?= $call['follow_up_at'] ? 'Due ' . e((new DateTimeImmutable($call['follow_up_at']))->setTimezone($localZone)->format('j M, H:i')) : 'No due date' ?></small><?php endif; ?></span>
          <time datetime="<?= e($call['received_at']) ?>"><span class="call-cell-label">Received</span><strong><?= e($received->format('H:i')) ?></strong><small><?= e($received->format('D j M')) ?></small></time>
          <span class="call-row-arrow"><i class="ui-chevron right" aria-hidden="true"></i></span>
        </button>
        </div>
      <?php endforeach; ?>
      <div class="empty-state call-empty" data-call-filter-empty hidden><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><strong>No matching calls</strong><p>Try changing the search or filters.</p></div>
    </div>
  </section>
</div>
<?php include __DIR__ . '/_call-search.php'; ?>
<?php $logSelectionPart='dialog'; include __DIR__.'/_log-selection.php'; ?>

<dialog class="overlay-dialog call-create-dialog" data-call-create-dialog aria-labelledby="call-create-title">
  <form data-call-create-form>
    <header class="dialog-head"><div><span class="dialog-kicker">INCOMING CALL</span><h2 id="call-create-title">Log the call while it is fresh</h2><p>Capture the essentials now; follow-up details can be updated later.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-create-body">
      <div class="form-grid no-margin call-contact-grid">
        <label>Received<input type="datetime-local" name="received_at" value="<?= e(date('Y-m-d\TH:i')) ?>" required></label>
        <label>Caller name<input type="text" name="caller_name" maxlength="160" required autocomplete="off" placeholder="Who is calling?"></label>
        <label>Phone number<input type="tel" name="caller_number" maxlength="80" required autocomplete="off" placeholder="Number or extension"></label>
        <label>Email <em>optional</em><input type="text" inputmode="email" name="caller_email" maxlength="254" autocomplete="email" placeholder="Email or source reference"></label>
        <label class="call-organisation-field">Organisation <em>optional</em><input type="text" name="organisation" maxlength="160" autocomplete="off" placeholder="Company or department"></label>
        <label>Category<select name="category" data-call-category-choice><?php foreach ($categoryOptions as $category): ?><?php if ($category['active']): ?><option value="<?= e($category['name']) ?>"><?= e($category['name']) ?></option><?php endif; ?><?php endforeach; ?></select></label>
        <label>Priority<select name="priority" data-call-priority-choice><?php foreach ($priorityOptions as $priority): ?><?php if ($priority['active']): ?><option value="<?= e($priority['code']) ?>" <?= $priority['code'] === 'normal' ? 'selected' : '' ?>><?= e($priority['name']) ?></option><?php endif; ?><?php endforeach; ?></select></label>
      </div>
      <label class="stacked-field">Subject<input type="text" name="subject" maxlength="180" required placeholder="What was the call about?"></label>
      <label class="stacked-field">Message or details <em>optional</em><textarea name="message" maxlength="5000" placeholder="Key information, request, reference numbers or promises made"></textarea></label>
      <label class="call-action-choice"><input type="checkbox" name="action_required" data-call-action-toggle><span class="call-action-box">✓</span><span><strong>This call needs follow-up</strong><small>Assign an owner or set a due date now.</small></span></label>
      <div class="call-follow-up-fields" data-call-follow-up-fields hidden>
        <label>Follow-up owner<select name="assigned_to_user_id"><option value="">Unassigned</option><?php foreach ($callData['users'] as $person): ?><option value="<?= e($person['id']) ?>"><?= e($person['display_name'] ?: $person['username']) ?> · <?= e($person['position']) ?></option><?php endforeach; ?></select></label>
        <label>Due date <em>optional</em><input type="datetime-local" name="follow_up_at"></label>
      </div>
    </div>
    <footer class="dialog-foot"><span class="call-form-hint">Ctrl+Enter to save</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save call</button></footer>
  </form>
</dialog>
<?php if ($callSettings !== null): require __DIR__ . '/call-log-settings.php'; endif; ?>

<dialog class="overlay-dialog call-detail-dialog" data-call-detail-dialog aria-labelledby="call-detail-title">
  <div class="call-detail-shell">
    <header class="dialog-head"><div><span class="dialog-kicker" data-call-reference>CALL RECORD</span><h2 id="call-detail-title" data-call-detail-title>Call details</h2><p data-call-detail-subtitle>Loading the complete call history…</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-detail-body" data-call-detail><div class="call-detail-loading"><span></span><strong>Loading call record</strong></div></div>
  </div>
</dialog>

<dialog class="overlay-dialog call-action-dialog call-edit-dialog" data-call-edit-dialog aria-labelledby="call-edit-title">
  <form data-call-edit-form>
    <header class="dialog-head"><div><span class="dialog-kicker" data-call-action-reference>CALL RECORD</span><h2 id="call-edit-title">Edit recorded details</h2><p data-call-action-subtitle>Correct the information captured when the call was received.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-action-body">
      <div class="form-grid no-margin call-contact-grid">
        <label>Received<input type="datetime-local" name="received_at" required></label>
        <label>Caller name<input name="caller_name" maxlength="160" required autocomplete="off"></label>
        <label>Email<input name="caller_email" maxlength="254" inputmode="email" autocomplete="email"></label>
        <label>Phone number<input type="tel" name="caller_number" maxlength="80"></label>
        <label class="call-organisation-field">Organisation<input name="organisation" maxlength="160"></label>
        <label>Category<select name="category" data-call-category-choice></select></label>
        <label>Priority<select name="priority" data-call-priority-choice></select></label>
      </div>
      <label class="stacked-field">Subject<input name="subject" maxlength="180" required></label>
      <label class="stacked-field">Original call message<textarea name="message" maxlength="5000" placeholder="The details originally recorded for this call"></textarea></label>
    </div>
    <footer class="dialog-foot"><button class="text-button" type="button" data-dialog-close>Back to call</button><span></span><span></span><button class="button primary" type="submit">Save details</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog call-action-dialog call-workflow-dialog" data-call-workflow-dialog aria-labelledby="call-workflow-title">
  <form data-call-workflow-form>
    <header class="dialog-head"><div><span class="dialog-kicker" data-call-action-reference>CALL RECORD</span><h2 id="call-workflow-title">Manage follow-up</h2><p data-call-action-subtitle>Update ownership, importance, due date and outcome.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-action-body">
      <div class="form-grid three-columns no-margin">
        <label>Status<select name="status" data-call-status-choice></select></label>
        <label>Priority<select name="priority" data-call-priority-choice></select></label>
        <label>Follow-up owner<select name="assigned_to_user_id"></select></label>
      </div>
      <div class="call-management-row">
        <label class="call-action-choice compact"><input type="checkbox" name="action_required"><span class="call-action-box">✓</span><span><strong>Action required</strong><small>Keep this call in the follow-up workload.</small></span></label>
        <label>Follow-up due<input type="datetime-local" name="follow_up_at"></label>
      </div>
      <label class="stacked-field">Outcome or resolution<textarea name="outcome" maxlength="5000" placeholder="Required when marking the call completed"></textarea></label>
    </div>
    <footer class="dialog-foot"><button class="text-button" type="button" data-dialog-close>Back to call</button><span></span><span class="call-form-hint">Every change is added to the timeline.</span><button class="button primary" type="submit">Save workflow</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog small-dialog call-action-dialog call-note-dialog" data-call-note-dialog aria-labelledby="call-note-title">
  <form data-call-note-form>
    <header class="dialog-head"><div><span class="dialog-kicker" data-call-action-reference>CALL RECORD</span><h2 id="call-note-title">Add a note</h2><p data-call-action-subtitle>Add a callback, update or action taken to the permanent record.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-action-body"><label class="stacked-field">Note<textarea name="message" maxlength="3000" required autofocus placeholder="What happened next?"></textarea></label></div>
    <footer class="dialog-foot"><button class="text-button" type="button" data-dialog-close>Back to call</button><span></span><span></span><button class="button primary" type="submit">Add note</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog call-action-dialog call-history-dialog" data-call-history-dialog aria-labelledby="call-history-title">
  <div class="call-history-shell">
    <header class="dialog-head"><div><span class="dialog-kicker" data-call-action-reference>CALL RECORD</span><h2 id="call-history-title">Call timeline</h2><p data-call-action-subtitle>Every saved change and note in chronological context.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body call-history-body" data-call-history-body></div>
    <footer class="dialog-foot"><span></span><span></span><button class="button primary" type="button" data-dialog-close>Back to call</button></footer>
  </div>
</dialog>
