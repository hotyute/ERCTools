import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = fileURLToPath(new URL('../../', import.meta.url));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Users/hotyu/AppData/Local/ms-playwright/chromium_headless_shell-1228/chrome-headless-shell-win64/chrome-headless-shell.exe' });
try {
  for (const width of [1440, 390]) {
    for (const scheduled of [true, false]) {
      const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_leave_renewal_date.php'), '--render',
        ...(scheduled ? [] : ['--unscheduled'])], { encoding: 'utf8' });
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      await page.setContent(markup);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      const renewal = page.locator('[data-leave-renewal]');
      assert.equal(await renewal.isVisible(), true);
      assert.match(await renewal.textContent(), scheduled ? /Renews 2 Jul \d{4}/ : /Renewal not scheduled/);
      assert.equal(await page.locator('.leave-balance-breakdown > span').count(), 5, 'The renewal must remain inside Annual allowance, not add another stat.');
      assert.equal(await renewal.evaluate((node) => node.closest('.leave-balance-breakdown > span').textContent.trim().startsWith('Annual allowance')), true);
      assert.equal(await page.locator('.leave-balance-card').evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true,
        'The renewal date must not overflow the balance card on a narrow display.');
      assert.equal(await renewal.evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true,
        'The renewal line must fit inside its stat.');
      await page.close();
    }
    console.log(`Leave annual allowance renewal date and empty state fit the existing five-stat layout (${width}px).`);
  }
} finally { await browser.close(); }
