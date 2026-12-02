import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const render = (...args) => execFileSync('D:/Tools/php-8.5.11/php.exe', [
  resolve(root, 'tests/test_leave_balance_year.php'), '--fixture', ...args,
], { encoding: 'utf8' });
const adminCurrent = JSON.parse(render());
const adminNext = JSON.parse(render('--next-year'));
const adminInactive = JSON.parse(render('--next-year', '--inactive'));
const adminObservers = JSON.parse(render('--next-year', '--observers'));
const adminReview = JSON.parse(render('--review'));
const personalCurrent = render('--personal');
const personalNext = render('--personal', '--next-year');
const { accountId, currentYear, nextYear, currentHistory, nextHistory, archivedHistory } = adminCurrent;
const origin = 'http://fixture.test';
const wrap = (html) => `<!doctype html><html lang="en"><head><meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1"></head>
  <body data-notifications-live="0" data-session-idle-minutes="0">${html}</body></html>`;

const browser = await chromium.launch({
  headless: true,
  executablePath: process.env.ERC_TEST_BROWSER || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
});
try {
  for (const width of [1440, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(12000);
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(`${origin}/**`, async (route) => {
      const { pathname, searchParams } = new URL(route.request().url());
      const year = Number(searchParams.get('year'));
      if (pathname === `/api/admin/leave/balances/${archivedHistory.account.id}/history`) {
        await route.fulfill({ json: { ok: true, data: archivedHistory } });
      } else if (pathname === `/api/admin/leave/balances/${accountId}/history`) {
        const data = year === nextYear ? nextHistory : year === currentYear ? currentHistory : {
          year, account: currentHistory.account, balance: null, history: [],
        };
        await route.fulfill({ json: { ok: true, data } });
      } else if (pathname === '/admin' || pathname === '/leave') {
        const accounts = searchParams.get('accounts');
        const html = pathname === '/leave'
          ? (year === nextYear ? personalNext : personalCurrent)
          : (searchParams.get('tab') === 'leave' ? adminReview
            : accounts === 'inactive' ? adminInactive
              : accounts === 'observers' ? adminObservers : year === nextYear ? adminNext : adminCurrent).html;
        await route.fulfill({ contentType: 'text/html; charset=utf-8', body: wrap(html) });
      } else {
        await route.fulfill({ status: 404, body: '' });
      }
    });
    const loadStyles = () => page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    const loadAdmin = async () => {
      await loadStyles();
      for (const file of ['app.js', 'admin.js']) {
        await page.addScriptTag({ path: resolve(root, 'public/assets', file) });
      }
    };
    const assertFits = (locator) => locator.evaluate((node) => node.scrollWidth <= node.clientWidth + 1);
    await page.goto(`${origin}/admin?tab=balances`);
    await loadAdmin();
    const balances = page.locator('[data-admin-panel="balances"]');
    const balanceYear = balances.getByLabel('Leave year');
    const accountFilter = balances.getByLabel('Accounts');
    assert.equal(await accountFilter.inputValue(), 'active');
    assert.equal(await balanceYear.inputValue(), String(currentYear));
    await balanceYear.selectOption(String(nextYear));
    await Promise.all([page.waitForURL(`**/admin?tab=balances&year=${nextYear}&accounts=active`), balances.getByRole('button', { name: 'View', exact: true }).click()]);
    await loadAdmin();
    assert.equal(await balanceYear.inputValue(), String(nextYear));
    assert.ok(await assertFits(balances.locator('.leave-balance-toolbar')));

    await balances.locator(`[data-balance-history="${accountId}"]`).click();
    const dialog = page.locator('[data-balance-history-dialog]');
    const historyYear = dialog.getByLabel('Leave year');
    const historyTitle = dialog.getByRole('heading');
    const historySubtitle = dialog.locator('[data-balance-history-subtitle]');
    const entries = dialog.locator('.balance-history-item');
    const cancelledEntry = entries.locator('header strong').filter({ hasText: 'Approved leave cancelled' });
    await cancelledEntry.waitFor();
    assert.match(await historyTitle.textContent(), new RegExp(`· ${nextYear}$`));
    assert.equal(await entries.count(), 3);
    assert.match(await historySubtitle.textContent(), /24 days remaining/);
    assert.ok(await assertFits(dialog.locator('.balance-history-year')));

    await historyYear.selectOption(String(currentYear));
    await dialog.getByText(`No balance changes recorded for ${currentYear}.`, { exact: true }).waitFor();
    assert.match(await historySubtitle.textContent(), new RegExp(`^${currentHistory.balance.remaining_days} days remaining`));
    assert.equal(await entries.count(), 0);
    await historyYear.selectOption(String(nextYear + 1));
    await dialog.getByText(`No entitlement recorded for ${nextYear + 1}.`, { exact: true }).waitFor();
    await page.keyboard.press('Escape');
    assert.equal(await dialog.isVisible(), false);

    await Promise.all([page.waitForURL(`**/admin?tab=balances&year=${nextYear}&accounts=inactive`), accountFilter.selectOption('inactive')]);
    await loadAdmin();
    assert.equal(await accountFilter.inputValue(), 'inactive');
    assert.equal(await balanceYear.inputValue(), String(nextYear));
    assert.equal(await balances.locator('[data-adjust-balance]').count(), 0);
    assert.equal(await balances.getByText(`No entitlement recorded for ${nextYear}`, { exact: true }).count(), 2);
    await balances.locator(`[data-balance-history="${archivedHistory.account.id}"]`).click();
    await dialog.getByText('17 days remaining · 17 available', { exact: true }).waitFor();
    await dialog.getByRole('button', { name: 'Done' }).click();

    await Promise.all([page.waitForURL(`**/admin?tab=balances&year=${nextYear}&accounts=observers`), accountFilter.selectOption('observers')]);
    await loadAdmin();
    assert.equal(await accountFilter.inputValue(), 'observers');
    assert.equal(await balances.locator('[data-balance-row]').count(), 2);
    assert.equal(await balances.locator('[data-adjust-balance]').count(), 1);
    assert.ok(await assertFits(balances.locator('.leave-balance-toolbar')));

    await page.goto(`${origin}/admin?tab=leave`);
    await loadAdmin();
    const approved = page.locator('.leave-review-section.approved');
    assert.equal(await approved.evaluate((section) => section.open), false);
    await approved.locator(':scope > summary').click();

    const { currentMonth, previousMonth, previousMonthYear, archiveRequestId } = adminReview.reviewPeriods;
    const years = approved.locator('.leave-review-year');
    assert.deepEqual(await years.locator(':scope > summary strong').allTextContents(), [String(currentYear), String(currentYear - 1)]);
    const [thisYear, lastYear] = await years.all();
    assert.equal(await thisYear.evaluate((year) => year.open), true);
    assert.equal(await lastYear.evaluate((year) => year.open), false);
    assert.deepEqual(await approved.locator('.leave-review-month-disclosure[open] > summary strong').allTextContents(), [currentMonth]);

    const current = thisYear.locator('.leave-review-month-disclosure').first();
    const currentSummary = current.locator(':scope > summary');
    const decision = current.getByText(`${nextYear} balance (days) · Before 24 · After 20`, { exact: true });
    await decision.waitFor();
    await currentSummary.press('Space');
    assert.equal(await decision.isVisible(), false, 'The current month can be collapsed by keyboard.');
    await currentSummary.click();
    await thisYear.locator(':scope > summary').click();
    assert.equal(await decision.isVisible(), false, 'Closing the year must hide its month cards.');
    await thisYear.locator(':scope > summary').click();
    await decision.waitFor();

    await lastYear.locator(':scope > summary').click();
    const previousYearGroup = previousMonthYear === currentYear ? thisYear : lastYear;
    const older = previousYearGroup.locator('.leave-review-month-disclosure').filter({
      has: page.getByText(previousMonth, { exact: true }),
    });
    assert.equal(await older.evaluate((month) => month.open), false);
    await older.locator(':scope > summary').click();
    await older.getByText('Balance at decision unavailable', { exact: true }).waitFor();
    assert.equal(await lastYear.locator('.leave-review-month-disclosure > summary > strong').filter({ hasText: /^May$/ }).count(), 1,
      'Use the local approval month for a timestamp that crosses midnight.');

    const [newestMonth, olderMonth] = await previousYearGroup.locator('.leave-review-month').evaluateAll((groups) =>
      groups.map((group) => { const { x, y } = group.getBoundingClientRect(); return { x, y }; }));
    if (width === 1440) {
      assert.ok(olderMonth.x > newestMonth.x && Math.abs(olderMonth.y - newestMonth.y) < 1, 'Small groups should share a desktop row.');
    } else {
      assert.ok(olderMonth.y > newestMonth.y, 'Month groups should stack on mobile.');
    }
    assert.ok(await approved.locator('.leave-review-card').evaluateAll((cards) => {
      const limit = 25 * parseFloat(getComputedStyle(document.documentElement).fontSize);
      return cards.every((card) => card.offsetWidth <= limit + 1 && card.offsetWidth <= card.parentElement.clientWidth + 1);
    }), 'Card widths must respect the cap and fit narrow screens.');
    const closed = page.locator('.leave-review-section.closed');
    assert.equal(await closed.evaluate((section) => section.open), false);
    await closed.getByText('Closed Requests', { exact: true }).click();
    const [currentClosedYear, olderClosedYear] = await closed.locator('.leave-review-year').all();
    assert.equal(await currentClosedYear.evaluate((year) => year.open), true);
    assert.equal(await olderClosedYear.evaluate((year) => year.open), false);
    assert.deepEqual(await closed.locator('.leave-review-month-disclosure[open] > summary strong').allTextContents(), [currentMonth]);
    await currentClosedYear.getByText(`${nextYear} balance (days) · Before 20 · After 24`, { exact: true }).waitFor();
    await olderClosedYear.locator(':scope > summary').click();
    const olderClosedMonth = olderClosedYear.locator('.leave-review-month-disclosure');
    assert.equal(await olderClosedMonth.evaluate((month) => month.open), false);
    assert.equal(await olderClosedMonth.locator('summary strong').first().textContent(), 'May', 'Group requests by their local closure month.');
    await olderClosedMonth.locator(':scope > summary').press('Space');
    await olderClosedMonth.locator('.leave-status.declined').waitFor();
    const closedSnapshot = currentClosedYear.locator('.leave-rota-preview.admin-preview');
    assert.equal(await closedSnapshot.evaluate((details) => details.open), false);
    await closedSnapshot.locator('summary').click();
    assert.equal(await closedSnapshot.evaluate((details) => details.open), true);
    assert.ok(await closedSnapshot.locator('.leave-rota-preview-day').first().isVisible());
    await closedSnapshot.locator('summary').click();
    await currentClosedYear.getByRole('button', { name: `View ${nextYear} history` }).click();
    await cancelledEntry.waitFor();
    assert.equal(await historyYear.inputValue(), String(nextYear), 'Request history opens in its own leave year.');
    await dialog.getByRole('button', { name: 'Done' }).click();
    assert.equal(await dialog.isVisible(), false);

    await page.goto(`${origin}/admin?tab=leave&_find=leave:${archiveRequestId}`);
    await loadAdmin();
    await approved.locator(`[data-leave-review-id="${archiveRequestId}"]`).waitFor();
    assert.equal(await approved.locator('.leave-review-year').last().evaluate((year) => year.open), true,
      'A search link opens the year and month containing the requested approval.');

    await page.goto(`${origin}/leave`);
    await loadStyles();
    assert.ok(await assertFits(page.locator('.leave-balance-main')));
    const personalYear = page.getByLabel('Leave year');
    assert.equal(await personalYear.inputValue(), String(currentYear));
    await personalYear.selectOption(String(nextYear));
    await Promise.all([page.waitForURL(`**/leave?year=${nextYear}`), page.getByRole('button', { name: 'View', exact: true }).click()]);
    await loadStyles();
    assert.match(await page.locator('.leave-balance-main').textContent(), /24\s*days/);
    assert.equal(await page.locator('[data-leave-request].approved .leave-request-balance').filter({ hasText: `${nextYear} balance` }).count(), 1);
    assert.equal(await page.locator('[data-leave-request].cancelled .leave-request-balance').filter({ hasText: `${nextYear} balance` }).count(), 1);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Leave year, account filters, balance history and request links passed at ${width}px.`);
  }
} finally {
  await browser.close();
}
