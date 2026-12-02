import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const host = 'https://admin-mode.test';
const fixtures = Object.fromEntries(['hub', 'overview', 'reminders', 'staff'].map((name) => [
  name,
  execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
    encoding: 'utf8', env: { ...process.env, ERC_ADMIN_MODE_FIXTURE: name },
  }).replace('data-notifications-live="1"', 'data-notifications-live="0"').replace('data-session-idle-minutes="10"', 'data-session-idle-minutes="0"'),
]));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 768, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(7000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(host + '/**', async (route) => {
      const path = new URL(route.request().url()).pathname;
      if (/^\/assets\/[a-z0-9._-]+$/i.test(path)) {
        try {
          const body = await readFile(resolve(root, 'public', path.slice(1)));
          const contentType = path.endsWith('.js') ? 'application/javascript'
            : path.endsWith('.css') ? 'text/css' : path.endsWith('.svg') ? 'image/svg+xml' : 'application/octet-stream';
          return route.fulfill({ body, contentType });
        } catch { return route.fulfill({ status: 404 }); }
      }
      const fixture = { '/admin': 'overview', '/admin/reminders': 'reminders', '/staff': 'staff' }[path] || 'hub';
      return route.fulfill({ body: fixtures[fixture], contentType: 'text/html; charset=utf-8' });
    });

    const returnUrl = host + '/resources?view=team#today';
    const hubNav = page.getByRole('navigation', { name: 'Main navigation' });
    const adminNav = page.locator('#admin-mode-navigation');
    const toggle = page.getByRole('button', { name: 'Admin Sections' });
    const exit = page.getByRole('link', { name: 'Exit Admin Mode', exact: true });
    await page.goto(returnUrl);
    assert.equal(await hubNav.isVisible(), true);
    await page.waitForFunction(() => {
      const icons = [...document.querySelectorAll('.navigation-module-card:not([data-site-module-id^="custom-"]) .large-tool-icon > svg')];
      return icons.length >= 4 && new Set(icons.map(icon => icon.dataset.hubIcon)).size === icons.length
        && icons.every(icon => icon.getBBox().width > 0);
    });
    assert.equal(await hubNav.locator('[data-site-nav-id="admin"]').count(), 0);
    assert.equal(await adminNav.isVisible(), false);
    await page.getByRole('link', { name: 'Admin Mode', exact: true }).click();
    await page.waitForURL(host + '/admin');
    await page.getByRole('heading', { name: 'Admin Overview', exact: true }).waitFor();
    await page.waitForFunction(() => {
      const icons = [...document.querySelectorAll('.admin-mode-section-icon > svg')];
      return icons.length >= 8 && icons.every(icon => icon.getBBox().width > 0);
    });
    assert.equal(await page.locator('[data-site-module-id="admin-reminders"] .admin-mode-section-icon > svg').getAttribute('data-hub-icon'), 'bell-ringing');
    assert.equal(await adminNav.locator('[data-site-nav-id="admin-reminders"] svg').getAttribute('data-hub-icon'), 'bell-ringing');
    assert.equal(await page.locator('body').getAttribute('data-hub-mode'), 'admin');
    assert.equal(await hubNav.isVisible(), false);
    assert.equal(await exit.getAttribute('href'), returnUrl);
    assert.equal(await adminNav.isVisible(), width > 900);
    await page.locator('[data-site-module-id="admin-reminders"]').click();
    await page.waitForURL(host + '/admin/reminders');
    assert.equal(await page.locator('body').getAttribute('data-hub-mode'), 'admin');
    if (width <= 900) {
      await toggle.click();
      await adminNav.waitFor({ state: 'visible' });
      const box = await adminNav.boundingBox();
      assert.ok(box.x >= 0 && box.x + box.width <= width + 1 && box.y >= 0 && box.y + box.height <= 901);
      const first = await adminNav.locator(':scope > a').first().boundingBox();
      const second = await adminNav.locator(':scope > a').nth(1).boundingBox();
      assert.ok(Math.abs(first.x - second.x) <= 1 && second.y >= first.y + first.height,
        'Admin sections must stay in a vertical list on narrow screens.');
      assert.equal(await adminNav.locator('[data-site-nav-id="admin-reminders"]').evaluate((link) => document.activeElement === link), true);
      await page.keyboard.press('Escape');
      assert.equal(await adminNav.isVisible(), false);
      assert.equal(await toggle.evaluate((button) => document.activeElement === button), true);
    }
    assert.equal(await adminNav.locator('[data-site-nav-id="admin-reminders"]').getAttribute('aria-current'), 'page');
    if (width <= 620) await page.getByRole('link', { name: 'Exit Admin', exact: true }).click();
    else await exit.click();
    await page.waitForURL(returnUrl);
    assert.equal(await hubNav.isVisible(), true);
    assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'Admin switch must fit the normal Hub header.');

    await page.goto(host + '/admin/reminders');
    assert.equal(new URL(await exit.evaluate((link) => link.href)).pathname, '/dashboard');
    await page.goto(host + '/staff');
    assert.equal(await page.locator('[data-enter-admin-mode], #admin-mode-navigation').count(), 0);
    assert.deepEqual(errors, []);
    console.log(`Admin Mode switching, legacy links, tab return and navigation passed at ${width}px.`);
    await page.close();
  }
} finally {
  await browser.close();
}
