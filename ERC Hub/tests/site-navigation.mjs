import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_SITE_NAVIGATION_FIXTURE: '1' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  for (const reducedMotion of ['no-preference', 'reduce']) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, reducedMotion });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent(markup);
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      const state = JSON.parse(document.querySelector('[data-site-editor-state]').content.textContent);
      window.__requests = [];
      window.__toasts = [];
      window.__confirmations = [];
      window.__acceptDelete = false;
      window.__failDelete = false;
      window.ERCHub = {
        confirm: async options => {
          window.__confirmations.push(options);
          return window.__acceptDelete;
        },
        toast: (...args) => window.__toasts.push(args),
        api: async (path, options) => {
          window.__requests.push({ path, options });
          if (window.__failDelete) throw new Error('Test save failure');
          const id = path.match(/menu\/([^/]+)\/delete$/)[1];
          state.navigation = Object.fromEntries(Object.entries(state.navigation).map(([group, items]) => [group, items.filter(item => item !== id)]));
          return { ok: true, data: { ...state, disabled_navigation: [], effective_disabled_navigation: [] } };
        },
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/site-settings.js') });

    const first = page.locator('[data-site-navigation-item][data-nav-id="admin-training-heading"]');
    await first.locator('[data-site-navigation-drag]').focus();
    await first.hover();
    await first.locator('[data-site-navigation-delete]').click();
    assert.equal(await first.count(), 1, 'Cancelled deletion removed the heading.');
    assert.equal(await page.evaluate(() => window.__requests.length), 0);

    await page.evaluate(() => { window.__acceptDelete = true; window.__failDelete = true; });
    await first.locator('[data-site-navigation-delete]').click();
    await page.waitForFunction(() => window.__toasts.some(toast => toast[0] === 'Menu item not deleted'));
    assert.equal(await first.locator('[data-site-navigation-delete]').isEnabled(), true, 'Failed deletion left its controls disabled.');
    assert.equal(await first.locator('[data-site-navigation-toggle]').isEnabled(), true);
    await page.evaluate(() => { window.__failDelete = false; });

    for (const id of ['admin-training-heading', 'admin-accounts-heading', 'admin-site-heading', 'admin-tests-heading', 'admin-leave-heading', 'admin-playground-heading', 'tools-workplace', 'tools-people', 'logs-ag-workplace']) {
      // Let the previous deletion's group/layout animation settle before hover.
      await page.mouse.move(0, 0);
      await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
      await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState !== 'running'
        || animation.effect?.getComputedTiming().iterations === Infinity));
      const item = page.locator(`[data-site-navigation-item][data-nav-id="${id}"]`);
      // Focus also reveals the controls, keeping wrapping chips stable on scroll.
      await item.locator('[data-site-navigation-drag]').focus();
      await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState !== 'running'
        || animation.effect?.getComputedTiming().iterations === Infinity));
      await item.hover();
      await item.locator('[data-site-navigation-delete]').click();
      await page.waitForFunction(id => !document.querySelector(`[data-site-navigation-item][data-nav-id="${id}"]`), id);
      assert.equal(await page.locator(`[data-site-nav-id="${id}"]`).count(), 0, 'Deleted heading remained in the sidebar.');
    }
    assert.equal(await page.locator('[data-site-nav-id="admin-training"]').count(), 1, 'Reading List link was deleted with its heading.');
    assert.equal(await page.locator('[data-site-nav-id="training"] [data-site-edit-key]').innerText(), 'Reading List');
    assert.equal(await page.locator('[data-site-nav-id="admin-training"] [data-site-edit-key]').innerText(), 'Reading List');
    assert.match(await page.evaluate(() => window.__confirmations[0].message), /menu links will remain/);
    assert.deepEqual(errors, []);
    console.log(`Old section-heading delete controls, cancel, retry and animation checks passed (${reducedMotion}).`);
    await page.close();
  }
} finally {
  await browser.close();
}
