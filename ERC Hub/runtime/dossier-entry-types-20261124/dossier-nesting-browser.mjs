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

async function visit(user, width = 1400) {
  const page = await browser.newPage({ viewport: { width, height: 920 }, extraHTTPHeaders: { 'X-Test-User': String(user) } });
  page.setDefaultTimeout(7000);
  page.on('pageerror', error => errors.push(error.message));
  await page.goto(route);
  await page.locator('[data-dossier]').waitFor();
  return page;
}

function newType(page) { return page.getByRole('button', { name: 'Entry types', exact: true }).click(); }
const makeEntry = async (page, title, type, body = '') => {
  const editor = page.locator('[data-dossier-dialog]');
  if (type) await editor.getByLabel('Entry type', { exact: true }).selectOption(type);
  await editor.getByLabel('Title', { exact: true }).fill(title);
  if (body) await editor.locator('textarea[name="body"]').fill(body);
  await editor.getByRole('button', { name: 'Save entry', exact: true }).click();
  await page.getByText(title, { exact: true }).waitFor();
};
const adminId = 5;
try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/ready')).ok) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  const page = await visit(adminId);
  await newType(page);
  const typesDialog = page.locator('[data-dossier-type-dialog]');
  await typesDialog.getByRole('button', { name: 'New entry type', exact: true }).click();
  await typesDialog.getByLabel('Type name', { exact: true }).fill('Contact files');
  await typesDialog.locator('.hub-icon-picker-trigger').click();
  const picker = page.locator('#hub-icon-picker-dialog');
  await picker.getByRole('button', { name: 'Custom', exact: true }).click();
  await picker.locator('[data-icon-name="custom-envelope"]').click();
  assert.equal(await typesDialog.locator('select[name="icon_name"]').inputValue(), 'custom-envelope');
  await typesDialog.getByRole('button', { name: 'Save entry type', exact: true }).click();
  await page.getByRole('heading', { name: 'Contact files', exact: true }).waitFor();
  const key = new URL(page.url()).searchParams.get('section');
  assert.match(key, /^custom-[a-f0-9]{16}$/);
  assert.ok((await page.locator('.dossier-tabs').getByRole('link', { name: 'Contact files' }).locator('use').getAttribute('href')).endsWith('#custom-envelope'));

  await page.getByRole('button', { name: 'Add entry', exact: true }).click();
  assert.equal(await page.getByLabel('Entry type', { exact: true }).inputValue(), key);
  await makeEntry(page, 'Duty contact folder', key);
  await page.getByRole('button', { name: 'Add nested entry under Duty contact folder', exact: true }).click();
  await page.getByText('Filed under Duty contact folder', { exact: true }).waitFor();
  await makeEntry(page, 'Escalation contact', 'reference', 'Ask the duty lead to confirm the handover.');
  const parent = new URL(page.url()).searchParams.get('parent');
  assert.ok(parent);
  await page.getByRole('heading', { name: 'Duty contact folder', exact: true }).waitFor();
  await page.getByRole('button', { name: 'Add nested entry', exact: true }).click();
  await makeEntry(page, 'Backup contact', key);
  assert.equal(new URL(page.url()).searchParams.get('parent'), parent, 'Filing a sibling must stay inside the parent.');
  await page.getByRole('button', { name: 'Add nested entry under Escalation contact', exact: true }).click();
  await makeEntry(page, 'Team follow-up', 'reference', 'Check the shared operations sheet.');
  await page.getByRole('heading', { name: 'Escalation contact', exact: true }).waitFor();
  await page.getByRole('navigation', { name: 'Dossier filing path' }).getByRole('link', { name: 'Duty contact folder' }).click();
  await page.getByRole('searchbox').fill('shared operations sheet');
  await page.getByRole('button', { name: 'Search', exact: true }).click();
  await page.getByText('Team follow-up', { exact: true }).waitFor();
  assert.equal(await page.locator('.dossier-record').count(), 1);
  await page.getByRole('link', { name: 'Clear', exact: true }).click();
  await page.getByText('Escalation contact', { exact: true }).waitFor();
  await page.screenshot({ path: join(artifacts, 'nested-entries-desktop.png'), animations: 'disabled' });

  const reader = await visit(2, 320);
  await reader.getByRole('link', { name: '2 nested entries under Duty contact folder', exact: true }).click();
  await reader.getByRole('heading', { name: 'Duty contact folder', exact: true }).waitFor();
  assert.equal(await reader.locator('[data-dossier-types],[data-dossier-new],[data-dossier-nest]').count(), 0);
  assert.equal(await reader.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
  await reader.screenshot({ path: join(artifacts, 'nested-entries-mobile.png'), animations: 'disabled' });

  await newType(page);
  await typesDialog.getByRole('button', { name: 'Edit entry type Contact files', exact: true }).click();
  await typesDialog.getByLabel('Type name', { exact: true }).fill('Duty contacts');
  await typesDialog.getByRole('button', { name: 'Save entry type', exact: true }).click();
  await page.locator('.dossier-tabs').getByRole('link', { name: 'Duty contacts', exact: true }).waitFor();

  await page.locator('.dossier-tabs').getByRole('link', { name: 'All entries', exact: true }).click();
  await page.getByRole('button', { name: 'Archive Duty contact folder', exact: true }).click();
  await page.getByRole('button', { name: 'Archive Duty contact folder', exact: true }).waitFor({ state: 'detached' });
  assert.equal(await page.getByText('Duty contact folder', { exact: true }).count(), 0);
  assert.equal((await reader.goto(route + '?parent=' + parent)).status(), 404);
  await page.locator('.dossier-tabs').getByRole('link', { name: 'Archive', exact: true }).click();
  await page.getByRole('button', { name: 'Restore Duty contact folder', exact: true }).click();
  await page.getByText('The archive is empty.', { exact: true }).waitFor();
  await page.locator('.dossier-tabs').getByRole('link', { name: 'All entries', exact: true }).click();
  await page.getByRole('link', { name: '2 nested entries under Duty contact folder', exact: true }).waitFor();

  const denied = await fetch(base + '/api/dossier/types', { method: 'POST', headers: {
    'Content-Type': 'application/json', 'X-CSRF-Token': 'test-dossier-csrf', 'X-Test-User': '3',
  }, body: JSON.stringify({ name: 'Blocked type', icon_name: 'file-text' }) });
  assert.equal(denied.status, 403);
  const writer = await visit(3);
  assert.equal(await writer.locator('[data-dossier-types]').count(), 0);
  await writer.getByRole('button', { name: 'Add nested entry under Duty contact folder', exact: true }).click();
  await makeEntry(writer, 'Shift contact notes', 'reference', 'Record the shift contact here.');
  await writer.getByRole('heading', { name: 'Duty contact folder', exact: true }).waitFor();
  assert.deepEqual(errors, []);
  console.log('Browser checks passed for shared Icon Picker, type creation and editing, nested records, sibling refresh, branch search, archive/restore and mobile permissions.');
} catch (error) {
  console.error(serverLog.split('\n').slice(-25).join('\n'));
  throw error;
} finally {
  await browser?.close();
  server.kill();
}