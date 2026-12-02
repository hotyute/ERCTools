import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (name, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', name)], {
  encoding: 'utf8', env: { ...process.env, ...env },
});
const rota = JSON.parse(fixture('test_rota_temporary_staff.php', { ERC_ROTA_TEMPORARY_FIXTURE: '1' }));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const script = (page, name) => page.addScriptTag({ path: resolve(root, 'public/assets', name) });
async function pageFor(markup, width = 1440) {
  const page = await browser.newPage({ viewport: { width, height: 960 } });
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://live-updates.test/**', (route) => route.fulfill({ contentType: 'text/html', body: markup }));
  await page.goto('https://live-updates.test/rota?month=2026-10');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
  await script(page, 'app.js');
  return page;
}
async function twoFrames(page) {
  await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
}

try {
  // Exercise both grid layouts, fitted custom fonts and the actual live stream.
  for (const [width, fitted, sticky] of [[1440, true, false], [1440, false, false], [390, true, false], [1024, true, true]]) {
    const markup = sticky ? JSON.parse(fixture('test_rota_temporary_staff.php', { ERC_ROTA_TEMPORARY_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: 'sticky' })).html : rota.html;
    const page = await pageFor(markup, width);
    await page.evaluate(({ data, fitted }) => {
      localStorage.setItem('erc-hub-rota-view', 'month');
      localStorage.setItem('erc-hub-rota-fit-month', String(fitted));
      window.__data = data;
      const base = data.entries[Object.keys(data.entries).find((key) => data.entries[key].type_code === 'D')];
      data.entries['4:2026-10-03'] = { ...base, staff_id: 4, shift_date: '2026-10-03', type_code: 'D', display_code: 'D', color: '#FFFF00', text_color: '#000000', text_size_px: 19 };
      data.entries['4:2026-10-04'] = { ...data.entries['4:2026-10-03'], shift_date: '2026-10-04', text_size_px: 16, note: 'Shift note present at first render' };
      data.entries['4:2026-10-04'].pending_confirmation = true;
      data.private_notes = {};
      data.day_notes = { '2026-10-03': { shift_date: '2026-10-03', note: 'Detailed day arrangements '.repeat(35) } };
      window.__fetches = 0;
      window.__streams = [];
      window.EventSource = class {
        static OPEN = 1;
        readyState = 1;
        listeners = {};
        constructor() { window.__streams.push(this); }
        addEventListener(name, callback) { this.listeners[name] = callback; }
        close() { this.closed = true; }
      };
      window.__live = () => window.__streams.at(-1).listeners.rota({ data: JSON.stringify({ revision: ++data.revision }) });
      window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path) => {
        if (path.startsWith('/api/rota/month')) {
          window.__fetches += 1;
          const response = { data: structuredClone(data) };
          if (window.__delay) await new Promise((done) => { window.__release = done; });
          return response;
        }
        if (path.startsWith('/api/rota/revision')) return { revision: data.revision };
        throw Error(`Unexpected live test request: ${path}`);
      } };
      const settings = document.createElement('template');
      settings.dataset.siteEditorState = '';
      settings.innerHTML = JSON.stringify({ text_bold: {
        'generated.rota.div-shift-cell.button-rota-cell-button.span-cell-shift': true,
        'generated.rota.div-shift-cell-weekend.button-rota-cell-button-has-shift-note.span-cell-shift': true,
      } });
      document.body.dataset.page = 'rota';
      document.body.append(settings);
    }, { data: rota.data, fitted });
    await script(page, 'site-editor.js');
    await script(page, 'rota-personal-colours.js');
    await script(page, 'rota.js');
    await page.waitForSelector('[data-cell-key="4:2026-10-03"] .cell-shift');
    await twoFrames(page);
    assert.equal(await page.locator('[data-month-status]').evaluate(node => getComputedStyle(node, '::after').backgroundColor),
      rota.data.month_record?.status === 'published' ? 'rgb(22, 139, 122)' : 'rgb(183, 121, 18)', 'The shared masthead must retain the rota publication status colour.');
    const cell = page.locator('[data-cell-key="4:2026-10-03"]');
    assert.equal(await cell.locator('.cell-shift').evaluate((node) => getComputedStyle(node).fontWeight), '900', 'The synchronous generated-text formatter should apply the site setting.');
    assert.equal(await page.locator('[data-cell-key="4:2026-10-04"] .cell-shift').evaluate((node) => getComputedStyle(node).fontWeight), '900', 'A shift note must not create a different bold style key.');
    assert.equal(await page.locator('[data-cell-key="4:2026-10-04"] .cell-shift').evaluate(node=>getComputedStyle(node).fontFamily),await cell.locator('.cell-shift').evaluate(node=>getComputedStyle(node).fontFamily),'Awaiting Reply must use the same shift font.');
    assert.match(await page.locator('[data-cell-key="4:2026-10-04"] .cell-shift').evaluate(node=>getComputedStyle(node).backgroundImage),/repeating-linear-gradient/,'Matching lettering must keep Awaiting Reply striping.');
    await cell.focus();
    await page.evaluate(() => {
      const button = document.querySelector('[data-cell-key="4:2026-10-03"]');
      window.__button = button;
      window.__tile = button.querySelector('.cell-shift');
      window.__font = getComputedStyle(window.__tile).cssText || [getComputedStyle(window.__tile).fontSize, getComputedStyle(window.__tile).fontFamily, getComputedStyle(window.__tile).fontWeight].join('|');
      window.__tileMutations = 0;
      new MutationObserver((records) => { window.__tileMutations += records.length; }).observe(window.__tile, { childList: true, subtree: true, characterData: true, attributes: true });
      const scroll = document.querySelector('[data-rota-day-clip]') || document.querySelector('[data-rota-scroll]');
      scroll.scrollLeft = 140;
      window.__scroll = scroll;
      window.__left = scroll.scrollLeft;
      window.__live();
    });
    await page.waitForFunction(() => window.__fetches === 2 && document.querySelector('[data-rota-card]').getAttribute('aria-busy') === 'false');
    await twoFrames(page);
    assert.deepEqual(await page.evaluate(() => ({
      same: window.__button === document.querySelector('[data-cell-key="4:2026-10-03"]'),
      tile: window.__tile === document.querySelector('[data-cell-key="4:2026-10-03"] .cell-shift'),
      focused: document.activeElement === window.__button,
      mutations: window.__tileMutations,
      streams: window.__streams.length,
      left: window.__scroll.scrollLeft === window.__left,
      font: window.__font === [getComputedStyle(window.__tile).fontSize, getComputedStyle(window.__tile).fontFamily, getComputedStyle(window.__tile).fontWeight].join('|'),
    })), { same: true, tile: true, focused: true, mutations: 0, streams: 1, left: true, font: true });
    await page.evaluate(() => {
      window.__data.entries['4:2026-10-04'].display_code = 'D/E';
      window.__data.entries['4:2026-10-04'].text_size_px = 24;
      window.__data.entries['4:2026-10-04'].extra_duty = true;
      window.__data.entries['4:2026-10-04'].pending_confirmation = false;
      window.__live();
    });
    await page.waitForFunction(() => document.querySelector('[data-cell-key="4:2026-10-04"] .cell-shift').textContent === 'D/E');
    await twoFrames(page);
    assert.equal(await page.evaluate(() => window.__tileMutations), 0, 'Changing a neighbouring cell must not redraw the original tile.');
    const expectedSize = await page.evaluate((fitted) => fitted ? Math.max(10, 24 * Number(document.querySelector('#rotaApp').style.getPropertyValue('--rota-fit-scale'))) : 24, fitted);
    const actualSize = await page.locator('[data-cell-key="4:2026-10-04"] .cell-shift').evaluate((node) => parseFloat(getComputedStyle(node).fontSize));
    assert.ok(Math.abs(actualSize - expectedSize) < 0.1, `Changed font should be fitted before paint (${actualSize} vs ${expectedSize}).`);
    assert.equal(await page.locator('[data-cell-key="4:2026-10-04"] .cell-shift').evaluate(node=>getComputedStyle(node).fontWeight),'900','Clearing Awaiting Reply changed bold lettering.');
    // A second event during a slow response must not abort or lose the request.
    await page.evaluate(() => { window.__delay = true; window.__live(); });
    await page.waitForFunction(() => Boolean(window.__release));
    await page.evaluate(() => { window.__data.entries['4:2026-10-04'].display_code = 'LATEST'; window.__data.entries['4:2026-10-04'].note = ''; window.__data.entries['4:2026-10-04'].pending_confirmation = true; window.__live(); window.__delay = false; window.__release(); });
    await page.waitForFunction(() => document.querySelector('[data-cell-key="4:2026-10-04"] .cell-shift').textContent === 'LATEST');
    assert.equal(await page.locator('[data-cell-key="4:2026-10-04"] .cell-shift').evaluate((node) => getComputedStyle(node).fontWeight), '900', 'Removing a shift note must retain bold lettering.');
    assert.equal(await page.evaluate(() => window.__streams.length), 1, 'Background refreshes must not reconnect the stream.');
    // Structural updates must keep existing cells and an open details reader.
    await page.locator('.note-cell[data-date="2026-10-03"] .day-note-expand-trigger').click();
    await page.evaluate(() => {
      window.__reader = document.querySelector('#rota-day-note-reader');
      window.__readerClose = document.activeElement;
      window.__data.day_notes['2026-10-03'].note = 'Updated day arrangements '.repeat(35);
      window.__live();
    });
    await page.waitForFunction(() => document.querySelector('.day-note-reader-content').textContent.includes('Updated day arrangements'));
    assert.equal(await page.evaluate(() => window.__reader === document.querySelector('#rota-day-note-reader')
      && !window.__reader.hidden && document.activeElement === window.__readerClose
      && window.__tile === document.querySelector('[data-cell-key="4:2026-10-03"] .cell-shift')), true);
    // Reused temporary cover arriving over the stream must not become a MOVE.
    await page.evaluate(() => {
      const member = window.__data.staff.find(member => member.id === 1);
      member.assignments.push({ ...member.assignments[0], id: 9100, starts_on: '2026-10-12', ends_on: '2026-10-13' });
      member.assignments.sort((left, right) => left.starts_on.localeCompare(right.starts_on));
      window.__data.entries['1:2026-10-12'] = { ...window.__data.entries['4:2026-10-03'], id: 9101, staff_id: 1, shift_date: '2026-10-12', note: 'Additional cover period' };
      window.__live();
    });
    await page.waitForSelector('[data-cell-key="1:2026-10-12"] .cell-shift');
    await twoFrames(page);
    assert.equal(await page.locator('.position-change-marker, .position-change-day-badge, .position-change-date-column, .staff-cell.temporary-position.has-position-change').count(), 0,
      'An additional cover period from a live update must not create move badges, headings or column rails.');
    assert.equal(await page.locator('[data-cell-key="1:2026-10-12"]').getAttribute('data-position-change'), null);
    assert.doesNotMatch(await page.locator('[data-cell-key="1:2026-10-12"]').getAttribute('aria-label'), /Position change/);
    assert.equal(await page.evaluate(() => window.__tile === document.querySelector('[data-cell-key="4:2026-10-03"] .cell-shift')), true,
      'Adding temporary cover must preserve existing cells during live updates.');
    console.log(`Rota ${width}px fitted=${fitted}, sticky=${sticky}: stable nodes/fonts/focus/pan, changed cells and queued revisions passed.`);
    await page.close();
  }

  // Real Reading List render: preserve an expanded history and neighbouring card.
  for (const mode of ['mine', 'admin']) {
    const page = await pageFor(fixture('reading-list-counts-fixture.php', { ERC_READING_COUNT_MODE: mode }));
    await page.evaluate(() => {
      window.__reading = JSON.parse(document.querySelector('#training-initial-data').textContent);
      window.__reading.assignments[0].readings = [{ id: 1, date: '2026-09-01', source: 'self' }];
      document.querySelector('#training-initial-data').textContent = JSON.stringify(window.__reading);
      window.ERCHub = { ...window.ERCHub, api: async () => ({ data: structuredClone(window.__reading) }), toast: () => {} };
    });
    await script(page, 'training.js');
    if (mode === 'admin') {
      await page.locator('[data-training-person-group] > summary').click();
      await page.locator('[data-training-person-category] > summary').click();
      await page.locator('[data-training-assignment-detail="1"] > summary').click();
      await page.locator('[data-training-edit-assignment="1"] input[name="due_on"]').fill('2027-01-01');
    } else {
      await page.locator('[data-training-mine-category] > summary').click();
      await page.locator('[data-training-reading-history="1"] > summary').click();
    }
    await page.evaluate(() => {
      document.activeElement.blur();
      window.__readingCard = document.querySelector('[data-training-row="1"]');
      window.__readingNeighbour = document.querySelector('[data-training-row="2"]');
      window.__reading.assignments[1].title = 'Updated neighbouring reading';
      document.querySelector('[data-training-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-training-row="2"]').textContent.includes('Updated neighbouring reading'));
    assert.equal(await page.evaluate(() => window.__readingCard === document.querySelector('[data-training-row="1"]') && window.__readingNeighbour === document.querySelector('[data-training-row="2"]')), true);
    if (mode === 'admin') {
      assert.equal(await page.locator('[data-training-assignment-detail="1"]').evaluate((node) => node.open), true);
      assert.equal(await page.locator('[data-training-edit-assignment="1"] input[name="due_on"]').inputValue(), '2027-01-01');
    } else assert.equal(await page.locator('[data-training-reading-history="1"]').evaluate((node) => node.open), true);
    console.log(`Reading List ${mode}: stable cards, nested disclosures and blurred drafts passed.`);
    await page.close();
  }

  // Generic page-patching path covers Notices, Call/IT logs, Leave, Brew Fund,
  // Appraisals, Tests and Threat Levels. Verify client enhancement preservation.
  const page = await pageFor('<div class="page-content" data-live-module="calls" data-live-revision="1"><div data-live-status><span>Live updates on</span></div><section id="records"><article data-call-id="1" class="call-row"><strong>Unchanged call</strong><details><summary>Details</summary><input name="note" value=""><audio controls src="/audio.wav"></audio><div id="preview">Preview source</div></details></article><article data-call-id="2" class="call-row"><strong>Other call</strong></article></section></div>');
  await page.evaluate(() => {
    window.__nextHTML = document.querySelector('[data-live-module]').outerHTML;
    // Enhancements exist before live-module starts, as on the real site.
    document.querySelector('[data-call-id="1"] strong').style.setProperty('font-weight', '900', 'important');
    document.querySelector('[data-call-id="1"] strong').dataset.siteBoldApplied = '1';
    window.EventSource = class { static OPEN = 1; addEventListener() {} close() {} };
    window.ERCHub = { ...window.ERCHub, formatRelative: () => 'Now' };
    window.fetch = async () => ({ ok: true, status: 200, redirected: false, text: async () => window.__nextHTML });
  });
  await script(page, 'live-module.js');
  await page.evaluate(() => {
    const row = document.querySelector('[data-call-id="1"]');
    window.__row = row;
    row.querySelector('details').open = true;
    row.querySelector('input').value = 'Unsaved draft after blur';
    window.__audio = row.querySelector('audio');
    window.__preview = row.querySelector('#preview');
    window.__preview.textContent = 'Loaded browser thumbnail';
    row.querySelector('strong').style.setProperty('font-weight', '900', 'important');
    row.querySelector('strong').dataset.siteBoldApplied = '1';
    window.__rowChanges = 0;
    new MutationObserver((records) => { window.__rowChanges += records.length; }).observe(row, { childList: true, characterData: true, subtree: true, attributes: true });
    window.__nextHTML = window.__nextHTML.replace('Other call', 'Updated call').replace('data-live-revision="1"', 'data-live-revision="2"');
    window.ERCHubLive.refresh();
  });
  await page.waitForFunction(() => document.querySelector('[data-call-id="2"] strong').textContent === 'Updated call');
  assert.deepEqual(await page.evaluate(() => ({
    row: window.__row === document.querySelector('[data-call-id="1"]'),
    audio: window.__audio === document.querySelector('audio'),
    preview: document.querySelector('#preview').textContent,
    open: document.querySelector('details').open,
    value: document.querySelector('input').value,
    mutations: window.__rowChanges,
  })), { row: true, audio: true, preview: 'Loaded browser thumbnail', open: true, value: 'Unsaved draft after blur', mutations: 0 });
  // Apply/delete/reintroduce the same ID rapidly: no late exit animation may
  // remove the latest row, and same-node text edits must still arrive.
  await page.evaluate(() => {
    const parsed = new DOMParser().parseFromString(window.__nextHTML, 'text/html');
    parsed.querySelector('[data-call-id="2"]').remove();
    window.__nextHTML = parsed.body.innerHTML;
    window.ERCHubLive.refresh();
  });
  await page.waitForFunction(() => !document.querySelector('[data-call-id="2"]'));
  await page.evaluate(() => {
    window.__nextHTML = window.__nextHTML.replace('</section>', '<article data-call-id="2" class="call-row"><strong>Returned call</strong></article></section>');
    window.ERCHubLive.refresh();
  });
  await page.waitForSelector('[data-call-id="2"]');
  await page.waitForTimeout(400);
  assert.equal(await page.locator('[data-call-id="2"] strong').textContent(), 'Returned call');
  // A forced refresh arriving during a slow request must discard the stale
  // response and fetch the latest state, without flashing the older text.
  await page.evaluate(() => {
    window.__nextHTML = window.__nextHTML.replace('Returned call', 'Stale call');
    window.__delay = true;
    window.fetch = async () => {
      const html = window.__nextHTML;
      if (window.__delay) await new Promise((done) => { window.__releasePage = done; });
      return { ok: true, status: 200, redirected: false, text: async () => html };
    };
    window.__staleShown = false;
    new MutationObserver(() => {
      window.__staleShown ||= document.querySelector('[data-call-id="2"] strong').textContent === 'Stale call';
    }).observe(document.querySelector('[data-call-id="2"]'), { childList: true, characterData: true, subtree: true });
    window.ERCHubLive.refresh();
  });
  await page.waitForFunction(() => Boolean(window.__releasePage));
  await page.evaluate(() => {
    window.__nextHTML = window.__nextHTML.replace('Stale call', 'Latest call');
    window.ERCHubLive.refresh();
    window.__delay = false;
    window.__releasePage();
  });
  await page.waitForFunction(() => document.querySelector('[data-call-id="2"] strong').textContent === 'Latest call');
  assert.equal(await page.evaluate(() => window.__staleShown), false);
  console.log('Shared page updates: unchanged text/media, disclosures, drafts, and rapid removal/rearrival passed.');
  await page.close();

  // Exercise actual Notice Board hydration, Classic/Standard controls and its
  // browser-created players through a full server-rendered refresh.
  const notices = await pageFor(fixture('test_notice_board_layout_render.php', { ERC_NOTICE_LIVE_COLUMNS_FIXTURE: '1' }));
  await notices.route('https://www.youtube-nocookie.com/**', (route) => route.fulfill({ contentType: 'text/html', body: '<title>Video player</title>' }));
  await notices.evaluate(() => {
    document.querySelector('.notice-copy').textContent = 'Listen https://files.example.com/briefing.mp3 Watch https://youtu.be/dQw4w9WgXcQ';
    window.__nextHTML = document.querySelector('[data-notice-board]').outerHTML;
    window.__calls = 0;
    window.ERCHub = { ...window.ERCHub, api: async () => ({ ok: true, data: [] }), formatRelative: () => 'Recently', toast: () => {} };
    window.EventSource = class { static OPEN = 1; addEventListener() {} close() {} };
    window.fetch = async () => ({ ok: true, status: 200, redirected: false, text: async () => window.__nextHTML });
  });
  // app.js captured the original fixture; this intentional test-only edit
  // precedes the live module, so the first refresh may update that one copy.
  await script(notices, 'live-module.js');
  await script(notices, 'link-previews.js');
  await script(notices, 'notice-board.js');
  await script(notices, 'notice-board-views.js');
  await notices.locator('[data-notice-lab-view]').selectOption('standard');
  await notices.evaluate(() => window.ERCHubLive.refresh());
  await twoFrames(notices);
  await notices.evaluate(() => {
    window.__audio = document.querySelector('.notice-link-previews audio');
    window.__frame = document.querySelector('.notice-link-previews iframe');
    const updated = new DOMParser().parseFromString(window.__nextHTML, 'text/html');
    updated.querySelector('#notice-4').classList.add('live-tested');
    window.__nextHTML = updated.body.innerHTML;
    window.ERCHubLive.refresh();
  });
  await notices.waitForSelector('#notice-4.live-tested');
  assert.equal(await notices.evaluate(() => window.__audio === document.querySelector('.notice-link-previews audio') && window.__frame === document.querySelector('.notice-link-previews iframe')), true, 'Notice players must survive real unrelated page patches.');
  assert.equal(await notices.locator('[data-notice-lab-view]').inputValue(), 'standard');
  assert.equal(await notices.locator('.notice-link-previews audio').count(), 1);
  console.log('Actual Notice Board page patch: media identity and chosen view preserved.');
  await notices.close();

  // The bell and full notification inbox use the same keyed reconciler.
  const notifications = await browser.newPage();
  let notificationData = { unread_count: 2, items: [1, 2].map((id) => ({ id, type: 'custom_reminder',
    title: `Reminder ${id}`, message: 'Notification details', link_url: '/rota', created_at: '2026-10-05T09:00:00Z', is_read: false })) };
  await notifications.route('https://notifications.test/**', (route) => route.request().url().includes('/api/')
    ? route.fulfill({ contentType: 'application/json', body: JSON.stringify({ ok: true, data: notificationData }) })
    : route.fulfill({ contentType: 'text/html', body: '<body data-notifications-live="0" data-session-idle-minutes="0"><button data-notification-trigger>Notifications</button><div data-notification-menu hidden><div data-notification-list></div></div><div data-notification-page-list></div></body>' }));
  notifications.on('pageerror', (error) => errors.push(error.message));
  await notifications.goto('https://notifications.test/notifications');
  await script(notifications, 'app.js');
  await notifications.locator('[data-notification-trigger]').click();
  await notifications.waitForSelector('[data-page-notification-id="1"]');
  await notifications.evaluate(() => {
    window.__mini = document.querySelector('[data-notification-id="1"]');
    window.__inbox = document.querySelector('[data-page-notification-id="1"]');
    window.__mini.focus();
  });
  notificationData.items[1].title = 'Updated reminder';
  await notifications.evaluate(() => {
    document.querySelector('[data-notification-menu]').hidden = true;
    document.querySelector('[data-notification-trigger]').click();
  });
  await notifications.waitForFunction(() => document.querySelector('[data-page-notification-id="2"] strong').textContent === 'Updated reminder');
  assert.equal(await notifications.evaluate(() => window.__mini === document.querySelector('[data-notification-id="1"]')
    && window.__inbox === document.querySelector('[data-page-notification-id="1"]') && document.activeElement === window.__mini), true);
  console.log('Notification bell and inbox: stable neighbouring links and focus passed.');
  await notifications.close();
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
