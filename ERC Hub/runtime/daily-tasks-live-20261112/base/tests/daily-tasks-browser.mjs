import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir, mkdtemp, unlink, rmdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const artifacts = join(root, 'runtime', 'daily-tasks-20261108');
await mkdir(artifacts, { recursive: true });
const folder = await mkdtemp(join(artifacts, 'browser-'));
const database = join(folder, 'tasks.sqlite');
const php = 'D:/Tools/php-8.5.11/php.exe';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const env = { ...process.env, ERC_DAILY_TASK_TEST_DB: database };
execFileSync(php, ['tests/daily-tasks-router.php'], { cwd: root, env });
const base = 'http://127.0.0.1:18961';
const server = spawn(php, ['-S', '127.0.0.1:18961', '-t', 'public', 'tests/daily-tasks-router.php'], {
  cwd: root, env, stdio: ['ignore', 'ignore', 'pipe'], windowsHide: true,
});
let output = '';
server.stderr.on('data', chunk => { output += chunk; });
let browser;
const errors = [];
const route = base + '/resources/daily-tasks';

try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/api/daily-tasks')).ok) break; } catch { /* Wait for PHP startup. */ }
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  async function pageFor(user, width) {
    const page = await browser.newPage({ viewport: { width, height: 920 }, extraHTTPHeaders: { 'X-Test-User': String(user) } });
    page.setDefaultTimeout(8000);
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(route);
    await page.locator('[data-daily-list] > *').first().waitFor();
    return page;
  }

  const admin = await pageFor(1, 1440);
  assert.equal(await admin.locator('#resources-submenu a[data-site-nav-id="daily-tasks"]').getAttribute('class'), 'active');
  await admin.getByRole('link', { name: 'Team Tasks', exact: true }).click();
  await admin.locator('[data-daily-new]').click();
  const taskForm = admin.locator('[data-daily-editor]');
  const scope = taskForm.getByLabel('Assign To');
  const people = taskForm.getByRole('group', { name: 'Choose People' });
  const shiftType = taskForm.getByLabel('Rota Shift Type', { exact: true });
  const shiftTypes = taskForm.getByRole('group', { name: 'Choose Shift Types' });
  await taskForm.getByLabel('Task Title').fill('Review the Handover');
  await taskForm.getByLabel('Instructions').fill('Check the shift handover folder and verify the latest notes.');
  assert.equal(await scope.inputValue(), 'shared');
  assert.equal(await shiftType.inputValue(), '');
  assert.equal(await shiftTypes.isVisible(), false);
  await shiftType.selectOption({ label: 'Day Shift' });
  assert.equal(await shiftTypes.isVisible(), false);
  await scope.selectOption('selected');
  assert.deepEqual(await people.getByRole('checkbox').evaluateAll(choices => choices.map(choice => choice.parentElement.textContent)), ['Alice · Day Shift']);
  await people.getByRole('checkbox', { name: 'Alice · Day Shift', exact: true }).check();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.getByText('Review the Handover', { exact: true }).waitFor();

  const alice = await pageFor(2, 390);
  assert.equal(await alice.getByRole('link', { name: 'Team Tasks', exact: true }).count(), 0);
  await alice.getByRole('checkbox', { name: 'Review the Handover' }).check();
  await alice.getByText('Completed', { exact: true }).waitFor();
  await admin.getByRole('button', { name: 'Refresh', exact: true }).click();
  await admin.getByText('1 of 1 completed', { exact: true }).waitFor();

  await admin.getByRole('link', { name: 'Recurring', exact: true }).click();
  await admin.setViewportSize({ width: 320, height: 720 });
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Night Lock Check');
  await shiftType.selectOption({ label: 'Night Shift (N)' });
  await scope.selectOption('selected');
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).check();
  assert.ok(await taskForm.evaluate(dialog => {
    const bounds = dialog.getBoundingClientRect();
    return bounds.left >= 0 && bounds.right <= innerWidth + 1 && bounds.top >= 0 && bounds.bottom <= innerHeight + 1;
  }), 'Recurring editor must fit a 320px viewport.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const nightRule = admin.locator('.daily-task-rule').filter({ hasText: 'Night Lock Check' });
  await nightRule.getByRole('button', { name: 'Edit', exact: true }).click();
  await taskForm.getByLabel('Instructions').fill('Check both doors before the handover.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await nightRule.getByText('Check both doors before the handover.', { exact: true }).waitFor();
  assert.equal(await nightRule.count(), 1, 'Editing instructions must leave one active recurring task.');
  await nightRule.getByText('Active', { exact: true }).waitFor();

  const bob = await pageFor(3, 320);
  assert.equal(await bob.getByText('Review the Handover', { exact: true }).count(), 0);
  await bob.getByRole('checkbox', { name: 'Night Lock Check' }).check();
  await bob.getByText('Completed', { exact: true }).waitFor();
  await bob.getByRole('link', { name: 'Next Rota day' }).click();
  assert.equal(await bob.getByRole('checkbox', { name: 'Night Lock Check' }).isDisabled(), true);
  await bob.getByRole('link', { name: 'Today', exact: true }).click();
  for (const page of [alice, bob, admin]) {
    const overflow = await page.evaluate(() => {
      if (document.documentElement.scrollWidth <= innerWidth + 1) return null;
      return {
        width: innerWidth, scrollWidth: document.documentElement.scrollWidth,
        outside: [...document.querySelectorAll('body *')].filter(element => {
          const rect = element.getBoundingClientRect();
          return rect.width && rect.right > innerWidth + 1;
        }).slice(0, 18).map(element => [element.className, Math.round(element.getBoundingClientRect().right)]),
      };
    });
    if (overflow) await page.screenshot({ path: join(artifacts, 'daily-tasks-overflow.png'), fullPage: true });
    assert.equal(overflow, null, 'Daily Tasks page overflows. ' + JSON.stringify(overflow));
  }
  await bob.screenshot({ path: join(artifacts, 'daily-tasks-mobile.png'), fullPage: true });
  await admin.setViewportSize({ width: 1440, height: 920 });
  await admin.getByRole('link', { name: 'Team Tasks', exact: true }).click();
  await admin.getByText('2 of 2 completed', { exact: true }).waitFor();
  await admin.screenshot({ path: join(artifacts, 'daily-tasks-team.png'), fullPage: true });

  const date = await bob.locator('#daily-task-date').inputValue();
  const day = `[data-daily-calendar-date="${date}"]`;
  const calendarLink = { name: 'Calendar', exact: true };
  await bob.getByRole('link', calendarLink).click();
  await bob.locator(day).getByText('1/1', { exact: true }).waitFor();
  assert.ok(await bob.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'The mobile calendar must fit the viewport.');
  await bob.screenshot({ path: join(artifacts, 'daily-tasks-calendar-mobile.png'), fullPage: true });
  await bob.getByRole('link', { name: 'Next month' }).click();
  assert.notEqual(new URL(bob.url()).searchParams.get('date').slice(0, 7), date.slice(0, 7));
  await bob.getByRole('link', { name: 'Previous month' }).click();
  await bob.locator(day).click();
  assert.equal(await bob.getByRole('checkbox', { name: 'Night Lock Check' }).isChecked(), true);

  await admin.getByRole('link', calendarLink).click();
  await admin.locator(day).getByText('2/2', { exact: true }).waitFor();
  await admin.locator(day).getByText('Review the Handover', { exact: true }).waitFor();
  await admin.screenshot({ path: join(artifacts, 'daily-tasks-calendar-team.png'), fullPage: true });
  await bob.getByRole('checkbox', { name: 'Night Lock Check' }).uncheck();
  await bob.getByText('Outstanding', { exact: true }).waitFor();
  await admin.getByRole('button', { name: 'Refresh', exact: true }).click();
  await admin.locator(day).getByText('1/2', { exact: true }).waitFor();
  await admin.locator(day).click();
  await admin.getByText('1 of 2 completed', { exact: true }).waitFor();

  const aliceShift = admin.locator('.daily-task-shift').filter({ has: admin.getByRole('heading', { name: 'Alice', exact: true }) });
  await aliceShift.getByRole('button', { name: 'Assign Task', exact: true }).click();
  await taskForm.getByLabel('Task Title').fill('Night Lock Check');
  assert.equal(await shiftType.inputValue(), '1');
  assert.equal(await shiftTypes.isVisible(), false);
  assert.equal(await people.getByRole('checkbox', { name: 'Alice · Day Shift', exact: true }).isChecked(), true);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.getByRole('link', calendarLink).click();
  await admin.locator(day).getByText('1/3', { exact: true }).waitFor();
  assert.deepEqual(await admin.locator(day).locator('.daily-task-calendar-titles li').allTextContents(), ['Review the Handover', 'Night Lock Check (2)']);

  await admin.locator(day).click();
  await admin.setViewportSize({ width: 320, height: 720 });
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Assigned Handover');
  await shiftType.selectOption({ label: 'Select Shifts' });
  await shiftTypes.getByRole('checkbox', { name: 'Day Shift', exact: true }).check();
  await shiftTypes.getByRole('checkbox', { name: 'Night Shift', exact: true }).check();
  await shiftType.selectOption({ label: 'All Working Shifts' });
  assert.equal(await shiftTypes.isVisible(), false);
  await shiftType.selectOption({ label: 'Select Shifts' });
  assert.equal(await shiftTypes.getByRole('checkbox', { checked: true }).count(), 2);
  await scope.selectOption('selected');
  await people.getByRole('checkbox', { name: 'Alice · Day Shift', exact: true }).check();
  await people.getByRole('checkbox', { name: 'Bob · Night Shift', exact: true }).check();
  assert.ok(await taskForm.locator('.dialog-body').evaluate(body => body.scrollWidth <= body.clientWidth + 1), 'The Team Tasks picker must fit a narrow phone.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.getByText('Assigned Handover', { exact: true }).nth(1).waitFor();
  await aliceShift.locator('.daily-task-row').filter({ hasText: 'Assigned Handover' }).getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await taskForm.getByLabel('Employee’s Rota Shift').inputValue(), '10-2-1');
  assert.equal(await scope.isVisible(), false);
  await taskForm.getByLabel('Instructions').fill('Check Alice’s notes.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await aliceShift.getByText('Check Alice’s notes.', { exact: true }).waitFor();
  await alice.reload();
  await bob.reload();
  await alice.getByRole('checkbox', { name: 'Assigned Handover' }).check();
  await alice.getByText('2 of 3 completed', { exact: true }).waitFor();
  assert.equal(await bob.getByRole('checkbox', { name: 'Assigned Handover' }).isChecked(), false);

  await admin.getByRole('link', { name: 'Recurring', exact: true }).click();
  await admin.setViewportSize({ width: 320, height: 720 });
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Fortnightly Inspection');
  assert.equal(await shiftType.inputValue(), '');
  await shiftType.selectOption({ label: 'Select Shifts' });
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.getByText('Choose at least one Rota shift type or select All Working Shifts.', { exact: true }).waitFor();
  await shiftTypes.getByRole('checkbox', { name: 'Day Shift (D)', exact: true }).check();
  await shiftTypes.getByRole('checkbox', { name: 'Night Shift (N)', exact: true }).check();
  assert.equal(await scope.inputValue(), 'shared');
  assert.equal(await people.isVisible(), false);
  await scope.selectOption('selected');
  assert.deepEqual(await people.getByRole('checkbox').evaluateAll(choices => choices.map(choice => choice.parentElement.textContent)), ['Alice', 'Bob']);
  const frequency = taskForm.getByLabel('Frequency');
  const weekdayGroup = taskForm.getByRole('group', { name: 'Days of the Week' });
  const monthDay = taskForm.getByLabel('Day of the Month');
  await frequency.selectOption('monthly');
  assert.equal(await weekdayGroup.isVisible(), false);
  assert.equal(await monthDay.isVisible(), true);
  assert.equal(await monthDay.inputValue(), String(Number(date.slice(-2))));
  await frequency.selectOption('weekly');
  assert.equal(await monthDay.isVisible(), false);
  await taskForm.getByLabel(/^Repeat Every/).fill('2');
  for (const weekday of await weekdayGroup.getByRole('checkbox').all()) await weekday.uncheck();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.getByText('Choose at least one day of the week.', { exact: true }).waitFor();
  await weekdayGroup.getByRole('checkbox', { name: 'Monday', exact: true }).check();
  await weekdayGroup.getByRole('checkbox', { name: 'Thursday', exact: true }).check();
  await taskForm.getByText('Each selected shift gets one shared task.', { exact: true }).waitFor();
  await people.getByRole('checkbox', { name: 'Alice', exact: true }).check();
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).check();
  assert.ok(await taskForm.locator('.dialog-body').evaluate(body => body.scrollWidth <= body.clientWidth + 1), 'The mobile recurring editor must fit without horizontal scrolling.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const scheduled = admin.locator('.daily-task-rule').filter({ hasText: 'Fortnightly Inspection' });
  await scheduled.getByText(/Every 2 weeks · Mon, Thu · Day Shift, Night Shift/).waitFor();
  await scheduled.getByText('Alice, Bob', { exact: true }).waitFor();
  await scheduled.getByRole('button', { name: 'Edit', exact: true }).click();
  await taskForm.getByRole('heading', { name: 'Edit Recurring Task', exact: true }).waitFor();
  assert.equal(await frequency.inputValue(), 'weekly');
  assert.equal(await taskForm.getByLabel(/^Repeat Every/).inputValue(), '2');
  assert.equal(await shiftType.inputValue(), 'selected');
  assert.equal(await shiftTypes.getByRole('checkbox', { checked: true }).count(), 2);
  assert.deepEqual(await weekdayGroup.getByRole('checkbox', { checked: true }).evaluateAll(inputs => inputs.map(input => input.value)), ['1', '4']);
  assert.equal(await scope.inputValue(), 'selected');
  assert.equal(await people.getByRole('checkbox', { checked: true }).count(), 2);
  await people.getByRole('checkbox', { name: 'Bob', exact: true }).uncheck();
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await scheduled.getByText('Update Scheduled', { exact: true }).waitFor();
  await scheduled.getByText('Alice', { exact: true }).waitFor();
  assert.equal(await scheduled.count(), 1, 'An active schedule with a pending revision must have one management card.');
  await scheduled.getByRole('button', { name: 'Edit', exact: true }).click();
  await shiftType.selectOption({ label: 'All Working Shifts' });
  assert.equal(await shiftTypes.isVisible(), false);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await scheduled.getByText(/Every 2 weeks · Mon, Thu · All Working Shifts/).waitFor();
  await scheduled.getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await shiftType.inputValue(), 'all');
  assert.equal(await shiftTypes.isVisible(), false);
  await taskForm.getByRole('button', { name: 'Close task editor', exact: true }).click();

  execFileSync(php, ['-r', `
    require 'tests/daily-tasks-fixture.php';
    $db = dailyTaskSqlite(getenv('ERC_DAILY_TASK_TEST_DB'));
    $today = new DateTimeImmutable('today', new DateTimeZone('Europe/London'));
    $db->prepare("UPDATE rota_entries SET shift_type_id = 1, display_code = 'D' WHERE staff_id = 11 AND shift_date = ?")
        ->execute([$today->format('Y-m-d')]);
  `], { cwd: root, env });
  await admin.getByRole('link', { name: 'Team Tasks', exact: true }).click();
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Shared Day Handover');
  await shiftType.selectOption({ label: 'Day Shift' });
  assert.equal(await scope.inputValue(), 'shared');
  await scope.selectOption('selected');
  assert.equal(await people.getByRole('checkbox', { checked: true }).count(), 0);
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  const handover = admin.locator('.daily-task-row').filter({ hasText: 'Shared Day Handover' });
  await handover.waitFor();
  assert.equal(await handover.count(), 1, 'Team Tasks must show one row for both workers.');
  await handover.getByRole('button', { name: 'Edit', exact: true }).click();
  assert.equal(await taskForm.locator('[data-daily-single-shift] select').inputValue(), '1');
  await taskForm.getByLabel('Instructions').fill('Leave the folder ready for the next shift.');
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await handover.getByText('Leave the folder ready for the next shift.', { exact: true }).waitFor();
  await Promise.all([alice.reload(), bob.reload()]);
  const dayTask = { name: 'Shared Day Handover', exact: true };
  await bob.getByRole('checkbox', dayTask).check();
  await bob.getByText(/^Checked off by Bob · .*\d{2}:\d{2}$/).waitFor();
  await alice.getByRole('button', { name: 'Refresh', exact: true }).click();
  await alice.getByText(/^Checked off by Bob · .*\d{2}:\d{2}$/).waitFor();
  assert.ok(await alice.getByRole('checkbox', dayTask).isChecked() && await alice.getByRole('checkbox', dayTask).isDisabled());
  await admin.getByRole('button', { name: 'Refresh', exact: true }).click();
  await handover.getByText(/^Checked off by Bob · .*\d{2}:\d{2}$/).waitFor();

  await admin.getByRole('link', { name: 'Recurring', exact: true }).click();
  await admin.locator('[data-daily-new]').click();
  await taskForm.getByLabel('Task Title').fill('Shared Opening Check');
  await shiftType.selectOption({ label: 'Day Shift (D)' });
  await taskForm.getByRole('button', { name: 'Save Task' }).click();
  await taskForm.waitFor({ state: 'hidden' });
  await admin.locator('.daily-task-rule').filter({ hasText: 'Shared Opening Check' }).getByText('Anyone on Shift', { exact: true }).waitFor();
  await alice.reload();
  await alice.getByRole('checkbox', { name: 'Shared Opening Check', exact: true }).check();
  const opening = alice.locator('.daily-task-row').filter({ hasText: 'Shared Opening Check' });
  await opening.getByText(/^Checked off by Alice · .*\d{2}:\d{2}$/).waitFor();
  assert.ok(await alice.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Shared completion details must fit on mobile.');

  const forbidden = await fetch(base + '/api/daily-tasks?view=team&layout=calendar', { headers: { 'X-Test-User': '3' } });
  assert.equal(forbidden.status, 403, 'Team API must enforce Powers.');
  const missingCsrf = await fetch(base + '/api/daily-tasks/complete', { method: 'POST', body: '{}' });
  assert.equal(missingCsrf.status, 419, 'Mutation must carry the CSRF token.');
  assert.deepEqual(errors, [], 'Browser runtime errors.');
  console.log('Daily Tasks browser flow passed: individual and shared assignments, completion attribution, recurrence, calendar and mobile layout.');
} catch (error) {
  if (errors.length) console.error('Page errors:', errors);
  if (error.name === 'TimeoutError') console.error(output.slice(-2200));
  throw error;
} finally {
  await browser?.close();
  if (server.exitCode === null) {
    const exited = new Promise(resolve => server.once('exit', resolve));
    server.kill();
    await exited;
  }
  await unlink(database);
  await rmdir(folder);
}
