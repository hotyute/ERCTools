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
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

async function testVariant(variant, width = 1200) {
  const markup = execFileSync(php, [resolve(root, 'tests/test_observer_messages_render.php')], {
    env: { ...process.env, ERC_OBSERVER_MESSAGE_FIXTURE: variant }, encoding: 'utf8',
  });
  const page = await browser.newPage({ viewport: { width, height: 820 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('http://message-safety.local/**', (route) => route.fulfill({
    status: 200, contentType: 'text/html', body: `<!doctype html><html><body>${markup}</body></html>`,
  }));
  await page.route('https://www.youtube-nocookie.com/**', (route) => route.fulfill({
    status: 200, contentType: 'text/html', body: '<!doctype html><title>Video player</title>',
  }));
  await page.goto('http://message-safety.local/messages?conversation=42');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await page.evaluate(() => {
    const conversation = {
      id: 42, other_name: 'Leroy', other_username: 'leroy', other_position: 'ERC',
      other_user_id: 8, other_active: true, blocked_by_me: false, blocked_for_me: false,
      other_typing: false, last_read_message_id: 0, other_last_read_message_id: 0,
    };
    window.__conversation = conversation;
    const messages = [
      { id: 10, sender_user_id: 7, sender_name: 'Me', is_mine: true, is_deleted: false,
        body: 'Hello', has_image: false, like_count: 1, liked_by_me: false, reported_by_me: false, created_at: '2026-09-28T09:00:00Z' },
      { id: 11, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, is_deleted: false,
        body: 'Their answer', has_image: false, like_count: 0, liked_by_me: false, reported_by_me: false, created_at: '2026-09-28T09:01:00Z' },
      { id: 12, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, is_deleted: false,
        body: '', has_image: true, image_available: true, image_id: 12, image_mime_type: 'audio/mpeg', image_original_name: 'Briefing.mp3', image_byte_size: 2048, like_count: 0, created_at: '2026-09-28T09:02:00Z' },
      { id: 13, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, is_deleted: false,
        body: '', has_image: true, image_available: true, image_id: 13, image_mime_type: 'video/mp4', image_original_name: 'Clip.mp4', image_byte_size: 4096, like_count: 0, created_at: '2026-09-28T09:03:00Z' },
      { id: 14, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, is_deleted: false,
        body: 'https://example.com/page https://youtu.be/dQw4w9WgXcQ', has_image: false, like_count: 0, created_at: '2026-09-28T09:04:00Z' },
    ];
    window.__messages = messages;
    const detail = () => ({ conversation: { ...conversation }, messages: messages.map((message) => ({ ...message })), last_message_id: 14 });
    window.__calls = [];
    window.ERCHub = { ...window.ERCHub,
      url: (path) => `http://message-safety.local${path}`,
      formatRelative: () => 'Now', applyAvatar: (node) => node, toast: () => {},
      showDialog: (dialog) => dialog.showModal(), closeDialog: (dialog) => dialog.close(),
      confirm: async () => true,
      api: async (path, options = {}) => {
        window.__calls.push(`${options.method || 'GET'} ${path}`);
        if (path === '/api/messages/42') return { ok: true, data: detail() };
        if (path === '/api/messages') return { ok: true, data: { conversations: [], users: [], unread_count: 0, link_previews_enabled: true, open_report_count: 1 } };
        if (path === '/api/messages/42/read') return { ok: true, last_read_message_id: 14, unread_count: 0 };
        if (path === '/api/messages/42/block') { conversation.blocked_by_me = options.body.blocked; return { ok: true, data: detail() }; }
        if (path === '/api/messages/42/messages/11/like') {
          messages[1].liked_by_me = options.body.liked;
          messages[1].like_count = (window.__otherLikes || 0) + (options.body.liked ? 1 : 0);
          return { ok: true, data: detail() };
        }
        if (path === '/api/messages/42/messages/11/report') {
          messages[1].reported_by_me = true;
          return { ok: true, created: true, data: detail() };
        }
        if (path === '/api/messages/reports') return { ok: true, data: [{
          id: 5, sender_name: 'Leroy', reporter_name: 'Me', message_snapshot: 'Their answer',
          reason: 'Needs review', created_at: '2026-09-28T09:03:00Z',
        }] };
        if (path === '/api/messages/reports/5/review') return { ok: true, open_count: 0 };
        return { ok: true };
      },
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/link-previews.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/messages.js') });
  await page.waitForSelector('[data-message-id="11"]');
  assert.equal(await page.locator('[data-message-id="12"] audio[controls]').count(), 1);
  assert.equal(await page.locator('[data-message-id="13"] video[controls]').count(), 1);
  assert.equal(await page.locator('[data-message-id="14"] iframe[src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"]').count(), 1);
  await page.evaluate(() => {
    window.__players = [...document.querySelectorAll('[data-message-id] audio, [data-message-id] video, [data-message-id] iframe')];
    window.__messages.push({ id: 15, sender_user_id: 8, sender_name: 'Leroy', is_mine: false, is_deleted: false,
      body: 'Another live message', has_image: false, like_count: 0, created_at: '2026-09-28T09:05:00Z' });
    document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
  });
  await page.waitForSelector('[data-message-id="15"]');
  assert.equal(await page.evaluate(() => window.__players.every((node) => node.isConnected)), true, 'Receiving a message must keep existing audio, video and embedded previews in place.');
  const receivedReaction = page.locator('[data-message-id="10"] .message-like-button');
  const receivedStyle = await receivedReaction.locator('svg').evaluate(icon=>({fill:getComputedStyle(icon).fill,stroke:getComputedStyle(icon).stroke,strokeWidth:getComputedStyle(icon).strokeWidth,cuff:getComputedStyle(icon.lastElementChild).fill}));
  assert.notEqual(receivedStyle.fill,'none','A like from the other person must be filled on your own message.');
  assert.equal(receivedStyle.fill,'rgb(230, 83, 96)','Liked thumbs should use the stronger opaque red fill.');
  assert.notEqual(receivedStyle.fill,receivedStyle.stroke,'The coloured fill must not swallow the thumb outline.');
  assert.ok(parseFloat(receivedStyle.strokeWidth)>0);
  assert.notEqual(receivedStyle.cuff,receivedStyle.fill,'Keep the cuff detail distinct from the thumb.');
  if (variant === 'view') {
    assert.equal(await receivedReaction.getAttribute('role'),'img');
    assert.equal(await receivedReaction.getAttribute('aria-label'),'1 like');
    assert.equal(await page.locator('[data-like-message]').count(),0,'Read-only viewers must see likes without gaining like controls.');
    assert.deepEqual(errors,[]);
    await page.close();
    return;
  }
  assert.equal(await receivedReaction.getAttribute('aria-pressed'),'false','A peer like must not imply you also liked it.');
  const likeIcon = page.locator('[data-like-message="11"] .message-like-icon');
  assert.equal(await likeIcon.count(), 1, 'Like should use a drawn thumb icon.');
  assert.equal(await likeIcon.evaluate((icon) => getComputedStyle(icon).fill), 'none', 'An unliked thumb should be outlined.');
  if (variant === 'full') {
    await page.evaluate(() => {
      const clipboard = new DataTransfer();
      clipboard.items.add(new File(['ID3'], 'blob', { type: 'audio/mpeg' }));
      document.querySelector('[data-message-input]').dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: clipboard }));
    });
    assert.equal(await page.locator('[data-message-image-name]').innerText(), 'Pasted audio.mp3');
    await page.locator('[data-message-image-remove]').click();
    await page.locator('[data-thread-block]').click();
    await assert.equal(await page.locator('[data-message-composer]').isHidden(), true);
    assert.match(await page.locator('[data-recipient-inactive]').innerText(), /You blocked this person/);
    await page.locator('[data-thread-block]').click();
    assert.equal(await page.locator('[data-message-composer]').isVisible(), true);
    await page.evaluate(() => {
      window.__conversation.blocked_for_me = true;
      document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-recipient-inactive]')?.textContent.includes('This person is not currently receiving messages'));
    assert.equal(await page.locator('[data-message-composer]').isHidden(), true);
    await page.evaluate(() => {
      window.__conversation.blocked_for_me = false;
      document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(() => !document.querySelector('[data-message-composer]')?.hidden);
    await page.locator('[data-like-message="11"]').click();
    assert.equal(await page.locator('[data-like-message="11"]').getAttribute('aria-pressed'), 'true');
    assert.equal(await page.evaluate(() => window.__players.every((node) => node.isConnected)), true, 'Liking a message must not recreate neighbouring players.');
    assert.notEqual(await likeIcon.evaluate((icon) => getComputedStyle(icon).fill), 'none', 'A liked thumb should be filled.');
    assert.notEqual(await likeIcon.evaluate(icon=>getComputedStyle(icon).fill),await likeIcon.evaluate(icon=>getComputedStyle(icon).stroke),'Own likes must retain their outline too.');
    await page.evaluate(()=>{
      window.__otherLikes=1;
      window.__messages[1].like_count=2;
      document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(()=>document.querySelector('[data-like-message="11"] span')?.textContent==='2');
    await page.locator('[data-like-message="11"]').click();
    assert.equal(await page.locator('[data-like-message="11"]').getAttribute('aria-pressed'), 'false');
    assert.notEqual(await likeIcon.evaluate(icon=>getComputedStyle(icon).fill),'none','Removing your like must not hide a like from somebody else.');
    await page.evaluate(()=>{
      window.__otherLikes=0;
      window.__messages[1].like_count=0;
      document.querySelector('[data-messages-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(()=>!document.querySelector('[data-like-message="11"]')?.classList.contains('has-likes'));
    assert.equal(await likeIcon.evaluate((icon) => getComputedStyle(icon).fill), 'none', 'Unliking should restore the outline.');
    await page.locator('[data-report-message="11"]').click();
    assert.equal(await page.locator('[data-report-dialog]').evaluate((node) => node.open), true);
    await page.locator('[data-report-reason]').fill('Needs review');
    await page.locator('[data-report-submit]').click();
    assert.equal(await page.locator('[data-report-message="11"]').isDisabled(), true);
  } else {
    await page.locator('[data-open-message-admin]').click();
    await page.locator('[data-message-admin-tab="reports"]').click();
    await page.waitForSelector('.message-report-card');
    assert.match(await page.locator('.message-report-card').innerText(), /Their answer/);
    await page.getByRole('button', { name: 'Mark Reviewed' }).click();
    assert.equal(await page.locator('.message-report-card').count(), 0);
  }
  assert.deepEqual(errors, [], `${variant}: browser errors`);
  await page.close();
}

try {
  await testVariant('full');
  await testVariant('full',390);
  await testVariant('admin');
  await testVariant('view');
  console.log('Private message reactions: sender/receiver fill, distinct outline/cuff, personal toggle versus shared counts, read-only visibility, mobile, stable media and safety controls passed.');
} finally {
  await browser.close();
}
