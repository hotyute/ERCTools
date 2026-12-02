import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/reminders-edit-fixture.php')], { encoding: 'utf8' });
const sprite = readFileSync(resolve(root, 'public/assets/hub-icons.svg'));
const iconNames = (scope) => scope.locator('svg[data-hub-icon]').evaluateAll((icons) => icons.map((icon) => icon.dataset.hubIcon));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, reducedMotion] of [[1440, 'no-preference'], [390, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://erc.test/**', (route) => new URL(route.request().url()).pathname === '/assets/hub-icons.svg'
      ? route.fulfill({ contentType: 'image/svg+xml', body: sprite })
      : route.fulfill({ contentType: 'text/html; charset=utf-8', body: markup }));
    await page.goto('https://erc.test/admin/reminders');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      const nativeInterval = window.setInterval;
      window.setInterval = (callback, delay, ...args) => {
        if (delay === 30000) { window.__reminderPoll = callback; return 1; }
        return nativeInterval(callback, delay, ...args);
      };
      document.body.dataset.notificationsLive = '0';
      document.body.dataset.sessionIdleMinutes = '0';
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      window.__reminderSaved = [];
      window.__reminderToasts = [];
      window.__reminderFail = false;
      window.__reminderState = JSON.parse(document.querySelector('[data-reminders-state]').content.textContent);
      window.ERCHub = { ...window.ERCHub,
        api: async (path, options) => {
          if (!options?.method) return { data: structuredClone(window.__reminderState) };
          if (window.__reminderFail) throw new Error('The reminder could not be saved. Try again.');
          const id = Number(path.split('/').at(-1));
          const schedule = window.__reminderState.schedules.find((item) => item.id === id);
          if (!schedule) throw new Error(`Unexpected API call: ${path}`);
          const body = options.body;
          Object.assign(schedule, body, {
            interval_days: body.frequency === 'every_n_days' ? body.interval_days : 1,
            recipients: body.recipient_user_ids.map((recipientId) => {
              const user = window.__reminderState.users.find((person) => person.id === recipientId);
              return { id: user.id, name: user.display_name, username: user.username, active: true };
            }),
          });
          window.__reminderSaved.push({ path, body });
          return { schedule: structuredClone(schedule) };
        },
        toast: (...args) => window.__reminderToasts.push(args),
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/admin-reminders.js') });
    const form = page.locator('[data-reminder-form]');
    const interval = form.locator('[name="interval_days"]');
    const frequency = form.locator('[name="frequency"]');
    const message = form.locator('[name="message"]');
    const submit = form.locator('[data-reminder-submit]');
    const edit = async (id) => {
      await page.locator(`[data-reminder-id="${id}"] [data-reminder-action="edit"]`).click();
      assert.equal(await form.locator('[name="id"]').inputValue(), String(id));
      assert.equal(await submit.getByText('Save reminder', { exact: true }).count(), 1);
      assert.deepEqual(await iconNames(submit), ['arrow-right']);
    };
    const save = async () => {
      const count = await page.evaluate(() => window.__reminderSaved.length);
      await submit.click();
      await page.waitForFunction((previous) => window.__reminderSaved.length > previous, count);
      await page.waitForFunction(() => document.querySelector('[data-reminder-form] [name="id"]').value === '');
      assert.equal(await submit.isEnabled(), true, 'Saving must permit another edit immediately.');
      assert.equal(await submit.getByText('Schedule reminder', { exact: true }).count(), 1);
      assert.deepEqual(await iconNames(submit), ['arrow-right']);
    };

    const linkedCard = page.locator('[data-reminder-id="4"]');
    assert.deepEqual(await iconNames(linkedCard.locator('.reminders-recipient-icon')), ['bell-ringing']);
    assert.deepEqual(await iconNames(linkedCard.getByRole('link', { name: 'Rota training' })), ['calendar-dots', 'arrow-up-right']);
    await page.waitForFunction(() => [...document.querySelectorAll('[data-reminder-id="4"] svg')].every((icon) => icon.getBBox().width > 0));
    const addRecipient = form.getByRole('button', { name: 'Add another recipient' });
    assert.equal(await addRecipient.locator('span[aria-hidden="true"]').textContent(), '+');
    await edit(4);
    const linkedSource = form.locator('[data-reminder-source]');
    assert.deepEqual(await iconNames(linkedSource), ['calendar-dots', 'arrow-up-right', 'x']);
    assert.equal(await linkedSource.getByRole('link', { name: 'View rota' }).getAttribute('href'), '/rota?month=2099-06&focus_date=2099-06-01');
    await addRecipient.click();
    const removeRecipient = form.getByRole('button', { name: 'Remove recipient' }).last();
    assert.deepEqual(await iconNames(removeRecipient), ['x']);
    if (process.env.ERC_REMINDERS_ICON_OUTPUT) {
      await form.screenshot({ path: resolve(process.env.ERC_REMINDERS_ICON_OUTPUT, `reminder-form-${width}.png`), animations: 'disabled' });
      await linkedCard.screenshot({ path: resolve(process.env.ERC_REMINDERS_ICON_OUTPUT, `reminder-card-${width}.png`), animations: 'disabled' });
    }
    await removeRecipient.locator('svg').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-reminder-recipient-row]').length === 1);
    await linkedSource.getByRole('button', { name: 'Remove rota link' }).click();
    assert.equal(await linkedSource.isHidden(), true);
    await form.getByRole('button', { name: 'Clear', exact: true }).click();

    await page.evaluate(() => {
      window.__stableReminder = document.querySelector('[data-reminder-id="1"]');
      window.__stableAction = window.__stableReminder.querySelector('[data-reminder-action="edit"]');
      window.__stableAction.focus();
      window.__reminderState.schedules[1].message = 'Changed neighbouring schedule';
      window.__reminderPoll();
    });
    await page.waitForFunction(() => document.querySelector('[data-reminder-id="2"]').textContent.includes('Changed neighbouring schedule'));
    assert.equal(await page.evaluate(() => window.__stableReminder === document.querySelector('[data-reminder-id="1"]')
      && document.activeElement === window.__stableAction), true, 'Polling must not replace unaffected reminder cards or their focused controls.');

    await page.locator('[data-reminder-id="6"]').getByText('Yearly', { exact: true }).waitFor();
    for (const id of [1, 2, 3, 4, 6]) {
      await edit(id);
      if (id === 6) assert.equal(await frequency.inputValue(), 'yearly', 'Editing must retain the yearly frequency.');
      await message.fill(`Edited reminder ${id}.`);
      assert.equal(await form.evaluate((node) => node.checkValidity()), true,
        'A hidden custom-repeat field must not invalidate ordinary reminder edits.');
      assert.equal(await interval.isEnabled(), false, 'Inactive frequency-specific inputs must be disabled.');
      await save();
      assert.match(await page.locator(`[data-reminder-id="${id}"]`).textContent(), new RegExp(`Edited reminder ${id}`));
    }
    assert.equal(await page.locator('[data-reminder-id="3"] .reminders-status').textContent(), 'paused',
      'Saving text must not resume a paused reminder.');
    await edit(1);
    await message.fill('A second edit without refreshing.');
    await frequency.selectOption({ label: 'Yearly' });
    await page.locator('[data-reminder-add-recipient]').click();
    await page.locator('[data-reminder-recipient-row] select').nth(1).selectOption('2');
    await save();
    const yearlyEdit = (await page.evaluate(() => window.__reminderSaved)).at(-1).body;
    assert.equal(yearlyEdit.frequency, 'yearly');
    assert.deepEqual(yearlyEdit.recipient_user_ids, [1, 2]);

    await edit(5);
    assert.equal(await interval.isEnabled(), true);
    assert.equal(await interval.inputValue(), '7', 'A saved custom interval must be retained.');
    await interval.fill('1');
    const beforeInvalid = await page.evaluate(() => window.__reminderSaved.length);
    await submit.click();
    assert.equal(await page.evaluate(() => window.__reminderSaved.length), beforeInvalid,
      'Custom intervals below two days must still be rejected.');
    await interval.fill('366');
    assert.equal(await form.evaluate((node) => node.checkValidity()), false, 'Custom intervals above 365 days must still be rejected.');
    await frequency.selectOption('daily');
    assert.equal(await interval.isEnabled(), false);
    assert.equal(await form.evaluate((node) => node.checkValidity()), true,
      'Switching away from custom frequency must not leave hidden validation behind.');
    await frequency.selectOption('every_n_days');
    assert.equal(await interval.inputValue(), '2', 'Switching to a custom interval needs a valid default.');
    await interval.fill('14');
    await frequency.selectOption('weekly');
    await frequency.selectOption('every_n_days');
    assert.equal(await interval.inputValue(), '14', 'Switching frequencies must preserve a valid custom interval.');
    await save();
    assert.equal((await page.evaluate(() => window.__reminderSaved)).at(-1).body.interval_days, 14);

    await edit(2);
    await frequency.selectOption('every_n_days');
    assert.equal(await interval.inputValue(), '2', 'An edited ordinary reminder must not expose its internal one-day interval as invalid.');
    await message.fill('Retryable edit.');
    await page.evaluate(() => { window.__reminderFail = true; });
    await submit.click();
    await page.waitForFunction(() => window.__reminderToasts.some((toast) => toast[0] === 'Could not save reminder'));
    assert.equal(await submit.isEnabled(), true);
    assert.equal(await message.inputValue(), 'Retryable edit.', 'Failed saves must preserve the draft.');
    await page.evaluate(() => { window.__reminderFail = false; });
    await save();
    assert.deepEqual(errors, []);
    console.log(`Shared reminder icons, editing, repeat validation, consecutive saves, multi-recipient edits and retry passed (${width}px, ${reducedMotion}).`);
    await page.close();
  }
} finally { await browser.close(); }
