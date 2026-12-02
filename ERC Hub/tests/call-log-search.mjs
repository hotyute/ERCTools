import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { mkdir } from 'node:fs/promises';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const phpSource = `<?php
putenv('ERC_LOGS_FIXTURE=1');
ob_start(); require 'tests/test_operational_logs.php'; ob_end_clean();
parse_str(getenv('ERC_CALL_QUERY') ?: '', $query);
$period = (new ReflectionMethod(ERCHub\\CallLogRepository::class, 'monthContext'))->invoke($repository, '2026-10');
$searchContext = ERCHub\\CallLogSearch::context($query, $period, new DateTimeZone('Europe/London'));
$callData['search'] = array_diff_key($searchContext, ['where'=>true,'params'=>true]);
$callData['month_label'] = $searchContext['label'];
echo renderLog('calls', $callData);`;
const fixture = (query = '', role = 'admin') => execFileSync('D:/Tools/php-8.5.11/php.exe', [], {
  cwd: root, input: phpSource, encoding: 'utf8', env: { ...process.env, ERC_CALL_QUERY: query, ERC_LOGS_ROLE: role },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const out = process.env.ERC_CALL_SEARCH_OUTPUT;
if (out) await mkdir(out, { recursive: true });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const assets = async page => {
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
  for (const name of ['app.js', 'operational-log-selection.js', 'call-log.js']) await page.addScriptTag({ path: resolve(root, 'public/assets', name) });
};
try {
  for (const width of [1440, 1024, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, timezoneId: 'Europe/London', reducedMotion: width < 500 ? 'reduce' : 'no-preference' });
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://call-search.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture(new URL(route.request().url()).search.slice(1)) }));
    await page.goto('https://call-search.test/tools/call-log?month=2026-10'); await assets(page);
    const dialog = page.locator('[data-call-search-dialog]');
    await page.locator('.call-advanced-toggle').click();
    await dialog.waitFor({ state: 'visible' });
    const form = dialog.locator('form');
    await form.locator('[name="call_period"][value="range"]').check();
    await form.locator('[name="call_from"]').fill('2025-01-15T08:30');
    await form.locator('[name="call_to"]').fill('2025-01-14T18:00');
    await form.locator('[type="submit"]').click();
    assert.equal(await form.locator('[name="call_to"]').evaluate(input => input.validity.valid), false, 'An inverted range must stay in the popup for correction.');
    await form.locator('[data-call-search-days="7"]').click();
    assert.match(await form.locator('[name="call_from"]').inputValue(), /T00:00$/);
    assert.match(await form.locator('[name="call_to"]').inputValue(), /T23:59$/);
    await form.locator('[name="find_caller_number"]').fill('02079460018');
    await form.locator('[name="find_subject"]').fill('Rota');
    const geometry = await dialog.evaluate(node => {
      const box = node.getBoundingClientRect();
      return { fits: box.left >= 0 && box.right <= innerWidth && box.top >= 0 && box.bottom <= innerHeight + 1,
        overflow: node.scrollWidth > node.clientWidth + 1,
        fieldsFit: [...node.querySelectorAll('input:not([type="hidden"]):not([type="radio"]),select')].every(input => input.getBoundingClientRect().right <= box.right) };
    });
    assert.deepEqual(geometry, { fits: true, overflow: false, fieldsFit: true });
    assert.equal(await form.locator('[data-call-search-reset]').isVisible(), true, 'Reset must remain accessible on mobile.');
    assert.equal(await dialog.locator('.call-search-foot [data-dialog-close]').isVisible(), true, 'Cancel must remain accessible on mobile.');
    await dialog.locator('.dialog-body').evaluate(body => { body.scrollTop = 0; });
    if (out) await page.screenshot({ path: resolve(out, `call-search-${width}.png`) });
    await form.locator('[data-call-search-reset]').click();
    assert.equal(await form.locator('[name="find_subject"]').inputValue(), '');
    assert.equal(await form.locator('[name="call_from"]').isDisabled(), true);
    await form.locator('[name="call_period"][value="all"]').check();
    await form.locator('[name="find_caller_name"]').fill('Casey');
    await form.locator('[name="find_subject"]').fill('Rota');
    await Promise.all([page.waitForURL(url => url.searchParams.get('call_period') === 'all'), form.locator('[type="submit"]').click()]);
    await assets(page);
    const url = new URL(page.url());
    assert.equal(url.searchParams.get('find_caller_name'), 'Casey');
    assert.equal(url.searchParams.has('call_from'), false, 'Disabled date fields must not restrict All Time.');
    assert.match(await page.locator('.call-search-applied').textContent(), /Caller Name.*Casey/s);
    const summary = new URL(await page.locator('.page-intro-actions a').first().getAttribute('href'), page.url());
    assert.equal(summary.searchParams.get('call_period'), 'all');
    assert.equal(summary.searchParams.get('find_subject'), 'Rota');
    await page.locator('[data-log-selection-toggle]').click();
    await page.locator('[data-log-selection-all]').check();
    const print = new URL(await page.locator('[data-log-selection-print]').getAttribute('href'), page.url());
    assert.equal(print.searchParams.get('call_period'), 'all', 'Selected-row printing must retain the search period.');
    assert.equal(print.searchParams.get('find_caller_name'), 'Casey');
    assert.ok(print.searchParams.get('ids'));
    await page.locator('.call-advanced-toggle').click();
    await form.locator('[name="find_subject"]').fill('Discard this draft');
    await dialog.locator('[data-dialog-close]').first().click();
    await page.locator('.call-advanced-toggle').click();
    assert.equal(await form.locator('[name="find_subject"]').inputValue(), 'Rota', 'Cancel must discard unapplied changes when reopening.');
    await page.keyboard.press('Escape');
    if (out) await page.screenshot({ path: resolve(out, `call-search-results-${width}.png`) });
    await Promise.all([page.waitForURL(url => !url.searchParams.has('find_subject')), page.getByRole('link', { name: 'Clear Search', exact: true }).click()]);
    assert.equal(await page.locator('.call-search-applied').count(), 0);
    await page.close();
    console.log(`Advanced call search ${width}px: accessible popup, date validation/presets, field reset, applied URL filters, printed scope, selection and draft cancellation passed.`);
  }
  const reader = await browser.newPage();
  await reader.route('https://call-search.test/**', route => route.fulfill({ contentType: 'text/html', body: fixture('', 'observer') }));
  await reader.goto('https://call-search.test/tools/call-log'); await assets(reader);
  await reader.locator('.call-advanced-toggle').click();
  assert.equal(await reader.locator('[data-call-search-dialog]').isVisible(), true, 'Read-only users must be able to search.');
  await reader.close();
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
