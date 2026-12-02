import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const render = (file, env) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const clean = (html) => html.replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const settingsHtml = clean(render('test_site_navigation.php', { ERC_SITE_NAVIGATION_FIXTURE: '1' }));
const output = process.env.ERC_ROTA_TEXT_SETTINGS_OUTPUT;
if (output) await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const mount = async (html, width) => {
  const page = await browser.newPage({ viewport: { width, height: 1000 } });
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://rota-settings.test/**', (route) => route.request().isNavigationRequest()
    ? route.fulfill({ contentType: 'text/html', body: clean(html) }) : route.abort());
  await page.goto('https://rota-settings.test/fixture');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    window.__rotaStreams = [];
    window.EventSource = class {
      constructor(url) { this.url = url; this.listeners = {}; window.__rotaStreams.push(this); }
      addEventListener(name, listener) { this.listeners[name] = listener; }
      close() {}
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  return page;
};

try {
  for (const width of [1440, 1280, 1024, 768, 390, 320]) {
    const page = await mount(settingsHtml, width);
    await page.evaluate(() => {
      window.__settingsWrites = []; window.__settingsToasts = [];
      window.ERCHub.api = async (path, options) => { window.__settingsWrites.push({ path, body: options.body }); return { ok: true }; };
      window.ERCHub.toast = (...args) => window.__settingsToasts.push(args);
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/site-settings.js') });
    const form = page.locator('[data-site-rota-form]');
    await form.scrollIntoViewIfNeeded();
    assert.equal(await form.locator('input[type="number"]').count(), 19, 'Keep all badge sizes, text limits and the fitted minimum.');
    const scaling = form.locator('[name="rota_custom_text_scaling_enabled"]');
    assert.equal(await scaling.isChecked(), false, 'Scaling must start off.');
    assert.equal(await form.locator('[name="rota_custom_text_min_px"]').inputValue(), '8');
    await scaling.locator('..').click();
    await form.locator('[name="rota_custom_text_min_px"]').fill('12');
    const layout = await form.evaluate((node) => {
      const bounds = node.getBoundingClientRect();
      const groups = [...node.querySelectorAll('.site-rota-size-group')].map((group) => group.getBoundingClientRect());
      const overflow = [...node.querySelectorAll('input,.site-rota-size-group')].some((item) => {
        if (!item.getClientRects().length) return false;
        const box = item.getBoundingClientRect(); return box.left < bounds.left - 1 || box.right > bounds.right + 1;
      });
      return { height: bounds.height, tops: groups.map((box) => box.top), overflow };
    });
    assert.equal(layout.overflow, false, `No control should overflow the settings card at ${width}px.`);
    if (width >= 1280) {
      assert.ok(layout.height < 510, `Keep the section compact with limits and scaling controls (${layout.height}px).`);
      assert.ok(layout.tops.every((top) => Math.abs(top - layout.tops[0]) < 1), 'The three settings groups should sit side by side.');
    }
    if (width <= 390) {
      assert.ok(layout.height < 830, 'Badge groups should start compact on mobile, including the scaling controls.');
      const badges = form.locator('[data-rota-size-group="badges"]').first();
      assert.equal(await badges.getAttribute('open'), null);
      await badges.locator('summary').click();
      await page.waitForFunction(() => document.querySelector('[data-rota-size-group="badges"] > div').getAnimations().length === 0);
      assert.equal(await badges.evaluate((node) => node.open), true);
      assert.equal(await badges.locator('summary').getAttribute('aria-expanded'), 'true');
      assert.equal(await badges.locator('input').first().isVisible(), true);
      await badges.locator('summary').click();
      await page.waitForFunction(() => !document.querySelector('[data-rota-size-group="badges"]').open);
      assert.equal(await badges.locator('summary').getAttribute('aria-expanded'), 'false');
    }
    const min = form.locator('[name="rota_text_shift_min"]');
    const max = form.locator('[name="rota_text_shift_max"]');
    await min.fill('25'); await max.fill('20');
    assert.equal(await max.evaluate((node) => node.validity.customError), true, 'Reversed bounds must be rejected before submission.');
    await form.locator('[type="submit"]').click();
    assert.equal(await page.evaluate(() => window.__settingsWrites.length), 0);
    await min.fill('10'); await max.fill('40');
    await form.locator('[name="rota_text_cell_min"]').fill('8');
    await form.locator('[name="rota_text_cell_max"]').fill('45');
    await form.locator('[name="rota_text_day_max"]').fill('36');
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__settingsWrites.length === 1);
    assert.equal(await page.evaluate(() => window.__settingsWrites[0].path), '/api/admin/site-settings/rota');
    assert.equal(await page.evaluate(() => window.__settingsWrites[0].body.rota_text_shift_max), '40');
    assert.equal(await page.evaluate(() => window.__settingsWrites[0].body.rota_badge_shift_note_standard), '11');
    assert.equal(await page.evaluate(() => window.__settingsWrites[0].body.rota_custom_text_scaling_enabled), true);
    assert.equal(await page.evaluate(() => window.__settingsWrites[0].body.rota_custom_text_min_px), '12');
    await scaling.locator('..').click();
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__settingsWrites.length === 2);
    assert.equal(await page.evaluate(() => window.__settingsWrites[1].body.rota_custom_text_scaling_enabled), false, 'An unchecked switch must save off explicitly.');
    assert.equal(await form.locator('[type="submit"]').isDisabled(), false);
    if (output && [1440, 390].includes(width)) await form.screenshot({ path: resolve(output, `rota-settings-${width}.png`) });
    await page.close();
    console.log(`Rota settings ${width}px: compact layout, all controls, no overflow, bound validation and combined save passed (${Math.round(layout.height)}px tall).`);
  }

  for (const layout of ['classic', 'sticky']) for (const width of [1440, 390]) {
    const fixture = JSON.parse(render('test_rota_position_accounts.php', { ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout }));
    const page = await mount(fixture.html, width);
    await page.evaluate(({ data, today }) => {
      document.querySelector('#rotaApp').dataset.manageTeam = 'false';
      localStorage.setItem('erc-hub-rota-view', 'month'); localStorage.setItem('erc-hub-rota-fit-month', 'false');
      window.__sizeTest = { data: structuredClone(data), writes: [] };
      const model = window.__sizeTest.data;
      model.text_size_limits = { shift: { min: 10, max: 40, default: null }, cell: { min: 20, max: 45, default: 20 }, day: { min: 20, max: 36, default: 20 } };
      const noteDate = model.days.find((day) => day.date !== today).date;
      window.__sizeTest.noteDate = noteDate;
      model.cell_notes[`101:${noteDate}`] = { id: 9876, staff_id: 101, shift_date: noteDate, content: 'Automatic-size cell note', font_size_px: null };
      delete model.entries[`101:${noteDate}`];
      model.day_notes[today] = { shift_date: today, note: 'Automatic-size day details', note_font_size_px: null };
      window.ERCHub.toast = () => {};
      window.ERCHub.api = async (path, options = {}) => {
        if (path.startsWith('/api/rota/month?')) return { data: structuredClone(model) };
        if (path.startsWith('/api/rota/revision?')) return { revision: model.revision };
        if (path === '/api/rota/staff/temporary') return { staff: [] };
        if (path === '/api/rota/cell') {
          window.__sizeTest.writes.push(options.body);
          const key = `${options.body.staff_id}:${options.body.date}`;
          model.entries[key] = { ...model.entries[key], ...options.body, shift_date: options.body.date };
          return { cell: model.entries[key] };
        }
        throw new Error(`Unexpected text-size request: ${path}`);
      };
    }, fixture);
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
    const cell = page.locator(`.rota-cell-button[data-cell-key="101:${fixture.today}"]`);
    await cell.waitFor(); await page.locator('[data-toggle-edit]').click();
    await cell.dispatchEvent('dblclick');
    const dialog = page.locator('[data-entry-dialog]');
    const size = dialog.locator('[name="text_size_px"]');
    assert.equal(await size.getAttribute('min'), '10'); assert.equal(await size.getAttribute('max'), '40');
    assert.equal(await dialog.locator('[name="cell_text_size_px"]').inputValue(), '20', 'New note defaults must respect the new bounds.');
    await size.fill('41'); assert.equal(await size.evaluate((node) => node.checkValidity()), false);
    await size.fill('40'); await dialog.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.equal(await page.evaluate(() => window.__sizeTest.writes[0].text_size_px), 40, 'Expanded limits must permit sizes beyond the previous maximum.');
    await cell.dispatchEvent('dblclick');
    await page.evaluate(() => {
      // A Site Settings change should update an already-open editor without
      // replacing its draft or requiring a browser reload.
      const model = window.__sizeTest.data;
      model.text_size_limits.shift = { min: 20, max: 24, default: null }; model.revision++;
      const stream = window.__rotaStreams.find((source) => source.url.includes('/api/rota/stream'));
      stream.listeners.rota({ data: JSON.stringify({ revision: model.revision }) });
    });
    await page.waitForFunction(() => document.querySelector('[data-rota-text-size="shift"]').title.startsWith('20–24px'));
    assert.equal(await size.inputValue(), '40', 'Live limit updates must not change the draft or saved size.');
    assert.equal(await size.evaluate((node) => node.checkValidity()), true, 'An unchanged saved out-of-range size must remain valid.');
    await size.fill('39'); assert.equal(await size.evaluate((node) => node.checkValidity()), false, 'Other out-of-range values must not inherit the historical exception.');
    await size.fill('40'); await dialog.locator('[name="note"]').fill('Keep historical size');
    await dialog.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.equal(await page.evaluate(() => window.__sizeTest.writes.at(-1).text_size_px), 40);
    const noteDate = await page.evaluate(() => window.__sizeTest.noteDate);
    await page.locator(`.rota-cell-button[data-cell-key="101:${noteDate}"]`).dispatchEvent('dblclick');
    const noteSize = dialog.locator('[name="cell_text_size_px"]');
    assert.equal(await noteSize.inputValue(), '', 'Existing automatic note sizes must stay automatic, not be clamped into a new explicit size.');
    await noteSize.fill('19'); assert.equal(await noteSize.evaluate((node) => node.checkValidity()), false);
    await noteSize.fill('45'); assert.equal(await noteSize.evaluate((node) => node.checkValidity()), true);
    await noteSize.fill(''); assert.equal(await noteSize.evaluate((node) => node.checkValidity()), true);
    await dialog.locator('.dialog-head [data-dialog-close]').click();
    await page.locator(`.date-head[data-date="${fixture.today}"]`).dispatchEvent('click');
    const dayDialog = page.locator('[data-day-note-dialog]');
    const daySize = dayDialog.locator('[name="note_font_size_px"]');
    assert.equal(await daySize.inputValue(), '', 'Existing automatic day-detail sizes must stay automatic.');
    assert.equal(await daySize.getAttribute('min'), '20'); assert.equal(await daySize.getAttribute('max'), '36');
    await daySize.fill('37'); assert.equal(await daySize.evaluate((node) => node.checkValidity()), false);
    await daySize.fill('36'); assert.equal(await daySize.evaluate((node) => node.checkValidity()), true);
    await dayDialog.locator('.dialog-head [data-dialog-close]').click();
    await page.locator(`.date-head[data-date="${noteDate}"]`).dispatchEvent('click');
    assert.equal(await daySize.inputValue(), '20', 'New day-detail defaults must respect the configured range.');
    await dayDialog.locator('.dialog-head [data-dialog-close]').click();
    await page.close();
    console.log(`Rota text limits ${layout} ${width}px: all three editors, dynamic limits, note defaults, expanded range, seamless live changes and preserved historical/automatic sizes passed.`);
  }
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
