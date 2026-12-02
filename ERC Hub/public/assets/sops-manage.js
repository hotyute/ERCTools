(() => {
  'use strict';

  const dialog = document.querySelector('[data-sop-admin]');
  const openButton = document.querySelector('[data-sop-manage]');
  if (!dialog || !openButton) return;

  const { api, showDialog, toast } = window.ERCHub;
  const find = (name) => dialog.querySelector('[data-admin-' + name + ']');
  const panel = find('list-panel');
  const list = find('list');
  const form = find('editor');
  const error = find('error');
  const status = find('status');
  const views = [...dialog.querySelectorAll('[data-admin-view]')];
  const template = find('row');
  const labels = new Map([...form.elements.topic.options].map((option) => [option.value, option.textContent]));
  const endpoint = '/api/admin/sops';
  const canManage = dialog.dataset.canManage !== '0';
  let rows = [];
  let view = 'active';
  let editingId = null;
  let busy = false;
  let changed = false;

  function reveal(element) {
    if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    element.animate([
      { opacity: 0, transform: 'translateY(6px)' },
      { opacity: 1, transform: 'translateY(0)' },
    ], { duration: 200, easing: 'ease-out' });
  }

  function setError(message = '') {
    error.textContent = message;
    error.hidden = !message;
  }

  function setBusy(value) {
    busy = value;
    dialog.setAttribute('aria-busy', String(value));
    find('save').disabled = value;
  }

  function renderRows() {
    const active = rows.filter((row) => !row.archived_at);
    const archived = rows.filter((row) => row.archived_at);
    const visible = view === 'active' ? active : archived;
    dialog.querySelector('[data-admin-count="active"]').textContent = active.length;
    dialog.querySelector('[data-admin-count="archived"]').textContent = archived.length;
    views.forEach((button) => button.setAttribute('aria-pressed', String(button.dataset.adminView === view)));
    status.textContent = view === 'active' ? 'No active procedures.' : 'No archived procedures.';
    status.hidden = visible.length > 0;
    list.replaceChildren(...visible.map((row, index) => {
      const item = template.content.firstElementChild.cloneNode(true);
      item.dataset.sopId = row.id;
      item.dataset.topic = row.topic;
      item.querySelector('.sop-admin-order').textContent = String(index + 1).padStart(2, '0');
      item.querySelector('[data-row-title]').textContent = row.title;
      item.querySelector('[data-row-topic]').textContent = labels.get(row.topic);
      const archivedRow = Boolean(row.archived_at);
      item.querySelector('.sop-admin-order-actions').hidden = !canManage || archivedRow;
      item.querySelector('.sop-admin-order-actions').setAttribute('aria-label', 'Reorder ' + row.title);
      item.querySelector('[data-row-action="up"]').disabled = index === 0;
      item.querySelector('[data-row-action="down"]').disabled = index === visible.length - 1;
      item.querySelector('[data-row-action="archive"]').hidden = !canManage || archivedRow;
      item.querySelector('[data-row-action="restore"]').hidden = !canManage || !archivedRow;
      return item;
    }));
  }

  function showEditor(row) {
    setError();
    editingId = row?.id ?? null;
    form.reset();
    if (row) {
      ['title', 'topic', 'url', 'summary'].forEach((field) => { form.elements[field].value = row[field]; });
    }
    find('editor-title').textContent = row ? 'Edit SOP' : 'New SOP';
    panel.hidden = true;
    find('done').hidden = true;
    form.hidden = false;
    find('editor-actions').hidden = false;
    reveal(form);
    form.elements.title.focus();
  }

  function showList(focusId) {
    form.hidden = true;
    find('editor-actions').hidden = true;
    panel.hidden = false;
    find('done').hidden = false;
    renderRows();
    if (focusId !== undefined) {
      reveal(panel);
      (list.querySelector('[data-sop-id="' + focusId + '"] [data-row-action="edit"]') ?? find('add')).focus();
    }
  }

  openButton.addEventListener('click', async () => {
    if (busy) return;
    view = 'active';
    rows = [];
    setError();
    showList();
    status.textContent = 'Loading procedures…';
    setBusy(true);
    showDialog(dialog);
    reveal(dialog);
    try {
      rows = (await api(endpoint)).data;
      renderRows();
    } catch (problem) {
      status.hidden = true;
      setError(problem.message);
    } finally {
      setBusy(false);
    }
  });

  views.forEach((button) => button.addEventListener('click', () => {
    if (busy || view === button.dataset.adminView) return;
    view = button.dataset.adminView;
    setError();
    renderRows();
    reveal(list);
  }));

  find('add').addEventListener('click', () => { if (!busy) showEditor(); });
  find('back').addEventListener('click', () => {
    if (busy) return;
    setError();
    showList(editingId);
  });

  async function write(input, message, onSuccess) {
    setBusy(true);
    setError();
    try {
      rows = (await api(endpoint, { method: 'POST', body: input })).data;
      changed = true;
      onSuccess();
      if (message) toast(message);
    } catch (problem) {
      setError(problem.message);
    } finally {
      setBusy(false);
      if (changed && !dialog.open) location.reload();
    }
  }

  list.addEventListener('click', (event) => {
    const button = event.target.closest('[data-row-action]');
    if (!button || busy) return;
    const id = Number(button.closest('[data-sop-id]').dataset.sopId);
    const action = button.dataset.rowAction;
    if (action === 'edit') {
      showEditor(rows.find((row) => row.id === id));
      return;
    }
    const message = { archive: 'SOP archived', restore: 'SOP restored' }[action];
    write({ id, action }, message, () => {
      renderRows();
      const item = list.querySelector('[data-sop-id="' + id + '"]');
      const sameAction = item?.querySelector('[data-row-action="' + action + '"]:enabled');
      (sameAction ?? item?.querySelector('[data-row-action="edit"]')
        ?? dialog.querySelector('[data-admin-view][aria-pressed="true"]')).focus();
      reveal(item ?? list);
    });
  });

  form.addEventListener('submit', (event) => {
    event.preventDefault();
    if (busy) return;
    const fields = Object.fromEntries(new FormData(form));
    write({ ...fields, id: editingId, action: 'save' }, editingId ? 'SOP updated' : 'SOP added', () => {
      if (!editingId) view = 'active';
      showList(editingId);
    });
  });

  dialog.addEventListener('close', () => {
    if (changed && !busy) location.reload();
  });
})();
