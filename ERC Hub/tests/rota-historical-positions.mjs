import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_historical_positions.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_HISTORY_FIXTURE: '1' },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
async function setup(width, motion = 'no-preference') {
  const page = await browser.newPage({ viewport: { width, height: 950 }, reducedMotion: motion });
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://rota-history.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
  await page.goto(`https://rota-history.test/rota?month=${fixture.month}&manage=team`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    document.querySelector('#rotaApp').dataset.manageTeam = 'true';
    localStorage.setItem('erc-hub-rota-view', 'month');
    window.EventSource = class { addEventListener() {} close() {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate((fixture) => {
    window.__history = { data: structuredClone(fixture.data), calls: [], toasts: [], failed: false, hold: false };
    const history = window.__history;
    window.ERCHub = { ...window.ERCHub, toast: (...args) => history.toasts.push(args), confirm: async () => true,
      api: async (path, options = {}) => {
        if (path.startsWith('/api/rota/month?')) return { data: structuredClone(history.data) };
        if (path.startsWith('/api/rota/revision?')) return { revision: history.data.revision };
        if (path === '/api/rota/staff/temporary') return { staff: [] };
        if (path.endsWith('/vacate')) {
          history.calls.push({ path, body: options.body });
          if (history.failed) throw new Error('Simulated save failure');
          if (history.hold) await new Promise((resolve) => { history.release = resolve; });
          const member = history.data.staff.find((member) => member.id === 101);
          const original = member.assignments.find((assignment) => assignment.starts_on <= fixture.start && (!assignment.ends_on || assignment.ends_on >= fixture.start));
          const end = original.ends_on;
          const previousDay = new Date(`${fixture.start}T12:00:00Z`); previousDay.setUTCDate(previousDay.getUTCDate() - 1);
          original.ends_on = previousDay.toISOString().slice(0, 10);
          member.assignments.push({ ...original, id: 9001, user_id: null, display_name: 'Vacant', team_label: 'Vacant rota position', is_vacant: true, starts_on: fixture.start, ends_on: fixture.until },
            { ...original, id: 9002, starts_on: fixture.resume, ends_on: end });
          for (const entry of Object.values(history.data.entries)) {
            if (entry.staff_id === 101 && entry.shift_date >= fixture.start && entry.shift_date <= fixture.until) {
              entry.type_code = entry.rota_effect === 'night' ? 'XXN' : 'XX'; entry.rota_effect = 'vacancy'; entry.display_code = 'XX';
            }
          }
          history.data.revision++;
          return { position: { previous_person: 'Existing Account', effective_date: fixture.start, vacant_until: fixture.until, converted_entries: 2 } };
        }
        if (path.endsWith('/fill')) { history.calls.push({ path, body: options.body }); throw new Error('Stop after verifying the historical fill payload'); }
        throw new Error(`Unexpected historical test request: ${path}`);
      },
    };
  }, fixture);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.waitForSelector('[data-staff-dialog][open]');
  return page;
}
try {
  for (const [width, motion] of [[1440, 'no-preference'], [390, 'no-preference'], [390, 'reduce']]) {
    const page = await setup(width, motion);
    await page.locator('[data-vacate-position="101"]').click();
    const dialog = page.locator('[data-vacate-position-dialog]');
    const form = dialog.locator('form');
    const start = form.locator('[name="effective_date"]');
    const until = form.locator('[name="vacant_until"]');
    assert.equal(await dialog.evaluate((node) => node.open), true, 'Historical months must allow Vacate.');
    assert.equal(await start.getAttribute('min'), fixture.start);
    assert.equal(await start.inputValue(), fixture.start);
    await until.fill(fixture.until);
    assert.equal(await form.evaluate((node) => node.checkValidity()), true);
    assert.match(await dialog.locator('[data-vacate-position-preview]').textContent(), /Later shifts and position changes stay unchanged/);
    assert.equal(await dialog.evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true, 'Historical date controls must fit the popup.');
    const laterStart = fixture.resume;
    await start.fill('');
    assert.equal(await form.evaluate((node) => node.checkValidity()), false);
    assert.equal(await dialog.locator('[data-vacate-position-preview]').textContent(), 'Choose when the vacancy starts.');
    await start.fill(laterStart);
    assert.equal(await form.evaluate((node) => node.checkValidity()), false, 'A vacancy cannot end before it starts.');
    await start.fill(fixture.start);
    await page.evaluate(() => { window.__history.failed = true; });
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__history.toasts.some((toast) => toast[0] === 'Position was not changed'));
    assert.equal(await dialog.evaluate((node) => node.open), true);
    assert.equal(await until.inputValue(), fixture.until, 'Failed saves must retain the selected historical period.');
    await page.evaluate(() => { window.__history.failed = false; window.__history.hold = true; });
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => Boolean(window.__history.release));
    await form.evaluate((node) => node.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true })));
    await page.evaluate(() => window.__history.release());
    await page.waitForFunction(() => !document.querySelector('[data-vacate-position-dialog]').open);
    const calls = await page.evaluate(() => window.__history.calls);
    assert.equal(calls.length, 2, 'A held save must not allow duplicate submissions.');
    assert.deepEqual(calls[1], { path: '/api/rota/staff/101/vacate', body: { effective_date: fixture.start, vacant_until: fixture.until } });
    assert.equal(await page.evaluate(() => window.__history.toasts.some((toast) => toast[0] === 'Position made vacant' && /Later rota history is unchanged/.test(toast[1]))), true);
    await page.close();

    const fillPage = await setup(width, motion);
    await fillPage.locator('[data-fill-position="102"]').click();
    const fill = fillPage.locator('[data-fill-position-form]');
    await fill.locator('[name="source_type"]').selectOption('account');
    await fill.locator('[name="user_id"]').selectOption('3');
    await fill.locator('[name="effective_date"]').fill(fixture.resume);
    assert.equal(await fill.evaluate((node) => node.checkValidity()), true, 'Historical account fills must be available too.');
    await fill.locator('[type="submit"]').click();
    await fillPage.waitForFunction(() => window.__history.calls.length === 1);
    assert.equal(await fillPage.evaluate(() => window.__history.calls[0].body.effective_date), fixture.resume);
    await fillPage.close();
    console.log(`Rota historical dates ${width}px (${motion}): Vacate/Fill, bounded preview, validation, preserved drafts, duplicate-submit guard and responsive layout passed.`);
  }
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
