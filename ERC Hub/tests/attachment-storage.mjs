import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (empty = false) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/attachment-storage-fixture.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ATTACHMENT_STORAGE_EMPTY: empty ? '1' : '0' },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1200, 390]) {
    for (const reducedMotion of ['no-preference', 'reduce']) {
      const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion });
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await page.setContent(fixture());
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      await page.evaluate(() => {
        window.__requests = [];
        window.__confirmations = [];
        window.__toasts = [];
        window.__accept = false;
        window.__fail = false;
        window.__holdConfirm = false;
        window.__result = { purged: 4, bytes_released: 1047552, remaining: { attachment_count: 1, byte_size: 1024 } };
        window.ERCHub = {
          confirm: async (options) => {
            window.__confirmations.push(options);
            if (window.__holdConfirm) return new Promise((resolve) => { window.__resolveConfirm = resolve; });
            return window.__accept;
          },
          toast: (...args) => window.__toasts.push(args),
          api: async (path, options) => {
            window.__requests.push({ path, options });
            if (window.__fail) throw new Error('Cleanup test failure');
            return { ok: true, data: window.__result };
          },
        };
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/site-settings.js') });
      const notice = page.locator('[data-attachment-storage="notice-board"]');
      const messages = page.locator('[data-attachment-storage="private-messages"]');
      const noticeButton = page.locator('[data-delete-attachments="notice-board"]');
      const messageButton = page.locator('[data-delete-attachments="private-messages"]');
      assert.equal(await notice.locator('small').innerText(), 'STORED NOTICE ATTACHMENTS');
      assert.equal(await messages.locator('small').innerText(), 'STORED PRIVATE ATTACHMENTS');
      assert.equal(await notice.locator('[data-attachment-storage-count]').innerText(), '5 attachments');
      assert.equal(await messages.locator('[data-attachment-storage-size]').innerText(), '2.0 MB currently stored');
      await page.locator('[name="notice_body_font_size"]').fill('18');

      await noticeButton.click();
      assert.equal(await noticeButton.isEnabled(), true, 'Cancelled cleanup locked the button.');
      assert.equal(await page.evaluate(() => window.__requests.length), 0, 'Cancelled cleanup called the server.');
      const confirmation = await page.evaluate(() => window.__confirmations[0]);
      assert.equal(confirmation.danger, true);
      assert.equal(confirmation.confirmLabel, 'Delete All Attachments');
      assert.match(confirmation.message, /Private-message attachments are not affected/);

      await page.evaluate(() => { window.__accept = true; window.__fail = true; });
      await noticeButton.click();
      await page.waitForFunction(() => window.__toasts.some((toast) => toast[0] === 'Attachments not deleted'));
      assert.equal(await noticeButton.isEnabled(), true, 'Failed cleanup prevented a retry.');
      assert.equal(await notice.locator('[data-attachment-storage-count]').innerText(), '5 attachments');
      assert.equal(await messages.locator('[data-attachment-storage-count]').innerText(), '3 attachments');

      await page.evaluate(() => { window.__fail = false; window.__holdConfirm = true; });
      const before = await page.evaluate(() => window.__confirmations.length);
      await noticeButton.click();
      await noticeButton.evaluate((node) => node.dispatchEvent(new MouseEvent('click', { bubbles: true })));
      assert.equal(await page.evaluate(() => window.__confirmations.length), before + 1, 'Repeated clicks opened duplicate confirmations.');
      await page.evaluate(() => { window.__holdConfirm = false; window.__resolveConfirm(false); });
      await page.waitForFunction(() => !document.querySelector('[data-delete-attachments="notice-board"]').disabled);

      await noticeButton.click();
      await page.waitForFunction(() => document.querySelector('[data-attachment-storage="notice-board"]').dataset.attachmentCount === '1');
      await page.waitForFunction(() => !document.querySelector('[data-delete-attachments="notice-board"]').disabled);
      assert.equal(await notice.locator('[data-attachment-storage-count]').innerText(), '1 attachment');
      assert.equal(await notice.locator('[data-attachment-storage-size]').innerText(), '1.0 KB currently stored');
      assert.equal(await messages.locator('[data-attachment-storage-count]').innerText(), '3 attachments', 'Notice cleanup changed the private-message totals.');
      assert.equal(await page.locator('[name="notice_body_font_size"]').inputValue(), '18', 'Cleanup discarded unsaved settings.');
      assert.equal(await page.evaluate(() => window.__toasts.at(-1)[2]), 'warning');

      await page.evaluate(() => { window.__result = { purged: 1, bytes_released: 1024, remaining: { attachment_count: 0, byte_size: 0 } }; });
      await noticeButton.click();
      await page.waitForFunction(() => document.querySelector('[data-attachment-storage="notice-board"]').dataset.attachmentCount === '0');
      assert.equal(await noticeButton.isDisabled(), true, 'Empty storage still allowed cleanup.');
      assert.equal(await notice.locator('[data-attachment-storage-size]').innerText(), '0 B currently stored');

      await page.evaluate(() => { window.__result = { purged: 3, bytes_released: 2097152, remaining: { image_count: 0, byte_size: 0 } }; });
      await messageButton.click();
      await page.waitForFunction(() => document.querySelector('[data-attachment-storage="private-messages"]').dataset.attachmentCount === '0');
      assert.equal(await messageButton.isDisabled(), true);
      assert.equal(await messages.locator('[data-attachment-storage-count]').innerText(), '0 attachments');
      const requests = await page.evaluate(() => window.__requests);
      assert.equal(requests.at(-1).path, '/api/admin/site-settings/private-messages/images/delete-all');
      assert.ok(requests.slice(0, -1).every((request) => request.path === '/api/admin/site-settings/notice-board/attachments/delete-all'));
      assert.ok(requests.every((request) => request.options.method === 'POST'));
      assert.match(await page.evaluate(() => window.__confirmations.at(-1).message), /Notice Board attachments are not affected/);
      for (const element of [notice, messages, noticeButton, messageButton]) {
        assert.equal(await element.evaluate((node) => node.getBoundingClientRect().right > innerWidth), false, `Storage controls overflow at ${width}px.`);
      }
      assert.deepEqual(errors, [], `Storage browser errors at ${width}px.`);
      await page.close();
    }
  }
  const emptyPage = await browser.newPage();
  await emptyPage.setContent(fixture(true));
  assert.equal(await emptyPage.locator('[data-delete-attachments]:disabled').count(), 2, 'Empty storage buttons were enabled in the server-rendered view.');
  await emptyPage.close();
  console.log('Shared Notice Board and Private Message storage controls, confirmation, failure/retry, remaining counts, animations and mobile layout passed.');
} finally { await browser.close(); }
