(() => {
  'use strict';

  if (!window.ERCHub) return;
  const hub = window.ERCHub;

  const preferencesForm = document.querySelector('[data-account-preferences-form]');
  if (preferencesForm) {
    const select = preferencesForm.elements.appraisal_font;
    const preview = preferencesForm.querySelector('[data-appraisal-font-preview]');
    const submit = preferencesForm.querySelector('[type="submit"]');
    let saving = false;
    select.addEventListener('change', () => { preview.dataset.appraisalFont = select.value; });
    preferencesForm.addEventListener('submit', async event => {
      event.preventDefault();
      if (saving || !preferencesForm.reportValidity()) return;
      const font = select.value;
      saving = true; select.disabled = submit.disabled = true;
      preferencesForm.setAttribute('aria-busy', 'true'); submit.textContent = 'Saving…';
      try {
        const response = await hub.api('/api/account/preferences', {method: 'POST', body: {appraisal_font: font}});
        select.value = response.data.appraisal_font;
        preview.dataset.appraisalFont = document.body.dataset.appraisalFont = select.value;
        hub.toast('Appraisals Font Saved', 'Your preference will be used whenever you open Appraisals.');
      } catch (error) {
        hub.toast('Could Not Save Preference', error.message, 'error', 5000);
      } finally {
        saving = false; select.disabled = submit.disabled = false;
        preferencesForm.setAttribute('aria-busy', 'false'); submit.textContent = 'Save Preference';
      }
    });
  }

  const passwordForm = document.querySelector('[data-account-password-form]');
  if (passwordForm) {
    let savingPassword = false;
    const current = passwordForm.elements.current_password;
    const password = passwordForm.elements.new_password;
    const confirmation = passwordForm.elements.password_confirmation;
    const submit = passwordForm.querySelector('[type="submit"]');
    const validateConfirmation = () => confirmation.setCustomValidity(confirmation.value && password.value !== confirmation.value ? 'The new passwords do not match.' : '');
    passwordForm.addEventListener('input', validateConfirmation);
    passwordForm.addEventListener('submit', async (event) => {
      event.preventDefault();
      if (savingPassword) return;
      validateConfirmation();
      if (!passwordForm.reportValidity()) return;
      const payload = { current_password: current.value, new_password: password.value, password_confirmation: confirmation.value };
      savingPassword = true; passwordForm.setAttribute('aria-busy', 'true');
      [current, password, confirmation, submit].forEach((control) => { control.disabled = true; });
      submit.textContent = 'Changing…';
      try {
        await hub.api('/api/account/password', { method: 'POST', body: payload });
        passwordForm.reset(); confirmation.setCustomValidity('');
        hub.toast('Password changed', 'Your new password works in ERC Hub and ERC Tools. Other Hub sessions will need to sign in again.');
      } catch (error) {
        current.value = '';
        hub.toast('Could not change password', error.message, 'error', 6000);
      } finally {
        savingPassword = false; passwordForm.setAttribute('aria-busy', 'false');
        [current, password, confirmation, submit].forEach((control) => { control.disabled = false; });
        submit.textContent = 'Change password';
      }
    });
  }

  document.querySelectorAll('[data-colour-profile]').forEach((form) => {
    const profile = form.dataset.colourProfile;
    const title = form.dataset.colourProfileTitle;
    const siteDefaults = form.dataset.colourScope === 'site';
    const inputs = [...form.querySelectorAll('input[type="color"]')];
    const inheritChoices = [...form.querySelectorAll('[data-colour-inherit]')];
    const save = form.querySelector('[data-colour-save]');
    const reset = form.querySelector('[data-colour-reset]');
    const saveLabel = save.textContent;
    let busy = false;

    const showValues = () => {
      for (const input of inputs) {
        form.querySelector(`[data-colour-value="${input.name}"]`).textContent = input.value.toUpperCase();
      }
      for (const swatch of form.querySelectorAll('[data-colour-swatch]')) {
        const colour = form.elements[swatch.dataset.colourSwatch].value;
        swatch.style.backgroundColor = colour;
        swatch.style.color = swatch.dataset.colourText
          ? form.elements[swatch.dataset.colourText].value
          : window.ERCHubRotaColours.inkFor(colour);
        if (swatch.dataset.colourTrim) swatch.style.borderLeft = `4px solid ${form.elements[swatch.dataset.colourTrim].value}`;
      }
      for (const swatch of form.querySelectorAll('[data-colour-button]')) {
        const colour = form.elements[swatch.dataset.colourButton].value;
        swatch.style.backgroundColor = colour;
        swatch.style.color = window.ERCHubRotaColours.inkFor(colour);
      }
      for (const choice of inheritChoices) form.elements[choice.dataset.colourInherit].disabled = busy || choice.checked;
      for (const swatch of form.querySelectorAll('[data-colour-header-swatch]')) {
        const field = swatch.dataset.colourHeaderSwatch;
        const input = form.elements[field];
        const inherited = form.querySelector(`[data-colour-inherit="${field}"]`).checked;
        swatch.style.backgroundColor = form.elements.green.value;
        swatch.style.color = inherited ? (input.dataset.colourHeaderDefault || form.elements.green_text.value) : input.value;
      }
    };

    const saveValues = async (payload) => {
      if (busy) return;
      busy = true;
      save.disabled = reset.disabled = true;
      inputs.forEach((input) => { input.disabled = true; });
      inheritChoices.forEach((input) => { input.disabled = true; });
      save.textContent = 'Saving…';
      try {
        const endpoint = siteDefaults ? `/api/admin/site-admin/colour-profiles/${profile}` : `/api/account/colour-profiles/${profile}`;
        const response = await hub.api(endpoint, { method: 'POST', body: payload });
        for (const input of inputs) input.value = response.data.colours[input.name] || '#60788A';
        for (const choice of inheritChoices) {
          const field = choice.dataset.colourInherit;
          choice.checked = siteDefaults ? response.data.colours[field] == null
            : response.data.overrides ? response.data.overrides[field] == null : response.data.colours[field] == null;
          if (!siteDefaults) form.elements[field].dataset.colourHeaderDefault = response.data.defaults?.[field] || '';
        }
        showValues();
        hub.toast(`${title} ${siteDefaults ? 'defaults' : 'colours'} saved`, siteDefaults
          ? 'Accounts using site defaults will see these colours next time they open the module. Personal overrides are unchanged.'
          : `Your personal colours will appear when you open ${title}.`);
      } catch (error) {
        hub.toast(`Could not save ${title} colours`, error.message, 'error', 5000);
      } finally {
        busy = false;
        save.disabled = reset.disabled = false;
        inputs.forEach((input) => { input.disabled = false; });
        inheritChoices.forEach((input) => { input.disabled = false; });
        showValues();
        save.textContent = saveLabel;
      }
    };

    form.addEventListener('input', showValues);
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const payload = Object.fromEntries(inputs.map((input) => [input.name, input.value]));
      for (const choice of inheritChoices) if (choice.checked) payload[choice.dataset.colourInherit] = null;
      saveValues(payload);
    });
    reset.addEventListener('click', () => saveValues({ reset: true }));
    showValues();
  });
})();
