import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (view, employee = false, year = 2026, emptyMine = false) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/appraisals-report-fixture.php')], {
  encoding: 'utf8', env: { ...process.env, APPRAISAL_FIXTURE_ROLE: employee ? 'employee' : 'manager',
    APPRAISAL_FIXTURE_VIEW: view, APPRAISAL_FIXTURE_YEAR: String(year), APPRAISAL_FIXTURE_OWN_RECORD: emptyMine ? '0' : '1' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
async function initialise(page) {
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    window.EventSource = class extends EventTarget {
      static OPEN = 1;
      readyState = 1;
      constructor() { super(); queueMicrotask(() => this.dispatchEvent(new Event('open'))); }
      close() { this.readyState = 2; }
    };
    window.__sameDocument = 'kept'; window.__scopes = [];
    document.querySelector('[data-appraisals]').addEventListener('erc:live-rendered', () => {
      window.__scopes.push(document.querySelector('[data-appraisals]').dataset.appraisalView);
    });
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path) => {
      const data = JSON.parse(document.querySelector('#appraisal-test-details').textContent);
      return { data: data[Number(path.split('/').pop())] };
    } };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/live-module.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/appraisals.js') });
}
const waitView = (page, view) => page.waitForFunction((scope) => {
  const root = document.querySelector('[data-appraisals]');
  return root.dataset.appraisalView === scope && !root.classList.contains('is-appraisal-view-loading');
}, view);

try {
  for (const width of [1440, 390]) {
    const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion: width === 390 ? 'reduce' : 'no-preference' });
    page.on('pageerror', (error) => errors.push(error.message));
    let holdAll = false; let releaseAll = null;
    await page.route('https://appraisal-tabs.test/assets/**', async (route) => {
      const name = new URL(route.request().url()).pathname.split('/').pop();
      return name === 'ag-lockdown-logo.png' ? route.fulfill({ contentType: 'image/png', body: await readFile(resolve(root, 'public/assets', name)) }) : route.abort();
    });
    await page.route('https://appraisal-tabs.test/resources/**', async (route) => {
      const query = new URL(route.request().url()).searchParams;
      const view = query.get('view') || 'mine';
      if (holdAll && view === 'all') await new Promise((resolve) => { releaseAll = resolve; });
      await route.fulfill({ contentType: 'text/html', body: fixture(view, false, Number(query.get('year') || 2026)) });
    });
    await page.goto('https://appraisal-tabs.test/resources/appraisals');
    await initialise(page);
    const mine = page.getByRole('tab', { name: 'My appraisals', exact: true });
    const all = page.getByRole('tab', { name: 'All appraisals', exact: true });
    assert.equal(await mine.getAttribute('aria-selected'), 'true');
    assert.equal(await page.locator('[data-appraisal-row]').count(), 1);
    assert.equal(await page.locator('.metric-total strong').textContent(), '1');
    assert.match(await page.locator('[data-appraisal-row]').textContent(), /Alex Morgan/);
    await page.locator('[data-appraisal-row]').click();
    await page.locator('.appraisal-report-paper').waitFor();
    assert.equal(await page.locator('[data-appraisal-action="respond"]').count(), 1, 'Managers must retain the employee response action on their own appraisal.');
    await page.locator('[data-appraisal-action="close"]').click();
    await page.locator('[data-appraisal-search]').fill('Jordan');
    await page.locator('[data-appraisal-status]').selectOption('acknowledged');
    await all.click(); await waitView(page, 'all');
    assert.equal(await all.getAttribute('aria-selected'), 'true');
    assert.equal(await page.locator('[data-appraisal-row]').count(), 4);
    assert.equal(await page.locator('.metric-total strong').textContent(), '4');
    assert.equal(await page.locator('[data-appraisal-search]').inputValue(), 'Jordan');
    assert.equal(await page.locator('[data-appraisal-status]').inputValue(), 'acknowledged');
    assert.equal(await page.locator('[data-appraisal-row]:visible').count(), 1);
    assert.equal(await page.evaluate(() => window.__sameDocument), 'kept', 'Tab switching must reuse the existing live renderer, not reload the document.');
    await mine.click(); await waitView(page, 'mine');
    assert.equal(await page.locator('.metric-total strong').textContent(), '1');
    assert.equal(await page.locator('[data-appraisal-row]:visible').count(), 0, 'Search and status must apply within the selected scope.');
    await page.locator('[data-appraisal-search]').fill('');
    await page.locator('[data-appraisal-status]').selectOption('');
    await mine.focus(); await page.keyboard.press('ArrowRight'); await waitView(page, 'all');
    assert.equal(await all.evaluate((node) => node === document.activeElement), true, 'Keyboard tab selection must keep focus.');
    await page.evaluate(() => window.ERCHubLive.refresh());
    assert.equal(await all.getAttribute('aria-selected'), 'true', 'Live updates must retain the active view.');
    assert.match(page.url(), /view=all/);
    await mine.click(); await waitView(page, 'mine');

    // A delayed All render must never replace a newer request to return to My.
    holdAll = true; await all.click();
    const requestDeadline = Date.now() + 5000;
    while (!releaseAll && Date.now() < requestDeadline) await new Promise((resolve) => setTimeout(resolve, 10));
    assert.ok(releaseAll, 'The queued All request must start.');
    await mine.click(); holdAll = false; releaseAll();
    await waitView(page, 'mine');
    assert.equal(await page.locator('[data-appraisal-row]').count(), 1);
    assert.equal(await page.locator('.appraisal-register').evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true, 'The tabbed register must fit its mobile panel.');
    await page.locator('[data-appraisal-year]').selectOption('2025');
    await page.waitForURL('**year=2025&view=mine');
    assert.match(page.url(), /view=mine/, 'Changing the year must preserve the selected tab.');
    await page.close();
    console.log(`Appraisal registry tabs ${width}px: own/all records and counts, retained filters, keyboard access, live refresh and rapid switching passed.`);
  }

  const employee = await browser.newPage({ viewport: { width: 390, height: 1000 } });
  await employee.route('https://appraisal-employee.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture('mine', true) }));
  await employee.goto('https://appraisal-employee.test/resources/appraisals');
  await initialise(employee);
  assert.equal(await employee.getByRole('tab', { name: 'My appraisals', exact: true }).count(), 1);
  assert.equal(await employee.getByRole('tab', { name: 'All appraisals', exact: true }).count(), 0);
  assert.equal(await employee.locator('[data-appraisal-row]').count(), 1);
  await employee.close();

  const emptyMine = await browser.newPage();
  await emptyMine.route('https://appraisal-empty.test/**', (route) => {
    const view = new URL(route.request().url()).searchParams.get('view') || 'mine';
    return route.fulfill({ contentType: 'text/html', body: fixture(view, false, 2026, true) });
  });
  await emptyMine.goto('https://appraisal-empty.test/resources/appraisals'); await initialise(emptyMine);
  assert.equal(await emptyMine.locator('[data-appraisal-empty]').isVisible(), true);
  assert.equal(await emptyMine.locator('.metric-total strong').textContent(), '0');
  await emptyMine.getByRole('tab', { name: 'All appraisals', exact: true }).click(); await waitView(emptyMine, 'all');
  assert.equal(await emptyMine.locator('[data-appraisal-row]').count(), 3);
  await emptyMine.close();

  const linked = await browser.newPage();
  await linked.route('https://appraisal-linked.test/**', (route) => {
    const query = new URL(route.request().url()).searchParams;
    return route.fulfill({ contentType: 'text/html', body: fixture(query.get('view') || 'mine') });
  });
  await linked.goto('https://appraisal-linked.test/resources/appraisals#appraisal-42');
  await initialise(linked);
  await linked.locator('.appraisal-report-paper').waitFor();
  await linked.locator('[data-appraisal-action="close"]').click();
  await waitView(linked, 'all');
  assert.match(linked.url(), /view=all#appraisal-42/, 'Management deep links must return to the appropriate register view.');
  await linked.close();
  assert.deepEqual(errors, []);
  console.log('Appraisal registry tabs: employee restriction and empty-personal/company-switch checks passed.');
} finally {
  await browser.close();
}
