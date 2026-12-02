import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = layout => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout },
}));
const frames = page => page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
const typography = locator => locator.evaluate(node => {
  const style = getComputedStyle(node);
  return Object.fromEntries(['fontSize', 'fontWeight', 'fontFamily', 'fontStyle', 'textDecorationLine', 'textAlign', 'color', 'letterSpacing']
    .map(name => [name, style[name]]));
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const layout of ['classic', 'sticky']) for (const width of [1440, 390]) for (const fitted of [false, true]) {
    const source = fixture(layout);
    const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion: 'reduce' });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://rota-cell-kind.test/**', route => route.fulfill({ contentType: 'text/html; charset=utf-8', body: source.html }));
    await page.goto('https://rota-cell-kind.test/rota');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(({ data, fitted }) => {
      document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; document.body.dataset.page = 'rota';
      document.querySelector('#rotaApp').dataset.manageTeam = 'false';
      localStorage.setItem('erc-hub-rota-view', 'month'); localStorage.setItem('erc-hub-rota-fit-month', String(fitted));
      const model = structuredClone(data), date = model.days[0].date, reference = model.days[1].date, noteReference = model.days[2].date;
      const shift = { ...Object.values(model.entries).find(entry => entry.staff_id === 101), kind: 'shift', staff_id: 101,
        type_code: 'D', display_code: 'D', color: '#FFFF00', text_color: '#000000', text_size_px: null, wrap_text: true,
        note: '', confirmed: false, extra_duty: false, shift_swap: false, pattern_changed: false, pending_confirmation: false };
      const note = { kind: 'text', staff_id: 101, content: 'Styled Note', text_color: '#81365A', font_size_px: 13,
        is_bold: false, is_italic: true, is_underline: true, text_align: 'left' };
      model.entries[`101:${reference}`] = { ...shift, shift_date: reference };
      delete model.entries[`101:${date}`];
      model.cell_notes ||= {}; model.cell_notes[`101:${date}`] = { ...note, shift_date: date };
      model.cell_notes[`101:${noteReference}`] = { ...note, shift_date: noteReference }; delete model.entries[`101:${noteReference}`];
      model.custom_text_scaling_enabled = true;
      window.__kind = { data: model, date, reference, noteReference, shift, note, writes: [], streams: [] };
      window.EventSource = class {
        constructor() { this.listeners = {}; window.__kind.streams.push(this); }
        addEventListener(name, handler) { this.listeners[name] = handler; } close() {}
      };
      const template = document.createElement('template'); template.dataset.siteEditorState = '';
      const key = 'generated.rota.div-shift-cell.button-rota-cell-button.span-cell-shift';
      template.content.textContent = JSON.stringify({ text_sizes: fitted ? {} : { [key]: 125 }, text_bold: { [key]: true } });
      document.body.append(template);
    }, { ...source, fitted });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      const state = window.__kind, model = state.data;
      window.ERCHub.toast = () => {};
      window.ERCHub.api = async (path, options = {}) => {
        if (path.startsWith('/api/rota/month?')) { state.servedRevision = model.revision; return { data: structuredClone(model) }; }
        if (path.startsWith('/api/rota/revision?')) return { revision: model.revision };
        if (path === '/api/rota/cell') {
          const body = options.body, key = `${body.staff_id}:${body.date}`;
          const cell = { ...(body.kind === 'text' ? state.note : state.shift), ...body, shift_date: body.date,
            ...(body.kind === 'text' ? { content: body.text } : {}) };
          delete model.cell_notes[key]; delete model.entries[key];
          (body.kind === 'text' ? model.cell_notes : model.entries)[key] = cell;
          state.writes.push(body); return { cell: structuredClone(cell) };
        }
        if (path.startsWith('/api/rota/') && path.includes('hours')) return { data: { can_manage: false, balances: [], entries: [] } };
        throw new Error(`Unexpected cell kind request: ${path}`);
      };
    });
    for (const name of ['site-editor.js', 'rota-personal-colours.js', 'rota.js']) await page.addScriptTag({ path: resolve(root, 'public/assets', name) });
    const { date, reference, noteReference } = await page.evaluate(() => window.__kind);
    const cell = page.locator(`.rota-cell-button[data-cell-key="101:${date}"]`);
    const referenceShift = page.locator(`.rota-cell-button[data-cell-key="101:${reference}"] .cell-shift`);
    const referenceNote = page.locator(`.rota-cell-button[data-cell-key="101:${noteReference}"] .cell-text-note`);
    await cell.locator('.cell-text-note').waitFor(); await frames(page);
    await page.evaluate(date => { window.__kind.button = document.querySelector(`.rota-cell-button[data-cell-key="101:${date}"]`); }, date);
    await page.locator('[data-toggle-edit]').click();
    const dialog = page.locator('[data-entry-dialog]'), form = dialog.locator('form');
    const save = async kind => {
      await cell.dispatchEvent('dblclick'); await dialog.waitFor();
      await form.locator(`[data-entry-mode="${kind}"]`).click();
      if (kind === 'shift') await form.locator('[data-shift-chooser] [data-code="D"]').click();
      else {
        await form.locator('[name="cell_text"]').fill('Styled Note');
        await form.getByRole('button', { name: 'Cell text colour', exact: true }).click();
        const colours = form.getByRole('dialog', { name: 'Cell text colour palette', exact: true });
        assert.equal(await colours.locator('[data-colour-palette-value]').count(), 12);
        await colours.locator('[data-colour-palette-input]').fill('#81365A');
        await colours.waitFor({ state: 'hidden' });
        await form.locator('[name="cell_text_size_px"]').fill('13');
        await form.locator('label:has([name="cell_text_italic"])').click();
        await form.locator('label:has([name="cell_text_underline"])').click();
        await form.locator('[name="cell_text_align"]').selectOption('left');
      }
      assert.deepEqual(await form.evaluate(node => [...node.elements].filter(field => field.willValidate && !field.validity.valid)
        .map(field => ({ name: field.name, message: field.validationMessage }))), [], 'The fixture must submit a valid form.');
      await form.locator('[type="submit"]').click();
      await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open); await frames(page);
    };
    const check = async kind => {
      const label = cell.locator(kind === 'shift' ? '.cell-shift' : '.cell-text-note');
      await label.waitFor(); await frames(page);
      assert.deepEqual(await typography(label), await typography(kind === 'shift' ? referenceShift : referenceNote),
        `${layout} ${width}px fitted=${fitted}: changing to ${kind} must use its own complete typography without a page refresh (key: ${await label.getAttribute('data-site-size-key')}).`);
      if (kind === 'shift') assert.match(await label.getAttribute('data-site-size-key'), /\.span-cell-shift$/);
      else assert.match(await label.getAttribute('data-site-size-key'), /\.span-cell-text-note$/);
      assert.equal(await page.evaluate(() => window.__kind.button.isConnected), true, 'Keep the cell button and its keyboard identity.');
    };
    await save('shift'); await check('shift');
    await page.keyboard.press('Control+z'); await check('text');
    await page.keyboard.press('Control+y'); await check('shift');
    await save('text'); await check('text');
    await cell.dispatchEvent('dblclick'); await dialog.waitFor();
    await form.getByRole('button', { name: 'Cell text colour', exact: true }).click();
    await form.getByRole('dialog', { name: 'Cell text colour palette', exact: true }).getByRole('button', { name: 'Default colour' }).click();
    assert.equal(await form.locator('[data-cell-text-colour-output]').textContent(), 'Default');
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-entry-dialog]').open);
    assert.equal(await page.evaluate(() => window.__kind.writes.at(-1).text_color), '', 'Default colour must clear the stored cell override.');
    assert.equal(await page.evaluate(() => window.__kind.writes.at(-1).is_italic), true, 'Resetting the colour must retain the saved style.');
    const live = async (kind, fullGrid) => {
      await page.evaluate(({ kind, fullGrid }) => {
        const state = window.__kind, model = state.data, key = `101:${state.date}`;
        delete model.cell_notes[key]; delete model.entries[key];
        (kind === 'text' ? model.cell_notes : model.entries)[key] = { ...(kind === 'text' ? state.note : state.shift), shift_date: state.date };
        if (fullGrid) { model.day_notes ||= {}; model.day_notes[state.reference] = { note: `Layout ${kind}`, shift_date: state.reference }; }
        model.revision++;
        state.streams.at(-1).listeners.rota({ data: JSON.stringify({ revision: model.revision }) });
      }, { kind, fullGrid });
      await page.waitForFunction(() => window.__kind.servedRevision === window.__kind.data.revision);
      await check(kind);
    };
    await live('shift', false); await live('text', true); await live('shift', true);
    await page.evaluate(() => { window.__kind.label = window.__kind.button.querySelector('.cell-shift'); });
    await page.locator('[data-rota-more]').click(); await page.locator('[data-more-action="refresh"]').click(); await frames(page);
    assert.equal(await page.evaluate(() => window.__kind.label.isConnected), true, 'Unchanged shift labels must retain their DOM and formatting.');
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Cell styling ${layout} ${width}px fitted=${fitted}: note/shift saves, undo/redo, live cell/full-grid conversions, Site Editor typography and stable unchanged nodes passed.`);
  }
} finally { await browser.close(); }
