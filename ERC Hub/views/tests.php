<?php
require_once dirname(__DIR__) . '/src/ObserverAccess.php';
$assignments = $testData['assignments'] ?? [];
$outstanding = array_values(array_filter($assignments, static fn (array $item): bool => in_array($item['status'], ['assigned', 'in_progress'], true)));
$completed = array_values(array_filter($assignments, static fn (array $item): bool => $item['status'] === 'completed'));
?>
<div class="page-content test-centre-page" data-live-module="tests" data-live-revision="<?= e($liveRevision ?? 0) ?>">
  <section class="page-intro test-intro">
    <div><span class="status-pill"><i></i>Secure assessments</span><h2 data-site-edit-key="tests.heading">Your Test Centre</h2><p data-site-edit-key="tests.introduction">Complete assigned training and review your results in one place.</p><span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span></div>
    <?php if (!empty($user['can_manage_tests'])): ?><a class="button ghost button-link" href="<?= e(hub_url('/admin?tab=tests')) ?>">Manage tests <span>→</span></a><?php endif; ?>
  </section>

  <section class="test-summary-strip compact-stats compact-stats-three" aria-label="Test Centre summary">
    <?php $statCards = [
      ['label' => 'Outstanding', 'value' => count($outstanding), 'icon_name' => 'clipboard-text', 'icon_class' => 'summary-icon open', 'label_first' => true, 'detail' => 'Assigned or in progress'],
      ['label' => 'Completed', 'value' => count($completed), 'icon_name' => 'check-circle', 'icon_class' => 'summary-icon published', 'label_first' => true, 'detail' => 'Recorded attempts'],
      ['label' => 'Timed securely', 'value' => 'Live', 'icon_name' => 'timer', 'icon_class' => 'summary-icon test-clock', 'label_first' => true, 'detail' => 'Server-controlled countdowns'],
    ]; include __DIR__ . '/_compact-stats.php'; ?>
  </section>

  <section class="panel assignment-panel">
    <div class="panel-head test-panel-head"><div><span class="eyebrow">ACTION REQUIRED</span><h3>Assigned tests</h3></div><span><?= e(count($outstanding)) ?> outstanding</span></div>
    <div class="assignment-grid">
      <?php if ($outstanding === []): ?>
        <div class="empty-state test-empty"><span>✓</span><strong>No tests waiting</strong><p>You’re up to date. New assignments will also appear in your notifications.</p></div>
      <?php else: ?>
        <?php foreach ($outstanding as $assignment): ?>
          <?php
            $inProgress = $assignment['status'] === 'in_progress' && $assignment['latest_attempt_id'];
            $attemptsLeft = max(0, $assignment['max_attempts'] - $assignment['attempts_used']);
          ?>
          <article class="assignment-card <?= $inProgress ? 'in-progress' : '' ?>" data-live-key="assignment-<?= e($assignment['id']) ?>">
            <header><span class="test-state <?= e($assignment['status']) ?>"><?= $inProgress ? 'IN PROGRESS' : 'ASSIGNED' ?></span><span><?php if (($assignment['assignment_total'] ?? 1) > 1): ?>Assignment <?= e($assignment['assignment_sequence']) ?> of <?= e($assignment['assignment_total']) ?> · <?php endif; ?><?= e($assignment['question_count']) ?> question<?= $assignment['question_count'] === 1 ? '' : 's' ?></span></header>
            <h3><?= e($assignment['title']) ?></h3>
            <p><?= e($assignment['description'] ?: 'Complete this assigned workplace assessment.') ?></p>
            <dl>
              <div><dt>Time limit</dt><dd><?= e($assignment['time_limit_minutes']) ?> min</dd></div>
              <div><dt>Pass mark</dt><dd><?= e(rtrim(rtrim(number_format($assignment['pass_mark_percent'], 2), '0'), '.')) ?>%</dd></div>
              <div><dt>Attempts</dt><dd><?= e($attemptsLeft) ?> left</dd></div>
              <div><dt>Due</dt><dd><?= $assignment['due_at'] ? e((new DateTimeImmutable($assignment['due_at']))->format('j M, H:i')) : 'No deadline' ?></dd></div>
            </dl>
            <footer>
              <span><?= $assignment['require_fullscreen'] ? 'Fullscreen monitoring enabled' : 'Focus monitoring enabled' ?></span>
              <?php if (!ERCHub\ObserverAccess::canWriteModule($user, 'tests')): ?>
                <span class="test-state">View only</span>
              <?php elseif ($inProgress): ?>
                <a class="button primary button-link" href="<?= e(hub_url('/tests/attempt/' . $assignment['latest_attempt_id'])) ?>">Resume <span>→</span></a>
              <?php elseif ($assignment['can_start']): ?>
                <button class="button primary" type="button" data-start-assignment="<?= e($assignment['id']) ?>">Start test <span>→</span></button>
              <?php else: ?>
                <button class="button ghost" type="button" disabled>Unavailable</button>
              <?php endif; ?>
            </footer>
          </article>
        <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </section>

  <section class="panel history-panel test-history-panel">
    <div class="panel-head test-panel-head"><div><span class="eyebrow">YOUR RECORD</span><h3>Completed tests</h3></div></div>
    <div class="responsive-table-wrap">
      <table class="data-table test-history-table">
        <thead><tr><th>Test</th><th>Latest score</th><th>Result</th><th>Attempts</th><th></th></tr></thead>
        <tbody>
          <?php if ($completed === []): ?><tr><td colspan="5"><div class="table-empty">Completed tests will appear here.</div></td></tr><?php endif; ?>
          <?php foreach ($completed as $assignment): ?>
            <tr data-live-key="result-<?= e($assignment['id']) ?>">
              <td><strong><?= e($assignment['title']) ?></strong><small><?php if (($assignment['assignment_total'] ?? 1) > 1): ?>Assignment <?= e($assignment['assignment_sequence']) ?> of <?= e($assignment['assignment_total']) ?> · <?php endif; ?>Assigned <time datetime="<?= e($assignment['assigned_at']) ?>" data-relative-time><?= e($assignment['assigned_at']) ?></time></small></td>
              <td><?= $assignment['latest_percentage'] === null ? '—' : e(rtrim(rtrim(number_format($assignment['latest_percentage'], 2), '0'), '.')) . '%' ?></td>
              <td><span class="result-pill <?= $assignment['latest_passed'] ? 'pass' : 'fail' ?>"><?= $assignment['latest_passed'] ? 'Passed' : 'Not passed' ?></span></td>
              <td><?= e($assignment['attempts_used']) ?> / <?= e($assignment['max_attempts']) ?></td>
              <td><?php if ($assignment['latest_attempt_id']): ?><a class="text-button" href="<?= e(hub_url('/tests/result/' . $assignment['latest_attempt_id'])) ?>">View result →</a><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </section>

  <aside class="integrity-note"><span>⌾</span><div><strong>Before you begin</strong><p>Tests use a server-controlled timer, autosaved answers and integrity monitoring. Leaving fullscreen, switching tabs, copying, pasting or opening a duplicate attempt is recorded and can submit the test automatically.</p></div></aside>
</div>
