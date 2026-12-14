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
    const reads = [];
    const alert = (id, title, link_url) => ({ id, title, link_url, message: 'Example alert', is_read: false, created_at: '2026-12-14T10:00:00Z' });
    const activity = alert(1, 'Reminder', '/rota');
    const privateAlerts = [alert(2, 'New message', '/messages?conversation=42&message=49'), alert(3, 'Older message', '/messages?conversation=42&notification=3')];
    const notificationData = () => ({ data: {
      unread_count: 7, message_unread_count: 3, hours_review_count: 0, module_counts: {}, items: [activity],
      messages: { unread_count: privateAlerts.filter(item => !item.is_read).length, items: privateAlerts },
    } });
    await page.route('https://topbar.test/**', (route) => {
      const { pathname, searchParams } = new URL(route.request().url());
      if (pathname === '/assets/hub-icons.svg') return route.fulfill({ contentType: 'image/svg+xml', body: sprite });
      if (pathname === '/api/notifications/read') {
        const inbox = searchParams.get('inbox');
        reads.push({ inbox, body: route.request().postDataJSON() });
        if (inbox === 'messages') privateAlerts.forEach(item => { item.is_read = true; });
        return route.fulfill({ json: notificationData() });
      }
      if (pathname === '/api/notifications') return route.fulfill({ json: notificationData() });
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
    assert.equal(await messages.getAttribute('aria-label'), 'Open private message notifications');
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
    const bellMenu = page.locator('[data-notification-menu]');
    const messageMenu = page.locator('[data-message-notification-menu]');
    assert.equal(await bellMenu.isVisible(), true);
    assert.deepEqual(await bellMenu.locator('[data-notification-id]').evaluateAll(links => links.map(link => link.dataset.notificationId)), ['1']);
    assert.equal(await page.locator('[data-message-badge]').textContent(), '3', 'Unread message counts must stay independent of the icon.');
    await messages.locator('svg').click();
    assert.equal(await bell.getAttribute('aria-expanded'), 'false');
    assert.equal(await bellMenu.isVisible(), false);
    assert.equal(await messages.getAttribute('aria-expanded'), 'true');
    assert.deepEqual(await messageMenu.locator('[data-notification-id]').evaluateAll(links => links.map(link => link.dataset.notificationId)), ['2', '3']);
    assert.equal(await messageMenu.getByRole('link', { name: 'Open Messages' }).getAttribute('href'), '/messages');
    assert.equal(await messageMenu.getByRole('link', { name: 'View all message alerts' }).getAttribute('href'), '/notifications?inbox=messages');
    assert.equal(await messageMenu.locator('[data-notification-id="3"]').getAttribute('href'), '/messages?conversation=42&notification=3');
    const bounds = await messageMenu.boundingBox();
    assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width);
    await messageMenu.getByRole('button', { name: 'Mark all read' }).click();
    await page.waitForFunction(() => document.querySelector('[data-message-notification-count]').textContent === '0');
    assert.deepEqual(reads, [{ inbox: 'messages', body: { all: true } }]);
    assert.equal(await page.locator('[data-message-badge]').textContent(), '3');
    assert.equal(await page.locator('[data-notification-badge]').textContent(), '7');
    await page.keyboard.press('Escape');
    assert.equal(await messageMenu.isVisible(), false);
    await messages.focus();
    await page.keyboard.press('Enter');
    assert.equal(await messageMenu.locator('[data-notification-id="2"]').evaluate(link => link === document.activeElement), true);
    await page.keyboard.press('Escape');
    assert.equal(await messages.evaluate(button => button === document.activeElement), true);
    if (process.env.ERC_TOPBAR_ICONS_OUTPUT && width === 1440) {
      // Isolate the three real controls for a clear visual comparison.
      await page.locator('.topbar-actions > :not(.topbar-icon)').evaluateAll((nodes) => nodes.forEach((node) => { node.hidden = true; }));
      await page.locator('.topbar-actions').screenshot({ path: resolve(process.env.ERC_TOPBAR_ICONS_OUTPUT, 'topbar-icons.png') });
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Topbar icons ${width}px: separate notification menus, keyboard access, scoped read actions, message links and independent badges passed.`);
  }
} finally { await browser.close(); }
