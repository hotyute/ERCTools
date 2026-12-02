(() => {
  'use strict';

  // This is deliberately tab-scoped. Unsubmitted work must never be copied to
  // another browser tab, another account, or a server-side session.
  const key = 'erc-hub:idle-workspace:v1';
  const maxAge = 12 * 60 * 60 * 1000;
  const userId = Number(document.body.dataset.userId || 0);
  const isLogin = document.body.classList.contains('login-body');
  const hooks = new Map();
  const dialogOpeners = new WeakMap();
  const scrollTargets = new Set();
  let lastActivator = null;
  let captureTimer = 0;
  let restoring = false;
  let stopped = document.body.dataset.sessionEnding === '1';
  if (stopped) clear();

  function read() {
    try {
      const value = JSON.parse(sessionStorage.getItem(key) || 'null');
      if (!value || value.version !== 1 || Date.now() - Number(value.savedAt || 0) > maxAge) return null;
      return value;
    } catch { return null; }
  }

  function clear() {
    try { sessionStorage.removeItem(key); } catch { /* Storage may be disabled. */ }
  }

  function pathFor(element) {
    if (!(element instanceof Element)) return '';
    if (element.id) return `#${CSS.escape(element.id)}`;
    for (const attribute of element.attributes) {
      if (!attribute.name.startsWith('data-') || /(?:revision|search|scroll|state|site-edit)/.test(attribute.name)) continue;
      const selector = `[${attribute.name}${attribute.value ? `=${CSS.escape(attribute.value)}` : ''}]`;
      try { if (document.querySelectorAll(selector).length === 1) return selector; } catch { /* Use a structural path. */ }
    }
    const parts = [];
    for (let node = element; node && node !== document.body; node = node.parentElement) {
      const siblings = [...(node.parentElement?.children || [])].filter((item) => item.tagName === node.tagName);
      parts.unshift(`${node.tagName.toLowerCase()}:nth-of-type(${siblings.indexOf(node) + 1})`);
    }
    return `body > ${parts.join(' > ')}`;
  }

  function find(path) {
    if (!path) return null;
    try { return document.querySelector(path); } catch { return null; }
  }

  function safeControl(control) {
    if (control.closest('[data-recovery-ignore], [data-confirm-dialog], .login-form')) return false;
    if (control instanceof HTMLInputElement && ['password', 'file'].includes(control.type)) return false;
    const name = String(control.name || control.id || '').toLowerCase();
    const autocomplete = String(control.autocomplete || '').toLowerCase();
    return !/(csrf|password|passwd|secret|token|otp|one.time|verification|card.number|cvv)/i.test(name)
      && !/(one-time-code|current-password|new-password|cc-)/.test(autocomplete);
  }

  function controlValue(control) {
    if (control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)) return control.checked;
    if (control instanceof HTMLSelectElement && control.multiple) return [...control.selectedOptions].map((option) => option.value);
    return String(control.value || '').slice(0, 100000);
  }

  function controlsIn(container) {
    return [...container.querySelectorAll('input, textarea, select')].filter(safeControl);
  }

  function captureFields() {
    // A timed-out test must resume through its own integrity gate, not by
    // injecting locally saved answers into a fresh attempt page.
    if (/^\/tests\/attempt\/\d+/.test(location.pathname)) return { forms: [], loose: [], editables: [] };
    const forms = [...document.forms].filter((form) => !form.matches('.login-form, [action$="/logout"], [data-appraisal-form]'));
    const saved = [];
    forms.forEach((form) => {
      const fields = controlsIn(form);
      if (!fields.length) return;
      saved.push({ form: pathFor(form), controls: fields.map((control) => ({
        name: control.name || '', type: control.type || '', value: controlValue(control),
      })) });
    });
    const loose = [...document.querySelectorAll('input, textarea, select')]
      .filter((control) => !control.closest('form') && safeControl(control)
        && (control instanceof HTMLSelectElement || ['text', 'search', 'date'].includes(control.type)))
      .map((control) => ({ path: pathFor(control), value: controlValue(control), name: control.name || '', type: control.type || '' }));
    const editables = [...document.querySelectorAll('[contenteditable="true"]')]
      .filter(safeControl)
      .map((element) => ({ path: pathFor(element), html: element.innerHTML.slice(0, 150000) }));
    return { forms: saved, loose, editables };
  }

  function safeEditableHtml(html) {
    const template = document.createElement('template');
    template.innerHTML = String(html || '');
    const allowed = new Set(['P', 'DIV', 'BR', 'STRONG', 'B', 'EM', 'I', 'U', 'UL', 'OL', 'LI', 'H3', 'H4', 'BLOCKQUOTE', 'A', 'SPAN', 'FONT']);
    const discard = new Set(['SCRIPT', 'STYLE', 'IFRAME', 'OBJECT', 'EMBED', 'SVG', 'MATH', 'TEMPLATE']);
    const clean = (parent) => {
      [...parent.childNodes].forEach((node) => {
        if (node.nodeType === Node.TEXT_NODE) return;
        if (!(node instanceof Element)) { node.remove(); return; }
        if (discard.has(node.tagName)) { node.remove(); return; }
        if (!allowed.has(node.tagName)) {
          clean(node);
          node.replaceWith(...node.childNodes);
          return;
        }
        const href = node.getAttribute('href') || '';
        const style = node.getAttribute('style') || '';
        const align = (node.getAttribute('align') || '').toLowerCase();
        const colour = node.getAttribute('color') || '';
        const size = node.getAttribute('size') || '';
        [...node.attributes].forEach((attribute) => node.removeAttribute(attribute.name));
        const safeStyle = new Map();
        `${style};${['left', 'center', 'right'].includes(align) ? `text-align:${align}` : ''}`.split(';').forEach((declaration) => {
          const [rawProperty, rawValue] = declaration.split(':', 2);
          const property = String(rawProperty || '').trim().toLowerCase();
          const value = String(rawValue || '').trim().toLowerCase();
          if (property === 'color' && /^#[0-9a-f]{6}$/.test(value)) safeStyle.set('color', value);
          if (property === 'text-align' && ['left', 'center', 'right'].includes(value)) safeStyle.set('text-align', value);
          if (property === 'font-weight' && ['bold', '700', '800'].includes(value)) safeStyle.set('font-weight', 'bold');
          if (property === 'font-style' && value === 'italic') safeStyle.set('font-style', value);
          if (['text-decoration', 'text-decoration-line'].includes(property) && value === 'underline') safeStyle.set('text-decoration', value);
          if (property === 'font-size' && /^(1[2-9]|2[0-4])px$/.test(value)) safeStyle.set('font-size', value);
        });
        if (['P', 'DIV', 'H3', 'H4', 'BLOCKQUOTE', 'LI', 'SPAN'].includes(node.tagName) && safeStyle.size) {
          node.setAttribute('style', [...safeStyle].map(([property, value]) => `${property}:${value}`).join(';'));
        }
        if (node.tagName === 'A' && /^(https?:\/\/|mailto:)/i.test(href)) {
          node.setAttribute('href', href);
          node.setAttribute('rel', 'noopener noreferrer');
          if (/^https?:\/\//i.test(href)) node.setAttribute('target', '_blank');
        }
        if (node.tagName === 'FONT' && /^#[0-9a-f]{6}$/i.test(colour)) node.setAttribute('color', colour);
        if (node.tagName === 'FONT' && ['2', '3', '4', '5'].includes(size)) node.setAttribute('size', size);
        clean(node);
      });
    };
    clean(template.content);
    return template.innerHTML;
  }

  function restoreValue(control, saved) {
    if (!control || !safeControl(control) || (control.name || '') !== saved.name) return;
    if (control instanceof HTMLInputElement && ['checkbox', 'radio'].includes(control.type)) {
      control.checked = Boolean(saved.value);
    } else if (control instanceof HTMLSelectElement && control.multiple && Array.isArray(saved.value)) {
      const values = new Set(saved.value);
      [...control.options].forEach((option) => { option.selected = values.has(option.value); });
    } else if (typeof saved.value === 'string') {
      control.value = saved.value;
    }
  }

  function restoreFields(fields) {
    (fields?.forms || []).forEach((savedForm) => {
      const form = find(savedForm.form);
      if (!(form instanceof HTMLFormElement)) return;
      const controls = controlsIn(form);
      savedForm.controls.forEach((saved, index) => restoreValue(controls[index], saved));
    });
    (fields?.loose || []).forEach((saved) => restoreValue(find(saved.path), saved));
    (fields?.editables || []).forEach((saved) => {
      const element = find(saved.path);
      if (!(element instanceof HTMLElement) || !element.isContentEditable || !safeControl(element)) return;
      element.innerHTML = safeEditableHtml(saved.html);
      element.dispatchEvent(new Event('input', { bubbles: true }));
    });
    // Search boxes are the only loose fields whose input event is replayed:
    // change events elsewhere can submit a form or mutate server state.
    (fields?.loose || []).forEach((saved) => {
      const control = find(saved.path);
      if (control instanceof HTMLInputElement && control.type === 'search') {
        control.dispatchEvent(new Event('input', { bubbles: true }));
      }
    });
  }

  function captureScroll() {
    const elements = [...new Set([...scrollTargets, ...document.querySelectorAll('dialog[open], dialog[open] .dialog-body, .main-area, .main-nav, .sidebar')])]
      .filter((element) => element.isConnected && (element.scrollTop > 0 || element.scrollLeft > 0)
        && (element.scrollHeight > element.clientHeight + 2 || element.scrollWidth > element.clientWidth + 2))
      .slice(0, 35)
      .map((element) => ({ path: pathFor(element), top: element.scrollTop, left: element.scrollLeft }));
    return { x: window.scrollX, y: window.scrollY, elements };
  }

  function restoreScroll(scroll) {
    if (!scroll) return;
    (scroll.elements || []).forEach((saved) => {
      const element = find(saved.path);
      if (element) { element.scrollTop = saved.top || 0; element.scrollLeft = saved.left || 0; }
    });
    window.scrollTo(scroll.x || 0, scroll.y || 0);
  }

  function captureUi() {
    return {
      details: [...document.querySelectorAll('details[open]')].map(pathFor),
      navigation: [...document.querySelectorAll('[data-nav-submenu-toggle][aria-expanded="true"]')].map(pathFor),
    };
  }

  function restoreUi(ui) {
    (ui?.details || []).forEach((path) => {
      const detail = find(path);
      if (detail instanceof HTMLDetailsElement) detail.open = true;
    });
    (ui?.navigation || []).forEach((path) => {
      const toggle = find(path);
      if (toggle instanceof HTMLElement && toggle.getAttribute('aria-expanded') !== 'true') toggle.click();
    });
  }

  function capture() {
    if (!userId || restoring || stopped || read()?.pending) return;
    const modules = {};
    hooks.forEach((hook, name) => {
      try { modules[name] = hook.capture?.() ?? null; } catch { /* A module must not stop sign-out. */ }
    });
    const dialogs = [...document.querySelectorAll('dialog[open]')]
      .filter((dialog) => !dialog.matches('[data-confirm-dialog]'))
      .map((dialog) => ({
        path: pathFor(dialog), opener: dialogOpeners.get(dialog) || '',
      }));
    const snapshot = {
      version: 1, userId, savedAt: Date.now(), pending: false,
      url: `${location.pathname}${location.search}${location.hash}`,
      fields: captureFields(), dialogs, scroll: captureScroll(), ui: captureUi(), modules,
    };
    try { sessionStorage.setItem(key, JSON.stringify(snapshot)); }
    catch { /* Limited browser storage cannot be relied on for persistence. */ }
  }

  function scheduleCapture() {
    if (!userId || restoring || stopped) return;
    window.clearTimeout(captureTimer);
    captureTimer = window.setTimeout(capture, 350);
  }

  function prepareForTimeout() {
    if (!userId) return;
    window.clearTimeout(captureTimer);
    capture();
    const saved = read();
    if (!saved || saved.userId !== userId) return;
    saved.pending = true;
    try { sessionStorage.setItem(key, JSON.stringify(saved)); } catch { /* Best effort. */ }
  }

  function discardForSignOut() {
    stopped = true;
    document.body.dataset.sessionEnding = '1';
    window.clearTimeout(captureTimer);
    clear();
  }

  function dialogOpened(dialog) {
    if (lastActivator && Date.now() - lastActivator.at < 4000) {
      dialogOpeners.set(dialog, lastActivator.path);
    }
    scheduleCapture();
  }

  async function reopenDialogs(dialogs) {
    for (const saved of dialogs || []) {
      const dialog = find(saved.path);
      if (!(dialog instanceof HTMLDialogElement) || dialog.open) continue;
      const opener = find(saved.opener);
      if (opener instanceof HTMLElement && !opener.closest('dialog:not([open])')) opener.click();
      for (let attempt = 0; attempt < 20 && !dialog.open; attempt += 1) {
        await new Promise((resolve) => window.setTimeout(resolve, 100));
      }
      // A missing or changed opener is safer than showing an edit form with
      // uninitialised module state and accidentally creating another record.
    }
  }

  async function restore(snapshot) {
    restoring = true;
    try {
      restoreUi(snapshot.ui);
      for (const [name, hook] of hooks) {
        if (snapshot.modules?.[name] == null) continue;
        try { await hook.restore?.(snapshot.modules[name]); }
        catch { /* Other forms can still be recovered. */ }
      }
      await reopenDialogs(snapshot.dialogs);
      for (const [name, hook] of hooks) {
        if (snapshot.modules?.[name] == null) continue;
        try { await hook.afterDialogs?.(snapshot.modules[name]); }
        catch { /* Continue restoring the remaining fields. */ }
      }
      restoreFields(snapshot.fields);
      for (const [name, hook] of hooks) {
        if (snapshot.modules?.[name] == null) continue;
        try { await hook.afterFields?.(snapshot.modules[name]); }
        catch { /* Continue restoring the remaining workspace. */ }
      }
      window.requestAnimationFrame(() => window.requestAnimationFrame(() => restoreScroll(snapshot.scroll)));
      clear();
      window.ERCHub?.toast('Workspace restored', 'Your unsaved work from before sign-out is back in this tab.', 'success', 5500);
    } finally {
      restoring = false;
      window.setTimeout(capture, 1000);
    }
  }

  function register(name, hook) { hooks.set(name, hook); }

  window.ERCHubRecovery = { capture, scheduleCapture, prepareForTimeout, discardForSignOut, dialogOpened, register, clear };

  if (isLogin) {
    if (new URLSearchParams(location.search).get('session') === 'inactive') {
      const saved = read();
      if (saved) {
        saved.pending = true;
        try { sessionStorage.setItem(key, JSON.stringify(saved)); } catch { /* Best effort. */ }
      }
    }
    if (read()?.pending) {
      const hint = document.createElement('p');
      hint.className = 'login-help';
      hint.textContent = 'Your unfinished work is saved in this tab. Sign in with the same account to pick up where you left off.';
      document.querySelector('.login-help')?.before(hint);
    }
    return;
  }

  if (!userId || stopped) return;
  document.addEventListener('click', (event) => {
    const target = event.target.closest('button, a, [role="button"]');
    if (target) lastActivator = { path: pathFor(target), at: Date.now() };
    scheduleCapture();
  }, true);
  ['input', 'change', 'submit'].forEach((name) => document.addEventListener(name, scheduleCapture, true));
  document.addEventListener('scroll', (event) => {
    if (event.target instanceof Element) scrollTargets.add(event.target);
    scheduleCapture();
  }, { passive: true, capture: true });
  window.addEventListener('pagehide', capture);
  document.querySelectorAll('form[action$="/logout"]').forEach((form) => form.addEventListener('submit', discardForSignOut, true));

  const saved = read();
  if (saved?.pending) {
    if (saved.userId !== userId || !saved.url?.startsWith('/') || saved.url.startsWith('//') || saved.url.startsWith('/login')) {
      clear();
    } else if (`${location.pathname}${location.search}${location.hash}` !== saved.url) {
      stopped = true;
      location.replace(saved.url);
    } else {
      window.addEventListener('load', () => window.setTimeout(() => restore(saved), 80), { once: true });
    }
  } else {
    window.addEventListener('load', () => window.setTimeout(capture, 100), { once: true });
  }
})();
