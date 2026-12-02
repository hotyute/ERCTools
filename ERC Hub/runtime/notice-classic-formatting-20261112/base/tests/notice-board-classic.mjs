import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const php = 'D:/Tools/php-8.5.11/php.exe';
const markup = execFileSync(php, [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  env: { ...process.env, ERC_NOTICE_RENDER_FIXTURE: '1' },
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
  await page.evaluate(() => {
    window.__publishedDesigns = [];
    window.__readerRequests = 0;
    window.ERCHub = {
      api: async (path, options) => {
        if (path === '/api/admin/notice-board-lab/publish-design') {
          window.__publishedDesigns.push(options.body);
          return { layout: { live_layout: options.body.expected_candidate_layout } };
        }
        if (path.endsWith('/3/replies')) return { data: { title: 'Welcome to the Notice Board Lab', replies: [], reply_count: 0, can_reply: true } };
        if (path.endsWith('/3/read')) return { data: { readership: { read_count: options.body.read ? 2 : 1, audience_count: 2 } } };
        if (path.endsWith('/3/readers')) {
          window.__readerRequests++;
          return { data: { title: 'Welcome to the Notice Board Lab', read_count: document.querySelector('#notice-3 .notice-classic-read-toggle input').checked ? 2 : 1, audience_count: 2, readers: [], awaiting: [] } };
        }
        if (path.endsWith('/favourite')) return { favourite: Boolean(options?.body?.favourite) };
        throw new Error(`Unexpected API call: ${path}`);
      },
      confirm: async () => true,
      toast: () => {},
      formatRelative: () => '3 hours ago',
      url: (path) => path,
      showDialog: (dialog) => dialog.showModal(),
      closeDialog: (dialog) => dialog.close(),
    };
    window.ERCHubLinkPreviews = {
      create: () => ({ bind: () => {} }),
      linkifyRichSurface: () => {},
    };
    window.ERCHubLive = { refresh: async () => {} };
    document.querySelectorAll('[data-notice-replies-dialog] [data-dialog-close], [data-notice-readers-dialog] [data-dialog-close]').forEach((button) => {
      button.addEventListener('click', () => button.closest('dialog').close());
    });
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board-views.js') });

  const picker = page.locator('[data-notice-lab-view]');
  const row = page.locator('#notice-3 .notice-classic-row');
  const details = page.locator('#notice-3 .notice-card-main');
  assert.equal(await picker.inputValue(), 'standard');
  assert.equal(await row.isVisible(), false);
  await picker.selectOption('classic');
  assert.equal(await row.isVisible(), true);
  assert.equal(await details.isVisible(), false);
  const compactRead = row.locator('[data-notice-read]');
  const compactCount = row.locator('[data-notice-reader-count]');
  const readLine = row.locator('.notice-classic-read-line');
  assert.deepEqual(await readLine.evaluate((element) => [...element.children].map((child) => child.tagName)), ['BUTTON', 'LABEL'], 'The eye and count must be one button, followed by the separate tickbox.');
  assert.deepEqual(await readLine.locator('.notice-classic-readers').evaluate((element) => [...element.children].map((child) => child.tagName.toUpperCase())), ['SVG', 'STRONG']);
  assert.equal(await readLine.locator('svg circle').count(), 1, 'The read symbol should be an eye.');
  assert.deepEqual(await readLine.locator('.notice-classic-read-toggle > span').evaluate((element) => ({
    width: getComputedStyle(element).width,
    border: getComputedStyle(element).borderTopColor,
  })), { width: '19px', border: 'rgb(23, 32, 42)' });
  assert.equal(await readLine.locator('svg').evaluate((element) => getComputedStyle(element).width), '20px');
  assert.equal(await compactCount.evaluate((element) => getComputedStyle(element).fontSize), '12px');
  assert.equal(await compactCount.textContent(), '1/2');
  assert.equal(await compactRead.isChecked(), false);
  for (const target of [compactCount, readLine.locator('svg')]) {
    await target.click();
    await page.waitForFunction(() => document.querySelector('[data-notice-readers-body]')?.textContent?.includes('1 of 2 people'));
    assert.equal(await page.locator('[data-notice-readers-dialog]').evaluate((dialog) => dialog.open), true, 'Clicking either the count or eye should open readership.');
    assert.equal(await compactRead.isChecked(), false, 'Opening readership must not confirm reading.');
    assert.equal(await details.isVisible(), false, 'Clicking the read count must not expand the notice.');
    await page.locator('[data-notice-readers-dialog] [data-dialog-close]').first().click();
  }
  await readLine.locator('.notice-classic-readers').focus();
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => document.querySelector('[data-notice-readers-dialog]')?.open);
  await page.locator('[data-notice-readers-dialog] [data-dialog-close]').first().click();
  assert.equal(await page.evaluate(() => window.__readerRequests), 3, 'One shared readership control should issue one request per activation.');
  await readLine.locator('.notice-classic-readers').evaluate((button) => { button.disabled = true; });
  await compactCount.dispatchEvent('click');
  assert.equal(await page.evaluate(() => window.__readerRequests), 3, 'The count must not bypass a disabled readership button.');
  assert.equal(await page.locator('[data-notice-readers-dialog]').evaluate((dialog) => dialog.open), false);
  await readLine.locator('.notice-classic-readers').evaluate((button) => { button.disabled = false; });
  await compactRead.check();
  await page.waitForFunction(() => document.querySelector('#notice-3 .notice-classic-readers')?.dataset.readCount === '2');
  assert.equal(await compactCount.textContent(), '2/2');
  await row.locator('.notice-classic-summary').click();
  const expandedRead = details.locator('[data-notice-read]');
  assert.equal(await expandedRead.isChecked(), true, 'The expanded and Classic read controls must stay in sync.');
  await expandedRead.uncheck();
  await page.waitForFunction(() => document.querySelector('#notice-3 .notice-classic-readers')?.dataset.readCount === '1');
  assert.equal(await compactRead.isChecked(), false);
  assert.equal(await compactCount.textContent(), '1/2');
  await row.locator('.notice-classic-summary').click();
  await page.waitForTimeout(190);
  assert.equal(await page.locator('[data-notice-lab-publish]').isVisible(), true);
  await page.locator('[data-notice-lab-publish]').click();
  assert.deepEqual(await page.evaluate(() => window.__publishedDesigns), [{
    expected_live_layout: 'classic',
    expected_candidate_layout: 'columns-v1',
  }]);
  assert.equal(await page.locator('[data-notice-lab-publish]').isDisabled(), true);
  assert.equal(await page.locator('.notice-lab-live-design strong').textContent(), 'Classic column view');
  await picker.selectOption('standard');
  assert.equal(await page.locator('[data-notice-lab-publish]').isEnabled(), true);
  await page.locator('[data-notice-lab-publish]').click();
  assert.deepEqual((await page.evaluate(() => window.__publishedDesigns))[1], {
    expected_live_layout: 'columns-v1',
    expected_candidate_layout: 'combined-v3',
  });
  await picker.selectOption('classic');
  assert.equal(await page.locator('.notice-classic-column-head').isVisible(), true);
  assert.equal(await row.locator('.notice-classic-summary > span').textContent(), 'Try posting, editing, reading and replying here. None of it reaches the real Notice Board.');
  assert.equal(await page.locator('#notice-3 .notice-letterhead-title').isVisible(), false);
  await row.locator('[data-notice-favourite]').click();
  assert.equal(await row.locator('[data-notice-favourite]').getAttribute('aria-pressed'), 'true');
  assert.equal(await details.isVisible(), false, 'Favouriting should not expand the Classic row.');
  await page.locator('[data-notice-favourites-filter]').click();
  assert.equal(await page.locator('#notice-3').isVisible(), true);
  assert.equal(await page.locator('#notice-4').isVisible(), false);
  await picker.selectOption('standard');
  assert.equal(await page.locator('#notice-3 .notice-header-favourite').getAttribute('aria-pressed'), 'true');
  await page.locator('[data-notice-favourites-filter]').click();
  await picker.selectOption('classic');
  const summary = row.locator('.notice-classic-summary > span');
  const originalMessage = await summary.textContent();
  const longMessage = `${originalMessage} `.repeat(12).trim();
  await summary.evaluate((element, message) => { element.textContent = message; }, longMessage);
  const desktopMessage = await summary.evaluate((element) => ({
    height: element.getBoundingClientRect().height,
    lineHeight: Number.parseFloat(getComputedStyle(element).lineHeight),
    clipped: element.scrollHeight > element.clientHeight + 1 || element.scrollWidth > element.clientWidth + 1,
  }));
  assert.equal(desktopMessage.clipped, false, 'Classic must show the whole message instead of truncating it.');
  assert.ok(desktopMessage.height > desktopMessage.lineHeight * 2, 'Long messages should wrap onto multiple lines.');
  await summary.evaluate((element, message) => { element.textContent = message; }, originalMessage);
  assert.match(await row.locator('[data-notice-expires-at]').textContent(), /(?:\d+d )?\d\d:\d\d:\d\d left/);
  if (process.env.ERC_NOTICE_DESKTOP_SCREENSHOT) {
    await page.waitForTimeout(500);
    await page.screenshot({ path: process.env.ERC_NOTICE_DESKTOP_SCREENSHOT, fullPage: true });
  }

  await row.locator('.notice-classic-summary').click();
  assert.equal(await details.isVisible(), true);
  assert.equal(await row.locator('.notice-classic-summary').getAttribute('aria-expanded'), 'true');
  await page.locator('[data-notice-board]').evaluate((root) => {
    root.classList.remove('notice-view-classic');
    root.querySelector('#notice-3').classList.remove('is-classic-expanded');
    root.querySelector('[data-notice-lab-view]').value = 'standard';
    root.dispatchEvent(new Event('erc:live-rendered'));
  });
  assert.equal(await picker.inputValue(), 'classic');
  assert.equal(await details.isVisible(), true, 'Live updates should preserve the open Classic row.');
  const otherSummary = page.locator('#notice-4 .notice-classic-summary');
  const otherDetails = page.locator('#notice-4 .notice-card-main');
  await otherSummary.click();
  await page.waitForFunction(() => !document.querySelector('#notice-3').classList.contains('is-classic-expanded'));
  assert.equal(await details.isVisible(), false, 'Opening another Classic notice must collapse the previous one.');
  assert.equal(await row.locator('.notice-classic-summary').getAttribute('aria-expanded'), 'false');
  assert.equal(await otherDetails.isVisible(), true);
  assert.equal(await otherSummary.getAttribute('aria-expanded'), 'true');
  await page.locator('[data-notice-board]').dispatchEvent('erc:live-rendered');
  assert.equal(await details.isVisible(), false, 'Live refresh must not restore a previously collapsed notice.');
  assert.equal(await otherDetails.isVisible(), true);
  await row.locator('.notice-classic-summary').focus();
  await page.keyboard.press('Enter');
  await page.waitForFunction(() => !document.querySelector('#notice-4').classList.contains('is-classic-expanded'));
  assert.equal(await details.isVisible(), true, 'Keyboard expansion should also close the other notice.');
  await otherSummary.focus();
  await page.keyboard.press('Space');
  await page.waitForFunction(() => !document.querySelector('#notice-3').classList.contains('is-classic-expanded'));
  assert.equal(await otherDetails.isVisible(), true);
  await page.locator('[data-notice-board]').evaluate((root) => {
    for (const id of [3, 4, 3]) root.querySelector(`#notice-${id} .notice-classic-summary`).click();
  });
  await page.waitForTimeout(250);
  assert.equal(await details.isVisible(), true, 'Rapid switching must leave the most recently opened notice expanded.');
  assert.equal(await otherDetails.isVisible(), false, 'Cancelled animations must not reopen the other notice.');
  assert.equal(await page.locator('[data-notice-card].is-classic-expanded').count(), 1);
  await row.locator('.notice-classic-summary').click();
  await page.waitForTimeout(190);
  assert.equal(await details.isVisible(), false);
  await row.locator('.notice-classic-author').click();
  assert.equal(await details.isVisible(), true);
  await row.locator('.notice-classic-author').click();
  await page.waitForTimeout(190);
  assert.equal(await details.isVisible(), false);

  await row.locator('[data-notice-classic-more]').click();
  assert.equal(await row.locator('[data-edit-notice]').isVisible(), true);
  await row.locator('[data-edit-notice]').click();
  assert.equal(await page.locator('[data-notice-dialog]').evaluate((dialog) => dialog.open), true);
  await page.locator('[data-notice-dialog] [data-dialog-close]').first().click();

  await row.locator('.notice-classic-reply').click();
  await page.waitForFunction(() => document.querySelector('[data-notice-replies-body]')?.textContent?.includes('No replies yet'));
  assert.equal(await page.locator('[data-notice-replies-dialog]').evaluate((dialog) => dialog.open), true);
  await page.locator('[data-notice-replies-dialog] [data-dialog-close]').first().click();
  assert.equal(await page.locator('[data-notice-replies-dialog]').evaluate((dialog) => dialog.open), false);

  await page.locator('#notice-4').evaluate((card) => card.classList.add('expired'));
  await page.locator('[data-notice-board]').dispatchEvent('erc:notice-view-changed');
  assert.equal(await page.locator('#notice-4').isVisible(), false);
  await picker.selectOption('standard');
  assert.equal(await page.locator('#notice-4').isVisible(), true);
  assert.equal(await row.isVisible(), false);

  await picker.selectOption('classic');
  await page.setViewportSize({ width: 390, height: 844 });
  assert.equal(await page.locator('.notice-classic-column-head').isVisible(), false);
  assert.equal(await row.isVisible(), true);
  await summary.evaluate((element, message) => { element.textContent = message; }, longMessage);
  const mobileMessageClipped = await summary.evaluate((element) => element.scrollHeight > element.clientHeight + 1 || element.scrollWidth > element.clientWidth + 1);
  assert.equal(mobileMessageClipped, false, 'Long Classic messages should also fit on a phone.');
  await summary.evaluate((element, message) => { element.textContent = message; }, originalMessage);
  const overflow = await row.evaluate((element) => element.scrollWidth > element.clientWidth + 1);
  assert.equal(overflow, false, 'The Classic row should not overflow a phone-width viewport.');
  await compactCount.click();
  await page.waitForFunction(() => document.querySelector('[data-notice-readers-dialog]')?.open);
  assert.equal(await details.isVisible(), false, 'Tapping the count on mobile must only open readership.');
  await page.locator('[data-notice-readers-dialog] [data-dialog-close]').first().click();
  const filterOverflow = await page.locator('.notice-filter-bar').evaluate((element) => element.scrollWidth > element.clientWidth + 1);
  assert.equal(filterOverflow, false, 'The favourites filter should fit alongside mobile Notice Board controls.');
  if (process.env.ERC_NOTICE_SCREENSHOT) {
    await page.waitForTimeout(500);
    await page.screenshot({ path: process.env.ERC_NOTICE_SCREENSHOT, fullPage: true });
  }
  assert.deepEqual(errors, []);
  console.log('Notice Board Classic playground browser checks passed.');
} finally {
  await browser.close();
}
