import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1' },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });

async function initialise(page, readOnly = false) {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://note-clear.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
  await page.goto(`https://note-clear.test/rota?month=${fixture.data.month}`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate((readOnly) => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    document.querySelector('#rotaApp').dataset.manageTeam = 'false';
    if (readOnly) document.querySelector('#rotaApp').dataset.canEdit = 'false';
    localStorage.setItem('erc-hub-rota-view', 'month');
    window.EventSource = class { addEventListener() {} close() {} };
  }, readOnly);
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(({ data }) => {
    window.__data = data; window.__mutations = []; window.__inputEvents = 0; window.__clearAnimations = [];
    document.querySelector('[data-entry-form] [name="note"]').addEventListener('input', () => window.__inputEvents++);
    const animate = Element.prototype.animate;
    Element.prototype.animate = function (...args) {
      if (this.matches('[data-clear-shift-note], .entry-note-field input')) window.__clearAnimations.push({ clear: this.matches('[data-clear-shift-note]'), args });
      return animate.apply(this, args);
    };
    window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path, options = {}) => {
      if (path.startsWith('/api/rota/month?')) return { data };
      if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
      if (path === '/api/rota/cell') {
        window.__mutations.push(options.body);
        const key = `${options.body.staff_id}:${options.body.date}`;
        const cell = { ...data.entries[key], ...options.body };
        data.entries[key] = cell;
        return { cell };
      }
      throw new Error(`Unexpected fixture API: ${path}`);
    } };
  }, fixture);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.waitForSelector(`[data-cell-key="101:${fixture.today}"]`);
  return errors;
}
const open = async (page) => {
  await page.locator(`button[data-cell-key="101:${fixture.today}"]`).dispatchEvent('dblclick');
  await page.waitForSelector('[data-entry-dialog][open]');
};
const close = async (page) => {
  await page.locator('[data-entry-dialog] .dialog-head [data-dialog-close]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
};

try {
  for (const [width, reducedMotion] of [[1440, 'no-preference'], [390, 'no-preference'], [390, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion });
    const errors = await initialise(page);
    await open(page);
    const form = page.locator('[data-entry-form]');
    const note = form.locator('[name="note"]');
    const clear = form.locator('[data-clear-shift-note]');
    assert.equal(await note.inputValue(), 'Source shift');
    assert.equal(await clear.isVisible(), true);
    assert.equal(await clear.getAttribute('type'), 'button', 'Clearing must not submit the form.');
    assert.equal(await clear.getAttribute('aria-label'), 'Clear shift note');
    const spacing = await clear.evaluate((button) => {
      const input = button.previousElementSibling; const field = input.getBoundingClientRect(); const action = button.getBoundingClientRect();
      return { inside: action.left >= field.left && action.right <= field.right && action.top >= field.top && action.bottom <= field.bottom,
        size: action.width, padding: parseFloat(getComputedStyle(input).paddingRight) };
    });
    assert.ok(spacing.inside && spacing.size >= 24 && spacing.padding >= spacing.size, `The clear icon needs its own space inside the field at ${width}px.`);
    const otherFields = await form.evaluate((node) => ({ code: node.elements.display_code.value, size: node.elements.text_size_px.value, confirmed: node.elements.confirmed.checked }));
    await clear.click();
    assert.equal(await note.inputValue(), '');
    assert.equal(await note.evaluate((input) => input === document.activeElement), true, 'Clearing should keep keyboard focus in the note.');
    await page.waitForFunction(() => document.querySelector('[data-clear-shift-note]').hidden);
    assert.equal(await page.evaluate(() => window.__mutations.length), 0, 'Clearing must not make a server change until Save.');
    assert.ok(await page.evaluate(() => window.__inputEvents >= 1), 'Notify draft/recovery listeners through the native input event.');
    assert.deepEqual(await form.evaluate((node) => ({ code: node.elements.display_code.value, size: node.elements.text_size_px.value, confirmed: node.elements.confirmed.checked })), otherFields);
    assert.equal(await page.evaluate(() => window.__clearAnimations.length > 0), reducedMotion === 'no-preference', 'The clear animation must respect reduced motion.');
    await close(page);
    await open(page);
    assert.equal(await note.inputValue(), 'Source shift', 'Cancel must preserve the stored note.');

    // Race a new draft against the fade-out; it must not hide the new clear button.
    await clear.click();
    await note.fill('New draft while icon fades');
    await clear.evaluate((button) => Promise.all(button.getAnimations().map((animation) => animation.finished.catch(() => {}))));
    assert.equal(await clear.isVisible(), true);
    assert.equal(await clear.isDisabled(), false);
    await note.focus(); await page.keyboard.press('Tab');
    assert.equal(await clear.evaluate((button) => button === document.activeElement), true, 'The X must be keyboard reachable.');
    await page.keyboard.press('Enter');
    assert.equal(await note.inputValue(), '');
    assert.equal(await page.evaluate(() => window.__mutations.length), 0, 'Keyboard clearing must not submit either.');
    await page.waitForFunction(() => document.querySelector('[data-clear-shift-note]').hidden);
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    const saved = await page.evaluate(() => window.__mutations.at(-1));
    assert.equal(saved.kind, 'shift', 'Save must retain the shift instead of deleting the cell.');
    assert.equal(saved.note, '');
    assert.equal(saved.type_code, 'D');
    assert.equal(saved.text_size_px, 16);
    assert.equal(saved.confirmed, true);
    await open(page);
    assert.equal(await note.inputValue(), '');
    assert.equal(await clear.isVisible(), false, 'An empty saved note must not show the clear control.');
    await note.fill('A new note');
    assert.equal(await clear.isVisible(), true, 'Typing should bring back the X.');
    await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/rota-shift-note-clear-${width}-${reducedMotion}.png`, fullPage: true });
    assert.deepEqual(errors, []);
    await page.close();
  }
  const readOnly = await browser.newPage();
  const errors = await initialise(readOnly, true);
  await open(readOnly);
  assert.equal(await readOnly.locator('[data-entry-form] [name="note"]').evaluate((input) => input.readOnly), true);
  assert.equal(await readOnly.locator('[data-clear-shift-note]').isVisible(), false, 'Read-only viewers must not receive a clear action.');
  await readOnly.locator('[data-clear-shift-note]').dispatchEvent('click');
  assert.equal(await readOnly.locator('[data-entry-form] [name="note"]').inputValue(), 'Source shift', 'The handler must guard read-only access even for synthetic clicks.');
  assert.deepEqual(errors, []);
  await readOnly.close();
  console.log('Shift Note clear control: desktop/mobile fit, keyboard/focus, JS animations, reduced motion, rapid typing, draft events, Cancel/Save behaviour, unchanged shift details and read-only guard passed.');
} finally { await browser.close(); }
