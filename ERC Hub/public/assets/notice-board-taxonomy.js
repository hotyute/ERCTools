(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-notice-board]:not([data-notice-playground])');
  const dialog = document.querySelector('[data-notice-taxonomy-dialog]');
  const form = dialog?.querySelector('[data-notice-taxonomy-form]');
  if (!hub || !root || !dialog || !form) return;

  const categoryList = form.querySelector('[data-notice-category-list]');
  const priorityList = form.querySelector('[data-notice-priority-list]');
  let version = '';

  const make = (tag, className = '', content = '') => {
    const node = document.createElement(tag);
    node.className = className;
    node.textContent = content;
    return node;
  };

  function field(labelText, name, value, { type = 'text', maxLength = 40 } = {}) {
    const label = make('label', 'notice-taxonomy-field');
    label.append(make('span', '', labelText));
    const input = document.createElement('input');
    input.type = type;
    input.name = name;
    input.value = value;
    if (type === 'text') {
      input.maxLength = maxLength;
      input.required = true;
      input.autocomplete = 'off';
    }
    label.append(input);
    return label;
  }

  function preview(row) {
    const swatch = row.querySelector('.notice-taxonomy-preview');
    if (!swatch) return;
    swatch.textContent = row.querySelector('[name="name"]').value.trim() || 'Preview';
    swatch.style.backgroundColor = row.querySelector('[name="background"]').value;
    swatch.style.color = row.querySelector('[name="text"]').value;
  }

  function categoryRow(record = {}) {
    const row = make('article', 'notice-taxonomy-row', '');
    row.dataset.noticeCategoryRow = '';
    row.dataset.originalName = record.name || '';
    const swatch = make('span', 'notice-taxonomy-preview');
    swatch.setAttribute('aria-hidden', 'true');
    row.append(
      swatch,
      field('Category name', 'name', record.name || '', { maxLength: 40 }),
      field('Fill', 'background', record.background || '#EDF2F4', { type: 'color' }),
      field('Text', 'text', record.text || '#466174', { type: 'color' }),
    );
    const actions = make('div', 'notice-taxonomy-actions');
    for (const [action, label, title] of [
      ['up', '↑', 'Move category up'], ['down', '↓', 'Move category down'], ['remove', '×', 'Remove category'],
    ]) {
      const button = make('button', action === 'remove' ? 'notice-taxonomy-remove' : '', label);
      button.type = 'button';
      button.dataset.categoryAction = action;
      button.title = title;
      button.setAttribute('aria-label', title);
      actions.append(button);
    }
    row.append(actions);
    row.addEventListener('input', () => preview(row));
    preview(row);
    return row;
  }

  function priorityRow(record) {
    const row = make('article', 'notice-taxonomy-row notice-taxonomy-priority-row');
    row.dataset.noticePriorityRow = record.code;
    const swatch = make('span', 'notice-taxonomy-preview');
    swatch.setAttribute('aria-hidden', 'true');
    const code = make('small', 'notice-taxonomy-code', record.code);
    row.append(
      swatch,
      field('Display name', 'name', record.name, { maxLength: 24 }),
      field('Fill', 'background', record.background, { type: 'color' }),
      field('Text', 'text', record.text, { type: 'color' }),
      field('Card accent', 'accent', record.accent, { type: 'color' }),
      code,
    );
    row.addEventListener('input', () => preview(row));
    preview(row);
    return row;
  }

  function render(data) {
    version = data.version;
    categoryList.replaceChildren(...data.categories.map(categoryRow));
    priorityList.replaceChildren(...data.priorities.map(priorityRow));
  }

  async function open() {
    hub.showDialog(dialog);
    categoryList.replaceChildren(make('p', 'notice-taxonomy-loading', 'Loading categories…'));
    priorityList.replaceChildren();
    try {
      const response = await hub.api('/api/notices/taxonomy');
      if (dialog.open) render(response.data);
    } catch (error) {
      hub.closeDialog(dialog);
      hub.toast('Could not open Notice Board settings', error.message, 'error', 5000);
    }
  }

  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-manage-notice-taxonomy]')) void open();
  });
  dialog.querySelectorAll('[data-dialog-close]').forEach((button) => button.addEventListener('click', () => hub.closeDialog(dialog)));

  form.addEventListener('click', (event) => {
    if (event.target.closest('[data-add-notice-category]')) {
      if (categoryList.querySelectorAll('[data-notice-category-row]').length >= 20) {
        hub.toast('Category limit reached', 'The Notice Board can have up to 20 categories.', 'error');
        return;
      }
      const row = categoryRow();
      categoryList.append(row);
      row.querySelector('[name="name"]').focus();
      row.animate?.([{ opacity: 0, transform: 'translateY(-8px)' }, { opacity: 1, transform: 'translateY(0)' }], { duration: 220 });
      return;
    }
    const button = event.target.closest('[data-category-action]');
    if (!button) return;
    const row = button.closest('[data-notice-category-row]');
    const action = button.dataset.categoryAction;
    if (action === 'remove') {
      if (categoryList.querySelectorAll('[data-notice-category-row]').length === 1) {
        hub.toast('Keep a category', 'At least one category is needed for new notices.', 'error');
        return;
      }
      row.remove();
      return;
    }
    if (action === 'up' && row.previousElementSibling) categoryList.insertBefore(row, row.previousElementSibling);
    if (action === 'down' && row.nextElementSibling) categoryList.insertBefore(row.nextElementSibling, row);
    row.animate?.([{ backgroundColor: '#dff3ed' }, { backgroundColor: '#fff' }], { duration: 350 });
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!form.reportValidity()) return;
    const categories = [...categoryList.querySelectorAll('[data-notice-category-row]')].map((row) => ({
      original_name: row.dataset.originalName,
      name: row.querySelector('[name="name"]').value.trim(),
      background: row.querySelector('[name="background"]').value,
      text: row.querySelector('[name="text"]').value,
    }));
    const priorities = [...priorityList.querySelectorAll('[data-notice-priority-row]')].map((row) => ({
      code: row.dataset.noticePriorityRow,
      name: row.querySelector('[name="name"]').value.trim(),
      background: row.querySelector('[name="background"]').value,
      text: row.querySelector('[name="text"]').value,
      accent: row.querySelector('[name="accent"]').value,
    }));
    const save = form.querySelector('[type="submit"]');
    save.disabled = true;
    try {
      await hub.api('/api/notices/taxonomy', { method: 'POST', body: { expected_version: version, categories, priorities } });
      hub.closeDialog(dialog);
      hub.toast('Notice Board settings saved', 'Categories, priority names and colours are updated for everyone.');
      await window.ERCHubLive?.refresh();
    } catch (error) {
      hub.toast('Could not save Notice Board settings', error.message, 'error', 6000);
    } finally {
      save.disabled = false;
    }
  });
})();
