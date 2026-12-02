<?php
$tasksView = $dailyTasksData['view'];
$tasksLayout = $dailyTasksData['layout'];
$tasksDate = $dailyTasksData['date'];
$tasksToday = $dailyTasksData['today'];
$tasksDay = new DateTimeImmutable($tasksDate, new DateTimeZone($dailyTasksData['timezone']));
$tasksManage = $dailyTasksData['can_manage'];
$tasksRecurring = $tasksView === 'recurring';
$tasksTeam = $tasksView === 'team';
$tasksCalendar = $tasksLayout === 'calendar';
$tasksChecklist = !$tasksRecurring && !$tasksCalendar;
$tasksMonth = $tasksDay->modify('first day of this month');
$tasksUrl = static fn (string $view, string $date, string $layout = 'day'): string => hub_url('/resources/daily-tasks?' . http_build_query([
    'view' => $view, 'date' => $date,
    'layout' => $view !== 'recurring' && $layout === 'calendar' ? $layout : null,
]));
$tasksTitle = $tasksRecurring ? 'Recurring Assignments' : ($tasksTeam ? 'Team Tasks' : 'My Tasks');
?>
<div class="page-content daily-tasks-page" data-daily-tasks data-live-module="daily-tasks" data-live-mode="event" data-live-revision="<?= e($liveRevision ?? 0) ?>">
    <section class="page-intro">
        <div>
            <div class="eyebrow">Shift Checklists</div>
            <h2>Daily Tasks</h2>
            <p><?= $tasksRecurring ? 'Schedule tasks for selected days and working shifts on the Rota.'
                : ($tasksTeam ? 'Assign tasks and see who completed or skipped them.'
                    : 'Check off tasks assigned to you and tasks shared with your shift.') ?></p>
            <span class="live-sync-status module-live-status connecting" data-live-status role="status"><i></i><span>Connecting live…</span></span>
        </div>
        <?php if (!$tasksCalendar && ($tasksTeam || $tasksRecurring)): ?>
            <div class="page-intro-actions">
                <button class="button primary" type="button" data-daily-new disabled><?= $tasksRecurring ? 'New Recurring Task' : 'Assign Task' ?></button>
            </div>
        <?php endif; ?>
    </section>

    <div class="daily-task-navigation">
        <?php if ($tasksManage):
            $sectionTabs = [
                'label' => 'Daily Tasks views',
                'current' => $tasksView,
                'items' => [
                    'mine' => ['label' => 'My Tasks', 'href' => $tasksUrl('mine', $tasksDate, $tasksLayout)],
                    'team' => ['label' => 'Team Tasks', 'href' => $tasksUrl('team', $tasksDate, $tasksLayout)],
                    'recurring' => ['label' => 'Recurring', 'href' => $tasksUrl('recurring', $tasksDate, $tasksLayout)],
                ],
            ];
            require __DIR__ . '/_section-tabs.php';
        endif; ?>
        <?php if (!$tasksRecurring): ?>
            <nav class="daily-task-tabs daily-task-layout" aria-label="Daily Tasks layout">
                <a href="<?= e($tasksUrl($tasksView, $tasksDate)) ?>" <?= !$tasksCalendar ? 'aria-current="page"' : '' ?>>Checklist</a>
                <a href="<?= e($tasksUrl($tasksView, $tasksDate, 'calendar')) ?>" <?= $tasksCalendar ? 'aria-current="page"' : '' ?>>Calendar</a>
            </nav>
        <?php endif; ?>
    </div>

    <?php if ($tasksChecklist): ?>
        <div class="daily-task-clipboard">
            <div class="daily-task-clipboard-clip" aria-hidden="true"></div>
    <?php endif; ?>
    <section class="panel daily-task-board" aria-labelledby="daily-task-board-heading">
        <header class="daily-task-toolbar">
            <div>
                <h3 id="daily-task-board-heading"><?= e($tasksTitle) ?></h3>
                <?php if (!$tasksRecurring): ?>
                    <p><?= e($tasksDay->format($tasksCalendar ? 'F Y' : 'l, j F Y')) ?></p>
                <?php endif; ?>
            </div>
            <div class="daily-task-toolbar-actions">
                <?php if ($tasksCalendar): ?>
                    <div class="daily-task-date">
                        <?php if ($tasksMonth->format('Y-m') > '1900-01'): ?>
                            <a class="button ghost small daily-task-arrow" aria-label="Previous month" href="<?= e($tasksUrl($tasksView, $tasksMonth->modify('-1 month')->format('Y-m-d'), 'calendar')) ?>">‹</a>
                        <?php endif; ?>
                        <?php if ($tasksMonth->format('Y-m') < '9999-12'): ?>
                            <a class="button ghost small daily-task-arrow" aria-label="Next month" href="<?= e($tasksUrl($tasksView, $tasksMonth->modify('+1 month')->format('Y-m-d'), 'calendar')) ?>">›</a>
                        <?php endif; ?>
                    </div>
                    <a class="button ghost small" href="<?= e($tasksUrl($tasksView, $tasksToday, 'calendar')) ?>">Today</a>
                <?php elseif (!$tasksRecurring): ?>
                    <form class="daily-task-date" method="get" action="<?= e(hub_url('/resources/daily-tasks')) ?>">
                        <input type="hidden" name="view" value="<?= e($tasksView) ?>">
                        <?php if ($tasksDate > '1900-01-01'): ?>
                            <a class="button ghost small daily-task-arrow" aria-label="Previous Rota day" href="<?= e($tasksUrl($tasksView, $tasksDay->modify('-1 day')->format('Y-m-d'))) ?>">‹</a>
                        <?php endif; ?>
                        <label class="sr-only" for="daily-task-date">Rota Date</label>
                        <input id="daily-task-date" type="date" name="date" value="<?= e($tasksDate) ?>" min="1900-01-01" max="9999-12-31" required>
                        <button class="button ghost small" type="submit">Go</button>
                        <?php if ($tasksDate < '9999-12-31'): ?>
                            <a class="button ghost small daily-task-arrow" aria-label="Next Rota day" href="<?= e($tasksUrl($tasksView, $tasksDay->modify('+1 day')->format('Y-m-d'))) ?>">›</a>
                        <?php endif; ?>
                    </form>
                    <a class="button ghost small" href="<?= e($tasksUrl($tasksView, $tasksToday)) ?>">Today</a>
                <?php endif; ?>
                <button class="button ghost small" type="button" data-daily-refresh>Refresh</button>
            </div>
        </header>
        <?php if (!$tasksRecurring): ?>
            <div class="daily-task-day-note">
                <span><?= $tasksCalendar ? 'Select a date to open its checklist. Skipped tasks have a separate count.'
                    : ($tasksDate > $tasksToday ? 'Tasks can be updated from this Rota date.' : 'For a night shift, use the date it began on the Rota.') ?></span>
                <a href="<?= e(hub_url('/rota?month=' . substr($tasksDate, 0, 7))) ?>">Open Rota <span aria-hidden="true">↗</span></a>
            </div>
            <?php if (!$tasksCalendar): ?>
                <div class="daily-task-summary" data-daily-summary hidden>
                    <div><strong data-daily-progress-text></strong><span data-daily-needs-review></span></div>
                    <progress data-daily-progress aria-label="Task completion"></progress>
                </div>
            <?php endif; ?>
        <?php endif; ?>
        <p class="daily-task-error" role="alert" data-daily-error hidden></p>
        <div class="daily-task-list<?= $tasksCalendar ? ' daily-task-calendar-list' : '' ?>" data-daily-list></div>
        <noscript><p class="daily-task-empty">Enable JavaScript to use your shift checklist.</p></noscript>
    </section>
    <?php if ($tasksChecklist): ?>
        </div>
    <?php endif; ?>
</div>

<?php if (!$tasksCalendar && ($tasksTeam || $tasksRecurring)): ?>
    <dialog class="overlay-dialog daily-task-dialog" data-daily-editor aria-labelledby="daily-task-editor-heading">
        <form class="dialog-shell" method="dialog">
            <header class="dialog-head">
                <div>
                    <h2 id="daily-task-editor-heading"><?= $tasksRecurring ? 'New Recurring Task' : 'Assign Task' ?></h2>
                    <p data-daily-editor-context></p>
                </div>
                <button class="dialog-close" type="button" data-dialog-close aria-label="Close task editor">×</button>
            </header>
            <div class="dialog-body daily-task-fields">
                <p class="daily-task-error" role="alert" data-daily-form-error hidden></p>
                <label>Task Title <input name="title" type="text" maxlength="160" required autofocus></label>
                <?php
                $richTextControl = ['id' => 'daily-task-instructions', 'label' => 'Instructions', 'name' => 'instructions', 'maxlength' => 2000];
                require __DIR__ . '/_rich-text-editor.php';
                ?>
                <div class="daily-task-link-fields">
                    <label>Task Link (optional)
                        <input name="link_url" type="text" inputmode="url" maxlength="2048" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="daily-task-link-help">
                    </label>
                    <p class="muted-text" id="daily-task-link-help">Use a full web address or a Hub path such as /rota.</p>
                    <label class="daily-task-link-new-tab"><input type="checkbox" name="link_new_tab" disabled> Open in New Tab</label>
                </div>
                <fieldset class="daily-task-assignment" aria-label="Task Assignment" data-daily-assignment>
                    <label>
                        <span id="daily-task-shift-type-label">Rota Shift Type</span>
                        <select name="shift_type" data-daily-shift-type aria-labelledby="daily-task-shift-type-label" aria-controls="daily-task-shift-types" required></select>
                    </label>
                    <fieldset id="daily-task-shift-types" class="daily-task-option-group" data-daily-shift-types hidden disabled>
                        <legend>Choose Shift Types</legend>
                        <div class="daily-task-choice-list" data-daily-shift-type-list></div>
                    </fieldset>
                    <fieldset class="daily-task-assignment" aria-label="Task Recipients" data-daily-recipients>
                        <label>Assign To
                            <select name="assignee_scope" aria-controls="daily-task-people">
                                <option value="shared">Anyone on Shift</option>
                                <option value="selected">Selected People</option>
                                <?php if ($tasksRecurring): ?>
                                    <option value="all" hidden disabled>All Matching Staff (Individual Tasks)</option>
                                <?php endif; ?>
                            </select>
                        </label>
                        <p class="muted-text" data-daily-assignment-help aria-live="polite"></p>
                        <fieldset id="daily-task-people" class="daily-task-option-group" data-daily-people hidden disabled>
                            <legend>Choose People</legend>
                            <div class="daily-task-choice-list" data-daily-people-list></div>
                            <p class="muted-text" data-daily-people-empty hidden><?= $tasksRecurring
                                ? 'No active accounts are linked to the Rota.'
                                : 'No people are on a matching shift for this date.' ?></p>
                        </fieldset>
                    </fieldset>
                </fieldset>
                <?php if ($tasksRecurring): ?>
                    <div class="daily-task-cadence">
                        <label>Frequency
                            <select name="frequency">
                                <option value="daily">Daily</option>
                                <option value="weekly">Weekly</option>
                                <option value="monthly">Monthly</option>
                                <option value="shift_block">Last shift of block</option>
                            </select>
                        </label>
                        <label data-daily-repeat-interval>Repeat Every
                            <span class="daily-task-interval">
                                <input type="number" name="repeat_interval" min="1" max="99" value="1" required>
                                <span data-daily-repeat-unit>day</span>
                            </span>
                        </label>
                    </div>
                    <fieldset class="daily-task-option-group daily-task-weekdays" data-daily-weekdays>
                        <legend>Days of the Week</legend>
                        <div>
                            <?php foreach (['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'] as $index => $weekday): ?>
                                <label>
                                    <input type="checkbox" name="weekdays" value="<?= $index + 1 ?>" aria-label="<?= e($weekday) ?>" checked>
                                    <span><?= e(substr($weekday, 0, 3)) ?></span>
                                </label>
                            <?php endforeach; ?>
                        </div>
                    </fieldset>
                    <label data-daily-monthly hidden>Day of the Month
                        <input type="number" name="month_day" min="1" max="31" required disabled>
                    </label>
                    <p class="muted-text" data-daily-schedule-help></p>
                    <div class="daily-task-date-range">
                        <label><span data-daily-start-label>Starts On</span> <input type="date" name="starts_on" min="<?= e($tasksToday) ?>" max="9999-12-31" required></label>
                        <label>Ends On <input type="date" name="ends_on" min="<?= e($tasksToday) ?>" max="9999-12-31"></label>
                    </div>
                    <p class="muted-text">Leave Ends On blank to repeat until a manager stops the assignment.</p>
                <?php else: ?>
                    <label data-daily-single-shift hidden><span>Employee’s Rota Shift</span> <select name="shift" required disabled></select></label>
                <?php endif; ?>
            </div>
            <footer class="dialog-foot">
                <button class="button ghost" type="button" data-dialog-close>Cancel</button>
                <button class="button primary" type="submit" data-daily-save>Save Task</button>
            </footer>
        </form>
    </dialog>
<?php endif; ?>
<?php if ($tasksTeam && !$tasksCalendar): ?>
    <dialog class="overlay-dialog small-dialog" data-daily-discrepancy aria-labelledby="daily-task-discrepancy-heading">
        <form>
            <header class="dialog-head">
                <div>
                    <h3 id="daily-task-discrepancy-heading">Flag Discrepancy</h3>
                    <p data-daily-discrepancy-task></p>
                </div>
                <button class="dialog-close" type="button" data-dialog-close aria-label="Close discrepancy form">×</button>
            </header>
            <div class="dialog-body daily-task-fields">
                <p class="daily-task-discrepancy-context" data-daily-discrepancy-outcome></p>
                <label class="stacked-field"><span>Note <em>Optional</em></span>
                    <textarea name="note" rows="3" maxlength="500" placeholder="What needs attention?" autofocus></textarea>
                </label>
                <p class="muted-text daily-task-discrepancy-context">The person who marked the task will receive an in-app notification.</p>
                <p class="daily-task-error" role="alert" data-daily-form-error hidden></p>
            </div>
            <footer class="dialog-foot">
                <button class="button ghost" type="button" data-dialog-close>Cancel</button>
                <button class="button primary" type="submit" data-daily-save>Flag</button>
            </footer>
        </form>
    </dialog>
<?php endif; ?>
<?php if ($tasksRecurring): ?>
    <dialog class="overlay-dialog small-dialog" data-daily-block-assignment aria-labelledby="daily-task-block-assignment-heading">
        <form>
            <header class="dialog-head">
                <div>
                    <h3 id="daily-task-block-assignment-heading">Reassign Block Task</h3>
                    <p data-daily-block-task></p>
                </div>
                <button class="dialog-close" type="button" data-dialog-close aria-label="Close reassignment form">×</button>
            </header>
            <div class="dialog-body daily-task-fields">
                <p class="muted-text" data-daily-block-assignment-context></p>
                <label>Rota Date <input name="shift_date" type="date" min="<?= e($tasksToday) ?>" max="9999-12-31" required></label>
                <label><span data-daily-block-target-label>Employee’s Rota Shift</span> <select name="shift" required disabled></select></label>
                <p class="daily-task-error" role="alert" data-daily-form-error hidden></p>
            </div>
            <footer class="dialog-foot">
                <button class="button ghost" type="button" data-dialog-close>Cancel</button>
                <button class="button primary" type="submit" data-daily-save disabled>Reassign</button>
            </footer>
        </form>
    </dialog>
<?php endif; ?>
<script type="application/json" id="daily-task-initial"><?= json_encode($dailyTasksData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
