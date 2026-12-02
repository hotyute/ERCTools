import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_temporary_staff.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_TEMPORARY_FIXTURE: '1' },
}));
const stickyFixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_temporary_staff.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_TEMPORARY_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: 'sticky' },
}));
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

async function initialise(page, role = 'manager', focusQuery = '', layout = 'classic') {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  const selectedFixture = layout === 'sticky' ? stickyFixture : fixture;
  await page.route('https://erc-hub.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: selectedFixture.html }));
  await page.goto(`https://erc-hub.test/rota?month=2026-10${focusQuery}`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate((role) => {
    document.body.dataset.notificationsLive = '0';
    document.body.dataset.sessionIdleMinutes = '0';
    const app = document.querySelector('#rotaApp');
    app.dataset.manageTeam = 'false';
    app.dataset.userId = role === 'manager' ? '1' : role === 'employee' ? '2' : '5';
    app.dataset.canEdit = role === 'manager' ? 'true' : 'false';
    app.dataset.observer = role === 'observer' ? 'true' : 'false';
    localStorage.setItem('erc-hub-rota-view', 'month');
    window.EventSource = class {
      listeners = {};
      constructor() { window.__stream = this; }
      addEventListener(name, fn) { this.listeners[name] = fn; }
      fire(name, event) { this.listeners[name]?.(event); }
      close() {}
    };
  }, role);
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(({ data }) => {
    const staff = data.staff.find((person) => person.id === 4);
    staff.assignments.forEach((assignment) => { assignment.user_id = 2; });
    const note = (id, date, content, replyCount) => ({ id, staff_id: 4, shift_date: date, content,
      updated_by_name: 'Rota Manager', updated_at: '2026-10-03T12:00:00Z', reply_count: replyCount });
    data.private_notes = {
      '4:2026-10-03': note(10, '2026-10-03', 'Private reminder for the rota date.', 1),
      '4:2026-10-04': note(11, '2026-10-04', 'A different private reminder.', 1),
    };
    window.__data = data;
    window.__requests = [];
    window.__toasts = [];
    window.__pendingGets = [];
    const reply = (id, content, userId = 2) => ({ id, user_id: userId, content,
      author_name: userId === 1 ? 'Rota Manager' : 'Rota Reader', author_initials: userId === 1 ? 'RM' : 'RR',
      author_avatar_colour: '#D9F0EA', created_at: '2026-10-03T13:00:00Z' });
    window.__threads = { 10: [reply(90, 'Employee reply')], 11: [reply(91, 'A different discussion')] };
    window.__nextReplyId = 200;
    window.__reads = {};
    const counts = (noteId) => {
      const replies = window.__threads[noteId] || [];
      const lastReadId = window.__reads[noteId] || 0;
      return { note_id: noteId, reply_count: replies.length, last_reply_id: replies.at(-1)?.id || 0,
        last_read_reply_id: lastReadId, unread_reply_count: replies.filter((item) => item.id > lastReadId
          && item.user_id !== Number(document.querySelector('#rotaApp').dataset.userId)).length };
    };
    const syncCounts = () => Object.values(data.private_notes).forEach((item) => Object.assign(item, counts(item.id)));
    syncCounts();
    const discussion = (noteId) => ({ note_id: noteId, replies: structuredClone(window.__threads[noteId] || []),
      ...counts(noteId) });
    window.__incoming = (noteId, text) => {
      window.__threads[noteId].push(reply(++window.__nextReplyId, text));
      syncCounts();
    };
    window.__live = () => { window.__stream.fire('rota', { data: JSON.stringify({ revision: ++data.revision }) }); };
    window.ERCHub = { ...window.ERCHub, toast: (...args) => window.__toasts.push(args), api: async (path, options) => {
      window.__requests.push({ path, body: options?.body });
      if (path.startsWith('/api/rota/month?')) {
        syncCounts();
        const response = { data: structuredClone(data) };
        if (window.__delayMonth) await new Promise((done) => { window.__finishMonth = done; });
        return response;
      }
      if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
      if (path.startsWith('/api/rota/private-note/replies?')) {
        const params = new URLSearchParams(path.split('?')[1]);
        const noteId = Number(params.get('note_id'));
        const response = { data: discussion(noteId) };
        if (window.__delayGet === noteId) await new Promise((done) => { window.__pendingGets.push(done); });
        if (window.__failGet) throw new Error('Replies temporarily unavailable');
        return response;
      }
      if (path === '/api/rota/private-note/replies' && options?.method === 'POST') {
        if (window.__delayPost) await new Promise((done) => { window.__finishPost = done; });
        if (window.__failPost) throw new Error('Reply could not be sent');
        const payload = options.body;
        window.__threads[payload.note_id] ||= [];
        window.__threads[payload.note_id].push(reply(++window.__nextReplyId, payload.content,
          Number(document.querySelector('#rotaApp').dataset.userId)));
        syncCounts();
        return { data: discussion(payload.note_id) };
      }
      if (path === '/api/rota/private-note/replies/read') {
        if (window.__failRead) throw new Error('Read status unavailable');
        const payload = options.body;
        if (window.__beforeRead) { window.__beforeRead(); window.__beforeRead = null; }
        window.__reads[payload.note_id] = Math.max(window.__reads[payload.note_id] || 0, payload.through_reply_id);
        syncCounts();
        return { data: counts(payload.note_id) };
      }
      if (path === '/api/rota/private-note' && options?.method === 'POST') {
        const payload = options.body;
        const key = `${payload.staff_id}:${payload.date}`;
        if (!payload.content) { delete data.private_notes[key]; return { note: { deleted: true } }; }
        data.private_notes[key] = { ...note(12, payload.date, payload.content, 0), ...data.private_notes[key], content: payload.content };
        syncCounts();
        return { note: structuredClone(data.private_notes[key]) };
      }
      throw new Error(`Unexpected request: ${path}`);
    } };
  }, selectedFixture);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.waitForSelector('[data-cell-key="4:2026-10-03"]');
  return errors;
}

async function openCell(page, key = '4:2026-10-03') {
  await page.locator(`button[data-cell-key="${key}"]`).dispatchEvent('dblclick');
  await page.waitForSelector('[data-entry-dialog][open]');
}
async function closeNote(page) {
  await page.locator('[data-private-note-dialog] .dialog-head [data-dialog-close]').click();
  await page.waitForFunction(() => !document.querySelector('[data-private-note-dialog]').open);
}
async function openNote(page, key = '4:2026-10-03', replies = true) {
  await openCell(page, key);
  await page.locator(replies ? '[data-open-private-note-replies]' : '[data-open-private-note]').click();
  await page.waitForSelector('[data-private-note-dialog][open]');
}
async function toggleReplies(page, keyboard = false) {
  const heading = page.locator('[data-private-note-replies-toggle]');
  if (keyboard) await heading.press('Enter');
  else await heading.click();
  await page.waitForFunction(() => document.querySelector('#private-note-replies-body').getAnimations().length === 0);
}
const count = (page) => page.locator('[data-private-note-replies-toggle] strong').textContent();
const replyPosts = (page) => page.evaluate(() => window.__requests.filter((item) => item.path === '/api/rota/private-note/replies' && item.body));
const readPosts = (page) => page.evaluate(() => window.__requests.filter((item) => item.path === '/api/rota/private-note/replies/read'));
async function hoverNote(page) {
  await page.locator('button[data-cell-key="4:2026-10-03"]').hover();
  await page.waitForSelector('[data-hover-card]:not([hidden]) .hover-card-private-note');
}

try {
  for (const layout of ['classic', 'sticky']) for (const viewport of [{ width: 1440, height: 960 }, { width: 390, height: 844 }, { width: 1024, height: 560 }]) {
    const page = await browser.newPage({ viewport });
    const errors = await initialise(page, 'manager', '', layout);
    await hoverNote(page);
    const action = page.locator('[data-hover-private-replies]');
    assert.equal(await action.locator('strong').textContent(), '1');
    assert.equal(await action.locator('svg').evaluate((node) => node.outerHTML), await page.locator('[data-open-private-note-replies] svg').evaluate((node) => node.outerHTML));
    const paragraph = await page.locator('.hover-card-private-note p').boundingBox();
    const actionBox = await action.boundingBox();
    assert.ok(actionBox.y >= paragraph.y + paragraph.height, 'Put the reply control beneath the private note.');
    const cardBox = await page.locator('[data-hover-card]').boundingBox();
    assert.ok(cardBox.x >= 7 && cardBox.x + cardBox.width <= viewport.width - 7, 'Keep the control inside the viewport.');
    await action.hover(); await page.waitForTimeout(320);
    assert.equal(await action.isVisible(), true, 'Moving onto the hover menu must not dismiss it.');
    await action.focus(); await action.evaluate((node) => { window.__hoverReplyButton = node; });
    await page.evaluate(() => { window.__incoming(10, 'Live reply while hovering'); window.__live(); });
    await page.waitForFunction(() => document.querySelector('[data-hover-private-replies] strong')?.textContent === '2');
    assert.equal(await action.evaluate((node) => node === window.__hoverReplyButton && node === document.activeElement), true, 'Live updates must preserve the focused reply control.');
    assert.equal((await readPosts(page)).length, 0, 'Hovering or focusing must not mark replies read.');
    await action.locator('strong').click();
    await page.waitForSelector('[data-private-note-dialog][open] [data-private-note-reply-list] article');
    assert.equal(await page.locator('[data-private-note-form] [name="staff_id"]').inputValue(), '4');
    assert.equal(await page.locator('[data-private-note-form] [name="date"]').inputValue(), '2026-10-03');
    assert.equal(await page.locator('[data-private-note-replies-toggle]').getAttribute('aria-expanded'), 'true');
    assert.equal(await page.locator('[data-entry-dialog]').evaluate((node) => node.open), false);
    assert.equal(await page.locator('[data-hover-card]').isVisible(), false);
    await closeNote(page);
    await page.evaluate(() => { window.__threads[10] = []; window.__live(); });
    await hoverNote(page);
    await page.waitForFunction(() => document.querySelector('[data-hover-private-replies] strong')?.textContent === '0');
    const sourceButton = page.locator('button[data-cell-key="4:2026-10-03"]');
    await sourceButton.focus(); await sourceButton.press('Tab');
    assert.equal(await action.evaluate((node) => node === document.activeElement), true);
    await action.press('Escape');
    assert.equal(await page.locator('[data-hover-card]').isVisible(), false);
    assert.equal(await sourceButton.evaluate((node) => node === document.activeElement), true);
    await page.mouse.move(0, 0); await hoverNote(page); await action.click();
    await page.waitForSelector('[data-private-note-dialog][open]');
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-list]')?.textContent.includes('No replies yet'));
    assert.equal(await page.locator('[data-private-note-replies-toggle]').getAttribute('aria-expanded'), 'true');
    assert.deepEqual(errors, []);
    console.log(`Hover replies ${layout} ${viewport.width}px: shared icon/count placement, pointer access, stable live counts, direct popup, keyboard/Escape and zero replies passed.`);
    await page.close();
  }
  for (const role of ['employee', 'unrelated', 'observer']) {
    const page = await browser.newPage({ viewport: { width: 390, height: 844 } });
    const errors = await initialise(page, role, '', 'sticky');
    await page.locator('button[data-cell-key="4:2026-10-03"]').hover();
    await page.waitForTimeout(550);
    assert.equal(await page.locator('[data-hover-private-replies]').count(), role === 'employee' ? 1 : 0);
    assert.equal(await page.locator('.hover-card-private-note').count(), role === 'employee' ? 1 : 0);
    assert.equal((await readPosts(page)).length, 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  for (const viewport of [{ width: 1440, height: 960 }, { width: 390, height: 844 }, { width: 1024, height: 560 }]) {
    const page = await browser.newPage({ viewport });
    const errors = await initialise(page);
    await hoverNote(page);
    assert.equal(await page.locator('.hover-card-private-unread').textContent(), 'New message (1)');
    assert.equal((await readPosts(page)).length, 0, 'Hovering marked replies read.');
    await page.locator('button[data-cell-key="4:2026-10-03"]').dispatchEvent('pointerout');
    await openCell(page);
    assert.equal(await page.locator('[data-open-private-note-replies] strong').textContent(), '1');
    assert.match(await page.locator('[data-open-private-note-replies]').getAttribute('aria-label'), /1 reply, 1 new$/);
    await page.locator('[data-open-private-note-replies]').click();
    await page.waitForSelector('[data-private-note-reply-list] article');
    await page.waitForFunction(() => window.__data.private_notes['4:2026-10-03'].unread_reply_count === 0);
    assert.equal((await readPosts(page))[0].body.through_reply_id, 90);
    assert.equal(await page.locator('[data-private-note-replies-toggle]').getAttribute('aria-expanded'), 'true');
    assert.equal(await page.locator('[data-private-note-reply-list] p').textContent(), 'Employee reply');
    await page.locator('[data-private-note-reply-input]').fill('My reply <img src=x onerror=alert(1)>');
    await page.evaluate(() => { window.__delayPost = true; });
    await page.locator('[data-send-private-note-reply]').click();
    assert.equal(await page.locator('[data-send-private-note-reply]').isDisabled(), true);
    assert.equal(await page.locator('[data-private-note-form] [type="submit"]').isDisabled(), true);
    assert.equal(await page.locator('[data-delete-private-note]').isDisabled(), true);
    await page.locator('[data-send-private-note-reply]').dispatchEvent('click');
    assert.equal((await replyPosts(page)).length, 1, 'Repeated clicks posted twice.');
    await page.evaluate(() => { window.__delayPost = false; window.__finishPost(); });
    await page.waitForFunction(() => document.querySelector('[data-private-note-replies-toggle] strong').textContent === '2');
    assert.equal(await page.locator('[data-private-note-reply-list] p').last().textContent(), 'My reply <img src=x onerror=alert(1)>');
    assert.equal(await page.locator('[data-private-note-reply-list] img, [data-private-note-reply-list] script').count(), 0, 'Reply content was rendered as HTML.');
    assert.equal(await page.locator('[data-private-note-reply-input]').inputValue(), '');
    assert.equal(await page.locator('[data-private-note-form] [name="content"]').inputValue(), 'Private reminder for the rota date.');
    assert.equal(await page.evaluate(() => window.__requests.filter((item) => item.path === '/api/rota/private-note').length), 0, 'Sending a reply also saved the parent note.');

    await page.locator('[data-private-note-reply-input]').fill('An unfinished reply');
    await page.locator('[data-private-note-form] [name="content"]').fill('An unfinished note edit');
    await page.evaluate(() => { window.__incoming(10, 'New live reply'); window.__live(); });
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-list]').textContent.includes('New live reply'));
    assert.equal(await count(page), '3');
    assert.equal(await page.locator('[data-private-note-reply-input]').inputValue(), 'An unfinished reply');
    assert.equal(await page.locator('[data-private-note-form] [name="content"]').inputValue(), 'An unfinished note edit');
    const getCount = await page.evaluate(() => window.__requests.filter((item) => item.path.startsWith('/api/rota/private-note/replies?')).length);
    await page.evaluate(() => { window.__replyNode = document.querySelector('[data-private-note-reply-list]').firstChild; window.__live(); });
    await page.waitForFunction((previous) => window.__requests.filter((item) => item.path.startsWith('/api/rota/private-note/replies?')).length > previous, getCount);
    assert.equal(await page.evaluate(() => window.__replyNode === document.querySelector('[data-private-note-reply-list]').firstChild), true, 'Unchanged live data rebuilt the discussion.');
    await toggleReplies(page);
    assert.equal(await page.locator('#private-note-replies-body').evaluate((body) => body.inert), true);
    await toggleReplies(page, true);
    assert.equal(await page.locator('[data-private-note-reply-input]').inputValue(), 'An unfinished reply');

    await page.evaluate(() => { window.__failPost = true; });
    await page.locator('[data-send-private-note-reply]').click();
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-status]').textContent === 'Reply could not be sent');
    assert.equal(await page.locator('[data-private-note-reply-input]').inputValue(), 'An unfinished reply', 'Failed sending discarded the draft.');
    assert.equal(await page.locator('[data-send-private-note-reply]').isDisabled(), false);
    assert.equal(await page.locator('[data-private-note-form] [type="submit"]').isDisabled(), false);
    await page.evaluate(() => { window.__failPost = false; });
    await page.locator('[data-private-note-reply-input]').press('Control+Enter');
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-input]').value === '');
    assert.equal(await count(page), '4');

    const box = await page.locator('[data-private-note-dialog]').boundingBox();
    assert.ok(box.x >= 0 && box.width <= viewport.width && box.height <= viewport.height && box.y >= 0,
      'The private discussion overflowed the screen.');
    assert.equal(await page.locator('.private-rota-note-body').evaluate((body) => body.scrollWidth <= body.clientWidth + 1), true, 'The editor overflowed horizontally.');
    await closeNote(page);

    await openNote(page, '4:2026-10-05', false);
    assert.equal(await page.locator('[data-private-note-replies]').isVisible(), false, 'An unsaved note allowed replies.');
    await page.locator('[data-private-note-form] [name="content"]').fill('New saved private note');
    await page.locator('[data-private-note-form] [type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-private-note-dialog]').open);
    await openNote(page, '4:2026-10-05');
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-list]').textContent.includes('No replies yet'));
    assert.equal(await count(page), '0');
    assert.equal(await page.locator('[data-private-note-form] [type="submit"]').isDisabled(), false, 'Reopening a saved note left Save disabled.');
    await closeNote(page);

    await page.evaluate(() => { window.__failGet = true; });
    await openNote(page);
    await page.waitForSelector('[data-private-note-reply-retry]:not([hidden])');
    await page.locator('[data-private-note-reply-input]').fill('Retain through retry');
    await page.evaluate(() => { window.__failGet = false; });
    await page.locator('[data-private-note-reply-retry]').click();
    await page.waitForSelector('[data-private-note-reply-list] article');
    assert.equal(await page.locator('[data-private-note-reply-input]').inputValue(), 'Retain through retry');
    await closeNote(page);

    // A closed note must not acknowledge an in-flight discussion.
    await page.evaluate(() => { window.__incoming(10, 'Not opened yet'); window.__live(); window.__delayGet = 10; });
    await page.waitForFunction(() => window.__data.private_notes['4:2026-10-03'].unread_reply_count === 1);
    await openNote(page);
    await page.waitForFunction(() => window.__pendingGets.length > 0);
    await closeNote(page);
    await page.evaluate(() => { window.__delayGet = null; });
    await openNote(page, '4:2026-10-04');
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-list]').textContent.includes('A different discussion'));
    await page.evaluate(() => { window.__pendingGets.splice(0).forEach((finish) => finish()); });
    await page.waitForTimeout(25);
    assert.equal(await count(page), '1', 'A stale response overwrote another note’s count.');
    assert.equal(await page.locator('[data-private-note-reply-list] article').count(), 1);
    assert.equal(await page.evaluate(() => window.__data.private_notes['4:2026-10-03'].unread_reply_count), 1, 'A stale response for a closed note marked it read.');
    await page.evaluate(() => { delete window.__data.private_notes['4:2026-10-04']; window.__live(); });
    await page.waitForFunction(() => document.querySelector('[data-private-note-reply-status]').textContent.includes('no longer available'));
    assert.equal(await page.locator('[data-send-private-note-reply]').isDisabled(), true);
    assert.equal(await page.locator('[data-private-note-form] [type="submit"]').isDisabled(), true, 'A deleted/replaced note remained writable.');
    assert.deepEqual(errors, []);
    console.log(`Private note replies: compact controls, separate sending, double-click safety, plain text, drafts/live updates, retry, saved-only threads and stale responses passed at ${viewport.width}×${viewport.height}.`);
    await page.close();
  }

  {
    const page = await browser.newPage({ viewport: { width: 1440, height: 960 } });
    const errors = await initialise(page);
    await openNote(page, '4:2026-10-03', false);
    assert.equal((await readPosts(page)).length, 0, 'Opening only the note editor marked replies read.');
    await page.evaluate(() => { window.__delayGet = 10; });
    await toggleReplies(page);
    await page.waitForFunction(() => window.__pendingGets.length > 0);
    await toggleReplies(page);
    await page.evaluate(() => { window.__delayGet = null; window.__pendingGets.splice(0).forEach((finish) => finish()); });
    await page.waitForTimeout(30);
    assert.equal((await readPosts(page)).length, 0, 'Collapsing before replies loaded marked them read.');
    await page.evaluate(() => { window.__failRead = true; });
    await toggleReplies(page);
    await page.waitForSelector('[data-private-note-reply-retry]:not([hidden])');
    assert.equal(await page.evaluate(() => window.__data.private_notes['4:2026-10-03'].unread_reply_count), 1, 'A failed acknowledgement discarded unread state.');
    await page.evaluate(() => {
      window.__failRead = false;
      window.__beforeRead = () => window.__incoming(10, 'Arrived after the displayed response');
    });
    await page.locator('[data-private-note-reply-retry]').click();
    await page.waitForFunction(() => window.__reads[10] === 90);
    assert.equal(await page.evaluate(() => window.__data.private_notes['4:2026-10-03'].unread_reply_count), 1, 'A newer unseen reply was acknowledged.');
    await closeNote(page);
    await hoverNote(page);
    assert.equal(await page.locator('.hover-card-private-unread').textContent(), 'New message (1)');
    await page.evaluate(() => { window.__incoming(10, 'Another unseen reply'); window.__live(); });
    await page.waitForFunction(() => document.querySelector('.hover-card-private-unread')?.textContent === 'New messages (2)');
    await hoverNote(page);
    const proofBox = await page.locator('[data-hover-card]').boundingBox();
    const proofClip = { x: Math.max(0, proofBox.x - 130), y: Math.max(0, proofBox.y - 35),
      width: Math.min(400, 1440 - Math.max(0, proofBox.x - 130)), height: proofBox.height + 70 };
    await page.screenshot({ path: 'C:/Users/hotyu/AppData/Local/Temp/erc-hub-private-note-unread.png', clip: proofClip });
    await page.locator('button[data-cell-key="4:2026-10-03"]').dispatchEvent('pointerout');
    await openNote(page);
    await page.waitForFunction(() => window.__data.private_notes['4:2026-10-03'].unread_reply_count === 0);
    await closeNote(page);
    await hoverNote(page);
    assert.equal(await page.locator('.hover-card-private-unread').count(), 0, 'The hover count remained after opening replies.');
    assert.deepEqual(errors, []);
    console.log('Unread hover: no reads on hover/editor/collapsed or stale loads, acknowledgement retry, unseen arrivals and live plural counts passed.');
    await page.close();
  }

  {
    const page = await browser.newPage({ viewport: { width: 1440, height: 960 } });
    const errors = await initialise(page);
    await page.evaluate(() => { window.__delayMonth = true; window.__live(); });
    await page.waitForFunction(() => Boolean(window.__finishMonth));
    await openNote(page);
    await page.waitForFunction(() => window.__reads[10] === 90);
    await closeNote(page);
    await page.evaluate(() => { window.__delayMonth = false; window.__finishMonth(); });
    await page.waitForFunction(() => document.querySelector('.rota-card')?.getAttribute('aria-busy') !== 'true');
    await hoverNote(page);
    assert.equal(await page.locator('.hover-card-private-unread').count(), 0, 'A stale month response restored an already-read badge.');
    assert.deepEqual(errors, []);
    console.log('Unread counts stay cleared when an older month fetch finishes after acknowledgement.');
    await page.close();
  }

  for (const role of ['manager', 'employee', 'unrelated', 'observer']) {
    const page = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
    // An old staff ID in an alert is resolved by note identity after linking.
    const errors = await initialise(page, role, '&focus_date=2026-10-03&focus_staff=999&private_note=10');
    if (role === 'manager' || role === 'employee') {
      await page.waitForSelector('[data-private-note-dialog][open]');
      await page.waitForSelector('[data-private-note-reply-list] article');
      assert.equal(await page.locator('[data-private-note-form] [name="staff_id"]').inputValue(), '4');
      assert.equal(await page.locator('[data-private-note-form] [name="date"]').inputValue(), '2026-10-03');
      assert.equal(await page.locator('[data-private-note-replies-toggle]').getAttribute('aria-expanded'), 'true');
      assert.equal(await page.locator('[data-entry-dialog]').evaluate((dialog) => dialog.open), false, 'Notification opened the shift editor instead of the private discussion.');
      assert.equal(await page.locator('[data-private-note-reply-list] p').textContent(), 'Employee reply');
    } else {
      await page.waitForFunction(() => window.__toasts.some((item) => item[0] === 'Private note unavailable'));
      assert.equal(await page.locator('[data-private-note-dialog]').evaluate((dialog) => dialog.open), false);
      assert.equal(await page.evaluate(() => window.__requests.some((item) => item.path.startsWith('/api/rota/private-note'))), false, 'A private notification bypassed note permissions.');
    }
    assert.deepEqual(errors, []);
    console.log(`${role}: private reply notification links respect access and open the exact saved discussion.`);
    await page.close();
  }

  {
    const page = await browser.newPage({ viewport: { width: 1440, height: 960 } });
    const errors = await initialise(page, 'manager', '&focus_date=2026-10-03&focus_staff=4&private_note=999');
    await page.waitForFunction(() => window.__toasts.some((item) => item[0] === 'Private note unavailable'));
    assert.equal(await page.locator('[data-private-note-dialog]').evaluate((dialog) => dialog.open), false, 'An old notification opened the replacement note.');
    assert.equal(await page.evaluate(() => window.__requests.some((item) => item.path.startsWith('/api/rota/private-note'))), false);
    assert.deepEqual(errors, []);
    console.log('Deleted/replaced-note notification links do not open another private discussion.');
    await page.close();
  }

  for (const role of ['employee', 'unrelated', 'observer']) {
    const page = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
    const errors = await initialise(page, role);
    await openCell(page);
    assert.equal(await page.locator('[data-entry-private-note-panel]').isVisible(), role === 'employee');
    if (role === 'employee') {
      await page.locator('[data-open-private-note]').click();
      assert.equal(await page.locator('[data-private-note-replies]').evaluate((details) => details.open), false);
      await toggleReplies(page, true);
      await page.waitForSelector('[data-private-note-reply-list] article');
      assert.equal(await page.locator('#private-note-replies-body').evaluate((body) => body.getAnimations().length), 0);
      await page.locator('[data-private-note-reply-input]').fill('Employee response');
      await page.locator('[data-send-private-note-reply]').click();
      await page.waitForFunction(() => document.querySelector('[data-private-note-replies-toggle] strong').textContent === '2');
      assert.equal((await replyPosts(page))[0].body.note_id, 10);
    } else {
      assert.equal(await page.evaluate(() => window.__requests.some((item) => item.path.startsWith('/api/rota/private-note'))), false);
    }
    assert.deepEqual(errors, []);
    console.log(`${role} visibility and reduced-motion interaction passed.`);
    await page.close();
  }
} finally {
  await browser.close();
}
