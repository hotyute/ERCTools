import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (mode) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_NOTICE_COLOUR_DROPDOWN_FIXTURE: mode },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const colours = (select) => select.evaluate((node) => ({ background: getComputedStyle(node).backgroundColor,
  text: getComputedStyle(node).color, accent: getComputedStyle(node).borderLeftColor, value: node.value }));
try {
  for (const mode of ['live', 'playground']) {
    for (const width of [1440, 390]) {
      const page = await browser.newPage({ viewport: { width, height: 1000 } });
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await page.setContent(fixture(mode));
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      const category = page.locator('[data-notice-form] [name="category"]');
      const priority = page.locator('[data-notice-form] [name="priority"]');
      assert.equal(await priority.locator('option[value="urgent"]').evaluate((option) => option.style.backgroundColor), 'rgb(189, 45, 41)', 'Configured colours should already be present on server-rendered options.');
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.evaluate(() => {
        window.__requests = [];
        window.ERCHubLinkPreviews = { create: () => ({ bind: () => {}, inline: () => {} }), linkifyRichSurface: () => {}, mediaDescriptor: () => null };
        window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path, options) => {
          window.__requests.push({ path, options });
          return { ok: true, data: { composers: [] } };
        } };
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/notice-board.js') });
      await page.locator('[data-new-notice]').first().click();
      await page.waitForSelector('[data-notice-dialog][open]');
      const noticeForm = page.locator('[data-notice-form]');
      const richSurface = noticeForm.locator('[data-notice-rich-surface]');
      await richSurface.fill('Colour only these words.');
      await richSurface.evaluate(surface => {
        surface.focus();
        const range = document.createRange();
        range.setStart(surface.firstChild, 0);
        range.setEnd(surface.firstChild, 6);
        const selection = window.getSelection();
        selection.removeAllRanges(); selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
      });
      await noticeForm.locator('[data-notice-rich-editor]').getByRole('button', { name: 'Text colour', exact: true }).click();
      const textPalette = noticeForm.getByRole('dialog', { name: 'Text colour palette', exact: true });
      await textPalette.waitFor();
      assert.equal(await textPalette.locator('[data-colour-palette-value]').count(), 12);
      await textPalette.getByRole('button', { name: 'Blue', exact: true }).click();
      assert.equal(await richSurface.locator('font[color="#0000ff"]').textContent(), 'Colour', 'Announcement colouring must retain the text selection.');
      assert.equal(await richSurface.innerText(), 'Colour only these words.');
      assert.match(await noticeForm.locator('[name=body_html]').inputValue(), /#0000ff/);
      await noticeForm.locator('[data-notice-rich-editor]').getByRole('button', { name: 'Text colour', exact: true }).click();
      await textPalette.getByRole('button', { name: 'Default colour' }).click();
      assert.doesNotMatch(await noticeForm.locator('[name=body_html]').inputValue(), /#0000ff/);
      assert.equal(await richSurface.innerText(), 'Colour only these words.');
      await noticeForm.locator('[name=kind][value=sticky]').check();
      await noticeForm.getByRole('button', { name: 'Sticky notice text colour', exact: true }).click();
      const stickyPalette = noticeForm.getByRole('dialog', { name: 'Sticky notice text colour palette', exact: true });
      await stickyPalette.getByRole('button', { name: 'Green', exact: true }).click();
      assert.equal(await noticeForm.locator('[name=sticky_text_color]').inputValue(), '#008000');
      assert.equal(await noticeForm.locator('[data-sticky-preview]').evaluate(node => getComputedStyle(node).getPropertyValue('--sticky-fg').trim()), '#008000');
      assert.equal(await noticeForm.locator('[name=sticky_background]').evaluate(input => input.closest('[data-colour-palette]')), null);
      await noticeForm.locator('[name=kind][value=standard]').check();
      assert.deepEqual(await colours(category), { value: 'General', background: 'rgb(237, 242, 244)', text: 'rgb(70, 97, 116)', accent: 'rgb(70, 97, 116)' });
      assert.deepEqual(await colours(priority), { value: 'normal', background: 'rgb(233, 247, 243)', text: 'rgb(40, 117, 101)', accent: 'rgb(142, 185, 173)' });
      await category.selectOption('Operations'); await priority.selectOption('urgent');
      assert.deepEqual(await colours(category), { value: 'Operations', background: 'rgb(255, 241, 217)', text: 'rgb(130, 86, 25)', accent: 'rgb(130, 86, 25)' });
      assert.deepEqual(await colours(priority), { value: 'urgent', background: 'rgb(189, 45, 41)', text: 'rgb(255, 255, 255)', accent: 'rgb(201, 54, 50)' });
      assert.deepEqual(await priority.locator('option').allTextContents(), ['Standard', 'Elevated', 'Critical'], 'Display names come from the saved taxonomy, not hard-coded levels.');
      assert.equal(await priority.evaluate((node) => getComputedStyle(node).backgroundImage.includes('rgb(255%2C%20255%2C%20255)')), true, 'The dropdown arrow must remain visible against a dark selected colour.');
      const fits = await page.locator('[data-notice-dialog]').evaluate((dialog) => dialog.scrollWidth <= dialog.clientWidth + 1);
      assert.equal(fits, true, `${mode} popup must fit at ${width}px.`);
      await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/notice-colour-dropdowns-${mode}-${width}.png`, fullPage: true });
      if (mode === 'live' && width === 1440) {
        await priority.click();
        await page.screenshot({ path: 'C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/notice-priority-options.png' });
        await priority.selectOption('urgent');
      }
      await page.locator('[data-notice-dialog] .dialog-head [data-dialog-close]').click();

      const state = await page.locator('[data-notice-state]').evaluate((template) => JSON.parse(template.content.textContent));
      const id = state.notices[0].id;
      await page.locator(`[data-edit-notice="${id}"]`).first().dispatchEvent('click');
      await page.waitForSelector('[data-notice-dialog][open]');
      assert.equal((await colours(category)).value, 'Operations');
      assert.equal((await colours(priority)).background, 'rgb(189, 45, 41)', 'Edit must immediately show the notice’s existing priority colours.');
      const originalForm = await page.locator('[data-notice-form]').evaluate((form) => Object.fromEntries(new FormData(form).entries()));
      await page.locator('[data-notice-form] [name="title"]').fill('Unsaved title draft');
      await page.evaluate(() => {
        const template = document.querySelector('[data-notice-state]');
        const data = JSON.parse(template.content.textContent);
        Object.assign(data.taxonomy.categories[1], { background: '#DCEBFF', text: '#183F71' });
        Object.assign(data.taxonomy.priorities[2], { name: 'Immediate', background: '#521C63', text: '#FFFFFF', accent: '#8C399F' });
        template.content.textContent = JSON.stringify(data);
        document.querySelector('[data-notice-board]').dispatchEvent(new CustomEvent('erc:live-rendered'));
      });
      assert.equal((await colours(category)).background, 'rgb(220, 235, 255)');
      assert.equal((await colours(priority)).background, 'rgb(82, 28, 99)');
      assert.equal(await priority.locator('option[value="urgent"]').textContent(), 'Immediate');
      assert.equal(await page.locator('[data-notice-form] [name="title"]').inputValue(), 'Unsaved title draft', 'Refreshing colours must not erase other popup drafts.');
      const updatedForm = await page.locator('[data-notice-form]').evaluate((form) => Object.fromEntries(new FormData(form).entries()));
      assert.equal(updatedForm.category, originalForm.category);
      assert.equal(updatedForm.priority, originalForm.priority, 'Colour updates must not change submitted priority codes.');
      await page.locator('[data-notice-dialog] .dialog-head [data-dialog-close]').click();
      await page.locator('[data-new-notice]').first().click();
      assert.equal((await colours(category)).value, 'General');
      assert.equal((await colours(priority)).value, 'normal');
      assert.equal((await colours(priority)).background, 'rgb(233, 247, 243)', 'Opening New after Edit must reset both value and colour.');
      await page.locator('[data-notice-dialog] .dialog-head [data-dialog-close]').click();
      const sticky = page.locator('[data-notice-sticky]').first();
      const stickyText = sticky.locator('[data-sticky-text-input]');
      const originalSticky = await stickyText.innerHTML();
      await sticky.hover();
      await sticky.locator('[data-sticky-edit-toggle]').click();
      await sticky.locator('[data-sticky-edit-text]').click();
      await stickyText.fill('Colour these sticky words.');
      await stickyText.evaluate(surface => {
        surface.focus();
        const text = document.createTreeWalker(surface, NodeFilter.SHOW_TEXT).nextNode();
        const range = document.createRange();
        range.setStart(text, 0); range.setEnd(text, 6);
        const selection = window.getSelection(); selection.removeAllRanges(); selection.addRange(range);
        document.dispatchEvent(new Event('selectionchange'));
      });
      await sticky.getByRole('button', { name: 'Text colour', exact: true }).click();
      const inlinePalette = sticky.getByRole('dialog', { name: 'Text colour palette', exact: true });
      await inlinePalette.waitFor();
      assert.equal(await inlinePalette.locator('[data-colour-palette-value]').count(), 12);
      await page.keyboard.press('Escape');
      assert.equal(await stickyText.evaluate(surface => surface.isContentEditable), true, 'Escape should dismiss the palette, not the inline editor.');
      await sticky.getByRole('button', { name: 'Text colour', exact: true }).click();
      await inlinePalette.getByRole('button', { name: 'Red', exact: true }).click();
      assert.equal(await stickyText.locator('font[color="#ff0000"]').textContent(), 'Colour');
      assert.equal(await stickyText.innerText(), 'Colour these sticky words.');
      await sticky.getByRole('button', { name: 'Text colour', exact: true }).click();
      await inlinePalette.getByRole('button', { name: 'Default colour' }).click();
      assert.doesNotMatch(await stickyText.innerHTML(), /#ff0000/);
      await sticky.locator('[data-sticky-text-panel] [data-sticky-cancel]').click();
      assert.equal(await stickyText.innerHTML(), originalSticky, 'Cancelling must restore the original rich sticky text.');
      await sticky.locator('[data-sticky-inline-panel]').waitFor({ state: 'hidden' });
      await sticky.locator('[data-sticky-edit-colours]').click();
      await sticky.getByRole('button', { name: 'Sticky notice text colour', exact: true }).click();
      await sticky.getByRole('dialog', { name: 'Sticky notice text colour palette', exact: true })
        .getByRole('button', { name: 'Magenta', exact: true }).click();
      assert.equal(await sticky.evaluate(node => node.style.getPropertyValue('--sticky-fg')), '#ff00ff');
      await sticky.getByRole('button', { name: 'Sticky notice text colour', exact: true }).click();
      await sticky.getByRole('dialog', { name: 'Sticky notice text colour palette', exact: true })
        .getByRole('button', { name: 'Default colour' }).click();
      assert.equal(await sticky.evaluate(node => node.style.getPropertyValue('--sticky-fg')), '#172b3d');
      await sticky.locator('[data-sticky-colour-panel] [data-sticky-cancel]').click();
      assert.deepEqual(errors, []);
      await page.close();
    }
  }

  // The original Call Log uses the same controller, retaining its own tints.
  const call = await browser.newPage();
  const errors = []; call.on('pageerror', (error) => errors.push(error.message));
  await call.setContent(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/call-colour-select-fixture.php')], { encoding: 'utf8' }));
  await call.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await call.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await call.evaluate(() => { window.ERCHub = { ...window.ERCHub, api: async () => ({}), toast: () => {} }; });
  await call.addScriptTag({ path: resolve(root, 'public/assets/call-log.js') });
  await call.locator('[data-new-call]').click();
  const callCategory = call.locator('[data-call-create-form] [name="category"]');
  const callPriority = call.locator('[data-call-create-form] [name="priority"]');
  assert.equal((await colours(callCategory)).value, 'Office');
  await callCategory.selectOption('Support'); await callPriority.selectOption('high');
  assert.equal((await colours(callCategory)).accent, 'rgb(166, 51, 70)');
  assert.equal((await colours(callPriority)).accent, 'rgb(184, 111, 24)');
  assert.equal(await callPriority.locator('option[value="high"]').evaluate((option) => option.style.color), 'rgb(184, 111, 24)');
  await call.locator('[data-call-create-dialog] [data-dialog-close]').first().click();
  await call.locator('[data-new-call]').click();
  assert.equal((await colours(callPriority)).value, 'normal');
  assert.equal((await colours(callPriority)).accent, 'rgb(82, 107, 120)');
  assert.deepEqual(errors, []);
  await call.close();
  console.log('Notice colours: shared palettes in announcement/inline sticky rich text and sticky foregrounds, selection retention, Escape/cancel, live/playground New/Edit, taxonomy/draft preservation, desktop/mobile fit and Call Log regression passed.');
} finally { await browser.close(); }
