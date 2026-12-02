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
    window.__data = data;
    const doType = { id: 3, code: 'DO', name: 'Days owed', category: 'Absence', rota_effect: 'none', color: '#397ADD', text_color: '#FFFFFF', sort_order: 3 };
    data.shift_types.push(doType);
    if (!data.shift_types.some(type => type.code === 'L')) data.shift_types.push({ id: 4, code: 'L', name: 'Leave', category: 'Absence', rota_effect: 'leave', color: '#666666', text_color: '#FFFFFF', sort_order: 4 });
    if (!data.shift_types.some(type => type.code === 'OFF')) data.shift_types.push({ id: 5, code: 'OFF', name: 'Rest day', category: 'off', rota_effect: 'none', color: '#E6EBF0', text_color: '#536273', sort_order: 5 });
    const entry = (staffId, date, code) => {
      const type = data.shift_types.find((item) => item.code === code);
      return { id: 999, staff_id: staffId, shift_date: date, type_code: code, type_name: type.name, display_code: code,
        rota_effect: type.rota_effect, color: type.color, text_color: type.text_color, note: '', confirmed: false };
    };
    data.entries['4:2026-10-03'] = entry(4, '2026-10-03', 'DO');
    data.entries['4:2026-10-04'] = entry(4, '2026-10-04', 'D');
    data.entries['4:2026-10-05'] = entry(4, '2026-10-05', 'D');
    data.entries['4:2026-10-06'] = entry(4, '2026-10-06', 'D');
    for (const [date, code] of [['2026-10-07', 'D'], ['2026-10-08', 'N'], ['2026-10-09', 'L']]) data.entries[`4:${date}`] = entry(4, date, code);
    data.entries['4:2026-10-10'] = entry(4, '2026-10-10', 'D');
    data.entries['1:2026-10-03'] = entry(1, '2026-10-03', 'DO');
    data.entries['1:2026-10-04'] = { ...entry(1, '2026-10-04', 'D'), extra_duty: true };
    window.__deductions = {};
    window.__credits = {};
    window.__modifierHours = { ss: {}, cs: {}, shift: {}, off: {} };
    window.__creditStatus = 'approved';
    window.__creditScheduled = false;
    window.__modifierStatus = 'approved';
    window.__modifierScheduled = false;
    window.__requests = [];
    window.__toasts = [];
    window.__failGet = false;
    window.__failPost = false;
    window.__delayGet = false;
    window.__zeroBalance = false;
    const withBalances = options => options.map(item => ({ ...item, balance_minutes: window.__zeroBalance ? 0 : item.available_minutes }));
    const hoursData = (staffId, date, credit = false) => ({ staff_id: staffId, date, person_name: staffId === 4 ? 'Rota Manager' : 'Ada Cover',
      can_deduct: staffId === 4, entry_id: 0, minutes: 0, debtor_user_id: null, status: 'none', is_scheduled: false,
      awaiting_reply: Boolean(data.entries[`${staffId}:${date}`]?.pending_confirmation),
      options: staffId === 4 ? [{ debtor_user_id: null, name: 'Company', available_minutes: 600 }, { debtor_user_id: 2, name: 'Rota Reader', available_minutes: 480 }] : [],
      ...(credit && staffId === 4 ? { can_set: true, options: [{ debtor_user_id: null, name: 'Company', available_minutes: 600 }, { debtor_user_id: 3, name: 'New colleague', available_minutes: 0 }] } : {}),
      ...((credit ? window.__credits : window.__deductions)[`${staffId}:${date}`] || {}),
    });
    window.ERCHub = { ...window.ERCHub, toast: (...args) => window.__toasts.push(args), api: async (path, options) => {
      window.__requests.push({ path, payload: options?.body });
      if (path.startsWith('/api/rota/month?')) return { data };
      if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
      const modifier = path.startsWith('/api/rota/shift-swap-hours') ? 'ss' : path.startsWith('/api/rota/pattern-change-hours') ? 'cs'
        : path.startsWith('/api/rota/shift-hours') ? 'shift' : path.startsWith('/api/rota/off-hours') ? 'off' : null;
      if (modifier) {
        const params = new URLSearchParams(path.split('?')[1]);
        const body = options?.body;
        const staffId = body?.staff_id ?? Number(params.get('staff_id'));
        const date = body?.date ?? params.get('date');
        const key = `${staffId}:${date}`;
        if (options?.method === 'POST') {
          if (window.__failPost) throw new Error('The modifier hours could not be saved');
          window.__modifierHours[modifier][key] = { ...body, entry_id: body.entry_id + 1,
            status: body.minutes ? window.__modifierStatus : 'withdrawn', is_scheduled: Boolean(body.minutes && window.__modifierScheduled) };
        }
        const response = { data: { ...hoursData(staffId, date, true), direction: modifier === 'off' ? 'remove' : 'add', can_set: staffId === 4,
          options: withBalances(staffId === 4 ? [{ debtor_user_id: null, name: 'Company', available_minutes: 600 }, { debtor_user_id: 3, name: 'Colleague', available_minutes: 480 }] : []),
          ...(window.__modifierHours[modifier][key] || {}) } };
        if (!body && modifier === 'shift' && window.__delayShiftGet) await new Promise(done => { window.__finishShiftGet = done; });
        if (!body && window.__failGet) throw new Error('Balances temporarily unavailable');
        return response;
      }
      if (path.startsWith('/api/rota/days-owed?') || path.startsWith('/api/rota/extra-duty-hours?')) {
        const params = new URLSearchParams(path.split('?')[1]);
        const response = { data: hoursData(Number(params.get('staff_id')), params.get('date'), path.includes('extra-duty')) };
        response.data.options = withBalances(response.data.options);
        if (window.__delayGet) await new Promise((done) => { window.__finishGet = done; });
        if (window.__failGet) throw new Error('Balances temporarily unavailable');
        return response;
      }
      if (['/api/rota/days-owed', '/api/rota/extra-duty-hours'].includes(path) && options?.method === 'POST') {
        if (window.__failPost) throw new Error('Test save failed');
        const payload = options.body;
        const key = `${payload.staff_id}:${payload.date}`;
        const credit = path.includes('extra-duty');
        (credit ? window.__credits : window.__deductions)[key] = { ...payload, entry_id: payload.entry_id + 1,
          status: payload.minutes ? (credit ? window.__creditStatus : 'approved') : 'withdrawn',
          is_scheduled: Boolean(credit && payload.minutes && window.__creditScheduled) };
        const response = { data: hoursData(payload.staff_id, payload.date, credit) };
        response.data.options = withBalances(response.data.options);
        return response;
      }
      if (path === '/api/rota/cell' && options?.method === 'POST') {
        const payload = options.body;
        const key = `${payload.staff_id}:${payload.date}`;
        data.entries[key] = { ...entry(payload.staff_id, payload.date, payload.type_code), ...payload, kind: 'shift' };
        return { cell: data.entries[key] };
      }
      throw new Error(`Unexpected fixture request: ${path}`);
    } };
  }, fixture);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.waitForSelector('[data-cell-key="4:2026-10-03"]');
  return errors;
}

async function openCell(page, key) {
  await page.locator(`button[data-cell-key="${key}"]`).dispatchEvent('dblclick');
  await page.waitForSelector('[data-entry-dialog][open]');
}
async function closeCell(page) {
  await page.locator('[data-entry-dialog] .dialog-head [data-dialog-close]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
}
async function setModifier(page, name, checked) {
  if (await page.locator(`[name="${name}"]`).isChecked() !== checked) {
    await page.locator(`label.switch-card:has([name="${name}"])`).click();
  }
  assert.equal(await page.locator(`[name="${name}"]`).isChecked(), checked);
}
const setExtraDuty = (page, checked) => setModifier(page, 'extra_duty', checked);
const hoursGroup = (page) => page.locator('[data-rota-hours-disclosure]');
const hoursBody = (page) => page.locator('#rota-tracked-hours-body');
const hoursMode = (page) => page.locator('[data-rota-hours-mode]');
const hoursModes = (page) => hoursMode(page).locator('option').evaluateAll(options => options.map(option => option.value));
const hoursSign = (page, prefix, sign) => page.locator(`[data-${prefix}-hours-direction]`)
  .getByRole('radio', { name: sign, exact: true });
async function selectHoursMode(page, prefix) {
  if (await hoursMode(page).inputValue() !== prefix) await hoursMode(page).selectOption(prefix);
}
async function assertHoursCollapsed(page, prefix = 'do') {
  assert.equal(await hoursGroup(page).locator('summary').count(), 1);
  assert.equal(await hoursGroup(page).evaluate((details) => details.open), false, 'Hours should start collapsed each time a cell opens.');
  assert.equal(await hoursGroup(page).locator('summary').getAttribute('aria-expanded'), 'false');
  assert.equal(await hoursBody(page).evaluate((body) => body.inert), true, 'Collapsed hours controls must not receive keyboard focus.');
  assert.equal(await page.locator(`[data-save-${prefix}-hours]`).isVisible(), false);
}
async function toggleHours(page, keyboard = false, prefix = 'do') {
  const heading = hoursGroup(page).locator('summary');
  const willOpen = await heading.getAttribute('aria-expanded') === 'false';
  if (keyboard) await heading.press('Enter');
  else await heading.click();
  await hoursBody(page).evaluate(async (body) => Promise.allSettled(body.getAnimations().map(animation => animation.finished)));
  if (willOpen) await selectHoursMode(page, prefix);
}
async function assertHoursButton(page, prefix = 'do') {
  const style = await page.locator(`[data-save-${prefix}-hours]`).evaluate((button) => {
    const computed = getComputedStyle(button);
    return { primary: button.classList.contains('primary'), background: computed.backgroundColor,
      colour: computed.color, radius: parseFloat(computed.borderRadius), height: button.getBoundingClientRect().height };
  });
  assert.ok(style.primary, 'Deduct hours and Update deduction should use the shared primary button style.');
  assert.notEqual(style.background, 'rgba(0, 0, 0, 0)', 'The deduction action needs a filled background.');
  assert.equal(style.colour, 'rgb(255, 255, 255)');
  assert.ok(style.radius >= 8 && style.height >= 39, 'The deduction action needs a clear button shape and hit area.');
}
const deductions = (page) => page.evaluate(() => window.__requests.filter((request) => request.path === '/api/rota/days-owed' && request.payload));
const credits = (page) => page.evaluate(() => window.__requests.filter((request) => request.path === '/api/rota/extra-duty-hours' && request.payload));

try {
  for (const viewport of [{ width: 1440, height: 900 }, { width: 320, height: 844 }, { width: 1024, height: 560 }]) {
    const page = await browser.newPage({ viewport });
    const errors = await initialise(page);
    await openCell(page, '4:2026-10-04');
    await page.locator('[data-shift-chooser] [data-code="DO"]').click();
    assert.equal(await hoursGroup(page).isVisible(), false, 'Unsaved DO must hide tracked hours, including the general D/N/L controls.');
    await page.locator('[data-entry-form] [type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.equal((await deductions(page)).length, 0, 'Saving DO must not deduct hours.');
    await openCell(page, '4:2026-10-04');
    await assertHoursCollapsed(page);
    await toggleHours(page);
    await page.waitForSelector('[data-do-hours-hours]');
    const doType = page.getByRole('combobox', { name: 'Hours type', exact: true });
    assert.equal(await doType.isVisible(), true, 'Show the hours type even when only DO applies.');
    assert.equal(await doType.inputValue(), 'do');
    assert.equal(await doType.isDisabled(), true);
    assert.equal(await page.locator('[data-do-hours-direction]').count(), 0, 'DO has a fixed direction.');
    await assertHoursButton(page);
    assert.equal(await page.locator('[data-do-hours-source] option').count(), 2);
    await page.locator('[data-do-hours-source]').selectOption('2');
    await page.locator('[data-do-hours-hours]').fill('2');
    await page.locator('[data-do-hours-minutes]').fill('30');
    await toggleHours(page);
    await assertHoursCollapsed(page);
    assert.equal((await deductions(page)).length, 0, 'Collapsing the section must not submit a deduction.');
    await toggleHours(page, true);
    assert.equal(await page.locator('[data-do-hours-hours]').inputValue(), '2', 'Collapsing should preserve the unsaved amount.');
    assert.equal(await page.locator('[data-do-hours-minutes]').inputValue(), '30');
    assert.equal(await page.locator('[data-do-hours-source]').inputValue(), '2');
    await page.locator('[data-save-do-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-save-do-hours]').textContent === 'Update deduction');
    assert.equal(await doType.isDisabled(), true, 'Saving hours should leave the only hours type disabled.');
    await assertHoursButton(page);
    await toggleHours(page);
    assert.equal(await page.locator('[data-rota-hours-status]').isVisible(), true, 'Saved deduction status should remain visible when collapsed.');
    await toggleHours(page);
    assert.deepEqual((await deductions(page))[0].payload, { staff_id: 4, date: '2026-10-04', entry_id: 0, minutes: 150, debtor_user_id: 2 });
    assert.equal(await page.locator('[data-entry-dialog]').evaluate((dialog) => dialog.open), true, 'Saving hours should keep the cell editor open.');
    const bounds = await hoursGroup(page).boundingBox();
    assert.ok(bounds.x >= -1 && bounds.x + bounds.width <= viewport.width + 1, 'The hours panel overflows the mobile dialog.');
    await page.locator('[data-do-hours-minutes]').fill('99');
    await page.locator('[data-save-do-hours]').click();
    assert.equal((await deductions(page)).length, 1, 'Invalid minutes reached the server.');
    await page.locator('[data-do-hours-minutes]').fill('15');
    await page.evaluate(() => { window.__failPost = true; });
    await page.locator('[data-save-do-hours]').click();
    await page.waitForFunction(() => !document.querySelector('[data-save-do-hours]').disabled);
    assert.equal(await page.locator('[data-do-hours-hours]').inputValue(), '2');
    assert.equal(await page.locator('[data-do-hours-minutes]').inputValue(), '15');
    assert.equal(await page.locator('[data-do-hours-source]').inputValue(), '2');
    await page.evaluate(() => { window.__failPost = false; });
    await page.locator('[data-save-do-hours]').click();
    await page.waitForFunction(() => window.__deductions['4:2026-10-04'].minutes === 135);
    assert.equal((await deductions(page)).at(-1).payload.entry_id, 1, 'An edit must carry the last loaded deduction identity.');
    await page.locator('[data-remove-do-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-save-do-hours]').textContent === 'Deduct hours');
    assert.equal((await deductions(page)).at(-1).payload.minutes, 0);
    assert.equal(await page.locator('[data-entry-form] [name="type_code"]').inputValue(), 'DO');
    const beforeShiftSave = (await deductions(page)).length;
    await page.locator('[data-entry-form] [name="note"]').fill('Normal DO details');
    await page.locator('[data-entry-form] [type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.equal((await deductions(page)).length, beforeShiftSave, 'Normal shift saving unexpectedly submitted hours.');
    await page.evaluate(() => { window.__failGet = true; });
    await openCell(page, '4:2026-10-03');
    await assertHoursCollapsed(page);
    await toggleHours(page);
    await page.waitForSelector('[data-retry-do-hours]:not([hidden])');
    assert.equal(await page.locator('[data-save-do-hours]').isDisabled(), true);
    await page.evaluate(() => { window.__failGet = false; });
    await page.locator('[data-retry-do-hours]').click();
    await page.waitForSelector('[data-do-hours-hours]');
    await page.locator('[data-entry-mode="text"]').click();
    assert.equal(await hoursGroup(page).isVisible(), false);
    await page.locator('[data-entry-mode="shift"]').click();
    assert.equal(await page.locator('[data-do-hours-hours]').isVisible(), true);
    await closeCell(page);
    await page.evaluate(() => { window.__delayGet = true; });
    await openCell(page, '4:2026-10-03');
    await page.waitForFunction(() => typeof window.__finishGet === 'function');
    await closeCell(page);
    await page.evaluate(() => { window.__delayGet = false; });
    await openCell(page, '1:2026-10-03');
    await assertHoursCollapsed(page);
    await toggleHours(page);
    await page.waitForFunction(() => document.querySelector('[data-do-hours-help]').textContent.includes('Link this rota person'));
    await page.evaluate(() => { window.__finishGet(); });
    await page.waitForTimeout(50);
    assert.equal(await page.locator('[data-do-hours-hours]').isVisible(), false, 'A stale response populated a different cell’s balances.');
    assert.equal(await page.locator('[data-save-do-hours]').isDisabled(), true);
    await closeCell(page);

    await openCell(page, '4:2026-10-05');
    await setExtraDuty(page, true);
    assert.deepEqual(await hoursModes(page), ['shift'], 'Unsaved Extra duty must not offer credits.');
    await page.locator('[data-entry-form] [type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.equal((await credits(page)).length, 0, 'Saving Extra duty must not automatically add hours.');
    await openCell(page, '4:2026-10-05');
    await assertHoursCollapsed(page, 'extra');
    await toggleHours(page, false, 'extra');
    await page.waitForSelector('[data-extra-hours-hours]');
    await assertHoursButton(page, 'extra');
    assert.equal(await page.locator('[data-save-extra-hours]').textContent(), 'Add hours');
    await page.locator('[data-extra-hours-source]').selectOption('3');
    await page.locator('[data-extra-hours-hours]').fill('1');
    await page.locator('[data-extra-hours-minutes]').fill('45');
    await page.locator('[data-entry-mode="text"]').click();
    assert.equal(await hoursGroup(page).isVisible(), false);
    await page.locator('[data-entry-mode="shift"]').click();
    assert.equal(await page.locator('[data-extra-hours-hours]').inputValue(), '1', 'Changing mode lost the unsaved credit amount.');
    await page.locator('[data-save-extra-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-save-extra-hours]').textContent === 'Update credit');
    assert.deepEqual((await credits(page))[0].payload, { staff_id: 4, date: '2026-10-05', entry_id: 0, minutes: 105, debtor_user_id: 3 });
    assert.equal(await page.locator('[data-entry-dialog]').evaluate((dialog) => dialog.open), true);
    await toggleHours(page, false, 'extra');
    assert.equal(await page.locator('[data-rota-hours-status]').isVisible(), true, 'Credit status disappeared when collapsed.');
    await toggleHours(page, true, 'extra');
    const extraBounds = await hoursGroup(page).boundingBox();
    assert.ok(extraBounds.x >= -1 && extraBounds.x + extraBounds.width <= viewport.width + 1, 'The Extra duty panel overflows the dialog.');
    await page.locator('[data-extra-hours-minutes]').fill('99');
    await page.locator('[data-save-extra-hours]').click();
    assert.equal((await credits(page)).length, 1, 'Invalid credit minutes reached the server.');
    await page.locator('[data-extra-hours-minutes]').fill('15');
    await page.evaluate(() => { window.__failPost = true; });
    await page.locator('[data-save-extra-hours]').click();
    await page.waitForFunction(() => !document.querySelector('[data-save-extra-hours]').disabled);
    assert.equal(await page.locator('[data-extra-hours-minutes]').inputValue(), '15', 'A failed credit save lost its draft.');
    assert.equal(await page.locator('[data-retry-extra-hours]').isVisible(), true);
    await page.evaluate(() => { window.__failPost = false; window.__creditStatus = 'pending'; });
    await page.locator('[data-save-extra-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Awaiting approval');
    assert.equal((await credits(page)).at(-1).payload.entry_id, 1);
    await page.evaluate(() => { window.__creditStatus = 'approved'; window.__creditScheduled = true; });
    await page.locator('[data-extra-hours-minutes]').fill('30');
    await page.locator('[data-save-extra-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Scheduled');
    await page.locator('[data-remove-extra-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-save-extra-hours]').textContent === 'Add hours');
    assert.equal((await credits(page)).at(-1).payload.minutes, 0);
    assert.equal(await page.locator('[name="extra_duty"]').isChecked(), true, 'Removing credit unticked Extra duty.');
    await setExtraDuty(page, false);
    assert.deepEqual(await hoursModes(page), ['shift']);
    assert.equal(await hoursMode(page).isDisabled(), true);
    await setExtraDuty(page, true);
    assert.deepEqual(await hoursModes(page), ['shift', 'extra']);
    assert.equal(await hoursMode(page).isEnabled(), true);
    await selectHoursMode(page, 'extra');
    assert.equal(await page.locator('[data-extra-hours-hours]').isVisible(), true);
    await closeCell(page);
    await page.evaluate(() => { window.__delayGet = true; window.__finishGet = null; });
    await openCell(page, '4:2026-10-05');
    await toggleHours(page, false, 'extra');
    await page.waitForFunction(() => typeof window.__finishGet === 'function');
    await closeCell(page);
    await page.evaluate(() => { window.__delayGet = false; });
    await openCell(page, '1:2026-10-04');
    await toggleHours(page, false, 'extra');
    await page.waitForFunction(() => document.querySelector('[data-extra-hours-help]').textContent.includes('Link this rota person'));
    await page.evaluate(() => { window.__finishGet(); });
    await page.waitForTimeout(50);
    assert.equal(await page.locator('[data-extra-hours-hours]').isVisible(), false, 'An old credit request populated another person’s editor.');
    assert.equal(await page.locator('[data-save-extra-hours]').isDisabled(), true);
    await closeCell(page);

    for (const [date, code] of [['2026-10-07', 'D'], ['2026-10-08', 'N'], ['2026-10-09', 'L']]) {
      await openCell(page, `4:${date}`);
      assert.equal(await hoursGroup(page).isVisible(), true, `A saved normal ${code} shift should offer hours without modifiers.`);
      assert.deepEqual(await hoursModes(page), ['shift']);
      await assertHoursCollapsed(page, 'shift');
      await toggleHours(page, true, 'shift');
      assert.equal(await hoursMode(page).isVisible(), true);
      assert.equal(await hoursMode(page).isDisabled(), true);
      await assertHoursButton(page, 'shift');
      await page.locator('[data-shift-hours-hours]').fill('1');
      await page.locator('[data-shift-hours-minutes]').fill('15');
      const before = await page.evaluate(() => window.__requests.filter(request => request.path === '/api/rota/shift-hours' && request.payload).length);
      await toggleHours(page, false, 'shift');
      assert.equal(await page.evaluate(() => window.__requests.filter(request => request.path === '/api/rota/shift-hours' && request.payload).length), before, 'Opening/collapsing general hours must not record hours.');
      await toggleHours(page, true, 'shift');
      await page.locator('[data-save-shift-hours]').click();
      await page.waitForFunction(date => window.__modifierHours.shift[`4:${date}`]?.minutes === 75, date);
      await hoursSign(page, 'shift', 'Deduct hours').check();
      assert.equal(await page.locator('[data-shift-hours-source-label]').textContent(), 'Deduct from');
      await page.locator('[data-shift-hours-source]').selectOption('3');
      await page.locator('[data-save-shift-hours]').click();
      await page.waitForFunction(date => window.__modifierHours.shift[`4:${date}`]?.direction === 'remove', date);
      await page.locator('[data-shift-hours-minutes]').fill('99');
      const sent = await page.evaluate(() => window.__requests.length);
      await page.locator('[data-save-shift-hours]').click();
      assert.equal(await page.evaluate(() => window.__requests.length), sent, 'Invalid minutes must not reach the API.');
      await page.locator('[data-shift-hours-minutes]').fill('30');
      await hoursSign(page, 'shift', 'Increase hours').check();
      await page.evaluate(() => { window.__failPost = true; });
      await page.locator('[data-save-shift-hours]').click();
      await page.waitForFunction(() => !document.querySelector('[data-save-shift-hours]').disabled);
      assert.equal(await page.locator('[data-shift-hours-minutes]').inputValue(), '30');
      assert.equal(await page.locator('[data-shift-hours-source]').inputValue(), '3');
      await page.evaluate(() => { window.__failPost = false; window.__modifierStatus = 'pending'; });
      await page.locator('[data-save-shift-hours]').click();
      await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Awaiting approval');
      await page.evaluate(() => { window.__modifierStatus = 'approved'; window.__modifierScheduled = true; });
      await page.locator('[data-save-shift-hours]').click();
      await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Scheduled');
      const bounds = await hoursGroup(page).boundingBox();
      assert.ok(bounds.x >= -1 && bounds.x + bounds.width <= viewport.width + 1, 'General shift hours overflowed the dialog.');
      if (process.env.ERC_ROTA_HOURS_OUTPUT && code === 'D') await page.locator('[data-entry-dialog]').screenshot({ path: resolve(process.env.ERC_ROTA_HOURS_OUTPUT, `rota-general-hours-${viewport.width}.png`), animations: 'disabled' });
      await page.locator('[data-remove-shift-hours]').click();
      await page.waitForFunction(date => window.__modifierHours.shift[`4:${date}`].minutes === 0, date);
      assert.equal(await page.locator('[name="type_code"]').inputValue(), code, 'Removing general hours changed the shift.');
      await page.evaluate(() => { window.__modifierScheduled = false; });
      await closeCell(page);
    }
    await openCell(page, '4:2026-10-03');
    assert.deepEqual(await hoursModes(page), ['do'], 'DO should retain only its existing dedicated controls.');
    await closeCell(page);
    await page.evaluate(() => { window.__delayShiftGet = true; });
    await openCell(page, '4:2026-10-07');
    await closeCell(page);
    await page.evaluate(() => { window.__delayShiftGet = false; });
    await openCell(page, '1:2026-10-04');
    await page.evaluate(() => { window.__finishShiftGet(); });
    await toggleHours(page, true, 'shift');
    assert.equal(await page.locator('[data-shift-hours-hours]').isVisible(), false, 'A stale response filled another person’s hours editor.');
    assert.equal(await page.locator('[data-save-shift-hours]').isDisabled(), true);
    await closeCell(page);

    await openCell(page, '4:2026-10-06');
    await setModifier(page, 'shift_swap', true);
    await setModifier(page, 'pattern_changed', true);
    assert.deepEqual(await hoursModes(page), ['shift'], 'Unsaved SS and CS must not offer hours changes.');
    await page.locator('[data-entry-form] [type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    await openCell(page, '4:2026-10-06');
    assert.deepEqual(await hoursModes(page), ['shift', 'ss', 'cs']);
    await assertHoursCollapsed(page, 'shift');
    const summaryBounds = await hoursGroup(page).locator('summary').boundingBox();
    assert.ok(summaryBounds.height <= 42, 'The collapsed controls should fit on one compact line.');
    await toggleHours(page, false, 'ss');
    assert.equal(await page.getByRole('combobox', { name: 'Hours type', exact: true }).count(), 1);
    await page.locator('[data-ss-hours-hours]').fill('3');
    await page.locator('[data-ss-hours-minutes]').fill('15');
    await selectHoursMode(page, 'cs');
    await page.locator('[data-cs-hours-hours]').fill('4');
    await selectHoursMode(page, 'ss');
    assert.equal(await page.locator('[data-ss-hours-hours]').inputValue(), '3', 'Switching type must preserve the shift-swap draft.');
    assert.equal(await page.locator('[data-cs-hours-hours]').isVisible(), false, 'Only the chosen field group is visible.');
    await selectHoursMode(page, 'cs');
    assert.equal(await page.locator('[data-cs-hours-hours]').inputValue(), '4');
    const increase = hoursSign(page, 'cs', 'Increase hours');
    const deduct = hoursSign(page, 'cs', 'Deduct hours');
    await increase.press('ArrowRight');
    assert.equal(await deduct.isChecked(), true, 'Arrow keys should change the sign.');
    assert.equal(await page.locator('[data-save-cs-hours]').textContent(), 'Deduct hours');
    const postsBeforeEnter = await page.evaluate(() => window.__requests.filter(request => request.payload).length);
    await deduct.press('Enter');
    assert.equal(await page.evaluate(() => window.__requests.filter(request => request.payload).length), postsBeforeEnter,
      'Using the sign controls should not save the shift or its hours.');
    await deduct.press('ArrowLeft');
    assert.equal(await increase.isChecked(), true);
    const controlLayout = await hoursBody(page).evaluate((body) => {
      const dropdowns = [body.querySelector('[data-rota-hours-mode]'), body.querySelector('[data-cs-hours-source]')];
      const sign = body.querySelector('[data-cs-hours-direction]');
      const hours = body.querySelector('[data-cs-hours-hours]');
      const minutes = body.querySelector('[data-cs-hours-minutes]');
      const measure = document.createElement('canvas').getContext('2d');
      const dropdownsFit = dropdowns.every((select) => {
        const style = getComputedStyle(select);
        measure.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
        const textWidth = measure.measureText(select.selectedOptions[0].textContent).width;
        return textWidth <= select.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight) + 1;
      });
      const signBounds = sign.getBoundingClientRect();
      const hourBounds = hours.getBoundingClientRect();
      return {
        fits: body.scrollWidth <= body.clientWidth + 1,
        dropdownsFit,
        signGap: hourBounds.left - signBounds.right,
        signOffset: Math.abs(hourBounds.bottom - signBounds.bottom),
        controlRows: new Set([...dropdowns, hours, minutes].map(control => Math.round(control.getBoundingClientRect().top))).size,
      };
    });
    if (process.env.ERC_ROTA_HOURS_OUTPUT) await hoursGroup(page).screenshot({ path: resolve(process.env.ERC_ROTA_HOURS_OUTPUT, `rota-compact-hours-${viewport.width}.png`), animations: 'disabled' });
    assert.equal(controlLayout.fits, true, 'The tracked-hours fields overflow the popup.');
    assert.equal(controlLayout.dropdownsFit, true, 'The chosen hours type or balance is clipped.');
    assert.ok(controlLayout.signGap >= 0 && controlLayout.signGap <= 7 && controlLayout.signOffset <= 1, 'The signs should sit next to the hours field.');
    assert.ok(controlLayout.controlRows <= (viewport.width > 800 ? 1 : 2), 'The fields should share rows.');
    await toggleHours(page, false, 'cs');
    for (const prefix of ['ss', 'cs']) {
      const panel = page.locator(`[data-${prefix}-hours-panel]`);
      const increase = hoursSign(page, prefix, 'Increase hours');
      const deduct = hoursSign(page, prefix, 'Deduct hours');
      const save = panel.locator(`[data-save-${prefix}-hours]`);
      const hours = panel.locator(`[data-${prefix}-hours-hours]`);
      const minutes = panel.locator(`[data-${prefix}-hours-minutes]`);
      await assertHoursCollapsed(page, prefix);
      await toggleHours(page, true, prefix);
      await assertHoursButton(page, prefix);
      assert.equal(await increase.isChecked(), true);
      assert.equal(await save.textContent(), 'Increase hours');
      await hours.fill('1');
      await minutes.fill('15');
      await save.click();
      await page.waitForFunction((prefix) => document.querySelector(`[data-save-${prefix}-hours]`).textContent === 'Update hours', prefix);
      await deduct.check();
      assert.equal(await panel.locator(`[data-${prefix}-hours-source-label]`).textContent(), 'Deduct from');
      assert.match(await panel.locator(`[data-${prefix}-hours-available]`).textContent(), /Projected:.*owes/);
      assert.equal(await minutes.inputValue(), '15', 'Changing direction discarded the unsaved amount.');
      await panel.locator(`[data-${prefix}-hours-source]`).selectOption('3');
      await save.click();
      await page.waitForFunction((prefix) => window.__modifierHours[prefix]['4:2026-10-06'].direction === 'remove', prefix);
      assert.equal(await deduct.isChecked(), true);
      await increase.check();
      assert.equal(await panel.locator(`[data-${prefix}-hours-source-label]`).textContent(), 'Hours owed by');
      await page.evaluate(() => { window.__failPost = true; });
      await save.click();
      await page.waitForFunction((prefix) => !document.querySelector(`[data-save-${prefix}-hours]`).disabled, prefix);
      assert.equal(await increase.isChecked(), true);
      assert.equal(await minutes.inputValue(), '15');
      await page.evaluate(() => { window.__failPost = false; window.__modifierStatus = 'pending'; });
      await save.click();
      await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Awaiting approval');
      await page.evaluate(() => { window.__modifierStatus = 'approved'; window.__modifierScheduled = true; });
      await deduct.check();
      await minutes.fill('30');
      await save.click();
      await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Scheduled');
      const bounds = await hoursGroup(page).boundingBox();
      assert.ok(bounds.x >= -1 && bounds.x + bounds.width <= viewport.width + 1);
      await panel.locator(`[data-remove-${prefix}-hours]`).click();
      await page.waitForFunction((prefix) => document.querySelector(`[data-save-${prefix}-hours]`).textContent === 'Deduct hours', prefix);
      await increase.check();
      assert.equal(await save.textContent(), 'Increase hours');
      await toggleHours(page, false, prefix);
      await assertHoursCollapsed(page, prefix);
      await page.evaluate(() => { window.__modifierScheduled = false; });
    }
    const changes = await page.evaluate(() => window.__requests.filter((request) => /\/(shift-swap|pattern-change)-hours$/.test(request.path) && request.payload));
    for (const name of ['shift-swap', 'pattern-change']) {
      const posts = changes.filter((request) => request.path.includes(name));
      assert.deepEqual(posts.map((request) => request.payload.direction), ['add', 'remove', 'add', 'add', 'remove', 'remove']);
      assert.equal(posts.at(-1).payload.minutes, 0);
    }
    await closeCell(page);
    await page.evaluate(() => { window.__zeroBalance = true; });
    for (const [prefix, key] of [['shift', '4:2026-10-07'], ['do', '4:2026-10-03'], ['ss', '4:2026-10-06'], ['cs', '4:2026-10-06']]) {
      await openCell(page, key);
      await toggleHours(page, true, prefix);
      const panel = page.locator(`[data-${prefix}-hours-panel]`);
      const deduct = hoursSign(page, prefix, 'Deduct hours');
      if (await deduct.count()) await deduct.check();
      const source = panel.locator(`[data-${prefix}-hours-source]`);
      await source.selectOption('');
      await panel.locator(`[data-${prefix}-hours-hours]`).fill('3');
      await panel.locator(`[data-${prefix}-hours-minutes]`).fill('0');
      assert.match(await panel.locator(`[data-${prefix}-hours-available]`).textContent(), /Projected: Rota Manager owes Company 3h/);
      await panel.locator(`[data-save-${prefix}-hours]`).click();
      await page.waitForFunction(prefix => !document.querySelector(`[data-save-${prefix}-hours]`).disabled, prefix);
      assert.match(await panel.locator(`[data-${prefix}-hours-available]`).textContent(), /Rota Manager owes Company 3h/);
      if (process.env.ERC_ROTA_HOURS_OUTPUT && prefix === 'shift') await page.locator('[data-entry-dialog]').screenshot({ path: resolve(process.env.ERC_ROTA_HOURS_OUTPUT, `rota-negative-hours-${viewport.width}.png`), animations: 'disabled' });
      const colleague = await source.locator('option').last().getAttribute('value');
      const colleagueName = await source.locator('option').last().textContent();
      await source.selectOption(colleague);
      assert.ok((await panel.locator(`[data-${prefix}-hours-available]`).textContent()).includes(`Rota Manager owes ${colleagueName.split(' · ')[0]} 3h`));
      await panel.locator(`[data-save-${prefix}-hours]`).click();
      await page.waitForFunction(prefix => !document.querySelector(`[data-save-${prefix}-hours]`).disabled, prefix);
      await panel.locator(`[data-remove-${prefix}-hours]`).click();
      await page.waitForFunction(prefix => document.querySelector(`[data-${prefix}-hours-hours]`).value === '0', prefix);
      assert.match(await panel.locator(`[data-${prefix}-hours-available]`).textContent(), /Projected: No hours owed/);
      await closeCell(page);
    }
    const offPosts = () => page.evaluate(() => window.__requests.filter(request => request.path === '/api/rota/off-hours' && request.payload));
    await openCell(page, '4:2026-10-10');
    await page.locator('[data-shift-chooser] [data-code="OFF"]').click();
    assert.equal(await hoursGroup(page).isVisible(), false, 'An unsaved OFF shift must not offer a deduction.');
    await page.locator('[data-entry-form] [type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.deepEqual(await offPosts(), [], 'Saving OFF must not deduct hours.');
    await openCell(page, '4:2026-10-10');
    await toggleHours(page, true, 'off');
    assert.deepEqual(await hoursModes(page), ['off']);
    assert.equal(await hoursMode(page).isDisabled(), true);
    assert.equal(await page.locator('[data-off-hours-direction]').count(), 0, 'OFF has a fixed deduction direction.');
    assert.equal(await page.locator('[data-off-hours-source-label]').textContent(), 'Deduct from');
    await page.locator('[data-off-hours-source]').selectOption('3');
    await page.locator('[data-off-hours-minutes]').fill('45');
    await page.locator('[data-save-off-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-save-off-hours]').textContent === 'Update deduction');
    assert.deepEqual((await offPosts())[0].payload, { staff_id: 4, date: '2026-10-10', entry_id: 0, minutes: 45, debtor_user_id: 3 });
    await page.locator('[data-remove-off-hours]').click();
    await page.waitForFunction(() => document.querySelector('[data-save-off-hours]').textContent === 'Deduct hours');
    assert.equal((await offPosts()).at(-1).payload.minutes, 0);
    assert.equal(await page.locator('[name="type_code"]').inputValue(), 'OFF');
    await closeCell(page);
    assert.deepEqual(errors, []);
    console.log(`Shared D/N/L and DO/OFF/Extra/SS/CS controls: directions, explicit saves, approval/dates, preserved drafts and layout passed at ${viewport.width}×${viewport.height}.`);
    await page.close();
  }
  const page = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
  const errors = await initialise(page);
  await openCell(page, '4:2026-10-03');
  await assertHoursCollapsed(page);
  await toggleHours(page, true);
  await page.waitForSelector('[data-do-hours-hours]');
  assert.equal(await page.locator('[data-entry-form]').evaluate((form) => form.getAnimations().length), 0);
  assert.equal(await hoursBody(page).evaluate((body) => body.getAnimations().length), 0);
  assert.deepEqual(errors, []);
  console.log('Reduced-motion DO editor passed.');
  await closeCell(page);
  await openCell(page, '4:2026-10-05');
  await setExtraDuty(page, true);
  await page.locator('[data-entry-form] [type="submit"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
  await openCell(page, '4:2026-10-05');
  await assertHoursCollapsed(page, 'extra');
  await toggleHours(page, true, 'extra');
  assert.equal(await hoursBody(page).evaluate((body) => body.getAnimations().length), 0);
  console.log('Reduced-motion Extra duty editor passed.');
  await closeCell(page);
  await openCell(page, '4:2026-10-06');
  await setModifier(page, 'shift_swap', true);
  await setModifier(page, 'pattern_changed', true);
  await page.locator('[data-entry-form] [type="submit"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
  await openCell(page, '4:2026-10-06');
  for (const prefix of ['ss', 'cs']) {
    await assertHoursCollapsed(page, prefix);
    await toggleHours(page, true, prefix);
    await hoursSign(page, prefix, 'Deduct hours').check();
    assert.equal(await page.locator(`[data-save-${prefix}-hours]`).textContent(), 'Deduct hours');
    assert.equal(await hoursBody(page).evaluate((body) => body.getAnimations().length), 0);
    await toggleHours(page, true, prefix);
  }
  console.log('Reduced-motion SS/CS direction controls passed.');
  await closeCell(page);
  await openCell(page, '4:2026-10-07');
  await assertHoursCollapsed(page, 'shift');
  await toggleHours(page, true, 'shift');
  assert.equal(await hoursBody(page).evaluate(body => body.getAnimations().length), 0);
  console.log('Reduced-motion normal D/N/L shift hours passed.');
  const saveHours = page.locator('[data-save-shift-hours]');
  const help = page.locator('[data-shift-hours-help]');
  const minutes = page.locator('[data-shift-hours-minutes]');
  const reply = page.locator('[data-entry-form] [name="pending_confirmation"]');
  await setModifier(page, 'pending_confirmation', true);
  assert.equal(await saveHours.isDisabled(), true);
  assert.match(await help.textContent(), /Save the shift’s reply status/);
  await page.locator('[data-entry-form] [type="submit"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
  await openCell(page, '4:2026-10-07');
  await toggleHours(page, true, 'shift');
  assert.equal(await reply.isChecked(), true);
  assert.match(await help.textContent(), /on hold until the shift is confirmed/);
  await minutes.fill('15');
  assert.match(await page.locator('[data-shift-hours-available]').textContent(), /Balance before these hours.*10h/);
  await saveHours.click();
  await page.waitForFunction(() => document.querySelector('[data-rota-hours-status]').textContent === 'Awaiting reply');
  assert.deepEqual(errors, []);
  console.log('Awaiting reply in the Rota editor: save order, accurate projection and held status passed.');
  await page.close();
} finally {
  await browser.close();
}
