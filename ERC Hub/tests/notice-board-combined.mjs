import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const systemChrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(systemChrome) ? systemChrome : undefined });
try {
  const page = await browser.newPage();
  const errors = [];
  const expiresAt = new Date(Date.now() + 3.5 * 3600000).toISOString();
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(`<!doctype html><html><body>
    <div class="notice-board-page notice-layout-combined-v3" data-notice-board data-notice-playground="1" data-notice-layout="combined-v3" data-notice-live-layout="classic" data-user-id="7">
      <template data-notice-state>{"notices":[{"id":3,"author_user_id":-101,"is_read":false,"display_periods":["all"]}],"sticky_notices":[],"people":[],"display_period":"all"}</template>
      <div class="notice-lab-live-design"><strong>Original design</strong></div>
      <button type="button" data-notice-lab-publish>Publish design to live</button>
      <span data-notice-lab-publish-status></span>
      <article class="notice-card unread" data-notice-card data-notice-id="3" data-display-periods="all">
        <div class="notice-priority-rail"><span></span></div>
        <div class="notice-card-main"><section class="notice-message-frame">
        <header class="notice-message-letterhead">
          <div class="notice-letterhead-primary"><span class="notice-author"><span class="person-avatar">TA</span><span><strong>Test Admin</strong></span></span><h3 class="notice-letterhead-title">An example notice with a reasonably long title</h3><time class="notice-posted-date" datetime="2026-09-28T12:00:00Z" data-notice-posted-time data-hard-date="28/09/2026" data-notice-expires-at="${expiresAt}">28/09/2026</time></div>
          <span class="notice-letterhead-meta">
          <span class="notice-labels"><span class="notice-category">General</span><span class="notice-priority">Standard</span></span>
          <span class="notice-header-engagement">
            <span class="notice-reading-control">
              <label class="notice-read-confirmation"><input type="checkbox" data-notice-read="3" aria-label="Mark this notice as read"><span class="notice-read-box">✓</span></label>
              <button type="button" class="notice-reader-summary" data-notice-readers="3" data-read-count="1" data-audience-count="2" data-owner-view="0" disabled><strong data-notice-reader-count>1/2 read</strong></button>
            </span>
            <button type="button" class="notice-reply-summary" data-notice-replies="3" data-reply-count="0" data-can-reply="1"><strong><span data-notice-reply-count>0</span> replies</strong></button>
          </span>
          <span class="notice-actions"><button class="text-button" type="button" data-edit-notice="3">Edit</button><button class="text-button danger-text" type="button" data-archive-notice="3">Archive</button></span>
        </span></header>
        <div class="notice-message-content">Test notice</div>
        </section></div>
      </article>
    </div>
  </body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    window.testRequests = [];
    window.ERCHub = {
      api: async (path, options) => {
        window.testRequests.push({ path, body: options?.body });
        if (path.endsWith('/3/read')) return {
          data: { readership: options.body.read ? { read_count: 2, audience_count: 2 } : null },
        };
        if (path.endsWith('/publish-design')) return { layout: { live_layout: 'combined-v3' } };
        throw new Error(`Unexpected API call: ${path}`);
      },
      confirm: async () => true,
      toast: () => {},
      formatRelative: () => '3 hours ago',
      url: (path) => path,
    };
    window.ERCHubLinkPreviews = {
      create: () => ({ bind: () => {} }),
      linkifyRichSurface: () => {},
    };
    window.ERCHubLive = { refresh: async () => {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board-views.js') });

  const readControl = page.locator('.notice-read-confirmation');
  const readers = page.locator('[data-notice-readers="3"]');
  assert.ok(['flex', 'inline-flex'].includes(
    await page.locator('.notice-reading-control').evaluate((item) => getComputedStyle(item).display),
  ));
  assert.equal(await page.locator('.notice-message-letterhead .notice-header-engagement').count(), 1);
  assert.equal(await page.locator('.notice-acknowledgement').count(), 0);
  assert.equal(await page.locator('[data-notice-read-label]').count(), 0);
  assert.equal(await page.locator('.notice-new, .notice-expiry').count(), 0);
  const firstCountdown = await page.locator('[data-notice-posted-time]').textContent();
  assert.match(firstCountdown, /^28\/09\/2026 \(03:\d\d:\d\d left\)$/);
  await page.waitForTimeout(1200);
  assert.notEqual(await page.locator('[data-notice-posted-time]').textContent(), firstCountdown, 'The countdown should tick without a refresh.');
  for (const width of [1280, 900, 720, 390]) {
    await page.setViewportSize({ width, height: 720 });
    const headerFits = await page.locator('.notice-message-letterhead').evaluate((header) => {
      const controls = [...header.querySelectorAll('.notice-reading-control, .notice-reply-summary, .notice-actions')];
      const bounds = header.closest('.notice-card').getBoundingClientRect();
      return controls.every((control) => {
        const rect = control.getBoundingClientRect();
        return rect.left >= bounds.left && rect.right <= bounds.right;
      });
    });
    assert.equal(headerFits, true, `Header controls should fit inside the notice at ${width}px`);
  }
  await page.setViewportSize({ width: 1280, height: 720 });
  assert.equal(await readers.isDisabled(), true);
  await readControl.click();
  await page.waitForFunction(() => !document.querySelector('[data-notice-readers="3"]').disabled);
  assert.equal(await page.locator('[data-notice-read="3"]').getAttribute('aria-label'), 'Mark this notice as unread');
  assert.equal(await page.locator('[data-notice-reader-count]').textContent(), '2/2 read');
  await readControl.click();
  await page.waitForFunction(() => document.querySelector('[data-notice-readers="3"]').disabled);
  assert.equal(await page.locator('[data-notice-read="3"]').getAttribute('aria-label'), 'Mark this notice as read');
  assert.equal(await page.locator('[data-notice-reader-count]').textContent(), '1/2 read');
  assert.equal(await page.locator('.notice-new').count(), 0);

  await page.locator('[data-notice-posted-time]').evaluate((time) => {
    time.dataset.noticeExpiresAt = new Date(Date.now() - 1000).toISOString();
  });
  await page.locator('[data-notice-board]').dispatchEvent('erc:live-rendered');
  assert.equal(await page.locator('[data-notice-posted-time]').textContent(), '28/09/2026 (Expired)');
  await page.locator('[data-notice-posted-time]').evaluate((time) => {
    delete time.dataset.noticeExpiresAt;
  });
  await page.locator('[data-notice-board]').dispatchEvent('erc:live-rendered');
  assert.equal(await page.locator('[data-notice-posted-time]').textContent(), '28/09/2026 (3 hours ago)');

  await page.locator('[data-notice-lab-publish]').click();
  await page.waitForFunction(() => document.querySelector('[data-notice-lab-publish]').disabled);
  assert.equal(await page.locator('[data-notice-lab-publish]').textContent(), 'Design is live');
  const requests = await page.evaluate(() => window.testRequests);
  assert.deepEqual(requests.map(({ path }) => path), [
    '/api/admin/playground/notices/3/read',
    '/api/admin/playground/notices/3/read',
    '/api/admin/notice-board-lab/publish-design',
  ]);
  assert.deepEqual(requests[2].body, {
    expected_live_layout: 'classic', expected_candidate_layout: 'combined-v3',
  });
  assert.deepEqual(errors, []);
  console.log('Notice Board combined-control browser checks passed.');
} finally {
  await browser.close();
}
