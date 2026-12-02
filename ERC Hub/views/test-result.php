<?php
$fromAdmin = !empty($result['viewer_is_manager']) && ($_GET['from'] ?? '') === 'admin';
$backUrl = $fromAdmin ? '/admin?tab=assignments' : '/tests';
$backLabel = $fromAdmin ? 'Back to assignments' : 'Back to Test Centre';
?>
<div class="page-content result-page">
  <section class="result-hero panel <?= $result['passed'] ? 'passed' : 'failed' ?>">
    <div class="result-ring" style="--result:<?= e(min(100, max(0, $result['percentage']))) ?>"><span><strong><?= e(rtrim(rtrim(number_format($result['percentage'], 2), '0'), '.')) ?>%</strong><small>SCORE</small></span></div>
    <div class="result-copy"><span class="result-pill <?= $result['passed'] ? 'pass' : 'fail' ?>"><?= $result['passed'] ? 'PASSED' : 'NOT PASSED' ?></span><h2><?= e($result['title']) ?></h2><p><?php if ($fromAdmin): ?>Attempt <?= e($result['attempt_number']) ?> by <?= e($result['user_name']) ?>, with the full administrative review below.<?php else: ?><?= $result['passed'] ? 'Well done. This result has been saved to your Test Centre history.' : ($result['attempts_used'] < $result['max_attempts'] ? 'This result is saved and another attempt is available from the Test Centre.' : 'This result is saved. No further attempts remain on this assignment.') ?><?php endif; ?></p><div><a class="button primary button-link" href="<?= e(hub_url($backUrl)) ?>"><?= e($backLabel) ?> <span>→</span></a></div></div>
  </section>
  <section class="result-detail-grid">
    <article class="panel"><span>Points</span><strong><?= e(rtrim(rtrim(number_format($result['score_points'], 2), '0'), '.')) ?> / <?= e(rtrim(rtrim(number_format($result['possible_points'], 2), '0'), '.')) ?></strong><small>Pass mark <?= e(rtrim(rtrim(number_format($result['pass_mark_percent'], 2), '0'), '.')) ?>%</small></article>
    <article class="panel"><span>Attempt</span><strong><?= e($result['attempt_number']) ?> of <?= e($result['max_attempts']) ?></strong><small><?= e(ucfirst(str_replace('_', ' ', $result['status']))) ?></small></article>
    <article class="panel"><span>Integrity</span><strong class="integrity-<?= e($result['integrity_status']) ?>"><?= e(ucfirst($result['integrity_status'])) ?></strong><small><?= e($result['integrity_events']) ?> event<?= $result['integrity_events'] === 1 ? '' : 's' ?> recorded</small></article>
  </section>
  <?php if ((int) $result['integrity_events'] > 0): ?>
    <section class="panel integrity-result-panel"><div class="panel-head"><div><span class="eyebrow">INTEGRITY RECORD</span><h3>Monitored events</h3></div></div><div class="integrity-event-list">
      <?php foreach ($result['event_summary'] as $event): ?><span class="integrity-event-<?= e($event['classification'] ?? 'review') ?>"><strong><?= e(ucwords(str_replace('_', ' ', $event['event_type']))) ?><small><?= e(($event['classification'] ?? 'review') === 'record' ? 'Recorded only' : ucfirst($event['classification'] ?? 'review')) ?></small></strong><b><?= e($event['event_count']) ?></b></span><?php endforeach; ?>
      <?php if ($result['forced_reason']): ?><p><?= e($result['forced_reason']) ?></p><?php endif; ?>
    </div></section>
  <?php endif; ?>
  <?php if (!empty($result['can_review_answers'])): ?>
    <section class="panel incorrect-answer-panel">
      <div class="panel-head"><div><span class="eyebrow">ADMINISTRATOR REVIEW</span><h3>Incorrect answers</h3><p><?= e(count($result['incorrect_questions'])) ?> question<?= count($result['incorrect_questions']) === 1 ? '' : 's' ?> answered incorrectly in this attempt.</p></div><span class="review-private-chip">Administrator only</span></div>
      <?php if ($result['incorrect_questions'] === []): ?>
        <div class="all-answers-correct"><span>✓</span><div><strong>No incorrect answers</strong><small>Every question in this attempt was marked correct.</small></div></div>
      <?php else: ?>
        <div class="incorrect-answer-list">
          <?php foreach ($result['incorrect_questions'] as $question): ?>
            <article class="incorrect-answer-card">
              <header><span>QUESTION <?= e($question['display_order']) ?></span><small><?= e(rtrim(rtrim(number_format($question['points'], 2), '0'), '.')) ?> point<?= $question['points'] === 1.0 ? '' : 's' ?></small></header>
              <h4><?= e($question['question_text']) ?></h4>
              <div class="answer-comparison">
                <div class="given-answer"><span>Their answer</span><strong><?= $question['unanswered'] ? 'Not answered' : e(implode(', ', $question['given_answers'])) ?></strong></div>
                <div class="correct-answer"><span>Correct answer</span><strong><?= e(implode(', ', $question['correct_answers'])) ?></strong></div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <p class="result-privacy-note">Answers and marking keys on this page are restricted to Administrator accounts.</p>
  <?php else: ?>
    <p class="result-privacy-note">Question answers and marking keys are not shown in the portal. Speak to a Test Centre administrator if a review is required.</p>
  <?php endif; ?>
</div>
