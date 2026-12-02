import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent('<!doctype html><html><body><main id="media"></main></body></html>');
  await page.evaluate(() => { window.ERCHub = {}; });
  await page.addScriptTag({ path: resolve(root, 'public/assets/link-previews.js') });
  await page.evaluate(() => {
    const target = document.querySelector('#media');
    const previews = window.ERCHubLinkPreviews.create({ hover: false });
    ['https://files.example.com/briefing.mp3', 'https://files.example.com/clip.mp4',
      'https://youtu.be/dQw4w9WgXcQ', 'https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC']
      .forEach((href) => {
        const link = document.createElement('a');
        link.href = href;
        previews.inline(target, link);
      });
    const privateVideo = window.ERCHubLinkPreviews.createMediaEmbed({ kind: 'video', src: '/api/messages/attachments/42', label: 'Video' }, { label: 'Private clip', sourceUrl: '/api/messages/attachments/42' });
    target.append(privateVideo);
  });
  assert.equal(await page.locator('#media > .hub-media-embed').count(), 5);
  assert.equal(await page.locator('#media > .hub-media-embed audio[controls][preload="none"]').count(), 1);
  assert.equal(await page.locator('#media > .hub-media-embed video[controls][playsinline][preload="none"]').count(), 2);
  assert.equal(await page.locator('#media > .hub-media-embed iframe[sandbox][loading="lazy"]').count(), 2);
  assert.equal(await page.locator('#media > .hub-media-embed video[src="/api/messages/attachments/42"]').count(), 1);
  assert.deepEqual(errors, []);
  console.log('Shared audio/video link and attachment embeds passed.');
} finally {
  await browser.close();
}
