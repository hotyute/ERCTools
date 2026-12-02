<div class="secure-attempt-page" data-test-attempt data-attempt-id="<?= e($attemptData['id']) ?>">
  <section class="security-gate panel" data-security-gate>
    <div class="security-mark">⌾</div>
    <span class="eyebrow">SECURE TEST SESSION</span>
    <h2><?= e($attemptData['title']) ?></h2>
    <p>Your attempt is already timed by the server. Enter the secure workspace when you are ready.</p>
    <?php if (!empty($attemptData['instructions'])): ?><div class="candidate-instructions"><strong>Instructions</strong><p><?= nl2br(e($attemptData['instructions'])) ?></p></div><?php endif; ?>
    <div class="security-checklist">
      <span><i>✓</i><b>Answers autosave</b><small>Each response is stored immediately.</small></span>
      <span><i>◷</i><b><?= e($attemptData['remaining_seconds']) ?> seconds available</b><small>The timer continues if the browser closes.</small></span>
      <span><i>⌾</i><b>Integrity monitoring</b><small>Tab, focus, fullscreen and clipboard events are logged.</small></span>
      <span class="screen-check pending" data-screen-check><i>▣</i><b data-screen-check-title>Checking displays</b><small data-screen-check-copy>Applying the configured display policy.</small></span>
    </div>
    <label class="screen-attestation" data-screen-attestation hidden><input type="checkbox" data-screen-attestation-input><span><strong>I have switched Windows to one active display</strong><small>The browser cannot verify this automatically on the current connection, so this confirmation is recorded with the attempt.</small></span></label>
    <button class="button primary secure-enter-button" type="button" data-enter-test disabled>Enter secure test <span>→</span></button>
    <small class="security-footnote">Do not use browser navigation after entering. Exceeding <?= e($attemptData['max_focus_violations']) ?> focus violations submits the attempt.</small>
  </section>

  <section class="secure-workspace" data-secure-workspace hidden>
    <div class="fullscreen-blocker" data-fullscreen-blocker hidden><div><span>⌾</span><h2>Return to fullscreen</h2><p>The fullscreen exit has been recorded. Re-enter the secure workspace to continue.</p><button class="button primary" type="button" data-return-fullscreen>Return to test</button></div></div>
    <div class="fullscreen-blocker display-blocker" data-display-blocker hidden><div><span>▣</span><h2>Use one display only</h2><p>A second active display was detected and recorded. Switch Windows to a single-display mode before continuing.</p><button class="button primary" type="button" data-recheck-displays>Check displays again</button></div></div>
    <header class="secure-test-header">
      <div><span class="secure-pulse"></span><span><small>SECURE ATTEMPT <?= e($attemptData['attempt_number']) ?></small><strong data-test-title><?= e($attemptData['title']) ?></strong></span></div>
      <div class="secure-test-stats"><span><small>Answered</small><strong data-answer-progress>0 / 0</strong></span><span class="integrity-counter"><small>Integrity flags</small><strong data-integrity-progress><?= e($attemptData['focus_violations']) ?> / <?= e($attemptData['max_focus_violations']) ?></strong></span><time data-test-timer>--:--</time></div>
    </header>
    <div class="secure-test-body">
      <aside class="question-navigator"><div><span class="eyebrow">QUESTIONS</span><strong>Progress</strong></div><nav data-question-nav></nav><footer><span><i class="answered-key"></i>Answered</span><span><i></i>Not answered</span></footer></aside>
      <main class="question-stage">
        <div class="autosave-state" data-autosave-state><i></i><span>All answers saved</span></div>
        <article data-question-stage></article>
        <footer class="question-controls"><button class="button ghost" type="button" data-prev-question>← Previous</button><span data-question-position></span><button class="button primary" type="button" data-next-question>Next →</button><button class="button dark" type="button" data-submit-test hidden>Submit test</button></footer>
      </main>
    </div>
  </section>
</div>
