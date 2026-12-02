import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const path = (url) => fileURLToPath(new URL(url, import.meta.url));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const fixture = path('tabs-fixture.php');
const assetTypes = new Map([['app.css', 'text/css'], ['app.js', 'text/javascript'], ['live-module.js', 'text/javascript'], ['brew-fund.js', 'text/javascript'], ['hub-icons.svg', 'image/svg+xml']]);
const base = 'https://erc.test/tools/brew-fund';

try {
  for (const width of [1440, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    const errors = [];
    const saves = [];
    let revision = 1;
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://erc.test/assets/**', (route) => {
      const asset = new URL(route.request().url()).pathname.split('/').at(-1);
      const contentType = assetTypes.get(asset);
      return contentType ? route.fulfill({ path: path('../../public/assets/' + asset), contentType }) : route.abort();
    });
    await page.route('https://erc.test/api/brew-fund/**', (route) => {
      const url = new URL(route.request().url());
      if (url.pathname.endsWith('receipt-number')) {
        return route.fulfill({ json: { ok: true, data: { next_receipt_reference: '043', available: true } } });
      }
      if (url.pathname === '/api/brew-fund/entries/10' && route.request().method() === 'POST') {
        saves.push(route.request().postDataJSON());
        revision++;
        return route.fulfill({ json: { ok: true } });
      }
      return route.fulfill({ status: 404, json: { error: 'Unexpected fixture API' } });
    });
    await page.route(base + '*', (route) => {
      const query = new URL(route.request().url()).search.slice(1);
      const body = execFileSync('D:/Tools/php-8.5.11/php.exe', [fixture, query, String(revision)], { encoding: 'utf8' });
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body });
    });

    await page.goto(base);
    const tabs = page.getByRole('navigation', { name: 'Brew Fund sections' });
    const overviewLink = tabs.getByRole('link', { name: 'Overview', exact: true });
    const ledgerLink = tabs.getByRole('link', { name: 'Monthly Activity Ledger', exact: true });
    const ledgerPanel = page.locator('.brew-ledger-panel');
    const monthRecord = page.getByRole('region', { name: 'Activity record month' });
    const monthValue = () => monthRecord.getByLabel('Choose activity month').inputValue();
    const selected = () => tabs.locator('[aria-current="page"]').textContent();
    const ledgerRow = ledgerPanel.locator('[data-brew-ledger-entry][data-entry-id="10"]');
    assert.equal(await selected(), 'Overview');
    assert.equal(await page.locator('.brew-tracker-panel').isVisible(), true);
    assert.equal(await page.locator('.brew-check-panel').isVisible(), true);
    assert.equal(await ledgerPanel.count(), 0);
    assert.equal(await monthValue(), '2026-11');
    await ledgerLink.press('Enter');
    assert.equal(await selected(), 'Monthly Activity Ledger');
    assert.equal(await monthValue(), '2026-11');
    assert.equal(await page.locator('.brew-tracker-panel').count(), 0);
    assert.equal(await page.locator('.brew-check-panel').count(), 0);
    assert.equal(await page.locator('[data-brew-add-entry]').isVisible(), true);
    assert.equal(await ledgerRow.isVisible(), true);
    assert.equal(await ledgerPanel.evaluate((panel) => panel.scrollWidth <= panel.clientWidth + 1), true);
    assert.equal(await ledgerLink.evaluate((link) => {
      const bounds = link.getBoundingClientRect();
      const first = link.previousElementSibling.getBoundingClientRect();
      return bounds.right <= innerWidth && Math.abs(bounds.top - first.top) <= 1;
    }), true);
    const filter = ledgerPanel.getByLabel('Filter entry type');
    const search = ledgerPanel.getByRole('searchbox');
    await search.fill('does not match');
    assert.equal(await ledgerRow.isVisible(), false);
    assert.equal(await ledgerPanel.getByText('No matching entries').isVisible(), true);
    await search.fill('coffee');
    assert.equal(await ledgerRow.isVisible(), true);
    await filter.selectOption('contribution');
    assert.equal(await ledgerRow.isVisible(), false);
    await filter.selectOption('purchase');
    assert.equal(await ledgerRow.isVisible(), true);
    if (width === 1440 || width === 390) {
      await page.screenshot({ path: path('ledger-' + width + '.png') });
    }

    await monthRecord.getByRole('link', { name: 'Previous month' }).click();
    assert.equal(await monthValue(), '2026-10');
    assert.equal(await selected(), 'Monthly Activity Ledger');
    await overviewLink.click();
    assert.equal(await monthValue(), '2026-10');
    assert.equal(await selected(), 'Overview');
    assert.equal(await ledgerPanel.count(), 0);
    await ledgerLink.click();
    await monthRecord.getByLabel('Choose activity month').fill('2026-09');
    await page.waitForURL((url) => url.searchParams.get('activity') === '2026-09');
    assert.equal(await selected(), 'Monthly Activity Ledger');
    assert.equal(new URL(page.url()).searchParams.get('period'), '2026-09');
    await monthRecord.getByRole('link', { name: 'Current month' }).click();
    assert.equal(await monthValue(), '2026-11');
    await search.fill('coffee');
    await ledgerRow.getByRole('button', { name: 'Edit' }).click();
    const entryDialog = page.locator('[data-brew-entry-dialog]');
    assert.equal(await entryDialog.getByRole('heading', { name: 'Correct this entry' }).isVisible(), true);
    await entryDialog.locator('[name="occurred_at"]').fill('2026-12-04T11:00');
    await entryDialog.getByRole('button', { name: 'Save correction' }).click();
    await page.waitForFunction(() => document.querySelector('[data-brew-activity-month]').value === '2026-12');
    assert.equal(saves.length, 1);
    assert.equal(await selected(), 'Monthly Activity Ledger');
    assert.equal(await search.inputValue(), 'coffee');
    assert.equal(await ledgerRow.getByText('Coffee in December').isVisible(), true);
    await page.goBack();
    await page.waitForFunction(() => document.querySelector('[data-brew-activity-month]').value === '2026-11');
    assert.equal(await selected(), 'Monthly Activity Ledger');

    await page.goto(base + '?activity=2026-10&_find=brew_fund%3A10');
    assert.equal(await selected(), 'Monthly Activity Ledger');
    assert.equal(await ledgerRow.evaluate(() => window.ERCHub.revealSearchTarget()), true);
    await overviewLink.click();
    assert.equal(new URL(page.url()).searchParams.has('_find'), false);
    assert.equal(await selected(), 'Overview');
    assert.equal(await monthValue(), '2026-10');
    assert.deepEqual(errors, []);
    console.log('Brew Fund tab layout, month persistence, filters, entry corrections, live refresh and search links passed at ' + width + 'px.');
    await page.close();
  }
} finally {
  await browser.close();
}
