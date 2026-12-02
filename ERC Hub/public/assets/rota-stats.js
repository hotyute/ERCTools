(() => {
  'use strict';

  const hub = window.ERCHub;
  const dialog = document.querySelector('[data-rota-stats-dialog]');
  if (!hub || !dialog) return;

  const body = dialog.querySelector('[data-rota-stats-body]');
  const controls = dialog.querySelector('[data-rota-stats-controls]');
  const select = dialog.querySelector('[data-rota-stats-person]');
  const periodType = dialog.querySelector('[data-rota-stats-period-type]');
  const period = dialog.querySelector('[data-rota-stats-period]');
  const periodNote = dialog.querySelector('[data-rota-stats-period-note]');
  const results = dialog.querySelector('[data-rota-stats-results]');
  const message = dialog.querySelector('[data-rota-stats-message]');
  const status = dialog.querySelector('[data-rota-stats-status]');
  const retry = dialog.querySelector('[data-rota-stats-retry]');
  const picker = dialog.querySelector('[data-rota-stats-picker]');
  const keyChoices = picker.querySelector('[data-rota-stats-key-choices]');
  const choiceCount = picker.querySelector('[data-rota-stats-choice-count]');
  const summaryChoices = [...picker.querySelectorAll('[data-rota-stat-choice]')];
  const annualGroups = dialog.querySelectorAll('.rota-stats-totals, .rota-stats-flag-breakdown, .rota-stats-flags');
  const emptyDisplay = dialog.querySelector('[data-rota-stats-empty-display]');
  const monthly = dialog.querySelector('[data-rota-stats-monthly]');
  const table = monthly.querySelector('table');
  const headings = table.querySelector('[data-rota-stats-headings]');
  const months = dialog.querySelector('[data-rota-stats-months]');
  const monthViews = dialog.querySelectorAll('[data-rota-stats-view]');
  const sickDetail = dialog.querySelector('[data-rota-stats-sick-detail]');
  const types = dialog.querySelector('[data-rota-stats-types]');
  const typeList = dialog.querySelector('[data-rota-stats-type-list]');
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const viewerId = document.querySelector('#rotaApp')?.dataset.userId;
  const storageKey = 'erc-hub-rota-stats-display:' + viewerId;
  hub.createDisclosure(picker);
  hub.createDisclosure(monthly);
  hub.createDisclosure(dialog.querySelector('[data-rota-stats-flag-breakdown]'));
  let people = [];
  let rotaKey = [];
  let today = '';
  let monthView = 'rota-key';
  let request;
  let reveal;
  let selectedId = viewerId;
  let preference = null;
  let selection = new Set();
  const reports = new Map();
  const rememberedPeriods = new Map();

  try {
    const stored = JSON.parse(localStorage.getItem(storageKey));
    if (Array.isArray(stored)) preference = stored;
  } catch { /* Keep display choices in memory when storage is unavailable. */ }

  function typeBadge(type) {
    const code = document.createElement('b');
    code.textContent = type.code;
    if (/^#[0-9a-f]{6}$/i.test(type.color)) code.style.backgroundColor = type.color;
    if (/^#[0-9a-f]{6}$/i.test(type.text_color)) code.style.color = type.text_color;
    return code;
  }

  function typeItem(type, total) {
    const item = document.createElement('li');
    const name = document.createElement('span');
    name.textContent = type.name;
    const count = document.createElement('strong');
    count.textContent = total;
    item.append(typeBadge(type), name, count);
    return item;
  }

  function typeChoice(type) {
    const label = document.createElement('label');
    const checkbox = document.createElement('input');
    checkbox.type = 'checkbox';
    checkbox.value = 'key-' + type.id;
    checkbox.dataset.rotaStatChoice = '';
    const name = document.createElement('span');
    name.textContent = type.name + (type.active ? '' : ' · Archived');
    label.append(checkbox, typeBadge(type), name);
    return label;
  }

  function syncChoices() {
    const choices = [...picker.querySelectorAll('[data-rota-stat-choice]')];
    const defaults = [
      ...summaryChoices.map(input => input.value),
      ...rotaKey.filter(type => type.recorded || type.code === 'DO').map(type => 'key-' + type.id),
    ];
    const wanted = new Set(preference ?? defaults);
    // Earlier displays offered both the Days Owed metric and the DO key.
    if (wanted.delete('days_owed')) {
      const daysOwed = rotaKey.find(type => type.code === 'DO');
      if (daysOwed) wanted.add('key-' + daysOwed.id);
    }
    selection = new Set();
    for (const input of choices) {
      input.checked = wanted.has(input.value);
      if (input.checked) selection.add(input.value);
    }
    choiceCount.textContent = selection.size + ' selected';
  }

  function saveChoices(next) {
    preference = next;
    try {
      if (next === null) localStorage.removeItem(storageKey);
      else localStorage.setItem(storageKey, JSON.stringify(next));
    } catch { /* The current report still uses the chosen display. */ }
    syncChoices();
    renderPerson();
  }

  function selectedTypes() {
    return rotaKey.filter(type => selection.has('key-' + type.id));
  }

  function renderMonth(person, visibleTypes) {
    const columns = {
      'rota-key': visibleTypes.map(type => ({ title: type.name, heading: type.code, value: month => month.shift_types?.[type.id] ?? 0 })),
      'shift-flags': summaryChoices
        .filter(input => input.dataset.heading && selection.has(input.value))
        .map(input => ({
          title: input.nextElementSibling.textContent, heading: input.dataset.heading, value: month => month[input.value],
        })),
    };
    if (!columns[monthView].length) monthView = Object.keys(columns).find(view => columns[view].length) ?? 'rota-key';
    const visible = columns[monthView];
    monthly.hidden = !visible.length;
    if (!visible.length) return;
    for (const button of monthViews) {
      const view = button.dataset.rotaStatsView;
      const active = view === monthView;
      button.hidden = !columns[view].length;
      button.classList.toggle('active', active);
      button.setAttribute('aria-pressed', String(active));
    }
    const keyView = monthView === 'rota-key';
    table.classList.toggle('rota-stats-key-table', keyView);
    table.style.minWidth = keyView ? (90 + 60 * visible.length) + 'px' : '';
    table.parentElement.scrollLeft = 0;
    const monthHeading = document.createElement('th');
    monthHeading.scope = 'col';
    monthHeading.textContent = 'Month';
    headings.replaceChildren(monthHeading, ...visible.map(column => {
      const heading = document.createElement('th');
      heading.scope = 'col';
      const label = document.createElement('abbr');
      label.title = column.title;
      label.textContent = column.heading;
      heading.append(label);
      return heading;
    }));
    months.replaceChildren(...person.months.map(month => {
      const row = document.createElement('tr');
      const label = document.createElement('th');
      label.scope = 'row';
      label.textContent = month.label;
      row.append(label);
      if (today.startsWith(month.month + '-')) row.classList.add('current');
      for (const column of visible) row.insertCell().textContent = column.value(month);
      return row;
    }));
  }

  function renderPerson(animate = false) {
    const person = reports.get(select.value + ':' + period.value);
    if (!person) return;
    for (const group of annualGroups) {
      const items = [...group.querySelectorAll('[data-rota-stats-item]')];
      for (const item of items) item.hidden = !selection.has(item.dataset.rotaStatsItem);
      group.hidden = items.every(item => item.hidden);
      hub.updateStatValues(group, { ...person.totals, ...person.flags });
    }
    const sickUnit = person.sick_used === 1 ? 'sick day' : 'sick days';
    sickDetail.textContent = person.sick_scheduled ? person.sick_used + ' ' + sickUnit + ' to date · ' + person.sick_scheduled + ' scheduled' : '';
    sickDetail.hidden = !sickDetail.textContent;
    const visibleTypes = selectedTypes();
    renderMonth(person, visibleTypes);
    const typeTotals = new Map(person.shift_types.map(type => [type.id, type.count]));
    visibleTypes.sort((a, b) => (typeTotals.get(b.id) ?? 0) - (typeTotals.get(a.id) ?? 0));
    types.hidden = !visibleTypes.length;
    typeList.replaceChildren(...visibleTypes.map(type => typeItem(type, typeTotals.get(type.id) ?? 0)));
    emptyDisplay.hidden = selection.size !== 0;
    results.hidden = false;
    if (animate && !motion.matches && results.animate) {
      reveal?.cancel();
      reveal = results.animate([{ opacity: .45, transform: 'translateY(4px)' }, { opacity: 1, transform: 'none' }],
        { duration: 220, easing: 'ease-out' });
    }
  }

  function choosePerson() {
    selectedId = select.value;
    const person = people.find(item => String(item.id) === selectedId);
    if (!person) return;
    period.replaceChildren(...person.periods.map(option => new Option(
      (option.current ? 'Current · ' : '') + option.label, option.start_date,
    )));
    const remembered = rememberedPeriods.get(selectedId);
    period.value = person.periods.some(option => option.start_date === remembered) ? remembered : person.period.start_date;
    choosePeriod();
  }

  function choosePeriod() {
    const person = people.find(item => String(item.id) === select.value);
    const chosen = person?.periods.find(option => option.start_date === period.value);
    if (!chosen) return;
    rememberedPeriods.set(select.value, chosen.start_date);
    periodType.textContent = chosen.uses_renewal_date ? 'Leave Renewal Period' : 'Calendar Year · Renewal Not Scheduled';
    periodNote.hidden = chosen.current || !chosen.uses_renewal_date;
    if (reports.has(select.value + ':' + chosen.start_date)) {
      request?.abort();
      request = null;
      body.removeAttribute('aria-busy');
      message.hidden = true;
      renderPerson(true);
      return;
    }
    load(select.value, chosen.start_date);
  }

  function renderKeyChoices(definitions, merge) {
    const typesById = new Map(merge ? rotaKey.map(type => [type.id, type]) : []);
    for (const type of definitions) {
      typesById.set(type.id, { ...type, recorded: type.recorded || Boolean(typesById.get(type.id)?.recorded) });
    }
    rotaKey = [...typesById.values()].sort((a, b) => a.name.localeCompare(b.name) || a.code.localeCompare(b.code));
    keyChoices.replaceChildren(...rotaKey.map(typeChoice));
    syncChoices();
  }

  async function load(personId = '', periodStart = '') {
    request?.abort();
    const controller = new AbortController();
    request = controller;
    body.setAttribute('aria-busy', 'true');
    controls.hidden = !personId;
    results.hidden = retry.hidden = true;
    message.hidden = false;
    status.textContent = 'Loading Rota Stats…';
    try {
      const query = personId ? '?' + new URLSearchParams({ person: personId, period: periodStart }) : '';
      const { data } = await hub.api('/api/rota/stats' + query, { signal: controller.signal });
      if (controller.signal.aborted) return;
      today = data.today;
      if (personId) {
        const report = data.people[0];
        reports.set(report.id + ':' + report.period.start_date, report);
        renderKeyChoices(data.rota_key, true);
        message.hidden = true;
        renderPerson(true);
        return;
      }
      people = data.people;
      if (!people.length) {
        status.textContent = 'No linked people have a Rota assignment in an available leave year.';
        return;
      }
      reports.clear();
      for (const person of people) reports.set(person.id + ':' + person.period.start_date, person);
      renderKeyChoices(data.rota_key, false);
      select.replaceChildren(...people.map(person => new Option(person.name + (person.active ? '' : ' · Inactive'), person.id)));
      if (people.some(person => String(person.id) === selectedId)) select.value = selectedId;
      controls.hidden = false;
      choosePerson();
    } catch (error) {
      if (controller.signal.aborted) return;
      status.textContent = error.message || 'Rota Stats could not be loaded.';
      retry.hidden = false;
    } finally {
      if (request === controller) {
        body.removeAttribute('aria-busy');
        request = null;
      }
    }
  }

  document.querySelector('[data-open-rota-stats]')?.addEventListener('click', () => {
    hub.showDialog(dialog);
    load();
  });
  select.addEventListener('change', choosePerson);
  period.addEventListener('change', choosePeriod);
  monthViews.forEach(button => button.addEventListener('click', () => {
    monthView = button.dataset.rotaStatsView;
    renderPerson();
  }));
  picker.addEventListener('change', event => {
    if (!event.target.matches('[data-rota-stat-choice]')) return;
    saveChoices([...picker.querySelectorAll('[data-rota-stat-choice]:checked')].map(input => input.value));
  });
  picker.querySelector('[data-rota-stats-reset]').addEventListener('click', () => saveChoices(null));
  retry.addEventListener('click', () => controls.hidden ? load() : choosePeriod());
  dialog.querySelectorAll('[data-rota-stats-close]').forEach(button => button.addEventListener('click', () => hub.closeDialog(dialog)));
  dialog.addEventListener('close', () => {
    if (dialog.open) return;
    request?.abort();
    reveal?.cancel();
  });
})();
