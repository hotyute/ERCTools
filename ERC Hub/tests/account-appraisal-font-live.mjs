import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {chromium} = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if (!process.env.ERC_UI_LIVE_USER || !process.env.ERC_UI_LIVE_PASSWORD) throw new Error('Supply sign-in details through environment variables.');
const browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context = await browser.newContext({viewport: {width: 1440, height: 1000}, reducedMotion: 'reduce'});
const page = await context.newPage(), errors = [], writes = [];
page.on('pageerror', error => errors.push(error.message));
await context.route('**/api/**', route => {
  if (!['GET', 'HEAD'].includes(route.request().method()) && new URL(route.request().url()).pathname !== '/api/session/activity') {
    writes.push(new URL(route.request().url()).pathname); return route.abort();
  }
  return route.continue();
});
try {
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click(); await page.waitForURL(url => !url.pathname.endsWith('/login'));
  for (const width of [1440, 390]) {
    await page.setViewportSize({width, height: 1000});
    await page.goto('https://erchub.co.uk/account');
    const form = page.locator('[data-account-preferences-form]'), select = form.locator('[name=appraisal_font]');
    await select.waitFor();
    assert.equal(await select.locator('option').count(), 2);
    const saved = await select.inputValue();
    assert.equal(saved, await page.evaluate(() => document.body.dataset.appraisalFont));
    await select.selectOption('formal');
    assert.match(await form.locator('[data-appraisal-font-preview] strong').evaluate(node => getComputedStyle(node).fontFamily), /^Georgia/);
    await select.selectOption('tahoma');
    assert.match(await form.locator('[data-appraisal-font-preview] strong').evaluate(node => getComputedStyle(node).fontFamily), /^Tahoma/);
    assert.equal(await select.evaluate(node => node.getBoundingClientRect().height >= 40), true);
    assert.equal(await form.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true);
    // Preview both choices without saving or changing the account's preference.
    await page.goto('https://erchub.co.uk/resources/appraisals');
    await page.locator('.appraisal-page').waitFor();
    assert.equal(await page.evaluate(() => document.body.dataset.appraisalFont), saved);
    const expected = saved === 'formal' ? /^Georgia/ : /^Tahoma/;
    assert.match(await page.locator('.appraisal-intro h2').evaluate(node => getComputedStyle(node).fontFamily), expected);
    assert.equal(await page.locator('.appraisal-page').evaluate(node => node.scrollWidth <= node.clientWidth + 1), true);
  }
  assert.deepEqual(errors, []); assert.deepEqual(writes, []);
  console.log('Live Appraisals: saved account font, both profile previews, styled controls and desktop/mobile layout passed. No preferences or appraisal records changed.');
} finally {await context.close(); await browser.close();}
