import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];

try {
  for (const [layout, width] of [['classic', 1440], ['sticky', 390]]) {
    const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_annual_leave.php'), '--fixture'], {
      encoding: 'utf8', env: { ...process.env, ERC_ROTA_FIXTURE_LAYOUT: layout },
    }));
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://annual-leave.test/**', route => route.fulfill({ contentType: 'text/html', body: fixture.html }));
    await page.goto(`https://annual-leave.test/rota?month=${fixture.data.month}`);
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '0';
      document.body.dataset.sessionIdleMinutes = '0';
      localStorage.setItem('erc-hub-rota-view', 'month');
      window.EventSource = class { addEventListener() {} close() {} };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(({ data }) => {
      window.annualLeaveWrites = [];
      const save = body => {
        const key = `${body.staff_id}:${body.date}`;
        const type = data.shift_types.find(item => item.code === body.type_code);
        const previous = data.entries[key];
        const historical = previous?.leave_count_state?.startsWith('historical');
        let status = previous?.leave_count_state;
        if (Object.hasOwn(body, 'leave_counted') && status !== 'request') {
          status = body.leave_counted ? (historical ? 'historical' : 'charged') : (historical ? 'historical_excluded' : null);
        }
        const cell = { ...previous, ...body, kind: 'shift', staff_id: body.staff_id, shift_date: body.date,
          type_name: type.name, rota_effect: type.rota_effect, leave_count_state: type.rota_effect === 'leave' ? status : null };
        data.entries[key] = cell;
        window.annualLeaveWrites.push(body);
        return cell;
      };
      window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path, options = {}) => {
        if (path.startsWith('/api/rota/month?')) return { data: structuredClone(data) };
        if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
        if (path === '/api/rota/staff/temporary') return { staff: [] };
        if (path === '/api/rota/cell') return { cell: save(options.body) };
        if (path === '/api/rota/cells/batch') return { cells: options.body.cells.map(save) };
        throw new Error(`Unexpected Rota request ${path}`);
      } };
    }, fixture);
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });

    const dialog = page.locator('[data-entry-dialog]');
    const panel = dialog.locator('[data-rota-annual-leave]');
    const toggle = panel.getByRole('checkbox', { name: 'Count Towards Leave', exact: true });
    const status = panel.getByRole('status');
    const open = async date => {
      const cell = page.locator(`.rota-cell-button[data-cell-key="8800:${date}"]`);
      await cell.waitFor();
      await cell.dispatchEvent('dblclick');
      await dialog.waitFor();
    };
    const save = async () => {
      await dialog.locator('[type="submit"]').click();
      await dialog.waitFor({ state: 'hidden' });
    };
    const lastWrite = () => page.evaluate(() => window.annualLeaveWrites.at(-1));
    await page.locator('[data-toggle-edit]').click();
    await open(fixture.historical);
    assert.equal(await toggle.isChecked(), true);
    assert.equal(await status.textContent(), 'Historical record');
    assert.ok(await panel.evaluate(element => element.scrollWidth <= element.clientWidth + 1));
    await toggle.uncheck();
    assert.equal(await status.textContent(), 'Clear on save');
    await save();
    assert.equal((await lastWrite()).leave_counted, false);
    await page.locator('[data-rota-undo]').click();
    await page.waitForFunction(() => window.annualLeaveWrites.at(-1).leave_counted === true);
    await open(fixture.historical);
    assert.equal(await toggle.isChecked(), true);
    assert.equal(await status.textContent(), 'Historical record');
    await dialog.locator('.dialog-head [data-dialog-close]').click();

    await open(fixture.approved);
    assert.equal(await toggle.isChecked(), true);
    assert.equal(await toggle.isDisabled(), true);
    assert.equal(await status.textContent(), 'Approved request');
    await save();
    assert.equal(Object.hasOwn(await lastWrite(), 'leave_counted'), false);

    await open(fixture.unmarked);
    assert.equal(await toggle.isChecked(), false);
    await toggle.check();
    assert.equal(await status.textContent(), 'Count 1 day on save');
    await save();
    assert.equal((await lastWrite()).leave_counted, true);
    await open(fixture.unmarked);
    assert.equal(await status.textContent(), '1 day counted');
    await dialog.locator('.dialog-head [data-dialog-close]').click();

    await open(fixture.working);
    await panel.waitFor({ state: 'hidden' });
    await dialog.locator('[data-shift-chooser] [data-code="L"]').click();
    await panel.waitFor();
    assert.equal(await toggle.isChecked(), false);
    await page.close();
    console.log(`Annual Leave editor ${layout} at ${width}px passed.`);
  }
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
