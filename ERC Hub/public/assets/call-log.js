(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-call-log]');
  if (!hub || !root) return;

  const template = root.querySelector('[data-call-log-state]');
  let state = { calls: [], users: [], categories: [], category_options: [], priorities: [], priority_options: [], statuses: [] };
  try {
    state = { ...state, ...JSON.parse(template?.content?.textContent || '{}') };
  } catch {
    // Server-rendered rows remain usable if state hydration ever fails.
  }

  let rows = [...root.querySelectorAll('[data-call-row]')];
  const search = root.querySelector('[data-call-search]');
  const statusFilter = root.querySelector('[data-call-status]');
  const categoryFilter = root.querySelector('[data-call-category]');
  const ownerFilter = root.querySelector('[data-call-owner]');
  const filterEmpty = root.querySelector('[data-call-filter-empty]');
  const monthInput = root.querySelector('[data-call-month]');
  const searchDialog = document.querySelector('[data-call-search-dialog]');
  const searchForm = searchDialog?.querySelector('[data-call-search-form]');
  const searchRange = searchDialog?.querySelector('[data-call-search-range]');
  const selection = hub.createLogSelection?.(root);

  function syncSearchPeriod(animate = false) {
    if (!searchForm || !searchRange) return;
    const range = searchForm.elements.call_period.value === 'range';
    const opening = range && searchRange.hidden;
    searchRange.hidden = !range;
    for (const name of ['call_from', 'call_to']) searchForm.elements[name].disabled = !range;
    if (opening && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      searchRange.animate?.([{ opacity: 0, transform: 'translateY(-5px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, easing: 'ease-out' });
    }
  }

  root.addEventListener('click', event => {
    if (!event.target.closest('[data-call-advanced-search]') || !searchForm) return;
    searchForm.reset();
    if (state.month) searchForm.elements.month.value = state.month;
    if (state.search) {
      searchForm.elements.call_period.value = state.search.period;
      searchForm.querySelectorAll('[name^="find_"], [type="datetime-local"]').forEach(input => {
        input.value = state.search.query[input.name] || '';
      });
    }
    searchForm.querySelectorAll('input').forEach(input => input.setCustomValidity(''));
    syncSearchPeriod();
    hub.showDialog(searchDialog);
  });
  searchForm?.addEventListener('change', event => {
    if (event.target.name === 'call_period') syncSearchPeriod(true);
  });
  searchForm?.addEventListener('input', event => event.target.setCustomValidity?.(''));
  searchDialog?.querySelector('[data-call-search-reset]')?.addEventListener('click', () => {
    searchForm.querySelectorAll('[name^="find_"], [type="datetime-local"]').forEach(input => { input.value = ''; input.setCustomValidity(''); });
    searchForm.elements.call_period.value = 'month';
    syncSearchPeriod();
  });
  searchDialog?.querySelectorAll('[data-call-search-days]').forEach(button => button.addEventListener('click', () => {
    const parts = Object.fromEntries(new Intl.DateTimeFormat('en-GB', {
      timeZone: searchForm.dataset.searchTimezone || 'Europe/London', year: 'numeric', month: '2-digit', day: '2-digit',
    }).formatToParts(new Date()).map(part => [part.type, part.value]));
    const end = new Date(Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day)));
    const start = new Date(end); start.setUTCDate(start.getUTCDate() - Number(button.dataset.callSearchDays) + 1);
    searchForm.elements.call_period.value = 'range';
    syncSearchPeriod(true);
    searchForm.elements.call_from.value = `${start.toISOString().slice(0, 10)}T00:00`;
    searchForm.elements.call_to.value = `${end.toISOString().slice(0, 10)}T23:59`;
    searchForm.elements.call_from.setCustomValidity(''); searchForm.elements.call_to.setCustomValidity('');
  }));
  searchForm?.addEventListener('submit', event => {
    event.preventDefault();
    const from = searchForm.elements.call_from, to = searchForm.elements.call_to;
    from.setCustomValidity(''); to.setCustomValidity('');
    if (searchForm.elements.call_period.value === 'range') {
      if (!from.value && !to.value) from.setCustomValidity('Choose a start or end date.');
      else if (from.value && to.value && to.value < from.value) to.setCustomValidity('The end must be after the start.');
    }
    const reference = searchForm.elements.find_reference;
    if (reference.value.trim() && !/^(?:CALL-\d{4}-)?\d{1,18}$/i.test(reference.value.trim())) reference.setCustomValidity('Enter a full call reference or numeric call ID.');
    if (!searchForm.reportValidity()) return;
    const params = new URLSearchParams();
    for (const [key, value] of new FormData(searchForm)) if (String(value).trim()) params.set(key, String(value).trim());
    if (params.get('call_period') === 'month') params.delete('call_period');
    searchForm.querySelector('[type="submit"]').disabled = true;
    searchForm.querySelector('[type="submit"]').textContent = 'Searching…';
    window.location.assign(hub.url(`/tools/call-log?${params}`));
  });
  syncSearchPeriod();

  const createDialog = document.querySelector('[data-call-create-dialog]');
  const createForm = createDialog?.querySelector('[data-call-create-form]');
  const actionToggle = createForm?.querySelector('[data-call-action-toggle]');
  const followUpFields = createForm?.querySelector('[data-call-follow-up-fields]');
  const detailDialog = document.querySelector('[data-call-detail-dialog]');
  const detailBody = detailDialog?.querySelector('[data-call-detail]');
  const editDialog = document.querySelector('[data-call-edit-dialog]');
  const editForm = editDialog?.querySelector('[data-call-edit-form]');
  const workflowDialog = document.querySelector('[data-call-workflow-dialog]');
  const workflowForm = workflowDialog?.querySelector('[data-call-workflow-form]');
  const noteDialog = document.querySelector('[data-call-note-dialog]');
  const noteForm = noteDialog?.querySelector('[data-call-note-form]');
  const historyDialog = document.querySelector('[data-call-history-dialog]');
  const historyBody = historyDialog?.querySelector('[data-call-history-body]');

  let activeCallId = null;
  let activeDetailData = null;
  let refreshOnClose = false;

  const statusOptions = [
    { code: 'open', name: 'Open', colour: '#3B8F7B' },
    { code: 'follow_up', name: 'Follow-up', colour: '#D69A33' },
    { code: 'waiting', name: 'Waiting', colour: '#8067A5' },
    { code: 'completed', name: 'Completed', colour: '#607D98' },
  ];
  const statusLabel = (status) => statusOptions.find((item) => item.code === status)?.name || status;
  const priorityLabel = (priority, options = state.priority_options) => options.find((item) => item.code === priority)?.name || priority;

  function element(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  }

  function formatDate(value, options = {}) {
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return 'Not set';
    return new Intl.DateTimeFormat('en-GB', {
      day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
      ...options,
    }).format(date);
  }

  function toLocalInput(value) {
    if (!value) return '';
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return local.toISOString().slice(0, 16);
  }

  function tintColour(colour, strength = 0.89) {
    const match = String(colour || '').match(/^#([0-9a-f]{6})$/i);
    if (!match) return '#F3F6F7';
    const value = Number.parseInt(match[1], 16);
    const channels = [value >> 16, (value >> 8) & 255, value & 255]
      .map((channel) => Math.round(channel + (255 - channel) * strength));
    return `rgb(${channels.join(',')})`;
  }

  function paintColourSelect(select) {
    hub.colourSelect(select);
  }

  function colourSelect(select, definitions, key = 'code') {
    hub.colourSelect(select, (definitions || []).map((definition) => {
      const colour = definition.colour || '#718096';
      return { value: definition[key], background: tintColour(colour), accent: colour,
        text: `color-mix(in srgb,${colour} 62%,#10283a)`, option_text: colour, option_background: tintColour(colour, 0.92) };
    }));
  }

  function populateDefinitionSelect(select, definitions, selected, key = 'code', label = 'name') {
    if (!select) return;
    select.replaceChildren();
    definitions.forEach((definition) => {
      const option = document.createElement('option');
      option.value = String(definition[key]);
      option.textContent = String(definition[label]);
      option.selected = option.value === String(selected);
      select.append(option);
    });
    colourSelect(select, definitions, key);
  }

  function definitionPill(text, colour, className = '') {
    const pill = element('span', `call-definition-pill ${className}`.trim(), text);
    pill.style.setProperty('--call-definition-colour', colour || '#718096');
    return pill;
  }

  function definition(label, value) {
    const item = element('div');
    item.append(element('dt', '', label), element('dd', '', value || '—'));
    return item;
  }

  function filterRows() {
    const query = (search?.value || '').trim().toLowerCase();
    const status = statusFilter?.value || '';
    const category = categoryFilter?.value || '';
    const owner = ownerFilter?.value || '';
    let visible = 0;
    rows.forEach((row) => {
      const matches = (!query || (row.dataset.search || '').includes(query))
        && (!status || row.dataset.status === status)
        && (!category || row.dataset.category === category)
        && (!owner || row.dataset.owner === owner);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    if (filterEmpty) filterEmpty.hidden = visible !== 0 || rows.length === 0;
    selection?.refresh();
  }

  root.addEventListener('erc:live-rendered', () => {
    rows = [...root.querySelectorAll('[data-call-row]:not([data-live-exiting])')];
    try { state = { ...state, ...JSON.parse(root.querySelector('[data-call-log-state]')?.content?.textContent || '{}') }; }
    catch { /* Keep the last usable detail definitions. */ }
    syncDefinitionChoices();
    filterRows();
  });

  function syncDefinitionChoices() {
    if (createForm) {
      const categories = state.category_options.filter((item) => item.active);
      const priorities = state.priority_options.filter((item) => item.active);
      const selectedCategory = createForm.elements.category.value;
      const selectedPriority = createForm.elements.priority.value;
      populateDefinitionSelect(createForm.elements.category, categories,
        categories.some((item) => item.name === selectedCategory) ? selectedCategory : categories[0]?.name, 'name');
      populateDefinitionSelect(createForm.elements.priority, priorities,
        priorities.some((item) => item.code === selectedPriority) ? selectedPriority :
          (priorities.find((item) => item.code === 'normal')?.code || priorities[0]?.code));
    }
    colourSelect(categoryFilter, state.category_options.map((definition) => ({
      ...definition,
      code: String(definition.name || '').toLowerCase(),
    })), 'code');
  }

  document.addEventListener('erc:call-definitions-updated', (event) => {
    const definitions = event.detail;
    if (!definitions || !Array.isArray(definitions.categories) || !Array.isArray(definitions.priorities)) return;
    state.category_options = definitions.categories;
    state.priority_options = definitions.priorities;
    syncDefinitionChoices();
  });

  search?.addEventListener('input', filterRows);
  statusFilter?.addEventListener('change', filterRows);
  categoryFilter?.addEventListener('change', filterRows);
  ownerFilter?.addEventListener('change', filterRows);
  monthInput?.addEventListener('change', () => {
    if (/^\d{4}-\d{2}$/.test(monthInput.value)) {
      window.location.assign(selection?.monthUrl(monthInput.value) || hub.url(`/tools/call-log?month=${encodeURIComponent(monthInput.value)}`));
    }
  });

  function syncFollowUpFields() {
    if (followUpFields) followUpFields.hidden = !actionToggle?.checked;
  }
  actionToggle?.addEventListener('change', syncFollowUpFields);
  const createPhone = createForm?.elements.caller_number;
  createPhone?.addEventListener('input', () => createPhone.setCustomValidity(''));
  createForm?.addEventListener('reset', () => createPhone?.setCustomValidity(''));
  colourSelect(createForm?.elements.category, state.category_options, 'name');
  colourSelect(createForm?.elements.priority, state.priority_options, 'code');
  colourSelect(statusFilter, statusOptions, 'code');
  colourSelect(categoryFilter, state.category_options.map((definition) => ({
    ...definition,
    code: String(definition.name || '').toLowerCase(),
  })), 'code');

  root.querySelector('[data-new-call]')?.addEventListener('click', () => {
    if (!createDialog || !createForm) return;
    createForm.reset();
    const now = new Date();
    now.setSeconds(0, 0);
    createForm.elements.received_at.value = toLocalInput(now.toISOString());
    syncFollowUpFields();
    paintColourSelect(createForm.elements.category);
    paintColourSelect(createForm.elements.priority);
    hub.showDialog(createDialog);
    window.setTimeout(() => createForm.elements.caller_name.focus(), 50);
  });

  createForm?.addEventListener('keydown', (event) => {
    if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
      event.preventDefault();
      createForm.requestSubmit();
    }
  });

  createForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    createPhone.value = createPhone.value.trim();
    createPhone.setCustomValidity(createPhone.value ? '' : 'Enter the caller’s phone number.');
    if (!createForm.reportValidity()) return;
    const submit = createForm.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(createForm).entries());
    submit.disabled = true;
    try {
      const response = await hub.api('/api/call-log', {
        method: 'POST',
        body: {
          ...values,
          action_required: Boolean(actionToggle?.checked),
          assigned_to_user_id: values.assigned_to_user_id || null,
        },
      });
      hub.closeDialog(createDialog);
      hub.toast('Call logged', `${response.data.call.reference} is now in the shared register.`);
      const month = String(response.data.call.month || state.month);
      if (month !== state.month && !state.search?.active) window.history.pushState({}, '', hub.url(`/tools/call-log?month=${encodeURIComponent(month)}`));
      await window.ERCHubLive?.refresh();
      root.querySelector(`#call-${Number(response.data.call.id)}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } catch (error) {
      hub.toast('Call not logged', error.message, 'error', 5000);
    } finally {
      submit.disabled = false;
    }
  });

  function setActionContext(dialog, call) {
    dialog?.querySelectorAll('[data-call-action-reference]').forEach((node) => { node.textContent = call.reference; });
    dialog?.querySelectorAll('[data-call-action-subtitle]').forEach((node) => {
      node.textContent = `${call.subject} · ${call.caller_name}`;
    });
  }

  function populateOwnerSelect(select, users, selected) {
    if (!select) return;
    select.replaceChildren();
    const unassigned = document.createElement('option');
    unassigned.value = '';
    unassigned.textContent = 'Unassigned';
    select.append(unassigned);
    users.forEach((person) => {
      const option = document.createElement('option');
      option.value = String(person.id);
      option.textContent = `${person.display_name || person.username} · ${person.position}`;
      option.selected = Number(selected) === Number(person.id);
      select.append(option);
    });
  }

  function populateCallPriority(select, data) {
    const { priority, priority_label, priority_colour } = data.call;
    const options = (data.priority_options || []).filter(item => item.active || item.code === priority);
    if (priority && !options.some(item => item.code === priority)) {
      options.unshift({ code: priority, name: priority_label || priority, colour: priority_colour });
    }
    populateDefinitionSelect(select, options, priority);
  }

  function openEditDetails(data) {
    const call = data.call;
    if (!call.can_manage || !editDialog || !editForm) return;
    editForm.reset();
    editForm.elements.received_at.value = toLocalInput(call.received_at);
    editForm.elements.caller_name.value = call.caller_name || '';
    editForm.elements.caller_email.value = call.caller_email || '';
    editForm.elements.caller_number.value = call.caller_number || '';
    editForm.elements.organisation.value = call.organisation || '';
    editForm.elements.subject.value = call.subject || '';
    editForm.elements.message.value = call.message || '';
    const categories = (data.category_options || []).filter((item) => item.active || item.name === call.category);
    populateDefinitionSelect(editForm.elements.category, categories, call.category, 'name', 'name');
    populateCallPriority(editForm.elements.priority, data);
    setActionContext(editDialog, call);
    editForm.querySelector('[type="submit"]').disabled = false;
    hub.showDialog(editDialog);
  }

  function openWorkflow(data) {
    const call = data.call;
    if (!call.can_manage || !workflowDialog || !workflowForm) return;
    workflowForm.reset();
    const statuses = statusOptions.filter((item) => (data.statuses || []).includes(item.code));
    populateDefinitionSelect(workflowForm.elements.status, statuses, call.status);
    populateCallPriority(workflowForm.elements.priority, data);
    populateOwnerSelect(workflowForm.elements.assigned_to_user_id, data.users || [], call.assigned_to_user_id);
    workflowForm.elements.action_required.checked = Boolean(call.action_required);
    workflowForm.elements.follow_up_at.value = toLocalInput(call.follow_up_at);
    workflowForm.elements.outcome.value = call.outcome || '';
    setActionContext(workflowDialog, call);
    workflowForm.querySelector('[type="submit"]').disabled = false;
    hub.showDialog(workflowDialog);
  }

  function openNote(data) {
    if (!noteDialog || !noteForm) return;
    noteForm.reset();
    setActionContext(noteDialog, data.call);
    noteForm.querySelector('[type="submit"]').disabled = false;
    hub.showDialog(noteDialog);
    window.setTimeout(() => noteForm.elements.message.focus(), 40);
  }

  function buildTimeline(data) {
    const timeline = element('div', 'call-timeline');
    data.events.forEach((entry) => {
      const item = element('article', `call-event event-${entry.event_type}`);
      const marker = element('span', 'call-event-marker', ['completed', 'outcome'].includes(entry.event_type) ? '✓' : (entry.event_type === 'note' ? '“' : '·'));
      const copy = element('div');
      const header = document.createElement('header');
      const time = element('time', '', hub.formatRelative(entry.created_at));
      time.dateTime = entry.created_at;
      header.append(element('strong', '', entry.actor_name), time);
      copy.append(header, element('p', '', entry.message));
      if (entry.old_value !== null || entry.new_value !== null) {
        const change = element('span', 'call-event-change');
        const formatChange = (value) => {
          if (!value) return 'None';
          if (entry.event_type === 'status_changed') return statusLabel(value);
          if (entry.event_type === 'priority_changed') return priorityLabel(value, data.priority_options || []);
          if (entry.event_type === 'received_time_changed') return formatDate(`${value.replace(' ', 'T')}Z`);
          return value;
        };
        change.append(element('del', '', formatChange(entry.old_value)), element('i', '', '→'), element('ins', '', formatChange(entry.new_value)));
        copy.append(change);
      }
      item.append(marker, copy);
      timeline.append(item);
    });
    return timeline;
  }

  function openHistory(data) {
    if (!historyDialog || !historyBody) return;
    setActionContext(historyDialog, data.call);
    const section = element('section', 'call-history-section');
    const header = document.createElement('header');
    const copy = element('div');
    copy.append(element('span', 'eyebrow', 'COMPLETE RECORD'), element('h3', '', 'Every update and note'));
    header.append(copy, element('small', '', `${data.events.length} ${data.events.length === 1 ? 'entry' : 'entries'}`));
    section.append(header, buildTimeline(data));
    historyBody.replaceChildren(section);
    hub.showDialog(historyDialog);
  }

  function actionButton(icon, title, description, handler, tone = '') {
    const button = element('button', `call-detail-action${tone ? ` tone-${tone}` : ''}`);
    button.type = 'button';
    const marker = element('span', 'call-detail-action-icon', icon);
    const copy = element('span');
    copy.append(element('strong', '', title), element('small', '', description));
    const arrow = element('span', 'call-detail-action-arrow');
    arrow.append(element('i', 'ui-chevron right'));
    button.append(marker, copy, arrow);
    button.addEventListener('click', handler);
    return button;
  }

  function renderDetail(data) {
    if (!detailBody) return;
    activeDetailData = data;
    const call = data.call;
    detailDialog.querySelector('[data-call-reference]').textContent = call.reference;
    detailDialog.querySelector('[data-call-detail-title]').textContent = call.subject;
    detailDialog.querySelector('[data-call-detail-subtitle]').textContent = `${call.caller_name} · received ${formatDate(call.received_at)}`;
    detailBody.replaceChildren();

    const overview = element('section', `call-detail-overview priority-${call.priority_behaviour || 'standard'}`);
    overview.style.setProperty('--call-priority-colour', call.priority_colour || '#718096');
    const top = document.createElement('header');
    const labels = element('div', 'call-detail-labels');
    const statusDefinition = statusOptions.find((item) => item.code === call.status);
    labels.append(
      definitionPill(statusLabel(call.status), statusDefinition?.colour, 'call-status-definition'),
      definitionPill(call.priority_label || priorityLabel(call.priority, data.priority_options || []), call.priority_colour, 'call-priority'),
      definitionPill(call.category, call.category_colour, 'call-category')
    );
    if (call.overdue) labels.append(element('span', 'call-overdue', 'Overdue'));
    top.append(labels, element('time', '', formatDate(call.received_at)));
    overview.append(top, element('h3', '', call.subject));
    if (call.message) overview.append(element('p', 'call-detail-message', call.message));

    const details = element('dl', 'call-detail-grid');
    details.append(
      definition('Caller', call.caller_name),
      definition('Email', call.caller_email || 'Not recorded'),
      definition('Phone', call.caller_number || 'Not recorded'),
      definition('Organisation', call.organisation || 'Not recorded'),
      definition('Entered by', call.created_by_name),
      definition('Follow-up owner', call.assigned_to_name || 'Unassigned'),
      definition('Follow-up due', call.follow_up_at ? formatDate(call.follow_up_at) : 'No due date')
    );
    overview.append(details);

    const workflow = element('aside', `call-workflow-summary${call.action_required ? ' required' : ''}`);
    workflow.append(element('span', '', call.action_required ? '↗' : '✓'));
    const workflowCopy = element('span');
    workflowCopy.append(
      element('strong', '', call.action_required ? 'Action required' : 'No action requested'),
      element('small', '', call.status === 'completed' ? (call.outcome || 'Completed') : (call.follow_up_at ? `Due ${formatDate(call.follow_up_at)}` : 'The call record remains open for notes.'))
    );
    workflow.append(workflowCopy);
    overview.append(workflow);

    const actions = element('section', 'call-detail-actions-panel');
    const actionHeader = document.createElement('header');
    const actionCopy = element('div');
    actionCopy.append(element('span', 'eyebrow', 'CALL ACTIONS'), element('h3', '', 'Choose what you want to do'));
    actionHeader.append(actionCopy, element('small', '', 'Each task opens separately.'));
    const actionGrid = element('div', 'call-detail-action-grid');
    if (call.can_manage) {
      actionGrid.append(
        actionButton('✎', 'Edit recorded details', 'Caller, contact, category, priority and original message', () => openEditDetails(data)),
        actionButton('↗', 'Manage follow-up', `${statusLabel(call.status)} · ${call.assigned_to_name || 'Unassigned'}`, () => openWorkflow(data), 'workflow')
      );
    }
    actionGrid.append(
      ...(!call.deleted_at && call.can_add_note !== false ? [actionButton('+', 'Add a note', 'Record a callback, update or action taken', () => openNote(data), 'note')] : []),
      actionButton('≡', 'View full history', `${data.events.length} timeline ${data.events.length === 1 ? 'entry' : 'entries'}`, () => openHistory(data), 'history')
    );
    actions.append(actionHeader, actionGrid);
    detailBody.append(overview, actions);
  }

  editForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!activeDetailData) return;
    const submit = editForm.querySelector('[type="submit"]');
    submit.disabled = true;
    const values = Object.fromEntries(new FormData(editForm).entries());
    if (values.priority === activeDetailData.call.priority) delete values.priority;
    try {
      const response = await hub.api(`/api/call-log/${activeDetailData.call.id}`, { method: 'POST', body: values });
      refreshOnClose = true;
      activeDetailData = response.data;
      renderDetail(response.data);
      hub.closeDialog(editDialog);
      hub.toast('Call details updated', 'The corrected entry is live and recorded in its timeline.');
    } catch (error) {
      submit.disabled = false;
      hub.toast('Details not saved', error.message, 'error', 5000);
    }
  });

  workflowForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!activeDetailData) return;
    const submit = workflowForm.querySelector('[type="submit"]');
    submit.disabled = true;
    const values = Object.fromEntries(new FormData(workflowForm).entries());
    try {
      const response = await hub.api(`/api/call-log/${activeDetailData.call.id}`, {
        method: 'POST',
        body: {
          ...values,
          assigned_to_user_id: values.assigned_to_user_id || null,
          action_required: workflowForm.elements.action_required.checked,
        },
      });
      refreshOnClose = true;
      activeDetailData = response.data;
      renderDetail(response.data);
      hub.closeDialog(workflowDialog);
      hub.toast('Follow-up updated', 'Ownership, status and priority are now live.');
    } catch (error) {
      submit.disabled = false;
      hub.toast('Workflow not saved', error.message, 'error', 5000);
    }
  });

  noteForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!activeDetailData) return;
    const submit = noteForm.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      const response = await hub.api(`/api/call-log/${activeDetailData.call.id}/notes`, {
        method: 'POST', body: { message: noteForm.elements.message.value },
      });
      refreshOnClose = true;
      activeDetailData = response.data;
      renderDetail(response.data);
      hub.closeDialog(noteDialog);
      hub.toast('Note added', 'It is now part of the permanent call timeline.');
    } catch (error) {
      submit.disabled = false;
      hub.toast('Note not added', error.message, 'error', 5000);
    }
  });

  async function openCall(id, notificationArrival = false) {
    if (!detailDialog || !detailBody) return;
    activeCallId = Number(id);
    activeDetailData = null;
    detailBody.replaceChildren();
    const loading = element('div', 'call-detail-loading');
    loading.append(element('span'), element('strong', '', 'Loading call record'));
    detailBody.append(loading);
    detailDialog.querySelector('[data-call-reference]').textContent = 'CALL RECORD';
    detailDialog.querySelector('[data-call-detail-title]').textContent = 'Call details';
    detailDialog.querySelector('[data-call-detail-subtitle]').textContent = 'Loading the complete call record…';
    hub.showDialog(detailDialog);
    try {
      const response = await hub.api(`/api/call-log/${id}`);
      if (activeCallId === Number(id) && detailDialog.open) {
        renderDetail(response.data);
        if (notificationArrival) hub.highlightNotificationEntry(detailDialog);
      }
    } catch (error) {
      detailBody.replaceChildren();
      const failed = element('div', 'empty-state call-detail-error');
      failed.append(element('span', '', '!'), element('strong', '', 'Call unavailable'), element('p', '', error.message));
      detailBody.append(failed);
    }
  }

  root.addEventListener('click', (event) => {
    const row = event.target.closest('[data-call-row]');
    if (row) openCall(Number(row.dataset.callId));
  });
  detailDialog?.addEventListener('close', () => {
    activeCallId = null;
    activeDetailData = null;
    if (refreshOnClose) {
      refreshOnClose = false;
      window.ERCHubLive?.refresh();
    }
  });

  const notificationId = hub.consumeNotificationArrival('call');
  const hashMatch = window.location.hash.match(/^#call-(\d+)$/);
  if (hashMatch) window.setTimeout(() => openCall(Number(hashMatch[1]), notificationId !== null), 80);
})();
