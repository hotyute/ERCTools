import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_navigation_dividers.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_NAVIGATION_DIVIDER_FIXTURE: '1' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  for (const reducedMotion of ['no-preference', 'reduce']) {
    for (const width of [1280, 390]) {
      const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.setContent(markup);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      await page.evaluate(() => {
        document.body.dataset.notificationsLive = '0';
        document.body.dataset.sessionIdleMinutes = '0';
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.addScriptTag({ path: resolve(root, 'public/assets/site-editor.js') });
      const ids = await page.evaluate(() => {
        const state = JSON.parse(document.querySelector('[data-site-editor-state]').content.textContent);
        window.__dividerRequests = [];
        window.__dividerToasts = [];
        window.__failDividerSave = false;
        window.ERCHub.api = async (path, options) => {
          window.__dividerRequests.push({ path, options });
          if (window.__failDividerSave) throw new Error('Test save failure');
          if (path === '/api/site-editor/menu') throw new Error('Creation intercepted for test');
          if (path === '/api/site-editor/content') return { ok: true, data: { value: options.body.value } };
          const id = path.match(/menu\/([^/]+)\/break-mode$/)[1];
          const item = state.custom_navigation.find(item => item.id === id);
          item.ends_section = options.body.ends_section;
          return { ok: true, data: { item, disabled_navigation: [], effective_disabled_navigation: [] } };
        };
        window.ERCHub.toast = (...args) => window.__dividerToasts.push(args);
        return {
          heading: state.custom_navigation.find(item => item.label === 'WORKSPACE').id,
          visual: state.custom_navigation.find(item => item.kind === 'break' && item.ends_section === false).id,
          boundary: state.custom_navigation.find(item => item.label === 'Outside section').id,
        };
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/site-settings.js') });
      const sidebarHeading = page.locator(`[data-site-nav-id="${ids.heading}"]`);
      const visual = page.locator(`[data-site-nav-id="${ids.visual}"]`);
      const boundary = page.locator(`[data-site-nav-id="${ids.boundary}"]`);
      const chip = page.locator(`[data-site-navigation-item][data-nav-id="${ids.visual}"]`);
      const mode = chip.locator('[data-site-navigation-break-mode]');
      assert.equal(await chip.locator('[data-site-navigation-label]').isVisible(), false, 'An unnamed divider still shows a fallback text label.');
      assert.equal(await chip.locator('[data-site-navigation-divider-icon]').isVisible(), true);
      assert.equal(await mode.getAttribute('aria-label'), 'End preceding section for Divider');
      assert.match(await mode.getAttribute('title'), /^Inside section/);
      assert.ok(await chip.evaluate(element => element.getBoundingClientRect().width) <= 128, 'The unnamed divider chip is still too wide.');
      assert.ok(await mode.locator('[data-site-divider-mode-label]').evaluate(element => element.getBoundingClientRect().width) <= 1, 'The mode description is visible rather than screen-reader-only.');
      const namedChip = page.locator(`[data-site-navigation-item][data-nav-id="${ids.boundary}"]`);
      assert.equal(await namedChip.locator('[data-site-navigation-label]').innerText(), 'Outside section', 'Named dividers lost their names.');
      assert.equal(await namedChip.locator('[data-site-navigation-divider-icon]').isVisible(), false);
      const openResources = async () => {
        const toggle = page.getByRole('button', { name: 'Toggle Resources submenu', exact: true });
        if (await toggle.getAttribute('aria-expanded') !== 'true') await toggle.click();
      };
      const saveMode = async () => {
        await mode.click();
        await page.waitForFunction(id => document.querySelector(`[data-site-navigation-item][data-nav-id="${id}"]`).dataset.savingDivider !== 'true', ids.visual);
      };

      await openResources();
      assert.equal(await sidebarHeading.locator('[data-nav-section-toggle]').getAttribute('aria-expanded'), 'false');
      assert.equal(await visual.isVisible(), false, 'An inside-section divider escaped its collapsed section.');
      assert.equal(await page.locator('[data-site-nav-id="leave"]').isVisible(), false);
      assert.equal(await boundary.isVisible(), true, 'An ending divider was hidden by the preceding section.');
      assert.equal(await page.locator('[data-site-nav-id="school-reports"]').isVisible(), true);
      assert.equal(await visual.locator('[data-nav-section-toggle]').count(), 0, 'A visual divider became a collapsible heading.');
      await page.locator('[data-site-editor-toggle]').click();
      await openResources();
      assert.equal(await visual.isVisible(), true, 'An inside-section divider cannot be reached in site edit mode.');
      await page.locator('[data-site-editor-toggle]').click();
      await openResources();
      assert.equal(await visual.isVisible(), false, 'Leaving edit mode did not restore the collapsed divider.');
      await sidebarHeading.locator('[data-nav-section-toggle]').click();
      assert.equal(await visual.isVisible(), true);
      assert.equal(await page.locator('[data-site-nav-id="leave"]').isVisible(), true);

      await saveMode();
      assert.equal(await mode.getAttribute('aria-pressed'), 'true');
      assert.equal((await mode.textContent()).trim(), 'Ends section');
      assert.match(await mode.getAttribute('title'), /^Ends section/);
      assert.equal(await mode.locator('[data-divider-ends-symbol]').evaluate(element => getComputedStyle(element).display === 'none'), false);
      assert.equal(await mode.locator('[data-divider-inside-symbol]').evaluate(element => getComputedStyle(element).display), 'none');
      await openResources();
      await sidebarHeading.locator('[data-nav-section-toggle]').click();
      assert.equal(await visual.isVisible(), true, 'A changed section boundary stayed inside the collapsed section.');
      assert.equal(await page.locator('[data-site-nav-id="leave"]').isVisible(), true);

      await saveMode();
      assert.equal(await mode.getAttribute('aria-pressed'), 'false');
      assert.equal((await mode.textContent()).trim(), 'Inside section');
      assert.equal(await mode.locator('[data-divider-inside-symbol]').evaluate(element => getComputedStyle(element).display === 'none'), false);
      assert.equal(await mode.locator('[data-divider-ends-symbol]').evaluate(element => getComputedStyle(element).display), 'none');
      await openResources();
      assert.equal(await visual.isVisible(), false);
      assert.equal(await page.locator('[data-site-nav-id="leave"]').isVisible(), false, 'Changing back did not restore section membership.');
      await page.evaluate(() => { window.__failDividerSave = true; });
      await saveMode();
      assert.equal(await mode.getAttribute('aria-pressed'), 'false', 'A failed save altered the divider.');
      assert.equal(await mode.isEnabled(), true, 'A failed save left the mode control disabled.');
      assert.equal(await page.evaluate(() => window.__dividerToasts.at(-1)[0]), 'Divider not updated');
      await page.evaluate(() => { window.__failDividerSave = false; });

      for (const endsSection of [true, false]) {
        await page.evaluate(({ id, endsSection }) => {
          const channel = new BroadcastChannel('erc-hub-site-editor-v1');
          channel.postMessage({ type: 'navigation-divider', id, ends_section: endsSection,
            disabled_navigation: [], effective_disabled_navigation: [] });
          channel.close();
        }, { id: ids.visual, endsSection });
        await page.waitForFunction(({ id, endsSection }) => document.querySelector(`[data-nav-id="${id}"] [data-site-navigation-break-mode]`)
          ?.getAttribute('aria-pressed') === String(endsSection), { id: ids.visual, endsSection });
        await openResources();
        assert.equal(await visual.isVisible(), endsSection, 'A divider mode from another settings tab did not update the sidebar.');
        assert.equal(await page.locator('[data-site-nav-id="leave"]').isVisible(), endsSection);
      }

      for (const name of ['Team divider', '']) {
        await chip.locator('[data-site-navigation-drag]').focus();
        await chip.locator('[data-site-navigation-pencil]').click();
        await chip.locator('[data-site-navigation-text]').click();
        const rename = chip.locator('[data-site-navigation-rename]');
        assert.equal(await rename.locator('input').getAttribute('required'), null);
        await rename.locator('input').fill(name);
        await page.mouse.move(0, 0);
        await rename.locator('[type="submit"]').focus();
        await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState !== 'running'
          || animation.effect?.getComputedTiming().iterations === Infinity));
        await rename.locator('[type="submit"]').click();
        await page.waitForFunction(({ id, name }) => document.querySelector(`[data-site-navigation-item][data-nav-id="${id}"]`).dataset.navRawLabel === name, { id: ids.visual, name });
        assert.equal(await chip.locator('[data-site-navigation-divider-icon]').isVisible(), !name);
        assert.equal(await chip.locator('[data-site-navigation-label]').isVisible(), Boolean(name));
        assert.equal(await mode.getAttribute('aria-label'), `End preceding section for ${name || 'Divider'}`);
      }

      // Leave the hover-revealed chip controls before moving to the footer.
      await page.mouse.move(0, 0);
      await page.locator('[data-add-site-heading]').focus();
      await page.waitForFunction(() => document.getAnimations().every(animation => animation.playState !== 'running'
        || animation.effect?.getComputedTiming().iterations === Infinity));
      await page.locator('[data-add-site-heading]').click();
      const form = page.locator('[data-site-settings-menu-form]');
      await form.locator('[name="break"]').check();
      assert.equal(await form.locator('[name="ends_section"]').isChecked(), true, 'New dividers no longer default to the old break behaviour.');
      assert.equal(await form.locator('[name="label"]').getAttribute('required'), null, 'A divider name is no longer optional.');
      await form.locator('[name="ends_section"]').uncheck();
      assert.match(await page.locator('[data-site-menu-description]').innerText(), /without ending/);
      await form.locator('[name="list"]').selectOption('resources');
      await form.locator('[type="submit"]').click();
      await page.waitForFunction(() => window.__dividerRequests.some(request => request.path === '/api/site-editor/menu'));
      const creation = await page.evaluate(() => window.__dividerRequests.find(request => request.path === '/api/site-editor/menu').options.body);
      assert.equal(creation.break, true);
      assert.equal(creation.ends_section, false, 'An unchecked creation flag was dropped from the request.');
      assert.equal(creation.label, '');
      assert.deepEqual(errors, []);
      console.log(`Divider collapse, inline mode edits, retry, creation flags and responsive controls passed (${width}px, ${reducedMotion}).`);
      await page.close();
    }
  }
} finally {
  await browser.close();
}
