(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-threat-log]');
  if (!hub || !root) return;

  let state = { checks: [], levels: [], latest: null, month: '', today: '', suggested_shift: 'day' };
  let officialStatus = null;
  let officialError = '';
  let officialLoading = false;
  let officialRequest = 0;
  try {
    state = { ...state, ...JSON.parse(root.querySelector('[data-threat-log-state]')?.content?.textContent || '{}') };
  } catch {
    // The server-rendered register remains readable if hydration fails.
  }
  root.addEventListener('erc:live-rendered', () => {
    try { state = { ...state, ...JSON.parse(root.querySelector('[data-threat-log-state]')?.content?.textContent || '{}') }; }
    catch { /* Keep the prior register until a valid update arrives. */ }
    refreshOfficial();
  });

  const dialog = document.querySelector('[data-threat-check-dialog]');
  const form = dialog?.querySelector('[data-threat-check-form]');
  const save = form?.querySelector('[type="submit"]');
  const title = dialog?.querySelector('[data-threat-dialog-title]');
  const kicker = dialog?.querySelector('[data-threat-dialog-kicker]');
  const editMeta = dialog?.querySelector('[data-threat-edit-meta]');
  const deleteButton = dialog?.querySelector('[data-threat-delete]');
  const formSource = dialog?.querySelector('[data-threat-form-source]');
  const monthInput = root.querySelector('[data-threat-month]');

  const localInput = (value = new Date()) => {
    const date = value instanceof Date ? value : new Date(value);
    if (Number.isNaN(date.getTime())) return '';
    const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
    return local.toISOString().slice(0, 16);
  };

  const recordFor = (date, shift) => state.checks.find((item) => item.check_date === date && item.shift === shift);

  const officialAction = (shift) => {
    const changed = officialStatus?.comparison?.[shift];
    return changed === true ? 'Confirm Changed' : changed === false ? 'Confirm no change' : 'Confirm MI5 levels';
  };

  function renderOfficial() {
    const panel = root.querySelector('[data-mi5-status]');
    const summary = panel?.querySelector('[data-mi5-summary]');
    const meta = panel?.querySelector('[data-mi5-meta]');
    const retry = panel?.querySelector('[data-mi5-retry]');
    if (!panel || !summary || !meta || !retry) return;

    panel.classList.toggle('unavailable', Boolean(officialError));
    panel.classList.toggle('changed', officialStatus?.comparison?.[state.suggested_shift] === true);
    retry.hidden = !officialError;
    if (officialStatus) {
      summary.textContent = `UK ${officialStatus.national_level} · Northern Ireland ${officialStatus.ni_level}`;
      const fetched = new Date(officialStatus.fetched_at);
      const checkedAt = Number.isNaN(fetched.getTime()) ? 'just now' : new Intl.DateTimeFormat('en-GB', { dateStyle: 'medium', timeStyle: 'short' }).format(fetched);
      const previous = officialStatus.previous?.[state.suggested_shift];
      const change = officialStatus.comparison?.[state.suggested_shift] === true && previous
        ? ` Differs from the last recorded check (UK ${previous.national_level} · NI ${previous.ni_level}).` : '';
      meta.textContent = officialStatus.today !== state.today ? 'The date has changed. Refresh this page before recording a check.'
        : `Verified with MI5 ${checkedAt}.${change} The saved register remains separate until a check is confirmed.`;
    } else {
      summary.textContent = officialError ? 'MI5 levels could not be verified' : 'Checking the published levels…';
      meta.textContent = officialError || 'Quick confirmation is available after both levels have been verified.';
    }

    const ready = Boolean(officialStatus) && !officialLoading && officialStatus.today === state.today;
    const current = root.querySelector('[data-confirm-current]');
    if (current) {
      current.disabled = !ready;
      current.textContent = ready ? `${officialAction(state.suggested_shift)} · ${state.suggested_shift}` : officialError ? 'MI5 unavailable' : officialStatus ? 'Refresh page' : 'Checking MI5…';
      current.classList.toggle('official-changed', ready && officialStatus.comparison?.[state.suggested_shift] === true);
    }
    root.querySelectorAll('[data-quick-check]').forEach((button) => {
      const label = button.querySelector('strong');
      const detail = button.querySelector('small');
      const shift = button.dataset.shift;
      button.disabled = !ready;
      if (label) label.textContent = ready ? officialAction(shift) : officialError ? 'MI5 unavailable' : officialStatus ? 'Refresh page' : 'Checking MI5…';
      if (detail) detail.textContent = ready ? `UK ${officialStatus.national_level} · NI ${officialStatus.ni_level}` : officialError ? 'Use Record a check or retry' : officialStatus ? 'The date has changed' : 'Verifying official levels';
      button.classList.toggle('official-changed', ready && officialStatus.comparison?.[shift] === true);
    });
  }

  async function refreshOfficial() {
    const request = ++officialRequest;
    officialLoading = true;
    officialStatus = null;
    officialError = '';
    renderOfficial();
    try {
      const response = await hub.api('/api/threat-levels/official');
      if (request !== officialRequest) return;
      officialStatus = response.data;
    } catch (error) {
      if (request !== officialRequest) return;
      officialError = error.message || 'Please try again.';
    } finally {
      if (request === officialRequest) {
        officialLoading = false;
        renderOfficial();
      }
    }
  }

  function setReadOnly(readOnly) {
    [...form.elements].forEach((control) => {
      if (control.name && control.name !== 'id') control.disabled = readOnly;
    });
    if (save) save.hidden = readOnly;
  }

  function openForm(record = null, defaults = {}) {
    if (!dialog || !form) return;
    if (!record && (defaults.date || state.today) === state.today && officialStatus?.today !== undefined && officialStatus.today !== state.today) {
      hub.toast('Refresh required', 'The date has changed. Refresh the page before recording today’s check.', 'error', 5000);
      return;
    }
    form.reset();
    setReadOnly(false);
    form.elements.id.value = record?.id || '';
    if (deleteButton) deleteButton.hidden = !record?.can_delete;
    form.elements.check_date.value = record?.check_date || defaults.date || state.today;
    form.elements.shift.value = record?.shift || defaults.shift || state.suggested_shift;
    form.elements.checked_at.value = localInput(record?.checked_at || new Date());
    const currentOfficial = !record && (defaults.date || state.today) === state.today ? officialStatus : null;
    form.elements.national_level.value = record?.national_level || currentOfficial?.national_level || state.latest?.national_level || 'SUBSTANTIAL';
    form.elements.ni_level.value = record?.ni_level || currentOfficial?.ni_level || state.latest?.ni_level || 'SUBSTANTIAL';
    form.elements.note.value = record?.note || '';
    if (record) {
      kicker.textContent = 'SAVED THREAT LEVEL CHECK';
      title.textContent = `${record.shift === 'night' ? 'Night' : 'Day'} check · ${new Intl.DateTimeFormat('en-GB', { day: 'numeric', month: 'long', year: 'numeric' }).format(new Date(`${record.check_date}T12:00:00`))}`;
      editMeta.textContent = `${record.checker_name} · ${record.checker_initials}`;
      setReadOnly(!record.can_edit);
      if (save) save.textContent = 'Save changes';
    } else {
      kicker.textContent = 'THREAT LEVEL CHECK';
      title.textContent = 'Record a check';
      editMeta.textContent = 'Your account will be recorded';
      if (save) save.textContent = 'Save check';
    }
    if (formSource) formSource.textContent = record ? 'This saved check can be reviewed or corrected here.'
      : currentOfficial ? 'Current MI5 levels have been filled in. This form records a manual check; use the one-click confirmation to verify them again when saving.'
        : (defaults.date || state.today) === state.today ? 'MI5 could not be verified right now. Check the official page before recording these levels manually.'
          : 'Enter the levels for this date. The current MI5 feed cannot verify a historical check.';
    hub.showDialog(dialog);
  }

  async function quickConfirm(date, shift, trigger) {
    if (date !== state.today) {
      openForm(null, { date, shift });
      return;
    }
    if (!officialStatus) return;
    const existing = recordFor(date, shift);
    if (existing) {
      openForm(existing);
      return;
    }
    const label = trigger?.querySelector('strong') || trigger;
    const original = label?.textContent;
    if (trigger) {
      trigger.disabled = true;
      label.textContent = 'Checking MI5…';
    }
    try {
      const response = await hub.api('/api/threat-levels', {
        method: 'POST',
        body: {
          check_date: date,
          shift,
          confirm_official: true,
          expected_national_level: officialStatus.national_level,
          expected_ni_level: officialStatus.ni_level,
        },
      });
      const change = response.data.official_change;
      hub.toast(change === true ? 'Change confirmed' : change === false ? 'No change confirmed' : 'MI5 levels recorded',
        `UK ${response.data.national_level} · Northern Ireland ${response.data.ni_level}.`);
      const month = response.data.check_date.slice(0, 7);
      if (month !== state.month) window.history.pushState({}, '', hub.url(`/logs/threat-levels?month=${encodeURIComponent(month)}`));
      await window.ERCHubLive?.refresh();
      root.querySelector(`#check-${Number(response.data.id)}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } catch (error) {
      if (trigger) {
        trigger.disabled = false;
        if (label) label.textContent = original;
      }
      hub.toast('Check not saved', error.message, 'error', 5000);
      if (error.status === 503 || error.status === 422) refreshOfficial();
    }
  }

  root.querySelector('[data-new-threat-check]')?.addEventListener('click', () => openForm());
  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-mi5-retry]')) return refreshOfficial();
    const current = event.target.closest('[data-confirm-current]');
    if (current) return quickConfirm(state.today, state.suggested_shift, current);
    const manual = event.target.closest('[data-manual-check]');
    if (manual) return openForm(null, { date: manual.dataset.date, shift: manual.dataset.shift });
    const quick = event.target.closest('[data-quick-check]');
    if (quick) return quickConfirm(quick.dataset.date, quick.dataset.shift, quick);
    const check = event.target.closest('[data-threat-check]');
    if (check) {
      const record = state.checks.find((item) => Number(item.id) === Number(check.dataset.threatCheck));
      if (record) openForm(record);
    }
  });

  monthInput?.addEventListener('change', () => {
    if (/^\d{4}-\d{2}$/.test(monthInput.value)) {
      window.location.assign(hub.url(`/logs/threat-levels?month=${encodeURIComponent(monthInput.value)}`));
    }
  });

  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const values = Object.fromEntries(new FormData(form).entries());
    const id = Number(values.id || 0);
    save.disabled = true;
    try {
      const response = await hub.api(id ? `/api/threat-levels/${id}` : '/api/threat-levels', {
        method: 'POST',
        body: values,
      });
      hub.closeDialog(dialog);
      hub.toast(id ? 'Check updated' : 'Check recorded', 'The monthly threat-level register is up to date.');
      const month = response.data.check_date.slice(0, 7);
      save.disabled = false;
      if (month !== state.month) window.history.pushState({}, '', hub.url(`/logs/threat-levels?month=${encodeURIComponent(month)}`));
      await window.ERCHubLive?.refresh();
      root.querySelector(`#check-${Number(response.data.id)}`)?.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } catch (error) {
      save.disabled = false;
      hub.toast('Check not saved', error.message, 'error', 5000);
    }
  });

  deleteButton?.addEventListener('click', async () => {
    const id = Number(form?.elements.id.value || 0);
    const record = state.checks.find((item) => Number(item.id) === id);
    if (!record?.can_delete) return;
    const accepted = await hub.confirm({
      title: 'Delete your threat-level check?',
      message: 'This removes the entry from the register and frees that day/night slot for a new check. An audit copy is retained.',
      confirmLabel: 'Delete my check',
      danger: true,
    });
    if (!accepted) return;
    deleteButton.disabled = true;
    try {
      await hub.api(`/api/threat-levels/${id}/delete`, { method: 'POST', body: {} });
      hub.closeDialog(dialog);
      await window.ERCHubLive?.refresh();
      hub.toast('Check deleted', 'The day/night slot is available again.');
    } catch (error) {
      hub.toast('Check not deleted', error.message, 'error', 5000);
    } finally {
      deleteButton.disabled = false;
    }
  });

  refreshOfficial();
  window.setInterval(() => {
    if (document.visibilityState === 'visible' && !officialLoading) refreshOfficial();
  }, 5 * 60 * 1000);
  document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'visible' && !officialLoading) refreshOfficial();
  });
})();
