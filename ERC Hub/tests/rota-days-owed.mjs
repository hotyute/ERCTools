import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_temporary_staff.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_TEMPORARY_FIXTURE: '1' },
}));
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

async function initialise(page) {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://erc-hub.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
  await page.goto('https://erc-hub.test/rota?month=2026-10');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    document.body.dataset.notificationsLive = '0';
    document.body.dataset.sessionIdleMinutes = '0';
    document.querySelector('#rotaApp').dataset.manageTeam = 'false';
    localStorage.setItem('erc-hub-rota-view', 'month');
    window.EventSource = class { addEventListener() {} close() {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(({ data }) => {
    for (const [code, name, effect, color] of [
      ['DO', 'Days owed', 'none', '#397ADD'], ['OFF', 'Rest day', 'none', '#E6EBF0'],
      ['N', 'Night', 'night', '#D95255'], ['L', 'Leave', 'leave', '#666666'],
    ]) {
      if (!data.shift_types.some((type) => type.code === code)) {
        data.shift_types.push({ id: 99 + data.shift_types.length, code, name, rota_effect: effect, color, text_color: '#202431' });
      }
    }
    const entry = (staffId, date, code) => {
      const type = data.shift_types.find((item) => item.code === code);
      return { id: 999, staff_id: staffId, shift_date: date, kind: 'shift', type_code: code, type_name: type.name, display_code: code,
        rota_effect: type.rota_effect, color: type.color, text_color: type.text_color, note: '', confirmed: false };
    };
    for (const [day, code] of [['03', 'DO'], ['04', 'D'], ['05', 'D'], ['06', 'D'], ['07', 'D'], ['08', 'N'], ['09', 'L'], ['10', 'D']]) {
      const date = `2026-10-${day}`;
      data.entries[`4:${date}`] = entry(4, date, code);
    }
    data.entries['1:2026-10-03'] = entry(1, '2026-10-03', 'DO');
    window.__hours = {};
    window.__requests = [];
    window.__toasts = [];
    window.__failGet = false;
    window.__failPost = false;
    window.__delayGet = false;
    window.__status = 'approved';
    window.__scheduled = false;
    let revision = 0;
    let entryId = 0;
    const lineKeys = ['kind', 'direction', 'minutes', 'debtor_user_id'];
    window.ERCHub = { ...window.ERCHub, toast: (...args) => window.__toasts.push(args), api: async (path, options) => {
      window.__requests.push({ path, payload: options?.body });
      if (path.startsWith('/api/rota/month?')) return { data };
      if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
      if (path.startsWith('/api/rota/tracked-hours')) {
        const query = new URLSearchParams(path.split('?')[1]);
        const body = options?.body;
        const staffId = body?.staff_id ?? Number(query.get('staff_id'));
        const date = body?.date ?? query.get('date');
        const key = `${staffId}:${date}`;
        const savedShift = data.entries[key];
        const code = savedShift.type_code;
        const kinds = [code === 'DO' ? 'rota_do' : code === 'OFF' ? 'rota_off' : 'rota_shift'];
        if (savedShift.extra_duty) kinds.push('rota_extra');
        if (savedShift.shift_swap) kinds.push('rota_ss');
        if (savedShift.pattern_changed) kinds.push('rota_cs');
        const saved = window.__hours[key] || [];
        if (body) {
          if (window.__failPost) throw new Error('Tracked hours could not be saved');
          if (body.revision !== String(revision)) throw new Error('Reload the hours before saving.');
          window.__hours[key] = body.lines.map((line) => {
            const old = saved.find(item => item.entry_id === line.entry_id);
            return old && lineKeys.every(key => old[key] === line[key]) ? old
              : { ...line, entry_id: ++entryId, status: window.__status, is_scheduled: window.__scheduled };
          });
          ++revision;
        }
        const result = { data: {
          staff_id: staffId, date, kinds, revision: String(revision), person_name: 'Rota Manager', can_set: staffId === 4,
          awaiting_reply: Boolean(savedShift.pending_confirmation), lines: window.__hours[key] || [],
          options: staffId === 4 ? [
            { debtor_user_id: null, name: 'Company', balance_minutes: 600, selectable: true },
            { debtor_user_id: 3, name: 'Colleague', balance_minutes: 0, selectable: true },
          ] : [],
        } };
        if (!body && window.__delayGet) await new Promise((done) => { window.__finishGet = done; });
        if (!body && window.__failGet) throw new Error('Balances temporarily unavailable');
        return result;
      }
      if (path === '/api/rota/cell' && options?.method === 'POST') {
        const payload = options.body;
        const key = `${payload.staff_id}:${payload.date}`;
        data.entries[key] = { ...entry(payload.staff_id, payload.date, payload.type_code), ...payload, kind: 'shift' };
        return { cell: data.entries[key] };
      }
      throw new Error(`Unexpected fixture request ${path}`);
    } };
  }, fixture);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.waitForSelector('[data-cell-key="4:2026-10-03"]');
  return errors;
}

const field = (scope, name) => scope.locator(`[data-rota-hours-${name}]`);
const hoursGroup = (page) => field(page, 'disclosure');
const hoursBody = (page) => page.locator('#rota-tracked-hours-body');
const row = (page, index) => page.locator('[data-rota-hours-line]:not([data-line-removing])').nth(index);
const balances = (page) => field(page, 'balances').locator('li');
const options = (line) => field(line, 'mode').locator('option:not([hidden])').evaluateAll(items => items.map(item => item.value));
const hoursPosts = (page) => page.evaluate(() => window.__requests.filter(request => request.path === '/api/rota/tracked-hours' && request.payload));
const sign = (line, name) => line.getByRole('radio', { name, exact: true });
const cell = (page, key) => page.locator(`button[data-cell-key="${key}"]`);
const reply = (page) => page.locator('[data-entry-form] [name="pending_confirmation"]');

async function openCell(page, key) {
  await cell(page, key).dispatchEvent('dblclick');
  await page.waitForSelector('[data-entry-dialog][open]');
}
async function closeCell(page) {
  await page.locator('[data-entry-dialog] .dialog-head [data-dialog-close]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
}
async function saveShift(page) {
  await page.locator('[data-entry-form] [type="submit"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
}
async function setModifier(page, name) {
  await page.locator(`label.switch-card:has([name="${name}"])`).click();
}
async function assertCollapsed(page) {
  assert.equal(await hoursGroup(page).locator('summary').getAttribute('aria-expanded'), 'false');
  assert.equal(await hoursBody(page).evaluate((body) => body.inert), true);
}
async function toggleHours(page, keyboard = false) {
  const heading = hoursGroup(page).locator('summary');
  if (keyboard) await heading.press('Enter');
  else await heading.click();
  await hoursBody(page).evaluate(async (body) => Promise.allSettled(body.getAnimations().map(animation => animation.finished)));
}
async function fillLine(line, { hours = '0', minutes = '0', kind, debtor = '' }) {
  if (kind) await field(line, 'mode').selectOption(kind);
  await field(line, 'source').selectOption(debtor);
  await field(line, 'hours').fill(hours);
  await field(line, 'minutes').fill(minutes);
}
async function saveHours(page) {
  await field(page, 'save').click();
  await page.waitForFunction(() => document.querySelector('[data-rota-hours-save]').disabled);
}

try {
  for (const viewport of [{ width: 1440, height: 900 }, { width: 1024, height: 560 }, { width: 320, height: 844 }]) {
    const page = await browser.newPage({ viewport });
    const errors = await initialise(page);
    for (const [date, code, kind] of [['04', 'DO', 'rota_do'], ['10', 'OFF', 'rota_off']]) {
      await openCell(page, `4:2026-10-${date}`);
      await page.locator(`[data-shift-chooser] [data-code="${code}"]`).click();
      assert.equal(await hoursGroup(page).isVisible(), false, 'Unsaved shift types cannot record hours.');
      const previousCount = (await hoursPosts(page)).length;
      await saveShift(page);
      assert.equal((await hoursPosts(page)).length, previousCount);
      await openCell(page, `4:2026-10-${date}`);
      await assertCollapsed(page);
      await toggleHours(page, true);
      await field(row(page, 0), 'hours').waitFor();
      assert.deepEqual(await options(row(page, 0)), [kind]);
      assert.equal(await field(row(page, 0), 'mode').isDisabled(), true);
      assert.equal(await field(row(page, 0), 'direction').isVisible(), false);
      assert.equal(await field(row(page, 0), 'fixed-sign').textContent(), '−');
      await fillLine(row(page, 0), { hours: '2', minutes: '30', debtor: '3' });
      if (code === 'DO') {
        await field(page, 'add').click();
        await fillLine(row(page, 1), { minutes: '45', debtor: '3' });
        assert.equal(await balances(page).count(), 1);
        assert.equal(await balances(page).locator('strong').textContent(), '−3h 15m');
        assert.equal(await balances(page).getAttribute('title'), 'Rota Manager owes Colleague 3h 15m');
        await toggleHours(page);
        await assertCollapsed(page);
        await toggleHours(page, true);
        assert.equal(await field(row(page, 1), 'minutes').inputValue(), '45');
      }
      assert.equal((await hoursPosts(page)).length, previousCount);
      await saveHours(page);
      assert.deepEqual((await hoursPosts(page)).at(-1).payload.lines.map(line => [line.kind, line.direction, line.minutes]),
        code === 'DO' ? [[kind, 'remove', 150], [kind, 'remove', 45]] : [[kind, 'remove', 150]]);
      await toggleHours(page);
      assert.equal(await field(page, 'status').isVisible(), true);
      await closeCell(page);
    }

    for (const day of ['07', '08', '09']) {
      await openCell(page, `4:2026-10-${day}`);
      await toggleHours(page, true);
      await field(row(page, 0), 'hours').waitFor();
      assert.deepEqual(await options(row(page, 0)), ['rota_shift']);
      assert.equal(await field(row(page, 0), 'mode').isDisabled(), true);
      assert.equal(await field(row(page, 0), 'direction').isVisible(), true);
      await closeCell(page);
    }

    await openCell(page, '4:2026-10-06');
    await toggleHours(page);
    await field(row(page, 0), 'mode').waitFor();
    await setModifier(page, 'extra_duty');
    await setModifier(page, 'shift_swap');
    await setModifier(page, 'pattern_changed');
    assert.deepEqual(await options(row(page, 0)), ['rota_shift']);
    await saveShift(page);
    await openCell(page, '4:2026-10-06');
    await assertCollapsed(page);
    assert.ok((await hoursGroup(page).locator('summary').boundingBox()).height <= 42);
    await toggleHours(page);
    await field(row(page, 0), 'hours').waitFor();
    assert.deepEqual(await options(row(page, 0)), ['rota_shift', 'rota_extra', 'rota_ss', 'rota_cs']);
    await fillLine(row(page, 0), { hours: '1', minutes: '15' });
    await field(page, 'add').click();
    await fillLine(row(page, 1), { minutes: '30', kind: 'rota_shift' });
    await sign(row(page, 1), 'Increase hours').press('ArrowRight');
    assert.equal(await sign(row(page, 1), 'Deduct hours').isChecked(), true);
    assert.equal(await sign(row(page, 0), 'Increase hours').isChecked(), true, 'A sign change in one line changed the other line.');
    const beforeEnter = (await hoursPosts(page)).length;
    await sign(row(page, 1), 'Deduct hours').press('Enter');
    assert.equal((await hoursPosts(page)).length, beforeEnter);
    assert.deepEqual(await balances(page).locator('strong').allTextContents(), ['+10h 45m']);
    await field(page, 'add').click();
    await fillLine(row(page, 2), { kind: 'rota_ss', minutes: '15', debtor: '3' });
    await field(page, 'add').click();
    await fillLine(row(page, 3), { kind: 'rota_extra', minutes: '30' });
    assert.equal(await field(row(page, 3), 'direction').isVisible(), false);
    assert.equal(await field(row(page, 3), 'fixed-sign').textContent(), '+');
    await setModifier(page, 'extra_duty');
    assert.equal(await field(row(page, 3), 'hours').isDisabled(), true);
    assert.equal(await field(row(page, 0), 'hours').isEnabled(), true);
    await setModifier(page, 'extra_duty');

    await field(row(page, 2), 'minutes').fill('99');
    await field(page, 'save').click();
    assert.equal((await hoursPosts(page)).length, beforeEnter, 'An invalid amount reached the server.');
    await field(row(page, 2), 'minutes').fill('15');
    await page.evaluate(() => { window.__failPost = true; });
    await field(page, 'save').click();
    await field(page, 'reload').waitFor();
    assert.equal(await field(row(page, 2), 'minutes').inputValue(), '15');
    await page.evaluate(() => { window.__failPost = false; window.__scheduled = true; });
    await saveHours(page);
    assert.deepEqual((await hoursPosts(page)).at(-1).payload.lines.map(line => [line.kind, line.minutes, line.direction]),
      [['rota_shift', 75, 'add'], ['rota_shift', 30, 'remove'], ['rota_ss', 15, 'add'], ['rota_extra', 30, 'add']]);
    assert.equal(await field(page, 'columns').count(), 1);
    assert.equal(await row(page, 1).getByRole('textbox', { name: 'Hours', exact: true }).getAttribute('data-rota-hours-hours'), '');
    assert.deepEqual(await balances(page).locator('strong').allTextContents(), ['+11h 15m', '+15m']);
    assert.equal(await field(page, 'status').textContent(), 'Scheduled');
    assert.equal(await page.locator('[data-rota-hours-line-status]:visible').count(), 0, 'Shared statuses should appear once in the heading.');
    const layout = await row(page, 1).evaluate((line) => {
      const controls = [...line.querySelectorAll('select, [data-rota-hours-hours], [data-rota-hours-minutes]')];
      const hours = line.querySelector('[data-rota-hours-hours]').getBoundingClientRect();
      const sign = line.querySelector('[data-rota-hours-direction]').getBoundingClientRect();
      return { fits: line.scrollWidth <= line.clientWidth + 1, height: line.getBoundingClientRect().height,
        rows: new Set(controls.map(control => Math.round(control.getBoundingClientRect().top))).size,
        signGap: hours.left - sign.right, signOffset: Math.abs(hours.bottom - sign.bottom) };
    });
    assert.equal(layout.fits, true);
    assert.ok(layout.rows <= (viewport.width > 800 ? 1 : 2), `Unexpected layout ${JSON.stringify(layout)}`);
    assert.ok(layout.height <= (viewport.width > 800 ? 44 : 80), `Line is too tall at ${viewport.width}px.`);
    assert.ok(layout.signGap >= 0 && layout.signGap <= 7 && layout.signOffset <= 1, 'Plus/minus moved away from the amount.');
    if (process.env.ERC_ROTA_HOURS_OUTPUT) await hoursGroup(page).screenshot({
      path: resolve(process.env.ERC_ROTA_HOURS_OUTPUT, `rota-hours-lines-${viewport.width}.png`), animations: 'disabled',
    });

    const ids = await page.evaluate(() => window.__hours['4:2026-10-06'].map(line => line.entry_id));
    await closeCell(page);
    await openCell(page, '4:2026-10-06');
    await toggleHours(page, true);
    await field(row(page, 3), 'mode').waitFor();
    assert.equal(await field(row(page, 3), 'mode').inputValue(), 'rota_extra');
    await field(row(page, 2), 'mode').selectOption('rota_cs');
    await field(row(page, 2), 'minutes').fill('35');
    await field(row(page, 1), 'remove').click();
    await page.evaluate(() => { window.__status = 'pending'; window.__scheduled = false; });
    await saveHours(page);
    const stored = await page.evaluate(() => window.__hours['4:2026-10-06']);
    assert.deepEqual(stored.map(line => line.kind), ['rota_shift', 'rota_cs', 'rota_extra']);
    assert.equal(stored[0].entry_id, ids[0]);
    assert.equal(stored[2].entry_id, ids[3]);
    assert.equal(await field(row(page, 1), 'line-status').textContent(), 'Awaiting approval');
    assert.equal(await page.locator('[data-entry-dialog]').evaluate(dialog => dialog.open), true);
    await page.locator('[data-entry-mode="text"]').click();
    assert.equal(await hoursGroup(page).isVisible(), false);
    await page.locator('[data-entry-mode="shift"]').click();
    assert.equal(await field(row(page, 1), 'minutes').inputValue(), '35');
    await closeCell(page);
    assert.deepEqual(errors, []);
    console.log(`Duplicate and mixed hours lines, independent edits, validation and compact layout passed at ${viewport.width}px.`);
    await page.close();
  }

  const page = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
  const errors = await initialise(page);
  await page.evaluate(() => { window.__failGet = true; });
  await openCell(page, '4:2026-10-07');
  await toggleHours(page, true);
  await field(page, 'reload').waitFor();
  await page.evaluate(() => { window.__failGet = false; });
  await field(page, 'reload').click();
  await field(row(page, 0), 'hours').waitFor();
  await field(page, 'add').click();
  assert.equal(await hoursBody(page).evaluate(body => body.getAnimations({ subtree: true }).length), 0);
  await setModifier(page, 'pending_confirmation');
  assert.equal(await field(page, 'save').isDisabled(), true);
  assert.match(await field(page, 'help').textContent(), /Save the shift’s reply status/);
  await saveShift(page);
  await openCell(page, '4:2026-10-07');
  await toggleHours(page, true);
  assert.equal(await reply(page).isChecked(), true);
  await fillLine(row(page, 0), { minutes: '15' });
  assert.equal(await field(page, 'projection-label').textContent(), 'Before these hours');
  assert.deepEqual(await balances(page).locator('strong').allTextContents(), ['+10h']);
  await field(page, 'add').click();
  await fillLine(row(page, 1), { minutes: '45' });
  await saveHours(page);
  assert.equal(await field(page, 'status').textContent(), 'Awaiting reply');
  assert.equal(await page.locator('[data-rota-hours-line-status]:visible').count(), 0);
  await closeCell(page);

  await page.evaluate(() => { window.__delayGet = true; });
  await openCell(page, '4:2026-10-03');
  await page.waitForFunction(() => typeof window.__finishGet === 'function');
  await closeCell(page);
  await page.evaluate(() => { window.__delayGet = false; });
  await openCell(page, '1:2026-10-03');
  await toggleHours(page);
  await page.waitForFunction(() => document.querySelector('[data-rota-hours-help]').textContent.includes('Link this rota person'));
  await page.evaluate(() => window.__finishGet());
  assert.equal(await field(page, 'add').isVisible(), false);
  assert.equal(await field(row(page, 0), 'hours').count(), 0, 'A stale response populated another person’s shift.');
  assert.deepEqual(errors, []);
  console.log('Hours loading, reduced motion, stale responses and reply holds passed.');
  await page.close();
} finally {
  await browser.close();
}
