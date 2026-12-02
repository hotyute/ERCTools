import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const fixtureFor = layout => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', ['tests/test_rota_position_accounts.php'], {
  cwd: root, encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout },
}));

async function checkFlags(cell, expected) {
  const badges = cell.locator('.cell-flags > .cell-flag:visible');
  const values = await badges.evaluateAll(nodes => nodes.map(node => {
    const box = node.getBoundingClientRect();
    const cell = node.closest('.shift-cell').getBoundingClientRect();
    const range = document.createRange();
    range.selectNodeContents(node);
    const text = range.getBoundingClientRect();
    return { label: node.textContent, left: box.left - cell.left, right: box.right - cell.left, cellWidth: cell.width,
      textFits: text.left >= box.left && text.right <= box.right, confirmation: node.classList.contains('confirmed-flag') };
  }));
  assert.deepEqual(values.map(value => value.label), expected, JSON.stringify(values));
  values.forEach((badge, index) => {
    assert.ok(badge.left >= -0.1 && badge.right <= badge.cellWidth + 0.1, `Badge crossed a cell edge: ${JSON.stringify(badge)}`);
    assert.ok(badge.confirmation || badge.textFits, `Badge cut off its label: ${JSON.stringify(badge)}`);
    if (index) assert.ok(badge.left >= values[index - 1].right - 0.1, 'Visible badges overlap.');
  });
}

try {
  for (const [layout, deviceScaleFactor] of [['classic', 1], ['sticky', 1.25]]) {
    const { html, data } = fixtureFor(layout);
    const [first, second, third, fourth] = data.days.map(({ date }) => date);
    const entry = { ...Object.values(data.entries).find(entry => entry.staff_id === 101), display_code: 'D/SS', note: 'Shift note',
      confirmed: true, shift_swap: true, pattern_changed: true, pending_confirmation: false, extra_duty: false };
    data.entries[`101:${first}`] = { ...entry, shift_date: first };
    data.entries[`101:${second}`] = { ...entry, shift_date: second, pending_confirmation: true, extra_duty: true };
    data.entries[`101:${third}`] = { ...entry, shift_date: third, confirmed: false, pattern_changed: false };
    data.entries[`101:${fourth}`] = { ...entry, shift_date: fourth, confirmed: false, extra_duty: true, pending_confirmation: true };

    const page = await browser.newPage({ viewport: { width: 1440, height: 920 }, deviceScaleFactor, hasTouch: true, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://rota-responsive-badges.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: `<!doctype html>${html}` }));
    await page.goto('https://rota-responsive-badges.test/rota');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '0';
      document.body.dataset.sessionIdleMinutes = '0';
      localStorage.setItem('erc-hub-rota-view', 'month');
      localStorage.setItem('erc-hub-rota-fit-month', 'false');
      window.EventSource = class { addEventListener() {} close() {} };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(data => {
      window.ERCHub.api = async path => {
        if (path.startsWith('/api/rota/month?')) return { data };
        if (path.startsWith('/api/rota/revision?')) return { revision: data.revision };
        throw new Error(`Unexpected rota request: ${path}`);
      };
    }, data);
    for (const name of ['rota-personal-colours.js', 'rota.js']) await page.addScriptTag({ path: resolve(root, 'public/assets', name) });
    const cell = date => page.locator(`.rota-cell-button[data-cell-key="101:${date}"]`);
    const primary = cell(first);
    const waitForLayout = async (target, mode) => {
      await target.locator(`.cell-flags[data-flag-layout="${mode}"]`).waitFor({ timeout: 3000 });
    };
    await waitForLayout(primary, 'separate');
    await checkFlags(primary, ['✓', 'SS', 'CS']);
    await checkFlags(cell(third), ['SS']);

    const fitButton = page.locator('[data-fit-month]');
    const fitWidth = Math.ceil((190 + 70 * data.days.length) * 50 / 70 + 72);
    await page.setViewportSize({ width: fitWidth, height: 920 });
    await fitButton.click();
    await waitForLayout(primary, 'combined');
    await checkFlags(primary, ['✓', 'SS·CS']);
    await primary.hover();
    const hoverFlags = page.locator('[data-hover-card] dl dd');
    await hoverFlags.first().waitFor();
    assert.deepEqual(await hoverFlags.allTextContents(), ['Confirmed', 'Shift swap', 'Pattern changed']);

    await page.setViewportSize({ width: 390, height: 920 });
    await waitForLayout(primary, 'count');
    await checkFlags(primary, ['✓', '+2']);
    await checkFlags(cell(second), ['✓', '+4']);
    await checkFlags(cell(third), ['SS']);
    await checkFlags(cell(fourth), ['+4']);
    assert.match(await primary.getAttribute('aria-label'), /Confirmed, Shift swap, Pattern changed/);
    await primary.tap();
    const dialog = page.locator('[data-entry-dialog]');
    await dialog.waitFor();
    assert.ok(await dialog.getByRole('checkbox', { name: /Shift swap/ }).isChecked());
    assert.ok(await dialog.getByRole('checkbox', { name: /Pattern changed/ }).isChecked());
    await page.keyboard.press('Escape');

    await fitButton.click();
    await page.evaluate(() => {
      const rota = document.querySelector('#rotaApp');
      rota.style.setProperty('--rota-badge-confirmed-standard', '28px');
      rota.style.setProperty('--rota-badge-shift-flags-standard', '28px');
      window.dispatchEvent(new Event('resize'));
    });
    await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
    await checkFlags(primary, ['✓', '+2']);
    await page.evaluate(() => {
      const rota = document.querySelector('#rotaApp');
      rota.style.removeProperty('--rota-badge-confirmed-standard');
      rota.style.removeProperty('--rota-badge-shift-flags-standard');
    });
    await page.setViewportSize({ width: 1440, height: 920 });
    await waitForLayout(primary, 'separate');
    await checkFlags(primary, ['✓', 'SS', 'CS']);
    assert.deepEqual(errors, []);
    console.log(`${layout} at ${deviceScaleFactor}x: separate, combined and count layouts, resize and shift details passed.`);
    await page.close();
  }
} finally { await browser.close(); }
