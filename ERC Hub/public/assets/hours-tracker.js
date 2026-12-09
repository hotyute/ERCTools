(() => {
  'use strict';
  const hub = window.ERCHub;
  const dialog = document.querySelector('[data-hours-dialog]');
  if (!hub || !dialog) return;

  const liveRoot = document.querySelector('[data-live-module="leave"]');
  const form = dialog.querySelector('[data-hours-form]');
  const loading = dialog.querySelector('[data-hours-loading]');
  const shiftUnitsToggle = dialog.querySelector('[data-hours-shift-units]');
  const myShiftBasis = dialog.querySelector('[data-hours-shift-basis]');
  const colleagueField = dialog.querySelector('[data-hours-colleague-field]');
  const peopleSelect = dialog.querySelector('[data-hours-people]');
  const myEntries = dialog.querySelector('[data-hours-entries]');
  const balances = dialog.querySelector('[data-hours-balances]');
  const reviewList = dialog.querySelector('[data-hours-review-list]');
  const approvalTabs = [...dialog.querySelectorAll('[data-hours-approval-tab]')];
  const approvalPanels = [...dialog.querySelectorAll('[data-hours-approval-panel]')];
  const approvalAudit = dialog.querySelector('[data-hours-approval-audit-list]');
  const approvalStatus = dialog.querySelector('[data-hours-approval-status]');
  const olderApprovals = dialog.querySelector('[data-hours-approval-older]');
  const adjustForm = dialog.querySelector('[data-hours-adjust-form]');
  const auditTabs = [...dialog.querySelectorAll('[data-hours-audit-tab]')];
  const auditPanels = [...dialog.querySelectorAll('[data-hours-audit-panel]')];
  const entryPreview = dialog.querySelector('[data-hours-preview]');
  const adjustPreview = dialog.querySelector('[data-hours-adjust-preview]');
  const updater = hub.createDOMUpdater();
  const balanceViews = [
    { tab: 'all', section: 'current', name: 'Current', scheduled: false, scope: 'company', peopleByScope: { company: [], peers: [] }, scopeQueries: new Map() },
    { tab: 'scheduled', section: 'scheduled', name: 'Scheduled', scheduled: true },
  ].map((view) => ({ ...view,
    container: dialog.querySelector(`[data-hours-${view.tab}-balances]`),
    filter: dialog.querySelector(`[data-hours-${view.tab}-filter]`),
    rows: [], query: '', groups: new Map(), expandedGroups: new Set(),
  })).filter((view) => view.container && view.filter);
  const allBalancesView = balanceViews.find((view) => !view.scheduled);
  const allBalancesContent = dialog.querySelector('[data-hours-all-content]');
  const balanceScopeButtons = [...dialog.querySelectorAll('[data-hours-all-tab]')];
  const popupSize = hub.createSizeTransition(dialog.querySelector('.hours-tracker-shell'));
  const ownId = Number(dialog.dataset.userId);
  const searchTarget = hub.searchTarget?.();
  let activeTab = 'mine';
  let myScope = 'peers';
  let personalData = null;
  const scopeDrafts = new Map();
  const draftFields = ['relationship', 'counterparty_id', 'entry_type', 'hours', 'minutes', 'occurred_on', 'note'];
  const readDraft = () => Object.fromEntries(draftFields.map(name => [name, form.elements[name].value]));
  const initialDraft = readDraft();
  const myContent = dialog.querySelector('[data-hours-mine-content]');
  const scopeButtons = [...dialog.querySelectorAll('[data-hours-mine-tab]')];
  let adminBalances = [];
  const historyGroups = new Map();
  const expandedHistoryGroups = new Set();
  let currentDate = '';
  let currentTimezone = 'Europe/London';
  let canCancelScheduled = false;
  const cancellingEntries = new Set();
  let dateRefreshTimer = null;
  let loadRevision = 0;
  let loadingHours = false;
  let hoursWrites = 0;
  let refreshPending = false;
  let refreshTimer = null;
  let refreshRetry = 1000;
  let approvalRevision = 0;
  let approvalLoading = false;
  let approvalRefreshPending = false;
  let approvalLoadedOlder = false;
  let nextApprovalPage = null;

  const duration = (minutes) => {
    const count = Math.max(0, Number(minutes) || 0);
    return `${Math.floor(count / 60)}h${count % 60 ? ` ${count % 60}m` : ''}`;
  };

  function minutesPerShift(personKey = ownId) {
    const unit = shiftUnitsToggle?.checked ? personalData?.shift_unit_minutes?.[personKey] : null;
    return Number.isInteger(unit) && unit > 0 ? unit : 0;
  }

  function balanceDuration(minutes, personKey) {
    const value = Math.trunc(Number(minutes) || 0);
    const amount = Math.abs(value);
    const unit = minutesPerShift(personKey);
    const sign = value < 0 ? '−' : '';
    if (!unit || amount < unit) return `${sign}${duration(amount)}`;
    const wholeUnits = `${Math.floor(amount / unit)}do`;
    const remainder = amount % unit;
    if (!remainder) return `${sign}${wholeUnits}`;
    const label = `${wholeUnits} + ${remainder < 60 ? `${remainder}m` : duration(remainder)}`;
    return sign ? `−(${label})` : label;
  }

  function shiftBasis(personKey) {
    const unit = minutesPerShift(personKey);
    return unit ? ` · 1do = ${duration(unit)}` : '';
  }

  const dateLabel = (value) => {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(String(value))) return String(value || '');
    const [year, month, day] = value.split('-').map(Number);
    return new Date(year, month - 1, day).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric' });
  };
  const el = (tag, className = '', value = '') => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    if (value) element.textContent = value;
    return element;
  };
  const empty = (message) => el('p', 'hours-tracker-empty', message);
  function party(name, company = false) {
    const node = el('span', 'hours-party');
    const mark = el('span', 'hours-party-icon');
    const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
    svg.setAttribute('viewBox', '0 0 24 24');
    svg.setAttribute('fill', 'none');
    svg.setAttribute('stroke', 'currentColor');
    svg.setAttribute('stroke-width', '1.6');
    svg.setAttribute('aria-hidden', 'true');
    const path = document.createElementNS(svg.namespaceURI, 'path');
    path.setAttribute('d', company ? 'M4 21V5l8-3 8 3v16M2 21h20M9 21v-5h6v5M8 7h2m4 0h2M8 11h2m4 0h2'
      : 'M8 8a4 4 0 1 0 8 0 4 4 0 0 0-8 0ZM4 22v-3a8 8 0 0 1 16 0v3');
    svg.append(path);
    mark.append(svg);
    node.append(mark, el('b', '', name));
    return node;
  }
  function balanceRelationship(item) {
    const incoming = item.direction === 'owed_to_me';
    const amount = balanceDuration(item.minutes);
    const row = el('div', `hours-party-balance ${incoming ? 'hours-balance-incoming' : 'hours-balance-outgoing'}`);
    const flow = el('span', 'hours-owed-flow');
    flow.append(el('small', '', incoming ? 'owes' : 'owe'), el('strong', '', amount), el('i', 'hours-flow-arrow'));
    flow.lastElementChild.setAttribute('aria-hidden', 'true');
    row.append(party(incoming ? item.person : 'You', incoming && item.company), flow,
      party(incoming ? 'You' : item.person, !incoming && item.company));
    row.setAttribute('role', 'img');
    row.setAttribute('aria-label', incoming ? `${item.person} owes you ${amount}` : `You owe ${item.person} ${amount}`);
    return row;
  }
  const balanceRow = (label, minutes, direction = 'owed_to_me', { detail = '', sign = '', scheduledMinutes, personKey } = {}) => {
    const row = el('div', `hours-balance-row ${direction}`);
    const copy = el('span', '', label);
    if (detail) copy.append(el('small', 'hours-balance-detail', detail));
    const signedMinutes = sign === '−' ? -minutes : minutes;
    const amount = el('strong', '', `${sign === '+' ? '+' : ''}${balanceDuration(signedMinutes, personKey)}`);
    appendProjectedBalance(amount, minutes, scheduledMinutes, personKey);
    row.append(copy, amount);
    return row;
  };
  // Ledger entries are signed changes, not a statement of the resulting debt.
  const entryTitle = (item) => `${item.creditor_name} · ${item.debtor_name || 'Company'}`;
  const hoursTypes = {
    earned: { label: 'Hours added', direction: 1, short: 'Added' },
    repaid: { label: 'Hours used / repaid', direction: -1, short: 'Used / repaid' },
    adjust_add: { label: 'Correction · hours added', direction: 1, short: 'Added' },
    adjust_remove: { label: 'Correction · hours deducted', direction: -1, short: 'Deducted' },
    rota_do: { label: 'DO · hours used on the Rota', direction: -1, short: 'Hours used' },
    rota_off: { label: 'OFF shift · hours deducted', direction: -1, short: 'Deducted' },
    rota_extra: { label: 'Extra duty · hours added', direction: 1, short: 'Added' },
    rota_ss_add: { label: 'Shift swap · hours added', direction: 1, short: 'Added' },
    rota_ss_deduct: { label: 'Shift swap · hours deducted', direction: -1, short: 'Deducted' },
    rota_cs_add: { label: 'Pattern change (CS) · hours added', direction: 1, short: 'Added' },
    rota_cs_deduct: { label: 'Pattern change (CS) · hours deducted', direction: -1, short: 'Deducted' },
    rota_shift_plus: { label: 'Rota shift · hours added', direction: 1, short: 'Added' },
    rota_shift_minus: { label: 'Rota shift · hours deducted', direction: -1, short: 'Deducted' },
  };
  const typeLabel = (item) => hoursTypes[item.entry_type]?.label || 'Tracked hours';
  const hoursDirection = (item) => hoursTypes[item.entry_type]?.direction || 0;
  const changeClass = (item) => hoursDirection(item) > 0 ? 'hours-addition' : hoursDirection(item) < 0 ? 'hours-reduction' : 'hours-neutral';
  const signedDuration = (minutes, direction) => `${direction > 0 ? '+' : direction < 0 ? '−' : ''}${duration(minutes)}`;
  function appendProjectedBalance(amount, currentMinutes, scheduledMinutes, personKey) {
    if (scheduledMinutes === undefined) return '';
    const projected = balanceDuration(currentMinutes + scheduledMinutes, personKey);
    amount.append(' ', el('span', 'hours-projected-amount', `→ [${projected}]`));
    return projected;
  }
  const counterparty = (item) => Number(item.debtor_user_id) === ownId ? 'you' : item.debtor_name || 'Company';
  const entryEffect = (item) => {
    const person = Number(item.creditor_user_id) === ownId ? 'you' : item.creditor_name;
    if (item.entry_type === 'earned') return `${Number(item.debtor_user_id) === ownId ? 'You owe' : `${item.debtor_name || 'Company'} owes`} ${person} ${duration(item.minutes)} more.`;
    if (item.entry_type === 'repaid') return Number(item.debtor_user_id) === ownId
      ? `You repay ${duration(item.minutes)} to ${person}. This reduces the time you owe.`
      : `${Number(item.creditor_user_id) === ownId ? 'You take' : `${person} takes`} ${duration(item.minutes)} back from ${item.debtor_name || 'Company'}. This reduces hours owed.`;
    return `${hoursDirection(item) > 0 ? 'Adds' : 'Deducts'} ${duration(item.minutes)} ${hoursDirection(item) > 0 ? 'to' : 'from'} ${Number(item.creditor_user_id) === ownId ? 'your' : `${item.creditor_name}’s`} balance with ${counterparty(item)}.`;
  };
  const awaitingReplyMessage = 'These hours are on hold until the Rota shift is confirmed.';
  const entryStatus = (item) => item.awaiting_reply && item.status === 'approved' ? 'Awaiting shift reply'
    : item.is_scheduled ? 'Scheduled · not counted yet' : ({
    approved: 'Approved · counted', pending: 'Awaiting approval', declined: 'Declined · not counted',
    withdrawn: 'Withdrawn · not counted', cancelled: 'Cancelled · not counted',
  }[item.status] || item.status);
  function changeAmount(item) {
    const amount = el('div', `hours-entry-change ${changeClass(item)}`);
    amount.append(el('b', 'hours-entry-duration', signedDuration(item.minutes, hoursDirection(item))),
      el('small', '', hoursTypes[item.entry_type]?.short || 'Change'));
    return amount;
  }
  const timeLabel = (value, timezone = currentTimezone) => new Date(value).toLocaleString('en-GB', {
    timeZone: timezone, day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
  });

  function scheduledCancelButton(item, scheduled = item.is_scheduled) {
    if (!canCancelScheduled || !scheduled || (currentDate && item.occurred_on <= currentDate)) return null;
    const button = el('button', 'button ghost small hours-scheduled-cancel', 'Cancel');
    button.type = 'button';
    button.dataset.hoursCancel = String(item.id);
    button.dataset.hoursCancelDescription = `${entryTitle(item)}: ${typeLabel(item)} (${duration(item.minutes)}), effective ${dateLabel(item.occurred_on)}.`;
    button.setAttribute('aria-label', `Cancel scheduled hours for ${entryTitle(item)} on ${dateLabel(item.occurred_on)}`);
    button.disabled = cancellingEntries.has(String(item.id));
    return button;
  }

  function trackerSection(className, bodyId, key, expandedKeys, expanded = expandedKeys.has(key)) {
    const details = el('details', className);
    details.open = expanded;
    const summary = el('summary');
    const copy = el('span');
    const name = el('strong');
    const count = el('small');
    const total = el('b');
    copy.append(name, count);
    const chevron = el('i', 'ui-chevron');
    chevron.setAttribute('aria-hidden', 'true');
    summary.append(copy, total, chevron);
    const body = el('div', `${className}-body`);
    body.id = bodyId;
    details.append(summary, body);
    const disclosure = hub.createDisclosure(details, { body, onChange: (expanded) => {
      if (expanded) expandedKeys.add(key);
      else expandedKeys.delete(key);
    } });
    return { details, summary, body, disclosure, name, count, total };
  }

  function selectTab(tab, { animate = false } = {}) {
    const nextTab = [...dialog.querySelectorAll('[data-hours-tab]')].some((button) => button.dataset.hoursTab === tab && !button.hidden)
      ? tab : 'mine';
    const returningToAudit = nextTab === 'review' && activeTab !== nextTab
      && approvalTabs.some(button => button.dataset.hoursApprovalTab === 'audit' && button.getAttribute('aria-selected') === 'true');
    const animateChange = animate && nextTab !== activeTab && dialog.open && loading.hidden;
    popupSize.change(() => {
      activeTab = nextTab;
      dialog.querySelectorAll('[data-hours-tab]').forEach((button) => {
        const selected = button.dataset.hoursTab === activeTab;
        button.classList.toggle('is-active', selected);
        button.setAttribute('aria-selected', String(selected));
      });
      dialog.querySelectorAll('[data-hours-panel]').forEach((panel) => {
        panel.hidden = panel.dataset.hoursPanel !== activeTab || !loading.hidden;
      });
    }, { animate: animateChange });
    dialog.querySelectorAll('[data-hours-panel]').forEach(panel => panel.getAnimations().forEach(animation => animation.cancel()));
    if (animateChange && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
      dialog.querySelector(`[data-hours-panel="${activeTab}"]`).animate([
        { opacity: .35, transform: 'translateY(5px)' }, { opacity: 1, transform: 'translateY(0)' },
      ], { duration: 180, easing: 'ease-out' });
    }
    if (returningToAudit) void refreshApprovalAudit();
  }

  function hoursCard(className) {
    const card = el('article', `hours-entry-card ${className}`);
    const top = el('div', 'hours-entry-top');
    const copy = el('div');
    const foot = el('div', 'hours-entry-foot');
    top.append(copy);
    card.append(top);
    return { card, top, copy, foot };
  }

  function renderApprovalRotaPicker(item) {
    const control = el('div', 'hours-review-rota-control');
    const toggleLabel = el('label', 'hours-review-rota-toggle');
    const enabled = el('input');
    enabled.type = 'checkbox';
    enabled.dataset.hoursRotaEnabled = '';
    toggleLabel.append(enabled, 'Link to Rota shift');
    const picker = el('details', 'hours-review-rota');
    picker.id = `hours-review-rota-${item.id}`;
    picker.hidden = true;
    enabled.setAttribute('aria-controls', picker.id);
    const summary = el('summary', '', 'Rota shift details');
    const fields = el('div', 'hours-review-rota-fields');
    const dateField = el('label', '', 'Shift date');
    const date = el('input');
    date.type = 'date';
    date.value = item.occurred_on;
    date.dataset.hoursRotaDate = '';
    dateField.append(date);
    const shiftLabel = el('label', '', 'Shift');
    const shift = el('select');
    shift.dataset.hoursRotaShift = '';
    shift.disabled = true;
    shiftLabel.append(shift);
    const hoursLabel = el('label', '', 'Hours type');
    const hoursType = el('select');
    hoursType.dataset.hoursRotaKind = '';
    hoursLabel.hidden = true;
    hoursLabel.append(hoursType);
    const status = el('small', 'hours-review-rota-status');
    status.setAttribute('role', 'status');
    fields.append(dateField, shiftLabel, hoursLabel, status);
    picker.append(summary, fields);

    let requestedDate = null;
    let sequence = 0;
    const shiftsById = new Map();
    const setChoices = (select, choices, prompt) => {
      select.disabled = choices.length === 0;
      if (choices.length > 1) {
        const placeholder = new Option(prompt, '', true, true);
        placeholder.disabled = true;
        select.replaceChildren(placeholder, ...choices);
      } else {
        select.replaceChildren(...choices);
      }
    };
    const updateSummary = () => {
      const choice = hoursType.value ? ` · ${hoursType.selectedOptions[0].textContent}` : '';
      summary.textContent = shift.value ? `Rota shift · ${dateLabel(date.value)} · ${shift.selectedOptions[0].textContent}${choice}` : 'Rota shift details';
    };
    const updateHoursTypes = () => {
      const allowed = shiftsById.get(shift.value)?.hours_types ?? [];
      setChoices(hoursType, allowed.map(({ label, kind }) => new Option(label, kind)), 'Choose an hours type');
      hoursLabel.hidden = allowed.length === 0;
      updateSummary();
    };
    async function loadShifts() {
      if (!enabled.checked) return;
      const chosenDate = date.value;
      if (chosenDate === requestedDate) return;
      requestedDate = chosenDate;
      const request = ++sequence;
      shiftsById.clear();
      shift.replaceChildren();
      shift.disabled = true;
      updateHoursTypes();
      status.textContent = chosenDate ? 'Loading shifts…' : 'Choose a shift date.';
      if (!chosenDate) return;
      try {
        const { shifts } = await hub.api(`/api/leave/hours/${item.id}/rota-shifts?date=${encodeURIComponent(chosenDate)}`);
        if (request !== sequence || !picker.isConnected) return;
        shifts.forEach(option => shiftsById.set(String(option.id), option));
        setChoices(shift, shifts.map(option => new Option(`${option.display_name} · ${option.display_code}`, String(option.id))), 'Choose a shift');
        updateHoursTypes();
        status.textContent = shifts.length ? '' : 'No saved shifts for the people on this request.';
      } catch (error) {
        if (request !== sequence || !picker.isConnected) return;
        requestedDate = null;
        status.textContent = error.message;
      }
    }
    enabled.addEventListener('change', () => {
      picker.hidden = !enabled.checked;
      picker.open = enabled.checked;
    });
    picker.addEventListener('toggle', () => { if (picker.open) void loadShifts(); });
    date.addEventListener('change', loadShifts);
    shift.addEventListener('change', updateHoursTypes);
    hoursType.addEventListener('change', updateSummary);
    control.append(toggleLabel, picker);
    return control;
  }

  function renderEntry(item, review = false) {
    const state = item.awaiting_reply ? 'pending' : item.is_scheduled ? 'scheduled' : item.status;
    const { card, top, copy, foot } = hoursCard(`${state}${item.entry_type.startsWith('adjust_') ? ' adjustment' : ''}`);
    card.dataset.hoursEntryId = String(item.id);
    card.dataset.liveKey = `hours:${item.id}`;
    card.dataset.hoursEffectiveOn = item.occurred_on;
    card.dataset.hoursAwaitingReply = String(Boolean(item.awaiting_reply));
    card.dataset.hoursDirection = String(hoursDirection(item));
    card.dataset.hoursImpact = entryEffect(item);
    const participants = el('div', 'hours-entry-parties');
    participants.append(party(Number(item.creditor_user_id) === ownId ? 'You' : item.creditor_name),
      el('small', '', 'with'), party(Number(item.debtor_user_id) === ownId ? 'You' : item.debtor_name || 'Company', item.debtor_user_id === null));
    copy.append(el('span', `hours-entry-kind ${changeClass(item)}`, typeLabel(item)), participants);
    top.append(changeAmount(item));
    card.append(el('p', 'hours-entry-effect', entryEffect(item)));
    card.append(el('p', 'hours-entry-note', item.note));
    const timing = item.awaiting_reply ? `Rota date ${dateLabel(item.occurred_on)} · ${awaitingReplyMessage}`
      : item.is_scheduled ? `Effective ${dateLabel(item.occurred_on)} · current balances are unchanged until then.`
      : item.status === 'pending' ? `Effective ${dateLabel(item.occurred_on)} if approved · not included in the current balance.`
      : `Effective ${dateLabel(item.occurred_on)}`;
    card.append(el('small', 'hours-entry-timing', timing));
    foot.append(el('span', `hours-entry-status ${state}`, entryStatus(item)));
    foot.append(el('small', '', `Submitted by ${item.submitter_name}`));
    if (item.review_note) foot.append(el('small', 'hours-review-note', `Reviewer: ${item.review_note}`));
    if (item.cancelled_at) foot.append(el('small', 'hours-review-note',
      `Cancelled by ${item.cancelled_by_name || 'Administrator'} · ${timeLabel(item.cancelled_at)}`));
    const cancel = !review && item.status === 'approved' ? scheduledCancelButton(item) : null;
    if (cancel) foot.append(cancel);
    if (!review && item.status === 'pending' && !item.entry_type.startsWith('rota_') && item.submitted_by_user_id === ownId) {
      const withdraw = el('button', 'text-button danger-text', 'Withdraw');
      withdraw.type = 'button';
      withdraw.dataset.hoursWithdraw = String(item.id);
      foot.append(withdraw);
    }
    card.append(foot);
    if (review) {
      if (personalData?.can_link_rota && ['earned', 'repaid'].includes(item.entry_type)) {
        card.append(renderApprovalRotaPicker(item));
      }
      const controls = el('div', 'hours-review-controls');
      const note = el('input');
      note.type = 'text';
      note.maxLength = 1000;
      note.placeholder = 'Review note (required to decline)';
      note.setAttribute('aria-label', 'Review note');
      note.dataset.hoursReviewNote = '';
      controls.append(note);
      for (const [decision, label, style] of [['approved', hoursDirection(item) < 0 ? 'Approve deduction' : 'Approve addition', 'button primary small'], ['declined', 'Decline', 'button ghost small']]) {
        const button = el('button', style, label);
        button.type = 'button';
        button.dataset.hoursDecision = decision;
        controls.append(button);
      }
      card.append(controls);
    }
    return card;
  }

  function renderHoursAudit(event, timezone) {
    let card;
    if (event.source === 'cancellation') {
      const item = event.entry;
      const parts = hoursCard('cancelled');
      card = parts.card;
      parts.copy.append(el('strong', '', 'Scheduled hours cancelled'), el('small', '',
        `${entryTitle(item)} · ${typeLabel(item)} · effective ${dateLabel(item.occurred_on)}`));
      parts.top.append(changeAmount(item));
      card.append(el('p', 'hours-entry-effect', 'Cancelled before taking effect. No hours were added or deducted.'));
      parts.foot.append(el('span', 'hours-entry-status cancelled', 'Cancelled'), el('small', '',
        `By ${item.cancelled_by_name || 'Administrator'}`));
      card.append(parts.foot);
    } else if (event.source === 'adjustment') card = renderEntry(event.entry);
    else {
      const parts = hoursCard('rota-hours-audit');
      card = parts.card;
      card.dataset.hoursDirection = event.action === 'rota_hours_credited' ? '1' : event.action === 'rota_hours_deducted' ? '-1' : '0';
      const title = { rota_hours_credited: 'Tracked hours increased', rota_hours_deducted: 'Tracked hours deducted',
        rota_hours_cancelled: 'Tracked hours removed / replaced' }[event.action] || 'Tracked hours changed';
      parts.copy.append(el('strong', '', title), el('small', '', `Rota · effective ${dateLabel(event.occurred_on)}`));
      // Match the logged amount, stopping before the original note on removals.
      const amountPattern = event.action === 'rota_hours_cancelled'
        ? /^([^·]*\()(\d+) minutes?(?=\)(?: · |$))/
        : /(: )(\d+) minutes?(?= (?:approved|submitted for approval)$)/;
      const summary = (event.summary ?? '').replace(amountPattern, (_, prefix, minutes) => `${prefix}${duration(minutes)}`);
      card.append(el('p', 'hours-entry-note', summary));
      parts.foot.append(el('span', 'hours-entry-status', 'Rota'), el('small', '', `By ${event.actor_username || 'Rota manager'}`));
      card.append(parts.foot);
    }
    card.dataset.hoursAuditKey = event.key;
    card.dataset.liveKey = `hours-audit:${event.key}`;
    const recorded = new Date(event.recorded_at);
    if (Number.isFinite(recorded.getTime())) {
      const time = el('time', '', `Recorded ${timeLabel(event.recorded_at, timezone || 'Europe/London')}`);
      time.dateTime = event.recorded_at;
      card.querySelector('.hours-entry-foot').append(time);
    }
    return card;
  }

  function renderApproval(item) {
    const row = el('article', 'hours-approval-row');
    row.dataset.hoursApprovalId = String(item.id);
    row.dataset.liveKey = `approval:${item.id}`;
    row.tabIndex = -1;
    const entry = el('div', 'hours-approval-entry');
    entry.append(el('strong', '', entryTitle(item)), el('small', '',
      `${typeLabel(item)} · ${item.awaiting_reply ? 'Rota date' : 'Effective'} ${dateLabel(item.occurred_on)}`));
    if (item.rota_shift) {
      const { shift_date, staff_id, display_code, hours_label } = item.rota_shift;
      const link = el('a', 'hours-approval-rota-link', ['Rota', dateLabel(shift_date), display_code, hours_label].filter(Boolean).join(' · '));
      const params = new URLSearchParams({ month: shift_date.slice(0, 7), focus_date: shift_date, focus_staff: staff_id });
      link.href = hub.url(`/rota?${params}`);
      entry.append(link);
    }
    const result = el('div', 'hours-approval-result');
    const label = item.decision === 'approved' ? 'Approved' : 'Declined';
    result.append(el('b', changeClass(item), signedDuration(item.minutes, hoursDirection(item))), el('span', `hours-entry-status ${item.decision}`, label));
    const review = el('div', 'hours-approval-review');
    const time = el('time', '', timeLabel(item.reviewed_at));
    time.dateTime = item.reviewed_at;
    review.append(el('strong', '', item.reviewer_name ? `Reviewed by ${item.reviewer_name}` : 'Reviewer unavailable'), time);
    if (item.awaiting_reply) review.append(el('span', 'hours-entry-status pending', 'Awaiting shift reply'));
    if (item.status === 'cancelled' || item.status === 'withdrawn') {
      review.append(el('span', `hours-entry-status ${item.status}`, item.status === 'cancelled' ? 'Cancelled Later' : 'Withdrawn Later'));
    }
    const notes = el('details', 'hours-approval-notes');
    const summary = el('summary', '', item.review_note ? 'Review Note and Details' : 'Entry Details');
    notes.append(summary, el('small', '', `Submitted by ${item.submitter_name} · Entry #${item.id}`));
    if (item.review_note) notes.append(el('p', 'hours-entry-note', `Review note: ${item.review_note}`));
    if (item.note) notes.append(el('p', 'hours-entry-note', `Entry note: ${item.note}`));
    row.append(entry, result, review, notes);
    return row;
  }

  function selectApprovalTab(tab) {
    for (const button of approvalTabs) {
      const selected = tab === button.dataset.hoursApprovalTab;
      button.setAttribute('aria-selected', String(selected));
      button.tabIndex = selected ? 0 : -1;
    }
    for (const panel of approvalPanels) panel.hidden = panel.dataset.hoursApprovalPanel !== tab;
    if (tab === 'audit') void refreshApprovalAudit();
  }

  function refreshApprovalAudit() {
    if (!dialog.open || activeTab !== 'review' || !approvalAudit || approvalAudit.closest('[hidden]')) return true;
    if (approvalLoading) {
      approvalRefreshPending = true;
      return true;
    }
    return loadApprovalAudit(null, approvalAudit.childElementCount > 0);
  }

  async function loadApprovalAudit(before = null, background = false) {
    if (approvalLoading) return;
    const revision = ++approvalRevision;
    approvalLoading = true;
    olderApprovals.disabled = true;
    if (!background) {
      olderApprovals.hidden = before === null;
      approvalStatus.textContent = 'Loading approval decisions…';
      approvalStatus.hidden = false;
    }
    try {
      let previousLast = null;
      if (background) {
        previousLast = approvalLoadedOlder ? approvalAudit.lastElementChild
          : [...approvalAudit.querySelectorAll('details[open]')].at(-1)?.closest('[data-hours-approval-id]');
      }
      const lastTime = previousLast?.querySelector('time')?.dateTime;
      const lastId = Number(previousLast?.dataset.hoursApprovalId);
      const entries = [];
      let cursor = before;
      // Keep the decisions the reviewer has already loaded, including any
      // whose later cancellation or withdrawal has changed.
      do {
        const { data } = await hub.api('/api/leave/hours/approval-audit' + (cursor === null ? '' : `?before=${cursor}`));
        if (revision !== approvalRevision || !dialog.open) return;
        const lastSeen = lastTime ? data.entries.findIndex(entry => entry.reviewed_at < lastTime
          || (entry.reviewed_at === lastTime && entry.id <= lastId)) : -1;
        if (lastSeen >= 0) {
          const kept = cursor === null ? data.entries : data.entries.slice(0, lastSeen + 1);
          entries.push(...kept);
          cursor = kept.length < data.entries.length ? kept.at(-1).id : data.next_before;
          break;
        }
        entries.push(...data.entries);
        cursor = data.next_before;
      } while (lastTime && cursor !== null);
      const rows = entries.map(renderApproval);
      if (before === null) updater.children(approvalAudit, rows);
      else {
        approvalAudit.append(...rows);
        approvalLoadedOlder = true;
      }
      nextApprovalPage = cursor;
      approvalStatus.textContent = 'No approval decisions recorded yet.';
      approvalStatus.hidden = approvalAudit.childElementCount > 0;
      olderApprovals.hidden = nextApprovalPage === null;
      if (before !== null && rows.length && activeTab === 'review' && !approvalAudit.closest('[hidden]')) {
        rows[0].scrollIntoView({ block: 'nearest' });
        rows[0].focus({ preventScroll: true });
      }
      return true;
    } catch (error) {
      if (revision !== approvalRevision || !dialog.open) return;
      if (!background) {
        approvalStatus.textContent = `Could not load the approval audit. ${error.message}`;
        olderApprovals.hidden = nextApprovalPage === null;
      }
      return false;
    } finally {
      if (revision === approvalRevision) {
        approvalLoading = false;
        olderApprovals.disabled = false;
        if (approvalRefreshPending) {
          approvalRefreshPending = false;
          queueRefresh();
        }
      }
    }
  }

  function bindSubtabs(buttons, activate) {
    for (const button of buttons) button.addEventListener('click', () => activate(button));
    buttons[0]?.closest('[role="tablist"]').addEventListener('keydown', event => {
      if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
      event.preventDefault();
      const selected = buttons.findIndex(button => button.getAttribute('aria-selected') === 'true');
      const offset = event.key === 'ArrowRight' ? 1 : buttons.length - 1;
      const next = event.key === 'Home' ? buttons[0] : event.key === 'End' ? buttons.at(-1) : buttons[(selected + offset) % buttons.length];
      activate(next);
      next.focus({ preventScroll: true });
    });
  }

  function setSelectedSubtab(buttons, content, selectedId) {
    for (const button of buttons) {
      const selected = button.id === selectedId;
      button.setAttribute('aria-selected', String(selected));
      button.tabIndex = selected ? 0 : -1;
    }
    content.setAttribute('aria-labelledby', selectedId);
  }

  function animateSubtab(content, animate) {
    content.getAnimations().forEach(animation => animation.cancel());
    if (animate && !matchMedia('(prefers-reduced-motion: reduce)').matches) content.animate([
      { opacity: .35, transform: 'translateY(4px)' }, { opacity: 1, transform: 'translateY(0)' },
    ], { duration: 180, easing: 'ease-out' });
  }

  function renderHistory(entries) {
    const scopedKey = key => `${myScope}:${key}`;
    const years = new Map();
    // Effective dates determine the period, including future scheduled entries.
    const ordered = [...entries].sort((a, b) => String(b.occurred_on || '').localeCompare(String(a.occurred_on || ''))
      || Number(b.id) - Number(a.id));
    ordered.forEach((item) => {
      const dated = /^\d{4}-(0[1-9]|1[0-2])-\d{2}$/.test(String(item.occurred_on));
      const year = dated ? item.occurred_on.slice(0, 4) : 'undated';
      const month = dated ? item.occurred_on.slice(0, 7) : 'undated';
      if (!years.has(year)) years.set(year, { months: new Map(), count: 0 });
      const group = years.get(year);
      if (!group.months.has(month)) group.months.set(month, []);
      group.months.get(month).push(item);
      group.count++;
    });
    const visible = new Set([...years].flatMap(([year, group]) => [scopedKey(`year-${year}`), ...[...group.months.keys()].map((month) => scopedKey(`month-${month}`))]));
    historyGroups.forEach((record, key) => {
      if (!visible.has(key)) {
        record.disclosure.destroy();
        record.details.remove();
        historyGroups.delete(key);
      }
    });
    myEntries.querySelector(':scope > .hours-tracker-empty')?.remove();
    const historySection = (key, label, isYear, container, index) => {
      let record = historyGroups.get(key);
      if (!record) {
        record = trackerSection('hours-all-person', `hours-history-body-${key.replace(':','-')}`, key, expandedHistoryGroups);
        record.details.dataset[isYear ? 'hoursHistoryYear' : 'hoursHistoryMonth'] = key.slice(key.indexOf('-') + 1);
        // Padding belongs to the inner list, not the animated disclosure body.
        record.list = el('div', isYear ? 'hours-all-section-grid' : 'hours-history-entry-list');
        record.body.append(record.list);
        record.count.hidden = !isYear;
        historyGroups.set(key, record);
      }
      record.name.textContent = label;
      if (container.children[index] !== record.details) container.insertBefore(record.details, container.children[index] || null);
      return record;
    };
    [...years].forEach(([year, group], yearIndex) => {
      const record = historySection(scopedKey(`year-${year}`), year === 'undated' ? 'Undated' : year, true, myEntries, yearIndex);
      record.count.textContent = `${group.months.size} ${group.months.size === 1 ? 'month' : 'months'}`;
      record.total.textContent = `${group.count} ${group.count === 1 ? 'entry' : 'entries'}`;
      [...group.months].forEach(([month, items], monthIndex) => {
        const label = month === 'undated' ? 'Date not recorded'
          : new Date(Number(year), Number(month.slice(5, 7)) - 1, 1).toLocaleDateString('en-GB', { month: 'long' });
        const monthRecord = historySection(scopedKey(`month-${month}`), label, false, record.list, monthIndex);
        monthRecord.total.textContent = `${items.length} ${items.length === 1 ? 'entry' : 'entries'}`;
        updater.children(monthRecord.list, items.map((item) => renderEntry(item)));
      });
    });
    if (!years.size) myEntries.append(empty(myScope === 'company' ? 'No company entries recorded yet.' : 'No peer entries recorded yet.'));
  }

  function renderMyHours() {
    const company = myScope === 'company';
    setSelectedSubtab(scopeButtons, myContent, `hours-${myScope}-tab`);
    dialog.querySelector('[data-hours-balances-title]').textContent = company ? 'Your Company Balance' : 'Your Peer Balances';
    dialog.querySelector('[data-hours-entries-title]').textContent = company ? 'Company Entries' : 'Peer Entries';
    dialog.querySelector('.hours-summary-credit .compact-stat-detail').textContent = company ? 'Time the company still owes you' : 'Time your colleagues still owe you';
    dialog.querySelector('.hours-summary-debt .compact-stat-detail').textContent = company ? 'Time you still owe the company' : 'Time you still owe colleagues';
    const example = dialog.querySelector('.hours-guide-example');
    example.querySelector(':scope > strong').textContent = `Example: taking time back from ${company ? 'the company' : 'a colleague'}`;
    const steps = example.querySelectorAll('div > span');
    steps[0].firstChild.textContent = `${company ? 'Company' : 'A colleague'} owes you `;
    steps[2].firstChild.textContent = `${company ? 'Company' : 'Your colleague'} still owes you `;
    if (!personalData) return;
    renderMyBalances();
    // Null is the stored company relationship, including debts reversed by a
    // deduction. Display names never determine which tab an entry belongs in.
    renderHistory(personalData.entries.filter(item => (item.debtor_user_id === null) === company));
  }

  function renderMyBalances() {
    const company = myScope === 'company';
    const rows = personalData.balances.filter(item => Boolean(item.company) === company);
    const total = direction => rows.reduce((minutes, item) => minutes + (item.direction === direction ? Number(item.minutes) : 0), 0);
    hub.updateStatValues(dialog.querySelector('.hours-tracker-overview'), {
      owed_to_me: balanceDuration(total('owed_to_me')), i_owe: balanceDuration(total('i_owe')),
    });
    if (myShiftBasis) myShiftBasis.textContent = shiftBasis();
    balances.replaceChildren(...(rows.length ? rows.map(balanceRelationship)
      : [empty(company ? 'No approved hours owed between you and the company.' : 'No approved hours owed between you and colleagues.')]));
  }

  function renderFormattedBalances() {
    if (!personalData) return;
    renderMyBalances();
    balanceViews.forEach(renderBalanceView);
    if (adjustForm) syncCurrentBalance();
  }

  function selectMyScope(scope, { animate = false } = {}) {
    if (!['peers', 'company'].includes(scope) || scope === myScope) return;
    scopeDrafts.set(myScope, readDraft());
    const animateChange = animate && dialog.open && loading.hidden;
    popupSize.change(() => {
      myScope = scope;
      const draft = scopeDrafts.get(scope) || { ...initialDraft, occurred_on: currentDate || initialDraft.occurred_on,
        relationship: scope === 'company' ? 'company_owes_me' : 'colleague_owes_me' };
      for (const name of draftFields) form.elements[name].value = draft[name];
      syncColleagueField();
      renderMyHours();
    }, { animate: animateChange });
    animateSubtab(myContent, animateChange);
  }

  function selectBalanceScope(button) {
    const view = allBalancesView;
    const scope = button.dataset.hoursAllTab;
    if (scope === view.scope) return;
    view.scopeQueries.set(view.scope, view.filter.value);
    const animate = dialog.open && activeTab === view.tab && loading.hidden;
    popupSize.change(() => {
      view.scope = scope;
      view.filter.value = view.scopeQueries.get(scope) || '';
      setSelectedSubtab(balanceScopeButtons, allBalancesContent, button.id);
      renderBalanceView(view);
    }, { animate });
    animateSubtab(allBalancesContent, animate);
  }

  function selectAuditScope(button, { animate = false } = {}) {
    if (button.getAttribute('aria-selected') === 'true') return;
    const panel = auditPanels.find(item => item.dataset.hoursAuditPanel === button.dataset.hoursAuditTab);
    const transition = animate && dialog.open && activeTab === 'audit' && loading.hidden;
    popupSize.change(() => {
      setSelectedSubtab(auditTabs, panel, button.id);
      auditPanels.forEach(item => { item.hidden = item !== panel; });
    }, { animate: transition });
    animateSubtab(panel, transition);
  }

  function renderAudit(data) {
    if (!auditPanels.length) return;
    const rows = { tracker: [], rota: [] };
    const events = data.audit_trail ?? data.adjustments.map(entry => ({ key: `adjustment:${entry.id}`, source: 'adjustment', entry }));
    for (const event of events) {
      rows[event.source === 'rota' ? 'rota' : 'tracker'].push(renderHoursAudit(event, data.timezone));
    }
    for (const panel of auditPanels) {
      const scope = panel.dataset.hoursAuditPanel;
      const message = scope === 'rota' ? 'No tracked-hours activity from the Rota yet.' : 'No audit activity from the Hours Tracker yet.';
      updater.children(panel, rows[scope].length ? rows[scope] : [empty(message)]);
    }
  }

  function renderPeopleOptions(select, people, placeholder) {
    const options = select.options;
    if (options.length === people.length + 1 && people.every((person, index) =>
      options[index + 1].value === String(person.id) && options[index + 1].text === person.name)) return;
    const priorValue = select.value;
    select.replaceChildren(new Option(placeholder, ''), ...people.map(person => new Option(person.name, String(person.id))));
    if (people.some(person => String(person.id) === priorValue)) select.value = priorValue;
  }

  function render(data) {
    const previousTab = activeTab;
    const wasLoading = !loading.hidden;
    currentDate = data.today || currentDate;
    currentTimezone = data.timezone || currentTimezone;
    canCancelScheduled = data.can_review === true;
    personalData = data;
    renderPeopleOptions(peopleSelect, data.people, 'Choose a person');

    renderMyHours();

    if (reviewList) {
      const cards = data.review.length ? data.review.map(item => renderEntry(item, true)) : [empty('No hours entries need approval.')];
      if (data.review_count > data.review.length) {
        cards.push(empty(`Showing the oldest ${data.review.length} of ${data.review_count} pending entries. Review these to reveal the next ones.`));
      }
      updater.children(reviewList, cards);
    }
    const reviewCount = reviewList && data.can_review !== false ? Math.max(0, Number(data.review_count) || 0) : 0;
    hub.updateHoursReviewBadges(reviewCount);
    if (adjustForm) {
      renderPeopleOptions(adjustForm.elements.creditor_user_id, data.all_people, 'Choose a person');
      renderPeopleOptions(adjustForm.elements.debtor_user_id, data.all_people, 'Company');
      adminBalances = data.admin_balances;
      syncCurrentBalance();
    }
    renderAudit(data);
    if (balanceViews.length) {
      const allowed = Boolean(data.can_view_all_balances);
      const scheduledRows = allowed ? (data.all_scheduled_entries || []) : [];
      balanceViews.forEach((view) => {
        dialog.querySelector(`[data-hours-tab="${view.tab}"]`).hidden = !allowed;
        if (view.scheduled) {
          view.rows = scheduledRows;
        } else {
          const currentRows = allowed ? (data.all_balances || []) : [];
          view.peopleByScope = groupCurrentBalances(currentRows, scheduledRows, data.offset_peer_balances === true);
        }
        renderBalanceView(view);
      });
      if (!allowed && balanceViews.some((view) => view.tab === activeTab)) activeTab = 'mine';
    }
    loading.hidden = true;
    syncEntryPreview();
    if (wasLoading || activeTab !== previousTab) selectTab(activeTab);
    window.clearTimeout(dateRefreshTimer);
    const nextDateChange = Date.parse(data.next_date_change_at || '');
    if (dialog.open && Number.isFinite(nextDateChange)) {
      // Refresh once at the Hub's next midnight (including DST), not every second.
      dateRefreshTimer = window.setTimeout(queueRefresh, Math.max(1000, nextDateChange - Date.now() + 250));
    }
  }

  function renderBalanceView(view) {
    const query = view.filter.value.trim().toLocaleLowerCase();
    const queryChanged = query !== view.query;
    view.query = query;
    const section = view.scheduled ? view.section : `${view.section}-${view.scope}`;
    const currentPeople = view.scheduled ? [] : view.peopleByScope[view.scope];
    const people = view.scheduled
      ? groupBalancePeople(view.rows.filter((item) => !query || entryTitle(item).toLocaleLowerCase().includes(query))
        .sort((a, b) => a.occurred_on.localeCompare(b.occurred_on) || Number(a.id) - Number(b.id)), section)
      : currentPeople.filter((group) => !query
        || `${group.name} ${group.breakdown.map((party) => party.name).join(' ')}`.toLocaleLowerCase().includes(query));
    const groups = people.length ? [{ key: section, name: view.name, scheduled: view.scheduled, children: people,
      count: view.scheduled ? people.reduce((total, person) => total + person.items.length, 0) : people.length,
      totalCount: view.scheduled ? view.rows.length : currentPeople.length }] : [];
    const visible = new Set(groups.flatMap((group) => [group.key, ...group.children.map((person) => person.key)]));
    view.groups.forEach((record, key) => {
      if (!visible.has(key)) {
        record.disclosure.destroy();
        record.details.remove();
        view.groups.delete(key);
      }
    });
    view.container.querySelector(':scope > .hours-tracker-empty')?.remove();
    const renderGroup = (group, container, index) => {
      const isScheduled = Boolean(group.scheduled);
      const isSection = Boolean(group.children);
      let record = view.groups.get(group.key);
      if (!record) {
        record = trackerSection('hours-all-person', `hours-all-body-${group.key.replace(':', '-')}`, group.key, view.expandedGroups,
          view.expandedGroups.has(group.key) || Boolean(query));
        if (isScheduled) record.details.classList.add('hours-all-scheduled');
        if (isSection) {
          record.details.classList.add('hours-all-section');
          // Keep padding in the inner grid so the shared disclosure can
          // animate its outer body all the way to zero without a final snap.
          record.list = el('div', 'hours-all-section-grid');
          record.body.append(record.list);
          record.details.dataset[isScheduled ? 'hoursScheduledGroup' : 'hoursCurrentGroup'] = '';
        } else record.details.dataset[isScheduled ? 'hoursScheduledPerson' : 'hoursBalancePerson'] = group.personKey;
        if (isScheduled || isSection) record.total.title = isScheduled ? 'Scheduled entry count' : 'Current account count';
        view.groups.set(group.key, record);
      } else if (queryChanged) {
        record.disclosure.setOpen(view.expandedGroups.has(group.key) || Boolean(query), { animate: false });
      }
      record.name.textContent = group.name;
      if (isSection) {
        const unit = isScheduled ? 'entries' : 'accounts';
        record.count.textContent = group.count < group.totalCount
          ? `${group.count} of ${group.totalCount} ${unit} · ${isScheduled ? 'excluded from current totals' : 'approved balances'}`
          : isScheduled ? 'Approved · excluded from current totals' : 'Approved balances';
        record.total.textContent = String(group.count);
        group.children.forEach((person, childIndex) => renderGroup(person, record.list, childIndex));
      } else if (isScheduled) {
        record.count.textContent = `${group.items.length} scheduled ${group.items.length === 1 ? 'entry' : 'entries'}`;
        record.total.textContent = String(group.items.length);
        updater.children(record.body, group.items.map((item) => {
          const reduction = hoursDirection(item) < 0;
          const row = balanceRow(entryTitle(item), item.minutes, reduction ? 'i_owe' : 'owed_to_me', {
            detail: `${typeLabel(item)} · ${item.awaiting_reply
              ? `Rota date ${dateLabel(item.occurred_on)} · Awaiting shift reply`
              : `effective ${dateLabel(item.occurred_on)} · not counted yet`}`,
            sign: reduction ? '−' : '+',
            personKey: group.personKey,
          });
          row.classList.add('hours-movement-row', changeClass(item));
          row.title = item.awaiting_reply ? awaitingReplyMessage : entryEffect(item);
          row.dataset.hoursScheduledEntryId = String(item.id);
          row.dataset.liveKey = `scheduled:${item.id}`;
          const cancel = scheduledCancelButton(item, true);
          if (cancel) row.append(cancel);
          return row;
        }));
      } else {
        const count = group.currentPartyCount;
        record.count.textContent = (count ? `Still owed by ${count} ${count === 1 ? 'party' : 'parties'}` : 'Scheduled only') + shiftBasis(group.personKey);
        const currentBalance = balanceDuration(group.minutes, group.personKey);
        let label = `${currentBalance} still owed to ${group.name}`;
        record.total.textContent = currentBalance;
        const projectedBalance = appendProjectedBalance(record.total, group.minutes, group.scheduledMinutes, group.personKey);
        if (projectedBalance) label += `, projected balance ${projectedBalance} after scheduled hours`;
        record.total.title = label;
        record.total.setAttribute('aria-label', label);
        record.details.classList.add('hours-current-account');
        record.body.replaceChildren(...group.breakdown.map((party) => balanceRow(
          `${party.minutes > 0 ? 'Owed by' : 'Scheduled with'} ${party.name}`, party.minutes,
          'owed_to_me', { scheduledMinutes: party.scheduledMinutes, personKey: group.personKey === 'company' ? party.personKey : group.personKey },
        )));
      }
      if (container.children[index] !== record.details) container.insertBefore(record.details, container.children[index] || null);
    };
    groups.forEach((group, index) => renderGroup(group, view.container, index));
    if (!groups.length) {
      view.container.append(empty(query ? (view.scheduled ? 'No matching scheduled hours.' : 'No matching balances.')
        : view.scheduled ? 'No approved scheduled hours.' : `No current ${view.scope === 'company' ? 'company' : 'peer'} balances.`));
    }
  }

  const balancePartyKey = (id) => id === null ? 'company' : String(id);

  function groupBalancePeople(items, section) {
    const people = new Map();
    items.forEach((item) => {
      // Namespace by section and account ID: namesakes and each section's
      // disclosure choices must remain independent.
      const personKey = balancePartyKey(item.creditor_user_id);
      const key = `${section}:${personKey}`;
      if (!people.has(key)) people.set(key, { key, personKey, name: item.creditor_name || 'Company',
        scheduled: section === 'scheduled', items: [] });
      const person = people.get(key);
      person.items.push(item);
    });
    return [...people.values()].sort((a, b) => a.name.localeCompare(b.name, 'en-GB') || a.key.localeCompare(b.key));
  }

  function groupCurrentBalances(currentRows, scheduledRows, offsetPeerBalances) {
    const people = groupBalancePeople(currentRows, 'current');
    const accounts = new Map();
    const reversedPairs = new Set();
    for (const person of people) {
      const parties = new Map();
      for (const item of person.items) {
        const debtorKey = balancePartyKey(item.debtor_user_id);
        const party = parties.get(debtorKey) ?? { name: item.debtor_name, minutes: 0 };
        party.minutes += Number(item.minutes);
        parties.set(debtorKey, party);
        if (item.is_reversed) reversedPairs.add(`${debtorKey}:${person.personKey}`);
      }
      accounts.set(person.personKey, { person, parties });
    }

    const addProjection = (creditorKey, debtorKey, debtorName, minutes) => {
      const account = accounts.get(creditorKey);
      if (!account) return;
      const party = account.parties.get(debtorKey) ?? { name: debtorName, minutes: 0 };
      party.scheduledMinutes = (party.scheduledMinutes ?? 0) + minutes;
      account.parties.set(debtorKey, party);
    };
    const peerChanges = new Map();
    for (const item of scheduledRows) {
      if (item.awaiting_reply) continue;
      const creditorKey = balancePartyKey(item.creditor_user_id);
      const debtorKey = balancePartyKey(item.debtor_user_id);
      const minutes = Number(item.minutes) * hoursDirection(item);
      if (offsetPeerBalances && creditorKey !== 'company' && debtorKey !== 'company') {
        const swap = item.creditor_user_id > item.debtor_user_id;
        const first = swap ? debtorKey : creditorKey;
        const second = swap ? creditorKey : debtorKey;
        const key = `${first}:${second}`;
        const pair = peerChanges.get(key) ?? { first, second, firstName: swap ? item.debtor_name : item.creditor_name,
          secondName: swap ? item.creditor_name : item.debtor_name, minutes: 0 };
        pair.minutes += swap ? -minutes : minutes;
        peerChanges.set(key, pair);
      } else if (reversedPairs.has(`${creditorKey}:${debtorKey}`)) {
        addProjection(debtorKey, creditorKey, item.creditor_name, -minutes);
      } else {
        addProjection(creditorKey, debtorKey, item.debtor_name, minutes);
      }
    }
    for (const { first, second, firstName, secondName, minutes } of peerChanges.values()) {
      // Keep the projection beside the current debt, including when it will reverse.
      const firstOwed = accounts.get(first)?.parties.get(second)?.minutes > 0;
      const secondOwed = accounts.get(second)?.parties.get(first)?.minutes > 0;
      if (secondOwed || (!firstOwed && minutes < 0)) {
        addProjection(second, first, firstName, -minutes);
      } else if (firstOwed || minutes > 0) {
        addProjection(first, second, secondName, minutes);
      }
    }

    const scopedBalances = { company: [], peers: [] };
    for (const { person, parties } of accounts.values()) {
      const balances = new Map();
      for (const [partyKey, party] of parties) {
        // The Company is represented by a null account ID on either side of the balance.
        const scope = person.personKey === 'company' || partyKey === 'company' ? 'company' : 'peers';
        const balance = balances.get(scope) ?? {
          key: `current-${scope}:${person.personKey}`, personKey: person.personKey, name: person.name,
          minutes: 0, currentPartyCount: 0, breakdown: [],
        };
        balance.minutes += party.minutes;
        if (party.minutes > 0) balance.currentPartyCount++;
        if (party.scheduledMinutes !== undefined) balance.scheduledMinutes = (balance.scheduledMinutes ?? 0) + party.scheduledMinutes;
        balance.breakdown.push({ ...party, personKey: partyKey });
        balances.set(scope, balance);
      }
      for (const [scope, balance] of balances) {
        balance.breakdown.sort((a, b) => a.name.localeCompare(b.name, 'en-GB'));
        scopedBalances[scope].push(balance);
      }
    }
    return scopedBalances;
  }

  function canRefresh() {
    return dialog.open && !document.hidden && !hoursWrites && !cancellingEntries.size
      && !document.querySelector('[data-confirm-dialog][open]');
  }

  function scheduleRefresh(delay = 130) {
    if (!refreshPending || refreshTimer !== null || loadingHours || !canRefresh()) return;
    refreshTimer = window.setTimeout(() => {
      refreshTimer = null;
      if (refreshPending && !loadingHours && canRefresh()) void load({ background: true, live: true });
    }, delay);
  }

  function queueRefresh() {
    if (!dialog.open) return;
    refreshPending = true;
    scheduleRefresh();
  }

  function retryRefresh() {
    refreshPending = true;
    const delay = refreshRetry;
    refreshRetry = Math.min(refreshRetry * 2, 10000);
    return delay;
  }

  async function load({ background = false, live = false } = {}) {
    if (!dialog.open) return;
    const revision = ++loadRevision;
    loadingHours = true;
    refreshPending = false;
    window.clearTimeout(refreshTimer);
    refreshTimer = null;
    const focusOnLoad = !background || !loading.hidden;
    let retryDelay;
    if (!background) {
      popupSize.cancel();
      loading.hidden = false;
      loading.textContent = 'Loading tracked hours…';
      dialog.querySelectorAll('[data-hours-panel]').forEach((panel) => { panel.hidden = true; });
    }
    try {
      const focus = searchTarget && /^[1-9]\d*$/.test(searchTarget.key) && ['hours', 'hours_audit'].includes(searchTarget.source)
        ? `?${searchTarget.source === 'hours' ? 'focus' : 'audit'}=${searchTarget.key}` : '';
      const response = await hub.api('/api/leave/hours' + focus);
      if (revision !== loadRevision || !dialog.open) return;
      if (live && !canRefresh()) {
        refreshPending = true;
        return;
      }
      if (focusOnLoad && searchTarget?.source === 'hours') {
        const target = response.data.entries.find(item => Number(item.id) === Number(searchTarget.key));
        if (target) selectMyScope(target.debtor_user_id === null ? 'company' : 'peers');
      }
      render(response.data);
      const auditLoaded = await refreshApprovalAudit();
      if (revision !== loadRevision || !dialog.open) return;
      if (auditLoaded === false && live) retryDelay = retryRefresh();
      else refreshRetry = 1000;
    } catch (error) {
      if (revision !== loadRevision || !dialog.open) return;
      if (live) retryDelay = retryRefresh();
      else {
        if (!background) loading.textContent = `Could not load the hours tracker: ${error.message}`;
        hub.toast('Could not load hours', error.message, 'error', 5000);
      }
    } finally {
      if (revision === loadRevision) {
        loadingHours = false;
        scheduleRefresh(retryDelay);
      }
    }
  }

  async function saveHours(path, body) {
    hoursWrites++;
    try {
      return await hub.api(path, { method: 'POST', body });
    } finally {
      hoursWrites--;
      scheduleRefresh();
    }
  }

  function syncColleagueField() {
    const companyScope = myScope === 'company';
    for (const option of form.elements.relationship.options) {
      option.hidden = option.disabled = (option.value === 'company_owes_me') !== companyScope;
    }
    if ((form.elements.relationship.value === 'company_owes_me') !== companyScope) form.elements.relationship.value = companyScope ? 'company_owes_me' : 'colleague_owes_me';
    const company = form.elements.relationship.value === 'company_owes_me';
    colleagueField.hidden = company;
    peopleSelect.required = !company;
    if (company) peopleSelect.value = '';
    syncEntryPreview();
  }

  function setPreview(target, className, heading, sentence, detail) {
    if (!target) return;
    const content = [heading, sentence, detail].join('|');
    if (target.dataset.previewContent === content) return;
    const priorClass = target.dataset.previewKind;
    target.dataset.previewKind = className;
    target.dataset.previewContent = content;
    target.className = `hours-impact-preview ${className}`;
    target.replaceChildren(el('span', 'hours-preview-heading', heading), el('strong', '', sentence), el('small', '', detail));
    target.getAnimations().forEach(animation => animation.cancel());
    if (priorClass && priorClass !== className && dialog.open && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
      target.animate([{ opacity: .4, transform: 'translateY(3px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, easing: 'ease-out' });
    }
  }

  function syncEntryPreview() {
    const repaid = form.elements.entry_type.value === 'repaid';
    const relationship = form.elements.relationship.value;
    const person = peopleSelect.value ? peopleSelect.selectedOptions[0].textContent : 'your colleague';
    const company = relationship === 'company_owes_me';
    const amount = Number(form.elements.hours.value) * 60 + Number(form.elements.minutes.value);
    const valid = Number.isInteger(amount) && amount > 0 && form.elements.hours.validity.valid && form.elements.minutes.validity.valid;
    const what = valid ? duration(amount) : 'the time entered';
    const sentence = relationship === 'i_owe_colleague'
      ? (repaid ? `You repay ${what} to ${person}.` : `You owe ${person} ${what} more.`)
      : repaid ? `You take back ${what} ${company ? 'from the company' : `owed by ${person}`}.`
        : `${company ? 'The company' : person} owes you ${what} more.`;
    const scheduled = currentDate && form.elements.occurred_on.value > currentDate;
    const offset = !company && personalData?.offset_peer_balances;
    const effect = repaid ? 'This reduces hours owed; it does not earn extra hours.'
      : offset ? 'Opposing hours with this colleague offset each other.' : 'This adds to the hours owed.';
    setPreview(entryPreview, repaid ? 'hours-reduction' : 'hours-addition',
      `ON APPROVAL · ${repaid ? '− HOURS USED / REPAID' : '+ HOURS ADDED'}`, sentence,
      `${effect} ${scheduled ? `Scheduled for ${dateLabel(form.elements.occurred_on.value)}; not part of today’s balance.` : 'Only counts once approved and its effective date has arrived.'}`);
    form.elements.note.placeholder = repaid ? 'For example, took 3 hours back from the company' : 'For example, covered a colleague’s evening shift';
  }

  function syncCurrentBalance() {
    if (!adjustForm) return;
    const creditorId = Number(adjustForm.elements.creditor_user_id.value);
    const debtorId = adjustForm.elements.debtor_user_id.value === '' ? null : Number(adjustForm.elements.debtor_user_id.value);
    const offset = debtorId !== null && personalData?.offset_peer_balances;
    const pair = adminBalances.find((item) =>
      (item.creditor_user_id === creditorId && item.debtor_user_id === debtorId)
      || (offset && item.creditor_user_id === debtorId && item.debtor_user_id === creditorId));
    const balance = pair ? (pair.creditor_user_id === creditorId ? pair.minutes : -pair.minutes) : 0;
    const person = adjustForm.elements.creditor_user_id.selectedOptions[0]?.textContent || 'the person';
    const counterparty = adjustForm.elements.debtor_user_id.selectedOptions[0]?.textContent || 'Company';
    const formatBalance = minutes => balanceDuration(minutes, creditorId);
    dialog.querySelector('[data-hours-current-balance]').textContent = hub.hoursBalanceLabel(balance, person, counterparty, formatBalance);
    const amount = Number(adjustForm.elements.hours.value) * 60 + Number(adjustForm.elements.minutes.value);
    const direction = adjustForm.elements.direction.value;
    const effectiveOn = adjustForm.elements.occurred_on.value;
    const scheduled = currentDate && effectiveOn > currentDate;
    const valid = creditorId && creditorId !== debtorId && Number.isInteger(amount) && amount > 0
      && adjustForm.elements.hours.validity.valid && adjustForm.elements.minutes.validity.valid;
    setPreview(adjustPreview, direction === 'remove' ? 'hours-reduction' : 'hours-addition', 'CORRECTION PREVIEW',
      valid ? `${direction === 'remove' ? '−' : '+'}${duration(amount)} · ${person} / ${counterparty}` : 'Choose the people and enter a duration.',
      valid ? (scheduled ? `Scheduled for ${dateLabel(effectiveOn)}. Today’s balance will not change.`
        : `After this correction: ${hub.hoursBalanceLabel(balance + (direction === 'remove' ? -amount : amount), person, counterparty, formatBalance)}. This is not a new hours claim.`)
        : 'A correction changes the selected balance directly. Below zero, who owes whom reverses.');
  }

  function updateNavigation(open) {
    document.querySelector('[data-site-nav-id="leave"]')?.classList.toggle('active', !open);
    document.querySelector('[data-site-nav-id="hours-tracker"]')?.classList.toggle('active', open);
  }

  function openTracker() {
    if (dialog.open) return;
    const rotaAudit = searchTarget?.source === 'hours_audit' && auditTabs.find(button => button.dataset.hoursAuditTab === 'rota');
    activeTab = rotaAudit ? 'audit' : 'mine';
    if (rotaAudit) selectAuditScope(rotaAudit);
    selectApprovalTab('queue');
    hub.showDialog(dialog);
    updateNavigation(true);
    void load();
  }

  document.addEventListener('click', (event) => {
    const trigger = event.target.closest('[data-open-hours-tracker]');
    if (!trigger || event.defaultPrevented) return;
    if (trigger.tagName === 'A' && (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey || event.button !== 0)) return;
    event.preventDefault();
    openTracker();
  });
  dialog.addEventListener('close', () => {
    popupSize.cancel();
    loadRevision++;
    approvalRevision++;
    loadingHours = false;
    refreshPending = false;
    refreshRetry = 1000;
    approvalLoading = false;
    approvalRefreshPending = false;
    approvalLoadedOlder = false;
    nextApprovalPage = null;
    approvalAudit?.replaceChildren();
    window.clearTimeout(refreshTimer);
    refreshTimer = null;
    window.clearTimeout(dateRefreshTimer);
    updateNavigation(false);
    const address = new URL(window.location.href);
    if (address.searchParams.get('hours') === '1') {
      address.searchParams.delete('hours');
      window.history.replaceState(window.history.state, '', address);
    }
  });
  liveRoot?.addEventListener('erc:live-revision', queueRefresh);
  document.addEventListener('visibilitychange', () => { if (!document.hidden) queueRefresh(); });
  document.addEventListener('close', event => {
    if (event.target.matches?.('[data-confirm-dialog]')) scheduleRefresh();
  }, true);
  dialog.querySelectorAll('[data-hours-tab]').forEach((button) => button.addEventListener('click', () => selectTab(button.dataset.hoursTab, { animate: true })));
  bindSubtabs(scopeButtons, button => selectMyScope(button.dataset.hoursMineTab, { animate: true }));
  bindSubtabs(approvalTabs, button => selectApprovalTab(button.dataset.hoursApprovalTab));
  bindSubtabs(auditTabs, button => selectAuditScope(button, { animate: true }));
  if (allBalancesView && allBalancesContent) bindSubtabs(balanceScopeButtons, selectBalanceScope);
  shiftUnitsToggle?.addEventListener('change', async () => {
    const enabled = shiftUnitsToggle.checked;
    const hadFocus = document.activeElement === shiftUnitsToggle;
    shiftUnitsToggle.disabled = true;
    renderFormattedBalances();
    try {
      await hub.api('/api/account/preferences', { method: 'POST', body: { hours_shift_units: enabled } });
    } catch (error) {
      shiftUnitsToggle.checked = !enabled;
      renderFormattedBalances();
      hub.toast('Could not save Shift Units', error.message, 'error', 5000);
    } finally {
      shiftUnitsToggle.disabled = false;
      if (hadFocus && dialog.open && document.activeElement === document.body) shiftUnitsToggle.focus({ preventScroll: true });
    }
  });
  olderApprovals?.addEventListener('click', () => { if (nextApprovalPage !== null) void loadApprovalAudit(nextApprovalPage); });
  dialog.querySelector('[data-hours-record]')?.addEventListener('click', () => {
    form.scrollIntoView({ block: 'start', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    form.querySelector('[name="entry_type"]:checked').focus({ preventScroll: true });
  });
  window.addEventListener('resize', popupSize.cancel);
  window.visualViewport?.addEventListener('resize', popupSize.cancel);
  form.elements.relationship.addEventListener('change', syncColleagueField);
  form.addEventListener('input', syncEntryPreview);
  form.addEventListener('change', syncEntryPreview);
  syncColleagueField();
  renderMyHours();
  adjustForm?.elements.creditor_user_id.addEventListener('change', syncCurrentBalance);
  adjustForm?.elements.debtor_user_id.addEventListener('change', syncCurrentBalance);
  adjustForm?.addEventListener('input', syncCurrentBalance);
  adjustForm?.addEventListener('change', syncCurrentBalance);
  const guide = dialog.querySelector('[data-hours-guide]');
  if (guide) hub.createDisclosure(guide, { body: guide.querySelector('.hours-reading-guide-body') });
  balanceViews.forEach((view) => view.filter.addEventListener('input', () => renderBalanceView(view)));

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const hours = Number(form.elements.hours.value);
    const minutes = Number(form.elements.minutes.value);
    if (!Number.isInteger(hours) || !Number.isInteger(minutes) || hours < 0 || minutes < 0 || minutes > 59 || hours * 60 + minutes < 1) {
      hub.toast('Enter a duration', 'Use whole hours and minutes, with at least one minute.', 'error');
      return;
    }
    const submit = form.querySelector('[type="submit"]');
    const submittedScope = myScope;
    submit.disabled = true;
    try {
      await saveHours('/api/leave/hours', {
        relationship: form.elements.relationship.value,
        counterparty_id: form.elements.counterparty_id.value || null,
        entry_type: form.elements.entry_type.value,
        occurred_on: form.elements.occurred_on.value,
        minutes: hours * 60 + minutes,
        note: form.elements.note.value,
      });
      scopeDrafts.delete(submittedScope);
      if (myScope === submittedScope) {
        form.elements.note.value = '';
        form.elements.hours.value = '0';
        form.elements.minutes.value = '0';
      }
      hub.toast('Hours submitted', 'An Administrator will review this entry.');
      await load();
    } catch (error) {
      hub.toast('Could not submit hours', error.message, 'error', 5500);
    } finally {
      submit.disabled = false;
    }
  });

  adjustForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const creditorId = Number(adjustForm.elements.creditor_user_id.value);
    const debtorId = adjustForm.elements.debtor_user_id.value === '' ? null : Number(adjustForm.elements.debtor_user_id.value);
    const hours = Number(adjustForm.elements.hours.value);
    const minutes = Number(adjustForm.elements.minutes.value);
    const amount = hours * 60 + minutes;
    const direction = adjustForm.elements.direction.value;
    if (!creditorId || (debtorId !== null && debtorId === creditorId)) {
      hub.toast('Choose two different parties', 'The person owed cannot also owe themselves.', 'error');
      return;
    }
    if (!Number.isInteger(hours) || !Number.isInteger(minutes) || hours < 0 || minutes < 0 || minutes > 59 || amount < 1) {
      hub.toast('Enter a duration', 'Use whole hours and minutes, with at least one minute.', 'error');
      return;
    }
    const creditorName = adjustForm.elements.creditor_user_id.selectedOptions[0]?.textContent || 'the person';
    const debtorName = adjustForm.elements.debtor_user_id.selectedOptions[0]?.textContent || 'the company';
    const action = direction === 'add' ? 'Increase' : 'Reduce';
    const effectiveOn = adjustForm.elements.occurred_on.value;
    const scheduled = currentDate && effectiveOn > currentDate;
    if (!await hub.confirm({
      title: `${action} tracked hours?`,
      message: `${action} ${creditorName}'s tracked balance with ${debtorName} by ${duration(amount)}. ${direction === 'remove' ? `Below zero, ${creditorName} owes ${debtorName}. ` : ''}${scheduled ? `This is scheduled for ${dateLabel(effectiveOn)}` : 'This takes effect immediately'} and is recorded with your reason.`,
      confirmLabel: scheduled ? 'Schedule adjustment' : 'Apply adjustment',
      danger: direction === 'remove',
    })) return;
    const submit = adjustForm.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      const response = await saveHours('/api/leave/hours/adjust', {
        creditor_user_id: creditorId,
        debtor_user_id: debtorId,
        direction,
        occurred_on: adjustForm.elements.occurred_on.value,
        minutes: amount,
        reason: adjustForm.elements.reason.value,
      });
      adjustForm.elements.hours.value = '0';
      adjustForm.elements.minutes.value = '0';
      adjustForm.elements.reason.value = '';
      hub.toast(response.entry?.is_scheduled ? 'Hours adjustment scheduled' : 'Hours adjusted', response.entry?.is_scheduled
        ? `The correction will take effect on ${dateLabel(response.entry.occurred_on)}.` : 'The correction is approved and visible in the audit trail.');
      await load();
    } catch (error) {
      hub.toast('Could not adjust hours', error.message, 'error', 5500);
    } finally {
      submit.disabled = false;
    }
  });

  dialog.addEventListener('click', async (event) => {
    const cancel = event.target.closest('[data-hours-cancel]');
    if (cancel) {
      const id = cancel.dataset.hoursCancel;
      if (cancellingEntries.has(id)) return;
      cancellingEntries.add(id);
      const controls = () => dialog.querySelectorAll(`[data-hours-cancel="${id}"]`);
      controls().forEach(button => { button.disabled = true; });
      try {
        if (!await hub.confirm({ title: 'Cancel these scheduled hours?',
          message: `${cancel.dataset.hoursCancelDescription} This entry will not take effect. Current balances and the rota shift will stay unchanged; the cancellation remains in history.`,
          confirmLabel: 'Cancel scheduled hours', cancelLabel: 'Keep entry', danger: true })) return;
        await saveHours(`/api/leave/hours/${id}/cancel`, {});
        if (!window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
          const rows = [...dialog.querySelectorAll(`[data-hours-scheduled-entry-id="${id}"], [data-hours-entry-id="${id}"]`)];
          await Promise.all(rows.filter(row => row.getClientRects().length).map(row => row.animate(
            [{ opacity: 1 }, { opacity: 0 }], {duration: 150, easing: 'ease-out'}).finished.catch(() => {})));
        }
        hub.toast('Scheduled hours cancelled', 'The entry will not take effect. Its history and cancellation record have been kept.');
        await load({ background: true });
      } catch (error) {
        hub.toast('Could not cancel scheduled hours', error.message, 'error', 5500);
        await load({ background: true });
      } finally {
        cancellingEntries.delete(id);
        controls().forEach(button => { button.disabled = false; });
        scheduleRefresh();
      }
      return;
    }
    const withdraw = event.target.closest('[data-hours-withdraw]');
    if (withdraw) {
      if (!await hub.confirm({ title: 'Withdraw this hours entry?', message: 'It has not been approved, so no balance will change.', confirmLabel: 'Withdraw', danger: true })) return;
      withdraw.disabled = true;
      try {
        await saveHours(`/api/leave/hours/${withdraw.dataset.hoursWithdraw}/withdraw`, {});
        hub.toast('Entry withdrawn', 'The pending hours entry was removed from the approval queue.');
        await load();
      } catch (error) {
        withdraw.disabled = false;
        hub.toast('Could not withdraw entry', error.message, 'error');
      }
      return;
    }
    const decision = event.target.closest('[data-hours-decision]');
    if (!decision) return;
    const card = decision.closest('[data-hours-entry-id]');
    const note = card.querySelector('[data-hours-review-note]').value.trim();
    const approving = decision.dataset.hoursDecision === 'approved';
    const linkToRota = approving && card.querySelector('[data-hours-rota-enabled]')?.checked;
    const shift = linkToRota ? card.querySelector('[data-hours-rota-shift]') : null;
    const rotaEntryId = shift?.value ? Number(shift.value) : null;
    if (linkToRota && !rotaEntryId) {
      hub.toast('Choose a Rota shift', 'Pick a saved shift or turn off Link to Rota shift.', 'error');
      shift.closest('details').open = true;
      (shift.disabled ? card.querySelector('[data-hours-rota-date]') : shift).focus();
      return;
    }
    const hoursType = rotaEntryId ? card.querySelector('[data-hours-rota-kind]') : null;
    const rotaHoursKind = hoursType?.value;
    if (hoursType && !hoursType.disabled && !rotaHoursKind) {
      hub.toast('Choose an hours type', 'Pick an hours type available on the selected Rota shift.', 'error');
      hoursType.closest('details').open = true;
      hoursType.focus();
      return;
    }
    const classification = rotaHoursKind ? ` as ${hoursType.selectedOptions[0].textContent}` : '';
    const rotaTiming = rotaEntryId ? ` Link to ${shift.selectedOptions[0].textContent} on ${dateLabel(card.querySelector('[data-hours-rota-date]').value)}${classification}.` : '';
    const scheduled = currentDate && card.dataset.hoursEffectiveOn > currentDate;
    const approvalTiming = card.dataset.hoursAwaitingReply === 'true' ? awaitingReplyMessage : scheduled
      ? `Approved hours will count from ${dateLabel(card.dataset.hoursEffectiveOn)}.` : 'The relevant balances will update immediately.';
    if (!approving && !note) {
      hub.toast('Add a reason', 'A note is required when declining tracked hours.', 'error');
      card.querySelector('[data-hours-review-note]').focus();
      return;
    }
    if (!await hub.confirm({ title: `${approving ? 'Approve' : 'Decline'} this hours entry?`, message: approving
      ? `${card.dataset.hoursImpact} ${approvalTiming}${rotaTiming}`
      : 'The entry will stay in the history but will not affect hours owed.', confirmLabel: approving ? 'Approve hours' : 'Decline hours', danger: !approving })) return;
    card.querySelectorAll('button').forEach((button) => { button.disabled = true; });
    try {
      const response = await saveHours(`/api/leave/hours/${card.dataset.hoursEntryId}/review`, {
        decision: decision.dataset.hoursDecision, note, ...(rotaEntryId ? { rota_entry_id: rotaEntryId } : {}),
        ...(rotaHoursKind ? { rota_hours_kind: rotaHoursKind } : {}),
      });
      const effect = response.entry?.awaiting_reply ? awaitingReplyMessage : response.entry?.is_scheduled
        ? `The approved entry will take effect on ${dateLabel(response.entry.occurred_on)}.` : 'The decision has been recorded.';
      const linkedShift = response.entry?.rota_shift;
      hub.toast(`Hours ${decision.dataset.hoursDecision}`, linkedShift
        ? `${effect} Linked to ${linkedShift.display_name}’s shift on ${dateLabel(linkedShift.shift_date)}.` : effect);
      await load();
    } catch (error) {
      card.querySelectorAll('button').forEach((button) => { button.disabled = false; });
      hub.toast('Could not review hours', error.message, 'error', 5500);
    }
  });

  if (new URL(window.location.href).searchParams.get('hours') === '1') openTracker();
})();
