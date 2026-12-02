(() => {
  'use strict';

  const root = document.querySelector('[data-reminders-root]');
  const hub = window.ERCHub;
  if (!root || !hub) return;

  const source = root.querySelector('[data-reminders-state]');
  let state;
  try {
    state = JSON.parse(source.content.textContent || '{}');
  } catch {
    hub.toast('Could not load reminders', 'Refresh this page and try again.', 'error');
    return;
  }

  const form = root.querySelector('[data-reminder-form]');
  const list = root.querySelector('[data-reminders-list]');
  const search = root.querySelector('[data-reminders-search]');
  const filter = root.querySelector('[data-reminders-filter]');
  const heading = root.querySelector('[data-reminder-form-title]');
  const submit = root.querySelector('[data-reminder-submit]');
  const submitLabel = submit.querySelector('[data-reminder-submit-label]');
  const intervalField = root.querySelector('[data-reminder-interval-field]');
  const characterCount = root.querySelector('[data-reminder-character-count]');
  const sourcePanel = root.querySelector('[data-reminder-source]');
  const sourceLabel = root.querySelector('[data-reminder-source-label]');
  const sourceDescription = root.querySelector('[data-reminder-source-description]');
  const sourceLink = root.querySelector('[data-reminder-source-link]');
  const titleHelp = root.querySelector('[data-reminder-title-help]');
  const field = (name) => form.elements.namedItem(name);
  let busy = false;
  let refreshSerial = 0;
  let ignoreIncomingSource = false;
  const listUpdater = hub.createDOMUpdater();

  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = String(text);
    return node;
  };

  const recipientEditor = hub.createLineEditor({
    container: root.querySelector('[data-reminder-recipient-lines]'),
    selector: '[data-reminder-recipient-row]',
    addButton: root.querySelector('[data-reminder-add-recipient]'),
    removeSelector: '[data-reminder-remove-recipient]',
    min: 1,
    max: 100,
    focusSelector: 'select',
    createRow: (value = {}) => {
      const row = element('div', 'reminders-recipient-row');
      row.dataset.reminderRecipientRow = '';
      const select = element('select');
      select.required = true;
      select.setAttribute('aria-label', 'Reminder recipient');
      const placeholder = element('option', '', 'Choose an account');
      placeholder.value = '';
      select.append(placeholder);
      (state.users || []).forEach((user) => {
        const option = element('option', '', `${user.display_name || user.username} (@${user.username})`);
        option.value = String(user.id);
        select.append(option);
      });
      if (value.id && ![...select.options].some((option) => option.value === String(value.id))) {
        const inactive = element('option', '', `${value.name || 'Account'} (inactive — choose another)`);
        inactive.value = String(value.id);
        select.append(inactive);
      }
      select.value = value.id ? String(value.id) : '';
      const remove = element('button');
      remove.type = 'button';
      remove.dataset.reminderRemoveRecipient = '';
      remove.title = 'Remove recipient';
      remove.setAttribute('aria-label', 'Remove recipient');
      remove.append(hub.icon('x'));
      row.append(select, remove);
      return row;
    },
  });
  const selectedRecipientIds = () => recipientEditor.rows().map((row) => Number(row.querySelector('select').value));
  const recipientNames = (schedule) => (schedule.recipients || []).map((recipient) => recipient.name);

  const formatLocal = (value) => {
    if (!value) return 'Not scheduled';
    const [date, time] = value.split('T');
    const [year, month, day] = date.split('-');
    return `${day}/${month}/${year} ${time || ''}`.trim();
  };

  const frequencyLabel = (schedule) => ({
    once: 'Once', daily: 'Daily', weekly: 'Weekly', monthly: 'Monthly', yearly: 'Yearly',
    every_n_days: `Every ${schedule.interval_days} days`,
  })[schedule.frequency] || schedule.frequency;

  function syncFrequency() {
    const custom = field('frequency').value === 'every_n_days';
    const interval = field('interval_days');
    intervalField.hidden = !custom;
    interval.required = custom;
    // Standard schedules store an internal interval of 1; the custom input's
    // minimum of 2 must not block saves while that input is hidden.
    interval.disabled = !custom;
    if (custom && !interval.validity.valid) interval.value = interval.defaultValue;
  }

  function setRotaSource(source) {
    field('source_date').value = source?.source_date || '';
    field('source_staff_id').value = source?.source_staff_id || '';
    sourcePanel.hidden = !source?.source_date;
    field('title').placeholder = source?.source_date ? 'Rota reminder' : 'Reminder';
    titleHelp.textContent = source?.source_date ? 'Optional · defaults to “Rota reminder”' : 'Optional · defaults to “Reminder”';
    if (!source?.source_date) return;
    sourceLabel.textContent = source.source_label || `Rota · ${source.source_date}`;
    sourceDescription.textContent = source.description || 'Linked to this rota date';
    sourceLink.href = hub.url(source.source_url || `/rota?month=${source.source_date.slice(0, 7)}&focus_date=${source.source_date}`);
  }

  function suggestRotaReminder(source) {
    if (field('id').value) return;
    if (!field('message').value.trim()) {
      field('message').value = source.description || `Reminder about ${source.source_label}.`;
      characterCount.textContent = String(field('message').value.length);
    }
    if (field('start_at_local').value) return;
    const hubClock = new Intl.DateTimeFormat('en-GB', {
      timeZone: state.timezone || 'Europe/London', year: 'numeric', month: '2-digit', day: '2-digit',
      hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
    });
    const wallTime = (instant) => {
      const parts = Object.fromEntries(hubClock.formatToParts(instant).map((part) => [part.type, part.value]));
      return { date: `${parts.year}-${parts.month}-${parts.day}`, time: `${parts.hour}:${parts.minute}`, hour: Number(parts.hour) };
    };
    const now = wallTime(new Date());
    const today = now.date;
    let firstDate = source.source_date;
    let firstTime = '09:00';
    if (firstDate <= today) {
      const next = wallTime(new Date(Date.now() + 60 * 60 * 1000));
      firstDate = next.date;
      firstTime = next.time;
      if (source.source_date === today && now.hour < 9) {
        firstDate = today;
        firstTime = '09:00';
      }
    }
    field('start_at_local').value = `${firstDate}T${firstTime}`;
    if (!field('end_on').value) field('end_on').value = firstDate;
  }

  function resetForm() {
    ignoreIncomingSource = true;
    form.reset();
    recipientEditor.clear();
    recipientEditor.add();
    field('id').value = '';
    heading.textContent = 'Schedule a reminder';
    submitLabel.textContent = 'Schedule reminder';
    characterCount.textContent = '0';
    setRotaSource(null);
    syncFrequency();
  }

  function editSchedule(schedule) {
    field('id').value = String(schedule.id);
    recipientEditor.clear();
    (schedule.recipients || [{ id: schedule.recipient_user_id, name: schedule.recipient_name }])
      .forEach((recipient) => recipientEditor.add(recipient));
    field('title').value = ['Reminder', 'Rota reminder'].includes(schedule.title) ? '' : schedule.title;
    field('message').value = schedule.message;
    field('start_at_local').value = schedule.start_at_local;
    field('end_on').value = schedule.end_on;
    field('frequency').value = schedule.frequency;
    field('interval_days').value = String(schedule.interval_days);
    heading.textContent = 'Edit reminder';
    submitLabel.textContent = 'Save reminder';
    characterCount.textContent = String(schedule.message.length);
    setRotaSource(schedule.source_date ? schedule : null);
    syncFrequency();
    form.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'start' });
    field('message').focus({ preventScroll: true });
  }

  function render() {
    const query = search.value.trim().toLocaleLowerCase();
    const statusFilter = filter.value;
    const schedules = (state.schedules || []).filter((schedule) => {
      const matchesStatus = statusFilter === 'all'
        || (statusFilter === 'open' ? ['active', 'paused'].includes(schedule.status) : statusFilter === schedule.status);
      const people = (schedule.recipients || []).map((person) => `${person.name} ${person.username}`).join(' ');
      const matchesQuery = !query || `${schedule.title} ${schedule.message} ${people} ${schedule.source_label || ''}`.toLocaleLowerCase().includes(query);
      return matchesStatus && matchesQuery;
    });
    const content = document.createDocumentFragment();
    if (!schedules.length) {
      const empty = element('div', 'reminders-empty');
      empty.append(element('strong', '', 'No matching reminders'), element('span', '',
        statusFilter === 'open' && !query ? 'Create one using the form, or view all statuses.' : 'Try another search or status.'));
      listUpdater.children(list, [empty]);
      return;
    }

    for (const schedule of schedules) {
      const card = element('article', `reminders-item status-${schedule.status}`);
      card.dataset.reminderId = String(schedule.id);
      card.dataset.liveKey = `reminder:${schedule.id}`;
      const top = element('div', 'reminders-item-top');
      const recipient = element('span', 'reminders-recipient');
      const names = recipientNames(schedule);
      const badge = element('span', 'reminders-recipient-icon');
      badge.append(hub.icon('bell-ringing'));
      recipient.append(badge,
        element('strong', '', names.length ? names.join(', ') : schedule.recipient_name),
        element('small', '', `${names.length || 1} recipient${names.length === 1 ? '' : 's'}${schedule.recipient_active ? '' : ' · includes inactive account'}`));
      const status = element('span', `reminders-status status-${schedule.status}`, schedule.status);
      top.append(recipient, status);
      card.append(top, element('h4', '', schedule.title), element('p', 'reminders-item-message', schedule.message));
      if (schedule.source_date && schedule.source_url) {
        const source = element('a', 'reminders-source-badge');
        source.href = hub.url(schedule.source_url);
        source.target = '_blank';
        source.rel = 'noopener';
        source.append(hub.icon('calendar-dots'), element('span', '', schedule.source_label || schedule.source_date), hub.icon('arrow-up-right'));
        card.append(source);
      }

      const details = element('dl', 'reminders-item-details');
      for (const [label, value] of [
        ['Starts', formatLocal(schedule.start_at_local)],
        ['Stops', schedule.end_on.split('-').reverse().join('/')],
        ['Repeat', frequencyLabel(schedule)],
        ['Next', schedule.next_run_at ? formatLocal(schedule.next_run_at) : '—'],
        ['Runs', String(schedule.sent_count)],
      ]) {
        const item = element('div');
        item.append(element('dt', '', label), element('dd', '', value));
        details.append(item);
      }
      card.append(details);

      const actions = element('div', 'reminders-item-actions');
      if (schedule.status !== 'cancelled') {
        const edit = element('button', 'button ghost', 'Edit');
        edit.type = 'button';
        edit.dataset.reminderAction = 'edit';
        actions.append(edit);
      }
      if (schedule.status === 'active' || schedule.status === 'paused') {
        const action = schedule.status === 'active' ? 'pause' : 'resume';
        const toggle = element('button', 'button ghost', action === 'pause' ? 'Pause' : 'Resume');
        toggle.type = 'button';
        toggle.dataset.reminderAction = action;
        if (action === 'resume' && !schedule.recipient_active) {
          toggle.disabled = true;
          toggle.title = 'Reactivate or replace inactive recipients before resuming.';
        }
        actions.append(toggle);
        const cancel = element('button', 'button ghost reminders-cancel', 'Cancel schedule');
        cancel.type = 'button';
        cancel.dataset.reminderAction = 'cancel';
        actions.append(cancel);
      }
      const remove = element('button', 'button ghost reminders-delete', 'Delete');
      remove.type = 'button';
      remove.dataset.reminderAction = 'delete';
      actions.append(remove);
      if (actions.childElementCount) card.append(actions);
      content.append(card);
    }
    listUpdater.children(list, content.childNodes);
    hub.siteEditor?.refreshText(list);
  }

  function applySchedule(schedule) {
    refreshSerial += 1;
    const previous = state.schedules.findIndex((item) => item.id === schedule.id);
    if (previous === -1) state.schedules.unshift(schedule);
    else state.schedules[previous] = schedule;
    const order = { active: 0, paused: 1, completed: 2, cancelled: 3 };
    state.schedules.sort((a, b) => (order[a.status] ?? 4) - (order[b.status] ?? 4)
      || String(a.next_run_at || '').localeCompare(String(b.next_run_at || ''))
      || b.id - a.id);
    render();
  }

  async function reload() {
    const serial = ++refreshSerial;
    const result = await hub.api('/api/admin/reminders');
    if (serial !== refreshSerial) return;
    const changed = JSON.stringify(result.data.schedules) !== JSON.stringify(state.schedules);
    state = result.data;
    if (changed) render();
  }

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (busy || !form.reportValidity()) return;
    const recipientIds = selectedRecipientIds();
    if (new Set(recipientIds).size !== recipientIds.length) {
      hub.toast('Choose different recipients', 'Each person needs to appear only once.', 'error');
      return;
    }
    const id = Number(field('id').value);
    const payload = {
      recipient_user_ids: recipientIds,
      title: field('title').value.trim(),
      message: field('message').value.trim(),
      source_date: field('source_date').value,
      source_staff_id: field('source_staff_id').value,
      start_at_local: field('start_at_local').value,
      end_on: field('end_on').value,
      frequency: field('frequency').value,
      interval_days: Number(field('interval_days').value),
    };
    busy = true;
    submit.disabled = true;
    try {
      const result = await hub.api(id ? `/api/admin/reminders/${id}` : '/api/admin/reminders', { method: 'POST', body: payload });
      applySchedule(result.schedule);
      resetForm();
      hub.toast(id ? 'Reminder updated' : 'Reminder scheduled', 'It will appear in each recipient’s normal notifications at the scheduled time.');
      reload().catch(() => {});
    } catch (error) {
      hub.toast('Could not save reminder', error.message, 'error', 5000);
    } finally {
      busy = false;
      submit.disabled = false;
    }
  });

  list.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-reminder-action]');
    if (!button || busy) return;
    const card = button.closest('[data-reminder-id]');
    const schedule = state.schedules.find((item) => item.id === Number(card?.dataset.reminderId));
    if (!schedule) return;
    const action = button.dataset.reminderAction;
    if (action === 'edit') {
      editSchedule(schedule);
      return;
    }
    if (action === 'cancel' || action === 'delete') {
      const accepted = await hub.confirm({
        title: action === 'delete' ? 'Delete this reminder?' : 'Cancel this reminder?',
        message: action === 'delete'
          ? `The schedule for ${recipientNames(schedule).join(', ') || schedule.recipient_name} will be permanently removed. Notifications already delivered will remain in their inboxes.`
          : `No more notifications will be sent to ${recipientNames(schedule).join(', ') || schedule.recipient_name}. The schedule stays in history, and already-delivered notifications remain in their inboxes.`,
        confirmLabel: action === 'delete' ? 'Delete reminder' : 'Cancel schedule',
        danger: true,
      });
      if (!accepted) return;
    }
    busy = true;
    button.disabled = true;
    try {
      const result = await hub.api(`/api/admin/reminders/${schedule.id}/${action}`, { method: 'POST' });
      if (action === 'delete') {
        refreshSerial += 1;
        state.schedules = state.schedules.filter((item) => item.id !== schedule.id);
        render();
      } else {
        applySchedule(result.schedule);
      }
      if (Number(field('id').value) === schedule.id && (action === 'cancel' || action === 'delete')) resetForm();
      hub.toast(action === 'pause' ? 'Reminder paused' : action === 'resume' ? 'Reminder resumed' : action === 'delete' ? 'Reminder deleted' : 'Reminder cancelled');
      reload().catch(() => {});
    } catch (error) {
      hub.toast('Could not update reminder', error.message, 'error', 5000);
    } finally {
      busy = false;
      button.disabled = false;
    }
  });

  root.querySelector('[data-reminder-clear]').addEventListener('click', () => { if (!busy) resetForm(); });
  root.querySelector('[data-reminder-source-remove]').addEventListener('click', () => { if (!busy) { ignoreIncomingSource = true; setRotaSource(null); } });
  field('frequency').addEventListener('change', syncFrequency);
  field('message').addEventListener('input', () => { characterCount.textContent = String(field('message').value.length); });
  search.addEventListener('input', render);
  filter.addEventListener('change', render);
  syncFrequency();
  recipientEditor.add();
  render();
  const incoming = new URL(window.location.href).searchParams;
  if (incoming.has('rota_date')) {
    const query = new URLSearchParams({ date: incoming.get('rota_date') || '' });
    if (incoming.has('rota_staff')) query.set('staff_id', incoming.get('rota_staff') || '');
    hub.api(`/api/admin/reminders/rota-source?${query.toString()}`).then((result) => {
      if (ignoreIncomingSource || field('id').value || field('source_date').value) return;
      setRotaSource(result.source);
      suggestRotaReminder(result.source);
      const firstRecipient = recipientEditor.rows()[0]?.querySelector('select');
      if (result.source.recipient_user_id && firstRecipient && !firstRecipient.value) {
        firstRecipient.value = String(result.source.recipient_user_id);
      }
    }).catch((error) => hub.toast('Could not link the rota item', error.message, 'error', 5000));
  }
  window.setInterval(() => {
    if (document.visibilityState === 'visible' && !busy) reload().catch(() => {});
  }, 30000);
})();
