import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (activePage) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_TRAINING_MENU_FIXTURE: '1', ERC_TRAINING_ACTIVE_PAGE: activePage },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  for (const reducedMotion of ['no-preference', 'reduce']) {
    for (const activePage of ['training-menu', 'tests', 'training', 'sops']) {
      const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, reducedMotion });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.setContent(fixture(activePage));
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      await page.evaluate(() => {
        document.body.dataset.notificationsLive = '0';
        document.body.dataset.sessionIdleMinutes = '0';
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.addScriptTag({ path: resolve(root, 'public/assets/site-editor.js') });

      const training = page.locator('[data-site-nav-id="training-menu"]');
      const toggle = training.locator('[data-nav-submenu-toggle]');
      const submenu = page.locator('#training-submenu');
      assert.equal(await training.locator('.nav-menu-row > a').getAttribute('href'), '/training');
      assert.deepEqual(await submenu.locator(':scope > a[data-site-nav-id]').evaluateAll(items => items.map(item => [item.dataset.siteNavId, item.getAttribute('href')])), [
        ['test-centre', '/tests'], ['training', '/resources/training'], ['sops', '/training/sops'],
      ]);
      assert.equal(await page.locator('#resources-submenu [data-site-nav-id="test-centre"], #resources-submenu [data-site-nav-id="training"]').count(), 0);
      assert.equal(await training.getAttribute('data-nav-pinned'), 'true');
      assert.equal(await page.locator('[data-site-nav-id="resources"]').getAttribute('data-nav-pinned'), 'false');
      if (activePage !== 'training-menu') {
        const id = activePage === 'tests' ? 'test-centre' : activePage;
        assert.equal(await submenu.locator(`a[data-site-nav-id="${id}"]`).getAttribute('class'), 'active');
      }

      for (const width of [1280, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        if (width <= 900) assert.equal(await toggle.getAttribute('aria-expanded'), 'false', 'Compact navigation should start collapsed.');
        if (await submenu.isVisible()) await toggle.click();
        await toggle.click();
        await page.waitForFunction(() => document.querySelector('#training-submenu').hidden === false);
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
        assert.equal(await submenu.locator('a[data-site-nav-id="test-centre"]').isVisible(), true);
        assert.equal(await submenu.locator('a[data-site-nav-id="training"]').isVisible(), true);
        assert.equal(await submenu.locator('a[data-site-nav-id="sops"]').isVisible(), true);
        const bounds = await submenu.boundingBox();
        assert.ok(bounds.x >= 0 && bounds.x + bounds.width <= width + 1, `Training submenu overflows at ${width}px: ${JSON.stringify(bounds)}`);
        assert.ok(bounds.y >= 0 && bounds.y + bounds.height <= 901, 'Training submenu overflows vertically.');
        assert.equal(await submenu.evaluate(node => node.parentElement === document.body), width <= 900, 'The shared mobile submenu was not used.');
        await page.keyboard.press('Escape');
        assert.equal(await toggle.getAttribute('aria-expanded'), 'false');
        assert.equal(await toggle.evaluate(node => node === document.activeElement), true, 'Escape did not return focus to the Training toggle.');
      }

      await page.setViewportSize({ width: 1280, height: 900 });
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await page.locator('[data-site-nav-id="resources"] [data-nav-submenu-toggle]').click();
      assert.equal(await submenu.isVisible(), false, 'Opening Resources did not collapse Training.');
      await toggle.click();
      assert.equal(await page.locator('#resources-submenu').isVisible(), false, 'Opening Training did not collapse Resources.');
      assert.equal(await submenu.isVisible(), true);
      if (activePage === 'training-menu') {
        await page.locator('[data-site-editor-toggle]').click();
        await page.getByRole('button', { name: 'Add a menu item', exact: true }).click();
        const menuDialog = page.locator('dialog.site-menu-dialog');
        assert.equal(await menuDialog.locator('select[name="list"] option[value="training-menu"]').textContent(), 'Training submenu');
        await menuDialog.locator('select[name="list"]').selectOption('training-menu');
        assert.equal(await menuDialog.locator('select[name="list"]').inputValue(), 'training-menu');
        await page.keyboard.press('Escape');
      }
      assert.deepEqual(errors, []);
      console.log(`Training root, child links, active state, keyboard and responsive menu checks passed (${activePage}, ${reducedMotion}).`);
      await page.close();
    }
  }
} finally {
  await browser.close();
}
