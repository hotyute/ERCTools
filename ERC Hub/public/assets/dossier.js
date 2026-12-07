(() => {
  const root = document.querySelector('[data-dossier]');
  const hub = window.ERCHub;
  if (!root || !hub) return;

  let workspace = root.querySelector('[data-dossier-workspace]');
  let navigation;
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const reader = root.querySelector('[data-dossier-reader]');
  const readerSheet = reader.querySelector('[data-dossier-reader-sheet]');
  const readerContent = reader.querySelector('[data-dossier-reader-content]');
  const readerError = reader.querySelector('[data-dossier-reader-error]');
  const dialog = root.querySelector('[data-dossier-dialog]');
  const form = dialog?.querySelector('[data-dossier-form]');
  const typeDialog = root.querySelector('[data-dossier-type-dialog]');
  const typeForm = typeDialog?.querySelector('[data-dossier-type-form]');
  const typeList = typeForm?.querySelector('[data-dossier-type-list]');
  const typeEditor = typeForm?.querySelector('[data-dossier-type-editor]');
  const typeData = root.querySelector('[data-dossier-type-data]');
  const types = typeData ? JSON.parse(typeData.textContent) : {};
  const inputFields = form?.querySelector('[data-dossier-custom-fields]');
  const fieldTemplate = root.querySelector('[data-dossier-field-template]');
  const fieldList = typeForm?.querySelector('[data-dossier-field-list]');
  let editing = null;
  let editingType = null;
  let editorKind = 'paper';
  let answers = {};
  let paperSource = null;
  let readerAnimation = null;

  function shelfUrl() {
    return new URL(root.dataset.url, window.location.href);
  }

  function fileUrl(id) {
    const url = shelfUrl();
    if (id) url.searchParams.set('parent', id);
    else url.searchParams.set('view', 'general');
    return url;
  }

  function entryKind(entry) {
    if (Number(entry.is_dossier)) return 'dossier';
    return Number(entry.is_file) ? 'tab' : 'paper';
  }

  function revealCurrentTab() {
    const tab = workspace.querySelector('[data-dossier-tab-rail] [aria-current]');
    if (!tab) return;
    const rail = tab.parentElement;
    const right = tab.getBoundingClientRect().right - rail.getBoundingClientRect().right;
    if (right > 0) rail.scrollLeft += right + 8;
  }
  revealCurrentTab();

  function showError(target, message = '') {
    target.textContent = message;
    target.hidden = message === '';
  }

  async function openFolder(destination, { history = 'push', filedId = null } = {}) {
    navigation?.abort();
    const request = new AbortController();
    navigation = request;
    workspace.setAttribute('aria-busy', 'true');
    try {
      const response = await fetch(destination, { cache: 'no-store', signal: request.signal });
      const parsed = new DOMParser().parseFromString(await response.text(), 'text/html');
      const next = parsed.querySelector('[data-dossier-workspace]');
      if (request.signal.aborted) return false;
      if (!response.ok || response.redirected || !next) throw new Error('Could not load the Dossier.');

      hub.closeDialog(reader);
      workspace.replaceWith(next);
      workspace = next;
      if (history === 'push' && destination.href !== window.location.href) window.history.pushState(null, '', destination);
      if (history === 'replace') window.history.replaceState(null, '', destination);
      revealCurrentTab();
      workspace.classList.add('dossier-workspace--arrived');

      const filed = filedId && workspace.querySelector(`[data-dossier-read="${CSS.escape(String(filedId))}"]`);
      if (filed) {
        filed.closest('.dossier-sheet-slot').classList.add('dossier-sheet-slot--filed');
        filed.focus({ preventScroll: true });
        filed.scrollIntoView({ block: 'nearest' });
      } else if (history !== 'pop') {
        const heading = workspace.querySelector('[data-dossier-heading]');
        heading.focus({ preventScroll: true });
        heading.scrollIntoView({ block: 'nearest' });
      }
      return true;
    } catch (error) {
      if (request.signal.aborted) return false;
      if (history === 'push') window.location.assign(destination);
      else window.location.replace(destination);
      return false;
    } finally {
      if (navigation === request) {
        navigation = null;
        workspace.removeAttribute('aria-busy');
      }
    }
  }

  function paperPosition(source, sheet) {
    if (!source?.width || source.bottom < 0 || source.top > reader.clientHeight) return 'translateY(35px) scale(.94)';
    const scale = Math.min(source.width / sheet.width, source.height / sheet.height, .95);
    const x = source.left + (source.width - sheet.width * scale) / 2 - sheet.left;
    const y = source.top + (source.height - sheet.height * scale) / 2 - sheet.top;
    return `translate(${x}px, ${y}px) scale(${scale}) rotate(-3deg)`;
  }

  function openPaper(link) {
    const template = link.parentElement.querySelector('[data-dossier-paper]');
    if (!template || reader.open) return;
    const source = link.getBoundingClientRect();
    paperSource = link;
    link.classList.add('dossier-paper-preview--lifted');
    readerContent.replaceChildren(template.content.cloneNode(true));
    showError(readerError);
    hub.showDialog(reader);
    readerSheet.scrollTop = 0;
    if (!reduceMotion.matches && readerSheet.animate) {
      const start = paperPosition(source, readerSheet.getBoundingClientRect());
      readerAnimation = readerSheet.animate([
        { transform: start, opacity: .7 },
        { transform: 'translateY(-7px) scale(1.015) rotate(.35deg)', opacity: 1, offset: .79 },
        { transform: 'none', opacity: 1 },
      ], { duration: 530, easing: 'cubic-bezier(.21,.7,.23,1)' });
    }
  }

  async function returnPaper() {
    if (!reader.open || reader.classList.contains('dossier-reader--returning')) return;
    if (reduceMotion.matches || !readerSheet.animate) {
      hub.closeDialog(reader);
      return;
    }
    const { transform, opacity } = getComputedStyle(readerSheet);
    const start = { transform, opacity };
    readerAnimation?.cancel();
    const source = paperSource?.getBoundingClientRect();
    const end = paperPosition(source, readerSheet.getBoundingClientRect());
    reader.classList.add('dossier-reader--returning');
    const animation = readerSheet.animate([start, { transform: end, opacity: .18 }], {
      duration: 340, easing: 'cubic-bezier(.49,.02,.78,.49)', fill: 'forwards',
    });
    readerAnimation = animation;
    try {
      await animation.finished;
      hub.closeDialog(reader);
    } catch {
      // Folder navigation can close the paper while it is returning.
    }
  }

  reader.querySelector('[data-dossier-return]').addEventListener('click', returnPaper);
  reader.addEventListener('cancel', event => {
    event.preventDefault();
    void returnPaper();
  });
  let pointerOnBackdrop = false;
  reader.addEventListener('pointerdown', event => { pointerOnBackdrop = event.target === reader; });
  reader.addEventListener('pointercancel', () => { pointerOnBackdrop = false; });
  reader.addEventListener('click', event => {
    if (event.target === reader && pointerOnBackdrop) void returnPaper();
    pointerOnBackdrop = false;
  });
  reader.addEventListener('close', () => {
    if (reader.open) return;
    readerAnimation?.cancel();
    readerAnimation = null;
    reader.classList.remove('dossier-reader--returning');
    readerContent.replaceChildren();
    paperSource?.classList.remove('dossier-paper-preview--lifted');
    paperSource = null;
  });

  root.addEventListener('click', event => {
    const link = event.target.closest('a[data-dossier-link], a[data-dossier-read]');
    if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    event.preventDefault();
    if (link.hasAttribute('data-dossier-read')) openPaper(link);
    else void openFolder(new URL(link.href));
  });

  root.addEventListener('submit', event => {
    if (!event.target.matches('.dossier-search')) return;
    event.preventDefault();
    const destination = new URL(event.target.action);
    for (const [name, value] of new FormData(event.target)) {
      if (value.trim() && (name !== 'section' || value !== 'all')) destination.searchParams.set(name, value.trim());
    }
    void openFolder(destination);
  });
  root.addEventListener('change', event => {
    if (event.target.matches('.dossier-filter select')) event.target.form.requestSubmit();
  });
  window.addEventListener('popstate', () => {
    const destination = new URL(window.location.href);
    if (destination.pathname !== shelfUrl().pathname) return;
    if (dialog?.open) hub.closeDialog(dialog);
    if (typeDialog?.open) hub.closeDialog(typeDialog);
    void openFolder(destination, { history: 'pop' });
  });

  function updateFields() {
    Object.assign(answers, readAnswers());
    const type = form.elements.entry_type.disabled ? 'section' : form.elements.entry_type.value;
    const definition = types[type];
    const fields = definition?.fields ?? [];
    const abbreviation = type === 'abbreviation';
    form.querySelector('[data-dossier-title-label]').textContent = type === 'section' ? (editorKind === 'dossier' ? 'Dossier name' : 'Tab name')
      : abbreviation ? 'Abbreviation' : definition?.title_label ?? 'Title';
    form.elements.title.maxLength = abbreviation ? 40 : 160;
    form.querySelector('[data-dossier-expansion]').hidden = !abbreviation;
    form.elements.expansion.disabled = !abbreviation;
    form.elements.expansion.required = abbreviation;
    form.querySelector('[data-dossier-body-label]').textContent = editorKind === 'dossier' ? 'Description (optional)'
      : type === 'reference' ? 'Note' : type === 'section' ? 'Tab note (optional)' : 'Notes (optional)';
    form.elements.body.disabled = fields.length > 0 && form.elements.body.value.trim() === '';
    form.querySelector('[data-dossier-body]').hidden = form.elements.body.disabled;
    form.elements.body.required = type === 'reference';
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

  function openEditor(entry = null, mode = 'paper') {
    editing = entry;
    editorKind = entry ? entryKind(entry) : mode;
    const kind = editorKind;
    form.reset();
    showError(form.querySelector('[data-dossier-form-error]'));
    const filedUnder = entry ? entry.parent_title : workspace.dataset.parentTitle;
    const context = form.querySelector('[data-dossier-parent-note]');
    context.hidden = kind !== 'tab';
    context.textContent = `Inside ${filedUnder || 'General'}`;
    dialog.querySelector('h2').textContent = `${entry ? 'Edit' : 'New'} ${kind}`;
    form.querySelector('[type="submit"]').textContent = entry ? 'Save changes' : kind === 'paper' ? 'File paper' : `Create ${kind}`;
    const deleteButton = form.querySelector('[data-dossier-delete-entry]');
    if (deleteButton) deleteButton.hidden = !entry;
    const parentId = kind === 'dossier' ? '' : String((entry ? entry.parent_id : workspace.dataset.parentId) ?? '');
    const type = form.elements.entry_type;
    type.disabled = kind !== 'paper' && (!entry || entry.entry_type === 'section');
    form.querySelector('[data-dossier-type-field]').hidden = type.disabled;
    const preferredType = workspace.dataset.section;
    const defaultOption = [...type.options].find(option => option.value === preferredType);
    type.value = type.disabled ? '' : (entry?.entry_type ?? defaultOption?.value ?? 'reference');
    form.elements.parent_id.value = parentId;
    const filing = form.elements.file_parent_id;
    filing.disabled = kind !== 'paper';
    form.querySelector('[data-dossier-filing-field]').hidden = filing.disabled;
    if (!filing.disabled) {
      const options = workspace.querySelector('[data-dossier-filing-options]');
      filing.replaceChildren(options.content.cloneNode(true));
      if (![...filing.options].some(option => option.value === parentId)) {
        filing.add(new Option(filedUnder, parentId));
      }
      filing.value = parentId;
    }
    form.elements.title.value = entry?.title ?? '';
    form.elements.expansion.value = entry?.expansion ?? '';
    form.elements.body.value = entry?.body ?? '';
    inputFields.replaceChildren();
    answers = Object.fromEntries(Object.entries(entry?.fields ?? {}).map(([id, field]) => [id, field.value]));
    updateFields();
    hub.showDialog(dialog);
    form.elements.title.focus();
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
      ? (editingType ? 'Edit paper type' : 'New paper type') : 'Paper types';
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
    const label = isType ? 'paper type' : entryKind(record);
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
      }
      deleted = true;
      if (isType) {
        window.location.replace(destination);
      } else {
        if (destination.hash === `#dossier-entry-${key}`) destination.hash = '';
        hub.closeDialog(dialog);
        const parent = label === 'dossier' ? shelfUrl() : fileUrl(record.parent_id);
        const removingCurrent = String(key) === workspace.dataset.parentId;
        if (await openFolder(removingCurrent ? parent : destination, { history: 'replace' })) {
          hub.toast(`${label[0].toUpperCase()}${label.slice(1)} deleted`, '', 'success');
        }
      }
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
    const kind = editorKind;
    const isPaper = kind === 'paper';
    const payload = Object.fromEntries(new FormData(form));
    payload.entry_type ??= 'section';
    payload.is_tab = !isPaper;
    payload.is_dossier = kind === 'dossier';
    payload.fields = readAnswers();
    payload.type_version = types[payload.entry_type].version;
    const filing = isPaper ? payload.file_parent_id : payload.parent_id;
    const refiled = entry && isPaper && filing !== String(entry.parent_id ?? '');
    if (!refiled) delete payload.file_parent_id;
    if (entry) payload.version = entry.version;
    else payload.parent_id = filing;

    try {
      const endpoint = entry ? `/api/dossier/entries/${entry.id}` : '/api/dossier/entries';
      const response = await hub.api(endpoint, { method: 'POST', body: payload });
      const destination = entry && !refiled ? new URL(window.location.href) : fileUrl(isPaper ? filing : response.id);
      hub.closeDialog(dialog);
      if (await openFolder(destination, { filedId: isPaper ? response.id : null })) {
        const action = entry && !refiled ? 'saved' : isPaper ? 'filed' : 'created';
        hub.toast(`${kind[0].toUpperCase()}${kind.slice(1)} ${action}`, '', 'success');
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
      await hub.api(endpoint, { method: 'POST', body: payload });
      window.location.reload();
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
      showError(typeForm.querySelector('[data-dossier-type-error]'));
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
      const { dossierMove, entryId, version, entryParent, entryKind: kind } = button.dataset;
      const errorLine = reader.open ? readerError : workspace.querySelector('[data-dossier-error]');
      showError(errorLine);
      button.disabled = true;
      try {
        await hub.api(`/api/dossier/entries/${entryId}/${dossierMove}`, { method: 'POST', body: { version } });
        const restore = dossierMove === 'restore';
        const isPaper = kind === 'paper';
        let destination = new URL(window.location.href);
        if (restore) destination = fileUrl(isPaper ? entryParent : entryId);
        else if (entryId === workspace.dataset.parentId) destination = kind === 'dossier' ? shelfUrl() : fileUrl(workspace.dataset.upId);
        if (await openFolder(destination, { history: 'replace', filedId: restore && isPaper ? entryId : null })) {
          hub.toast(`${kind[0].toUpperCase()}${kind.slice(1)} ${restore ? 'restored' : 'archived'}`, '', 'success');
        }
      } catch (error) {
        showError(errorLine, error.message);
        button.disabled = false;
      }
    }
  });
})();
