(() => {
  'use strict';
  const hub = window.ERCHub;
  const root = document.querySelector('[data-live-module="leave"]');
  const dialog = document.querySelector('[data-leave-dialog]');
  const form = document.querySelector('[data-leave-form]');
  const periodList = form?.querySelector('[data-leave-period-list]');
  const periodTemplate = document.querySelector('[data-leave-period-template]');
  const addPeriodButton = form?.querySelector('[data-add-period]');
  const bankHolidayDialog = document.querySelector('[data-bank-holiday-dialog]');
  const bankHolidayForm = bankHolidayDialog?.querySelector('[data-bank-holiday-form]');
  const bankHolidayOptions = bankHolidayDialog?.querySelector('[data-bank-holiday-options]');
  const bankHolidaySummary = bankHolidayDialog?.querySelector('[data-bank-holiday-summary]');
  const advanceDialog = document.querySelector('[data-leave-advance-dialog]');
  const advanceForm = advanceDialog?.querySelector('[data-leave-advance-form]');
  if (!hub || !dialog || !form || !periodList || !periodTemplate || !addPeriodButton || !bankHolidayDialog || !bankHolidayForm || !bankHolidayOptions || !bankHolidaySummary) return;

  const maxPeriods = 12;
  const addDays = (value, amount) => {
    const parts = value.split('-').map(Number);
    if (parts.length !== 3 || parts.some((part) => !Number.isFinite(part))) return periodList.dataset.defaultDate;
    const date = new Date(Date.UTC(parts[0], parts[1] - 1, parts[2] + amount));
    return date.toISOString().slice(0, 10);
  };
  let periodEditor;
  const periods = () => periodEditor?.rows() || [...periodList.querySelectorAll('[data-leave-period]')];
  const refreshPeriods = (items = periods()) => {
    items.forEach((period, index) => {
      period.querySelector('[data-period-number]').textContent = String(index + 1);
      period.querySelector('[data-remove-period]').hidden = items.length === 1;
    });
    addPeriodButton.disabled = items.length >= maxPeriods;
    addPeriodButton.title = items.length >= maxPeriods ? 'A request can contain up to 12 date blocks.' : '';
  };
  const initialisePeriod = (period) => {
    const start = period.querySelector('[data-period-start]');
    const end = period.querySelector('[data-period-end]');
    const syncEnd = () => {
      end.min = start.value || start.min;
      if (start.value && (!end.value || end.value < start.value)) end.value = start.value;
    };
    start.addEventListener('change', syncEnd);
    syncEnd();
  };

  periods().forEach(initialisePeriod);
  periodEditor = hub.createLineEditor({
    container: periodList,
    selector: '[data-leave-period]',
    createRow: (value = {}) => {
      const period = periodTemplate.content.querySelector('[data-leave-period]').cloneNode(true);
      period.querySelector('[data-period-start]').value = value.start || '';
      period.querySelector('[data-period-end]').value = value.end || value.start || '';
      initialisePeriod(period);
      return period;
    },
    addButton: addPeriodButton,
    removeSelector: '[data-remove-period]',
    min: 1,
    max: maxPeriods,
    focusSelector: '[data-period-start]',
    newValue: () => {
      const previousEnd = periods().at(-1)?.querySelector('[data-period-end]')?.value || periodList.dataset.defaultDate;
      const start = addDays(previousEnd, 1);
      return { start, end: start };
    },
    onChange: refreshPeriods,
  });
  periodEditor.refresh();

  document.querySelector('[data-open-leave-request]')?.addEventListener('click', () => hub.showDialog(dialog));

  window.ERCHubRecovery?.register('leave-request', {
    capture: () => dialog.open ? { periodCount: periods().length } : null,
    afterDialogs: (saved) => {
      if (!dialog.open) return;
      const count = Math.min(maxPeriods, Math.max(1, Number(saved.periodCount) || 1));
      while (periods().length < count) addPeriodButton.click();
      while (periods().length > count) periods().at(-1).querySelector('[data-remove-period]')?.click();
    },
    afterFields: () => { if (dialog.open) refreshPeriods(); },
  });

  let bankHolidayResolver = null;
  let shiftPreview = null;
  const finishBankHolidayPrompt = (selection) => {
    const resolve = bankHolidayResolver;
    bankHolidayResolver = null;
    hub.closeDialog(bankHolidayDialog);
    resolve?.(selection);
  };
  const refreshBankHolidaySummary = () => {
    const selected = bankHolidayOptions.querySelectorAll('input:checked').length;
    const ordinary = Number(bankHolidayOptions.dataset.ordinaryDays || 0);
    const total = ordinary + selected;
    bankHolidaySummary.textContent = `${total} leave day${total === 1 ? '' : 's'} in this request${selected ? ` · ${selected} Bank Holiday${selected === 1 ? '' : 's'} booked` : ''}`;
    if (shiftPreview) {
      const booked = new Set([...bankHolidayOptions.querySelectorAll('input:checked')].map(input => input.value));
      bankHolidayDialog.querySelectorAll('[data-shift-preview-date]').forEach(row => {
        const day=shiftPreview.date_breakdown.find(day=>day.date===row.dataset.shiftPreviewDate),counted=day.is_working_day&&(!day.is_bank_holiday||booked.has(day.date));
        row.classList.toggle('excluded',!counted);
        row.querySelector('[data-shift-date-reason]').textContent=!day.is_working_day?day.reason:day.is_bank_holiday?(counted?'Bank Holiday — booked':'Bank Holiday — not booked'):'Counts as one leave day';
        row.querySelector('[data-shift-date-charge]').textContent=counted?'1 Day':'—';
      });
    }
  };
  const chooseBankHolidays = (holidays, ordinaryDays, preview = null) => new Promise((resolve) => {
    if (bankHolidayResolver) bankHolidayResolver(null);
    bankHolidayResolver = resolve;
    bankHolidayOptions.replaceChildren();
    bankHolidayOptions.dataset.ordinaryDays = String(ordinaryDays);
    shiftPreview=preview?.employee_shift?preview:null;
    const label=bankHolidayDialog.querySelector('[data-leave-shift-label]'),breakdown=bankHolidayDialog.querySelector('[data-leave-shift-breakdown]');
    if(label&&breakdown){
      label.hidden=!shiftPreview;breakdown.hidden=!shiftPreview;breakdown.replaceChildren();
      if(shiftPreview){const profile=shiftPreview.employee_shift;label.textContent=`${profile.label}${profile.minutes_per_shift?' · '+profile.minutes_per_shift/60+'h':''} · ${profile.code==='office'?'Monday–Friday':profile.code==='shift'?'Working Days on the Rota':'Existing Booking Rules'}`;
        shiftPreview.date_breakdown.forEach(day=>{const row=document.createElement('div');row.className='leave-shift-date';row.dataset.shiftPreviewDate=day.date;const date=document.createElement('time');date.dateTime=day.date;date.textContent=new Intl.DateTimeFormat('en-GB',{weekday:'short',day:'numeric',month:'short'}).format(new Date(`${day.date}T12:00:00`));const reason=document.createElement('span');reason.dataset.shiftDateReason='';const charge=document.createElement('small');charge.dataset.shiftDateCharge='';row.append(date,reason,charge);breakdown.append(row);});
      }
    }
    bankHolidayDialog.querySelector('#bank-holiday-dialog-title').textContent=shiftPreview?'Review Leave Dates':'Which Holidays Use Leave?';
    bankHolidayDialog.querySelector('.dialog-kicker').textContent=shiftPreview?'LEAVE CALCULATION':'BANK HOLIDAY CHECK';
    bankHolidayDialog.querySelector('.dialog-head p').textContent=shiftPreview?'Check which dates will be deducted before sending your request.':'Choose which company Bank Holidays use your leave.';
    bankHolidayDialog.querySelector('.bank-holiday-policy-note').hidden=holidays.length===0;
    holidays.forEach((holiday) => {
      const label = document.createElement('label');
      label.className = 'bank-holiday-booking-option';
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.value = holiday.date;
      input.checked = true;
      const marker = document.createElement('span');
      marker.className = 'bank-holiday-check-marker';
      marker.textContent = '✓';
      const copy = document.createElement('span');
      const title = document.createElement('strong');
      title.textContent = holiday.title;
      const detail = document.createElement('small');
      detail.textContent = `${holiday.label} · Book as one leave day`;
      copy.append(title, detail);
      label.append(input, marker, copy);
      bankHolidayOptions.append(label);
    });
    refreshBankHolidaySummary();
    hub.showDialog(bankHolidayDialog);
  });

  bankHolidayOptions.addEventListener('change', refreshBankHolidaySummary);
  bankHolidayForm.addEventListener('submit', (event) => {
    event.preventDefault();
    finishBankHolidayPrompt([...bankHolidayOptions.querySelectorAll('input:checked')].map((input) => input.value));
  });
  bankHolidayDialog.querySelectorAll('[data-bank-holiday-cancel]').forEach((button) => button.addEventListener('click', () => finishBankHolidayPrompt(null)));
  bankHolidayDialog.addEventListener('cancel', (event) => { event.preventDefault(); finishBankHolidayPrompt(null); });
  bankHolidayDialog.addEventListener('close', () => {
    if (!bankHolidayResolver) return;
    const resolve = bankHolidayResolver;
    bankHolidayResolver = null;
    resolve(null);
  });

  const leaveDays = new Intl.NumberFormat('en-GB', { maximumFractionDigits: 2 });
  const describeDays = (days) => `${leaveDays.format(days)} ${Number(days) === 1 ? 'day' : 'days'}`;
  const chooseAdvance = (allocation) => new Promise((resolve) => {
    advanceForm.reset();
    advanceDialog.returnValue = '';
    const { year, year_days: yearDays, next_year: nextYear, next_year_days: nextYearDays } = allocation;
    advanceForm.querySelector('[data-leave-advance-summary]').textContent =
      `${describeDays(yearDays)} from ${year} and ${describeDays(nextYearDays)} from ${nextYear}.`;
    advanceForm.querySelector('[data-leave-advance-regular]').textContent = `Use ${year} only · up to ${describeDays(allocation.year_available_days)} available`;
    advanceForm.querySelector('[data-leave-advance-option]').textContent = `Use ${nextYear} for the extra ${describeDays(nextYearDays)}`;
    const continueButton = advanceForm.querySelector('[type="submit"]');
    const updateChoice = () => { continueButton.disabled = advanceForm.elements.leave_allowance.value !== 'advance'; };
    updateChoice();
    advanceForm.addEventListener('change', updateChoice);
    advanceDialog.addEventListener('close', () => {
      advanceForm.removeEventListener('change', updateChoice);
      resolve(advanceDialog.returnValue === 'advance' && advanceForm.elements.leave_allowance.value === 'advance');
    }, { once: true });
    hub.showDialog(advanceDialog);
  });

  form.addEventListener('submit', async (event) => {
    event.preventDefault();
    const selectedPeriods = periods().map((period) => ({
      start_date: period.querySelector('[data-period-start]').value,
      end_date: period.querySelector('[data-period-end]').value,
    }));
    const sortedPeriods = [...selectedPeriods].sort((left, right) => left.start_date.localeCompare(right.start_date));
    const overlaps = sortedPeriods.some((period, index) => index > 0 && period.start_date <= sortedPeriods[index - 1].end_date);
    if (overlaps) {
      hub.toast('Date blocks overlap', 'Each day can appear only once in a leave request.', 'error', 5000);
      return;
    }

    const submit = form.querySelector('[type="submit"]');
    submit.disabled = true;
    submit.textContent = 'Checking dates…';
    try {
      const preview = await hub.api('/api/leave/preview', {
        method: 'POST',
        body: { periods: selectedPeriods },
      });
      let bankHolidayDates = [];
      if (preview.data.bank_holidays.length > 0 || preview.data.employee_shift) {
        const selection = await chooseBankHolidays(preview.data.bank_holidays, preview.data.ordinary_leave_days, preview.data);
        if (selection === null) return;
        bankHolidayDates = selection;
        if (preview.data.ordinary_leave_days + bankHolidayDates.length === 0) {
          hub.toast('No leave days selected', 'Choose at least one working day, or book one of the offered Bank Holidays.', 'error', 5000);
          return;
        }
      }
      let allocation = preview.data.allocation;
      if (bankHolidayDates.length) {
        const checked = await hub.api('/api/leave/preview', {
          method: 'POST',
          body: { periods: selectedPeriods, bank_holiday_dates: bankHolidayDates },
        });
        allocation = checked.data.allocation;
      }
      let advanceToken = null;
      if (allocation?.next_year_days > 0) {
        if (!allocation.can_use_next_year || !advanceForm) {
          const next = allocation.next_year_available_days === null
            ? ''
            : ` and ${describeDays(allocation.next_year_available_days)} in ${allocation.next_year}`;
          throw new Error(`This request needs ${describeDays(allocation.requested_days)}. You have ${describeDays(allocation.year_available_days)} available in ${allocation.year}${next}.`);
        }
        if (!await chooseAdvance(allocation)) return;
        advanceToken = allocation.token;
      }
      submit.textContent = 'Sending…';
      await hub.api('/api/leave', {
        method: 'POST',
        body: {
          periods: selectedPeriods,
          reason: form.elements.reason.value,
          bank_holiday_dates: bankHolidayDates,
          ...(preview.data.employee_shift ? { shift_revision: preview.data.employee_shift.revision } : {}),
          ...(preview.data.schedule_token ? { schedule_token: preview.data.schedule_token } : {}),
          ...(advanceToken ? { use_next_year: true, allocation_token: advanceToken } : {}),
        },
      });
      const holidayCopy = bankHolidayDates.length ? ` · ${bankHolidayDates.length} Bank Holiday${bankHolidayDates.length === 1 ? '' : 's'} booked` : '';
      hub.toast('Leave request sent', `${selectedPeriods.length} date block${selectedPeriods.length === 1 ? '' : 's'} submitted for one approval${holidayCopy}.`);
      hub.closeDialog(dialog);
      await window.ERCHubLive?.refresh();
    } catch (error) {
      hub.toast('Could not send request', error.message, 'error', 5500);
    } finally {
      submit.disabled = false;
      submit.textContent = 'Send request';
    }
  });

  async function withdrawRequest(button) {
      const confirmed = await hub.confirm({
        title: 'Withdraw this request?',
        message: 'Every pending date block will be released back into your available balance.',
        confirmLabel: 'Withdraw request',
        danger: true,
      });
      if (!confirmed) return;
      button.disabled = true;
      try {
        await hub.api(`/api/leave/${button.dataset.withdrawLeave}/withdraw`, { method: 'POST', body: {} });
        hub.toast('Request withdrawn', 'The reserved days are available again.');
        await window.ERCHubLive?.refresh();
      } catch (error) {
        button.disabled = false;
        hub.toast('Could not withdraw request', error.message, 'error');
      }
  }

  async function respondConditions(button) {
    const response = button.dataset.leaveConditionResponse;
    const accepting = response === 'accept';
    const confirmed = await hub.confirm({
      title: accepting ? 'Accept these leave conditions?' : 'Decline these leave conditions?',
      message: accepting
        ? 'Your leave balance will be deducted and any linked rota dates will change to Leave immediately.'
        : 'The request will be withdrawn and the reserved dates will be released.',
      confirmLabel: accepting ? 'Accept & approve leave' : 'Decline conditions',
      danger: !accepting,
    });
    if (!confirmed) return;
    button.disabled = true;
    try {
      await hub.api(`/api/leave/${button.dataset.requestId}/conditions`, { method: 'POST', body: { response } });
      hub.toast(accepting ? 'Conditions accepted' : 'Conditions declined', accepting ? 'Your balance and linked rota have been updated.' : 'The dates are available again.');
      await window.ERCHubLive?.refresh();
    } catch (error) {
      hub.toast('Could not save your response', error.message, 'error', 5000);
      button.disabled = false;
    }
  }

  root?.addEventListener('click', (event) => {
    const withdraw = event.target.closest('[data-withdraw-leave]');
    if (withdraw) return withdrawRequest(withdraw);
    const condition = event.target.closest('[data-leave-condition-response]');
    if (condition) respondConditions(condition);
  });
})();
