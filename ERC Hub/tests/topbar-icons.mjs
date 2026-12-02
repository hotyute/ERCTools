import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const sprite = readFileSync(resolve(root, 'public/assets/hub-icons.svg'));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const html = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_SITE_NAVIGATION_FIXTURE: '1' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 1024, 390]) {
    const page = await browser.newPage({ viewport: { width, height: 950 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://topbar.test/**', (route) => {
      const path = new URL(route.request().url()).pathname;
      if (path === '/assets/hub-icons.svg') return route.fulfill({ contentType: 'image/svg+xml', body: sprite });
      if (path === '/api/notifications') return route.fulfill({ json: { data: {
        unread_count: 7, message_unread_count: 3, hours_review_count: 0, module_counts: {}, items: [],
      } } });
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
    });
    await page.goto('https://topbar.test/fixture');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    const search = page.locator('.topbar-actions [data-open-command]');
    const messages = page.locator('.topbar-actions .message-shortcut');
    const bell = page.locator('.topbar-actions [data-notification-trigger]');
    const icons = page.locator('.topbar-actions .topbar-icon svg');
    assert.equal(await icons.count(), 3, 'Search, messages and the bell use the same SVG icon system.');
    assert.deepEqual(await icons.evaluateAll((nodes) => nodes.map((node) => ({
      width: getComputedStyle(node).width, height: getComputedStyle(node).height,
      hidden: node.getAttribute('aria-hidden'), focusable: node.getAttribute('focusable'),
    }))), Array.from({ length: 3 }, () => ({ width: '20px', height: '20px', hidden: 'true', focusable: 'false' })));
    assert.deepEqual(await icons.evaluateAll(nodes => nodes.map(node => node.dataset.hubIcon)), ['magnifying-glass', 'chats-circle', 'bell']);
    await page.waitForFunction(() => [...document.querySelectorAll('.topbar-actions .topbar-icon svg')].every(node =>
      node.parentElement.parentElement.offsetWidth === 0 || node.getBBox().width > 0));
    assert.equal(await search.getAttribute('aria-label'), 'Search ERC Hub');
    assert.equal(await messages.getAttribute('aria-label'), 'Open private messages');
    assert.equal(await messages.getAttribute('href'), '/messages');
    assert.equal(await page.locator('.topbar-actions .topbar-icon').evaluateAll((nodes) => nodes.every((node) => {
      if (getComputedStyle(node).display === 'none') return true;
      const frame = node.getBoundingClientRect(), svg = node.querySelector('svg').getBoundingClientRect();
      return frame.width === 39 && frame.height === 39 && Math.abs((svg.left + svg.right - frame.left - frame.right) / 2) < 1
        && Math.abs((svg.top + svg.bottom - frame.top - frame.bottom) / 2) < 1;
    })), true, 'Keep the existing button dimensions and centre every icon.');
    assert.equal(await messages.isVisible(), true); assert.equal(await bell.isVisible(), true);
    if (await search.isVisible()) await search.locator('svg').click();
    else await page.keyboard.press('Control+k');
    await page.locator('[data-command-dialog]').waitFor({ state: 'visible' });
    await page.waitForFunction(() => document.activeElement === document.querySelector('[data-command-input]'));
    await page.keyboard.press('Escape');
    await bell.locator('svg').click();
    await page.waitForFunction(() => document.querySelector('[data-notification-badge]').textContent === '7');
    assert.equal(await bell.getAttribute('aria-expanded'), 'true');
    assert.equal(await page.locator('[data-notification-menu]').isVisible(), true);
    assert.equal(await page.locator('[data-message-badge]').textContent(), '3', 'Unread message counts must stay independent of the icon.');
    await bell.click();
    assert.equal(await bell.getAttribute('aria-expanded'), 'false');
    await messages.evaluate((anchor) => anchor.addEventListener('click', (event) => { event.preventDefault(); window.__messageClicked = true; }, { once: true }));
    await messages.locator('svg').click();
    assert.equal(await page.evaluate(() => window.__messageClicked), true, 'Clicks on the SVG must still activate the message link.');
    if (process.env.ERC_TOPBAR_ICONS_OUTPUT && width === 1440) {
      // Isolate the three real controls for a clear visual comparison.
      await page.locator('.topbar-actions > :not(.topbar-icon)').evaluateAll((nodes) => nodes.forEach((node) => { node.hidden = true; }));
      await page.locator('.topbar-actions').screenshot({ path: resolve(process.env.ERC_TOPBAR_ICONS_OUTPUT, 'topbar-icons.png') });
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Topbar icons ${width}px: matching icon sizing, centred unchanged buttons, quick actions, message link and live badges passed.`);
  }
} finally { await browser.close(); }
