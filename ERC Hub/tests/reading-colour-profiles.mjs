import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (name, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', name)], { encoding: 'utf8', env: { ...process.env, ...env } });
const siteMarkup = fixture('colour_profiles_fixture.php', { COLOUR_SITE_DEFAULTS: '1' });
const personalMarkup = fixture('colour_profiles_fixture.php');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const make = async (html, width) => {
  const page = await browser.newPage({ viewport: { width, height: 1000 } });
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://reading-colours.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: html }));
  await page.goto('https://reading-colours.test/fixture');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  return page;
};
const choose = async (form, name, colour) => form.locator(`[name="${name}"]`).evaluate((input, value) => {
  input.value = value; input.dispatchEvent(new Event('input', { bubbles: true }));
}, colour);
const rgb = (hex) => `rgb(${[1, 3, 5].map((offset) => Number.parseInt(hex.slice(offset, offset + 2), 16)).join(', ')})`;
let defaults;
try {
  for (const width of [1440, 390, 320]) {
    const page = await make(siteMarkup, width);
    await page.evaluate(() => {
      const definitions = JSON.parse(document.querySelector('#colour-profiles-test-data').textContent);
      window.__siteColours = { definitions, requests: [], fail: false, toasts: [] };
      window.ERCHub.toast = (...args) => window.__siteColours.toasts.push(args);
      window.ERCHub.api = async (path, options) => {
        window.__siteColours.requests.push({ path, body: options.body });
        if (window.__siteColours.fail) throw new Error('Test colour save failure');
        const colours = options.body.reset ? definitions['reading-list'].defaults : options.body;
        return { data: { colours, defaults: definitions['reading-list'].defaults } };
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/account.js') });
    const form = page.locator('[data-colour-profile="reading-list"]');
    assert.equal(await form.count(), 1); assert.equal(await form.locator('input[type="color"]').count(), 30);
    defaults = await page.evaluate(() => window.__siteColours.definitions['reading-list'].defaults);
    await choose(form, 'overdue', '#172D4F'); await choose(form, 'overdue_text', '#FFFFFF');
    await choose(form, 'overdue_trim', '#00FADD'); await choose(form, 'overdue_button', '#FFEA00');
    await choose(form, 'overdue_open_button', '#503090');
    assert.equal(await form.locator('[data-colour-swatch="overdue"]').evaluate((node) => getComputedStyle(node).backgroundColor), rgb('#172D4F'));
    assert.equal(await form.locator('[data-colour-swatch="overdue"]').evaluate((node) => getComputedStyle(node).color), rgb('#FFFFFF'));
    assert.equal(await form.locator('[data-colour-swatch="overdue"]').evaluate((node) => getComputedStyle(node).borderLeftColor), rgb('#00FADD'));
    assert.equal(await form.locator('[data-colour-button="overdue_button"]').evaluate((node) => getComputedStyle(node).backgroundColor), rgb('#FFEA00'));
    assert.equal(await form.locator('[data-colour-button="overdue_open_button"]').evaluate((node) => getComputedStyle(node).backgroundColor), rgb('#503090'));
    assert.equal(await form.locator('[data-colour-button="overdue_open_button"]').evaluate((node) => getComputedStyle(node).color), rgb('#FFFFFF'));
    await form.locator('[data-colour-save]').click();
    await page.waitForFunction(() => window.__siteColours.requests.length === 1);
    assert.equal(await page.evaluate(() => window.__siteColours.requests[0].path), '/api/admin/site-admin/colour-profiles/reading-list');
    assert.equal((await page.evaluate(() => window.__siteColours.requests[0].body.overdue_open_button)).toUpperCase(), '#503090');
    await form.locator('[data-colour-reset]').click();
    await page.waitForFunction(() => window.__siteColours.requests.length === 2);
    assert.equal((await form.locator('[name="overdue"]').inputValue()).toUpperCase(), defaults.overdue);
    assert.equal((await form.locator('[name="overdue_open_button"]').inputValue()).toUpperCase(), defaults.overdue_open_button);
    await choose(form, 'current', '#335577');
    await page.evaluate(() => { window.__siteColours.fail = true; });
    await form.locator('[data-colour-save]').click();
    await page.waitForFunction(() => window.__siteColours.toasts.length === 3);
    assert.equal(await form.locator('[name="current"]').inputValue(), '#335577');
    assert.equal(await form.locator('[data-colour-save]').isEnabled(), true);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'The shared colour editor must fit the viewport.');
    if (process.env.ERC_READING_COLOURS_OUTPUT) await form.screenshot({ path: resolve(process.env.ERC_READING_COLOURS_OUTPUT, `reading-colours-site-${width}.png`) });
    await page.close();
    console.log(`Reading List Site Admin ${width}px: six status previews, shared save/reset, failed-save draft and responsive layout passed.`);
  }
  const account = await make(personalMarkup, 390);
  assert.equal(await account.locator('[data-colour-profile="reading-list"]').count(), 0);
  assert.equal(await account.locator('[data-colour-profile]').count(), 2);
  await account.close();

  for (const mode of ['mine', 'admin']) for (const width of [1440, 390, 320]) {
    const page = await make(fixture('reading-list-counts-fixture.php', { ERC_READING_COUNT_MODE: mode }), width);
    if (mode === 'mine') {
      await page.addStyleTag({ path: resolve(root, 'public/assets/training-library.css') });
      await page.addStyleTag({ path: resolve(root, 'public/assets/reading-list.css') });
    }
    await page.evaluate((defaults) => {
      const node = document.querySelector('#training-initial-data'); const model = JSON.parse(node.textContent);
      const base = model.assignments[0];
      model.assignments = ['current', 'to_read', 'due_soon', 'overdue', 'read', 'inactive'].map((status, index) => ({
        ...base, id: index + 1, status, title: `${status} material`, active: true, item_active: true, url: 'https://example.test/reading',
        readings: index % 2 ? [] : [{ id: index + 1, date: '2026-10-01', source: 'self' }],
      }));
      model.colour_profile = { defaults: structuredClone(defaults), colours: structuredClone(defaults) };
      node.textContent = JSON.stringify(model);
      window.__readingColours = { model, fetches: 0, writes: 0 };
      window.ERCHub.toast = () => {};
      window.ERCHub.api = async (_path, options = {}) => {
        if (options.method && options.method !== 'GET') window.__readingColours.writes++;
        window.__readingColours.fetches++; return { data: structuredClone(model) };
      };
    }, defaults);
    await page.addScriptTag({ path: resolve(root, 'public/assets/training.js') });
    if (mode === 'admin') {
      await page.locator('[data-training-person-group] > summary').click();
      await page.locator('[data-training-person-category] > summary').click();
    } else await page.locator('[data-training-mine-category] > summary').click();
    const row = page.locator('[data-training-row="4"]'); await row.waitFor();
    if (mode === 'mine') {
      assert.equal(await row.getByRole('link', { name: 'Open reading (opens in a new tab)' }).count(), 1);
      assert.equal(await row.getByRole('button', { name: 'Mark read today' }).count(), 1);
      assert.equal(await page.locator('[data-training-row="1"]').getByRole('button', { name: 'Record reread today' }).count(), 1);
      assert.equal(await row.locator('.training-action-icon[aria-hidden="true"][focusable="false"]').count(), 2);
      assert.equal(await row.locator('.training-open-reading svg path').count(), 1);
      assert.equal(await row.locator('.training-record-reading svg circle').count(), 1, 'Recording has a distinct confirmation icon.');
      assert.equal(await page.locator('.training-card-actions .button').evaluateAll((buttons) => buttons.every((button) => {
        const rect = button.getBoundingClientRect(); const label = button.querySelector('.training-action-label').getBoundingClientRect();
        return rect.height >= 40 && rect.right <= innerWidth && label.right <= rect.right && label.left >= rect.left && button.scrollWidth <= button.clientWidth;
      })), true, 'Both actions, including the longer reread label, must fit on desktop and narrow mobile screens.');
      if (process.env.ERC_READING_COLOURS_OUTPUT) await page.locator('[data-training-mine-category]').screenshot({ path: resolve(process.env.ERC_READING_COLOURS_OUTPUT, `reading-buttons-${width}.png`) });
    }
    const snapshot = () => row.evaluate((node) => {
      const style = getComputedStyle(node); return { bg: style.backgroundColor, text: style.color, trim: style.borderLeftColor, border: style.borderTopColor };
    });
    const original = await snapshot();
    const openStyle = () => row.locator('.training-open-reading').evaluate((node) => ({ background: getComputedStyle(node).backgroundColor, colour: getComputedStyle(node).color }));
    const originalOpen = mode === 'mine' ? await openStyle() : null;
    const outside = await page.locator('.training-attention-summary .training-status').first().evaluate((node) => ({ background: getComputedStyle(node).backgroundColor, colour: getComputedStyle(node).color }));
    await row.evaluate((node) => { window.__colourRowNode = node; });
    await page.evaluate(() => {
      window.__readingColours.model.colour_profile.colours.overdue_button = '#FFEA00';
      document.querySelector('[data-training-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-training-root]').style.getPropertyValue('--reading-overdue-button') === '#FFEA00');
    if (mode === 'mine') assert.deepEqual(await openStyle(), originalOpen, 'Read/reread colour must not recolour Open reading.');
    await page.evaluate(() => {
      Object.assign(window.__readingColours.model.colour_profile.colours, { overdue: '#172D4F', overdue_text: '#FFFFFF', overdue_trim: '#00FADD', overdue_button: '#FFEA00' });
      document.querySelector('[data-training-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction(() => getComputedStyle(document.querySelector('[data-training-row="4"]')).backgroundColor === 'rgb(23, 45, 79)');
    const changed = await snapshot();
    assert.equal(changed.text, rgb('#FFFFFF')); assert.equal(changed.trim, rgb('#00FADD'));
    assert.equal(await row.locator(mode === 'mine' ? 'h4' : '.training-admin-material strong').evaluate((node) => getComputedStyle(node).color), rgb('#FFFFFF'));
    if (mode === 'admin') await row.locator('[data-training-assignment-detail] > summary').click();
    const primary = row.locator(mode === 'mine' ? '.button.primary' : '.training-compact-form .button.ghost').first();
    assert.equal(await primary.evaluate((node) => getComputedStyle(node).backgroundColor), rgb('#FFEA00'));
    assert.notEqual(await primary.evaluate((node) => getComputedStyle(node).color), rgb('#FFFFFF'), 'Light buttons must use a contrasting label.');
    await page.evaluate(() => {
      window.__readingColours.model.colour_profile.colours.overdue_open_button = '#503090';
      document.activeElement.blur(); document.querySelector('[data-training-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-training-root]').style.getPropertyValue('--reading-overdue-open-button') === '#503090');
    if (mode === 'mine') {
      assert.deepEqual(await openStyle(), { background: rgb('#503090'), colour: rgb('#FFFFFF') }, 'Open reading must use its own background and contrasting text.');
      assert.equal(await row.locator('.training-open-reading').getAttribute('href'), 'https://example.test/reading');
    }
    assert.equal(await primary.evaluate((node) => getComputedStyle(node).backgroundColor), rgb('#FFEA00'), 'Open reading colour must not recolour read/reread or Admin assignment buttons.');
    assert.equal(await page.evaluate(() => window.__colourRowNode.isConnected), true, 'Profile changes must preserve the card node.');
    assert.deepEqual(await page.locator('.training-attention-summary .training-status').first().evaluate((node) => ({ background: getComputedStyle(node).backgroundColor, colour: getComputedStyle(node).color })), outside);
    if (process.env.ERC_READING_COLOURS_OUTPUT) await row.screenshot({ path: resolve(process.env.ERC_READING_COLOURS_OUTPUT, `reading-colours-${mode}-${width}.png`) });
    if (mode === 'mine') {
      await page.evaluate(() => {
        window.__readingColours.model.colour_profile.colours.overdue_open_button = '#FFEA00';
        document.querySelector('[data-training-root]').dispatchEvent(new CustomEvent('erc:live-update'));
      });
      await page.waitForFunction(() => document.querySelector('[data-training-root]').style.getPropertyValue('--reading-overdue-open-button') === '#FFEA00');
      const differences = await row.evaluate((node) => {
        const open = getComputedStyle(node.querySelector('.training-open-reading'));
        const read = getComputedStyle(node.querySelector('.training-record-reading'));
        return { backgroundEqual: open.backgroundColor === read.backgroundColor, shadowDifferent: open.boxShadow !== read.boxShadow, borderDifferent: open.borderTopColor !== read.borderTopColor, weightDifferent: open.fontWeight !== read.fontWeight };
      });
      assert.deepEqual(differences, { backgroundEqual: true, shadowDifferent: true, borderDifferent: true, weightDifferent: true }, 'The two actions must remain distinct even with identical configured colours.');
      await row.locator('.training-open-reading').focus();
      await page.keyboard.press('Tab');
      assert.equal(await row.locator('.training-record-reading').evaluate((node) => document.activeElement === node), true);
      assert.equal(await row.locator('.training-record-reading').evaluate((node) => getComputedStyle(node).outlineStyle), 'solid');
      await page.emulateMedia({ reducedMotion: 'reduce' });
      assert.equal(await primary.evaluate((node) => getComputedStyle(node).transitionDuration.split(',').every((value) => Number.parseFloat(value) <= .001)), true, 'Reduced-motion preferences must suppress the button transition.');
      await page.emulateMedia({ reducedMotion: 'no-preference' });
    }
    await page.evaluate(() => {
      window.__readingColours.model.colour_profile.colours = structuredClone(window.__readingColours.model.colour_profile.defaults);
      document.activeElement.blur(); document.querySelector('[data-training-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction(() => !document.querySelector('[data-training-root]').style.getPropertyValue('--reading-overdue-bg'));
    assert.deepEqual(await snapshot(), original, 'Reset must restore the original card appearance exactly.');
    if (mode === 'mine') assert.deepEqual(await openStyle(), originalOpen, 'Reset must also restore the original Open reading appearance.');
    assert.equal(await page.evaluate(() => window.__readingColours.writes), 0);
    if (mode === 'mine') {
      await row.locator('.training-record-reading svg').click();
      await page.waitForFunction(() => window.__readingColours.writes === 1);
      await page.waitForFunction(() => !document.querySelector('[data-training-read="4"]').disabled);
    }
    await page.close();
    console.log(`Reading List ${mode} ${width}px: card background/text/trim/buttons, live updates, preserved nodes, exact reset and unchanged summary colours passed.`);
  }
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
