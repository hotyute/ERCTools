import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  env: { ...process.env, ERC_NOTICE_LIVE_COLUMNS_FIXTURE: '1' },
  encoding: 'utf8',
});
const systemChrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(systemChrome) ? systemChrome : undefined });
try {
  const page = await browser.newPage({
    viewport: { width: 1440, height: 900 },
    reducedMotion: process.env.ERC_NOTICE_REDUCED_MOTION === '1' ? 'reduce' : 'no-preference',
  });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(`<!doctype html><html><body>${markup}</body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    window.ERCHub = { ...window.ERCHub,
      api: async (path, options) => {
        if (path.endsWith('/favourite')) return { favourite: Boolean(options?.body?.favourite) };
        throw new Error(`Unexpected API call: ${path}`);
      },
      toast: () => {},
      consumeNotificationArrival: () => null,
      formatRelative: () => '3 hours ago',
      url: (path) => path,
    };
    window.ERCHubLinkPreviews = { create: () => ({ bind: () => {} }), linkifyRichSurface: () => {}, mediaDescriptor: () => null };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board-views.js') });

  const picker = page.locator('[data-notice-lab-view]');
  const row = page.locator('#notice-3 .notice-classic-row');
  const details = page.locator('#notice-3 .notice-card-main');
  const expand = '[data-notice-classic-expand][aria-controls]';
  const plainMessage = row.locator('.notice-classic-message');
  const richMessage = page.locator('#notice-4 .notice-classic-message');
  const otherDetails = page.locator('#notice-4 .notice-card-main');
  assert.equal(await picker.inputValue(), 'classic', 'Published Classic should be the initial live view.');
  assert.equal(await row.isVisible(), true);
  assert.equal(await details.isVisible(), false);
  assert.equal(await page.locator('[data-notice-lab-publish]').count(), 0, 'Live viewers must not receive a publish control.');
  for (const priority of ['important', 'urgent']) {
    const fades = await page.locator(`.notice-card.priority-${priority}`).evaluate((card) => {
      const overviewCard = document.createElement('a');
      overviewCard.className = `dashboard-notice priority-${card.dataset.priority}`;
      overviewCard.style.setProperty('--notice-priority-accent', card.style.getPropertyValue('--notice-priority-accent'));
      document.body.append(overviewCard);
      const classic = getComputedStyle(card).backgroundImage;
      const overview = getComputedStyle(overviewCard).backgroundImage;
      overviewCard.remove();
      return { classic, overview };
    });
    assert.match(fades.classic, /^linear-gradient\(/);
    assert.equal(fades.classic, fades.overview, `Classic ${priority} notices should use the Overview fade.`);
  }
  assert.equal(await page.locator('#notice-3').evaluate((card) => getComputedStyle(card).backgroundImage), 'none');
  assert.equal(await richMessage.getByRole('heading', { name: 'Formatted briefing' }).isVisible(), true);
  assert.equal(await richMessage.locator('strong + br + em').textContent(), 'Before handover');
  assert.equal(await richMessage.locator('u').textContent(), 'today');
  assert.equal(await richMessage.getByRole('listitem').count(), 2);
  assert.equal(await richMessage.locator('blockquote').textContent(), 'Pass it to the next shift.');
  assert.deepEqual(await richMessage.locator('li span').evaluate((text) => {
    const style = getComputedStyle(text);
    return { size: style.fontSize, colour: style.color };
  }), { size: '20px', colour: 'rgb(26, 90, 128)' });
  assert.equal(await richMessage.locator('p').evaluate((text) => getComputedStyle(text).textAlign), 'center');
  const link = richMessage.getByRole('link', { name: 'Open briefing' });
  assert.equal(await link.evaluate((element) => element.closest('button')), null, 'Formatted links need their own hit target.');
  await page.context().route('https://example.test/briefing', (request) => request.fulfill({ body: 'Briefing' }));
  const [popup] = await Promise.all([page.waitForEvent('popup'), link.click()]);
  assert.equal(popup.url(), 'https://example.test/briefing');
  await popup.close();
  assert.equal(await otherDetails.isVisible(), false, 'Following a link should leave the row collapsed.');
  await plainMessage.click();
  assert.equal(await details.isVisible(), true);
  const otherToggle = page.locator('#notice-4').locator(expand);
  for (const width of [1440, 390]) {
    await page.setViewportSize({ width, height: 900 });
    assert.deepEqual(await plainMessage.evaluate((element) => {
      const { fontSize, fontWeight, lineHeight } = getComputedStyle(element);
      return {
        fontSize, fontWeight, lineHeight,
        fullWidth: element.clientWidth === element.parentElement.clientWidth,
      };
    }), { fontSize: '14px', fontWeight: '800', lineHeight: '18.2px', fullWidth: true });
    await otherToggle.press('Enter');
    await page.waitForFunction(() => !document.querySelector('#notice-3').classList.contains('is-classic-expanded'));
    assert.equal(await details.isVisible(), false, 'The live Classic view should close the previous notice on desktop and mobile.');
    assert.equal(await otherDetails.isVisible(), true);
    assert.equal(await otherDetails.locator('.notice-copy').isVisible(), false, 'The full message should appear once when Classic details are open.');
    assert.equal(await richMessage.evaluate((element) => element.scrollWidth > element.clientWidth + 1), false);
    await page.locator('[data-notice-board]').dispatchEvent('erc:live-rendered');
    assert.equal(await details.isVisible(), false, 'A live refresh must keep the previous notice collapsed.');
    await plainMessage.click();
    await page.waitForFunction(() => !document.querySelector('#notice-4').classList.contains('is-classic-expanded'));
    assert.equal(await details.isVisible(), true);
    assert.equal(await otherDetails.isVisible(), false);
    assert.equal(await page.locator('[data-notice-card].is-classic-expanded').count(), 1);
  }
  await page.setViewportSize({ width: 1440, height: 900 });
  await row.locator('[data-notice-favourite]').click();
  assert.equal(await row.locator('[data-notice-favourite]').getAttribute('aria-pressed'), 'true');
  await picker.selectOption('standard');
  assert.equal(await row.isVisible(), false);
  assert.equal(await details.isVisible(), true);
  assert.equal(await otherDetails.getByRole('heading', { name: 'Formatted briefing' }).isVisible(), true);
  await picker.selectOption('classic');
  assert.equal(await row.isVisible(), true);
  await page.locator('#notice-4').evaluate((card) => card.classList.add('expired'));
  await page.locator('[data-notice-board]').dispatchEvent('erc:notice-view-changed');
  assert.equal(await page.locator('#notice-4').isVisible(), false);
  assert.equal(await page.locator('#notice-4').evaluate((card) => getComputedStyle(card).backgroundImage), 'none');
  await picker.selectOption('standard');
  assert.equal(await page.locator('#notice-4').isVisible(), true);
  await picker.selectOption('classic');
  await page.setViewportSize({ width: 390, height: 844 });
  assert.equal(await row.isVisible(), true);
  assert.equal(await page.locator('.notice-classic-column-head').isVisible(), false);
  const overflow = await row.evaluate((element) => element.scrollWidth > element.clientWidth + 1);
  assert.equal(overflow, false, 'Classic live rows must fit a phone-width viewport.');
  const pickerMarkup = await picker.evaluate((element) => element.parentElement.outerHTML);
  await page.locator('[data-notice-board]').evaluate((element) => {
    element.dataset.noticeLayout = 'combined-v3';
    element.querySelector('.notice-lab-view-picker').remove();
    element.dispatchEvent(new Event('erc:live-rendered'));
  });
  assert.equal(await details.isVisible(), true, 'Switching the live design back to Standard must not leave notice content hidden.');
  await page.locator('[data-notice-board]').evaluate((element, markup) => {
    element.dataset.noticeLayout = 'columns-v1';
    element.querySelector('.notice-board-toolbar > div').insertAdjacentHTML('beforeend', markup);
    element.dispatchEvent(new Event('erc:live-rendered'));
  }, pickerMarkup);
  assert.equal(await page.locator('[data-notice-lab-view]').inputValue(), 'classic');
  assert.equal(await row.isVisible(), true, 'An already-open live board should enter Classic when an admin publishes it.');
  await page.locator('[data-notice-lab-view]').selectOption('standard');
  assert.equal(await details.isVisible(), true, 'The view picker must still work after a live design update.');
  assert.deepEqual(errors, []);
  console.log('Notice Board Classic live browser checks passed.');
} finally {
  await browser.close();
}
