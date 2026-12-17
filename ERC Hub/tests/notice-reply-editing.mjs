import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = playground => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  encoding: 'utf8', env: { ...process.env, [playground ? 'ERC_NOTICE_RENDER_FIXTURE' : 'ERC_NOTICE_LIVE_COLUMNS_FIXTURE']: '1' },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [playground, width, motion] of [[false, 1440, 'no-preference'], [false, 390, 'no-preference'], [true, 390, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: motion });
    const errors = []; const writes = []; const deletes = []; const likes = [];
    let failures = false; let slowRead = null; let holdRead = false;
    let discussion = { notice_id: 3, title: 'Notice discussion', can_reply: true, expired: false, reply_count: 2, replies: [
      { id: 41, notice_id: 3, author_user_id: 7, author_name: 'Test Admin', author_initials: 'TA', author_position: 'Administrator',
        body: 'Original own reply', is_viewer: true, can_edit: true, created_at: '2026-10-01T09:00:00Z', updated_at: '2026-10-01T09:00:00Z' },
      { id: 42, notice_id: 3, author_user_id: 8, author_name: 'Other reader', author_initials: 'OR', author_position: 'ERC',
        like_count: 1, liked_by_me: false, seen_by_viewer: true,
        seen_by: [{ id: 7, display_name: 'Test Admin', seen_at: '2026-10-02T09:00:00Z' }],
        body: 'Other reader reply', is_viewer: false, can_edit: false, created_at: '2026-10-01T09:01:00Z', updated_at: '2026-10-01T09:01:00Z' },
    ] };
    await page.addInitScript(() => {
      window.__streams = [];
      window.EventSource = class {
        listeners = {}; readyState = 1;
        constructor() { window.__streams.push(this); }
        addEventListener(name, fn) { this.listeners[name] = fn; }
        close() {}
      };
    });
    const markup = `<body data-csrf-token="reply-fixture" data-user-id="7" data-notifications-live="0" data-session-idle-minutes="0">${fixture(playground)}<div class="toast-stack" data-toast-stack></div></body>`;
    await page.route('https://reply-edit.test/**', async route => {
      const address = new URL(route.request().url());
      if (!address.pathname.startsWith('/api/')) return route.fulfill({ contentType: 'text/html; charset=utf-8', body: markup });
      if (/\/notices\/3\/replies$/.test(address.pathname) && route.request().method() === 'GET') {
        if (holdRead) { holdRead = false; slowRead = route; return; }
        return route.fulfill({ json: { ok: true, data: discussion } });
      }
      if (/\/notices\/3\/replies\/42\/like$/.test(address.pathname) && route.request().method() === 'POST') {
        assert.equal(route.request().headers()['x-csrf-token'], 'reply-fixture');
        const { liked } = route.request().postDataJSON();
        likes.push({ path: address.pathname, liked });
        if (failures) return route.fulfill({ status: 500, json: { ok: false, error: 'Fixture like save failed.' } });
        const reply = discussion.replies.find(item => item.id === 42);
        reply.like_count += Number(liked) - Number(reply.liked_by_me);
        reply.liked_by_me = liked;
        return route.fulfill({ json: { ok: true, data: discussion } });
      }
      if (/\/notices\/3\/replies\/41$/.test(address.pathname) && route.request().method() === 'POST') {
        assert.equal(route.request().headers()['x-csrf-token'], 'reply-fixture');
        const payload = route.request().postDataJSON(); writes.push({ path: address.pathname, payload });
        if (failures) return route.fulfill({ status: 500, json: { ok: false, error: 'Fixture reply save failed.' } });
        if (payload.previous_reply !== discussion.replies[0].body) return route.fulfill({ status: 422, json: { ok: false, error: 'This reply has changed. Cancel and reopen Edit.' } });
        discussion.replies[0].body = payload.reply;
        discussion.replies[0].updated_at = '2026-10-14T10:00:00Z';
        return route.fulfill({ json: { ok: true, data: { ...discussion, updated: true } } });
      }
      if (/\/notices\/3\/replies\/41$/.test(address.pathname) && route.request().method() === 'DELETE') {
        assert.equal(route.request().headers()['x-csrf-token'], 'reply-fixture');
        deletes.push(address.pathname);
        if (failures) return route.fulfill({ status: 500, json: { ok: false, error: 'Fixture reply delete failed.' } });
        const replies = discussion.replies.filter((reply) => reply.id !== 41);
        discussion = { ...discussion, replies, reply_count: replies.length };
        return route.fulfill({ json: { ok: true, data: discussion } });
      }
      if (address.pathname === '/api/live/revision') return route.fulfill({ json: { ok: true, revision: 0 } });
      if (address.pathname.includes('composing')) return route.fulfill({ json: { ok: true, data: { people: [], users: [] } } });
      throw new Error(`Unexpected request: ${route.request().method()} ${address.pathname}`);
    });
    page.on('pageerror', error => errors.push(error.message));
    await page.goto('https://reply-edit.test/board');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.locator('[data-notice-board]').evaluate(node => { node.dataset.linkPreviews = '0'; });
    for (const name of ['app.js', 'link-previews.js', 'notice-board.js', 'live-module.js']) await page.addScriptTag({ path: resolve(root, 'public/assets', name) });
    await page.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
    await page.locator('[data-notice-replies="3"]:visible').first().click();
    const popup = page.locator('[data-notice-replies-dialog]');
    const input = popup.locator('[name="reply"]');
    const own = popup.locator('[data-notice-reply-id="41"]');
    await own.waitFor();
    assert.equal(await popup.locator('[data-notice-reply-edit]').count(), 1, 'Only the reply author should see Edit, even when they are an administrator.');
    assert.equal(await popup.locator('[data-notice-reply-delete]').count(), 1, 'Only the reply author should see Delete.');
    assert.equal(await own.locator('[data-notice-reply-edit] + [data-notice-reply-delete]').count(), 1, 'Delete belongs beside Edit.');
    await input.fill('Unsent new-reply draft');
    const other = popup.locator('[data-notice-reply-id="42"]');
    const like = other.locator('[data-notice-reply-like]');
    assert.equal(await own.locator('[data-notice-reply-like] svg').evaluate(icon => getComputedStyle(icon).fill), 'none');
    const likeIcon = like.locator('svg');
    assert.equal(await likeIcon.evaluate(icon => getComputedStyle(icon).fill), 'rgb(230, 83, 96)');
    assert.equal(await likeIcon.locator('path').last().evaluate(path => getComputedStyle(path).fill), 'rgb(253, 232, 238)');
    await other.locator('summary').click();
    await like.press('Space');
    await other.getByRole('button', { name: 'Like this reply, 2 likes', pressed: true }).waitFor();
    assert.equal(await like.evaluate(button => document.activeElement === button), true, 'Liking must preserve keyboard focus.');
    assert.equal(await other.locator('details[open]').count(), 1, 'Liking closed the Seen by list.');
    assert.equal(await input.inputValue(), 'Unsent new-reply draft');
    failures = true;
    await like.click();
    await page.getByText('Like not updated', { exact: true }).waitFor();
    assert.equal(await like.getAttribute('aria-pressed'), 'true', 'A failed unlike changed the saved state.');
    failures = false;
    await like.click();
    await other.getByRole('button', { name: 'Like this reply, 1 like', pressed: false }).waitFor();
    assert.equal(await likeIcon.evaluate(icon => getComputedStyle(icon).fill), 'rgb(230, 83, 96)', 'Someone else’s like should keep the red fill.');
    discussion.replies[1].like_count = 2;
    await page.locator('[data-notice-board]').evaluate(node => node.dispatchEvent(new CustomEvent('erc:live-revision')));
    await other.getByRole('button', { name: 'Like this reply, 2 likes', pressed: false }).waitFor();
    const likePath = playground ? '/api/admin/playground/notices/3/replies/42/like' : '/api/notices/3/replies/42/like';
    assert.deepEqual(likes, [true, false, false].map(liked => ({ path: likePath, liked })));
    await own.locator('[data-notice-reply-edit]').click();
    assert.equal(await input.inputValue(), 'Original own reply');
    assert.equal(await popup.locator('[data-notice-reply-label]').textContent(), 'Editing your reply');
    await input.fill('Unsaved changes');
    await popup.locator('[data-notice-reply-cancel-edit]').click();
    assert.equal(await input.inputValue(), 'Unsent new-reply draft', 'Cancelling Edit must restore the pre-existing new-reply draft.');
    assert.equal(writes.length, 0);
    await own.locator('[data-notice-reply-edit]').click();
    await input.fill('A corrected reply <img src=x onerror=alert(1)>');
    await page.evaluate(() => { window.__ownReply = document.querySelector('[data-notice-reply-id="41"]'); });
    discussion.replies[1].body = 'Another reader changed their reply.';
    if (!playground) await page.evaluate(() => window.__streams[0].listeners.module({ data: JSON.stringify({ revision: 1 }) }));
    else await page.locator('[data-notice-board]').evaluate(node => node.dispatchEvent(new CustomEvent('erc:live-revision', { detail: { channel: 'notices', revision: 1 } })));
    await page.waitForFunction(() => document.querySelector('[data-notice-reply-id="42"] p').textContent === 'Another reader changed their reply.');
    assert.equal(await input.inputValue(), 'A corrected reply <img src=x onerror=alert(1)>', 'Live reply updates must preserve the active edit draft.');
    assert.equal(await page.evaluate(() => window.__ownReply === document.querySelector('[data-notice-reply-id="41"]')), true, 'An unchanged live reply must keep its DOM identity.');
    failures = true;
    await popup.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-notice-reply-form] [type="submit"]').disabled);
    assert.equal(await input.inputValue(), 'A corrected reply <img src=x onerror=alert(1)>');
    assert.equal(await popup.locator('[data-notice-reply-cancel-edit]').isVisible(), true);
    failures = false;
    await popup.locator('[type="submit"]').click();
    await page.waitForFunction(() => document.querySelector('[data-notice-reply-label]').textContent === 'Reply to this notice');
    assert.equal(await own.locator('p').textContent(), 'A corrected reply <img src=x onerror=alert(1)>');
    assert.equal(await own.locator('img').count(), 0, 'Edited plain text must not become executable HTML.');
    assert.match(await own.locator('small').textContent(), /Edited/);
    assert.equal(await input.inputValue(), 'Unsent new-reply draft');
    assert.equal(discussion.reply_count, 2);
    assert.equal(await popup.locator('[data-notice-reply-id]').count(), 2);
    assert.equal(writes.at(-1).path, playground ? '/api/admin/playground/notices/3/replies/41' : '/api/notices/3/replies/41');
    assert.equal(writes.at(-1).payload.previous_reply, 'Original own reply');
    await own.locator('[data-notice-reply-edit]').click();
    await input.fill('Stale draft that must survive');
    discussion.replies[0].body = 'A version changed on another device';
    await popup.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-notice-reply-form] [type="submit"]').disabled);
    assert.equal(await input.inputValue(), 'Stale draft that must survive', 'A stale-version rejection must not erase the draft.');
    await popup.locator('[data-notice-reply-cancel-edit]').click();
    discussion.can_reply = false; discussion.expired = true;
    await page.locator('[data-notice-board]').evaluate(node => node.dispatchEvent(new CustomEvent('erc:live-revision')));
    await page.waitForFunction(() => document.querySelector('[data-notice-reply-composer]').hidden);
    await own.locator('[data-notice-reply-edit]').click();
    assert.equal(await input.inputValue(), 'A version changed on another device');
    assert.equal(await popup.locator('[data-notice-reply-composer]').isVisible(), true, 'A published expired notice must permit edits to an existing owned reply.');
    assert.equal(await popup.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true);
    if (process.env.ERC_NOTICE_REPLY_OUTPUT) {
      await page.locator('[data-toast-stack]').evaluate(node => node.replaceChildren());
      await popup.screenshot({ path: resolve(process.env.ERC_NOTICE_REPLY_OUTPUT, `notice-reply-edit-${width}-${playground ? 'lab' : 'live'}.png`), animations: 'disabled' });
    }
    await popup.locator('[data-notice-reply-cancel-edit]').click();
    await popup.locator('.dialog-close').click();
    await popup.evaluate(node => { node.dataset.noticeRepliesReadonly = '1'; });
    await page.locator('[data-notice-replies="3"]:visible').first().click();
    await own.waitFor();
    assert.equal(await popup.locator('[data-notice-reply-edit]').count(), 0, 'Read-only Observers must not see reply-edit controls.');
    assert.equal(await popup.locator('[data-notice-reply-delete]').count(), 0, 'Read-only viewers must not see Delete.');
    assert.equal(await popup.locator('[data-notice-reply-like]').count(), 0, 'Read-only viewers must not be able to like replies.');
    await other.getByRole('img', { name: '2 likes' }).waitFor();
    await popup.locator('.dialog-close').click();
    holdRead = true;
    await page.locator('[data-notice-replies="3"]:visible').first().click();
    for (let attempt = 0; attempt < 30 && !slowRead; attempt++) await new Promise(done => setTimeout(done, 20));
    assert.ok(slowRead);
    await popup.locator('.dialog-close').click();
    await slowRead.fulfill({ json: { ok: true, data: discussion } });
    await page.waitForTimeout(50);
    assert.equal(await popup.evaluate(node => node.open), false, 'A late response must not reopen a closed discussion.');

    discussion.can_reply = true;
    discussion.expired = false;
    await popup.evaluate(node => { node.dataset.noticeRepliesReadonly = '0'; });
    await page.locator('[data-notice-replies="3"]:visible').first().click();
    await input.fill('A new reply draft to keep');
    const remove = own.getByRole('button', { name: 'Delete your reply' });
    const confirm = page.locator('[data-confirm-dialog]');
    await remove.click();
    await confirm.getByRole('heading', { name: 'Delete this reply?' }).waitFor();
    await confirm.getByRole('button', { name: 'Cancel', exact: true }).click();
    assert.equal(deletes.length, 0);
    assert.equal(await own.isVisible(), true);

    failures = true;
    await remove.click();
    await confirm.getByRole('button', { name: 'Delete reply', exact: true }).click();
    await page.getByText('Reply not deleted', { exact: true }).waitFor();
    assert.equal(await own.isVisible(), true, 'A failed delete removed the reply from the UI.');
    assert.equal(await input.inputValue(), 'A new reply draft to keep');

    failures = false;
    await remove.click();
    await confirm.getByRole('button', { name: 'Delete reply', exact: true }).click();
    await own.waitFor({ state: 'detached' });
    assert.equal(await popup.locator('[data-notice-reply-id="42"] p').textContent(), 'Another reader changed their reply.');
    assert.equal(await input.inputValue(), 'A new reply draft to keep', 'Deleting an existing reply erased the new-reply draft.');
    assert.equal(await page.locator('[data-notice-replies="3"]').evaluateAll(buttons =>
      buttons.every(button => button.dataset.replyCount === '1')), true, 'The board count did not update after deletion.');
    const replyPath = playground ? '/api/admin/playground/notices/3/replies/41' : '/api/notices/3/replies/41';
    assert.deepEqual(deletes, [replyPath, replyPath]);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Notice reply editing and deletion at ${width}px ${playground ? 'playground' : 'live'} passed.`);
  }
} finally { await browser.close(); }
