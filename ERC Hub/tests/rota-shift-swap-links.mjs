import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', ['tests/test_rota_shift_swap_links.php'], {
  cwd: root, encoding: 'utf8', env: { ...process.env, ERC_ROTA_SWAP_LINK_FIXTURE: '1' },
}));
const { source, target, sourceMonth, targetMonth, pages, monthData, day, night, doDate, do: owed } = fixture;
const dayKey = `${day.staff_id}:${source}`;
const nightKey = `${night.staff_id}:${target}`;
const owedKey = `${owed.staff_id}:${doDate}`;
const origin = 'https://rota-swap-links.test';
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const scripts = ['app.js', 'rota-personal-colours.js', 'rota.js'];
const partner = (entry, displayName) => ({
  id: entry.id, staff_id: entry.staff_id, shift_date: entry.shift_date,
  display_code: entry.display_code, display_name: displayName,
});

async function newPage(width, access, months, writes) {
  const page = await browser.newPage({ viewport: { width, height: 950 }, reducedMotion: 'reduce' });
  page.on('pageerror', error => errors.push(error.message));
  await page.addInitScript(() => {
    localStorage.setItem('erc-hub-rota-view', 'month');
    window.EventSource = class { addEventListener() {} close() {} };
  });
  await page.route(`${origin}/**`, async route => {
    const url = new URL(route.request().url());
    const month = url.searchParams.get('month') || sourceMonth;
    if (url.pathname === '/rota') {
      const html = `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="stylesheet" href="/assets/app.css">${scripts.map(file => `<script src="/assets/${file}" defer></script>`).join('')}
        </head><body data-notifications-live="0" data-session-idle-minutes="0">${pages[month][access]}</body></html>`;
      return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
    }
    const file = url.pathname.split('/').at(-1);
    if (url.pathname.startsWith('/assets/') && (file === 'app.css' || scripts.includes(file))) {
      return route.fulfill({ path: resolve(root, 'public/assets', file) });
    }
    if (url.pathname === '/api/rota/month') return route.fulfill({ json: { ok: true, data: months[month] } });
    if (url.pathname === '/api/rota/shift-swap-options') {
      const date = url.searchParams.get('date');
      const data = months[date.slice(0, 7)];
      const shifts = Object.values(data.entries).filter(entry => entry.shift_date === date && ['day', 'night'].includes(entry.rota_effect))
        .map(entry => ({ ...partner(entry, data.staff.find(person => person.id === entry.staff_id).display_name),
          type_code: entry.type_code, linked_entry_id: entry.swap_link?.id ?? null }));
      return route.fulfill({ json: { ok: true, shifts } });
    }
    if (url.pathname === '/api/rota/cell') {
      const payload = route.request().postDataJSON();
      writes.push(payload);
      const first = months[sourceMonth].entries[dayKey];
      const second = months[targetMonth].entries[nightKey];
      const current = months[payload.date.slice(0, 7)].entries[`${payload.staff_id}:${payload.date}`];
      Object.assign(current, payload);
      if (payload.swap_link_id === null) {
        delete first.swap_link;
        delete second.swap_link;
      } else if (payload.swap_link_id === night.id) {
        first.swap_link = partner(second, 'Shift cover');
        second.swap_link = partner(first, 'Weekend worker');
        second.shift_swap = true;
      }
      if (payload.do_link_id === null) {
        delete current.do_link;
        delete second.linked_dos;
      } else if (payload.do_link_id === night.id) {
        current.do_link = partner(second, 'Shift cover');
        second.linked_dos = [partner(current, 'Weekend worker')];
      }
      return route.fulfill({ json: { ok: true, cell: current } });
    }
    if (url.pathname === '/api/rota/days-owed' || (url.pathname.startsWith('/api/rota/') && url.pathname.endsWith('-hours'))) {
      return route.fulfill({ json: { ok: true, data: { options: [], minutes: 0, can_set: false } } });
    }
    return route.fulfill({ json: { ok: true, revision: 0, staff: [] } });
  });
  return page;
}

async function assertCompact(panel) {
  await panel.waitFor();
  assert.ok((await panel.boundingBox()).height <= 32, 'The saved or empty link must fit a single compact row.');
  assert.ok(await panel.evaluate(element => element.scrollWidth <= element.clientWidth + 1));
  assert.equal(await panel.locator('[data-shift-link-editor]').isVisible(), false);
}

try {
  for (const width of [1440, 320]) {
    const months = structuredClone(monthData);
    const writes = [];
    const page = await newPage(width, 'editor', months, writes);
    await page.goto(`${origin}/rota?month=${sourceMonth}`);
    await page.locator(`button[data-cell-key="${dayKey}"]`).dispatchEvent('dblclick');
    const dialog = page.locator('[data-entry-dialog]');
    const panel = dialog.locator('#rota-swap-link');
    await dialog.waitFor({ state: 'visible' });
    assert.equal(await panel.isVisible(), false);
    await dialog.locator('label.switch-card').filter({ hasText: 'Shift swap' }).click();
    await assertCompact(panel);
    const swapToggle = panel.getByRole('button', { name: 'Link shift', exact: true });
    assert.equal(await swapToggle.getAttribute('aria-expanded'), 'false');
    await swapToggle.press('Space');
    const date = panel.getByLabel('Swap date');
    const shifts = panel.getByLabel('Shift to link');
    assert.equal(await date.inputValue(), source);
    await shifts.getByText('No other working shifts').waitFor({ state: 'attached' });
    assert.equal(await shifts.isDisabled(), true);
    await date.fill(target);
    await shifts.locator(`option[value="${night.id}"]`).waitFor({ state: 'attached' });
    await shifts.selectOption(String(night.id));
    assert.match(await panel.getByRole('status').innerText(), /Will link to Shift cover/);
    assert.equal(await panel.evaluate(element => element.scrollWidth <= element.clientWidth + 1), true);
    await panel.getByRole('button', { name: 'Edit link', exact: true }).click();
    await assertCompact(panel);
    assert.match(await panel.locator('[data-shift-link-preview]').textContent(), /Shift cover.*On save/);
    await dialog.getByRole('button', { name: 'Save shift', exact: true }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(writes.at(-1).swap_link_id, night.id);

    await page.locator(`button[data-cell-key="${dayKey}"]`).dispatchEvent('dblclick');
    const link = panel.getByRole('link', { name: /Open linked shift for Shift cover/ });
    await link.click();
    await page.waitForURL((url) => url.searchParams.get('month') === targetMonth);
    await dialog.waitFor({ state: 'visible', timeout: 4000 }).catch(async (error) => {
      const cell = await page.locator(`button[data-cell-key="${nightKey}"]`).count();
      throw new Error(`Linked shift did not open (matching cells: ${cell}; browser errors: ${errors.join(', ')}).`, { cause: error });
    });
    assert.match(await dialog.locator('[data-entry-subtitle]').innerText(), /Shift cover ·/);
    await panel.getByRole('link', { name: /Open linked shift for Weekend worker/ }).waitFor();
    await assertCompact(panel);
    assert.equal(new URL(page.url()).searchParams.get('month'), targetMonth);

    const reader = await newPage(width, 'reader', months, []);
    await reader.goto(`${origin}/rota?month=${targetMonth}`);
    await reader.locator(`button[data-cell-key="${nightKey}"]`).dispatchEvent('dblclick');
    await reader.getByRole('link', { name: /Open linked shift for Weekend worker/ }).waitFor();
    assert.equal(await reader.getByLabel('Shift to link').count(), 0);
    await reader.close();

    await panel.getByRole('button', { name: 'Edit link', exact: true }).click();
    await panel.getByRole('button', { name: 'Unlink' }).click();
    assert.match(await panel.getByRole('status').innerText(), /removed when saved/);
    await dialog.getByRole('button', { name: 'Save shift', exact: true }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(writes.at(-1).swap_link_id, null);
    assert.equal(writes.at(-1).previous_swap_link_id, day.id);

    await page.goto(`${origin}/rota?month=${sourceMonth}`);
    await page.locator(`button[data-cell-key="${owedKey}"]`).dispatchEvent('dblclick');
    const owedPanel = dialog.locator('#rota-do-link');
    await assertCompact(owedPanel);
    assert.equal(await panel.isVisible(), false);
    await owedPanel.getByRole('button', { name: 'Link shift', exact: true }).click();
    assert.equal(await owedPanel.getByLabel('Shift date').inputValue(), doDate);
    await owedPanel.getByLabel('Shift date').fill(target);
    const owedTarget = owedPanel.getByLabel('Shift to link');
    await owedTarget.locator(`option[value="${night.id}"]`).waitFor({ state: 'attached' });
    await owedTarget.selectOption(String(night.id));
    assert.match(await owedPanel.getByRole('status').innerText(), /Will link to Shift cover/);
    assert.ok(await owedPanel.evaluate(element => element.scrollWidth <= element.clientWidth + 1));
    await owedPanel.getByRole('button', { name: 'Edit link', exact: true }).click();
    await assertCompact(owedPanel);
    await dialog.getByRole('button', { name: 'Save shift', exact: true }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(writes.at(-1).do_link_id, night.id);

    await page.locator(`button[data-cell-key="${owedKey}"]`).dispatchEvent('dblclick');
    await owedPanel.getByRole('link', { name: /Open linked shift for Shift cover/ }).click();
    await page.waitForURL((url) => url.searchParams.get('do_entry') === String(night.id));
    const backlinks = dialog.locator('[data-rota-linked-dos]');
    await assertCompact(backlinks);
    await backlinks.getByRole('link', { name: /Open linked DO for Weekend worker/ }).click();
    await page.waitForURL((url) => url.searchParams.get('do_entry') === String(owed.id));
    await owedPanel.getByRole('link', { name: /Open linked shift for Shift cover/ }).waitFor();
    await assertCompact(owedPanel);

    const readOnly = await newPage(width, 'reader', months, []);
    await readOnly.goto(`${origin}/rota?month=${sourceMonth}`);
    await readOnly.locator(`button[data-cell-key="${owedKey}"]`).dispatchEvent('dblclick');
    await readOnly.locator('#rota-do-link').getByRole('link', { name: /Open linked shift for Shift cover/ }).waitFor();
    assert.equal(await readOnly.getByLabel('Shift to link').count(), 0);
    await readOnly.close();

    await owedPanel.getByRole('button', { name: 'Edit link', exact: true }).click();
    await owedPanel.getByRole('button', { name: 'Unlink' }).click();
    await dialog.getByRole('button', { name: 'Save shift', exact: true }).click();
    await dialog.waitFor({ state: 'hidden' });
    assert.equal(writes.at(-1).do_link_id, null);
    assert.equal(writes.at(-1).previous_do_link_id, night.id);
    await page.close();
  }
  assert.deepEqual(errors, []);
  console.log('Compact Rota swap and DO rows passed on desktop and mobile: expanded controls, save while collapsed, cross-month navigation and unlink.');
} finally {
  await browser.close();
}
