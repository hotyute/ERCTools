import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if (!process.env.ERC_IT_LIVE_USER || !process.env.ERC_IT_LIVE_PASSWORD) throw new Error('Supply sign-in details through environment variables.');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const context = await browser.newContext({ viewport: { width: 1440, height: 1000 }, reducedMotion: 'reduce' });
const page = await context.newPage(), errors = [], writes = [];
page.on('pageerror', error => errors.push(error.message));
await context.route('**/api/**', route => {
  const request = route.request(), path = new URL(request.url()).pathname;
  if (!['GET', 'HEAD'].includes(request.method()) && path !== '/api/session/activity') {
    writes.push(path); return route.abort();
  }
  return route.continue();
});
try {
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_IT_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_IT_LIVE_PASSWORD);
  await page.locator('.login-submit').click(); await page.waitForURL(url => !url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/tools/it-faults');
  const response = await context.request.get('https://erchub.co.uk/api/it-faults');
  assert.equal(response.status(), 200);
  const data = (await response.json()).data;
  assert.equal(data.can_manage, true);
  const actorId = await page.evaluate(() => Number(document.body.dataset.userId));
  const selected = data.faults.find(fault => fault.reporter_user_id !== actorId) || data.faults[0];
  assert.ok(selected, 'An existing IT entry is required for this read-only UI check.');
  for (const width of [1440, 390, 320]) {
    await page.setViewportSize({ width, height: 1000 });
    await page.locator(`[data-fault-row][data-fault-id="${selected.id}"]`).click();
    const detail = page.locator('[data-fault-detail-dialog]');
    await detail.locator('[data-edit-fault]').click();
    const editor = page.locator('[data-fault-report-dialog]'), form = editor.locator('form');
    assert.equal(await editor.locator('h2').textContent(), 'Edit IT Entry');
    assert.equal(await form.locator('[name=title]').inputValue(), selected.title);
    assert.equal(await form.locator('[name=description]').inputValue(), selected.description);
    const podPicker = form.locator('[data-fault-pods]');
    const availablePods = await podPicker.locator('[data-fault-pod]').evaluateAll(inputs => inputs.map(input => input.value));
    const recordedPods = selected.asset_name ? selected.asset_name.split(',').map(name => name.trim()) : [];
    const legacyAsset = recordedPods.some(name => !availablePods.includes(name));
    assert.deepEqual(await podPicker.locator('[data-fault-pod]:checked').evaluateAll(inputs => inputs.map(input => input.value)),
      legacyAsset ? [] : availablePods.filter(name => recordedPods.includes(name)));
    if (legacyAsset) assert.ok((await podPicker.locator('[data-fault-pod-help]').textContent()).includes(selected.asset_name));
    assert.equal(await editor.locator('[data-dialog-close]').last().isVisible(), true, `${width}: Cancel must be visible.`);
    assert.equal(await form.locator('[type=submit]').isVisible(), true);
    assert.equal(await editor.evaluate(node => { const r = node.getBoundingClientRect(); return r.left >= 0 && r.right <= innerWidth && r.top >= 0 && r.bottom <= innerHeight; }), true, `${width}: live editor escapes viewport.`);
    assert.equal(await editor.evaluate(node => node.scrollWidth <= node.clientWidth + 1), true);
    await form.locator('[name=title]').fill('Unsubmitted Edit Preview');
    await editor.locator('[data-dialog-close]').last().click();
    assert.equal(await detail.isVisible(), true);
    await detail.locator('[data-edit-fault]').click();
    assert.equal(await form.locator('[name=title]').inputValue(), selected.title, 'Cancelled changes must not affect the saved entry.');
    await editor.locator('[data-dialog-close]').last().click();
    await detail.locator('[data-dialog-close]').click();
  }
  assert.deepEqual(errors, []); assert.deepEqual(writes, []);
  console.log('Live IT Log: manager edit controls on an existing entry, populated shared form, cancel, retained details and desktop/mobile layout passed. No entries or notifications changed.');
} finally { await context.close(); await browser.close(); }
