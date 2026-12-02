import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync, mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const php = 'D:/Tools/php-8.5.11/php.exe';
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const markup = execFileSync(php, [resolve(root, 'tests/observer_account_controls_fixture.php')], { encoding: 'utf8' });
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  const page = await browser.newPage({ viewport: { width: 1280, height: 800 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(`<!doctype html><html><body>${markup}</body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    const initial = JSON.parse(document.querySelector('[data-account-creator-state]').content.textContent);
    window.ERCHub = {
      api: async (path, options) => {
        window.__accountPath = path;
        window.__accountPayload = options.body;
        return { ok: true, data: initial };
      },
      toast: () => {},
      confirm: async () => true,
      formatRelative: () => 'Now',
      applyAvatar: (node) => node,
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/account-creator.js') });

  const form = page.locator('[data-account-form]');
  const actions = page.locator('[data-observer-message-actions]');
  assert.equal(await actions.isHidden(), true, 'Messaging choices should start hidden.');
  await form.locator('select[name="position"]').selectOption('Observer');
  const messages = form.locator('[data-observer-module="messages"]');
  await messages.selectOption('view');
  assert.equal(await actions.isHidden(), true, 'View must not expose messaging write permissions.');
  await messages.selectOption('write');
  assert.equal(await actions.isVisible(), true, 'Messaging choices did not reveal when the module was enabled.');

  const start = actions.locator('input[value="start"]');
  const send = actions.locator('input[value="send"]');
  const edit = actions.locator('input[value="edit"]');
  const remove = actions.locator('input[value="delete"]');
  assert.equal(await start.isChecked(), true, 'Write should initially enable starting and sending messages.');
  await start.check();
  assert.equal(await send.isChecked(), true, 'Starting conversations should enable Send/Reply.');
  await send.uncheck();
  assert.equal(await start.isChecked(), false, 'Removing Send/Reply should remove Start.');
  await edit.check();
  await remove.check();
  await form.locator('[data-observer-module="call_log"]').selectOption('write');
  await form.locator('[data-observer-module="countries"]').selectOption('view');
  assert.equal(await form.locator('[data-observer-module="overview"] option[value="write"]').count(), 0, 'An information-only module should not promise writing.');

  await form.locator('select[name="position"]').selectOption('ERC');
  await actions.waitFor({ state: 'hidden' });
  assert.equal(await actions.isHidden(), true, 'Messaging choices remained visible for a non-Observer.');
  assert.equal(await edit.isChecked(), false, 'Hidden messaging grants were not cleared.');
  await form.locator('select[name="position"]').selectOption('Observer');
  assert.equal(await actions.isVisible(), true);
  await edit.check();
  await remove.check();

  await form.locator('input[name="username"]').fill('observer.test');
  await form.locator('input[name="display_name"]').fill('Observer Test');
  await form.locator('input[name="password"]').fill('TestingPass123!');
  await form.locator('input[name="password_confirmation"]').fill('TestingPass123!');
  await form.locator('[data-account-submit]').click();
  await page.waitForFunction(() => Boolean(window.__accountPayload));
  const payload = await page.evaluate(() => window.__accountPayload);
  assert.deepEqual(payload.observer_modules, ['messages', 'countries', 'call_log']);
  assert.deepEqual(payload.observer_write_modules, ['messages', 'call_log']);
  assert.deepEqual(payload.observer_message_actions, ['edit', 'delete']);

  await page.locator('[data-edit-account="9"]').click();
  assert.equal(await messages.inputValue(), 'write', 'Legacy messaging actions must retain Write access.');
  assert.equal(await send.isChecked(), true, 'Existing Send permission was not loaded.');
  assert.equal(await edit.isChecked(), true, 'Existing Edit permission was not loaded.');
  await send.uncheck();
  await remove.check();
  await form.locator('[data-account-submit]').click();
  await page.waitForFunction(() => window.__accountPath === '/api/admin/accounts/9');
  const update = await page.evaluate(() => window.__accountPayload);
  assert.deepEqual(update.observer_modules, ['messages']);
  assert.deepEqual(update.observer_write_modules, ['messages']);
  assert.deepEqual(update.observer_message_actions, ['edit', 'delete']);
  assert.equal(update.password, '', 'Editing access unexpectedly changed the password.');
  await page.locator('[data-edit-account="9"]').click();
  await messages.selectOption('view');
  await actions.waitFor({ state: 'hidden' });
  assert.equal(await send.isChecked(), false, 'Downgrade left hidden messaging actions selected.');
  await form.locator('[data-observer-module="call_log"]').selectOption('write');
  await form.locator('[data-observer-module="call_log"]').selectOption('off');
  await form.locator('[data-account-submit]').click();
  await page.waitForFunction(() => window.__accountPayload.observer_write_modules.length === 0);
  const downgrade = await page.evaluate(() => window.__accountPayload);
  assert.deepEqual(downgrade.observer_modules, ['messages']);
  assert.deepEqual(downgrade.observer_write_modules, []);
  assert.deepEqual(downgrade.observer_message_actions, []);
  await page.locator('[data-edit-account="9"]').click();
  for (const width of [1280, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    const bounds = await page.locator('[data-observer-access]').evaluate((panel) => ({
      width: panel.clientWidth, scroll: panel.scrollWidth,
      cards: [...panel.querySelectorAll('[data-observer-level]')].map((card) => {
        const box=card.getBoundingClientRect(), select=card.querySelector('select').getBoundingClientRect();
        return { left: select.left-box.left, right: box.right-select.right, width: select.width };
      }),
    }));
    assert.ok(bounds.scroll <= bounds.width + 1, `Module picker overflows at ${width}px.`);
    assert.ok(bounds.cards.every((card) => card.left >= 0 && card.right >= 0 && card.width >= 80), `Access selects are clipped at ${width}px.`);
  }
  const screenshots = resolve(root, 'tmp/observer-message-layout');
  mkdirSync(screenshots, { recursive: true });
  for (const enlarged of [false, true]) {
    await page.evaluate((large) => {
      for (const [name, size] of [['--font-caption', '26px'], ['--font-micro', '22px']]) {
        if (large) document.documentElement.style.setProperty(name, size);
        else document.documentElement.style.removeProperty(name);
      }
    }, enlarged);
    for (const checked of [true, false]) {
      for (const input of [start, send, edit, remove]) await input.setChecked(checked);
      for (const width of [1920, 1440, 1280, 1024, 768, 520, 390, 320]) {
        await page.setViewportSize({ width, height: 1000 });
        await page.waitForFunction(() => document.getAnimations().every((animation) =>
          animation.playState !== 'running' || animation.effect?.getComputedTiming().iterations === Infinity));
        const layout = await actions.evaluate((panel) => {
          const rect = (node) => {
            const { left, right, top, bottom, width, height } = node.getBoundingClientRect();
            return { left, right, top, bottom, width, height };
          };
          return {
            width: panel.clientWidth, scroll: panel.scrollWidth,
            cards: [...panel.querySelectorAll('.account-observer-message-action')].map((card) => {
              const input = card.querySelector('input'), label = card.querySelector('strong');
              const state = card.querySelector('.account-observer-access-state');
              const range = document.createRange();
              range.selectNodeContents(label);
              return {
                card: rect(card), input: rect(input), label: rect(label), state: rect(state),
                checked: input.checked, statusDisplay: getComputedStyle(state).display,
                text: [...range.getClientRects()].map(({ left, right, top, bottom }) => ({ left, right, top, bottom })),
                overflows: card.scrollWidth > card.clientWidth + 1,
              };
            }),
          };
        });
        const context = `${width}px, ${enlarged ? 'double' : 'normal'} text, ${checked ? 'Allowed' : 'Off'}`;
        assert.ok(layout.scroll <= layout.width + 1, `Messaging panel overflows: ${context}.`);
        const firstRow = layout.cards.filter((item) => Math.abs(item.card.top - layout.cards[0].card.top) < 1);
        assert.ok([1, 2, 4].includes(firstRow.length), `Unbalanced three-plus-one messaging cards: ${context}.`);
        for (const item of layout.cards) {
          assert.equal(item.overflows, false, `Messaging card content overflows: ${context}.`);
          for (const [name, box] of [['checkbox', item.input], ['label', item.label], ...item.text.map((box) => ['text', box])]) {
            assert.ok(box.left >= item.card.left + 1 && box.right <= item.card.right - 1
              && box.top >= item.card.top + 1 && box.bottom <= item.card.bottom - 1,
            `${name} is clipped: ${context}.`);
          }
          assert.ok(item.input.width >= 13 && item.input.height >= 13, `Checkbox shrank: ${context}.`);
          assert.ok(item.input.right + 4 <= item.label.left, `Checkbox overlaps the label: ${context}.`);
          assert.ok(Math.abs((item.input.top + item.input.bottom) - (item.label.top + item.label.bottom)) <= 2, `Checkbox and label are not vertically centred: ${context}.`);
          assert.ok(item.label.width >= item.card.width - 45, `Label has unnecessary wasted space: ${context}.`);
          assert.ok(item.card.height >= 36, `Compact card has too small a click target: ${context}.`);
          if (!enlarged) assert.ok(item.card.height <= 50, `Compact card has excessive height: ${context}.`);
          assert.equal(item.checked, checked, `Layout changed the permission: ${context}.`);
          assert.equal(item.statusDisplay, 'none', `Redundant status takes up space: ${context}.`);
        }
        if (!enlarged && checked && [1920, 1280, 390, 320].includes(width)) {
          await actions.screenshot({ path: resolve(screenshots, `actions-${width}.png`), animations: 'disabled' });
        }
      }
    }
  }
  await page.evaluate(() => {
    document.documentElement.style.removeProperty('--font-caption');
    document.documentElement.style.removeProperty('--font-micro');
  });
  await actions.locator('label:has(input[value="start"]) strong').click();
  assert.equal(await start.isChecked(), true, 'Clicking the compact label must toggle its checkbox.');
  assert.equal(await send.isChecked(), true, 'The compact control must retain the Start/Send dependency.');
  await start.focus();
  await page.keyboard.press('Space');
  assert.equal(await start.isChecked(), false, 'Compact actions must still support keyboard toggling.');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await messages.selectOption('view');
  assert.equal(await actions.isHidden(), true, 'Reduced-motion downgrade must collapse actions immediately.');
  assert.deepEqual(errors, [], 'Account creator browser errors');
  console.log('Observer account action controls passed.');
} finally {
  await browser.close();
}
