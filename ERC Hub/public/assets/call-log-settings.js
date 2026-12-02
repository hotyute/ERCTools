(() => {
  'use strict';

  const hub = window.ERCHub;
  const callRoot = document.querySelector('[data-call-log]');
  const settingsDialog = document.querySelector('[data-call-settings-dialog]');
  if (!hub || !callRoot || !settingsDialog) return;

  const categoryDialog = document.querySelector('[data-call-category-dialog]');
  const categoryForm = categoryDialog?.querySelector('[data-call-category-form]');
  const priorityDialog = document.querySelector('[data-call-priority-dialog]');
  const priorityForm = priorityDialog?.querySelector('[data-call-priority-form]');
  let settings;
  try { settings = JSON.parse(settingsDialog.querySelector('[data-call-settings-state]').content.textContent); }
  catch { return; }

  const findCategory = (id) => settings.categories.find((item) => Number(item.id) === Number(id));
  const findPriority = (code) => settings.priorities.find((item) => item.code === code);
  const nextOrder = (items) => Math.min(9999, Math.max(0, ...items.map((item) => Number(item.display_order) || 0)) + 10);
  const make = (tag, className = '', value = '') => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (value !== '') node.textContent = value;
    return node;
  };

  function definitionRow(record, type) {
    const row = make('article', `call-definition-admin-row${record.active ? '' : ' archived'}`);
    const swatch = make('span', 'call-definition-swatch');
    swatch.style.setProperty('--call-definition-colour', record.colour);
    swatch.setAttribute('aria-hidden', 'true');
    const detail = make('span');
    detail.append(make('strong', '', record.name));
    const count = `${record.call_count} call${Number(record.call_count) === 1 ? '' : 's'}`;
    detail.append(make('small', '', type === 'category'
      ? `Order ${record.display_order} · ${count}`
      : `${record.code} · ${record.behaviour.charAt(0).toUpperCase()}${record.behaviour.slice(1)} · ${count}`));
    const state = make('em', record.active ? 'active' : '', record.active ? 'Active' : 'Archived');
    const actions = make('span', 'call-definition-row-actions');
    const edit = make('button', 'text-button', 'Edit');
    edit.type = 'button';
    edit.dataset[type === 'category' ? 'editCallCategory' : 'editCallPriority'] = String(type === 'category' ? record.id : record.code);
    const remove = make('button', 'text-button danger-text', 'Delete');
    remove.type = 'button';
    remove.dataset[type === 'category' ? 'deleteCallCategory' : 'deleteCallPriority'] = String(type === 'category' ? record.id : record.code);
    actions.append(edit, remove);
    row.append(swatch, detail, state, actions);
    return row;
  }

  function renderSettings(animate = false) {
    settingsDialog.querySelector('[data-call-settings-total]').textContent = String(settings.stats.total_calls);
    settingsDialog.querySelector('[data-call-settings-categories]').textContent = String(settings.stats.active_categories);
    settingsDialog.querySelector('[data-call-settings-priorities]').textContent = String(settings.stats.active_priorities);
    for (const [type, list] of [['category', settings.categories], ['priority', settings.priorities]]) {
      const container = settingsDialog.querySelector(`[data-call-settings-${type}-list]`);
      container.replaceChildren(...list.map((record) => definitionRow(record, type)));
      if (animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        container.animate([{ opacity: .55, transform: 'translateY(5px)' }, { opacity: 1, transform: 'translateY(0)' }],
          { duration: 250, easing: 'ease-out' });
      }
    }
    document.dispatchEvent(new CustomEvent('erc:call-definitions-updated', { detail: settings }));
  }

  function syncPreview(form, type) {
    const colour = form.elements.colour.value || '#718096';
    const name = form.elements.name.value.trim() || `${type === 'category' ? 'Category' : 'Priority'} preview`;
    const preview = form.querySelector(`[data-${type}-preview]`);
    preview.textContent = name;
    preview.style.setProperty('--call-definition-colour', colour);
    form.querySelector(`[data-${type}-colour-value]`).value = colour.toUpperCase();
  }

  function openCategory(id = null) {
    const record = id === null ? null : findCategory(id);
    if (id !== null && !record) return;
    categoryForm.reset();
    categoryForm.elements.id.value = record?.id || '';
    categoryForm.elements.name.value = record?.name || '';
    categoryForm.elements.colour.value = record?.colour || '#168B7A';
    categoryForm.elements.display_order.value = record?.display_order ?? nextOrder(settings.categories);
    categoryForm.elements.active.checked = record ? Boolean(record.active) : true;
    categoryForm.querySelector('[data-call-category-title]').textContent = record ? 'Edit category' : 'Add category';
    categoryForm.querySelector('[data-category-impact]').textContent = record
      ? `${record.call_count} existing call${Number(record.call_count) === 1 ? '' : 's'} use this category`
      : 'Ready for new calls once saved';
    syncPreview(categoryForm, 'category');
    hub.showDialog(categoryDialog);
    window.setTimeout(() => categoryForm.elements.name.focus(), 40);
  }

  function openPriority(code = null) {
    const record = code === null ? null : findPriority(code);
    if (code !== null && !record) return;
    priorityForm.reset();
    priorityForm.elements.existing_code.value = record?.code || '';
    priorityForm.elements.name.value = record?.name || '';
    priorityForm.elements.code.value = record?.code || '';
    priorityForm.elements.code.readOnly = Boolean(record);
    priorityForm.elements.colour.value = record?.colour || '#D69A33';
    priorityForm.elements.behaviour.value = record?.behaviour || 'standard';
    priorityForm.elements.display_order.value = record?.display_order ?? nextOrder(settings.priorities);
    priorityForm.elements.active.checked = record ? Boolean(record.active) : true;
    priorityForm.querySelector('[data-call-priority-title]').textContent = record ? 'Edit priority' : 'Add priority';
    priorityForm.querySelector('[data-priority-code-help]').textContent = record
      ? 'Stable code — intentionally locked to protect existing calls.'
      : 'Optional; leave blank to create it automatically from the name.';
    priorityForm.querySelector('[data-priority-impact]').textContent = record
      ? `${record.call_count} existing call${Number(record.call_count) === 1 ? '' : 's'} use this priority`
      : 'Ready for new calls once saved';
    syncPreview(priorityForm, 'priority');
    hub.showDialog(priorityDialog);
    window.setTimeout(() => priorityForm.elements.name.focus(), 40);
  }

  async function openSettings() {
    hub.showDialog(settingsDialog);
    try {
      const response = await hub.api('/api/admin/call-log/settings');
      if (settingsDialog.open) { settings = response.data; renderSettings(); }
    } catch (error) {
      hub.toast('Could not refresh Call Log settings', error.message, 'error', 5000);
    }
  }

  callRoot.addEventListener('click', (event) => {
    if (event.target.closest('[data-manage-call-settings]')) openSettings();
  });
  settingsDialog.addEventListener('close', () => {
    window.ERCHubLive?.refresh();
    const url = new URL(window.location.href);
    if (url.searchParams.get('settings') === '1') {
      url.searchParams.delete('settings');
      window.history.replaceState({}, '', url);
    }
  });
  settingsDialog.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.hasAttribute('data-new-call-category')) openCategory();
    else if (button.hasAttribute('data-new-call-priority')) openPriority();
    else if (button.dataset.editCallCategory) openCategory(Number(button.dataset.editCallCategory));
    else if (button.dataset.editCallPriority) openPriority(button.dataset.editCallPriority);
    else if (button.dataset.deleteCallCategory) deleteDefinition('category', button);
    else if (button.dataset.deleteCallPriority) deleteDefinition('priority', button);
  });

  async function deleteDefinition(type, button) {
    const record = type === 'category'
      ? findCategory(button.dataset.deleteCallCategory)
      : findPriority(button.dataset.deleteCallPriority);
    if (!record) return;
    const confirmed = await hub.confirm({
      title: `Delete “${record.name}”?`,
      message: `${record.call_count} historical call${Number(record.call_count) === 1 ? '' : 's'} use this ${type}. Those records will keep their saved name and colour, but this choice cannot be used for new calls.`,
      confirmLabel: `Delete ${type}`,
      danger: true,
    });
    if (!confirmed) return;
    button.disabled = true;
    try {
      const endpoint = type === 'category'
        ? `/api/admin/call-log/categories/${record.id}`
        : `/api/admin/call-log/priorities/${encodeURIComponent(record.code)}`;
      const response = await hub.api(endpoint, { method: 'DELETE' });
      settings = response.data;
      renderSettings(true);
      hub.toast(`${type === 'category' ? 'Category' : 'Priority'} deleted`, 'Historical calls remain unchanged.');
    } catch (error) {
      button.disabled = false;
      hub.toast(`Could not delete ${type}`, error.message, 'error', 6000);
    }
  }

  for (const [type, form] of [['category', categoryForm], ['priority', priorityForm]]) {
    for (const name of ['name', 'colour']) {
      form.elements[name].addEventListener('input', () => syncPreview(form, type));
    }
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const submit = form.querySelector('[type="submit"]');
      submit.disabled = true;
      const key = type === 'category' ? form.elements.id.value : form.elements.existing_code.value;
      const endpoint = type === 'category'
        ? `/api/admin/call-log/categories${key ? `/${Number(key)}` : ''}`
        : `/api/admin/call-log/priorities${key ? `/${encodeURIComponent(key)}` : ''}`;
      const body = {
        name: form.elements.name.value,
        colour: form.elements.colour.value,
        display_order: Number(form.elements.display_order.value),
        active: form.elements.active.checked,
      };
      if (type === 'priority') {
        body.code = form.elements.code.value;
        body.behaviour = form.elements.behaviour.value;
      }
      try {
        const response = await hub.api(endpoint, { method: 'POST', body });
        settings = response.data;
        renderSettings(true);
        hub.closeDialog(type === 'category' ? categoryDialog : priorityDialog);
        hub.toast(key ? `${type === 'category' ? 'Category' : 'Priority'} updated` : `${type === 'category' ? 'Category' : 'Priority'} added`,
          'The live Call Log uses the saved settings.');
      } catch (error) {
        hub.toast(`Could not save ${type}`, error.message, 'error', 5500);
      } finally {
        submit.disabled = false;
      }
    });
  }
  priorityForm.elements.code.addEventListener('input', (event) => {
    if (!event.target.readOnly) event.target.value = event.target.value.toLowerCase().replace(/[^a-z0-9_-]/g, '');
  });

  renderSettings();
  if (new URLSearchParams(window.location.search).get('settings') === '1') window.setTimeout(openSettings, 80);
})();
