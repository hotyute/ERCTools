import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_SITE_NAVIGATION_FIXTURE: '1', ERC_HOURS_REVIEW_COUNT: '7' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 390]) {
    const page = await browser.newPage({ viewport: { width, height: 950 } });
    const errors = []; const requests = [];
    page.on('pageerror', (error) => errors.push(error.message));
    let count = 11;
    await page.route('https://hours-menu.test/**', (route) => {
      const path = new URL(route.request().url()).pathname;
      requests.push(path);
      if (path === '/api/notifications') return route.fulfill({ json: { data: {
        unread_count: 23, message_unread_count: 0, module_counts: { leave: 23 }, items: [], hours_review_count: count,
      } } });
      if (path === '/api/live/revision') return route.fulfill({ json: { revision: 0 } });
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: markup });
    });
    await page.goto('https://hours-menu.test/admin/site-settings');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    const badge = page.locator('[data-site-nav-id="hours-tracker"] [data-hours-review-count]');
    assert.equal(await badge.textContent(), '7', 'The badge must render before JavaScript on pages outside Leave.');
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '1'; document.body.dataset.sessionIdleMinutes = '0';
      document.querySelectorAll('[data-live-module]').forEach((node) => node.removeAttribute('data-live-module'));
      window.__streams = [];
      window.EventSource = class extends EventTarget {
        static OPEN = 1; readyState = 1;
        constructor(url) { super(); this.url = url; window.__streams.push(this); }
        close() {}
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.waitForFunction(() => document.querySelector('[data-site-nav-id="hours-tracker"] [data-hours-review-count]').textContent === '11');
    assert.equal(await badge.getAttribute('aria-label'), '11 entries awaiting approval');
    assert.equal(await page.locator('[data-notification-badge]').textContent(), '23', 'Pending approvals are separate from unread notification counts.');
    count = 2;
    await page.evaluate(() => window.__streams[0].dispatchEvent(new MessageEvent('module', {
      data: JSON.stringify({ channel: `notifications-${document.body.dataset.userId}`, revision: 1 }),
    })));
    await page.waitForFunction(() => document.querySelector('[data-site-nav-id="hours-tracker"] [data-hours-review-count]').textContent === '2');
    // The same element keeps working when navigation settings relocate it.
    await page.evaluate(() => document.querySelector('.main-nav').append(document.querySelector('[data-site-nav-id="hours-tracker"]')));
    count = 1;
    await page.evaluate(() => window.__streams[0].dispatchEvent(new MessageEvent('module', {
      data: JSON.stringify({ channel: `notifications-${document.body.dataset.userId}`, revision: 2 }),
    })));
    await page.waitForFunction(() => document.querySelector('[data-site-nav-id="hours-tracker"] [data-hours-review-count]').textContent === '1');
    assert.equal(await badge.getAttribute('aria-label'), '1 entry awaiting approval');
    assert.equal(await badge.evaluate((node) => node.hidden), false);
    assert.equal(await badge.evaluate((node) => getComputedStyle(node).backgroundColor), 'rgb(209, 135, 25)');
    count = 0;
    await page.evaluate(() => window.__streams[0].dispatchEvent(new MessageEvent('module', {
      data: JSON.stringify({ channel: `notifications-${document.body.dataset.userId}`, revision: 3 }),
    })));
    await page.waitForFunction(() => document.querySelector('[data-site-nav-id="hours-tracker"] [data-hours-review-count]').hidden);
    assert.equal(requests.some((path) => path.startsWith('/api/leave/hours')), false, 'Updating the menu must not load the full Hours Tracker.');
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('Hours Tracker menu: server-rendered count on other pages, existing notification live feed, independent approval totals, relocated navigation, zero hiding and no tracker download passed.');
} finally { await browser.close(); }
