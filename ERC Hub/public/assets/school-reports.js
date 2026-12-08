(() => {
  'use strict';

  const root = document.querySelector('[data-school-reports]');
  const hub = window.ERCHub;
  if (!root || !hub) return;

  const editor = root.querySelector('[data-report-editor]');
  const form = root.querySelector('[data-report-form]');
  const schoolsHost = root.querySelector('[data-school-rows]');
  const updatesHost = root.querySelector('[data-update-rows]');
  const draftHint = root.querySelector('[data-report-draft-hint]');
  const draftButton = form?.querySelector('[data-save-status="draft"]');
  const publishButton = form?.querySelector('[data-save-status="published"]');
  const archiveButton = form?.querySelector('[data-report-archive]');
  const canManage = root.dataset.canManage === '1';
  const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
  let reportId = null;
  let version = null;
  let reportStatus = null;
  let editorAnimation = null;
  let editorMotionSerial = 0;
  let saving = false;

  function isSchoolReport() {
    return form?.elements.category_code.selectedOptions[0]?.dataset.schoolRelated === '1';
  }

  const animate = (node, keyframes, options) => {
    if (reducedMotion.matches || !node?.animate) return null;
    return node.animate(keyframes, { easing: 'cubic-bezier(.2,.8,.2,1)', ...options });
  };

  function updateCounts() {
    const schools = schoolsHost?.querySelectorAll('[data-school-row]:not([data-line-removing])').length || 0;
    const updates = updatesHost?.querySelectorAll('[data-update-row]:not([data-line-removing])').length || 0;
    const schoolLabel = root.querySelector('[data-school-count]');
    const updateLabel = root.querySelector('[data-update-count]');
    if (schoolLabel) schoolLabel.textContent = isSchoolReport()
      ? `${schools} school${schools === 1 ? '' : 's'}` : `${schools} location${schools === 1 ? '' : 's'}`;
    if (updateLabel) updateLabel.textContent = `${updates} update${updates === 1 ? '' : 's'}`;
  }

  function rowField(labelText, fieldName, value, multiLine = false) {
    const label = document.createElement('label');
    label.className = 'stacked-field';
    label.append(document.createTextNode(labelText));
    const input = document.createElement(multiLine ? 'textarea' : 'input');
    input.dataset.rowField = fieldName;
    if (multiLine) {
      input.rows = 2;
      input.maxLength = fieldName === 'address' ? 1500 : 5000;
    } else {
      input.maxLength = fieldName === 'name' ? 255 : 120;
    }
    input.value = value || '';
    label.append(input);
    return label;
  }

  function makeRow(kind, value = {}) {
    const row = document.createElement('div');
    row.className = `school-report-repeat-row ${kind}`;
    row.dataset[kind === 'school' ? 'schoolRow' : 'updateRow'] = '';
    const number = document.createElement('span');
    number.className = 'school-report-row-number';
    row.append(number);
    if (kind === 'school') {
      row.append(rowField(isSchoolReport() ? 'School name' : 'Location name (optional)', 'name', value.name));
      row.append(rowField('Full address', 'address', value.address, true));
    } else {
      row.append(rowField('When', 'when', value.when));
      row.append(rowField('Update', 'body', value.body, true));
    }
    const remove = document.createElement('button');
    remove.className = 'school-report-remove-row';
    remove.type = 'button';
    remove.title = kind === 'school' ? 'Remove address' : 'Remove incident update';
    remove.setAttribute('aria-label', remove.title);
    remove.textContent = '×';
    row.append(remove);
    return row;
  }

  const rowEditor = (host, kind, addButton) => host && hub.createLineEditor({
    container: host,
    selector: `[data-${kind}-row]`,
    createRow: (value) => makeRow(kind, value),
    addButton,
    removeSelector: '.school-report-remove-row',
    max: 100,
    focusSelector: '[data-row-field]',
    scrollOnFocus: true,
    onChange: (rows) => {
      rows.forEach((row, index) => {
        row.querySelector('.school-report-row-number').textContent = String(index + 1).padStart(2, '0');
      });
      updateCounts();
    },
  });
  const schoolRowsEditor = rowEditor(schoolsHost, 'school', root.querySelector('[data-add-school]'));
  const updateRowsEditor = rowEditor(updatesHost, 'update', root.querySelector('[data-add-update]'));

  function appendRow(kind, value = {}, bringIntoView = false) {
    return (kind === 'school' ? schoolRowsEditor : updateRowsEditor).add(value, bringIntoView);
  }

  async function showEditor() {
    if (!editor) return;
    const serial = ++editorMotionSerial;
    editorAnimation?.cancel();
    editor.hidden = false;
    const height = editor.scrollHeight;
    editorAnimation = animate(editor, [{ height: '0px', opacity: 0, transform: 'translateY(-12px)' }, { height: `${height}px`, opacity: 1, transform: 'translateY(0)' }], { duration: 260 });
    if (editorAnimation) {
      await editorAnimation.finished.catch(() => {});
      if (serial !== editorMotionSerial) return;
      editorAnimation = null;
    }
    editor.scrollIntoView({ behavior: reducedMotion.matches ? 'instant' : 'smooth', block: 'start' });
  }

  async function hideEditor() {
    if (!editor || editor.hidden) return;
    const serial = ++editorMotionSerial;
    editorAnimation?.cancel();
    editorAnimation = animate(editor, [{ height: `${editor.offsetHeight}px`, opacity: 1 }, { height: '0px', opacity: 0 }], { duration: 200 });
    if (editorAnimation) await editorAnimation.finished.catch(() => {});
    if (serial !== editorMotionSerial) return;
    editor.hidden = true;
    editorAnimation = null;
  }

  function syncCountry() {
    if (!form) return;
    const countryField = root.querySelector('[data-report-country-field]');
    const area = form.elements.category_code.selectedOptions[0]?.dataset.region || 'general';
    countryField.hidden = area === 'uk';
    countryField.querySelector('input').required = area === 'non_uk';
  }

  function syncCategory() {
    if (!form) return;
    const school = isSchoolReport();
    const chartFields = root.querySelector('[data-school-chart-fields]');
    chartFields.hidden = !school;
    root.querySelector('[data-response-legend]').textContent = school ? 'Lockdown classification' : 'Response classification (optional)';
    root.querySelector('[data-address-kicker]').textContent = school ? 'SCHOOL DETAILS / COUNTRY' : 'LOCATION / COUNTRY';
    root.querySelector('[data-address-heading]').textContent = school ? 'School addresses' : 'Incident addresses';
    root.querySelector('[data-add-address-label]').textContent = school ? 'Add new school address' : 'Add new incident address';
    schoolsHost?.querySelectorAll('[data-school-row]').forEach((row) => {
      row.querySelector('label').firstChild.textContent = school ? 'School name' : 'Location name (optional)';
    });
    updateCounts();
    animate(root.querySelector('[data-address-heading]'), [{ opacity: .45, transform: 'translateY(-3px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 160 });
  }

  function syncSaveActions() {
    const isPublished = reportStatus === 'published';
    const keepPublished = isPublished && !canManage;
    draftHint.hidden = keepPublished;
    draftButton.hidden = keepPublished;
    // Keep Enter in a field from submitting to the hidden draft button.
    draftButton.type = keepPublished ? 'button' : 'submit';
    publishButton.textContent = isPublished ? 'Save changes' : 'Publish report';
    archiveButton.hidden = !canManage || reportId === null || reportStatus === 'archived';
  }

  function resetEditor() {
    form?.reset();
    if (!form) return;
    form.elements.category_code.value = 'uk';
    reportId = null;
    version = null;
    reportStatus = null;
    schoolsHost.replaceChildren();
    updatesHost.replaceChildren();
    updateRowsEditor.refresh();
    appendRow('school');
    const selectedMonth = root.querySelector('[data-report-month]')?.value;
    const today = new Date();
    const localDay = new Date(today.getTime() - today.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
    form.elements.incident_date.value = !selectedMonth || selectedMonth >= localDay.slice(0, 7)
      ? localDay : `${selectedMonth}-01`;
    root.querySelector('[data-report-editor-title]').textContent = 'New report';
    root.querySelector('[data-report-version-note]').textContent = 'New report';
    syncSaveActions();
    syncCountry();
    syncCategory();
  }

  function populateEditor(report) {
    resetEditor();
    reportId = report.id;
    version = report.version;
    reportStatus = report.status;
    for (const name of ['category_code', 'country', 'incident_date', 'source_name', 'source_url', 'incident_title', 'local_time', 'uk_time', 'source_date_time', 'primary_incident_type', 'school_phase', 'casualties_amount', 'casualties_injured', 'casualties_dead', 'police_reported', 'police_arrived', 'incident_report']) {
      if (form.elements[name]) form.elements[name].value = report[name] ?? '';
    }
    syncCategory();
    form.querySelectorAll('[name="lockdown_type"]').forEach((input) => { input.checked = input.value === report.lockdown_type; });
    form.querySelectorAll('[name="incident_types"]').forEach((input) => { input.checked = report.incident_types.includes(input.value); });
    schoolsHost.replaceChildren();
    updatesHost.replaceChildren();
    updateRowsEditor.refresh();
    (report.schools.length ? report.schools : [{}]).forEach((school) => appendRow('school', school));
    report.updates.forEach((update) => appendRow('update', update));
    root.querySelector('[data-report-editor-title]').textContent = `Edit report #${report.id}`;
    root.querySelector('[data-report-version-note]').textContent = `Version ${report.version} · ${report.status}`;
    syncSaveActions();
    syncCountry();
  }

  function collectRows(host) {
    return [...host.children].filter((row) => !row.hasAttribute('data-line-removing'))
      .map((row) => Object.fromEntries([...row.querySelectorAll('[data-row-field]')].map((input) => [input.dataset.rowField, input.value.trim()])));
  }

  function payload(status) {
    const data = Object.fromEntries(new FormData(form).entries());
    data.incident_types = [...form.querySelectorAll('[name="incident_types"]:checked')].map((input) => input.value);
    data.lockdown_type = form.querySelector('[name="lockdown_type"]:checked')?.value || '';
    data.schools = collectRows(schoolsHost);
    if (!isSchoolReport()) data.school_phase = '';
    data.updates = collectRows(updatesHost);
    data.status = status;
    if (version !== null) data.version = version;
    return data;
  }

  async function save(status) {
    if (saving || !form) return;
    const newPublication = status === 'published' && reportStatus !== 'published';
    saving = true;
    form.querySelectorAll('button').forEach((button) => { button.disabled = true; });
    try {
      const response = await hub.api(reportId ? `/api/school-reports/${reportId}` : '/api/school-reports', {
        method: 'POST', body: payload(status),
      });
      const feedback = {
        archived: 'Report archived',
        draft: 'Draft saved',
        published: newPublication ? 'Report published' : 'Report updated',
      };
      const addedToSummary = newPublication && response.report.region === 'uk' && response.report.school_related;
      hub.toast(feedback[status], addedToSummary ? 'It is now included in the UK school monthly summary.' : 'Your report is up to date.');
      const next = new URL(window.location.href);
      next.searchParams.set('month', response.report.incident_date.slice(0, 7));
      if (status === 'archived') next.searchParams.set('view', 'archived');
      else next.searchParams.delete('view');
      next.searchParams.delete('edit');
      window.location.assign(next.toString());
    } catch (error) {
      hub.toast('Report not saved', error.message, 'error', 5500);
    } finally {
      saving = false;
      form.querySelectorAll('button').forEach((button) => { button.disabled = false; });
    }
  }

  root.querySelector('[data-report-new]')?.addEventListener('click', () => { resetEditor(); showEditor(); });
  root.querySelector('[data-report-close]')?.addEventListener('click', hideEditor);
  form?.elements.category_code.addEventListener('change', () => { syncCategory(); syncCountry(); });
  form?.addEventListener('change', (event) => {
    const primary = form.elements.primary_incident_type;
    if (event.target === primary && primary.value) {
      const matchingClassification = [...form.querySelectorAll('[name="incident_types"]')]
        .find((input) => input.value === primary.value);
      if (matchingClassification) matchingClassification.checked = true;
    } else if (event.target.matches?.('[name="incident_types"]')) {
      if (!event.target.checked && primary.value === event.target.value) primary.value = '';
      if (event.target.checked && !primary.value
          && form.querySelectorAll('[name="incident_types"]:checked').length === 1) primary.value = event.target.value;
    }
  });
  form?.addEventListener('submit', (event) => {
    event.preventDefault();
    const status = event.submitter?.dataset.saveStatus ?? (reportStatus === 'published' ? 'published' : 'draft');
    save(status);
  });
  archiveButton?.addEventListener('click', () => {
    if (window.confirm('Archive this report? It will no longer appear in the register or monthly summary.')) save('archived');
  });
  root.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-edit-report]');
    if (!button) return;
    button.disabled = true;
    try {
      const response = await hub.api(`/api/school-reports/${button.dataset.editReport}`);
      populateEditor(response.report);
      showEditor();
    } catch (error) {
      hub.toast('Report unavailable', error.message, 'error', 5000);
    } finally { button.disabled = false; }
  });

  const month = root.querySelector('[data-report-month]');
  const region = root.querySelector('[data-report-region]');
  const categoryFilter = root.querySelector('[data-report-category-filter]');
  const view = root.querySelector('[data-report-view]');
  const reportSearch = root.querySelector('[data-report-search]');
  const reportCards = [...root.querySelectorAll('[data-report-card]')];
  const printAll = root.querySelector('[data-report-print-all]');
  const printCount = printAll?.querySelector('[data-report-print-count]');
  const filterEmpty = root.querySelector('[data-filter-empty]');
  function filteredRegisterUrl() {
    const next = new URL(window.location.href);
    if (month.value) next.searchParams.set('month', month.value);
    if (region.value === 'all') next.searchParams.delete('region');
    else next.searchParams.set('region', region.value);
    if (categoryFilter.value === 'all') next.searchParams.delete('category');
    else next.searchParams.set('category', categoryFilter.value);
    if (view?.value === 'archived') next.searchParams.set('view', 'archived');
    else next.searchParams.delete('view');
    const query = reportSearch?.value.trim();
    if (query) next.searchParams.set('q', query);
    else next.searchParams.delete('q');
    next.searchParams.delete('edit');
    return next;
  }
  const navigateFilter = () => window.location.assign(filteredRegisterUrl().toString());
  month?.addEventListener('change', navigateFilter);
  region?.addEventListener('change', navigateFilter);
  categoryFilter?.addEventListener('change', navigateFilter);
  view?.addEventListener('change', navigateFilter);
  function applyReportSearch() {
    const term = (reportSearch?.value ?? '').trim().toLowerCase();
    let visible = 0;
    reportCards.forEach((card) => {
      const match = !term || card.dataset.search.includes(term);
      card.hidden = !match;
      if (match) visible++;
    });
    filterEmpty.hidden = visible !== 0 || reportCards.length === 0;
    if (printAll) {
      printAll.disabled = visible === 0;
      printCount.textContent = `(${visible})`;
    }
  }
  reportSearch?.addEventListener('input', applyReportSearch);
  applyReportSearch();
  printAll?.addEventListener('click', () => {
    const url = filteredRegisterUrl();
    url.searchParams.set('format', 'print');
    url.hash = 'print';
    window.open(url.toString(), '_blank', 'noopener');
  });

  const categoriesDialog = document.querySelector('[data-report-categories-dialog]');
  if (categoriesDialog) {
    const list = categoriesDialog.querySelector('[data-report-categories-list]');
    const categoryForm = categoriesDialog.querySelector('[data-report-categories-form]');
    const makeRow = (category = {}) => {
      const row = document.createElement('article');
      row.className = 'report-category-row';
      row.dataset.code = category.code || '';
      const nameLabel = document.createElement('label');
      nameLabel.textContent = 'Category name';
      const name = document.createElement('input');
      name.type = 'text';
      name.maxLength = 80;
      name.required = true;
      name.value = category.name || '';
      nameLabel.append(name);
      const schoolLabel = document.createElement('label');
      schoolLabel.className = 'report-category-school';
      const schoolCheck = document.createElement('input');
      schoolCheck.type = 'checkbox';
      schoolCheck.checked = !!category.school_related;
      schoolLabel.append(schoolCheck, document.createTextNode(' School'));
      const areaLabel = document.createElement('label');
      areaLabel.className = 'report-category-area';
      areaLabel.textContent = 'Area';
      const area = document.createElement('select');
      for (const [value, label] of [['uk', 'UK'], ['non_uk', 'Non-UK'], ['general', 'General / any']]) {
        const option = new Option(label, value);
        area.append(option);
      }
      area.value = category.region || 'general';
      area.disabled = ['uk', 'non_uk', 'general'].includes(category.code);
      areaLabel.append(area);
      const actions = document.createElement('div');
      actions.className = 'report-category-actions';
      for (const [action, label] of [['up', '↑'], ['down', '↓'], ['remove', '×']]) {
        if (action === 'remove' && ['uk', 'non_uk', 'general'].includes(category.code)) continue;
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.categoryAction = action;
        button.textContent = label;
        button.title = action === 'remove' ? 'Remove category' : `Move category ${action}`;
        button.setAttribute('aria-label', button.title);
        actions.append(button);
      }
      row.append(nameLabel, areaLabel, schoolLabel, actions);
      return row;
    };
    root.querySelector('[data-manage-report-categories]')?.addEventListener('click', async () => {
      hub.showDialog(categoriesDialog);
      list.textContent = 'Loading categories…';
      try {
        const response = await hub.api('/api/school-reports/categories');
        if (categoriesDialog.open) list.replaceChildren(...response.categories.map(makeRow));
      } catch (error) {
        hub.closeDialog(categoriesDialog);
        hub.toast('Could not load categories', error.message, 'error', 5000);
      }
    });
    categoriesDialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(categoriesDialog)));
    categoriesDialog.querySelector('[data-add-report-category]')?.addEventListener('click', () => {
      const row = makeRow();
      list.append(row);
      animate(row, [{ opacity: 0, transform: 'translateY(-8px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 220 });
      row.querySelector('input[type=text]').focus();
    });
    list.addEventListener('click', async (event) => {
      const button = event.target.closest('[data-category-action]');
      if (!button) return;
      const row = button.closest('.report-category-row');
      const action = button.dataset.categoryAction;
      if (action === 'remove') {
        const motion = animate(row, [{ opacity: 1, height: `${row.offsetHeight}px` }, { opacity: 0, height: '0px' }], { duration: 170 });
        if (motion) await motion.finished.catch(() => {});
        row.remove();
      } else {
        const peer = action === 'up' ? row.previousElementSibling : row.nextElementSibling;
        if (!peer) return;
        if (action === 'up') list.insertBefore(row, peer);
        else list.insertBefore(peer, row);
        animate(row, [{ transform: 'translateY(8px)', opacity: .65 }, { transform: 'translateY(0)', opacity: 1 }], { duration: 200 });
      }
    });
    categoryForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      const button = categoryForm.querySelector('[type=submit]');
      button.disabled = true;
      try {
        const categories = [...list.querySelectorAll('.report-category-row')].map((row) => ({
          code: row.dataset.code,
          name: row.querySelector('input[type=text]').value.trim(),
          region: row.querySelector('select').value,
          school_related: row.querySelector('input[type=checkbox]').checked,
        }));
        await hub.api('/api/school-reports/categories', { method: 'POST', body: { categories } });
        hub.toast('Report categories saved', 'The report form and register are now up to date.');
        window.location.reload();
      } catch (error) {
        hub.toast('Categories not saved', error.message, 'error', 5500);
        button.disabled = false;
      }
    });
  }

  const initialEdit = new URL(window.location.href).searchParams.get('edit');
  if (initialEdit && /^\d+$/.test(initialEdit) && form) {
    const button = root.querySelector(`[data-edit-report="${initialEdit}"]`);
    if (button) button.click();
  }
})();
