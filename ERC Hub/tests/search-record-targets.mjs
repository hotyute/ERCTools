import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 390]) {
    for (const type of ['reading', 'countries']) {
      const html = type === 'reading' ? fixture('reading-list-counts-fixture.php') : fixture('countries_fixture.php');
      const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
      const errors = []; const writes = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('https://record-focus.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: html }));
      await page.goto(`https://record-focus.test/${type}?_find=${type}:1`);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      if (type === 'countries') await page.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.evaluate(() => { window.__focusWrites = []; window.ERCHub.api = async (path, options) => { window.__focusWrites.push({ path, options }); return {}; }; });
      await page.addScriptTag({ path: resolve(root, `public/assets/${type === 'reading' ? 'training' : 'countries'}.js`) });
      const target = page.locator(type === 'reading' ? '[data-training-row="1"]' : '[data-country-row="1"]');
      await target.waitFor({ state: 'visible' });
      if (type === 'countries') assert.equal(await page.locator('[data-country-detail="1"]').isVisible(), true);
      assert.deepEqual(errors, []);
      assert.deepEqual(await page.evaluate(() => window.__focusWrites), []);
      await page.close();
      console.log(`Search ${type} target ${width}px: matching nested card opened without writes.`);
    }
  }
} finally { await browser.close(); }
