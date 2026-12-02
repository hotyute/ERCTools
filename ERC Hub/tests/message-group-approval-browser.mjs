import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdtemp, rm, mkdir } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { createServer } from 'node:net';
import { get } from 'node:http';
import { resolve, dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const temp = await mkdtemp(join(tmpdir(), 'erc-group-approvals-'));
const output = join(root, 'tmp/message-group-approvals');
await mkdir(output, { recursive: true });
const socket = createServer(); await new Promise(r => socket.listen(0, '127.0.0.1', r));
const port = socket.address().port; await new Promise(r => socket.close(r));
const url = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/message-groups-fixture.php'], {
  cwd: root, windowsHide: true, env: { ...process.env, ERC_GROUP_TEST_DB: join(temp, 'messages.sqlite'), ERC_GROUP_APPROVAL: '1' },
});
let logs = ''; server.stderr.on('data', b => logs += b); server.stdout.on('data', b => logs += b);
let browser;
const live = page => page.locator('[data-messages-root]').evaluate(node => node.dispatchEvent(new Event('erc:live-update')));
try {
  for (let i = 0; i < 50; i++) {
    const ready = await new Promise(resolve => get(url, response => { response.resume(); response.on('end', () => resolve(response.statusCode === 200)); }).on('error', () => resolve(false)));
    if (ready) break; await new Promise(r => setTimeout(r, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  for (const [width, motion] of [[1280, 'no-preference'], [390, 'no-preference'], [320, 'reduce']]) {
    const adminContext = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: motion, extraHTTPHeaders: { 'X-Test-User': '1' } });
    const staffContext = await browser.newContext({ viewport: { width, height: 900 }, reducedMotion: motion, extraHTTPHeaders: { 'X-Test-User': '2' } });
    const admin = await adminContext.newPage(); const staff = await staffContext.newPage();
    const errors = []; admin.on('pageerror', e => errors.push(e.message)); staff.on('pageerror', e => errors.push(e.message));
    await adminContext.request.post(`${url}/api/test/groups-on-approval`, { data: { enabled: true } });
    await staff.goto(url + '/messages');
    assert.match(await staff.locator('[data-new-group]').innerText(), /Request Group/);
    const name = `Proposed Group ${width}`;
    const compose = staff.locator('[data-compose-dialog]');
    const requestGroup = async groupName => {
      await staff.locator('[data-new-group]').click();
      await compose.waitFor({ state: 'visible' });
      await staff.waitForFunction(() => document.activeElement === document.querySelector('[data-recipient-search]'));
      assert.equal(await compose.locator('h2').innerText(), 'Request Group');
      assert.ok(await compose.locator('[data-compose-message-field]').isHidden());
      assert.ok(await compose.locator('[data-compose-attachments]').isHidden());
      await compose.locator('[data-compose-group-name]').fill(groupName);
      await compose.locator('[data-recipient-option]').filter({ has: staff.locator('input[value="1"]') }).click();
      await compose.locator('[data-recipient-option]').filter({ has: staff.locator('input[value="3"]') }).click();
      assert.equal(await compose.locator('[data-compose-submit]').innerText(), 'Request Group');
      await compose.locator('[data-compose-submit]').click();
      await compose.waitFor({ state: 'hidden' });
    };
    await requestGroup(name);
    const staffOverview = (await (await staffContext.request.get(url + '/api/messages')).json()).data;
    const pending = staffOverview.group_requests.find(request => request.group_name === name);
    assert.ok(pending);
    assert.ok(!staffOverview.conversations.some(chat => chat.group_name === name), 'Unapproved group appeared as a chat');
    const otherOverview = (await (await staffContext.request.get(url + '/api/messages', { headers: { 'X-Test-User': '3' } })).json()).data;
    assert.ok(!otherOverview.group_requests.some(request => request.id === pending.id), 'Proposed members saw a private pending request');
    await staff.locator('[data-open-group-requests]').click();
    const staffQueue = staff.locator('[data-group-requests-dialog]');
    await staffQueue.waitFor({ state: 'visible' });
    assert.match(await staffQueue.innerText(), /Awaiting Approval/);
    assert.equal(await staffQueue.locator('[data-group-request-decision]').count(), 0);
    await staffQueue.locator('[data-group-requests-close]').first().click();
    const denied = await staffContext.request.post(`${url}/api/messages/group-requests/${pending.id}/approve`, { data: {} });
    assert.equal(denied.status(), 422, 'A non-administrator approved a group');
    await admin.goto(url + '/messages?group-requests=1');
    const queue = admin.locator('[data-message-admin-dialog]');
    await queue.waitFor({ state: 'visible' });
    const card = queue.locator(`[data-group-request-id="${pending.id}"]`);
    await card.waitFor();
    assert.equal(await queue.locator('h2').innerText(), 'Private Messages Admin');
    assert.equal(await queue.locator('[data-message-admin-tab="group-requests"]').getAttribute('aria-selected'), 'true');
    const overflow = await card.evaluate(node => node.scrollWidth > node.clientWidth + 1 || node.getBoundingClientRect().right > node.parentElement.getBoundingClientRect().right + 1);
    assert.equal(overflow, false, `${width}px request card overflow`);
    assert.ok(await queue.locator('.dialog-foot [data-message-admin-close]').isVisible(), 'Keep Close available on mobile');
    await queue.evaluate(async node => { await Promise.all(node.getAnimations({ subtree: true }).map(animation => animation.finished.catch(() => {}))); });
    await queue.screenshot({ path: join(output, `approval-${width}.png`) });
    await card.locator('[data-group-request-decision="approve"]').click();
    await admin.locator('[data-confirm-dialog]').waitFor({ state: 'visible' });
    await admin.locator('[data-confirm-button]').click();
    await card.waitFor({ state: 'detached' });
    const repeated = await adminContext.request.post(`${url}/api/messages/group-requests/${pending.id}/approve`, { data: {} });
    assert.equal(repeated.status(), 422, 'Repeated approval created another group');
    await live(staff);
    const row = staff.locator('[data-conversation-row]').filter({ hasText: name });
    await row.waitFor(); await row.click();
    await staff.locator('[data-system-event="group_approved"]').waitFor();
    await staff.locator('[data-message-input]').fill('First message after approval');
    await staff.locator('[data-message-send]').click();
    await staff.locator('.message-bubble p').filter({ hasText: 'First message after approval' }).waitFor();
    await requestGroup(`Declined Group ${width}`);
    await live(admin);
    const decline = queue.locator('[data-group-request-id]').filter({ hasText: `Declined Group ${width}` });
    await decline.waitFor();
    await decline.locator('[data-group-request-decision="reject"]').click();
    await admin.locator('[data-confirm-dialog]').waitFor({ state: 'visible' });
    await admin.locator('[data-confirm-button]').click();
    await decline.waitFor({ state: 'detached' });
    await live(staff);
    await staff.waitForFunction(() => document.querySelector('[data-open-group-requests]').hidden);
    assert.match(await staff.locator('[data-thread-name]').innerText(), new RegExp(name), 'Reviewing a request changed the open chat');
    // A real setting change removes group requests from the button and dropdown live.
    await adminContext.request.post(`${url}/api/test/groups-on-approval`, { data: { enabled: false } });
    await live(staff);
    await staff.locator('[data-new-group]').waitFor({ state: 'hidden' });
    await staff.locator('[data-new-message]').click();
    assert.equal(await compose.locator('option[value="group"]').evaluate(node => node.disabled && node.hidden), true);
    await compose.locator('[data-dialog-close]').first().click();
    const forbidden = await staffContext.request.post(`${url}/api/messages`, { data: { mode: 'group', recipient_user_ids: [1,3], group_name: 'Blocked', message: '' } });
    assert.equal(forbidden.status(), 422);
    await staff.locator('[data-message-input]').fill('Existing group remains available');
    await staff.locator('[data-message-send]').click();
    await staff.locator('.message-bubble p').filter({ hasText: 'Existing group remains available' }).waitFor();
    assert.deepEqual(errors, []);
    console.log(`${width}px (${motion}): approval request, private queue, admin-only approve/decline, notifications, duplicate review, live switch, existing groups and layout passed.`);
    await adminContext.close(); await staffContext.close();
  }
} catch (error) { console.error(logs.slice(-4000)); throw error; }
finally {
  if (browser) await browser.close();
  const ended = new Promise(r => server.once('exit', r)); server.kill(); await ended;
  await rm(temp, { recursive: true, force: true });
}
