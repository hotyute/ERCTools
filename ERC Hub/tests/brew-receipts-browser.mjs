import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/brew-receipts-fixture.php'), 'ledger'], { encoding: 'utf8' });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, reducedMotion] of [[1440, 'no-preference'], [390, 'no-preference'], [390, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://erc.test/**', (route) => route.fulfill({ contentType: 'text/html', body: markup }));
    await page.goto('https://erc.test/tools/brew-fund?tab=ledger');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      window.__receiptAnimations = [];
      window.__receiptCalls = [];
      window.__receiptSaves = [];
      window.__receiptToasts = [];
      window.__receiptPending = {};
      window.__receiptFailCheck = false;
      window.__receiptFailSave = false;
      window.__recoveryAdapter = null;
      const animate = Element.prototype.animate;
      Element.prototype.animate = function (...args) {
        if (this.matches('[data-brew-receipt-manual]')) window.__receiptAnimations.push(args);
        return animate.apply(this, args);
      };
      window.ERCHubRecovery = { dialogOpened: () => {}, scheduleCapture: () => {}, register: (_key, adapter) => { window.__recoveryAdapter = adapter; } };
      window.ERCHubLive = { refresh: () => {} };
      window.ERCHub = { ...window.ERCHub,
        api: async (path, options) => {
          if (path.startsWith('/api/brew-fund/receipt-number?')) {
            const query = new URL(path, location.origin).searchParams;
            const reference = query.get('reference');
            window.__receiptCalls.push({ reference, entryId: query.get('entry_id') });
            if (reference.startsWith('delayed')) return new Promise((resolve) => { window.__receiptPending[reference] = resolve; });
            if (window.__receiptFailCheck) throw new Error('Network unavailable');
            const key = reference.replace(/^#\s*/, '').replace(/^0+/, '').toLowerCase();
            return { data: { next_receipt_reference: '043', available: !['40', '41'].includes(key) || (key === '41' && query.get('entry_id') === '10') } };
          }
          if (path.startsWith('/api/brew-fund/entries') && options?.method === 'POST') {
            if (window.__receiptFailSave) throw new Error('Receipt #040 already exists.');
            window.__receiptSaves.push({ path, body: options.body });
            return { entry: { receipt_reference: options.body.receipt_mode === 'automatic' ? '044' : options.body.receipt_reference } };
          }
          throw new Error(`Unexpected API call ${path}`);
        },
        toast: (...args) => window.__receiptToasts.push(args),
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/brew-fund.js') });
    const dialog = page.locator('[data-brew-entry-dialog]');
    const editor = dialog.locator('[data-brew-receipt-editor]');
    const summary = editor.locator(':scope > summary');
    const input = editor.locator('[name="receipt_reference"]');
    const feedback = editor.locator('[data-brew-receipt-feedback]');
    await page.locator('[data-brew-add-entry]').click();
    assert.equal(await editor.evaluate((node) => node.open), false);
    assert.equal(await input.isEnabled(), false, 'Automatic mode must not expose an editable receipt field.');
    assert.equal(await editor.locator('[data-brew-receipt-preview]').textContent(), 'Not needed', 'Cash-only entries should not consume receipt numbers.');
    await dialog.locator('[data-brew-scenario="tin_purchase"]').click();
    await dialog.locator('[data-brew-item-name]').fill('Coffee');
    await dialog.locator('[data-brew-item-price]').fill('3.00');
    assert.equal(await editor.locator('[data-brew-receipt-preview]').textContent(), '#043');
    assert.equal(await editor.locator('[data-brew-receipt-mode]').textContent(), 'Automatic');
    await summary.press('Enter');
    await page.waitForFunction(() => !document.querySelector('[data-brew-receipt-manual]').getAnimations().length);
    assert.equal(await input.isEnabled(), true);
    assert.equal(await input.evaluate((node) => node === document.activeElement), true, 'Opening the animated manual editor must focus the number field.');
    assert.equal(await input.inputValue(), '043');
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('available.'));
    await input.fill('00040');
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('already exists'));
    assert.equal(await input.evaluate((node) => node.validity.customError), true);
    await dialog.locator('[data-brew-entry-submit]').click();
    assert.equal(await page.evaluate(() => window.__receiptSaves.length), 0, 'An invalid manual duplicate must not submit.');
    await input.fill('050');
    assert.equal(await input.evaluate((node) => node.validity.customError), false, 'Typing a replacement must clear the previous duplicate error immediately.');
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('available.'));
    assert.equal(await editor.evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true, 'The manual control must fit its column on mobile.');
    assert.equal(await summary.evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true, 'The header must not overflow on mobile.');
    const savedDraft = await page.evaluate(() => window.__recoveryAdapter.capture());
    assert.equal(savedDraft.manualReceipt, true, 'Session recovery must preserve the manual override mode.');
    await dialog.locator('[data-brew-entry-submit]').click();
    await page.waitForFunction(() => !document.querySelector('[data-brew-entry-dialog]').open);
    const manualSave = (await page.evaluate(() => window.__receiptSaves))[0];
    assert.equal(manualSave.body.receipt_mode, 'manual');
    assert.equal(manualSave.body.receipt_reference, '050');

    await page.locator('[data-brew-add-entry]').click();
    await dialog.locator('[data-brew-scenario="tin_purchase"]').click();
    await dialog.locator('[data-brew-item-name]').fill('Tea');
    await dialog.locator('[data-brew-item-price]').fill('1.00');
    await summary.click();
    await input.fill('00040');
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('already exists'));
    await summary.click();
    await page.waitForFunction(() => !document.querySelector('[data-brew-receipt-editor]').open);
    assert.equal(await input.evaluate((node) => node.validity.customError), false, 'Returning to automatic mode must clear manual validation.');
    assert.equal(await input.isEnabled(), false);
    assert.equal(await editor.locator('[data-brew-receipt-preview]').textContent(), '#043');
    await dialog.locator('[data-brew-entry-submit]').click();
    await page.waitForFunction(() => !document.querySelector('[data-brew-entry-dialog]').open);
    const automaticSave = (await page.evaluate(() => window.__receiptSaves))[1];
    assert.equal(automaticSave.body.receipt_mode, 'automatic');
    assert.equal(automaticSave.body.receipt_reference, null, 'The browser must not claim its suggested number as a manual number.');
    assert.equal(await page.evaluate(() => window.__receiptAnimations.length > 0), reducedMotion !== 'reduce');

    await page.locator('[data-brew-edit-entry="10"]').click();
    assert.equal(await editor.locator('[data-brew-receipt-preview]').textContent(), '#041');
    assert.equal(await editor.evaluate((node) => node.open), false);
    await summary.click();
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('available.'));
    assert.equal(await input.inputValue(), '041');
    assert.deepEqual((await page.evaluate(() => window.__receiptCalls)).at(-1), { reference: '041', entryId: '10' });
    await summary.click();
    await page.waitForFunction(() => !document.querySelector('[data-brew-receipt-editor]').open);
    await dialog.locator('[data-brew-entry-submit]').click();
    await page.waitForFunction(() => !document.querySelector('[data-brew-entry-dialog]').open);
    const keptSave = (await page.evaluate(() => window.__receiptSaves))[2];
    assert.equal(keptSave.path, '/api/brew-fund/entries/10');
    assert.equal(keptSave.body.receipt_mode, 'keep');
    assert.equal(await page.evaluate(() => window.__receiptToasts.filter((toast) => toast[0] === 'Entry not saved').length), 0, 'Successful entry saves must not report an error.');

    await page.locator('[data-brew-add-entry]').click();
    await dialog.locator('[data-brew-scenario="tin_purchase"]').click();
    await dialog.locator('[data-brew-scenario="mixed_contribution"]').click();
    await dialog.locator('[name="member_id"]').selectOption('1');
    await dialog.locator('[data-brew-item-name]').fill('Supplies');
    await dialog.locator('[data-brew-item-price]').fill('12.45');
    const tinCash = dialog.getByRole('spinbutton', { name: 'Tin cash change', exact: true });
    await tinCash.fill('-12.46');
    assert.match(await tinCash.evaluate((node) => node.validationMessage), /cannot exceed the receipt total/);
    await dialog.locator('[data-brew-entry-submit]').click();
    assert.equal(await page.evaluate(() => window.__receiptSaves.length), 3, 'Cash taken must not exceed the receipt.');
    await tinCash.fill('-5.32');
    assert.equal(await tinCash.evaluate((node) => node.validity.valid), true);
    assert.equal(await dialog.locator('[data-brew-effect="cash"]').textContent(), 'Tin cash −£5.32');
    assert.equal(await dialog.locator('[data-brew-effect="credit"]').textContent(), 'Contribution +£7.13');
    assert.equal(await dialog.locator('[data-brew-effect="expense"]').textContent(), 'Spending +£12.45');
    assert.equal(await dialog.locator('[name="allocate"]').isChecked(), true);
    await dialog.locator('[data-brew-entry-submit]').click();
    await dialog.waitFor({ state: 'hidden' });
    const splitSave = (await page.evaluate(() => window.__receiptSaves))[3];
    assert.equal(splitSave.body.cash_amount, -5.32);
    assert.equal(splitSave.body.purchase_amount, 12.45);
    assert.equal(splitSave.body.allocate, true);

    await page.locator('[data-brew-add-entry]').click();
    await dialog.locator('[data-brew-scenario="tin_purchase"]').click();
    await dialog.locator('[data-brew-item-name]').fill('Coffee');
    await dialog.locator('[data-brew-item-price]').fill('3');
    await summary.click();
    await input.fill('delayed-old');
    await page.waitForFunction(() => window.__receiptPending['delayed-old']);
    await input.fill('delayed-new');
    await page.waitForFunction(() => window.__receiptPending['delayed-new']);
    await page.evaluate(() => window.__receiptPending['delayed-new']({ data: { available: true } }));
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('available.'));
    await page.evaluate(() => window.__receiptPending['delayed-old']({ data: { available: false } }));
    assert.equal(await input.evaluate((node) => node.validity.customError), false, 'A stale check must not invalidate a newer number.');
    assert.match(await feedback.textContent(), /available/);
    await page.evaluate(() => { window.__receiptFailCheck = true; window.__receiptFailSave = true; });
    await input.fill('040');
    await page.waitForFunction(() => document.querySelector('[data-brew-receipt-feedback]').textContent.includes('when saved'));
    await dialog.locator('[data-brew-entry-submit]').click();
    await page.waitForFunction(() => window.__receiptToasts.some((toast) => toast[0] === 'Entry not saved'));
    assert.equal(await dialog.evaluate((node) => node.open), true, 'A server-side duplicate must leave the draft open.');
    assert.equal(await dialog.locator('[data-brew-entry-submit]').isEnabled(), true, 'A rejected save must permit correction and retry.');
    assert.equal(await input.inputValue(), '040');
    assert.equal(await dialog.locator('[data-brew-item-name]').inputValue(), 'Coffee');
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Brew Fund receipt numbering, validation and split cash contribution passed (${width}px, ${reducedMotion}).`);
  }
} finally { await browser.close(); }
