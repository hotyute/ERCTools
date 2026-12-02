<?php
$reportNumber = static fn (float $value): string => rtrim(rtrim(number_format($value, 2), '0'), '.');
$reportTitle = match ($reportType) {
    'test-progression' => 'Test progression summary',
    'call-log' => 'Call Log summary',
    'it-faults' => 'IT Log summary',
    'threat-levels' => 'Threat Level Log summary',
    'appraisal' => 'Performance appraisal',
    default => 'Operational summary',
};
$reportSubtitle = match ($reportType) {
    'test-progression' => ($progression['person']['display_name'] ?: $progression['person']['username']) . ' · @' . $progression['person']['username'],
    'call-log' => $callData['month_label'] . ' · Shared incoming-call register',
    'it-faults' => $faultData['month_label'] . ' · ' . 'Company IT Log',
    'threat-levels' => $threatData['month_label'] . ' · Day and night checks',
    'appraisal' => $appraisalDetail['appraisal']['subject_name'] . ' · ' . $appraisalDetail['appraisal']['period_label'],
    default => '',
};
$reportGenerated = $reportType === 'test-progression' ? $progression['generated_label'] : $generatedLabel;
if (!empty(($callData ?? [])['selection_only']) || !empty(($faultData ?? [])['selection_only'])) $reportSubtitle .= ' · Selected entries only';
if (!empty(($callData ?? [])['deleted']) || !empty(($faultData ?? [])['deleted'])) $reportSubtitle .= ' · Deleted entries';
?>
<div class="page-content report-page<?= $reportType === 'appraisal' ? ' appraisal-summary-report' : '' ?>" data-report-page>
  <header class="report-toolbar panel">
    <div class="report-brand"><img src="<?= e(hub_asset_url('ag-lockdown-logo.png')) ?>" alt="AG Lockdown"><span><i>ERC MANAGEMENT HUB</i><strong><?= e($reportTitle) ?></strong><small><?= e($reportSubtitle) ?></small></span></div>
    <div class="report-actions"><a class="button ghost button-link" href="<?= e(hub_url($backUrl)) ?>">← Back</a><button class="button dark" type="button" data-print-report>Print / Save PDF</button><a class="button primary button-link" href="<?= e(hub_url($pdfUrl)) ?>">Download PDF ↓</a></div>
  </header>

  <main class="report-sheet panel">
    <header class="report-heading"><span class="eyebrow">OFFICIAL ERC HUB REPORT</span><h1><?= e($reportTitle) ?></h1><p><?= e($reportSubtitle) ?></p><time>Generated <?= e($reportGenerated) ?></time></header>

    <?php if ($reportType === 'test-progression'): ?>
      <?php $stats = $progression['stats']; ?>
      <section class="report-metrics report-metrics-four">
        <article><strong><?= e($stats['tests_assigned']) ?></strong><span>Tests assigned</span></article>
        <article><strong><?= e($stats['attempts']) ?></strong><span>Total attempts</span></article>
        <article><strong><?= e($stats['tests_passed']) ?></strong><span>Tests passed</span></article>
        <article><strong><?= $stats['best_percentage'] === null ? '—' : e($reportNumber($stats['best_percentage'])) . '%' ?></strong><span>Best result</span></article>
      </section>
      <section class="report-section">
        <header><div><span class="eyebrow">COMPLETE TRAINING RECORD</span><h2>Progress by test</h2></div><span><?= e($progression['person']['position']) ?> · <?= $progression['person']['active'] ? 'Active account' : 'Disabled account' ?></span></header>
        <?php if ($progression['tests'] === []): ?><div class="report-empty">No test assignments or results have been recorded for this person.</div><?php endif; ?>
        <div class="progression-test-list">
          <?php foreach ($progression['tests'] as $test): ?>
            <article class="progression-test-card">
              <header><div><h3><?= e($test['title']) ?></h3><p><?= e($test['assignment_count']) ?> assignment<?= $test['assignment_count'] === 1 ? '' : 's' ?> · pass mark <?= e($reportNumber($test['pass_mark_percent'])) ?>%</p></div><span class="leave-status <?= e($test['latest_status']) ?>"><?= e(ucwords(str_replace('_', ' ', $test['latest_status']))) ?></span></header>
              <div class="report-table-wrap"><table class="report-table"><thead><tr><th>Assignment</th><th>Attempt</th><th>Finished</th><th>Result</th><th>Integrity</th><th class="screen-only"></th></tr></thead><tbody>
                <?php if ($test['attempts'] === []): ?><tr><td colspan="6"><span class="report-table-empty">Assigned <?= e($test['assigned_label']) ?> · no result recorded</span></td></tr><?php endif; ?>
                <?php foreach ($test['attempts'] as $attempt): ?><tr><td>#<?= e($attempt['assignment_sequence']) ?></td><td><?= e($attempt['attempt_number']) ?></td><td><?= e($attempt['finished_label'] ?: $attempt['started_label']) ?></td><td><?php if ($attempt['percentage'] === null): ?><span class="result-pill neutral"><?= e(ucwords(str_replace('_', ' ', $attempt['status']))) ?></span><?php else: ?><span class="result-pill <?= $attempt['passed'] ? 'pass' : 'fail' ?>"><?= e($reportNumber($attempt['percentage'])) ?>% · <?= $attempt['passed'] ? 'Passed' : 'Not passed' ?></span><?php endif; ?></td><td><?= e(ucfirst($attempt['integrity_status'])) ?><small><?= e($attempt['focus_violations']) ?> focus flag<?= $attempt['focus_violations'] === 1 ? '' : 's' ?></small></td><td class="screen-only"><a class="tiny-link" href="<?= e(hub_url('/tests/result/' . $attempt['id'] . '?from=admin')) ?>">Open result</a></td></tr><?php endforeach; ?>
              </tbody></table></div>
            </article>
          <?php endforeach; ?>
        </div>
      </section>
    <?php elseif ($reportType === 'appraisal'): ?>
      <?php $appraisal = $appraisalDetail['appraisal']; ?>
      <section class="report-metrics report-metrics-four">
        <article><strong><?= e($appraisal['overall_grade_code'] ?: '—') ?></strong><span><?= e($appraisal['overall_grade_name'] ?: 'Not graded') ?></span></article>
        <article><strong><?= e(count($appraisalDetail['ratings'])) ?></strong><span>Graded criteria</span></article>
        <article><strong><?= e(count($appraisalDetail['objectives'])) ?></strong><span>Objectives</span></article>
        <article><strong><?= $appraisal['employee_acknowledged_at'] ? 'Yes' : 'No' ?></strong><span>Employee acknowledged</span></article>
      </section>
      <section class="report-section appraisal-report-section">
        <header><div><span class="eyebrow">PRIVATE APPRAISAL RECORD</span><h2><?= e($appraisal['subject_name']) ?></h2></div><span class="leave-status <?= e($appraisal['status']) ?>"><?= e($appraisal['status_label']) ?></span></header>
        <dl class="report-detail-grid"><div><dt>Position</dt><dd><?= e($appraisal['subject_position']) ?></dd></div><div><dt>Review period</dt><dd><?= e($appraisal['period_label']) ?></dd></div><div><dt>Reviewer</dt><dd><?= e($appraisal['reviewer_name']) ?></dd></div><div><dt>Meeting</dt><dd><?= $appraisal['meeting_at'] ? e((new DateTimeImmutable($appraisal['meeting_at']))->format('j M Y, H:i')) : 'Not scheduled' ?></dd></div></dl>
        <div class="report-appraisal-narrative"><article class="wide"><h3>Performance summary</h3><p><?= nl2br(e($appraisal['summary'] ?: 'Nothing recorded.')) ?></p></article><article><h3>Achievements</h3><p><?= nl2br(e($appraisal['achievements'] ?: 'Nothing recorded.')) ?></p></article><article><h3>Development and support</h3><p><?= nl2br(e($appraisal['development_needs'] ?: 'Nothing recorded.')) ?></p></article></div>
      </section>
      <section class="report-section"><header><div><span class="eyebrow">GRADED REVIEW</span><h2>Criteria and evidence</h2></div><span><?= e(count($appraisalDetail['ratings'])) ?> criterion<?= count($appraisalDetail['ratings']) === 1 ? '' : 'a' ?></span></header><div class="report-table-wrap"><table class="report-table"><thead><tr><th>Criterion</th><th>Grade</th><th>Evidence / comment</th></tr></thead><tbody><?php if ($appraisalDetail['ratings'] === []): ?><tr><td colspan="3"><span class="report-table-empty">No graded criteria were recorded.</span></td></tr><?php endif; ?><?php foreach ($appraisalDetail['ratings'] as $rating): ?><tr><td><strong><?= e($rating['criterion_name']) ?></strong><small><?= e($rating['criterion_description']) ?></small></td><td><span class="report-definition" style="--report-colour:<?= e($rating['grade_colour'] ?: '#9aa8b5') ?>"><?= e($rating['grade_code'] ?: '—') ?> · <?= e($rating['grade_name'] ?: 'Not graded') ?></span></td><td><?= nl2br(e($rating['manager_comment'] ?: 'No supporting comment recorded.')) ?></td></tr><?php endforeach; ?></tbody></table></div></section>
      <section class="report-section"><header><div><span class="eyebrow">AGREED FOLLOW-UP</span><h2>Objectives</h2></div><span><?= e(count($appraisalDetail['objectives'])) ?> objective<?= count($appraisalDetail['objectives']) === 1 ? '' : 's' ?></span></header><div class="report-table-wrap"><table class="report-table"><thead><tr><th>Objective</th><th>Measure and progress</th><th>Status / due</th></tr></thead><tbody><?php if ($appraisalDetail['objectives'] === []): ?><tr><td colspan="3"><span class="report-table-empty">No objectives were recorded.</span></td></tr><?php endif; ?><?php foreach ($appraisalDetail['objectives'] as $objective): ?><tr><td><strong><?= e($objective['title']) ?></strong><small><?= nl2br(e($objective['description'])) ?></small></td><td><?= nl2br(e($objective['success_measure'] ?: 'No success measure recorded.')) ?><?php if ($objective['employee_update']): ?><small>Progress: <?= nl2br(e($objective['employee_update'])) ?></small><?php endif; ?></td><td><strong><?= e(ucwords(str_replace('_', ' ', $objective['status']))) ?></strong><small><?= $objective['due_date'] ? 'Due ' . e((new DateTimeImmutable($objective['due_date']))->format('j M Y')) : 'No target date' ?></small></td></tr><?php endforeach; ?></tbody></table></div></section>
      <section class="report-section"><header><div><span class="eyebrow">EMPLOYEE PERSPECTIVE</span><h2>Response and acknowledgement</h2></div><span><?= $appraisal['employee_acknowledged_at'] ? 'Acknowledged' : 'Awaiting acknowledgement' ?></span></header><div class="report-appraisal-response"><p><?= nl2br(e($appraisal['employee_comment'] ?: 'No employee comment recorded.')) ?></p><?php if ($appraisal['employee_acknowledged_at']): ?><small>Acknowledged <?= e((new DateTimeImmutable($appraisal['employee_acknowledged_at']))->format('j M Y, H:i')) ?></small><?php endif; ?></div></section>
    <?php elseif ($reportType === 'threat-levels'): ?>
      <?php $stats = $threatData['stats']; ?>
      <section class="report-metrics report-metrics-four"><article><strong><?= e($stats['completed']) ?></strong><span>Checks recorded</span></article><article><strong><?= e($stats['due']) ?></strong><span>Due checks</span></article><article><strong><?= e($stats['missing_due']) ?></strong><span>Due checks missing</span></article><article><strong><?= e($stats['changes']) ?></strong><span>Level changes</span></article></section>
      <section class="report-section"><header><div><span class="eyebrow"><?= e(mb_strtoupper($threatData['month_label'])) ?></span><h2>National and Northern Ireland checks</h2></div><span><?= e(count($threatData['checks'])) ?> record<?= count($threatData['checks']) === 1 ? '' : 's' ?></span></header>
        <div class="report-table-wrap"><table class="report-table report-table-dense"><thead><tr><th>Date / shift</th><th>UK level</th><th>Northern Ireland</th><th>Checked by</th><th>Note</th></tr></thead><tbody>
          <?php if ($threatData['checks'] === []): ?><tr><td colspan="5"><span class="report-table-empty">No threat-level checks were recorded in this month.</span></td></tr><?php endif; ?>
          <?php foreach ($threatData['checks'] as $check): ?><tr><td><strong><?= e((new DateTimeImmutable($check['check_date']))->format('D j M')) ?></strong><small><?= e(ucfirst($check['shift'])) ?> check</small></td><td><strong><?= e($check['national_level']) ?></strong></td><td><strong><?= e($check['ni_level']) ?></strong></td><td><strong><?= e($check['checker_name']) ?></strong><small><?= e($check['checker_initials']) ?> · <?= e((new DateTimeImmutable($check['checked_at']))->format('j M, H:i')) ?></small></td><td><?= $check['note'] ? nl2br(e($check['note'])) : '<span class="report-table-empty">No note</span>' ?></td></tr><?php endforeach; ?>
        </tbody></table></div>
      </section>
    <?php elseif ($reportType === 'call-log'): ?>
      <?php $stats = $callData['stats']; ?>
      <section class="report-metrics report-metrics-four"><article><strong><?= e($stats['total']) ?></strong><span>Calls</span></article><article><strong><?= e($stats['action']) ?></strong><span>Need action</span></article><article><strong><?= e($stats['overdue']) ?></strong><span>Overdue</span></article><article><strong><?= e($stats['completed']) ?></strong><span>Completed</span></article></section>
      <section class="report-section"><header><div><span class="eyebrow"><?= e(mb_strtoupper($callData['month_label'])) ?></span><h2>Incoming calls and follow-ups</h2></div><span><?= e(count($callData['calls'])) ?> record<?= count($callData['calls']) === 1 ? '' : 's' ?></span></header>
        <div class="report-table-wrap"><table class="report-table report-table-dense"><thead><tr><th>Reference / received</th><th>Caller</th><th>Call</th><th>Category / priority</th><th>Status / owner</th></tr></thead><tbody>
          <?php if ($callData['calls'] === []): ?><tr><td colspan="5"><span class="report-table-empty">No calls were recorded in this month.</span></td></tr><?php endif; ?>
          <?php foreach ($callData['calls'] as $call): ?><tr><td><strong><?= e($call['reference']) ?></strong><small><?= e($call['received_label']) ?></small></td><td><strong><?= e($call['caller_name']) ?></strong><small><?= e(implode(' · ', array_values(array_filter([$call['caller_email'] ?? '', $call['caller_number'] ?? '', $call['organisation'] ?? ''])))) ?: 'No contact detail' ?></small></td><td><strong><?= e($call['subject']) ?></strong><small><?= e($call['message'] ? mb_strimwidth(preg_replace('/\s+/', ' ', $call['message']), 0, 180, '…') : 'No additional message') ?></small></td><td><span class="report-definition" style="--report-colour:<?= e($call['category_colour']) ?>"><?= e($call['category']) ?></span><small><?= e($call['priority_label']) ?></small></td><td><strong><?= e(ucwords(str_replace('_', ' ', $call['status']))) ?></strong><small><?= e($call['assigned_to_name'] ?: 'Unassigned') ?><?= $call['overdue'] ? ' · Overdue' : '' ?></small></td></tr><?php endforeach; ?>
        </tbody></table></div>
      </section>
    <?php elseif ($reportType === 'it-faults'): ?>
      <?php $stats = $faultData['stats']; ?>
      <section class="report-metrics report-metrics-four"><article><strong><?= e($stats['active']) ?></strong><span>Active</span></article><article><strong><?= e($stats['open']) ?></strong><span>Open</span></article><article><strong><?= e($stats['investigating']) ?></strong><span>Investigating</span></article><article><strong><?= e($stats['resolved']) ?></strong><span>Resolved</span></article></section>
      <section class="report-section"><header><div><span class="eyebrow"><?= e(mb_strtoupper($faultData['month_label'])) ?></span><h2>Company IT Log</h2></div><span><?= e(count($faultData['faults'])) ?> record<?= count($faultData['faults']) === 1 ? '' : 's' ?></span></header>
        <div class="report-table-wrap"><table class="report-table report-table-dense"><thead><tr><th>Reference / date</th><th>Entry</th><th>Category / component</th><th>Device / impact</th><th>Status</th><th>Entered By</th></tr></thead><tbody>
          <?php if ($faultData['faults'] === []): ?><tr><td colspan="6"><span class="report-table-empty">No IT entries were reported in this month.</span></td></tr><?php endif; ?>
          <?php foreach ($faultData['faults'] as $fault): ?><tr><td><strong><?= e($fault['reference']) ?></strong><small><?= e($fault['occurred_label'] ?? $fault['created_label']) ?></small></td><td><strong><?= e($fault['title']) ?></strong><small><?= e(mb_strimwidth(preg_replace('/\s+/', ' ', $fault['description']), 0, 180, '…')) ?></small></td><td><strong><?= e($fault['category']) ?></strong><small><?= e($fault['component'] ?: 'No component') ?></small></td><td><strong><?= e(($fault['asset_label'] ?? $fault['asset_name']) ?: 'No Pod recorded') ?></strong><small><?= e(ucfirst($fault['priority'])) ?><?= $fault['location'] ? ' · ' . e($fault['location']) : '' ?></small></td><td><span class="leave-status <?= e($fault['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $fault['status']))) ?></span></td><td><strong><?= e($fault['reporter_name']) ?></strong></td></tr><?php endforeach; ?>
        </tbody></table></div>
      </section>
    <?php endif; ?>

    <footer class="report-foot"><span>ERC Management Hub</span><span>Generated <?= e($reportGenerated) ?></span></footer>
  </main>
</div>
