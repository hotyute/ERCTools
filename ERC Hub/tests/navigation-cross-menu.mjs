import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync, mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_navigation_cross_menu.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_NAVIGATION_CROSS_MENU_FIXTURE: '1' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  for (const width of [1440, 390]) for (const reducedMotion of ['no-preference', 'reduce']) {
    const page = await browser.newPage({ viewport: { width, height: 950 }, reducedMotion, hasTouch: width === 390 });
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
    await page.evaluate(() => {
      const state = JSON.parse(document.querySelector('[data-site-editor-state]').content.textContent);
      window.__navRequests = [];
      window.__navToasts = [];
      window.__navState = state;
      window.ERCHub.toast = (...args) => window.__navToasts.push(args);
      window.ERCHub.api = async (path, options) => {
        if (path !== '/api/site-editor/navigation') throw new Error(`Unexpected API request: ${path}`);
        window.__navRequests.push(structuredClone(options.body));
        if (window.__navFail) throw new Error('Synthetic save failure');
        if (window.__navHold) await new Promise(resolve => { window.__navRelease = resolve; });
        state.navigation = structuredClone(options.body.orders);
        return { ok: true, data: { navigation: state.navigation, disabled_navigation: [], effective_disabled_navigation: [] } };
      };
      window.__originalNavNodes = new Map([...document.querySelectorAll('[data-site-navigation-item]')].map(item => [item.dataset.navId, item]));
    });
    await page.addScriptTag({ path: process.env.ERC_NAVIGATION_SCRIPT || resolve(root, 'public/assets/site-settings.js') });
    const chip = id => page.locator(`[data-site-navigation-item][data-nav-id="${id}"]`);
    const group = name => page.locator(`[data-site-navigation-group="${name}"]`);
    const order = () => page.evaluate(() => Object.fromEntries([...document.querySelectorAll('[data-site-navigation-group]')].map(group => [group.dataset.siteNavigationGroup,
      [...group.querySelectorAll('[data-site-navigation-item]')].map(item => item.dataset.navId)])));
    const calls = () => page.evaluate(() => window.__navRequests.length);
    const settled = async () => {
      try {
        await page.waitForFunction(() => !document.querySelector('.site-navigation-card').getAnimations({ subtree: true })
          .some(animation => animation.playState === 'running' && animation.effect?.getComputedTiming().iterations !== Infinity), undefined, { timeout: 5000 });
      } catch (error) {
        console.log(await page.evaluate(() => document.querySelector('.site-navigation-card').getAnimations({ subtree: true })
          .filter(animation => animation.playState === 'running').map(animation => ({ name: animation.animationName, timing: animation.effect.getComputedTiming(), target: animation.effect.target.outerHTML.slice(0, 250) }))));
        throw error;
      }
    };
    const saved = async count => {
      await page.waitForFunction(count => window.__navRequests.length === count && window.__navToasts.length >= count, count, { timeout: 5000 });
      await settled();
    };
    const start = async id => {
      const handle = chip(id).locator('[data-site-navigation-drag]');
      await handle.scrollIntoViewIfNeeded();
      await handle.focus();
      await handle.hover();
      await settled();
      const box = await handle.boundingBox();
      await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
      await page.mouse.down();
      await page.mouse.move(box.x + box.width / 2 + 9, box.y + box.height / 2);
    };
    const hoverGroup = async name => {
      const heading = group(name).locator(':scope > header');
      await heading.scrollIntoViewIfNeeded();
      const box = await heading.boundingBox();
      await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2, { steps: 3 });
      await settled();
    };
    const move = async (id, name) => {
      const count = await calls();
      await start(id);
      await hoverGroup(name);
      await page.mouse.up();
      await saved(count + 1);
      assert.equal(await chip(id).evaluate(item => item.closest('[data-site-navigation-group]').dataset.siteNavigationGroup), name, `${id} did not move into ${name}`);
      assert.equal(await page.locator(`[data-site-nav-id="${id}"]`).evaluate(item => item.parentElement.dataset.siteNavList), name, 'Sidebar did not update without refresh.');
    };

    await move('training', 'resources');
    await move('test-centre', 'resources');
    await move('sops', 'resources');
    assert.deepEqual((await order())['training-menu'], [], 'The last item left an empty menu incorrectly.');
    await move('leave', 'training-menu');
    assert.equal(await group('training-menu').locator('[data-site-navigation-count]').innerText(), '1 / 1 visible');
    const customId = await page.evaluate(() => window.__navState.custom_navigation.find(item => item.label === 'Cross-menu policy').id);
    await move(customId, 'main');

    // Insertion must respect the chosen position, not merely append every move.
    let insertCount = await calls();
    await start('leave');
    await chip('training').scrollIntoViewIfNeeded();
    const insertion = await chip('training').boundingBox();
    await page.mouse.move(insertion.x + insertion.width / 4, insertion.y + insertion.height / 2);
    await page.mouse.up(); await saved(insertCount + 1);
    const resourceOrder = (await order()).resources;
    assert.equal(resourceOrder[resourceOrder.indexOf('training') - 1], 'leave', 'A before-item drop appended the link instead.');
    await move('leave', 'training-menu');
    const accepted = await order();

    let count = await calls();
    await start('leave'); await page.mouse.up(); await settled();
    assert.deepEqual(await order(), accepted, 'Dragging within the original placeholder changed the order.');
    assert.equal(await calls(), count, 'An unchanged drop saved unnecessarily.');
    await start('leave'); await hoverGroup('tools');
    await page.keyboard.press('Escape'); await page.mouse.up(); await settled();
    assert.deepEqual(await order(), accepted, 'Escape failed to restore both menus.');
    assert.equal(await calls(), count, 'Escape saved a cancelled move.');
    await start('leave'); await hoverGroup('tools');
    await page.mouse.move(4, 100); await page.mouse.up(); await settled();
    assert.deepEqual(await order(), accepted, 'Dropping outside the editor retained an accidental move.');
    assert.equal(await calls(), count);
    await page.evaluate(() => { window.__navFail = true; });
    await start('leave'); await hoverGroup('tools'); await page.mouse.up();
    await saved(count + 1);
    assert.deepEqual(await order(), accepted, 'Failed save did not restore source and destination.');
    assert.equal(await group('training-menu').locator('[data-site-navigation-count]').innerText(), '1 / 1 visible');
    assert.equal(await page.evaluate(() => window.__navToasts.at(-1)[0]), 'Navigation order not saved');
    await page.evaluate(() => { window.__navFail = false; });

    count = await calls();
    for (const id of ['resources', 'tools-workplace']) {
      const snapshot = await order();
      await start(id); await hoverGroup('training-menu'); await page.mouse.up(); await settled();
      assert.deepEqual(await order(), snapshot, 'A protected menu container or heading moved into another menu.');
      assert.equal(await calls(), count);
    }
    const grip = chip('leave').locator('[data-site-navigation-drag]');
    await grip.focus(); await grip.press('Alt+ArrowDown'); await saved(count + 1);
    assert.equal(await chip('leave').evaluate(item => item.closest('[data-site-navigation-group]').dataset.siteNavigationGroup), 'tools');
    assert.equal(await grip.evaluate(node => node === document.activeElement), true, 'Cross-menu keyboard move lost focus.');
    await grip.press('ArrowLeft'); await saved(count + 2);
    const toolOrder = (await order()).tools;
    assert.equal(toolOrder.at(-2), 'leave', 'Within-menu keyboard reordering regressed.');

    // A pending save must not accept a second move over its rollback snapshot.
    await page.evaluate(() => { window.__navHold = true; });
    await grip.press('Alt+ArrowUp');
    await page.waitForFunction(() => typeof window.__navRelease === 'function');
    const pending = await order();
    await chip('leave').locator('[data-site-navigation-drag]').press('Alt+ArrowUp');
    assert.deepEqual(await order(), pending);
    await page.evaluate(() => { window.__navHold = false; window.__navRelease(); });
    await saved(count + 3);

    if (width === 390) {
      // Real browser touch events exercise pointer capture and cancellation.
      await chip('leave').scrollIntoViewIfNeeded(); await settled();
      const from = await chip('leave').locator('[data-site-navigation-drag]').boundingBox();
      const to = await group('resources').locator(':scope > header').boundingBox();
      const session = await page.context().newCDPSession(page);
      const snapshot = await order();
      await session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: from.x + 10, y: from.y + from.height / 2 }] });
      await session.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: to.x + 30, y: to.y + 12 }] });
      assert.equal(await chip('leave').evaluate(item => item.closest('[data-site-navigation-group]').dataset.siteNavigationGroup), 'resources', 'Touch did not move the link before cancellation.');
      await session.send('Input.dispatchTouchEvent', { type: 'touchCancel', touchPoints: [] });
      await settled();
      assert.deepEqual(await order(), snapshot, 'Touch cancellation failed to restore both lists.');
      const retryFrom = await chip('leave').locator('[data-site-navigation-drag]').boundingBox();
      await session.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [{ x: retryFrom.x + 10, y: retryFrom.y + retryFrom.height / 2 }] });
      await session.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ x: to.x + 30, y: to.y + 12 }] });
      await session.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
      await saved(count + 4);
      assert.equal((await order()).resources.at(-1), 'leave', 'A touch drop did not save the new menu.');
      await session.detach();

      // Edge scrolling must reach menus below the viewport without releasing.
      await page.setViewportSize({ width, height: 600 });
      await start('leave');
      await page.mouse.move(width / 2, 595, { steps: 4 });
      await page.waitForFunction(() => document.querySelector('[data-site-navigation-group="admin"] > header').getBoundingClientRect().top < 450, undefined, { timeout: 5000 });
      await hoverGroup('admin'); await page.mouse.up(); await saved(count + 5);
      assert.equal((await order()).admin.at(-1), 'leave', 'Automatic scrolling did not allow the cross-menu drop.');
      await page.setViewportSize({ width, height: 950 });
    }
    assert.equal(await page.locator('.site-navigation-drag-ghost,.is-drop-zone,.is-drop-active,.is-dragging').count(), 0, 'Drag styling was not cleaned up.');
    assert.equal(await page.evaluate(() => [...window.__originalNavNodes].every(([id, node]) => document.querySelector(`[data-nav-id="${id}"]`) === node)), true, 'Moving menus replaced nodes or lost their edit controls.');
    assert.deepEqual(errors, []);
    if (process.env.ERC_NAVIGATION_OUTPUT) {
      mkdirSync(process.env.ERC_NAVIGATION_OUTPUT, { recursive: true });
      await group('resources').scrollIntoViewIfNeeded();
      await page.screenshot({ path: resolve(process.env.ERC_NAVIGATION_OUTPUT, `cross-menu-${width}-${reducedMotion}.png`), animations: 'disabled' });
    }
    console.log(`Cross-menu navigation ${width}px (${reducedMotion}): empty menus, custom/main links, immediate sidebar updates, cancellation, rollback, protected containers, keyboard, node identity${width === 390 ? ', touch and edge scrolling' : ''} passed.`);
    await page.close();
  }
} finally {
  await browser.close();
}
