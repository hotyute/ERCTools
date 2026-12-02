import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const render = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const adminMarkup = render('test_observer_messages_render.php', { ERC_OBSERVER_MESSAGE_FIXTURE: 'admin' });
const staffMarkup = render('test_observer_messages_render.php', { ERC_OBSERVER_MESSAGE_FIXTURE: 'full' });
const hoursMarkup = render('test_site_navigation.php', { ERC_HOURS_TRACKER_FIXTURE: '1', ERC_HOURS_TRACKER_MANAGER: '1' });
const output = resolve(root, 'tmp/message-admin-popup');
await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const styleSignature = node => {
  const style = getComputedStyle(node);
  return { background: style.backgroundImage, colour: style.color, borderColour: style.borderColor, radius: style.borderRadius, fontSize: style.fontSize, fontWeight: style.fontWeight };
};
async function fixture(width, query = '', admin = true, reducedMotion = 'no-preference') {
  const page = await browser.newPage({ viewport: { width, height: 850 }, reducedMotion });
  const errors = []; page.on('pageerror', error => errors.push(error.message));
  await page.route('http://message-admin.local/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: admin ? adminMarkup : staffMarkup }));
  await page.goto(`http://message-admin.local/messages${query}`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    const request = id => ({ id, group_name: `Operations Group ${id}`, requester_name: 'Colleague', created_at: '2026-10-26T10:00:00Z', recipient_names: ['Sam', 'Another Colleague'] });
    window.__requests = [request(1), request(2)];
    window.__reportCount = 1;
    window.__calls = [];
    const template = document.querySelector('[data-message-state]');
    template.content.textContent = JSON.stringify({ ...JSON.parse(template.content.textContent), group_requests: window.__requests });
    window.ERCHub = { ...window.ERCHub, url: path => `http://message-admin.local${path}`, applyAvatar: () => {}, formatRelative: () => 'Now', toast: () => {}, confirm: async () => true,
      api: async (path, options = {}) => {
        window.__calls.push({ path, options });
        if (path === '/api/messages') return { data: { conversations: [], users: [], unread_count: 0, group_requests: [...window.__requests], open_report_count: window.__reportCount } };
        if (path === '/api/messages/42') return { data: { conversation: { id: 42, other_name: 'Colleague', other_active: true, other_user_id: 8 }, messages: [{ id: 10, body: 'Existing message', is_mine: true, created_at: '2026-10-26T09:00:00Z' }] } };
        if (path === '/api/messages/reports') return { data: window.__reportCount ? [{ id: 5, sender_name: 'Colleague', reporter_name: 'Another Colleague', message_snapshot: 'Reported message only', reason: 'Review this report', created_at: '2026-10-26T10:00:00Z' }] : [], open_count: window.__reportCount };
        if (path === '/api/messages/admin/groups') return { data: { groups: [], accounts: [] } };
        if (path === '/api/messages/reports/5/review') { window.__reportCount = 0; return { open_count: 0 }; }
        if (/\/group-requests\/\d+\/(approve|reject)$/.test(path)) { const id = Number(path.split('/').at(-2)); window.__requests = window.__requests.filter(item => item.id !== id); return { ok: true }; }
        return { ok: true, unread_count: 0, data: [] };
      },
    };
    window.ERCHubLinkPreviews = { create: () => ({ close: () => {}, inline: () => {} }), linkifyPlainText: (node, text) => { node.textContent = text; } };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
  await page.waitForSelector('[data-message-id="10"]');
  return { page, errors };
}
try {
  for (const [width, motion] of [[1280, 'no-preference'], [768, 'no-preference'], [390, 'no-preference'], [320, 'reduce']]) {
    const { page, errors } = await fixture(width, '', true, motion);
    const button = page.locator('[data-open-message-admin]');
    const dialog = page.locator('[data-message-admin-dialog]');
    const tabs = dialog.locator('[role="tab"]');
    assert.equal(await page.locator('[data-open-group-requests], [data-open-reports], [data-reports-dialog]').count(), 0, 'Old admin toolbar buttons/popups remain');
    assert.equal(await button.locator('[data-message-admin-count]').innerText(), '3');
    await page.locator('[data-message-input]').fill('Unsent Chat Draft');
    await button.click();
    await dialog.waitFor({ state: 'visible' });
    assert.equal(await tabs.count(), 3);
    assert.equal(await tabs.nth(0).getAttribute('aria-selected'), 'true');
    assert.equal(await page.evaluate(() => window.__calls.filter(call => call.path === '/api/messages/reports').length), 0, 'Reports were fetched before opening their tab');
    const reference = await browser.newPage({ viewport: { width, height: 850 } });
    await reference.setContent(hoursMarkup);
    await reference.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    const header = await dialog.locator('.dialog-head').evaluate(styleSignature);
    const hoursHeader = await reference.locator('[data-hours-dialog] .dialog-head').evaluate(styleSignature);
    // The admin header is a direct dialog child, so it inherits the shell corners.
    delete header.radius; delete hoursHeader.radius;
    assert.deepEqual(header, hoursHeader, 'Header must match the Hours Tracker');
    assert.deepEqual(await tabs.nth(0).evaluate(styleSignature), await reference.locator('[data-hours-tab="mine"]').evaluate(styleSignature), 'Active tabs must match the Hours Tracker');
    assert.deepEqual(await dialog.locator('.dialog-body').evaluate(styleSignature), await reference.locator('.hours-tracker-body').evaluate(styleSignature), 'Panel background must match the Hours Tracker');
    await reference.close();
    await tabs.nth(0).focus(); await page.keyboard.press('ArrowRight');
    assert.equal(await tabs.nth(1).getAttribute('aria-selected'), 'true');
    await page.keyboard.press('ArrowRight');
    await page.waitForSelector('.message-report-card');
    assert.equal(await tabs.nth(2).getAttribute('aria-selected'), 'true');
    assert.equal(await tabs.nth(2).evaluate(node => document.activeElement === node), true);
    assert.equal(await dialog.locator('[data-message-admin-panel="group-requests"]').isHidden(), true);
    await page.getByRole('button', { name: 'Mark Reviewed' }).click();
    await page.waitForFunction(() => document.querySelector('[data-message-admin-count]').textContent === '2');
    await page.evaluate(() => {
      window.__requests.push({ id: 3, group_name: 'New Live Group Request', requester_name: 'Colleague', created_at: '2026-10-26T10:00:00Z', recipient_names: ['Sam', 'Other'] });
      document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-message-admin-tab="group-requests"] [data-group-request-count]').textContent === '3');
    assert.equal(await tabs.nth(2).getAttribute('aria-selected'), 'true', 'Live refresh reset the selected tab');
    assert.equal(await button.locator('[data-message-admin-count]').innerText(), '3');
    await tabs.nth(2).focus(); await page.keyboard.press('Home');
    assert.equal(await tabs.nth(0).getAttribute('aria-selected'), 'true');
    await page.keyboard.press('End');
    assert.equal(await tabs.nth(2).getAttribute('aria-selected'), 'true');
    await page.keyboard.press('ArrowRight');
    assert.equal(await tabs.nth(0).getAttribute('aria-selected'), 'true', 'Arrow keys must wrap');
    await dialog.evaluate(async node => { await Promise.all(node.getAnimations({ subtree: true }).map(animation => animation.finished.catch(() => {}))); });
    await dialog.screenshot({ path: resolve(output, `admin-${width}.png`) });
    const assertBounds = async () => {
      const bounds = await dialog.evaluate(node => {
        const rect = node.getBoundingClientRect(); const footer = node.querySelector('.dialog-foot').getBoundingClientRect();
        return { left: rect.left, right: rect.right, bottom: rect.bottom, footer: footer.bottom, scroll: node.scrollWidth, client: node.clientWidth, height: window.innerHeight };
      });
      assert.ok(bounds.left >= -1 && bounds.right <= width + 1 && bounds.bottom <= bounds.height + 1 && bounds.footer <= bounds.bottom + 1 && bounds.scroll <= bounds.client + 1, `Popup/foot overflow at ${width}: ${JSON.stringify(bounds)}`);
      assert.ok(await dialog.locator('.dialog-foot [data-message-admin-close]').isVisible());
    };
    await assertBounds();
    await dialog.locator('[data-group-request-id="1"] [data-group-request-decision="approve"]').click();
    await page.waitForFunction(() => document.querySelector('[data-message-admin-count]').textContent === '2');
    await dialog.locator('.dialog-foot [data-message-admin-close]').click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(await page.locator('[data-message-input]').inputValue(), 'Unsent Chat Draft');
    await button.click();
    await page.setViewportSize({ width, height: 460 });
    await assertBounds();
    // Large text must wrap without letting the tab counts/buttons escape the popup.
    await page.addStyleTag({ content: ':root { --font-ui: 26px; --font-caption: 24px; --font-micro: 20px; }' });
    await assertBounds();
    assert.deepEqual(errors, []);
    console.log(`${width}px (${motion}): shared Hours Tracker styling, tabs/keyboard, lazy reports, reviews, live badges, preserved drafts, short viewport and large text passed.`);
    await page.close();
  }
  for (const [query, expected] of [['?reports=1', 'reports'], ['?group-requests=1', 'group-requests']]) {
    const { page, errors } = await fixture(390, query);
    await page.locator('[data-message-admin-dialog]').waitFor({ state: 'visible' });
    assert.equal(await page.locator(`[data-message-admin-tab="${expected}"]`).getAttribute('aria-selected'), 'true', 'Existing notification deep link opened the wrong tab');
    assert.deepEqual(errors, []); await page.close();
  }
  const { page, errors } = await fixture(390, '?reports=1', false);
  assert.equal(await page.locator('[data-open-message-admin], [data-message-admin-dialog], [data-reports-list]').count(), 0, 'Non-administrator received admin tools');
  await page.locator('[data-open-group-requests]').click();
  assert.equal(await page.locator('[data-group-requests-dialog] h2').innerText(), 'My Group Requests');
  assert.equal(await page.locator('[data-group-request-decision]').count(), 0, 'Personal request view has approval controls');
  assert.deepEqual(errors, []); await page.close();
} finally { await browser.close(); }
