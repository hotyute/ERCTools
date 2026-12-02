import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if (!process.env.ERC_UI_LIVE_USER || !process.env.ERC_UI_LIVE_PASSWORD) throw new Error('Supply sign-in details through environment variables.');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
const page = await context.newPage(), errors = [], writes = [];
page.on('pageerror', error => errors.push(error.message));
await context.route('**/api/**', route => {
  if (!['GET', 'HEAD'].includes(route.request().method()) && new URL(route.request().url()).pathname !== '/api/session/activity') {
    writes.push(new URL(route.request().url()).pathname); return route.abort();
  }
  return route.continue();
});
try {
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click();
  await page.waitForURL(url => !url.pathname.endsWith('/login'));
  for (const width of [1440, 390, 320]) {
    await page.setViewportSize({ width, height: 1000 });
    await page.goto('https://erchub.co.uk/admin/training');
    const root = page.locator('[data-training-root][data-mode=admin]');
    await root.waitFor();
    const data = await page.locator('#training-initial-data').evaluate(node => JSON.parse(node.textContent));
    assert.equal(Array.isArray(data.archived_staff), true);
    assert.equal(Array.isArray(data.archived_assignments), true);
    assert.equal(data.staff.every(person => !person.archived_at), true);
    assert.equal(data.archived_staff.every(person => Boolean(person.archived_at)), true);
    await root.locator('[data-training-tab=unlinked]').click();
    const select = root.locator('[data-training-staff-view]');
    assert.deepEqual(await select.locator('option').allTextContents(), ['Active Trainees', 'Archived Trainees']);
    assert.equal(await root.locator('[data-training-staff-row]').count(), data.staff.length);
    assert.equal(await root.locator('[data-state=archive]').count(), data.staff.length);
    for (const person of data.staff.filter(person => person.user_id && !person.account_active)) {
      assert.match(await root.locator(`[data-training-staff-row="${person.id}"] .staff-roster-identity small`).textContent(), /inactive/);
    }
    await select.selectOption('archived');
    assert.equal(await root.locator('[data-training-staff-row]').count(), data.archived_staff.length);
    assert.equal(await root.locator('[data-state=restore]').count(), data.archived_staff.length);
    assert.equal(await root.locator('[data-training-staff-new]').isVisible(), false);
    assert.equal(await root.locator('[data-training-staff-edit], [data-training-staff-delete], [data-training-staff-link]').count(), 0);
    assert.equal(await root.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true, `Archived layout overflow at ${width}px.`);
    await select.selectOption('active');
    assert.equal(await root.locator('[data-training-staff-new]').isVisible(), true);
    assert.equal(await root.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true, `Active layout overflow at ${width}px.`);
  }
  assert.deepEqual(errors, []); assert.deepEqual(writes, []);
  console.log('Live Trainees: active/archive views, inactive-linked account actions, read-only archive and desktop/mobile layouts passed. No trainees changed.');
} finally { await context.close(); await browser.close(); }
