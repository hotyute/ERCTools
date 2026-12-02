import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdtemp } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { createServer } from 'node:net';

const artifacts = dirname(fileURLToPath(import.meta.url));
const run = await mkdtemp(join(artifacts, 'browser-'));
const root = process.cwd();
const router = join(artifacts, 'dossier-browser-router.php');
const php = 'D:/Tools/php-8.5.11/php.exe';
const env = { ...process.env, ERC_DOSSIER_FIXTURE_DATABASE: join(run, 'dossier.sqlite') };
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const listener = createServer();
await new Promise(resolve => listener.listen(0, '127.0.0.1', resolve));
const port = listener.address().port;
await new Promise(resolve => listener.close(resolve));
const base = 'http://127.0.0.1:' + port;
const route = base + '/tools/dossier';
execFileSync(php, [router], { cwd: root, env });
const server = spawn(php, ['-S', '127.0.0.1:' + port, '-t', 'public', router], {
  cwd: root, env, windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'],
});
let serverLog = '';
server.stderr.on('data', data => { serverLog += data });
let browser;
const errors = [];

async function visit(user, url = route, width = 1440) {
  const page = await browser.newPage({ viewport: { width, height: 940 }, reducedMotion: 'reduce',
    extraHTTPHeaders: { 'X-Test-User': String(user) } });
  page.setDefaultTimeout(8000);
  page.on('pageerror', error => errors.push(error.stack));
  await page.goto(url);
  await page.locator('[data-dossier]').waitFor();
  return page;
}

async function saveSection(page, title, nested = true) {
  await page.getByRole('button', { name: nested ? 'Add tab' : 'Add entry', exact: true }).click();
  const editor = page.locator('[data-dossier-dialog]');
  await editor.getByLabel('Entry type').selectOption('section');
  await editor.getByLabel('Title', { exact: true }).fill(title);
  await editor.getByRole('button', { name: 'Save entry' }).click();
  await page.getByRole('heading', { name: title, exact: true }).waitFor();
  return page.url();
}

try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/ready')).ok) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  const manager = await visit(5);
  for (const selector of ['[data-dossier-new]', '[data-dossier-add-field]', '[data-dossier-new-type]']) {
    const button = manager.locator(selector);
    assert.equal(await button.locator('.dossier-plus[aria-hidden="true"]').textContent(), '+');
    assert.equal(await button.locator('svg').count(), 0);
  }
  const operations = await saveSection(manager, 'Operations file', false);
  assert.equal(await manager.getByRole('button', { name: 'Add tab', exact: true }).locator('.dossier-plus').textContent(), '+');
  const planner = manager.locator('[data-dossier-type-dialog]');
  await manager.getByRole('button', { name: 'Entry types', exact: true }).click();
  await planner.getByRole('button', { name: 'New entry type' }).click();
  await planner.getByLabel('Type name').fill('Duty contact');
  await planner.getByLabel('Title field label').fill('Service');
  await planner.locator('.hub-icon-picker-trigger').click();
  await manager.locator('#hub-icon-picker-dialog').getByRole('button', { name: 'Custom', exact: true }).click();
  await manager.locator('[data-icon-name="custom-envelope"]').click();
  const rows = planner.locator('[data-dossier-field-row]');
  const addField = async (label, kind, required = false, options = '') => {
    await planner.getByRole('button', { name: 'Add field', exact: true }).click();
    const row = rows.last();
    await row.getByLabel('Label', { exact: true }).fill(label);
    await row.getByLabel('Input type').selectOption(kind);
    if (required) await row.getByLabel('Required', { exact: true }).check();
    if (options) await row.getByLabel('Choices (one per line)').fill(options);
  };
  await addField('Duty email', 'email', true);
  await addField('Duty team', 'select', true, 'Control Room\nSecurity');
  await addField('Handover details', 'textarea');
  await addField('Out-of-hours cover', 'checkbox');
  await rows.nth(1).getByRole('button', { name: 'Move field up' }).click();
  assert.equal(await rows.first().getByLabel('Label', { exact: true }).inputValue(), 'Duty team');
  await manager.screenshot({ path: join(artifacts, 'type-builder.png'), animations: 'disabled' });
  await planner.getByRole('button', { name: 'Save entry type' }).click();
  await manager.locator('.dossier-tabs').getByRole('link', { name: 'Duty contact', exact: true }).waitFor();
  assert.equal(manager.url(), operations);

  await manager.getByRole('button', { name: 'Add tab', exact: true }).click();
  const editor = manager.locator('[data-dossier-dialog]');
  await editor.getByLabel('Entry type').selectOption({ label: 'Duty contact' });
  await editor.getByLabel('Service', { exact: true }).fill('Duty desk');
  const contactKey = await editor.getByLabel('Entry type').inputValue();
  assert.equal(await editor.getByLabel('Duty email').getAttribute('required'), '');
  assert.equal(await editor.locator('[name="body"]').isVisible(), false);
  await editor.getByLabel('Duty email').fill('desk@example.org');
  await editor.getByLabel('Duty team').selectOption('Control Room');
  await editor.getByLabel('Handover details').fill('Call the duty desk for the blue key.\nLog the request with Security.');
  await editor.getByLabel('Out-of-hours cover').check();
  await manager.screenshot({ path: join(artifacts, 'entry-fields.png'), animations: 'disabled' });
  await editor.getByRole('button', { name: 'Save entry' }).click();
  await manager.getByRole('heading', { name: 'Duty desk', exact: true }).waitFor();
  const contact = manager.url();
  await manager.locator('.dossier-values').getByText('desk@example.org', { exact: true }).waitFor();
  await manager.getByRole('navigation', { name: 'Dossier filing path' }).getByRole('link', { name: 'Operations file' }).click();
  const escalation = await saveSection(manager, 'Escalations');
  const siblings = manager.locator('[data-dossier-file-tabs]');
  assert.equal(await siblings.getByRole('link', { name: 'Escalations' }).getAttribute('aria-current'), 'page');
  await siblings.getByRole('link', { name: 'Duty desk' }).click();
  await manager.getByRole('heading', { name: 'Duty desk', exact: true }).waitFor();
  assert.equal(manager.url(), contact);

  await manager.goto(operations);
  assert.equal(await manager.getByRole('button', { name: 'Add entry', exact: true }).locator('.dossier-plus').textContent(), '+');
  const contents = manager.locator('.dossier-register');
  const operationTabs = manager.getByRole('navigation', { name: 'Tabs in Operations file', exact: true });
  const addEntry = async (title, type, fill) => {
    await manager.getByRole('button', { name: 'Add entry', exact: true }).click();
    await editor.getByRole('heading', { name: 'Add entry' }).waitFor();
    assert.equal(await editor.locator('option[value="section"]').evaluate(option => option.hidden && option.disabled), true);
    await editor.getByLabel('Entry type').selectOption(type);
    await editor.locator('[name="title"]').fill(title);
    await fill();
    await editor.getByRole('button', { name: 'Save entry' }).click();
    const row = contents.locator('article').filter({ has: manager.getByText(title, { exact: true }) });
    await row.waitFor();
    assert.equal(manager.url().split('#')[0], operations);
    assert.equal(new URL(manager.url()).hash, '#' + await row.getAttribute('id'));
    assert.equal(await operationTabs.getByRole('link', { name: title, exact: true }).count(), 0);
    return row;
  };
  const term = await addEntry('SITREP', 'abbreviation', () => editor.getByLabel('Meaning').fill('Situation report'));
  await term.getByText('Situation report', { exact: true }).waitFor();
  const memo = await addEntry('Status update', 'reference', () => editor.getByLabel('Reference note').fill('Send an update at the end of the shift.'));
  await memo.locator('summary').click();
  await memo.getByText('Send an update at the end of the shift.', { exact: true }).waitFor();
  const desk = await addEntry('Operations desk', contactKey, async () => {
    await editor.getByLabel('Duty email').fill('operations@example.org');
    await editor.getByLabel('Duty team').selectOption('Security');
  });
  await desk.locator('summary').click();
  await desk.getByText('operations@example.org', { exact: true }).waitFor();
  assert.equal(await contents.locator('article').count(), 3);
  await manager.screenshot({ path: join(artifacts, 'dossier-section-entries.png'), animations: 'disabled' });

  await memo.getByRole('button', { name: 'Edit Status update' }).click();
  const showAsTab = editor.getByRole('checkbox', { name: 'Show as a tab' });
  assert.equal(await showAsTab.isChecked(), false);
  await showAsTab.check();
  await editor.getByRole('button', { name: 'Save entry' }).click();
  await operationTabs.getByRole('link', { name: 'Status update' }).click();
  await manager.getByRole('heading', { name: 'Status update', exact: true }).waitFor();
  await manager.getByRole('button', { name: 'Edit Status update' }).click();
  assert.equal(await showAsTab.isChecked(), true);
  await showAsTab.uncheck();
  await editor.getByRole('button', { name: 'Save entry' }).click();
  await manager.locator('[data-dossier-file-tabs]').getByRole('link', { name: 'Status update' }).waitFor({ state: 'hidden' });
  await manager.getByRole('navigation', { name: 'Dossier filing path' }).getByRole('link', { name: 'Operations file' }).click();
  await memo.waitFor();
  assert.equal(await operationTabs.getByRole('link', { name: 'Status update' }).count(), 0);
  await manager.goto(contact);

  await saveSection(manager, 'Shift notes');
  const deeper = await saveSection(manager, 'Overnight procedure');
  await manager.getByRole('navigation', { name: 'Dossier filing path' }).getByRole('link', { name: 'Duty desk' }).click();
  await manager.getByRole('navigation', { name: 'Tabs in Duty desk' }).getByRole('link', { name: 'Shift notes' }).click();
  await manager.getByRole('navigation', { name: 'Tabs in Shift notes' }).getByRole('link', { name: 'Overnight procedure' }).click();
  assert.equal(manager.url(), deeper);
  await manager.getByRole('navigation', { name: 'Dossier filing path' }).getByRole('link', { name: 'Duty desk' }).click();
  await manager.getByRole('heading', { name: 'Duty desk', exact: true }).waitFor();
  await manager.screenshot({ path: join(artifacts, 'dossier-tabs-desktop.png'), animations: 'disabled' });

  const reader = await visit(2, operations, 320);
  await reader.locator('.dossier-register').getByText('SITREP', { exact: true }).waitFor();
  assert.equal(await reader.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
  await reader.getByRole('navigation', { name: 'Tabs in Operations file' }).getByRole('link', { name: 'Duty desk' }).click();
  await reader.getByRole('heading', { name: 'Duty desk', exact: true }).waitFor();
  assert.equal(await reader.locator('[data-dossier-new],[data-dossier-types],[data-dossier-edit]').count(), 0);
  assert.equal(await reader.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
  await reader.screenshot({ path: join(artifacts, 'dossier-tabs-mobile.png'), animations: 'disabled' });
  await reader.getByRole('navigation', { name: 'Dossier filing path' }).getByRole('link', { name: 'Operations file' }).click();
  await reader.getByRole('searchbox').fill('blue key');
  await reader.getByRole('button', { name: 'Search', exact: true }).click();
  await reader.getByRole('link', { name: 'Open Duty desk' }).waitFor();

  await manager.getByRole('button', { name: 'Edit Duty desk' }).click();
  assert.equal(await editor.getByLabel('Duty email').inputValue(), 'desk@example.org');
  assert.equal(await editor.getByLabel('Out-of-hours cover').isChecked(), true);
  await editor.getByLabel('Duty email').fill('shift@example.org');
  await editor.getByRole('button', { name: 'Save entry' }).click();
  await manager.locator('.dossier-values').getByText('shift@example.org', { exact: true }).waitFor();

  await manager.goto(escalation);
  await manager.getByRole('button', { name: 'Archive Escalations' }).click();
  await manager.getByRole('heading', { name: 'Operations file', exact: true }).waitFor();
  assert.equal(await manager.getByRole('navigation', { name: 'Tabs in Operations file' }).getByRole('link', { name: 'Escalations' }).count(), 0);
  await manager.locator('.dossier-tabs').getByRole('link', { name: 'Archive', exact: true }).click();
  await manager.getByRole('link', { name: 'Open Escalations' }).click();
  await manager.getByRole('button', { name: 'Restore Escalations' }).click();
  await manager.getByRole('button', { name: 'Add tab', exact: true }).waitFor();
  assert.equal(manager.url(), escalation);

  const writer = await visit(3, contact, 390);
  await writer.getByRole('button', { name: 'Add tab' }).waitFor();
  assert.equal(await writer.getByRole('button', { name: 'Entry types', exact: true }).count(), 0);
  const response = await fetch(base + '/api/dossier/types/' + contactKey, {
    method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': 'test-dossier-csrf', 'X-Test-User': '3' },
    body: JSON.stringify({ name: 'Rejected', icon_name: 'file-text' }),
  });
  assert.equal(response.status, 403);
  assert.deepEqual(errors, []);
  console.log('Dossier browser checks passed for normal entries of all types, switching placement, four tab levels, mobile, search, archive and permissions.');
} catch (error) {
  console.error(serverLog.split('\n').slice(-36).join('\n'));
  throw error;
} finally {
  await browser?.close();
  server.kill();
}
