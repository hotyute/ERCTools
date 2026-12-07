import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_NOTICE_LIVE_COLUMNS_FIXTURE: '1' },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const host = 'https://notice-reply-seen.test';
const replyUrl = '/tools/notice-board?month=2026-11&reply=102#notice-3';
const contentTypes = { css: 'text/css', js: 'text/javascript', svg: 'image/svg+xml' };
const time = '2026-11-20T10:00:00Z';

try {
  for (const [width, height, readOnly] of [[1440, 900, false], [390, 770, true]]) {
    const viewer = { id: readOnly ? 9 : 7, display_name: readOnly ? 'Read-only colleague' : 'Notice author', seen_at: time };
    const pending = new Map();
    const errors = [];
    const requests = [];
    const page = await browser.newPage({ viewport: { width, height }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(8000);
    page.on('pageerror', (error) => errors.push(error.message));
    await page.addInitScript(() => {
      window.__replyTabHidden = true;
      Object.defineProperty(document, 'hidden', { get: () => window.__replyTabHidden });
    });

    const thread = () => ({
      notice_id: 3, title: 'Discuss the notice', can_reply: !readOnly, expired: false, reply_count: 20,
      replies: Array.from({ length: 20 }, (_, index) => {
        const id = 101 + index;
        const people = pending.get(id) || [];
        const own = id === 119;
        return {
          id, notice_id: 3, author_user_id: own ? viewer.id : 8, author_name: own ? viewer.display_name : 'Reply author',
          body: `Reply ${id}. ${'Details from the discussion. '.repeat(15)}`,
          author_initials: 'RA', author_position: 'ERC', created_at: time, updated_at: time,
          is_viewer: own, can_edit: own, seen_by: people, seen_by_viewer: people.some((person) => person.id === viewer.id),
        };
      }),
    });

    await page.route(host + '/**', async (route) => {
      const path = new URL(route.request().url()).pathname;
      if (/^\/assets\/[a-z0-9._-]+$/i.test(path)) {
        try { return route.fulfill({ body: await readFile(resolve(root, 'public', path.slice(1))), contentType: contentTypes[path.split('.').at(-1)] }); }
        catch { return route.fulfill({ status: 404 }); }
      }
      if (path === '/api/notices/3/replies') return route.fulfill({ json: { ok: true, data: thread() } });
      if (path === '/api/notices/3/replies/seen') {
        assert.equal(route.request().method(), 'POST');
        assert.equal(route.request().headers()['x-csrf-token'], 'reply-receipts-fixture');
        const { ids } = route.request().postDataJSON();
        requests.push(...ids);
        for (const id of ids) pending.set(id, [...(pending.get(id) || []), viewer]);
        return route.fulfill({ json: { ok: true, updated: ids.length } });
      }
      if (path === '/api/notifications/read') {
        assert.deepEqual(route.request().postDataJSON(), { ids: [11] });
        return route.fulfill({ json: { ok: true } });
      }
      if (path.startsWith('/api/')) return route.fulfill({ json: { ok: true, data: { people: [], items: [] } } });
      const board = path === '/tools/notice-board';
      const content = board
        ? markup.replace('data-notice-replies-readonly="0"', `data-notice-replies-readonly="${Number(readOnly)}"`)
        : `<section data-notification-page-list><article class="unread" data-page-notification-row><a data-page-notification-id="11" href="${replyUrl}">New reply to your notice</a></article></section>`;
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<!doctype html><html>
        <head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css">
        <script defer src="/assets/app.js"></script>${board ? '<script defer src="/assets/link-previews.js"></script><script defer src="/assets/notice-board.js"></script>' : ''}</head>
        <body data-user-id="${viewer.id}" data-observer-readonly="${Number(readOnly)}" data-csrf-token="reply-receipts-fixture"
        data-notifications-live="0" data-session-idle-minutes="0">${content}<div data-toast-stack></div></body></html>` });
    });

    if (readOnly) await page.goto(host + replyUrl);
    else {
      await page.goto(host + '/notifications');
      const link = page.getByRole('link', { name: 'New reply to your notice' });
      await Promise.all([page.waitForURL(/notice-board.*reply=102/), link.click()]);
    }
    const popup = page.locator('[data-notice-replies-dialog]');
    const board = page.locator('[data-notice-board]');
    const replyButtons = board.locator('[data-notice-replies="3"]');
    const target = popup.locator('[data-notice-reply-id="102"]');
    await target.waitFor().catch(async (error) => {
      throw new Error(`Discussion did not load at ${width}px: ${await popup.textContent()} · ${errors.join(', ')}`, { cause: error });
    });
    await page.waitForTimeout(950);
    assert.deepEqual(requests, [], 'A foreground notification link opened in a background tab recorded views.');
    await page.evaluate(() => {
      window.__replyTabHidden = false;
      document.dispatchEvent(new Event('visibilitychange'));
    });
    if (!readOnly) await popup.locator('[data-notice-reply-id="102"].notification-arrival').waitFor();
    await target.locator('summary').filter({ hasText: 'Seen by 1' }).waitFor();
    assert.equal(requests.includes(102), true, 'The deep-linked reply did not register a view.');
    assert.equal(requests.includes(120), false, 'Opening the discussion counted replies outside the scroll viewport.');

    await target.locator('summary').click();
    assert.equal(await target.getByText(viewer.display_name, { exact: true }).count(), 1);
    const names = pending.get(102);
    names.push({ id: 14, display_name: 'Another colleague', seen_at: time });
    await board.dispatchEvent('erc:live-revision');
    await target.getByText('Another colleague', { exact: true }).waitFor();
    assert.equal(await target.locator('details').evaluate((node) => node.open), true, 'A live update collapsed the open Seen by list.');
    assert.equal(requests.filter((id) => id === 102).length, 1);
    const seenLayout = await target.locator('.notice-reply-seen-list').evaluate((list) => {
      const rows = [...list.children].map((line) => {
        const name = line.firstElementChild.getBoundingClientRect();
        const time = line.lastElementChild.getBoundingClientRect();
        return { width: time.right - name.left, gap: time.left - name.right };
      });
      return { width: list.getBoundingClientRect().width, rows };
    });
    assert.ok(seenLayout.width <= Math.max(...seenLayout.rows.map((row) => row.width)) + 18, 'Seen by should size to its contents.');
    assert.ok(seenLayout.rows.every(({ gap }) => gap >= 0 && gap <= 10), 'Each timestamp should sit beside its reader’s name.');

    // Treat other replies as already seen in another tab before reading the final one here.
    for (const reply of thread().replies) {
      if (reply.id !== 120 && !reply.is_viewer && !reply.seen_by_viewer) pending.set(reply.id, [viewer]);
    }
    await board.dispatchEvent('erc:live-revision');
    await page.waitForFunction(() => document.querySelector('[data-notice-replies="3"]')?.dataset.unreadReplies === '1');
    assert.deepEqual(await replyButtons.evaluateAll((buttons) => buttons.map((button) => button.dataset.unreadReplies)), ['1', '1']);
    await popup.locator('[data-notice-replies-body]').evaluate((body) => { body.scrollTop = body.scrollHeight; });
    const last = popup.locator('[data-notice-reply-id="120"]');
    await last.locator('summary').filter({ hasText: 'Seen by 1' }).waitFor();
    assert.deepEqual(await replyButtons.evaluateAll((buttons) => buttons.map((button) =>
      [button.dataset.replyCount, button.hasAttribute('data-unread-replies'), button.getAttribute('aria-label').includes('unread')])),
    [['20', false, false], ['20', false, false]], 'Seeing the last unread reply should stop the indicator in both views.');
    assert.equal(requests.includes(119), false, 'A viewer was added to their own reply.');
    assert.equal(requests.filter((id) => id === 120).length, 1);
    if (process.env.ERC_REPLY_SEEN_OUTPUT) {
      await target.scrollIntoViewIfNeeded();
      await page.screenshot({ path: resolve(process.env.ERC_REPLY_SEEN_OUTPUT, `seen-by-${width}.png`) });
    }
    await popup.getByRole('button', { name: 'Done' }).click();
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Notice reply receipts at ${width}px passed for visible-only tracking, deep links, read access and live reader lists.`);
  }
} finally {
  await browser.close();
}
