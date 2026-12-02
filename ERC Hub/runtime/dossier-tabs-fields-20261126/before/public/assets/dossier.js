(() => {
  const root = document.querySelector('[data-dossier]');
  if (!root) return;

  const hub = window.ERCHub;
  const dialog = root.querySelector('[data-dossier-dialog]');
  const form = dialog?.querySelector('[data-dossier-form]');
  const typeDialog = root.querySelector('[data-dossier-type-dialog]');
  const typeForm = typeDialog?.querySelector('[data-dossier-type-form]');
  const typeList = typeForm?.querySelector('[data-dossier-type-list]');
  const typeEditor = typeForm?.querySelector('[data-dossier-type-editor]');
  const pageError = root.querySelector('[data-dossier-error]');
  let editing = null;
  let editingType = null;

  function showError(target, message = '') {
    target.textContent = message;
    target.hidden = message === '';
  }

  function updateFields() {
    const type = form.elements.entry_type.value;
    const abbreviation = type === 'abbreviation';
    form.querySelector('[data-dossier-title-label]').textContent = abbreviation ? 'Abbreviation' : 'Title';
    form.elements.title.maxLength = abbreviation ? 40 : 160;
    form.querySelector('[data-dossier-expansion]').hidden = !abbreviation;
    form.elements.expansion.disabled = !abbreviation;
    form.elements.expansion.required = abbreviation;
    form.querySelector('[data-dossier-body-label]').textContent = type === 'reference'
      ? 'Reference note' : abbreviation ? 'Notes (optional)' : 'Details (optional)';
    form.elements.body.required = type === 'reference';
  }

  function openEditor(entry = null, parentId = root.dataset.parentId, parentTitle = root.dataset.parentTitle) {
    editing = entry;
    form.reset();
    showError(form.querySelector('[data-dossier-form-error]'));
    const filedUnder = entry ? entry.parent_title : parentTitle;
    const context = form.querySelector('[data-dossier-parent-note]');
    context.hidden = !filedUnder;
    context.textContent = filedUnder ? `Filed under ${filedUnder}` : '';
    dialog.querySelector('h2').textContent = entry ? 'Edit entry' : parentId ? 'Add nested entry' : 'Add entry';
    const deleteButton = form.querySelector('[data-dossier-delete-entry]');
    if (deleteButton) deleteButton.hidden = !entry;
    const type = form.elements.entry_type;
    const sectionType = Array.from(type.options).find(option => option.value === root.dataset.section)?.value;
    type.value = entry?.entry_type ?? sectionType ?? (parentId ? 'reference' : 'abbreviation');
    updateFields();
    form.elements.parent_id.value = entry?.parent_id ?? parentId ?? '';
    form.elements.title.value = entry?.title ?? '';
    form.elements.expansion.value = entry?.expansion ?? '';
    form.elements.body.value = entry?.body ?? '';
    hub.showDialog(dialog);
  }

  function setTypeEditor(open) {
    typeEditor.hidden = !open;
    typeList.hidden = open;
    typeForm.querySelectorAll('[data-dossier-type-list-action]').forEach(button => { button.hidden = open; });
    typeForm.querySelectorAll('[data-dossier-type-edit-action]').forEach(button => { button.hidden = !open; });
    const deleteButton = typeForm.querySelector('[data-dossier-delete-type]');
    if (deleteButton) deleteButton.hidden = !open || !editingType;
    typeForm.elements.name.required = open;
    typeDialog.querySelector('h2').textContent = open
      ? (editingType ? 'Edit entry type' : 'New entry type') : 'Entry types';
  }

  function openTypeEditor(type = null) {
    editingType = type;
    typeForm.elements.name.value = type?.name ?? '';
    typeForm.querySelector('[data-dossier-icon-picker]').replaceChildren(hub.createIconPicker({
      name: 'icon_name', label: 'Icon', value: type?.icon_name ?? 'file-text',
    }));
    showError(typeForm.querySelector('[data-dossier-type-error]'));
    setTypeEditor(true);
    typeForm.elements.name.focus();
  }

  async function deleteEdited(button, record, isType) {
    const editor = button.form;
    const submit = editor.querySelector('[type="submit"]');
    if (!record || button.disabled || submit.disabled) return;
    const errorLine = editor.querySelector(isType ? '[data-dossier-type-error]' : '[data-dossier-form-error]');
    const label = isType ? 'entry type' : 'entry';
    const key = isType ? record.type_key : record.id;
    const name = isType ? record.name : record.title;
    button.disabled = true;
    submit.disabled = true;
    let deleted = false;

    try {
      const confirmed = await hub.confirm({
        title: `Delete ${label}?`,
        message: `“${name}” will be permanently deleted.`,
        confirmLabel: 'Delete permanently',
        danger: true,
      });
      if (!confirmed) return;
      showError(errorLine);
      const resource = isType ? 'types' : 'entries';
      await hub.api(`/api/dossier/${resource}/${key}`, { method: 'DELETE', body: { version: record.version } });

      const destination = new URL(window.location.href);
      if (isType && destination.searchParams.get('section') === key) {
        destination.searchParams.delete('section');
      } else if (!isType && destination.hash === `#dossier-entry-${key}`) {
        destination.hash = '';
      }
      if (destination.href !== window.location.href) window.history.replaceState(window.history.state, '', destination);
      deleted = true;
      window.location.reload();
    } catch (error) {
      showError(errorLine, error.message);
    } finally {
      if (!deleted) {
        button.disabled = false;
        submit.disabled = false;
        if (editor.closest('dialog')?.open) button.focus({ preventScroll: true });
      }
    }
  }

  form?.elements.entry_type.addEventListener('change', updateFields);
  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = form.querySelector('[type="submit"]');
    if (submit.disabled) return;
    submit.disabled = true;
    const errorLine = form.querySelector('[data-dossier-form-error]');
    showError(errorLine);
    const entry = editing;
    const payload = Object.fromEntries(new FormData(form));
    if (entry) payload.version = entry.version;

    try {
      const endpoint = entry ? `/api/dossier/entries/${entry.id}` : '/api/dossier/entries';
      const response = await hub.api(endpoint, { method: 'POST', body: payload });
      const section = root.dataset.section;
      if (entry && (root.dataset.parentId || section === 'all' || section === payload.entry_type)) {
        window.location.reload();
      } else {
        const destination = new URL(root.dataset.url, window.location.href);
        if (payload.parent_id) {
          destination.searchParams.set('parent', payload.parent_id);
          destination.hash = `dossier-entry-${response.id}`;
        } else if (section !== 'all') {
          destination.searchParams.set('section', payload.entry_type);
        }
        if (destination.pathname === window.location.pathname && destination.search === window.location.search) {
          window.history.replaceState(null, '', destination);
          window.location.reload();
        } else {
          window.location.assign(destination);
        }
      }
    } catch (error) {
      showError(errorLine, error.message);
      submit.disabled = false;
    }
  });

  typeForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (typeEditor.hidden) return;
    const submit = typeForm.querySelector('[type="submit"]');
    if (submit.disabled) return;
    submit.disabled = true;
    const errorLine = typeForm.querySelector('[data-dossier-type-error]');
    showError(errorLine);
    const type = editingType;
    const payload = Object.fromEntries(new FormData(typeForm));
    if (type) payload.version = type.version;

    try {
      const endpoint = type ? `/api/dossier/types/${type.type_key}` : '/api/dossier/types';
      const response = await hub.api(endpoint, { method: 'POST', body: payload });
      if (type || root.dataset.parentId || root.dataset.section === 'archive') {
        window.location.reload();
      } else {
        const destination = new URL(root.dataset.url, window.location.href);
        destination.searchParams.set('section', response.type_key);
        window.location.assign(destination);
      }
    } catch (error) {
      showError(errorLine, error.message);
      submit.disabled = false;
    }
  });

  root.addEventListener('click', async (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    if (button.hasAttribute('data-dossier-new')) {
      openEditor();
    } else if (button.dataset.dossierEdit) {
      openEditor(JSON.parse(button.dataset.dossierEdit));
    } else if (button.dataset.dossierNest) {
      openEditor(null, button.dataset.dossierNest, button.dataset.parentTitle);
    } else if (button.hasAttribute('data-dossier-types')) {
      setTypeEditor(false);
      hub.showDialog(typeDialog);
    } else if (button.hasAttribute('data-dossier-new-type')) {
      openTypeEditor();
    } else if (button.dataset.dossierEditType) {
      openTypeEditor(JSON.parse(button.dataset.dossierEditType));
    } else if (button.hasAttribute('data-dossier-type-back')) {
      setTypeEditor(false);
      typeForm.querySelector('[data-dossier-new-type]').focus();
    } else if (button.hasAttribute('data-dossier-delete-entry')) {
      await deleteEdited(button, editing, false);
    } else if (button.hasAttribute('data-dossier-delete-type')) {
      await deleteEdited(button, editingType, true);
    } else if (button.dataset.dossierMove && !button.disabled) {
      const { dossierMove, entryId, version } = button.dataset;
      showError(pageError);
      button.disabled = true;
      try {
        await hub.api(`/api/dossier/entries/${entryId}/${dossierMove}`, { method: 'POST', body: { version } });
        window.location.reload();
      } catch (error) {
        showError(pageError, error.message);
        button.disabled = false;
      }
    }
  });
})();
