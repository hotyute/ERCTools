import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_observer_messages_render.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_OBSERVER_MESSAGE_FIXTURE: 'bulk' },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const origin = 'https://message-memory.test';
const key = (id = 7) => `erc-hub-messages:last-conversation:${id}`;
const errors = [];

async function enhance(page, { userId = 7, ids = [42, 43], seed, failId = 0, failStatus = 500, blockedStorage = false, notificationScenario = '' } = {}) {
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(({ userId, ids, seed }) => {
    document.body.dataset.notificationsLive = '0';
    document.body.dataset.sessionIdleMinutes = '0';
    const root = document.querySelector('[data-messages-root]');
    const template = root.querySelector('[data-message-state]');
    const state = JSON.parse(template.content.textContent);
    const names = { 42: 'Leroy', 43: 'Mick', 44: 'Jeff Hall' };
    const conversation = (id) => ({ ...state.conversations[0], id, other_name: names[id], other_username: `recipient${id}`,
      other_user_id: id - 34, other_active: true, other_typing: false, last_read_message_id: 0, other_last_read_message_id: 0 });
    state.conversations = ids.map(conversation);
    state.current_user_id = userId;
    const requested = Number(new URLSearchParams(location.search).get('conversation'));
    state.initial_conversation_id = ids.includes(requested) ? requested : (ids[0] || 0);
    state.link_previews_enabled = false;
    root.dataset.userId = String(userId);
    root.dataset.initialConversation = String(state.initial_conversation_id);
    template.content.textContent = JSON.stringify(state);
    if (seed !== undefined) localStorage.setItem(`erc-hub-messages:last-conversation:${userId}`, seed);
    window.__memory = { conversations: state.conversations, users: state.users, calls: [], conversation };
  }, { userId, ids, seed });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(({ failId, failStatus, blockedStorage, notificationScenario }) => {
    const memory = window.__memory;
    memory.toasts = [];
    const detail = (id) => ({ conversation: memory.conversations.find((item) => item.id === id), messages: [], last_message_id: 0 });
    window.ERCHubLinkPreviews = { create: () => ({ close: () => {}, inline: () => {} }) };
    window.ERCHub = { ...window.ERCHub, toast: (...args) => memory.toasts.push(args), confirm: async () => true,
      api: async (path, options = {}) => {
        const method = options.method || 'GET';
        memory.calls.push(`${method} ${path}`);
        if (path === '/api/messages' && method === 'GET') return { data: { conversations: memory.conversations, users: memory.users, unread_count: 0, link_previews_enabled: false } };
        if (path === '/api/messages' && method === 'POST') {
          memory.conversations.unshift(memory.conversation(44));
          return { conversation_id: 44, data: detail(44) };
        }
        const conversation = path.match(/^\/api\/messages\/(\d+)(?:\?around=(\d+))?$/);
        if (conversation && method === 'GET') {
          const id = Number(conversation[1]);
          if (id === failId) throw Object.assign(new Error('Simulated unavailable conversation'), { status: failStatus });
          if (!detail(id).conversation) throw new Error('A missing or unauthorised remembered chat must never be fetched.');
          const data = detail(id);
          if (notificationScenario) {
            if (conversation[2] && notificationScenario === 'unavailable') {
              throw Object.assign(new Error('This message is no longer available to your account.'), { status: 422 });
            }
            const first = conversation[2] ? 30 : 161;
            data.messages = Array.from({ length: 30 }, (_, index) => {
              const messageId = first + index;
              return { id: messageId, conversation_id: id, sender_user_id: id - 34, sender_name: 'Leroy', body: `Example message ${messageId}`,
                created_at: '2026-10-01T09:00:00Z', is_mine: false, is_deleted: false, has_image: false };
            });
            data.last_message_id = data.messages.at(-1).id;
          } else if (conversation[2]) {
            memory.focusOpened = true;
            const messageId = Number(conversation[2]);
            data.messages = [{ id: messageId, conversation_id: id, sender_user_id: id - 34, sender_name: 'Leroy', body: 'Historical search match',
              created_at: '2026-10-01T09:00:00Z', is_mine: false, is_deleted: false, has_image: false }];
            data.last_message_id = messageId;
          } else if (memory.focusOpened) {
            data.messages = [{ id: 999, conversation_id: id, sender_user_id: id - 34, sender_name: 'Leroy', body: 'Latest live message',
              created_at: '2026-10-13T09:00:00Z', is_mine: false, is_deleted: false, has_image: false }];
            data.last_message_id = 999;
          }
          return { data };
        }
        const deleted = path.match(/^\/api\/messages\/(\d+)\/delete$/);
        if (deleted && method === 'POST') {
          memory.conversations = memory.conversations.filter((item) => item.id !== Number(deleted[1]));
          return { unread_count: 0 };
        }
        if (/\/(presence|typing)$/.test(path) && method === 'POST') return { ok: true };
        if (/\/read$/.test(path) && method === 'POST') return { last_read_message_id: 999, unread_count: 0 };
        throw new Error(`Unexpected message memory API call: ${method} ${path}`);
      },
    };
    if (blockedStorage) Object.defineProperty(window, 'localStorage', { configurable: true, get: () => { throw new DOMException('Storage disabled', 'SecurityError'); } });
  }, { failId, failStatus, blockedStorage, notificationScenario });
  await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
}
async function load(page, path = '/messages', options = {}) {
  await page.goto(`${origin}${path}`);
  await enhance(page, options);
}
const saved = (page, userId = 7) => page.evaluate((name) => localStorage.getItem(name), key(userId));
const selected = async (page, id) => {
  await page.waitForFunction((id) => document.querySelector(`[data-conversation-id="${id}"]`)?.classList.contains('active')
    && document.querySelector('[data-thread-name]')?.textContent === ({ 42: 'Leroy', 43: 'Mick', 44: 'Jeff Hall' })[id], id);
};
const open = async (page, id) => {
  const row = page.locator(`[data-conversation-id="${id}"]`);
  const back = page.locator('[data-thread-back]');
  if (await back.isVisible() && await page.locator('[data-messages-root]').evaluate((node) => node.classList.contains('thread-open'))) await back.click();
  await row.click();
  await selected(page, id);
};
const fetched = (page) => page.evaluate(() => window.__memory.calls.filter((call) => /^GET \/api\/messages\/\d+$/.test(call)));

try {
  for (const width of [1440, 390]) {
    const context = await browser.newContext({ viewport: { width, height: 900 } });
    const fromPopover = width === 390;
    const targetId = fromPopover ? 49 : 181;
    const notificationLink = `/messages?conversation=42&message=${targetId}`;
    const item = { id: 81, title: 'New private message from Leroy', message: `Example message ${targetId}`, type: 'private_message',
      created_at: '2026-10-01T09:00:00Z', link_url: notificationLink, is_read: false };
    const notificationReads = [];
    const alertSelector = fromPopover ? '[data-message-notification-list] [data-notification-id="81"]' : '[data-page-notification-id="81"]';
    await context.route(`${origin}/**`, async (route) => {
      const { pathname, searchParams } = new URL(route.request().url());
      if (pathname.startsWith('/api/notifications')) {
        if (route.request().method() === 'POST') {
          notificationReads.push({ inbox: searchParams.get('inbox'), body: route.request().postDataJSON() });
          // A coalesced notification can receive a new destination while its read request is pending.
          await route.request().frame().locator(alertSelector).evaluate(link => { link.href = '/messages?conversation=42&message=189'; });
        }
        return route.fulfill({ json: { ok: true, data: { unread_count: 0, items: [], messages: { unread_count: 1, items: [item] } } } });
      }
      const body = pathname === '/notifications' ? `<!doctype html><body data-notifications-live="0" data-session-idle-minutes="0">
        <button data-message-notification-trigger>Private Messages</button><div data-message-notification-menu hidden><div data-message-notification-list></div></div>
        <section data-notification-page-list="messages"><article data-page-notification-row class="unread">
          <a data-page-notification-id="81" href="${notificationLink.replace('&', '&amp;')}">${item.title}</a>
        </article></section></body>` : (pathname === '/away' ? '<!doctype html><title>Another module</title>' : fixture);
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body });
    });
    context.on('page', (page) => page.on('pageerror', (error) => errors.push(error.message)));
    const page = await context.newPage();
    await load(page);
    await selected(page, 42);
    assert.equal(await saved(page), '42');
    await open(page, 43);
    assert.equal(await saved(page), '43');
    await page.goto(`${origin}/away`);
    await load(page);
    await selected(page, 43);
    assert.deepEqual(await fetched(page), ['GET /api/messages/43'], 'Returning must not first fetch or mark the default chat read.');
    await page.reload(); await enhance(page);
    await selected(page, 43);
    assert.equal(await saved(page), '43', 'Refreshing must retain the chosen chat.');
    if (width === 390) {
      await page.locator('[data-thread-back]').click();
      assert.equal(await saved(page), '43', 'Returning to the mobile inbox must keep the last chat.');
    }
    await load(page, '/messages?conversation=42');
    await selected(page, 42);
    assert.equal(await saved(page), '42', 'Explicit links take priority and become the remembered selection.');
    await load(page, '/messages', { userId: 99 });
    await selected(page, 42);
    await open(page, 43);
    assert.equal(await saved(page, 99), '43');
    assert.equal(await saved(page, 7), '42', 'Different accounts must not share chat memory.');
    await load(page, '/messages', { seed: '43', ids: [42] });
    await selected(page, 42);
    assert.deepEqual(await fetched(page), ['GET /api/messages/42'], 'Deleted or inaccessible chats must not be requested.');
    await load(page, '/messages', { seed: '43', ids: [] });
    assert.deepEqual(await fetched(page), []);
    assert.equal(await saved(page), null, 'An empty inbox must forget its stale chat.');
    for (const seed of ['not-an-id', '-3', '43.5']) {
      await load(page, '/messages', { seed }); await selected(page, 42);
      assert.deepEqual(await fetched(page), ['GET /api/messages/42']);
    }
    await load(page, '/messages?conversation=999', { seed: '43' });
    await selected(page, 42);
    assert.deepEqual(await fetched(page), ['GET /api/messages/42'], 'Invalid explicit links retain the server-selected authorised fallback.');
    await load(page, '/messages', { seed: '42', failId: 43 });
    await selected(page, 42);
    if (width === 390) await page.locator('[data-thread-back]').click();
    await page.locator('[data-conversation-id="43"]').click();
    await page.getByText('Conversation unavailable', { exact: true }).waitFor();
    assert.equal(await saved(page), '42', 'Failed opens must not overwrite the last successful chat.');
    await load(page, '/messages', { seed: '43', failId: 43, failStatus: 404 });
    await page.getByText('Conversation unavailable', { exact: true }).waitFor();
    assert.equal(await saved(page), null, 'A chat removed after rendering must not be retried on the next visit.');
    await load(page, '/messages', { seed: '43' }); await selected(page, 43);
    await page.locator('[data-thread-delete]').click();
    await page.getByText('Chat deleted', { exact: true }).first().waitFor();
    assert.equal(await saved(page), null, 'Deleting the current chat must clear the remembered selection.');
    await load(page, '/messages', { seed: '42' }); await selected(page, 42);
    await page.locator('[data-new-message]').click();
    const compose = page.locator('[data-compose-dialog]');
    await compose.locator('input[name="recipient_user_ids[]"][value="10"]').check();
    await compose.locator('[data-compose-message]').fill('Start a new private conversation');
    await compose.locator('[data-compose-submit]').click();
    await selected(page, 44);
    assert.equal(await saved(page), '44', 'A newly created conversation must also be remembered.');
    await load(page, '/messages?conversation=42'); await selected(page, 42);
    const otherTab = await context.newPage();
    await load(otherTab, '/messages?conversation=43'); await selected(otherTab, 43);
    await page.bringToFront();
    await page.locator('[data-messages-root]').evaluate((node) => node.dispatchEvent(new Event('erc:live-update')));
    await page.waitForFunction(() => window.__memory.calls.filter((call) => call === 'GET /api/messages/42').length >= 2);
    assert.equal(await saved(page), '43', 'Background live refreshes must not steal the latest deliberate selection from another tab.');
    await otherTab.close();
    await load(page, '/messages?conversation=42&_find=messages:7'); await selected(page, 42);
    await page.locator('[data-message-id="7"]').waitFor();
    assert.equal(await page.locator('.message-search-context').isVisible(), true);
    assert.equal(await page.evaluate(() => window.__memory.calls.filter(call => call === 'POST /api/messages/42/read').length), 0, 'Historical search marked unseen latest messages read.');
    assert.equal(await page.evaluate(() => window.__memory.calls.filter(call => call === 'POST /api/messages/42/presence').length), 0, 'Historical search suppressed live message notifications.');
    await page.locator('.message-search-context button').click();
    await page.locator('[data-message-id="999"]').waitFor();
    assert.equal(await page.locator('.message-search-context').isVisible(), false);
    await page.waitForFunction(() => window.__memory.calls.includes('POST /api/messages/42/read'));
    assert.equal(new URL(page.url()).searchParams.has('_find'), false);

    await page.goto(`${origin}/notifications?inbox=messages`);
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    if (fromPopover) await page.locator('[data-message-notification-trigger]').click();
    const alert = page.locator(alertSelector);
    await Promise.all([page.waitForURL(`${origin}${notificationLink}`), alert.click()]);
    assert.deepEqual(notificationReads, [{ inbox: 'messages', body: { ids: [81] } }]);
    await enhance(page, { notificationScenario: fromPopover ? 'earlier' : 'recent' });
    const bubble = page.locator(`[data-message-id="${targetId}"] .message-bubble`);
    const arrived = bubble.and(page.locator('.notification-arrival'));
    await arrived.waitFor();
    assert.equal(await arrived.evaluate(node => document.activeElement === node), true);
    const animation = await arrived.evaluate(node => {
      const lift = node.getAnimations()[0];
      const viewport = node.closest('[data-thread-messages]').getBoundingClientRect();
      const bounds = node.getBoundingClientRect();
      return { duration: lift.effect.getTiming().duration, frames: lift.effect.getKeyframes().map(frame => frame.transform),
        inView: bounds.top >= viewport.top && bounds.bottom <= viewport.bottom };
    });
    assert.equal(animation.duration, 2000);
    assert.equal(animation.inView, true);
    assert.match(animation.frames[1], /scale\(1\./);
    assert.equal(animation.frames.at(-1), 'none');
    assert.equal(await page.locator('.notification-arrival').count(), 1);
    assert.equal(await bubble.locator('.notification-arrival-beams').count(), 0);
    assert.equal(await page.locator('.message-search-context').isVisible(), fromPopover);
    assert.equal(await page.evaluate(() => window.__memory.calls.includes('POST /api/messages/42/read')), !fromPopover);
    if (fromPopover) {
      assert.equal(await page.evaluate(() => window.__memory.calls.includes('GET /api/messages/42?around=49')), true);
      assert.equal(await page.evaluate(() => window.__memory.calls.includes('POST /api/messages/42/presence')), false);
    }
    await arrived.evaluate(node => node.getAnimations()[0].finish());
    await arrived.waitFor({ state: 'detached' });
    if (fromPopover) {
      await page.locator('.message-search-context button').click();
      await page.locator('[data-message-id="190"]').waitFor();
      assert.equal(new URL(page.url()).searchParams.has('message'), false);
    } else {
      await page.emulateMedia({ reducedMotion: 'reduce' });
      await load(page, notificationLink, { notificationScenario: 'recent' });
      await arrived.waitFor();
      assert.equal(await arrived.evaluate(node => node.getAnimations().length), 0);
      assert.equal(await arrived.evaluate(node => getComputedStyle(node).outlineStyle), 'solid');
    }
    await load(page, '/messages?conversation=42&message=9001', { notificationScenario: 'unavailable' });
    await page.waitForFunction(() => window.__memory.toasts.some(([title]) => title === 'Message unavailable'));
    await page.locator('[data-message-id="190"]').waitFor();
    assert.equal(new URL(page.url()).searchParams.has('message'), false);

    await load(page, '/messages', { blockedStorage: true }); await selected(page, 42);
    await open(page, 43);
    await context.close();
    console.log(`Private Messages ${width}px: notification anchors, arrival effect, historical context, explicit links, remembered chats and live refresh passed.`);
  }
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
