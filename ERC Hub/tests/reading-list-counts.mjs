import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const mode of ['mine', 'admin']) {
    for (const width of [1200, 390]) {
      const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/reading-list-counts-fixture.php')], {
        env: { ...process.env, ERC_READING_COUNT_MODE: mode }, encoding: 'utf8',
      });
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await page.setContent(markup);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      if (mode === 'mine') {
        await page.addStyleTag({ path: resolve(root, 'public/assets/training-library.css') });
        await page.addStyleTag({ path: resolve(root, 'public/assets/reading-list.css') });
      }
      await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
      await page.evaluate(() => { window.ERCHub = { ...window.ERCHub, api: async () => ({}), toast: () => {}, confirm: async () => false }; });
      await page.addScriptTag({ path: resolve(root, 'public/assets/training.js') });
      const summary = page.locator('.training-attention-summary').first();
      assert.deepEqual(await summary.locator('.training-status').allTextContents(), ['3 overdue', '3 due soon', '3 to read']);
      const colours = await summary.locator('.training-status').evaluateAll((nodes) => nodes.map((node) => getComputedStyle(node).color));
      assert.equal(new Set(colours).size, 3, 'Reading counts need distinct existing status colours.');
      if (mode === 'admin') {
        await page.locator('[data-training-person-group] > summary').click();
        await page.waitForSelector('[data-training-person-category]');
        assert.deepEqual(await page.locator('[data-training-person-category] .training-attention-summary .training-status').allTextContents(), ['3 overdue', '3 due soon', '3 to read']);
      }
      for (const [status, label] of [['overdue', 'overdue'], ['due_soon', 'due soon'], ['to_read', 'to read']]) {
        await page.locator('[data-training-status]').selectOption(status);
        assert.deepEqual(await page.locator('.training-attention-summary').first().locator('.training-status').allTextContents(), [`3 ${label}`]);
        if (mode === 'admin') {
          assert.deepEqual(await page.locator('[data-training-person-category] .training-attention-summary .training-status').allTextContents(), [`3 ${label}`]);
        }
      }
      await page.locator('[data-training-status]').selectOption('current');
      assert.equal(await page.locator('.training-attention-summary').count(), 0, 'Hide the summary entirely when none of the three counts are positive.');
      assert.equal(await page.locator(mode === 'admin' ? '.training-admin-row' : '.training-card').count(), 3, 'Readings with no attention counts should remain visible.');
      await page.locator('[data-training-status]').selectOption('all');
      assert.deepEqual(await page.locator('.training-attention-summary').first().locator('.training-status').allTextContents(), ['3 overdue', '3 due soon', '3 to read']);
      const overflow = await page.locator('.training-attention-summary').first().evaluate((node) => node.getBoundingClientRect().right > innerWidth);
      assert.equal(overflow, false, `Reading counts overflow at ${width}px.`);
      assert.deepEqual(errors, [], `${mode} ${width}px browser errors`);
      await page.close();
    }
  }
  console.log('Personal and Admin Reading List status breakdown, colours, nested categories, filtering, and mobile layout passed.');
} finally { await browser.close(); }
