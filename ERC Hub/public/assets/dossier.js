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
  const typeData = root.querySelector('[data-dossier-type-data]');
  const types = typeData ? JSON.parse(typeData.textContent) : {};
  const inputFields = form?.querySelector('[data-dossier-custom-fields]');
  const fieldTemplate = root.querySelector('[data-dossier-field-template]');
  const fieldList = typeForm?.querySelector('[data-dossier-field-list]');
  let editing = null;
  let editingType = null;
  let answers = {};

  function fileUrl(id) {
    const url = new URL(root.dataset.url, window.location.href);
    if (id) url.searchParams.set('parent', id);
    return url;
  }

  for (const activeTab of root.querySelectorAll('[data-dossier-file-tabs] [aria-current="page"], .dossier-tabs [aria-current="page"]')) {
    const tabs = activeTab.parentElement;
    const left = activeTab.getBoundingClientRect().left - tabs.getBoundingClientRect().left;
    if (left + activeTab.offsetWidth > tabs.clientWidth) tabs.scrollLeft = left - 8;
  }

  function showError(target, message = '') {
    target.textContent = message;
    target.hidden = message === '';
  }

  function updateFields() {
    Object.assign(answers, readAnswers());
    const type = form.elements.entry_type.value;
    const definition = types[type];
    const fields = definition?.fields ?? [];
    const abbreviation = type === 'abbreviation';
    form.querySelector('[data-dossier-title-label]').textContent = abbreviation ? 'Abbreviation' : definition?.title_label ?? 'Title';
    form.elements.title.maxLength = abbreviation ? 40 : 160;
    form.querySelector('[data-dossier-expansion]').hidden = !abbreviation;
    form.elements.expansion.disabled = !abbreviation;
    form.elements.expansion.required = abbreviation;
    form.querySelector('[data-dossier-body-label]').textContent = type === 'reference'
      ? 'Reference note' : abbreviation ? 'Notes (optional)' : type === 'section' ? 'Overview (optional)' : 'Details (optional)';
    form.elements.body.disabled = fields.length > 0 && form.elements.body.value.trim() === '';
    form.querySelector('[data-dossier-body]').hidden = form.elements.body.disabled;
    form.elements.body.required = type === 'reference';
    const showPlacement = editing !== null && type !== 'section';
    form.querySelector('[data-dossier-placement]').hidden = !showPlacement;
    form.elements.is_tab.disabled = !showPlacement;
    inputFields.replaceChildren(...fields.map(answerField));
  }

  function readAnswers() {
    return Object.fromEntries([...inputFields.querySelectorAll('[data-dossier-answer]')].map(control => [
      control.dataset.dossierAnswer,
      control.type === 'checkbox' ? control.checked : control.value,
    ]));
  }

  function answerField(field) {
    const label = document.createElement('label');
    const heading = document.createElement('span');
    const value = answers[field.id];
    const control = document.createElement({ textarea: 'textarea', select: 'select' }[field.type] ?? 'input');
    label.className = field.type === 'checkbox' ? 'dossier-required dossier-check-answer' : 'stacked-field';
    heading.textContent = field.label;
    control.dataset.dossierAnswer = field.id;
    control.required = field.required;
    if (field.required) {
      const mark = document.createElement('span');
      mark.className = 'dossier-required-mark';
      mark.textContent = '*';
      mark.setAttribute('aria-hidden', 'true');
      heading.append(mark);
    }
    if (field.type === 'select') {
      control.append(new Option('Choose an option', ''), ...field.options.map(option => new Option(option, option)));
      if (value && !field.options.includes(value)) control.add(new Option(value + ' (previous choice)', value));
    } else if (field.type === 'textarea') {
      control.rows = 4;
      control.maxLength = 8000;
    } else {
      control.type = field.type;
      if (field.type === 'number') control.step = 'any';
      if (field.type === 'email') control.maxLength = 254;
      if (field.type === 'url') control.maxLength = 2048;
      if (field.type === 'tel') control.maxLength = 100;
      if (field.type === 'text') control.maxLength = 500;
    }
    if (field.type === 'checkbox') {
      control.checked = value === true;
      label.append(control, heading);
    } else {
      control.value = value ?? '';
      label.append(heading, control);
    }
    return label;
  }

  function openEditor(entry = null, mode = 'entry') {
    editing = entry;
    form.reset();
    showError(form.querySelector('[data-dossier-form-error]'));
    const filedUnder = entry ? entry.parent_title : root.dataset.parentTitle;
    const context = form.querySelector('[data-dossier-parent-note]');
    context.hidden = !filedUnder;
    context.textContent = filedUnder ? `Filed under ${filedUnder}` : '';
    const asTab = mode === 'tab';
    dialog.querySelector('h2').textContent = entry ? 'Edit entry' : asTab ? 'Add tab' : 'Add entry';
    const deleteButton = form.querySelector('[data-dossier-delete-entry]');
    if (deleteButton) deleteButton.hidden = !entry;
    const parentId = entry ? entry.parent_id : root.dataset.parentId;
    const type = form.elements.entry_type;
    const sectionOption = type.querySelector('option[value="section"]');
    sectionOption.hidden = sectionOption.disabled = !entry && Boolean(parentId) && !asTab;
    const preferredType = asTab ? 'section' : root.dataset.section;
    const defaultOption = [...type.options].find(option => option.value === preferredType && !option.disabled);
    type.value = entry?.entry_type ?? defaultOption?.value ?? (parentId ? 'abbreviation' : 'section');
    form.elements.parent_id.value = entry?.parent_id ?? parentId ?? '';
    form.elements.is_tab.checked = entry ? Number(entry.is_tab) === 1 : asTab;
    form.elements.title.value = entry?.title ?? '';
    form.elements.expansion.value = entry?.expansion ?? '';
    form.elements.body.value = entry?.body ?? '';
    inputFields.replaceChildren();
    answers = Object.fromEntries(Object.entries(entry?.fields ?? {}).map(([id, field]) => [id, field.value]));
    updateFields();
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
    typeForm.elements.title_label.value = type?.title_label ?? '';
    fieldEditor.clear();
    for (const field of type?.fields ?? []) fieldEditor.add(field);
    typeForm.querySelector('[data-dossier-icon-picker]').replaceChildren(hub.createIconPicker({
      name: 'icon_name', label: 'Icon', value: type?.icon_name ?? 'file-text',
    }));
    showError(typeForm.querySelector('[data-dossier-type-error]'));
    setTypeEditor(true);
    typeForm.elements.name.focus();
  }

  function syncChoices(row) {
    const dropdown = row.querySelector('[data-dossier-field-type]').value === 'select';
    const choices = row.querySelector('[data-dossier-choices]');
    choices.disabled = !dropdown;
    choices.required = dropdown;
    row.querySelector('[data-dossier-choice-group]').hidden = !dropdown;
  }

  const fieldEditor = fieldList && hub.createLineEditor({
    container: fieldList,
    selector: '[data-dossier-field-row]',
    addButton: typeForm.querySelector('[data-dossier-add-field]'),
    removeSelector: '[data-dossier-remove-field]',
    focusSelector: '[data-dossier-field-label]',
    max: Number(fieldTemplate.dataset.maxFields),
    scrollOnFocus: true,
    createRow(field) {
      const row = fieldTemplate.content.firstElementChild.cloneNode(true);
      row.dataset.fieldId = field.id ?? '';
      row.querySelector('[data-dossier-field-label]').value = field.label ?? '';
      row.querySelector('[data-dossier-field-type]').value = field.type ?? 'text';
      row.querySelector('[data-dossier-choices]').value = (field.options ?? []).join('\n');
      row.querySelector('[data-dossier-required]').checked = field.required ?? false;
      syncChoices(row);
      return row;
    },
    onChange(rows) {
      rows.forEach((row, index) => {
        row.querySelector('[data-dossier-field-move="-1"]').disabled = index === 0;
        row.querySelector('[data-dossier-field-move="1"]').disabled = index === rows.length - 1;
        row.querySelector('[data-dossier-field-legend]').textContent = row.querySelector('[data-dossier-field-label]').value.trim() || 'Field';
      });
    },
  });

  fieldList?.addEventListener('change', event => {
    if (event.target.matches('[data-dossier-field-type]')) syncChoices(event.target.closest('[data-dossier-field-row]'));
    if (event.target.matches('[data-dossier-field-label]')) fieldEditor.refresh();
  });

  fieldList?.addEventListener('click', event => {
    const button = event.target.closest('[data-dossier-field-move]');
    if (!button) return;
    const row = button.closest('[data-dossier-field-row]');
    const rows = fieldEditor.rows();
    const next = rows[rows.indexOf(row) + Number(button.dataset.dossierFieldMove)];
    if (!next) return;
    if (button.dataset.dossierFieldMove === '-1') next.before(row);
    else next.after(row);
    fieldEditor.refresh();
    (button.disabled ? row.querySelector('[data-dossier-field-label]') : button).focus();
  });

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

      if (!isType && String(key) === root.dataset.parentId) {
        deleted = true;
        window.location.assign(fileUrl(record.parent_id));
        return;
      }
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
    payload.is_tab = payload.entry_type === 'section' || form.elements.is_tab.checked;
    payload.fields = readAnswers();
    payload.type_version = types[payload.entry_type].version;
    if (entry) payload.version = entry.version;

    try {
      const endpoint = entry ? `/api/dossier/entries/${entry.id}` : '/api/dossier/entries';
      const response = await hub.api(endpoint, { method: 'POST', body: payload });
      const section = root.dataset.section;
      if (!entry && payload.parent_id && !payload.is_tab) {
        const destination = fileUrl(payload.parent_id);
        destination.hash = `dossier-entry-${response.id}`;
        window.history.replaceState(window.history.state, '', destination);
        window.location.reload();
      } else if (entry && (root.dataset.parentId || section === 'all' || section === payload.entry_type)) {
        window.location.reload();
      } else {
        window.location.assign(fileUrl(response.id));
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
    payload.fields = fieldEditor.rows().map(row => ({
      id: row.dataset.fieldId,
      label: row.querySelector('[data-dossier-field-label]').value,
      type: row.querySelector('[data-dossier-field-type]').value,
      required: row.querySelector('[data-dossier-required]').checked,
      options: row.querySelector('[data-dossier-choices]').value.split(/\r?\n/).map(line => line.trim()).filter(Boolean),
    }));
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
      openEditor(null, button.dataset.dossierNew);
    } else if (button.dataset.dossierEdit) {
      openEditor(JSON.parse(button.dataset.dossierEdit));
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
        if (entryId === root.dataset.parentId) {
          window.location.assign(fileUrl(dossierMove === 'restore' ? entryId : root.dataset.upId));
        } else {
          window.location.reload();
        }
      } catch (error) {
        showError(pageError, error.message);
        button.disabled = false;
      }
    }
  });
})();
