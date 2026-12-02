import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_observer_messages_render.php')], { encoding: 'utf8', env: { ...process.env, ERC_OBSERVER_MESSAGE_FIXTURE: 'bulk' } });
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jBlsAAAAASUVORK5CYII=', 'base64');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, reducedMotion] of [[1440, 'no-preference'], [390, 'no-preference'], [320, 'no-preference'], [390, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 950 }, reducedMotion });
    page.setDefaultTimeout(10000);
    const errors = []; page.on('pageerror', error => errors.push(error.message));
    let imageRequests = 0;
    await page.route('https://online.test/**', route => {
      if (/\/api\/messages\/(attachments|images)\//.test(new URL(route.request().url()).pathname)) {
        imageRequests++;
        return route.fulfill({ contentType: 'image/png', body: png });
      }
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body>${markup}</body></html>` });
    });
    await page.goto('https://online.test/messages?conversation=42');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      const root = document.querySelector('[data-messages-root]'), template = root.querySelector('[data-message-state]');
      const state = JSON.parse(template.content.textContent);
      const conversation = { ...state.conversations[0], other_active: true, other_online: false, other_online_for: 0,
        other_typing: false, blocked_by_me: false, blocked_for_me: false, last_read_message_id: 3, unread_count: 0 };
      state.conversations = [conversation, { ...conversation, id: 43, other_user_id: 9, other_name: 'Mick', other_username: 'mick' }];
      state.link_previews_enabled = false;
      template.content.textContent = JSON.stringify(state);
      const messages = [
        { id: 1, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, body: 'A message to keep stable', is_deleted: false, has_image: false, like_count: 0, created_at: '2026-10-12T08:00:00Z' },
        { id: 2, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, body: '', is_deleted: false, has_image: true, image_id: 77, image_mime_type: 'image/png', image_available: true, image_original_name: 'Photo.png', image_byte_size: 128, like_count: 0, created_at: '2026-10-12T08:01:00Z' },
        { id: 3, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, body: '', is_deleted: false, has_image: true, image_id: 78, image_mime_type: 'audio/mpeg', image_available: true, image_original_name: 'Audio.mp3', image_byte_size: 128, like_count: 0, created_at: '2026-10-12T08:02:00Z' },
      ];
      window.__onlineStatus = [{ user_id: 8, online: true, expires_in: 45 }, { user_id: 9, online: false, expires_in: 0 }];
      window.__presenceFail = false; window.__presenceAnimations = 0; window.__presenceCalls = 0;
      const animate = Element.prototype.animate;
      Element.prototype.animate = function (...args) {
        if (this.matches('.message-online-dot, [data-thread-presence]')) window.__presenceAnimations++;
        return animate.apply(this, args);
      };
      window.ERCHub = { ...window.ERCHub, toast: () => {},
        api: async (path, options = {}) => {
          if (path === '/api/messages/presence') {
            window.__presenceCalls++;
            if (window.__presenceFail) throw new Error('Simulated network loss');
            return { data: structuredClone(window.__onlineStatus) };
          }
          if (path === '/api/messages') return { data: { conversations: state.conversations, users: state.users, unread_count: 0, link_previews_enabled: false } };
          if (path === '/api/messages/42') return { data: { conversation: structuredClone(conversation), messages: structuredClone(messages), last_message_id: 3 } };
          if (/\/(presence|typing|read)$/.test(path) && options.method === 'POST') return { ok: true, last_read_message_id: 3, unread_count: 0 };
          throw new Error(`Unexpected online-status fixture request: ${path}`);
        },
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/link-previews.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
    const status = page.locator('[data-thread-presence]');
    await page.waitForFunction(() => document.querySelector('[data-thread-presence]').textContent === 'Online');
    await page.waitForSelector('[data-message-id="2"] img');
    await page.locator('[data-message-input]').fill('Keep this private draft');
    await page.locator('[data-message-input]').focus();
    await page.evaluate(() => {
      const input = document.querySelector('[data-message-input]'); input.setSelectionRange(2, 7);
      window.__stable = [...document.querySelectorAll('[data-conversation-row], [data-message-id], [data-message-id] img, [data-message-id] audio, [data-message-input]')];
      window.__headHeight = document.querySelector('[data-thread-head]').getBoundingClientRect().height;
      window.__presenceAnimations = 0;
      window.__onlineStatus = [{ user_id: 8, online: false, expires_in: 0 }, { user_id: 9, online: true, expires_in: 45 }];
      document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.waitForFunction(() => document.querySelector('[data-thread-presence]').textContent === 'Offline');
    assert.equal(await page.locator('[data-conversation-id="42"] [data-message-online-dot]').getAttribute('aria-label'), 'Offline');
    assert.equal(await page.locator('[data-conversation-id="43"] [data-message-online-dot]').getAttribute('aria-label'), 'Online');
    assert.equal(await page.evaluate(() => window.__stable.every(node => node.isConnected)), true, 'A presence change must retain every chat row, message, player, image and input.');
    assert.equal(await page.locator('[data-message-input]').inputValue(), 'Keep this private draft');
    assert.deepEqual(await page.locator('[data-message-input]').evaluate(node => [node.selectionStart, node.selectionEnd, document.activeElement === node]), [2, 7, true]);
    assert.equal(await page.evaluate(() => document.querySelector('[data-thread-head]').getBoundingClientRect().height), await page.evaluate(() => window.__headHeight), 'Online/offline transitions must not twitch the chat header.');
    assert.equal(reducedMotion === 'reduce' ? await page.evaluate(() => window.__presenceAnimations === 0) : await page.evaluate(() => window.__presenceAnimations > 0), true);
    const loadedImages = imageRequests;
    await page.getByRole('button', { name: /New message/ }).click();
    await page.locator('[data-compose-dialog]').waitFor({ state: 'visible' });
    assert.equal(await page.locator('[data-recipient-presence="8"] [data-online-label]').textContent(), 'Offline');
    assert.equal(await page.locator('[data-recipient-presence="9"] [data-online-label]').textContent(), 'Online');
    if (process.env.ERC_MESSAGE_ONLINE_OUTPUT && width !== 320 && reducedMotion !== 'reduce') await page.locator('[data-compose-dialog]').screenshot({ path: resolve(process.env.ERC_MESSAGE_ONLINE_OUTPUT, `message-online-picker-${width}.png`) });
    await page.keyboard.press('Escape');
    await page.evaluate(() => {
      window.__onlineStatus = [{ user_id: 8, online: true, expires_in: 45 }, { user_id: 9, online: false, expires_in: 0 }];
      document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.waitForFunction(() => document.querySelector('[data-thread-presence]').textContent === 'Online');
    await page.evaluate(() => document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update')));
    await page.waitForTimeout(350);
    assert.equal(await status.textContent(), 'Online', 'Older content snapshots must not overwrite the newer online-status response.');
    assert.equal(await page.evaluate(() => window.__stable.every(node => node.isConnected)), true, 'A presence-only content update must not replace chat nodes.');
    assert.equal(imageRequests, loadedImages, 'Online status must not refetch attachment previews.');
    if (process.env.ERC_MESSAGE_ONLINE_OUTPUT && width !== 320 && reducedMotion !== 'reduce') await page.locator('.message-workspace').screenshot({ path: resolve(process.env.ERC_MESSAGE_ONLINE_OUTPUT, `message-online-workspace-${width}.png`) });
    await page.evaluate(() => {
      window.__onlineStatus = [{ user_id: 8, online: true, expires_in: 1 }];
      document.dispatchEvent(new Event('visibilitychange'));
    });
    await page.waitForTimeout(100);
    await page.evaluate(() => { window.__presenceFail = true; });
    await page.waitForFunction(() => document.querySelector('[data-thread-presence]').textContent === 'Offline', null, { timeout: 3500 });
    assert.equal(await page.evaluate(() => window.__stable.every(node => node.isConnected)), true, 'Network loss must expire status without interrupting the chat.');
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Message online/offline ${width}px ${reducedMotion}: live indicators, expiry, stale-response safety, animations, stable media/drafts and recipient status passed.`);
  }
} finally { await browser.close(); }
