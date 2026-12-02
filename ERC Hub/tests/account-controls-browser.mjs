import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const rgb = (hex) => `rgb(${[1, 3, 5].map((index) => parseInt(hex.slice(index, index + 2), 16)).join(', ')})`;
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];

try {
  for (const [width, site] of [[1440, false], [390, false], [1440, true], [390, true]]) {
    const page = await browser.newPage({ viewport: { width, height: 1000 } });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://account-controls.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture('colour_profiles_fixture.php', { COLOUR_SITE_DEFAULTS: site ? '1' : '0' }) }));
    await page.goto('https://account-controls.test/account');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => { document.body.dataset.userId = '1'; document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/session-recovery.js') });
    await page.evaluate(() => {
      const definitions = JSON.parse(document.querySelector('#colour-profiles-test-data').textContent);
      window.__account = { definitions, requests: [], toasts: [], hold: false, fail: false };
      window.ERCHub = { ...window.ERCHub,
        toast: (...args) => window.__account.toasts.push(args),
        api: async (path, options) => {
          const state = window.__account;
          state.requests.push({ path, body: options.body });
          if (state.hold) await new Promise((resolve) => { state.release = resolve; });
          if (state.fail) { state.fail = false; throw new Error('Current password is incorrect.'); }
          if (path.endsWith('/password')) return { ok: true };
          if (path === '/api/account/preferences') return { ok: true, data: {appraisal_font: options.body.appraisal_font} };
          const profile = path.split('/').pop();
          const colours = options.body.reset ? state.definitions[profile].defaults : options.body;
          return { data: { colours, defaults: state.definitions[profile].defaults, overrides: options.body.reset ? {} : options.body } };
        },
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/account.js') });
    const colours = page.locator('[data-colour-profile="countries"]');
    assert.equal(await colours.locator('input[type="color"]').count(), 9);
    for (const key of ['local_intel_header', 'embassy_header', 'country_intel_header']) assert.equal(await colours.locator(`[name="${key}"]`).isDisabled(), true);
    await colours.locator('[data-colour-inherit="local_intel_header"]').uncheck();
    const header = colours.locator('[name="local_intel_header"]');
    await header.evaluate((input) => { input.value = '#123456'; input.dispatchEvent(new Event('input', { bubbles: true })); });
    assert.equal(await colours.locator('[data-colour-header-swatch="local_intel_header"]').evaluate((node) => getComputedStyle(node).color), rgb('#123456'));
    await colours.locator('[data-colour-save]').click();
    await page.waitForFunction(() => window.__account.requests.length === 1 && window.__account.toasts.length === 1);
    const request = await page.evaluate(() => window.__account.requests[0]);
    assert.equal(request.path, `${site ? '/api/admin/site-admin' : '/api/account'}/colour-profiles/countries`);
    assert.equal(request.body.local_intel_header, '#123456');
    assert.equal(request.body.embassy_header, null);
    assert.equal(request.body.country_intel_header, null);
    await colours.locator('[data-colour-reset]').click();
    await page.waitForFunction(() => window.__account.toasts.length === 2);
    assert.equal(await header.isDisabled(), true, 'Reset must return the heading to inheritance.');
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'The new controls must fit the viewport.');

    const password = page.locator('[data-account-password-form]');
    if (site) {
      assert.equal(await password.count(), 0, 'Site Admin must not contain somebody’s personal password form.');
    } else {
      assert.equal(await password.getAttribute('method'), 'post', 'Passwords must never be sent in a GET URL, even without JavaScript.');
      assert.equal(await password.getAttribute('action'), '/account/password');
      await password.locator('[name="current_password"]').fill('Legacy123');
      await password.locator('[name="new_password"]').fill('A new browser testing passphrase');
      await password.locator('[name="password_confirmation"]').fill('Different browser phrase');
      assert.equal(await password.locator('[name="password_confirmation"]').evaluate((input) => input.validity.customError), true);
      await password.locator('[name="password_confirmation"]').fill('A new browser testing passphrase');
      const recovery = await page.evaluate(() => { window.ERCHubRecovery.capture(); return sessionStorage.getItem('erc-hub:idle-workspace:v1'); });
      assert.doesNotMatch(recovery || '', /Legacy123|A new browser testing passphrase/, 'Passwords must not be written to draft/session recovery storage.');
      await page.evaluate(() => { window.__account.hold = true; });
      await password.locator('[type="submit"]').click();
      await page.waitForFunction(() => Boolean(window.__account.release));
      assert.equal(await password.locator('[type="submit"]').isDisabled(), true);
      const writes = await page.evaluate(() => window.__account.requests.length);
      await password.evaluate((form) => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
      assert.equal(await page.evaluate(() => window.__account.requests.length), writes, 'Busy submissions must not change the password twice.');
      await page.evaluate(() => { window.__account.hold = false; window.__account.release(); });
      await page.waitForFunction(() => document.querySelector('[data-account-password-form]').getAttribute('aria-busy') === 'false');
      for (const field of ['current_password', 'new_password', 'password_confirmation']) assert.equal(await password.locator(`[name="${field}"]`).inputValue(), '', 'Successful changes must clear sensitive fields.');
      await password.locator('[name="current_password"]').fill('Wrong test password');
      await password.locator('[name="new_password"]').fill('Another browser testing passphrase');
      await password.locator('[name="password_confirmation"]').fill('Another browser testing passphrase');
      await page.evaluate(() => { window.__account.fail = true; });
      await password.locator('[type="submit"]').click();
      await page.waitForFunction(() => document.querySelector('[data-account-password-form]').getAttribute('aria-busy') === 'false');
      assert.equal(await password.locator('[name="current_password"]').inputValue(), '', 'Failures must clear the current password.');
      assert.equal(await password.locator('[type="submit"]').isEnabled(), true);
      const preferences = page.locator('[data-account-preferences-form]');
      const font = preferences.locator('[name="appraisal_font"]'), preview = preferences.locator('[data-appraisal-font-preview]');
      assert.equal(await font.inputValue(), 'tahoma', 'The company font must be the default.');
      assert.equal(await font.locator('option').count(), 2);
      assert.match(await preview.locator('strong').evaluate(node => getComputedStyle(node).fontFamily), /^Tahoma/);
      if (process.env.ERC_ACCOUNT_FONT_PREVIEW && width === 1440) await preferences.locator('..').screenshot({path: resolve(root, 'tmp/appraisal-font-tahoma.png')});
      await font.selectOption('formal');
      assert.match(await preview.locator('strong').evaluate(node => getComputedStyle(node).fontFamily), /^Georgia/);
      if (process.env.ERC_ACCOUNT_FONT_PREVIEW && width === 1440) await preferences.locator('..').screenshot({path: resolve(root, 'tmp/appraisal-font-formal.png')});
      await page.evaluate(() => { window.__account.hold = true; delete window.__account.release; });
      await preferences.locator('[type="submit"]').click();
      await page.waitForFunction(() => Boolean(window.__account.release));
      assert.equal(await font.isDisabled(), true);
      const beforeDuplicate = await page.evaluate(() => window.__account.requests.length);
      await preferences.evaluate(form => form.dispatchEvent(new Event('submit', {bubbles: true, cancelable: true})));
      assert.equal(await page.evaluate(() => window.__account.requests.length), beforeDuplicate);
      await page.evaluate(() => { window.__account.hold = false; window.__account.release(); });
      await page.waitForFunction(() => document.body.dataset.appraisalFont === 'formal');
      assert.deepEqual(await page.evaluate(() => window.__account.requests.at(-1)), {path: '/api/account/preferences', body: {appraisal_font: 'formal'}});
      await font.selectOption('tahoma');
      assert.match(await preview.locator('strong').evaluate(node => getComputedStyle(node).fontFamily), /^Tahoma/, 'The local preview must override a saved formal style.');
      await page.evaluate(() => { window.__account.fail = true; });
      await preferences.locator('[type="submit"]').click();
      await page.waitForFunction(() => document.querySelector('[data-account-preferences-form]').getAttribute('aria-busy') === 'false');
      assert.equal(await page.evaluate(() => document.body.dataset.appraisalFont), 'formal', 'A failed save must retain the active preference.');
      await preferences.locator('[type="submit"]').click();
      await page.waitForFunction(() => document.body.dataset.appraisalFont === 'tahoma');
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Font controls and preview must fit the viewport.');
    }
    await page.close();
    console.log(`Account controls ${width}px ${site ? 'site defaults' : 'personal'}: inherited heading colours, validation, reset and secure password form passed.`);
  }

  const palette = { green: '#006400', green_text: '#FFFFFF', yellow: '#594A00', yellow_text: '#FFF1B0', red: '#8B0000', red_text: '#FFE4E1',
    local_intel_header: '#AABBCC', embassy_header: '#CCDDEE', country_intel_header: '#FFEEDD' };
  for (const view of ['mine', 'manage']) {
    const page = await browser.newPage({ viewport: { width: 1200, height: 1000 }, reducedMotion: 'reduce' });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setContent(fixture('countries_fixture.php', { COUNTRY_VIEW: view, COUNTRY_COLOURS: JSON.stringify(palette) }));
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate((view) => {
      history.replaceState = () => {};
      const state = JSON.parse(document.querySelector('#countries-initial-data').textContent);
      state.manage = view === 'manage';
      const parts = state.countries[0].components;
      parts.local_intel.status = 'up_to_date'; parts.embassy.status = 'due_soon'; parts.country_intel.status = 'overdue';
      document.querySelector('#countries-initial-data').textContent = JSON.stringify(state);
      window.ERCHub = { ...window.ERCHub, api: async () => ({ data: state }), toast: () => {} };
    }, view);
    await page.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
    if (view === 'manage') {
      for (const owner of await page.locator('[data-country-group-level="owner"]').all()) {
        if (await owner.getAttribute('aria-expanded') === 'false') await owner.click();
      }
    }
    for (const group of await page.locator(`[data-country-group-level="${view === 'manage' ? 'manager-set' : 'mine-set'}"]`).all()) {
      if (await group.getAttribute('aria-expanded') === 'false') await group.click();
    }
    const row = page.locator('[data-country-row="1"]');
    assert.equal(await row.count(), 1, `Country row must render in ${view}: ${errors.join(', ')}`);
    for (const [key, status, colour] of [['local_intel', 'up_to_date', 'green'], ['embassy', 'due_soon', 'yellow'], ['country_intel', 'overdue', 'red']]) {
      const component = row.locator(`.countries-component-${status}`);
      assert.equal(await component.count(), 1, `Component status must render: ${await row.locator('.countries-component').evaluateAll((nodes) => nodes.map((node) => node.className).join(','))}`);
      assert.equal(await component.locator(`.countries-component-name-${key}`).count(), 1, `Heading key must render: ${await component.locator('.countries-component-name').getAttribute('class')}`);
      assert.equal(await component.locator(`.countries-component-name-${key}`).evaluate((node) => getComputedStyle(node).color), rgb(palette[`${key}_header`]));
      assert.equal(await component.locator('strong').evaluate((node) => getComputedStyle(node).color), rgb(palette[`${colour}_text`]), 'Heading overrides must not recolour dates.');
      assert.equal(await component.evaluate((node) => getComputedStyle(node).backgroundColor), rgb(palette[colour]), 'Heading overrides must not recolour cell backgrounds.');
    }
    if (view === 'manage') await page.locator('[data-country-layout]').selectOption('alphabetical');
    assert.equal(await row.locator('.countries-component-name-local_intel').evaluate((node) => getComputedStyle(node).color), rgb(palette.local_intel_header));
    await page.close();
  }
  assert.deepEqual(errors, []);
  console.log('Countries: independent LI/Embassy/Country heading colours in personal, grouped management and alphabetical views passed.');
} finally {
  await browser.close();
}
