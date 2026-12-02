import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const php = 'D:/Tools/php-8.5.11/php.exe';
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });

try {
  for (const [layout, width] of [['classic', 1440], ['sticky', 320]]) {
    const fixture = JSON.parse(execFileSync(php, ['tests/test_rota_position_accounts.php'], {
      cwd: root, encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout },
    }));
    const [monday, tuesday, saturday, nextMonday] = (() => {
      const index = fixture.data.days.findIndex(({ date }) => new Date(date + 'T12:00:00Z').getUTCDay() === 1);
      return [0, 1, 5, 7].map(offset => fixture.data.days[index + offset].date);
    })();
    const page = await browser.newPage({ viewport: { width, height: 920 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.stack));
    await page.route('https://rota-working-hours.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
    await page.goto('https://rota-working-hours.test/rota');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '0';
      document.body.dataset.sessionIdleMinutes = '0';
      document.querySelector('#rotaApp').dataset.manageTeam = 'false';
      localStorage.setItem('erc-hub-rota-view', 'month');
      localStorage.setItem('erc-hub-rota-fit-month', 'false');
      window.EventSource = class {
        addEventListener(name, listener) {
          if (name === 'rota') window.rotaLive = listener;
        }
        close() {}
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(({ data, monday, tuesday, saturday, nextMonday }) => {
      const staff = data.staff.find(person => person.id === 101);
      const first = staff.assignments[0];
      staff.assignments = [
        { ...first, uses_office_hours: true, ends_on: saturday },
        { ...first, id: first.id + 500, user_id: 90, display_name: 'Shift Worker', starts_on: nextMonday, ends_on: null, uses_office_hours: false },
      ];
      const types = Object.fromEntries(data.shift_types.map(type => [type.code, type]));
      const templateEntry = Object.values(data.entries).find(entry => entry.staff_id === 101);
      function makeEntry(date, code) {
        const type = types[code];
        return {
          ...templateEntry, staff_id: 101, shift_date: date, type_code: code, display_code: code,
          rota_effect: type.rota_effect, type_name: type.name, color: type.color, text_color: type.text_color,
          work_start_time: null, work_end_time: null,
        };
      }
      for (const [day, code] of [[monday, 'D'], [tuesday, 'N'], [saturday, 'D'], [nextMonday, 'D']]) {
        data.entries['101:' + day] = makeEntry(day, code);
      }
      window.rotaWrites = [];
      window.changeOfficeDefaults = (start, end) => {
        data.working_hours_defaults.office_weekday = { start, end };
        data.revision++;
        window.rotaLive({ data: JSON.stringify({ revision: data.revision }) });
        return data.revision;
      };
      window.ERCHub.api = async (path, options = {}) => {
        if (path.startsWith('/api/rota/month?')) {
          window.lastMonthRevision = data.revision;
          return { data: structuredClone(data) };
        }
        if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
        if (path === '/api/rota/staff/temporary') return { staff: [] };
        if (path === '/api/rota/cell') {
          const body = options.body;
          const key = body.staff_id + ':' + body.date;
          const previous = data.entries[key];
          const saved = {
            ...makeEntry(body.date, body.type_code),
            ...(previous.type_code === body.type_code ? previous : {}), ...body,
          };
          data.entries[key] = saved;
          window.rotaWrites.push(body);
          return { cell: saved };
        }
        if (path.includes('/hours') || path.includes('/shift-hours')) return { data: { options: [] } };
        throw new Error('Unexpected Rota working hours request: ' + path);
      };
      window.ERCHub.toast = () => {};
    }, { data: fixture.data, monday, tuesday, saturday, nextMonday });
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });

    const dialog = page.locator('[data-entry-dialog]');
    const controls = dialog.locator('[data-rota-working-hours]');
    const shiftType = controls.getByLabel('Shift Type');
    const start = controls.locator('[name="work_start_time"]');
    const end = controls.locator('[name="work_end_time"]');
    const reset = controls.locator('[data-reset-working-hours]');
    const summary = controls.locator('output');
    const open = async date => {
      const cell = page.locator('.rota-cell-button[data-cell-key="101:' + date + '"]');
      await cell.waitFor({ state: 'attached' });
      await cell.dispatchEvent('dblclick');
      await dialog.waitFor();
    };
    const dismiss = () => dialog.locator('.dialog-head [data-dialog-close]').click();
    const save = async () => {
      await dialog.locator('[type=submit]').click();
      await dialog.waitFor({ state: 'hidden' });
    };
    async function expectHours(startTime, endTime, text) {
      assert.equal(await start.inputValue(), startTime);
      assert.equal(await end.inputValue(), endTime);
      assert.equal(await summary.textContent(), text);
    }
    async function expectFixedNightType() {
      assert.equal(await shiftType.isVisible(), true);
      assert.equal(await shiftType.isDisabled(), true);
      assert.equal(await shiftType.locator('option:checked').textContent(), 'Shift Work');
    }
    async function expectCompactWorkingHours({ overnight = false } = {}) {
      assert.ok((await shiftType.boundingBox()).x < (await start.boundingBox()).x, 'Shift Type must appear left of Working Hours.');
      const bounds = await controls.evaluate(row => ({
        height: row.getBoundingClientRect().height,
        overflow: row.scrollWidth - row.clientWidth,
      }));
      const maxHeight = width === 320 ? (overnight ? 84 : 66) : 44;
      assert.ok(bounds.height <= maxHeight && bounds.overflow <= 1,
        'Working Hours must fit compactly inside the popup: ' + JSON.stringify(bounds));
    }

    await open(tuesday);
    await expectHours('17:30', '05:30', '12h · Next Day');
    await expectFixedNightType();
    await expectCompactWorkingHours({ overnight: true });
    await dismiss();
    await open(saturday);
    await expectHours('05:30', '17:30', '12h');
    assert.equal(await shiftType.locator('option:checked').textContent(), 'Office (Default)');
    await dismiss();
    await open(nextMonday);
    await expectHours('05:30', '17:30', '12h');
    assert.equal(await shiftType.locator('option:checked').textContent(), 'Shift Work (Default)');
    await dismiss();
    await open(monday);
    await expectHours('08:30', '17:30', '9h');
    assert.equal(await shiftType.locator('option:checked').textContent(), 'Office (Default)');
    await expectCompactWorkingHours();
    assert.equal(await reset.isVisible(), false);
    const setOfficeDefaults = (start, end) => page.evaluate(([a, b]) => window.changeOfficeDefaults(a, b), [start, end]);
    await setOfficeDefaults('09:00', '18:00');
    await page.waitForFunction(() => document.querySelector('#rota-work-start').value === '09:00');
    await expectHours('09:00', '18:00', '9h');

    await dialog.locator('[data-shift-chooser] [data-code="N"]').click();
    await expectHours('17:30', '05:30', '12h · Next Day');
    await expectFixedNightType();
    await dialog.locator('[data-shift-chooser] [data-code="D"]').click();
    assert.equal(await shiftType.isEnabled(), true);
    assert.equal(await shiftType.locator('option:checked').textContent(), 'Office (Default)');
    await start.fill('09:15');
    await end.fill('18:00');
    await expectHours('09:15', '18:00', '8h 45m');
    await save();
    assert.deepEqual(await page.evaluate(() => window.rotaWrites.map(item => [item.work_start_time, item.work_end_time])), [['09:15', '18:00']]);

    await open(monday);
    await expectHours('09:15', '18:00', '8h 45m');
    const revision = await setOfficeDefaults('08:45', '17:45');
    await page.waitForFunction(expected => window.lastMonthRevision === expected, revision);
    await expectHours('09:15', '18:00', '8h 45m');
    await end.fill('09:15');
    assert.equal(await end.evaluate(input => input.validity.customError), true);
    await reset.click();
    await expectHours('08:45', '17:45', '9h');
    await save();
    assert.deepEqual(await page.evaluate(() => window.rotaWrites.map(item => [item.work_start_time, item.work_end_time])),
      [['09:15', '18:00'], [null, null]]);

    await open(monday);
    await shiftType.selectOption('shift');
    await expectHours('05:30', '17:30', '12h');
    await start.fill('13:30');
    await expectHours('13:30', '17:30', '4h');
    await save();
    await open(monday);
    assert.equal(await shiftType.inputValue(), 'shift');
    await shiftType.selectOption('');
    await expectHours('13:30', '17:30', '4h');
    await save();
    assert.deepEqual(await page.evaluate(() => window.rotaWrites.slice(2).map(item => [
      item.work_shift_type, item.work_start_time, item.work_end_time,
    ])), [['shift', '13:30', '17:30'], [null, undefined, undefined]]);

    await open(monday);
    await dialog.locator('[data-entry-mode="text"]').click();
    assert.equal(await controls.isVisible(), false);
    assert.equal(await start.isDisabled(), true);
    await dismiss();

    await open(tuesday);
    await start.fill('18:15');
    await end.fill('06:45');
    await expectHours('18:15', '06:45', '12h 30m · Next Day');
    await save();
    const nightWrite = await page.evaluate(() => window.rotaWrites.at(-1));
    assert.equal(nightWrite.work_start_time, '18:15');
    assert.equal(nightWrite.work_end_time, '06:45');
    assert.equal(Object.hasOwn(nightWrite, 'work_shift_type'), false, 'The fixed Night type is display-only.');
    await open(tuesday);
    await expectHours('18:15', '06:45', '12h 30m · Next Day');
    await expectFixedNightType();
    await dismiss();
    assert.deepEqual(errors, []);
    await page.close();
    console.log('Rota working hours browser passed at ' + width + 'px in ' + layout + ' layout.');
  }

  const adminHtml = execFileSync(php, ['tests/test_rota_working_hours.php'], {
    cwd: root, encoding: 'utf8', env: { ...process.env, ERC_ADMIN_WORKING_HOURS_FIXTURE: '1' },
  });
  for (const width of [1280, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 920 }, locale: 'en-GB' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://rota-working-hours.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: adminHtml }));
    await page.goto('https://rota-working-hours.test/admin?tab=shifts');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addStyleTag({ path: resolve(root, 'public/assets/employee-shifts.css') });
    await page.evaluate(() => {
      const state = JSON.parse(document.querySelector('[data-admin-state]').content.textContent).employee_shifts;
      window.defaultWrites = [];
      window.blockWrites = [];
      window.ERCHub = {
        applyAvatar() {},
        async api(path, options = {}) {
          if (path === '/api/admin/employee-shifts') return { data: structuredClone(state) };
          if (path === '/api/admin/employee-shifts/shift-blocks' && options.method === 'POST') {
            window.blockWrites.push(options.body);
            Object.assign(state.shift_block_lengths, options.body);
            return { data: structuredClone(state.shift_block_lengths) };
          }
          if (path !== '/api/admin/employee-shifts/working-hours' || options.method !== 'POST') {
            throw new Error('Unexpected Admin Shifts request: ' + path);
          }
          window.defaultWrites.push(options.body);
          const times = Object.values(options.body);
          if (times.some(hours => hours.start === hours.end)) throw new Error('The shift start and end times must be different.');
          Object.assign(state.working_hours_defaults, options.body);
          return { data: structuredClone(state.working_hours_defaults) };
        },
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/employee-shifts.js') });

    const form = page.getByRole('form', { name: 'Default Working Hours' });
    const save = form.getByRole('button', { name: 'Save Defaults' });
    const nightStart = form.getByLabel('Night Start Time');
    const nightEnd = form.getByLabel('Night End Time');
    await form.waitFor();
    assert.equal(await save.isDisabled(), true);
    assert.equal(await form.getByLabel('Day Start Time', { exact: true }).inputValue(), '05:30');
    assert.equal(await form.getByLabel('Office Weekday Start Time').inputValue(), '08:30');
    assert.equal(await nightStart.inputValue(), '17:30');
    assert.equal(await nightEnd.inputValue(), '05:30');

    const overflow = await form.locator('.employee-shift-default-times').evaluateAll(
      rows => Math.max(...rows.map(row => row.scrollWidth - row.clientWidth)),
    );
    assert.ok(overflow <= 1, 'Default Working Hours must fit without overflow.');
    await nightStart.fill('18:30');
    await nightEnd.fill('18:30');
    await save.click();
    await form.getByText('The shift start and end times must be different.').waitFor();
    assert.equal(await nightEnd.inputValue(), '18:30', 'A validation error must keep the draft.');
    await nightEnd.fill('06:30');
    await page.getByRole('button', { name: 'Refresh' }).click();
    await page.getByText('Shift Assignments Updated').waitFor();
    assert.equal(await nightEnd.inputValue(), '06:30', 'Refreshing must keep unsaved working hours.');
    await save.click();
    await form.getByText('Default Working Hours Saved').waitFor();
    assert.equal(await save.isDisabled(), true);
    assert.deepEqual(await page.evaluate(() => window.defaultWrites.at(-1)), { night: { start: '18:30', end: '06:30' } });
    const blocks = page.getByRole('form', { name: 'Shift Blocks' });
    const blockSave = blocks.getByRole('button', { name: 'Save Block Lengths' });
    const dayLength = blocks.getByLabel('Shift Work block length');
    assert.equal(await dayLength.inputValue(), '4');
    assert.equal(await blocks.getByLabel('Office block length').inputValue(), '5');
    assert.equal(await blocks.getByRole('spinbutton').count(), 2, 'Day and Night should share one Shift Work length.');
    assert.equal(await blockSave.isDisabled(), true);
    await dayLength.fill('0');
    assert.equal(await blockSave.isDisabled(), true);
    await dayLength.fill('3');
    await blockSave.click();
    await blocks.getByText('Shift Block Lengths Saved').waitFor();
    assert.deepEqual(await page.evaluate(() => window.blockWrites.at(-1)), { shift: 3, office: 5 });
    assert.equal(await blockSave.isDisabled(), true);
    assert.ok(await blocks.evaluate(form => form.scrollWidth <= form.clientWidth + 1), 'Shift Blocks must fit even on mobile.');
    assert.deepEqual(errors, []);
    await page.close();
    console.log('Admin Working Hours browser passed at ' + width + 'px.');
  }
} finally {
  await browser.close();
}
