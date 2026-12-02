import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } })
  .replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const layouts = [
  ['standard', fixture('test_site_navigation.php', { ERC_SITE_NAVIGATION_FIXTURE: '1' })],
  ['observer', fixture('sign-out-controls-fixture.php')],
];
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 390, 320]) for (const [layout, html] of layouts) {
    const page = await browser.newPage({ viewport: { width, height: 950 } });
    const errors = []; page.on('pageerror', error => errors.push(error.message));
    await page.route('https://signout.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: html }));
    await page.goto('https://signout.test/workspace');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    const menu = page.locator('[data-profile-menu]'), trigger = page.locator('[data-profile-trigger]');
    assert.equal(await menu.isVisible(), false);
    await trigger.click();
    assert.equal(await menu.isVisible(), true);
    assert.equal(await trigger.getAttribute('aria-expanded'), 'true');
    assert.equal(await menu.locator('.sign-out-power').count(), 2);
    for (const [label, scope, description] of [
      ['Sign Out', 'device', 'Sign out on this device only'],
      ['Sign Out Everywhere', 'everywhere', 'Sign out on all devices'],
    ]) {
      const button = menu.getByRole('button', { name: label, exact: true });
      assert.equal(await button.getAttribute('title'), description);
      assert.deepEqual(await button.evaluate(node => ({
        action: node.form.getAttribute('action'), method: node.form.method,
        scope: node.form.elements.scope.value, csrf: node.form.elements._csrf.value,
        red: getComputedStyle(node.querySelector('svg')).color,
        size: getComputedStyle(node.querySelector('svg')).width,
        decorative: node.querySelector('svg').getAttribute('aria-hidden'),
        fits: node.scrollWidth <= node.clientWidth + 1,
      })), { action: '/logout', method: 'post', scope, csrf: 'test-token', red: 'rgb(211, 52, 52)', size: '20px', decorative: 'true', fits: true });
      await button.evaluate(node => node.form.addEventListener('submit', event => {
        event.preventDefault(); window.__signOutChoice = Object.fromEntries(new FormData(event.target));
      }, { once: true }));
      await button.locator('svg').click();
      assert.deepEqual(await page.evaluate(() => window.__signOutChoice), { _csrf: 'test-token', scope }, 'Clicking the icon must submit the correct choice, just like clicking the label.');
    }
    assert.equal(await menu.evaluate(node => {
      const rect = node.getBoundingClientRect(); return rect.left >= 0 && rect.right <= innerWidth && node.scrollWidth <= node.clientWidth + 1;
    }), true, 'Both sign-out choices must fit the mobile account menu.');
    if (layout === 'observer') {
      assert.equal(await page.locator('.observer-sidebar-signout .sign-out-power').count(), 2);
      assert.equal(await menu.locator('a[href="/account"]').count(), 0, 'Do not give Observers personal-account access.');
    }
    if (process.env.ERC_SIGNOUT_OUTPUT && width !== 320) await menu.screenshot({ path: resolve(process.env.ERC_SIGNOUT_OUTPUT, `sign-out-${layout}-${width}.png`) });
    await page.keyboard.press('Escape');
    assert.equal(await menu.isVisible(), false);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`${layout} sign-out controls ${width}px: both scopes, shared red power icons, native submissions and mobile menu passed.`);
  }
} finally { await browser.close(); }
