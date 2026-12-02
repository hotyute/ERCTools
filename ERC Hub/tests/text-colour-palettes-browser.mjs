import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const template = execFileSync('D:/Tools/php-8.5.11/php.exe', ['-r', `
  function e(mixed $value): string { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
  require 'views/_text-colour-palette-template.php';
  $richTextControl = ['id' => 'rich-example', 'label' => 'Instructions', 'name' => 'copy', 'maxlength' => 1000];
  require 'views/_rich-text-editor.php';
`], { cwd: root, encoding: 'utf8' });
const artifacts = join(root, 'runtime', 'text-colour-palettes-20261117');
await mkdir(artifacts, { recursive: true });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const fallback of [false, true]) {
  const page = await browser.newPage({ viewport: { width: 390, height: 800 } });
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.setContent(`<!doctype html><body data-notifications-live="0" data-session-idle-minutes="0">
    <form id="colours" style="margin:40px">
      <input type="color" name="text_colour" aria-label="Example text colour" value="#123456" data-text-colour>
      <input type="color" name="background" aria-label="Background colour" value="#ffffff">
      <input type="color" name="inherited" aria-label="Inherited text colour" value="#174f49" data-text-colour disabled>
    </form>
    <dialog id="editor" class="overlay-dialog"><form class="dialog-shell">
      <header class="dialog-head"><h2>Editor</h2></header>
      <div class="dialog-body"><input type="color" name="saved_colour" aria-label="Saved text colour" value="#111111" data-text-colour data-text-colour-default="#234567"></div>
      <footer class="dialog-foot"><button type="button" data-dialog-close>Close</button></footer>
    </form></dialog>${template}</body>`);
  await page.evaluate(() => { window.originalColourInput = document.querySelector('[name=text_colour]'); window.colourEvents = []; });
  if (fallback) await page.evaluate(() => Object.defineProperty(HTMLElement.prototype, 'showPopover', { value: undefined, configurable: true }));
  await page.addStyleTag({ path: join(root, 'public/assets/app.css') });
  await page.addScriptTag({ path: join(root, 'public/assets/app.js') });
  const form = page.locator('#colours');
  const trigger = form.getByRole('button', { name: 'Example text colour', exact: true });
  const panel = page.getByRole('dialog', { name: 'Example text colour palette', exact: true });
  const icon = await trigger.evaluate(button => {
    const glyph = button.querySelector('span');
    const style = getComputedStyle(glyph), line = getComputedStyle(glyph, '::after');
    return { weight: Number(style.fontWeight), direction: style.flexDirection, alignment: style.alignItems,
      lineWidth: line.width, lineHeight: line.height, buttonWidth: button.getBoundingClientRect().width,
      buttonBorder: getComputedStyle(button).borderBottomWidth };
  });
  assert.ok(icon.weight >= 700, 'The text-colour A must be bold.');
  assert.deepEqual(icon, { weight: 800, direction: 'column', alignment: 'center', lineWidth: '14px',
    lineHeight: '3px', buttonWidth: 30, buttonBorder: '1px' }, 'The colour line belongs beneath the glyph, not on the button edge.');
  assert.equal(await page.evaluate(() => window.originalColourInput === document.querySelector('[name=text_colour]')), true,
    'Enhancement must retain the actual form control and its handlers.');
  assert.equal(await form.getByRole('button', { name: 'Inherited text colour', exact: true }).isDisabled(), true);
  assert.equal(await form.locator('[name=background]').evaluate(input => input.closest('[data-colour-palette]')), null,
    'Background and theme controls must not be opted into text formatting.');
  await form.evaluate(form => ['input', 'change'].forEach(name => form.addEventListener(name, event => {
    if (event.target.name === 'text_colour') window.colourEvents.push(name);
  })));
  await trigger.click();
  assert.equal(await panel.locator('[data-colour-palette-value]').count(), 12);
  await form.dispatchEvent('scroll');
  assert.equal(await panel.isVisible(), true, 'Focus scrolling must not dismiss a newly opened palette.');
  await page.screenshot({ path: join(artifacts, fallback ? 'shared-palette-fallback-mobile.png' : 'shared-palette-mobile.png') });
  await panel.getByRole('button', { name: 'Blue', exact: true }).click();
  assert.equal(await form.evaluate(form => new FormData(form).get('text_colour')), '#0000ff');
  assert.deepEqual(await page.evaluate(() => window.colourEvents), ['input', 'change']);
  await trigger.click();
  await panel.locator('input[type=color]').fill('#a1324b');
  await panel.waitFor({ state: 'hidden' });
  assert.deepEqual(await page.evaluate(() => window.colourEvents), ['input', 'change', 'input', 'change'],
    'The native picker must not duplicate its own input and change events.');
  await trigger.click();
  await page.keyboard.press('Tab');
  assert.equal(await page.evaluate(() => document.activeElement.getAttribute('aria-label')), 'Default colour');
  await page.keyboard.press('Enter');
  await panel.waitFor({ state: 'hidden' });
  assert.equal(await form.locator('[name=text_colour]').inputValue(), '#123456');
  assert.deepEqual(await page.evaluate(() => window.colourEvents), ['input', 'change', 'input', 'change', 'input', 'change']);
  await form.locator('[name=text_colour]').evaluate(input => { input.value = '#ff0000'; });
  await form.evaluate(form => form.reset());
  assert.equal(await form.locator('[name=text_colour]').inputValue(), '#123456');
  assert.equal(await trigger.locator('span').evaluate(glyph => getComputedStyle(glyph, '::after').backgroundColor), 'rgb(18, 52, 86)');
  await form.locator('[name=text_colour]').evaluate(input => { input.disabled = true; });
  assert.equal(await trigger.isDisabled(), true);
  await form.locator('[name=text_colour]').evaluate(input => { input.disabled = false; input.value = '#ff00ff'; });
  await form.evaluate(form => window.ERCHub.refreshColourPalettes(form));
  await trigger.click();
  assert.equal(await panel.getByRole('button', { name: 'Magenta', exact: true }).getAttribute('aria-pressed'), 'true');
  await page.keyboard.press('Escape');
  await form.evaluate(form => {
    form.innerHTML = '<input type="color" name="text_colour" aria-label="Example text colour" value="#aa33bb" data-text-colour>';
    form.dispatchEvent(new CustomEvent('erc:live-rendered'));
  });
  await trigger.waitFor();
  await form.evaluate(form => { window.ERCHub.refreshColourPalettes(form); window.ERCHub.refreshColourPalettes(form); });
  assert.equal(await form.locator('[data-colour-palette]').count(), 1, 'Live refresh must not duplicate palettes or event handlers.');
  assert.equal(await page.locator('[data-colour-palette-panel]').count(), 3, 'Live refresh must remove detached fallback portals.');
  await trigger.click();
  await panel.getByRole('button', { name: 'Green', exact: true }).click();
  assert.deepEqual(await page.evaluate(() => window.colourEvents), ['input', 'change', 'input', 'change', 'input', 'change', 'input', 'change']);
  await page.evaluate(() => {
    const dialog = document.querySelector('#editor');
    dialog.querySelector('[name=saved_colour]').value = '#ff0000';
    window.ERCHub.showDialog(dialog);
  });
  const editor = page.locator('#editor');
  const savedTrigger = editor.getByRole('button', { name: 'Saved text colour', exact: true });
  assert.equal(await savedTrigger.locator('span').evaluate(glyph => getComputedStyle(glyph, '::after').backgroundColor), 'rgb(255, 0, 0)',
    'Opening an editor must synchronise its saved colour before interaction.');
  await savedTrigger.click();
  const savedPalette = editor.getByRole('dialog', { name: 'Saved text colour palette', exact: true });
  assert.equal(await savedPalette.getByRole('button', { name: 'Red', exact: true }).getAttribute('aria-pressed'), 'true');
  await savedPalette.getByRole('button', { name: 'Default colour' }).click();
  assert.equal(await editor.locator('[name=saved_colour]').inputValue(), '#234567', 'Use the field default even when its initial value was a saved custom colour.');
  await editor.getByRole('button', { name: 'Close', exact: true }).click();

  const field = page.locator('[data-rich-text-field]');
  const surface = field.locator('[data-rich-text-surface]');
  const richTrigger = field.getByRole('button', { name: 'Text colour', exact: true });
  const resetRichColour = async (collapsed = false) => {
    await surface.evaluate((node, collapsed) => {
      const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
      let text = walker.nextNode();
      while (!text.textContent.includes('selected')) text = walker.nextNode();
      const start = text.textContent.indexOf('selected');
      node.focus();
      const selection = getSelection();
      const range = new Range();
      range.setStart(text, start);
      range.setEnd(text, collapsed ? start : start + 'selected'.length);
      selection.removeAllRanges();
      selection.addRange(range);
      document.dispatchEvent(new Event('selectionchange'));
    }, collapsed);
    await richTrigger.click();
    await page.getByRole('dialog', { name: 'Text colour palette', exact: true }).getByRole('button', { name: 'Default colour' }).click();
  };
  const samples = await surface.evaluate(node => {
    const field = node.closest('[data-rich-text-field]');
    const source = field.querySelector('[data-rich-text-source]');
    const editor = window.ERCHub.textFormatting.bindRich({ field, source });
    const html = '<p style="text-align:center"><font color="#ff0000"><b><i><u>before selected after</u></i></b></font></p>';
    editor.set('', { html });
    return html;
  });
  const styles = () => surface.evaluate(node => {
    const runs = [];
    const walker = document.createTreeWalker(node, NodeFilter.SHOW_TEXT);
    while (walker.nextNode()) {
      const text = walker.currentNode;
      const style = getComputedStyle(text.parentElement);
      const decoration = text.parentElement.closest('u') ? 'underline' : style.textDecorationLine;
      runs.push([text.textContent, style.color, style.fontWeight, style.fontStyle, decoration, style.textAlign]);
    }
    return runs;
  });
  const red = 'rgb(255, 0, 0)';
  const ink = 'rgb(88, 107, 125)';
  const savedMarkup = async () => execFileSync('D:/Tools/php-8.5.11/php.exe', ['-r',
    "require 'src/FormattedText.php'; echo ERCHub\\FormattedText::html(stream_get_contents(STDIN), false, false);"],
    { cwd: root, encoding: 'utf8', input: await surface.innerHTML() });
  await resetRichColour();
  assert.deepEqual(await styles(), [
    ['before ', red, '700', 'italic', 'underline', 'center'],
    ['selected', ink, '700', 'italic', 'underline', 'center'],
    [' after', red, '700', 'italic', 'underline', 'center'],
  ]);
  const saved = await savedMarkup();
  assert.equal((saved.match(/#ff0000/g) || []).length, 2, 'Resetting only part of a run must keep the surrounding colours after saving.');
  assert.doesNotMatch(saved, /revert-layer/);
  await page.keyboard.press('Control+z');
  assert.equal((await styles())[0][1], red);
  await surface.evaluate((node, html) => { node.innerHTML = html; }, samples);
  await resetRichColour(true);
  await page.keyboard.type('new');
  assert.deepEqual((await styles()).map(([text, colour, weight, italic]) => [text, colour, weight, italic]), [
    ['before ', red, '700', 'italic'], ['new', ink, '700', 'italic'], ['selected after', red, '700', 'italic'],
  ]);
  await surface.evaluate(node => {
    node.innerHTML = '<p><font color="#ff0000"><b>before </b><i>selected</i><strong> after</strong></font></p>';
  });
  await resetRichColour();
  await surface.evaluate((node, saved) => { node.innerHTML = saved; }, await savedMarkup());
  assert.deepEqual((await styles()).map(([text, colour, weight, italic]) => [text, colour, weight, italic]), [
    ['before ', red, '700', 'normal'], ['selected', ink, '400', 'italic'], [' after', red, '700', 'normal'],
  ], 'Saving the reset must preserve colours on neighbouring runs even if they are also bold.');
  assert.deepEqual(errors, []);
  await page.close();
  console.log(`Shared text-colour palettes (${fallback ? 'fallback' : 'native popover'}) passed: native values and events, inherited/disabled controls, reset, programmatic values, dialog synchronisation, live replacement, idempotent binding and background exclusion.`);
  }
} finally {
  await browser.close();
}
