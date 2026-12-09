(() => {
  'use strict';

  const hub = window.ERCHub;
  const root = document.querySelector('[data-brew-fund]');
  if (!hub || !root) return;

  let state = {};
  try {
    state = JSON.parse(root.querySelector('[data-brew-state]')?.content?.textContent || '{}');
  } catch {
    state = {};
  }

  const entries = new Map((state.entries || []).map((entry) => [Number(entry.id), entry]));
  const members = new Map((state.members || []).map((member) => [Number(member.id), member]));
  const checks = new Map((state.checks || []).map((check) => [Number(check.id), check]));
  let checksExpanded = false;
  const reducedMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
  function syncCheckPreview() {
    const toggle = root.querySelector('[data-brew-check-toggle]');
    if (!toggle) {
      checksExpanded = false;
      return;
    }
    const extra = [...root.querySelectorAll('[data-brew-check-extra]')];
    extra.forEach((row) => { row.hidden = !checksExpanded; });
    toggle.setAttribute('aria-expanded', String(checksExpanded));
    toggle.innerHTML = checksExpanded
      ? 'View fewer <span aria-hidden="true">⌃</span>'
      : `View more (${extra.length}) <span aria-hidden="true">⌄</span>`;
  }
  root.addEventListener('click', async (event) => {
    const toggle = event.target.closest('[data-brew-check-toggle]');
    if (!toggle || toggle.disabled) return;
    const extra = [...root.querySelectorAll('[data-brew-check-extra]')];
    toggle.disabled = true;
    if (checksExpanded && !reducedMotion) {
      await Promise.all(extra.map((row) => row.animate?.([
        { opacity: 1, transform: 'translateY(0)' },
        { opacity: 0, transform: 'translateY(-6px)' },
      ], { duration: 160, easing: 'ease-in' }).finished.catch(() => {})));
    }
    checksExpanded = !checksExpanded;
    syncCheckPreview();
    if (checksExpanded && !reducedMotion) {
      await Promise.all(extra.map((row, index) => row.animate?.([
        { opacity: 0, transform: 'translateY(-6px)' },
        { opacity: 1, transform: 'translateY(0)' },
      ], { duration: 230, delay: Math.min(index * 25, 150), easing: 'cubic-bezier(.2,.75,.25,1)' }).finished.catch(() => {})));
    }
    toggle.disabled = false;
  });
  const money = (value) => `£${Math.abs(Number(value || 0)).toFixed(2)}`;
  const signedMoney = (value) => {
    const number = Number(value || 0);
    return `${number > 0 ? '+' : number < 0 ? '−' : ''}${money(number)}`;
  };
  const localDateTime = (value = new Date()) => {
    const date = value instanceof Date ? value : new Date(value);
    const local = new Date(date.getTime() - (date.getTimezoneOffset() * 60000));
    return local.toISOString().slice(0, 16);
  };
  const closeBrewDialogs = () => document.querySelectorAll('dialog[open][class*="brew-"]')
    .forEach((dialog) => hub.closeDialog(dialog));
  const reloadSoon = () => {
    closeBrewDialogs();
    window.ERCHubLive?.refresh();
  };
  function activityMonthUrl(month) {
    const url = new URL(window.location.href);
    url.searchParams.set('tab', root.dataset.brewTab);
    url.searchParams.set('activity', month);
    url.searchParams.delete('_find');
    return url;
  }
  const reloadRecordMonth = (dateTime) => {
    const month = String(dateTime || '').slice(0, 7);
    if (/^\d{4}-\d{2}$/.test(month)) {
      const url = activityMonthUrl(month);
      if (url.href !== window.location.href) window.history.pushState({}, '', url);
    }
    reloadSoon();
  };

  root.querySelector('[data-brew-activity-month]')?.addEventListener('change', (event) => {
    const month = event.currentTarget.value;
    if (!/^\d{4}-\d{2}$/.test(month)) return;
    window.location.assign(activityMonthUrl(month));
  });

  const search = root.querySelector('[data-brew-search]');
  const scenarioFilter = root.querySelector('[data-brew-scenario-filter]');
  let ledgerEntries = [...root.querySelectorAll('[data-brew-ledger-entry]')];
  const filterEmpty = root.querySelector('[data-brew-filter-empty]');
  function filterLedger() {
    const query = (search?.value || '').trim().toLowerCase();
    const filter = scenarioFilter?.value || '';
    let visible = 0;
    ledgerEntries.forEach((entry) => {
      const matches = (!query || (entry.dataset.search || '').includes(query))
        && (!filter || entry.dataset.filter === filter);
      entry.hidden = !matches;
      if (matches) visible += 1;
    });
    if (filterEmpty) filterEmpty.hidden = visible !== 0 || ledgerEntries.length === 0;
  }
  root.addEventListener('erc:live-rendered', (event) => {
    try {
      state = JSON.parse(root.querySelector('[data-brew-state]')?.content?.textContent || '{}');
      entries.clear();
      members.clear();
      checks.clear();
      (state.entries || []).forEach((entry) => entries.set(Number(entry.id), entry));
      (state.members || []).forEach((member) => members.set(Number(member.id), member));
      (state.checks || []).forEach((check) => checks.set(Number(check.id), check));
    } catch { /* Keep the previous detail cache if hydration fails. */ }
    ledgerEntries = [...root.querySelectorAll('[data-brew-ledger-entry]:not([data-live-exiting])')];
    filterLedger();
    syncCheckPreview();
    const nextPicker = event.detail.freshRoot.ownerDocument.querySelector('[data-brew-member-picker]');
    const picker = document.querySelector('[data-brew-member-picker]');
    if (nextPicker && picker) picker.innerHTML = nextPicker.innerHTML;
    refreshReceiptNumber();
  });
  search?.addEventListener('input', filterLedger);
  scenarioFilter?.addEventListener('change', filterLedger);
  syncCheckPreview();

  const checkDetailDialog = document.querySelector('[data-brew-check-detail-dialog]');
  const verifyCheckButton = checkDetailDialog?.querySelector('[data-brew-verify-check]');
  const editCheckButton = checkDetailDialog?.querySelector('[data-brew-edit-check]');
  let activeCheckId = 0;
  const checkDate = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'long',
    timeStyle: 'short',
    timeZone: 'Europe/London',
  });
  function openCheckDetail(id) {
    const check = checks.get(Number(id));
    if (!check || !checkDetailDialog) return;
    activeCheckId = Number(check.id);
    const variance = Number(check.variance || 0);
    const occurredAt = check.occurred_at ? checkDate.format(new Date(check.occurred_at)) : 'Date not recorded';
    checkDetailDialog.querySelector('[data-brew-check-detail-title]').textContent = `${money(check.total_amount)} physical count`;
    checkDetailDialog.querySelector('[data-brew-check-detail-subtitle]').textContent = `${occurredAt} · ${check.checked_by_name || 'Unknown checker'}`;
    checkDetailDialog.querySelector('[data-brew-check-total]').textContent = money(check.total_amount);
    checkDetailDialog.querySelector('[data-brew-check-expected]').textContent = check.expected_amount === null ? 'Not recorded' : money(check.expected_amount);
    const varianceOutput = checkDetailDialog.querySelector('[data-brew-check-variance]');
    varianceOutput.textContent = check.variance === null ? 'Not recorded' : signedMoney(variance);
    varianceOutput.classList.toggle('negative', variance < 0);
    checkDetailDialog.querySelector('[data-brew-check-person]').textContent = check.checked_by_name || 'Unknown';
    const status = checkDetailDialog.querySelector('[data-brew-check-status]');
    status.textContent = check.status === 'void' ? 'Voided' : (check.verified ? 'Verified count' : 'Awaiting verification');
    status.className = check.status === 'void' ? 'void' : (check.verified ? 'verified' : 'active');
    const verifiedWrap = checkDetailDialog.querySelector('[data-brew-check-verified-wrap]');
    verifiedWrap.hidden = !check.verified;
    const verifiedAt = check.verified_at ? checkDate.format(new Date(check.verified_at)) : '';
    checkDetailDialog.querySelector('[data-brew-check-verifier]').textContent = check.verified
      ? `${check.verified_by_name || 'Administrator'} · ${verifiedAt}`
      : 'Not yet verified';
    checkDetailDialog.querySelector('[data-brew-check-note]').textContent = check.notes?.trim() || 'None recorded';
    const voidWrap = checkDetailDialog.querySelector('[data-brew-check-void-wrap]');
    voidWrap.hidden = check.status !== 'void';
    checkDetailDialog.querySelector('[data-brew-check-void-reason]').textContent = check.void_reason?.trim() || 'No reason recorded';
    checkDetailDialog.querySelectorAll('[data-brew-check-denomination]').forEach((item) => {
      const quantity = Number(check.counts?.[item.dataset.brewCheckDenomination] || 0);
      const value = Number(item.dataset.denominationValue || 0);
      item.querySelector('[data-brew-check-quantity]').textContent = `× ${quantity}`;
      item.querySelector('[data-brew-check-subtotal]').textContent = money(quantity * value);
      item.classList.toggle('empty', quantity === 0);
    });
    if (verifyCheckButton) {
      verifyCheckButton.hidden = root.dataset.canVerify !== '1' || check.status !== 'active' || Boolean(check.verified);
      verifyCheckButton.disabled = false;
    }
    if (editCheckButton) {
      editCheckButton.hidden = root.dataset.canEditCounts !== '1' || check.status !== 'active';
      editCheckButton.disabled = false;
    }
    hub.showDialog(checkDetailDialog);
  }
  verifyCheckButton?.addEventListener('click', async () => {
    const check = checks.get(activeCheckId);
    if (!check || check.verified || check.status !== 'active') return;
    const accepted = await hub.confirm({
      title: 'Verify this physical count?',
      message: `Confirm that you have reviewed the ${money(check.total_amount)} count and its denomination breakdown. Your Administrator account and the verification time will be recorded.`,
      confirmLabel: 'Verify count',
    });
    if (!accepted) return;
    verifyCheckButton.disabled = true;
    try {
      const response = await hub.api(`/api/brew-fund/checks/${activeCheckId}/verify`, { method: 'POST', body: {} });
      checks.set(activeCheckId, response.check);
      openCheckDetail(activeCheckId);
      hub.toast('Count verified', 'Your confirmation has been added to the permanent Brew Fund audit trail.');
      reloadSoon();
    } catch (error) {
      verifyCheckButton.disabled = false;
      hub.toast('Count not verified', error.message, 'error', 5500);
    }
  });

  const entryDialog = document.querySelector('[data-brew-entry-dialog]');
  const entryForm = entryDialog?.querySelector('[data-brew-entry-form]');
  const receiptEditor = entryDialog?.querySelector('[data-brew-receipt-editor]');
  const receiptInput = entryForm?.elements.receipt_reference;
  const receiptFeedback = entryDialog?.querySelector('[data-brew-receipt-feedback]');
  let manualReceipt = false;
  let receiptCheckRevision = 0;
  let receiptCheckTimer = null;
  let lastReceiptCheck = null;
  const receiptDisclosure = receiptEditor ? hub.createDisclosure(receiptEditor, { onChange: (expanded) => {
    manualReceipt = expanded;
    receiptInput.disabled = !expanded;
    receiptInput.required = expanded && Math.abs(entryEffects().expense) >= 0.005;
    if (expanded && !receiptInput.value) receiptInput.value = state.next_receipt_reference || '';
    clearReceiptCheck();
    refreshReceiptNumber();
    if (expanded) {
      queueMicrotask(() => { if (manualReceipt && entryDialog.open) receiptInput.focus({ preventScroll: true }); });
      scheduleReceiptCheck();
    }
  } }) : null;
  const scenarioButtons = [...(entryDialog?.querySelectorAll('[data-brew-scenario]') || [])];
  const scenarioHelp = {
    cash_contribution: 'Cash in increases both the tin and this member’s contribution credit.',
    personal_purchase: 'A personal card purchase becomes both spending and contribution credit; the tin does not move.',
    tin_purchase: 'A cash purchase reduces the tin and records spending; nobody receives contribution credit.',
    mixed_contribution: 'The full receipt counts as spending. Cash added increases the contribution credit, and cash taken reduces it.',
    reimbursement: 'Reimbursing a buyer reduces the tin and records the purchase once.',
    refund: 'A refund raises tin cash and reduces previously recorded spending.',
    adjustment: 'Set the three effects directly. Positive adds; negative removes or reverses.',
  };
  const itemScenarios = new Set(['personal_purchase', 'tin_purchase', 'mixed_contribution', 'reimbursement', 'refund']);
  const itemEditor = entryDialog?.querySelector('[data-brew-item-editor]');
  const itemLines = entryDialog?.querySelector('[data-brew-item-lines]');

  function itemLine(item = {}) {
    const row = document.createElement('div');
    row.className = 'brew-item-editor-line';
    row.innerHTML = `
      <label><span class="sr-only">Item</span><input type="text" maxlength="255" placeholder="Item or product" data-brew-item-name></label>
      <label><span class="sr-only">Quantity</span><input type="number" min="0.01" max="9999" step="0.01" value="1" inputmode="decimal" data-brew-item-quantity></label>
      <label><span class="sr-only">Price each</span><span class="brew-item-currency">£</span><input type="number" min="0" max="100000" step="0.01" value="0.00" inputmode="decimal" data-brew-item-price></label>
      <strong data-brew-item-total>£0.00</strong>
      <button type="button" data-brew-remove-item aria-label="Remove item line">×</button>`;
    row.querySelector('[data-brew-item-name]').value = item.item_name || '';
    row.querySelector('[data-brew-item-quantity]').value = Number(item.quantity || 1);
    row.querySelector('[data-brew-item-price]').value = Number(item.unit_amount || 0).toFixed(2);
    return row;
  }

  const itemLineEditor = itemLines ? hub.createLineEditor({
    container: itemLines,
    selector: '.brew-item-editor-line',
    createRow: itemLine,
    addButton: entryDialog.querySelector('[data-brew-add-item-line]'),
    removeSelector: '[data-brew-remove-item]',
    min: 1,
    max: 100,
    focusSelector: '[data-brew-item-name]',
    onChange: refreshEntryEffects,
  }) : null;

  function addItemLine(item = {}, focus = false) {
    return itemLineEditor?.add(item, focus);
  }

  function entryItemsPayload() {
    return (itemLineEditor?.rows() || []).map((row) => ({
      item_name: row.querySelector('[data-brew-item-name]')?.value.trim() || '',
      quantity: Number(row.querySelector('[data-brew-item-quantity]')?.value || 0),
      unit_amount: Number(row.querySelector('[data-brew-item-price]')?.value || 0),
    })).filter((item) => item.item_name || item.unit_amount > 0);
  }

  function itemLinesTotal() {
    let total = 0;
    itemLineEditor?.rows().forEach((row) => {
      const quantity = Number(row.querySelector('[data-brew-item-quantity]')?.value || 0);
      const price = Number(row.querySelector('[data-brew-item-price]')?.value || 0);
      const lineTotal = Math.round(quantity * price * 100) / 100;
      total += lineTotal;
      row.querySelector('[data-brew-item-total]').textContent = money(lineTotal);
    });
    total = Math.round(total * 100) / 100;
    const output = itemEditor?.querySelector('[data-brew-items-total]');
    if (output) output.textContent = money(total);
    return total;
  }

  itemLines?.addEventListener('input', refreshEntryEffects);

  function selectedScenario() {
    return entryForm?.elements.scenario.value || 'cash_contribution';
  }

  function entryEffects() {
    if (!entryForm) return { cash: 0, credit: 0, expense: 0 };
    const scenario = selectedScenario();
    const amount = Number(entryForm.elements.amount.value || 0);
    if (scenario === 'cash_contribution') return { cash: amount, credit: amount, expense: 0 };
    if (scenario === 'personal_purchase') return { cash: 0, credit: amount, expense: amount };
    if (scenario === 'tin_purchase' || scenario === 'reimbursement') return { cash: -amount, credit: 0, expense: amount };
    if (scenario === 'refund') return { cash: amount, credit: 0, expense: -amount };
    if (scenario === 'mixed_contribution') {
      const purchase = Number(entryForm.elements.purchase_amount.value || 0);
      const cash = Number(entryForm.elements.cash_amount.value || 0);
      return { cash, credit: purchase + cash, expense: purchase };
    }
    return {
      cash: Number(entryForm.elements.cash_delta.value || 0),
      credit: Number(entryForm.elements.contribution_credit.value || 0),
      expense: Number(entryForm.elements.expense_amount.value || 0),
    };
  }

  function clearReceiptCheck() {
    window.clearTimeout(receiptCheckTimer);
    receiptCheckRevision++;
    lastReceiptCheck = null;
    receiptInput?.setCustomValidity('');
    if (receiptFeedback) {
      receiptFeedback.textContent = 'Each number can only be used once.';
      receiptFeedback.classList.remove('is-error');
    }
  }

  function refreshReceiptNumber() {
    if (!receiptEditor) return;
    const existing = entries.get(Number(entryForm.elements.entry_id.value || 0));
    const usesReceipt = Math.abs(entryEffects().expense) >= 0.005;
    const reference = manualReceipt ? receiptInput.value.trim() : existing ? existing.receipt_reference : usesReceipt ? state.next_receipt_reference : null;
    receiptEditor.querySelector('[data-brew-receipt-preview]').textContent = reference ? `#${reference.replace(/^#\s*/, '')}`
      : manualReceipt ? 'Enter a number' : existing ? 'None' : usesReceipt ? 'Automatic' : 'Not needed';
    receiptEditor.querySelector('[data-brew-receipt-mode]').textContent = manualReceipt ? 'Manual number'
      : existing ? 'Current number' : usesReceipt ? 'Automatic' : 'Cash-only entry';
    receiptEditor.querySelector('[data-brew-receipt-action]').textContent = manualReceipt ? (existing ? 'Keep' : 'Auto') : 'Edit';
    receiptEditor.querySelector('summary').title = manualReceipt ? (existing ? 'Keep the existing receipt number' : 'Use automatic numbering')
      : 'Edit the receipt number manually. Automatic numbers are confirmed when saved.';
    receiptInput.required = manualReceipt && usesReceipt;
  }

  async function checkReceiptNumber() {
    if (!manualReceipt || !entryDialog?.open) return true;
    const reference = receiptInput.value.trim();
    if (!reference) return !receiptInput.required;
    const entryId = entryForm.elements.entry_id.value;
    const requestKey = `${entryId}:${reference}`;
    if (lastReceiptCheck?.key === requestKey) return lastReceiptCheck.available;
    const revision = ++receiptCheckRevision;
    receiptFeedback.textContent = 'Checking receipt number…';
    try {
      const query = new URLSearchParams({ reference });
      if (entryId) query.set('entry_id', entryId);
      const response = await hub.api(`/api/brew-fund/receipt-number?${query}`);
      if (revision !== receiptCheckRevision || !manualReceipt) return false;
      const available = response.data.available;
      lastReceiptCheck = { key: requestKey, available };
      const message = available ? 'This receipt number is available.' : 'This receipt number already exists. Choose another or use automatic numbering.';
      receiptFeedback.textContent = message;
      receiptFeedback.classList.toggle('is-error', !available);
      receiptInput.setCustomValidity(available ? '' : message);
      return available;
    } catch {
      if (revision === receiptCheckRevision) receiptFeedback.textContent = 'The receipt number will be checked again when saved.';
      return true; // The save transaction is the authoritative duplicate check.
    }
  }

  function scheduleReceiptCheck() {
    window.clearTimeout(receiptCheckTimer);
    receiptCheckTimer = window.setTimeout(() => void checkReceiptNumber(), 300);
  }

  receiptInput?.addEventListener('input', () => {
    clearReceiptCheck();
    refreshReceiptNumber();
    scheduleReceiptCheck();
  });

  function refreshEntryEffects() {
    if (!entryDialog || !entryForm) return;
    const scenario = selectedScenario();
    const mixed = scenario === 'mixed_contribution';
    const adjustment = scenario === 'adjustment';
    const usesItems = itemScenarios.has(scenario);
    if (usesItems && itemLineEditor && !itemLineEditor.rows().length) addItemLine();
    const purchaseTotal = itemLinesTotal();
    if (usesItems) {
      if (mixed) entryForm.elements.purchase_amount.value = purchaseTotal.toFixed(2);
      else entryForm.elements.amount.value = purchaseTotal.toFixed(2);
    }
    entryForm.elements.amount.disabled = mixed || adjustment;
    entryForm.elements.purchase_amount.readOnly = mixed;
    const tinCash = entryForm.elements.cash_amount;
    tinCash.disabled = !mixed;
    itemEditor.hidden = !usesItems;
    entryDialog.querySelector('[data-brew-standard-amount]').hidden = mixed || adjustment || usesItems;
    entryDialog.querySelector('[data-brew-mixed-amount]').hidden = !mixed;
    entryDialog.querySelector('[data-brew-adjustment-amount]').hidden = !adjustment;
    const effects = entryEffects();
    tinCash.setCustomValidity(mixed && effects.credit < 0 ? 'Cash taken from the tin cannot exceed the receipt total.' : '');
    entryDialog.querySelector('[data-brew-effect="cash"]').textContent = `Tin cash ${signedMoney(effects.cash)}`;
    entryDialog.querySelector('[data-brew-effect="credit"]').textContent = `Contribution ${signedMoney(effects.credit)}`;
    entryDialog.querySelector('[data-brew-effect="expense"]').textContent = `Spending ${signedMoney(effects.expense)}`;
    const allocation = entryDialog.querySelector('[data-brew-allocation]');
    allocation.hidden = effects.credit <= 0;
    entryDialog.querySelector('[data-brew-entry-help]').textContent = scenarioHelp[scenario] || scenarioHelp.adjustment;
    scenarioButtons.forEach((button) => button.classList.toggle('active', button.dataset.brewScenario === scenario));
    refreshReceiptNumber();
  }

  function setScenario(scenario) {
    if (!entryForm) return;
    entryForm.elements.scenario.value = scenario;
    refreshEntryEffects();
  }

  window.ERCHubRecovery?.register('brew-entry', {
    capture: () => entryDialog?.open ? { lineCount: itemLineEditor?.rows().length || 0, manualReceipt } : null,
    afterDialogs: (saved) => {
      if (!entryDialog?.open || !itemLines) return;
      const count = Math.min(100, Math.max(1, Number(saved.lineCount) || 1));
      while (itemLineEditor.rows().length < count) addItemLine();
      while (itemLineEditor.rows().length > count) itemLineEditor.remove(itemLineEditor.rows().at(-1), true);
      receiptDisclosure?.setOpen(Boolean(saved.manualReceipt), { animate: false });
    },
    afterFields: () => { if (entryDialog?.open) refreshEntryEffects(); },
  });

  scenarioButtons.forEach((button) => button.addEventListener('click', () => setScenario(button.dataset.brewScenario)));
  entryForm?.addEventListener('input', refreshEntryEffects);

  function resetEntryForm() {
    if (!entryForm || !entryDialog) return;
    entryForm.reset();
    receiptDisclosure?.setOpen(false, { animate: false });
    manualReceipt = false;
    if (receiptInput) receiptInput.disabled = true;
    clearReceiptCheck();
    entryForm.elements.entry_id.value = '';
    entryForm.elements.occurred_at.value = localDateTime();
    entryForm.elements.allocation_start_period.value = '';
    entryForm.elements.allocate.checked = true;
    itemLines?.replaceChildren();
    addItemLine();
    entryDialog.querySelector('[data-brew-entry-kicker]').textContent = 'NEW LEDGER ENTRY';
    entryDialog.querySelector('[data-brew-entry-title]').textContent = 'What happened?';
    entryDialog.querySelector('[data-brew-entry-submit]').textContent = 'Save entry';
    setScenario('cash_contribution');
  }

  function openEntry(entry = null, contributionCell = null) {
    if (!entryDialog || !entryForm) return;
    resetEntryForm();
    if (entry) {
      entryForm.elements.entry_id.value = entry.id;
      entryForm.elements.occurred_at.value = localDateTime(entry.occurred_at);
      entryForm.elements.member_id.value = entry.member_id || '';
      entryForm.elements.person_name.value = entry.person_name || '';
      entryForm.elements.description.value = entry.description || '';
      entryForm.elements.category.value = entry.category || '';
      entryForm.elements.payment_method.value = entry.payment_method || '';
      entryForm.elements.vendor.value = entry.vendor || '';
      entryForm.elements.receipt_reference.value = entry.receipt_reference || '';
      entryForm.elements.notes.value = entry.notes || '';
      const knownScenario = scenarioHelp[entry.scenario] ? entry.scenario : 'adjustment';
      setScenario(knownScenario);
      if (itemScenarios.has(knownScenario)) {
        itemLines?.replaceChildren();
        (entry.items || []).forEach((item) => addItemLine(item));
        if (!itemLineEditor?.rows().length) addItemLine({ item_name: entry.description || '', quantity: 1, unit_amount: Math.abs(entry.expense_amount || 0) });
      }
      if (knownScenario === 'cash_contribution') entryForm.elements.amount.value = entry.contribution_credit;
      else if (knownScenario === 'personal_purchase') entryForm.elements.amount.value = entry.expense_amount;
      else if (knownScenario === 'tin_purchase' || knownScenario === 'reimbursement') entryForm.elements.amount.value = Math.abs(entry.cash_delta);
      else if (knownScenario === 'refund') entryForm.elements.amount.value = Math.abs(entry.cash_delta);
      else if (knownScenario === 'mixed_contribution') {
        entryForm.elements.purchase_amount.value = entry.expense_amount;
        entryForm.elements.cash_amount.value = entry.cash_delta;
      } else {
        entryForm.elements.cash_delta.value = entry.cash_delta;
        entryForm.elements.contribution_credit.value = entry.contribution_credit;
        entryForm.elements.expense_amount.value = entry.expense_amount;
      }
      entryDialog.querySelector('[data-brew-entry-kicker]').textContent = entry.source_key ? 'EDIT MIGRATED ENTRY' : 'EDIT LEDGER ENTRY';
      entryDialog.querySelector('[data-brew-entry-title]').textContent = 'Correct this entry';
      entryDialog.querySelector('[data-brew-entry-submit]').textContent = 'Save correction';
      // Imported entries already have their workbook contribution state. Keep
      // a correction from allocating that credit into the tracker twice.
      if (entry.source_key) entryForm.elements.allocate.checked = false;
    }
    if (contributionCell) {
      entryForm.elements.member_id.value = contributionCell.dataset.memberId;
      entryForm.elements.allocation_start_period.value = contributionCell.dataset.period;
      entryForm.elements.description.value = `${contributionCell.dataset.memberName} contribution`;
      const remaining = Number(contributionCell.dataset.due || 0) - Number(contributionCell.dataset.paid || 0);
      entryForm.elements.amount.value = Math.max(0, remaining).toFixed(2);
      setScenario('cash_contribution');
    }
    refreshEntryEffects();
    hub.showDialog(entryDialog);
    window.setTimeout(() => (entryForm.elements.amount || entryForm.elements.description).focus(), 40);
  }


  entryForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = entryForm.querySelector('[type="submit"]');
    if (submit.disabled) return;
    submit.disabled = true;
    window.clearTimeout(receiptCheckTimer);
    if (manualReceipt && !await checkReceiptNumber()) {
      submit.disabled = false;
      receiptInput.reportValidity();
      return;
    }
    const values = Object.fromEntries(new FormData(entryForm).entries());
    const entryId = Number(values.entry_id || 0);
    const payload = {
      scenario: values.scenario,
      occurred_at: values.occurred_at,
      member_id: values.member_id || null,
      person_name: values.person_name,
      amount: Number(values.amount || 0),
      purchase_amount: Number(values.purchase_amount || 0),
      cash_amount: Number(values.cash_amount || 0),
      cash_delta: Number(values.cash_delta || 0),
      contribution_credit: Number(values.contribution_credit || 0),
      expense_amount: Number(values.expense_amount || 0),
      description: values.description,
      category: values.category,
      payment_method: values.payment_method,
      vendor: values.vendor,
      receipt_reference: manualReceipt ? values.receipt_reference : null,
      receipt_mode: manualReceipt ? 'manual' : entryId ? 'keep' : 'automatic',
      notes: values.notes,
      allocate: entryForm.elements.allocate.checked,
      allocation_start_period: values.allocation_start_period,
      items: itemScenarios.has(values.scenario) ? entryItemsPayload() : [],
    };
    try {
      await hub.api(entryId ? `/api/brew-fund/entries/${entryId}` : '/api/brew-fund/entries', { method: 'POST', body: payload });
      hub.toast(entryId ? 'Entry corrected' : 'Brew Fund updated', entryId ? 'The audited ledger now uses the corrected effects.' : 'The ledger, balance and contribution tracker have been updated.');
      reloadRecordMonth(values.occurred_at);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Entry not saved', error.message, 'error', 5500);
    }
  });

  const countDialog = document.querySelector('[data-brew-count-dialog]');
  const countForm = countDialog?.querySelector('[data-brew-count-form]');
  const denominationInputs = [...(countDialog?.querySelectorAll('[data-denomination]') || [])];
  const useLastCount = countDialog?.querySelector('[data-brew-use-last-count]');
  const lastCountAction = useLastCount?.querySelector('[data-brew-last-count-action]');
  function refreshCount() {
    const total = denominationInputs.reduce((sum, input) => sum + (Number(input.value || 0) * Number(input.dataset.value || 0)), 0);
    const editing = checks.get(Number(countForm?.elements.check_id?.value || 0));
    const expected = Number(editing?.expected_amount ?? state.stats?.current_balance ?? 0);
    countDialog.querySelector('[data-brew-count-total]').textContent = money(total);
    countDialog.querySelector('[data-brew-count-expected]').textContent = money(expected);
    const variance = countDialog.querySelector('[data-brew-count-variance]');
    variance.textContent = signedMoney(total - expected);
    variance.classList.toggle('negative', total - expected < 0);
  }
  denominationInputs.forEach((input) => input.addEventListener('input', refreshCount));
  useLastCount?.addEventListener('click', () => {
    const counts = state.latest_check?.counts || {};
    denominationInputs.forEach((input) => {
      input.value = Number(counts[input.dataset.denomination] || 0);
    });
    useLastCount.classList.add('loaded');
    if (lastCountAction) lastCountAction.textContent = 'Loaded ✓';
    refreshCount();
    denominationInputs[0]?.focus();
  });
  function openCount(check = null) {
    if (!countForm || !countDialog) return;
    countForm?.reset();
    countForm.elements.check_id.value = check?.id || '';
    countForm.elements.occurred_at.value = localDateTime(check?.occurred_at || new Date());
    countForm.elements.notes.value = check?.notes || '';
    denominationInputs.forEach((input) => {
      input.value = Number(check?.counts?.[input.dataset.denomination] || 0);
    });
    useLastCount?.classList.remove('loaded');
    if (useLastCount) useLastCount.hidden = Boolean(check);
    if (lastCountAction) lastCountAction.textContent = 'Use data →';
    countDialog.querySelector('[data-brew-count-kicker]').textContent = check ? 'EDIT PHYSICAL RECONCILIATION' : 'PHYSICAL RECONCILIATION';
    countDialog.querySelector('[data-brew-count-title]').textContent = check ? 'Correct this tin count' : 'Count the tin';
    countDialog.querySelector('[data-brew-count-description]').textContent = check
      ? 'Update the date, note or denomination quantities. The correction is added to the audit trail.'
      : 'Enter how many of each note and coin are present. The total and variance update immediately.';
    countDialog.querySelector('[data-brew-count-edit-note]').hidden = !check?.verified;
    countDialog.querySelector('[data-brew-count-submit]').textContent = check ? 'Save corrected count' : 'Save physical count';
    refreshCount();
    hub.showDialog(countDialog);
  }
  editCheckButton?.addEventListener('click', () => {
    const check = checks.get(activeCheckId);
    if (!check || check.status !== 'active') return;
    hub.closeDialog(checkDetailDialog);
    openCount(check);
  });
  countForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = countForm.querySelector('[type="submit"]');
    const counts = Object.fromEntries(denominationInputs.map((input) => [input.dataset.denomination, Number(input.value || 0)]));
    const checkId = Number(countForm.elements.check_id.value || 0);
    submit.disabled = true;
    try {
      await hub.api(checkId ? `/api/brew-fund/checks/${checkId}` : '/api/brew-fund/checks', {
        method: 'POST',
        body: { occurred_at: countForm.elements.occurred_at.value, counts, notes: countForm.elements.notes.value },
      });
      hub.toast(checkId ? 'Tin count corrected' : 'Tin reconciled', checkId
        ? 'The edited figures are saved in the audit trail and require fresh verification.'
        : 'The physical count is now the latest cash anchor.');
      reloadRecordMonth(countForm.elements.occurred_at.value);
    } catch (error) {
      submit.disabled = false;
      hub.toast('Count not saved', error.message, 'error', 5500);
    }
  });

  const memberDialog = document.querySelector('[data-brew-member-dialog]');
  const memberForm = memberDialog?.querySelector('[data-brew-member-form]');
  const memberPicker = memberDialog?.querySelector('[data-brew-member-picker]');
  const memberFields = memberDialog?.querySelector('[data-brew-member-fields]');
  const memberBack = memberDialog?.querySelector('[data-brew-member-back]');
  const memberSave = memberDialog?.querySelector('[data-brew-member-save]');
  function showMemberPicker() {
    if (!memberPicker || !memberFields) return;
    memberPicker.hidden = false;
    memberFields.hidden = true;
    memberBack.hidden = true;
    memberSave.hidden = true;
    memberDialog.querySelector('[data-brew-member-title]').textContent = 'Manage fund members';
  }
  function editMember(member = null) {
    if (!memberForm || !memberPicker || !memberFields) return;
    memberForm.reset();
    memberForm.elements.member_id.value = member?.id || '';
    memberForm.elements.user_id.value = member?.user_id || '';
    memberForm.elements.display_name.value = member?.display_name || '';
    memberForm.elements.monthly_due.value = Number(member?.monthly_due || 3).toFixed(2);
    memberForm.elements.start_period.value = member?.start_period?.slice(0, 7) || '';
    memberForm.elements.end_period.value = member?.end_period?.slice(0, 7) || '';
    memberForm.elements.notes.value = member?.notes || '';
    memberForm.elements.active.checked = member ? Boolean(member.active) : true;
    memberPicker.hidden = true;
    memberFields.hidden = false;
    memberBack.hidden = false;
    memberSave.hidden = false;
    memberDialog.querySelector('[data-brew-member-title]').textContent = member ? `Edit ${member.display_name}` : 'Add a fund member';
  }
  memberDialog?.addEventListener('click', (event) => {
    const choice = event.target.closest('[data-brew-member-choice]');
    if (choice) editMember(members.get(Number(choice.dataset.brewMemberChoice)) || null);
    if (event.target.closest('[data-brew-new-member]')) editMember();
  });
  memberBack?.addEventListener('click', showMemberPicker);
  memberForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const values = Object.fromEntries(new FormData(memberForm).entries());
    const memberId = Number(values.member_id || 0);
    memberSave.disabled = true;
    try {
      await hub.api(memberId ? `/api/brew-fund/members/${memberId}` : '/api/brew-fund/members', {
        method: 'POST',
        body: {
          user_id: values.user_id || null,
          display_name: values.display_name,
          monthly_due: Number(values.monthly_due || 0),
          start_period: values.start_period,
          end_period: values.end_period,
          notes: values.notes,
          active: memberForm.elements.active.checked,
        },
      });
      hub.toast(memberId ? 'Member updated' : 'Member added', 'Contribution tracking has been refreshed.');
      reloadSoon();
    } catch (error) {
      memberSave.disabled = false;
      hub.toast('Member not saved', error.message, 'error', 5500);
    }
  });

  const contributionDialog = document.querySelector('[data-brew-contribution-dialog]');
  const contributionForm = contributionDialog?.querySelector('[data-brew-contribution-form]');
  let selectedContributionCell = null;
  function refreshContributionFields() {
    if (!contributionForm) return;
    contributionForm.querySelector('[data-brew-partial-field]').hidden = contributionForm.elements.status.value !== 'partial';
  }
  contributionForm?.elements.status.addEventListener('change', refreshContributionFields);
  function openContributionCell(cell, event) {
    if (event.shiftKey) {
      openEntry(null, cell);
      return;
    }
    selectedContributionCell = cell;
    contributionForm.reset();
    contributionForm.elements.member_id.value = cell.dataset.memberId;
    contributionForm.elements.period.value = cell.dataset.period;
    contributionForm.elements.status.value = ['paid', 'partial', 'exempt'].includes(cell.dataset.status) ? cell.dataset.status : 'due';
    contributionForm.elements.amount_due.value = Number(cell.dataset.due || 3).toFixed(2);
    contributionForm.elements.amount_paid.value = Number(cell.dataset.paid || 0).toFixed(2);
    contributionForm.elements.paid_at.value = cell.dataset.paidAt || '';
    contributionForm.elements.notes.value = cell.dataset.notes || '';
    contributionDialog.querySelector('[data-brew-contribution-title]').textContent = `${cell.dataset.memberName} · ${cell.dataset.period}`;
    refreshContributionFields();
    hub.showDialog(contributionDialog);
  }
  contributionDialog?.querySelector('[data-brew-contribution-entry]')?.addEventListener('click', () => {
    const cell = selectedContributionCell;
    contributionDialog.close();
    if (cell) openEntry(null, cell);
  });
  contributionForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = contributionForm.querySelector('[type="submit"]');
    const values = Object.fromEntries(new FormData(contributionForm).entries());
    submit.disabled = true;
    try {
      await hub.api('/api/brew-fund/contributions', {
        method: 'POST',
        body: {
          member_id: Number(values.member_id), period: values.period, status: values.status,
          amount_due: Number(values.amount_due || 0), amount_paid: Number(values.amount_paid || 0),
          paid_at: values.paid_at, notes: values.notes,
        },
      });
      hub.toast('Contribution tracker updated', 'No cash movement was created.');
      reloadSoon();
    } catch (error) {
      submit.disabled = false;
      hub.toast('Tracker not updated', error.message, 'error', 5500);
    }
  });

  const voidDialog = document.querySelector('[data-brew-void-dialog]');
  const voidForm = voidDialog?.querySelector('[data-brew-void-form]');
  function openVoid(type, id) {
    if (!voidForm) return;
    voidForm.reset();
    voidForm.elements.target_type.value = type;
    voidForm.elements.target_id.value = id;
    voidDialog.querySelector('[data-brew-void-title]').textContent = type === 'check' ? 'Void this tin check?' : 'Void this ledger entry?';
    hub.showDialog(voidDialog);
    window.setTimeout(() => voidForm.elements.reason.focus(), 40);
  }
  root.addEventListener('click', (event) => {
    if (event.target.closest('[data-brew-add-entry]')) return openEntry();
    if (event.target.closest('[data-brew-members]')) {
      showMemberPicker();
      return hub.showDialog(memberDialog);
    }
    const viewCheck = event.target.closest('[data-brew-view-check]');
    if (viewCheck) return openCheckDetail(viewCheck.dataset.brewViewCheck);
    const editEntry = event.target.closest('[data-brew-edit-entry]');
    if (editEntry) return openEntry(entries.get(Number(editEntry.dataset.brewEditEntry)) || null);
    const count = event.target.closest('[data-brew-count]');
    if (count) return openCount();
    const editMemberButton = event.target.closest('[data-brew-edit-member]');
    if (editMemberButton) {
      editMember(members.get(Number(editMemberButton.dataset.brewEditMember)) || null);
      return hub.showDialog(memberDialog);
    }
    const contribution = event.target.closest('[data-brew-contribution]');
    if (contribution) return openContributionCell(contribution, event);
    const voidEntry = event.target.closest('[data-brew-void-entry]');
    if (voidEntry) return openVoid('entry', voidEntry.dataset.brewVoidEntry);
    const voidCheck = event.target.closest('[data-brew-void-check]');
    if (voidCheck) return openVoid('check', voidCheck.dataset.brewVoidCheck);
    if (event.target.closest('[data-brew-assign]')) hub.showDialog(managerDialog);
  });
  voidForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = voidForm.querySelector('[type="submit"]');
    const type = voidForm.elements.target_type.value;
    const id = voidForm.elements.target_id.value;
    submit.disabled = true;
    try {
      await hub.api(`/api/brew-fund/${type === 'check' ? 'checks' : 'entries'}/${id}/void`, {
        method: 'POST', body: { reason: voidForm.elements.reason.value },
      });
      hub.toast('Record voided', 'It no longer affects the fund, and remains in the audit history.');
      reloadSoon();
    } catch (error) {
      submit.disabled = false;
      hub.toast('Record not voided', error.message, 'error', 5500);
    }
  });

  const managerDialog = document.querySelector('[data-brew-manager-dialog]');
  const managerForm = managerDialog?.querySelector('[data-brew-manager-form]');
  managerForm?.addEventListener('submit', async (event) => {
    event.preventDefault();
    const submit = managerForm.querySelector('[type="submit"]');
    submit.disabled = true;
    try {
      await hub.api('/api/brew-fund/manager', {
        method: 'POST', body: { manager_user_id: Number(managerForm.elements.manager_user_id.value) },
      });
      hub.toast('Brew Fund manager assigned', 'The single write key has moved to the selected account.');
      reloadSoon();
    } catch (error) {
      submit.disabled = false;
      hub.toast('Manager not changed', error.message, 'error', 5500);
    }
  });

})();
