(() => {
  'use strict';

  const root = document.querySelector('[data-countries-root]');
  if (!root || !window.ERCHub) return;
  const { api, toast, confirm: confirmAction, icon } = window.ERCHub;
  const updater = window.ERCHub.createDOMUpdater({ preserveDetails: false });
  const renderHTML = (target, markup) => {
    updater.html(target, markup);
    window.ERCHub.siteEditor?.refreshText(target);
  };
  const readOnly = root.dataset.readOnly === '1';
  const labels = { local_intel: 'Local Intel', embassy: 'Embassies', country_intel: 'Country Intel' };
  const shortLabels = { local_intel: 'LI', embassy: 'Embassy', country_intel: 'Country' };
  const statusLabels = {
    overdue: 'Overdue', due_soon: 'Due soon', up_to_date: 'Up to date',
    updated: 'Updated', not_started: 'Not started',
  };
  const statusFilter = root.querySelector('[data-country-filter]');
  const summaryFilters = ['overdue', 'due_soon', 'awaiting_review'];
  let data;
  try { data = JSON.parse(document.querySelector('#countries-initial-data')?.textContent || '{}'); }
  catch { data = {}; }
  let viewMode = root.dataset.countryInitialView || (data.manage ? 'manage' : 'mine');
  const allowedViews = data.can_manage ? ['mine', 'all', 'manage', 'staff', 'sets'] : ['mine', 'all'];
  if (!allowedViews.includes(viewMode)) viewMode = 'mine';
  const sectionForView = (view) => ['mine', 'all'].includes(view) ? 'countries' : 'manage';
  const sectionViews = { countries: 'mine', manage: 'manage' };
  let viewRequest = 0;
  const layoutStorageKey = `erc:countries:manage:view:${root.dataset.countryUserId || '0'}`;
  const nameOrder = new Intl.Collator('en-GB', { sensitivity: 'base', numeric: true });
  const sortByCountryName = (rows) => rows.sort((left, right) => nameOrder.compare(left.name, right.name)
    || nameOrder.compare(left.owner_label, right.owner_label) || left.id - right.id);
  let manageLayout = 'grouped';
  try { if (sessionStorage.getItem(layoutStorageKey) === 'alphabetical') manageLayout = 'alphabetical'; }
  catch { /* The picker works in memory when session storage is unavailable. */ }
  let lastRenderedView = null;
  let openId = null;
  let createOpen = false;
  let editingStaffId = null;
  let editingStaffDraft = null;
  let editingSetCode = null;
  let editingSetDraft = null;
  let expandedSetCard = null;
  let editingSetCountryId = null;
  let addingToSet = null;
  let setSearch = '';
  let loading = false;
  let liveUpdateWaiting = false;
  let hasRendered = false;
  let toggleBusy = false;
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const folderStorageKey = `erc-countries-folders-v1-${root.dataset.countryUserId || '0'}`;
  let savedFolders = {};
  try { savedFolders = JSON.parse(sessionStorage.getItem(folderStorageKey) || '{}'); } catch { /* Session storage can be unavailable. */ }
  if (!savedFolders || typeof savedFolders !== 'object') savedFolders = {};
  const expandedOwners = new Set(Array.isArray(savedFolders.owners) ? savedFolders.owners : []);
  const legacySet = (cycle) => ({ 3: 'A', 6: 'B', none: 'N' })[cycle] || 'N';
  const expandedManagerSets = new Set(Array.isArray(savedFolders.managerSets) ? savedFolders.managerSets
    : (savedFolders.managerCycles || []).map((value) => {
      try { const [owner, cycle] = JSON.parse(value); return JSON.stringify([owner, legacySet(cycle)]); }
      catch { return value; }
    }));
  const expandedMineSets = new Set(Array.isArray(savedFolders.mineSets) ? savedFolders.mineSets
    : (savedFolders.mineCycles || []).map(legacySet));
  const suppressedAutoOpen = new Set();
  const expandedResponses = new Set();
  const hasOpenReviewDraft = () => root.querySelector('[data-country-changes-panel]:not([hidden]), [data-country-response-body]:not([hidden]) input[name="actioned_on"]');

  const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch]);
  const dateLabel = (value) => value ? new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${value}T12:00:00`)) : '—';
  const londonToday = () => new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/London', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
  const status = (component) => component?.status || 'not_started';
  const componentKeys = Object.keys(labels);
  const rowStatus = (row) => {
    const statuses = componentKeys.map((key) => status(row.components?.[key]));
    return ['overdue', 'due_soon', 'not_started', 'updated', 'up_to_date'].find((value) => statuses.includes(value)) || 'not_started';
  };
  const setKey = (row) => (data.sets || []).some((item) => item.code === row.set_code) ? row.set_code : 'N';
  const setName = (key) => key === 'N' ? 'No set' : (data.sets || []).find((item) => item.code === key)?.name || 'Unknown set';
  const cycleLabel = (cycle) => cycle === 3 ? '90-day cycle' : cycle === 6 ? '180-day cycle' : 'Not scheduled';
  const setNote = (rows) => {
    const cycles = new Set(rows.map((row) => row.cycle_months));
    if (cycles.size !== 1) return 'Mixed update cycles';
    return cycleLabel([...cycles][0]);
  };
  const ownerKey = (row) => row.staff_id !== null ? `staff:${row.staff_id}`
    : row.assignee_user_id === null ? `legacy:${row.legacy_owner_name || 'unassigned'}` : `user:${row.assignee_user_id}`;
  const awaitingCheck = (component) => Boolean(component?.submitted && !component?.signed_off && !component?.changes_requested);
  // Managers action awaiting checks; staff action changes requested by a reviewer.
  const needsAttention = (component) => ['overdue', 'due_soon'].includes(status(component))
    || (data.manage ? awaitingCheck(component) : Boolean(component?.changes_requested));
  const groupAttention = (rows) => rows.filter((row) => componentKeys.some((key) => needsAttention(row.components?.[key]))).length;
  const groupSummary = (rows) => {
    const attention = groupAttention(rows);
    return `<span class="countries-group-count">${rows.length} countr${rows.length === 1 ? 'y' : 'ies'}</span>${attention ? `<span class="countries-group-attention">${attention} ${attention === 1 ? 'needs' : 'need'} attention</span>` : ''}`;
  };
  function persistFolders() {
    try { sessionStorage.setItem(folderStorageKey, JSON.stringify({
      owners: [...expandedOwners], managerSets: [...expandedManagerSets], mineSets: [...expandedMineSets],
    })); } catch { /* Keep the in-memory state for this page. */ }
  }
  const staffOptions = (selected) => `<option value="">Unassigned</option>${(data.staff || []).map((person) =>
    `<option value="${person.id}" ${Number(selected) === Number(person.id) ? 'selected' : ''}>${escape(person.name)}${person.user_id ? '' : ' · not linked'}</option>`).join('')}`;
  const setOptions = (selected, prompt = false) => `${prompt ? '<option value="" disabled selected>Choose a set</option>' : ''}<option value="N" ${selected === 'N' ? 'selected' : ''}>No set</option>${(data.sets || []).map((item) =>
    `<option value="${escape(item.code)}" ${selected === item.code ? 'selected' : ''}>${escape(item.name)}</option>`).join('')}`;
  const setPalette = [
    ['#527db4', '#f2f7fc', '#e7f1fb'], ['#8764a6', '#f7f3fa', '#f0e9f5'],
    ['#2e8c7e', '#f0f8f5', '#e3f3ee'], ['#b4763d', '#fcf7f0', '#f8eedf'],
    ['#a15c74', '#fbf4f7', '#f7e8ee'], ['#536d9e', '#f3f5fa', '#e9eef7'],
  ];
  const accountOptions = (selected, staffId = null) => `<option value="">Not linked</option>${(data.users || []).map((person) => {
    const used = (data.staff || []).some((staff) => staff.user_id === person.id && staff.id !== staffId);
    return `<option value="${person.id}" ${Number(selected) === Number(person.id) ? 'selected' : ''} ${used ? 'disabled' : ''}>${escape(person.display_name || person.username)}${used ? ' · already linked' : ''}</option>`;
  }).join('')}`;
  const canAnimate = () => !reducedMotion.matches;
  const chevron = '<svg viewBox="0 0 16 16" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m3.5 6 4.5 4.5L12.5 6"/></svg>';

  function animateCards(previous = new Map()) {
    if (!canAnimate()) return;
    const cards = [...root.querySelectorAll('[data-country-row]')];
    let animated = 0;
    for (const card of cards) {
      if (animated >= 18) break;
      const current = card.getBoundingClientRect();
      if (current.bottom < -80 || current.top > window.innerHeight + 80) continue;
      const old = previous.get(card.dataset.countryRow);
      const dx = old ? old.left - current.left : 0;
      const dy = old ? old.top - current.top : 8;
      if (old && Math.abs(dx) + Math.abs(dy) < 2) continue;
      card.animate(old
        ? [{ transform: `translate(${dx}px, ${dy}px)` }, { transform: 'translate(0, 0)' }]
        : [{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'translateY(0)' }],
      { duration: 210, delay: Math.min(animated, 10) * 14, easing: 'cubic-bezier(.22, 1, .36, 1)' });
      animated += 1;
    }
  }

  function animateGroups(previous = new Set()) {
    if (!canAnimate()) return;
    let index = 0;
    for (const group of root.querySelectorAll('[data-country-group]')) {
      if (index >= 12) break;
      if (previous.has(group.dataset.countryGroup)) continue;
      const rect = group.getBoundingClientRect();
      if (rect.bottom < -80 || rect.top > window.innerHeight + 80) continue;
      group.animate([{ opacity: 0, transform: 'translateY(7px)' }, { opacity: 1, transform: 'translateY(0)' }],
        { duration: 210, delay: index * 15, easing: 'cubic-bezier(.22, 1, .36, 1)' });
      index += 1;
    }
  }

  function animateDetail(detailNode, opening) {
    if (!detailNode || !canAnimate()) return Promise.resolve();
    const height = detailNode.getBoundingClientRect().height;
    detailNode.style.overflow = 'hidden';
    const animation = detailNode.animate(opening
      ? [{ height: '0px', opacity: 0 }, { height: `${height}px`, opacity: 1 }]
      : [{ height: `${height}px`, opacity: 1 }, { height: '0px', opacity: 0 }],
    { duration: opening ? 260 : 180, easing: opening ? 'cubic-bezier(.22, 1, .36, 1)' : 'ease-in', fill: 'forwards' });
    return animation.finished.catch(() => {}).finally(() => { detailNode.style.overflow = ''; animation.cancel(); });
  }

  function animateSavedCard(path) {
    if (!canAnimate()) return;
    const id = path.match(/^\/api\/countries\/(\d+)/)?.[1];
    const staffId = path.match(/^\/api\/countries\/staff\/(\d+)/)?.[1];
    const setCode = path.match(/^\/api\/countries\/sets\/([A-Za-z0-9_]+)/)?.[1];
    const card = staffId ? root.querySelector(`[data-country-staff-row="${staffId}"]`)
      : setCode ? root.querySelector(`[data-country-set-card="${setCode}"]`)
        : id && root.querySelector(`[data-country-row="${id}"]`);
    card?.animate([
      { boxShadow: '0 0 0 3px rgba(19, 141, 125, .28)', backgroundColor: '#e8f8f3' },
      { boxShadow: '0 2px 7px rgba(19, 50, 65, .035)', backgroundColor: '#fff' },
    ], { duration: 650, easing: 'ease-out' });
  }

  function renderStats() {
    const values = data.stats || {};
    const filterIcon = viewMode === 'manage' && data.manage ? icon('funnel', 'compact-stat-filter-icon').outerHTML : '';
    renderHTML(root.querySelector('[data-country-stats]'), [
      ['countries', 'Countries'], ['overdue', 'Overdue items'], ['due_soon', 'Due soon'],
      ['awaiting_review', 'Awaiting check'], ...(data.manage ? [['unassigned', 'Unlinked owner']] : []),
    ].map(([key, name]) => {
      const classes = `countries-stat countries-stat-${key}`;
      const content = `<strong>${Number(values[key] || 0)}</strong><span>${name}</span>`;
      if (!filterIcon || !summaryFilters.includes(key)) return `<div class="${classes}">${content}</div>`;
      return `<button type="button" class="${classes} compact-stat-filter" data-country-stat-filter="${key}"
        data-live-key="country-stat:${key}" aria-pressed="${statusFilter.value === key}">${content}${filterIcon}</button>`;
    }).join(''));
  }

  function staffCardMarkup(person) {
    const editing = editingStaffId === person.id;
    return `<article class="countries-staff-card${editing ? ' is-editing' : ''}" data-country-staff-row="${person.id}">
      <div class="countries-staff-card-head"><div class="countries-staff-identity">
        ${editing ? `<form class="countries-staff-name-form" data-country-staff-rename="${person.id}">
          <label class="sr-only" for="country-staff-name-${person.id}">Countries staff name</label>
          <input id="country-staff-name-${person.id}" name="name" maxlength="120" value="${escape(editingStaffDraft ?? person.name)}" required>
          <button type="submit" class="button primary">Save</button>
          <button type="button" class="button ghost" data-country-staff-cancel="${person.id}">Cancel</button>
        </form>` : `<strong>${escape(person.name)}</strong>`}
        <small>${person.country_count} countr${person.country_count === 1 ? 'y' : 'ies'} · ${person.user_id ? `Linked to ${escape(person.account_name || 'Hub account')}` : 'Not linked'}</small>
      </div>${editing ? '' : `<div class="countries-staff-card-actions">
        <button type="button" class="countries-staff-edit" data-country-staff-edit="${person.id}" aria-label="Edit ${escape(person.name)}’s name" title="Edit name">
          <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg>
        </button>
        <button type="button" class="countries-staff-remove" data-country-staff-delete="${person.id}" aria-label="Remove ${escape(person.name)} from Countries staff" title="Remove from Countries staff">×</button>
      </div>`}</div>
      <form class="countries-staff-link" data-country-staff-link="${person.id}"><label class="sr-only" for="country-staff-account-${person.id}">Hub account for ${escape(person.name)}</label>
        <select id="country-staff-account-${person.id}" name="user_id">${accountOptions(person.user_id, person.id)}</select>
        <button type="submit" class="button ghost">Save link</button>
        ${person.user_id ? `<button type="button" class="button ghost" data-country-staff-unlink="${person.id}">Unlink</button>` : ''}
      </form>
    </article>`;
  }

  function renderStaffCard(staffId, focusName = false) {
    const person = (data.staff || []).find((item) => item.id === staffId);
    const card = root.querySelector(`[data-country-staff-row="${staffId}"]`);
    if (!person || !card) return;
    const selectedAccount = card.querySelector('[data-country-staff-link] select')?.value;
    card.outerHTML = staffCardMarkup(person);
    const updated = root.querySelector(`[data-country-staff-row="${staffId}"]`);
    if (selectedAccount !== undefined) updated.querySelector('[data-country-staff-link] select').value = selectedAccount;
    if (canAnimate()) updated?.querySelector('.countries-staff-name-form, .countries-staff-identity strong')?.animate(
      [{ opacity: 0, transform: 'translateY(-5px)' }, { opacity: 1, transform: 'translateY(0)' }],
      { duration: 180, easing: 'ease-out' });
    if (focusName) {
      const input = updated?.querySelector('[data-country-staff-rename] input[name="name"]');
      input?.focus();
      input?.select();
    } else updated?.querySelector('[data-country-staff-edit]')?.focus();
  }

  function renderManagerTools() {
    const outlet = root.querySelector('[data-country-manager-tools]');
    if (!outlet || !data.manage || viewMode !== 'staff') {
      if (outlet) renderHTML(outlet, '');
      return;
    }
    const staff = data.staff || [];
    const unlinked = staff.filter((person) => person.user_id === null).length;
    const priorIds = new Set([...outlet.querySelectorAll('[data-country-staff-row]')].map((card) => card.dataset.countryStaffRow));
    const accountDrafts = new Map([...outlet.querySelectorAll('[data-country-staff-link]')].map((form) =>
      [form.dataset.countryStaffLink, form.elements.user_id.value]));
    root.querySelector('[data-country-staff-count]').textContent = `${staff.length} staff · ${unlinked} unlinked`;
    renderHTML(outlet, `<div class="countries-staff-manager">
      <div class="countries-staff-body">
        <p>Removing a roster member unassigns their countries but keeps every country and check.</p>
        <form class="countries-staff-new" data-country-staff-new>
          <label>Staff name<input name="name" maxlength="120" placeholder="Name" required></label>
          <label>Hub account (optional)<select name="user_id">${accountOptions(null)}</select></label>
          <button type="submit" class="button primary">Add staff +</button>
        </form>
        <div class="countries-staff-grid">${staff.length ? staff.map(staffCardMarkup).join('') : '<p class="countries-staff-empty">No Countries staff yet. Add a name above to get started.</p>'}</div>
      </div>
    </div>`);
    outlet.querySelectorAll('[data-country-staff-link]').forEach((form) => {
      const draft = accountDrafts.get(form.dataset.countryStaffLink);
      if (draft !== undefined && [...form.elements.user_id.options].some((option) => option.value === draft)) {
        form.elements.user_id.value = draft;
      }
    });
    if (canAnimate()) outlet.querySelectorAll('[data-country-staff-row]').forEach((card, index) => {
      if (!priorIds.has(card.dataset.countryStaffRow) && index < 16) card.animate(
        [{ opacity: 0, transform: 'translateY(7px)' }, { opacity: 1, transform: 'translateY(0)' }],
        { duration: 200, delay: Math.min(index, 8) * 15, easing: 'cubic-bezier(.22, 1, .36, 1)' });
    });
  }

  function newCountryFormMarkup(setCode = null) {
    return `<form data-country-new ${setCode === null ? '' : `data-country-set-new="${escape(setCode)}"`} class="countries-new-form">
      <strong>New country${setCode === null ? '' : ` in ${escape(setName(setCode))}`}</strong>
      <label>Country<input name="name" maxlength="180" placeholder="Country name" required></label>
      <label>Countries staff<select name="staff_id">${staffOptions(null)}</select></label>
      <label>Set<select name="set_code" required>${setOptions(setCode ?? '', setCode === null)}</select></label>
      <label>Update cycle<select name="cycle_months"><option value="">Not scheduled</option><option value="3">Every 90 days (3-month)</option><option value="6">Every 180 days (6-month)</option></select></label>
      <input type="hidden" name="active" value="1">
      <button type="submit" class="button primary">Add country</button>
      <button type="button" class="button ghost" ${setCode === null ? 'data-country-cancel-new' : 'data-country-set-cancel-new'}>Cancel</button>
    </form>`;
  }

  function setCountryMarkup(row, setCode) {
    const editing = editingSetCountryId === row.id;
    return `<article class="countries-set-member countries-set-member-${escape(rowStatus(row))}${editing ? ' is-editing' : ''}" data-country-set-member="${row.id}" data-country-set-member-search="${escape(`${row.name} ${row.owner_label}`.toLocaleLowerCase())}">
      ${editing ? `${assignmentForm(row, true)}` : `<div class="countries-set-member-summary"><strong>${escape(row.name)}</strong><small>${escape(row.owner_label)} · ${cycleLabel(row.cycle_months)}${row.active ? '' : ' · Inactive'}</small></div>
      <div class="countries-set-member-actions">
        <button type="button" class="button ghost" data-country-set-edit-country="${row.id}">Edit / assign</button>
        ${setCode === 'N' ? '' : `<button type="button" class="button ghost" data-country-set-remove-country="${row.id}">Remove from set</button>`}
        <button type="button" class="button ghost countries-delete-country" data-country-set-delete-country="${row.id}" aria-label="Delete ${escape(row.name)} permanently">Delete</button>
      </div>`}
    </article>`;
  }

  function setCardMarkup(item) {
    const editing = editingSetCode === item.code;
    const expanded = expandedSetCard === item.code;
    const rows = (data.countries || []).filter((country) => setKey(country) === item.code);
    const count = rows.length;
    return `<article class="countries-set-card${editing ? ' is-editing' : ''}${expanded ? ' is-expanded' : ''}" data-country-set-card="${escape(item.code)}">
      <div class="countries-set-card-head">${editing ? `<form data-country-set-rename="${escape(item.code)}" class="countries-set-name-form">
        <label class="sr-only" for="country-set-name-${escape(item.code)}">Set name</label>
        <input id="country-set-name-${escape(item.code)}" name="name" maxlength="100" value="${escape(editingSetDraft ?? item.name)}" required>
        <button type="submit" class="button primary">Save</button>
        <button type="button" class="button ghost" data-country-set-cancel="${escape(item.code)}">Cancel</button>
      </form>` : `<div class="countries-set-card-identity"><strong>${escape(item.name)}</strong><small>${count} countr${count === 1 ? 'y' : 'ies'}</small></div>
        <div class="countries-set-card-actions"><button type="button" class="countries-set-expand" data-country-set-expand="${escape(item.code)}" aria-expanded="${expanded ? 'true' : 'false'}" aria-label="${expanded ? 'Collapse' : 'Expand'} ${escape(item.name)} countries" title="Manage countries">${chevron}</button>
        ${item.code === 'N' ? '' : `<button type="button" class="countries-staff-edit" data-country-set-edit="${escape(item.code)}" aria-label="Edit ${escape(item.name)}" title="Edit set name">
          <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg></button>
          <button type="button" class="countries-staff-remove" data-country-set-delete="${escape(item.code)}" aria-label="Delete ${escape(item.name)}" title="Delete set">×</button>`}</div>`}</div>
      ${expanded ? `<div class="countries-set-card-body" data-country-set-card-body>
        <div class="countries-set-member-toolbar"><label class="sr-only" for="country-set-search">Find a country in ${escape(item.name)}</label><input id="country-set-search" data-country-set-search type="search" placeholder="Find country or staff" value="${escape(setSearch)}">
          <button type="button" class="button ghost" data-country-set-add-country="${escape(item.code)}">Add country +</button></div>
        ${addingToSet === item.code ? newCountryFormMarkup(item.code) : ''}
        <div class="countries-set-member-grid">${rows.length ? rows.map((row) => setCountryMarkup(row, item.code)).join('') : '<p class="countries-staff-empty">No countries in this set yet.</p>'}</div>
      </div>` : ''}
    </article>`;
  }

  function renderSetTools() {
    const outlet = root.querySelector('[data-country-set-tools]');
    if (!outlet || !data.manage || viewMode !== 'sets') { if (outlet) renderHTML(outlet, ''); return; }
    const draft = outlet.querySelector('[data-country-new-set] input[name="name"]')?.value || '';
    const activeForm = outlet.querySelector('[data-country-set-card-body] [data-country-assignment], [data-country-set-card-body] [data-country-set-new]');
    const countryDraft = activeForm ? {
      selector: activeForm.hasAttribute('data-country-assignment')
        ? `[data-country-set-card-body] [data-country-assignment="${activeForm.dataset.countryAssignment}"]`
        : `[data-country-set-card-body] [data-country-set-new="${activeForm.dataset.countrySetNew}"]`,
      name: activeForm.elements.name.value, staff: activeForm.elements.staff_id.value,
      set: activeForm.elements.set_code.value, cycle: activeForm.elements.cycle_months.value,
      active: activeForm.elements.active?.checked,
    } : null;
    renderHTML(outlet, `<div class="countries-set-manager">
      <form data-country-new-set class="countries-set-new"><label>New set name<input name="name" maxlength="100" placeholder="For example, Europe" required value="${escape(draft)}"></label>
        <button type="submit" class="button primary">Add set +</button></form>
      <div class="countries-set-manager-grid">${[...(data.sets || []), { code: 'N', name: 'No set' }].map(setCardMarkup).join('')}</div>
    </div>`);
    if (countryDraft) {
      const restored = outlet.querySelector(countryDraft.selector);
      if (restored) {
        restored.elements.name.value = countryDraft.name;
        restored.elements.staff_id.value = countryDraft.staff;
        restored.elements.set_code.value = countryDraft.set;
        restored.elements.cycle_months.value = countryDraft.cycle;
        if (restored.elements.active?.type === 'checkbox') restored.elements.active.checked = countryDraft.active;
      }
    }
    filterSetMembers();
  }

  function filterSetMembers() {
    const query = setSearch.trim().toLocaleLowerCase();
    root.querySelectorAll('[data-country-set-member]').forEach((card) => {
      card.hidden = Boolean(query && !card.dataset.countrySetMemberSearch.includes(query));
    });
  }

  function renderSourceConflicts() {
    const outlet = root.querySelector('[data-country-source-conflicts]');
    const conflicts = viewMode === 'manage' && data.manage ? data.source_conflicts || [] : [];
    renderHTML(outlet, conflicts.length ? `<details class="countries-manager-note countries-source-note"><summary>${conflicts.length} source-sheet conflicts kept for review</summary>
      <ul>${conflicts.map((item) => `<li>${escape(item.country)} appears on ${escape(item.sheet)}’s sheet; the master list says ${escape(item.master_owner || 'unassigned')}.</li>`).join('')}</ul></details>` : '');
  }

  function checkedIndicator(component) {
    const label = component.signed_off_on ? `Checked on ${dateLabel(component.signed_off_on)}` : 'Checked';
    return `<span class="countries-component-review-checked" role="img" aria-label="${escape(label)}" title="${escape(label)}"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9.25"/><path d="m6.75 12 3.5 3.5 7-7"/></svg></span>`;
  }

  const noteSymbol = '<svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 1.75h7l3 3v9.5H3z"/><path d="M10 1.75v3h3M5.5 8h5M5.5 10.5h4"/></svg>';
  function noteIndicator(value, reviewer = false) {
    const note = String(value || '').trim();
    if (!note) return '';
    const label = reviewer ? 'Reviewer note' : 'Note';
    return `<span class="countries-component-review-note${reviewer ? ' countries-component-review-note-changes' : ''}" role="img" aria-label="${label} available" title="${label}: ${escape(note.replace(/\s+/g, ' ').slice(0, 180))}">${noteSymbol}</span>`;
  }

  function noteMessage(value, reviewer = false) {
    if (!String(value || '').trim()) return '';
    return `<p class="countries-review-note${reviewer ? ' countries-review-note-changes' : ''}"><strong>${noteIndicator(value, reviewer)}${reviewer ? 'Reviewer note' : 'Note'}</strong> ${escape(value)}</p>`;
  }

  function componentSummary(key, component) {
    const state = status(component);
    const hasSymbols = component.signed_off || awaitingCheck(component) || component.changes_requested || String(component.review_note || '').trim();
    const review = component.changes_requested ? ' · Changes requested'
      : component.signed_off ? ' · Checked' : awaitingCheck(component) ? ' · Awaiting check' : '';
    return `<span class="countries-component countries-component-${escape(state)}" title="${escape(labels[key])}: ${escape(statusLabels[state])}${escape(review)}; updated ${escape(dateLabel(component.updated_on))}${component.actioned_on ? `; actioned ${escape(dateLabel(component.actioned_on))}` : ''}">
      <span class="countries-component-name countries-component-name-${escape(key)}">${escape(shortLabels[key])}</span>
      <strong>${component.updated_on ? escape(dateLabel(component.updated_on)) : '—'}</strong>
      <small class="countries-component-meta"><span>${escape(statusLabels[state])}</span>
        ${hasSymbols ? '<span class="countries-component-symbols">' : ''}
        ${component.signed_off || awaitingCheck(component) || component.changes_requested ? `<span class="countries-component-review-group">
        ${component.signed_off ? checkedIndicator(component) : ''}
        ${awaitingCheck(component) ? '<span class="countries-group-attention countries-component-review-pending" role="img" aria-label="Check pending" title="Check pending"><svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="8" cy="8" r="6"/><path d="M8 4.5v3.8l2.4 1.4"/></svg></span>' : ''}
        ${component.changes_requested ? '<span class="countries-component-review-changes" role="img" aria-label="Changes requested" title="Changes requested"><svg viewBox="0 0 16 16" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 5.5h6a3.5 3.5 0 0 1 0 7H7"/><path d="m5.5 3-2.5 2.5L5.5 8"/></svg></span>' : ''}
        ${component.changes_requested ? noteIndicator(component.changes_note, true) : ''}
        </span>` : ''}
        ${noteIndicator(component.review_note)}
        ${hasSymbols ? '</span>' : ''}
      </small>
    </span>`;
  }

  function assignmentForm(row, inSet = false) {
    if (!data.manage) return '';
    return `<form class="countries-assignment-form" data-country-assignment="${row.id}">
      <label>Country name<input name="name" maxlength="180" required value="${escape(row.name)}"></label>
      <label>Countries staff<select name="staff_id">${staffOptions(row.staff_id)}</select></label>
      <label>Set<select name="set_code" required>${setOptions(row.set_code)}</select></label>
      <label>Update cycle<select name="cycle_months"><option value="" ${row.cycle_months === null ? 'selected' : ''}>Not scheduled</option><option value="3" ${row.cycle_months === 3 ? 'selected' : ''}>Every 90 days (3-month)</option><option value="6" ${row.cycle_months === 6 ? 'selected' : ''}>Every 180 days (6-month)</option></select></label>
      <label class="countries-inline-checkbox"><input type="checkbox" name="active" ${row.active ? 'checked' : ''}> Active</label>
      <button class="button ghost" type="submit">Save assignment</button>
      ${inSet ? '<button type="button" class="button ghost" data-country-set-edit-cancel>Cancel</button>' : ''}
    </form>`;
  }

  function componentForm(row, key) {
    const component = row.components[key];
    const canEditWork = !readOnly;
    const canReview = data.can_manage && data.manage;
    const pending = awaitingCheck(component);
    const responseKey = `${row.id}:${key}:${component.changes_requested ? 'requested' : 'completed'}`;
    const responseOpen = expandedResponses.has(responseKey);
    const reviewLabel = component.changes_requested ? 'Changes requested' : component.signed_off ? 'Checked'
      : pending ? 'Awaiting check' : 'Not sent for checking';
    return `<form class="countries-work-card countries-work-card-${escape(status(component))}" data-country-component="${row.id}:${key}">
      <div class="countries-work-heading"><strong>${escape(labels[key])}</strong><span class="countries-status countries-status-${escape(status(component))}">${escape(statusLabels[status(component)])}</span></div>
      <div class="countries-work-fields">
        <label>Last updated<input type="date" name="updated_on" value="${escape(component.updated_on || '')}" ${canEditWork ? '' : 'disabled'}></label>
        <span class="countries-review-state ${component.changes_requested ? 'countries-review-state-changes' : pending ? 'countries-review-state-pending' : ''}">${component.signed_off ? checkedIndicator(component) : ''}${escape(reviewLabel)}</span>
        ${component.due_on ? `<small class="countries-due">Due by ${escape(dateLabel(component.due_on))}</small>` : '<small class="countries-due">No update date set</small>'}
      </div>
      ${canEditWork ? `<label>Note<textarea name="review_note" aria-label="Note" rows="2" maxlength="4000" placeholder="Optional note">${escape(component.review_note || '')}</textarea></label>` : noteMessage(component.review_note)}
      ${canEditWork ? `<div class="countries-work-actions"><button class="button ghost" type="submit" name="action" value="save_update">Save update</button>
        ${!pending && !component.changes_requested ? '<button class="button primary" type="submit" name="action" value="request_check">Request check</button>' : ''}</div>` : ''}
      ${component.changes_requested || component.actioned_on ? `<div class="countries-changes-panel countries-changes-response${component.changes_requested ? '' : ' countries-completed-response'}" data-country-changes-response>
        <button type="button" class="countries-response-toggle" data-country-response-toggle="${responseKey}" aria-expanded="${responseOpen}" aria-controls="country-response-${row.id}-${key}">
          <strong>${component.changes_requested ? 'Requested changes' : 'Completed changes'}</strong><span class="countries-chevron${responseOpen ? ' is-open' : ''}" aria-hidden="true">${chevron}</span>
        </button>
        <div class="countries-response-body" id="country-response-${row.id}-${key}" data-country-response-body ${responseOpen ? '' : 'hidden'}>
        ${noteMessage(component.changes_note, true)}
        ${component.actioned_on && (!component.changes_requested || !canEditWork) ? `<small class="countries-actioned-on">Actioned on ${escape(dateLabel(component.actioned_on))}</small>` : ''}
        ${component.changes_requested && canEditWork ? `<label>Actioned on<input type="date" name="actioned_on" value="${londonToday()}" max="${londonToday()}"></label>
          <div class="countries-work-actions"><button class="button primary" type="submit" name="action" value="confirm_complete">Confirm complete</button></div>
          <small>Saves your update and sends it back for checking.</small>` : ''}
        </div>
      </div>` : ''}
      ${canReview && (pending || component.signed_off || component.changes_requested) ? `<div class="countries-review-fields">
        ${component.signed_off_on ? `<small class="countries-reviewed-on">Checked on ${escape(dateLabel(component.signed_off_on))}</small>` : ''}
        ${component.legacy_staff_checked !== null && component.legacy_staff_checked !== component.signed_off ? '<small class="countries-legacy-warning">The legacy staff-sheet check differs from the master list. The master list was kept.</small>' : ''}
        ${pending || component.changes_requested ? `<div class="countries-review-actions">${pending
          ? `<button class="button primary" type="submit" name="action" value="approve_check">Mark checked</button><button class="button ghost" type="button" data-country-request-changes aria-expanded="false" aria-controls="country-changes-${row.id}-${key}">Request changes</button>`
          : ''}<button class="button ghost countries-cancel-check" type="submit" name="action" value="cancel_check">Cancel check</button></div>` : ''}
        ${pending ? `<div class="countries-changes-panel" id="country-changes-${row.id}-${key}" data-country-changes-panel hidden>
          <label><span class="countries-note-label"><span class="countries-component-review-note countries-component-review-note-changes" aria-hidden="true">${noteSymbol}</span> Reviewer note <small>optional</small></span><textarea name="changes_note" aria-label="Reviewer note" rows="2" maxlength="4000" placeholder="Explain any changes needed (optional)"></textarea></label>
          <div class="countries-review-actions"><button class="button countries-request-changes-confirm" type="submit" name="action" value="request_changes">Send changes request</button><button class="button ghost" type="button" data-country-cancel-changes>Cancel</button></div>
        </div>` : ''}
      </div>` : ''}
    </form>`;
  }

  function detail(row) {
    return `<div class="countries-detail" data-country-detail="${row.id}">
      <div class="countries-detail-summary"><strong>${escape(row.name)}</strong><span>${escape(row.owner_label)} · ${escape(setName(setKey(row)))} · ${cycleLabel(row.cycle_months)}</span></div>
      ${assignmentForm(row)}
      <div class="countries-work-grid">${componentKeys.map((key) => componentForm(row, key)).join('')}</div>
    </div>`;
  }

  function countryCard(row, { alphabetical = false } = {}) {
    const open = Number(openId) === row.id;
    return `<article class="countries-row-wrap countries-row-wrap-${escape(rowStatus(row))}${open ? ' countries-row-wrap-open' : ''}" data-country-row="${row.id}"${alphabetical ? ' role="listitem"' : ''}>
      <button type="button" class="countries-row" data-country-toggle="${row.id}" aria-expanded="${open ? 'true' : 'false'}">
        <span class="countries-card-heading">
          <span class="countries-country-cell"><strong>${escape(row.name)}</strong>${row.active ? '' : '<small>Inactive</small>'}${alphabetical ? `<small class="countries-list-context">${escape(row.owner_label)} · ${escape(setName(setKey(row)))}</small>` : ''}</span>
          <span class="countries-chevron ${open ? 'is-open' : ''}" aria-hidden="true">${chevron}</span>
        </span>
        <span class="countries-card-components">${componentKeys.map((key) => componentSummary(key, row.components[key])).join('')}</span>
      </button>${open ? detail(row) : ''}
    </article>`;
  }

  function groupMarkup(level, key, title, rows, children, autoOpen, note = '') {
    const expanded = level === 'owner' ? expandedOwners : level === 'manager-set' ? expandedManagerSets : expandedMineSets;
    const open = expanded.has(key) || (autoOpen && !suppressedAutoOpen.has(`${level}:${key}`));
    const owner = level === 'owner';
    const setCode = owner ? '' : (level === 'mine-set' ? key : JSON.parse(key)[1]);
    const setPosition = (data.sets || []).findIndex((item) => item.code === setCode);
    const [accent, background, hover] = setPosition < 0 ? ['#9baab4', '#f7f9fa', '#eef2f4'] : setPalette[setPosition % setPalette.length];
    return `<section class="${owner ? 'countries-owner-group' : 'countries-set-group'}" data-country-group="${escape(`${level}:${key}`)}" ${owner ? '' : `data-country-set="${escape(setCode)}" style="--countries-set-accent:${accent};--countries-set-bg:${background};--countries-set-hover:${hover}"`}>
      <button type="button" class="countries-group-toggle" data-country-group-toggle data-country-group-level="${level}" data-country-group-key="${escape(key)}" aria-expanded="${open ? 'true' : 'false'}">
        <span class="countries-group-name"><strong>${escape(title)}</strong>${note ? `<small>${escape(note)}</small>` : ''}</span>
        <span class="countries-group-summary">${groupSummary(rows)}<span class="countries-group-chevron ${open ? 'is-open' : ''}" aria-hidden="true">${chevron}</span></span>
      </button>
      ${open ? `<div class="countries-group-body" data-country-group-body>${children()}</div>` : ''}
    </section>`;
  }

  function setGroups(rows, owner, autoOpen) {
    const groups = new Map();
    rows.forEach((row) => {
      const key = setKey(row);
      if (!groups.has(key)) groups.set(key, []);
      groups.get(key).push(row);
    });
    const order = new Map((data.sets || []).map((item, index) => [item.code, index]));
    return `<div class="countries-set-groups">${[...groups].sort(([left], [right]) =>
      (order.get(left) ?? 9999) - (order.get(right) ?? 9999)).map(([key, setRows]) => {
      const stateKey = owner === null ? key : JSON.stringify([owner, key]);
      return groupMarkup(owner === null ? 'mine-set' : 'manager-set', stateKey, setName(key), setRows,
        () => `<div class="countries-card-grid">${setRows.map((row) => countryCard(row)).join('')}</div>`, autoOpen, setNote(setRows));
    }).join('')}</div>`;
  }

  function renderList({ animate = false } = {}) {
    const query = root.querySelector('[data-country-search]').value.trim().toLocaleLowerCase();
    const directoryView = viewMode === 'all';
    const filter = directoryView ? 'all' : statusFilter.value;
    const selectedSet = root.querySelector('[data-country-set-filter]').value;
    const activeOnly = viewMode === 'manage' && summaryFilters.includes(filter);
    const rows = (data.countries || []).filter((row) => {
      if (query && !`${row.name} ${row.owner_label} ${row.legacy_owner_name || ''}`.toLocaleLowerCase().includes(query)) return false;
      if (selectedSet !== 'all' && setKey(row) !== selectedSet) return false;
      if (activeOnly && !row.active) return false;
      if (filter === 'unlinked') return row.assignee_user_id === null;
      if (filter === 'all') return true;
      if (filter === 'awaiting_review') return componentKeys.some((key) => awaitingCheck(row.components?.[key]));
      if (filter === 'changes_requested') return componentKeys.some((key) => row.components?.[key]?.changes_requested);
      if (filter === 'attention') return componentKeys.some((key) => needsAttention(row.components?.[key]));
      return componentKeys.some((key) => status(row.components?.[key]) === filter);
    });
    const outlet = root.querySelector('[data-country-list]');
    const previous = new Map();
    const previousGroups = new Set();
    if (animate && canAnimate()) outlet.querySelectorAll('[data-country-row]').forEach((card) => {
      const rect = card.getBoundingClientRect();
      previous.set(card.dataset.countryRow, { left: rect.left, top: rect.top });
    });
    if (animate && canAnimate()) outlet.querySelectorAll('[data-country-group]').forEach((group) => previousGroups.add(group.dataset.countryGroup));
    if (!rows.length) {
      renderHTML(outlet, `<div class="countries-empty"><strong>No countries to show</strong><span>${directoryView ? 'Try a different country, person or set.' : data.manage ? 'Try a different filter, or add a country.' : 'Your assigned countries will appear here once a manager links them to your account.'}</span></div>`);
      if (animate && canAnimate()) outlet.firstElementChild?.animate([{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 200, easing: 'ease-out' });
      return;
    }
    const autoOpen = Boolean(query || filter !== 'all' || selectedSet !== 'all') && rows.length <= 30;
    if (directoryView) {
      sortByCountryName(rows);
      renderHTML(outlet, `<p class="countries-result-count">${rows.length} matching countr${rows.length === 1 ? 'y' : 'ies'} · A–Z</p>
        <table class="data-table countries-directory-table" aria-label="Country assignments">
          <thead><tr><th scope="col">Country</th><th scope="col">Assigned to</th></tr></thead>
          <tbody>${rows.map((row) => `<tr data-country-row="${row.id}"><td><strong>${escape(row.name)}</strong></td><td>${escape(row.owner_label)}</td></tr>`).join('')}</tbody>
        </table>`);
    } else if (data.manage && viewMode === 'manage' && manageLayout === 'alphabetical') {
      sortByCountryName(rows);
      renderHTML(outlet, `<p class="countries-result-count">${rows.length} matching countr${rows.length === 1 ? 'y' : 'ies'} · A–Z</p>
        <div class="countries-card-grid countries-alphabetical-list" role="list" aria-label="Countries in alphabetical order">${rows.map((row) => countryCard(row, { alphabetical: true })).join('')}</div>`);
    } else if (data.manage) {
      const owners = new Map();
      rows.forEach((row) => {
        const key = ownerKey(row);
        if (!owners.has(key)) owners.set(key, { name: row.owner_label, unlinked: row.assignee_user_id === null, rows: [] });
        owners.get(key).rows.push(row);
      });
      const sorted = [...owners].sort(([, left], [, right]) => Number(left.unlinked) - Number(right.unlinked) || left.name.localeCompare(right.name));
      renderHTML(outlet, `<p class="countries-result-count">${rows.length} matching countr${rows.length === 1 ? 'y' : 'ies'} across ${owners.size} owner ${owners.size === 1 ? 'group' : 'groups'}</p>
        <div class="countries-owner-groups">${sorted.map(([key, group]) => groupMarkup('owner', key, group.name, group.rows,
          () => setGroups(group.rows, key, autoOpen), autoOpen, group.unlinked ? 'Unlinked or unassigned' : '')).join('')}</div>`);
    } else {
      const sets = new Set(rows.map(setKey));
      renderHTML(outlet, `<p class="countries-result-count">${rows.length} matching countr${rows.length === 1 ? 'y' : 'ies'} across ${sets.size} ${sets.size === 1 ? 'set' : 'sets'}</p>
        ${setGroups(rows, null, autoOpen)}`);
    }
    if (animate) { animateGroups(previousGroups); animateCards(previous); }
  }

  function renderCreate() {
    const outlet = root.querySelector('[data-country-create]');
    if (viewMode !== 'manage' || !data.manage || !createOpen) { renderHTML(outlet, ''); return; }
    const existing = outlet.querySelector('[data-country-new]');
    const draft = existing ? {
      name: existing.elements.name.value, staff: existing.elements.staff_id.value,
      set: existing.elements.set_code.value, cycle: existing.elements.cycle_months.value,
    } : null;
    renderHTML(outlet, newCountryFormMarkup());
    if (draft) {
      const form = outlet.querySelector('[data-country-new]');
      form.elements.name.value = draft.name;
      form.elements.staff_id.value = draft.staff;
      form.elements.set_code.value = draft.set;
      form.elements.cycle_months.value = draft.cycle;
    } else outlet.querySelector('input[name=name]')?.focus();
    if (canAnimate()) {
      outlet.firstElementChild?.animate([{ opacity: 0, transform: 'translateY(-8px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 220, easing: 'ease-out' });
    }
  }

  function render({ animateList = !hasRendered } = {}) {
    const staffView = viewMode === 'staff';
    const setsView = viewMode === 'sets';
    const directoryView = viewMode === 'all';
    root.querySelector('[data-country-register]').hidden = staffView || setsView;
    root.querySelector('[data-country-staff-page]')?.toggleAttribute('hidden', !staffView);
    root.querySelector('[data-country-sets-page]')?.toggleAttribute('hidden', !setsView);
    root.querySelector('[data-country-stats]').hidden = staffView || setsView || directoryView;
    root.querySelector('[data-country-eyebrow]').textContent = directoryView ? 'ASSIGNMENT DIRECTORY' : viewMode === 'manage' ? 'TEAM REGISTER' : 'MY ASSIGNMENTS';
    root.querySelector('[data-country-title]').textContent = directoryView ? 'All country assignments' : viewMode === 'manage' ? 'All country profiles' : 'Assigned to you';
    root.querySelector('[data-country-add]').hidden = viewMode !== 'manage';
    statusFilter.hidden = directoryView;
    root.querySelector('label[for="country-filter"]').hidden = directoryView;
    const layoutPicker = root.querySelector('[data-country-layout-picker]');
    if (layoutPicker) {
      layoutPicker.hidden = viewMode !== 'manage' || !data.can_manage || !data.manage;
      layoutPicker.querySelector('select').value = manageLayout;
    }
    const section = sectionForView(viewMode);
    sectionViews[section] = viewMode;
    root.querySelectorAll('[data-country-section]').forEach((button) => {
      button.setAttribute('aria-pressed', String(button.dataset.countrySection === section));
    });
    root.querySelectorAll('[data-country-tabs]').forEach((tabs) => {
      tabs.hidden = tabs.dataset.countryTabs !== section;
    });
    root.querySelectorAll('[data-country-view]').forEach((tab) => {
      const selected = tab.dataset.countryView === viewMode;
      tab.setAttribute('aria-selected', String(selected));
      tab.tabIndex = selected ? 0 : -1;
    });
    root.querySelector('[data-country-content]').setAttribute('aria-labelledby', `country-tab-${viewMode}`);
    if (directoryView) renderHTML(root.querySelector('[data-country-stats]'), '');
    else renderStats();
    //renderSourceConflicts();
    renderManagerTools();
    renderSetTools();
    renderCreate();
    const setFilter = root.querySelector('[data-country-set-filter]');
    const selectedSet = setFilter.value;
    renderHTML(setFilter, `<option value="all">All sets</option>${(data.sets || []).map((item) => `<option value="${escape(item.code)}">${escape(item.name)}</option>`).join('')}<option value="N">No set</option>`);
    if ([...setFilter.options].some((option) => option.value === selectedSet)) setFilter.value = selectedSet;
    if (staffView || setsView) renderHTML(root.querySelector('[data-country-list]'), '');
    else renderList({ animate: animateList });
    if (lastRenderedView !== null && lastRenderedView !== viewMode && canAnimate()) {
      root.querySelector(staffView ? '[data-country-staff-page]' : setsView ? '[data-country-sets-page]' : '[data-country-register]')?.animate(
        [{ opacity: 0, transform: 'translateY(8px)' }, { opacity: 1, transform: 'translateY(0)' }],
        { duration: 240, easing: 'cubic-bezier(.22, 1, .36, 1)' });
    }
    lastRenderedView = viewMode;
    hasRendered = true;
  }

  const editingLive = () => editingStaffId !== null || editingSetCode !== null || hasOpenReviewDraft()
    || (root.contains(document.activeElement) && document.activeElement?.closest('form'));
  async function refresh() {
    if (loading || editingLive()) { liveUpdateWaiting = true; return; }
    liveUpdateWaiting = false;
    loading = true;
    try {
      const requestedView = viewMode;
      const response = await api(`/api/countries?view=${requestedView}`);
      if (editingLive() || requestedView !== viewMode) { liveUpdateWaiting = true; return; }
      if (JSON.stringify(data) === JSON.stringify(response.data)) return;
      data = response.data;
      render();
    } finally {
      loading = false;
      if (liveUpdateWaiting && !editingLive()) window.setTimeout(() => refresh().catch(() => {}), 130);
    }
  }

  async function save(path, body, message) {
    const response = await api(path, { method: 'POST', body });
    data = response.data;
    if (path === '/api/countries/sets') {
      const newSetInput = root.querySelector('[data-country-new-set] input[name="name"]');
      if (newSetInput) newSetInput.value = '';
    }
    if (!path.startsWith('/api/countries/staff') && !path.startsWith('/api/countries/sets')) {
      createOpen = false;
      editingSetCountryId = null;
      addingToSet = null;
    }
    if (/^\/api\/countries\/staff\/\d+$/.test(path)) {
      editingStaffId = null;
      editingStaffDraft = null;
    }
    if (path.startsWith('/api/countries/sets')) {
      editingSetCode = null;
      editingSetDraft = null;
    }
    liveUpdateWaiting = false;
    if (['request_changes', 'confirm_complete', 'cancel_check'].includes(body.action)) {
      const componentPath = path.match(/^\/api\/countries\/(\d+)\/components\/([a-z_]+)/);
      if (componentPath) for (const state of ['requested', 'completed']) expandedResponses.delete(`${componentPath[1]}:${componentPath[2]}:${state}`);
    }
    render();
    animateSavedCard(path);
    toast(message);
  }

  const countryPayload = (row, overrides = {}) => ({
    name: row.name, staff_id: row.staff_id, set_code: row.set_code,
    cycle_months: row.cycle_months, active: row.active, ...overrides,
  });

  async function switchView(next) {
    if (!allowedViews.includes(next)) return;
    const request = ++viewRequest;
    const workspace = root.querySelector('[data-country-workspace]');
    if (viewMode === next) { workspace.removeAttribute('aria-busy'); return; }
    workspace.setAttribute('aria-busy', 'true');
    try {
      const response = await api(`/api/countries?view=${next}`);
      // A slower, earlier request must never replace the most recent choice.
      if (request !== viewRequest) return;
      data = response.data;
      viewMode = next;
      openId = null;
      createOpen = false;
      editingStaffId = null;
      editingStaffDraft = null;
      editingSetCode = null;
      editingSetDraft = null;
      editingSetCountryId = null;
      addingToSet = null;
      liveUpdateWaiting = false;
      expandedResponses.clear();
      history.replaceState(null, '', `${location.pathname}?view=${next}`);
      render({ animateList: true });
    } catch (error) {
      if (request === viewRequest) toast('Could not switch view', error.message, 'error');
    } finally {
      if (request === viewRequest) workspace.removeAttribute('aria-busy');
    }
  }

  root.addEventListener('click', async (event) => {
    const statButton = event.target.closest('[data-country-stat-filter]');
    if (statButton && viewMode === 'manage' && data.manage) {
      const filter = statButton.dataset.countryStatFilter;
      statusFilter.value = statusFilter.value === filter ? 'all' : filter;
      statusFilter.dispatchEvent(new Event('change', { bubbles: true }));
      return;
    }
    const responseToggle = event.target.closest('[data-country-response-toggle]');
    if (responseToggle) {
      const panel = responseToggle.closest('[data-country-changes-response]')?.querySelector('[data-country-response-body]');
      if (!panel || panel.dataset.animating === '1') return;
      const opening = panel.hidden;
      panel.dataset.animating = '1';
      responseToggle.setAttribute('aria-expanded', String(opening));
      responseToggle.querySelector('.countries-chevron')?.classList.toggle('is-open', opening);
      if (opening) expandedResponses.add(responseToggle.dataset.countryResponseToggle);
      else expandedResponses.delete(responseToggle.dataset.countryResponseToggle);
      if (opening) panel.hidden = false;
      await animateDetail(panel, opening);
      if (!opening) panel.hidden = true;
      delete panel.dataset.animating;
      return;
    }
    const changesToggle = event.target.closest('[data-country-request-changes], [data-country-cancel-changes]');
    if (changesToggle) {
      const form = changesToggle.closest('[data-country-component]');
      const panel = form?.querySelector('[data-country-changes-panel]');
      const launcher = form?.querySelector('[data-country-request-changes]');
      if (!panel || panel.dataset.animating === '1') return;
      const opening = changesToggle.matches('[data-country-request-changes]') && panel.hidden;
      panel.dataset.animating = '1';
      launcher.setAttribute('aria-expanded', opening ? 'true' : 'false');
      if (opening) panel.hidden = false;
      await animateDetail(panel, opening);
      if (!opening) panel.hidden = true;
      delete panel.dataset.animating;
      if (opening) panel.querySelector('textarea')?.focus();
      else launcher.focus();
      return;
    }
    const viewButton = event.target.closest('[data-country-view]');
    const sectionButton = event.target.closest('[data-country-section]');
    if (viewButton || sectionButton) {
      await switchView(viewButton ? viewButton.dataset.countryView : sectionViews[sectionButton.dataset.countrySection]);
      return;
    }
    if (event.target.closest('[data-country-add]')) { createOpen = true; renderCreate(); return; }
    const expandSet = event.target.closest('[data-country-set-expand]');
    if (expandSet) {
      const code = expandSet.dataset.countrySetExpand;
      const closing = expandedSetCard === code;
      const outlet = root.querySelector(`[data-country-set-card="${code}"]`);
      if (closing) await animateDetail(outlet?.querySelector('[data-country-set-card-body]'), false);
      expandedSetCard = closing ? null : code;
      editingSetCountryId = null;
      addingToSet = null;
      setSearch = '';
      renderSetTools();
      if (!closing) await animateDetail(root.querySelector(`[data-country-set-card="${code}"] [data-country-set-card-body]`), true);
      return;
    }
    const addToSet = event.target.closest('[data-country-set-add-country]');
    if (addToSet) {
      addingToSet = addToSet.dataset.countrySetAddCountry;
      editingSetCountryId = null;
      renderSetTools();
      const form = root.querySelector('[data-country-set-new]');
      form?.querySelector('input[name="name"]')?.focus();
      await animateDetail(form, true);
      return;
    }
    if (event.target.closest('[data-country-set-cancel-new]')) {
      await animateDetail(root.querySelector('[data-country-set-new]'), false);
      addingToSet = null;
      renderSetTools();
      return;
    }
    const editSetCountry = event.target.closest('[data-country-set-edit-country]');
    if (editSetCountry) {
      editingSetCountryId = Number(editSetCountry.dataset.countrySetEditCountry);
      addingToSet = null;
      renderSetTools();
      const form = root.querySelector(`[data-country-set-card-body] [data-country-assignment="${editingSetCountryId}"]`);
      form?.querySelector('input[name="name"]')?.focus();
      await animateDetail(form, true);
      return;
    }
    if (event.target.closest('[data-country-set-edit-cancel]')) {
      await animateDetail(root.querySelector('[data-country-set-card-body] [data-country-assignment]'), false);
      editingSetCountryId = null;
      renderSetTools();
      return;
    }
    const removeCountryFromSet = event.target.closest('[data-country-set-remove-country]');
    if (removeCountryFromSet) {
      const row = (data.countries || []).find((item) => item.id === Number(removeCountryFromSet.dataset.countrySetRemoveCountry));
      if (!row) return;
      try { await save(`/api/countries/${row.id}`, countryPayload(row, { set_code: 'N' }), `${row.name} moved to No set`); }
      catch (error) { toast('Could not remove country from set', error.message, 'error', 5000); }
      return;
    }
    const deleteCountry = event.target.closest('[data-country-set-delete-country]');
    if (deleteCountry) {
      const row = (data.countries || []).find((item) => item.id === Number(deleteCountry.dataset.countrySetDeleteCountry));
      if (!row) return;
      const approved = await confirmAction({ title: `Delete ${row.name}?`,
        message: 'This permanently removes the country, its assignment, update dates and manager checks. To keep the record, use Remove from set instead.',
        confirmLabel: 'Delete country', danger: true });
      if (!approved) return;
      try {
        const response = await api(`/api/countries/${row.id}`, { method: 'DELETE' });
        data = response.data;
        editingSetCountryId = null;
        render({ animateList: true });
        toast(`${row.name} deleted`);
      } catch (error) { toast('Could not delete country', error.message, 'error', 5000); }
      return;
    }
    const editSet = event.target.closest('[data-country-set-edit]');
    if (editSet) {
      editingSetCode = editSet.dataset.countrySetEdit;
      editingSetDraft = (data.sets || []).find((item) => item.code === editingSetCode)?.name || '';
      renderSetTools();
      const input = root.querySelector('[data-country-set-rename] input[name="name"]');
      input?.focus(); input?.select();
      return;
    }
    if (event.target.closest('[data-country-set-cancel]')) {
      editingSetCode = null;
      editingSetDraft = null;
      renderSetTools();
      return;
    }
    const removeSet = event.target.closest('[data-country-set-delete]');
    if (removeSet) {
      const item = (data.sets || []).find((set) => set.code === removeSet.dataset.countrySetDelete);
      if (!item) return;
      const count = (data.countries || []).filter((row) => row.set_code === item.code).length;
      const approved = await confirmAction({ title: `Delete ${item.name}?`,
        message: `${count} countr${count === 1 ? 'y' : 'ies'} will move to No set. Their owner, update cycle and checks will stay unchanged.`,
        confirmLabel: 'Delete set', danger: true });
      if (!approved) return;
      try {
        const response = await api(`/api/countries/sets/${item.code}`, { method: 'DELETE' });
        data = response.data;
        if (expandedSetCard === item.code) expandedSetCard = null;
        render({ animateList: true });
        toast('Country set deleted');
      } catch (error) { toast('Could not delete country set', error.message, 'error', 5000); }
      return;
    }
    if (event.target.closest('[data-country-cancel-new]')) {
      createOpen = false;
      const form = root.querySelector('[data-country-new]');
      if (form && canAnimate()) await form.animate([{ opacity: 1, transform: 'translateY(0)' }, { opacity: 0, transform: 'translateY(-8px)' }], { duration: 150, easing: 'ease-in' }).finished.catch(() => {});
      if (!createOpen) renderCreate();
      return;
    }
    const editStaff = event.target.closest('[data-country-staff-edit]');
    if (editStaff) {
      const staffId = Number(editStaff.dataset.countryStaffEdit);
      if (editingStaffId !== null && editingStaffId !== staffId) {
        const oldId = editingStaffId;
        editingStaffId = null;
        editingStaffDraft = null;
        renderStaffCard(oldId);
      }
      editingStaffId = staffId;
      editingStaffDraft = (data.staff || []).find((item) => item.id === staffId)?.name || '';
      renderStaffCard(staffId, true);
      return;
    }
    const cancelStaff = event.target.closest('[data-country-staff-cancel]');
    if (cancelStaff) {
      const staffId = Number(cancelStaff.dataset.countryStaffCancel);
      editingStaffId = null;
      editingStaffDraft = null;
      renderStaffCard(staffId);
      if (liveUpdateWaiting) {
        liveUpdateWaiting = false;
        refresh().catch((error) => toast('Countries update delayed', error.message, 'error'));
      }
      return;
    }
    const unlink = event.target.closest('[data-country-staff-unlink]');
    if (unlink) {
      const person = (data.staff || []).find((item) => item.id === Number(unlink.dataset.countryStaffUnlink));
      if (!person) return;
      const approved = await confirmAction({ title: `Unlink ${person.name}?`, message: 'Their country assignments and checks stay, but they will no longer see those countries through their Hub account.', confirmLabel: 'Unlink account', danger: true });
      if (!approved) return;
      try { await save(`/api/countries/staff/${person.id}/account`, { user_id: null }, 'Countries staff account unlinked'); }
      catch (error) { toast('Could not unlink Countries staff', error.message, 'error', 5000); }
      return;
    }
    const remove = event.target.closest('[data-country-staff-delete]');
    if (remove) {
      const person = (data.staff || []).find((item) => item.id === Number(remove.dataset.countryStaffDelete));
      if (!person) return;
      const approved = await confirmAction({ title: `Remove ${person.name} from Countries staff?`,
        message: `${person.country_count} assigned countr${person.country_count === 1 ? 'y becomes' : 'ies become'} unassigned. The country records and their checks remain. This does not delete the Hub account.`,
        confirmLabel: 'Remove staff', danger: true });
      if (!approved) return;
      try {
        const response = await api(`/api/countries/staff/${person.id}`, { method: 'DELETE' });
        data = response.data;
        expandedOwners.delete(`staff:${person.id}`);
        persistFolders();
        render();
        toast('Countries staff member removed');
      } catch (error) { toast('Could not remove Countries staff', error.message, 'error', 5000); }
      return;
    }
    const groupToggle = event.target.closest('[data-country-group-toggle]');
    if (groupToggle) {
      if (toggleBusy) return;
      toggleBusy = true;
      const { countryGroupLevel: level, countryGroupKey: key } = groupToggle.dataset;
      const expanded = level === 'owner' ? expandedOwners : level === 'manager-set' ? expandedManagerSets : expandedMineSets;
      const open = groupToggle.getAttribute('aria-expanded') === 'true';
      try {
        if (open) {
          await animateDetail(groupToggle.parentElement.querySelector(':scope > [data-country-group-body]'), false);
          expanded.delete(key);
          suppressedAutoOpen.add(`${level}:${key}`);
          openId = null;
          persistFolders();
          renderList();
        } else {
          expanded.add(key);
          suppressedAutoOpen.delete(`${level}:${key}`);
          persistFolders();
          renderList();
          const updatedToggle = [...root.querySelectorAll('[data-country-group-toggle]')].find((button) =>
            button.dataset.countryGroupLevel === level && button.dataset.countryGroupKey === key);
          await animateDetail(updatedToggle?.parentElement.querySelector(':scope > [data-country-group-body]'), true);
        }
      } finally { toggleBusy = false; }
      return;
    }
    const toggle = event.target.closest('[data-country-toggle]');
    if (toggle) {
      if (toggleBusy) return;
      const id = Number(toggle.dataset.countryToggle);
      toggleBusy = true;
      try {
        if (openId !== null) await animateDetail(root.querySelector(`[data-country-detail="${openId}"]`), false);
        openId = openId === id ? null : id;
        renderList({ animate: true });
        const detailNode = root.querySelector(`[data-country-detail="${id}"]`);
        if (detailNode) await animateDetail(detailNode, true);
      } finally { toggleBusy = false; }
    }
  });

  root.addEventListener('toggle', (event) => {
    const panel = event.target;
    if (!panel.matches?.('.countries-manager-note') || !panel.open || !canAnimate()) return;
    const content = panel.querySelector('ul');
    content?.animate([{ opacity: 0, transform: 'translateY(-5px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 190, easing: 'ease-out' });
  }, true);

  root.addEventListener('input', (event) => {
    if (event.target.matches('[data-country-search]')) { suppressedAutoOpen.clear(); renderList({ animate: true }); }
    if (event.target.matches('[data-country-set-search]')) { setSearch = event.target.value; filterSetMembers(); }
    if (event.target.matches('[data-country-staff-rename] input[name="name"]')) editingStaffDraft = event.target.value;
    if (event.target.matches('[data-country-set-rename] input[name="name"]')) editingSetDraft = event.target.value;
  });
  root.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;
    const form = event.target.closest('[data-country-staff-rename]');
    if (form) {
      event.preventDefault();
      form.querySelector('[data-country-staff-cancel]')?.click();
    }
    const setForm = event.target.closest('[data-country-set-rename]');
    if (setForm) {
      event.preventDefault();
      setForm.querySelector('[data-country-set-cancel]')?.click();
    }
  });
  root.addEventListener('change', (event) => {
    if (event.target.matches('[data-country-layout]')) {
      if (toggleBusy || viewMode !== 'manage' || !data.can_manage || !data.manage) {
        event.target.value = manageLayout;
        return;
      }
      // Layout changes must not discard unsaved work or review notes.
      const drafts = [...root.querySelectorAll('[data-country-list] form')].map((form) => {
        const attribute = form.hasAttribute('data-country-component') ? 'data-country-component' : 'data-country-assignment';
        return {
          selector: `[${attribute}="${CSS.escape(form.getAttribute(attribute))}"]`,
          fields: [...form.elements].filter((field) => field.name && field.matches('input, select, textarea'))
            .map((field) => ({ name: field.name, value: field.value, checked: field.checked })),
          reviewing: form.querySelector('[data-country-changes-panel]')?.hidden === false,
        };
      });
      manageLayout = event.target.value === 'alphabetical' ? 'alphabetical' : 'grouped';
      try { sessionStorage.setItem(layoutStorageKey, manageLayout); } catch { /* Use the in-memory preference. */ }
      const current = data.countries?.find((row) => row.id === Number(openId));
      if (manageLayout === 'grouped' && current) {
        const owner = ownerKey(current);
        const set = JSON.stringify([owner, setKey(current)]);
        expandedOwners.add(owner);
        expandedManagerSets.add(set);
        suppressedAutoOpen.delete(`owner:${owner}`);
        suppressedAutoOpen.delete(`manager-set:${set}`);
        persistFolders();
      }
      renderList({ animate: true });
      drafts.forEach((draft) => {
        const form = root.querySelector(draft.selector);
        if (!form) return;
        draft.fields.forEach((saved) => {
          const field = form.elements.namedItem(saved.name);
          if (!field) return;
          field.value = saved.value;
          if (typeof saved.checked === 'boolean') field.checked = saved.checked;
        });
        if (draft.reviewing) {
          const panel = form.querySelector('[data-country-changes-panel]');
          if (panel) panel.hidden = false;
          form.querySelector('[data-country-request-changes]')?.setAttribute('aria-expanded', 'true');
        }
      });
    }
    if (event.target.matches('[data-country-filter], [data-country-set-filter]')) {
      if (event.target === statusFilter) renderStats();
      suppressedAutoOpen.clear();
      renderList({ animate: true });
    }
  });
  root.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!form.matches('[data-country-component], [data-country-assignment], [data-country-new], [data-country-staff-new], [data-country-staff-link], [data-country-staff-rename], [data-country-new-set], [data-country-set-rename]')) return;
    event.preventDefault();
    const button = event.submitter || form.querySelector('[type=submit]');
    if (button) button.disabled = true;
    try {
      if (form.matches('[data-country-new-set]')) {
        await save('/api/countries/sets', { name: form.elements.name.value.trim() }, 'Country set added');
      } else if (form.matches('[data-country-set-rename]')) {
        await save(`/api/countries/sets/${form.dataset.countrySetRename}`,
          { name: form.elements.name.value.trim() }, 'Country set renamed');
      } else if (form.matches('[data-country-staff-new]')) {
        await save('/api/countries/staff', {
          name: form.elements.name.value.trim(), user_id: form.elements.user_id.value || null,
        }, 'Countries staff member added');
      } else if (form.matches('[data-country-staff-rename]')) {
        await save(`/api/countries/staff/${form.dataset.countryStaffRename}`,
          { name: form.elements.name.value.trim() }, 'Countries staff name updated');
      } else if (form.matches('[data-country-staff-link]')) {
        await save(`/api/countries/staff/${form.dataset.countryStaffLink}/account`, {
          user_id: form.elements.user_id.value || null,
        }, 'Countries staff link saved');
      } else if (form.matches('[data-country-component]')) {
        const [id, key] = form.dataset.countryComponent.split(':');
        const action = button?.value || 'save_update';
        const body = { action };
        if (['save_update', 'request_check', 'confirm_complete'].includes(action)) Object.assign(body, {
          updated_on: form.elements.updated_on?.value || null,
          review_note: form.elements.review_note?.value || '',
        });
        if (action === 'request_changes') body.changes_note = form.elements.changes_note?.value || '';
        if (action === 'confirm_complete') body.actioned_on = form.elements.actioned_on?.value || londonToday();
        await save(`/api/countries/${id}/components/${key}?view=${data.manage ? 'manage' : 'mine'}`, body,
          { save_update: 'Country update saved', request_check: 'Check requested', confirm_complete: 'Changes completed — awaiting check', approve_check: 'Marked checked',
            request_changes: 'Changes requested', cancel_check: 'Check cancelled' }[action]);
      } else if (form.matches('[data-country-assignment], [data-country-new]')) {
        const id = form.dataset.countryAssignment;
        const body = {
          name: form.elements.name.value.trim(),
          staff_id: form.elements.staff_id.value || null,
          set_code: form.elements.set_code.value,
          cycle_months: form.elements.cycle_months.value || null,
          active: form.elements.active?.type === 'checkbox' ? form.elements.active.checked : true,
        };
        await save(id ? `/api/countries/${id}` : '/api/countries', body, id ? 'Assignment saved' : 'Country added');
      }
    } catch (error) {
      toast('Could not save Countries', error.message, 'error', 5000);
    } finally {
      if (button) button.disabled = false;
    }
  });

  root.addEventListener('erc:live-update', () => {
    if (editingStaffId !== null || editingSetCode !== null || hasOpenReviewDraft() || (root.contains(document.activeElement) && document.activeElement?.closest('form'))) {
      liveUpdateWaiting = true;
      return;
    }
    refresh().catch((error) => toast('Countries update delayed', error.message, 'error'));
  });
  root.addEventListener('focusout', () => {
    if (!liveUpdateWaiting) return;
    window.setTimeout(() => {
      if (!liveUpdateWaiting) return;
      if (editingStaffId !== null || editingSetCode !== null || hasOpenReviewDraft() || (root.contains(document.activeElement) && document.activeElement?.closest('form'))) return;
      liveUpdateWaiting = false;
      refresh().catch((error) => toast('Countries update delayed', error.message, 'error'));
    }, 0);
  });
  const searchTarget = window.ERCHub.searchTarget?.();
  if (searchTarget?.source === 'countries') {
    const row = (data.countries || []).find(country => String(country.id) === searchTarget.key);
    if (row) {
      openId = row.id;
      if (data.manage) {
        viewMode = 'manage';
        const owner = ownerKey(row);
        expandedOwners.add(owner);
        expandedManagerSets.add(JSON.stringify([owner, setKey(row)]));
      } else expandedMineSets.add(setKey(row));
    }
  }
  render();
})();
