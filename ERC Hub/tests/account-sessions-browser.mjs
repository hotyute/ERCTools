import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { basename, dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const testDirectory = resolve(mkdtempSync(join(tmpdir(), 'erc-hub-session-tests-')));
const reservation = createServer(); await new Promise(done => reservation.listen(0, '127.0.0.1', done));
const port = reservation.address().port; await new Promise(done => reservation.close(done));
const origin = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe', ['-S', `127.0.0.1:${port}`, '-t', resolve(root, 'public'), resolve(root, 'tests/account-session-fixture.php')], {
  cwd: root, env: { ...process.env, ERC_SESSION_TEST_DB: join(testDirectory, 'auth.sqlite'), ERC_SESSION_TEST_DIR: testDirectory }, stdio: ['ignore', 'ignore', 'pipe'],
});
let serverLog = ''; server.stderr.on('data', chunk => { serverLog += chunk; });
let browser;
const recoveryKey = 'erc-hub:idle-workspace:v1';
try {
  let ready = false;
  for (let attempt = 0; attempt < 50; attempt++) {
    try { await fetch(origin + '/login'); ready = true; break; } catch { await new Promise(done => setTimeout(done, 100)); }
  }
  assert.ok(ready, `Session test server did not start: ${serverLog}`);
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  const device = async (username) => {
    const context = await browser.newContext(); const page = await context.newPage();
    await page.goto(origin + '/login');
    await page.locator('[name="username"]').fill(username); await page.locator('[name="password"]').fill('Session test password!');
    await page.getByRole('button', { name: 'Sign in', exact: true }).click(); await page.waitForURL(origin + '/app');
    await page.waitForFunction(() => window.ERCHubRecovery && window.ERCHub);
    return { context, page };
  };
  const a = await device('session-one'), b = await device('session-one'), c = await device('session-one');
  const other = await device('session-two'), observer = await device('session-observer');
  const online = async (viewer, userId) => {
    const response = await viewer.context.request.get(origin + '/api/messages/presence');
    assert.equal(response.status(), 200);
    return (await response.json()).data.find(status => status.user_id === userId)?.online ?? false;
  };
  assert.equal(await online(other, 1), true, 'Accounts online elsewhere in the Hub must be visible to their message recipients.');
  assert.equal((await observer.context.request.get(origin + '/api/messages/presence')).status(), 403, 'An Observer without Messaging access cannot enumerate connectivity.');
  const oldCsrf = await c.page.evaluate(() => document.body.dataset.csrfToken);
  for (const scope of ['device', 'everywhere']) {
    const rejected = await a.context.request.post(origin + '/logout', { form: { _csrf: 'invalid', scope } });
    assert.equal(rejected.status(), 419);
  }
  const malformedScope = await a.context.request.post(origin + '/logout', { form: { _csrf: await a.page.evaluate(() => document.body.dataset.csrfToken), scope: 'unknown' } });
  assert.equal(malformedScope.status(), 422);
  for (const account of [a, b, c]) assert.equal((await account.context.request.get(origin + '/api/session/status')).status(), 200, 'Invalid-CSRF logout must not revoke any device.');
  await a.page.locator('[name="draft_note"]').fill('Discard on this device only');
  await a.page.evaluate(() => { window.ERCHubRecovery.capture(); window.ERCHubRecovery.prepareForTimeout(); });
  await b.page.locator('[name="draft_note"]').fill('Keep this on the other device');
  await a.page.getByRole('button', { name: 'Sign Out', exact: true }).click(); await a.page.waitForURL(origin + '/login');
  assert.equal(await a.page.evaluate(key => sessionStorage.getItem(key), recoveryKey), null, 'Device sign-out must discard its own private drafts.');
  for (const account of [b, c]) assert.equal((await account.context.request.get(origin + '/api/session/status')).status(), 200, 'Device sign-out must not revoke another device.');
  assert.equal(await online(other, 1), true, 'Device-only sign-out must keep the account online through its other sessions.');
  assert.equal(await b.page.locator('[name="draft_note"]').inputValue(), 'Keep this on the other device');
  await a.page.locator('[name="username"]').fill('session-one'); await a.page.locator('[name="password"]').fill('Session test password!');
  await a.page.getByRole('button', { name: 'Sign in', exact: true }).click(); await a.page.waitForURL(origin + '/app');
  await a.page.waitForFunction(() => window.ERCHubRecovery && window.ERCHub);
  console.log('Device-only sign-out, isolated draft cleanup and both CSRF-protected choices passed.');
  await b.page.locator('[name="draft_note"]').fill('Private unfinished note');
  await b.page.evaluate(() => { window.ERCHubRecovery.capture(); window.ERCHubRecovery.prepareForTimeout(); });
  assert.ok(await b.page.evaluate(key => sessionStorage.getItem(key), recoveryKey));
  await a.page.getByRole('button', { name: 'Sign Out Everywhere' }).click(); await a.page.waitForURL(origin + '/login');
  await Promise.all([b.page.waitForURL(/\/login\?session=revoked$/, { timeout: 12000 }), c.page.waitForURL(/\/login\?session=revoked$/, { timeout: 12000 })]);
  assert.equal(await online(other, 1), false, 'Account-wide sign-out must also make the account offline.');
  assert.equal(await b.page.evaluate(key => sessionStorage.getItem(key), recoveryKey), null, 'Remote logout must discard drafts, including already-pending recovery, and pagehide must not recapture them.');
  await a.page.goBack();
  await a.page.waitForURL(/\/login(?:\?|$)/);
  assert.equal(await a.page.getByRole('heading', { name: 'Protected workspace' }).count(), 0, 'Back navigation must not restore a logged-out private workspace.');
  for (const account of [other, observer]) assert.equal((await account.context.request.get(origin + '/api/session/status')).status(), 200, 'Another account must remain signed in.');
  console.log('Three browser devices: CSRF-protected account-wide logout, automatic redirects, discarded private drafts and unrelated-account isolation passed.');

  // A new login must stay valid when an old logged-out device makes a request.
  await b.page.locator('[name="username"]').fill('session-one'); await b.page.locator('[name="password"]').fill('Session test password!');
  await b.page.getByRole('button', { name: 'Sign in', exact: true }).click(); await b.page.waitForURL(origin + '/app');
  await c.context.request.post(origin + '/logout', { form: { _csrf: oldCsrf, scope: 'everywhere' } });
  assert.equal((await b.context.request.get(origin + '/api/session/status')).status(), 200);
  assert.equal(await online(other, 1), true, 'A fresh sign-in must restore online status despite stale-device requests.');

  // Exercise the shared live-stream handler with the same event the real Auth
  // stream guard emits. The fallback timer remains independently tested above.
  await b.page.waitForFunction(() => window.ERCHub && window.ERCHubRecovery);
  await b.page.locator('[name="draft_note"]').fill('Keep this draft when renewing a live connection');
  await b.page.evaluate(() => {
    const source = new EventTarget(); source.close = () => { window.__renewedStreamClosed = true; };
    window.ERCHub.watchSessionStream(source, () => { window.__renewedStreamConnected = true; });
    source.dispatchEvent(new MessageEvent('session', { data: JSON.stringify({ reason: 'session_revoked' }) }));
  });
  await b.page.waitForFunction(() => window.__renewedStreamConnected);
  assert.equal(await b.page.evaluate(() => window.__renewedStreamClosed), true);
  assert.equal(b.page.url(), origin + '/app', 'An old stream must not sign out a browser whose current cookie is valid.');
  assert.equal(await b.page.locator('[name="draft_note"]').inputValue(), 'Keep this draft when renewing a live connection');
  assert.notEqual(await b.page.evaluate(() => document.body.dataset.sessionEnding), '1');
  await b.page.evaluate(() => {
    const source = new EventTarget(); source.close = () => sessionStorage.setItem('test-stream-closed', '1');
    window.ERCHub.watchSessionStream(source); window.__sessionStream = source;
  });
  const d = await device('session-one');
  await d.page.getByRole('button', { name: 'Sign Out Everywhere' }).click(); await d.page.waitForURL(origin + '/login');
  await b.page.evaluate(() => window.__sessionStream.dispatchEvent(new MessageEvent('session', { data: JSON.stringify({ reason: 'session_revoked' }) })));
  await b.page.waitForURL(/\/login\?session=revoked$/);
  assert.equal(await b.page.evaluate(() => sessionStorage.getItem('test-stream-closed')), '1');
  console.log('Fresh sign-in protection and the shared live-stream session-end handler passed.');

  // Deliberate remote sign-out discards state; idle sign-out still recovers it.
  const idle = await device('session-two');
  await idle.page.locator('[name="draft_note"]').fill('Recover after inactivity');
  await idle.context.request.post(origin + '/test/expire-session', { headers: { 'X-CSRF-Token': await idle.page.evaluate(() => document.body.dataset.csrfToken) } });
  await idle.page.evaluate(() => window.ERCHub.api('/api/session/status').catch(() => {}));
  await idle.page.waitForURL(/\/login\?session=inactive$/);
  assert.equal(await idle.page.evaluate(key => JSON.parse(sessionStorage.getItem(key)).pending, recoveryKey), true);
  assert.equal((await other.context.request.get(origin + '/api/session/status')).status(), 200);
  console.log('Existing inactivity recovery remains separate from account-wide logout.');

  // Older clients without an explicit scope retain the original device-only behaviour.
  const legacy = await device('session-two');
  await legacy.context.request.post(origin + '/logout', { form: { _csrf: await legacy.page.evaluate(() => document.body.dataset.csrfToken) } });
  assert.equal((await legacy.context.request.get(origin + '/api/session/status')).status(), 401);
  assert.equal((await other.context.request.get(origin + '/api/session/status')).status(), 200);
  console.log('A legacy sign-out without an explicit scope stays device-only.');
} finally {
  if (browser) await browser.close();
  if (server.pid && server.exitCode === null) {
    const ended = new Promise(done => server.once('exit', done)); server.kill(); await ended;
  }
  // Only remove this test's freshly created, explicitly checked temporary directory.
  if (dirname(testDirectory) === resolve(tmpdir()) && basename(testDirectory).startsWith('erc-hub-session-tests-')) rmSync(testDirectory, { recursive: true, force: true });
}
