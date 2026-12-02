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

async function post(path, body, user = 1, csrf = true) {
  const headers = { 'Content-Type': 'application/json', 'X-Test-User': String(user) };
  if (csrf) headers['X-CSRF-Token'] = 'test-dossier-csrf';
  return await fetch(base + '/api/dossier/entries' + path, { method: 'POST', headers, body: JSON.stringify(body) });
}

async function visit(user, width, height) {
  const page = await browser.newPage({ viewport: { width, height }, extraHTTPHeaders: { 'X-Test-User': String(user) } });
  page.setDefaultTimeout(6500);
  page.on('pageerror', error => errors.push(error.message));
  await page.goto(route);
  return page;
}

try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/ready')).ok) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  const admin = await visit(1, 1440, 930);
  await admin.locator('.dossier-folder').waitFor();
  assert.equal(await admin.locator('[data-site-nav-id="dossier"] a, a[data-site-nav-id="dossier"]').filter({ hasText: 'Dossier' }).count(), 1);
  await admin.screenshot({ path: join(artifacts, 'dossier-desktop.png'), animations: 'disabled' });
  const note = admin.getByText('Shift handover', { exact: true });
  await note.click();
  await admin.getByText('Record outstanding actions at handover.', { exact: false }).waitFor();
  await admin.locator('[data-dossier-new]').click();
  await admin.getByLabel('Abbreviation', { exact: true }).fill('QA');
  await admin.getByLabel('Meaning', { exact: true }).fill('Quality assurance');
  await admin.getByLabel('Notes (optional)', {exact: true}).fill('Log the review.');
  await admin.getByRole('button', {name: 'Save entry'}).click();
  await admin.getByText('Quality assurance', {exact: true}).waitFor();
  await admin.getByRole('button', {name: 'Edit QA', exact: true}).click();
  assert.equal(await admin.getByLabel('Meaning', {exact: true}).inputValue(), 'Quality assurance');
  await admin.getByLabel('Meaning', {exact: true}).fill('Quality assessment');
  await admin.getByRole('button', {name: 'Save entry'}).click();
  await admin.getByText('Quality assessment', {exact: true}).waitFor();

  const search = admin.getByRole('searchbox');
  await search.fill('log the review');
  await admin.getByRole('button', {name: 'Search', exact: true}).click();
  await admin.getByText('Log the review.', {exact: true}).waitFor();
  assert.equal(await admin.locator('.dossier-record').count(), 1);
  await admin.getByRole('button', {name: 'Archive QA', exact: true}).click();
  await admin.getByText('No matching entries.', {exact: true}).waitFor();
  await admin.getByRole('link', {name: 'Archive', exact: true}).click();
  await admin.getByRole('button', {name: 'Restore QA', exact: true}).click();
  await admin.getByText('The archive is empty.', {exact: true}).waitFor();
  await admin.getByRole('link', {name: 'Reference notes', exact: true}).click();
  await admin.locator('[data-dossier-new]').click();
  assert.equal(await admin.getByLabel('Entry type', {exact: true}).inputValue(), 'reference');
  assert.equal(await admin.getByLabel('Meaning', {exact: true}).isVisible(), false);
  await admin.getByLabel('Title', {exact: true}).fill('Equipment returns');
  await admin.getByLabel('Reference note', {exact: true}).fill('Return equipment to the designated storage point.');
  await admin.screenshot({ path: join(artifacts, 'dossier-editor.png'), animations: 'disabled' });
  await admin.getByRole('button', {name: 'Save entry'}).click();
  await admin.getByText('Equipment returns', {exact: true}).waitFor();
  assert.ok(admin.url().includes('section=reference'));
  const record = {entry_type: 'abbreviation', title: 'CHK', expansion: 'Check', body: ''};
  assert.equal((await post('', record, 1, false)).status, 419);
  assert.equal((await post('', record, 2)).status, 403);
  assert.equal((await post('', record, 3)).status, 201);
  assert.equal((await post('/1/archive', {version: 1}, 3)).status, 403);
  assert.equal((await post('/1/archive', {version: 1}, 4)).status, 403);
  assert.equal((await post('/1', {...record, version: 80})).status, 409);

  for (const width of [390, 320]) {
    const reader = await visit(2, width, 850);
    await reader.getByText('Estimated time of arrival', {exact: true}).waitFor();
    assert.equal(await reader.locator('[data-dossier-new],[data-dossier-edit],[data-dossier-move]').count(), 0);
    assert.equal(await reader.locator('.dossier-tabs').getByRole('link', {name: 'Archive', exact: true}).count(), 0);
    const overflow = await reader.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);
    assert.equal(overflow, false, 'The folder must fit on narrow screens.');
    if (width === 390) await reader.screenshot({ path: join(artifacts, 'dossier-mobile.png'), animations: 'disabled' });
    assert.equal((await reader.goto(route + '?section=archive')).status(), 403);
    await reader.close();
  }
  const tools = await admin.goto(base + '/tools');
  assert.equal(tools.status(), 200);
  await admin.locator('[data-site-module-id="dossier"]').waitFor();
  assert.deepEqual(errors, []);
  console.log('Dossier browser checks passed for Tools navigation, CRUD, archive, search, access levels and 320px layout.');
} catch (error) {
  console.error(serverLog.split('\n').slice(-24).join('\n'));
  throw error;
} finally {
  await browser?.close();
  server.kill();
}