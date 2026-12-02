import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const html = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_admin_permissions.php')], {
  encoding: 'utf8', env: { ...process.env, SITE_ADMIN_POWERS_FIXTURE: '1' },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(html);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    window.__powerWrites = [];
    window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path, options) => {
      window.__powerWrites.push({ path, body: options.body }); return { ok: true };
    } };
    // Keep the local fixture on screen after the production success callback.
    const schedule = window.setTimeout;
    window.setTimeout = (callback, delay, ...args) => delay === 450 ? 0 : schedule(callback, delay, ...args);
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/admin.js') });
  const dialog = page.locator('[data-power-dialog]');
  const siteGrant = dialog.locator('[data-power-choice][value="site_admin"]');
  await page.locator('[data-edit-power][data-power-type="user"][data-power-id="1"]').click();
  assert.equal(await siteGrant.isEnabled(), true, 'An Administrator must be able to receive the individual grant.');
  assert.equal(await siteGrant.isChecked(), false, 'Site Admin must not be automatically checked for Administrators.');
  assert.equal(await dialog.locator('[data-power-choice]:not([value="site_admin"]):enabled').count(), 0, 'Other Administrator powers must remain locked.');
  await siteGrant.check();
  await dialog.locator('[type="submit"]').click();
  await page.waitForFunction(() => window.__powerWrites.length === 1);
  assert.deepEqual(await page.evaluate(() => window.__powerWrites[0]), {
    path: '/api/admin/permissions/users/1', body: { capabilities: ['site_admin'] },
  });
  await dialog.locator('.dialog-close').click();
  await page.locator('[data-edit-power][data-power-type="user"][data-power-id="2"]').click();
  assert.equal(await siteGrant.isChecked(), true, 'An existing grant must appear checked.');
  await siteGrant.uncheck();
  await dialog.locator('[type="submit"]').click();
  await page.waitForFunction(() => window.__powerWrites.length === 2);
  assert.deepEqual(await page.evaluate(() => window.__powerWrites[1]), {
    path: '/api/admin/permissions/users/2', body: { capabilities: [] },
  });
  await dialog.locator('.dialog-close').click();
  await page.locator('[data-edit-power][data-power-type="position"][data-power-id="Manager"]').click();
  assert.equal(await siteGrant.isDisabled(), true, 'Positions must not grant Site Administrator to a whole role.');
  assert.equal(await siteGrant.isChecked(), false);
  assert.match(await siteGrant.locator('..').textContent(), /Individual accounts only/);
  const calendar = dialog.getByRole('combobox', { name: 'Event Calendar', exact: true });
  assert.deepEqual(await calendar.locator('option').allTextContents(), ['Default', 'Off', 'Read', 'Write', 'Manage']);
  await calendar.selectOption('write_event_calendar');
  await dialog.getByRole('combobox', { name: 'Call Log', exact: true }).selectOption('off_call_log');
  await dialog.locator('[type="submit"]').click();
  await page.waitForFunction(() => window.__powerWrites.length === 3);
  assert.deepEqual(await page.evaluate(() => window.__powerWrites[2]), {
    path: '/api/admin/permissions/position', body: { position: 'Manager', capabilities: ['write_event_calendar', 'off_call_log'] },
  });
  assert.equal(await page.locator('[data-edit-power][data-power-type="user"][data-power-id="5"]').count(), 0, 'Observer accounts must remain protected.');
  assert.deepEqual(errors, []);
  console.log('Site Admin Powers browser: individual Administrator grant/revoke, protected existing powers and position/Observer restrictions passed.');
} finally {
  await browser.close();
}
