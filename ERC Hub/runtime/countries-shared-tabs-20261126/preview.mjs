import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const path = (url) => fileURLToPath(new URL(url, import.meta.url));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, manager] of [[1440, true], [660, true], [390, true], [320, true], [390, false]]) {
    const page = await browser.newPage({ viewport: { width, height: 670 }, reducedMotion: 'reduce', forcedColors: 'none' });
    const body = execFileSync('D:/Tools/php-8.5.11/php.exe', [path('../../tests/countries_fixture.php')], {
      encoding: 'utf8', env: { ...process.env, COUNTRY_CAN_MANAGE: manager ? '1' : '0', COUNTRY_VIEW: manager ? 'manage' : 'mine' },
    });
    await page.route('https://countries-preview.test/assets/**', route => {
      const asset = new URL(route.request().url()).pathname.split('/').at(-1);
      return ['app.css', 'countries.css'].includes(asset)
        ? route.fulfill({path:path('../../public/assets/' + asset), contentType:'text/css'})
        : route.abort();
    });
    await page.route('https://countries-preview.test/tools/countries', route => route.fulfill({
      contentType: 'text/html; charset=utf-8',
      body: '<!DOCTYPE html><html><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/countries.css"></head><body data-session-idle-minutes="0" data-notifications-live="0">' + body + '</body></html>',
    }));
    await page.goto('https://countries-preview.test/tools/countries');
    await page.addScriptTag({path:path('../../public/assets/app.js')});
    await page.addScriptTag({path:path('../../public/assets/countries.js')});
    const view = page.locator('.section-tabs[role=tablist]:visible');
    assert.equal(await view.count(), 1);
    assert.equal(await page.locator('.countries-intro > .section-tabs').count(), Number(manager));
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true);
    const tiles = await page.locator('.section-tabs:visible').evaluateAll((strips) => strips.map((strip) => {
      const outline = getComputedStyle(strip.querySelector('[aria-pressed="false"],[aria-selected="false"]'));
      return { style: outline.borderTopStyle, colour: outline.borderTopColor, scroll: strip.scrollWidth, client: strip.clientWidth };
    }));
    assert.ok(tiles.every(({style, colour, scroll, client}) => style === 'solid' && colour === 'rgb(160, 179, 193)' && scroll <= client + 1), JSON.stringify({width, tiles}));
    if (width === 390) assert.equal(await view.locator('button').evaluateAll((tabs) => new Set(tabs.map((tab) => tab.offsetTop)).size), 1);
    if (width === 390 || width === 1440) await page.screenshot({ path: path((manager ? 'manager-' : 'staff-') + width + '.png') });
    if (manager) {
      await page.bringToFront();
      await view.getByRole('tab', { name: 'Manage sets' }).press('ArrowRight');
      const first = view.getByRole('tab', { name: 'Manage all' });
      const focus = await first.evaluate((button) => ({
        focused: button === document.activeElement, windowFocused: document.hasFocus(),
        style: getComputedStyle(button).outlineStyle, width: parseFloat(getComputedStyle(button).outlineWidth),
      }));
      assert.ok(focus.focused && focus.windowFocused && focus.style === 'solid' && focus.width >= 2, JSON.stringify({width, focus}));
    }
    console.log((manager ? 'Manager' : 'Staff') + ' tab layout passed at ' + width + 'px.');
    await page.close();
  }
} finally {
  await browser.close();
}
