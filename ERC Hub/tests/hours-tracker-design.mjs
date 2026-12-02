import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_HOURS_TRACKER_FIXTURE: '1' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const output = resolve(root, 'tmp/hours-tracker-design');
mkdirSync(output, { recursive: true });
const additions = ['earned', 'adjust_add', 'rota_extra', 'rota_ss_add', 'rota_cs_add', 'rota_shift_plus'];
const deductions = ['repaid', 'adjust_remove', 'rota_do', 'rota_ss_deduct', 'rota_cs_deduct', 'rota_shift_minus'];
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const settled = (page) => page.waitForFunction(() => document.getAnimations().every(animation =>
  animation.playState !== 'running' || animation.effect?.getComputedTiming().iterations === Infinity));

try {
  const sizes = [[1440, 960], [1024, 700], [768, 700], [520, 700], [390, 844], [320, 600]];
  for (const [width, height] of sizes.filter(([width]) => !process.env.ERC_HOURS_DESIGN_WIDTH || width === Number(process.env.ERC_HOURS_DESIGN_WIDTH))) {
    const page = await browser.newPage({ viewport: { width, height } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent(markup);
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(({ additions, deductions }) => {
      const entry = (id, type, extra = {}) => ({ id, creditor_user_id: 1, creditor_name: 'Sam', debtor_user_id: null,
        debtor_name: 'Company', entry_type: type, minutes: 180, occurred_on: '2026-10-25', note: 'Time recorded for the team.',
        status: 'approved', submitted_by_user_id: 1, submitter_name: 'Sam', is_scheduled: false, ...extra });
      const future = entry(503, 'repaid', { occurred_on: '2026-11-02', is_scheduled: true, note: 'Taking back time next week.' });
      const pending = entry(504, 'repaid', { creditor_user_id: 2, creditor_name: 'Tony', status: 'pending',
        submitted_by_user_id: 2, submitter_name: 'Tony', note: 'Taking 3 hours back from the company.' });
      window.__designData = {
        today: '2026-10-25', timezone: 'Europe/London', owed_to_me_minutes: 300, i_owe_minutes: 90,
        people: [{ id: 2, name: 'Tony' }, { id: 3, name: 'Marlon' }],
        all_people: [{ id: 1, name: 'Sam' }, { id: 2, name: 'Tony' }, { id: 3, name: 'Marlon' }],
        balances: [{ person: 'Company', company: true, direction: 'owed_to_me', minutes: 180 },
          { person: 'Tony', company: false, direction: 'owed_to_me', minutes: 120 },
          { person: 'Marlon', company: false, direction: 'i_owe', minutes: 90 }],
        entries: [...additions, ...deductions].map((type, index) => entry(index + 10, type)),
        review: [pending, entry(505, 'earned', { creditor_user_id: 3, creditor_name: 'Marlon', status: 'pending',
          minutes: 90, submitted_by_user_id: 3, submitter_name: 'Marlon', note: 'Covered the start of an evening shift.' })],
        review_count: 2, can_review: true, can_view_all_balances: true,
        admin_balances: [{ creditor_user_id: 1, debtor_user_id: null, minutes: 180 }],
        all_balances: [{ creditor_user_id: 1, creditor_name: 'Sam', debtor_user_id: null, debtor_name: 'Company', minutes: 180 },
          { creditor_user_id: 1, creditor_name: 'Sam', debtor_user_id: 2, debtor_name: 'Tony', minutes: 120 },
          { creditor_user_id: 3, creditor_name: 'Marlon', debtor_user_id: 1, debtor_name: 'Sam', minutes: 90 }],
        all_scheduled_entries: [future], adjustments: [], audit_trail: [],
      };
      window.__designData.entries.push(future, entry(501, 'repaid', { note: 'Took 3 hours back from the company.' }),
        entry(506, 'earned', { occurred_on: '2026-10-01', status: 'declined' }),
        entry(507, 'earned', { occurred_on: '2026-10-01', status: 'withdrawn' }),
        entry(508, 'repaid', { occurred_on: '2026-10-01', status: 'cancelled' }),
        entry(509, 'repaid', { creditor_user_id: 2, creditor_name: 'Tony', debtor_user_id: 1, debtor_name: 'Sam' }));
      window.__designWrites = [];
      window.__designConfirms = [];
      const recorded = (item, decision, extra = {}) => ({ ...item, decision, status: decision, reviewer_name: 'Marlon',
        reviewed_at: '2026-10-28T15:13:00Z', review_note: null, ...extra });
      const approvals = [
        recorded(future, 'approved', { status: 'cancelled', review_note: 'Checked against the schedule.' }),
        recorded(entry(502, 'earned'), 'declined', { review_note: 'Already entered.', reviewed_at: '2026-10-27T12:10:00Z' }),
      ];
      window.ERCHub = { ...window.ERCHub, toast: () => {},
        confirm: async options => { window.__designConfirms.push(options); return true; },
        api: async (path, options) => {
          if (path === '/api/leave/hours' && !options?.method) return { data: structuredClone(window.__designData) };
          if (path === '/api/leave/hours/approval-audit') return { data: { entries: approvals, next_before: 502 } };
          if (path === '/api/leave/hours/approval-audit?before=502') return { data: {
            entries: [recorded(entry(500, 'earned'), 'approved', { reviewed_at: '2026-10-25T10:12:00Z' })], next_before: null,
          } };
          if (path === '/api/leave/hours' && options?.method === 'POST') {
            window.__designWrites.push(options.body); return {};
          }
          if (path === '/api/leave/hours/504/review') {
            window.__designWrites.push(options.body);
            const saved = recorded(pending, 'approved', { reviewed_at: '2026-10-28T16:00:00Z' });
            approvals.unshift(saved);
            window.__designData.review = window.__designData.review.filter(item => item.id !== pending.id);
            window.__designData.review_count--;
            return { entry: saved };
          }
          throw new Error(`Unexpected design API request: ${path}`);
        },
      };
    }, { additions, deductions });
    await page.addScriptTag({ path: resolve(root, 'public/assets/hours-tracker.js') });
    await page.locator('button[data-open-hours-tracker]').click();
    await page.waitForFunction(() => document.querySelector('[data-hours-loading]').hidden);
    const dialog = page.locator('[data-hours-dialog]');
    const form = dialog.locator('[data-hours-form]');
    assert.equal(await dialog.locator('[data-hours-owed-to-me]').textContent(), '2h');
    assert.equal(await dialog.locator('[data-hours-i-owe]').textContent(), '1h 30m');
    assert.equal(await dialog.locator('.hours-party-balance').count(), 2);
    assert.equal(await dialog.locator('.hours-party-balance').first().getAttribute('aria-label'), 'Tony owes you 2h');
    assert.equal(await dialog.locator('.hours-party-balance').last().getAttribute('aria-label'), 'You owe Marlon 1h 30m');
    await settled(page);
    await dialog.screenshot({ path: resolve(output, `my-hours-${width}.png`) });
    await dialog.locator('[data-hours-record]').click();
    assert.equal(await form.locator('[name="entry_type"][value="earned"]').evaluate(node => node === document.activeElement), true, 'The record shortcut must lead to the entry controls.');

    await dialog.locator('[data-hours-mine-tab="company"]').click();
    await form.locator('[name="entry_type"][value="repaid"]').check();
    await form.locator('[name="hours"]').fill('3');
    assert.match(await dialog.locator('[data-hours-preview]').textContent(), /You take back 3h from the company/);
    assert.match(await dialog.locator('[data-hours-preview]').textContent(), /does not earn extra hours/);
    assert.equal(await form.locator('[data-hours-colleague-field]').isHidden(), true);
    await dialog.locator('[data-hours-mine-tab="peers"]').click();
    await form.locator('[name="hours"]').fill('3');
    await form.locator('[name="entry_type"][value="repaid"]').check();
    await form.locator('[name="relationship"]').selectOption('i_owe_colleague');
    await form.locator('[name="counterparty_id"]').selectOption('2');
    assert.match(await dialog.locator('[data-hours-preview]').textContent(), /You repay 3h to Tony/);
    await form.locator('[name="entry_type"][value="earned"]').check();
    assert.match(await dialog.locator('[data-hours-preview]').textContent(), /You owe Tony 3h more/);
    await form.locator('[name="relationship"]').selectOption('colleague_owes_me');
    assert.match(await dialog.locator('[data-hours-preview]').textContent(), /Tony owes you 3h more/);
    await form.locator('[name="entry_type"][value="repaid"]').check();
    await dialog.locator('[data-hours-mine-tab="company"]').click();
    await form.locator('[name="occurred_on"]').fill('2026-11-02');
    assert.match(await dialog.locator('[data-hours-preview]').textContent(), /Scheduled for 2 Nov 2026/);
    await form.locator('[name="note"]').fill('UI test: time taken back');
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__designWrites.length === 1);
    assert.deepEqual(await page.evaluate(() => window.__designWrites[0]), { relationship: 'company_owes_me',
      counterparty_id: null, entry_type: 'repaid', occurred_on: '2026-11-02', minutes: 180, note: 'UI test: time taken back' });
    assert.equal(await dialog.locator('[data-hours-owed-to-me]').textContent(), '3h', 'Preview/submission must not invent a new balance.');

    for (const [index, type] of [...additions, ...deductions].entries()) {
      const card = dialog.locator(`[data-hours-entries] [data-hours-entry-id="${index + 10}"]`);
      const amount = card.locator('.hours-entry-duration');
      assert.equal(await amount.textContent(), `${additions.includes(type) ? '+' : '−'}3h`, `${type} sign is wrong.`);
      assert.equal(await amount.evaluate(node => getComputedStyle(node).color), additions.includes(type) ? 'rgb(37, 91, 146)' : 'rgb(153, 85, 13)', `${type} colour is wrong.`);
      assert.match(await card.locator('.hours-entry-status').textContent(), /Approved · counted/);
    }
    await dialog.locator('[data-hours-mine-tab="peers"]').click();
    assert.match(await dialog.locator('[data-hours-entries] [data-hours-entry-id="509"] .hours-entry-effect').textContent(), /You repay 3h to Tony/);
    await dialog.locator('[data-hours-mine-tab="company"]').click();
    assert.match(await dialog.locator('[data-hours-entries] [data-hours-entry-id="503"] .hours-entry-timing').textContent(), /current balances are unchanged/);
    for (const [id, word] of [[506, 'Declined'], [507, 'Withdrawn'], [508, 'Cancelled']]) {
      assert.match(await dialog.locator(`[data-hours-entries] [data-hours-entry-id="${id}"] .hours-entry-status`).textContent(), new RegExp(`${word} · not counted`));
    }

    for (const tab of ['review', 'adjust', 'scheduled', 'all', 'mine']) {
      await dialog.locator(`[data-hours-tab="${tab}"]`).click();
      await settled(page);
      const panel = dialog.locator(`[data-hours-panel="${tab}"]`);
      if (tab === 'review') {
        assert.equal(await panel.locator('[data-hours-entry-id="504"] .hours-entry-duration').textContent(), '−3h');
        assert.match(await panel.locator('[data-hours-entry-id="504"] .hours-entry-effect').textContent(), /Tony takes 3h back from Company/);
        assert.equal(await panel.locator('[data-hours-entry-id="504"] [data-hours-decision="approved"]').textContent(), 'Approve deduction');
        const queueTab = panel.getByRole('tab', { name: 'Awaiting Approval' });
        const auditTab = panel.getByRole('tab', { name: 'Audit Log' });
        assert.equal(await queueTab.getAttribute('aria-selected'), 'true');
        await queueTab.press('ArrowRight');
        assert.equal(await auditTab.getAttribute('aria-selected'), 'true');
        const audit = panel.getByRole('tabpanel', { name: 'Audit Log' });
        const priorApproval = audit.locator('[data-hours-approval-id="503"]');
        await priorApproval.getByText('Reviewed by Marlon', { exact: true }).waitFor();
        assert.deepEqual(await priorApproval.locator('.hours-entry-status').allTextContents(), ['Approved', 'Cancelled Later']);
        assert.equal(await priorApproval.locator('time').getAttribute('datetime'), '2026-10-28T15:13:00Z');
        assert.equal(await priorApproval.locator('.hours-approval-result b').textContent(), '−3h');
        assert.equal(await audit.locator('[data-hours-approval-id="502"] .hours-entry-status').textContent(), 'Declined');
        const reviewNote = priorApproval.getByText('Review note: Checked against the schedule.', { exact: true });
        assert.equal(await reviewNote.isVisible(), false);
        await priorApproval.getByText('Review Note and Details', { exact: true }).click();
        await reviewNote.waitFor();
        const more = audit.getByRole('button', { name: 'Load Older Decisions' });
        await more.click();
        await audit.locator('[data-hours-approval-id="500"]').waitFor();
        assert.equal(await more.isVisible(), false);
        assert.deepEqual(await audit.locator('[data-hours-approval-id]').evaluateAll(rows => rows.map(row => row.dataset.hoursApprovalId)),
          ['503', '502', '500']);
        if ([1440, 390, 320].includes(width)) await dialog.screenshot({ path: resolve(output, `approval-audit-${width}.png`) });
      }
      if (['scheduled', 'all'].includes(tab)) {
        await panel.locator('summary').first().click();
        for (const summary of await panel.locator('details details > summary').all()) await summary.click();
      }
      if (tab === 'adjust') {
        const adjust = panel.locator('[data-hours-adjust-form]');
        await adjust.locator('[name="creditor_user_id"]').selectOption('1');
        await adjust.locator('[name="direction"]').selectOption('remove');
        await adjust.locator('[name="hours"]').fill('6');
        await adjust.locator('[name="occurred_on"]').fill('2026-10-25');
        assert.match(await panel.locator('[data-hours-adjust-preview]').textContent(), /Sam owes Company 3h/);
        await adjust.locator('[name="occurred_on"]').fill('2026-11-02');
        assert.match(await panel.locator('[data-hours-adjust-preview]').textContent(), /Today’s balance will not change/);
      }
      if (tab === 'mine') {
        await panel.locator('[data-hours-history-year="2026"] > summary').click();
        await panel.locator('[data-hours-history-month="2026-10"] > summary').click();
        await panel.locator('[data-hours-history-month="2026-10"]').scrollIntoViewIfNeeded();
      }
      await settled(page);
      const geometry = await dialog.evaluate((popup) => {
        const rect = popup.getBoundingClientRect();
        const body = popup.querySelector('.hours-tracker-body');
        const active = popup.querySelector('[data-hours-panel]:not([hidden])');
        return { fits: rect.left >= -1 && rect.right <= innerWidth + 1 && rect.top >= -1 && rect.bottom <= innerHeight + 1,
          bodyFits: body.scrollWidth <= body.clientWidth + 1, panelFits: active.scrollWidth <= active.clientWidth + 1,
          overflowing: [...active.querySelectorAll('.hours-entry-card,.hours-party-balance,.hours-impact-preview,.hours-approval-row,select,input,textarea')]
            .filter(node => node.getClientRects().length && node.getBoundingClientRect().width > active.getBoundingClientRect().width + 1).map(node => node.className),
        };
      });
      assert.equal(geometry.fits, true, `Popup exceeds ${width}×${height} in ${tab}.`);
      assert.equal(geometry.bodyFits, true, `Body overflows at ${width}px in ${tab}.`);
      assert.equal(geometry.panelFits, true, `Panel overflows at ${width}px in ${tab}.`);
      assert.deepEqual(geometry.overflowing, [], `Controls overflow at ${width}px in ${tab}.`);
      if ([1440, 390, 320].includes(width)) await dialog.screenshot({ path: resolve(output, `${tab}-${width}.png`) });
    }
    await page.emulateMedia({ reducedMotion: 'reduce' });
    await form.locator('[name="entry_type"][value="earned"]').check();
    assert.equal(await dialog.locator('[data-hours-preview]').evaluate(node => node.getAnimations().length), 0);
    await form.locator('[name="entry_type"][value="earned"]').focus();
    await page.keyboard.press('ArrowRight');
    assert.equal(await form.locator('[name="entry_type"][value="repaid"]').isChecked(), true, 'The new visual entry choices must retain native radio keyboard controls.');
    if ([1440, 390, 320].includes(width)) {
      await page.evaluate(() => {
        document.documentElement.style.setProperty('--font-ui', '28px');
        document.documentElement.style.setProperty('--font-caption', '26px');
        document.documentElement.style.setProperty('--font-micro', '24px');
      });
      for (const tab of ['mine', 'review', 'adjust', 'scheduled', 'all']) {
        await dialog.locator(`[data-hours-tab="${tab}"]`).click();
        if (tab === 'review') await dialog.locator('[data-hours-approval-id="503"]').waitFor();
        const overflow = await dialog.locator(`[data-hours-panel="${tab}"]`).evaluate(panel => panel.scrollWidth > panel.clientWidth + 1);
        const overflowing = overflow ? await dialog.locator(`[data-hours-panel="${tab}"]`).evaluate(panel => {
          const box = panel.getBoundingClientRect();
          return [...panel.querySelectorAll('*')].filter(node => node.getClientRects().length
            && node.getBoundingClientRect().right > box.right + 1).map(node => ({ class: node.className, tag: node.tagName,
            width: node.getBoundingClientRect().width, scroll: node.scrollWidth, text: node.textContent.slice(0, 70) }));
        }) : [];
        assert.equal(overflow, false, `Double-sized text overflows ${tab} at ${width}px: ${JSON.stringify(overflowing)}`);
      }
      await page.evaluate(() => {
        for (const name of ['--font-ui', '--font-caption', '--font-micro']) document.documentElement.style.removeProperty(name);
      });
    }
    if (width === 1440) {
      await dialog.locator('[data-hours-tab="review"]').click();
      await dialog.getByRole('tab', { name: 'Awaiting Approval' }).click();
      await dialog.locator('[data-hours-panel="review"] [data-hours-entry-id="504"] [data-hours-decision="approved"]').click();
      await page.waitForFunction(() => window.__designConfirms.length === 1);
      assert.match(await page.evaluate(() => window.__designConfirms[0].message), /Tony takes 3h back/);
      await dialog.locator('[data-hours-review-list] [data-hours-entry-id="504"]').waitFor({ state: 'detached' });
      await dialog.getByRole('tab', { name: 'Audit Log' }).click();
      await dialog.locator('[data-hours-approval-id="504"]').waitFor();
      assert.equal(await dialog.locator('[data-hours-owed-to-me]').textContent(), '3h');
    }
    assert.deepEqual(errors, [], `Browser errors at ${width}px.`);
    await page.close();
    console.log(`Hours Tracker design ${width}px: approval audit and older decisions, clear directions, previews and all tabs passed.`);
  }
} finally {
  await browser.close();
}
