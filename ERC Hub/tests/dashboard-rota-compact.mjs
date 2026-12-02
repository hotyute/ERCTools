import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const shell = fixture('test_site_navigation.php', { ERC_SITE_NAVIGATION_FIXTURE: '1' }).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const css = readFileSync(resolve(root, 'public/assets/app.css'), 'utf8');
async function checkShiftAlignment(page, width) {
  const failures = await page.locator('.dashboard-rota-section .dynamic-shift').evaluateAll(nodes => nodes.flatMap(node => {
    const box = node.getBoundingClientRect(), centre = (box.left + box.right) / 2;
    const range = document.createRange(); range.selectNodeContents(node);
    const lines = [...range.getClientRects()].filter(rect => rect.width > 0 && rect.height > 0);
    return lines.some(line => Math.abs((line.left + line.right) / 2 - centre) > 1)
      ? [{ code: node.textContent, tileCentre: centre, lineCentres: lines.map(line => (line.left + line.right) / 2) }] : [];
  }));
  assert.deepEqual(failures, [], `Every line of a wrapped Overview shift must be centred at ${width}px.`);
}
async function checkAuditDates(page, width) {
  const rows = page.locator('.activity-list article');
  const dates = [null, ['2026-11-01', true], ['2026-11-03', false], ['2025-10-28', false], ['2026-10-01', true], ['2026-10-28', false], ['2027-01-02', false], ['2026-12-25', false]];
  const year = Number(new Intl.DateTimeFormat('en-GB', { year: 'numeric', timeZone: 'Europe/London' }).format(new Date()));
  assert.equal(await page.locator('.activity-rota-date').count(), 7);
  for (const [index, value] of dates.entries()) {
    const badge = rows.nth(index).locator('.activity-rota-date');
    if (!value) { assert.equal(await badge.count(), 0, 'Undated changes must not inherit their recording date.'); continue; }
    const [raw, month] = value;
    const date = new Date(`${raw}T12:00:00Z`);
    const expected = new Intl.DateTimeFormat('en-GB', { ...(month ? {} : { day: 'numeric' }), month: 'short',
      ...(month || date.getUTCFullYear() !== year ? { year: 'numeric' } : {}), timeZone: 'Europe/London' }).format(date);
    assert.equal((await badge.textContent()).trim(), expected, 'The badge must show the date affected by the edit.');
    assert.equal(await badge.getAttribute('datetime'), month ? raw.slice(0, 7) : raw);
    assert.match(await badge.getAttribute('aria-label'), month ? /^Rota Month: / : /^Rota Date: /);
    assert.equal(await badge.getAttribute('title'), await badge.getAttribute('aria-label'), 'Hover and screen readers need the complete affected date.');
    assert.equal(await badge.getAttribute('data-relative-time'), null, 'The affected date must not turn into a relative recording time.');
    assert.equal(await rows.nth(index).locator('small [data-relative-time]').count(), 1, 'The action timestamp must stay separate.');
  }
  const overlaps = await rows.evaluateAll(nodes => nodes.flatMap(node => {
    const badge = node.querySelector('.activity-rota-date');
    if (!badge) return [];
    const box = badge.getBoundingClientRect(), frame = node.getBoundingClientRect();
    const range = document.createRange(); range.selectNodeContents(node.querySelector('strong'));
    const textOverlap = [...range.getClientRects()].some(rect => rect.left < box.right - .5 && rect.right > box.left + .5 && rect.top < box.bottom - .5 && rect.bottom > box.top + .5);
    const metadata = node.querySelector('small').getBoundingClientRect();
    return textOverlap || metadata.top < box.bottom - .5 || box.right > frame.right + .5 || box.left < frame.left
      ? [{ text: node.textContent.trim(), textOverlap, badge: box.toJSON(), metadata: metadata.toJSON() }] : [];
  }));
  assert.deepEqual(overlaps, [], `Affected dates must fit beside summaries without collisions at ${width}px.`);
}
async function checkNoticeOrder(page, count, width) {
  const cards = page.locator('.dashboard-notice');
  assert.equal(await cards.count(), count);
  assert.deepEqual(await cards.locator('.dashboard-notice-order').allTextContents(),
    Array.from({ length: count }, (_, index) => `Notice order ${index + 1}`), 'Numbers must follow display order, not notice IDs.');
  assert.deepEqual(await cards.evaluateAll(nodes => {
    const intersects = (left, right) => left.left < right.right && left.right > right.left && left.top < right.bottom && left.bottom > right.top;
    return nodes.flatMap(node => {
      const rect = node.getBoundingClientRect();
      const badge = node.querySelector('.dashboard-notice-order');
      const circle = badge.getBoundingClientRect();
      const style = getComputedStyle(badge);
      const latest = node.classList.contains('is-latest');
      const failures = [];
      if (Math.abs(circle.top - rect.top - (latest ? 12 : 8)) > 1
        || Math.abs(rect.right - circle.right - (latest ? 17 : 10)) > 1) failures.push('Badge is not in the top-right corner.');
      if (circle.width !== circle.height || style.borderRadius !== '50%' || style.color !== 'rgb(189, 45, 41)'
        || style.borderTopStyle !== 'solid' || Number.parseFloat(style.borderTopWidth) < 1) failures.push('Badge must be a red number in a red outlined circle.');
      for (const item of node.querySelectorAll('.dashboard-notice-copy, .dashboard-notice-meta time, .dashboard-notice-meta > .ui-chevron')) {
        if (intersects(circle, item.getBoundingClientRect())) failures.push(`Badge overlaps ${item.className || item.tagName}.`);
      }
      if (node.scrollWidth > node.clientWidth + 1 || rect.right > innerWidth) failures.push('Notice overflows.');
      return failures.map(failure => ({ order: badge.textContent, failure }));
    });
  }), [], `Notice badges must stay circular, red and clear of content at ${width}px.`);
}
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 1280, 1024, 768, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 1100 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://overview.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: shell }));
    await page.goto('https://overview.test/dashboard');
    await page.addStyleTag({ content: css });
    await page.locator('.page-content').evaluate((node, markup) => { node.outerHTML = markup; }, fixture('dashboard-rota-fixture.php'));
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '0';
      document.body.dataset.sessionIdleMinutes = '0';
      document.body.dataset.page = 'dashboard';
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    const section = page.locator('[aria-labelledby="dashboard-rota-title"]');
    await checkShiftAlignment(page, width);
    await checkAuditDates(page, width);
    const measure = () => section.evaluate(node => {
      const rect = node.getBoundingClientRect();
      const notice = document.querySelector('[aria-labelledby="dashboard-notices-title"]');
      return {
        height: rect.height, headerHeight: node.querySelector('.dashboard-feature-heading').getBoundingClientRect().height,
        rowHeight: node.querySelector('.today-list article').getBoundingClientRect().height,
        nameFont: getComputedStyle(node.querySelector('.today-list strong')).fontSize,
        auditFont: getComputedStyle(node.querySelector('.activity-list strong')).fontSize,
        codeFont: getComputedStyle(node.querySelector('.dynamic-shift')).fontSize,
        titleFont: getComputedStyle(node.querySelector('#dashboard-rota-title')).fontSize,
        noticeHeight: notice.getBoundingClientRect().height,
        noticeHeaderHeight: notice.querySelector('.dashboard-feature-heading').getBoundingClientRect().height,
        columns: getComputedStyle(node.querySelector('.today-list')).gridTemplateColumns.split(' ').length,
      };
    });
    const compact = await measure();
    await section.evaluate(node => node.classList.remove('dashboard-rota-section'));
    const original = await measure();
    await section.evaluate(node => node.classList.add('dashboard-rota-section'));
    assert.ok(compact.height < original.height * 0.85, `Rota overview must be substantially shorter at ${width}px: ${compact.height} vs ${original.height}.`);
    assert.ok(compact.headerHeight < original.headerHeight);
    assert.ok(compact.rowHeight < original.rowHeight);
    for (const key of ['nameFont', 'auditFont', 'codeFont', 'titleFont', 'noticeHeight', 'noticeHeaderHeight']) assert.equal(compact[key], original[key], `${key} must be unchanged.`);
    assert.equal(await section.locator('.today-list article').count(), 10);
    assert.equal(await section.locator('.activity-list article').count(), 8);
    assert.equal(await section.locator('.row-confirmed').count(), 5);
    if (width >= 1440) assert.ok(compact.columns >= 2, 'Staff should sit side by side when the panel has room.');
    assert.equal(await section.locator('.dynamic-shift').nth(5).textContent(), 'TRAINING/ON-CALL');
    assert.equal(await section.locator('.dynamic-shift').nth(6).textContent(), 'AT DOC');
    assert.equal(await section.locator('a').first().getAttribute('href'), '/rota');
    assert.equal(await section.locator('[data-site-edit-key="dashboard.rota_today.heading"]').textContent(), 'On rota today');
    await checkNoticeOrder(page, 6, width);
    if (process.env.ERC_OVERVIEW_OUTPUT && [1440, 390].includes(width)) await section.screenshot({ path: resolve(process.env.ERC_OVERVIEW_OUTPUT, `overview-rota-compact-${width}.png`) });
    if (process.env.ERC_OVERVIEW_OUTPUT && [1440, 390].includes(width)) await page.locator('[aria-labelledby="dashboard-notices-title"]').screenshot({ path: resolve(process.env.ERC_OVERVIEW_OUTPUT, `overview-notice-order-${width}.png`) });
    assert.deepEqual(await section.evaluate(node => {
      const frame = node.getBoundingClientRect();
      const failures = [...node.querySelectorAll('article, .dynamic-shift')].filter(item => item.scrollWidth > item.clientWidth + 1)
        .map(item => ({ text: item.textContent.trim(), width: item.clientWidth, scroll: item.scrollWidth }));
      if (frame.right > innerWidth || node.scrollWidth > node.clientWidth + 1) failures.push({ section: frame.right, viewport: innerWidth, width: node.clientWidth, scroll: node.scrollWidth });
      return failures;
    }), [], 'Names, display codes and audit summaries must not overflow the compact layout.');
    for (const env of [{ ERC_DASHBOARD_PERSONAL_TRAIL: '1' }, { ERC_DASHBOARD_EMPTY_ROTA: '1' }]) {
      await page.locator('.page-content').evaluate((node, markup) => { node.outerHTML = markup; }, fixture('dashboard-rota-fixture.php', env));
      if (env.ERC_DASHBOARD_PERSONAL_TRAIL) { assert.equal(await section.locator('.activity-panel .eyebrow').textContent(), 'YOUR AUDIT TRAIL'); await checkAuditDates(page, width); }
      else {
        assert.equal(await section.locator('.empty-state').count(), 2);
        assert.equal(await section.locator('.today-list article, .activity-list article').count(), 0);
        const emptyHeight = await section.evaluate(node => node.getBoundingClientRect().height);
        await section.evaluate(node => node.classList.remove('dashboard-rota-section'));
        const originalEmptyHeight = await section.evaluate(node => node.getBoundingClientRect().height);
        await section.evaluate(node => node.classList.add('dashboard-rota-section'));
        assert.ok(emptyHeight < originalEmptyHeight * 0.85, `Empty panels should not leave large blank areas: ${emptyHeight} vs ${originalEmptyHeight}.`);
      }
    }
    for (const count of [0, 1, 2, 3, 6]) {
      await page.locator('.page-content').evaluate((node, markup) => { node.outerHTML = markup; }, fixture('dashboard-rota-fixture.php', {
        ERC_DASHBOARD_NOTICE_COUNT: String(count), ERC_DASHBOARD_NOTICE_STYLES: '1',
      }));
      await checkNoticeOrder(page, count, width);
      assert.equal(await page.locator('[aria-labelledby="dashboard-notices-title"]').count(), count ? 1 : 0);
      if (count) assert.equal(await page.locator('.dashboard-notice').first().getAttribute('href'), '/tools/notice-board?month=2026-10&entry_alert=1#notice-1530');
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Overview ${width}px: compact Rota preserved; notice numbering, top-right red circles, priority/unread styles, 0/1/2/3/6 notices and no overlaps passed.`);
  }
} finally { await browser.close(); }
