(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-it-faults]');
  if (!hub || !root) return;

  const reportDialog = document.querySelector('[data-fault-report-dialog]');
  const reportForm = reportDialog?.querySelector('[data-fault-report-form]');
  const occurredAtInput = reportForm?.elements.namedItem('occurred_at');
  const podPicker = reportForm?.querySelector('[data-fault-pods]');
  const allPods = podPicker?.querySelector('[data-fault-all-pods]');
  const podOptions = [...(podPicker?.querySelectorAll('[data-fault-pod]') ?? [])];
  const podCount = podPicker?.querySelector('[data-fault-pod-count]');
  const podHelp = podPicker?.querySelector('[data-fault-pod-help]');
  const podReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const podAnimations = new WeakMap();
  const occurrenceClock = new Intl.DateTimeFormat('en-GB', {
    timeZone: root.dataset.faultTimezone || 'Europe/London', year: 'numeric', month: '2-digit', day: '2-digit',
    hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
  });
  const detailDialog = document.querySelector('[data-fault-detail-dialog]');
  const detailBody = detailDialog?.querySelector('[data-fault-detail]');
  let rows = [...root.querySelectorAll('[data-fault-row]')];
  const search = root.querySelector('[data-fault-search]');
  const statusFilter = root.querySelector('[data-fault-status]');
  const priorityFilter = root.querySelector('[data-fault-priority]');
  const monthInput = root.querySelector('[data-fault-month]');
  const filterEmpty = root.querySelector('[data-fault-filter-empty]');
  const selection = hub.createLogSelection?.(root);
  let activeFaultId = null;
  let refreshListOnClose = false;
  let editingFault = null;
  let reportSaving = false;
  let initialPodSelection = '';
  let podSelectionRequired = true;

  const statusLabel = (value) => ({
    open: 'Open', investigating: 'Investigating', waiting: 'Waiting', resolved: 'Resolved', closed: 'Closed',
  }[value] || value);
  const priorityLabel = (value) => ({ low: 'Low', normal: 'Normal', high: 'High', critical: 'Critical' }[value] || value);

  function element(tag, className = '', text = '') {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== '') node.textContent = text;
    return node;
  }

  function filterRows() {
    const query = (search?.value || '').trim().toLowerCase();
    const status = statusFilter?.value || '';
    const priority = priorityFilter?.value || '';
    let visible = 0;
    rows.forEach((row) => {
      const matches = (!query || (row.dataset.search || '').includes(query))
        && (!status || row.dataset.status === status)
        && (!priority || row.dataset.priority === priority);
      row.hidden = !matches;
      if (matches) visible += 1;
    });
    if (filterEmpty) filterEmpty.hidden = visible !== 0 || rows.length === 0;
    selection?.refresh();
  }

  root.addEventListener('erc:live-rendered', () => {
    rows = [...root.querySelectorAll('[data-fault-row]:not([data-live-exiting])')];
    filterRows();
  });

  search?.addEventListener('input', filterRows);
  statusFilter?.addEventListener('change', filterRows);
  priorityFilter?.addEventListener('change', filterRows);
  monthInput?.addEventListener('change', () => {
    if (!/^\d{4}-\d{2}$/.test(monthInput.value)) return;
    window.location.assign(selection?.monthUrl(monthInput.value) || hub.url(`/tools/it-faults?month=${encodeURIComponent(monthInput.value)}`));
  });

  const selectedPods = () => podOptions.filter(option => option.checked).map(option => option.value);

  function localOccurrenceInput(date) {
    const parts = Object.fromEntries(occurrenceClock.formatToParts(date).map(part => [part.type, part.value]));
    return `${parts.year}-${parts.month}-${parts.day}T${parts.hour}:${parts.minute}`;
  }

  function updatePodPicker() {
    const count = selectedPods().length;
    podCount.textContent = `${count} selected`;
    allPods.checked = podOptions.length > 0 && count === podOptions.length;
    allPods.indeterminate = count > 0 && !allPods.checked;
    podOptions[0]?.setCustomValidity(podSelectionRequired && count === 0 ? 'Select at least one Pod.' : '');
  }

  function animatePodFeedback(target, keyframes) {
    if (podReducedMotion.matches || !target.animate) return;
    podAnimations.get(target)?.cancel();
    podAnimations.set(target, target.animate(keyframes, { duration: 210, easing: 'ease-out' }));
  }

  podPicker?.addEventListener('change', (event) => {
    const option = event.target;
    if (option === allPods) {
      podOptions.forEach(pod => { pod.checked = option.checked; });
    } else if (!podOptions.includes(option)) return;
    updatePodPicker();
    animatePodFeedback(option.nextElementSibling, [
      { transform: 'scale(.94)' },
      { transform: option.checked ? 'scale(1.045)' : 'scale(1)', offset: .65 },
      { transform: 'scale(1)' },
    ]);
    animatePodFeedback(podCount, [{ opacity: .5, transform: 'translateY(3px)' }, { opacity: 1, transform: 'translateY(0)' }]);
  });

  function openReport(fault = null) {
    if (!reportForm || reportSaving) return;
    editingFault = fault;
    reportForm.reset();
    const occurrence = fault ? (fault.occurred_at ? new Date(fault.occurred_at) : null) : new Date();
    occurredAtInput.defaultValue = occurrence ? localOccurrenceInput(occurrence) : '';
    occurredAtInput.value = occurredAtInput.defaultValue;
    occurredAtInput.required = !fault;
    reportForm.querySelectorAll('[data-fault-previous-value]').forEach(option => option.remove());
    for (const name of ['title', 'description', 'category', 'component', 'priority', 'location']) {
      const control = reportForm.elements.namedItem(name);
      const value = fault?.[name] ?? (name === 'priority' ? 'normal' : name === 'category' ? 'Issue' : '');
      if (control instanceof HTMLSelectElement && value && ![...control.options].some(option => option.value === value)) {
        const option = new Option(`${value} (Previous Value)`, value);
        option.dataset.faultPreviousValue = '1';
        control.add(option);
      }
      control.value = value;
    }
    for (const name of ['title', 'description']) {
      reportForm.elements.namedItem(name).required = !fault || Boolean(fault[name]);
    }
    const previousAsset = fault?.asset_name || '';
    const previousPods = previousAsset ? previousAsset.split(',').map(pod => pod.trim()) : [];
    const legacyAsset = previousPods.some(pod => !podOptions.some(option => option.value === pod));
    podOptions.forEach(option => { option.checked = !legacyAsset && previousPods.includes(option.value); });
    initialPodSelection = selectedPods().join(', ');
    podSelectionRequired = !fault || Boolean(previousAsset && !legacyAsset);
    podHelp.textContent = legacyAsset
      ? `Previously recorded: ${previousAsset}. Selecting Pods replaces this value.`
      : podSelectionRequired ? 'Select one or more Pods.' : 'Select any Pods that apply.';
    updatePodPicker();
    reportDialog.querySelector('[data-fault-report-kicker]').textContent = fault ? `EDIT ${fault.reference}` : 'NEW IT ENTRY';
    reportDialog.querySelector('#fault-report-title').textContent = fault ? 'Edit IT Entry' : 'Issue or suggestion?';
    reportDialog.querySelector('[data-fault-report-help]').textContent = fault
      ? 'Update the entry details. The original reporter and full change history are kept.'
      : 'Give enough detail for the team to understand and follow it up.';
    reportDialog.querySelector('[data-fault-report-information]').textContent = fault
      ? 'Your changes will be attributed to you in the IT log history. Do not include passwords.'
      : 'Do not include passwords. Administrators and anyone granted IT management power will be alerted automatically.';
    reportForm.querySelector('[type="submit"]').textContent = fault ? 'Save Changes' : 'Add to IT Log';
    hub.showDialog(reportDialog);
    window.setTimeout(() => { if (reportDialog.open) reportForm.elements.title.focus(); }, 50);
  }
  root.querySelector('[data-new-fault]')?.addEventListener('click', () => openReport());
  reportDialog?.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(reportDialog)));
  reportDialog?.addEventListener('cancel', event => { if (reportSaving) event.preventDefault(); });
  detailDialog?.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(detailDialog)));

  reportForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (reportSaving) return;
    reportSaving = true;
    const editing = editingFault;
    const controls = [...reportForm.querySelectorAll('button'), allPods, ...podOptions].filter(control => !control.disabled);
    const values = Object.fromEntries(new FormData(reportForm).entries());
    const pods = selectedPods().join(', ');
    if (!editing || pods !== initialPodSelection) values.asset_name = allPods.checked ? allPods.value : pods;
    if (editing && values.occurred_at === occurredAtInput.defaultValue) delete values.occurred_at;
    controls.forEach(control => { control.disabled = true; });
    try {
      const response = await hub.api(editing ? `/api/it-faults/${editing.id}` : '/api/it-faults', {
        method: 'POST', body: { ...values, ...(editing ? { revision: editing.revision } : {}) },
      });
      if (editing) {
        refreshListOnClose = true;
        if (activeFaultId === Number(editing.id)) renderDetail(response.data);
        hub.toast('IT Entry Updated', 'Your changes are recorded in the IT log history.');
      } else hub.toast('IT entry added', `${response.fault.reference} has been added to the IT Log.`);
      hub.closeDialog(reportDialog);
      if (!editing) {
        await window.ERCHubLive?.refresh();
        root.querySelector(`#fault-${Number(response.fault.id)}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
      }
    } catch (error) {
      hub.toast(editing ? 'IT Changes Not Saved' : 'IT entry not added', error.message, 'error', 5000);
    } finally {
      reportSaving = false;
      controls.forEach(control => { control.disabled = false; });
    }
  });

  function addMeta(list, label, value) {
    const item = document.createElement('div');
    item.append(element('dt', '', label), element('dd', '', value || '—'));
    list.append(item);
  }

  function buildSelect(name, values, selected, labeler) {
    const select = document.createElement('select');
    select.name = name;
    values.forEach((value) => {
      const option = document.createElement('option');
      option.value = value;
      option.textContent = labeler(value);
      option.selected = value === selected;
      select.append(option);
    });
    return select;
  }

  function renderDetail(data) {
    if (!detailBody || !data?.fault) return;
    const fault = data.fault;
    activeFaultId = Number(fault.id);
    detailDialog.querySelector('[data-fault-reference]').textContent = fault.reference;
    detailDialog.querySelector('[data-fault-detail-title]').textContent = fault.title;
    detailDialog.querySelector('[data-fault-detail-subtitle]').textContent = `Entered by ${fault.reporter_name} · ${fault.source_reported_on ? fault.created_label : hub.formatRelative(fault.created_at)}`;
    detailBody.replaceChildren();

    const overview = element('section', 'fault-detail-overview');
    const labels = element('div', 'fault-detail-labels');
    labels.append(
      element('span', `fault-status status-${fault.status}`, statusLabel(fault.status)),
      element('span', `fault-priority priority-${fault.priority}`, priorityLabel(fault.priority)),
      element('span', `fault-category category-${String(fault.category).toLowerCase()}`, fault.category),
      ...(fault.component ? [element('span', 'fault-category', fault.component)] : []),
    );
    const description = element('p', 'fault-description', fault.description);
    const metadata = element('dl', 'fault-detail-meta');
    addMeta(metadata, 'Entered by', fault.reporter_name);
    addMeta(metadata, 'Component', fault.component || 'Not specified');
    addMeta(metadata, 'Location', fault.location || 'Not supplied');
    addMeta(metadata, 'Device / asset', fault.asset_label || fault.asset_name || 'Not specified');
    if (fault.occurred_label) addMeta(metadata, 'Occurred At', fault.occurred_label);
    if (fault.legacy_category) addMeta(metadata, 'Previous category', fault.legacy_category);
    if (fault.legacy_source_key) addMeta(metadata, 'Source', 'Imported from the IT Issues workbook');
    overview.append(labels, description, metadata);
    detailBody.append(overview);

    if (data.can_manage) {
      const management = element('section', 'fault-management-panel');
      const heading = element('header');
      const headingCopy = element('div');
      headingCopy.append(element('span', 'eyebrow', 'PROGRESS & RESOLUTION'), element('h3', '', 'Manage this entry'));
      const edit = element('button', 'button ghost', 'Edit Entry');
      edit.type = 'button';
      edit.dataset.editFault = String(fault.id);
      edit.addEventListener('click', () => openReport(fault));
      heading.append(headingCopy, element('small', '', 'Changes are written to the permanent activity log.'), edit);
      const form = element('form', 'fault-management-form');
      const grid = element('div', 'form-grid two-columns no-margin');

      const statusField = element('label', '', 'Status');
      statusField.append(buildSelect('status', data.statuses, fault.status, statusLabel));
      const priorityField = element('label', '', 'Priority');
      priorityField.append(buildSelect('priority', data.priorities, fault.priority, priorityLabel));
      grid.append(statusField, priorityField);

      const resolutionField = element('label', 'stacked-field', 'Resolution note');
      const resolution = document.createElement('textarea');
      resolution.name = 'resolution_note';
      resolution.maxLength = 5000;
      resolution.placeholder = 'Required when resolving or closing the entry';
      resolution.value = fault.resolution_note || '';
      resolutionField.append(resolution);
      const actions = element('div', 'fault-management-actions');
      actions.append(element('small', '', 'A resolution note is required for Resolved or Closed.'), element('button', 'button primary', 'Save management update'));
      actions.querySelector('button').type = 'submit';
      form.append(grid, resolutionField, actions);
      management.append(heading, form);
      detailBody.append(management);

      form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const button = form.querySelector('[type="submit"]');
        const values = Object.fromEntries(new FormData(form).entries());
        button.disabled = true;
        try {
          const response = await hub.api(`/api/it-faults/${fault.id}`, {
            method: 'POST',
            body: { ...values, revision: fault.revision },
          });
          refreshListOnClose = true;
          hub.toast('IT entry updated', 'The management record and activity log are up to date.');
          renderDetail(response.data);
        } catch (error) {
          button.disabled = false;
          hub.toast('Update not saved', error.message, 'error', 5000);
        }
      });
    }

    const history = element('section', 'fault-history-section');
    const historyHead = element('header');
    const historyCopy = element('div');
    historyCopy.append(element('span', 'eyebrow', 'COMPLETE ACTIVITY'), element('h3', '', 'IT log history'));
    historyHead.append(historyCopy, element('small', '', `${data.events.length} log ${data.events.length === 1 ? 'entry' : 'entries'}`));
    const timeline = element('div', 'fault-timeline');
    data.events.forEach((event) => {
      const item = element('article', `fault-event event-${event.event_type}`);
      const marker = element('span', 'fault-event-marker', event.event_type === 'comment' ? '“' : (event.event_type === 'resolution' ? '✓' : '·'));
      const copy = element('div');
      const header = document.createElement('header');
      const actor = element('strong', '', event.actor_name);
      const time = element('time', '', hub.formatRelative(event.created_at));
      time.dateTime = event.created_at;
      header.append(actor, time);
      copy.append(header);
      if (event.event_type === 'entry_edited') {
        const changes = element('details');
        changes.append(element('summary', 'text-button', 'Edited Entry Details'), element('p', '', event.message));
        copy.append(changes);
      } else copy.append(element('p', '', event.message));
      if (event.old_value !== null || event.new_value !== null) {
        const formatChange = (value) => {
          if (!value) return 'None';
          if (event.event_type === 'status_changed') return statusLabel(value);
          if (event.event_type === 'priority_changed') return priorityLabel(value);
          return value;
        };
        const change = element('span', 'fault-event-change');
        change.append(element('del', '', formatChange(event.old_value)), element('i', '', '→'), element('ins', '', formatChange(event.new_value)));
        copy.append(change);
      }
      item.append(marker, copy);
      timeline.append(item);
    });
    history.append(historyHead, timeline);
    detailBody.append(history);

    if (fault.deleted_at || data.can_comment === false) return;
    const comment = element('section', 'fault-comment-panel');
    const commentHead = element('div');
    commentHead.append(element('span', 'eyebrow', 'ADD TO THE LOG'), element('h3', '', 'Post a comment'));
    const commentForm = document.createElement('form');
    const textarea = document.createElement('textarea');
    textarea.name = 'message';
    textarea.maxLength = 2000;
    textarea.required = true;
    textarea.placeholder = 'Add an update, question or troubleshooting detail…';
    const submit = element('button', 'button primary', 'Post comment');
    submit.type = 'submit';
    commentForm.append(textarea, submit);
    comment.append(commentHead, commentForm);
    detailBody.append(comment);
    commentForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      submit.disabled = true;
      try {
        const response = await hub.api(`/api/it-faults/${fault.id}/comments`, {
          method: 'POST',
          body: { message: textarea.value },
        });
        refreshListOnClose = true;
        hub.toast('Comment added', 'It is now part of the IT log history.');
        renderDetail(response.data);
      } catch (error) {
        submit.disabled = false;
        hub.toast('Comment not posted', error.message, 'error', 5000);
      }
    });
  }

  async function openFault(id, notificationArrival = false) {
    if (!detailDialog || !detailBody) return;
    activeFaultId = Number(id);
    detailBody.replaceChildren();
    const loading = element('div', 'fault-detail-loading');
    loading.append(element('span'), element('strong', '', 'Loading IT log history'));
    detailBody.append(loading);
    detailDialog.querySelector('[data-fault-reference]').textContent = `IT-${String(id).padStart(5, '0')}`;
    detailDialog.querySelector('[data-fault-detail-title]').textContent = 'Entry details';
    detailDialog.querySelector('[data-fault-detail-subtitle]').textContent = 'Loading the complete IT log…';
    hub.showDialog(detailDialog);
    try {
      const response = await hub.api(`/api/it-faults/${id}`);
      if (activeFaultId === Number(id) && detailDialog.open) {
        renderDetail(response.data);
        if (notificationArrival) hub.highlightNotificationEntry(detailDialog);
      }
    } catch (error) {
      detailBody.replaceChildren();
      const failed = element('div', 'empty-state fault-detail-error');
      failed.append(element('span', '', '!'), element('strong', '', 'Entry unavailable'), element('p', '', error.message));
      detailBody.append(failed);
    }
  }

  root.addEventListener('click', (event) => {
    const row = event.target.closest('[data-fault-row]');
    if (row) openFault(Number(row.dataset.faultId));
  });
  detailDialog?.addEventListener('close', () => {
    activeFaultId = null;
    if (refreshListOnClose) {
      refreshListOnClose = false;
      window.ERCHubLive?.refresh();
    }
  });

  const notificationId = hub.consumeNotificationArrival('fault');
  const hashMatch = window.location.hash.match(/^#fault-(\d+)$/);
  if (hashMatch) window.setTimeout(() => openFault(Number(hashMatch[1]), notificationId !== null), 80);
})();
