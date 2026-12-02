(() => {
  'use strict';
  const hub = window.ERCHub;
  const dialog = document.querySelector('[data-sick-leave-dialog]');
  if (!hub || !dialog) return;
  const body = dialog.querySelector('[data-sick-leave-body]');
  let sequence = 0;
  const node = (tag, className, text) => {
    const item = document.createElement(tag);
    item.className = className;
    if (text !== undefined) item.textContent = text;
    return item;
  };
  function render(data) {
    const summary = node('div', 'sick-leave-dialog-summary');
    summary.append(node('strong', '', `${data.used_days} ${data.used_days === 1 ? 'day' : 'days'} used`));
    if (data.scheduled_days) summary.append(node('span', 'badge warning', `${data.scheduled_days} scheduled`));
    body.replaceChildren(summary, node('p', 'sick-leave-period', data.label));
    if (!data.uses_renewal_date) body.append(node('p', 'muted', 'No renewal date is scheduled, so this total uses the calendar year.'));
    if (!data.entries.length) { body.append(node('p', 'empty-state', 'No counted sick days in this period.')); return; }
    const list = node('ul', 'sick-leave-day-list');
    data.entries.forEach(entry => {
      const item = node('li', '');
      const date = new Date(`${entry.date}T12:00:00`);
      const link = node('a', '', date.toLocaleDateString('en-GB', { weekday:'short', day:'numeric', month:'short', year:'numeric' }));
      link.href = hub.url(entry.rota_url);
      item.append(link, node('span', entry.scheduled ? 'badge warning' : 'badge', entry.scheduled ? 'Scheduled · 1 day' : 'Used · 1 day'));
      list.append(item);
    });
    body.append(list);
  }
  document.addEventListener('click', async event => {
    const button = event.target.closest('[data-sick-leave-user]');
    if (!button) return;
    const userId = Number(button.dataset.sickLeaveUser);
    if (!Number.isSafeInteger(userId) || userId < 1) return;
    const request = ++sequence;
    dialog.querySelector('[data-sick-leave-title]').textContent = button.dataset.sickLeaveName || 'Counted sick days';
    body.replaceChildren(node('p', 'dialog-loading', 'Loading sick leave…'));
    hub.showDialog(dialog);
    try {
      const response = await hub.api(`/api/leave/sick?user_id=${userId}`);
      if (request === sequence && dialog.open) render(response.data);
    } catch (error) {
      if (request === sequence && dialog.open) body.replaceChildren(node('p', 'danger-text', error.message));
    }
  });
  dialog.addEventListener('close', () => { sequence++; });
})();
