import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [
  resolve(root, 'tests/test_leave_next_year.php'), '--fixture',
], { encoding: 'utf8' }));
const origin = 'http://fixture.test';
const wrap = (html) => `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head><body data-notifications-live="0" data-session-idle-minutes="0">${html}</body></html>`;
const browser = await chromium.launch({
  headless: true,
  executablePath: process.env.ERC_TEST_BROWSER || 'C:/Program Files/Google/Chrome/Application/chrome.exe',
});
try {
  for (const width of [1440, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: 'reduce' });
    page.setDefaultTimeout(12000);
    const errors = [];
    const submissions = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route(`${origin}/**`, async (route) => {
      const request = route.request();
      const { pathname } = new URL(request.url());
      if (pathname === '/api/leave/preview') {
        const booked = request.postDataJSON().bank_holiday_dates?.length;
        await route.fulfill({ json: { ok: true, data: booked ? fixture.checkedPreview : fixture.browserPreview } });
      } else if (request.method() === 'POST' && pathname.startsWith('/api/')) {
        submissions.push({ path: pathname, data: request.postDataJSON() });
        await route.fulfill({ json: { ok: true, request: fixture.request } });
      } else if (pathname === '/leave' || pathname === '/admin') {
        const html = pathname === '/leave' ? fixture.personalHtml : fixture.adminHtml;
        await route.fulfill({ contentType: 'text/html; charset=utf-8', body: wrap(html) });
      } else {
        await route.fulfill({ status: 404, body: '' });
      }
    });
    const load = async (module) => {
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      for (const file of ['app.js', module]) await page.addScriptTag({ path: resolve(root, 'public/assets', file) });
    };
    const split = `4 days from ${fixture.year} and 2 days from ${fixture.next}.`;
    const fits = (node) => node.scrollWidth <= node.clientWidth + 1;
    const checkFooterAlignment = async (dialog, expectedCount = null) => {
      const buttons = await dialog.locator('.dialog-foot > button:visible').evaluateAll((nodes) => nodes.map((button) => {
        const bounds = button.getBoundingClientRect();
        const label = document.createRange();
        label.selectNodeContents(button);
        const text = label.getBoundingClientRect();
        return { name: button.textContent.trim(), centre: bounds.y + bounds.height / 2, textCentre: text.y + text.height / 2 };
      }));
      if (expectedCount !== null) assert.equal(buttons.length, expectedCount);
      assert.ok(buttons.length > 0);
      for (const button of buttons) {
        assert.ok(Math.abs(button.centre - buttons[0].centre) <= 1, `${width}px: ${button.name} is on a different row.`);
        assert.ok(Math.abs(button.centre - button.textCentre) <= 2, `${width}px: ${button.name} label is off centre.`);
      }
    };

    await page.goto(`${origin}/leave`);
    await load('leave.js');
    await page.locator('[data-open-leave-request]').click();
    const form = page.locator('[data-leave-dialog]');
    await checkFooterAlignment(form);
    await form.getByLabel('First day').fill(fixture.dates.start_date);
    await form.getByLabel('Last day').fill(fixture.dates.end_date);
    const send = form.getByRole('button', { name: 'Send request' });
    const holiday = page.locator('[data-bank-holiday-dialog]');
    const advance = page.locator('[data-leave-advance-dialog]');
    const confirm = advance.getByRole('button', { name: 'Continue request' });
    const showAdvance = async () => {
      await send.click();
      await holiday.getByRole('button', { name: 'Continue request' }).waitFor();
      await checkFooterAlignment(holiday, 2);
      await holiday.getByRole('button', { name: 'Continue request' }).click();
      await advance.getByText(split, { exact: true }).waitFor();
      await checkFooterAlignment(advance, 2);
      assert.ok(await advance.locator('.dialog-body').evaluate(fits));
      assert.equal(await confirm.isDisabled(), true);
    };
    await showAdvance();
    await advance.getByRole('button', { name: 'Back to dates', exact: true }).last().click();
    assert.equal(await advance.isVisible(), false);
    assert.equal(submissions.length, 0);
    await showAdvance();
    await advance.getByRole('radio', { name: `Use ${fixture.next} for the extra 2 days` }).check();
    await confirm.click();
    await form.waitFor({ state: 'hidden' });
    assert.equal(submissions[0].path, '/api/leave');
    assert.equal(submissions[0].data.use_next_year, true);
    assert.equal(submissions[0].data.allocation_token, fixture.checkedPreview.allocation.token);
    assert.equal(submissions[0].data.bank_holiday_dates.length, 1);

    await page.goto(`${origin}/admin?tab=leave`);
    await load('admin.js');
    assert.deepEqual(await page.locator('.leave-review-section.pending .leave-review-month > h5').allTextContents(), [
      `May ${fixture.year}`, `June ${fixture.next}`,
    ], 'Group active requests by the month their leave starts.');
    const card = page.locator(`[data-leave-review-id="${fixture.request.id}"]`);
    assert.ok(await card.evaluate(fits), `${width}px: the compact review card must fit on screen.`);
    assert.ok(await card.locator('.leave-rota-preview.admin-preview[open] .leave-rota-preview-day').first().isVisible());
    await card.getByRole('button', { name: 'Approve', exact: true }).click();
    const review = page.locator('[data-leave-review-dialog]');
    await review.getByText(split, { exact: true }).waitFor();
    await checkFooterAlignment(review);
    const reviewApprove = review.getByRole('button', { name: 'Approve & update rota' });
    const acknowledgement = review.getByRole('checkbox', { name: 'Confirm this allocation' });
    await reviewApprove.click();
    assert.equal(submissions.length, 1);
    assert.equal(await acknowledgement.evaluate((node) => node.validity.valueMissing), true);
    assert.ok(await review.locator('.dialog-body').evaluate(fits));
    await acknowledgement.check();
    await Promise.all([page.waitForResponse(`**/api/admin/leave/${fixture.request.id}/review`), reviewApprove.click()]);
    assert.equal(submissions[1].data.advance_token, fixture.request.advance_token);
    assert.deepEqual(errors, []);
    console.log(`Employee opt-in and approver confirmation passed at ${width}px.`);
    await page.close();
  }
} finally {
  await browser.close();
}
