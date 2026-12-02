(() => {
  const root = document.querySelector('[data-dossier]');
  if (!root) return;

  const hub = window.ERCHub;
  const dialog = root.querySelector('[data-dossier-dialog]');
  const form = dialog?.querySelector('[data-dossier-form]');
  const pageError = root.querySelector('[data-dossier-error]');
  let editing = null;

  function showError(target, message = '') {
    target.textContent = message;
    target.hidden = message === '';
  }

  function updateFields() {
    const abbreviation = form.elements.entry_type.value === 'abbreviation';
    form.querySelector('[data-dossier-title-label]').textContent = abbreviation ? 'Abbreviation' : 'Title';
    form.elements.title.maxLength = abbreviation ? 40 : 160;
    form.querySelector('[data-dossier-expansion]').hidden = !abbreviation;
    form.elements.expansion.disabled = !abbreviation;
    form.elements.expansion.required = abbreviation;
    form.querySelector('[data-dossier-body-label]').textContent = abbreviation ? 'Notes (optional)' : 'Reference note';
    form.elements.body.required = !abbreviation;
  }

  function openEditor(entry = null) {
    editing = entry;
    form.reset();
    showError(form.querySelector('[data-dossier-form-error]'));
    dialog.querySelector('h2').textContent = entry ? 'Edit entry' : 'Add entry';
    form.elements.entry_type.value = entry?.entry_type ?? (root.dataset.section === 'reference' ? 'reference' : 'abbreviation');
    updateFields();
    form.elements.title.value = entry?.title ?? '';
    form.elements.expansion.value = entry?.expansion ?? '';
    form.elements.body.value = entry?.body ?? '';
    hub.showDialog(dialog);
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
      await hub.api(endpoint, { method: 'POST', body: payload });
      const section = root.dataset.section;
      if (entry && (section === 'all' || section === payload.entry_type)) {
        window.location.reload();
      } else {
        const destination = new URL(root.dataset.url, window.location.href);
        if (section !== 'all') destination.searchParams.set('section', payload.entry_type);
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
