import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (count, manager = false) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_HOURS_TRACKER_FIXTURE: '1', ERC_HOURS_REVIEW_COUNT: String(count), ERC_HOURS_TRACKER_MANAGER: manager ? '1' : '0' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
try {
  for (const width of [1440, 390]) {
    const page = await browser.newPage({ viewport: { width, height: 950 } });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setContent(fixture(151));
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    const buttonBadge = page.locator('button[data-open-hours-tracker] [data-hours-review-count]');
    const menuBadge = page.locator('[data-site-nav-id="hours-tracker"] [data-hours-review-count]');
    assert.equal(await buttonBadge.isVisible(), true, 'The full pending total must be visible before the popup is opened.');
    assert.equal(await buttonBadge.textContent(), '151');
    assert.equal(await buttonBadge.getAttribute('aria-label'), '151 entries awaiting approval');
    assert.equal(await menuBadge.textContent(), '151', 'The menu and page button must have the same full total before opening the popup.');
    assert.equal(await menuBadge.evaluate((badge) => badge.hidden), false);
    assert.equal(await menuBadge.evaluate((badge) => getComputedStyle(badge).backgroundColor), await buttonBadge.evaluate((badge) => getComputedStyle(badge).backgroundColor), 'Both badges should use the shared amber style.');
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      const pending = { id: 61, creditor_user_id: 2, creditor_name: 'Test Colleague', debtor_user_id: null, debtor_name: null,
        entry_type: 'earned', minutes: 60, occurred_on: '2030-01-01', note: 'Pending fixture entry', status: 'pending',
        submitted_by_user_id: 2, submitter_name: 'Test Colleague', is_scheduled: false };
      window.__badgeData = { today: '2030-01-01', people: [],
        balances: [{ person: 'Test Colleague', company: false, direction: 'owed_to_me', minutes: 990 }], entries: [],
        review: [pending], review_count: 151, can_review: true, all_people: [], admin_balances: [], adjustments: [],
        can_view_all_balances: true, all_balances: [], all_scheduled_entries: [] };
      window.__badgeReads = 0;
      window.ERCHub = { ...window.ERCHub, confirm: async () => true, toast: () => {}, api: async (path, options) => {
        if (path === '/api/leave/hours' && !options?.method) {
          window.__badgeReads += 1;
          return { data: structuredClone(window.__badgeData) };
        }
        if (path === '/api/leave/hours/61/review') {
          window.__badgeData.review_count = 150;
          window.__badgeData.review = [];
          return { entry: { ...pending, status: 'approved' } };
        }
        throw new Error(`Unexpected badge API call: ${path}`);
      } };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/hours-tracker.js') });
    assert.equal(await page.evaluate(() => window.__badgeReads), 0, 'Rendering the badge must not download the whole tracker before opening it.');
    await page.locator('button[data-open-hours-tracker]').click();
    await page.waitForFunction(() => document.querySelector('[data-hours-loading]').hidden);
    assert.equal(await page.locator('[data-hours-review-count]').count(), 3);
    for (const badge of await page.locator('[data-hours-review-count]').all()) assert.equal(await badge.textContent(), '151');
    assert.equal(await page.locator('[data-hours-owed-to-me]').textContent(), '16h 30m', 'The badge must represent entries to approve, not the hour balance.');
    await page.locator('[data-hours-tab="review"]').click();
    await page.locator('[data-hours-decision="approved"]').click();
    await page.waitForFunction(() => document.querySelector('button[data-open-hours-tracker] [data-hours-review-count]').textContent === '150');
    for (const badge of await page.locator('[data-hours-review-count]').all()) assert.equal(await badge.textContent(), '150');
    await page.locator('[data-hours-dialog] [data-dialog-close]').first().click();
    await page.evaluate(() => { window.__badgeData.review_count = 0; window.__badgeData.review = []; });
    await page.locator('button[data-open-hours-tracker]').click();
    await page.waitForFunction(() => document.querySelector('button[data-open-hours-tracker] [data-hours-review-count]').hidden);
    for (const badge of await page.locator('[data-hours-review-count]').all()) assert.equal(await badge.isVisible(), false, 'Zero counts must not leave an empty coloured badge.');
    await page.close();
    console.log(`Hours Tracker badge ${width}px: first render, full total, shared approval updates and zero hiding passed.`);
  }

  const manager = await browser.newPage();
  await manager.setContent(fixture(151, true));
  await manager.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  for (const badge of await manager.locator('[data-hours-review-count]').all()) assert.equal(await badge.isVisible(), false, 'A balance-viewing manager must not see administrator approval counts.');
  assert.equal(await manager.locator('[data-hours-tab="review"]').count(), 0);
  await manager.close();

  // Exercise the actual shared live renderer while the tracker is closed.
  const live = await browser.newPage();
  live.on('pageerror', error => errors.push(error.message));
  let currentCount = 1;
  let currentRevision = 0;
  let pageRenders = 0;
  await live.route('https://hours-badge.test/**', (route) => {
    pageRenders++;
    return route.fulfill({ contentType: 'text/html', body: fixture(currentCount).replace(/data-live-revision="\d+"/, `data-live-revision="${currentRevision}"`) });
  });
  await live.goto('https://hours-badge.test/leave');
  await live.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await live.evaluate(() => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    window.EventSource = class extends EventTarget {
      static OPEN = 1;
      readyState = 1;
      constructor(url) { super(); if (url.includes('channel=leave')) window.__leaveStream = this; }
      close() {}
    };
  });
  await live.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await live.addScriptTag({ path: resolve(root, 'public/assets/live-module.js') });
  await live.evaluate(() => document.dispatchEvent(new Event('DOMContentLoaded')));
  const liveBadge = live.locator('button[data-open-hours-tracker] [data-hours-review-count]');
  const liveMenuBadge = live.locator('[data-site-nav-id="hours-tracker"] [data-hours-review-count]');
  assert.equal(await liveBadge.textContent(), '1');
  currentCount = 4; await live.evaluate(() => window.ERCHubLive.refresh());
  assert.equal(await liveBadge.textContent(), '4');
  assert.equal(await liveMenuBadge.textContent(), '4', 'Live Leave rendering must also synchronise the menu badge outside the page root.');
  currentCount = 0; await live.evaluate(() => window.ERCHubLive.refresh());
  assert.equal(await liveBadge.isVisible(), false);
  assert.equal(await liveMenuBadge.evaluate((badge) => badge.hidden), true);

  await live.evaluate(() => {
    const entry = id => ({ id, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null,
      debtor_name: 'Company', entry_type: 'earned', minutes: 60, occurred_on: '2030-01-01', note: 'Entry note',
      status: 'pending', submitted_by_user_id: 1, submitter_name: 'Test Admin', is_scheduled: false });
    const approval = (id, day) => ({
      ...entry(id), decision: 'approved', status: 'approved', reviewed_at: `2030-01-0${day}T08:00:00Z`,
      reviewer_name: 'Fixture Reviewer', review_note: 'Approved by another reviewer',
    });
    const state = window.__hoursLive = {
      reads: 0, errors: [], failNext: false, delayNext: false, release: null, entry, approval,
      decisions: [approval(43, 3), approval(42, 2), approval(41, 1)],
      data: {
        today: '2030-01-01', timezone: 'Europe/London', people: [], review: [], review_count: 0, can_review: true,
        balances: [{ person: 'Company', company: true, direction: 'owed_to_me', minutes: 60 }],
        entries: [], all_people: [], admin_balances: [], adjustments: [], can_view_all_balances: true,
        all_balances: [{ creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null, debtor_name: 'Company', minutes: 60 }],
        all_scheduled_entries: [{ ...entry(81), occurred_on: '2030-01-10', status: 'approved', is_scheduled: true }],
      },
    };
    window.ERCHub = { ...window.ERCHub, toast: (...args) => state.errors.push(args), api: async path => {
      if (path === '/api/leave/hours') {
        state.reads++;
        if (state.failNext) { state.failNext = false; throw new Error('Temporary connection loss'); }
        const snapshot = structuredClone(state.data);
        if (state.delayNext) {
          state.delayNext = false;
          await new Promise(resolve => { state.release = resolve; });
        }
        return { data: snapshot };
      }
      if (path.startsWith('/api/leave/hours/approval-audit')) {
        const cursor = Number(new URL(path, location.href).searchParams.get('before'));
        const start = cursor ? state.decisions.findIndex(decision => decision.id === cursor) + 1 : 0;
        const entries = state.decisions.slice(start, start + 2);
        return { data: { entries, next_before: state.decisions.length > start + 2 ? entries.at(-1).id : null } };
      }
      throw new Error(`Unexpected live hours API call: ${path}`);
    } };
  });
  await live.addScriptTag({ path: resolve(root, 'public/assets/hours-tracker.js') });
  const sendRevision = async (count, increments = 1) => {
    currentCount = count;
    const first = currentRevision + 1;
    currentRevision += increments;
    await live.evaluate(([first, last]) => {
      for (let revision = first; revision <= last; revision++) {
        window.__leaveStream.dispatchEvent(new MessageEvent('module', { data: JSON.stringify({ revision }) }));
      }
    }, [first, currentRevision]);
  };
  const tracker = live.locator('[data-hours-dialog]');
  const readCount = () => live.evaluate(() => window.__hoursLive.reads);
  const initialPageRenders = pageRenders;
  await live.locator('button[data-open-hours-tracker]').click();
  await tracker.locator('[data-hours-mine-tab="company"]').click();
  const draft = tracker.locator('[data-hours-form] [name="note"]');
  await draft.fill('Draft tracked hours');
  await draft.evaluate(field => field.setSelectionRange(2, 8));
  await live.evaluate(() => {
    const { data, entry } = window.__hoursLive;
    data.balances[0].minutes = data.all_balances[0].minutes = 120;
    data.all_scheduled_entries[0].awaiting_reply = true;
    data.entries = [...data.all_scheduled_entries];
    data.review = [entry(61), entry(62)];
    data.review_count = 2;
  });
  await sendRevision(2, 3);
  await live.waitForFunction(() => document.querySelector('[data-hours-owed-to-me]').textContent === '2h');
  assert.equal(await readCount(), 2, 'A burst of SSE revisions must result in one hours refresh.');
  assert.equal(await liveMenuBadge.textContent(), '2');
  assert.deepEqual(await draft.evaluate(field => [field.value, document.activeElement === field, field.selectionStart, field.selectionEnd]),
    ['Draft tracked hours', true, 2, 8]);
  const heldHistory = tracker.locator('[data-hours-entries] [data-hours-entry-id="81"]');
  assert.equal(await heldHistory.locator('.hours-entry-status').textContent(), 'Awaiting shift reply');
  await tracker.locator('[data-hours-tab="all"]').click();
  assert.equal(await tracker.locator('[data-hours-balance-person="1"] .hours-projected-amount').count(), 0,
    'A held item must make no contribution to the projected balance.');
  await tracker.locator('[data-hours-tab="scheduled"]').click();
  await tracker.locator('[data-hours-scheduled-filter]').fill('Test Admin');
  const heldSchedule = tracker.locator('[data-hours-scheduled-entry-id="81"]');
  assert.match(await heldSchedule.textContent(), /Awaiting shift reply/);
  assert.equal(await heldSchedule.locator('[data-hours-cancel]').isVisible(), true, 'A held booking can still be cancelled.');
  await tracker.locator('[data-hours-scheduled-filter]').clear();

  await tracker.locator('[data-hours-tab="review"]').click();
  const note = tracker.locator('[data-hours-entry-id="62"] [data-hours-review-note]');
  await note.fill('In-progress review note');
  await note.evaluate(field => field.setSelectionRange(3, 9));
  await live.evaluate(() => {
    const { data, entry } = window.__hoursLive;
    data.review = [entry(62), entry(63)];
    data.all_scheduled_entries = [];
    data.entries = [];
  });
  await sendRevision(2);
  await tracker.locator('[data-hours-entry-id="63"]').waitFor();
  assert.equal(await tracker.locator('[data-hours-entry-id="61"]').count(), 0);
  assert.deepEqual(await note.evaluate(field => [field.value, document.activeElement === field, field.selectionStart, field.selectionEnd]),
    ['In-progress review note', true, 3, 9]);
  await tracker.locator('[data-hours-tab="scheduled"]').click();
  await tracker.getByText('No approved scheduled hours.').waitFor();

  await tracker.locator('[data-hours-tab="all"]').click();
  const filter = tracker.locator('[data-hours-all-filter]');
  await filter.fill('Test Admin');
  const account = tracker.locator('[data-hours-balance-person="1"]');
  assert.equal(await account.evaluate(details => details.open), true);
  await live.evaluate(() => {
    const state = window.__hoursLive;
    state.delayNext = true;
    state.data.balances[0].minutes = state.data.all_balances[0].minutes = 180;
  });
  await sendRevision(2);
  await live.waitForFunction(() => Boolean(window.__hoursLive.release));
  await live.evaluate(() => {
    const state = window.__hoursLive;
    state.data.balances[0].minutes = state.data.all_balances[0].minutes = 240;
  });
  await sendRevision(2);
  await live.evaluate(() => window.__hoursLive.release());
  await live.waitForFunction(() => document.querySelector('[data-hours-balance-person="1"] summary').textContent.includes('4h'));
  assert.equal(await filter.inputValue(), 'Test Admin');
  assert.equal(await account.evaluate(details => details.open), true);
  assert.equal(await readCount(), 5, 'A revision during a request must be picked up by a follow-up request.');

  await tracker.locator('[data-hours-tab="review"]').click();
  await tracker.locator('[data-hours-approval-tab="audit"]').click();
  await tracker.locator('[data-hours-approval-older]').click();
  const olderDecision = tracker.locator('[data-hours-approval-id="41"]');
  await olderDecision.locator('summary').click();
  await live.evaluate(() => {
    const state = window.__hoursLive;
    state.failNext = true;
    state.data.review = [state.entry(63)];
    state.data.review_count = 1;
    state.decisions.unshift(state.approval(44, 4));
    state.decisions.find(entry => entry.id === 41).status = 'withdrawn';
  });
  await sendRevision(1);
  await tracker.locator('[data-hours-approval-id="44"]').waitFor();
  await olderDecision.getByText('Withdrawn Later').waitFor();
  assert.equal(await olderDecision.locator('details').evaluate(details => details.open), true);
  assert.equal(await liveMenuBadge.textContent(), '1');

  await tracker.locator('[data-hours-tab="audit"]').click();
  const rotaAudit = tracker.locator('[data-hours-audit-panel="rota"]');
  const trackerAudit = tracker.locator('[data-hours-audit-panel="tracker"]');
  await trackerAudit.getByText('No audit activity from the Hours Tracker yet.').waitFor();
  await tracker.getByRole('tab', { name: 'In Rota' }).click();
  await rotaAudit.getByText('No tracked-hours activity from the Rota yet.').waitFor();
  await live.evaluate(() => {
    const { data, entry } = window.__hoursLive;
    data.audit_trail = [
      { key: 'rota:95', id: 95, source: 'rota', action: 'rota_hours_credited', actor_username: 'colleague',
        occurred_on: '2030-01-01', recorded_at: '2030-01-01T09:00:00Z', summary: 'New Rota credit' },
      { key: 'adjustment:95', id: 95, source: 'adjustment', recorded_at: '2030-01-01T08:00:00Z',
        entry: { ...entry(95), entry_type: 'adjust_add', note: 'New correction', status: 'approved' } },
    ];
  });
  await sendRevision(1);
  await rotaAudit.getByText('New Rota credit').waitFor();
  assert.equal(await trackerAudit.isVisible(), false, 'Live updates must keep the selected audit tab.');
  await tracker.getByRole('tab', { name: 'In Hours Tracker' }).click();
  await trackerAudit.getByText('New correction').waitFor();
  assert.equal(await trackerAudit.locator('[data-hours-audit-key="rota:95"]').count(), 0);
  assert.deepEqual(await live.evaluate(() => window.__hoursLive.errors), []);
  assert.equal(pageRenders, initialPageRenders, 'The popup must refresh JSON without replacing the Leave page.');

  await tracker.locator('[data-dialog-close]').first().click();
  const beforeClosed = await readCount();
  await sendRevision(0);
  await live.waitForFunction(revision => document.querySelector('[data-live-module="leave"]').dataset.liveRevision === String(revision), currentRevision);
  assert.equal(await readCount(), beforeClosed, 'The closed popup should not download hours data.');
  assert.equal(await liveBadge.isVisible(), false);
  await live.close();
  assert.deepEqual(errors, []);
  console.log('Hours Tracker: shared stream, live balances, review notes and audit, retry, and closed-popup badge updates passed.');
} finally {
  await browser.close();
}
