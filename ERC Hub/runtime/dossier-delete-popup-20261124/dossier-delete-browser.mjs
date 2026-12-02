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

async function request(method, path, body, user = adminId, csrf = true) {
  const headers = { 'X-Test-User': String(user), 'Content-Type': 'application/json' };
  if (csrf) headers['X-CSRF-Token'] = 'test-dossier-csrf';
  return fetch(base + '/api/dossier/' + path, { method, headers, body: JSON.stringify(body) });
}

async function confirmDelete(page, editor, type) {
  await editor.getByRole('button', { name: 'Delete', exact: true }).click();
  const confirmation = page.locator('[data-confirm-dialog]');
  await confirmation.getByRole('heading', { name: type ? 'Delete entry type?' : 'Delete entry?', exact: true }).waitFor();
  return confirmation;
}

try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/ready')).ok) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  const page = await visit(adminId, 390);
  const entryEditor = page.locator('[data-dossier-dialog]');
  const typeEditor = page.locator('[data-dossier-type-dialog]');
  await page.getByRole('button', { name: 'Add entry', exact: true }).click();
  await entryEditor.waitFor();
  assert.equal(await entryEditor.getByRole('button', { name: 'Delete', exact: true }).count(), 0);
  await entryEditor.getByRole('button', { name: 'Cancel', exact: true }).click();
  await newType(page);
  await typeEditor.getByRole('button', { name: 'New entry type', exact: true }).click();
  assert.equal(await typeEditor.getByRole('button', { name: 'Delete', exact: true }).count(), 0);
  await typeEditor.getByLabel('Type name', { exact: true }).fill('Temporary fixture type');
  await typeEditor.getByRole('button', { name: 'Save entry type', exact: true }).click();
  await page.getByRole('heading', { name: 'Temporary fixture type', exact: true }).waitFor();
  const key = new URL(page.url()).searchParams.get('section');
  await page.getByRole('button', { name: 'Add entry', exact: true }).click();
  await makeEntry(page, 'Temporary parent', key);
  const parentId = await page.getByText('Temporary parent', { exact: true }).evaluate(node => node.closest('article').id.split('-').at(-1));

  assert.equal((await request('DELETE', 'entries/' + parentId, { version: 1 }, 3)).status, 403);
  assert.equal((await request('DELETE', 'entries/' + parentId, { version: 1 }, adminId, false)).status, 419);
  assert.equal((await request('DELETE', 'types/abbreviation', { version: 1 })).status, 404);
  const writer = await visit(3);
  await writer.getByRole('button', { name: 'Edit Temporary parent', exact: true }).click();
  assert.equal(await writer.locator('[data-dossier-delete-entry]').count(), 0);
  await writer.close();

  await newType(page);
  await typeEditor.getByRole('button', { name: 'Edit entry type Temporary fixture type', exact: true }).click();
  let confirmation = await confirmDelete(page, typeEditor, true);
  await confirmation.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await typeEditor.locator('[data-dossier-type-error]').waitFor(); assert.match(await typeEditor.locator('[data-dossier-type-error]').textContent(), /still in use/);
  await typeEditor.getByRole('button', { name: 'Close', exact: true }).click();
  const child = await request('POST', 'entries', { parent_id: parentId, entry_type: key, title: 'Temporary child' });
  assert.equal(child.status, 201);
  await page.reload();
  await page.getByRole('button', { name: 'Edit Temporary parent', exact: true }).click();
  confirmation = await confirmDelete(page, entryEditor, false);
  await confirmation.getByRole('button', { name: 'Cancel', exact: true }).click();
  assert.equal(await entryEditor.getByLabel('Title', { exact: true }).inputValue(), 'Temporary parent');
  assert.equal(await entryEditor.getByRole('button', { name: 'Save entry', exact: true }).isEnabled(), true);
  confirmation = await confirmDelete(page, entryEditor, false);
  await confirmation.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await entryEditor.locator('[data-dossier-form-error]').waitFor(); assert.match(await entryEditor.locator('[data-dossier-form-error]').textContent(), /still contains nested entries/);
  await entryEditor.getByRole('button', { name: 'Cancel', exact: true }).click();
  await page.getByRole('link', { name: '1 nested entry under Temporary parent', exact: true }).click();
  await page.getByRole('button', { name: 'Edit Temporary child', exact: true }).click();
  const box = await entryEditor.locator('.dialog-foot').boundingBox();
  const buttonBounds = await entryEditor.locator('.dialog-foot button').evaluateAll(nodes => nodes.map(node => node.getBoundingClientRect().right));
  assert.ok(buttonBounds.every(right => right <= box.x + box.width));
  confirmation = await confirmDelete(page, entryEditor, false);
  await confirmation.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await page.getByText('This entry has no nested entries yet.', { exact: true }).waitFor();

  await page.locator('.dossier-tabs').getByRole('link', { name: 'Temporary fixture type', exact: true }).click();
  await page.getByRole('button', { name: 'Edit Temporary parent', exact: true }).click();
  confirmation = await confirmDelete(page, entryEditor, false);
  await confirmation.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await page.getByText('Nothing has been filed in this section yet.', { exact: true }).waitFor();
  await newType(page);
  await typeEditor.getByRole('button', { name: 'Edit entry type Temporary fixture type', exact: true }).click();
  confirmation = await confirmDelete(page, typeEditor, true);
  await confirmation.getByRole('button', { name: 'Delete permanently', exact: true }).click();
  await page.getByRole('heading', { name: 'All entries', exact: true }).waitFor();
  assert.equal(await page.locator('.dossier-tabs').getByRole('link', { name: 'Temporary fixture type', exact: true }).count(), 0);
  assert.equal(new URL(page.url()).searchParams.get('section'), null);
  assert.deepEqual(errors, []);
  console.log('Dossier edit popups passed confirmation, cancellation, dependency conflicts, entry and type deletion, mobile layout and permissions.');
} catch (error) {
  console.error(errors);
  console.error(serverLog.split('\n').slice(-22).join('\n'));
  throw error;
} finally {
  await browser?.close();
  server.kill();
}