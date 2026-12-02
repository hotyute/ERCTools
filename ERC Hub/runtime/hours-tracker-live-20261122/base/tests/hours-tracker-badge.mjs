import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (count, manager = false) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_HOURS_TRACKER_FIXTURE: '1', ERC_HOURS_REVIEW_COUNT: String(count), ERC_HOURS_TRACKER_MANAGER: manager ? '1' : '0' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
try {
  for (const width of [1440, 390]) {
    const page = await browser.newPage({ viewport: { width, height: 950 } });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setContent(fixture(151));
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    const buttonBadge = page.locator('button[data-open-hours-tracker] [data-hours-review-count]');
    const menuBadge = page.locator('[data-site-nav-id="hours-tracker"] [data-hours-review-count]');
    assert.equal(await buttonBadge.isVisible(), true, 'The full pending total must be visible before the popup is opened.');
    assert.equal(await buttonBadge.textContent(), '151');
    assert.equal(await buttonBadge.getAttribute('aria-label'), '151 entries awaiting approval');
    assert.equal(await menuBadge.textContent(), '151', 'The menu and page button must have the same full total before opening the popup.');
    assert.equal(await menuBadge.evaluate((badge) => badge.hidden), false);
    assert.equal(await menuBadge.evaluate((badge) => getComputedStyle(badge).backgroundColor), await buttonBadge.evaluate((badge) => getComputedStyle(badge).backgroundColor), 'Both badges should use the shared amber style.');
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      const pending = { id: 61, creditor_user_id: 2, creditor_name: 'Test Colleague', debtor_user_id: null, debtor_name: null,
        entry_type: 'earned', minutes: 60, occurred_on: '2030-01-01', note: 'Pending fixture entry', status: 'pending',
        submitted_by_user_id: 2, submitter_name: 'Test Colleague', is_scheduled: false };
      window.__badgeData = { today: '2030-01-01', owed_to_me_minutes: 990, i_owe_minutes: 0, people: [], balances: [], entries: [],
        review: [pending], review_count: 151, can_review: true, all_people: [], admin_balances: [], adjustments: [],
        can_view_all_balances: true, all_balances: [], all_scheduled_entries: [] };
      window.__badgeReads = 0;
      window.ERCHub = { ...window.ERCHub, confirm: async () => true, toast: () => {}, api: async (path, options) => {
        if (path === '/api/leave/hours' && !options?.method) {
          window.__badgeReads += 1;
          return { data: structuredClone(window.__badgeData) };
        }
        if (path === '/api/leave/hours/61/review') {
          window.__badgeData.review_count = 150;
          window.__badgeData.review = [];
          return { entry: { ...pending, status: 'approved' } };
        }
        throw new Error(`Unexpected badge API call: ${path}`);
      } };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/hours-tracker.js') });
    assert.equal(await page.evaluate(() => window.__badgeReads), 0, 'Rendering the badge must not download the whole tracker before opening it.');
    await page.locator('button[data-open-hours-tracker]').click();
    await page.waitForFunction(() => document.querySelector('[data-hours-loading]').hidden);
    assert.equal(await page.locator('[data-hours-review-count]').count(), 3);
    for (const badge of await page.locator('[data-hours-review-count]').all()) assert.equal(await badge.textContent(), '151');
    assert.equal(await page.locator('[data-hours-owed-to-me]').textContent(), '16h 30m', 'The badge must represent entries to approve, not the hour balance.');
    await page.locator('[data-hours-tab="review"]').click();
    await page.locator('[data-hours-decision="approved"]').click();
    await page.waitForFunction(() => document.querySelector('button[data-open-hours-tracker] [data-hours-review-count]').textContent === '150');
    for (const badge of await page.locator('[data-hours-review-count]').all()) assert.equal(await badge.textContent(), '150');
    await page.locator('[data-hours-dialog] [data-dialog-close]').first().click();
    await page.evaluate(() => { window.__badgeData.review_count = 0; window.__badgeData.review = []; });
    await page.locator('button[data-open-hours-tracker]').click();
    await page.waitForFunction(() => document.querySelector('button[data-open-hours-tracker] [data-hours-review-count]').hidden);
    for (const badge of await page.locator('[data-hours-review-count]').all()) assert.equal(await badge.isVisible(), false, 'Zero counts must not leave an empty coloured badge.');
    await page.close();
    console.log(`Hours Tracker badge ${width}px: first render, full total, shared approval updates and zero hiding passed.`);
  }

  const manager = await browser.newPage();
  await manager.setContent(fixture(151, true));
  await manager.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  for (const badge of await manager.locator('[data-hours-review-count]').all()) assert.equal(await badge.isVisible(), false, 'A balance-viewing manager must not see administrator approval counts.');
  assert.equal(await manager.locator('[data-hours-tab="review"]').count(), 0);
  await manager.close();

  // Exercise the actual shared live renderer while the tracker is closed.
  const live = await browser.newPage();
  let currentCount = 1;
  await live.route('https://hours-badge.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture(currentCount) }));
  await live.goto('https://hours-badge.test/leave');
  await live.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await live.evaluate(() => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    window.EventSource = class extends EventTarget { static OPEN = 1; readyState = 1; close() {} };
  });
  await live.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await live.addScriptTag({ path: resolve(root, 'public/assets/live-module.js') });
  const liveBadge = live.locator('button[data-open-hours-tracker] [data-hours-review-count]');
  const liveMenuBadge = live.locator('[data-site-nav-id="hours-tracker"] [data-hours-review-count]');
  assert.equal(await liveBadge.textContent(), '1');
  currentCount = 4; await live.evaluate(() => window.ERCHubLive.refresh());
  assert.equal(await liveBadge.textContent(), '4');
  assert.equal(await liveMenuBadge.textContent(), '4', 'Live Leave rendering must also synchronise the menu badge outside the page root.');
  currentCount = 0; await live.evaluate(() => window.ERCHubLive.refresh());
  assert.equal(await liveBadge.isVisible(), false);
  assert.equal(await liveMenuBadge.evaluate((badge) => badge.hidden), true);
  await live.close();
  assert.deepEqual(errors, []);
  console.log('Hours Tracker badge: non-administrator privacy and closed-popup live updates passed.');
} finally {
  await browser.close();
}
