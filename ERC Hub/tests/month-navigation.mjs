import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { readFileSync, existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const views = [
  ['notice-board.php', 'Viewing announcements from'],
  ['call-log.php', 'Calls received in'],
  ['it-faults.php', 'Entries reported in'],
  ['threat-levels.php', 'Checks during'],
];
for (const [name, pretext] of views) {
  const source = readFileSync(resolve(root, 'views', name), 'utf8');
  assert.ok(!source.includes(pretext), `${name} still shows calendar pretext`);
  assert.ok(source.includes('<label class="module-month-picker"><input type="month"'), `${name} is missing the compact month picker`);
  assert.ok(/data-[a-z-]+-month aria-label="Choose [^"]+ month"/.test(source), `${name} is missing an accessible month label`);
}
const brew = readFileSync(resolve(root, 'views/brew-fund.php'), 'utf8');
assert.ok(!brew.includes('<span>Choose month</span>'));

const systemChrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(systemChrome) ? systemChrome : undefined });
try {
  const page = await browser.newPage();
  await page.setContent(`<!doctype html><html><body>
    <nav class="module-month-nav panel" aria-label="Notice Board month">
      <a class="month-step" href="#previous" aria-label="Previous month"><span class="ui-chevron left"></span></a>
      <label class="module-month-picker"><input type="month" value="2026-09" aria-label="Choose Notice Board month"></label>
      <a class="month-step" href="#next" aria-label="Next month"><span class="ui-chevron right"></span></a>
      <strong>September 2026</strong>
    </nav>
    <nav class="brew-month-record-nav" aria-label="Change Brew Fund month">
      <a href="#previous" aria-label="Previous month">←</a>
      <label><input type="month" value="2026-09" aria-label="Choose activity month"></label>
      <a href="#next" aria-label="Next month">→</a>
    </nav>
  </body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addStyleTag({ content: '.ui-chevron { transition: none !important; }' });
  for (const width of [1280, 390, 320]) {
    await page.setViewportSize({ width, height: 700 });
    const navigation = await page.locator('.module-month-nav').evaluate((nav) => {
      const bounds = nav.getBoundingClientRect();
      const controls = [...nav.querySelectorAll('.month-step, .module-month-picker')];
      const fits = controls.every((item) => {
        const rect = item.getBoundingClientRect();
        return rect.left >= bounds.left && rect.right <= bounds.right;
      });
      const left = new DOMMatrix(getComputedStyle(nav.querySelector('.ui-chevron.left')).transform);
      const right = new DOMMatrix(getComputedStyle(nav.querySelector('.ui-chevron.right')).transform);
      return { fits, leftB: left.b, rightB: right.b };
    });
    assert.equal(navigation.fits, true, `Month controls overflow at ${width}px`);
    assert.ok(navigation.leftB > 0.5 && navigation.rightB < -0.5, `Month arrows do not point left/right at ${width}px: ${JSON.stringify(navigation)}`);
  }
  console.log('Site-wide month navigation checks passed.');
} finally {
  await browser.close();
}
