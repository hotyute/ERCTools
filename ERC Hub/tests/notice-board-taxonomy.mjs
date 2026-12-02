import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const systemChrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(systemChrome) ? systemChrome : undefined });
try {
  const page = await browser.newPage();
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(`<!doctype html><html><body>
    <div data-notice-board><button type="button" data-manage-notice-taxonomy>Categories & priorities</button></div>
    <dialog class="overlay-dialog notice-taxonomy-dialog" data-notice-taxonomy-dialog>
      <form data-notice-taxonomy-form>
        <header class="dialog-head"><h2>Categories & priorities</h2><button type="button" data-dialog-close>×</button></header>
        <div class="dialog-body notice-taxonomy-body">
          <section class="notice-taxonomy-section"><header><h3>Categories</h3><button type="button" data-add-notice-category>Add category +</button></header><div class="notice-taxonomy-list" data-notice-category-list></div></section>
          <section class="notice-taxonomy-section"><header><h3>Priorities</h3></header><div class="notice-taxonomy-list" data-notice-priority-list></div></section>
        </div>
        <footer class="dialog-foot"><button type="button" data-dialog-close>Cancel</button><button type="submit">Save changes</button></footer>
      </form>
    </dialog>
  </body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    window.requests = [];
    window.refreshes = 0;
    window.ERCHub = {
      api: async (path, options) => {
        window.requests.push({ path, options });
        if (options?.method === 'POST') return { ok: true, data: options.body };
        return { ok: true, data: {
          version: 'initial',
          categories: [
            { name: 'General', background: '#EDF2F4', text: '#466174' },
            { name: 'Safety', background: '#FFF1D9', text: '#825619' },
          ],
          priorities: [
            { code: 'normal', name: 'Standard', background: '#E9F7F3', text: '#287565', accent: '#8EB9AD' },
            { code: 'important', name: 'Important', background: '#B96B00', text: '#FFFFFF', accent: '#CF8916' },
            { code: 'urgent', name: 'Urgent', background: '#BD2D29', text: '#FFFFFF', accent: '#C93632' },
          ],
        } };
      },
      showDialog: (dialog) => dialog.showModal(),
      closeDialog: (dialog) => dialog.close(),
      toast: () => {},
    };
    window.ERCHubLive = { refresh: async () => { window.refreshes += 1; } };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board-taxonomy.js') });
  await page.locator('[data-manage-notice-taxonomy]').click();
  await page.locator('[data-notice-category-row]').first().waitFor();
  assert.equal(await page.locator('[data-notice-category-row]').count(), 2);
  assert.equal(await page.locator('[data-notice-priority-row]').count(), 3);
  await page.locator('[data-notice-category-row]').first().locator('[name="name"]').fill('Company');
  await page.locator('[data-notice-category-row]').nth(1).locator('[data-category-action="remove"]').click();
  await page.locator('[data-add-notice-category]').click();
  await page.locator('[data-notice-category-row]').nth(1).locator('[name="name"]').fill('Operations');
  await page.locator('[data-notice-priority-row="urgent"] [name="name"]').fill('Critical');
  await page.locator('[data-notice-priority-row="urgent"] [name="accent"]').fill('#9e3582');
  for (const width of [900, 390]) {
    await page.setViewportSize({ width, height: 760 });
    const fits = await page.locator('[data-notice-taxonomy-dialog]').evaluate((modal) => {
      const bounds = modal.getBoundingClientRect();
      return bounds.left >= 0 && bounds.right <= window.innerWidth
        && [...modal.querySelectorAll('.notice-taxonomy-row')].every((row) => row.scrollWidth <= row.clientWidth + 1);
    });
    assert.equal(fits, true, `Taxonomy popup should fit a ${width}px viewport`);
  }
  await page.locator('[data-notice-taxonomy-form] [type="submit"]').click();
  await page.waitForFunction(() => window.refreshes === 1);
  const saved = await page.evaluate(() => window.requests.find((request) => request.options?.method === 'POST'));
  assert.equal(saved.path, '/api/notices/taxonomy');
  assert.equal(saved.options.body.expected_version, 'initial');
  assert.deepEqual(saved.options.body.categories.map((item) => [item.original_name, item.name]), [['General', 'Company'], ['', 'Operations']]);
  assert.equal(saved.options.body.priorities[2].name, 'Critical');
  assert.equal(saved.options.body.priorities[2].accent, '#9e3582');
  assert.equal(await page.locator('[data-notice-taxonomy-dialog]').evaluate((dialog) => dialog.open), false);
  assert.deepEqual(errors, []);
  console.log('Notice Board taxonomy browser checks passed.');
} finally {
  await browser.close();
}
