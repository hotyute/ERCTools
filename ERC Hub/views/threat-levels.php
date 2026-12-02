<?php
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
$threatState = json_encode([
    'checks' => $threatData['checks'],
    'levels' => $threatData['levels'],
    'latest' => $threatData['latest'],
    'month' => $threatData['month'],
    'today' => $threatData['today'],
    'suggested_shift' => $threatData['suggested_shift'],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$levelClass = static fn (?string $level): string => strtolower((string) preg_replace('/[^a-z]+/i', '-', trim((string) $level)));
?>
<div class="page-content threat-log-page" data-threat-log data-live-module="threat-levels" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <template data-threat-log-state><?= e($threatState) ?></template>

  <section class="page-intro threat-log-intro">
    <div>
      <span class="status-pill"><i></i><?= e($siteSettings['organisation_label'] ?? 'AG WORKPLACE') ?> · twice-daily check</span>
      <h2 data-site-edit-key="threat_log.heading">Threat Level Log</h2>
      <p data-site-edit-key="threat_log.introduction">Confirm each day and night check without copying the same levels, dates and initials into another row.</p>
      <span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span>
    </div>
    <div class="page-intro-actions">
      <a class="button ghost button-link" href="<?= e(hub_url('/logs/threat-levels/summary?month=' . rawurlencode($threatData['month']))) ?>">Printable summary</a>
      <?php if (ERCHub\ObserverAccess::canWriteModule($user, 'threat_levels')): ?>
        <?php if ($threatData['month'] === $threatData['current_month'] && empty($threatData['suggested_slot_complete'])): ?><button class="button quick-confirm" type="button" data-confirm-current disabled>Checking MI5…</button><?php endif; ?>
        <button class="button primary" type="button" data-new-threat-check>Record a check <span>+</span></button>
      <?php endif; ?>
    </div>
  </section>

  <section class="panel threat-official-status" data-mi5-status aria-live="polite">
    <div><span class="eyebrow">MI5 OFFICIAL SOURCE</span><strong data-mi5-summary>Checking the published levels…</strong><small data-mi5-meta>Quick confirmation is available after both levels have been verified.</small></div>
    <div class="threat-official-actions"><button class="button ghost" type="button" data-mi5-retry hidden>Try again</button><a class="button ghost button-link" href="<?= e(ERCHub\Mi5ThreatLevelSource::PAGE_URL) ?>" target="_blank" rel="noopener noreferrer">Open MI5 ↗</a></div>
  </section>

  <section class="threat-current-grid" aria-label="Current recorded threat levels">
    <article class="panel threat-current-card <?= e($levelClass($threatData['latest']['national_level'] ?? null)) ?>">
      <span>UK NATIONAL</span>
      <strong><?= e($threatData['latest']['national_level'] ?? 'NOT RECORDED') ?></strong>
      <small><?= $threatData['latest'] ? e(array_column($threatData['levels'], 'description', 'code')[$threatData['latest']['national_level']] ?? '') : 'Complete the first check to establish the current level.' ?></small>
    </article>
    <article class="panel threat-current-card <?= e($levelClass($threatData['latest']['ni_level'] ?? null)) ?>">
      <span>NORTHERN IRELAND</span>
      <strong><?= e($threatData['latest']['ni_level'] ?? 'NOT RECORDED') ?></strong>
      <small><?= $threatData['latest'] ? e(array_column($threatData['levels'], 'description', 'code')[$threatData['latest']['ni_level']] ?? '') : 'Complete the first check to establish the current level.' ?></small>
    </article>
    <article class="panel threat-last-check">
      <span>LAST CONFIRMED</span>
      <?php if ($threatData['latest']): ?>
        <strong><?= e(ucfirst($threatData['latest']['shift'])) ?> · <?= e((new DateTimeImmutable($threatData['latest']['check_date']))->format('j M')) ?></strong>
        <small><?= e($threatData['latest']['checker_name']) ?> · <?= e($threatData['latest']['checker_initials']) ?></small>
      <?php else: ?>
        <strong>Awaiting first check</strong><small>No history is available yet.</small>
      <?php endif; ?>
    </article>
  </section>

  <nav class="module-month-nav threat-month-nav panel" aria-label="Threat Level Log month">
    <a class="month-step" href="<?= e(hub_url('/logs/threat-levels?month=' . $threatData['previous_month'])) ?>" aria-label="Previous month"><span class="ui-chevron left" aria-hidden="true"></span></a>
    <label class="module-month-picker"><input type="month" value="<?= e($threatData['month']) ?>" max="<?= e($threatData['current_month']) ?>" data-threat-month aria-label="Choose Threat Level Log month"></label>
    <?php if ($threatData['next_month']): ?><a class="month-step" href="<?= e(hub_url('/logs/threat-levels?month=' . $threatData['next_month'])) ?>" aria-label="Next month"><span class="ui-chevron right" aria-hidden="true"></span></a><?php else: ?><span class="month-step disabled" aria-hidden="true"><span class="ui-chevron right"></span></span><?php endif; ?>
    <?php if ($threatData['month'] !== $threatData['current_month']): ?><a class="button ghost button-link" href="<?= e(hub_url('/logs/threat-levels?month=' . $threatData['current_month'])) ?>">This month</a><?php endif; ?>
    <strong><?= e($threatData['month_label']) ?></strong>
  </nav>

  <section class="threat-stat-grid compact-stats compact-stats-three" aria-label="Monthly check summary">
    <?php $statCards = [
      ['label' => 'Completed slots', 'label_tag' => 'span', 'value' => $threatData['stats']['completed'], 'suffix' => '/ ' . $threatData['stats']['expected'], 'class' => 'panel'],
      ['label' => 'Due checks missing', 'label_tag' => 'span', 'value' => $threatData['stats']['missing_due'], 'class' => 'panel ' . ($threatData['stats']['missing_due'] ? 'attention' : 'complete')],
      ['label' => 'Level changes', 'label_tag' => 'span', 'value' => $threatData['stats']['changes'], 'class' => 'panel'],
    ]; include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <section class="panel threat-register">
    <header class="threat-register-head">
      <div><span class="eyebrow"><?= e(mb_strtoupper($threatData['month_label'])) ?> REGISTER</span><h3>Day and night checks</h3><p>Empty calendar slots are generated automatically; there is nothing to prepare for the next month.</p></div>
      <div class="threat-register-key"><span><i class="day"></i>Day</span><span><i class="night"></i>Night</span></div>
    </header>
    <div class="threat-table" role="table" aria-label="Threat level checks for <?= e($threatData['month_label']) ?>">
      <div class="threat-table-row threat-table-labels" role="row"><span role="columnheader">Date</span><span role="columnheader">Day check</span><span role="columnheader">Night check</span></div>
      <?php foreach ($threatData['days'] as $day): ?>
        <div class="threat-table-row<?= $day['today'] ? ' today' : '' ?><?= $day['weekend'] ? ' weekend' : '' ?>" role="row">
          <div class="threat-date" role="rowheader"><strong><?= e($day['day_number']) ?></strong><span><?= e(mb_strtoupper($day['weekday'])) ?></span><?php if ($day['today']): ?><em>Today</em><?php endif; ?></div>
          <?php foreach (['day', 'night'] as $shift): ?>
            <?php $slot = $day['slots'][$shift]; $check = $slot['check']; ?>
            <?php if ($check): ?>
              <button id="check-<?= e($check['id']) ?>" class="threat-slot recorded" type="button" role="cell" data-threat-check="<?= e($check['id']) ?>">
                <span class="threat-level-pair"><b class="<?= e($levelClass($check['national_level'])) ?>">UK <?= e($check['national_level']) ?></b><b class="<?= e($levelClass($check['ni_level'])) ?>">NI <?= e($check['ni_level']) ?></b></span>
                <span class="threat-slot-meta"><strong><?= e($check['checker_initials']) ?></strong><small><?= e($check['checker_name']) ?></small></span>
                <?php if ($check['note']): ?><i class="threat-note-mark" title="This check has a note">•</i><?php endif; ?>
              </button>
            <?php elseif ($slot['future']): ?>
              <div class="threat-slot upcoming" role="cell"><span>Scheduled</span><small><?= e(ucfirst($shift)) ?> check</small></div>
            <?php else: ?>
              <button class="threat-slot missing<?= $slot['due'] ? ' overdue' : '' ?>" type="button" role="cell" <?= $day['today'] ? 'data-quick-check disabled' : 'data-manual-check' ?> data-date="<?= e($day['date']) ?>" data-shift="<?= e($shift) ?>">
                <strong><?= $day['today'] ? 'Checking MI5…' : 'Record levels' ?></strong>
                <small><?= $day['today'] ? 'Verifying official levels' : 'Historical check · enter manually' ?></small>
              </button>
            <?php endif; ?>
          <?php endforeach; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="threat-level-guide panel" aria-label="Threat level meanings">
    <header><span class="eyebrow">QUICK REFERENCE</span><h3>Threat level meanings</h3></header>
    <div><?php foreach ($threatData['levels'] as $level): ?><span class="<?= e($levelClass($level['code'])) ?>"><strong><?= e($level['code']) ?></strong><small><?= e($level['description']) ?></small></span><?php endforeach; ?></div>
  </section>
</div>

<dialog class="overlay-dialog threat-check-dialog" data-threat-check-dialog aria-labelledby="threat-check-title">
  <form data-threat-check-form>
    <header class="dialog-head"><div><span class="dialog-kicker" data-threat-dialog-kicker>THREAT LEVEL CHECK</span><h2 id="threat-check-title" data-threat-dialog-title>Record a check</h2><p>Both levels are recorded together with your account and the time.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body threat-check-body">
      <input type="hidden" name="id">
      <div class="form-grid three-columns no-margin">
        <label>Check date<input type="date" name="check_date" required></label>
        <label>Shift<select name="shift" required><option value="day">Day</option><option value="night">Night</option></select></label>
        <label>Checked at<input type="datetime-local" name="checked_at" required></label>
      </div>
      <div class="threat-level-fields">
        <label>UK National threat level<select name="national_level" required><?php foreach ($threatData['levels'] as $level): ?><option value="<?= e($level['code']) ?>"><?= e($level['code']) ?> — <?= e($level['description']) ?></option><?php endforeach; ?></select></label>
        <label>Northern Ireland threat level<select name="ni_level" required><?php foreach ($threatData['levels'] as $level): ?><option value="<?= e($level['code']) ?>"><?= e($level['code']) ?> — <?= e($level['description']) ?></option><?php endforeach; ?></select></label>
      </div>
      <label class="stacked-field">Check note <em>optional</em><textarea name="note" maxlength="1000" placeholder="Only add context when something needs explaining."></textarea></label>
      <aside class="form-information"><span>✓</span><p data-threat-form-source><strong>No initials to type.</strong> Your signed-in account is attached automatically. Use the one-click MI5 confirmation for a current check, whether the levels changed or not.</p></aside>
    </div>
    <footer class="dialog-foot"><span data-threat-edit-meta></span><button class="button ghost threat-delete-button" type="button" data-threat-delete hidden>Delete my check</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save check</button></footer>
  </form>
</dialog>
