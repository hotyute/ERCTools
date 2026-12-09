import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (options) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ...options },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const otherPageMarkup = fixture({ ERC_ADMIN_MODE_FIXTURE: 'hub' });
const leaveMarkup = fixture({ ERC_HOURS_TRACKER_FIXTURE: '1' });
const deepLinkMarkup = fixture({ ERC_HOURS_TRACKER_FIXTURE: '1', ERC_HOURS_TRACKER_OPEN: '1' });
const managerMarkup = fixture({ ERC_HOURS_TRACKER_FIXTURE: '1', ERC_HOURS_TRACKER_MANAGER: '1' });
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

async function initialiseTracker(page, auditEvent = null) {
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(auditEvent => {
    window.__hoursRequests = 0;
    window.__hoursToasts = [];
    window.__hoursConfirmations = [];
    window.__hoursMutations = [];
    window.__hoursDue = false;
    window.__hoursData = {
      owed_to_me_minutes: 120, i_owe_minutes: 30, people: [{ id: 2, name: 'Test Colleague' }],
      balances: [{person:'Company',company:true,direction:'owed_to_me',minutes:90},
        {person:'Test Colleague',company:false,direction:'owed_to_me',minutes:30},
        {person:'Test Colleague',company:false,direction:'i_owe',minutes:30}],
      entries: [], review: [], review_count: 0, all_people: [], admin_balances: [], adjustments: [],
      can_view_all_balances: true,
      all_balances: [
        { creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null, debtor_name: 'Company', minutes: 90 },
        { creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: 2, debtor_name: 'Test Colleague', minutes: 30 },
        { creditor_user_id: 3, creditor_name: 'Same Name', debtor_user_id: 2, debtor_name: 'Test Colleague', minutes: 30 },
        { creditor_user_id: 4, creditor_name: 'Same Name', debtor_user_id: 2, debtor_name: 'Test Colleague', minutes: 45 },
      ],
      all_scheduled_entries: [
        { id: 83, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: 2, debtor_name: 'Test Colleague', entry_type: 'repaid', minutes: 55, occurred_on: '2030-01-04' },
        { id: 81, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null, debtor_name: 'Company', entry_type: 'adjust_add', minutes: 30, occurred_on: '2030-01-02' },
        { id: 82, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: 2, debtor_name: 'Test Colleague', entry_type: 'adjust_remove', minutes: 5, occurred_on: '2030-01-03' },
      ],
    };
    if (auditEvent) window.__hoursData.audit_trail = [auditEvent];
    window.ERCHub = {
      ...window.ERCHub,
      api: async (path, options) => {
        if ((path === '/api/leave/hours' || path === `/api/leave/hours?audit=${auditEvent?.id}`) && !options?.method) {
          window.__hoursRequests++;
          if (window.__hoursDue) {
            window.__hoursData.today = '2030-01-02';
            window.__hoursData.owed_to_me_minutes = 150;
            window.__hoursData.all_balances[0].minutes = 120;
            window.__hoursData.all_scheduled_entries = [];
            delete window.__hoursData.next_date_change_at;
            window.__hoursData.entries.forEach((item) => { item.is_scheduled = false; });
          }
          return { data: window.__hoursData };
        }
        if (path === '/api/leave/hours/adjust' && options?.method === 'POST') {
          window.__hoursMutations.push(options.body);
          const entry = {
            id: 71, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null,
            entry_type: 'adjust_add', minutes: options.body.minutes, occurred_on: options.body.occurred_on,
            note: options.body.reason, status: 'approved', is_scheduled: true, submitter_name: 'Test Admin', submitted_by_user_id: 1,
          };
          window.__hoursData.entries = [entry];
          window.__hoursData.adjustments = [entry];
          window.__hoursData.all_scheduled_entries = [{ ...entry, debtor_name: 'Company' }];
          return { entry };
        }
        const withdrawal = path.match(/^\/api\/leave\/hours\/(\d+)\/withdraw$/);
        if (withdrawal && options?.method === 'POST') {
          const entry = window.__hoursData.entries.find((item) => item.id === Number(withdrawal[1]));
          entry.status = 'withdrawn';
          return {};
        }
        const cancellation = path.match(/^\/api\/leave\/hours\/(\d+)\/cancel$/);
        if (cancellation && options?.method === 'POST') {
          if (window.__hoursCancelFailure) { window.__hoursCancelFailure = false; throw new Error('Cancellation test failure'); }
          const id = Number(cancellation[1]);
          window.__hoursMutations.push({cancelled_id:id});
          const entry = window.__hoursData.entries.find(item => item.id === id);
          Object.assign(entry, {status:'cancelled', is_scheduled:false, cancelled_by_user_id:1,
            cancelled_by_name:'Test Admin', cancelled_at:'2030-01-01T11:30:00Z'});
          window.__hoursData.all_scheduled_entries = window.__hoursData.all_scheduled_entries.filter(item => item.id !== id);
          (window.__hoursData.audit_trail ||= []).unshift({key:`cancellation:${id}`,source:'cancellation',id,recorded_at:entry.cancelled_at,entry});
          return {entry};
        }
        throw new Error(`Unexpected API call: ${path}`);
      },
      confirm: async (options) => {
        window.__hoursConfirmations.push(options);
        if (window.__holdHoursConfirmation) return new Promise(resolve => {window.__resolveHoursConfirmation = resolve;});
        return window.__hoursConfirmationResult !== false;
      },
      showDialog: (dialog) => dialog.showModal(),
      toast: (...args) => window.__hoursToasts.push(args),
    };
    window.__hoursAnimations = [];
    window.__hoursSizeAnimations = [];
    const animate = Element.prototype.animate;
    Element.prototype.animate = function (...args) {
      if (this.closest('[data-hours-balance-person], [data-hours-current-group], [data-hours-scheduled-group], [data-hours-history-year], [data-hours-history-month]')) window.__hoursAnimations.push(args);
      if (this.matches('.hours-tracker-shell')) window.__hoursSizeAnimations.push(args);
      return animate.apply(this, args);
    };
  }, auditEvent);
  await page.addScriptTag({ path: resolve(root, 'public/assets/hours-tracker.js') });
}

try {
  for (const [width, height] of [[1440, 900], [390, 900], [1024, 560]]) {
    const page = await browser.newPage({ viewport: { width, height } });
    const errors = [];
    let navigations = 0;
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://erc.test/**', async (route) => {
      const address = new URL(route.request().url());
      navigations++;
      await route.fulfill({ contentType: 'text/html', body: address.pathname === '/leave'
        ? (address.searchParams.get('hours') === '1' ? deepLinkMarkup : leaveMarkup) : otherPageMarkup });
    });
    await page.goto('https://erc.test/resources');
    await page.evaluate(() => { document.querySelector('#resources-submenu').hidden = false; });
    const shortcut = page.locator('[data-site-nav-id="hours-tracker"]');
    assert.equal(await shortcut.getAttribute('href'), '/leave?hours=1');
    assert.equal(await shortcut.evaluate((item) => item.previousElementSibling.dataset.siteNavId), 'leave');
    await page.addScriptTag({ path: resolve(root, 'public/assets/hours-tracker.js') });
    await Promise.all([page.waitForURL('https://erc.test/leave?hours=1'), shortcut.click()]);
    await initialiseTracker(page);
    const dialog = page.locator('[data-hours-dialog]');
    await page.waitForFunction(() => document.querySelector('[data-hours-dialog]').open);
    assert.equal(await dialog.count(), 1, 'The menu must open the existing popup, not a second copy.');
    assert.equal(await page.evaluate(() => window.__hoursRequests), 1);
    assert.equal(await page.locator('[data-hours-owed-to-me]').innerText(), '0h 30m');
    assert.equal(await shortcut.evaluate((item) => item.classList.contains('active')), true);
    const allTab = dialog.locator('[data-hours-tab="all"]');
    const scheduledTab = dialog.locator('[data-hours-tab="scheduled"]');
    assert.equal(await allTab.evaluate((button) => button.previousElementSibling.dataset.hoursTab), 'scheduled');
    assert.equal(await scheduledTab.evaluate((button) => button.previousElementSibling.dataset.hoursTab), 'audit');
    const tabs = dialog.locator('.hours-tracker-tabs');
    const tabHeight = await tabs.evaluate((strip) => strip.getBoundingClientRect().height);
    assert.equal(await tabs.evaluate((strip) => strip.scrollHeight <= strip.clientHeight + 1), true, 'My Hours must not squeeze the tabs into a vertically scrolling strip.');
    assert.equal(await tabs.evaluate((strip) => getComputedStyle(strip).scrollbarWidth), 'none');
    const resize = await allTab.evaluate((button) => {
      const shell = document.querySelector('.hours-tracker-shell');
      const before = shell.getBoundingClientRect().height;
      const animationCount = window.__hoursSizeAnimations.length;
      button.click();
      // Pause before sampling so a busy test host cannot miss a short transition.
      shell.getAnimations()[0]?.pause();
      return { before, immediate: shell.getBoundingClientRect().height,
        frames: window.__hoursSizeAnimations.length > animationCount ? window.__hoursSizeAnimations.at(-1)[0] : null };
    });
    assert.ok(Math.abs(resize.before - resize.immediate) < 1, 'Changing tabs must start at the visible popup size rather than snap to the next one.');
    if (resize.frames) {
      const targetHeight = parseFloat(resize.frames[1].height);
      assert.ok(Math.abs(resize.before - targetHeight) > 4, `The fixture must exercise different heights (${width}×${height}: ${resize.before} → ${targetHeight}).`);
      const intermediate = await dialog.locator('.hours-tracker-shell').evaluate((shell) => {
        const animation = shell.getAnimations()[0];
        animation.currentTime = 100;
        const height = shell.getBoundingClientRect().height;
        animation.play();
        return height;
      });
      assert.ok(intermediate > Math.min(resize.before, targetHeight) + 1 && intermediate < Math.max(resize.before, targetHeight) - 1, 'The popup should pass through an intermediate size during the transition.');
      await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
      assert.ok(Math.abs(await dialog.locator('.hours-tracker-shell').evaluate((shell) => shell.getBoundingClientRect().height) - targetHeight) < 1, 'The resize must settle at the natural height without a final jump.');
    } else {
      assert.equal(await dialog.locator('.hours-tracker-shell').evaluate((shell) => shell.getAnimations().length), 0, 'Equally viewport-capped tabs should not start a redundant resize.');
    }
    assert.ok(Math.abs(await tabs.evaluate((strip) => strip.getBoundingClientRect().height) - tabHeight) < 1, 'Tab strip height must remain unchanged between tabs.');
    const allPanel = dialog.locator('[data-hours-panel="all"]');
    const companyBalanceTab = allPanel.getByRole('tab', { name: 'Company' });
    const peerBalanceTab = allPanel.getByRole('tab', { name: 'Peers' });
    assert.equal(await companyBalanceTab.getAttribute('aria-selected'), 'true', 'Company should be selected on the first visit to All Balances.');
    assert.equal(await allPanel.locator('[data-hours-balance-person]').count(), 1);
    assert.equal(await allPanel.locator('details[open]').count(), 0, 'The nested balance groups should start collapsed.');
    const currentGroup = allPanel.locator('[data-hours-current-group]');
    const adminGroup = allPanel.locator('[data-hours-balance-person="1"]');
    await currentGroup.locator(':scope > summary').click();
    await adminGroup.locator(':scope > summary').click();
    assert.equal(await adminGroup.locator(':scope > summary b').textContent(), '1h 30m → [2h]');
    assert.deepEqual(await adminGroup.locator('.hours-balance-row').allInnerTexts(), ['Owed by Company\n1h 30m → [2h]']);
    if (process.env.ERC_HOURS_TABS_OUTPUT) await dialog.screenshot({ path: resolve(process.env.ERC_HOURS_TABS_OUTPUT, `hours-all-company-${width}.png`), animations: 'disabled' });
    await companyBalanceTab.focus();
    await page.keyboard.press('ArrowRight');
    assert.equal(await peerBalanceTab.getAttribute('aria-selected'), 'true');
    assert.equal(await allPanel.getByRole('tabpanel', { name: 'Peers' }).count(), 1);
    assert.equal(await allPanel.locator('[data-hours-balance-person]').count(), 3);
    assert.equal(await allPanel.locator('details[open]').count(), 0, 'Company and Peers must have independent expansion choices.');
    assert.equal(await currentGroup.count(), 1, 'Current hours need their own collapsible section.');
    assert.equal(await currentGroup.evaluate((group) => group.parentElement === document.querySelector('[data-hours-all-balances]')), true, 'Current must be a top-level section.');
    assert.equal(await currentGroup.locator(':scope > summary strong').textContent(), 'Current');
    assert.equal(await currentGroup.locator(':scope > summary b').textContent(), '3');
    await currentGroup.locator(':scope > summary').click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-current-group] > div').getAnimations().length);
    assert.equal(await adminGroup.evaluate((group) => Boolean(group.closest('[data-hours-current-group]'))), true, 'Current people must be nested in Current.');
    assert.equal(await adminGroup.locator(':scope > summary b').textContent(), '0h 30m → [−0h 30m]', 'The projection should include just the approved future peer entries.');
    assert.match(await adminGroup.locator(':scope > summary b').getAttribute('aria-label'), /projected balance −0h 30m after scheduled hours/);
    assert.equal(await allPanel.locator('[data-hours-balance-person="3"] > summary b').textContent(), '0h 30m', 'Accounts without scheduled entries should show only the current amount.');
    assert.equal(await adminGroup.locator('[data-hours-scheduled-group], [data-hours-scheduled-entry-id]').count(), 0, 'Scheduled entries must not be nested inside a current-balance person.');
    await adminGroup.locator(':scope > summary').click();
    await page.waitForFunction(() => document.querySelector('[data-hours-balance-person="1"] > summary').getAttribute('aria-expanded') === 'true');
    assert.deepEqual(await adminGroup.locator('.hours-balance-row').allInnerTexts(), [
      'Owed by Test Colleague\n0h 30m → [−0h 30m]',
    ], 'Peers must show just the colleague breakdown.');
    assert.equal(await allPanel.locator('[data-hours-scheduled-group], [data-hours-scheduled-entry-id]').count(), 0, 'Scheduled line items should remain in the Scheduled tab.');
    const personLayout = await currentGroup.locator('[data-hours-balance-person]').evaluateAll((people) => people.map((person) => person.getBoundingClientRect().toJSON()));
    if (width > 600) assert.ok(Math.abs(personLayout[0].top - personLayout[1].top) < 1 && personLayout[1].left > personLayout[0].left, 'Person cards should be side by side on desktop.');
    else assert.ok(personLayout[1].top > personLayout[0].top, 'Person cards should stack on mobile.');
    if (process.env.ERC_HOURS_TABS_OUTPUT) await dialog.screenshot({ path: resolve(process.env.ERC_HOURS_TABS_OUTPUT, `hours-current-tab-${width}.png`), animations: 'disabled' });
    await scheduledTab.click();
    await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
    const scheduledPanel = dialog.locator('[data-hours-panel="scheduled"]');
    assert.equal(await scheduledPanel.isVisible(), true);
    assert.equal(await allPanel.isVisible(), false);
    assert.equal(await page.evaluate(() => window.__hoursRequests), 1, 'Switching balance tabs must reuse the loaded data, not fetch or write it again.');
    const scheduledGroup = scheduledPanel.locator('[data-hours-scheduled-group]');
    assert.equal(await scheduledGroup.count(), 1, 'There must be one shared Scheduled group for all accounts.');
    assert.equal(await scheduledGroup.evaluate((group) => group.parentElement === document.querySelector('[data-hours-scheduled-balances]')), true, 'Scheduled must live in its own tab, not inside All Balances.');
    assert.equal(await scheduledGroup.evaluate((group) => group.open), false, 'The standalone Scheduled group should start collapsed.');
    const scheduledAnimations = await page.evaluate(() => window.__hoursAnimations.length);
    await scheduledGroup.locator(':scope > summary').click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-group] > div').getAnimations().length);
    assert.ok(await page.evaluate(() => window.__hoursAnimations.length) > scheduledAnimations, 'The standalone Scheduled group must use the shared disclosure animation.');
    const scheduledPerson = scheduledGroup.locator('[data-hours-scheduled-person="1"]');
    assert.equal(await scheduledPerson.count(), 1, 'Future entries must be nested under their person within Scheduled.');
    assert.equal(await scheduledPerson.locator(':scope > summary strong').textContent(), 'Test Admin');
    assert.equal(await scheduledPerson.evaluate((group) => group.open), false, 'Scheduled names should start collapsed independently of Current.');
    await scheduledPerson.locator(':scope > summary').click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-person="1"] > div').getAnimations().length);
    const scheduledLayout = await scheduledGroup.evaluate((group) => {
      const rows = group.querySelectorAll('.hours-balance-row');
      const first = rows[0].getBoundingClientRect();
      const second = rows[1].getBoundingClientRect();
      return { width: group.getBoundingClientRect().width, containerWidth: group.parentElement.getBoundingClientRect().width,
        firstTop: first.top, secondTop: second.top, firstLeft: first.left, secondLeft: second.left };
    });
    assert.ok(Math.abs(scheduledLayout.width - scheduledLayout.containerWidth) < 1, 'The Scheduled group should span the full balance area.');
    assert.ok(scheduledLayout.secondTop > scheduledLayout.firstTop, 'Entries should stack inside their person’s compact card.');
    assert.equal(await scheduledGroup.locator(':scope > summary b').textContent(), '3');
    assert.deepEqual(await scheduledGroup.locator('[data-hours-scheduled-entry-id]').evaluateAll((rows) => rows.map((row) => row.dataset.hoursScheduledEntryId)), ['81', '82', '83'], 'Scheduled hours should be ordered by effective date.');
    assert.deepEqual(await scheduledGroup.locator('.hours-balance-row strong').allTextContents(), ['+0h 30m', '−0h 5m', '−0h 55m'], 'Scheduled additions, reductions and repayments need signed amounts.');
    assert.match(await scheduledGroup.innerText(), /effective 2 Jan 2030/);
    assert.match(await scheduledGroup.innerText(), /Test Admin · Company/);
    assert.match(await scheduledGroup.innerText(), /Hours used \/ repaid/);
    await scheduledGroup.locator(':scope > summary').evaluate((summary) => { summary.click(); summary.click(); summary.click(); });
    await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-group]').open);
    assert.equal(await adminGroup.locator('summary').getAttribute('aria-expanded'), 'true', 'Collapsing Scheduled must not collapse a person’s current balance.');
    await scheduledGroup.locator(':scope > summary').focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('[data-hours-scheduled-group] summary').getAttribute('aria-expanded') === 'true');
    assert.ok((await page.evaluate(() => window.__hoursAnimations.length)) > 0, 'Expansion must use the shared JavaScript animation.');
    assert.equal(await scheduledPerson.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Collapsing Scheduled should retain each name’s expansion choice.');
    if (process.env.ERC_HOURS_TABS_OUTPUT) await dialog.screenshot({ path: resolve(process.env.ERC_HOURS_TABS_OUTPUT, `hours-scheduled-tab-${width}.png`), animations: 'disabled' });
    await allTab.click();
    await currentGroup.locator(':scope > summary').click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-current-group]').open);
    assert.equal(await scheduledGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Collapsing Current must not collapse Scheduled.');
    assert.equal(await adminGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Collapsing Current must retain its names’ expansion choices.');
    await currentGroup.locator(':scope > summary').focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => !document.querySelector('[data-hours-current-group] > div').getAnimations().length);
    await adminGroup.locator(':scope > summary').evaluate((summary) => { summary.click(); summary.click(); summary.click(); });
    await page.waitForFunction(() => !document.querySelector('[data-hours-balance-person="1"]').open);
    assert.equal(await scheduledGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Collapsing a person’s current balance must not collapse Scheduled.');
    await adminGroup.locator(':scope > summary').focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('[data-hours-balance-person="1"] > summary').getAttribute('aria-expanded') === 'true');
    await page.keyboard.press('Space');
    await page.waitForFunction(() => !document.querySelector('[data-hours-balance-person="1"]').open);
    await adminGroup.locator(':scope > summary').click();
    const filter = allPanel.locator('[data-hours-all-filter]');
    await filter.fill('Same Name');
    assert.equal(await allPanel.locator('[data-hours-balance-person]').count(), 2, 'Identical display names must not merge different accounts.');
    assert.equal(await scheduledGroup.locator(':scope > summary b').textContent(), '3', 'Current-balance search must not change the independent Scheduled list.');
    await companyBalanceTab.click();
    assert.equal(await filter.inputValue(), '', 'The peer search must not filter Company balances.');
    assert.equal(await adminGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Returning to Company must restore its expansion choices.');
    await filter.fill('Test Admin');
    await peerBalanceTab.click();
    assert.equal(await filter.inputValue(), 'Same Name', 'Returning to Peers must restore its search.');
    await filter.fill('Test Colleague');
    assert.equal(await allPanel.locator('[data-hours-balance-person]').count(), 3);
    assert.equal(await scheduledGroup.locator(':scope > summary b').textContent(), '3');
    assert.equal(await adminGroup.locator(':scope > summary b').textContent(), '0h 30m → [−0h 30m]', 'Searching a debtor must preserve the person’s full peer balances.');
    await scheduledTab.click();
    const scheduledFilter = scheduledPanel.locator('[data-hours-scheduled-filter]');
    await scheduledFilter.fill('Company');
    assert.equal(await scheduledGroup.locator(':scope > summary b').textContent(), '1', 'Scheduled search results should have their own matching-entry count.');
    assert.match(await scheduledGroup.locator(':scope > summary small').textContent(), /1 of 3 entries/);
    assert.deepEqual(await scheduledGroup.locator('[data-hours-scheduled-entry-id]').evaluateAll((rows) => rows.map((row) => row.dataset.hoursScheduledEntryId)), ['81']);
    assert.equal(await adminGroup.locator(':scope > summary b').textContent(), '0h 30m → [−0h 30m]', 'The Scheduled tab’s filter must not affect the account’s projected balance.');
    assert.equal(await filter.inputValue(), 'Test Colleague', 'Scheduled search must not overwrite the Current filter.');
    await scheduledFilter.fill('No such scheduled entry');
    assert.match(await scheduledPanel.innerText(), /No matching scheduled hours/);
    await scheduledFilter.fill('');
    assert.equal(await scheduledPanel.locator('button').count(), 0, 'Scheduled must remain read-only.');
    assert.equal(await scheduledPanel.evaluate((panel) => panel.scrollWidth <= panel.clientWidth + 1), true, 'Scheduled balances must fit the mobile popup.');
    await allTab.click();
    await filter.fill('No such balance');
    assert.match(await allPanel.innerText(), /No matching balances/);
    await filter.fill('');
    assert.equal(await adminGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Searching should retain the person’s expanded choice.');
    assert.equal(await scheduledGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Searching should retain the standalone Scheduled expansion choice.');
    assert.equal(await currentGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Searching should retain Current’s expansion choice.');
    assert.equal(await scheduledPerson.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Searching should retain the scheduled person’s expansion choice.');
    assert.equal(await allPanel.locator('[data-hours-all-balances] button').count(), 0, 'All Balances must not offer adjustment or approval actions.');
    assert.equal(await allPanel.evaluate((panel) => panel.scrollWidth <= panel.clientWidth + 1), true, 'Nested balances must fit the mobile popup without horizontal overflow.');
    await dialog.locator('[data-hours-tab="mine"]').click();
    await dialog.locator('[data-hours-form] [name="note"]').fill('Draft preserved while resizing');
    const rapid = await dialog.evaluate((popup) => {
      const shell = popup.querySelector('.hours-tracker-shell');
      popup.querySelector('[data-hours-tab="review"]').click();
      shell.getAnimations()[0].currentTime = 90;
      const interruptedHeight = shell.getBoundingClientRect().height;
      popup.querySelector('[data-hours-tab="adjust"]').click();
      const nextStartHeight = parseFloat(window.__hoursSizeAnimations.at(-1)[0][0].height);
      popup.querySelector('[data-hours-tab="scheduled"]').click();
      popup.querySelector('[data-hours-tab="all"]').click();
      popup.querySelector('[data-hours-tab="mine"]').click();
      return { interruptedHeight, nextStartHeight, animationCount: shell.getAnimations().length };
    });
    assert.ok(Math.abs(rapid.interruptedHeight - rapid.nextStartHeight) < 1, 'Rapid tab changes should continue from the current animated size.');
    assert.equal(rapid.animationCount, 1, 'Only the latest popup resize animation should remain active.');
    await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
    assert.equal(await dialog.locator('[data-hours-panel]:not([hidden])').getAttribute('data-hours-panel'), 'mine');
    assert.equal(await dialog.locator('[data-hours-form] [name="note"]').inputValue(), 'Draft preserved while resizing');
    assert.equal(await tabs.evaluate((strip) => strip.scrollHeight <= strip.clientHeight + 1), true);
    assert.equal(await dialog.evaluate((popup) => popup.getBoundingClientRect().bottom <= window.innerHeight + 1), true, 'The popup must stay within the viewport on short screens.');
    if (width === 390) {
      await dialog.locator('[data-hours-tab="review"]').evaluate((button) => button.click());
      await page.setViewportSize({ width: 320, height: 480 });
      await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
      assert.equal(await dialog.evaluate((popup) => {
        const rect = popup.getBoundingClientRect();
        return rect.width <= innerWidth + 1 && rect.bottom <= innerHeight + 1;
      }), true, 'A viewport change during the animation must release fixed sizing and fit the popup again.');
      await allTab.focus();
      assert.equal(await allTab.evaluate((button) => {
        const rect = button.getBoundingClientRect();
        const strip = button.parentElement.getBoundingClientRect();
        return rect.left >= strip.left - 1 && rect.right <= strip.right + 1;
      }), true, 'The final tab must remain reachable by keyboard even when its scrollbar is hidden.');
      await page.setViewportSize({ width, height });
    }
    if (width === 1440) {
      await scheduledTab.click();
      await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
      await scheduledGroup.locator(':scope > summary').click();
      await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-group]').open);
      await allTab.click();
      await allPanel.evaluate((panel) => {
        for (const id of ['3', '4']) {
          const summary = panel.querySelector(`[data-hours-balance-person="${id}"] > summary`);
          if (summary.getAttribute('aria-expanded') === 'true') summary.click();
        }
      });
      await page.waitForFunction(() => [...document.querySelectorAll('[data-hours-balance-person="3"] > div, [data-hours-balance-person="4"] > div')].every((body) => !body.getAnimations().length));
      await dialog.locator('[data-hours-tab="review"]').click();
      await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
      const overlap = await allTab.evaluate((button) => {
        const count = window.__hoursSizeAnimations.length;
        button.click();
        const target = parseFloat(window.__hoursSizeAnimations.at(-1)[0][1].height);
        document.querySelector('[data-hours-balance-person="3"] > summary').click();
        return { count, target };
      });
      await page.waitForFunction(() => !document.querySelector('.hours-tracker-shell').getAnimations().length);
      assert.ok(await page.evaluate(() => window.__hoursSizeAnimations.length) > overlap.count + 1, 'Growing nested content during a tab change must retarget the popup smoothly.');
      assert.ok(await dialog.locator('.hours-tracker-shell').evaluate((shell) => shell.getBoundingClientRect().height) > overlap.target + 20);
      await allPanel.locator('[data-hours-balance-person="3"] > summary').click();
      await scheduledTab.click();
      await scheduledGroup.locator(':scope > summary').click();
    }
    await allTab.click();
    await dialog.locator('[data-dialog-close]').first().click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-dialog]').open && !new URL(location.href).searchParams.has('hours'));
    assert.equal(new URL(page.url()).searchParams.has('hours'), false, 'Closing a deep-linked popup should not reopen it on refresh.');
    assert.equal(await dialog.locator('.hours-tracker-shell').evaluate((shell) => shell.getAnimations().length), 0, 'Closing the popup must cancel any resize effect.');
    assert.equal(await page.locator('[data-site-nav-id="leave"]').evaluate((item) => item.classList.contains('active')), true);

    const before = navigations;
    const resourcesToggle = page.locator('[data-nav-submenu-toggle][aria-controls="resources-submenu"]');
    if (await resourcesToggle.getAttribute('aria-expanded') !== 'true') await resourcesToggle.click();
    await shortcut.click();
    assert.equal(await dialog.evaluate((element) => element.open), true);
    assert.equal(navigations, before, 'Opening Hours Tracker while on Leave must not reload the page.');
    assert.equal(await page.evaluate(() => window.__hoursRequests), 2);
    await allTab.click();
    assert.equal(await peerBalanceTab.getAttribute('aria-selected'), 'true', 'Reloading totals must preserve the selected relationship.');
    assert.equal(await adminGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Reloading totals must preserve expansion choices.');
    assert.equal(await scheduledGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Reloading must preserve Scheduled expansion choices too.');
    assert.equal(await currentGroup.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Reloading must preserve Current’s expansion choice.');
    assert.equal(await scheduledPerson.locator(':scope > summary').getAttribute('aria-expanded'), 'true', 'Reloading must preserve scheduled names’ expansion choices.');
    await dialog.locator('[data-hours-tab="mine"]').click();
    await dialog.locator('[name="note"]').fill('Unsubmitted hours draft');
    await dialog.locator('[data-dialog-close]').first().click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-dialog]').open);
    await page.locator('.hours-open-button').click();
    assert.equal(await dialog.evaluate((element) => element.open), true, 'The original Leave page button must still work.');
    assert.equal(await dialog.locator('[name="note"]').inputValue(), 'Unsubmitted hours draft');
    assert.equal(await page.evaluate(() => window.__hoursRequests), 3, 'Each opener should share one loading handler.');
    await dialog.locator('[data-dialog-close]').first().click();

    await page.goto('https://erc.test/leave?year=2026&hours=1');
    await initialiseTracker(page);
    assert.equal(await dialog.evaluate((element) => element.open), true);
    await dialog.locator('[data-dialog-close]').first().click();
    await page.waitForFunction(() => !new URL(location.href).searchParams.has('hours'));
    assert.equal(new URL(page.url()).searchParams.get('year'), '2026', 'Closing the popup should preserve the selected Leave year.');
    assert.deepEqual(await page.evaluate(() => window.__hoursToasts), []);
    if (width === 1440) {
      await page.evaluate(() => {
        window.__hoursData.today = '2030-01-01';
        window.__hoursData.all_people = [{ id: 1, name: 'Test Admin' }, { id: 2, name: 'Test Colleague' }];
      });
      await page.locator('.hours-open-button').click();
      const ownDate = dialog.locator('[data-hours-form] [name="occurred_on"]');
      await ownDate.fill('2030-01-02');
      assert.equal(await ownDate.evaluate((input) => input.validity.valid), true, 'Staff entry dates must accept a future date.');
      await dialog.locator('[data-hours-tab="adjust"]').click();
      const adjustment = dialog.locator('[data-hours-adjust-form]');
      const effectiveDate = adjustment.locator('[name="occurred_on"]');
      await effectiveDate.fill('2030-01-02');
      assert.equal(await effectiveDate.evaluate((input) => input.validity.valid), true, 'Administrator effective dates must accept a future date.');
      await adjustment.locator('[name="creditor_user_id"]').selectOption('1');
      await adjustment.locator('[name="minutes"]').fill('30');
      await adjustment.locator('[name="reason"]').fill('Scheduled company cover');
      await adjustment.locator('[type="submit"]').click();
      await page.waitForFunction(() => document.querySelector('[data-hours-audit-panel="tracker"] .hours-entry-status.scheduled'));
      assert.equal((await page.evaluate(() => window.__hoursMutations))[0].occurred_on, '2030-01-02');
      const confirmation = (await page.evaluate(() => window.__hoursConfirmations))[0];
      assert.equal(confirmation.confirmLabel, 'Schedule adjustment');
      assert.match(confirmation.message, /scheduled for 2 Jan 2030/);
      assert.doesNotMatch(confirmation.message, /immediately/);
      assert.equal(await page.locator('[data-hours-owed-to-me]').textContent(), '0h 30m', 'A scheduled adjustment must not visually change the current total.');

      await dialog.locator('[data-dialog-close]').first().click();
      await page.waitForFunction(() => !document.querySelector('[data-hours-dialog]').open);
      await page.evaluate(() => { window.__hoursData.next_date_change_at = new Date(Date.now() + 1000).toISOString(); });
      await page.locator('.hours-open-button').click();
      await dialog.locator('[data-hours-form] [name="note"]').fill('Draft kept across the effective-date refresh');
      await dialog.locator('[data-hours-tab="all"]').click();
      await dialog.locator('[data-hours-current-group] > summary').click();
      await dialog.locator('[data-hours-balance-person="1"] > summary').click();
      const groupBeforeRefresh = await dialog.locator('[data-hours-balance-person="1"]').elementHandle();
      await dialog.locator('[data-hours-tab="scheduled"]').click();
      await dialog.locator('[data-hours-scheduled-group] > summary').click();
      await dialog.locator('[data-hours-scheduled-person="1"] > summary').click();
      assert.match(await dialog.locator('[data-hours-scheduled-entry-id="71"]').innerText(), /effective 2 Jan 2030/);
      assert.equal(await dialog.locator('[data-hours-balance-person="1"] > summary b').textContent(), '1h 30m → [2h]');
      const companyRow = dialog.locator('[data-hours-balance-person="1"] .hours-balance-row').filter({ hasText: 'Owed by Company' });
      assert.equal(await companyRow.locator('strong').textContent(), '1h 30m → [2h]');
      await page.evaluate(() => { window.__hoursDue = true; });
      await page.waitForFunction(() => document.querySelector('[data-hours-balance-person="1"] > summary b').textContent === '2h');
      assert.equal(await page.locator('[data-hours-owed-to-me]').textContent(), '0h 30m', 'A company schedule becoming due must not change peer totals.');
      assert.equal(await dialog.locator('[data-hours-form] [name="note"]').inputValue(), 'Draft kept across the effective-date refresh');
      assert.equal(await dialog.locator('.hours-entry-status.scheduled').count(), 0, 'The effective-date refresh must replace Scheduled with Approved.');
      assert.equal(await dialog.locator('[data-hours-loading]').isVisible(), false, 'Background date refreshes should not show a loading screen.');
      assert.equal(await dialog.locator('[data-hours-panel="scheduled"]').isVisible(), true, 'Effective-date refreshes must keep the Scheduled tab selected.');
      assert.match(await dialog.locator('[data-hours-panel="scheduled"]').innerText(), /No approved scheduled hours/);
      assert.equal(await dialog.locator('[data-hours-balance-person="1"] > summary b').textContent(), '2h', 'The company total must update when the scheduled date arrives.');
      assert.equal(await companyRow.locator('strong').textContent(), '2h', 'An effective change should move from the bracket to the current party amount.');
      assert.equal(await dialog.locator('[data-hours-scheduled-entry-id]').count(), 0, 'Effective entries must leave the standalone Scheduled list.');
      assert.equal(await dialog.locator('[data-hours-scheduled-group]').count(), 0, 'The empty Scheduled group should disappear after the effective-date refresh.');
      assert.equal(await groupBeforeRefresh.evaluate((group) => group === document.querySelector('[data-hours-balance-person="1"]')), true, 'A balance refresh must reuse the person’s group instead of rebuilding it.');
      assert.equal(await dialog.locator('[data-hours-balance-person="1"] > summary').getAttribute('aria-expanded'), 'true');
      console.log('Hours Tracker future-date controls, scheduling confirmation and automatic balance refresh checks passed.');
    }
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Hours Tracker menu, shared popup, animated tab sizing and scrollbar checks passed (${width}×${height}).`);
  }
  const managerPage = await browser.newPage({ viewport: { width: 390, height: 900 }, reducedMotion: 'reduce' });
  await managerPage.setContent(managerMarkup);
  await initialiseTracker(managerPage);
  await managerPage.evaluate(() => {
    Object.assign(window.__hoursData.all_balances.find(item => item.creditor_user_id === 4), { debtor_user_id: 6, debtor_name: 'Company' });
    window.__hoursData.all_scheduled_entries.push(
      { id: 84, creditor_user_id: 5, creditor_name: 'Future Only', debtor_user_id: 2, debtor_name: 'Test Colleague', entry_type: 'earned', minutes: 60, occurred_on: '2030-01-05' },
      { id: 85, creditor_user_id: 3, creditor_name: 'Same Name', debtor_user_id: null, debtor_name: 'Company', entry_type: 'earned', minutes: 45, occurred_on: '2030-01-03' },
      { id: 86, creditor_user_id: 4, creditor_name: 'Same Name', debtor_user_id: null, debtor_name: 'Company', entry_type: 'earned', minutes: 30, occurred_on: '2030-01-02' },
    );
  });
  await managerPage.locator('.hours-open-button').click();
  assert.equal(await managerPage.locator('[data-hours-tab="adjust"], [data-hours-tab="review"], [data-hours-tab="audit"]').count(), 0);
  await managerPage.locator('[data-hours-tab="all"]').click();
  assert.equal(await managerPage.evaluate(() => window.__hoursSizeAnimations.length), 0, 'Reduced-motion preference must disable popup resizing animations.');
  const currentGroup = managerPage.locator('[data-hours-current-group]');
  await currentGroup.locator(':scope > summary').click();
  const managerGroup = managerPage.locator('[data-hours-balance-person="1"]');
  assert.equal(await currentGroup.locator('[data-hours-balance-person="3"] > summary b').textContent(), '0h → [0h 45m]');
  assert.equal(await currentGroup.locator('[data-hours-balance-person="4"] > summary b').textContent(), '0h → [0h 30m]', 'Different accounts with identical names must receive their own projected balances.');
  const namesakeCurrent = currentGroup.locator('[data-hours-balance-person="3"]');
  await namesakeCurrent.locator(':scope > summary').click();
  assert.deepEqual(await namesakeCurrent.locator('.hours-balance-row').allInnerTexts(), [
    'Scheduled with Company\n0h → [0h 45m]',
  ], 'An approved Company projection must remain visible when that account currently has only peer balances.');
  await namesakeCurrent.locator(':scope > summary').click();
  await managerGroup.locator(':scope > summary').click();
  assert.equal(await managerGroup.evaluate((group) => group.open), true);
  assert.equal(await managerPage.evaluate(() => window.__hoursAnimations.length), 0, 'Reduced motion should expand without animations.');
  await managerGroup.locator(':scope > summary').click();
  assert.equal(await managerGroup.evaluate((group) => group.open), false);
  await managerPage.locator('[data-hours-all-tab="peers"]').click();
  const namesakePeer = currentGroup.locator('[data-hours-balance-person="4"]');
  assert.equal(await namesakePeer.locator(':scope > summary b').textContent(), '0h 45m');
  assert.equal(await namesakePeer.locator('.hours-balance-row > span').textContent(), 'Owed by Company', 'A colleague named Company must remain in Peers.');
  assert.equal(await managerPage.locator('[data-hours-all-content]').evaluate(content => content.getAnimations().length), 0);
  assert.equal(await managerPage.locator('[data-hours-balance-person="5"]').count(), 0, 'A future-only account must not appear as a current-balance person.');
  await managerPage.locator('[data-hours-tab="scheduled"]').click();
  const scheduledGroup = managerPage.locator('[data-hours-scheduled-group]');
  await scheduledGroup.locator(':scope > summary').click();
  assert.equal(await scheduledGroup.evaluate((group) => group.open), true);
  assert.equal(await scheduledGroup.locator(':scope > summary b').textContent(), '6', 'All accounts must share one Scheduled group.');
  assert.equal(await scheduledGroup.locator('[data-hours-scheduled-person]').count(), 4, 'Scheduled entries must be grouped under their account names.');
  const futureOnlyGroup = scheduledGroup.locator('[data-hours-scheduled-person="5"]');
  await futureOnlyGroup.locator(':scope > summary').click();
  const firstNamesake = scheduledGroup.locator('[data-hours-scheduled-person="3"]');
  const secondNamesake = scheduledGroup.locator('[data-hours-scheduled-person="4"]');
  assert.equal(await firstNamesake.locator(':scope > summary strong').textContent(), 'Same Name');
  assert.equal(await secondNamesake.locator(':scope > summary strong').textContent(), 'Same Name');
  await firstNamesake.locator(':scope > summary').click();
  assert.equal(await firstNamesake.evaluate((group) => group.open), true);
  assert.equal(await secondNamesake.evaluate((group) => group.open), false, 'Scheduled namesakes must keep independent collapse choices.');
  assert.deepEqual(await firstNamesake.locator('[data-hours-scheduled-entry-id]').evaluateAll((rows) => rows.map((row) => row.dataset.hoursScheduledEntryId)), ['85']);
  assert.deepEqual(await secondNamesake.locator('[data-hours-scheduled-entry-id]').evaluateAll((rows) => rows.map((row) => row.dataset.hoursScheduledEntryId)), ['86']);
  assert.match(await scheduledGroup.locator('[data-hours-scheduled-entry-id="84"]').innerText(), /Future Only · Test Colleague/);
  assert.match(await scheduledGroup.locator('[data-hours-scheduled-entry-id="84"]').innerText(), /effective 5 Jan 2030/);
  assert.equal(await scheduledGroup.locator('[data-hours-scheduled-entry-id="84"] strong').textContent(), '+1h');
  const managerFilter = managerPage.locator('[data-hours-scheduled-filter]');
  await managerFilter.fill('Future Only');
  assert.equal(await managerPage.locator('[data-hours-balance-person]').count(), 3, 'Scheduled search must not filter the current balances in the other tab.');
  assert.equal(await scheduledGroup.isVisible(), true, 'Future-only accounts must be searchable in the standalone Scheduled group.');
  assert.equal(await scheduledGroup.locator(':scope > summary b').textContent(), '1');
  assert.equal(await managerPage.locator('[data-hours-panel="scheduled"]').evaluate((panel) => panel.scrollWidth <= panel.clientWidth + 1), true, 'The Scheduled tab must fit on mobile.');
  assert.equal(await managerPage.locator('[data-hours-panel="scheduled"] button').count(), 0);
  assert.equal(await managerPage.evaluate(() => window.__hoursAnimations.length), 0, 'Reduced motion must apply to Scheduled disclosures too.');
  await managerFilter.fill('');
  assert.equal(await firstNamesake.evaluate((group) => group.open), true);
  assert.equal(await secondNamesake.evaluate((group) => group.open), false, 'Clearing search should restore each scheduled name’s prior collapse choice.');
  await managerPage.locator('[data-hours-dialog] [data-dialog-close]').first().click();
  await managerPage.evaluate(() => {
    window.__hoursData.all_balances = [];
    window.__hoursData.all_scheduled_entries = window.__hoursData.all_scheduled_entries.filter((entry) => entry.id === 84);
  });
  await managerPage.locator('.hours-open-button').click();
  await managerPage.locator('[data-hours-tab="all"]').click();
  assert.equal(await managerPage.locator('[data-hours-balance-person]').count(), 0);
  assert.equal(await currentGroup.count(), 0, 'An empty Current section should not be shown.');
  assert.match(await managerPage.locator('[data-hours-panel="all"]').innerText(), /No current peer balances/);
  await managerPage.locator('[data-hours-all-tab="company"]').click();
  assert.match(await managerPage.locator('[data-hours-panel="all"]').innerText(), /No current company balances/);
  await managerPage.locator('[data-hours-tab="scheduled"]').click();
  assert.equal(await scheduledGroup.count(), 1, 'Scheduled must remain available even when no current balances exist.');
  assert.equal(await futureOnlyGroup.count(), 1, 'The scheduled person must remain nested when Current is empty.');
  assert.doesNotMatch(await managerPage.locator('[data-hours-panel="scheduled"]').innerText(), /No approved scheduled hours/);
  await managerPage.locator('[data-hours-dialog] [data-dialog-close]').first().click();
  await managerPage.evaluate(() => { window.__hoursData.all_scheduled_entries = []; });
  await managerPage.locator('.hours-open-button').click();
  await managerPage.locator('[data-hours-tab="scheduled"]').click();
  assert.equal(await scheduledGroup.count(), 0, 'No empty Scheduled group should remain when there are no approved future entries.');
  assert.match(await managerPage.locator('[data-hours-panel="scheduled"]').innerText(), /No approved scheduled hours/);
  await managerPage.locator('[data-hours-dialog] [data-dialog-close]').first().click();
  await managerPage.evaluate(() => { window.__hoursData.can_view_all_balances = false; });
  await managerPage.locator('.hours-open-button').click();
  for (const tab of ['all', 'scheduled']) {
    assert.equal(await managerPage.locator(`[data-hours-tab="${tab}"]`).evaluate(button => button.hidden), true, 'Both balance tabs must follow the server permission flag.');
    await managerPage.locator(`[data-hours-tab="${tab}"]`).evaluate(button => button.click());
    assert.equal(await managerPage.locator('[data-hours-panel]:not([hidden])').getAttribute('data-hours-panel'), 'mine', 'A hidden balance tab must not be selectable after permission removal.');
  }
  assert.deepEqual(await managerPage.evaluate(() => window.__hoursToasts), []);
  await managerPage.close();
  console.log('Separate read-only All Balances/Scheduled tabs, independent search, namesakes, empty states, permission changes and reduced-motion checks passed.');

  for (const [width, reducedMotion] of [[1440, 'no-preference'], [390, 'no-preference'], [390, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setContent(leaveMarkup);
    await initialiseTracker(page);
    await page.evaluate(() => {
      const entry = (id, occurred_on, extra = {}) => ({ id, occurred_on, entry_type: 'earned', minutes: 60,
        creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: 2, debtor_name: 'Test Colleague',
        status: 'approved', is_scheduled: false, note: 'Cover recorded <not HTML>',
        submitted_by_user_id: 2, submitter_name: 'Test Colleague', ...extra });
      window.__hoursData.entries = [
        entry(400, '2028-12-31'),
        entry(11, '2029-12-31'),
        entry(200, '2029-10-01'),
        entry(19, '2029-12-05', { status: 'declined', review_note: 'Not agreed' }),
        entry(20, '2029-01-01'),
        entry(91, '2030-01-02', { entry_type: 'adjust_add', is_scheduled: true }),
        entry(15, '2029-12-31', { status: 'pending', submitted_by_user_id: 1, submitter_name: 'Test Admin' }),
      ];
      window.__originalEntryOrder = window.__hoursData.entries.map((item) => item.id);
    });
    await page.locator('.hours-open-button').click();
    const dialog = page.locator('[data-hours-dialog]');
    const history = dialog.locator('[data-hours-entries]');
    assert.deepEqual(await history.locator(':scope > [data-hours-history-year]').evaluateAll((groups) => groups.map((group) => group.dataset.hoursHistoryYear)), ['2030', '2029', '2028'], 'Years must be newest first by effective date, not record ID.');
    assert.equal(await history.locator('details[open]').count(), 0, 'History years and months must start collapsed.');
    assert.equal(await history.locator('[data-hours-entry-id]').count(), 7, 'Nesting must keep every history entry exactly once.');
    assert.deepEqual(await page.evaluate(() => window.__hoursData.entries.map((item) => item.id)), await page.evaluate(() => window.__originalEntryOrder), 'Rendering must not reorder the API data in place.');
    const year = history.locator('[data-hours-history-year="2029"]');
    const month = year.locator('[data-hours-history-month="2029-12"]');
    assert.equal(await year.locator(':scope > summary small').textContent(), '3 months');
    assert.equal(await year.locator(':scope > summary b').textContent(), '5 entries');
    assert.deepEqual(await year.locator('[data-hours-history-month]').evaluateAll((groups) => groups.map((group) => group.dataset.hoursHistoryMonth)), ['2029-12', '2029-10', '2029-01']);
    assert.equal(await month.locator(':scope > summary strong').textContent(), 'December');
    assert.equal(await month.locator(':scope > summary b').textContent(), '3 entries');
    assert.deepEqual(await month.locator('[data-hours-entry-id]').evaluateAll((cards) => cards.map((card) => card.dataset.hoursEntryId)), ['15', '11', '19'], 'Entries must be newest first, with newest record first for the same date.');
    assert.equal(await history.locator('[data-hours-history-month="2030-01"] .hours-entry-status.scheduled').count(), 1, 'Future entries belong in their future effective month without changing their scheduled status.');
    assert.equal(await history.locator('[data-hours-entry-id="19"] .hours-review-note').textContent(), 'Reviewer: Not agreed');
    assert.equal(await history.locator('[data-hours-entry-id="11"] .hours-entry-note').textContent(), 'Cover recorded <not HTML>');
    assert.equal(await history.locator('.hours-entry-note not').count(), 0, 'Notes must remain escaped text.');
    const yearNode = await year.elementHandle();
    const monthNode = await month.elementHandle();
    const beforeAnimations = await page.evaluate(() => window.__hoursAnimations.length);
    await year.locator(':scope > summary').focus();
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => !document.querySelector('[data-hours-history-year="2029"] > div').getAnimations().length);
    await month.locator(':scope > summary').focus();
    await page.keyboard.press('Space');
    await page.waitForFunction(() => !document.querySelector('[data-hours-history-month="2029-12"] > div').getAnimations().length);
    assert.equal(await month.locator('[data-hours-entry-id="15"]').isVisible(), true, 'Keyboard activation must open both nesting levels.');
    assert.equal(await year.locator(':scope > summary').getAttribute('aria-expanded'), 'true');
    assert.equal(await month.locator(':scope > summary').getAttribute('aria-controls'), await month.locator(':scope > div').getAttribute('id'));
    const historyAnimations = (await page.evaluate(() => window.__hoursAnimations.length)) - beforeAnimations;
    assert.equal(historyAnimations, reducedMotion === 'reduce' ? 0 : 2, 'Both history levels must use shared JS animations, except for reduced motion.');
    assert.equal(await history.evaluate((container) => container.scrollWidth <= container.clientWidth + 1), true, 'Nested history must fit the available width on desktop and mobile.');
    await month.locator('[data-hours-withdraw="15"]').click();
    await page.waitForFunction(() => document.querySelector('[data-hours-entries] [data-hours-entry-id="15"] .hours-entry-status').textContent === 'Withdrawn · not counted');
    assert.equal(await month.locator('[data-hours-withdraw="15"]').count(), 0, 'Withdrawal must still work inside a month.');
    assert.equal(await yearNode.evaluate((node) => node === document.querySelector('[data-hours-history-year="2029"]') && node.open), true, 'Refreshing after an action must reuse and preserve the open year.');
    assert.equal(await monthNode.evaluate((node) => node === document.querySelector('[data-hours-history-month="2029-12"]') && node.open), true, 'Refreshing after an action must reuse and preserve the open month.');
    await dialog.locator('[data-dialog-close]').first().click();
    await page.evaluate(() => { window.__hoursData.entries = window.__hoursData.entries.filter((item) => item.id !== 91 && item.id !== 400); });
    await page.locator('.hours-open-button').click();
    assert.deepEqual(await history.locator(':scope > [data-hours-history-year]').evaluateAll((groups) => groups.map((group) => group.dataset.hoursHistoryYear)), ['2029'], 'Empty years and their month groups must be removed after a reload.');
    assert.equal(await month.locator(':scope > summary').getAttribute('aria-expanded'), 'true');
    assert.equal(await yearNode.evaluate((node) => node === document.querySelector('[data-hours-history-year="2029"]')), true);
    await month.locator(':scope > summary').click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-history-month="2029-12"]').open);
    assert.equal(await month.locator(':scope > div').evaluate((body) => body.inert), true, 'Collapsed history must not expose interactive entry controls to keyboard navigation.');
    assert.equal(await year.evaluate((node) => node.open), true, 'Collapsing a month must not collapse its year.');
    await year.locator(':scope > summary').click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-history-year="2029"]').open);
    await dialog.locator('[data-dialog-close]').first().click();
    await page.evaluate(() => { window.__hoursData.entries = []; });
    await page.locator('.hours-open-button').click();
    assert.equal(await history.locator('details').count(), 0);
    assert.match(await history.innerText(), /No peer entries recorded yet/);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`My Hours year/month history, effective-date ordering, keyboard controls, withdrawal, reload preservation and empty states passed (${width}px, ${reducedMotion}).`);
  }
  // Linked rota credits use positive labels in personal history and the
  // separate Scheduled section; they are changed through the rota, not Withdraw.
  const extraPage = await browser.newPage({ viewport: { width: 390, height: 900 }, reducedMotion: 'reduce' });
  await extraPage.setContent(leaveMarkup);
  await initialiseTracker(extraPage);
  await extraPage.evaluate(() => {
    const entry = { id: 99, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null,
      debtor_name: 'Company', entry_type: 'rota_extra', minutes: 105, occurred_on: '2030-01-02',
      note: 'Extra duty worked on rota', status: 'pending', is_scheduled: false,
      submitter_name: 'Test Admin', submitted_by_user_id: 1 };
    window.__hoursData.entries = ['rota_extra', 'rota_ss_add', 'rota_ss_deduct', 'rota_cs_add', 'rota_cs_deduct', 'rota_shift_plus', 'rota_shift_minus', 'rota_off']
      .map((type, index) => ({ ...entry, id: 99 + index, entry_type: type }));
    window.__hoursData.all_scheduled_entries = window.__hoursData.entries.map((item) => ({ ...item, status: 'approved', is_scheduled: true }));
  });
  await extraPage.locator('.hours-open-button').click();
  await extraPage.locator('[data-hours-mine-tab="company"]').click();
  assert.match(await extraPage.locator('[data-hours-entry-id="99"]').textContent(), /Extra duty · hours added/);
  assert.equal(await extraPage.locator('[data-hours-entry-id="99"] .hours-entry-duration').textContent(), '+1h 45m');
  assert.equal(await extraPage.locator('[data-hours-withdraw="99"]').count(), 0);
  const labels = ['Extra duty · hours added', 'Shift swap · hours added', 'Shift swap · hours deducted', 'Pattern change (CS) · hours added', 'Pattern change (CS) · hours deducted', 'Rota shift · hours added', 'Rota shift · hours deducted', 'OFF shift · hours deducted'];
  const signs = ['+', '+', '−', '+', '−', '+', '−', '−'];
  for (let index = 0; index < labels.length; index++) {
    const row = extraPage.locator(`[data-hours-entry-id="${99 + index}"]`);
    assert.ok((await row.textContent()).includes(labels[index]));
    assert.equal(await row.locator('.hours-entry-duration').textContent(), `${signs[index]}1h 45m`);
    assert.equal(await row.locator('[data-hours-withdraw]').count(), 0);
  }
  await extraPage.locator('[data-hours-tab="scheduled"]').click();
  await extraPage.locator('[data-hours-scheduled-group] > summary').click();
  await extraPage.locator('[data-hours-scheduled-person="1"] > summary').click();
  assert.equal(await extraPage.locator('[data-hours-scheduled-entry-id="99"] strong').textContent(), '+1h 45m');
  assert.match(await extraPage.locator('[data-hours-scheduled-entry-id="99"]').textContent(), /Extra duty · hours added/);
  for (let index = 0; index < labels.length; index++) {
    const row = extraPage.locator(`[data-hours-scheduled-entry-id="${99 + index}"]`);
    assert.equal(await row.locator('strong').textContent(), `${signs[index]}1h 45m`);
    assert.ok((await row.textContent()).includes(labels[index]));
  }
  console.log('D/N/L and Extra/SS/CS/OFF hours: history labels, positive/negative amounts, rota-managed controls and scheduled balances passed.');
  await extraPage.close();
  for (const width of [1440, 390]) {
    const auditPage = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    const auditErrors = [];
    auditPage.on('pageerror', error => auditErrors.push(error.message));
    await auditPage.setContent(leaveMarkup);
    await initialiseTracker(auditPage);
    await auditPage.evaluate(() => {
      const manual = { id: 71, creditor_name: 'Test Admin', debtor_name: 'Company', entry_type: 'adjust_add', minutes: 60,
        occurred_on: '2026-10-13', note: 'Manual correction', status: 'approved', is_scheduled: false,
        submitted_by_user_id: 1, submitter_name: 'Test Admin' };
      window.__hoursData.audit_trail = [
        { key: 'rota:71', source: 'rota', id: 71, action: 'rota_hours_cancelled', actor_user_id: 2, actor_username: 'colleague',
          occurred_on: '2026-10-20', recorded_at: '2026-10-13T12:31:00Z', summary: 'Pattern change (CS) hours replaced or removed (180 minutes) · Call received (90 minutes) after handover' },
        { key: 'adjustment:71', source: 'adjustment', id: 71, recorded_at: '2026-10-13T12:30:00Z', entry: manual },
        { key: 'rota:70', source: 'rota', id: 70, action: 'rota_hours_deducted', actor_user_id: 1, actor_username: 'admin',
          occurred_on: '2026-10-20', recorded_at: '2026-10-13T12:29:00Z', summary: 'Test Admin Rota shift: 90 minutes submitted for approval' },
        { key: 'rota:69', source: 'rota', id: 69, action: 'rota_hours_credited', actor_user_id: 1, actor_username: 'admin',
          occurred_on: '2026-10-19', recorded_at: '2026-10-13T12:28:00Z', summary: 'Test Admin Extra duty: 60 minutes approved' },
      ];
    });
    await auditPage.locator('.hours-open-button').click();
    await auditPage.locator('[data-hours-tab="adjust"]').click();
    const correction = auditPage.locator('[data-hours-panel="adjust"]');
    await correction.locator('[name="reason"]').fill('An unfinished correction');
    assert.equal(await correction.locator('[data-hours-audit-key]').count(), 0);
    const auditTab = auditPage.locator('[data-hours-tab="audit"]');
    const trackerTab = auditPage.getByRole('tab', { name: 'In Hours Tracker' });
    const rotaTab = auditPage.getByRole('tab', { name: 'In Rota' });
    const manualTrail = auditPage.locator('[data-hours-audit-panel="tracker"]');
    const trail = auditPage.locator('[data-hours-audit-panel="rota"]');
    await auditTab.click();
    assert.equal(await trackerTab.getAttribute('aria-selected'), 'true');
    assert.equal(await manualTrail.locator('[data-hours-entry-id="71"]').count(), 1, 'The correction belongs in the Hours Tracker audit.');
    assert.deepEqual(await manualTrail.locator('[data-hours-audit-key]').evaluateAll(nodes => nodes.map(node => node.dataset.hoursAuditKey)), ['adjustment:71']);
    assert.equal(await trail.isVisible(), false);
    await trackerTab.press('ArrowRight');
    assert.equal(await rotaTab.getAttribute('aria-selected'), 'true');
    assert.equal(await rotaTab.evaluate(button => document.activeElement === button), true);
    assert.equal(await manualTrail.isVisible(), false);
    assert.deepEqual(await trail.locator('[data-hours-audit-key]').evaluateAll(nodes => nodes.map(node => node.dataset.hoursAuditKey)), ['rota:71', 'rota:70', 'rota:69']);
    const cancellation = trail.locator('[data-hours-audit-key="rota:71"]');
    assert.match(await cancellation.textContent(), /Tracked hours removed \/ replaced/);
    assert.equal(await cancellation.locator('.hours-entry-note').textContent(),
      'Pattern change (CS) hours replaced or removed (3h) · Call received (90 minutes) after handover');
    assert.match(await cancellation.textContent(), /By colleague/);
    assert.match(await cancellation.textContent(), /Rota · effective 20 Oct 2026/);
    assert.match(await cancellation.textContent(), /Recorded 13 Oct 2026/);
    assert.equal(await cancellation.locator('time').getAttribute('datetime'), '2026-10-13T12:31:00Z');
    assert.equal(await cancellation.evaluate(node => getComputedStyle(node.querySelector('time')).fontSize === getComputedStyle(node.querySelector('.hours-entry-foot small')).fontSize), true, 'Recorded timestamps should use the same compact caption styling as the actor.');
    assert.equal(await trail.locator('[data-hours-entry-id="71"]').count(), 0, 'Rota and manual IDs must not collide or duplicate cards.');
    assert.equal(await trail.locator('button').count(), 0, 'Audit rows must not expose edit, withdraw or approval actions.');
    assert.match(await trail.locator('[data-hours-audit-key="rota:70"]').textContent(), /Tracked hours deducted/);
    assert.match(await trail.locator('[data-hours-audit-key="rota:69"]').textContent(), /Tracked hours increased/);
    assert.equal(await trail.locator('[data-hours-audit-key="rota:70"] .hours-entry-note').textContent(), 'Test Admin Rota shift: 1h 30m submitted for approval');
    assert.equal(await trail.locator('[data-hours-audit-key="rota:69"] .hours-entry-note').textContent(), 'Test Admin Extra duty: 1h approved');
    await cancellation.scrollIntoViewIfNeeded();
    if (process.env.ERC_HOURS_AUDIT_OUTPUT) await auditPage.locator('[data-hours-dialog]').screenshot({ path: resolve(process.env.ERC_HOURS_AUDIT_OUTPUT, `hours-tracker-rota-audit-${width}.png`), animations: 'disabled' });
    await auditPage.evaluate(() => { window.__auditNode = document.querySelector('[data-hours-audit-key="rota:71"]'); });
    await auditPage.locator('[data-hours-tab="adjust"]').click();
    assert.equal(await correction.locator('[name="reason"]').inputValue(), 'An unfinished correction');
    await auditTab.click();
    assert.equal(await rotaTab.getAttribute('aria-selected'), 'true');
    await auditPage.locator('[data-hours-dialog] .dialog-head [data-dialog-close]').click();
    await auditPage.locator('.hours-open-button').click();
    await auditTab.click();
    assert.equal(await auditPage.evaluate(() => window.__auditNode === document.querySelector('[data-hours-audit-key="rota:71"]')), true, 'An unchanged refresh replaced an audit card.');
    await auditPage.evaluate(() => {
      window.__hoursData.audit_trail.unshift({ key: 'rota:72', source: 'rota', id: 72, action: 'rota_hours_credited',
        actor_user_id: 2, actor_username: 'colleague', occurred_on: '2026-10-21', recorded_at: '2026-10-13T12:32:00Z', summary: 'New tracked-hours event' });
    });
    await auditPage.locator('[data-hours-dialog] .dialog-head [data-dialog-close]').click();
    await auditPage.locator('.hours-open-button').click();
    await auditTab.click();
    assert.equal(await trail.locator('[data-hours-audit-key]').first().getAttribute('data-hours-audit-key'), 'rota:72');
    assert.equal(await auditPage.evaluate(() => window.__auditNode.isConnected), true, 'New audit activity replaced earlier unchanged cards.');
    assert.deepEqual(auditErrors, []);
    await auditPage.close();
    console.log(`Hours Tracker Audit Log: separate tabs, keyboard controls, intact drafts and audit cards passed (${width}px).`);
  }
  const focusPage = await browser.newPage({ viewport: { width: 320, height: 900 }, reducedMotion: 'reduce' });
  await focusPage.route('https://hours-focus.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: deepLinkMarkup }));
  await focusPage.goto('https://hours-focus.test/leave?hours=1&_find=hours_audit:900');
  await initialiseTracker(focusPage, { key: 'rota:900', source: 'rota', id: 900, action: 'rota_hours_credited', actor_username: 'admin',
    occurred_on: '2026-10-01', recorded_at: '2026-10-01T12:30:00Z', summary: 'Older Rota search result' });
  await focusPage.locator('[data-hours-audit-key="rota:900"]').waitFor();
  assert.equal(await focusPage.locator('[data-hours-tab="audit"]').getAttribute('aria-selected'), 'true');
  assert.equal(await focusPage.getByRole('tab', { name: 'In Rota' }).getAttribute('aria-selected'), 'true');
  assert.equal(await focusPage.locator('.hours-tracker-tabs').evaluate(strip => strip.scrollWidth <= strip.clientWidth + 1), true,
    'All six Hours Tracker tabs must fit on small screens.');
  await focusPage.close();
  for (const width of [1440, 390]) {
    const negativePage = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    await negativePage.setContent(leaveMarkup);
    await initialiseTracker(negativePage);
    await negativePage.evaluate(() => {
      Object.assign(window.__hoursData, { owed_to_me_minutes: 0, i_owe_minutes: 180,
        all_people: [{ id: 1, name: 'Test Admin' }, { id: 2, name: 'Test Colleague' }],
        balances: [{ person: 'Company', company: true, direction: 'i_owe', minutes: 180 }],
        admin_balances: [{ creditor_user_id: 1, debtor_user_id: null, minutes: -180 }],
        all_balances: [{ creditor_user_id: null, creditor_name: 'Company', debtor_user_id: 1, debtor_name: 'Test Admin', minutes: 180, is_reversed: true }],
        all_scheduled_entries: [{ id: 81, creditor_user_id: 1, creditor_name: 'Test Admin', debtor_user_id: null,
          debtor_name: 'Company', entry_type: 'adjust_add', minutes: 240, occurred_on: '2030-01-02' }] });
    });
    await negativePage.locator('.hours-open-button').click();
    await negativePage.locator('[data-hours-mine-tab="company"]').click();
    assert.equal(await negativePage.locator('[data-hours-i-owe]').textContent(), '3h');
    assert.equal(await negativePage.locator('[data-hours-balances] .hours-party-balance').getAttribute('aria-label'), 'You owe Company 3h');
    assert.equal(await negativePage.locator('[data-hours-balances] .hours-owed-flow strong').textContent(), '3h');
    await negativePage.locator('[data-hours-tab="all"]').click();
    await negativePage.locator('[data-hours-current-group] > summary').click();
    const company = negativePage.locator('[data-hours-balance-person="company"]');
    await company.locator(':scope > summary').click();
    assert.equal(await company.locator(':scope > summary b').textContent(), '3h → [−1h]');
    assert.equal(await company.locator('.hours-balance-row').innerText(), 'Owed by Test Admin\n3h → [−1h]', 'A scheduled credit that reverses who is owed must show the negative projected balance.');
    await negativePage.locator('[data-hours-all-tab="peers"]').click();
    assert.equal(await company.count(), 0, 'Company must stay in the Company scope when it is owed hours.');
    await negativePage.locator('[data-hours-tab="adjust"]').click();
    await negativePage.locator('[data-hours-adjust-creditor]').selectOption('1');
    assert.equal(await negativePage.locator('[data-hours-current-balance]').textContent(), 'Test Admin owes Company 3h', 'Negative balances must not be clamped to zero in the adjustment controls.');
    assert.equal(await negativePage.evaluate(() => window.ERCHub.hoursBalanceLabel(-30, 'Person', 'Company')), 'Person owes Company 0h 30m');
    await negativePage.close();
    console.log(`Negative hours: You owe Company 3h, reversed Current grouping, signed Administrator balance and shared formatter passed (${width}px).`);
  }
  for (const [width, motion] of [[1440,'no-preference'],[390,'no-preference'],[320,'reduce']]) {
    const page = await browser.newPage({viewport:{width,height:900},reducedMotion:motion});
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.setContent(leaveMarkup);
    await initialiseTracker(page);
    await page.evaluate(() => {
      const base = {creditor_user_id:1,creditor_name:'Test Admin',debtor_user_id:null,debtor_name:'Company',entry_type:'adjust_add',minutes:30,
        occurred_on:'2030-01-02',note:'Keep this explanation',status:'approved',is_scheduled:true,
        submitted_by_user_id:1,submitter_name:'Test Admin',review_note:'Keep this approval'};
      Object.assign(window.__hoursData,{can_review:true,today:'2030-01-01',timezone:'Europe/London',entries:[
        {...base,id:901},
        {...base,id:902,entry_type:'rota_shift_minus',debtor_user_id:2,debtor_name:'Test Colleague'},
        {...base,id:903,occurred_on:'2030-01-01',is_scheduled:false},
        {...base,id:904,status:'pending',is_scheduled:false},
        {...base,id:905,status:'cancelled',is_scheduled:false},
      ]});
      window.__hoursData.all_scheduled_entries = window.__hoursData.entries.slice(0,2).map(({id,creditor_user_id,creditor_name,debtor_user_id,debtor_name,entry_type,minutes,occurred_on}) =>
        ({id,creditor_user_id,creditor_name,debtor_user_id,debtor_name,entry_type,minutes,occurred_on}));
      window.__hoursData.adjustments = [window.__hoursData.entries[0]];
      window.__hoursData.audit_trail = [{key:'adjustment:901',source:'adjustment',id:901,recorded_at:'2030-01-01T10:30:00Z',entry:window.__hoursData.entries[0]}];
    });
    await page.locator('.hours-open-button').click();
    const dialog = page.locator('[data-hours-dialog]');
    await dialog.locator('[data-hours-form] [name="note"]').fill('Unsubmitted hours draft');
    assert.equal(await dialog.locator('[data-hours-entry-id="903"] [data-hours-cancel], [data-hours-entry-id="904"] [data-hours-cancel], [data-hours-entry-id="905"] [data-hours-cancel]').count(),0, 'Only approved future entries can offer Cancel.');
    const currentPanel = dialog.locator('[data-hours-panel="all"]');
    const currentPerson = currentPanel.locator('[data-hours-balance-person="1"]');
    const currentAmount = currentPerson.locator(':scope > summary b');
    const currentParties = currentPerson.locator('.hours-balance-row strong');
    await dialog.locator('[data-hours-tab="all"]').click();
    await currentPanel.locator('[data-hours-current-group] > summary').click();
    await currentPerson.locator(':scope > summary').click();
    assert.equal(await currentAmount.textContent(), '1h 30m → [2h]', 'A scheduled peer deduction should not offset a company credit.');
    assert.deepEqual(await currentParties.allTextContents(), ['1h 30m → [2h]']);
    assert.ok(await currentPanel.evaluate((panel) => panel.scrollWidth <= panel.clientWidth + 1), 'Current balances and scheduled changes must fit in the mobile popup.');
    if (width === 320 && process.env.ERC_HOURS_TABS_OUTPUT) await dialog.screenshot({ path: resolve(process.env.ERC_HOURS_TABS_OUTPUT, `hours-current-tab-${width}.png`), animations: 'disabled' });
    await dialog.locator('[data-hours-tab="scheduled"]').click();
    await dialog.locator('[data-hours-scheduled-group] > summary').click();
    await dialog.locator('[data-hours-scheduled-person="1"] > summary').click();
    const row = dialog.locator('[data-hours-scheduled-entry-id="901"]');
    const button = row.locator('[data-hours-cancel="901"]');
    assert.equal(await dialog.locator('[data-hours-panel="scheduled"] [data-hours-cancel]').count(),2);
    assert.match(await button.getAttribute('aria-label'), /Cancel scheduled hours for Test Admin · Company on 2 Jan 2030/);
    assert.equal(await dialog.locator('[data-hours-panel="scheduled"]').evaluate(panel => panel.scrollWidth <= panel.clientWidth + 1),true,'Cancellation controls must fit narrow mobile layouts.');
    if (process.env.ERC_HOURS_CANCEL_OUTPUT) await dialog.screenshot({path:resolve(process.env.ERC_HOURS_CANCEL_OUTPUT,`hours-cancel-scheduled-${width}.png`),animations:'disabled'});
    await page.evaluate(() => {window.__hoursConfirmationResult = false;});
    await button.click();
    await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-entry-id="901"] [data-hours-cancel]').disabled);
    assert.equal(await page.evaluate(() => window.__hoursMutations.length),0,'Keeping an entry must not call the cancellation API.');
    assert.equal(await row.count(),1);
    const confirmation = (await page.evaluate(() => window.__hoursConfirmations))[0];
    assert.equal(confirmation.cancelLabel,'Keep entry');
    assert.match(confirmation.message,/Test Admin · Company.*0h 30m.*2 Jan 2030/);
    assert.match(confirmation.message,/Current balances and the rota shift will stay unchanged/);
    await page.evaluate(() => {window.__hoursConfirmationResult = true;window.__hoursCancelFailure = true;});
    await button.click();
    await page.waitForFunction(() => window.__hoursToasts.some(item => item[0] === 'Could not cancel scheduled hours'));
    await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-entry-id="901"] [data-hours-cancel]').disabled);
    assert.equal(await row.count(),1,'A failed cancellation must retain the entry and its enabled control.');
    assert.equal(await page.evaluate(() => window.__hoursMutations.length),0);
    const beforeAnimations = await page.evaluate(() => window.__hoursAnimations.length);
    await page.evaluate(() => {window.__holdHoursConfirmation = true;window.__hoursConfirmations = [];});
    await button.click();
    await page.waitForFunction(() => typeof window.__resolveHoursConfirmation === 'function');
    assert.equal(await button.isDisabled(),true);
    await button.evaluate(control => control.dispatchEvent(new MouseEvent('click',{bubbles:true})));
    assert.equal(await page.evaluate(() => window.__hoursConfirmations.length),1,'Repeated clicks must not open multiple confirmations or cancel twice.');
    await page.evaluate(() => {window.__holdHoursConfirmation = false;window.__resolveHoursConfirmation(true);});
    await page.waitForFunction(() => !document.querySelector('[data-hours-scheduled-entry-id="901"]'));
    assert.deepEqual(await page.evaluate(() => window.__hoursMutations),[{cancelled_id:901}]);
    assert.equal(await dialog.locator('[data-hours-panel]:not([hidden])').getAttribute('data-hours-panel'),'scheduled');
    assert.equal(await dialog.locator('[data-hours-scheduled-group] > summary b').textContent(),'1');
    assert.equal(await currentAmount.textContent(), '1h 30m', 'Cancelling a company entry must remove its projection.');
    assert.deepEqual(await currentParties.allTextContents(), ['1h 30m']);
    assert.equal(await dialog.locator('[data-hours-scheduled-person="1"] > summary').getAttribute('aria-expanded'),'true');
    assert.equal(await dialog.locator('[data-hours-form] [name="note"]').inputValue(),'Unsubmitted hours draft');
    assert.equal(await dialog.locator('[data-hours-loading]').isVisible(),false,'Cancellation must refresh in place without a loading-screen flash.');
    assert.equal((await page.evaluate(() => window.__hoursAnimations.length)) > beforeAnimations,motion !== 'reduce');
    assert.equal(await page.locator('[data-hours-owed-to-me]').textContent(),'0h 30m','Cancelling future hours must not change current totals.');
    await dialog.locator('[data-hours-tab="all"]').click();
    await currentPanel.locator('[data-hours-all-tab="peers"]').click();
    assert.equal(await currentAmount.textContent(), '0h 30m → [0h]', 'The peer projection must survive a cancellation in Company.');
    await dialog.locator('[data-hours-tab="mine"]').click();
    await dialog.locator('[data-hours-mine-tab="company"]').click();
    await dialog.locator('[data-hours-history-year="2030"] > summary').click();
    await dialog.locator('[data-hours-history-month="2030-01"] > summary').click();
    const history = dialog.locator('[data-hours-entries] [data-hours-entry-id="901"]');
    assert.match(await history.innerText(),/cancelled/i);
    assert.match(await history.innerText(),/Cancelled by Test Admin/);
    assert.match(await history.innerText(),/Keep this explanation/);
    assert.match(await history.innerText(),/Keep this approval/);
    assert.equal(await history.locator('[data-hours-cancel]').count(),0);
    await dialog.locator('[data-hours-mine-tab="peers"]').click();
    await dialog.locator('[data-hours-history-year="2030"] > summary').click();
    await dialog.locator('[data-hours-history-month="2030-01"] > summary').click();
    await dialog.locator('[data-hours-entries] [data-hours-cancel="902"]').click();
    await page.waitForFunction(() => document.querySelector('[data-hours-entries] [data-hours-entry-id="902"] .hours-entry-status.cancelled'));
    assert.deepEqual(await page.evaluate(() => window.__hoursMutations),[{cancelled_id:901},{cancelled_id:902}],'History must reuse the same cancellation action for Rota-linked hours.');
    await dialog.locator('[data-hours-tab="audit"]').click();
    const trackerAudit = dialog.locator('[data-hours-audit-panel="tracker"]');
    const audit = trackerAudit.locator('[data-hours-audit-key="cancellation:901"]');
    assert.match(await audit.textContent(),/Scheduled hours cancelled/);
    assert.match(await audit.textContent(),/By Test Admin/);
    assert.equal(await audit.locator('time').getAttribute('datetime'),'2030-01-01T11:30:00Z');
    assert.equal(await trackerAudit.locator('[data-hours-audit-key="adjustment:901"]').count(),1,'The original adjustment remains in the audit trail.');
    assert.equal(await trackerAudit.locator('[data-hours-audit-key="cancellation:902"]').count(),1,
      'A Rota entry cancelled through the Hours Tracker is recorded under In Hours Tracker.');
    await dialog.locator('[data-hours-tab="scheduled"]').click();
    assert.match(await dialog.locator('[data-hours-panel="scheduled"]').innerText(),/No approved scheduled hours/);
    assert.equal(await dialog.locator('[data-hours-scheduled-group]').count(),0);
    assert.equal(await currentAmount.textContent(), '0h 30m', 'Cancelling the final future entry should remove the peer projection.');
    assert.deepEqual(await currentParties.allTextContents(), ['0h 30m']);
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(`Scheduled cancellations: shared Scheduled/history controls, confirmation/keep, failures, duplicate protection, in-place refresh, retained history/audit, permissions and mobile/reduced-motion passed (${width}px, ${motion}).`);
  }
  {
    const page = await browser.newPage({ viewport: { width: 390, height: 850 }, reducedMotion: 'reduce' });
    await page.setContent(leaveMarkup);
    await initialiseTracker(page);
    await page.evaluate(() => {
      const pending = { id: 51, status: 'pending', creditor_user_id: 1, creditor_name: 'Test Admin',
        debtor_user_id: 2, debtor_name: 'Test Colleague', submitted_by_user_id: 1, submitter_name: 'Test Admin',
        entry_type: 'earned', minutes: 75, occurred_on: '2030-03-05', note: 'Covered a shift' };
      const other = { ...pending, id: 52 };
      const untyped = { ...pending, id: 53 };
      const hoursTypes = [{ kind: 'rota_shift', label: 'Rota shift' }, { kind: 'rota_ss', label: 'Shift swap' }];
      const shift = { id: 77, staff_id: 12, shift_date: '2030-03-06', display_name: 'Test Colleague', display_code: 'N/SS', hours_types: hoursTypes };
      const secondShift = { id: 78, staff_id: 13, shift_date: shift.shift_date, display_name: 'Test Admin', display_code: 'D', hours_types: hoursTypes.slice(0, 1) };
      const soleShift = { ...secondShift, id: 79, shift_date: '2030-03-07' };
      const referenceShift = { ...secondShift, id: 80, shift_date: '2030-03-08', hours_types: [] };
      const shifts = [shift, secondShift, soleShift, referenceShift];
      const decisions = [];
      Object.assign(window.__hoursData, { can_review: true, can_link_rota: true, today: '2030-03-05', review: [pending, other, untyped], review_count: 3 });
      const api = window.ERCHub.api;
      window.ERCHub.api = async (path, options) => {
        if (/^\/api\/leave\/hours\/5[123]\/rota-shifts\?date=/.test(path)) {
          window.__rotaShiftReads = (window.__rotaShiftReads ?? 0) + 1;
          return { shifts: shifts.filter(candidate => path.endsWith(candidate.shift_date)) };
        }
        if (path === '/api/leave/hours/approval-audit') return { data: { entries: decisions, next_before: null } };
        if (path.endsWith('/review')) {
          window.__hoursMutations.push(options.body);
          const id = Number(path.split('/').at(-2));
          const entry = { ...window.__hoursData.review.find(item => item.id === id), status: 'approved',
            decision: 'approved', reviewer_name: 'Test Admin', reviewed_at: '2030-03-05T12:00:00Z',
            ...(options.body.rota_entry_id ? { rota_shift: { ...shifts.find(candidate => candidate.id === options.body.rota_entry_id),
              hours_label: hoursTypes.find(({ kind }) => kind === options.body.rota_hours_kind)?.label,
            } } : {}) };
          decisions.unshift(entry);
          window.__hoursData.review = window.__hoursData.review.filter(item => item.id !== id);
          window.__hoursData.review_count--;
          return { entry };
        }
        return api(path, options);
      };
    });
    await page.locator('.hours-open-button').click();
    const dialog = page.locator('[data-hours-dialog]');
    await dialog.locator('[data-hours-tab="review"]').click();
    const card = dialog.locator('[data-hours-entry-id="51"]');
    const flag = card.getByRole('checkbox', { name: 'Link to Rota shift' });
    assert.equal(await flag.isChecked(), false);
    const { width, height } = await flag.boundingBox();
    assert.ok(width <= 16 && height <= 16, `Rota link checkbox is ${width} × ${height}px.`);
    assert.equal(await card.getByLabel('Shift date').isVisible(), false);
    assert.equal(await page.evaluate(() => window.__rotaShiftReads ?? 0), 0);
    await card.getByText('Link to Rota shift', { exact: true }).click();
    assert.equal(await flag.isChecked(), true);
    await card.getByText('No saved shifts for the people on this request.').waitFor();
    assert.equal(await card.getByLabel('Shift date').inputValue(), '2030-03-05');
    await card.getByRole('button', { name: 'Approve addition' }).click();
    assert.equal(await page.evaluate(() => window.__hoursToasts.at(-1)?.[0]), 'Choose a Rota shift');
    assert.equal(await page.evaluate(() => window.__hoursMutations.length), 0);
    await card.getByLabel('Shift date').fill('2030-03-06');
    const shiftPicker = card.locator('[data-hours-rota-shift]');
    const hoursType = card.getByRole('combobox', { name: 'Hours type', exact: true });
    await shiftPicker.locator('option[value="77"]').waitFor({ state: 'attached' });
    assert.equal(await shiftPicker.inputValue(), '');
    assert.equal(await shiftPicker.locator('option[value=""]').textContent(), 'Choose a shift');
    assert.equal(await shiftPicker.locator('option[value=""]').evaluate(option => option.disabled), true);
    await shiftPicker.selectOption('77');
    assert.deepEqual(await hoursType.locator('option').allTextContents(), ['Choose an hours type', 'Rota shift', 'Shift swap']);
    assert.equal(await hoursType.locator('option[value=""]').evaluate(option => option.disabled), true);
    await card.getByRole('button', { name: 'Approve addition' }).click();
    assert.equal(await page.evaluate(() => window.__hoursToasts.at(-1)?.[0]), 'Choose an hours type');
    assert.equal(await page.evaluate(() => window.__hoursMutations.length), 0);
    await hoursType.selectOption('rota_ss');
    await shiftPicker.selectOption('78');
    assert.deepEqual(await hoursType.locator('option').allTextContents(), ['Rota shift']);
    assert.equal(await hoursType.inputValue(), 'rota_shift');
    await shiftPicker.selectOption('77');
    await hoursType.selectOption('rota_ss');
    const reads = await page.evaluate(() => window.__hoursRequests);
    await page.locator('[data-live-module="leave"]').evaluate(node => node.dispatchEvent(new CustomEvent('erc:live-revision')));
    await page.waitForFunction(before => window.__hoursRequests > before, reads);
    assert.equal(await flag.isChecked(), true);
    assert.equal(await shiftPicker.inputValue(), '77');
    assert.equal(await hoursType.inputValue(), 'rota_ss');
    await card.getByRole('button', { name: 'Approve addition' }).click();
    await card.waitFor({ state: 'detached' });
    const other = dialog.locator('[data-hours-entry-id="52"]');
    const otherFlag = other.getByRole('checkbox', { name: 'Link to Rota shift' });
    await otherFlag.check();
    await other.getByLabel('Shift date').fill('2030-03-07');
    const soleShiftPicker = other.locator('[data-hours-rota-shift]');
    await soleShiftPicker.locator('option[value="79"]').waitFor({ state: 'attached' });
    assert.equal(await soleShiftPicker.locator('option').count(), 1);
    assert.equal(await soleShiftPicker.inputValue(), '79');
    assert.equal(await other.getByRole('combobox', { name: 'Hours type', exact: true }).inputValue(), 'rota_shift');
    await otherFlag.uncheck();
    assert.equal(await other.getByLabel('Shift date').isVisible(), false);
    await other.getByRole('button', { name: 'Approve addition' }).click();
    await other.waitFor({ state: 'detached' });
    const untyped = dialog.locator('[data-hours-entry-id="53"]');
    await untyped.getByRole('checkbox', { name: 'Link to Rota shift' }).check();
    await untyped.getByLabel('Shift date').fill('2030-03-08');
    await untyped.locator('[data-hours-rota-shift] option[value="80"]').waitFor({ state: 'attached' });
    assert.equal(await untyped.locator('[data-hours-rota-kind]').isVisible(), false);
    await untyped.getByRole('button', { name: 'Approve addition' }).click();
    await untyped.waitFor({ state: 'detached' });
    assert.deepEqual(await page.evaluate(() => window.__hoursMutations), [
      { decision: 'approved', note: '', rota_entry_id: 77, rota_hours_kind: 'rota_ss' },
      { decision: 'approved', note: '' },
      { decision: 'approved', note: '', rota_entry_id: 80 },
    ]);
    await dialog.locator('[data-hours-approval-tab="audit"]').click();
    const auditLink = dialog.locator('[data-hours-approval-id="51"] a');
    await auditLink.waitFor();
    assert.match(await auditLink.getAttribute('href'), /focus_date=2030-03-06&focus_staff=12/);
    assert.match(await auditLink.textContent(), /Shift swap/);
    assert.ok(await dialog.locator('[data-hours-panel="review"]').evaluate(panel => panel.scrollWidth <= panel.clientWidth + 1));
    await page.close();
    console.log('Hours Tracker review: gated Rota picker, shift-specific hours types, live refresh and approval audit passed.');
  }
} finally {
  await browser.close();
}
