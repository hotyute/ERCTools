import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { createServer } from 'node:net';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const php = 'D:/Tools/php-8.5.11/php.exe';
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jBlsAAAAASUVORK5CYII=', 'base64');

// A real multipart upload exercises PHP's is_uploaded_file/move_uploaded_file checks.
async function checkUploads() {
  const socket = createServer();
  await new Promise((resolve) => socket.listen(0, '127.0.0.1', resolve));
  const port = socket.address().port;
  await new Promise((resolve) => socket.close(resolve));
  const server = spawn(php, ['-d', 'post_max_size=35M', '-d', 'upload_max_filesize=30M', '-S', `127.0.0.1:${port}`, resolve(root, 'tests/test_private_message_recipients.php')], { cwd: root, windowsHide: true });
  let output = '';
  server.stdout.on('data', (chunk) => { output += chunk; });
  server.stderr.on('data', (chunk) => { output += chunk; });
  const url = `http://127.0.0.1:${port}/`;
  try {
    let ready = false;
    for (let attempt = 0; attempt < 50; attempt++) {
      try { ready = (await fetch(url)).ok; } catch {}
      if (ready) break;
      await new Promise((resolve) => setTimeout(resolve, 100));
    }
    assert.ok(ready, `PHP fixture did not start: ${output}`);
    for (const [name, type, bytes] of [['photo.png', 'image/png', png], ['briefing.txt', 'text/plain', Buffer.from('Private attachment for each recipient')]]) {
      const body = new FormData();
      body.append('attachment', new Blob([bytes], { type }), name);
      const response = await fetch(url, { method: 'POST', body });
      const text = await response.text();
      assert.equal(response.status, 200, `${name}: ${text}\n${output}`);
      assert.match(text, /rollback checks passed/, `${name}: ${text}`);
      assert.doesNotMatch(text, /Warning|Deprecated|Fatal error/);
    }
    for (const reply of [false, true]) {
      const body = new FormData();
      body.append('attachments[]', new Blob([png], { type: 'image/png' }), 'photo.png');
      body.append('attachments[]', new Blob(['Private briefing'], { type: 'text/plain' }), 'briefing.txt');
      if (reply) body.append('reply_batch', '1');
      const response = await fetch(url, { method: 'POST', body });
      const text = await response.text();
      assert.equal(response.status, 200, text);
      assert.match(text, /rollback checks passed/, text);
      assert.doesNotMatch(text, /Warning|Deprecated|Fatal error/);
    }
    const oversized = new FormData();
    oversized.append('expect_error', 'total');
    const large = Buffer.alloc(16 * 1024 * 1024, 'x');
    oversized.append('attachments[]', new Blob([large], { type: 'text/plain' }), 'one.txt');
    oversized.append('attachments[]', new Blob([large], { type: 'text/plain' }), 'two.txt');
    const limitResponse = await fetch(url, { method: 'POST', body: oversized });
    assert.match(await limitResponse.text(), /Aggregate attachment limit checks passed/);
    console.log('Real photo/file uploads: private copies, deletion isolation, single-send compatibility, and failed-batch cleanup passed.');
  } finally {
    const ended = new Promise((resolve) => server.once('exit', resolve));
    server.kill();
    await ended;
  }
}

const markup = execFileSync(php, [resolve(root, 'tests/test_observer_messages_render.php')], {
  env: { ...process.env, ERC_OBSERVER_MESSAGE_FIXTURE: 'bulk' }, encoding: 'utf8',
});

async function checkBrowser(browser, width) {
  const page = await browser.newPage({ viewport: { width, height: 900 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('http://message-recipients.local/**', (route) => route.fulfill({ status: 200,
    contentType: 'text/html', body: `<!doctype html><html><body>${markup}</body></html>` }));
  await page.goto('http://message-recipients.local/messages?conversation=42');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await page.evaluate(() => {
    const conversation = { id: 42, other_name: 'Leroy', other_username: 'leroy', other_position: 'ERC',
      other_user_id: 8, other_active: true, blocked_by_me: false, blocked_for_me: false,
      last_read_message_id: 0, other_last_read_message_id: 0, last_message: 'Hello', unread_count: 0 };
    const detail = () => ({ conversation, messages: [{ id: 11, sender_user_id: 8, sender_name: 'Leroy', is_mine: false,
      is_deleted: false, body: 'Reply to this', has_image: false, like_count: 0, created_at: '2026-10-02T10:00:00Z' }], last_message_id: 11 });
    window.__posts = [];
    window.__toasts = [];
    window.__attachmentRequests = [];
    window.ERCHub = { ...window.ERCHub,
      url: (path) => `http://message-recipients.local${path}`,
      formatRelative: () => 'Now', applyAvatar: (node) => node,
      toast: (...args) => window.__toasts.push(args),
      showDialog: (dialog) => dialog.showModal(), closeDialog: (dialog) => dialog.close(),
      api: async (path, options = {}) => {
        if (options.method === 'POST' && ['/api/messages', '/api/messages/42'].includes(path) && options.body instanceof FormData) {
          const files = options.body.has('attachments[]') ? options.body.getAll('attachments[]') : options.body.has('attachment') ? [options.body.get('attachment')] : [];
          window.__attachmentRequests.push({ path, files: files.map((file) => file.name), message: options.body.get('message'), reply: options.body.get('reply_to_message_id') });
          if (window.__failAttachmentSend) { window.__failAttachmentSend = false; throw new Error('Simulated upload failure'); }
        }
        if (path === '/api/messages' && options.method === 'POST') {
          const file = options.body.get('attachment');
          window.__posts.push({ ids: options.body.getAll('recipient_user_ids[]'), message: options.body.get('message'),
            file: file ? { name: file.name, size: file.size, type: file.type } : null });
          if (window.__failSend) { window.__failSend = false; throw new Error('This person is not currently receiving messages'); }
          if (window.__delaySend) await new Promise((resolve) => { window.__finishSend = resolve; });
          window.__sent = true;
          return { ok: true, conversation_id: 42, data: detail() };
        }
        if (path === '/api/messages/42') return { ok: true, data: detail() };
        if (path === '/api/messages') {
          if (window.__sent && window.__failInbox) throw new Error('Refresh unavailable');
          return { ok: true, data: { conversations: window.__sent ? [conversation, { ...conversation, id: 43, other_name: 'Mick', other_user_id: 9 }] : [conversation],
            users: [], unread_count: 0, link_previews_enabled: true } };
        }
        return { ok: true };
      },
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/link-previews.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
  const dialog = page.locator('[data-compose-dialog]');
  const submit = dialog.locator('[data-compose-submit]');
  const recipient = (id) => dialog.locator(`[data-recipient-option]:has(input[value="${id}"])`);
  const chosen = () => dialog.locator('input[name="recipient_user_ids[]"]:checked').count();
  await page.locator('[data-new-message]').click();
  assert.equal(await dialog.evaluate((node) => node.open), true);
  assert.equal(await chosen(), 0);
  assert.equal(await submit.isDisabled(), true);
  await dialog.locator('[data-compose-message]').fill('Private briefing');
  await recipient(8).click();
  await dialog.locator('[data-recipient-search]').fill('mick');
  await recipient(9).click();
  assert.equal(await chosen(), 2, 'Searching must retain recipients selected earlier.');
  assert.equal(await dialog.locator('[data-recipient-total]').innerText(), '2 selected');
  assert.equal(await submit.innerText(), 'Send to 2');
  await dialog.locator('[data-recipient-search]').fill('');
  await dialog.locator('[data-compose-image]').setInputFiles({ name: 'photo.png', mimeType: 'image/png', buffer: png });
  await page.evaluate(() => { window.__failSend = true; });
  await submit.click();
  await page.waitForFunction(() => window.__posts.length === 1 && document.querySelector('[data-compose-form]').getAttribute('aria-busy') === 'false');
  assert.equal(await chosen(), 2, 'A failed send must retain the selection.');
  assert.equal(await dialog.locator('[data-compose-message]').inputValue(), 'Private briefing');
  assert.equal(await dialog.locator('[data-compose-image-name]').innerText(), 'photo.png');
  assert.equal(await dialog.evaluate((node) => node.open), true);
  await page.evaluate(() => { window.__delaySend = true; });
  await submit.click();
  await page.waitForFunction(() => !!window.__finishSend);
  assert.equal(await submit.isDisabled(), true);
  assert.equal(await recipient(8).locator('input').isDisabled(), true);
  assert.equal(await dialog.locator('[data-compose-message]').evaluate((node) => node.readOnly), true);
  await page.keyboard.press('Escape');
  assert.equal(await dialog.evaluate((node) => node.open), true, 'An in-flight send cannot be cancelled ambiguously.');
  await dialog.locator('[data-compose-form]').evaluate((form) => form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true })));
  assert.equal(await page.evaluate(() => window.__posts.length), 2, 'Duplicate submissions must be prevented.');
  await page.evaluate(() => { window.__finishSend(); window.__delaySend = false; });
  await page.waitForFunction(() => !document.querySelector('[data-compose-dialog]').open);
  assert.deepEqual(await page.evaluate(() => window.__posts[1]), { ids: ['8', '9'], message: 'Private briefing', file: { name: 'photo.png', size: png.length, type: 'image/png' } });
  assert.ok(await page.evaluate(() => window.__toasts.some((toast) => toast[1].includes('Sent separately to 2 people'))));

  // A second send needs no page refresh; attachment-only sending remains supported.
  await page.locator('[data-new-message]').click();
  assert.equal(await chosen(), 0);
  assert.equal(await dialog.locator('[data-compose-image-draft]').isHidden(), true);
  await recipient(8).click();
  await recipient(10).click();
  await dialog.locator('[data-recipient-search]').fill('jeff');
  await dialog.locator('[data-recipient-clear]').click();
  assert.equal(await chosen(), 0, 'Clear selection must also clear filtered-out people.');
  await recipient(10).click();
  await dialog.locator('[data-compose-image]').setInputFiles({ name: 'briefing.txt', mimeType: 'text/plain', buffer: Buffer.from('Briefing') });
  assert.equal(await submit.isDisabled(), false);
  await page.evaluate(() => { window.__failInbox = true; });
  await submit.click();
  await page.waitForFunction(() => !document.querySelector('[data-compose-dialog]').open);
  await page.waitForFunction(() => document.querySelector('[data-compose-form]').getAttribute('aria-busy') === 'false');
  assert.deepEqual(await page.evaluate(() => window.__posts[2].ids), ['10']);
  assert.equal(await page.evaluate(() => window.__posts[2].message), '');
  assert.equal(await page.evaluate(() => window.__toasts.filter((toast) => toast[0] === 'Message Not Sent').length), 1,
    'An inbox refresh failure must not imply an already delivered message failed.');
  assert.deepEqual(errors, [], `${width}px: browser exceptions`);
  // Inspect the open popup at both desktop and phone widths.
  await page.locator('[data-new-message]').click();
  const openBounds = await dialog.evaluate((node) => { const rect = node.getBoundingClientRect(); return { left: rect.left, right: rect.right, scroll: node.scrollWidth, width: node.clientWidth }; });
  assert.ok(openBounds.left >= -1 && openBounds.right <= width + 1 && openBounds.scroll <= openBounds.width + 1, `Popup overflows at ${width}px: ${JSON.stringify(openBounds)}`);
  await recipient(8).click();
  assert.equal(await dialog.locator('[data-compose-image]').getAttribute('multiple'), '');
  const files = [
    { name: 'photo.png', mimeType: 'image/png', buffer: png },
    { name: 'briefing.txt', mimeType: 'text/plain', buffer: Buffer.from('Briefing') },
    { name: 'remove.txt', mimeType: 'text/plain', buffer: Buffer.from('Remove me') },
  ];
  await dialog.locator('[data-compose-image]').setInputFiles(files);
  assert.equal(await dialog.locator('[data-compose-image-name]').count(), 3);
  await dialog.getByRole('button', { name: 'Remove remove.txt', exact: true }).click();
  assert.equal(await dialog.locator('[data-compose-image-name]').count(), 2);
  await dialog.locator('[data-compose-image]').setInputFiles({ name: 'empty.txt', mimeType: 'text/plain', buffer: Buffer.alloc(0) });
  assert.equal(await dialog.locator('[data-compose-image-name]').count(), 2, 'An invalid selection must not discard queued files.');
  await page.evaluate(() => { window.__failAttachmentSend = true; });
  await submit.click();
  await page.waitForFunction(() => document.querySelector('[data-compose-form]').getAttribute('aria-busy') === 'false');
  assert.equal(await dialog.locator('[data-compose-image-name]').count(), 2, 'An upload failure must retain every queued file.');
  await submit.click();
  await page.waitForFunction(() => !document.querySelector('[data-compose-dialog]').open);
  assert.deepEqual(await page.evaluate(() => window.__attachmentRequests.at(-1).files), ['photo.png', 'briefing.txt']);
  await page.locator('[data-message-image]').setInputFiles(files.slice(0, 2));
  assert.equal(await page.locator('[data-message-image-name]').count(), 2);
  await page.locator('[data-message-input]').fill('Batch caption');
  await page.locator('[data-reply-message="11"]').click();
  await page.locator('[data-message-send]').click();
  await page.waitForFunction(() => document.querySelector('[data-message-image-draft]').hidden && !document.querySelector('[data-message-input]').readOnly);
  assert.deepEqual(await page.evaluate(() => window.__attachmentRequests.at(-1)), { path: '/api/messages/42', files: ['photo.png', 'briefing.txt'], message: 'Batch caption', reply: '11' });
  await page.evaluate(() => {
    const clipboard = new DataTransfer();
    clipboard.items.add(new File(['one'], 'one.txt', { type: 'text/plain' }));
    clipboard.items.add(new File(['two'], 'two.txt', { type: 'text/plain' }));
    document.querySelector('[data-message-input]').dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: clipboard }));
  });
  assert.equal(await page.locator('[data-message-image-name]').count(), 2, 'Pasting multiple files must queue them all.');
  assert.deepEqual(errors, [], `${width}px: multi-attachment browser exceptions`);
  await page.close();
  console.log(`${width}px: multiple-file selection/paste/removal, batch replies, failure retry, separate recipients, and repeated sends passed.`);
}

await checkUploads();
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });
try {
  await checkBrowser(browser, 1200);
  await checkBrowser(browser, 390);
} finally {
  await browser.close();
}
