import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (empty = false, inbox = 'activity') => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notification_delete_all.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_NOTIFICATION_PAGE_FIXTURE: '1', ERC_NOTIFICATION_PAGE_EMPTY: empty ? '1' : '0', ERC_NOTIFICATION_PAGE_INBOX: inbox },
});
const markup = fixture();
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });

try {
  for (const [width, motion] of [[1440, 'no-preference'], [390, 'no-preference'], [320, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: motion });
    const errors = []; const mutations = [];
    let data = { unread_count: 4, module_counts: { rota: 4 }, message_unread_count: 9, hours_review_count: 3,
      items: Array.from({ length: 7 }, (_, index) => ({ id: 158 - index, type: 'custom_reminder', title: `Notification ${158 - index}`,
        message: 'Fixture notification details', link_url: '/rota', is_read: index % 2 === 1, created_at: '2026-10-14T08:00:00Z' })) };
    const initialData = structuredClone(data);
    const recount = () => {
      data.unread_count = data.items.filter(item => !item.is_read).length;
      data.module_counts = data.unread_count ? { rota: data.unread_count } : {};
    };
    let failDelete = false; let holdRead = false; let heldRead = null; let oldReadData = null;
    await page.addInitScript(() => {
      window.__streams = [];
      window.EventSource = class {
        listeners = {};
        constructor() { window.__streams.push(this); }
        addEventListener(name, callback) { this.listeners[name] = callback; }
        close() {}
      };
    });
    await page.route('https://notifications.test/**', async route => {
      const url = new URL(route.request().url()); const method = route.request().method();
      if (!url.pathname.startsWith('/api/')) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: markup });
      if (url.pathname === '/api/notifications' && method === 'GET') {
        assert.equal(url.searchParams.get('limit'), '100', 'The page should use the existing full-inbox fetch.');
        if (holdRead) {
          holdRead = false; heldRead = route; oldReadData = structuredClone(data); return;
        }
        return route.fulfill({ json: { ok: true, data } });
      }
      mutations.push({ path: url.pathname, method, headers: route.request().headers(), body: route.request().postData() });
      assert.equal(route.request().headers()['x-csrf-token'], 'notification-fixture', 'Notification changes must include the existing CSRF token.');
      if (url.pathname === '/api/notifications' && method === 'DELETE') {
        if (failDelete) return route.fulfill({ status: 500, json: { ok: false, error: 'Fixture deletion failed.' } });
        const selected = route.request().postDataJSON()?.ids;
        if (selected) {
          const before = data.items.length;
          data.items = data.items.filter(item => !selected.includes(item.id));
          recount();
          return route.fulfill({ json: { ok: true, deleted_count: before - data.items.length, data } });
        }
        data = { unread_count: 0, module_counts: {}, items: [] };
        return route.fulfill({ json: { ok: true, deleted_count: 151, data } });
      }
      if (url.pathname === '/api/notifications/read' && method === 'POST') {
        const selection = route.request().postDataJSON();
        data.items.forEach(item => { if (selection.all || selection.ids.includes(item.id)) item.is_read = true; });
        recount();
        return route.fulfill({ json: { ok: true, data } });
      }
      if (/^\/api\/notifications\/\d+$/.test(url.pathname) && method === 'DELETE') {
        data.items = data.items.filter(item => item.id !== Number(url.pathname.split('/').at(-1)));
        return route.fulfill({ json: { ok: true, deleted: true, data } });
      }
      throw new Error(`Unexpected notification request: ${method} ${url.pathname}`);
    });
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('https://notifications.test/notifications');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    const removeAll = page.locator('[data-page-delete-all-notifications]');
    const markRead = page.locator('[data-page-mark-all-read]');
    assert.equal(await removeAll.isVisible(), true, 'The server-rendered page must offer Delete all.');
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.waitForSelector('[data-page-notification-id="158"]');
    assert.equal(await page.locator('[data-page-notification-row]').count(), 7);
    if (process.env.ERC_NOTIFICATION_OUTPUT) await page.locator('.notifications-page').screenshot({ path: resolve(process.env.ERC_NOTIFICATION_OUTPUT, `notifications-delete-all-${width}.png`), animations: 'disabled' });
    assert.equal(await page.locator('.notifications-page').evaluate(node => node.scrollWidth <= node.clientWidth + 1), true, 'The action buttons must fit the narrow page.');

    const selectAll = page.locator('[data-notification-select-all]');
    const selectionCount = page.locator('[data-notification-selection-count]');
    const selectedRead = page.locator('[data-notification-selected-read]');
    const selectedDelete = page.locator('[data-notification-selected-delete]');
    const clearSelection = page.locator('[data-notification-selection-clear]');
    const check = id => page.locator(`[data-notification-select="${id}"]`);
    const refreshLive = () => page.evaluate(() => window.__streams[0].listeners.module({ data: JSON.stringify({ channel: 'notifications-2', revision: 1 }) }));
    assert.equal(await check(158).isChecked(), false);
    await check(158).check();
    await check(156).focus();
    await page.keyboard.press('Space');
    assert.equal(await selectionCount.textContent(), '2 selected');
    assert.equal(await selectAll.evaluate(node => node.indeterminate), true);
    assert.equal(await page.locator('.notification-page-item.is-selected').count(), 2);
    assert.equal(mutations.length, 0, 'Selecting must not mark read, follow links or write to the server.');
    await page.evaluate(() => { window.__selectedCheckbox = document.querySelector('[data-notification-select="158"]'); });
    data.items.unshift({ ...data.items[0], id: 199, title: 'New unselected live notification', is_read: false });
    recount();
    await refreshLive();
    await page.waitForSelector('[data-notification-select="199"]');
    assert.equal(await check(199).isChecked(), false, 'New activity must not be silently selected.');
    assert.equal(await check(158).isChecked(), true);
    assert.equal(await selectionCount.textContent(), '2 selected');
    assert.equal(await page.evaluate(() => window.__selectedCheckbox === document.querySelector('[data-notification-select="158"]')), true, 'Live updates must preserve selected checkbox identity.');
    data.items = data.items.filter(item => item.id !== 156);
    recount();
    await refreshLive();
    await page.waitForFunction(() => !document.querySelector('[data-notification-select="156"]'));
    assert.equal(await selectionCount.textContent(), '1 selected', 'An externally removed notification must leave the selection.');
    await selectedRead.click();
    await page.waitForFunction(() => document.querySelector('[data-notification-selected-read]').disabled && !document.querySelector('[data-page-notification-id="158"]').closest('article').classList.contains('unread'));
    assert.deepEqual(JSON.parse(mutations.at(-1).body), { ids: [158] }, 'Mark read must target only the selected ID.');
    assert.equal(await check(158).isChecked(), true, 'Reading should preserve the selection for a later delete.');
    assert.equal(data.items.find(item => item.id === 199).is_read, false, 'Mark selected read must not read a new unselected alert.');
    await selectedDelete.click();
    const selectionConfirm = page.locator('[data-confirm-dialog]');
    assert.match(await selectionConfirm.innerText(), /Delete 1 selected notification/);
    if (width > 600) await selectionConfirm.getByRole('button', { name: 'Cancel', exact: true }).click();
    else await selectionConfirm.getByRole('button', { name: 'Close', exact: true }).click();
    await page.waitForFunction(() => !document.querySelector('[data-confirm-dialog]').open);
    assert.equal(mutations.filter(item => item.method === 'DELETE').length, 0);
    assert.equal(await check(158).isChecked(), true, 'Cancel must keep the selected notification.');
    failDelete = true;
    await selectedDelete.click();
    await selectionConfirm.locator('[data-confirm-button]').click();
    await page.waitForFunction(() => !document.querySelector('[data-notification-selected-delete]').disabled);
    assert.equal(await check(158).isChecked(), true, 'A failed delete must preserve the selection for retry.');
    assert.deepEqual(JSON.parse(mutations.at(-1).body), { ids: [158] });
    failDelete = false;
    await selectedDelete.click();
    await selectionConfirm.locator('[data-confirm-button]').click();
    await page.waitForFunction(() => !document.querySelector('[data-notification-select="158"]'));
    assert.equal(await selectionCount.textContent(), '0 selected');
    assert.equal(await check(199).count(), 1, 'Deleting selected must retain unselected activity.');
    await selectAll.check();
    assert.equal(await selectionCount.textContent(), '6 selected');
    data.items.unshift({ ...data.items[0], id: 201, title: 'Later activity is not selected', is_read: false });
    recount();
    await refreshLive();
    await page.waitForSelector('[data-notification-select="201"]');
    assert.equal(await selectAll.evaluate(node => node.indeterminate), true, 'Select all should become partial when new activity arrives.');
    assert.equal(await check(201).isChecked(), false);
    assert.equal(await selectionCount.textContent(), '6 selected');
    if (process.env.ERC_NOTIFICATION_OUTPUT) {
      await page.locator('[data-toast-stack]').evaluate(node => node.replaceChildren());
      await page.locator('.notifications-page').screenshot({ path: resolve(process.env.ERC_NOTIFICATION_OUTPUT, `notifications-selected-${width}.png`), animations: 'disabled' });
    }
    assert.equal(await page.locator('.notifications-page').evaluate(node => node.scrollWidth <= node.clientWidth + 1), true, 'The selected-action toolbar must fit on mobile.');
    await selectedDelete.click();
    await selectionConfirm.locator('[data-confirm-button]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-notification-select]').length === 1);
    assert.equal(await check(201).count(), 1, 'Deleting a prior Select all must not delete later arrivals.');
    assert.equal(await page.locator('[data-message-badge]').textContent(), '9');
    assert.equal(await page.locator('[data-hours-review-count]').textContent(), '3');
    await check(201).check();
    await clearSelection.click();
    assert.equal(await selectionCount.textContent(), '0 selected');
    assert.equal(await check(201).isChecked(), false);
    assert.equal(await selectAll.isChecked(), false);
    assert.equal(await page.locator('[data-notification-selection-actions]').isVisible(), false);
    data = structuredClone(initialData);
    await refreshLive();
    await page.waitForSelector('[data-notification-select="158"]');
    mutations.length = 0;
    console.log(`Notification selection ${width}px: keyboard/subsets, select-all/partial states, live identity, pruning, selected read/delete, cancellation, retry, clearing and retained unselected records passed.`);

    await removeAll.click();
    const confirm = page.locator('[data-confirm-dialog]');
    assert.match(await confirm.innerText(), /all read and unread notifications in the activity inbox/);
    assert.match(await confirm.innerText(), /including older alerts/);
    assert.equal(await removeAll.isDisabled(), true, 'Repeated clicks must not open duplicate confirmations.');
    await removeAll.evaluate(button => button.click());
    if (width > 600) await confirm.getByRole('button', { name: 'Cancel', exact: true }).click();
    else if (motion === 'reduce') await page.keyboard.press('Escape');
    else await confirm.getByRole('button', { name: 'Close', exact: true }).click();
    await page.waitForFunction(() => !document.querySelector('[data-confirm-dialog]').open);
    assert.equal(mutations.length, 0, 'Cancellation must not delete anything.');
    assert.equal(await removeAll.isEnabled(), true);

    failDelete = true;
    await removeAll.click();
    await confirm.locator('[data-confirm-button]').click();
    await page.waitForFunction(() => !document.querySelector('[data-page-delete-all-notifications]').disabled);
    assert.equal(await page.locator('[data-page-notification-row]').count(), 7, 'A server error must retain the inbox.');
    assert.equal(await page.locator('[data-notification-badge]').textContent(), '4');
    assert.match(await page.locator('[data-toast-stack]').innerText(), /Fixture deletion failed/);
    failDelete = false;

    holdRead = true;
    await page.locator('[data-notification-trigger]').click();
    for (let attempt = 0; attempt < 30 && !heldRead; attempt++) await new Promise(done => setTimeout(done, 20));
    assert.ok(heldRead, 'The stale-response test must hold an older inbox fetch.');
    await page.locator('[data-notification-menu]').evaluate(node => { node.hidden = true; });
    await removeAll.click();
    await confirm.locator('[data-confirm-button]').click();
    await page.waitForFunction(() => document.querySelector('[data-notification-page-list] .empty-state'));
    assert.equal(await removeAll.isVisible(), false, 'Delete all should hide when the inbox is empty.');
    assert.equal(await markRead.isVisible(), false);
    assert.equal(await page.locator('[data-notification-badge]').isVisible(), false);
    assert.equal(await page.locator('[data-notification-count]').textContent(), '0');
    assert.equal(await page.locator('[data-module-notification-badge]').isVisible(), false);
    assert.equal(await page.locator('[data-message-badge]').textContent(), '9', 'Clearing notification alerts must not mark private messages read.');
    assert.equal(await page.locator('[data-hours-review-count]').textContent(), '3', 'Clearing alerts must not approve or remove hours entries.');
    assert.equal(await page.locator('[data-notification-list] [data-notification-id]').count(), 0);
    assert.match(await page.locator('[data-toast-stack]').innerText(), /151 notifications have been removed/);
    await heldRead.fulfill({ json: { ok: true, data: oldReadData } });
    await page.waitForTimeout(100);
    assert.equal(await page.locator('[data-page-notification-row]').count(), 0, 'A late pre-delete fetch must not restore removed notifications.');

    data = { unread_count: 1, module_counts: { messages: 1 }, message_unread_count: 9, hours_review_count: 3,
      items: [{ id: 200, type: 'custom_reminder', title: 'New activity after clearing', message: 'Later alerts still arrive.',
        link_url: '/rota', is_read: false, created_at: '2026-10-14T08:01:00Z' }] };
    await page.evaluate(() => window.__streams[0].listeners.module({ data: JSON.stringify({ channel: 'notifications-2', revision: 1 }) }));
    await page.waitForSelector('[data-page-notification-id="200"]');
    assert.equal(await removeAll.isVisible(), true, 'New live activity must restore the bulk-delete action.');
    assert.equal(await markRead.isVisible(), true);
    await markRead.click();
    await page.waitForFunction(() => document.querySelector('[data-page-mark-all-read]').hidden);
    assert.equal(await removeAll.isVisible(), true, 'Read-only notifications must also remain bulk-deletable.');
    await page.locator('[data-page-notification-row] [data-delete-notification="200"]').click();
    await confirm.locator('[data-confirm-button]').click();
    await page.waitForFunction(() => document.querySelector('[data-page-delete-all-notifications]').hidden);
    assert.equal(await page.locator('[data-notification-page-list] .empty-state').count(), 1, 'Individual deletion should share the same empty state.');
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Notification bulk deletion ${width}px: confirmation/cancel, CSRF, errors, badges, stale reads, new live alerts, read-only alerts and individual deletion passed (${motion}).`);
  }

  const messagePage = await browser.newPage({ viewport: { width: 390, height: 900 } });
  const messageMarkup = fixture(false, 'messages');
  const messageData = {
    unread_count: 1, message_unread_count: 9, module_counts: { rota: 1 },
    items: [{ id: 411, title: 'An activity alert', message: 'Keep this alert.', link_url: '/rota', created_at: '2026-12-14T09:00:00Z', is_read: false }],
    messages: { unread_count: 1, items: [{ id: 412, title: 'A private message', message: 'Delete just this alert.', link_url: '/messages?conversation=8&message=17', created_at: '2026-12-14T08:00:00Z', is_read: false }] },
  };
  const messageDeletes = [];
  await messagePage.route('https://notifications.test/**', async (route) => {
    const { pathname, searchParams } = new URL(route.request().url());
    if (pathname === '/notifications') return route.fulfill({ contentType: 'text/html', body: messageMarkup });
    if (pathname === '/api/notifications' && route.request().method() === 'DELETE') {
      messageDeletes.push(searchParams.get('inbox'));
      messageData.messages = { unread_count: 0, items: [] };
      return route.fulfill({ json: { ok: true, data: messageData, deleted_count: 1 } });
    }
    return route.fulfill({ json: { ok: true, data: messageData } });
  });
  await messagePage.goto('https://notifications.test/notifications?inbox=messages');
  await messagePage.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await messagePage.evaluate(() => { document.body.dataset.notificationsLive = '0'; });
  await messagePage.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  const messagePageBell = messagePage.locator('[data-notification-trigger]');
  await messagePageBell.click();
  await messagePage.locator('[data-page-notification-id="412"]').waitFor();
  await messagePageBell.click();
  assert.equal(await messagePage.locator('[data-page-notification-id="411"]').count(), 0);
  await messagePage.locator('[data-page-delete-all-notifications]').click();
  const messageConfirm = messagePage.locator('[data-confirm-dialog]');
  assert.match(await messageConfirm.innerText(), /in the message inbox/);
  await messageConfirm.locator('[data-confirm-button]').click();
  await messagePage.locator('[data-notification-page-list] .empty-state').waitFor();
  assert.deepEqual(messageDeletes, ['messages']);
  assert.equal(await messagePage.locator('[data-notification-badge]').textContent(), '1');
  assert.equal(await messagePage.locator('[data-message-badge]').textContent(), '9');
  await messagePage.close();
  console.log('Message notification history: full inbox rendering and scoped delete-all passed.');

  const emptyPage = await browser.newPage();
  await emptyPage.setContent(fixture(true));
  await emptyPage.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  assert.equal(await emptyPage.locator('[data-page-delete-all-notifications]').isVisible(), false);
  assert.equal(await emptyPage.locator('[data-page-mark-all-read]').isVisible(), false);
  await emptyPage.close();
  console.log('Empty notification inbox: server-rendered bulk actions hidden.');
} finally {
  await browser.close();
}
