(() => {
  const root = document.querySelector('[data-training-root]');
  if (!root || !window.ERCHub) return;
  const { api, toast, confirm: confirmAction } = window.ERCHub;
  const updater = window.ERCHub.createDOMUpdater({ preserveDetails: false });
  const renderHTML = (target, markup) => {
    updater.html(target, markup);
    window.ERCHub.siteEditor?.refreshText(target);
  };
  const admin = root.dataset.mode === 'admin';
  const readOnly = root.dataset.readOnly === '1';
  let data;
  try { data = JSON.parse(document.querySelector('#training-initial-data')?.textContent || '{}'); }
  catch { data = {}; }
  let activeTab = 'assignments';
  let staffView = 'active';
  let editingStaffId = null;
  let editingStaffDraft = null;
  let pendingWrites = 0;
  let dataVersion = 0;
  const savingForms = new WeakSet();
  const pendingStaffChanges = new Set();
  let expandedMineCategory = null;
  let expandedPersonGroup = null;
  const expandedAssignmentCategories = new Map();
  let expandedLibraryCategory = null;
  let visibleMineCategories = new Map();
  let visibleAssignmentGroups = new Map();
  let visibleLibraryCategories = new Map();
  const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
  const dateLabel = (value) => value ? new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${value}T12:00:00`)) : 'Not set';
  const statusNames = { to_read: 'To read', due_soon: 'Due soon', overdue: 'Overdue', current: 'Current', read: 'Read', inactive: 'Inactive' };
  const readingActionIcon = (action) => `<svg class="training-action-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">${action === 'open'
    ? '<path d="M14 3h7v7M21 3 10 14M10 5H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-5"/>'
    : '<circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/>'}</svg>`;
  const statusPill = (status) => `<span class="training-status training-status-${escape(status)}">${escape(statusNames[status] || status)}</span>`;
  const readingBook = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.45" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M12 6.5c-3-2.2-6-2.6-9-1.5v13c3-1.1 6-.7 9 1.5 3-2.2 6-2.6 9-1.5V5c-3-1.1-6-.7-9 1.5Zm0 0v13M6 9l3 .7m-3 3.2 3 .7M15 9.7l3-.7m-3 4.6 3-.7"/></svg>';
  const attentionSummary = (rows) => {
    const badges = [
      ['overdue', 'overdue'], ['due_soon', 'due soon'], ['to_read', 'to read'],
    ].map(([status, label]) => {
      const count = rows.filter((row) => row.status === status).length;
      return count ? `<span class="training-status training-status-${status}">${count} ${label}</span>` : '';
    }).join('');
    return badges ? `<span class="training-attention-summary">${badges}</span>` : '';
  };
  const empty = (heading, copy) => `<div class="training-empty"><strong>${escape(heading)}</strong><p>${escape(copy)}</p></div>`;
  const itemOption = (item, selected = false) => `<option value="${item.id}" ${selected ? 'selected' : ''}>${escape(item.category)} · ${escape(item.title)}</option>`;

  function applyCardColours() {
    const profile = data.colour_profile || {};
    const valid = (value) => /^#[0-9A-F]{6}$/i.test(String(value || ''));
    for (const status of Object.keys(statusNames)) {
      const variables = {};
      const changed = (suffix) => {
        const key = status + suffix;
        const colour = String(profile.colours?.[key] || '').toUpperCase();
        return valid(colour) && colour !== String(profile.defaults?.[key] || '').toUpperCase() ? colour : null;
      };
      const background = changed('');
      const text = changed('_text');
      const trim = changed('_trim');
      if (background) variables.bg = background;
      if (text) { variables.text = text; variables.body = text; }
      if (background || text) {
        const colour = profile.colours?.[status];
        if (valid(colour)) variables.soft = colour;
      }
      if (trim) { variables.trim = trim; variables.border = trim; }
      for (const [suffix, part] of [['_button', 'button'], ['_open_button', 'open-button']]) {
        const colour = changed(suffix);
        if (colour) {
          variables[part] = colour;
          variables[part + '-ink'] = window.ERCHubRotaColours?.inkFor(colour) || '#FFFFFF';
        }
      }
      // Only card-scoped rules consume these variables. Keeping default fields
      // unset preserves the original palette and makes reset exact.
      for (const part of ['bg', 'text', 'body', 'soft', 'trim', 'border', 'button', 'button-ink', 'open-button', 'open-button-ink']) {
        const property = `--reading-${status}-${part}`;
        if (variables[part]) root.style.setProperty(property, variables[part]);
        else root.style.removeProperty(property);
      }
    }
  }

  function stats() {
    applyCardColours();
    const container = root.querySelector('[data-training-stats]');
    window.ERCHub.updateStatValues(container, data.stats || {});
    window.ERCHub.updateStatFilters(container, root.querySelector('[data-training-status]')?.value || 'all', 'readings');
  }

  function readingHistory(row, withControls = false) {
    if (!row.readings?.length) return '<span class="training-muted">No reading date recorded yet.</span>';
    return `<ol class="training-history">${row.readings.map((read) =>
      `<li><time datetime="${escape(read.date)}">${escape(dateLabel(read.date))}</time>
        <small>${read.source === 'import' ? 'Spreadsheet' : read.source === 'admin' ? 'Manager entry' : 'Self-recorded'}</small>
        ${withControls ? `<button type="button" class="training-text-button danger" data-training-void="${read.id}" aria-label="Remove reading date ${escape(dateLabel(read.date))}">Remove</button>` : ''}
      </li>`).join('')}</ol>`;
  }

  function mineCard(row) {
    const historyOpen = Boolean(root.querySelector(`[data-training-reading-history="${row.id}"][open]`));
    const dueText = row.next_due_on ? `Due ${dateLabel(row.next_due_on)}` : row.readings.length ? 'No reread required' : 'No due date set';
    const source = [row.edition && `Edition ${row.edition}`, row.source_date && `Published ${dateLabel(row.source_date)}`].filter(Boolean).join(' · ');
    return `<article class="training-card training-card-${escape(row.status)}" data-training-row="${row.id}">
      <div class="training-library-cover reading-card-cover">
        <span class="training-library-glyph">${readingBook}</span>
        <span class="training-library-meta reading-card-category">${escape(row.category)}</span>
        ${statusPill(row.status)}
      </div>
      <div class="reading-card-body">
        <div class="training-card-main">
          <div class="training-card-title"><h4>${escape(row.title)}</h4></div>
          ${source ? `<p class="training-muted">${escape(source)}</p>` : ''}
          <p class="training-card-dates"><span>${escape(dueText)}</span><span>${row.readings.length ? `Last read ${escape(dateLabel(row.readings[0].date))}` : 'Not yet read'}</span></p>
        </div>
        <div class="training-card-actions">${row.url ? `<a class="button ghost training-open-reading" href="${escape(row.url)}" target="_blank" rel="noopener noreferrer" aria-label="Open reading (opens in a new tab)">${readingActionIcon('open')}<span class="training-action-label">Open reading</span></a>` : '<span class="training-muted">No link provided</span>'}
        ${readOnly ? '' : `<button type="button" class="button primary training-record-reading" data-training-read="${row.id}">${readingActionIcon('read')}<span class="training-action-label">${row.readings.length ? 'Record reread today' : 'Mark read today'}</span></button>`}</div>
        ${row.readings.length ? `<details class="training-detail" data-training-reading-history="${row.id}" ${historyOpen ? 'open' : ''}><summary>Reading history (${row.readings.length})</summary><div data-training-history-body>${historyOpen ? readingHistory(row) : ''}</div></details>` : ''}
      </div>
    </article>`;
  }

  function renderMine(reveal = false) {
    stats();
    const query = root.querySelector('[data-training-search]')?.value.trim().toLowerCase() || '';
    const filter = root.querySelector('[data-training-status]')?.value || 'all';
    const rows = (data.assignments || []).filter((row) =>
      (filter === 'all' || (filter === 'attention' ? ['to_read', 'due_soon', 'overdue'].includes(row.status) : row.status === filter)) &&
      (!query || `${row.title} ${row.category} ${row.edition || ''}`.toLowerCase().includes(query))
    );
    const urgency = { overdue: 0, due_soon: 1, to_read: 2, current: 3, read: 4 };
    rows.sort((left, right) => left.category.localeCompare(right.category) ||
      (urgency[left.status] ?? 5) - (urgency[right.status] ?? 5) ||
      Number(left.sort_order) - Number(right.sort_order));
    const categories = new Map();
    rows.forEach((row) => {
      if (!categories.has(row.category)) categories.set(row.category, []);
      categories.get(row.category).push(row);
    });
    visibleMineCategories = categories;
    if ((query || filter !== 'all') && categories.size === 1) expandedMineCategory = categories.keys().next().value;
    const categoryMarkup = [...categories].map(([category, categoryRows]) => {
      const open = expandedMineCategory === category;
      return `<details class="training-mine-group" data-training-mine-category="${escape(category)}" ${open ? 'open' : ''}>
        <summary>
          <span class="reading-category-icon">${readingBook}</span>
          <span class="reading-category-label"><strong>${escape(category)}</strong><span class="training-mine-count">${categoryRows.length} reading${categoryRows.length === 1 ? '' : 's'}</span></span>
          ${attentionSummary(categoryRows)}
        </summary>
        <div class="training-card-grid" data-training-mine-body>${open ? categoryRows.map(mineCard).join('') : ''}</div>
      </details>`;
    }).join('');
    const list = root.querySelector('[data-training-list]');
    renderHTML(list, categories.size
      ? `<p class="training-result-count" role="status">${rows.length} matching reading${rows.length === 1 ? '' : 's'} across ${categories.size} categor${categories.size === 1 ? 'y' : 'ies'}</p><div class="training-mine-groups">${categoryMarkup}</div>`
      : empty(data.assignments?.length ? 'No matching reading' : 'Nothing assigned yet',
        data.assignments?.length ? 'Try a different search or status.' : 'Your training manager can assign materials to your account.'));
    if (reveal) animateTrainingEntry(list.querySelector('.training-mine-groups, .training-empty'));
  }

  function renderAssignForm() {
    const select = root.querySelector('[data-training-item-select]');
    const selected = Number(select.value);
    renderHTML(select, '<option value="">Choose material…</option>' + (data.items || []).filter((item) => item.active).map((item) => itemOption(item, item.id === selected)).join(''));
    const staff = data.staff || [];
    renderHTML(root.querySelector('[data-training-user-choices]'), staff.length ? staff.map((person) =>
      `<label data-live-key="training-staff-choice:${person.id}"><input type="checkbox" name="staff_ids" value="${person.id}" ${person.user_id && !person.account_active ? 'disabled' : ''}>
        <span>${escape(person.name)}${!person.user_id ? '<small>Unlinked</small>' : !person.account_active ? '<small>Inactive account</small>' : ''}</span></label>`
    ).join('') : '<span class="training-muted">Add staff in Trainees to assign reading.</span>');
  }

  function adminAssignment(row) {
    const editorOpen = Boolean(root.querySelector(`[data-training-assignment-detail="${row.id}"][open]`));
    const last = row.readings[0]?.date;
    return `<article class="training-admin-row training-admin-row-${escape(row.status)} ${!row.active || !row.item_active ? 'is-inactive' : ''}" data-training-row="${row.id}">
      <div class="training-admin-row-head"><div class="training-admin-material"><strong>${escape(row.title)}</strong></div>
      <div class="training-admin-meta">${statusPill(row.status)}<span class="training-admin-date">${row.next_due_on ? `Due ${escape(dateLabel(row.next_due_on))}` : last ? `Read ${escape(dateLabel(last))}` : 'No due date'}</span></div></div>
      <details class="training-detail" data-training-assignment-detail="${row.id}" ${editorOpen ? 'open' : ''}><summary>Manage dates &amp; assignment</summary><div data-training-assignment-body>${editorOpen ? assignmentEditor(row) : ''}</div></details>
    </article>`;
  }

  function assignmentEditor(row) {
    return `<div class="training-admin-detail-grid">
          <form data-training-edit-assignment="${row.id}" class="training-form training-compact-form">
            <label>Initial due date<input type="date" name="due_on" value="${escape(row.due_on || '')}"></label>
            <label class="training-check"><input type="checkbox" name="active" ${row.active ? 'checked' : ''}> Assignment active</label>
            <button type="submit" class="button ghost">Save assignment</button>
          </form>
          <form data-training-record="${row.id}" class="training-form training-compact-form">
            <label>Add reading date<input type="date" name="date" required></label>
            <button type="submit" class="button ghost">Record date</button>
          </form>
        </div>
        <div class="training-admin-history"><strong>Reading history</strong>${readingHistory(row, true)}</div>`;
  }

  function renderPersonFilter() {
    const personFilter = root.querySelector('[data-training-person]');
    const previous = personFilter.value;
    renderHTML(personFilter, '<option value="all">All people</option>' + (data.staff || []).map((person) =>
      `<option value="staff:${person.id}">${escape(person.name)}</option>`
    ).join('') + '<option value="unlinked">Unlinked names</option>');
    if ([...personFilter.options].some((option) => option.value === previous)) personFilter.value = previous;
  }

  function personCategories(key) {
    const group = visibleAssignmentGroups.get(key);
    if (!group) return '';
    return `<div class="training-person-categories">${[...group.categories].map(([category, categoryRows]) => {
      const open = expandedAssignmentCategories.get(key) === category;
      return `<details class="training-person-category" data-training-person-category="${escape(category)}" ${open ? 'open' : ''}>
        <summary><strong>${escape(category)}</strong><span class="training-person-count">${categoryRows.length} reading${categoryRows.length === 1 ? '' : 's'}</span>
          ${attentionSummary(categoryRows)}</summary>
        <div class="training-admin-list" data-training-person-category-body>${open ? categoryRows.map(adminAssignment).join('') : ''}</div>
      </details>`;
    }).join('')}</div>`;
  }

  function renderAssignments() {
    const personFilter = root.querySelector('[data-training-person]');
    const query = root.querySelector('[data-training-search]')?.value.trim().toLowerCase() || '';
    const status = root.querySelector('[data-training-status]')?.value || 'all';
    const person = personFilter.value;
    const rows = (data.assignments || []).filter((row) =>
      (person === 'all' || (person === 'unlinked' ? row.user_id === null : `staff:${row.staff_id}` === person)) &&
      (status === 'all' || (status === 'attention' ? ['to_read', 'due_soon', 'overdue'].includes(row.status) : row.status === status)) &&
      (!query || `${row.staff_name} ${row.user_name || ''} ${row.title} ${row.category}`.toLowerCase().includes(query))
    );
    const groups = new Map();
    rows.forEach((row) => {
      const key = `staff:${row.staff_id}`;
      if (!groups.has(key)) groups.set(key, { name: row.staff_name, unlinked: row.user_id === null, rows: [] });
      groups.get(key).rows.push(row);
    });
    for (const [key, group] of groups) {
      const categories = new Map();
      group.rows.forEach((row) => {
        const category = row.category || 'Uncategorised';
        if (!categories.has(category)) categories.set(category, []);
        categories.get(category).push(row);
      });
      group.categories = new Map([...categories].sort(([left], [right]) => left.localeCompare(right)));
      if ((query || status !== 'all') && groups.size === 1 && group.categories.size === 1) {
        expandedAssignmentCategories.set(key, group.categories.keys().next().value);
      }
    }
    visibleAssignmentGroups = groups;
    if ((query || status !== 'all') && groups.size === 1) expandedPersonGroup = groups.keys().next().value;
    renderHTML(root.querySelector('[data-training-list]'), `<p class="training-result-count">${rows.length} matching assignment${rows.length === 1 ? '' : 's'} across ${groups.size} ${groups.size === 1 ? 'person' : 'people'}</p>` +
      (groups.size ? `<div class="training-person-groups">${[...groups].map(([key, group]) => {
        const open = expandedPersonGroup === key;
        return `<details class="training-person-group" data-training-person-group="${escape(key)}" ${open ? 'open' : ''}>
          <summary><span class="training-person-name"><strong>${escape(group.name)}</strong>${group.unlinked ? '<small>Not linked to a Hub account</small>' : ''}</span>
          <span class="training-person-count">${group.rows.length} reading${group.rows.length === 1 ? '' : 's'} · ${group.categories.size} categor${group.categories.size === 1 ? 'y' : 'ies'}</span>
          ${attentionSummary(group.rows)}</summary>
          <div data-training-group-body>${open ? personCategories(key) : ''}</div>
        </details>`;
      }).join('')}</div>` : empty('No assignments match', 'Change the filters or assign a material above.')));
  }

  function itemEditor(item) {
    const editorOpen = Boolean(root.querySelector(`[data-training-item-detail="${item.id}"][open]`));
    return `<article class="training-library-item ${item.active ? '' : 'is-inactive'}" data-live-key="training-item:${item.id}"><div><strong>${escape(item.title)}</strong>
      <small>${escape(item.category)} · ${item.renewal_months ? `Reread every ${item.renewal_months} months` : 'Read once'}${item.active ? '' : ' · Inactive'}</small></div>
      <details class="training-detail" data-training-item-detail="${item.id}" ${editorOpen ? 'open' : ''}><summary>Edit</summary><div data-training-item-body>${editorOpen ? itemEditorForm(item) : ''}</div></details></article>`;
  }

  function itemEditorForm(item) {
    return `<form data-training-edit-item="${item.id}" class="training-form training-library-form">
        <label>Title<input name="title" maxlength="300" value="${escape(item.title)}" required></label>
        <label>Category<input name="category" maxlength="120" value="${escape(item.category)}" required></label>
        <label>Reading link<input name="url" type="url" value="${escape(item.url || '')}"></label>
        <label>Edition<input name="edition" maxlength="120" value="${escape(item.edition || '')}"></label>
        <label>Publication date<input name="source_date" type="date" value="${escape(item.source_date || '')}"></label>
        <label>Reread after (months)<input name="renewal_months" type="number" min="0" max="120" value="${item.renewal_months}"></label>
        <label class="training-check"><input name="active" type="checkbox" ${item.active ? 'checked' : ''}> Active</label>
        <button type="submit" class="button primary">Save material</button>
      </form>`;
  }

  function renderLibrary() {
    const items = data.items || [];
    const categories = new Map();
    items.forEach((item) => {
      if (!categories.has(item.category)) categories.set(item.category, []);
      categories.get(item.category).push(item);
    });
    visibleLibraryCategories = categories;
    renderHTML(root.querySelector('[data-training-library]'), categories.size ? `<div class="training-library-groups">${[...categories].map(([category, categoryItems]) => {
      const open = expandedLibraryCategory === category;
      return `<details class="training-library-group" data-training-category="${escape(category)}" ${open ? 'open' : ''}>
        <summary><strong>${escape(category)}</strong><span>${categoryItems.length} material${categoryItems.length === 1 ? '' : 's'}</span></summary>
        <div class="training-library-list" data-training-category-body>${open ? categoryItems.map(itemEditor).join('') : ''}</div>
      </details>`;
    }).join('')}</div>` : empty('No materials yet', 'Add the first reading material above.'));
  }

  function accountOptions(selected = null, staffId = null) {
    const linked = new Set([...(data.staff || []), ...(data.archived_staff || [])].filter((person) => person.id !== staffId && person.user_id).map((person) => person.user_id));
    let markup = '<option value="">No linked account</option>' + (data.users || []).map((account) =>
      `<option value="${account.id}" ${selected === account.id ? 'selected' : ''} ${linked.has(account.id) ? 'disabled' : ''}>${escape(account.display_name || account.username)}${linked.has(account.id) ? ' (already linked)' : ''}</option>`
    ).join('');
    if (selected && !(data.users || []).some((account) => account.id === selected)) {
      const person = (data.staff || []).find((row) => row.id === staffId);
      markup += `<option value="${selected}" selected disabled>${escape(person?.account_name || 'Linked account')} (inactive)</option>`;
    }
    return markup;
  }

  function staffCard(person) {
    const archived = Boolean(person.archived_at);
    const editing = !archived && editingStaffId === person.id;
    return `<article class="staff-roster-card${editing ? ' is-editing' : ''}${archived ? ' is-archived' : ''}" data-training-staff-row="${person.id}" data-live-key="training-staff:${person.id}">
      <div class="staff-roster-card-head"><div class="staff-roster-identity">
        ${editing ? `<form class="staff-roster-name-form" data-training-staff-rename="${person.id}">
          <label class="sr-only" for="training-staff-name-${person.id}">Trainee name</label>
          <input id="training-staff-name-${person.id}" name="name" maxlength="120" value="${escape(editingStaffDraft ?? person.name)}" required>
          <button type="submit" class="button primary">Save</button><button type="button" class="button ghost" data-training-staff-cancel="${person.id}">Cancel</button>
        </form>` : `<strong>${escape(person.name)}</strong>`}
        <small>${person.assignment_count} assignment${person.assignment_count === 1 ? '' : 's'} · ${person.user_id ? `Linked to ${escape(person.account_name || person.username)}${person.account_active ? '' : ' (inactive)'}` : 'Not linked'}</small>
      </div><div class="staff-roster-card-actions">
        ${archived ? `<button type="button" class="staff-roster-state" data-training-staff-state="${person.id}" data-state="restore" aria-label="Restore ${escape(person.name)}">Restore</button>` : `${editing ? '' : `<button type="button" class="staff-roster-edit" data-training-staff-edit="${person.id}" title="Edit name" aria-label="Edit ${escape(person.name)}’s name">
          <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 20h9"/><path d="M16.5 3.5a2.12 2.12 0 0 1 3 3L8 18l-4 1 1-4Z"/></svg></button>`}
        <button type="button" class="staff-roster-state" data-training-staff-state="${person.id}" data-state="archive" aria-label="Archive ${escape(person.name)}"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 9v11h16V9M3 4h18v5H3zM10 13h4"/></svg>Archive</button>
        <button type="button" class="staff-roster-remove" data-training-staff-delete="${person.id}" title="Remove trainee" aria-label="Remove ${escape(person.name)} from Trainees">×</button>`}
      </div></div>
      ${archived ? `<details class="staff-roster-history" data-training-archive-history="${person.id}"><summary>Reading History <span>Archived ${escape(dateLabel(person.archived_at.slice(0, 10)))}</span></summary><div data-training-archive-history-body></div></details>` : `<form class="staff-roster-link" data-training-staff-link="${person.id}">
        <label class="sr-only" for="training-staff-account-${person.id}">Hub account for ${escape(person.name)}</label>
        <select id="training-staff-account-${person.id}" name="user_id">${accountOptions(person.user_id, person.id)}</select>
        <button type="submit" class="button ghost">Save link</button>
        ${person.user_id ? `<button type="button" class="button ghost" data-training-staff-unlink="${person.id}">Unlink</button>` : ''}
      </form>`}</article>`;
  }

  function animateTrainingEntry(target, delay = 0) {
    if (target?.animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      target.animate([{ opacity: 0, transform: 'translateY(-4px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 180, delay, easing: 'ease-out', fill: 'backwards' });
    }
  }

  function renderStaff() {
    const staff = (staffView === 'archived' ? data.archived_staff : data.staff) || [];
    const outlet = root.querySelector('[data-training-unlinked]');
    const previous = new Set([...outlet.querySelectorAll('[data-training-staff-row]')].map((card) => Number(card.dataset.trainingStaffRow)));
    root.querySelector('[data-training-staff-count]').textContent = `${(data.staff || []).length} active · ${(data.archived_staff || []).length} archived`;
    root.querySelector('[data-training-staff-view]').value = staffView;
    root.querySelector('[data-training-staff-new]').hidden = staffView === 'archived';
    renderHTML(root.querySelector('[data-training-new-account]'), accountOptions());
    renderHTML(outlet, staff.length ? `<div class="staff-roster-grid">${staff.map(staffCard).join('')}</div>` : staffView === 'archived'
      ? empty('No Archived Trainees', 'Archived trainees and their reading history will appear here.') : empty('No trainees yet', 'Add a staff name above to get started.'));
    outlet.querySelectorAll('[data-training-staff-row]').forEach((card) => { if (!previous.has(Number(card.dataset.trainingStaffRow))) animateTrainingEntry(card); });
  }

  function editStaff(staffId, open) {
    editingStaffId = open ? staffId : null;
    editingStaffDraft = null;
    renderStaff();
    const card = root.querySelector(`[data-training-staff-row="${staffId}"]`);
    animateTrainingEntry(card?.querySelector('.staff-roster-identity'));
    const input = card?.querySelector('[data-training-staff-rename] input');
    if (open) { input?.focus(); input?.select(); }
    else card?.querySelector('[data-training-staff-edit]')?.focus();
  }

  function renderAdmin() {
    stats();
    renderAssignForm();
    renderPersonFilter();
    renderActiveTab();
  }

  function renderActiveTab() {
    const contentByTab = {
      assignments: root.querySelector('[data-training-list]'),
      library: root.querySelector('[data-training-library]'),
      unlinked: root.querySelector('[data-training-unlinked]'),
    };
    Object.entries(contentByTab).forEach(([tab, content]) => {
      if (tab !== activeTab) renderHTML(content, "");
    });
    const unlinkedCount = (data.staff || []).filter((person) => person.user_id === null).length;
    root.querySelector('[data-training-unlinked-count]').textContent = unlinkedCount ? `(${unlinkedCount} to link)` : '';
    if (activeTab === 'assignments') renderAssignments();
    else if (activeTab === 'library') renderLibrary();
    else renderStaff();
    root.querySelectorAll('[data-training-tab]').forEach((tab) => tab.classList.toggle('active', tab.dataset.trainingTab === activeTab));
    root.querySelectorAll('[data-training-section]').forEach((section) => { section.hidden = section.dataset.trainingSection !== activeTab; });
  }

  async function run(action, success, onSuccess) {
    pendingWrites++;
    dataVersion++;
    try {
      const result = await action();
      if (result.data) data = result.data;
      onSuccess?.(result);
      admin ? renderAdmin() : renderMine();
      toast(typeof success === 'function' ? success(result) : success);
      return result;
    } catch (error) {
      toast('Could not save training', error.message, 'error', 5000);
      return null;
    } finally {
      pendingWrites--;
      if (pendingLiveRefresh && !editing() && !pendingWrites) refreshLive();
    }
  }

  let searchTimer;
  root.addEventListener('input', (event) => {
    if (event.target.matches('[data-training-staff-rename] input[name="name"]')) editingStaffDraft = event.target.value;
    if (event.target.matches('[data-training-search]')) {
      window.clearTimeout(searchTimer);
      searchTimer = window.setTimeout(() => {
        if (admin && activeTab === 'assignments') renderAssignments();
        else if (!admin) renderMine(true);
      }, 120);
    }
  });
  root.addEventListener('change', (event) => {
    if (event.target.matches('[data-training-staff-view]')) {
      staffView = event.target.value === 'archived' ? 'archived' : 'active';
      renderStaff();
      animateTrainingEntry(root.querySelector('[data-training-unlinked]'));
      return;
    }
    if (event.target.matches('[data-training-status], [data-training-person]')) {
      if (admin && event.target.matches('[data-training-person]') && event.target.value.startsWith('staff:')) {
        expandedPersonGroup = event.target.value;
      }
      if (admin) { stats(); renderAssignments(); }
      else renderMine(true);
    }
  });
  root.addEventListener('toggle', (event) => {
    const detail = event.target;
    if (!(detail instanceof HTMLDetailsElement)) return;
    if (detail.matches('[data-training-archive-history]')) {
      const body = detail.querySelector('[data-training-archive-history-body]');
      const rows = (data.archived_assignments || []).filter((row) => row.staff_id === Number(detail.dataset.trainingArchiveHistory));
      renderHTML(body, detail.open ? rows.length ? rows.map((row) => `<section class="staff-roster-history-item"><strong>${escape(row.title)}</strong><small>${escape(row.category)}</small>${readingHistory(row)}</section>`).join('') : '<p class="training-muted">No reading assignments.</p>' : '');
      if (detail.open) animateTrainingEntry(body);
    } else if (detail.matches('[data-training-mine-category]')) {
      const category = detail.dataset.trainingMineCategory;
      const body = detail.querySelector('[data-training-mine-body]');
      if (detail.open) {
        const wasLoaded = body.hasChildNodes();
        expandedMineCategory = category;
        root.querySelectorAll('[data-training-mine-category]').forEach((other) => { if (other !== detail) other.open = false; });
        renderHTML(body, (visibleMineCategories.get(category) || []).map(mineCard).join(''));
        if (!wasLoaded) [...body.children].slice(0, 6).forEach((card, index) => animateTrainingEntry(card, index * 24));
      } else {
        if (expandedMineCategory === category) expandedMineCategory = null;
        renderHTML(body, "");
      }
    } else if (detail.matches('[data-training-reading-history]')) {
      const body = detail.querySelector('[data-training-history-body]');
      const row = (data.assignments || []).find((assignment) => assignment.id === Number(detail.dataset.trainingReadingHistory));
      if (detail.open && row) {
        const wasLoaded = body.hasChildNodes();
        renderHTML(body, readingHistory(row));
        if (!wasLoaded) animateTrainingEntry(body);
      } else renderHTML(body, "");
    } else if (detail.matches('[data-training-person-group]')) {
      const key = detail.dataset.trainingPersonGroup;
      const body = detail.querySelector('[data-training-group-body]');
      if (detail.open) {
        expandedPersonGroup = key;
        root.querySelectorAll('[data-training-person-group]').forEach((other) => { if (other !== detail) other.open = false; });
        renderHTML(body, personCategories(key));
      } else {
        if (expandedPersonGroup === key) expandedPersonGroup = null;
        renderHTML(body, "");
      }
    } else if (detail.matches('[data-training-person-category]')) {
      const key = detail.closest('[data-training-person-group]')?.dataset.trainingPersonGroup;
      const category = detail.dataset.trainingPersonCategory;
      const body = detail.querySelector('[data-training-person-category-body]');
      if (detail.open) {
        expandedAssignmentCategories.set(key, category);
        detail.parentElement.querySelectorAll('[data-training-person-category]').forEach((other) => { if (other !== detail) other.open = false; });
        renderHTML(body, (visibleAssignmentGroups.get(key)?.categories.get(category) || []).map(adminAssignment).join(''));
      } else {
        if (expandedAssignmentCategories.get(key) === category) expandedAssignmentCategories.delete(key);
        renderHTML(body, "");
      }
    } else if (detail.matches('[data-training-category]')) {
      const category = detail.dataset.trainingCategory;
      const body = detail.querySelector('[data-training-category-body]');
      if (detail.open) {
        expandedLibraryCategory = category;
        root.querySelectorAll('[data-training-category]').forEach((other) => { if (other !== detail) other.open = false; });
        renderHTML(body, (visibleLibraryCategories.get(category) || []).map(itemEditor).join(''));
      } else {
        if (expandedLibraryCategory === category) expandedLibraryCategory = null;
        renderHTML(body, "");
      }
    } else if (detail.matches('[data-training-assignment-detail]')) {
      const body = detail.querySelector('[data-training-assignment-body]');
      const row = (data.assignments || []).find((assignment) => assignment.id === Number(detail.dataset.trainingAssignmentDetail));
      if (detail.open && row) renderHTML(body, assignmentEditor(row));
      else renderHTML(body, "");
    } else if (detail.matches('[data-training-item-detail]')) {
      const body = detail.querySelector('[data-training-item-body]');
      const item = (data.items || []).find((material) => material.id === Number(detail.dataset.trainingItemDetail));
      if (detail.open && item) renderHTML(body, itemEditorForm(item));
      else renderHTML(body, "");
    }
  }, true);
  root.addEventListener('click', async (event) => {
    const statFilter = event.target.closest('[data-stat-filter]');
    if (statFilter) {
      const select = root.querySelector('[data-training-status]');
      select.value = select.value === statFilter.dataset.statFilter ? 'all' : statFilter.dataset.statFilter;
      if (admin) { activeTab = 'assignments'; stats(); renderActiveTab(); }
      else renderMine();
      return;
    }
    const tab = event.target.closest('[data-training-tab]');
    if (tab) {
      window.clearTimeout(searchTimer); activeTab = tab.dataset.trainingTab; renderActiveTab();
      animateTrainingEntry(root.querySelector(`[data-training-section="${activeTab}"]`));
      return;
    }
    const edit = event.target.closest('[data-training-staff-edit]');
    if (edit && admin) { editStaff(Number(edit.dataset.trainingStaffEdit), true); return; }
    const cancel = event.target.closest('[data-training-staff-cancel]');
    if (cancel && admin) { editStaff(Number(cancel.dataset.trainingStaffCancel), false); return; }
    const staffState = event.target.closest('[data-training-staff-state]');
    if (staffState && admin) {
      const id = Number(staffState.dataset.trainingStaffState);
      if (pendingStaffChanges.has(id)) return;
      pendingStaffChanges.add(id);
      staffState.disabled = true;
      const archive = staffState.dataset.state === 'archive';
      const person = [...(data.staff || []), ...(data.archived_staff || [])].find((row) => row.id === id);
      try {
        if (archive && !await confirmAction({ title: `Archive ${person?.name || 'this trainee'}?`, message: 'They will leave the active reading list and totals. Their account link, assignments and reading dates will be kept. You can restore them from Archived Trainees.', confirmLabel: 'Archive Trainee' })) return;
        await run(() => api(`/api/admin/training/staff/${id}/${archive ? 'archive' : 'restore'}`, { method: 'POST', body: {} }), archive ? 'Trainee archived; history and account link kept' : 'Trainee restored', () => {
          if (editingStaffId === id) { editingStaffId = null; editingStaffDraft = null; }
        });
      } finally {
        pendingStaffChanges.delete(id);
        staffState.disabled = false;
      }
      return;
    }
    const unlink = event.target.closest('[data-training-staff-unlink]');
    if (unlink && admin) {
      unlink.disabled = true;
      try {
        const confirmed = await confirmAction({ title: 'Unlink this trainee?', message: 'Their assignments and reading dates will stay on the roster, but will no longer be shown in the linked account’s reading list.', confirmLabel: 'Unlink account' });
        if (confirmed) await run(() => api(`/api/admin/training/staff/${unlink.dataset.trainingStaffUnlink}`, { method: 'POST', body: { user_id: null } }), 'Trainee unlinked');
      } finally { unlink.disabled = false; }
      return;
    }
    const removeStaff = event.target.closest('[data-training-staff-delete]');
    if (removeStaff && admin) {
      removeStaff.disabled = true;
      const id = Number(removeStaff.dataset.trainingStaffDelete);
      const person = (data.staff || []).find((row) => row.id === id);
      try {
        const confirmed = await confirmAction({ title: `Remove ${person?.name || 'this trainee'}?`, message: 'Their account link will be removed and assignments made inactive. Reading dates are retained. Their Hub account will not be deleted. Use Archive to keep this trainee available to restore.', confirmLabel: 'Remove trainee', danger: true });
        if (confirmed) await run(() => api(`/api/admin/training/staff/${id}`, { method: 'DELETE' }), 'Trainee removed; reading history retained', () => {
          if (editingStaffId === id) { editingStaffId = null; editingStaffDraft = null; }
        });
      } finally { removeStaff.disabled = false; }
      return;
    }
    const read = event.target.closest('[data-training-read]');
    if (read) {
      read.disabled = true;
      await run(() => api(`/api/training/${read.dataset.trainingRead}/read`, { method: 'POST', body: {} }), 'Reading date recorded');
      read.disabled = false;
      return;
    }
    const remove = event.target.closest('[data-training-void]');
    if (remove && admin) {
      const confirmed = await confirmAction({ title: 'Remove reading date?', message: 'This corrects the visible training history. The original record remains audit-visible in the database.', confirmLabel: 'Remove date', danger: true });
      if (confirmed) await run(() => api(`/api/admin/training/readings/${remove.dataset.trainingVoid}`, { method: 'DELETE' }), 'Reading date removed');
    }
  });
  root.addEventListener('keydown', (event) => {
    const form = event.target.closest('[data-training-staff-rename]');
    if (form && event.key === 'Escape') {
      event.preventDefault();
      editStaff(Number(form.dataset.trainingStaffRename), false);
    }
  });
  root.addEventListener('submit', async (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !admin) return;
    event.preventDefault();
    if (savingForms.has(form)) return;
    savingForms.add(form);
    const buttons = [...form.querySelectorAll('button')].filter((button) => !button.disabled);
    buttons.forEach((button) => { button.disabled = true; });
    try {
    const fields = new FormData(form);
    if (form.matches('[data-training-assign-form]')) {
      const all = event.submitter?.matches('[data-training-assign-all]');
      const staffIds = fields.getAll('staff_ids').map(Number);
      if (!staffIds.length) { toast('Choose at least one trainee', '', 'error'); return; }
      if (!form.elements.due_on.checkValidity()) { form.elements.due_on.reportValidity(); return; }
      if (all && !await confirmAction({ title: 'Assign all reading?', message: `Add every active material not yet assigned to the ${staffIds.length === 1 ? 'selected trainee' : `${staffIds.length} selected trainees`}. Existing assignments and reading dates will not change.`, confirmLabel: 'Assign All' })) return;
      await run(() => api(all ? '/api/admin/training/assignments/all' : '/api/admin/training/assignments', { method: 'POST', body: {
        ...(!all ? { item_id: Number(fields.get('item_id')) } : {}), due_on: fields.get('due_on'), staff_ids: staffIds,
      } }), all ? (result) => result.count ? `${result.count} new assignment${result.count === 1 ? '' : 's'} added` : 'No new assignments needed — all materials are already assigned' : 'Reading assigned');
      return;
    }
    if (form.matches('[data-training-item-form], [data-training-edit-item]')) {
      const id = form.dataset.trainingEditItem;
      const body = Object.fromEntries(fields.entries());
      body.active = id ? fields.has('active') : true;
      await run(() => api(id ? `/api/admin/training/items/${id}` : '/api/admin/training/items', { method: 'POST', body }), id ? 'Material updated' : 'Material added');
      return;
    }
    if (form.matches('[data-training-edit-assignment]')) {
      await run(() => api(`/api/admin/training/assignments/${form.dataset.trainingEditAssignment}`, { method: 'POST', body: {
        due_on: fields.get('due_on'), active: fields.has('active'),
      } }), 'Assignment updated');
      return;
    }
    if (form.matches('[data-training-record]')) {
      await run(() => api(`/api/admin/training/assignments/${form.dataset.trainingRecord}/read`, { method: 'POST', body: { date: fields.get('date') } }), 'Reading date recorded');
      return;
    }
    if (form.matches('[data-training-staff-new]')) {
      await run(() => api('/api/admin/training/staff', { method: 'POST', body: { name: fields.get('name'), user_id: fields.get('user_id') ? Number(fields.get('user_id')) : null } }), 'Trainee added', () => form.reset());
      return;
    }
    if (form.matches('[data-training-staff-rename]')) {
      const id = Number(form.dataset.trainingStaffRename);
      const result = await run(() => api(`/api/admin/training/staff/${id}`, { method: 'POST', body: { name: fields.get('name') } }), 'Trainee name updated', () => { editingStaffId = null; editingStaffDraft = null; });
      if (result) root.querySelector(`[data-training-staff-edit="${id}"]`)?.focus();
      return;
    }
    if (form.matches('[data-training-staff-link]')) {
      const id = Number(form.dataset.trainingStaffLink);
      const person = (data.staff || []).find((row) => row.id === id);
      const userId = fields.get('user_id') ? Number(fields.get('user_id')) : null;
      const account = (data.users || []).find((row) => row.id === userId);
      if (userId !== person?.user_id && !await confirmAction({ title: userId ? `Link ${person?.name || 'this trainee'}?` : 'Unlink this trainee?', message: userId ? `Their assignments and reading dates will become visible to ${account?.display_name || 'this account'}.` : 'Their assignments and reading dates will stay with the trainee and be hidden from their former account.', confirmLabel: userId ? 'Link account' : 'Unlink account' })) return;
      await run(() => api(`/api/admin/training/staff/${id}`, { method: 'POST', body: { user_id: userId } }), userId ? 'Trainee linked' : 'Trainee unlinked');
    }
    } finally {
      savingForms.delete(form);
      buttons.forEach((button) => { button.disabled = false; });
    }
  });

  let pendingLiveRefresh = false;
  let liveRefreshRunning = false;
  const editing = () => root.contains(document.activeElement) && document.activeElement.matches('input, select, textarea');
  async function refreshLive() {
    if (editing() || liveRefreshRunning || pendingWrites) { pendingLiveRefresh = true; return; }
    pendingLiveRefresh = false;
    liveRefreshRunning = true;
    const version = dataVersion;
    try {
      const response = await api(admin ? '/api/admin/training' : '/api/training');
      if (editing() || pendingWrites || version !== dataVersion) { pendingLiveRefresh = true; return; }
      if (JSON.stringify(data) === JSON.stringify(response.data)) return;
      data = response.data;
      admin ? renderAdmin() : renderMine();
    } catch (error) {
      toast('Training did not refresh', error.message, 'error', 4000);
    } finally {
      liveRefreshRunning = false;
      if (pendingLiveRefresh && !editing() && !pendingWrites) refreshLive();
    }
  }
  root.addEventListener('erc:live-update', refreshLive);
  root.addEventListener('focusout', () => window.setTimeout(() => {
    if (pendingLiveRefresh && !editing()) refreshLive();
  }, 0));

  const searchTarget = window.ERCHub.searchTarget?.();
  if (searchTarget?.source === 'reading' && !admin) {
    const reading = (data.assignments || []).find(row => String(row.id) === searchTarget.key);
    if (reading) expandedMineCategory = reading.category;
  }
  if (searchTarget?.source === 'reading_catalogue' && admin) {
    const material = (data.items || []).find(item => String(item.id) === searchTarget.key);
    if (material) { activeTab = 'library'; expandedLibraryCategory = material.category; }
  }
  admin ? renderAdmin() : renderMine();
  root.querySelectorAll('[data-reading-intro]').forEach((element, index) => animateTrainingEntry(element, index * 65));
})();
