import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {chromium} = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if (!process.env.ERC_UI_LIVE_USER || !process.env.ERC_UI_LIVE_PASSWORD) throw new Error('Supply sign-in details through environment variables.');
const browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context = await browser.newContext({viewport: {width: 1440, height: 950}, reducedMotion: 'reduce'});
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
  await page.locator('.login-submit').click();
  await page.waitForURL(url => !url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/rota?manage=team');
  const dialog = page.locator('[data-staff-dialog]'), form = dialog.locator('[data-add-vacant-position-form]');
  const summary = dialog.locator('[data-vacant-position-creator] > summary');
  await page.waitForSelector('[data-staff-dialog][open]');
  assert.equal(await dialog.locator('[data-add-tab="vacant"]').count(), 0, 'The vacancy tab must be removed.');
  for (const width of [1440, 768, 390, 320]) {
    await page.setViewportSize({width, height: 950});
    await summary.click();
    await page.waitForTimeout(200);
    assert.equal(await summary.getAttribute('aria-expanded'), 'true');
    assert.equal(await form.locator('[name=display_name], [name=user_id]').count(), 0);
    assert.ok(await form.locator('[name=position_starts_on]').inputValue());
    assert.equal(await form.evaluate(node => node.checkValidity()), true);
    assert.equal(await form.locator('[type=submit]').innerText(), 'Create Position');
    const bounds = await dialog.evaluate(node => {
      const panel = node.querySelector('.staff-list-panel').getBoundingClientRect();
      return node.scrollWidth <= node.clientWidth + 1 && [...node.querySelectorAll('[data-vacant-position-creator] summary, [data-add-vacant-position-form] input, [data-add-vacant-position-form] button')]
        .filter(element => element.getClientRects().length).every(element => {
          const rect = element.getBoundingClientRect(); return rect.left >= panel.left - 1 && rect.right <= panel.right + 1;
        });
    });
    assert.ok(bounds, `Live vacancy controls overflow at ${width}px.`);
    await form.locator('[type=submit]').scrollIntoViewIfNeeded();
    assert.equal(await form.locator('[type=submit]').evaluate(node => {
      const rect = node.getBoundingClientRect(), panel = node.closest('.staff-list-panel').getBoundingClientRect();
      return rect.top >= panel.top - 1 && rect.bottom <= panel.bottom + 1;
    }), true, 'The inline Create button must be reachable, including with saved site font settings.');
    await form.locator('[data-cancel-vacant-position]').click();
    assert.equal(await dialog.locator('[data-vacant-position-creator]').evaluate(node => node.open), false);
    await dialog.locator('[data-add-tab="account"]').click();
    assert.equal(await dialog.locator('[data-add-staff-form] [name=user_id]').isDisabled(), false);
  }
  assert.deepEqual(errors, []); assert.deepEqual(writes, []);
  console.log('Live Manage Rota Teams: inline vacancy plus, no extra tab, required dates, cancellation, reachable actions and contained desktop/tablet/mobile layout passed with saved site font settings. Read-only: no positions or shifts created or changed.');
} finally {await context.close(); await browser.close();}
