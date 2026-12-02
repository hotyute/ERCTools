import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const path = (url) => fileURLToPath(new URL(url, import.meta.url));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixtures = new Map(['initial', 'archived', 'readonly', 'empty', 'active-only'].map((mode) => [
  mode,
  execFileSync('D:/Tools/php-8.5.11/php.exe', [path('tracker-fixture.php'), mode], { encoding: 'utf8' }).replaceAll('data-live-module="brew-fund"', 'data-live-module="brew-fund" data-live-local="1"'),
]));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    let mode = 'initial';
    await page.route('https://erc.test/assets/hub-icons.svg', (route) => route.fulfill({ path: path('../../public/assets/hub-icons.svg'), contentType: 'image/svg+xml' }));
    await page.route('https://erc.test/tools/brew-fund*', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixtures.get(mode) }));
    await page.goto('https://erc.test/tools/brew-fund');
    await page.addStyleTag({ path: path('../../public/assets/app.css') });
    await page.addScriptTag({ path: path('../../public/assets/app.js') });
    await page.addScriptTag({ path: path('../../public/assets/live-module.js') });
    await page.addScriptTag({ path: path('../../public/assets/brew-fund.js') });
    const active = page.getByRole('region', { name: 'Active members', exact: true });
    const details = page.locator('.brew-tracker-inactive');
    const summary = details.locator('summary');
    const inactive = details.locator('.brew-tracker-scroll');
    assert.deepEqual(await active.locator('.brew-tracker-person strong').allTextContents(), ['Active Person', 'Current Volunteer']);
    assert.equal(await details.evaluate((node) => node.open), false);
    assert.equal(await summary.locator('small').textContent(), '1');
    assert.equal(await inactive.isVisible(), false);
    await page.waitForFunction(() => getComputedStyle(document.querySelector('.brew-contribution-cell.paid')).backgroundColor === 'rgb(158, 255, 169)');
    const palette = await page.locator('.brew-tracker-panel').evaluate((panel) => {
      return ['paid', 'partial', 'overdue'].map((status) => {
        const cell = panel.querySelector(`.brew-contribution-cell.${status}`);
        const legend = panel.querySelector(`.brew-tracker-legend .${status}`);
        return [getComputedStyle(cell).backgroundColor, getComputedStyle(legend, '::before').backgroundColor,
          getComputedStyle(cell).color, getComputedStyle(cell.querySelector('small')).opacity];
      });
    });
    assert.deepEqual(palette, [
      ['rgb(158, 255, 169)', 'rgb(158, 255, 169)', 'rgb(23, 53, 74)', '1'],
      ['rgb(255, 246, 148)', 'rgb(255, 246, 148)', 'rgb(23, 53, 74)', '1'],
      ['rgb(255, 198, 194)', 'rgb(255, 198, 194)', 'rgb(23, 53, 74)', '1'],
    ]);
    await summary.press('Enter');
    assert.equal(await inactive.isVisible(), true);
    assert.deepEqual(await inactive.locator('.brew-tracker-person strong').allTextContents(), ['Former Member']);
    assert.deepEqual(await inactive.locator('.brew-tracker-month strong').allTextContents(), await active.locator('.brew-tracker-month strong').allTextContents());
    if (width === 1440) await page.locator('.brew-tracker-panel').screenshot({ path: path('tracker-desktop.png') });
    if (width === 390) await page.locator('.brew-tracker-panel').screenshot({ path: path('tracker-phone.png') });
    if (width < 768) {
      assert.equal(await inactive.evaluate((region) => region.clientWidth < region.scrollWidth), true);
      assert.equal(await inactive.evaluate((region) => {
        region.scrollLeft = 200;
        const sticky = region.querySelector('.brew-tracker-person');
        return Math.abs(sticky.getBoundingClientRect().left - region.getBoundingClientRect().left) < 1;
      }), true);
      await inactive.evaluate((region) => { region.scrollLeft = 0; });
    }
    const historical = inactive.locator('[data-brew-contribution][data-status="paid"]').first();
    await historical.click();
    const dialog = page.locator('[data-brew-contribution-dialog]');
    assert.equal(await dialog.isVisible(), true);
    assert.equal(await dialog.locator('[name="member_id"]').inputValue(), '2');
    assert.equal(await dialog.locator('[name="period"]').inputValue(), '2026-08');
    assert.equal(await dialog.locator('[name="notes"]').inputValue(), 'Original record');
    await dialog.getByRole('button', { name: 'Close', exact: true }).click();
    await inactive.locator('[data-brew-edit-member="2"]').click();
    const memberDialog = page.locator('[data-brew-member-dialog]');
    assert.equal(await memberDialog.locator('[name="active"]').isChecked(), false);
    await memberDialog.getByRole('button', { name: 'Close', exact: true }).click();
    mode = 'archived';
    await page.evaluate(() => window.ERCHubLive.refresh());
    assert.equal(await details.evaluate((node) => node.open), true);
    assert.equal(await summary.locator('small').textContent(), '2');
    assert.deepEqual(await active.locator('.brew-tracker-person strong').allTextContents(), ['Active Person']);
    assert.deepEqual(await inactive.locator('.brew-tracker-person strong').allTextContents(), ['Former Member', 'Current Volunteer']);
    await page.waitForFunction(() => getComputedStyle(document.querySelector('.brew-tracker-inactive .brew-contribution-cell.partial')).backgroundColor === 'rgb(238, 200, 51)');
    assert.deepEqual(errors, []);
    console.log(`Groups, history controls, Countries colours, and live refresh passed at ${width}px.`);
    await page.close();
  }
  for (const mode of ['readonly', 'empty', 'active-only']) {
    const page = await browser.newPage();
    await page.setContent(fixtures.get(mode));
    if (mode === 'readonly') {
      assert.equal(await page.locator('button.brew-contribution-cell').count(), 0);
      assert.equal(await page.locator('.brew-contribution-cell').count(), 18);
    } else if (mode === 'empty') {
      assert.equal(await page.getByText('No active members.').isVisible(), true);
      assert.equal(await page.locator('.brew-tracker-inactive summary small').textContent(), '3');
    } else {
      assert.equal(await page.locator('.brew-tracker-inactive').count(), 0);
      assert.equal(await page.locator('.brew-tracker-person').count(), 3);
    }
    await page.close();
  }
} finally {
  await browser.close();
}
