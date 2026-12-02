import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const render = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], {
  encoding: 'utf8', env: { ...process.env, ...env },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const output = resolve(root, 'tmp/message-action-settings');
await mkdir(output, { recursive: true });
try {
  // Exercise the real Site Settings form and serializer, at small and large sizes.
  for (const width of [1280, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent(render('message-action-settings-fixture.php', { ERC_POLICY_EDIT: '0' }));
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      window.__calls = [];
      window.__toasts = [];
      window.__fail = true;
      window.ERCHub = {
        api: async (path, options) => {
          window.__calls.push({ path, options });
          if (window.__fail) throw new Error('Test save failure');
          return { ok: true };
        },
        toast: (...args) => window.__toasts.push(args),
      };
      const originalTimeout = window.setTimeout;
      window.setTimeout = (callback, delay, ...args) => delay === 240 ? 0 : originalTimeout(callback, delay, ...args);
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/site-settings.js') });
    const calendarForm = page.locator('[data-site-event-calendar-form]');
    const badges = calendarForm.locator('[name="event_calendar_show_rota_badges_without_access"]');
    const managerLinks = calendarForm.locator('[name="event_calendar_allow_manager_rota_links"]');
    const strippedCalendar = calendarForm.locator('[name="event_calendar_allow_stripped_access"]');
    assert.equal(await badges.isChecked(), true);
    assert.equal(await managerLinks.isChecked(), true);
    assert.equal(await strippedCalendar.isChecked(), false);
    await managerLinks.setChecked(false, { force: true });
    await calendarForm.locator('[type="submit"]').click();
    const calendarRequest = await page.evaluate(() => window.__calls.at(-1));
    assert.equal(calendarRequest.path, '/api/admin/site-settings/event-calendar');
    assert.deepEqual(calendarRequest.options.body, {
      event_calendar_show_rota_badges_without_access: true,
      event_calendar_allow_manager_rota_links: false,
      event_calendar_allow_stripped_access: false,
    });
    await page.evaluate(() => { window.__fail = false; });
    await strippedCalendar.setChecked(true, { force: true });
    assert.equal(await badges.isChecked(), false);
    assert.equal(await badges.isDisabled(), true);
    await calendarForm.locator('[type="submit"]').click();
    assert.deepEqual(await page.evaluate(() => window.__calls.at(-1).options.body), {
      event_calendar_show_rota_badges_without_access: false,
      event_calendar_allow_manager_rota_links: false,
      event_calendar_allow_stripped_access: true,
    });
    await strippedCalendar.setChecked(false, { force: true });
    assert.equal(await badges.isEnabled(), true);
    assert.ok(await calendarForm.evaluate(node => node.scrollWidth <= node.clientWidth + 1));
    const hoursForm = page.locator('[data-site-hours-tracker-form]');
    const offset = hoursForm.locator('[name="hours_tracker_offset_peer_balances"]');
    assert.equal(await offset.isChecked(), true, 'Peer offsets must be enabled by default.');
    for (const enabled of [false, true]) {
      await offset.setChecked(enabled, { force: true });
      await hoursForm.getByRole('button', { name: 'Save Hours Tracker Settings' }).click();
      const request = await page.evaluate(() => window.__calls.at(-1));
      assert.equal(request.path, '/api/admin/site-settings/hours-tracker');
      assert.deepEqual(request.options.body, { hours_tracker_offset_peer_balances: enabled });
    }
    assert.ok(await hoursForm.evaluate(node => node.scrollWidth <= node.clientWidth + 1));
    await page.evaluate(() => { window.__fail = true; });
    const form = page.locator('[data-site-message-form]');
    const edit = form.locator('[name="message_allow_edit"]');
    const remove = form.locator('[name="message_allow_delete"]');
    const groups = form.locator('[name="message_groups_on_approval"]');
    assert.equal(await form.locator('legend').innerText(), 'Messages');
    assert.equal(await edit.isChecked(), false);
    assert.equal(await remove.isChecked(), true);
    assert.equal(await groups.isChecked(), false);
    assert.equal(await groups.locator('..').locator('strong').innerText(), 'Groups on Approval');
    for (const [allowEdit, allowDelete, groupsOnApproval] of [[false, false, true], [true, false, false], [false, true, true], [true, true, false]]) {
      await edit.setChecked(allowEdit, { force: true });
      await remove.setChecked(allowDelete, { force: true });
      await groups.setChecked(groupsOnApproval, { force: true });
      await form.locator('[type="submit"]').click();
      await page.waitForFunction(() => !document.querySelector('[data-site-message-form] [type="submit"]').disabled);
      const request = await page.evaluate(() => window.__calls.at(-1));
      assert.equal(request.path, '/api/admin/site-settings/private-messages');
      assert.equal(request.options.body.message_allow_edit, allowEdit);
      assert.equal(request.options.body.message_allow_delete, allowDelete);
      assert.equal(request.options.body.message_groups_on_approval, groupsOnApproval);
      assert.equal(request.options.body.message_image_uploads_enabled, true);
      assert.equal(request.options.body.message_link_previews, true);
    }
    await page.evaluate(() => { window.__fail = false; });
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__toasts.at(-1)[0] === 'Private Message settings saved');
    await form.scrollIntoViewIfNeeded();
    const overflowing = await form.evaluate(node => [...node.querySelectorAll('fieldset,label,input,button')]
      .filter(el => el.getBoundingClientRect().width > 2)
      .some(el => el.getBoundingClientRect().right > node.getBoundingClientRect().right + 1));
    assert.equal(overflowing, false, `Settings overflow at ${width}px`);
    await form.screenshot({ path: resolve(output, `settings-${width}.png`) });
    assert.deepEqual(errors, []);
    await page.close();
  }

  for (const variant of ['full', 'admin', 'view', 'edit', 'delete']) {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const markup = render('test_observer_messages_render.php', { ERC_OBSERVER_MESSAGE_FIXTURE: variant });
    await page.route('http://message-policy.local/**', route => route.fulfill({ contentType: 'text/html', body: markup }));
    await page.goto('http://message-policy.local/messages?conversation=42');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      window.__policy = { allow_edit: false, allow_delete: false };
      const template = document.querySelector('[data-message-state]');
      template.content.textContent = JSON.stringify({ ...JSON.parse(template.content.textContent), action_settings: window.__policy });
      const conversation = { id: 42, other_user_id: 8, other_name: 'Leroy', other_position: 'ERC', other_active: true, other_typing: false };
      const messages = [
        { id: 10, sender_user_id: 7, sender_name: 'Me', is_mine: true, body: 'My message', selection_token: 'a'.repeat(64), created_at: '2026-10-26T09:00:00Z' },
        { id: 11, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, body: 'Their message', selection_token: 'b'.repeat(64), created_at: '2026-10-26T09:01:00Z' },
      ];
      window.__calls = [];
      window.ERCHub = { ...window.ERCHub,
        url: path => `http://message-policy.local${path}`, applyAvatar: () => {}, formatRelative: () => 'Now', toast: () => {},
        api: async (path, options = {}) => {
          window.__calls.push({ path, options });
          if (path === '/api/messages/42') return { data: { conversation, messages, last_message_id: 11 } };
          if (path === '/api/messages') return { data: { conversations: [], users: [], unread_count: 0, action_settings: { ...window.__policy } } };
          return { ok: true, data: [], unread_count: 0 };
        },
      };
      window.ERCHubLinkPreviews = { create: () => ({ close: () => {}, inline: () => {} }), linkifyPlainText: (node, text) => { node.textContent = text; } };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
    await page.waitForSelector('[data-message-id="10"]');
    const hasEditAccess = ['full', 'admin', 'edit'].includes(variant);
    const hasDeleteAccess = ['full', 'admin', 'delete'].includes(variant);
    const hasSendAccess = ['full', 'admin'].includes(variant);
    assert.equal(await page.locator('[data-edit-message]').count(), 0);
    assert.equal(await page.locator('[data-delete-message]').count(), 0);
    for (const [allowEdit, allowDelete] of [[true, false], [false, true], [false, false], [true, true]]) {
      await page.evaluate(policy => {
        window.__policy = policy;
        document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
      }, { allow_edit: allowEdit, allow_delete: allowDelete });
      await page.waitForFunction(expected =>
        document.querySelectorAll('[data-edit-message]').length === Number(expected.edit)
        && document.querySelectorAll('[data-delete-message]').length === Number(expected.remove),
        { edit: allowEdit && hasEditAccess, remove: allowDelete && hasDeleteAccess });
      if (hasDeleteAccess || hasSendAccess) {
        assert.equal(await page.locator('[data-message-selection-toggle]').isVisible(), hasSendAccess || allowDelete);
        assert.equal(await page.locator('[data-message-selection-delete]').evaluate(node => node.hidden), !allowDelete);
      }
      if (hasDeleteAccess) assert.equal(await page.locator('[data-thread-delete]').isVisible(), true, 'Message policy hid private Delete chat');
    }
    if (hasEditAccess) {
      if (hasSendAccess) await page.locator('[data-message-input]').fill('Draft before editing');
      await page.locator('[data-edit-message="10"]').click();
      await page.locator('[data-message-input]').fill('Unsent edit');
      await page.evaluate(() => {
        window.__policy = { allow_edit: false, allow_delete: false };
        document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
      });
      await page.waitForFunction(() => !document.querySelector('[data-edit-message]'));
      assert.equal(await page.locator('[data-message-edit-draft]').isHidden(), true);
      assert.equal(await page.locator('[data-message-input]').inputValue(), hasSendAccess ? 'Draft before editing' : '');
      assert.equal(await page.locator('[data-message-composer]').isVisible(), hasSendAccess);
    }
    assert.equal(await page.evaluate(() => window.__calls.some(call => call.options.method === 'POST' && /\/(edit|delete)$/.test(call.path))), false, 'Policy updates submitted an edit or deletion');
    assert.deepEqual(errors, [], `${variant} JavaScript errors`);
    await page.close();
  }
  console.log('Message action settings UI: responsive form, independent saves, live off/on controls, restored drafts and Observer/Admin permissions passed.');
} finally {
  await browser.close();
}
