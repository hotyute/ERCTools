import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const source = (layout) => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const mount = async (fixture, width, readonly = false, reducedMotion = 'no-preference') => {
  const page = await browser.newPage({ viewport: { width, height: 1000 }, hasTouch: width === 390, reducedMotion });
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://rota-note-rows.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
  await page.goto('https://rota-note-rows.test/rota');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(({ data, readonly }) => {
    document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
    const app = document.querySelector('#rotaApp');
    if (app) { app.dataset.manageTeam = 'false'; if (readonly) { app.dataset.canEdit = 'false'; app.dataset.canManage = 'false'; } }
    localStorage.setItem('erc-hub-rota-view', 'month'); localStorage.setItem('erc-hub-rota-fit-month', 'false');
    window.__streams = [];
    window.EventSource = class {
      constructor(url) { this.url = url; this.listeners = {}; window.__streams.push(this); }
      addEventListener(name, listener) { this.listeners[name] = listener; } close() {}
    };
    window.__rows = { data: structuredClone(data), writes: [], nextId: 1, accept: false, confirms: [] };
    const model = window.__rows.data;
    model.day_notes = { [model.days[0].date]: { shift_date: model.days[0].date, note_ends_on: model.days[2].date, note: 'Main day details stay unchanged', note_font_size_px: 13 } };
    if (readonly) model.day_note_rows = [{ id: 88, month_start: `${model.month}-01`, display_name: 'Additional notes 1', display_order: 1,
      notes: { [model.days[0].date]: { shift_date: model.days[0].date, note: 'Public supplementary note', note_font_size_px: 14 } } }];
  }, { data: fixture.data, readonly });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    const state = window.__rows; const model = state.data;
    window.ERCHub.toast = () => {};
    window.ERCHub.confirm = async (options) => { state.confirms.push(options); return state.accept; };
    window.ERCHub.api = async (path, options = {}) => {
      if (path.startsWith('/api/rota/month?')) return { data: structuredClone(model) };
      if (path.startsWith('/api/rota/revision?')) return { revision: model.revision };
      if (path === '/api/rota/staff/temporary') return { staff: [] };
      state.writes.push({ path, body: options.body });
      if (path === '/api/rota/day-note-rows') {
        if (state.failAdd) throw new Error('Test add failure');
        const id = state.nextId++; const row = { id, month_start: `${model.month}-01`, display_name: `Additional notes ${id}`, display_order: id, notes: {} };
        model.day_note_rows ||= []; model.day_note_rows.push(row); model.revision++;
        // PHP returns an empty array until there are date keys: exercise it.
        return { row: { ...structuredClone(row), notes: [] } };
      }
      if (path === '/api/rota/day-note-rows/height') {
        if (state.failResize) throw new Error('Test resize failure');
        if (options.body.row_id) model.day_note_rows.find(row => row.id === options.body.row_id).height_px = options.body.height_px;
        else model.month_record.day_note_height_px = options.body.height_px;
        model.revision++;
        return { row_id: options.body.row_id, height_px: options.body.height_px, month: model.month };
      }
      const rename = path.match(/^\/api\/rota\/day-note-rows\/(\d+)\/rename$/);
      if (rename) {
        if (state.failRename) throw new Error('Test rename failure');
        const row = model.day_note_rows.find(row => row.id === Number(rename[1]));
        if (options.body.previous_name !== row.display_name) throw new Error('The row was renamed by another editor.');
        row.display_name = options.body.display_name;
        model.revision++;
        return { row_id: row.id, display_name: row.display_name, month: model.month };
      }
      if (path === '/api/rota/day') {
        const body = options.body;
        const notes = body.row_id ? model.day_note_rows.find((row) => row.id === body.row_id).notes : model.day_notes;
        const record = { ...body, note: body.note.trim(), shift_date: body.date, deleted: !body.note && !body.background_color };
        if (record.deleted) delete notes[body.date]; else notes[body.date] = record;
        model.revision++;
        return { row_id: body.row_id || null, day_note: record, absorbed_day_notes: [], bank_holiday: body.row_id ? null : { holiday_date: body.date, deleted: true } };
      }
      const match = path.match(/^\/api\/rota\/day-note-rows\/(\d+)\/remove$/);
      if (match) { model.day_note_rows = model.day_note_rows.filter((row) => row.id !== Number(match[1])); model.revision++; return { ok: true }; }
      throw new Error(`Unexpected notes-row request: ${path}`);
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, fixture.html.includes('id="rotaApp"') ? 'public/assets/rota.js' : 'public/assets/admin-rota-lab.js') });
  return page;
};

const assertDayBadges = async (page, cellClass = 'note-cell') => {
  const primary = page.locator(`.${cellClass}[data-note-row-id="0"].day-note-block`);
  assert.equal(await primary.locator('.day-note-block-label').count(), 1, 'Multi-day Day Details must keep its days badge.');
  assert.equal((await primary.locator('.day-note-block-label').textContent()).toLowerCase(), '3 days');
  assert.equal(await page.locator(`.${cellClass}[data-note-row-id="0"]:not(.day-note-block) .day-note-block-label`).count(), 0, 'Single-day details do not need a days badge.');
  assert.equal(await page.locator(`.${cellClass}:not([data-note-row-id="0"]) .day-note-block-label`).count(), 0, 'Only supplementary Notes rows should have their days badges removed.');
  assert.equal(await primary.evaluate(cell => {
    const badge = cell.querySelector('.day-note-block-label').getBoundingClientRect();
    const text = cell.querySelector('.day-note-text, :scope > span').getBoundingClientRect();
    return text.top >= badge.bottom - 1;
  }), true, 'Day Details text must leave room for its days badge.');
};

try {
  for (const layout of ['classic', 'sticky']) for (const width of [1440, 390]) {
    const fixture = source(layout); const page = await mount(fixture, width);
    const dates = fixture.data.days.slice(0, 3).map((day) => day.date);
    const add = page.locator('[data-add-day-note-row]'); await add.waitFor();
    await assertDayBadges(page);
    await page.evaluate(() => { window.__originalShift = document.querySelector('.rota-cell-button:has(.cell-shift)'); window.__originalFont = getComputedStyle(window.__originalShift.querySelector('.cell-shift')).fontWeight; });
    await page.evaluate(() => { window.__rows.failAdd = true; });
    await add.click(); await page.waitForFunction(() => !document.querySelector('[data-add-day-note-row]').disabled);
    assert.equal(await page.locator('[data-remove-day-note-row]').count(), 0, 'Failed creation must not leave an unsaved row behind.');
    await page.evaluate(() => { window.__rows.failAdd = false; });
    await add.click(); await page.waitForFunction(() => !document.querySelector('[data-add-day-note-row]').disabled);
    assert.equal(await page.locator('.note-label[data-note-row-id="1"]').count(), 1);
    const rowName = page.locator('[data-rename-note-row="1"]');
    const nameInput = page.locator('.rota-note-row-name-input');
    const renameWrites = () => page.evaluate(() => window.__rows.writes.filter(write => write.path.endsWith('/rename')).length);
    if (width === 390) await rowName.tap(); else await rowName.dblclick();
    await nameInput.waitFor();
    assert.equal(await nameInput.evaluate(input => getComputedStyle(input).borderTopStyle), 'dashed', 'Editing must be indicated directly around the name.');
    if (process.env.ERC_ROTA_NOTE_ROWS_OUTPUT) await page.locator('.note-label[data-note-row-id="1"]').screenshot({ path: resolve(process.env.ERC_ROTA_NOTE_ROWS_OUTPUT, `rota-note-name-edit-${layout}-${width}.png`) });
    await nameInput.fill('Cancelled name');
    await page.keyboard.press('Escape');
    assert.equal(await renameWrites(), 0, 'Escape must discard the draft without writing.');
    await rowName.focus(); await page.keyboard.press('Enter');
    await nameInput.fill('Team Briefing'); await page.keyboard.press('Enter');
    await nameInput.waitFor({ state: 'detached' });
    assert.equal(await rowName.textContent(), 'Team Briefing');
    await rowName.focus(); await page.keyboard.press('F2');
    await nameInput.fill(''); await page.keyboard.press('Enter');
    assert.equal(await nameInput.isVisible(), true, 'Empty names must stay in the editor for correction.');
    await page.keyboard.press('Escape');
    await rowName.dblclick(); await nameInput.fill('Click Away');
    await page.locator('[data-resize-note-row="0"]').focus();
    await nameInput.waitFor({ state: 'detached' });
    assert.equal(await rowName.textContent(), 'Click Away', 'Clicking away must save the name.');
    await page.evaluate(() => { window.__rows.failRename = true; });
    await rowName.dblclick(); await nameInput.fill('Draft survives'); await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('.rota-note-row-name-input')?.readOnly === false);
    assert.equal(await nameInput.inputValue(), 'Draft survives', 'A failed save must keep the editable draft.');
    await page.evaluate(() => { window.__rows.failRename = false; });
    await page.evaluate(() => {
      const model = window.__rows.data;
      model.day_note_rows[0].display_name = 'Remote Briefing'; model.revision++;
      window.__streams.at(-1).listeners.rota({ data: JSON.stringify({ revision: model.revision }) });
    });
    await page.waitForTimeout(350);
    assert.equal(await nameInput.inputValue(), 'Draft survives', 'Live updates must not replace a name while it is being edited.');
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('.rota-note-row-name-input')?.readOnly === false);
    assert.equal(await nameInput.inputValue(), 'Draft survives', 'A stale save must not overwrite another editor’s name.');
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => document.querySelector('[data-rename-note-row="1"]')?.textContent === 'Remote Briefing');
    await page.locator('[data-rename-note-row="1"]').dblclick();
    await nameInput.fill('Team Briefing'); await page.keyboard.press('Enter');
    await nameInput.waitFor({ state: 'detached' });
    const dragHeight = async (id, delta) => {
      const handle = page.locator(`[data-resize-note-row="${id}"]`);
      const box = await handle.boundingBox(); assert.ok(box);
      await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
      await page.mouse.down();
      await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2 + delta, { steps: 8 });
      await page.mouse.up();
      await page.waitForFunction(id => document.querySelector(`[data-resize-note-row="${id}"]`)?.getAttribute('aria-disabled') === 'false', id);
    };
    const height = async id => (await page.locator(`.note-label[data-note-row-id="${id}"]`).boundingBox()).height;
    const initialHeight = await height(1);
    await dragHeight(1, -1000);
    assert.equal(await height(1), 32, 'Supplementary rows must compact to the new 32px minimum.');
    assert.equal(await page.locator('[data-note-row-id="1"]').evaluateAll(nodes => nodes.every(node => node.getBoundingClientRect().height === 32)), true, 'Every date must stay aligned at the smaller minimum.');
    await rowName.dblclick();
    assert.ok((await nameInput.boundingBox()).height <= 26, 'The inline editor must fit inside a minimum-height row.');
    if (process.env.ERC_ROTA_NOTE_ROWS_OUTPUT) await page.locator('.note-label[data-note-row-id="1"]').screenshot({ path: resolve(process.env.ERC_ROTA_NOTE_ROWS_OUTPUT, `rota-note-name-minimum-${layout}-${width}.png`) });
    await page.keyboard.press('Escape');
    await page.locator('[data-resize-note-row="1"]').focus(); await page.keyboard.press('Home');
    await page.waitForFunction(() => window.__rows.data.day_note_rows[0].height_px === null);
    await dragHeight(1, 56);
    assert.ok(Math.abs(await height(1) - initialHeight - 56) <= 1, 'Dragging must directly adjust the row height.');
    const sizedHeight = await height(1);
    const savedHeight = await page.evaluate(() => window.__rows.data.day_note_rows[0].height_px);
    assert.equal(savedHeight, Math.round(sizedHeight));
    assert.equal(await page.locator('[data-note-row-id="1"]').evaluateAll(nodes => nodes.every(node => Math.abs(node.getBoundingClientRect().height - nodes[0].getBoundingClientRect().height) <= 1)), true, 'The fixed label and every day cell must resize together.');
    assert.equal(await page.evaluate(() => {
      const lastNotes = document.querySelector('.note-label[data-note-row-id="1"]').getBoundingClientRect();
      const firstStaff = document.querySelector('.staff-cell[data-staff-row]').getBoundingClientRect();
      return firstStaff.top >= lastNotes.bottom - 1;
    }), true, 'Resized notes must push later rows down, not overlap them.');
    await page.evaluate(() => { window.__rows.failResize = true; });
    await dragHeight(1, 16);
    assert.ok(Math.abs(await height(1) - sizedHeight) <= 1, 'Failed saves must restore the previous height.');
    await page.evaluate(() => { window.__rows.failResize = false; });
    await page.locator('[data-fit-month]').click();
    await page.waitForFunction(() => document.querySelector('#rotaApp').classList.contains('rota-fit-month'));
    await page.waitForTimeout(250);
    await assertDayBadges(page);
    const scale = await page.locator('#rotaApp').evaluate(node => Number.parseFloat(node.style.getPropertyValue('--rota-fit-scale')));
    await dragHeight(1, 20);
    const fittedSaved = await page.evaluate(() => window.__rows.data.day_note_rows[0].height_px);
    assert.ok(Math.abs(await height(1) - fittedSaved * scale) <= 1, 'Fit Month must use a scaled display height and retain a canonical saved size.');
    await page.locator('[data-resize-note-row="1"]').focus();
    await page.keyboard.press('Home');
    await page.waitForFunction(() => window.__rows.data.day_note_rows[0].height_px === null);
    await page.locator('[data-fit-month]').click();
    await page.waitForTimeout(250);
    const mainBefore = await height(0);
    await dragHeight(0, 24);
    assert.ok(Math.abs(await height(0) - mainBefore - 24) <= 1, 'The main Day details row must also be resizable.');
    await page.locator('[data-resize-note-row="0"]').focus();
    await page.keyboard.press('Home');
    await page.waitForFunction(() => window.__rows.data.month_record.day_note_height_px === null);
    await dragHeight(1, 8);
    await page.locator('[data-resize-note-row="1"]').dblclick();
    await page.waitForFunction(() => window.__rows.data.day_note_rows[0].height_px === null);
    await page.evaluate(() => {
      const model = window.__rows.data;
      model.day_note_rows[0].height_px = 180; model.revision++;
      window.__streams.at(-1).listeners.rota({ data: JSON.stringify({ revision: model.revision }) });
    });
    await page.waitForFunction(() => document.querySelector('.note-label[data-note-row-id="1"]').dataset.noteRowHeight === '180');
    assert.ok(Math.abs(await height(1) - 180) <= 1, 'A size saved by another editor must update live.');
    if (process.env.ERC_ROTA_NOTE_ROWS_OUTPUT && width === 1440) await page.locator('[data-rota-card]').screenshot({ path: resolve(process.env.ERC_ROTA_NOTE_ROWS_OUTPUT, `rota-resized-notes-${layout}.png`), animations: 'disabled' });
    await page.locator('[data-resize-note-row="1"]').focus();
    await page.keyboard.press('Home');
    await page.waitForFunction(() => window.__rows.data.day_note_rows[0].height_px === null);
    await assertDayBadges(page);
    if (width === 390) {
      const touchSession = await page.context().newCDPSession(page);
      await touchSession.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 });
      const touchHandle = await page.locator('[data-resize-note-row="1"]').boundingBox();
      const touchHeight = await height(1);
      const point = { x: touchHandle.x + touchHandle.width / 2, y: touchHandle.y + touchHandle.height / 2 };
      await touchSession.send('Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [point] });
      await touchSession.send('Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [{ ...point, y: point.y + 24 }] });
      await touchSession.send('Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] });
      await page.waitForFunction(() => document.querySelector('[data-resize-note-row="1"]').getAttribute('aria-disabled') === 'false');
      assert.ok(Math.abs(await height(1) - touchHeight - 24) <= 1, 'Touch dragging must resize notes without scrolling or painting shifts.');
      await touchSession.send('Emulation.setTouchEmulationEnabled', { enabled: false });
      await touchSession.detach();
      await page.locator('[data-resize-note-row="1"]').focus();
      await page.keyboard.press('Home');
      await page.waitForFunction(() => window.__rows.data.day_note_rows[0].height_px === null);
    }
    const first = page.locator(`.note-cell[data-note-row-id="1"][data-date="${dates[0]}"]`);
    await first.dispatchEvent('click');
    const dialog = page.locator('[data-day-note-dialog]'); const form = dialog.locator('form');
    assert.equal(await form.locator('[name="row_id"]').inputValue(), '1');
    assert.equal(await form.locator('.bank-holiday-switch').isVisible(), false);
    assert.equal(await form.locator('[data-day-colour-title]').textContent(), 'Note background');
    const note = 'Additional notes can use a separate multi-day block, without overwriting the main day details. '.repeat(5);
    await form.locator('[name="note"]').fill(note);
    await form.getByRole('button', { name: 'Daily note text colour', exact: true }).click();
    const noteColours = form.getByRole('dialog', { name: 'Daily note text colour palette', exact: true });
    await noteColours.waitFor();
    assert.equal(await noteColours.locator('[data-colour-palette-value]').count(), 12);
    await noteColours.getByRole('button', { name: 'Purple', exact: true }).click();
    assert.equal(await form.locator('[name="note_text_color"]').inputValue(), '#800080');
    await form.locator('[name="note_ends_on"]').fill(dates[2]);
    await form.locator('[name="note_font_size_px"]').fill('18');
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-day-note-dialog]').open);
    assert.equal(await first.evaluate((node) => node.style.gridColumn), 'span 3');
    assert.equal(await first.locator('.day-note-text').textContent(), note.trim());
    await assertDayBadges(page);
    assert.equal(await page.evaluate(() => window.__rows.writes.at(-1).body.row_id), 1);
    assert.equal(await page.evaluate(() => window.__rows.writes.at(-1).body.note_text_color), '#800080');
    assert.equal(await page.evaluate(() => 'bank_holiday' in window.__rows.writes.at(-1).body), false);
    await add.click(); await page.waitForFunction(() => !document.querySelector('[data-add-day-note-row]').disabled);
    const alignment = await page.evaluate(() => [...document.querySelectorAll('.note-label[data-note-row-id="2"],.note-cell[data-note-row-id="2"]')].map((node) => node.getBoundingClientRect().height));
    assert.ok(alignment.every((height) => Math.abs(height - alignment[0]) <= 1), 'Labels and dates must remain aligned in the second row.');
    await page.waitForFunction(() => !document.querySelector('.note-cell[data-note-row-id="1"] .day-note-expand-trigger').hidden);
    await first.locator('.day-note-expand-trigger').click();
    assert.match(await page.locator('.day-note-reader-title').textContent(), /Team Briefing/);
    await page.locator('.day-note-reader-edit').click();
    assert.equal(await form.locator('[name="row_id"]').inputValue(), '1', 'The full-details reader must reopen the correct row.');
    await form.locator('[name="note"]').fill('Unsaved draft stays put');
    await page.evaluate((date) => {
      const model = window.__rows.data;
      model.day_note_rows[1].notes[date] = { shift_date: date, note: 'Changed elsewhere', note_font_size_px: 14 };
      model.revision++;
      window.__streams.find((source) => source.url.includes('/api/rota/stream')).listeners.rota({ data: JSON.stringify({ revision: model.revision }) });
    }, dates[0]);
    await page.waitForFunction(() => document.querySelector('.note-cell[data-note-row-id="2"] .day-note-text')?.textContent === 'Changed elsewhere');
    assert.equal(await form.locator('[name="note"]').inputValue(), 'Unsaved draft stays put');
    assert.equal(await page.evaluate(() => window.__originalShift.isConnected && getComputedStyle(window.__originalShift.querySelector('.cell-shift')).fontWeight === window.__originalFont), true, 'Row updates must preserve the existing shift and typography.');
    await dialog.locator('.dialog-head [data-dialog-close]').click();
    if (process.env.ERC_ROTA_NOTE_ROWS_OUTPUT) {
      await page.locator('.rota-scroll,.rota-day-clip').evaluateAll((nodes) => nodes.forEach((node) => { node.scrollLeft = 0; }));
      await page.screenshot({ path: resolve(process.env.ERC_ROTA_NOTE_ROWS_OUTPUT, `rota-note-rows-${layout}-${width}.png`), animations: 'disabled' });
    }
    const remove = page.locator('[data-remove-day-note-row="1"]');
    const before = await page.evaluate(() => window.__rows.writes.length);
    await remove.click(); assert.equal(await page.evaluate(() => window.__rows.writes.length), before, 'Cancel must not delete anything.');
    await page.evaluate(() => { window.__rows.accept = true; });
    await remove.click(); await page.waitForFunction(() => !document.querySelector('[data-remove-day-note-row="1"]'));
    assert.equal(await page.locator('.note-label[data-note-row-id="2"]').count(), 1);
    assert.equal(await page.locator('.note-cell[data-note-row-id="0"] .day-note-text').first().textContent(), 'Main day details stay unchanged');
    await page.locator(`.note-cell[data-note-row-id="2"][data-date="${dates[0]}"]`).dispatchEvent('click');
    await page.evaluate(() => {
      window.__rows.data.day_note_rows = []; window.__rows.data.revision++;
      window.__streams.find((source) => source.url.includes('/api/rota/stream')).listeners.rota({ data: JSON.stringify({ revision: window.__rows.data.revision }) });
    });
    await page.waitForFunction(() => !document.querySelector('[data-day-note-dialog]').open && !document.querySelector('[data-remove-day-note-row]'));
    await page.close();
    console.log(`Day-details rows ${layout} ${width}px: add, independent blocks/formatting, aligned rows, full reader, stable live updates/drafts, confirmed removal and remote deletion passed.`);
  }
  for (const layout of ['classic', 'sticky']) {
    const page = await mount(source(layout), 390, true);
    await page.locator('.note-label[data-note-row-id="88"]').waitFor();
    assert.equal(await page.locator('[data-add-day-note-row],[data-remove-day-note-row]').count(), 0);
    assert.equal(await page.locator('[data-resize-note-row]').count(), 0, 'Read-only users must not get resize handles.');
    assert.equal(await page.locator('[data-rename-note-row]').count(), 0, 'Read-only users must not get name editors.');
    assert.equal(await page.locator('.note-cell[data-note-row-id="88"] .day-note-text').first().textContent(), 'Public supplementary note');
    assert.equal(await page.evaluate(() => window.__rows.writes.length), 0);
    await page.close();
    const reduced = await mount(source(layout), 390, false, 'reduce');
    await reduced.locator('[data-add-day-note-row]').click();
    await reduced.waitForFunction(() => !document.querySelector('[data-add-day-note-row]').disabled);
    assert.equal(await reduced.locator('.note-label[data-note-row-id="1"]').evaluate((node) => node.getAnimations().length), 0);
    await reduced.close();
    console.log(`Day-details rows ${layout}: read-only visibility and reduced motion passed.`);
  }
  for (const layout of ['lab-classic', 'lab-sticky']) for (const width of [1440, 390]) {
    const fixture = source(layout); const date = fixture.data.days[0].date;
    fixture.data.month_record.day_note_height_px = 96;
    fixture.data.day_note_rows = [{ id: 42, month_start: `${fixture.data.month}-01`, display_name: 'Additional notes 1', display_order: 1, height_px: 148,
      notes: { [date]: { shift_date: date, note_ends_on: fixture.data.days[2].date, note: 'Additional details in the layout preview', note_font_size_px: 14 } } }];
    const page = await mount(fixture, width);
    const label = page.locator('.rota-lab-info-label[data-note-row-id="42"]'); await label.waitFor();
    await assertDayBadges(page, 'rota-lab-note-cell');
    const height = await label.evaluate((node) => node.getBoundingClientRect().height);
    const cells = await page.locator('.rota-lab-note-cell[data-note-row-id="42"]').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().height));
    assert.equal(cells.length, fixture.data.days.length - 2);
    assert.ok(cells.every((value) => Math.abs(value - height) <= 1), 'Layout previews must align additional labels and notes.');
    assert.ok(Math.abs(height - 148) <= 1, 'Layout previews must honour the shared saved height.');
    const staffTops = await page.locator('[data-staff-row="101"]').evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().top));
    assert.ok(staffTops.every((value) => Math.abs(value - staffTops[0]) <= 1), 'The preview must keep staff aligned below the extra rows.');
    assert.ok(staffTops[0] >= (await label.boundingBox()).y + height - 1, 'Custom-height preview rows must not overlap staff.');
    assert.equal(await page.evaluate(() => window.__rows.writes.length), 0);
    await page.close();
    console.log(`Day-details rows ${layout} ${width}px: supplementary notes and staff alignment passed without writes.`);
  }
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
