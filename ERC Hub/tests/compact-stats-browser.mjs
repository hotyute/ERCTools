import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const php = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const cases = [
  ['tests', '.test-summary-strip', 21], ['accounts', '.account-creator-stats', 18],
  ['call-settings', '.call-admin-summary', 18], ['it', '.fault-stat-grid', 19],
  ['threat', '.threat-stat-grid', 23], ['reports', '.school-report-stats', 25],
  ['test-assignments', '.assignment-admin-summary', 21],
  ['calls', '.call-stat-grid', 19], ['brew', '.brew-stat-grid', 20],
];
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 1024, 390, 320]) {
    for (const [module, selector, fontSize] of cases) {
      const page = await browser.newPage({ viewport: { width, height: 950 } });
      const markup = module === 'calls' ? php('tests/call-colour-select-fixture.php')
        : module === 'brew' ? php('tests/brew-receipts-fixture.php')
        : php('tests/compact-stats-fixture.php', { ERC_COMPACT_STATS_MODULE: module });
      await page.setContent(markup);
      const stats = await page.locator(selector).evaluate((node) => node.outerHTML);
      await page.setContent(`<!doctype html><main class="page-content" style="width:${width >= 1280 ? width - 290 : width}px;max-width:100%">${stats}</main>`);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      const baselineFonts = await page.locator(selector).evaluate((bar) => {
        bar.classList.remove('compact-stats');
        const fonts = [...bar.children].map((card) => parseFloat(getComputedStyle(card.querySelector('strong')).fontSize));
        bar.classList.add('compact-stats');
        return fonts;
      });
      const metrics = await page.locator(selector).evaluate((bar) => ({
        width: bar.scrollWidth, clientWidth: bar.clientWidth,
        cards: [...bar.children].map((card) => ({ height: card.getBoundingClientRect().height,
          scroll: card.scrollWidth, width: card.clientWidth,
          value: card.querySelector('strong')?.textContent, font: parseFloat(getComputedStyle(card.querySelector('strong')).fontSize) })),
      }));
      assert.ok(metrics.width <= metrics.clientWidth + 1, `${module} stats overflow at ${width}px.`);
      for (const [index, card] of metrics.cards.entries()) {
        assert.ok(card.scroll <= card.width + 1, `${module} stat content overflows at ${width}px: ${card.value}`);
        assert.equal(card.font, baselineFonts[index], `${module} must compact space, not shrink its figures.`);
        if (width >= 1024) assert.equal(card.font, fontSize, `${module} must retain its existing desktop figure size.`);
        assert.ok(card.height >= 55, 'Keep a readable, usable card height.');
        if (width >= 1024) assert.ok(card.height < (module === 'brew' ? 101 : module === 'call-settings' ? 73 : 82), `${module} has not become compact (${card.height}px).`);
      }
      await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/compact-stats-${module}-${width}.png`, fullPage: true });
      await page.close();
    }
  }
  for (const mode of ['mine', 'admin']) {
    const page = await browser.newPage({ viewport: { width: 390, height: 950 } });
    const errors = []; page.on('pageerror', (error) => errors.push(error.message));
    await page.setContent(php('tests/reading-list-counts-fixture.php', { ERC_READING_COUNT_MODE: mode }));
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => { window.ERCHub = { ...window.ERCHub, api: async () => ({}), toast: () => {} }; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/training.js') });
    const status = page.locator('[data-training-status]');
    for (const filter of ['due_soon', 'overdue']) {
      if (mode === 'admin') await page.locator('[data-training-tab="library"]').click();
      const button = page.locator(`[data-stat-filter="${filter}"]`);
      await button.click();
      assert.equal(await status.inputValue(), filter);
      assert.equal(await button.getAttribute('aria-pressed'), 'true');
      assert.equal(await button.evaluate((node) => node === document.activeElement), true, 'Keep focus on a stat filter after rendering.');
      assert.equal(await page.locator(mode === 'admin' ? '.training-admin-row' : '.training-card').count(), 3);
      if (mode === 'admin') assert.equal(await page.locator('[data-training-section="assignments"]').isVisible(), true, 'Admin stat filters must open the Assignments tab.');
      await button.press('Enter');
      assert.equal(await status.inputValue(), 'all', 'Pressing an active stat filter clears it.');
      assert.equal(await button.getAttribute('aria-pressed'), 'false');
      await status.selectOption(filter);
      assert.equal(await button.getAttribute('aria-pressed'), 'true', 'The dropdown and stat button must stay synchronised.');
      await status.selectOption('all');
    }
    const sizes = await page.locator('.training-stats > *').evaluateAll((cards) => cards.map((card) => ({ height: card.getBoundingClientRect().height, font: parseFloat(getComputedStyle(card.querySelector('strong')).fontSize), fits: card.scrollWidth <= card.clientWidth + 1 })));
    assert.ok(sizes.every((card) => card.height < 80 && card.font === 25 && card.fits), 'Reading List statistics must be compact without smaller counts or clipping.');
    await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/compact-reading-${mode}.png`, fullPage: true });
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('Shared compact stats: all updated modules at desktop/tablet/mobile widths, unchanged figure sizes, full labels/values, Reading List quick filters, keyboard toggling, dropdown sync and Admin tab switching passed.');
} finally { await browser.close(); }
