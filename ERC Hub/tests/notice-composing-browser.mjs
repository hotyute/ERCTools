import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  env: { ...process.env, ERC_NOTICE_LIVE_COLUMNS_FIXTURE: '1' }, encoding: 'utf8',
});
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(`<!doctype html><html><body>${markup}</body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    window.__composingPeople = [];
    window.__composingPosts = [];
    window.ERCHub = { ...window.ERCHub,
      api: async (path, options) => {
        if (path === '/api/notices/composing') {
          if (options?.method === 'POST') window.__composingPosts.push(options.body.active);
          return { ok: true, data: window.__composingPeople };
        }
        return { ok: true };
      },
      toast: () => {}, formatRelative: () => 'recently', url: (path) => path,
      showDialog: (dialog) => dialog.showModal(), closeDialog: (dialog) => dialog.close(),
    };
    window.ERCHubLinkPreviews = { create: () => ({ bind: () => {}, inline: () => {} }), linkifyRichSurface: () => {}, mediaDescriptor: () => null };
    window.ERCHubLive = { refresh: async () => {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
  assert.equal(await page.locator('[data-notice-composing]').isHidden(), true);
  await page.evaluate(() => {
    window.__composingPeople = [{ id: 8, name: 'Leroy' }];
    document.querySelector('[data-notice-board]').dispatchEvent(new Event('erc:live-rendered'));
  });
  await page.waitForFunction(() => document.querySelector('[data-notice-composing]')?.textContent.includes('Leroy is writing a notice'));
  assert.equal(await page.locator('[data-notice-composing] .notice-composing-dots i').count(), 3);
  await page.locator('[data-new-notice]').first().click();
  await page.locator('[data-notice-form] input[name="title"]').fill('A new notice');
  await page.waitForFunction(() => window.__composingPosts.includes(true));
  await page.locator('[data-notice-dialog] [data-dialog-close]').first().click();
  await page.waitForFunction(() => window.__composingPosts.includes(false));
  assert.deepEqual(errors, []);
  console.log('Notice composer presence and animated dots passed.');
} finally {
  await browser.close();
}
