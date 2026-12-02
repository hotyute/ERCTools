import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_temporary_staff.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_TEMPORARY_FIXTURE: '1' },
}));
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

async function initialise(page) {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.route('https://erc-hub.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture.html }));
  await page.goto('https://erc-hub.test/rota?month=2026-10&manage=team');
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.evaluate(() => {
    document.body.dataset.notificationsLive = '0';
    document.body.dataset.sessionIdleMinutes = '0';
    document.querySelector('#rotaApp').dataset.manageTeam = 'true';
    localStorage.setItem('erc-hub-rota-view', 'month');
    window.EventSource = class { addEventListener() {} close() {} };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(({ data, catalog }) => {
    window.__rotaData = data;
    window.__temporaryCatalog = catalog;
    window.__rotaMutations = [];
    window.__rotaToasts = [];
    window.__rotaConfirmations = [];
    window.__catalogFailure = false;
    window.__linkFailure = false;
    window.ERCHub = {
      ...window.ERCHub,
      toast: (...args) => window.__rotaToasts.push(args),
      confirm: async (options) => { window.__rotaConfirmations.push(options); return true; },
      api: async (path, options) => {
        if (path.startsWith('/api/rota/month?')) return { data: window.__rotaData };
        if (path.startsWith('/api/rota/revision?')) return { revision: window.__rotaData.revision };
        if (path === '/api/rota/staff/reorder' && options?.method === 'POST') {
          window.__rotaMutations.push({ path, payload: options.body });
          const byId = new Map(window.__rotaData.staff.map((member) => [member.id, member]));
          window.__rotaData.staff = options.body.ids.map((id) => byId.get(id));
          return { ok: true };
        }
        if (path === '/api/rota/staff/temporary' && !options?.method) {
          if (window.__catalogFailure) throw new Error('Test catalog unavailable');
          return { staff: window.__temporaryCatalog };
        }
        if (path === '/api/rota/staff/temporary' && options?.method === 'POST') {
          const payload = options.body;
          window.__rotaMutations.push({ path, payload });
          const existing = window.__temporaryCatalog.find((member) => member.id === payload.reuse_staff_id);
          const member = existing || { id: 100, display_name: payload.display_name, team_label: payload.team_label,
            description: payload.description, is_temporary: true, is_vacant: false, user_id: null, assignments: [] };
          member.assignments.push({ id: 1000, staff_id: member.id, display_name: member.display_name, team_label: member.team_label,
            starts_on: payload.starts_on, ends_on: payload.ends_on, user_id: null, is_vacant: false });
          if (!existing) window.__temporaryCatalog.push(member);
          if (!window.__rotaData.staff.some((person) => person.id === member.id)) window.__rotaData.staff.push(member);
          else window.__rotaData.staff.find((person) => person.id === member.id).assignments = member.assignments;
          return { staff: { ...member, reused: Boolean(existing), shift_count: payload.shifts.length } };
        }
        if (/^\/api\/rota\/staff\/\d+$/.test(path) && options?.method === 'POST') {
          const payload = options.body;
          const sourceId = Number(path.split('/').at(-1));
          window.__rotaMutations.push({ path, payload });
          if (payload.link_temporary_staff_id && window.__linkFailure) throw new Error('Overlapping cover periods; nothing changed');
          const source = window.__temporaryCatalog.find((member) => member.id === sourceId);
          const target = window.__temporaryCatalog.find((member) => member.id === payload.link_temporary_staff_id);
          if (target) {
            target.assignments.push(...source.assignments.map((period) => ({ ...period, staff_id: target.id })));
            target.assignments.sort((a, b) => a.starts_on.localeCompare(b.starts_on));
            window.__temporaryCatalog = window.__temporaryCatalog.filter((member) => member.id !== sourceId);
            window.__rotaData.staff = window.__rotaData.staff.filter((member) => member.id !== sourceId);
            window.__rotaData.staff.find((member) => member.id === target.id).assignments = target.assignments;
            return { staff: { ...target, linked_from_staff_id: sourceId } };
          }
          if (source) Object.assign(source, { display_name: payload.display_name, team_label: payload.team_label, description: payload.description });
          const current = window.__rotaData.staff.find((member) => member.id === sourceId);
          if (current) Object.assign(current, payload);
          return { staff: source || current };
        }
        throw new Error(`Unexpected fixture request: ${path}`);
      },
    };
  }, fixture);
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
  await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
  await page.waitForSelector('[data-staff-dialog][open]');
  await page.locator('[data-add-tab="temporary"]').click();
  await page.waitForFunction(() => document.querySelector('[data-temporary-reuse]').options.length === 4);
  return errors;
}

async function dragStaff(page, sourceId, targetId, after = false) {
  await page.locator('[data-sortable-staff]').evaluate((list, { sourceId, targetId, after }) => {
    const source = list.querySelector(`[data-staff-id="${sourceId}"]`);
    const target = list.querySelector(`[data-staff-id="${targetId}"]`);
    const transfer = new DataTransfer();
    source.dispatchEvent(new DragEvent('dragstart', { bubbles: true, dataTransfer: transfer }));
    const bounds = target.getBoundingClientRect();
    target.dispatchEvent(new DragEvent('dragover', { bubbles: true, cancelable: true, dataTransfer: transfer,
      clientY: bounds.top + bounds.height * (after ? .75 : .25) }));
    source.dispatchEvent(new DragEvent('dragend', { bubbles: true, dataTransfer: transfer }));
  }, { sourceId, targetId, after });
}

async function checkTemporaryLast(page) {
  const rows = await page.locator('.staff-cell[data-staff-row]').evaluateAll((cells) => cells.map((cell) => ({
    id: Number(cell.dataset.staffRow), temporary: cell.classList.contains('temporary-position'),
  })));
  assert.ok(rows.length > 0, 'The rota must render staff rows.');
  const firstTemporary = rows.findIndex((row) => row.temporary);
  if (firstTemporary >= 0) assert.ok(rows.slice(firstTemporary).every((row) => row.temporary), 'Temporary staff must appear below all regular and vacant rows.');
  assert.equal(await page.locator('.position-change-marker, .position-change-day-badge, .position-change-date-column').count(), 0,
    'Reusing or linking temporary cover periods must not create move badges or date-column highlights.');
  assert.equal(await page.locator('.staff-cell.temporary-position.has-position-change, .temporary-position .staff-position-change-copy').count(), 0,
    'Temporary cover history must not be labelled as position moves in the staff heading.');
  assert.equal(await page.locator('.rota-cell-button[data-position-change]').count(), 0,
    'Temporary cover periods must not create misleading move tooltips or accessibility labels.');
  return rows.map((row) => row.id);
}

try {
  for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }, { width: 1024, height: 560 }]) {
    const page = await browser.newPage({ viewport });
    const errors = await initialise(page);
    const list = page.locator('[data-sortable-staff]');
    const initialIds = fixture.data.staff.map((member) => member.id);
    assert.deepEqual(await checkTemporaryLast(page), initialIds);
    await dragStaff(page, 1, 4);
    await dragStaff(page, 5, 1, true);
    assert.deepEqual(await list.locator('[data-staff-id]').evaluateAll((rows) => rows.map((row) => Number(row.dataset.staffId))), initialIds, 'Cross-group dragging must not move temporary staff above regular or vacant positions.');
    assert.equal(await page.evaluate(() => window.__rotaMutations.filter((mutation) => mutation.path.endsWith('/reorder')).length), 0, 'An invalid or unchanged drag must not save or audit a new order.');
    await dragStaff(page, 1, 2);
    await page.waitForFunction(() => window.__rotaMutations.some((mutation) => mutation.path.endsWith('/reorder')));
    assert.deepEqual(await checkTemporaryLast(page), [5, 4, 1, 2], 'Temporary staff must still be reorderable within their own group.');
    await dragStaff(page, 5, 4, true);
    await page.waitForFunction(() => window.__rotaMutations.filter((mutation) => mutation.path.endsWith('/reorder')).length === 2);
    assert.deepEqual(await checkTemporaryLast(page), [4, 5, 1, 2], 'Permanent staff and vacancies must remain reorderable above temporary staff.');
    for (const view of ['day', 'week', 'month']) {
      await page.locator(`[data-rota-view="${view}"]`).evaluate((button) => button.click());
      await checkTemporaryLast(page);
    }
    const add = page.locator('[data-add-staff-form]');
    const reuse = add.locator('[name="reuse_staff_id"]');
    assert.ok((await reuse.textContent()).includes('Previous Month Only'), 'Previous-month staff are missing.');
    assert.equal(await page.locator('[data-sortable-staff] [data-staff-id="3"]').count(), 0, 'An old person appears on the current rota.');
    await add.locator('[name="display_name"]').fill('New Cover Person');
    await add.locator('[name="description"]').fill('South office cover');
    await add.locator('[name="starts_on"]').fill('2026-10-20');
    await add.locator('[name="ends_on"]').fill('2026-10-22');
    await add.locator('[data-temporary-shift-date="2026-10-20"][data-effect="day"]').click();
    await reuse.selectOption('3');
    assert.equal(await add.locator('[name="display_name"]').inputValue(), 'Previous Month Only');
    assert.equal(await add.locator('[name="description"]').getAttribute('readonly'), '');
    assert.ok((await page.locator('[data-temporary-reuse-periods]').textContent()).includes('September'));
    await reuse.selectOption('');
    assert.equal(await add.locator('[name="display_name"]').inputValue(), 'New Cover Person', 'Switching away from reuse lost the new-person draft.');
    assert.equal(await add.locator('[name="description"]').inputValue(), 'South office cover');
    assert.equal(await add.locator('[name="starts_on"]').inputValue(), '2026-10-20');
    assert.equal(await add.locator('[data-temporary-shift-date="2026-10-20"][data-effect="day"]').getAttribute('aria-pressed'), 'true');
    await add.locator('[name="display_name"]').fill('Ada Cover');
    assert.equal(await page.locator('[data-temporary-duplicate]').isVisible(), true);
    await add.locator('[name="different_person"]').check();
    assert.equal(await add.locator('[name="description"]').getAttribute('required'), '');
    await reuse.selectOption('3');
    assert.equal(await page.locator('[data-temporary-duplicate]').isVisible(), false);

    await page.locator('[data-edit-reused-temporary]').click();
    const edit = page.locator('[data-edit-staff-dialog]');
    await edit.waitFor({ state: 'visible' });
    assert.equal(await edit.locator('[data-edit-staff-account-field]').isVisible(), false, 'Temporary staff show an account link instead of temporary linking.');
    await edit.locator('[name="description"]').fill('Previous cover from the North office');
    await edit.locator('[type="submit"]').click();
    await edit.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => document.querySelector('[data-add-staff-form] [name="description"]').value === 'Previous cover from the North office');
    assert.equal(await add.locator('[name="starts_on"]').inputValue(), '2026-10-20', 'Editing reused details cleared the cover planner.');
    await add.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__rotaMutations.some((item) => item.payload.reuse_staff_id === 3));
    await page.waitForSelector('[data-sortable-staff] [data-staff-id="3"]');
    assert.deepEqual(await checkTemporaryLast(page), [4, 5, 1, 2, 3], 'Reusing previous cover must keep it below permanent staff and vacancies.');
    const savedCover = await page.evaluate(() => window.__rotaMutations.find((item) => item.payload.reuse_staff_id === 3).payload);
    assert.deepEqual(savedCover.shifts, [{ date: '2026-10-20', effect: 'day' }]);
    assert.equal(savedCover.different_person, false);

    await page.locator('[data-edit-staff="2"]').click();
    await edit.waitFor({ state: 'visible' });
    const links = edit.locator('[name="link_temporary_staff_id"]');
    assert.equal(await links.locator('option[value="2"]').count(), 0, 'A person can link to themselves.');
    assert.equal(await links.locator('option[value="4"]').count(), 0, 'A permanent/account position is selectable as temporary staff.');
    await links.selectOption('1');
    assert.equal(await edit.locator('[data-edit-staff-profile]').isVisible(), false);
    assert.equal(await edit.locator('[data-temporary-link-preview]').isVisible(), true);
    await page.evaluate(() => { window.__linkFailure = true; });
    await edit.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__rotaToasts.some((toast) => toast[1]?.includes('Overlapping')));
    assert.equal(await edit.isVisible(), true, 'A failed link discarded the edit form.');
    await links.selectOption('');
    assert.equal(await edit.locator('[name="display_name"]').isEnabled(), true, 'Clearing a link left normal editing disabled.');
    await links.selectOption('1');
    await page.evaluate(() => { window.__linkFailure = false; });
    await edit.locator('[type="submit"]').click();
    await edit.waitFor({ state: 'hidden' });
    await page.waitForFunction(() => ![...document.querySelector('[data-temporary-reuse]').options].some((option) => option.value === '2'));
    assert.equal(await page.locator('[data-sortable-staff] [data-staff-id="2"]').count(), 0, 'A linked duplicate is still on the rota.');
    assert.deepEqual(await checkTemporaryLast(page), [4, 5, 1, 3], 'Linking temporary records must preserve the temporary-last ordering.');
    assert.ok((await page.evaluate(() => window.__rotaConfirmations)).some((confirmation) => confirmation.confirmLabel === 'Link temporary staff'));
    await page.locator('[data-edit-staff="4"]').click();
    await edit.waitFor({ state: 'visible' });
    assert.equal(await edit.locator('[data-edit-staff-account-field]').isVisible(), true, 'Permanent account linking regressed after a temporary edit.');
    assert.equal(await edit.locator('[data-edit-temporary-link-field]').isVisible(), false);
    await edit.locator('[data-local-close]').first().click();
    await edit.waitFor({ state: 'hidden' });
    await reuse.selectOption('1');
    const bounds = await add.evaluate((form) => ({ width: form.clientWidth, scrollWidth: form.scrollWidth,
      dialog: form.closest('dialog').getBoundingClientRect().toJSON() }));
    assert.ok(bounds.scrollWidth <= bounds.width + 1, `The temporary form overflows horizontally: ${JSON.stringify(bounds)}`);
    assert.ok(bounds.dialog.left >= -1 && bounds.dialog.right <= viewport.width + 1, 'The team popup exceeds the viewport.');
    assert.deepEqual(errors, [], 'Browser errors occurred.');
    console.log(`Temporary-last ordering, drag boundaries, reuse, editing, linking and responsive layout passed at ${viewport.width}×${viewport.height}.`);
    await page.close();
  }

  const reduced = await browser.newPage({ viewport: { width: 390, height: 844 }, reducedMotion: 'reduce' });
  const errors = await initialise(reduced);
  await reduced.locator('[data-temporary-reuse]').selectOption('1');
  assert.equal(await reduced.locator('[data-add-staff-form]').evaluate((form) => form.getAnimations().length), 0, 'Reduced-motion mode still animates the reuse form.');
  await reduced.locator('[data-add-tab="custom"]').click();
  assert.equal(await reduced.locator('[data-temporary-person-fields]').isVisible(), false);
  assert.equal(await reduced.locator('[data-add-staff-form] [name="display_name"]').getAttribute('readonly'), null, 'Temporary readonly state leaked into normal rota staff.');
  await reduced.locator('[data-add-tab="temporary"]').click();
  await reduced.evaluate(() => { window.__catalogFailure = true; });
  await reduced.locator('[data-staff-dialog] [data-dialog-close]').click();
  await reduced.evaluate(() => document.querySelector('[data-manage-staff]').click());
  await reduced.waitForSelector('[data-refresh-temporary-staff]:not([hidden])');
  await reduced.evaluate(() => { window.__catalogFailure = false; });
  await reduced.locator('[data-refresh-temporary-staff]').click();
  await reduced.waitForSelector('[data-refresh-temporary-staff][hidden]', { state: 'attached' });
  assert.deepEqual(errors, []);
  console.log('Reduced motion, mode switching and catalog retry passed.');
  await reduced.close();
} finally {
  await browser.close();
}
