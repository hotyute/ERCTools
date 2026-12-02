<?php
$brew = is_array($brewFundData ?? null) ? $brewFundData : [];
$brewStats = is_array($brew['stats'] ?? null) ? $brew['stats'] : [];
$brewManager = is_array($brew['manager'] ?? null) ? $brew['manager'] : null;
$brewLatestCheck = is_array($brew['latest_check'] ?? null) ? $brew['latest_check'] : null;
$brewTimezone = new DateTimeZone('Europe/London');
$brewActivityPeriod = (string) ($brew['activity_period'] ?? (new DateTimeImmutable('now', $brewTimezone))->format('Y-m'));
$brewActivityLabel = (string) ($brew['activity_label'] ?? (new DateTimeImmutable($brewActivityPeriod . '-01'))->format('F Y'));
$brewTrackerPeriod = (string) ($brew['period_start'] ?? '');
$brewActivityUrl = static fn (string $activity): string => hub_url('/tools/brew-fund?' . http_build_query(array_filter([
    'period' => $brewTrackerPeriod,
    'activity' => $activity,
], static fn (string $value): bool => $value !== '')));
$brewTrackerUrl = static fn (string $period): string => hub_url('/tools/brew-fund?' . http_build_query([
    'period' => $period,
    'activity' => $brewActivityPeriod,
]));
$brewMoney = static fn (mixed $value): string => '£' . number_format((float) $value, 2);
$brewSignedMoney = static function (mixed $value) use ($brewMoney): string {
    $number = (float) $value;
    return ($number > 0 ? '+' : ($number < 0 ? '−' : '')) . $brewMoney(abs($number));
};
$brewScenarioLabels = [
    'cash_contribution' => 'Cash contribution',
    'personal_purchase' => 'Receipt contribution',
    'tin_purchase' => 'Tin-funded purchase',
    'mixed_contribution' => 'Receipt + cash',
    'reimbursement' => 'Reimbursement',
    'refund' => 'Refund',
    'adjustment' => 'Correction',
    'legacy_cash_contribution' => 'Cash contribution',
    'legacy_personal_purchase' => 'Receipt contribution',
    'legacy_tin_purchase' => 'Tin-funded purchase',
    'legacy_mixed_contribution' => 'Receipt + cash',
];
$brewState = json_encode(
    $brew,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_INVALID_UTF8_SUBSTITUTE
);
$brewActiveMembers = array_values(array_filter(
    is_array($brew['members'] ?? null) ? $brew['members'] : [],
    static fn (array $member): bool => !empty($member['active'])
));
$brewSettings = is_array($brew['settings'] ?? null) ? $brew['settings'] : [];
$brewVisibleChecks = max(1, min(50, (int) ($brewSettings['brew_visible_check_count'] ?? 5)));
$brewQuickEntryEnabled = (string) ($brewSettings['brew_quick_entry_model_enabled'] ?? '1') === '1';
?>
<div class="page-content brew-fund-page" data-brew-fund data-live-module="brew-fund" data-live-revision="<?= e($liveRevision ?? ($brew['revision'] ?? 0)) ?>" data-can-manage="<?= !empty($brew['can_manage']) ? '1' : '0' ?>" data-can-edit-counts="<?= !empty($brew['can_edit_counts']) ? '1' : '0' ?>" data-can-assign="<?= !empty($brew['can_assign_manager']) ? '1' : '0' ?>" data-can-verify="<?= !empty($brew['can_verify_counts']) ? '1' : '0' ?>">
  <template data-brew-state><?= e($brewState) ?></template>

  <section class="page-intro brew-fund-intro">
    <div>
      <span class="status-pill"><i></i>Reconciled workplace fund</span>
      <h2 data-site-edit-key="brew_fund.heading">Brew Fund</h2>
      <p data-site-edit-key="brew_fund.introduction">One clear record for monthly contributions, receipts, purchases and every physical tin check.</p>
      <span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span>
    </div>
    <div class="brew-hero-actions">
      <?php if (!empty($brew['can_assign_manager'])): ?><button class="button ghost" type="button" data-brew-assign>Change manager</button><?php endif; ?>
      <?php if (!empty($brew['can_manage'])): ?>
        <button class="button ghost" type="button" data-brew-members>Members</button>
        <button class="button ghost" type="button" data-brew-count>Count tin</button>
        <button class="button primary" type="button" data-brew-add-entry>Add entry <span>+</span></button>
      <?php endif; ?>
    </div>
  </section>

  <section class="brew-steward-banner <?= $brewManager === null ? 'unassigned' : '' ?>">
    <span class="brew-steward-mark" aria-hidden="true">£</span>
    <div>
      <small>ACTIVE FUND MANAGER</small>
      <?php if ($brewManager !== null): ?>
        <strong><?= e($brewManager['display_name'] ?: $brewManager['username']) ?></strong>
        <p><?= !empty($brew['can_manage']) ? 'You have the single write key. Every change is audited.' : 'Everyone can view the record; only this assigned person can change it.' ?></p>
      <?php else: ?>
        <strong>No manager assigned</strong>
        <p>An Administrator or someone granted assignment power must choose one person before the record can be changed.</p>
      <?php endif; ?>
    </div>
    <span class="brew-access-chip <?= !empty($brew['can_manage']) ? 'write' : 'read' ?>"><?= !empty($brew['can_manage']) ? 'WRITE ACCESS' : 'READ ONLY' ?></span>
  </section>

  <section class="brew-stat-grid compact-stats" aria-label="Brew Fund summary">
    <?php $statCards = [
      ['label' => 'Cash expected in tin', 'value' => $brewMoney($brewStats['current_balance'] ?? 0), 'class' => 'panel primary', 'icon' => '£', 'icon_class' => 'brew-stat-icon', 'label_first' => true, 'detail_tag' => 'em',
        'detail' => !empty($brewStats['last_check_at']) ? 'Anchored to the latest physical count' : 'No physical count yet'],
      ['label' => 'Contributions · ' . $brew['activity_short_label'], 'value' => $brewMoney($brewStats['month_contributions'] ?? 0), 'class' => 'panel', 'icon' => '↗', 'icon_class' => 'brew-stat-icon income', 'label_first' => true, 'detail_tag' => 'em',
        'detail' => (float) ($brewStats['unallocated_credit'] ?? 0) > 0 ? $brewMoney($brewStats['unallocated_credit']) . ' waiting to allocate' : 'Contribution credits allocated'],
      ['label' => 'Purchases · ' . $brew['activity_short_label'], 'value' => $brewMoney($brewStats['month_spend'] ?? 0), 'class' => 'panel', 'icon' => '↘', 'icon_class' => 'brew-stat-icon spend', 'label_first' => true, 'detail_tag' => 'em', 'detail' => 'Receipt and tin-funded spending'],
      ['label' => 'Last count · ' . $brew['activity_short_label'], 'value' => $brewStats['last_check_variance'] === null ? 'Not checked' : $brewSignedMoney($brewStats['last_check_variance']), 'class' => 'panel', 'icon' => '≠', 'icon_class' => 'brew-stat-icon variance', 'label_first' => true, 'detail_tag' => 'em',
        'value_class' => (float) ($brewStats['last_check_variance'] ?? 0) < 0 ? 'negative' : '',
        'detail' => $brewStats['last_check_variance'] === null ? 'No physical check in this month' : (abs((float) $brewStats['last_check_variance']) < .005 ? 'Count matched the record' : 'Recorded for reconciliation')],
    ]; include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <section class="panel brew-month-record" aria-label="Activity record month">
    <span class="brew-month-record-mark" aria-hidden="true">31</span>
    <div class="brew-month-record-copy"><small>ACTIVITY RECORD MONTH</small><strong><?= e($brewActivityLabel) ?></strong><p><?= e($brew['activity_entry_count']) ?> ledger <?= (int) $brew['activity_entry_count'] === 1 ? 'entry' : 'entries' ?> · <?= e($brew['activity_check_count']) ?> physical <?= (int) $brew['activity_check_count'] === 1 ? 'check' : 'checks' ?></p></div>
    <nav class="brew-month-record-nav" aria-label="Change Brew Fund month">
      <a href="<?= e($brewActivityUrl((string) $brew['previous_activity_period'])) ?>" aria-label="Previous month">←</a>
      <label><input type="month" value="<?= e($brewActivityPeriod) ?>" data-brew-activity-month aria-label="Choose activity month"></label>
      <a href="<?= e($brewActivityUrl((string) $brew['next_activity_period'])) ?>" aria-label="Next month">→</a>
      <?php if (empty($brew['activity_is_current'])): ?><a class="current" href="<?= e($brewActivityUrl((new DateTimeImmutable('now', $brewTimezone))->format('Y-m'))) ?>">Current month</a><?php endif; ?>
    </nav>
  </section>

  <section class="brew-layout">
    <div class="brew-main-column">
      <section class="panel brew-tracker-panel">
        <header class="brew-panel-head">
          <div><span class="eyebrow">£3 MONTHLY RECORD</span><h3>Contribution tracker</h3><p>Paid, part-paid, due and exempt months—without maintaining a separate grid.</p></div>
          <nav class="brew-period-nav" aria-label="Contribution months">
            <a href="<?= e($brewTrackerUrl((string) $brew['previous_period'])) ?>" aria-label="Previous six months">←</a>
            <span><?= e((new DateTimeImmutable($brew['periods'][0]['date']))->format('M Y')) ?> – <?= e((new DateTimeImmutable($brew['periods'][5]['date']))->format('M Y')) ?></span>
            <a href="<?= e($brewTrackerUrl((string) $brew['next_period'])) ?>" aria-label="Next six months">→</a>
          </nav>
        </header>
        <div class="brew-tracker-scroll">
          <div class="brew-tracker-grid" style="--brew-periods: <?= e(count($brew['periods'])) ?>">
            <div class="brew-tracker-person-head">Member</div>
            <?php foreach ($brew['periods'] as $period): ?><div class="brew-tracker-month<?= !empty($period['is_current']) ? ' current' : '' ?>"><strong><?= e($period['label']) ?></strong><small><?= e($period['year']) ?></small></div><?php endforeach; ?>
            <?php foreach ($brew['tracker'] as $row): ?>
              <?php $member = $row['member']; ?>
              <div class="brew-tracker-person">
                <span class="person-avatar" style="<?= e(hub_avatar_style($member)) ?>"><?= e(hub_initials($member)) ?></span>
                <span><strong><?= e($member['display_name']) ?></strong><small><?= $member['active'] ? e($brewMoney($member['monthly_due'])) . ' monthly' : 'Inactive' ?></small></span>
                <?php if (!empty($brew['can_manage'])): ?><button type="button" data-brew-edit-member="<?= e($member['id']) ?>" aria-label="Edit <?= e($member['display_name']) ?>">•••</button><?php endif; ?>
              </div>
              <?php foreach ($row['cells'] as $cell): ?>
                <?php
                  $statusLabel = match ($cell['status']) {
                      'paid' => 'Paid', 'partial' => $brewMoney($cell['remaining']) . ' due', 'overdue' => 'Overdue',
                      'due' => 'Due', 'exempt' => 'Exempt', default => '—',
                  };
                ?>
                <?php if (!empty($brew['can_manage']) && $cell['status'] !== 'not_applicable'): ?>
                  <button class="brew-contribution-cell <?= e($cell['status']) ?>" type="button" data-brew-contribution data-member-id="<?= e($member['id']) ?>" data-member-name="<?= e($member['display_name']) ?>" data-period="<?= e($cell['period']) ?>" data-status="<?= e($cell['status']) ?>" data-due="<?= e($cell['amount_due']) ?>" data-paid="<?= e($cell['amount_paid']) ?>" data-paid-at="<?= e($cell['paid_at'] ?? '') ?>" data-notes="<?= e($cell['notes'] ?? '') ?>"><span><?= e($statusLabel) ?></span><small><?= $cell['status'] === 'paid' ? e($brewMoney($cell['amount_paid'])) : e($cell['period']) ?></small></button>
                <?php else: ?>
                  <div class="brew-contribution-cell <?= e($cell['status']) ?>"><span><?= e($statusLabel) ?></span><small><?= $cell['status'] === 'paid' ? e($brewMoney($cell['amount_paid'])) : e($cell['period']) ?></small></div>
                <?php endif; ?>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </div>
        </div>
        <footer class="brew-tracker-legend"><span class="paid">Paid</span><span class="partial">Part paid</span><span class="due">Due</span><span class="overdue">Overdue</span><span class="exempt">Exempt</span><?php if (!empty($brew['can_manage'])): ?><small>Click a month to correct its tracking record. Use Add entry when money or a receipt changes the fund.</small><?php endif; ?></footer>
      </section>
    </div>

    <section class="panel brew-ledger-panel">
        <header class="brew-panel-head ledger">
          <div><span class="eyebrow">MONTHLY ACTIVITY LEDGER</span><h3><?= e($brewActivityLabel) ?> money, receipts and purchases</h3><p>Every entry in this record month shows its separate effect on cash, contribution credit and spending.</p></div>
          <div class="brew-ledger-filters">
            <label class="search-field"><span>⌕</span><input type="search" placeholder="Search the ledger" data-brew-search data-live-preserve="brew-search"></label>
            <select data-brew-scenario-filter data-live-preserve="brew-scenario" aria-label="Filter entry type"><option value="">All activity</option><option value="contribution">Contributions</option><option value="purchase">Purchases</option><option value="adjustment">Corrections</option><option value="void">Void</option></select>
          </div>
        </header>
        <div class="brew-ledger-list" data-brew-ledger-list>
          <?php if (!empty($brew['entries'])): ?>
            <div class="brew-ledger-column-head" aria-hidden="true"><span></span><span>Recorded</span><span>Entry details</span><span>Person / source</span><span>Money effects</span><span>Receipt / notes</span><span></span></div>
          <?php endif; ?>
          <?php if (empty($brew['entries'])): ?><div class="empty-state" data-brew-ledger-empty><span>£</span><strong>No activity in <?= e($brewActivityLabel) ?></strong><p>Use the month controls above to browse another record month.</p></div><?php endif; ?>
          <?php foreach ($brew['entries'] as $entry): ?>
            <?php
              $itemSearch = implode(' ', array_map(static fn (array $item): string => (string) ($item['item_name'] ?? ''), $entry['items'] ?? []));
              $searchText = mb_strtolower(implode(' ', [$entry['description'], $itemSearch, $entry['person_name'], $entry['vendor'], $entry['category'], $entry['receipt_reference'], $entry['scenario']]));
              $filterType = str_contains((string) $entry['scenario'], 'contribution') || (float) $entry['contribution_credit'] > 0 ? 'contribution' : (str_contains((string) $entry['scenario'], 'purchase') || (float) $entry['expense_amount'] > 0 ? 'purchase' : 'adjustment');
              if ($entry['status'] === 'void') $filterType = 'void';
              $occurred = (new DateTimeImmutable($entry['occurred_at']))->setTimezone($brewTimezone);
            ?>
            <article class="brew-ledger-entry <?= $entry['status'] === 'void' ? 'void' : '' ?>" data-brew-ledger-entry data-entry-id="<?= e($entry['id']) ?>" data-search="<?= e($searchText) ?>" data-filter="<?= e($filterType) ?>">
              <span class="brew-entry-mark <?= e($filterType) ?>" aria-hidden="true"><?= $filterType === 'contribution' ? '↗' : ($filterType === 'purchase' ? '↘' : '±') ?></span>
              <div class="brew-entry-when"><time datetime="<?= e($entry['occurred_at']) ?>"><strong><?= e($occurred->format('j M Y')) ?></strong><small><?= e($occurred->format('H:i')) ?></small></time></div>
              <div class="brew-entry-details">
                <small>ITEMS / DETAILS</small>
                <?php if (!empty($entry['items'])): ?>
                  <div class="brew-entry-item-lines"><?php foreach ($entry['items'] as $item): ?><div><strong><?= e($item['item_name']) ?></strong><span><?= e(number_format((float) $item['quantity'], (float) $item['quantity'] == floor((float) $item['quantity']) ? 0 : 2)) ?> × <?= e($brewMoney($item['unit_amount'])) ?></span><b><?= e($brewMoney($item['line_total'])) ?></b></div><?php endforeach; ?></div>
                  <span class="brew-entry-summary"><?= e($entry['description']) ?></span>
                <?php else: ?>
                  <strong><?= e($entry['description']) ?></strong>
                <?php endif; ?>
                <span><?= e($brewScenarioLabels[$entry['scenario']] ?? ucwords(str_replace('_', ' ', $entry['scenario']))) ?></span>
              </div>
              <dl class="brew-entry-source">
                <div><dt>Person</dt><dd><?= e($entry['person_name'] ?: 'Fund / unassigned') ?></dd></div>
                <div><dt>Category / shop</dt><dd><?= e(implode(' · ', array_filter([$entry['category'], $entry['vendor']])) ?: 'Not recorded') ?></dd></div>
              </dl>
              <div class="brew-entry-money" aria-label="Money effects">
                <span class="cash <?= (float) $entry['cash_delta'] < 0 ? 'negative' : '' ?>"><small>Tin cash</small><strong><?= abs((float) $entry['cash_delta']) >= .005 ? e($brewSignedMoney($entry['cash_delta'])) : '—' ?></strong></span>
                <span class="credit <?= (float) $entry['contribution_credit'] < 0 ? 'negative' : '' ?>"><small>Contribution</small><strong><?= abs((float) $entry['contribution_credit']) >= .005 ? e($brewSignedMoney($entry['contribution_credit'])) : '—' ?></strong></span>
                <span class="expense <?= (float) $entry['expense_amount'] < 0 ? 'refund' : '' ?>"><small>Spending</small><strong><?= abs((float) $entry['expense_amount']) >= .005 ? e($brewSignedMoney($entry['expense_amount'])) : '—' ?></strong></span>
              </div>
              <dl class="brew-entry-record">
                <div><dt>Receipt / method</dt><dd><?= !empty($entry['receipt_reference']) ? '#' . e($entry['receipt_reference']) : 'No receipt' ?><?= $entry['payment_method'] ? ' · ' . e($entry['payment_method']) : '' ?></dd></div>
                <div><dt>Notes</dt><dd><?= e($entry['notes'] ?: 'None') ?></dd></div>
                <?php if ((float) $entry['contribution_credit'] > 0 && empty($entry['allocation_complete'])): ?><span class="brew-entry-allocation">Needs tracker allocation</span><?php endif; ?>
              </dl>
              <?php if (!empty($brew['can_manage']) && $entry['status'] === 'active'): ?><div class="brew-entry-actions"><button type="button" data-brew-edit-entry="<?= e($entry['id']) ?>">Edit</button><button class="danger-text" type="button" data-brew-void-entry="<?= e($entry['id']) ?>">Void</button></div><?php elseif ($entry['status'] === 'void'): ?><span class="brew-void-chip" title="<?= e($entry['void_reason']) ?>">VOID</span><?php endif; ?>
            </article>
          <?php endforeach; ?>
          <div class="empty-state brew-filter-empty" data-brew-filter-empty hidden><span>⌕</span><strong>No matching entries</strong><p>Try changing the search or activity filter.</p></div>
        </div>
      </section>

    <aside class="brew-side-column">
      <section class="panel brew-check-panel">
        <header><span><small>MONTHLY TIN CHECKS</small><h3><?= e($brewActivityLabel) ?></h3></span><?php if (!empty($brew['can_manage'])): ?><button type="button" data-brew-count>Count now</button><?php endif; ?></header>
        <div class="brew-check-list" data-brew-check-list>
          <?php if (empty($brew['checks'])): ?><div class="brew-side-empty"><span>≋</span><strong>No checks in <?= e($brewActivityLabel) ?></strong><small>Use another month or count the tin to create this month's reconciliation.</small></div><?php endif; ?>
          <?php foreach ($brew['checks'] as $checkIndex => $check): ?>
            <?php $checkedAt = (new DateTimeImmutable($check['occurred_at']))->setTimezone($brewTimezone); ?>
            <article class="<?= $check['status'] === 'void' ? 'void' : '' ?>" data-brew-check-row<?= $checkIndex >= $brewVisibleChecks ? ' data-brew-check-extra hidden' : '' ?>>
              <button class="brew-check-open" type="button" data-brew-view-check="<?= e($check['id']) ?>" aria-label="View the <?= e($checkedAt->format('j F Y, H:i')) ?> tin count and denomination breakdown">
                <span class="brew-check-dot <?= $check['variance'] !== null && abs((float) $check['variance']) >= .005 ? 'variance' : '' ?>"></span>
                <span class="brew-check-copy"><strong><?= e($brewMoney($check['total_amount'])) ?></strong><small><?= e($check['checked_by_name']) ?> · <time datetime="<?= e($check['occurred_at']) ?>"><?= e($checkedAt->format('j M, H:i')) ?></time></small><?php if ($check['variance'] !== null): ?><em class="<?= (float) $check['variance'] < 0 ? 'negative' : '' ?>"><?= e($brewSignedMoney($check['variance'])) ?> variance</em><?php endif; ?><?php if (!empty($check['verified'])): ?><span class="brew-check-verified">✓ Verified</span><?php endif; ?></span>
                <span class="brew-check-view-label">View count <span aria-hidden="true">→</span></span>
              </button>
              <?php if (!empty($brew['can_manage']) && $check['status'] === 'active'): ?><button type="button" data-brew-void-check="<?= e($check['id']) ?>" aria-label="Void this check">×</button><?php elseif ($check['status'] === 'void'): ?><b>VOID</b><?php endif; ?>
            </article>
          <?php endforeach; ?>
          <?php if (count($brew['checks']) > $brewVisibleChecks): ?><button class="brew-check-more" type="button" data-brew-check-toggle aria-expanded="false">View more (<?= e(count($brew['checks']) - $brewVisibleChecks) ?>) <span aria-hidden="true">⌄</span></button><?php endif; ?>
        </div>
      </section>

      <?php if ($brewQuickEntryEnabled): ?>
      <section class="panel brew-scenario-guide">
        <header><small>QUICK ENTRY MODEL</small><h3>Whatever happened, record the effect</h3></header>
        <ul>
          <li><span class="cash">£</span><p><strong>Cash put in the tin</strong><small>Raises tin cash and gives the person equal contribution credit.</small></p></li>
          <li><span class="receipt">▧</span><p><strong>Receipt as contribution</strong><small>Credits the buyer and records the purchase, without moving tin cash.</small></p></li>
          <li><span class="purchase">↘</span><p><strong>Purchase from the tin</strong><small>Reduces cash and records spending, without crediting a person.</small></p></li>
          <li><span class="mixed">±</span><p><strong>Mixed or unusual</strong><small>Receipt + coins, reimbursement, refunds and corrections stay explicit.</small></p></li>
        </ul>
      </section>
      <?php endif; ?>

      <?php if (!empty($brew['audit'])): ?>
        <details class="panel brew-audit-panel">
          <summary><span><small>CONTROL HISTORY</small><strong>Recent audited changes</strong></span><span class="ui-chevron"></span></summary>
          <div><?php foreach ($brew['audit'] as $audit): ?><article><i></i><span><strong><?= e(ucfirst(str_replace('_', ' ', $audit['action']))) ?></strong><small><?= e($audit['actor_name']) ?> · <time datetime="<?= e($audit['created_at']) ?>" data-relative-time><?= e($audit['created_at']) ?></time></small></span></article><?php endforeach; ?></div>
        </details>
      <?php endif; ?>
    </aside>
  </section>
</div>

<dialog class="overlay-dialog brew-check-detail-dialog" data-brew-check-detail-dialog aria-labelledby="brew-check-detail-title">
  <form method="dialog">
    <header class="dialog-head"><div><span class="dialog-kicker">PHYSICAL TIN CHECK</span><h2 id="brew-check-detail-title" data-brew-check-detail-title>Count details</h2><p data-brew-check-detail-subtitle>Full note and coin breakdown.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body brew-check-detail-body">
      <section class="brew-count-result brew-check-detail-summary" aria-label="Count totals"><div><small>Physical total</small><strong data-brew-check-total>£0.00</strong></div><div><small>Expected before count</small><strong data-brew-check-expected>£0.00</strong></div><div><small>Variance</small><strong data-brew-check-variance>£0.00</strong></div></section>
      <div class="brew-denomination-detail-grid" aria-label="Denomination breakdown">
        <?php foreach ($brew['denominations'] as $denomination => $value): ?>
          <?php $denominationClass = 'money-' . str_replace('.', '-', (string) $denomination); ?>
          <article class="<?= e($denominationClass) ?>" data-brew-check-denomination="<?= e($denomination) ?>" data-denomination-value="<?= e($value) ?>">
            <span><?= (float) $value >= 1 ? '£' . e(number_format((float) $value, 0)) : e(number_format((float) $value * 100, 0)) . 'p' ?></span>
            <strong data-brew-check-quantity>0</strong>
            <small data-brew-check-subtotal>£0.00</small>
          </article>
        <?php endforeach; ?>
      </div>
      <dl class="brew-check-detail-meta"><div><dt>Counted by</dt><dd data-brew-check-person>—</dd></div><div><dt>Status</dt><dd data-brew-check-status>—</dd></div><div class="wide" data-brew-check-verified-wrap hidden><dt>Administrator verification</dt><dd data-brew-check-verifier>—</dd></div><div class="wide"><dt>Count note</dt><dd data-brew-check-note>None recorded</dd></div><div class="wide" data-brew-check-void-wrap hidden><dt>Void reason</dt><dd data-brew-check-void-reason>—</dd></div></dl>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-brew-edit-check hidden>Edit count</button><button class="button ghost" type="button" data-brew-verify-check hidden>Verify &amp; confirm count</button><button class="button primary" type="submit">Close</button></footer>
  </form>
</dialog>

<?php if (!empty($brew['can_manage']) || !empty($brew['can_edit_counts'])): ?>
<dialog class="overlay-dialog brew-entry-dialog" data-brew-entry-dialog aria-labelledby="brew-entry-title">
  <form data-brew-entry-form>
    <input type="hidden" name="entry_id">
    <input type="hidden" name="scenario" value="cash_contribution">
    <header class="dialog-head"><div><span class="dialog-kicker" data-brew-entry-kicker>NEW LEDGER ENTRY</span><h2 id="brew-entry-title" data-brew-entry-title>What happened?</h2><p>Choose the closest scenario. The effects are calculated before anything is saved.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body brew-entry-body">
      <fieldset class="brew-scenario-picker"><legend>Entry type</legend>
        <button class="active" type="button" data-brew-scenario="cash_contribution"><span>£</span><strong>Cash in</strong><small>Money placed in tin</small></button>
        <button type="button" data-brew-scenario="personal_purchase"><span>▧</span><strong>Receipt</strong><small>Personal shop purchase</small></button>
        <button type="button" data-brew-scenario="tin_purchase"><span>↘</span><strong>Tin purchase</strong><small>Cash taken from tin</small></button>
        <button type="button" data-brew-scenario="mixed_contribution"><span>±</span><strong>Receipt + cash</strong><small>Both in one contribution</small></button>
        <button type="button" data-brew-scenario="reimbursement"><span>↩</span><strong>Reimburse</strong><small>Pay someone from tin</small></button>
        <button type="button" data-brew-scenario="refund"><span>↗</span><strong>Refund</strong><small>Money returned to tin</small></button>
        <button type="button" data-brew-scenario="adjustment"><span>≠</span><strong>Correction</strong><small>Set each effect directly</small></button>
      </fieldset>

      <div class="form-grid three-columns no-margin brew-entry-core">
        <label>When<input type="datetime-local" name="occurred_at" required></label>
        <label>Fund member <em>when applicable</em><select name="member_id"><option value="">No linked member</option><?php foreach ($brew['members'] as $member): ?><option value="<?= e($member['id']) ?>"><?= e($member['display_name']) ?><?= !$member['active'] ? ' · inactive' : '' ?></option><?php endforeach; ?></select></label>
        <label>Person name <em>optional</em><input type="text" name="person_name" maxlength="120" placeholder="If not a fund member"></label>
      </div>

      <div class="brew-amount-block" data-brew-standard-amount><label class="stacked-field">Amount<input type="number" name="amount" min="0.01" max="100000" step="0.01" inputmode="decimal" placeholder="0.00"></label></div>
      <div class="brew-amount-grid" data-brew-mixed-amount hidden><label class="stacked-field">Receipt purchase<input type="number" name="purchase_amount" min="0" max="100000" step="0.01" inputmode="decimal" value="0"></label><label class="stacked-field">Cash added to tin<input type="number" name="cash_amount" min="0" max="100000" step="0.01" inputmode="decimal" value="0"></label></div>
      <div class="brew-amount-grid three" data-brew-adjustment-amount hidden><label class="stacked-field">Tin cash change<input type="number" name="cash_delta" min="-100000" max="100000" step="0.01" inputmode="decimal" value="0"></label><label class="stacked-field">Contribution change<input type="number" name="contribution_credit" min="-100000" max="100000" step="0.01" inputmode="decimal" value="0"></label><label class="stacked-field">Spending change<input type="number" name="expense_amount" min="-100000" max="100000" step="0.01" inputmode="decimal" value="0"></label></div>

      <section class="brew-item-editor" data-brew-item-editor hidden>
        <header><span><small>PURCHASE BREAKDOWN</small><strong>Items on this entry</strong></span><b data-brew-items-total>£0.00</b></header>
        <div class="brew-item-editor-head" aria-hidden="true"><span>Item</span><span>Qty</span><span>Each</span><span>Line total</span><span></span></div>
        <div class="brew-item-editor-lines" data-brew-item-lines></div>
        <button class="inline-add-line" type="button" data-brew-add-item-line><span>+</span> Add new line</button>
      </section>

      <section class="brew-effect-preview" aria-live="polite"><span>THIS WILL RECORD</span><div><b data-brew-effect="cash">Tin cash £0.00</b><b data-brew-effect="credit">Contribution £0.00</b><b data-brew-effect="expense">Spending £0.00</b></div></section>

      <label class="brew-allocation-choice" data-brew-allocation><input type="checkbox" name="allocate" checked><span class="switch-control"></span><span><strong>Apply contribution credit to the tracker</strong><small>Starts with the oldest unpaid month unless you choose a later starting month.</small></span><input type="month" name="allocation_start_period" aria-label="Start allocation from month"></label>

      <div class="form-grid three-columns no-margin">
        <label>Description<input type="text" name="description" maxlength="500" placeholder="What was bought or contributed?"></label>
        <label>Category<select name="category"><option value="">Uncategorised</option><?php foreach ($brew['categories'] as $category): ?><option><?= e($category) ?></option><?php endforeach; ?></select></label>
        <label>Payment method<select name="payment_method"><option value="">Not specified</option><?php foreach ($brew['payment_methods'] as $method): ?><option><?= e($method) ?></option><?php endforeach; ?></select></label>
        <label>Shop / vendor <em>optional</em><input type="text" name="vendor" maxlength="160"></label>
        <details class="brew-receipt-number" data-brew-receipt-editor>
          <summary><span><small>Receipt number</small><strong data-brew-receipt-preview>Automatic</strong><em data-brew-receipt-mode>Assigned when saved</em></span><span class="brew-receipt-edit"><span aria-hidden="true">✎</span> <span data-brew-receipt-action>Edit</span></span></summary>
          <div id="brew-receipt-manual" data-brew-receipt-manual><div class="brew-receipt-fields"><label>Manual receipt number<input type="text" name="receipt_reference" maxlength="80" autocomplete="off" disabled aria-describedby="brew-receipt-feedback"></label><small id="brew-receipt-feedback" data-brew-receipt-feedback aria-live="polite">Each number can only be used once.</small></div></div>
        </details>
        <label>Notes <em>optional</em><input type="text" name="notes" maxlength="2000"></label>
      </div>
    </div>
    <footer class="dialog-foot"><span class="brew-dialog-help" data-brew-entry-help>Cash in increases both the tin and this member’s contribution credit.</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-brew-entry-submit>Save entry</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog brew-count-dialog" data-brew-count-dialog aria-labelledby="brew-count-title">
  <form data-brew-count-form>
    <input type="hidden" name="check_id">
    <header class="dialog-head"><div><span class="dialog-kicker" data-brew-count-kicker>PHYSICAL RECONCILIATION</span><h2 id="brew-count-title" data-brew-count-title>Count the tin</h2><p data-brew-count-description>Enter how many of each note and coin are present. The total and variance update immediately.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body brew-count-body">
      <label class="stacked-field brew-count-time">Counted at<input type="datetime-local" name="occurred_at" required></label>
      <?php if ($brewLatestCheck !== null): ?>
        <?php $brewLatestCheckAt = (new DateTimeImmutable($brewLatestCheck['occurred_at']))->setTimezone($brewTimezone); ?>
        <button class="brew-use-last-count" type="button" data-brew-use-last-count>
          <span class="brew-use-last-count-icon" aria-hidden="true">↺</span>
          <span><small>START FROM THE LAST ACTIVE COUNT</small><strong><?= e($brewMoney($brewLatestCheck['total_amount'])) ?> · <?= e($brewLatestCheckAt->format('j M Y, H:i')) ?></strong><em>Copies its note and coin quantities into this new count. The previous check stays unchanged.</em></span>
          <b data-brew-last-count-action>Use data →</b>
        </button>
      <?php endif; ?>
      <div class="brew-denomination-grid"><?php foreach ($brew['denominations'] as $denomination => $value): ?><?php $denominationClass = 'money-' . str_replace('.', '-', (string) $denomination); ?><label class="<?= e($denominationClass) ?>"><span><?= (float) $value >= 1 ? '£' . e(number_format((float) $value, 0)) : e(number_format((float) $value * 100, 0)) . 'p' ?></span><input type="number" name="count_<?= e(str_replace('.', '_', (string) $denomination)) ?>" min="0" max="9999" step="1" value="0" inputmode="numeric" data-denomination="<?= e($denomination) ?>" data-value="<?= e($value) ?>"></label><?php endforeach; ?></div>
      <section class="brew-count-result"><div><small>Physical total</small><strong data-brew-count-total>£0.00</strong></div><div><small>Expected before count</small><strong data-brew-count-expected><?= e($brewMoney($brewStats['current_balance'] ?? 0)) ?></strong></div><div><small>Estimated variance</small><strong data-brew-count-variance><?= e($brewSignedMoney(0 - (float) ($brewStats['current_balance'] ?? 0))) ?></strong></div></section>
      <aside class="form-information warning" data-brew-count-edit-note hidden><span>!</span><p>Saving a correction clears any previous verification. An Administrator can verify the revised count afterwards.</p></aside>
      <label class="stacked-field">Count note <em>optional</em><textarea name="notes" maxlength="1000" placeholder="Explain a known difference or anything unusual."></textarea></label>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-brew-count-submit>Save physical count</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog brew-member-dialog" data-brew-member-dialog aria-labelledby="brew-member-title">
  <form data-brew-member-form>
    <input type="hidden" name="member_id">
    <header class="dialog-head"><div><span class="dialog-kicker">CONTRIBUTION MEMBERS</span><h2 id="brew-member-title" data-brew-member-title>Manage fund members</h2><p>Link a person to an account, set their normal amount and pause tracking without deleting history.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body brew-member-body">
      <div class="brew-member-picker" data-brew-member-picker><?php foreach ($brew['members'] as $member): ?><button type="button" data-brew-member-choice="<?= e($member['id']) ?>"><span class="person-avatar" style="<?= e(hub_avatar_style($member)) ?>"><?= e(hub_initials($member)) ?></span><span><strong><?= e($member['display_name']) ?></strong><small><?= $member['active'] ? 'Active · ' . e($brewMoney($member['monthly_due'])) : 'Inactive' ?></small></span></button><?php endforeach; ?><button class="new" type="button" data-brew-new-member><span>+</span><strong>Add member</strong></button></div>
      <div class="brew-member-fields" data-brew-member-fields hidden>
        <div class="form-grid two-columns no-margin"><label>Linked account <em>optional</em><select name="user_id"><option value="">No linked account</option><?php foreach ($brew['assignment_users'] ?: hub_users()->all() as $account): ?><?php if (!array_key_exists('active', $account) || !empty($account['active'])): ?><option value="<?= e($account['id']) ?>"><?= e($account['display_name'] ?: $account['username']) ?> · <?= e($account['position']) ?></option><?php endif; ?><?php endforeach; ?></select></label><label>Name<input type="text" name="display_name" maxlength="120" required></label><label>Monthly amount<input type="number" name="monthly_due" min="0.01" max="1000" step="0.01" value="3.00" required></label><label class="brew-member-active"><input type="checkbox" name="active" checked><span class="switch-control"></span><span><strong>Active member</strong><small>Create due months while active.</small></span></label><label>Start month <em>optional</em><input type="month" name="start_period"></label><label>End month <em>optional</em><input type="month" name="end_period"></label></div>
        <label class="stacked-field">Notes <em>optional</em><textarea name="notes" maxlength="1000"></textarea></label>
      </div>
    </div>
    <footer class="dialog-foot"><button class="text-button" type="button" data-brew-member-back hidden>← Member list</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-brew-member-save hidden>Save member</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog brew-contribution-dialog" data-brew-contribution-dialog aria-labelledby="brew-contribution-title">
  <form data-brew-contribution-form>
    <input type="hidden" name="member_id"><input type="hidden" name="period">
    <header class="dialog-head"><div><span class="dialog-kicker">TRACKER CORRECTION</span><h2 id="brew-contribution-title" data-brew-contribution-title>Update contribution month</h2><p>This adjusts the monthly tracker only. It never silently moves cash or creates a purchase.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body brew-contribution-body">
      <aside class="form-information warning"><span>!</span><p>Use <strong>Record payment</strong> for real money or receipts. Manual corrections change the tracker only and remain audited.</p></aside>
      <div class="form-grid two-columns no-margin"><label>Status<select name="status"><option value="due">Due / unpaid</option><option value="partial">Part paid</option><option value="paid">Paid</option><option value="exempt">Exempt / N/A</option></select></label><label>Amount due<input type="number" name="amount_due" min="0.01" max="1000" step="0.01" required></label><label data-brew-partial-field>Amount paid<input type="number" name="amount_paid" min="0" max="1000" step="0.01"></label><label>Paid date <em>optional</em><input type="date" name="paid_at"></label></div>
      <label class="stacked-field">Tracker note <em>optional</em><textarea name="notes" maxlength="1000"></textarea></label>
    </div>
    <footer class="dialog-foot"><button class="text-button" type="button" data-brew-contribution-entry>Record payment</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save tracker change</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog brew-void-dialog" data-brew-void-dialog aria-labelledby="brew-void-title">
  <form data-brew-void-form><input type="hidden" name="target_type"><input type="hidden" name="target_id"><header class="dialog-head danger"><div><span class="dialog-kicker">AUDITED REVERSAL</span><h2 id="brew-void-title" data-brew-void-title>Void this record?</h2><p>It will stop affecting balances but remain visible in the history.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header><div class="dialog-body"><label class="stacked-field">Reason<textarea name="reason" minlength="3" maxlength="500" required placeholder="Why is this record being voided?"></textarea></label></div><footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button danger" type="submit">Void record</button></footer></form>
</dialog>
<?php endif; ?>

<?php if (!empty($brew['can_assign_manager'])): ?>
<dialog class="overlay-dialog brew-manager-dialog" data-brew-manager-dialog aria-labelledby="brew-manager-title">
  <form data-brew-manager-form>
    <header class="dialog-head"><div><span class="dialog-kicker">SINGLE WRITE KEY</span><h2 id="brew-manager-title">Assign the Brew Fund manager</h2><p>This immediately replaces the current manager. Only the selected account can change fund records.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body"><label class="stacked-field">Manager<select name="manager_user_id" required><option value="">Choose one active account</option><?php foreach ($brew['assignment_users'] as $account): ?><option value="<?= e($account['id']) ?>" <?= $brewManager !== null && (int) $brewManager['id'] === (int) $account['id'] ? 'selected' : '' ?>><?= e($account['display_name'] ?: $account['username']) ?> · <?= e($account['position']) ?></option><?php endforeach; ?></select></label><aside class="form-information"><span>1</span><p>There is always only one write key. People with assignment power may choose themselves, but they do not bypass the current assignment.</p></aside></div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Assign manager</button></footer>
  </form>
</dialog>
<?php endif; ?>
