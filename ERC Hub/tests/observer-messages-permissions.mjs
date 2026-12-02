import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const php = 'D:/Tools/php-8.5.11/php.exe';
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  for (const variant of ['view', 'send', 'edit', 'delete', 'full']) {
    const markup = execFileSync(php, [resolve(root, 'tests/test_observer_messages_render.php')], {
      env: { ...process.env, ERC_OBSERVER_MESSAGE_FIXTURE: variant },
      encoding: 'utf8',
    });
    const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('http://observer-test.local/**', (route) => route.fulfill({
      status: 200,
      contentType: 'text/html',
      body: `<!doctype html><html><body>${markup}</body></html>`,
    }));
    await page.goto('http://observer-test.local/messages');
    await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
    await page.evaluate(() => {
      const conversation = {
        id: 42, other_name: 'Leroy', other_username: 'leroy', other_position: 'ERC',
        other_user_id: 8, other_active: true, other_typing: false,
        last_read_message_id: 0, other_last_read_message_id: 0,
      };
      const messages = [
        { id: 10, sender_user_id: 7, sender_name: 'Observer', is_mine: true, is_deleted: false, body: 'My note', has_image: false, created_at: '2026-09-28T09:00:00Z' },
        { id: 11, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, is_deleted: false, body: 'Their answer', has_image: false, created_at: '2026-09-28T09:01:00Z' },
      ];
      window.__messageCalls = [];
      window.ERCHub = { ...window.ERCHub,
        url: (path) => `http://observer-test.local${path}`,
        formatRelative: () => 'Now',
        applyAvatar: (node) => node,
        toast: () => {},
        showDialog: (dialog) => dialog.showModal(),
        closeDialog: (dialog) => dialog.close(),
        api: async (path, options = {}) => {
          window.__messageCalls.push(`${options.method || 'GET'} ${path}`);
          const detail = () => ({ conversation: { ...conversation }, messages: messages.map((message) => ({ ...message })), last_message_id: 11 });
          if (path === '/api/messages/42') return { ok: true, data: detail() };
          if (path === '/api/messages') return { ok: true, data: { conversations: [], users: [], unread_count: 0, link_previews_enabled: true } };
          if (path === '/api/messages/42/read') return { ok: true, last_read_message_id: 11, unread_count: 0 };
          if (path === '/api/messages/42/messages/10/edit') {
            messages[0].body = options.body.message;
            return { ok: true, changed: true, data: detail() };
          }
          return { ok: true };
        },
      };
      window.ERCHubLinkPreviews = {
        create: () => ({ close: () => {}, inline: () => {} }),
        linkifyPlainText: (target, value) => { target.textContent = value; },
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
    await page.waitForSelector('[data-message-id="10"]');

    const visible = async (selector) => Boolean(await page.locator(selector).count());
    assert.equal(await visible('[data-new-message]'), variant === 'full', `${variant}: New message control`);
    assert.equal(await visible('[data-reply-message]'), variant === 'send' || variant === 'full', `${variant}: Reply control`);
    assert.equal(await visible('[data-edit-message]'), variant === 'edit' || variant === 'full', `${variant}: Edit control`);
    assert.equal(await visible('[data-delete-message]'), variant === 'delete' || variant === 'full', `${variant}: Delete control`);
    assert.equal(await visible('[data-thread-clear]'), variant === 'delete' || variant === 'full', `${variant}: Clear chat control`);

    if (variant === 'view' || variant === 'delete') {
      assert.equal(await visible('[data-message-composer]'), false, `${variant}: composer should not be rendered`);
    } else if (variant === 'edit') {
      assert.equal(await page.locator('[data-message-composer]').isHidden(), true, 'Edit-only composer should start closed.');
      await page.locator('[data-edit-message="10"]').click();
      assert.equal(await page.locator('[data-message-composer]').isVisible(), true, 'Edit-only composer did not open.');
      assert.equal(await page.locator('[data-message-input]').inputValue(), 'My note');
      await page.locator('[data-message-input]').fill('Updated note');
      await page.locator('[data-message-send]').click();
      await page.waitForFunction(() => window.__messageCalls.includes('POST /api/messages/42/messages/10/edit'));
      assert.equal(await page.locator('[data-message-composer]').isHidden(), true, 'Edit-only composer remained open after saving.');
    } else {
      assert.equal(await page.locator('[data-message-composer]').isVisible(), true, `${variant}: composer should be available`);
    }

    if (variant === 'full') {
      await page.locator('[data-new-message]').click();
      assert.equal(await page.locator('[data-compose-dialog]').evaluate((dialog) => dialog.open), true, 'New message dialog did not open.');
    }
    assert.deepEqual(errors, [], `${variant}: browser errors`);
    await page.close();
  }
  console.log('Observer message browser permissions passed.');
} finally {
  await browser.close();
}
