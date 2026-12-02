(() => {
  'use strict';

  const hub = window.ERCHub;
  const form = document.querySelector('[data-ip-access-form]');
  if (!hub || !form) return;

  const { deny_unlisted: denyUnlisted, whitelist, blacklist } = form.elements;
  const mode = form.querySelector('[data-ip-access-mode]');
  const feedback = form.querySelector('[data-ip-access-feedback]');
  const saveButton = form.querySelector('button[type="submit"]');

  function updateMode() {
    mode.textContent = denyUnlisted.checked ? 'Deny All Unlisted IPs' : 'Allow All Unlisted IPs';
  }

  function showFeedback(message, failed = false) {
    feedback.textContent = message;
    feedback.classList.toggle('is-error', failed);
  }

  denyUnlisted.addEventListener('change', updateMode);
  form.addEventListener('input', () => showFeedback(''));
  form.querySelector('[data-ip-access-add-current]')?.addEventListener('click', () => {
    const ip = form.dataset.currentIp;
    const lines = whitelist.value.trim().split(/\r?\n/).map(line => line.trim()).filter(Boolean);
    if (!lines.includes(ip)) {
      whitelist.value = [...lines, ip].join('\n');
    }
    whitelist.focus();
    whitelist.setSelectionRange(whitelist.value.length, whitelist.value.length);
    showFeedback('');
  });

  form.addEventListener('submit', async event => {
    event.preventDefault();
    if (saveButton.disabled) return;

    const input = {
      revision: Number(form.dataset.revision),
      default: denyUnlisted.checked ? 'deny' : 'allow',
      whitelist: whitelist.value,
      blacklist: blacklist.value,
    };
    const controls = [...form.elements].filter(control => !control.disabled);
    controls.forEach(control => { control.disabled = true; });
    showFeedback('Saving IP access rules…');
    try {
      const { data } = await hub.api('/api/admin/site-admin/ip-access', { method: 'POST', body: input });
      form.dataset.revision = data.revision;
      denyUnlisted.checked = data.default === 'deny';
      whitelist.value = data.whitelist.join('\n');
      blacklist.value = data.blacklist.join('\n');
      updateMode();
      showFeedback('IP access rules saved.');
    } catch (error) {
      showFeedback(error.message || 'Could not save the IP access rules.', true);
    } finally {
      controls.forEach(control => { control.disabled = false; });
    }
  });
})();
