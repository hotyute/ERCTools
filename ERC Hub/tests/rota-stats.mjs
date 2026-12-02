import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_stats.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_STATS_FIXTURE: '1' },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
async function assertCentredLabel(button) {
  const offset = await button.evaluate(node => {
    const label = document.createRange();
    label.selectNodeContents(node);
    const text = label.getBoundingClientRect();
    const box = node.getBoundingClientRect();
    return {
      x: Math.abs((text.left + text.right - box.left - box.right) / 2),
      y: Math.abs((text.top + text.bottom - box.top - box.bottom) / 2),
    };
  });
  assert.ok(offset.x <= 2 && offset.y <= 2, 'Button label is off-centre by ' + JSON.stringify(offset));
}

try {
  for (const [width, reducedMotion] of [[1440, 'no-preference'], [390, 'no-preference'], [320, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 800 }, reducedMotion });
    const errors = [];
    let requests = 0;
    let historicalRequests = 0;
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://rota-stats.test/**', route => {
      const url = new URL(route.request().url());
      const path = url.pathname;
      if (path === '/api/rota/stats') {
        requests++;
        if (url.searchParams.has('period')) {
          historicalRequests++;
          assert.equal(url.searchParams.get('person'), '2');
          assert.equal(url.searchParams.get('period'), '2025-04-11');
          return width === 390 && historicalRequests === 1
            ? route.fulfill({ status: 503, json: { ok: false, error: 'Could not load this period.' } })
            : route.fulfill({ json: { ok: true, data: fixture.historicalData } });
        }
        return width === 390 && requests === 1
          ? route.fulfill({ status: 503, json: { ok: false, error: 'Please try again.' } })
          : route.fulfill({ json: { ok: true, data: fixture.data } });
      }
      if (['/assets/app.css', '/assets/rota-stats.css', '/assets/app.js', '/assets/rota-stats.js'].includes(path)) {
        return route.fulfill({
          contentType: path.endsWith('.css') ? 'text/css' : 'application/javascript',
          body: readFileSync(resolve(root, 'public' + path), 'utf8'),
        });
      }
      if (path !== '/rota') return route.fulfill({ status: 404 });
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: '<!doctype html><meta name="viewport" content="width=device-width, initial-scale=1">'
        + '<link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/rota-stats.css">'
        + '<body data-session-idle-minutes="0" data-notifications-live="0">' + fixture.html
        + '<script src="/assets/app.js"></script><script src="/assets/rota-stats.js"></script></body>' });
    });
    await page.goto('https://rota-stats.test/rota');
    const trigger = page.getByRole('button', { name: 'Rota Stats', exact: true });
    const dialog = page.getByRole('dialog', { name: 'Rota Stats', exact: true });
    const close = dialog.locator('footer').getByRole('button', { name: 'Close', exact: true });
    assert.equal(requests, 0);
    await assertCentredLabel(trigger);
    await trigger.click();
    await assertCentredLabel(close);
    if (width === 390) {
      await dialog.getByText('Please try again.', { exact: true }).waitFor();
      await dialog.getByRole('button', { name: 'Try Again' }).click();
    }
    const select = dialog.getByLabel('Person');
    const period = dialog.locator('[data-rota-stats-period]');
    await period.waitFor();
    assert.equal(await select.inputValue(), '2');
    assert.equal(await period.locator('option:checked').textContent(), 'Current · 11 Apr 2026 – 10 Apr 2027');
    assert.deepEqual(await period.locator('option').allTextContents(), [
      'Current · 11 Apr 2026 – 10 Apr 2027', '11 Apr 2025 – 10 Apr 2026',
    ]);
    assert.equal(await dialog.locator('.rota-stats-totals [data-stat-value-key="day"]').textContent(), '3');
    assert.equal(await dialog.locator('[data-rota-stats-months] tr').count(), 13);
    assert.equal(await dialog.locator('.current th').textContent(), 'Nov 2026');
    assert.equal(await dialog.locator('[data-rota-stats-sick-detail]').textContent(), '1 sick day to date · 1 scheduled');
    const monthBreakdown = dialog.locator('[data-rota-stats-monthly]');
    const flagBreakdown = dialog.locator('[data-rota-stats-flag-breakdown]');
    const monthToggle = monthBreakdown.locator('summary');
    const flagToggle = flagBreakdown.locator('summary');
    const months = dialog.getByRole('table');
    assert.equal(await monthToggle.getAttribute('aria-expanded'), 'true');
    assert.equal(await flagToggle.getAttribute('aria-expanded'), 'false');
    assert.equal(await months.isVisible(), true);
    assert.equal(await flagBreakdown.getByText('Pattern Changes', { exact: true }).isVisible(), false);
    await monthToggle.press('Enter');
    await page.locator('[data-rota-stats-monthly]:not([open])').waitFor({ state: 'attached' });
    assert.equal(await months.isVisible(), false);
    await flagToggle.click();
    assert.equal(await flagToggle.getAttribute('aria-expanded'), 'true');
    assert.equal(await flagBreakdown.getByText('Pattern Changes', { exact: true }).isVisible(), true);
    const flagTotals = flagBreakdown.locator('[data-stat-value-key]');
    assert.deepEqual(await flagTotals.allTextContents(), ['1', '1', '2']);
    await flagToggle.click();
    await page.locator('[data-rota-stats-flag-breakdown]:not([open])').waitFor({ state: 'attached' });
    assert.equal(await flagBreakdown.getByText('Pattern Changes', { exact: true }).isVisible(), false);
    await monthToggle.click();
    await months.waitFor();
    await flagToggle.click();
    assert.equal(await months.isVisible(), true);
    const rotaKey = dialog.getByRole('button', { name: 'Rota Key', exact: true });
    assert.deepEqual(await dialog.getByRole('group', { name: 'Monthly Rota Stats' }).getByRole('button').allTextContents(), ['Rota Key', 'Shift Flags']);
    assert.equal(await rotaKey.getAttribute('aria-pressed'), 'true');
    assert.deepEqual(await months.getByRole('columnheader').allTextContents(), ['Month', 'DN', 'D', 'DO', 'L', 'S']);
    const shiftFlags = dialog.getByRole('button', { name: 'Shift Flags' });
    await shiftFlags.click();
    assert.equal(await shiftFlags.getAttribute('aria-pressed'), 'true');
    assert.deepEqual(await months.getByRole('columnheader').allTextContents(), ['Month', 'Extra', 'Swaps', 'Cover']);
    assert.deepEqual(await months.getByRole('row', { name: /Aug 2026/ }).getByRole('cell').allTextContents(), ['1', '1', '1']);
    assert.equal(await dialog.evaluate(node => {
      const outer = node.getBoundingClientRect();
      const body = node.querySelector('.rota-stats-body');
      const foot = node.querySelector('.dialog-foot').getBoundingClientRect();
      return outer.left >= -1 && outer.right <= innerWidth + 1 && foot.bottom <= innerHeight + 1
        && body.scrollWidth <= body.clientWidth + 1;
    }), true);
    await dialog.getByText('Shift Type Breakdown', { exact: true }).click();
    await dialog.getByText('Custom Night', { exact: true }).waitFor();
    await select.selectOption('3');
    assert.equal(await select.locator('option:checked').textContent(), 'Bob · Inactive');
    assert.match(await dialog.locator('[data-rota-stats-period-type]').textContent(), /Calendar Year/);
    assert.equal(await dialog.locator('[data-rota-stats-months] tr').count(), 12);
    assert.equal(await dialog.locator('.rota-stats-totals [data-stat-value-key="night"]').textContent(), '0');
    assert.deepEqual(await flagTotals.allTextContents(), ['0', '0', '0']);
    assert.equal(await shiftFlags.getAttribute('aria-pressed'), 'true');
    await rotaKey.click();
    assert.equal(await months.getByRole('columnheader', { name: 'S', exact: true }).isVisible(), true);
    assert.equal(requests, width === 390 ? 2 : 1);
    await select.selectOption('2');
    await period.selectOption('2025-04-11');
    if (width === 390) {
      await dialog.getByText('Could not load this period.', { exact: true }).waitFor();
      assert.equal(await period.isVisible(), true);
      await dialog.getByRole('button', { name: 'Try Again' }).click();
    }
    await dialog.locator('[data-rota-stats-item="day"] [data-stat-value-key]').filter({ hasText: /^1$/ }).waitFor();
    assert.equal(await dialog.locator('[data-rota-stats-item="sick"] [data-stat-value-key]').textContent(), '1');
    assert.equal(await dialog.getByText('Earlier periods use the configured renewal date.').isVisible(), true);
    assert.equal(await dialog.locator('.current th').count(), 0);
    await select.selectOption('4');
    assert.equal(await period.locator('option:checked').textContent(), '1 Jan 2025 – 31 Dec 2025');
    await select.selectOption('2');
    assert.equal(await period.inputValue(), '2025-04-11');
    assert.equal(historicalRequests, width === 390 ? 2 : 1);
    await period.selectOption('2026-04-11');
    assert.equal(await dialog.locator('.current th').textContent(), 'Nov 2026');
    await select.selectOption('3');
    const picker = dialog.locator('[data-rota-stats-picker]');
    await picker.getByText('Choose Stats', { exact: false }).first().click();
    assert.equal(await picker.getByRole('checkbox', { name: /Days Owed/ }).count(), 1);
    await picker.getByRole('checkbox', { name: 'Pattern Changes' }).uncheck();
    assert.equal(await flagBreakdown.getByText('Pattern Changes').isVisible(), false);
    await shiftFlags.click();
    assert.equal(await months.getByRole('columnheader', { name: 'Cover' }).count(), 0);
    await rotaKey.click();
    await picker.getByRole('checkbox', { name: 'Counted Sick Days' }).uncheck();
    assert.equal(await months.getByRole('columnheader', { name: 'S', exact: true }).isVisible(), true);
    assert.equal(await dialog.locator('[data-rota-stats-item="sick"]').isVisible(), false);
    const customNight = picker.getByRole('checkbox', { name: /Custom Night.*Archived/ });
    const training = picker.getByRole('checkbox', { name: /Training/ });
    assert.equal(await customNight.isChecked(), true);
    assert.equal(await training.isChecked(), false);
    await training.check();
    await rotaKey.click();
    assert.equal(await months.getByRole('columnheader', { name: 'T', exact: true }).isVisible(), true);
    assert.equal(await dialog.locator('[data-rota-stats-body]').evaluate(body => body.scrollWidth <= body.clientWidth + 1), true);
    await select.selectOption('2');
    const columns = await months.getByRole('columnheader').allTextContents();
    const august = await months.getByRole('row', { name: /Aug 2026/ }).getByRole('cell').allTextContents();
    assert.equal(august[columns.indexOf('DN') - 1], '1');
    assert.equal(august[columns.indexOf('DO') - 1], '1');
    assert.equal(august[columns.indexOf('T') - 1], '0');
    await customNight.uncheck();
    assert.equal(await months.getByRole('columnheader', { name: 'DN', exact: true }).count(), 0);
    await select.selectOption('3');
    if (reducedMotion === 'reduce') assert.equal(await dialog.locator('[data-rota-stats-results]').evaluate(node => node.getAnimations().length), 0);
    await close.click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(await trigger.evaluate(button => document.activeElement === button), true);
    await trigger.click();
    await select.waitFor();
    assert.equal(await select.inputValue(), '3');
    await page.reload();
    await trigger.click();
    await select.waitFor();
    assert.equal(await dialog.locator('[data-rota-stats-item="sick"]').isVisible(), false);
    await picker.getByText('Choose Stats', { exact: false }).first().click();
    assert.equal(await training.isChecked(), true);
    await picker.getByRole('button', { name: 'Reset Display' }).click();
    assert.equal(await dialog.locator('[data-rota-stats-item="sick"]').isVisible(), true);
    assert.equal(await training.isChecked(), false);
    if (width === 1440) {
      await page.evaluate(() => localStorage.setItem('erc-hub-rota-stats-display:2', JSON.stringify(['days_owed'])));
      await page.reload();
      await trigger.click();
      await select.waitFor();
      assert.deepEqual(await months.getByRole('columnheader').allTextContents(), ['Month', 'DO']);
      assert.equal(await flagBreakdown.isVisible(), false);
      await page.evaluate(() => localStorage.setItem('erc-hub-rota-stats-display:2', JSON.stringify(['sick'])));
      await page.reload();
      await trigger.click();
      await select.waitFor();
      assert.equal(await months.isVisible(), false);
      assert.equal(await dialog.locator('[data-rota-stats-item="sick"] [data-stat-value-key]').textContent(), '2');
      assert.equal(await dialog.locator('[data-rota-stats-sick-detail]').isVisible(), true);
    }
    if (width === 320) {
      for (const input of await picker.locator('input[data-rota-stat-choice]').all()) await input.uncheck();
      assert.equal(await dialog.getByText('Choose at least one stat to display.').isVisible(), true);
      assert.equal(await months.isVisible(), false);
    }
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('Rota Stats browser checks passed at desktop and mobile widths, including role-based markup, error retry, person switching and reduced motion.');
} finally {
  await browser.close();
}
