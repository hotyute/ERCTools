(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-daily-tasks]');
  if (!hub || !root) return;

  const apiPath = '/api/daily-tasks';
  const list = root.querySelector('[data-daily-list]');
  const notice = root.querySelector('[data-daily-error]');
  const create = root.querySelector('[data-daily-new]');
  const refresh = root.querySelector('[data-daily-refresh]');
  const editor = document.querySelector('[data-daily-editor]');
  const discrepancyDialog = document.querySelector('[data-daily-discrepancy]');
  const discrepancyForm = discrepancyDialog?.querySelector('form');
  const blockDialog = document.querySelector('[data-daily-block-assignment]');
  const blockForm = blockDialog?.querySelector('form');
  const blockSave = blockForm?.querySelector('[data-daily-save]');
  const blockError = blockForm?.querySelector('[data-daily-form-error]');
  const dialogs = [editor, discrepancyDialog, blockDialog].filter(Boolean);
  const form = editor?.querySelector('form');
  const formError = form?.querySelector('[data-daily-form-error]');
  const linkUrl = form?.elements.link_url;
  const newTab = form?.elements.link_new_tab;
  let board = JSON.parse(document.getElementById('daily-task-initial').textContent);
  let editing = null;
  let discrepancyTask = null;
  let busy = false;
  let readSequence = 0;
  let livePending = false;
  let liveReading = false;
  let liveRetry = null;
  let preferredShiftKey = '';
  let assignmentDraft = null;
  let blockTask = null;
  let blockShifts = [];
  let blockRead = 0;

  const recurring = board.view === 'recurring';
  const team = board.view === 'team';
  const calendar = board.layout === 'calendar';
  const assignmentFields = form?.querySelector('[data-daily-assignment]');
  const singleShift = form?.querySelector('[data-daily-single-shift]');
  const recipientFields = form?.querySelector('[data-daily-recipients]');
  const assignmentHelp = form?.querySelector('[data-daily-assignment-help]');
  const shiftSelect = form?.querySelector('[data-daily-shift-type]');
  const shiftPicker = form?.querySelector('[data-daily-shift-types]');
  const shiftTypeList = shiftPicker?.querySelector('[data-daily-shift-type-list]');
  const peoplePicker = form?.querySelector('[data-daily-people]');
  const weekdayPicker = form?.querySelector('[data-daily-weekdays]');
  const weekdayChoices = weekdayPicker ? [...weekdayPicker.querySelectorAll('input')] : [];
  const weekdayNames = weekdayChoices.map(input => input.nextElementSibling.textContent);
  const repeatUnits = { daily: 'day', weekly: 'week', monthly: 'month' };
  const repeatHelp = {
    daily: 'The interval counts calendar days.',
    weekly: 'Weeks run from Monday to Sunday.',
    monthly: 'Months without the chosen date are skipped.',
    shift_block: 'Day and Night shifts count together for Shift Work. The selected shift types determine which final shifts get this task.',
  };
  const dayFormat = new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: board.timezone });
  const timeFormat = new Intl.DateTimeFormat('en-GB', { dateStyle: 'medium', timeStyle: 'short', timeZone: board.timezone });
  const dayLabel = day => dayFormat.format(new Date(day + 'T12:00:00Z'));
  const timeLabel = time => timeFormat.format(new Date(time.replace(' ', 'T') + 'Z'));
  const shiftKey = shift => [shift.staff_id, shift.assignee_user_id, shift.shift_type_id].join('-');
  const shiftTarget = ({ staff_id, assignee_user_id, shift_type_id }) => ({ staff_id, assignee_user_id, shift_type_id });
  const shiftChoice = (id, scope) => scope ? `${id}:${scope}` : String(id);
  const allWorkingShiftsLabel = 'All Working Shifts';
  const workShiftLabels = { office: 'Office', shift: 'Shift Work' };
  const checkedIds = container => [...container.querySelectorAll('input:checked')].map(input => Number(input.value));
  const states = { pending: 'Outstanding', completed: 'Completed', skipped: 'Skipped', rota_changed: 'Rota Changed', cancelled: 'Cancelled' };
  const instructionsField = form?.querySelector('[data-rich-text-field]');
  const instructionsFormat = instructionsField ? hub.textFormatting.bindRich({
    field: instructionsField, source: form.elements.instructions,
  }) : null;

  function node(tag, className, value) {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (value !== undefined) element.textContent = value;
    return element;
  }

  function action(label, name, key = '') {
    const button = node('button', 'button ghost small', label);
    button.type = 'button';
    button.dataset.dailyAction = name;
    button.dataset.key = key;
    return button;
  }

  function addTaskLink(controls, record, key) {
    const address = record.link_url;
    if (!address || /[\\\x00-\x20\x7f]/.test(address)) return;
    const internal = address.startsWith('/') && !address.startsWith('//');
    if (!internal && !/^https?:\/\//i.test(address)) return;
    const link = node('a', 'button ghost small button-link daily-task-open-link', 'Open Link');
    link.href = internal ? hub.url(address) : address;
    link.rel = 'noopener noreferrer';
    link.dataset.dailyLink = key;
    const opensInNewTab = record.link_new_tab;
    link.setAttribute('aria-label', `Open Link for ${record.title}${opensInNewTab ? ' (opens in a new tab)' : ''}`);
    if (opensInNewTab) {
      link.target = '_blank';
      const icon = node('span', '', '↗');
      icon.setAttribute('aria-hidden', 'true');
      link.append(icon);
    }
    controls.append(link);
  }

  function updateLinkFields() {
    newTab.disabled = linkUrl.value.trim() === '';
    if (newTab.disabled) newTab.checked = false;
  }

  function showMessage(target, message) {
    target.textContent = message;
    target.hidden = message === '';
  }

  function instructionText(tag, record) {
    return hub.textFormatting.renderRich(node(tag, 'daily-task-instructions'), record.instructions, record.instructions_format);
  }

  function canCreate() {
    return board.can_manage && !calendar
      && (recurring ? board.shift_types.length > 0 : board.date >= board.today && board.shifts.length > 0);
  }

  function setBusy(value) {
    busy = value;
    root.setAttribute('aria-busy', String(value));
    refresh.disabled = value;
    if (create) create.disabled = value || !canCreate();
    for (const dialog of dialogs) {
      dialog.querySelector('[data-daily-save]').disabled = value || (dialog === blockDialog && !blockForm.elements.shift.value);
    }
    if (!value) void reloadLive();
  }

  function checklistCounts(tasks) {
    const counts = { total: 0, completed: 0, skipped: 0, rota_changed: 0 };
    for (const { status } of tasks) {
      if (status === 'cancelled') continue;
      counts.total++;
      if (status !== 'pending') counts[status]++;
    }
    return counts;
  }

  function summary() {
    const counts = checklistCounts(board.tasks);
    const required = counts.total - counts.skipped;
    const labels = [];
    if (required) labels.push(`${counts.completed} of ${required} completed`);
    if (counts.skipped) labels.push(`${counts.skipped} skipped`);
    root.querySelector('[data-daily-summary]').hidden = counts.total === 0;
    root.querySelector('[data-daily-progress-text]').textContent = labels.join(' · ');
    root.querySelector('[data-daily-needs-review]').textContent = counts.rota_changed ? `${counts.rota_changed} with a Rota change` : '';
    const progress = root.querySelector('[data-daily-progress]');
    progress.hidden = required === 0;
    progress.max = required || 1;
    progress.value = counts.completed;
  }

  function outcomeLabel(task) {
    const time = task.completed_at ?? task.skipped_at;
    if (!time) return '';
    const who = task.completed_by_name ?? task.skipped_by_name ?? task.assignee_name;
    const outcome = task.status === 'skipped' ? 'Skipped' : 'Checked off';
    return who ? `${outcome} by ${who} · ${timeLabel(time)}` : `${outcome} ${timeLabel(time)}`;
  }

  function taskRow(task) {
    const skipped = task.status === 'skipped';
    const shared = !team && task.assignee_user_id === null;
    const row = node('li', `daily-task-row daily-task-${task.status}`);
    if (task.id !== null) {
      row.id = `daily-task-${task.id}`;
      row.tabIndex = -1;
    }
    const content = node(team || skipped ? 'div' : 'label', 'daily-task-content');
    if (!team) {
      if (skipped) {
        const marker = node('span', 'daily-task-skip-mark');
        marker.setAttribute('aria-hidden', 'true');
        content.append(marker);
      } else {
        const checkbox = node('input', 'daily-task-check');
        checkbox.type = 'checkbox';
        checkbox.checked = task.status === 'completed';
        checkbox.disabled = !task.can_check;
        checkbox.dataset.dailyCheck = task.key;
        checkbox.setAttribute('aria-label', task.title);
        if (shared) checkbox.setAttribute('aria-description', 'Shared shift task');
        content.append(checkbox);
      }
    }

    const details = node('span', 'daily-task-details');
    const title = node('span', 'daily-task-title');
    title.append(node('span', '', task.title));
    if (shared) title.append(node('span', 'daily-task-shared', 'Shared'));
    if (task.rule_id !== null) title.append(node('span', 'daily-task-repeat', task.block_key ? 'Last Shift of Block' : 'Recurring'));
    details.append(title);
    if (task.instructions) details.append(instructionText('span', task));
    if (task.block_key && task.shift_date !== task.block_ends_on) {
      details.append(node('small', 'daily-task-completion-time', `Planned block ends ${dayLabel(task.block_ends_on)}`));
    }
    const outcome = outcomeLabel(task);
    if (outcome) details.append(node('small', 'daily-task-completion-time', outcome));
    const flag = task.discrepancy;
    if (flag) {
      const discrepancy = node('span', 'daily-task-discrepancy');
      const previous = flag.current ? '' : `${states[flag.outcome]} ${timeLabel(flag.outcome_at)} · `;
      discrepancy.append(node('strong', '', flag.current ? 'Discrepancy Flagged' : 'Previous Discrepancy'),
        node('span', '', `${previous}Flagged by ${flag.flagged_by_name} · ${timeLabel(flag.flagged_at)}`));
      if (flag.note) discrepancy.append(node('span', 'daily-task-discrepancy-note', flag.note));
      details.append(discrepancy);
    }
    content.append(details);
    row.append(content);

    const controls = node('div', 'daily-task-row-actions');
    const label = task.status === 'pending' && board.date > board.today ? 'Scheduled' : states[task.status];
    addTaskLink(controls, task, task.key);
    const status = node('span', `daily-task-status status-${task.status}`, label);
    if (task.can_skip) {
      const skip = action(skipped ? 'Undo Skip' : '', 'skip-task', task.key);
      if (!skipped) {
        skip.classList.add('daily-task-skip-button');
        skip.setAttribute('aria-label', 'Skip task');
        skip.title = 'Skip task';
        const icon = node('span', 'daily-task-skip-icon');
        icon.setAttribute('aria-hidden', 'true');
        skip.append(icon);
      }
      const skipStatus = node('div', 'daily-task-skip-status');
      skipStatus.append(skip, status);
      controls.append(skipStatus);
    } else {
      controls.append(status);
    }
    if (task.can_flag_discrepancy && discrepancyDialog) {
      const flag = action('', 'flag-discrepancy', task.key);
      flag.setAttribute('aria-label', 'Flag');
      flag.title = 'Flag';
      flag.append(hub.icon('flag'));
      controls.append(flag);
    }
    if (task.can_edit && board.shifts.length) controls.append(action('Edit', 'edit-task', task.key));
    if (task.can_cancel) controls.append(action('Cancel Task', 'cancel-task', task.key));
    row.append(controls);
    return row;
  }

  function shiftBadge(shift) {
    const code = node('span', 'daily-task-shift-code', shift.shift_code);
    const { shift_color: background, shift_text_color: foreground } = shift;
    if ([background, foreground].every(colour => /^#[0-9a-f]{6}$/i.test(colour ?? ''))) {
      code.style.backgroundColor = background;
      code.style.color = foreground;
    }
    return code;
  }

  function taskChecklist(tasks) {
    const checklist = node('ul', 'daily-task-checklist');
    for (const task of tasks) checklist.append(taskRow(task));
    return checklist;
  }

  function renderMyChecklist() {
    if (!board.shifts.length && !board.tasks.length) {
      list.append(node('p', 'daily-task-empty', 'You have no tasks for this Rota date.'));
      return;
    }
    const shift = board.shifts.length === 1 ? board.shifts[0] : null;
    const card = node('section', 'daily-task-shift');
    const heading = node('header', 'daily-task-shift-head');
    const identity = node('div', 'daily-task-shift-identity');
    if (shift) identity.append(shiftBadge(shift));
    identity.append(node('h4', '', shift ? rotaShiftLabel(shift) : 'Your checklist'));
    heading.append(identity);
    card.append(heading, board.tasks.length ? taskChecklist(board.tasks)
      : node('p', 'daily-task-empty', 'You have no tasks for this Rota date.'));
    list.append(card);
  }

  function renderTeamChecklist() {
    const staffGroups = new Map(board.shifts.map(shift => [shiftKey(shift), { shift, active: true, tasks: [] }]));
    const sharedGroups = new Map();
    for (const task of board.tasks) {
      const shared = task.assignee_user_id === null;
      const groups = shared ? sharedGroups : staffGroups;
      const key = shared ? shiftChoice(task.shift_type_id, task.work_shift_type) : shiftKey(task);
      if (!groups.has(key)) groups.set(key, { shift: task, active: false, tasks: [] });
      groups.get(key).tasks.push(task);
    }
    if (!staffGroups.size && !sharedGroups.size) {
      list.append(node('p', 'daily-task-empty', 'No linked employees are on a working shift for this date.'));
      return;
    }
    for (const [key, group] of [...sharedGroups, ...staffGroups]) {
      const { shift, active, tasks } = group;
      const shared = shift.assignee_user_id === null;
      const card = node('section', 'daily-task-shift');
      const heading = node('header', 'daily-task-shift-head');
      const identity = node('div', 'daily-task-shift-identity');
      const name = node('div');
      const shiftName = rotaShiftLabel(shift);
      name.append(node('h4', '', shared ? shiftName : shift.assignee_name));
      name.append(node('p', '', shared ? 'Shared Tasks' : active ? shiftName : 'Recorded Shift'));
      identity.append(shiftBadge(shift), name);
      heading.append(identity);
      const actions = node('div', 'daily-task-row-actions');
      const counts = checklistCounts(tasks);
      const required = counts.total - counts.skipped;
      if (required) actions.append(node('span', 'daily-task-count', `${counts.completed}/${required} Complete`));
      if (counts.skipped) actions.append(node('span', 'daily-task-count daily-task-skipped-count', `${counts.skipped} Skipped`));
      if (active && board.date >= board.today) actions.append(action('Assign Task', 'new-task', key));
      heading.append(actions);
      card.append(heading);
      card.append(tasks.length ? taskChecklist(tasks) : node('p', 'daily-task-empty', 'No individual tasks assigned.'));
      list.append(card);
    }
  }

  const personLabel = person => person.display_name + (person.available === false ? ' (Unavailable)' : '');

  function renderRules() {
    if (board.block_review?.length) {
      const review = node('section', 'daily-task-block-review');
      review.setAttribute('aria-labelledby', 'daily-task-review-heading');
      const heading = node('h4', '', 'Needs Reassignment');
      heading.id = 'daily-task-review-heading';
      review.append(heading);
      for (const task of board.block_review) {
        const row = node('article', 'daily-task-block-review-row');
        const details = node('div', '');
        const assignment = task.assignee_name ?? `Shared ${task.shift_name}`;
        details.append(node('strong', '', task.title),
          node('span', '', `${assignment} · Block ends ${dayLabel(task.block_ends_on)}`),
          node('small', '', task.review_reason));
        row.append(details, action('Reassign', 'reassign-block', task.block_key));
        review.append(row);
      }
      list.append(review);
    }
    if (!board.rules.length) {
      list.append(node('p', 'daily-task-empty', 'There are no active or scheduled recurring assignments.'));
      return;
    }
    const people = new Map((board.people ?? []).map(person => [Number(person.id), personLabel(person)]));
    const shiftTypes = new Map(board.shift_types.map(type => [Number(type.id), type]));
    for (const rule of board.rules) {
      const card = node('article', 'daily-task-rule');
      const copy = node('div', 'daily-task-rule-copy');
      copy.append(node('h4', '', rule.title));
      const types = rule.schedule.shift_type_ids;
      const shift = types === null ? allWorkingShiftsLabel : types.flatMap(id => {
        const type = shiftTypes.get(id);
        if (!type) return `Shift #${id}`;
        return shiftScopes(type, rule.schedule.day_shift_types?.[id]).map(scope => shiftTypeLabel(type, scope));
      }).join(', ');
      const dates = rule.ends_on ? `${dayLabel(rule.starts_on)} to ${dayLabel(rule.ends_on)}` : `From ${dayLabel(rule.starts_on)}`;
      const { frequency, interval, weekdays, month_day: monthDay } = rule.schedule;
      const shiftBlock = frequency === 'shift_block';
      const cadence = shiftBlock ? 'Last shift of block' : interval === 1
        ? frequency[0].toUpperCase() + frequency.slice(1)
        : `Every ${interval} ${repeatUnits[frequency]}s`;
      let days = shiftBlock ? '' : 'All Days';
      if (frequency === 'monthly') days = `Day ${monthDay}`;
      else if (!shiftBlock && weekdays.length < weekdayNames.length) days = weekdays.map(day => weekdayNames[day - 1]).join(', ');
      copy.append(node('p', 'daily-task-rule-schedule', [cadence, days, shift, dates].filter(Boolean).join(' · ')));
      const assignees = rule.schedule.assignee_user_ids;
      const audience = assignees
        ? assignees.map(id => people.get(id) ?? `Account #${id}`).join(', ')
        : (rule.schedule.shared ? 'Anyone on Shift' : 'All Matching Staff (Individual Tasks)');
      copy.append(node('p', 'daily-task-rule-audience', audience));
      if (rule.instructions) copy.append(instructionText('p', rule));
      const actions = node('div', 'daily-task-row-actions');
      const future = rule.starts_on > board.today;
      const endsToday = rule.ends_on === board.today;
      let status = 'Active';
      if (future) status = rule.pending_update ? 'Update Scheduled' : 'Scheduled';
      else if (endsToday) status = 'Ends Today';
      addTaskLink(actions, rule, `rule-${rule.id}`);
      actions.append(node('span', 'daily-task-status status-pending', status));
      if (!endsToday) {
        actions.append(action('Edit', 'edit-rule', String(rule.id)));
        actions.append(action(future && !rule.pending_update ? 'Cancel Schedule' : 'End After Today', 'stop-rule', String(rule.id)));
      }
      card.append(copy, actions);
      list.append(card);
    }
  }

  function renderCalendar() {
    const month = board.date.slice(0, 7);
    const first = new Date(month + '-01T12:00:00Z');
    const last = new Date(first);
    last.setUTCMonth(first.getUTCMonth() + 1, 0);
    const offset = (first.getUTCDay() + 6) % 7;
    const days = last.getUTCDate();
    const cellCount = Math.ceil((offset + days) / 7) * 7;
    const dateFormat = new Intl.DateTimeFormat('en-GB', { dateStyle: 'full', timeZone: board.timezone });
    const table = node('table', 'daily-task-calendar');
    table.setAttribute('aria-labelledby', 'daily-task-board-heading');
    const header = table.createTHead().insertRow();
    for (const day of ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday']) {
      const heading = node('th', '', day.slice(0, 3));
      heading.scope = 'col';
      heading.setAttribute('aria-label', day);
      header.append(heading);
    }

    const body = table.createTBody();
    for (let index = 0; index < cellCount; index++) {
      if (index % 7 === 0) body.insertRow();
      const cell = body.rows[body.rows.length - 1].insertCell();
      const day = index - offset + 1;
      if (day < 1 || day > days) {
        cell.className = 'daily-task-calendar-blank';
        continue;
      }
      const date = month + '-' + String(day).padStart(2, '0');
      const progress = board.days[date];
      const skipped = progress?.skipped ?? 0;
      const required = (progress?.total ?? 0) - skipped;
      const link = node('a', 'daily-task-calendar-day');
      link.href = hub.url('/resources/daily-tasks?' + new URLSearchParams({ view: board.view, date }));
      link.dataset.dailyCalendarDate = date;
      let label = dateFormat.format(new Date(date + 'T12:00:00Z'));
      if (!progress) label += ', no tasks assigned';
      if (required) label += `, ${progress.completed} of ${required} completed`;
      if (skipped) label += `, ${skipped} skipped`;
      if (progress?.rota_changed) label += `, ${progress.rota_changed} with a Rota change`;
      link.setAttribute('aria-label', label);
      if (date === board.date) link.classList.add('is-selected');
      if (date === board.today) {
        link.classList.add('is-today');
        link.setAttribute('aria-current', 'date');
      }

      const top = node('div', 'daily-task-calendar-top');
      top.append(node('span', 'daily-task-calendar-number', day));
      if (progress) {
        const badges = node('div', 'daily-task-calendar-counts');
        if (required) {
          const badge = node('span', 'daily-task-calendar-count', `${progress.completed}/${required}`);
          if (progress.completed === required) badge.classList.add('is-complete');
          if (progress.rota_changed) {
            badge.classList.add('has-rota-change');
            badge.title = 'Rota change';
          }
          badges.append(badge);
        }
        if (skipped) badges.append(node('span', 'daily-task-calendar-count is-skipped', `${skipped} Skipped`));
        top.append(badges);
      }
      link.append(top);
      if (progress?.titles.length) {
        const titles = node('ul', 'daily-task-calendar-titles');
        for (const title of progress.titles) {
          const count = progress.title_assignee_counts?.[title] ?? 1;
          const suffix = count > 1 ? ` (${count})` : '';
          const titleSkipped = progress.skipped_titles?.includes(title);
          const preview = node('li', titleSkipped ? 'is-skipped' : '');
          preview.title = title + suffix + (titleSkipped ? ' · Skipped' : '');
          preview.append(node('span', '', title));
          if (suffix) preview.append(node('span', '', suffix));
          titles.append(preview);
        }
        link.append(titles);
      }
      cell.append(link);
    }
    list.append(table);
  }

  function render(focusKey = '') {
    const active = list.contains(document.activeElement) ? document.activeElement.dataset : {};
    let focusSelector = '';
    if (focusKey || active.dailyCheck) {
      focusSelector = `[data-daily-check="${CSS.escape(focusKey || active.dailyCheck)}"]`;
    } else if (active.dailyAction) {
      focusSelector = `[data-daily-action="${CSS.escape(active.dailyAction)}"][data-key="${CSS.escape(active.key)}"]`;
    } else if (active.dailyLink) {
      focusSelector = `[data-daily-link="${CSS.escape(active.dailyLink)}"]`;
    } else if (active.dailyCalendarDate) {
      focusSelector = `[data-daily-calendar-date="${CSS.escape(active.dailyCalendarDate)}"]`;
    }
    list.replaceChildren();
    if (recurring) renderRules();
    else if (calendar) renderCalendar();
    else {
      summary();
      if (team) renderTeamChecklist();
      else renderMyChecklist();
    }
    if (create) create.disabled = busy || !canCreate();
    if (focusSelector) list.querySelector(focusSelector)?.focus({ preventScroll: true });
  }

  function canReloadLive() {
    return !busy && !document.hidden && !document.querySelector('dialog[open]');
  }

  async function reload(focusKey, live = false) {
    const sequence = ++readSequence;
    const query = new URLSearchParams({ date: board.date, view: board.view, layout: board.layout });
    const signal = live ? AbortSignal.timeout?.(10000) : undefined;
    const { data } = await hub.api(apiPath + '?' + query, { signal });
    if (sequence !== readSequence || (live && !canReloadLive())) return false;
    if (!live || JSON.stringify(data) !== JSON.stringify(board)) {
      board = data;
      render(focusKey);
    }
    return true;
  }

  async function reloadLive() {
    if (!livePending || liveReading || liveRetry !== null || !canReloadLive()) return;
    livePending = false;
    liveReading = true;
    try {
      if (!await reload('', true)) livePending = true;
    } catch (error) {
      if (error.status !== 403) {
        livePending = true;
        liveRetry = window.setTimeout(() => {
          liveRetry = null;
          void reloadLive();
        }, 3000);
      }
    } finally {
      liveReading = false;
    }
    if (livePending) void reloadLive();
  }

  async function mutate(path, body, { focusKey, dialog, success } = {}) {
    if (busy) return false;
    const dialogError = dialog?.querySelector('[data-daily-form-error]');
    showMessage(notice, '');
    if (dialogError) showMessage(dialogError, '');
    setBusy(true);
    try {
      await hub.api(apiPath + path, { method: 'POST', body });
    } catch (error) {
      if (error.status === 409) {
        try {
          await reload(focusKey);
          if (path === '/tasks/assign') {
            setTeamShiftOptions(selectedShiftChoices(), shiftSelect.value);
            populateTeamPeople();
          }
        } catch { /* Keep the current view and show the conflict. */ }
      }
      showMessage(dialogError ?? notice, error.message);
      dialogError?.scrollIntoView({ block: 'nearest' });
      setBusy(false);
      return false;
    }
    if (dialog) hub.closeDialog(dialog);
    if (success) hub.toast(success, '', 'success');
    try {
      await reload(focusKey);
    } catch {
      showMessage(notice, 'Saved. Use Refresh to load the latest checklist.');
    } finally {
      setBusy(false);
    }
    return true;
  }

  function updateScheduleFields() {
    const { frequency, repeat_interval: interval, month_day: monthDay, starts_on: startsOn } = form.elements;
    const monthly = frequency.value === 'monthly';
    const shiftBlock = frequency.value === 'shift_block';
    weekdayPicker.hidden = monthly || shiftBlock;
    weekdayPicker.disabled = weekdayPicker.hidden;
    interval.closest('label').hidden = shiftBlock;
    interval.disabled = shiftBlock;
    monthDay.closest('label').hidden = !monthly;
    monthDay.disabled = !monthly;
    if (monthly && !monthDay.value && startsOn.value) monthDay.value = Number(startsOn.value.slice(-2));
    const unit = repeatUnits[frequency.value] ?? '';
    form.querySelector('[data-daily-repeat-unit]').textContent = Number(interval.value) === 1 ? unit : unit + 's';
    form.querySelector('[data-daily-schedule-help]').textContent = repeatHelp[frequency.value];
  }

  function updatePeoplePicker() {
    const scope = form.elements.assignee_scope.value;
    const selected = scope === 'selected';
    peoplePicker.hidden = !selected;
    peoplePicker.disabled = !selected;
    if (scope === 'all') {
      assignmentHelp.textContent = 'Each matching person gets their own task.';
    } else if (selected && checkedIds(peoplePicker).length) {
      assignmentHelp.textContent = 'Each selected person gets their own task.';
    } else {
      assignmentHelp.textContent = 'Each selected shift gets one shared task.';
    }
  }

  function populateChoices(list, name, options, selectedIds) {
    const checked = new Set(selectedIds.map(String));
    list.replaceChildren(...options.map(option => {
      const label = node('label', '');
      const checkbox = node('input', '');
      checkbox.type = 'checkbox';
      checkbox.name = name;
      checkbox.value = option.id;
      checkbox.checked = checked.has(String(option.id));
      checkbox.disabled = option.available === false;
      label.append(checkbox, node('span', '', option.label));
      return label;
    }));
  }

  function populatePeople(options, selectedIds) {
    populateChoices(peoplePicker.querySelector('[data-daily-people-list]'), 'assignee_user_ids', options, selectedIds);
    peoplePicker.querySelector('[data-daily-people-empty]').hidden = options.length > 0;
    updatePeoplePicker();
  }

  function populateRecurringPeople(record) {
    const assignees = record?.schedule.assignee_user_ids ?? null;
    const scope = form.elements.assignee_scope;
    const all = scope.querySelector('option[value="all"]');
    const legacyAll = record !== null && !record.schedule.shared && assignees === null;
    all.hidden = all.disabled = !legacyAll;
    scope.value = legacyAll ? 'all' : (assignees === null ? 'shared' : 'selected');
    const options = (board.people ?? [])
      .filter(person => person.available !== false || assignees?.includes(Number(person.id)))
      .map(person => ({ id: person.id, label: personLabel(person) }));
    populatePeople(options, assignees ?? []);
  }

  function selectedShiftChoices() {
    const choice = shiftSelect.value;
    if (choice === 'all') return null;
    if (choice === 'selected') return [...shiftTypeList.querySelectorAll('input:checked')].map(input => input.value);
    return choice ? [choice] : [];
  }

  function splitShiftChoice(choice) {
    const [id, scope = null] = choice.split(':');
    return { shift_type_id: Number(id), work_shift_type: scope };
  }

  function shiftSelection(choices) {
    if (choices === null) return { shift_type_ids: null, day_shift_types: {} };
    const byType = new Map();
    for (const choice of choices) {
      const { shift_type_id: id, work_shift_type: scope } = splitShiftChoice(choice);
      byType.set(id, byType.has(id) && byType.get(id) !== scope ? null : scope);
    }
    return {
      shift_type_ids: [...byType.keys()],
      day_shift_types: Object.fromEntries([...byType].filter(([, scope]) => scope !== null)),
    };
  }

  function shiftTypeLabel(type, scope) {
    if (type.code === 'N' && type.rota_effect === 'night') return 'Shift Work - Night';
    if (type.rota_effect !== 'day' || !scope) return type.name;
    return type.code === 'D' ? `${workShiftLabels[scope]} - Day` : `${type.name} · ${workShiftLabels[scope]}`;
  }

  function rotaShiftLabel(shift) {
    const scope = shift.work_shift_type;
    const code = shift.shift_type_code || shift.shift_code;
    const effect = shift.rota_effect ?? (scope ? 'day' : code === 'N' ? 'night' : null);
    const type = { code, name: shift.shift_name, rota_effect: effect };
    return shiftTypeLabel(type, scope);
  }

  function shiftScopes(type, scope) {
    if (type.rota_effect !== 'day') return [null];
    return scope ? [scope] : Object.keys(workShiftLabels);
  }

  function shiftTypeOptions(type, showCode = false) {
    const code = showCode || ['D', 'N'].includes(type.code) ? ` (${type.code})` : '';
    const unavailable = type.assignable === false ? ' · Unavailable' : '';
    return shiftScopes(type).map(scope => ({
      id: shiftChoice(type.id, scope),
      label: shiftTypeLabel(type, scope) + code + unavailable,
      available: !scope || !type.staffedScopes || type.staffedScopes.has(scope),
    }));
  }

  function updateShiftPicker() {
    const choosing = shiftSelect.value === 'selected';
    shiftPicker.hidden = !choosing;
    shiftPicker.disabled = !choosing;
  }

  function populateShiftOptions(options, selected, mode, allowAll = true) {
    shiftSelect.replaceChildren(
      new Option('Choose a working shift type', ''),
      ...(allowAll ? [new Option(allWorkingShiftsLabel, 'all')] : []),
      ...options.filter(option => option.available).map(({ id, label }) => new Option(label, id)),
      new Option('Select Shifts', 'selected')
    );
    if (mode === undefined) {
      if (selected === null) mode = 'all';
      else if (selected.length === 1) mode = String(selected[0]);
      else mode = selected.length > 1 ? 'selected' : '';
    }
    shiftSelect.value = mode;
    if (shiftSelect.selectedIndex < 0) shiftSelect.value = '';
    populateChoices(shiftTypeList, 'shift_type_ids', options, selected ?? []);
    updateShiftPicker();
  }

  function matchingTeamShifts({ shift_type_ids: types, day_shift_types: scopes }) {
    const byPerson = new Map();
    for (const shift of board.shifts) {
      const id = shift.shift_type_id;
      if ((types !== null && !types.includes(id)) || (scopes[id] && scopes[id] !== shift.work_shift_type)) continue;
      if (!byPerson.has(shift.assignee_user_id) || shiftKey(shift) === preferredShiftKey) {
        byPerson.set(shift.assignee_user_id, shift);
      }
    }
    return [...byPerson.values()].sort((first, second) => first.assignee_name.localeCompare(second.assignee_name));
  }

  function teamShiftTypes() {
    const types = new Map();
    for (const shift of board.shifts) {
      const { shift_type_id: id, shift_name: name, shift_type_code: code, rota_effect, work_shift_type: scope } = shift;
      if (!types.has(id)) types.set(id, { id, name, code, rota_effect, staffedScopes: new Set() });
      if (scope) types.get(id).staffedScopes.add(scope);
    }
    return types;
  }

  function setTeamShiftOptions(selected, mode, types = teamShiftTypes()) {
    // Keep a saved shared scope during edits, even if one of its shifts is unstaffed today.
    const saved = editing ? selected ?? [] : [];
    const options = [...types.values()].flatMap(type => shiftTypeOptions(type))
      .filter(option => option.available || saved.includes(option.id));
    populateShiftOptions(options, selected, mode, editing === null);
  }

  function populateTeamPeople(selectedIds) {
    const checked = selectedIds ?? checkedIds(peoplePicker);
    const shifts = matchingTeamShifts(shiftSelection(selectedShiftChoices()));
    const people = shifts.map(shift => ({ id: shift.assignee_user_id, label: `${shift.assignee_name} · ${rotaShiftLabel(shift)}` }));
    populatePeople(people, checked);
  }

  function openEditor(record, selectedShift = '') {
    if (!form || busy || !canCreate()) return;
    editing = record;
    preferredShiftKey = selectedShift;
    assignmentDraft = null;
    form.reset();
    showMessage(formError, '');
    form.querySelector('h2').textContent = record
      ? (recurring ? 'Edit Recurring Task' : 'Edit Task') : (recurring ? 'New Recurring Task' : 'Assign Task');
    form.elements.title.value = record?.title || '';
    form.elements.instructions.value = record?.instructions || '';
    instructionsFormat.set(record?.instructions || '', record?.instructions_format);
    linkUrl.value = record?.link_url || '';
    newTab.checked = !!record?.link_new_tab;
    updateLinkFields();
    const context = form.querySelector('[data-daily-editor-context]');
    if (singleShift) {
      const editingIndividual = record !== null && record.assignee_user_id !== null;
      assignmentFields.hidden = assignmentFields.disabled = editingIndividual;
      recipientFields.hidden = recipientFields.disabled = record !== null;
      singleShift.hidden = form.elements.shift.disabled = !editingIndividual;
    }
    if (recurring) {
      const today = new Date(board.today + 'T12:00:00Z');
      today.setUTCDate(today.getUTCDate() + 1);
      const activeRule = record && record.starts_on <= board.today;
      const firstDay = activeRule || record?.previous_rule_id ? today.toISOString().slice(0, 10) : board.today;
      const startLabel = form.querySelector('[data-daily-start-label]');
      if (startLabel) startLabel.textContent = activeRule ? 'Schedule Changes From' : 'Starts On';
      form.elements.starts_on.min = firstDay;
      form.elements.starts_on.value = activeRule ? firstDay : record?.starts_on || firstDay;
      form.elements.ends_on.min = form.elements.starts_on.value;
      form.elements.ends_on.value = record?.ends_on || '';
      const selectedTypes = record ? record.schedule.shift_type_ids : [];
      const options = board.shift_types.filter(type => type.assignable || selectedTypes?.includes(Number(type.id)));
      const scopes = record?.schedule.day_shift_types ?? {};
      const selected = selectedTypes === null ? null : options.flatMap(type =>
        selectedTypes.includes(Number(type.id)) ? shiftScopes(type, scopes[type.id]).map(scope => shiftChoice(type.id, scope)) : []);
      populateShiftOptions(options.flatMap(type => shiftTypeOptions(type, true)), selected);
      if (record?.schedule) {
        const schedule = record.schedule;
        form.elements.frequency.value = schedule.frequency;
        form.elements.repeat_interval.value = schedule.interval;
        form.elements.month_day.value = schedule.month_day ?? '';
        if (schedule.frequency === 'daily' || schedule.frequency === 'weekly') {
          for (const day of weekdayChoices) day.checked = schedule.weekdays.includes(Number(day.value));
        }
      }
      updateScheduleFields();
      if (peoplePicker) populateRecurringPeople(record);
      context.textContent = activeRule
        ? 'Task details update immediately. Schedule and assignment changes start on the date you choose.'
        : 'Choose when this task repeats on the Rota.';
    } else if (record?.assignee_user_id === null) {
      const types = teamShiftTypes();
      const type = types.get(Number(record.shift_type_id));
      const selected = type ? shiftScopes(type, record.work_shift_type).map(scope => shiftChoice(type.id, scope)) : [];
      setTeamShiftOptions(selected, undefined, types);
      context.textContent = dayLabel(board.date);
    } else if (record) {
      const options = board.shifts.map(shift => new Option(`${shift.assignee_name} · ${rotaShiftLabel(shift)} (${shift.shift_code})`, shiftKey(shift)));
      form.elements.shift.replaceChildren(new Option('Choose a Rota shift', ''), ...options);
      form.elements.shift.value = shiftKey(record);
      context.textContent = dayLabel(board.date);
    } else {
      const shift = board.shifts.find(candidate => shiftKey(candidate) === selectedShift);
      setTeamShiftOptions(shift ? [shiftChoice(shift.shift_type_id, shift.work_shift_type)] : []);
      form.elements.assignee_scope.value = shift ? 'selected' : 'shared';
      populateTeamPeople(shift ? [shift.assignee_user_id] : []);
      context.textContent = dayLabel(board.date);
    }
    hub.showDialog(editor);
  }

  if (recurring) {
    form.elements.starts_on.addEventListener('change', () => {
      form.elements.ends_on.min = form.elements.starts_on.value;
      updateScheduleFields();
    });
    form.elements.frequency.addEventListener('change', updateScheduleFields);
    form.elements.repeat_interval.addEventListener('input', updateScheduleFields);
  }
  if (peoplePicker) form.elements.assignee_scope.addEventListener('change', updatePeoplePicker);
  peoplePicker?.addEventListener('change', updatePeoplePicker);
  shiftSelect?.addEventListener('change', () => {
    updateShiftPicker();
    if (team && !editing) populateTeamPeople();
  });
  if (team) shiftTypeList?.addEventListener('change', () => { if (!editing) populateTeamPeople(); });
  linkUrl?.addEventListener('input', updateLinkFields);

  form?.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy) return;
    const format = instructionsFormat.read();
    const fields = new FormData(form);
    const input = {
      title: fields.get('title'), instructions: fields.get('instructions'),
      link_url: fields.get('link_url'), link_new_tab: fields.has('link_new_tab'),
    };
    input.instructions_format = format;
    let path = recurring ? '/rules' : '/tasks';
    const editingShared = !recurring && editing?.assignee_user_id === null;
    const choices = shiftPicker && !assignmentFields.hidden ? selectedShiftChoices() : null;
    if (choices?.length === 0) {
      showMessage(formError, editingShared ? 'Choose a Rota shift.' : 'Choose at least one Rota shift type or select All Working Shifts.');
      const firstShift = shiftPicker.hidden ? null : shiftTypeList.querySelector('input');
      (firstShift ?? shiftSelect).focus();
      return;
    }
    const frequency = fields.get('frequency');
    const weekdays = fields.getAll('weekdays').map(Number);
    if (recurring && (frequency === 'daily' || frequency === 'weekly') && !weekdays.length) {
      showMessage(formError, 'Choose at least one day of the week.');
      weekdayChoices[0].focus();
      return;
    }
    const scope = fields.get('assignee_scope');
    const people = scope === 'selected' ? fields.getAll('assignee_user_ids').map(Number) : [];
    const shared = scope !== 'all' && people.length === 0;
    const selection = shiftSelection(choices);
    if (recurring) {
      Object.assign(input, {
        ...selection, starts_on: fields.get('starts_on'), ends_on: fields.get('ends_on'),
        schedule: {
          frequency, interval: frequency === 'shift_block' ? 1 : Number(fields.get('repeat_interval')), weekdays,
          month_day: frequency === 'monthly' ? Number(fields.get('month_day')) : null,
          assignee_user_ids: people.length ? people : null, shared,
        },
      });
    } else if (!editing && assignmentFields) {
      const shifts = shared ? [] : matchingTeamShifts(selection).filter(shift => people.includes(shift.assignee_user_id));
      if (!shared && !shifts.length) {
        showMessage(formError, 'No people are on a matching shift for this date.');
        return;
      }
      Object.assign(input, {
        shift_date: board.date, ...selection,
        assign_to_all: false, shifts: shifts.map(shiftTarget),
      });
      const signature = JSON.stringify(input);
      if (assignmentDraft?.signature !== signature) assignmentDraft = { signature, key: crypto.randomUUID() };
      input.request_key = assignmentDraft.key;
      path = '/tasks/assign';
    } else if (editingShared) {
      if (selection.shift_type_ids?.length !== 1) {
        showMessage(formError, 'Choose a single shift or the two Day types with the same code.');
        shiftSelect.focus();
        return;
      }
      const [id] = selection.shift_type_ids;
      Object.assign(input, { shift_date: board.date, shift_type_id: id, work_shift_type: selection.day_shift_types[id] ?? null });
    } else {
      const shift = board.shifts.find(item => shiftKey(item) === fields.get('shift'));
      if (!shift) {
        showMessage(formError, 'Choose an employee’s working shift.');
        return;
      }
      Object.assign(input, shiftTarget(shift), {
        shift_date: board.date, work_shift_type: editing?.work_shift_type ? shift.work_shift_type : null,
      });
    }
    if (editing) input.version = editing.version;
    await mutate(path + (editing ? '/' + editing.id : ''), input, { dialog: editor, success: 'Task Saved' });
  });

  for (const dialog of dialogs) {
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    dialog.addEventListener('click', event => {
      if (busy && (event.target === dialog || event.target.closest('[data-dialog-close]'))) event.stopImmediatePropagation();
    }, true);
  }

  function openDiscrepancy(task) {
    discrepancyTask = task;
    discrepancyForm.reset();
    showMessage(discrepancyForm.querySelector('[data-daily-form-error]'), '');
    discrepancyForm.querySelector('[data-daily-discrepancy-task]').textContent = task.title;
    discrepancyForm.querySelector('[data-daily-discrepancy-outcome]').textContent = outcomeLabel(task);
    hub.showDialog(discrepancyDialog);
  }

  discrepancyForm?.addEventListener('submit', async event => {
    event.preventDefault();
    if (!discrepancyTask || !discrepancyDialog.open) return;
    const { id, version } = discrepancyTask;
    const saved = await mutate(`/tasks/${id}/discrepancy`, { version, note: discrepancyForm.elements.note.value },
      { dialog: discrepancyDialog, success: 'Discrepancy Flagged' });
    if (saved) document.getElementById(`daily-task-${id}`)?.focus({ preventScroll: true });
  });

  function openBlockAssignment(task) {
    blockTask = task;
    blockForm.reset();
    blockForm.elements.shift_date.value = task.block_ends_on >= board.today ? task.block_ends_on : board.today;
    blockForm.querySelector('[data-daily-block-task]').textContent = task.title;
    const shared = task.assignee_user_id === null;
    blockForm.querySelector('[data-daily-block-target-label]').textContent = shared ? 'Rota Shift Type' : 'Employee’s Rota Shift';
    blockForm.querySelector('[data-daily-block-assignment-context]').textContent = shared
      ? 'Anyone working the selected shift type can complete this task.'
      : 'Assign this task to a person on a working Rota shift.';
    hub.showDialog(blockDialog);
    void loadBlockShifts();
  }

  async function loadBlockShifts() {
    const sequence = ++blockRead;
    const date = blockForm.elements.shift_date;
    const select = blockForm.elements.shift;
    blockShifts = [];
    select.disabled = true;
    blockSave.disabled = true;
    showMessage(blockError, '');
    if (!date.value || !date.checkValidity()) {
      select.replaceChildren(new Option('Choose a Rota date', ''));
      return;
    }
    select.replaceChildren(new Option('Loading shifts…', ''));
    try {
      const { data } = await hub.api(apiPath + '?' + new URLSearchParams({ view: 'team', date: date.value }));
      if (sequence !== blockRead || !blockDialog.open) return;
      blockShifts = data.shifts.filter(shift => !Number(shift.pending_confirmation));
      const shared = blockTask.assignee_user_id === null;
      if (shared) {
        blockShifts = [...new Map(blockShifts.map(shift => [shiftChoice(shift.shift_type_id, shift.work_shift_type), shift])).values()];
      }
      const options = blockShifts.map(shift => {
        const label = rotaShiftLabel(shift);
        return new Option(shared ? label : `${shift.assignee_name} · ${label}`, shiftKey(shift));
      });
      select.replaceChildren(new Option(options.length ? 'Choose a Rota shift' : 'No confirmed working shifts', ''), ...options);
      select.disabled = options.length === 0;
    } catch (error) {
      if (sequence !== blockRead || !blockDialog.open) return;
      select.replaceChildren(new Option('Shifts unavailable', ''));
      showMessage(blockError, error.message);
    }
  }

  blockForm?.elements.shift_date.addEventListener('change', loadBlockShifts);
  blockForm?.elements.shift.addEventListener('change', () => { blockSave.disabled = !blockForm.elements.shift.value; });
  blockForm?.addEventListener('submit', async event => {
    event.preventDefault();
    if (busy || !blockTask || !blockDialog.open) return;
    const shift = blockShifts.find(item => shiftKey(item) === blockForm.elements.shift.value);
    if (!shift) return;
    const { block_key, block_ends_on, rule_id, version } = blockTask;
    await mutate('/shift-blocks/reassign', { block_key, block_ends_on, rule_id, version,
      shift_date: blockForm.elements.shift_date.value, ...shiftTarget(shift), work_shift_type: shift.work_shift_type,
    }, { dialog: blockDialog, success: 'Block Task Reassigned' });
  });

  create?.addEventListener('click', () => openEditor(null));
  refresh.addEventListener('click', async () => {
    if (busy) return;
    setBusy(true);
    showMessage(notice, '');
    try { await reload(); }
    catch (error) { showMessage(notice, error.message); }
    finally { setBusy(false); }
  });

  root.addEventListener('erc:live-update', () => {
    livePending = true;
    void reloadLive();
  });
  document.addEventListener('close', reloadLive, true);
  document.addEventListener('visibilitychange', reloadLive);

  function taskTarget(task) {
    if (task.id !== null) return { id: task.id };
    const shift = task.assignee_user_id === null ? { shift_type_id: task.shift_type_id } : { staff_id: task.staff_id };
    return { rule_id: task.rule_id, shift_date: board.date, ...shift,
      ...(task.block_key && { block_key: task.block_key, block_ends_on: task.block_ends_on }),
    };
  }

  list.addEventListener('change', async event => {
    const checkbox = event.target.closest('[data-daily-check]');
    if (!checkbox) return;
    const task = board.tasks.find(item => item.key === checkbox.dataset.dailyCheck);
    if (!task) return;
    const checked = task.status === 'completed';
    if (busy || !task.can_check) {
      checkbox.checked = checked;
      return;
    }
    checkbox.disabled = true;
    const saved = await mutate('/complete',
      { ...taskTarget(task), completed: checkbox.checked, version: task.version }, { focusKey: task.key });
    if (!saved && checkbox.isConnected) checkbox.checked = checked;
    if (checkbox.isConnected) checkbox.disabled = saved;
  });

  list.addEventListener('click', async event => {
    const button = event.target.closest('[data-daily-action]');
    if (!button || busy) return;
    const key = button.dataset.key;
    const operation = button.dataset.dailyAction;
    if (operation === 'new-task') {
      openEditor(null, key);
      return;
    }
    if (operation === 'reassign-block') {
      const task = board.block_review?.find(candidate => candidate.block_key === key);
      if (task && blockDialog) openBlockAssignment(task);
      return;
    }
    const record = recurring ? board.rules.find(rule => String(rule.id) === key) : board.tasks.find(task => task.key === key);
    if (!record) return;
    if (operation === 'flag-discrepancy' && record.can_flag_discrepancy && discrepancyDialog) {
      openDiscrepancy(record);
      return;
    }
    if (operation === 'skip-task' && record.can_skip) {
      await mutate('/skip', { ...taskTarget(record), skipped: record.status !== 'skipped', version: record.version });
      return;
    }
    if (operation === 'edit-task' || operation === 'edit-rule') {
      openEditor(record);
      return;
    }
    if (operation === 'cancel-task' && await hub.confirm({
      title: 'Cancel This Task?', message: record.title, confirmLabel: 'Cancel Task', danger: true,
    })) {
      await mutate('/tasks/' + record.id + '/cancel', { version: record.version }, { success: 'Task Cancelled' });
    }
    if (operation === 'stop-rule') {
      const future = record.starts_on > board.today && !record.pending_update;
      if (await hub.confirm({
        title: future ? 'Cancel This Schedule?' : 'End This Recurring Task After Today?',
        message: record.title, confirmLabel: future ? 'Cancel Schedule' : 'End After Today', danger: true,
      })) {
        await mutate('/rules/' + record.id + '/stop', { version: record.version }, { success: 'Schedule Updated' });
      }
    }
  });

  render();
  if (/^#daily-task-[1-9]\d*$/.test(window.location.hash)) {
    const task = document.getElementById(window.location.hash.slice(1));
    task?.scrollIntoView({ block: 'center' });
    task?.focus({ preventScroll: true });
  }
})();
