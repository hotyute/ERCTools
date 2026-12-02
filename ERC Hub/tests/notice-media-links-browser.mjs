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
  env: { ...process.env, ERC_NOTICE_RENDER_FIXTURE: '1' }, encoding: 'utf8',
});
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://www.youtube-nocookie.com/**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<title>Video player</title>' }));
  await page.setContent(`<!doctype html><html><body>${markup}</body></html>`);
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    window.ERCHub = { ...window.ERCHub, api: async () => ({ ok: true }), toast: () => {}, formatRelative: () => 'recently', url: (path) => path,
      showDialog: (dialog) => dialog.showModal(), closeDialog: (dialog) => dialog.close() };
    window.ERCHubLive = { refresh: async () => {} };
    const body = document.querySelector('.notice-copy');
    body.textContent = 'Listen: https://files.example.com/briefing.mp3 Watch: https://youtu.be/dQw4w9WgXcQ';
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/link-previews.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
  assert.equal(await page.locator('.notice-link-previews audio[controls]').count(), 1);
  assert.equal(await page.locator('.notice-link-previews iframe[src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"]').count(), 1);
  await page.evaluate(() => { window.__noticePlayers = [...document.querySelectorAll('.notice-link-previews audio, .notice-link-previews iframe')]; });
  await page.evaluate(() => document.querySelector('[data-notice-board]').dispatchEvent(new Event('erc:live-rendered')));
  assert.equal(await page.locator('.notice-link-previews audio[controls]').count(), 1, 'Live refresh must not duplicate media players');
  assert.equal(await page.evaluate(() => window.__noticePlayers.every((node) => node.isConnected)), true, 'Unchanged Notice Board players must not restart on refresh.');
  assert.deepEqual(errors, []);
  console.log('Notice audio/video links embed without duplication after live refresh.');
} finally {
  await browser.close();
}
