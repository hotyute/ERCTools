<?php
require_once dirname(__DIR__) . '/src/HubIcon.php';
$testsAdmin = $adminData['tests'];
$leaveAdmin = $adminData['leave'];
$leaveYears = $leaveAdmin['years'] ?? [$leaveAdmin['year']];
$leaveAccountFilter = $leaveAdmin['account_filter'] ?? 'active';
$peopleAdmin = $adminData['people'] ?? [];
$permissionsAdmin = $adminData['permissions'] ?? null;
$allowedTabs = [];
if (!empty($user['can_manage_tests'])) {
    array_push($allowedTabs, 'tests', 'questions', 'assignments');
}
if (!empty($user['can_review_leave'])) {
    $allowedTabs[] = 'leave';
}
if (!empty($user['can_manage_leave_balances'])) {
    $allowedTabs[] = 'balances';
}
if (!empty($user['can_manage_initials'])) {
    $allowedTabs[] = 'people';
}
if (!empty($user['can_manage_permissions'])) {
    $allowedTabs[] = 'powers';
}
if (!empty($user['can_manage_employee_shifts'])) $allowedTabs[] = 'shifts';
$activeTab = in_array($_GET['tab'] ?? '', $allowedTabs, true) ? $_GET['tab'] : ($allowedTabs[0] ?? '');
$publishedTests = array_values(array_filter($testsAdmin['tests'], static fn (array $item): bool => $item['status'] === 'published'));
$activeQuestions = array_values(array_filter($testsAdmin['questions'], static fn (array $item): bool => $item['active']));
$questionCategories = $testsAdmin['categories'] ?? [];
$questionCategoriesById = [];
$questionGroups = [];
foreach ($questionCategories as $categoryIndex => &$category) {
    $category['tone'] = 0;
    $questionCategoriesById[(int) $category['id']] = $category;
    $questionGroups[(int) $category['id']] = [];
}
unset($category);
$questionRootTones = [];
foreach ($questionCategories as $category) {
    if ($category['parent_id'] === null) {
        $questionRootTones[(int) $category['id']] = count($questionRootTones) % 6;
    }
}
foreach ($questionCategories as &$category) {
    $root = $category;
    $visited = [];
    while ($root['parent_id'] !== null && isset($questionCategoriesById[(int) $root['parent_id']]) && !isset($visited[(int) $root['id']])) {
        $visited[(int) $root['id']] = true;
        $root = $questionCategoriesById[(int) $root['parent_id']];
    }
    $category['tone'] = $questionRootTones[(int) $root['id']] ?? 0;
    $questionCategoriesById[(int) $category['id']] = $category;
}
unset($category);
$questionCategoryHasChildren = [];
foreach ($questionCategories as $category) {
    if ($category['parent_id'] !== null) {
        $questionCategoryHasChildren[(int) $category['parent_id']] = true;
    }
}
foreach ($testsAdmin['questions'] as $question) {
    $categoryId = (int) ($question['category_id'] ?? 0);
    if (isset($questionGroups[$categoryId])) {
        $questionGroups[$categoryId][] = $question;
    }
}
$integrityRuleHints = [
    'fullscreen_exit' => 'The Require fullscreen choice on each test controls the workspace gate; this rule controls how an exit is classified and escalated.',
    'copy' => 'Breach blocks copying. Record only and Review flag allow the action while logging it.',
    'cut' => 'Breach blocks cutting. Record only and Review flag allow the action while logging it.',
    'paste' => 'Breach blocks pasting. Record only and Review flag allow the action while logging it.',
    'context_menu' => 'Breach blocks the browser context menu. Record only and Review flag allow it while logging it.',
    'blocked_shortcut' => 'Breach blocks detectable restricted shortcuts. Record only and Review flag allow them while logging them.',
    'multiple_displays_at_gate' => 'Set to Record only or Review flag to allow entry with extra displays.',
    'multiple_displays_during_attempt' => 'Set to Record only or Review flag to avoid interrupting an active test.',
    'screen_check_unavailable' => 'Set to Record only or Review flag to allow entry when the browser cannot verify displays.',
];
$assignmentGroups = [];
foreach ($testsAdmin['tests'] as $test) {
    $testAssignments = array_values(array_filter(
        $testsAdmin['assignments'],
        static fn (array $assignment): bool => (int) $assignment['test_id'] === (int) $test['id']
    ));
    if ($test['status'] !== 'archived' || $testAssignments !== []) {
        $assignmentGroups[] = $test + ['assignments' => $testAssignments];
    }
}
$assignmentOutstanding = count(array_filter(
    $testsAdmin['assignments'],
    static fn (array $assignment): bool => in_array($assignment['status'], ['assigned', 'in_progress'], true)
));
$assignmentCompleted = count(array_filter(
    $testsAdmin['assignments'],
    static fn (array $assignment): bool => $assignment['status'] === 'completed'
));
$assignmentResultCount = array_sum(array_map(
    static fn (array $assignment): int => count($assignment['attempt_history'] ?? []),
    $testsAdmin['assignments']
));
$pendingLeave = array_values(array_filter($leaveAdmin['requests'], static fn (array $item): bool => $item['status'] === 'pending'));
$conditionalLeave = array_values(array_filter($leaveAdmin['requests'], static fn (array $item): bool => $item['status'] === 'conditional'));
$approvedLeave = array_values(array_filter($leaveAdmin['requests'], static fn (array $item): bool => $item['status'] === 'approved'));
$closedLeave = array_values(array_filter($leaveAdmin['requests'], static fn (array $item): bool => !in_array($item['status'], ['pending', 'conditional', 'approved'], true)));
$leaveReviewGroups = [
    ['key' => 'pending', 'icon' => 'clock-countdown', 'title' => 'Awaiting review', 'description' => 'By the month the leave starts.', 'requests' => $pendingLeave],
    ['key' => 'conditional', 'icon' => 'hourglass', 'title' => 'Awaiting requester', 'description' => 'By the month the leave starts.', 'requests' => $conditionalLeave],
    ['key' => 'approved', 'icon' => 'calendar-check', 'title' => 'Approved Leave', 'description' => 'By month of approval.', 'requests' => $approvedLeave],
    ['key' => 'closed', 'icon' => 'calendar-x', 'title' => 'Closed Requests', 'description' => 'Declined, cancelled and withdrawn requests by month of closure.', 'requests' => $closedLeave],
];
$powerLabels = [];
$powerGrantCount = 0;
if (is_array($permissionsAdmin)) {
    foreach ($permissionsAdmin['capabilities'] as $capability) {
        $powerLabels[$capability['key']] = $capability['label'];
    }
    $powerLabels = ($permissionsAdmin['capability_labels'] ?? []) + $powerLabels;
    foreach ($permissionsAdmin['positions'] as $position) {
        $powerGrantCount += count($position['grants']);
    }
    foreach ($permissionsAdmin['users'] as $account) {
        $powerGrantCount += count($account['grants']) + count($account['denials'] ?? []);
    }
}
$jsonState = json_encode($adminData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
$days = static fn (float $value): string => rtrim(rtrim(number_format($value, 2), '0'), '.');
?>
<div class="page-content admin-page" data-admin-root data-active-tab="<?= e($activeTab) ?>">
  <template data-admin-state><?= e($jsonState) ?></template>
  <?php if (!empty($user['can_manage_initials']) || !empty($user['can_manage_permissions']) || !empty($user['can_manage_employee_shifts'])): ?>
  <nav class="admin-tabs" aria-label="Additional admin sections">
    <?php if (!empty($user['can_manage_initials'])): ?><button class="<?= $activeTab === 'people' ? 'active' : '' ?>" type="button" data-admin-tab="people"><span>AB</span>Initials &amp; colours <b><?= e(count($peopleAdmin)) ?></b></button><?php endif; ?>
    <?php if (!empty($user['can_manage_permissions'])): ?><button class="<?= $activeTab === 'powers' ? 'active' : '' ?>" type="button" data-admin-tab="powers"><span>◆</span>Powers <b><?= e($powerGrantCount) ?></b></button><?php endif; ?>
    <?php if (!empty($user['can_manage_employee_shifts'])): ?><button class="<?= $activeTab === 'shifts' ? 'active' : '' ?>" type="button" data-admin-tab="shifts"><span>◷</span>Shifts</button><?php endif; ?>
  </nav>
  <?php endif; ?>

  <?php if (!empty($user['can_manage_tests'])): ?>
  <section class="admin-tab-panel" data-admin-panel="tests" <?= $activeTab !== 'tests' ? 'hidden' : '' ?>>
    <div class="admin-section-head"><div><span class="eyebrow">TEST BANK</span><h3>Tests</h3><p>Create timed tests, choose safeguards and publish them when the question set is ready.</p></div><div class="admin-section-actions"><button class="button ghost" type="button" data-integrity-settings><span aria-hidden="true">⌾</span> Anti-cheat settings</button><button class="button primary" type="button" data-new-test>New test <span>+</span></button></div></div>
    <div class="admin-card-grid">
      <?php if ($testsAdmin['tests'] === []): ?><div class="empty-state test-empty panel"><span>▣</span><strong>No tests created</strong><p>Create the first test, attach questions, then publish it.</p></div><?php endif; ?>
      <?php foreach ($testsAdmin['tests'] as $test): ?>
        <article class="admin-test-card panel <?= e($test['status']) ?>">
          <header><span class="test-state <?= e($test['status']) ?>"><?= e(strtoupper($test['status'])) ?></span><button class="icon-button" type="button" data-edit-test="<?= e($test['id']) ?>" aria-label="Edit test">•••</button></header>
          <h3><?= e($test['title']) ?></h3><p><?= e($test['description'] ?: 'No description added.') ?></p>
          <dl><div><dt>Questions</dt><dd><?= e($test['question_count']) ?></dd></div><div><dt>Time</dt><dd><?= e($test['time_limit_minutes']) ?> min</dd></div><div><dt>Pass</dt><dd><?= e($days($test['pass_mark_percent'])) ?>%</dd></div><div><dt>Assigned</dt><dd><?= e($test['assignment_count']) ?></dd></div></dl>
          <footer><button class="text-button" type="button" data-link-questions="<?= e($test['id']) ?>">Manage questions</button><?php if ($test['status'] === 'published'): ?><button class="button small primary" type="button" data-assign-test="<?= e($test['id']) ?>">Assign</button><?php else: ?><button class="button small ghost" type="button" data-edit-test="<?= e($test['id']) ?>">Edit</button><?php endif; ?></footer>
        </article>
      <?php endforeach; ?>
    </div>
  </section>

  <section class="admin-tab-panel" data-admin-panel="questions" <?= $activeTab !== 'questions' ? 'hidden' : '' ?>>
    <div class="admin-section-head"><div><span class="eyebrow">REUSABLE QUESTION BANK</span><h3>Questions</h3><p>Build questions once, then attach them to any number of tests.</p></div><button class="button primary" type="button" data-new-question>New question <span>+</span></button></div>
    <section class="panel admin-table-panel question-bank-panel">
      <div class="admin-table-toolbar question-bank-toolbar">
        <div class="question-filter-controls">
          <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search questions, categories or tags" data-question-search></label>
          <label class="category-filter"><span class="sr-only">Filter by category</span><select data-question-category-filter><option value="">All categories</option><?php foreach ($questionCategories as $category): ?><option value="<?= e($category['id']) ?>"><?= e(str_repeat('— ', min(8, (int) $category['depth'])) . $category['name']) ?></option><?php endforeach; ?></select></label>
          <label class="category-filter"><span class="sr-only">Filter by test</span><select data-question-test-filter><option value="">All tests</option><?php foreach ($testsAdmin['tests'] as $test): ?><option value="<?= e($test['id']) ?>"><?= e($test['title']) ?></option><?php endforeach; ?></select></label>
          <label class="category-filter"><span class="sr-only">Filter by status</span><select data-question-status-filter><option value="active" selected>Active questions</option><option value="all">Active &amp; archived</option><option value="archived">Archived only</option></select></label>
          <label class="category-filter"><span class="sr-only">Filter by question type</span><select data-question-type-filter><option value="">All question types</option><option value="single">Single choice</option><option value="multiple">Multiple choice</option><option value="true_false">True / false</option><option value="text">Text answer</option></select></label>
        </div>
        <div class="question-bank-secondary">
          <span data-question-results-summary aria-live="polite"><?= e(count($activeQuestions)) ?> active · <?= e(count($questionCategories)) ?> categor<?= count($questionCategories) === 1 ? 'y' : 'ies' ?></span>
          <div class="question-bank-view-actions">
            <label class="question-utility-select"><span>Sort</span><select data-question-sort><option value="manual" selected>Custom order</option><option value="newest">Recently updated</option><option value="alpha">Question A–Z</option><option value="used">Most used</option><option value="points">Highest points</option></select></label>
            <label class="question-utility-select"><span>Per page</span><select data-question-page-size><option value="all" selected>All</option><option value="25">25</option><option value="50">50</option><option value="100">100</option><option value="250">250</option><option value="500">500</option></select></label>
            <button class="button small ghost" type="button" data-question-expand-all>Expand all</button>
            <button class="button small ghost" type="button" data-question-collapse-all>Collapse all</button>
            <button class="button small ghost question-density-button" type="button" data-question-density aria-pressed="true">Compact view</button>
          </div>
        </div>
      </div>
      <?php if ($questionCategories !== []): ?>
        <details class="question-category-index" data-question-category-index>
          <summary class="question-category-browser-summary"><span class="question-category-browser-mark" data-question-browser-mark aria-hidden="true"></span><span class="question-category-browser-copy"><strong>Browse categories</strong><small data-question-browser-current>All categories</small></span><span class="question-category-browser-count" data-question-browser-count><?= e(count($testsAdmin['questions'])) ?> questions</span><span class="ui-chevron" aria-hidden="true"></span></summary>
          <div class="question-category-browser-body" id="question-category-browser-body" data-question-browser-body>
            <div class="question-category-browser-tools"><label class="search-field"><span aria-hidden="true"><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a category" aria-label="Find a category" data-question-browser-search></label><button class="question-category-index-button is-active" type="button" data-question-category-jump="" aria-pressed="true"><span class="question-category-browser-name">All categories</span><b><?= e(count($testsAdmin['questions'])) ?></b></button><small data-question-browser-results role="status" aria-live="polite"><?= e(count($questionCategories)) ?> categories</small></div>
            <nav class="question-category-browser-list" data-question-browser-list aria-label="Question categories"></nav>
            <p class="question-category-browser-empty" data-question-browser-empty hidden>No categories match. Try another name.</p>
          </div>
        </details>
      <?php endif; ?>
      <section class="question-category-manager" data-question-category-manager>
        <header>
          <span class="question-category-manager-icon" aria-hidden="true"><?= ERCHub\HubIcon::svg('tag') ?></span>
          <span><strong>Category structure</strong><small>Drag category grips below to reorder or nest. Drag question grips within a category to set their order.</small></span>
          <button class="button small ghost" type="button" data-question-category-manager-toggle aria-expanded="false">Organise categories</button>
        </header>
        <div class="question-category-manager-body" data-question-category-manager-body hidden>
          <div class="question-category-tree" data-question-category-tree></div>
          <form class="question-category-inline-create is-root" data-question-category-create data-parent-id="">
            <span aria-hidden="true">+</span><input name="name" maxlength="120" placeholder="Add a top-level category" aria-label="New top-level category name" required><button type="submit">Add category</button>
          </form>
          <p class="question-category-manager-help">Drop in the upper or lower half to reorder. Move right into the centre of another category to nest it.</p>
        </div>
      </section>
      <?php if ($testsAdmin['questions'] === []): ?><div class="table-empty">No questions in the bank yet.</div><?php endif; ?>
      <div class="question-category-list">
        <?php foreach ($questionCategories as $category): ?>
          <?php $categoryId = (int) $category['id']; $questions = $questionGroups[$categoryId] ?? []; $parentPath = $category['parent_id'] !== null ? ($questionCategoriesById[(int) $category['parent_id']]['path'] ?? '') : ''; $categoryContext = $parentPath !== '' ? 'Inside ' . $parentPath : 'Top-level category'; $categoryIndent = min(8, (int) $category['depth']) * 28; ?>
          <div class="question-category-branch" data-question-branch data-category-id="<?= e($categoryId) ?>" data-category-tone="<?= e($category['tone']) ?>" data-category-depth="<?= e($category['depth']) ?>" style="--question-category-indent: <?= e($categoryIndent) ?>px" hidden>
            <button class="question-category-list-drag" type="button" data-question-category-list-drag="<?= e($categoryId) ?>" aria-label="Move <?= e($category['name']) ?>; drag or use Alt plus arrow keys" title="Drag to reorder or nest · Alt+↑/↓ to reorder · Alt+←/→ to outdent/nest"><span aria-hidden="true">⠿</span></button>
            <span class="question-category-mark" aria-hidden="true"><svg class="question-category-glyph" viewBox="0 0 24 24"><path d="M3.5 7.5V6a2 2 0 0 1 2-2h4l2 2h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2V7.5Z"/></svg></span>
            <span class="question-category-heading"><span class="question-category-context-row"><span class="question-category-level" data-question-category-level>Level <?= e((int) $category['depth'] + 1) ?></span><span class="question-category-kicker" data-question-category-context><?= e($categoryContext) ?></span></span><strong data-question-category-name><?= e($category['name']) ?></strong></span>
            <span class="question-category-branch-label">Parent section</span>
            <button class="question-parent-toggle" type="button" data-question-parent-toggle="<?= e($categoryId) ?>" aria-expanded="true" aria-label="Collapse subcategories under <?= e($category['name']) ?>" title="Collapse subcategories"><span class="ui-chevron" aria-hidden="true"></span></button>
          </div>
          <?php if ($questions === []) { continue; } ?>
          <?php $activeInCategory = count(array_filter($questions, static fn (array $item): bool => $item['active'])); ?>
          <details class="question-category-group" data-question-group data-category-id="<?= e($category['id']) ?>" data-category-tone="<?= e($category['tone']) ?>" data-category-depth="<?= e($category['depth']) ?>" style="--question-category-indent: <?= e($categoryIndent) ?>px">
            <summary>
              <span class="question-category-identity">
                <button class="question-category-list-drag" type="button" data-question-category-list-drag="<?= e($categoryId) ?>" aria-label="Move <?= e($category['name']) ?>; drag or use Alt plus arrow keys" title="Drag to reorder or nest · Alt+↑/↓ to reorder · Alt+←/→ to outdent/nest"><span aria-hidden="true">⠿</span></button>
                <span class="question-category-mark" aria-hidden="true"><svg class="question-category-glyph" viewBox="0 0 24 24"><path d="M3.5 7.5V6a2 2 0 0 1 2-2h4l2 2h7a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2h-13a2 2 0 0 1-2-2V7.5Z"/></svg></span>
                <span class="question-category-heading"><span class="question-category-context-row"><span class="question-category-level" data-question-category-level>Level <?= e((int) $category['depth'] + 1) ?></span><span class="question-category-kicker" data-question-category-context><?= e($categoryContext) ?></span></span><strong data-question-category-name><?= e($category['name']) ?></strong><small data-question-group-count><?= e(count($questions)) ?> question<?= count($questions) === 1 ? '' : 's' ?> · <?= e($activeInCategory) ?> active</small></span>
              </span>
              <span class="question-category-summary-end"><span class="question-category-count" aria-hidden="true"><?= e(count($questions)) ?></span><?php if (!empty($questionCategoryHasChildren[$categoryId])): ?><button class="question-parent-toggle" type="button" data-question-parent-toggle="<?= e($categoryId) ?>" aria-expanded="true" aria-label="Collapse subcategories under <?= e($category['name']) ?>" title="Collapse subcategories"><span class="ui-chevron" aria-hidden="true"></span></button><?php endif; ?><span class="disclosure-chevron" aria-hidden="true"><span class="ui-chevron"></span></span></span>
            </summary>
            <div class="responsive-table-wrap"><table class="data-table admin-question-table"><thead><tr><th>Question</th><th>Type</th><th>Points</th><th>Used by</th><th>Status</th><th></th></tr></thead><tbody>
              <?php foreach ($questions as $question): ?>
                <tr data-question-row data-question-id="<?= e($question['id']) ?>" data-category-id="<?= e($category['id']) ?>" data-display-order="<?= e($question['display_order'] ?? 0) ?>" data-active="<?= $question['active'] ? '1' : '0' ?>" data-type="<?= e($question['question_type']) ?>" data-updated-at="<?= e(strtotime((string) ($question['updated_at'] ?? '')) ?: 0) ?>" data-points="<?= e($question['points']) ?>" data-test-count="<?= e($question['test_count']) ?>" data-question="<?= e(mb_strtolower($question['question_text'])) ?>" data-search="<?= e(mb_strtolower($question['question_text'] . ' ' . $category['path'] . ' ' . ($question['tags'] ?? '') . ' ' . $question['question_type'])) ?>">
                  <td class="question-copy" title="<?= e($question['question_text']) ?>"><span class="question-row-main"><button class="question-row-drag" type="button" data-question-row-drag="<?= e($question['id']) ?>" aria-label="Move question; drag or use Alt plus Up or Down arrow" title="Drag, or press Alt+↑/↓, to reorder within this category"><span aria-hidden="true">⠿</span></button><span><strong><?= e($question['question_text']) ?></strong><?php if ($question['tags']): ?><small class="question-tags"><?= e($question['tags']) ?></small><?php endif; ?></span></span></td><td><span class="question-type-chip"><?= e(ucwords(str_replace('_', ' ', $question['question_type']))) ?></span></td><td><?= e($days($question['points'])) ?></td><td><?= e($question['test_count']) ?> test<?= $question['test_count'] === 1 ? '' : 's' ?></td><td><span class="result-pill <?= $question['active'] ? 'pass' : 'neutral' ?>"><?= $question['active'] ? 'Active' : 'Archived' ?></span></td><td><button class="text-button" type="button" data-edit-question="<?= e($question['id']) ?>">Edit</button><?php if ($question['active']): ?><button class="text-button danger-text" type="button" data-archive-question="<?= e($question['id']) ?>">Archive</button><?php endif; ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody></table></div>
          </details>
        <?php endforeach; ?>
      </div>
      <div class="table-empty question-filter-empty" data-question-filter-empty hidden>No questions match those filters.</div>
      <nav class="question-bank-pager" data-question-pager aria-label="Question Bank pages" hidden><button class="button small ghost" type="button" data-question-page-previous>← Previous</button><span data-question-page-label>Page 1 of 1</span><button class="button small ghost" type="button" data-question-page-next>Next →</button></nav>
    </section>
  </section>

  <section class="admin-tab-panel" data-admin-panel="assignments" <?= $activeTab !== 'assignments' ? 'hidden' : '' ?>>
    <div class="admin-section-head"><div><span class="eyebrow">MULTI-TEST DELIVERY &amp; RESULTS</span><h3>Assignments</h3><p>Work test by test, compare completion and open a person’s complete progression record.</p></div><div class="assignment-head-actions"><label><span>Individual summary</span><select data-progression-person><?php foreach ($testsAdmin['users'] as $account): ?><option value="<?= e($account['id']) ?>"><?= e($account['display_name'] ?: $account['username']) ?></option><?php endforeach; ?></select></label><button class="button ghost" type="button" data-open-progression <?= $testsAdmin['users'] === [] ? 'disabled' : '' ?>>Print progression</button><button class="button primary" type="button" data-assign-test <?= $publishedTests === [] ? 'disabled' : '' ?>>Assign test <span>→</span></button></div></div>
    <div class="assignment-admin-summary compact-stats" aria-label="Assignment summary"><?php $statCards = [
      ['label' => 'Tests in workspace', 'value' => count($assignmentGroups), 'class' => 'panel'],
      ['label' => 'Outstanding assignments', 'value' => $assignmentOutstanding, 'class' => 'panel'],
      ['label' => 'Completed assignments', 'value' => $assignmentCompleted, 'class' => 'panel'],
      ['label' => 'Recorded results', 'value' => $assignmentResultCount, 'class' => 'panel'],
    ]; include __DIR__ . '/_compact-stats.php'; ?></div>
    <section class="panel assignment-workspace">
      <header class="assignment-workspace-toolbar"><div><strong>Test workspaces</strong><small>Each test keeps its own assignment queue and result history.</small></div><div class="assignment-filter-controls"><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Find a person" data-assignment-search></label><label class="category-filter"><span class="sr-only">Test</span><select data-assignment-test-filter><option value="">All tests</option><?php foreach ($assignmentGroups as $group): ?><option value="<?= e($group['id']) ?>"><?= e($group['title']) ?></option><?php endforeach; ?></select></label><label class="category-filter"><span class="sr-only">Assignment status</span><select data-assignment-status-filter><option value="">All statuses</option><option value="assigned">Assigned</option><option value="in_progress">In progress</option><option value="completed">Completed</option><option value="revoked">Revoked</option></select></label></div></header>
      <div class="assignment-test-groups">
        <?php if ($assignmentGroups === []): ?><div class="table-empty">Create a test before assigning it.</div><?php endif; ?>
        <?php foreach ($assignmentGroups as $groupIndex => $group): ?>
          <?php $groupOutstanding = count(array_filter($group['assignments'], static fn (array $item): bool => in_array($item['status'], ['assigned', 'in_progress'], true))); $groupCompleted = count(array_filter($group['assignments'], static fn (array $item): bool => $item['status'] === 'completed')); ?>
          <details class="assignment-test-group" data-assignment-group data-test-id="<?= e($group['id']) ?>" <?= $groupIndex === 0 || $groupOutstanding > 0 ? 'open' : '' ?>>
            <summary><span class="assignment-test-identity"><span class="test-state <?= e($group['status']) ?>"><?= e(strtoupper($group['status'])) ?></span><span><strong><?= e($group['title']) ?></strong><small><?= e($group['time_limit_minutes']) ?> min · <?= e($days($group['pass_mark_percent'])) ?>% pass mark · <?= e($group['max_attempts']) ?> attempt<?= $group['max_attempts'] === 1 ? '' : 's' ?></small></span></span><span class="assignment-test-counts"><span><b><?= e(count($group['assignments'])) ?></b> assigned</span><span><b><?= e($groupOutstanding) ?></b> outstanding</span><span><b><?= e($groupCompleted) ?></b> completed</span><i class="disclosure-chevron" aria-hidden="true"><i class="ui-chevron"></i></i></span></summary>
            <div class="responsive-table-wrap"><table class="data-table assignment-admin-table"><thead><tr><th>User / assignment</th><th>Status</th><th>Due</th><th>Attempts</th><th>Latest result</th><th>Integrity</th><th></th></tr></thead><tbody>
              <?php if ($group['assignments'] === []): ?><tr data-assignment-empty-row><td colspan="7"><div class="assignment-group-empty"><span>No assignments for this test yet.</span><?php if ($group['status'] === 'published'): ?><button class="button small ghost" type="button" data-assign-test="<?= e($group['id']) ?>">Assign <?= e($group['title']) ?></button><?php endif; ?></div></td></tr><?php endif; ?>
              <?php foreach ($group['assignments'] as $assignment): ?>
                <tr data-assignment-row data-test-id="<?= e($assignment['test_id']) ?>" data-status="<?= e($assignment['status']) ?>" data-search="<?= e(mb_strtolower(($assignment['display_name'] ?: $assignment['username']) . ' ' . $assignment['username'])) ?>"><td><strong><?= e($assignment['display_name'] ?: $assignment['username']) ?></strong><small>@<?= e($assignment['username']) ?><?php if (($assignment['assignment_total'] ?? 1) > 1): ?> · Assignment <?= e($assignment['assignment_sequence']) ?> of <?= e($assignment['assignment_total']) ?><?php endif; ?> · <a href="<?= e(hub_url('/admin/tests/progression/' . $assignment['user_id'])) ?>">Progression summary</a></small></td><td><span class="leave-status <?= e($assignment['status']) ?>"><?= e(ucwords(str_replace('_', ' ', $assignment['status']))) ?></span></td><td><?= $assignment['due_at'] ? e((new DateTimeImmutable($assignment['due_at']))->format('j M Y, H:i')) : '—' ?></td><td><strong><?= e($assignment['attempts']) ?> / <?= e($assignment['max_attempts']) ?></strong><?php if ($assignment['attempts']): ?><button class="tiny-link inline-link-button" type="button" data-assignment-history="<?= e($assignment['id']) ?>">View results</button><?php endif; ?></td><td><?= $assignment['percentage'] === null ? '—' : e($days($assignment['percentage'])) . '%' ?><?php if ($assignment['latest_attempt_id']): ?><a class="tiny-link" href="<?= e(hub_url('/tests/result/' . $assignment['latest_attempt_id'] . '?from=admin')) ?>">Open latest</a><?php endif; ?></td><td><span class="integrity-<?= e($assignment['integrity_status'] ?: 'clear') ?>"><?= e(ucfirst($assignment['integrity_status'] ?: '—')) ?></span></td><td><?php if (in_array($assignment['status'], ['assigned', 'in_progress'], true)): ?><button class="text-button danger-text" type="button" data-revoke-assignment="<?= e($assignment['id']) ?>">Revoke</button><?php endif; ?></td></tr>
              <?php endforeach; ?>
            </tbody></table></div>
          </details>
        <?php endforeach; ?>
        <div class="table-empty" data-assignment-filter-empty hidden>No assignments match those filters.</div>
      </div>
    </section>
  </section>
  <?php endif; ?>

  <?php if (!empty($user['can_review_leave'])): ?>
  <section class="admin-tab-panel" data-admin-panel="leave" <?= $activeTab !== 'leave' ? 'hidden' : '' ?>>
    <div class="admin-section-head"><div><span class="eyebrow">LEAVE REVIEW</span><h3>Leave requests</h3><p>Review pending requests and browse approved and closed requests below.</p></div><span class="queue-count"><?= e(count($pendingLeave)) ?> pending</span></div>
    <?php
    $leaveReviewTimezone = new DateTimeZone(date_default_timezone_get());
    $leaveReviewToday = new DateTimeImmutable('today', $leaveReviewTimezone);
    ?>
    <?php foreach ($leaveReviewGroups as $leaveGroup): ?>
      <?php
      if ($leaveGroup['requests'] === [] && !in_array($leaveGroup['key'], ['pending', 'approved'], true)) continue;
      $hasCollapsiblePeriods = in_array($leaveGroup['key'], ['approved', 'closed'], true);
      $leaveReviewYears = [];
      foreach ($leaveGroup['requests'] as $request) {
          $groupDate = (new DateTimeImmutable($request['decision_at'] ?? $request['start_date'], $leaveReviewTimezone))
              ->setTimezone($leaveReviewTimezone);
          $periodYear = $hasCollapsiblePeriods ? (int) $groupDate->format('Y') : 0;
          $monthLabel = $groupDate->format($hasCollapsiblePeriods ? 'F' : 'F Y');
          $leaveReviewYears[$periodYear][$monthLabel][] = $request;
      }
      ?>
      <details class="leave-review-section <?= e($leaveGroup['key']) ?>" aria-labelledby="leave-review-<?= e($leaveGroup['key']) ?>" <?= in_array($leaveGroup['key'], ['pending', 'conditional'], true) ? 'open' : '' ?>>
        <summary class="leave-review-section-head"><span class="leave-review-section-icon" aria-hidden="true"><?= ERCHub\HubIcon::svg($leaveGroup['icon']) ?></span><div><h4 id="leave-review-<?= e($leaveGroup['key']) ?>"><?= e($leaveGroup['title']) ?></h4><p><?= e($leaveGroup['description']) ?></p></div><span class="leave-review-section-count"><?= e(count($leaveGroup['requests'])) ?> request<?= count($leaveGroup['requests']) === 1 ? '' : 's' ?></span><span class="leave-review-section-chevron" aria-hidden="true"><i class="ui-chevron"></i></span></summary>
        <?php if ($leaveReviewYears === []): ?>
        <div class="empty-state test-empty panel"><span>✓</span><strong><?= $leaveGroup['key'] === 'pending' ? 'Nothing waiting' : 'No approved leave' ?></strong><p><?= $leaveGroup['key'] === 'pending' ? 'All leave requests have been reviewed.' : 'Approved requests will appear here.' ?></p></div>
        <?php else: ?>
        <?php foreach ($leaveReviewYears as $periodYear => $leaveReviewMonths): ?>
        <?php if ($hasCollapsiblePeriods): ?>
          <?php
          $isCurrentYear = $periodYear === (int) $leaveReviewToday->format('Y');
          $yearRequestCount = array_sum(array_map('count', $leaveReviewMonths));
          ?>
        <details class="leave-review-year" <?= $isCurrentYear ? 'open' : '' ?>>
          <summary class="leave-review-period-summary">
            <strong><?= e($periodYear) ?></strong>
            <small><?= e($yearRequestCount) ?> request<?= $yearRequestCount === 1 ? '' : 's' ?></small>
            <i class="ui-chevron" aria-hidden="true"></i>
          </summary>
        <?php endif; ?>
        <div class="leave-review-months">
        <?php foreach ($leaveReviewMonths as $monthLabel => $monthRequests): ?>
        <div class="leave-review-month" style="--leave-review-month-size:<?= e(count($monthRequests)) ?>">
          <?php if ($hasCollapsiblePeriods): ?>
          <details class="leave-review-month-disclosure" <?= $isCurrentYear && $monthLabel === $leaveReviewToday->format('F') ? 'open' : '' ?>>
            <summary class="leave-review-period-summary">
              <strong><?= e($monthLabel) ?></strong>
              <small><?= e(count($monthRequests)) ?> request<?= count($monthRequests) === 1 ? '' : 's' ?></small>
              <i class="ui-chevron" aria-hidden="true"></i>
            </summary>
          <?php else: ?>
          <h5><?= e($monthLabel) ?></h5>
          <?php endif; ?>
          <div class="leave-review-grid">
            <?php foreach ($monthRequests as $request): ?>
              <?php
                $adminLeaveStatusLabel = $request['status'] === 'conditional' ? 'Conditional approval' : ucwords(str_replace('_', ' ', $request['status']));
                $leaveSubmittedAt = (new DateTimeImmutable($request['created_at']))->setTimezone($leaveReviewTimezone);
                $leaveBlockCount = count($request['periods']);
                $leaveReason = trim($request['reason']);
                $leaveReviewerNote = trim($request['supervisor_note']);
              ?>
              <article class="leave-review-card panel <?= e($request['status']) ?>" data-leave-review-id="<?= e($request['id']) ?>">
                <header>
                  <span class="person-avatar" style="<?= e(hub_avatar_style($request)) ?>"><?= e(hub_initials($request)) ?></span>
                  <span class="leave-review-person">
                    <strong><?= e($request['display_name'] ?: $request['username']) ?></strong>
                    <small>@<?= e($request['username']) ?> · <time datetime="<?= e($request['created_at']) ?>">Submitted <?= e($leaveSubmittedAt->format('j M Y, H:i')) ?></time></small>
                  </span>
                  <span class="leave-status <?= e($request['status']) ?>"><?= e($adminLeaveStatusLabel) ?></span>
                </header>
                <div class="leave-review-dates">
                  <strong><?= e($request['date_summary']) ?></strong>
                  <span>
                    <?= e($days($request['requested_days'])) ?> leave day<?= $request['requested_days'] === 1.0 ? '' : 's' ?>
                    <?php if ($leaveBlockCount > 1): ?> · <?= e($leaveBlockCount) ?> date blocks<?php endif; ?>
                    <?php if ($request['booked_bank_holidays'] !== []): ?> · <?= e(count($request['booked_bank_holidays'])) ?> BH booked<?php endif; ?>
                  </span>
                </div>
                <?php if ($leaveReason !== ''): ?><p><?= e($leaveReason) ?></p><?php endif; ?>
                <div class="leave-request-meta">
                  <?php if (!$request['rota_linked'] && $leaveGroup['key'] !== 'closed'): ?>
                    <small class="rota-link-state">Not linked to rota — balance only</small>
                  <?php endif; ?>
                  <?php $decisionBalances = $request['decision_balances'] ?? []; ?>
                  <?php if ($decisionBalances !== []): ?>
                    <?php foreach ($decisionBalances as $balanceYear => $movement): ?>
                      <span class="leave-request-balance"><?= e($balanceYear) ?> balance (days) · Before <b><?= e($days($movement['before'])) ?></b> · After <b><?= e($days($movement['after'])) ?></b></span>
                    <?php endforeach; ?>
                  <?php elseif (in_array($leaveGroup['key'], ['approved', 'closed'], true)): ?>
                    <span class="leave-request-balance"><?= in_array($request['status'], ['declined', 'withdrawn'], true) ? 'No days deducted' : 'Balance at decision unavailable' ?></span>
                  <?php else: ?>
                    <span class="leave-request-balance"><?= e($request['leave_year']) ?> balance · <b><?= e($days($request['balance_available_days'])) ?></b> available · <?= e($days($request['balance_remaining_days'])) ?> remaining</span>
                  <?php endif; ?>
                  <?php if (!empty($request['next_year_days'])): ?>
                    <span class="leave-advance-badge">Allowance split · <?= e($days($request['leave_year_days'])) ?> days from <?= e($request['leave_year']) ?> · <?= e($days($request['next_year_days'])) ?> days from <?= e($request['leave_year'] + 1) ?></span>
                  <?php endif; ?>
                  <?php if (!empty($user['can_manage_leave_balances']) && in_array($request['leave_year'], $leaveYears, true)): ?>
                    <button class="text-button leave-request-history" type="button" data-balance-history="<?= e($request['user_id']) ?>" data-balance-history-name="<?= e($request['display_name'] ?: $request['username']) ?>" data-balance-history-year="<?= e($request['leave_year']) ?>">View <?= e($request['leave_year']) ?> history</button>
                  <?php endif; ?>
                </div>
                <?php
                $leaveRotaPreviewVariant = 'admin';
                $leaveRotaPreviewOpen = in_array($leaveGroup['key'], ['pending', 'conditional'], true);
                include __DIR__ . '/_leave-rota-preview.php';
                ?>
                <?php if ($request['status'] === 'pending'): ?>
                  <footer>
                    <button class="button small ghost" type="button" data-review-leave="<?= e($request['id']) ?>" data-decision="declined">Decline</button>
                    <button class="button small ghost conditional-button" type="button" data-review-leave="<?= e($request['id']) ?>" data-decision="conditional">Approve with conditions</button>
                    <button class="button small primary" type="button" data-review-leave="<?= e($request['id']) ?>" data-decision="approved">Approve</button>
                  </footer>
                <?php elseif ($request['status'] === 'approved' || $leaveReviewerNote !== ''): ?>
                  <footer>
                    <?php if ($leaveReviewerNote !== ''): ?><span class="leave-review-note"><?= e($leaveReviewerNote) ?></span><?php endif; ?>
                    <?php if ($request['status'] === 'approved'): ?><button class="text-button danger-text" type="button" data-cancel-leave="<?= e($request['id']) ?>">Cancel approval</button><?php endif; ?>
                  </footer>
                <?php endif; ?>
              </article>
            <?php endforeach; ?>
          </div>
          <?php if ($hasCollapsiblePeriods): ?></details><?php endif; ?>
        </div>
        <?php endforeach; ?>
        </div>
        <?php if ($hasCollapsiblePeriods): ?></details><?php endif; ?>
        <?php endforeach; ?>
        <?php endif; ?>
      </details>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

  <?php if (!empty($user['can_manage_leave_balances'])): ?>
  <section class="admin-tab-panel" data-admin-panel="balances" <?= $activeTab !== 'balances' ? 'hidden' : '' ?>>
    <div class="admin-section-head">
      <div><span class="eyebrow"><?= e($leaveAdmin['year']) ?> ENTITLEMENTS</span><h3>Leave balances</h3>
        <?php if ($leaveAccountFilter === 'active'): ?><p>Adjust a balance, schedule an allowance, or set every active allowance to 28 days.</p><?php endif; ?>
      </div>
      <?php if ($leaveAccountFilter === 'active'): ?><button class="button dark" type="button" data-replenish-leave>Replenish everyone to 28</button><?php endif; ?>
    </div>
    <section class="panel admin-table-panel">
      <div class="admin-table-toolbar leave-balance-toolbar">
        <label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search users" aria-label="Search users" data-balance-search></label>
        <form class="leave-year-picker" method="get" action="<?= e(hub_url('/admin')) ?>">
          <input type="hidden" name="tab" value="balances">
          <label>Leave year
            <select name="year">
              <?php foreach ($leaveYears as $yearOption): ?>
                <option value="<?= e($yearOption) ?>" <?= $yearOption === $leaveAdmin['year'] ? 'selected' : '' ?>><?= e($yearOption) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <label>Accounts
            <select name="accounts" data-leave-account-filter>
              <?php foreach ($leaveAdmin['account_filters'] ?? ['active' => 'Active staff'] as $filter => $label): ?>
                <option value="<?= e($filter) ?>" <?= $filter === $leaveAccountFilter ? 'selected' : '' ?>><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
          </label>
          <button class="button small ghost" type="submit">View</button>
        </form>
      </div>
      <?php if ($leaveAdmin['balances'] === []): ?>
        <div class="empty-state test-empty"><strong>No accounts in this view</strong></div>
      <?php else: ?>
      <div class="responsive-table-wrap"><table class="data-table balance-table"><thead><tr><th>User</th><th>Allowance</th><th>Adjustments</th><th>Used</th><th>Pending</th><th>Remaining</th><th>Sick leave</th><th>Rota</th><th></th></tr></thead><tbody>
      <?php foreach ($leaveAdmin['balances'] as $balance): ?>
        <tr data-balance-row data-search="<?= e(mb_strtolower($balance['display_name'] . ' ' . $balance['username'] . ' ' . $balance['position'])) ?>">
          <td><strong><?= e($balance['display_name'] ?: $balance['username']) ?></strong><small>@<?= e($balance['username']) ?> · <?= e($balance['position']) ?><?= $balance['active'] ? '' : ' · Inactive' ?></small></td>
          <?php if ($balance['allowance_days'] === null): ?>
            <td colspan="5">No entitlement recorded for <?= e($leaveAdmin['year']) ?></td>
          <?php else: ?>
            <td><?= e($days($balance['allowance_days'])) ?><?php if ($balance['active'] && $balance['replenishment'] !== null): ?><small class="balance-replenishment-hint">Renews <?= e($balance['replenishment']['run_at_label']) ?></small><?php endif; ?></td>
            <td><?= $balance['adjustment_days'] > 0 ? '+' : '' ?><?= e($days($balance['adjustment_days'])) ?></td><td><?= e($days($balance['used_days'])) ?></td><td><?= e($days($balance['pending_days'])) ?></td>
            <td><strong><?= e($days($balance['remaining_days'])) ?></strong><small><?= e($days($balance['available_days'])) ?> available</small></td>
          <?php endif; ?>
          <td><?php if ($balance['sick_leave'] ?? null): $sickLeave = $balance['sick_leave']; ?><button class="text-button sick-leave-balance-button" type="button" data-sick-leave-user="<?= e($balance['id']) ?>" data-sick-leave-name="<?= e(($balance['display_name'] ?: $balance['username']) . ' · Sick leave') ?>"><strong><?= e($sickLeave['used_days']) ?> day<?= $sickLeave['used_days'] === 1 ? '' : 's' ?></strong><small><?= e($sickLeave['label']) ?></small><?php if ($sickLeave['scheduled_days']): ?><small><?= e($sickLeave['scheduled_days']) ?> scheduled</small><?php endif; ?></button><?php else: ?>—<?php endif; ?></td>
          <td><span class="rota-link-state <?= $balance['rota_linked'] ? 'linked' : '' ?>"><?= $balance['rota_linked'] ? 'Linked' : 'Not linked' ?></span></td>
          <td><span class="balance-row-actions">
            <button class="text-button" type="button" data-balance-history="<?= e($balance['id']) ?>" data-balance-history-name="<?= e($balance['display_name'] ?: $balance['username']) ?>">View history</button>
            <?php if ($balance['active'] && $balance['allowance_days'] !== null): ?><button class="button small ghost" type="button" data-adjust-balance="<?= e($balance['id']) ?>">Adjust</button><?php endif; ?>
          </span></td>
        </tr>
      <?php endforeach; ?>
    </tbody></table></div>
      <?php endif; ?>
    </section>
  </section>
  <?php endif; ?>

  <?php if (!empty($user['can_manage_initials'])): ?>
  <section class="admin-tab-panel" data-admin-panel="people" <?= $activeTab !== 'people' ? 'hidden' : '' ?>>
    <div class="admin-section-head"><div><span class="eyebrow">ACCOUNT IDENTITY</span><h3>Avatar initials &amp; colours</h3><p>Give each person one recognisable avatar colour across the Hub, and choose the short label shown inside it.</p></div></div>
    <section class="panel admin-table-panel"><div class="admin-table-toolbar"><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search users" data-people-search></label><span>Administrator only</span></div><div class="responsive-table-wrap"><table class="data-table people-initials-table"><thead><tr><th>Person</th><th>Role</th><th>Initials</th><th>Avatar colour</th><th>Account</th><th></th></tr></thead><tbody>
      <?php foreach ($peopleAdmin as $account): ?><?php $effectiveAvatarColour = hub_avatar_colour($account); ?><tr data-person-row data-search="<?= e(mb_strtolower($account['display_name'] . ' ' . $account['username'] . ' ' . $account['position'] . ' ' . $account['initials'])) ?>"><td><span class="identity-cell"><span class="person-avatar" style="<?= e(hub_avatar_style($account)) ?>"><?= e(hub_initials($account)) ?></span><span><strong><?= e($account['display_name'] ?: $account['username']) ?></strong><small>@<?= e($account['username']) ?></small></span></span></td><td><?= e($account['position']) ?></td><td><strong class="initials-value"><?= e($account['initials'] ?: hub_initials($account)) ?></strong><small><?= $account['initials'] ? 'Custom' : 'Automatic' ?></small></td><td><span class="avatar-colour-cell"><i style="--avatar-colour:<?= e($effectiveAvatarColour) ?>"></i><span><strong><?= e($effectiveAvatarColour) ?></strong><small><?= $account['avatar_colour'] ? 'Custom' : 'Automatic' ?></small></span></span></td><td><span class="result-pill <?= $account['active'] ? 'pass' : 'neutral' ?>"><?= $account['active'] ? 'Active' : 'Disabled' ?></span></td><td><button class="button small ghost" type="button" data-edit-initials="<?= e($account['id']) ?>">Change</button></td></tr><?php endforeach; ?>
    </tbody></table></div></section>
  </section>
  <?php endif; ?>

  <?php if (!empty($user['can_manage_permissions']) && is_array($permissionsAdmin)): ?>
  <section class="admin-tab-panel" data-admin-panel="powers" <?= $activeTab !== 'powers' ? 'hidden' : '' ?>>
    <div class="admin-section-head"><div><span class="eyebrow">ACCESS CONTROL</span><h3>Powers</h3><p>Choose Read, Write or Manage for supported modules. Default uses the Hub’s ordinary access for that position. Site Administrator and Observer access are assigned per account.</p></div><span class="power-safety-note">Administrator controlled</span></div>
    <div class="power-catalogue" aria-label="Available powers">
      <?php foreach ($permissionsAdmin['capabilities'] as $capability): ?>
        <article><span><?= e($capability['area']) ?></span><strong><?= e($capability['label']) ?></strong><small><?= e($capability['description']) ?></small></article>
      <?php endforeach; ?>
    </div>
    <div class="power-scope-grid">
      <section class="panel admin-table-panel">
        <div class="admin-table-toolbar"><div><strong>Rank Powers</strong><small>Applied to everyone who holds that position now or in future</small></div><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search positions" data-position-power-search></label></div>
        <div class="responsive-table-wrap"><table class="data-table power-table"><thead><tr><th>Position</th><th>Effective Powers</th><th>Extra grants</th><th></th></tr></thead><tbody>
          <?php foreach ($permissionsAdmin['positions'] as $position): ?>
            <tr data-position-power-row data-search="<?= e(mb_strtolower($position['name'] . ' ' . implode(' ', $position['effective']))) ?>">
              <td><strong><?= e($position['name']) ?></strong><small><?= count($position['baseline']) ?> built-in power<?= count($position['baseline']) === 1 ? '' : 's' ?></small></td>
              <td><span class="power-chip-list"><?php if ($position['effective'] === []): ?><em>Default access</em><?php else: ?><?php foreach ($position['effective'] as $capability): ?><span><?= e($powerLabels[$capability] ?? $capability) ?></span><?php endforeach; ?><?php endif; ?></span></td>
              <td><strong><?= e(count($position['grants'])) ?></strong><small>position grant<?= count($position['grants']) === 1 ? '' : 's' ?></small></td>
              <td><?php if (empty($position['protected'])): ?><button class="button small ghost" type="button" data-edit-power data-power-type="position" data-power-id="<?= e($position['name']) ?>">Manage</button><?php else: ?><span class="power-protected-chip">Account-specific</span><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
      </section>
      <section class="panel admin-table-panel">
        <div class="admin-table-toolbar"><div><strong>Individual powers</strong><small>Add access or switch off powers inherited from a lower position</small></div><label class="search-field"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search people" data-user-power-search></label></div>
        <div class="responsive-table-wrap"><table class="data-table power-table individual-power-table"><thead><tr><th>Person</th><th>Position</th><th>Individual overrides</th><th></th></tr></thead><tbody>
          <?php foreach ($permissionsAdmin['users'] as $index => $account): ?>
            <tr data-user-power-row data-search="<?= e(mb_strtolower($account['display_name'] . ' ' . $account['username'] . ' ' . $account['position'] . ' ' . implode(' ', $account['grants']))) ?>">
              <td><span class="identity-cell"><span class="person-avatar" style="<?= e(hub_avatar_style($account)) ?>"><?= e(hub_initials($account)) ?></span><span><strong><?= e($account['display_name'] ?: $account['username']) ?></strong><small>@<?= e($account['username']) ?></small></span></span></td>
              <td><?= e($account['position']) ?><small><?= e(count($account['position_effective'])) ?> inherited</small></td>
              <td><span class="power-chip-list direct"><?php if ($account['grants'] === [] && empty($account['denials'])): ?><em>None</em><?php else: ?><?php foreach ($account['grants'] as $capability): ?><span>+ <?= e($powerLabels[$capability] ?? $capability) ?></span><?php endforeach; ?><?php foreach ($account['denials'] ?? [] as $capability): ?><span class="denied">− <?= e($powerLabels[$capability] ?? $capability) ?></span><?php endforeach; ?><?php endif; ?></span></td>
              <td><?php if (empty($account['protected'])): ?><button class="button small ghost" type="button" data-edit-power data-power-type="user" data-power-id="<?= e($account['id']) ?>">Manage</button><?php else: ?><span class="power-protected-chip">Protected</span><?php endif; ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody></table></div>
      </section>
    </div>
    <p class="power-footnote">Administrator management powers stay protected; their Site Administrator grant can be switched on or off individually. Set Observer modules to Off, View or Write per account in Account Creator.</p>
  </section>
  <?php endif; ?>
  <?php require __DIR__.'/admin-employee-shifts.php'; ?>
</div>

<dialog class="overlay-dialog admin-test-dialog" data-test-dialog><form data-test-form><header class="dialog-head"><div><span class="dialog-kicker">TEST BANK</span><h2 data-test-dialog-title>Create a test</h2><p>Timing and integrity rules are enforced by the server and browser workspace.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header><div class="dialog-body admin-form-body"><input type="hidden" name="id"><label class="stacked-field">Title<input name="title" maxlength="180" required></label><label class="stacked-field">Description<textarea name="description" maxlength="1000"></textarea></label><label class="stacked-field">Instructions shown to candidates<textarea name="instructions" maxlength="10000"></textarea></label><div class="form-grid three-columns no-margin"><label>Time limit (minutes)<input type="number" name="time_limit_minutes" min="1" max="480" value="30" required></label><label>Pass mark (%)<input type="number" name="pass_mark_percent" min="0" max="100" step="0.01" value="80" required></label><label>Maximum attempts<input type="number" name="max_attempts" min="1" max="20" value="1" required></label><label>Questions per attempt<input type="number" name="questions_per_attempt" min="0" max="500" value="0"><small>0 uses every attached question.</small></label><label>Focus limit<input type="number" name="max_focus_violations" min="1" max="20" value="3" required></label><label>Status<select name="status"><option value="draft">Draft</option><option value="published">Published</option><option value="archived">Archived</option></select></label></div><div class="admin-switch-grid"><label class="switch-card"><input type="checkbox" name="randomize_questions" checked><span class="switch-control"></span><span><strong>Randomise questions</strong><small>Different order per attempt</small></span></label><label class="switch-card"><input type="checkbox" name="randomize_options" checked><span class="switch-control"></span><span><strong>Randomise options</strong><small>Choice order varies safely</small></span></label><label class="switch-card"><input type="checkbox" name="require_fullscreen" checked><span class="switch-control"></span><span><strong>Require fullscreen</strong><small>Exits count as integrity flags</small></span></label></div></div><footer class="dialog-foot"><button class="text-button danger-text" type="button" data-archive-test hidden>Archive test</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save test</button></footer></form></dialog>

<dialog class="overlay-dialog integrity-settings-dialog" data-integrity-dialog aria-labelledby="integrity-settings-title">
  <form data-integrity-form>
    <header class="dialog-head"><div><span class="dialog-kicker">TEST SECURITY</span><h2 id="integrity-settings-title">Anti-cheat settings</h2><p>Decide whether each monitored signal is recorded, sent for review, or treated as a breach.</p></div><button class="dialog-close" type="button" data-dialog-close aria-label="Close">×</button></header>
    <div class="dialog-body integrity-settings-body">
      <div class="integrity-settings-note"><span>i</span><p><strong>Only a Breach response can enforce a display restriction.</strong><small>Record only will not block test entry, interrupt an attempt or count toward its focus limit. Historical results keep their original classification.</small></p></div>
      <div class="integrity-rule-list">
        <?php foreach (($testsAdmin['integrity_rules'] ?? []) as $rule): ?>
          <article class="integrity-rule-card classification-<?= e($rule['classification']) ?>" data-integrity-rule data-event-type="<?= e($rule['event_type']) ?>">
            <span class="integrity-rule-mark" aria-hidden="true"></span>
            <span class="integrity-rule-copy"><strong><?= e($rule['name']) ?></strong><small><?= e($rule['description']) ?></small><?php if (isset($integrityRuleHints[$rule['event_type']])): ?><em><?= e($integrityRuleHints[$rule['event_type']]) ?></em><?php endif; ?><code><?= e($rule['event_type']) ?></code></span>
            <label class="integrity-response"><span>Response</span><select data-integrity-classification><option value="record" <?= $rule['classification'] === 'record' ? 'selected' : '' ?>>Record only</option><option value="review" <?= $rule['classification'] === 'review' ? 'selected' : '' ?>>Review flag</option><option value="breach" <?= $rule['classification'] === 'breach' ? 'selected' : '' ?>>Breach</option></select></label>
            <div class="integrity-rule-switches">
              <label><input type="checkbox" data-integrity-counts <?= $rule['counts_toward_limit'] ? 'checked' : '' ?> <?= $rule['classification'] === 'record' ? 'disabled' : '' ?>><span><strong>Count toward focus limit</strong><small>Review and breach signals can force submission at the test limit</small></span></label>
              <label><input type="checkbox" data-integrity-auto-submit <?= $rule['auto_submit'] ? 'checked' : '' ?> <?= $rule['classification'] !== 'breach' ? 'disabled' : '' ?>><span><strong>Submit immediately</strong><small>Available for breach-class signals only</small></span></label>
            </div>
          </article>
        <?php endforeach; ?>
      </div>
    </div>
    <footer class="dialog-foot"><button class="text-button integrity-restore-default" type="button" data-integrity-restore-default>↺ Restore To Default</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save anti-cheat rules</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog admin-question-dialog" data-question-dialog>
  <form data-question-form>
    <header class="dialog-head"><div><span class="dialog-kicker">QUESTION BANK</span><h2 data-question-dialog-title>Create a question</h2><p>Categories organise the bank; marking keys remain server-side.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header>
    <div class="dialog-body admin-form-body">
      <input type="hidden" name="id">
      <label class="stacked-field">Question<textarea name="question_text" maxlength="10000" required></textarea></label>
      <div class="form-grid three-columns no-margin">
        <label>Category<select name="category_choice" data-question-category-choice required><?php foreach ($questionCategories as $category): ?><option value="<?= e($category['id']) ?>"<?= mb_strtolower((string) $category['name']) === 'general' && (int) $category['depth'] === 0 ? ' selected' : '' ?>><?= e(str_repeat('— ', min(8, (int) $category['depth'])) . $category['name']) ?></option><?php endforeach; ?><option value="__new__">+ New top-level category…</option></select></label>
        <label>Question type<select name="question_type" data-question-type><option value="single">Single choice</option><option value="multiple">Multiple choice</option><option value="true_false">True / false</option><option value="text">Text answer</option></select></label>
        <label>Points<input type="number" name="points" min="0.01" max="1000" step="0.01" value="1" required></label>
      </div>
      <label class="stacked-field question-new-category" data-question-new-category hidden>New category name<input name="new_category" maxlength="120" placeholder="Enter a clear category name" autocomplete="off"><small>The category is created when this question is saved.</small></label>
      <label class="stacked-field">Tags <em>optional; comma separated</em><input name="tags" maxlength="500" placeholder="safety, induction"></label>
      <section class="question-answer-editor" data-choice-options>
        <div class="question-answer-editor-head"><span><strong>Answers</strong><small>Use 2–12 answers and mark the correct one(s).</small></span><small data-choice-mode-hint>Choose one correct answer</small></div>
        <div class="question-answer-lines" data-choice-lines></div>
        <button class="inline-add-line" type="button" data-add-answer><span>+</span> Add new answer</button>
      </section>
      <label class="stacked-field" data-correct-boolean hidden>Correct answer<select name="correct_boolean"><option value="true">True</option><option value="false">False</option></select></label>
      <label class="stacked-field" data-correct-text hidden>Accepted answers <em>one per line; comparison ignores case and repeated spaces</em><textarea name="correct_text"></textarea></label>
      <label class="stacked-field">Explanation for administrators <em>optional</em><textarea name="explanation" maxlength="10000"></textarea></label>
    </div>
    <footer class="dialog-foot"><button class="text-button danger-text" type="button" data-archive-question-dialog hidden>Archive</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save question</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog question-link-dialog" data-question-link-dialog>
  <form data-question-link-form>
    <header class="dialog-head"><div><span class="dialog-kicker">TEST QUESTIONS</span><h2 data-question-link-title>Choose questions</h2><p>Browse by category, then choose individual questions or a whole section.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header>
    <div class="dialog-body question-picker-body">
      <input type="hidden" name="test_id">
      <div class="question-picker-toolbar">
        <label class="search-field dialog-search"><span><?= ERCHub\HubIcon::svg('magnifying-glass') ?></span><input type="search" placeholder="Search questions, categories or tags" data-link-question-search></label>
        <button class="button small ghost question-picker-selected-toggle" type="button" data-link-question-selected aria-pressed="false">Selected only <b data-link-selected-count>0</b></button>
      </div>
      <div class="question-picker-workspace">
        <nav class="question-picker-category-rail" data-question-picker-category-rail aria-label="Filter questions by category"></nav>
        <div class="question-checkbox-list" data-question-checkbox-list></div>
      </div>
    </div>
    <footer class="dialog-foot"><span data-question-selection-count>0 selected</span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save question set</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog assignment-dialog" data-assignment-dialog><form data-assignment-form><header class="dialog-head"><div><span class="dialog-kicker">ASSIGN TEST</span><h2>Notify users</h2><p>Every selected account receives an in-app notification immediately.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header><div class="dialog-body"><div class="form-grid two-columns no-margin"><label>Published test<select name="test_id" required><?php foreach ($publishedTests as $test): ?><option value="<?= e($test['id']) ?>"><?= e($test['title']) ?></option><?php endforeach; ?></select></label><label>Due date and time <small>optional</small><input type="datetime-local" name="due_at"></label></div><aside class="form-information compact assignment-repeat-note"><span>↻</span><p><strong>Repeat assignments are supported.</strong> Each new copy has its own deadline, attempts and result history, even if an earlier copy is still outstanding.</p></aside><fieldset class="user-check-grid"><legend>Assign to</legend><?php foreach ($testsAdmin['users'] as $account): ?><label><input type="checkbox" name="user_ids[]" value="<?= e($account['id']) ?>"><span class="person-avatar" style="<?= e(hub_avatar_style($account)) ?>"><?= e(hub_initials($account)) ?></span><span><strong><?= e($account['display_name'] ?: $account['username']) ?></strong><small><?= e($account['position']) ?></small></span></label><?php endforeach; ?></fieldset></div><footer class="dialog-foot"><span data-assignment-selection>0 selected</span><span data-assignment-repeat-summary aria-live="polite"></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Create assignments</button></footer></form></dialog>

<dialog class="overlay-dialog assignment-results-dialog" data-assignment-results-dialog><div class="assignment-results-shell"><header class="dialog-head"><div><span class="dialog-kicker">ATTEMPT HISTORY</span><h2 data-assignment-results-title>Assignment results</h2><p data-assignment-results-subtitle></p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header><div class="dialog-body" data-assignment-results-body></div><footer class="dialog-foot assignment-results-foot"><button class="text-button danger-text" type="button" data-clear-assignment-history hidden>Clear All Test Results</button><span></span><a class="button ghost button-link" href="#" data-progression-report>Print progression</a><button class="button primary" type="button" data-dialog-close>Done</button></footer></div></dialog>

<?php if (!empty($user['can_manage_initials'])): ?><dialog class="overlay-dialog small-dialog" data-initials-dialog><form data-initials-form><header class="dialog-head"><div><span class="dialog-kicker">ACCOUNT IDENTITY</span><h2 data-initials-title>Change avatar</h2><p>Set the initials and one fixed colour used for this person everywhere in the Hub.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header><div class="dialog-body avatar-identity-form"><input type="hidden" name="user_id"><input type="hidden" name="automatic_colour"><label class="stacked-field">Initials <em>leave blank for automatic</em><input name="initials" maxlength="6" autocomplete="off" placeholder="Automatic"></label><label>Avatar colour<span class="avatar-colour-input"><input type="color" name="avatar_colour" value="#D9F0EA" aria-label="Avatar colour"><output data-avatar-colour-value>#D9F0EA</output><span class="person-avatar" data-avatar-preview>AB</span></span></label><button class="text-button avatar-colour-reset" type="button" data-reset-avatar-colour>Use automatic colour</button></div><footer class="dialog-foot"><button class="text-button" type="button" data-reset-initials>Reset initials</button><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save avatar</button></footer></form></dialog><?php endif; ?>

<dialog class="overlay-dialog small-dialog" data-leave-review-dialog aria-labelledby="leave-review-title">
  <form data-leave-review-form>
    <header class="dialog-head">
      <div><span class="dialog-kicker">LEAVE DECISION</span><h2 id="leave-review-title" data-leave-review-title>Review request</h2><p data-leave-review-summary></p></div>
      <button class="dialog-close" type="button" data-dialog-close aria-label="Close leave review">×</button>
    </header>
    <div class="dialog-body">
      <input type="hidden" name="request_id"><input type="hidden" name="decision">
      <label class="stacked-field" data-leave-review-note-label>Reviewer note <em data-leave-note-requirement>optional</em>
        <textarea name="note" maxlength="1000" placeholder="Shown to the user with the decision"></textarea>
        <small data-leave-condition-help hidden>The requester must accept these conditions before their balance or rota changes.</small>
      </label>
      <fieldset class="leave-advance-options leave-advance-review" data-leave-advance-review hidden>
        <legend>Next-year allowance</legend>
        <p>This request will use the employee’s next renewal leave allotment balance. Do you wish to continue?</p>
        <p class="leave-advance-summary" data-leave-review-allocation></p>
        <label><input type="checkbox" name="confirm_advance" disabled><span>Confirm this allocation</span></label>
      </fieldset>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-leave-decision-button>Approve</button></footer>
  </form>
</dialog>

<dialog class="overlay-dialog balance-adjust-dialog" data-balance-dialog>
  <form data-balance-form>
    <header class="dialog-head"><div><span class="dialog-kicker">LEAVE ENTITLEMENT</span><h2 data-balance-title>Adjust balance</h2><p data-balance-description>Add or remove days now, or arrange the next allowance replenishment.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header>
    <div class="dialog-body balance-adjust-body">
      <input type="hidden" name="user_id"><input type="hidden" name="year" value="<?= e($leaveAdmin['year']) ?>"><input type="hidden" name="mode" value="adjust">
      <nav class="balance-mode-switch" aria-label="Balance action">
        <button class="active" type="button" data-balance-mode="adjust"><span>±</span><strong>Adjust now</strong><small>Add or remove days immediately</small></button>
        <button type="button" data-balance-mode="schedule"><span>↻</span><strong>Schedule replenishment</strong><small>Set the next allowance date</small></button>
      </nav>
      <section data-balance-adjust-panel>
        <div class="form-grid two-columns no-margin"><label>Days to add / remove<input type="number" name="delta" min="-365" max="365" step="0.25" placeholder="e.g. 2 or -1" required></label><label>Current balance<input name="current" disabled></label></div>
      </section>
      <section class="balance-schedule-panel" data-balance-schedule-panel hidden>
        <article class="balance-schedule-current" data-balance-schedule-current hidden><span>◷</span><div><strong>Replenishment scheduled</strong><small data-balance-schedule-summary></small></div><button class="text-button danger-text" type="button" data-cancel-balance-schedule>Cancel schedule</button></article>
        <div class="form-grid two-columns no-margin">
          <label>New annual allowance<input type="number" name="allowance_days" min="0.25" max="365" step="0.25" value="28"><small>Days available before any carry-over.</small></label>
          <label>Replenish on<input type="datetime-local" name="run_at" step="60"><small>Uses the Hub’s UK date and time.</small></label>
        </div>
        <div class="balance-schedule-options">
          <label class="switch-card"><input type="checkbox" name="carry_over"><span class="switch-control"></span><span><strong>Carry over unused days</strong><small>Add the positive available balance from the previous leave year.</small></span></label>
          <label class="switch-card"><input type="checkbox" name="recurring_annually"><span class="switch-control"></span><span><strong>Repeat every year</strong><small>Run again on the same local date and time each year.</small></span></label>
        </div>
        <aside class="form-information compact"><span>i</span><p>The year containing the scheduled date becomes the new allowance year. Pending requests remain pending.</p></aside>
      </section>
      <label class="stacked-field leave-reason-field"><span data-balance-note-label>Reason <em>optional</em></span><input name="note" maxlength="500" placeholder="Audit note"></label>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit" data-balance-submit>Apply adjustment</button></footer>
  </form>
</dialog>

<?php if (!empty($user['can_manage_leave_balances'])): ?>
<dialog class="overlay-dialog balance-history-dialog" data-balance-history-dialog aria-labelledby="leave-balance-history-title">
  <div class="balance-history-shell">
    <header class="dialog-head">
      <div><span class="dialog-kicker">LEAVE BALANCE HISTORY</span><h2 id="leave-balance-history-title" data-balance-history-title>Balance history</h2><p data-balance-history-subtitle role="status"></p></div>
      <button class="dialog-close" type="button" data-dialog-close aria-label="Close balance history">×</button>
    </header>
    <div class="dialog-body">
      <div class="leave-year-picker balance-history-year">
        <label>Leave year
          <select data-balance-history-year-select>
            <?php foreach ($leaveYears as $yearOption): ?>
              <option value="<?= e($yearOption) ?>" <?= $yearOption === $leaveAdmin['year'] ? 'selected' : '' ?>><?= e($yearOption) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
      </div>
      <div data-balance-history-body></div>
    </div>
    <footer class="dialog-foot"><span></span><span></span><button class="button primary" type="button" data-dialog-close>Done</button></footer>
  </div>
</dialog>
<?php endif; ?>
<?php if (!empty($user['can_manage_leave_balances'])) include __DIR__ . '/_sick-leave-dialog.php'; ?>

<?php if (!empty($user['can_manage_permissions'])): ?>
<dialog class="overlay-dialog power-dialog" data-power-dialog>
  <form data-power-form>
    <header class="dialog-head"><div><span class="dialog-kicker">ACCESS CONTROL</span><h2 data-power-dialog-title>Powers</h2><p data-power-dialog-subtitle>Powers take effect the next time the affected account loads a page.</p></div><button class="dialog-close" type="button" data-dialog-close>×</button></header>
    <div class="dialog-body">
      <input type="hidden" name="subject_type"><input type="hidden" name="subject_id">
      <div class="power-editor-note"><span>i</span><p><strong>Audited effective access</strong><small>Position defaults stay visible. When editing a person below Administrator, inherited powers can be switched off and restored here.</small></p></div>
      <fieldset class="power-option-list" data-power-options><legend>Available Powers</legend></fieldset>
    </div>
    <footer class="dialog-foot"><span data-power-selection-count></span><span></span><button class="button ghost" type="button" data-dialog-close>Cancel</button><button class="button primary" type="submit">Save powers</button></footer>
  </form>
</dialog>
<?php endif; ?>
