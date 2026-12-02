import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (layout) => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const frames = (page) => page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
try {
  for (const layout of ['classic', 'sticky']) for (const width of [1440, 390]) {
    const data = fixture(layout); const page = await browser.newPage({ viewport: { width, height: 1000 } });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://rota-font-sizes.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: data.html }));
    await page.goto('https://rota-font-sizes.test/rota');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(({ data }) => {
      document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; document.body.dataset.page = 'rota';
      document.querySelector('#rotaApp').dataset.manageTeam = 'false';
      localStorage.setItem('erc-hub-rota-view', 'month'); localStorage.setItem('erc-hub-rota-fit-month', 'false');
      window.__fonts = { data: structuredClone(data) }; const model = window.__fonts.data;
      model.custom_text_scaling_enabled = true; model.custom_text_min_px = 8;
      window.__fonts.dates = model.days.slice(0, 6).map((day) => day.date);
      const dates = window.__fonts.dates;
      model.cell_notes = {}; model.day_notes = {};
      [14, 10, 22].forEach((size, index) => {
        const date = dates[index]; const key = `101:${date}`;
        model.cell_notes[key] = { id: 7000 + index, staff_id: 101, shift_date: date, content: 'Sized cell text', font_size_px: size, is_bold: false, text_align: 'center' };
        delete model.entries[key];
        model.day_notes[date] = { shift_date: date, note: 'Sized day details', note_font_size_px: size, note_bold: false };
      });
      model.day_note_rows = [{ id: 77, month_start: `${model.month}-01`, display_name: 'Additional notes 1', display_order: 1,
        notes: Object.fromEntries([14, 10, 22].map((size, index) => [dates[index], { shift_date: dates[index], note: 'Sized additional note', note_font_size_px: size }])) }];
      const base = Object.values(model.entries).find((entry) => entry.staff_id === 101) || Object.values(model.entries)[0];
      [14, 10, 22].forEach((size, index) => { model.entries[`101:${dates[index + 3]}`] = { ...base, staff_id: 101, shift_date: dates[index + 3], display_code: 'D', text_size_px: size }; });
      window.__fonts.streams = [];
      window.EventSource = class {
        constructor() { this.listeners = {}; window.__fonts.streams.push(this); }
        addEventListener(name, fn) { this.listeners[name] = fn; } close() {}
      };
      const settings = document.createElement('template'); settings.dataset.siteEditorState = '';
      settings.content.textContent = JSON.stringify({ text_sizes: {}, text_bold: {} }); document.body.append(settings);
    }, data);
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => { window.ERCHub.toast = () => {}; window.ERCHub.api = async (path) => {
      if (path.startsWith('/api/rota/month?')) {
        window.__fonts.servedRevision = window.__fonts.data.revision;
        return { data: structuredClone(window.__fonts.data) };
      }
      if (path.startsWith('/api/rota/revision?')) return { revision: window.__fonts.data.revision };
      throw new Error(`Unexpected font test request: ${path}`);
    }; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/site-editor.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
    await page.locator('.cell-text-note').first().waitFor(); await frames(page);
    const read = async () => page.evaluate(() => {
      const dates = window.__fonts.dates;
      const size = (selector) => Number.parseFloat(getComputedStyle(document.querySelector(selector)).fontSize);
      return {
        scale: Number.parseFloat(getComputedStyle(document.querySelector('#rotaApp')).getPropertyValue('--rota-fit-scale')) || 1,
        cell: dates.slice(0, 3).map((date) => size(`.rota-cell-button[data-cell-key="101:${date}"] .cell-text-note`)),
        day: dates.slice(0, 3).map((date) => size(`.note-cell[data-note-row-id="0"][data-date="${date}"] .day-note-text`)),
        additional: dates.slice(0, 3).map((date) => size(`.note-cell[data-note-row-id="77"][data-date="${date}"] .day-note-text`)),
        shift: dates.slice(3, 6).map((date) => size(`.rota-cell-button[data-cell-key="101:${date}"] .cell-shift`)),
      };
    });
    for (const fitted of [false, true, false]) {
      if (fitted !== await page.locator('#rotaApp').evaluate((node) => node.classList.contains('rota-fit-month'))) {
        await page.locator('[data-fit-month]').click(); await frames(page);
      }
      const actual = await read();
      for (const kind of ['cell', 'day', 'additional', 'shift']) {
        assert.ok(actual[kind][1] < actual[kind][0] && actual[kind][0] < actual[kind][2], `${layout} ${width}px fitted=${fitted}: 10, 14 and 22px ${kind} sizes must remain distinct: ${JSON.stringify(actual)}`);
        [14, 10, 22].forEach((size, index) => assert.ok(Math.abs(actual[kind][index] - size * actual.scale) < 0.08, `${kind}: honour the saved size and Fit Month scale.`));
      }
    }
    await page.locator('[data-fit-month]').click(); await frames(page);
    await page.evaluate(() => { window.__configurationNote = document.querySelector('.cell-text-note'); });
    for (const [enabled, minimum] of [[false, 8], [false, 12], [true, 12], [false, 1], [true, 8]]) {
      await page.evaluate(({ enabled, minimum }) => {
        const model = window.__fonts.data;
        model.custom_text_scaling_enabled = enabled; model.custom_text_min_px = minimum; model.revision++;
        window.__fonts.streams.at(-1).listeners.rota({ data: JSON.stringify({ revision: model.revision }) });
      }, { enabled, minimum });
      await page.waitForFunction(() => window.__fonts.servedRevision === window.__fonts.data.revision);
      await frames(page); const actual = await read();
      for (const kind of ['cell', 'day', 'additional', 'shift']) [14, 10, 22].forEach((size, index) => {
        const expectedSize = enabled ? size * actual.scale : Math.max(minimum, size * actual.scale);
        assert.ok(Math.abs(actual[kind][index] - expectedSize) < 0.08, `${kind}: live scaling=${enabled}, adjustable minimum=${minimum}px: ${JSON.stringify(actual)}`);
      });
      assert.equal(await page.evaluate(() => window.__configurationNote.isConnected), true, 'Changing settings must retain the existing text nodes.');
    }
    await page.locator('[data-fit-month]').click(); await frames(page);
    const date = await page.evaluate(() => window.__fonts.dates[0]);
    await page.evaluate((date) => { window.__originalNote = document.querySelector(`.rota-cell-button[data-cell-key="101:${date}"] .cell-text-note`); window.__fonts.data.cell_notes[`101:${date}`].font_size_px = 10; }, date);
    await page.locator('[data-rota-more]').click(); await page.locator('[data-more-action="refresh"]').click(); await frames(page);
    assert.equal(await page.evaluate(() => window.__originalNote.isConnected && getComputedStyle(window.__originalNote).fontSize === '10px'), true, 'A live update should lower the size without replacing the text node.');
    await page.close();
    console.log(`Custom Rota text ${layout} ${width}px: proportional/capped modes, adjustable 1/8/12px minimum, all text types, live configuration, Fit Month round trips and stable live decreases passed.`);
  }
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
