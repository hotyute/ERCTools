(() => {
  const hub = window.ERCHub;
  if (!hub) return;

  const weekdays = ['', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

  function moveSummary(direction, weekday, moveFor = null) {
    const forward = direction === 'forward';
    const subject = moveFor === 'bank_holidays' ? 'Bank Holiday' : (moveFor ? 'Weekend and Bank Holiday' : 'Weekend');
    const destination = weekday ? weekdays[weekday] : (moveFor ? 'weekday' : weekdays[forward ? 1 : 5]);
    return `${subject} starts move to the ${forward ? 'next' : 'previous'}${moveFor ? ' available' : ''} ${destination}.`;
  }

  function missingDatesSummary(direction) {
    return direction === 'forward'
      ? 'Missing dates move to the first day of the next month.'
      : 'Missing dates move to the last day of the month.';
  }

  function yearLimit(start, years) {
    const date = new Date(`${start}T12:00:00Z`);
    date.setUTCFullYear(date.getUTCFullYear() + years);
    return Number.isFinite(date.getTime()) ? date.toISOString().slice(0, 10) : '';
  }

  function create(root, startDate) {
    if (!root) return null;
    const field = (name) => root.querySelector(`[name="${name}"]`);
    const until = field('repeat_until');
    const weekends = field('avoid_weekends');
    const bankHolidays = field('avoid_bank_holidays');
    const missing = field('shift_missing_dates');
    const moveDirection = field('repeat_weekend_direction');
    const weekday = field('repeat_weekend_weekday');
    const body = root.querySelector('[data-repeat-schedule-body]');
    const disclosure = hub.createDisclosure(root);
    const transition = hub.createSizeTransition(body);
    const rule = () => field('repeat_rule').value;
    const canAdjustMissing = () => ['monthly', 'yearly'].includes(rule());

    function read() {
      const repeats = rule() !== 'none';
      const move = repeats && (weekends.checked || bankHolidays.checked);
      return {
        repeat_rule: rule(),
        repeat_until: repeats ? until.value || null : null,
        repeat_weekend_direction: move ? moveDirection.value : null,
        repeat_weekend_weekday: move && weekday.value ? Number(weekday.value) : null,
        repeat_move_for: move && bankHolidays.checked ? (weekends.checked ? 'weekends_and_bank_holidays' : 'bank_holidays') : null,
        repeat_missing_date_direction: canAdjustMissing() && missing.checked ? moveDirection.value : null,
      };
    }

    function refresh({ animate = false } = {}) {
      transition.change(() => {
        const schedule = read();
        const repeats = schedule.repeat_rule !== 'none';
        const move = Boolean(schedule.repeat_weekend_direction);
        const adjust = Boolean(schedule.repeat_missing_date_direction);
        root.querySelector('[data-repeat-until]').hidden = until.disabled = !repeats;
        until.required = repeats;
        root.querySelector('[data-repeat-exclusions]').hidden = weekends.disabled = bankHolidays.disabled = !repeats;
        root.querySelector('[data-repeat-missing-dates]').hidden = missing.disabled = !canAdjustMissing();
        root.querySelector('[data-repeat-move-settings]').hidden = moveDirection.disabled = !move && !adjust;
        root.querySelector('[data-repeat-move-weekday]').hidden = weekday.disabled = !move;
        const example = [adjust && missingDatesSummary(moveDirection.value),
          move && moveSummary(moveDirection.value, weekday.value, schedule.repeat_move_for)].filter(Boolean).join(' ');
        const exampleNode = root.querySelector('[data-repeat-move-example]');
        if (exampleNode.textContent !== example) exampleNode.textContent = example;
        const start = startDate();
        until.min = start;
        until.max = yearLimit(start, 5);
        if (repeats && !until.value) until.value = yearLimit(start, 1);
      }, { animate });
    }

    function set(schedule = null) {
      field('repeat_rule').value = schedule?.repeat_rule || 'none';
      until.value = schedule?.repeat_until || '';
      const moves = Boolean(schedule?.repeat_weekend_direction);
      weekends.checked = moves && schedule.repeat_move_for !== 'bank_holidays';
      bankHolidays.checked = moves && schedule.repeat_move_for != null;
      missing.checked = Boolean(schedule?.repeat_missing_date_direction);
      moveDirection.value = schedule?.repeat_weekend_direction ?? schedule?.repeat_missing_date_direction ?? 'forward';
      weekday.value = schedule?.repeat_weekend_weekday ?? '';
      disclosure.setOpen(rule() !== 'none', { animate: false });
      refresh();
    }

    return { read, refresh, set };
  }

  function editScope(root) {
    const label = root?.querySelector('[data-repeat-edit-scope]');
    if (!label) return null;
    const select = label.querySelector('select');
    return {
      select,
      onlyOccurrence: () => !select.disabled && select.value === 'occurrence',
      set(available, occurrence = false) {
        label.hidden = select.disabled = !available;
        select.value = available && occurrence ? 'occurrence' : 'series';
      },
    };
  }

  hub.repeatSchedule = { create, editScope, moveSummary, missingDatesSummary };
})();
