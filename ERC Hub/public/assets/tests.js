(() => {
  'use strict';
  const hub = window.ERCHub;
  if (!hub) return;

  const root = document.querySelector('[data-live-module="tests"]');
  root?.addEventListener('click', async (event) => {
      const button = event.target.closest('[data-start-assignment]');
      if (!button) return;
      const card = button.closest('.assignment-card');
      const title = card?.querySelector('h3')?.textContent || 'this test';
      const confirmed = await hub.confirm({
        title: `Start ${title}?`,
        message: 'The server timer begins immediately. Close other tabs and make sure you can finish without interruption.',
        confirmLabel: 'Start timed attempt',
      });
      if (!confirmed) return;
      const original = button.innerHTML;
      button.disabled = true;
      button.textContent = 'Starting…';
      try {
        const response = await hub.api(`/api/tests/assignments/${button.dataset.startAssignment}/start`, {
          method: 'POST', body: {},
        });
        window.location.assign(hub.url(`/tests/attempt/${response.attempt_id}`));
      } catch (error) {
        hub.toast('Could not start test', error.message, 'error', 5000);
        button.disabled = false;
        button.innerHTML = original;
      }
  });
})();
