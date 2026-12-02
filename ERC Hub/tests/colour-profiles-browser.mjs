import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], {
  encoding: 'utf8', env: { ...process.env, ...env },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const palette = { green: '#006400', green_text: '#FFFFFF', yellow: '#594A00', yellow_text: '#FFF1B0', red: '#8B0000', red_text: '#FFE4E1' };
const rgb = (hex) => `rgb(${[1, 3, 5].map((index) => parseInt(hex.slice(index, index + 2), 16)).join(', ')})`;
const errors = [];
const newPage = async (width = 1440) => {
  const page = await browser.newPage({ viewport: { width, height: 960 } });
  page.on('pageerror', (error) => { errors.push(error.message); console.error('Page script error:', error.message); });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  return page;
};
const css = (locator, property) => locator.evaluate((element, name) => {
  const computed = getComputedStyle(element);
  // Finish CSS transitions before asserting, including previews below the viewport.
  element.getAnimations().forEach((animation) => animation.finish());
  return computed[name];
}, property);
const choose = async (form, name, colour) => {
  await form.locator(`[name="${name}"]`).evaluate((input, value) => {
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
  }, colour);
};

try {
  const page = await newPage();
  await page.setContent(fixture('colour_profiles_fixture.php'));
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await page.evaluate(() => {
    const definitions = JSON.parse(document.querySelector('#colour-profiles-test-data').textContent);
    window.__profiles = { definitions, requests: [], toasts: [], failNext: false, hold: false };
    window.ERCHub = { ...window.ERCHub,
      api: async (path, options) => {
        const state = window.__profiles;
        state.requests.push({ path, body: options.body });
        if (state.hold) await new Promise((resolve) => { state.release = resolve; });
        if (state.failNext) { state.failNext = false; throw new Error('Test save failure'); }
        const profile = path.split('/').pop();
        const colours = options.body.reset ? definitions[profile].defaults : options.body;
        definitions[profile].colours = structuredClone(colours);
        return { ok: true, data: { colours } };
      },
      toast: (...args) => window.__profiles.toasts.push(args),
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/account.js') });
  assert.equal(await page.getByRole('heading', { name: 'Colour profiles', exact: true }).count(), 1);
  assert.equal(await page.getByText('PERSONAL DISPLAY', { exact: true }).count(), 0);
  const rota = page.locator('[data-colour-profile="rota"]');
  const countries = page.locator('[data-colour-profile="countries"]');
  assert.equal(await rota.locator('input[type="color"]').count(), 3);
  assert.equal(await countries.locator('input[type="color"]').count(), 9);
  for (const [key, value] of Object.entries(palette)) await choose(countries, key, value);
  for (const key of ['green', 'yellow', 'red']) {
    assert.equal(await css(countries.locator(`[data-colour-swatch="${key}"]`), 'backgroundColor'), rgb(palette[key]));
    assert.equal(await css(countries.locator(`[data-colour-swatch="${key}"]`), 'color'), rgb(palette[`${key}_text`]));
    assert.equal(await countries.locator(`[data-colour-value="${key}"]`).textContent(), palette[key]);
  }
  await countries.locator('[data-colour-save]').click();
  await page.waitForFunction(() => window.__profiles.toasts.length === 1);
  const first = await page.evaluate(() => window.__profiles.requests[0]);
  assert.equal(first.path, '/api/account/colour-profiles/countries');
  assert.deepEqual(first.body, { ...Object.fromEntries(Object.entries(palette).map(([key, value]) => [key, value.toLowerCase()])), local_intel_header: null, embassy_header: null, country_intel_header: null });
  await choose(countries, 'red', '#770000');
  await countries.locator('[data-colour-save]').click();
  await page.waitForFunction(() => window.__profiles.toasts.length === 2);
  assert.equal(await page.evaluate(() => window.__profiles.requests.length), 2, 'Consecutive saves must work.');
  await choose(rota, 'day', '#112233');
  await countries.locator('[data-colour-reset]').click();
  await page.waitForFunction(() => window.__profiles.toasts.length === 3);
  assert.equal(await rota.locator('[name="day"]').inputValue(), '#112233', 'Countries reset must leave the Rota draft alone.');
  assert.equal(await countries.locator('[name="green"]').inputValue(), await page.evaluate(() => window.__profiles.definitions.countries.defaults.green.toLowerCase()));
  assert.equal(await countries.locator('[name="green_text"]').inputValue(), await page.evaluate(() => window.__profiles.definitions.countries.defaults.green_text.toLowerCase()));
  await rota.locator('[data-colour-save]').click();
  await page.waitForFunction(() => window.__profiles.toasts.length === 4);
  assert.equal(await page.evaluate(() => window.__profiles.requests[3].path), '/api/account/colour-profiles/rota');
  await choose(countries, 'red_text', '#FFEEDD');
  await page.evaluate(() => { window.__profiles.failNext = true; });
  await countries.locator('[data-colour-save]').click();
  await page.waitForFunction(() => window.__profiles.toasts.length === 5);
  assert.equal(await countries.locator('[name="red_text"]').inputValue(), '#ffeedd', 'A failed save must preserve unsaved choices.');
  assert.equal(await countries.locator('[data-colour-save]').isEnabled(), true);
  assert.equal(await page.evaluate(() => window.__profiles.toasts[4][2]), 'error');
  await page.evaluate(() => { window.__profiles.hold = true; });
  await countries.locator('[data-colour-save]').click();
  assert.equal(await countries.locator('[data-colour-save]').isDisabled(), true);
  assert.equal(await countries.locator('[name="red_text"]').isDisabled(), true);
  assert.equal(await rota.locator('[data-colour-save]').isEnabled(), true, 'Only the saving form should be disabled.');
  await countries.evaluate((form) => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
  assert.equal(await page.evaluate(() => window.__profiles.requests.length), 6, 'Busy saves must not submit twice.');
  await page.evaluate(() => { window.__profiles.hold = false; window.__profiles.release(); });
  await page.waitForFunction(() => window.__profiles.toasts.length === 6);
  await rota.locator('[data-colour-reset]').click();
  await page.waitForFunction(() => window.__profiles.toasts.length === 7);
  assert.equal(await countries.locator('[name="red_text"]').inputValue(), '#ffeedd');
  const wide = await countries.locator('.account-colour-grid').first().locator('.account-colour-choice').evaluateAll((cards) => cards.map((card) => card.getBoundingClientRect().top));
  assert.equal(new Set(wide).size, 1, 'The three status cards should sit side-by-side on desktop.');
  await page.setViewportSize({ width: 390, height: 844 });
  const mobile = await countries.locator('.account-colour-grid').first().locator('.account-colour-choice').evaluateAll((cards) => cards.map((card) => card.getBoundingClientRect().top));
  assert.equal(new Set(mobile).size, 3, 'Mobile status controls should stack.');
  assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'Account controls must not overflow on mobile.');
  await page.close();

  const sitePage = await newPage();
  await sitePage.setContent(fixture('colour_profiles_fixture.php', { COLOUR_SITE_DEFAULTS: '1' }));
  await sitePage.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await sitePage.evaluate(() => {
    const definitions = JSON.parse(document.querySelector('#colour-profiles-test-data').textContent);
    window.__site = { definitions, requests: [], toasts: [], failNext: false };
    window.ERCHub = {
      api: async (path, options) => {
        const state = window.__site;
        state.requests.push({ path, body: options.body });
        if (state.failNext) { state.failNext = false; throw new Error('Test site save failure'); }
        const profile = path.split('/').pop();
        return { ok: true, data: { colours: options.body.reset ? definitions[profile].defaults : options.body } };
      },
      toast: (...args) => window.__site.toasts.push(args),
    };
  });
  await sitePage.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await sitePage.addScriptTag({ path: resolve(root, 'public/assets/account.js') });
  assert.equal(await sitePage.getByRole('heading', { name: 'Site Admin', exact: true }).count(), 1);
  assert.equal(await sitePage.getByRole('heading', { name: 'Default colour profiles', exact: true }).count(), 1);
  const siteCountries = sitePage.locator('[data-colour-profile="countries"]');
  const siteRota = sitePage.locator('[data-colour-profile="rota"]');
  for (const [key, value] of Object.entries(palette)) await choose(siteCountries, key, value);
  await siteCountries.locator('[data-colour-save]').click();
  await sitePage.waitForFunction(() => window.__site.toasts.length === 1);
  const siteSave = await sitePage.evaluate(() => window.__site.requests[0]);
  assert.equal(siteSave.path, '/api/admin/site-admin/colour-profiles/countries', 'Default changes must use the protected Site Admin endpoint.');
  assert.deepEqual(siteSave.body, { ...Object.fromEntries(Object.entries(palette).map(([key, value]) => [key, value.toLowerCase()])), local_intel_header: null, embassy_header: null, country_intel_header: null });
  assert.match(await sitePage.evaluate(() => window.__site.toasts[0][1]), /Personal overrides are unchanged/);
  await choose(siteRota, 'day', '#112233');
  await siteCountries.locator('[data-colour-reset]').click();
  await sitePage.waitForFunction(() => window.__site.toasts.length === 2);
  assert.deepEqual(await sitePage.evaluate(() => window.__site.requests[1].body), { reset: true });
  assert.equal(await siteRota.locator('[name="day"]').inputValue(), '#112233', 'Restoring Countries defaults must not touch a Rota draft.');
  await choose(siteCountries, 'red', '#770000');
  await sitePage.evaluate(() => { window.__site.failNext = true; });
  await siteCountries.locator('[data-colour-save]').click();
  await sitePage.waitForFunction(() => window.__site.toasts.length === 3);
  assert.equal(await siteCountries.locator('[name="red"]').inputValue(), '#770000', 'Failed default saves must preserve the draft.');
  assert.equal(await siteCountries.locator('[data-colour-save]').isEnabled(), true);
  for (const width of [390, 1440]) {
    await sitePage.setViewportSize({ width, height: 960 });
    assert.equal(await sitePage.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, 'The shared Site Admin editor must fit mobile and desktop.');
  }
  if (process.env.ERC_SITE_ADMIN_SCREENSHOT) await sitePage.screenshot({ path: process.env.ERC_SITE_ADMIN_SCREENSHOT, fullPage: true });
  await sitePage.close();

  for (const view of ['mine', 'manage']) {
    const countryPage = await newPage();
    await countryPage.setContent(fixture('countries_fixture.php', { COUNTRY_VIEW: view, COUNTRY_COLOURS: JSON.stringify(palette) }));
    await countryPage.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await countryPage.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
    await countryPage.addScriptTag({ path: resolve(root, "public/assets/app.js") });
    await countryPage.evaluate((mine) => {
      history.replaceState = () => {};
      const state = JSON.parse(document.querySelector('#countries-initial-data').textContent);
      state.manage = !mine;
      const first = state.countries[0];
      Object.assign(first.components.local_intel, { status: 'up_to_date', submitted: true, signed_off: false });
      Object.assign(first.components.embassy, { status: 'due_soon', signed_off: true });
      Object.assign(first.components.country_intel, { status: 'overdue', changes_requested: true, changes_note: 'Reviewer correction', review_note: 'General note' });
      state.stats = { countries: 5, overdue: 1, due_soon: 1, awaiting_review: 1, unassigned: 0 };
      document.querySelector('#countries-initial-data').textContent = JSON.stringify(state);
      window.__countryRefreshes = 0;
      window.ERCHub = { ...window.ERCHub,
        api: async (path) => {
          window.__countryRefreshes += 1;
          state.manage = !path.endsWith('=mine');
          return { ok: true, data: state };
        },
        toast: () => {}, confirm: async () => true,
      };
    }, view === 'mine');
    await countryPage.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
    if (view === 'manage') await countryPage.locator('[data-country-group-level="owner"]').first().click();
    const setToggle = countryPage.locator(`[data-country-group-level="${view === 'manage' ? 'manager-set' : 'mine-set'}"]`).first();
    if (await setToggle.getAttribute('aria-expanded') === 'false') await setToggle.click();
    const row = countryPage.locator('[data-country-row="1"]');
    for (const [status, colour] of [['up_to_date', 'green'], ['due_soon', 'yellow'], ['overdue', 'red']]) {
      const component = row.locator(`.countries-component-${status}`).first();
      assert.equal(await css(component, 'backgroundColor'), rgb(palette[colour]));
      assert.equal(await css(component.locator('strong'), 'color'), rgb(palette[`${colour}_text`]));
      assert.equal(await css(component.locator('.countries-component-name'), 'color'), rgb(palette[`${colour}_text`]));
    }
    assert.equal(await css(row, 'borderLeftColor'), rgb('#cf6357'), 'Outer country trims must not use personal colours.');
    const pending = row.locator('.countries-component-review-pending');
    assert.equal(await css(pending, 'backgroundColor'), rgb('#fff0b3'), 'Awaiting-check badges must stay visibly yellow.');
    assert.equal(await css(pending, 'color'), rgb('#8e5d0d'), 'Pending must retain its semantic amber colour.');
    const checked = row.locator('.countries-component-review-checked');
    assert.equal(await css(checked, 'backgroundColor'), 'rgba(255, 255, 255, 0.94)');
    assert.equal(await css(checked, 'color'), rgb('#109747'), 'Checked must stay green even with a different personal cell palette.');
    const changes = row.locator('.countries-component-review-changes');
    const reviewNote = row.locator('.countries-component-review-note-changes');
    const note = row.locator('.countries-component-review-note:not(.countries-component-review-note-changes)');
    for (const [symbol, colour, background] of [[changes, '#b1443b', rgb('#ffe0dd')], [reviewNote, '#b1443b', rgb('#ffe0dd')], [note, '#456479', 'rgba(255, 255, 255, 0.94)']]) {
      assert.equal(await css(symbol, 'backgroundColor'), background);
      assert.equal(await css(symbol, 'color'), rgb(colour));
      assert.equal(await css(symbol, 'boxShadow'), 'none', 'Symbols must share one panel rather than individual outlines or glows.');
    }
    for (const group of await row.locator('.countries-component-symbols').all()) {
      assert.equal(await css(group, 'backgroundColor'), rgb('#ffffff'), 'All symbols need a shared solid white panel.');
      assert.equal(await css(group, 'borderTopWidth'), '2px', 'The panel needs a strong outline.');
      assert.equal(await css(group, 'borderTopStyle'), 'solid');
      assert.equal(await css(group, 'borderTopColor'), rgb('#425b6c'), 'Panel outlines must not use personal colours.');
      assert.equal(await css(group, 'boxShadow'), 'none', 'The panel replaces the previous fading block.');
      assert.equal(await group.locator('[role="img"]').count() > 0, true, 'Do not draw an empty symbol panel.');
    }
    assert.equal(await row.locator('.countries-component-overdue .countries-component-symbols > .countries-component-review-note:not(.countries-component-review-note-changes)').count(), 1, 'The general note must be inside the same panel as the review symbols.');
    assert.equal(await css(countryPage.locator('.countries-stat-overdue'), 'backgroundColor'), rgb('#fff8f7'));
    assert.equal(await css(countryPage.locator('.countries-stat-overdue span'), 'color'), rgb('#63788b'));
    assert.equal(await css(countryPage.locator('.countries-stat-awaiting_review strong'), 'color'), rgb('#102a43'));
    assert.equal(await css(countryPage.locator('.countries-group-attention').first(), 'backgroundColor'), rgb('#fff0d8'));
    if (view === 'manage') {
      await countryPage.locator('[data-country-layout]').selectOption('alphabetical');
      assert.equal(await css(row.locator('.countries-component-up_to_date'), 'backgroundColor'), rgb(palette.green));
      assert.equal(await css(row, 'borderLeftColor'), rgb('#cf6357'));
      assert.equal(await css(row.locator('.countries-component-review-checked'), 'color'), rgb('#109747'));
      if (process.env.ERC_COUNTRIES_SYMBOL_SCREENSHOT) {
        await row.locator('.countries-card-components').screenshot({ path: process.env.ERC_COUNTRIES_SYMBOL_SCREENSHOT, animations: 'disabled' });
      }
    }
    for (const width of [390, 1024, 1440]) {
      await countryPage.setViewportSize({ width, height: 960 });
      assert.equal(await row.locator('.countries-component-symbols').evaluateAll((panels) => panels.every((panel) => {
        const tile = panel.closest('.countries-component').getBoundingClientRect();
        const bounds = panel.getBoundingClientRect();
        return bounds.left >= tile.left && bounds.right <= tile.right + 1;
      })), true, `Symbol panels must fit their cells at ${width}px in ${view}.`);
    }
    await row.locator('[data-country-toggle]').click();
    for (const [status, trim, background, ink] of [['up_to_date', '#168e7b', '#dff4eb', '#087b64'], ['due_soon', '#d4a643', '#fff2d5', '#89621c'], ['overdue', '#bb554b', '#fde5e3', '#a33e34']]) {
      const card = row.locator(`.countries-work-card-${status}`);
      assert.equal(await css(card, 'borderTopColor'), rgb(trim));
      assert.equal(await css(card.locator('.countries-status'), 'backgroundColor'), rgb(background));
      assert.equal(await css(card.locator('.countries-status'), 'color'), rgb(ink));
    }
    const response = row.locator('.countries-changes-response');
    assert.equal(await css(response, 'backgroundColor'), rgb('#fff0ef'));
    assert.equal(await css(response, 'borderTopColor'), rgb('#b1443b'));
    if (view === 'manage') assert.equal(await css(row.locator('.countries-request-changes-confirm'), 'backgroundColor'), rgb('#b1443b'));
    await countryPage.evaluate(() => document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update', { detail: { module: 'countries' } })));
    await countryPage.waitForFunction(() => window.__countryRefreshes > 0);
    assert.equal(await css(row.locator('.countries-component-up_to_date'), 'backgroundColor'), rgb(palette.green), 'Personal root colours survive live data refreshes.');
    await countryPage.locator('[data-country-view="sets"]').click();
    await countryPage.locator('[data-country-set-expand="A"]').click();
    assert.equal(await css(countryPage.locator('.countries-set-member-overdue').first(), 'borderLeftColor'), rgb('#cf6357'));
    await countryPage.close();
  }
  const defaultsPage = await newPage();
  await defaultsPage.setContent(fixture('countries_fixture.php', { COUNTRY_VIEW: 'mine', COUNTRY_COLOURS: '{}' })
    + '<span class="countries-component countries-component-overdue" id="outside-profile">Outside module</span>');
  await defaultsPage.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  assert.match(await defaultsPage.locator('[data-countries-root]').getAttribute('style'), /^(?:--countries-cell-(?:green|yellow|red)-(?:bg|ink):#[0-9A-F]{6};?){6}$/, 'Untouched accounts must render the effective site defaults.');
  assert.equal(await css(defaultsPage.locator('#outside-profile'), 'backgroundColor'), rgb('#FFF0EF'), 'Personal variables must not leak outside Countries.');
  await defaultsPage.setContent(fixture('countries_fixture.php', { COUNTRY_COLOURS: JSON.stringify({ red: 'red;position:fixed', red_text: '<script>' }) }));
  assert.doesNotMatch(await defaultsPage.locator('[data-countries-root]').getAttribute('style'), /position|script/, 'Unsafe stored styles must not be rendered.');
  await defaultsPage.close();
  assert.deepEqual(errors, []);
  console.log('Colour profiles browser: desktop/mobile controls, repeated and failed saves, independent defaults, all Countries views and status colours passed.');
} finally {
  await browser.close();
}
