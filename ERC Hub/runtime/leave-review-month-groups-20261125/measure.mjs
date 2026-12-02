import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { join } from 'node:path';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = process.cwd();
const fixture = (file, ...args) => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [join(root, 'tests', file), '--fixture', ...args], { encoding: 'utf8' }));
const pending = fixture('test_leave_next_year.php').adminHtml;
const decided = fixture('test_leave_balance_year.php', '--review').html;
const browser = await chromium.launch({
  headless: true,
  executablePath: 'C:/Users/hotyu/AppData/Local/ms-playwright/chromium_headless_shell-1228/chrome-headless-shell-win64/chrome-headless-shell.exe',
});
try {
  for (const width of [1920, 1440, 900, 600, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 880 }, reducedMotion: 'reduce' });
    for (const [name, html] of [['pending', pending], ['decided', decided]]) {
      await page.setContent('<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head><body>' + html + '</body></html>');
      await page.addStyleTag({ path: join(root, 'public/assets/app.css') });
      if (width > 1000) await page.addStyleTag({ content: 'body { padding-left: 232px; }' });
      await page.evaluate(() => {
        for (const section of document.querySelectorAll('.leave-review-section')) section.open = true;
      });
      const items = await page.locator('[data-leave-review-id]:visible').evaluateAll(cards => cards.map(card => ({
        status: [...card.classList].at(-1),
        width: Math.round(card.getBoundingClientRect().width), tracks: getComputedStyle(card.parentElement).gridTemplateColumns, month: card.closest('.leave-review-month').querySelector('h5').textContent,
        overflow: card.scrollWidth - card.clientWidth,
        reviewButtons: [...card.querySelectorAll('footer button')].map(button => Math.round(button.getBoundingClientRect().height)),
      })));
      console.log(JSON.stringify({ width, name, items }));
      if (process.argv.includes('--screens') && [1920, 390].includes(width)) {
        await page.locator('.leave-review-section[open]').filter({ has: page.locator('[data-leave-review-id]') }).first()
          .screenshot({ path: join(root, 'runtime/leave-review-month-groups-20261125', name + '-' + width + '.png') });
      }
    }
    await page.close();
  }
} finally {
  await browser.close();
}