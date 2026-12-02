(() => {
  'use strict';

  const root = document.querySelector('[data-account-creator-root]');
  const hub = window.ERCHub;
  if (!root || !hub) return;

  const stateTemplate = root.querySelector('[data-account-creator-state]');
  let state;
  try {
    state = JSON.parse(stateTemplate.content.textContent);
  } catch {
    return;
  }

  const form = root.querySelector('[data-account-form]');
  const rows = root.querySelector('[data-account-rows]');
  const history = root.querySelector('[data-account-history]');
  const search = root.querySelector('[data-account-search]');
  const positionFilter = root.querySelector('[data-account-position-filter]');
  const statusFilter = root.querySelector('[data-account-status-filter]');
  const empty = root.querySelector('[data-account-empty]');
  const password = form.elements.password;
  const confirmation = form.elements.password_confirmation;
  const submit = root.querySelector('[data-account-submit]');
  const strength = root.querySelector('[data-password-strength]');
  const strengthLabel = root.querySelector('[data-password-strength-label]');
  const copyButton = root.querySelector('[data-password-copy]');
  const observerAccess = root.querySelector('[data-observer-access]');
  const observerChoices = [...observerAccess.querySelectorAll('[data-observer-module]')];
  const messageModuleChoice = observerChoices.find((choice) => choice.dataset.observerModule === 'messages');
  const observerMessageActions = root.querySelector('[data-observer-message-actions]');
  const messageActionChoices = [...observerMessageActions.querySelectorAll('input[name="observer_message_actions[]"]')];
  let observerAccessAnimation = null;
  let messageActionsAnimation = null;

  const currentMode = () => Number(form.elements.user_id.value) > 0 ? 'update' : 'create';
  const accountById = (id) => state.accounts.find((account) => Number(account.id) === Number(id));
  const lower = (value) => String(value || '').toLocaleLowerCase('en-GB');
  const relative = (value) => value ? hub.formatRelative(value) || 'Just now' : 'Never';
  const text = (tag, className, value) => {
    const element = document.createElement(tag);
    if (className) element.className = className;
    element.textContent = value;
    return element;
  };
  const initials = (account) => {
    if (account.initials) return String(account.initials).slice(0, 6).toUpperCase();
    const name = String(account.display_name || account.username || '').trim();
    const parts = name.split(/\s+/).filter(Boolean);
    return (parts.length > 1 ? parts[0][0] + parts.at(-1)[0] : name.slice(0, 2)).toUpperCase() || '—';
  };

  function updateStats() {
    hub.updateStatValues(root.querySelector('.account-creator-stats'), state.stats || {});
  }

  function appendTime(cell, value) {
    if (!value) {
      cell.append(text('span', 'account-never', 'Never'));
      return;
    }
    const time = text('time', '', relative(value));
    time.dateTime = value;
    cell.append(time);
  }

  function renderRows() {
    rows.replaceChildren();
    state.accounts.forEach((account, index) => {
      const row = document.createElement('tr');
      row.dataset.accountRow = '';
      row.dataset.search = lower(`${account.display_name} ${account.username}`);
      row.dataset.position = account.position;
      row.dataset.status = account.active ? 'active' : 'inactive';

      const identityCell = document.createElement('td');
      const person = text('span', 'account-table-person', '');
      person.textContent = '';
      person.append(hub.applyAvatar(text('span', 'person-avatar', initials(account)), account));
      const copy = text('span', '', '');
      copy.textContent = '';
      copy.append(text('strong', '', account.display_name || account.username));
      copy.append(text('small', '', `@${account.username}`));
      person.append(copy);
      identityCell.append(person);

      const positionCell = document.createElement('td');
      positionCell.append(text('span', `role-badge role-${lower(account.position)}`, account.position));
      const observerCell = document.createElement('td');
      if (account.position === 'Observer') {
        const count = (account.observer_modules || []).length;
        const writes = (account.observer_write_modules || []).length;
        observerCell.append(text('span', `account-observer-count ${count ? '' : 'none'}`, `${count} module${count === 1 ? '' : 's'}${writes ? ` · ${writes} write` : ''}`));
      } else observerCell.append(text('span', 'account-never', '—'));
      const statusCell = document.createElement('td');
      statusCell.append(text('span', `account-status-pill ${account.active ? 'active' : 'inactive'}`, account.active ? 'Active' : 'Disabled'));
      const loginCell = document.createElement('td');
      appendTime(loginCell, account.last_login_at);
      const createdCell = document.createElement('td');
      appendTime(createdCell, account.created_at);
      const actionCell = document.createElement('td');
      if (Number(account.id) === Number(state.current_user_id)) {
        actionCell.append(text('span', 'current-account-chip', 'Current session'));
      } else {
        const button = text('button', 'tiny-button', 'Edit');
        button.type = 'button';
        button.dataset.editAccount = String(account.id);
        actionCell.append(button);
      }
      row.append(identityCell, positionCell, observerCell, statusCell, loginCell, createdCell, actionCell);
      rows.append(row);
    });
    applyFilters();
  }

  function renderHistory() {
    history.replaceChildren();
    const entries = (state.history || []).slice(0, 10);
    if (!entries.length) {
      const item = text('div', 'account-history-empty', '');
      item.textContent = '';
      item.append(text('span', '', '◎'), text('strong', '', 'No Hub account changes yet'), text('small', '', 'New activity will appear here.'));
      history.append(item);
      return;
    }
    entries.forEach((entry) => {
      const item = document.createElement('article');
      item.append(text('i', entry.action === 'created' ? 'created' : 'updated', ''));
      const details = text('div', '', '');
      details.textContent = '';
      details.append(text('strong', '', entry.display_name));
      details.append(text('small', '', `@${entry.target_username} · ${entry.action === 'created' ? 'Created' : 'Updated'} by ${entry.actor_username}`));
      const time = text('time', '', relative(entry.created_at));
      time.dateTime = entry.created_at;
      details.append(time);
      if (entry.password_changed) details.append(text('em', '', 'Password changed'));
      item.append(details);
      history.append(item);
    });
  }

  function renderAll() {
    updateStats();
    renderRows();
    renderHistory();
  }

  function applyFilters() {
    const query = lower(search.value.trim());
    const position = positionFilter.value;
    const status = statusFilter.value;
    let shown = 0;
    rows.querySelectorAll('[data-account-row]').forEach((row) => {
      const matches = (!query || row.dataset.search.includes(query))
        && (position === 'all' || row.dataset.position === position)
        && (status === 'all' || row.dataset.status === status);
      row.hidden = !matches;
      if (matches) shown += 1;
    });
    empty.hidden = shown > 0;
  }

  function updateStrength() {
    const value = password.value;
    copyButton.disabled = value === '';
    if (!value) {
      strength.style.width = '0%';
      strength.dataset.level = 'none';
      strengthLabel.textContent = currentMode() === 'update' ? 'Unchanged' : 'Not entered';
      return;
    }
    let score = 0;
    if (value.length >= 10) score += 1;
    if (value.length >= 14) score += 1;
    if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score += 1;
    if (/\d/.test(value)) score += 1;
    if (/[^A-Za-z0-9]/.test(value)) score += 1;
    const levels = [
      ['Weak', 20, 'weak'], ['Weak', 35, 'weak'], ['Fair', 52, 'fair'],
      ['Good', 72, 'good'], ['Strong', 88, 'strong'], ['Excellent', 100, 'excellent'],
    ];
    const [label, width, level] = levels[Math.min(score, 5)];
    strengthLabel.textContent = label;
    strength.style.width = `${width}%`;
    strength.dataset.level = level;
  }

  function validateConfirmation() {
    if (password.value !== confirmation.value) confirmation.setCustomValidity('The two passwords do not match.');
    else confirmation.setCustomValidity('');
  }

  function syncObserverAccess(animate = true) {
    const show = form.elements.position.value === 'Observer';
    root.querySelector('[data-account-form-copy]').textContent = show
      ? (currentMode() === 'create'
        ? 'Create a Hub-only Observer login and set viewing or writing access per module.'
        : 'Update this Observer account and its viewing or writing permissions. Changes apply on its next request.')
      : (currentMode() === 'create'
        ? 'Set the identity, access position and initial password. The account is available in ERC Tools and the Hub immediately.'
        : 'Change the shared identity or access state. Enter a new password only when it should be replaced.');
    observerAccessAnimation?.cancel();
    observerAccessAnimation = null;
    if (show) {
      const entering = observerAccess.hidden;
      observerAccess.hidden = false;
      if (entering && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        observerAccessAnimation = observerAccess.animate(
          [{ opacity: 0, transform: 'translateY(-9px) scale(.985)' }, { opacity: 1, transform: 'translateY(0) scale(1)' }],
          { duration: 230, easing: 'cubic-bezier(.2,.8,.2,1)' }
        );
      }
    } else if (!observerAccess.hidden) {
      if (animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        observerAccessAnimation = observerAccess.animate(
          [{ opacity: 1, transform: 'translateY(0) scale(1)' }, { opacity: 0, transform: 'translateY(-7px) scale(.985)' }],
          { duration: 150, easing: 'ease-in' }
        );
        observerAccessAnimation.finished.then(() => {
          if (form.elements.position.value !== 'Observer') observerAccess.hidden = true;
        }).catch(() => {});
      } else observerAccess.hidden = true;
    }
    syncObserverMessageActions(animate);
    observerChoices.forEach((choice) => { choice.closest('[data-observer-level]').dataset.observerLevel = choice.value; });
  }

  function syncObserverMessageActions(animate = true) {
    const show = form.elements.position.value === 'Observer' && messageModuleChoice?.value === 'write';
    messageActionsAnimation?.cancel();
    messageActionsAnimation = null;
    if (show) {
      const entering = observerMessageActions.hidden;
      observerMessageActions.hidden = false;
      if (entering && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        messageActionsAnimation = observerMessageActions.animate(
          [{ opacity: 0, transform: 'translateY(-7px) scale(.985)' }, { opacity: 1, transform: 'translateY(0) scale(1)' }],
          { duration: 220, easing: 'cubic-bezier(.2,.8,.2,1)' }
        );
      }
    } else {
      messageActionChoices.forEach((choice) => { choice.checked = false; });
      if (!observerMessageActions.hidden && animate && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        messageActionsAnimation = observerMessageActions.animate(
          [{ opacity: 1, transform: 'translateY(0)' }, { opacity: 0, transform: 'translateY(-6px)' }],
          { duration: 145, easing: 'ease-in' }
        );
        messageActionsAnimation.finished.then(() => {
          if (form.elements.position.value !== 'Observer' || messageModuleChoice?.value !== 'write') observerMessageActions.hidden = true;
        }).catch(() => {});
      } else observerMessageActions.hidden = true;
    }
  }

  function resetForm({ focus = false } = {}) {
    form.reset();
    password.type = 'password';
    confirmation.type = 'password';
    root.querySelector('[data-password-reveal]').textContent = 'Show';
    root.querySelector('[data-confirmation-reveal]').textContent = 'Show';
    form.elements.user_id.value = '';
    form.elements.username.readOnly = false;
    password.required = true;
    confirmation.required = true;
    root.querySelector('[data-account-form-kicker]').textContent = 'NEW SHARED LOGIN';
    root.querySelector('[data-account-form-title]').textContent = 'Create an account';
    root.querySelector('[data-account-form-copy]').textContent = 'Set the identity, access position and initial password. The account is available in ERC Tools and the Hub immediately.';
    root.querySelector('[data-account-mode]').textContent = 'CREATE';
    root.querySelector('[data-password-title]').textContent = 'Initial password';
    root.querySelector('[data-password-help]').textContent = 'Use at least 10 characters. A generated 18-character password is safest.';
    submit.innerHTML = 'Create account <span>→</span>';
    observerChoices.forEach((choice) => { choice.value = 'off'; });
    messageActionChoices.forEach((choice) => { choice.checked = false; });
    syncObserverAccess(false);
    validateConfirmation();
    updateStrength();
    if (focus) {
      form.scrollIntoView({ behavior: 'smooth', block: 'start' });
      window.setTimeout(() => form.elements.username.focus(), 300);
    }
  }

  function editAccount(id) {
    const account = accountById(id);
    if (!account || Number(account.id) === Number(state.current_user_id)) return;
    form.reset();
    password.type = 'password';
    confirmation.type = 'password';
    root.querySelector('[data-password-reveal]').textContent = 'Show';
    root.querySelector('[data-confirmation-reveal]').textContent = 'Show';
    form.elements.user_id.value = String(account.id);
    form.elements.username.value = account.username;
    form.elements.username.readOnly = true;
    form.elements.display_name.value = account.display_name || '';
    form.elements.position.value = account.position;
    observerChoices.forEach((choice) => {
      const key = choice.dataset.observerModule;
      const write = (account.observer_write_modules || []).includes(key)
        || (key === 'messages' && (account.observer_message_actions || []).length > 0);
      choice.value = (account.observer_modules || []).includes(key) ? (write ? 'write' : 'view') : 'off';
    });
    messageActionChoices.forEach((choice) => { choice.checked = (account.observer_message_actions || []).includes(choice.value); });
    form.elements.active.checked = Boolean(account.active);
    password.value = '';
    confirmation.value = '';
    password.required = false;
    confirmation.required = false;
    root.querySelector('[data-account-form-kicker]').textContent = 'SAFE ACCOUNT UPDATE';
    root.querySelector('[data-account-form-title]').textContent = `Update ${account.display_name || account.username}`;
    root.querySelector('[data-account-form-copy]').textContent = 'Change the shared identity or access state. Enter a new password only when it should be replaced.';
    syncObserverAccess(false);
    root.querySelector('[data-account-mode]').textContent = 'UPDATE';
    root.querySelector('[data-password-title]').textContent = 'Optional new password';
    root.querySelector('[data-password-help]').textContent = 'Leave both password fields blank to preserve the existing credential.';
    submit.innerHTML = 'Save account <span>→</span>';
    validateConfirmation();
    updateStrength();
    form.scrollIntoView({ behavior: 'smooth', block: 'start' });
    window.setTimeout(() => form.elements.display_name.focus(), 300);
  }

  function securePassword(length = 18) {
    const groups = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%&*+-=?'];
    const all = groups.join('');
    const values = groups.map((group) => group[cryptoIndex(group.length)]);
    while (values.length < length) values.push(all[cryptoIndex(all.length)]);
    for (let index = values.length - 1; index > 0; index -= 1) {
      const swap = cryptoIndex(index + 1);
      [values[index], values[swap]] = [values[swap], values[index]];
    }
    return values.join('');
  }

  function cryptoIndex(max) {
    const limit = Math.floor(0x100000000 / max) * max;
    const bucket = new Uint32Array(1);
    do crypto.getRandomValues(bucket); while (bucket[0] >= limit);
    return bucket[0] % max;
  }

  async function copyPassword() {
    if (!password.value) return;
    try {
      if (navigator.clipboard?.writeText) await navigator.clipboard.writeText(password.value);
      else throw new Error('Clipboard API unavailable');
    } catch {
      password.type = 'text';
      password.select();
      document.execCommand('copy');
    }
    hub.toast('Password copied', 'Paste it into your approved secure handover method.');
  }

  function toggleSecret(input, button) {
    const showing = input.type === 'text';
    input.type = showing ? 'password' : 'text';
    button.textContent = showing ? 'Show' : 'Hide';
    button.setAttribute('aria-label', `${showing ? 'Show' : 'Hide'} password`);
  }

  root.addEventListener('click', (event) => {
    const edit = event.target.closest('[data-edit-account]');
    if (edit) editAccount(edit.dataset.editAccount);
  });
  search.addEventListener('input', applyFilters);
  positionFilter.addEventListener('change', applyFilters);
  statusFilter.addEventListener('change', applyFilters);
  form.elements.position.addEventListener('change', () => syncObserverAccess());
  observerChoices.forEach((choice) => choice.addEventListener('change', () => {
    choice.closest('[data-observer-level]').dataset.observerLevel = choice.value;
    if (choice === messageModuleChoice) {
      if (choice.value === 'write' && !messageActionChoices.some((action) => action.checked)) {
        messageActionChoices.forEach((action) => { action.checked = ['start', 'send'].includes(action.value); });
      }
      syncObserverMessageActions();
    }
    const card = choice.closest('.account-observer-module');
    if (card && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      card.animate([{ transform: 'scale(.97)' }, { transform: 'scale(1)' }], { duration: 190, easing: 'ease-out' });
    }
  }));
  messageActionChoices.forEach((choice) => choice.addEventListener('change', () => {
    if (choice.value === 'start' && choice.checked) {
      messageActionChoices.find((option) => option.value === 'send').checked = true;
    }
    if (choice.value === 'send' && !choice.checked) {
      messageActionChoices.find((option) => option.value === 'start').checked = false;
    }
    const card = choice.closest('.account-observer-module');
    if (card && !window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      card.animate([{ transform: 'scale(.97)' }, { transform: 'scale(1)' }], { duration: 190, easing: 'ease-out' });
    }
  }));
  root.querySelector('[data-new-account]').addEventListener('click', () => resetForm({ focus: true }));
  root.querySelector('[data-account-reset]').addEventListener('click', () => resetForm());
  password.addEventListener('input', () => { validateConfirmation(); updateStrength(); });
  confirmation.addEventListener('input', validateConfirmation);
  root.querySelector('[data-password-generate]').addEventListener('click', () => {
    const generated = securePassword();
    password.value = generated;
    confirmation.value = generated;
    password.type = 'text';
    confirmation.type = 'text';
    root.querySelector('[data-password-reveal]').textContent = 'Hide';
    root.querySelector('[data-confirmation-reveal]').textContent = 'Hide';
    validateConfirmation();
    updateStrength();
    password.focus();
    password.select();
  });
  copyButton.addEventListener('click', copyPassword);
  root.querySelector('[data-password-reveal]').addEventListener('click', (event) => toggleSecret(password, event.currentTarget));
  root.querySelector('[data-confirmation-reveal]').addEventListener('click', (event) => toggleSecret(confirmation, event.currentTarget));

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    validateConfirmation();
    if (!form.reportValidity()) return;
    const mode = currentMode();
    const id = Number(form.elements.user_id.value);
    const account = mode === 'update' ? accountById(id) : null;
    if (mode === 'update') {
      const accepted = await hub.confirm({
        title: `Update @${account.username}?`,
        message: password.value
          ? 'The identity, access settings and password will change across ERC Tools and ERC Hub.'
          : 'The identity and access settings will change. The current password will be preserved.',
        confirmLabel: 'Update account',
      });
      if (!accepted) return;
    }

    const payload = {
      username: form.elements.username.value.trim(),
      display_name: form.elements.display_name.value.trim(),
      position: form.elements.position.value,
      observer_modules: form.elements.position.value === 'Observer'
        ? observerChoices.filter((choice) => choice.value !== 'off').map((choice) => choice.dataset.observerModule) : [],
      observer_write_modules: form.elements.position.value === 'Observer'
        ? observerChoices.filter((choice) => choice.value === 'write').map((choice) => choice.dataset.observerModule) : [],
      observer_message_actions: form.elements.position.value === 'Observer' && messageModuleChoice?.value === 'write'
        ? messageActionChoices.filter((choice) => choice.checked).map((choice) => choice.value) : [],
      active: form.elements.active.checked,
      password: password.value,
    };
    const oldMarkup = submit.innerHTML;
    submit.disabled = true;
    submit.textContent = mode === 'create' ? 'Creating…' : 'Updating…';
    try {
      const response = await hub.api(mode === 'create' ? '/api/admin/accounts' : `/api/admin/accounts/${id}`, {
        method: 'POST',
        body: payload,
      });
      state = response.data;
      renderAll();
      resetForm();
      hub.toast(mode === 'create' ? 'Account created' : 'Account updated', mode === 'create'
        ? (payload.position === 'Observer'
          ? `@${payload.username} can sign into the Hub${payload.active ? ' now' : ' once activated'} with access to ${payload.observer_modules.length} module${payload.observer_modules.length === 1 ? '' : 's'}.`
          : `@${payload.username} can use the shared ERC Tools sign-in${payload.active ? ' now.' : ' once activated.'}`)
        : `@${account.username} has been updated across the shared account database.`);
    } catch (error) {
      hub.toast(mode === 'create' ? 'Could not create account' : 'Could not update account', error.message, 'error', 6000);
      submit.innerHTML = oldMarkup;
    } finally {
      submit.disabled = false;
    }
  });

  updateStrength();
  syncObserverAccess(false);
})();
