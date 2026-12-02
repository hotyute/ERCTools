import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const host = 'https://icon-picker.test';
const mime = { css: 'text/css', js: 'text/javascript', svg: 'image/svg+xml', png: 'image/png' };

function render(view, items) {
  return execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
    encoding: 'utf8',
    env: { ...process.env, ERC_ICON_PICKER_FIXTURE: view, ERC_ICON_PICKER_ITEMS: JSON.stringify(items) },
  }).replace('data-notifications-live="1"', 'data-notifications-live="0"')
    .replace('data-session-idle-minutes="10"', 'data-session-idle-minutes="0"');
}

try {
  for (const [width, height] of [[1440, 900], [390, 812], [320, 490]]) {
    const page = await browser.newPage({ viewport: { width, height }, hasTouch: width <= 390, reducedMotion: 'reduce' });
    page.setDefaultTimeout(8000);
    const errors = [];
    const submitted = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(host + '/**', async (route) => {
      const path = new URL(route.request().url()).pathname;
      if (/^\/assets\/[a-z0-9._-]+$/i.test(path)) {
        try {
          const body = await readFile(resolve(root, 'public', path.slice(1)));
          return route.fulfill({ body, contentType: mime[path.split('.').at(-1)] });
        } catch { return route.fulfill({ status: 404 }); }
      }
      if (path === '/api/site-editor/menu') {
        assert.equal(route.request().method(), 'POST');
        submitted.push(route.request().postDataJSON());
        return route.fulfill({ json: { ok: true } });
      }
      return route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: render(path === '/resources' ? 'resources' : 'settings', submitted),
      });
    });

    await page.goto(host + '/admin/site-settings');
    const menu = page.locator('[data-site-settings-menu-dialog]');
    const trigger = menu.locator('.hub-icon-picker-trigger');
    const picker = page.getByRole('dialog', { name: 'Choose an icon' });
    const search = picker.getByRole('searchbox', { name: 'Search icons' });
    const showMenu = () => page.locator('[data-add-site-menu]').click();
    await showMenu();
    await menu.getByRole('button', { name: 'Icon Link', exact: true }).click();
    await picker.waitFor();
    const bounds = await picker.boundingBox();
    assert.ok(bounds.x >= 0 && bounds.y >= 0 && bounds.x + bounds.width <= width + 1 && bounds.y + bounds.height <= height + 1);
    assert.ok(await picker.locator('[data-icon-name]:visible').count() >= 100);
    await page.waitForFunction(() => document.querySelector('[data-icon-name="link"] svg')?.getBBox().width > 0);
    if (process.env.ERC_ICON_PICKER_OUTPUT) {
      await page.screenshot({ path: resolve(process.env.ERC_ICON_PICKER_OUTPUT, `picker-${width}.png`) });
    }

    const sources = picker.getByRole('group', { name: 'Icon source' });
    const custom = picker.getByRole('region', { name: 'Custom', exact: true });
    const phosphor = picker.getByRole('region', { name: 'Phosphor', exact: true });
    const envelope = custom.getByRole('button', { name: 'Envelope', exact: true });
    const coach = custom.getByRole('button', { name: 'Coach', exact: true });
    await sources.getByRole('button', { name: 'Custom', exact: true }).click();
    assert.equal(await envelope.isVisible(), true);
    assert.equal(await coach.isVisible(), true);
    assert.equal(await picker.locator('[data-icon-name]:visible').count(), 2);
    await page.waitForFunction(() => document.querySelector('[data-icon-name="custom-envelope"] svg')?.getBBox().width > 0);
    await page.waitForFunction(() => document.querySelector('[data-icon-name="custom-coach"] svg')?.getBBox().width > 0);
    if (process.env.ERC_ICON_PICKER_OUTPUT) {
      await page.screenshot({ path: resolve(process.env.ERC_ICON_PICKER_OUTPUT, `custom-${width}.png`) });
    }
    await sources.getByRole('button', { name: 'Phosphor', exact: true }).click();
    assert.equal(await custom.isVisible(), false);
    assert.equal(await phosphor.locator('[data-icon-name]:visible').count(), 124);
    await sources.getByRole('button', { name: 'All icons', exact: true }).click();

    await search.fill('nothing found test');
    assert.equal(await picker.getByText('No icons match your search.').isVisible(), true);
    await search.fill('Policies');
    await search.press('ArrowDown');
    assert.equal(await page.evaluate(() => document.activeElement.dataset.iconName), 'file-text');
    await page.keyboard.press('ArrowRight');
    assert.equal(await page.evaluate(() => document.activeElement.dataset.iconName), 'book-open-text');
    await page.keyboard.press('Escape');
    await picker.waitFor({ state: 'hidden' });
    assert.equal(await menu.isVisible(), true, 'Escape must close just the picker.');
    await page.waitForFunction(() => document.activeElement.matches('.hub-icon-picker-trigger'));
    assert.equal(await menu.locator('[name="icon_name"]').inputValue(), 'link', 'Closing the picker must preserve the earlier icon.');

    await trigger.click();
    await search.fill('globe');
    await picker.getByRole('button', { name: 'Globe', exact: true }).click();
    await picker.waitFor({ state: 'hidden' });
    assert.equal(await menu.locator('[name="icon_name"]').inputValue(), 'globe-hemisphere-west');
    assert.equal(await trigger.locator('[data-hub-icon="globe-hemisphere-west"]').count(), 1);
    assert.equal(submitted.length, 0);
    await menu.getByRole('button', { name: 'Cancel', exact: true }).click();
    await showMenu();
    await menu.getByRole('button', { name: 'Icon Link', exact: true }).waitFor();

    await menu.locator('[name="label"]').fill('Coach travel');
    await menu.locator('[name="url"]').fill('/tools/sentryp/trip-data');
    await menu.locator('[name="list"]').selectOption('resources');
    await trigger.click();
    await search.fill('envelope');
    assert.equal(await envelope.isVisible(), true, 'Searching all icons should find the custom envelope.');
    await search.fill('motorcoach');
    assert.equal(await coach.isVisible(), true, 'Searching by vehicle type should find the custom coach.');
    assert.equal(await envelope.isVisible(), false);
    await coach.click();
    await menu.getByRole('button', { name: 'Icon Coach', exact: true }).waitFor();
    await Promise.all([page.waitForEvent('load'), menu.getByRole('button', { name: 'Add Menu Link', exact: true }).click()]);
    assert.equal(submitted[0]?.icon_name, 'custom-coach');
    assert.equal(submitted[0]?.list, 'resources');

    await page.locator('[data-add-site-heading]').click();
    assert.equal(await trigger.isVisible(), false);
    assert.equal(await menu.locator('[name="icon_name"]').isDisabled(), true);
    await menu.getByRole('button', { name: 'Cancel', exact: true }).click();
    await page.goto(host + '/resources');
    const card = page.locator('.navigation-module-card').filter({ hasText: 'Coach travel' });
    assert.equal(await card.locator('.large-tool-icon [data-hub-icon="custom-coach"]').count(), 1);
    assert.equal(await page.locator('[data-site-nav-custom] [data-hub-icon="custom-coach"]').count(), 1);

    await page.locator('[data-site-editor-toggle]').click();
    await page.getByRole('button', { name: 'Add a menu item' }).click();
    const interactive = page.locator('.site-menu-dialog');
    await interactive.locator('[name="label"]').fill('Places');
    await interactive.locator('[name="url"]').fill('/tools/countries');
    await interactive.locator('.hub-icon-picker-trigger').click();
    await search.fill('map pin');
    assert.equal(await picker.locator('[data-site-editor-dialog-toggle]').count(), 0);
    await picker.getByRole('button', { name: 'Map pin', exact: true }).click();
    await Promise.all([page.waitForEvent('load'), interactive.getByRole('button', { name: 'Add menu', exact: true }).click()]);
    assert.equal(submitted[1]?.icon_name, 'map-pin-line');
    assert.equal(await page.locator('[data-site-nav-custom] [data-hub-icon="map-pin-line"]').count(), 1);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Icon picker ${width}px passed for search, keyboard use, cancel, reset, save, placement and both menu entry points.`);
  }
} finally {
  await browser.close();
}
