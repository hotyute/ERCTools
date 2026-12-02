import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/training-staff-fixture.php')], { encoding: 'utf8' });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 390, 320]) {
    const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion: width === 320 ? 'reduce' : 'no-preference' });
    const errors = [];
    page.on('pageerror', (error) => errors.push(error.message));
    await page.setContent(markup);
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => {
      window.__data = JSON.parse(document.querySelector('#training-initial-data').textContent);
      window.__requests = []; window.__toasts = []; window.__confirmations = [];
      window.__confirmed = true; window.__nextStaff = 100; window.__nextAssignment = 100;
      const copy = () => structuredClone(window.__data);
      const recount = () => {
        for (const key of ['staff', 'archived_staff']) window.__data[key].sort((a, b) => a.name.localeCompare(b.name) || a.id - b.id);
        [...window.__data.staff, ...window.__data.archived_staff].forEach((person) => {
          person.assignment_count = [...window.__data.assignments, ...window.__data.archived_assignments].filter((row) => row.staff_id === person.id).length;
        });
      };
      window.ERCHub = { ...window.ERCHub,
        toast: (...args) => window.__toasts.push(args),
        confirm: async (options) => { window.__confirmations.push(options); return window.__confirmed; },
        api: async (path, options = {}) => {
          const { method = 'GET', body = {} } = options;
          window.__requests.push({ path, method, body });
          if (window.__holdNext && method !== 'GET') {
            window.__holdNext = false;
            await new Promise((resolve) => { window.__releaseRequest = resolve; });
          }
          if (window.__failNext && method !== 'GET') { window.__failNext = false; throw new Error('Connection failed. Try again.'); }
          let count = 0;
          if (path === '/api/admin/training/staff' && method === 'POST') {
            const account = window.__data.users.find((row) => row.id === body.user_id);
            window.__data.staff.push({ id: window.__nextStaff++, name: body.name, user_id: body.user_id,
              account_name: account?.display_name || null, username: account?.username || null, account_active: Boolean(account), assignment_count: 0 });
          } else if (/\/staff\/\d+\/(archive|restore)$/.test(path)) {
            const id = Number(path.split('/').at(-2));
            const archive = path.endsWith('/archive');
            const fromStaff = archive ? 'staff' : 'archived_staff';
            const toStaff = archive ? 'archived_staff' : 'staff';
            const fromAssignments = archive ? 'assignments' : 'archived_assignments';
            const toAssignments = archive ? 'archived_assignments' : 'assignments';
            const person = window.__data[fromStaff].find((row) => row.id === id);
            person.archived_at = archive ? '2026-10-28 12:00:00' : null;
            window.__data[toStaff].push(person);
            window.__data[fromStaff] = window.__data[fromStaff].filter((row) => row.id !== id);
            window.__data[toAssignments].push(...window.__data[fromAssignments].filter((row) => row.staff_id === id));
            window.__data[fromAssignments] = window.__data[fromAssignments].filter((row) => row.staff_id !== id);
          } else if (/\/staff\/\d+$/.test(path)) {
            const id = Number(path.split('/').pop());
            const person = window.__data.staff.find((row) => row.id === id);
            if (method === 'DELETE') {
              window.__data.staff = window.__data.staff.filter((row) => row.id !== id);
              window.__data.assignments = window.__data.assignments.filter((row) => row.staff_id !== id);
            } else {
              if (body.name) person.name = body.name;
              if ('user_id' in body) {
                person.user_id = body.user_id;
                const account = window.__data.users.find((row) => row.id === body.user_id);
                person.account_name = account?.display_name || null; person.username = account?.username || null; person.account_active = Boolean(account);
              }
              window.__data.assignments.filter((row) => row.staff_id === id).forEach((row) => {
                row.staff_name = person.name; row.user_id = person.user_id; row.user_name = person.account_name;
              });
            }
          } else if (path === '/api/admin/training/assignments/all' || path === '/api/admin/training/assignments') {
            const all = path.endsWith('/all');
            for (const staffId of body.staff_ids) {
              const person = window.__data.staff.find((row) => row.id === staffId);
              for (const item of window.__data.items.filter((row) => row.active && (all || row.id === body.item_id))) {
                const existing = window.__data.assignments.find((row) => row.staff_id === staffId && row.item_id === item.id);
                if (existing) { if (!all) count++; continue; }
                window.__data.assignments.push({ ...item, id: window.__nextAssignment++, item_id: item.id, staff_id: staffId,
                  staff_name: person.name, user_id: person.user_id, user_name: person.account_name, legacy_staff_name: null,
                  item_active: true, active: true, due_on: body.due_on || null, next_due_on: body.due_on || null, status: 'to_read', readings: [] });
                count++;
              }
            }
          }
          recount();
          return { ok: true, count, data: copy() };
        },
      };
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/training.js') });
    const staffIds = await page.evaluate(() => Object.fromEntries(window.__data.staff.map((person) => [person.name, person.id])));
    const reader = staffIds.Reader;
    const readerTwo = staffIds['Reader Two'];
    await page.locator('[data-training-tab="unlinked"]').click();
    assert.equal(await page.locator('[data-training-staff-row]').count(), 5);
    assert.equal(await page.locator('[data-training-staff-count]').textContent(), '5 active · 0 archived');
    assert.equal(await page.locator('[data-training-new-account] option[value="2"]').evaluate((option) => option.disabled), true, 'Already linked accounts must not be offered twice.');
    assert.equal(await page.locator('[data-training-new-account] option[value="4"]').evaluate((option) => option.disabled), false);
    const accountDraft = page.locator(`[data-training-staff-link="${reader}"] select`);
    await accountDraft.selectOption('6');
    await page.locator(`[data-training-staff-edit="${reader}"]`).click();
    assert.equal(await accountDraft.inputValue(), '6', 'Opening inline edit must preserve a separate account draft.');
    const rename = page.locator(`[data-training-staff-rename="${reader}"]`);
    await rename.locator('input').fill('Reader Team');
    await rename.locator('button[type="submit"]').click();
    await page.waitForFunction((id) => document.querySelector(`[data-training-staff-row="${id}"] strong`)?.textContent === 'Reader Team', reader);
    assert.equal(await accountDraft.inputValue(), '6', 'Renaming must not discard the unsaved account choice.');
    const renameRequest = await page.evaluate(() => window.__requests.find((request) => request.body.name === 'Reader Team'));
    assert.deepEqual(renameRequest.body, { name: 'Reader Team' }, 'Name editing must not accidentally save the account draft.');

    await page.locator(`[data-training-staff-edit="${reader}"]`).click();
    await rename.locator('input').fill('Name draft in progress');
    const create = page.locator('[data-training-staff-new]');
    await create.locator('[name="name"]').fill('New Trainee');
    await create.locator('button[type="submit"]').click();
    await page.locator('[data-training-staff-row="100"]').waitFor();
    assert.equal(await rename.locator('input').inputValue(), 'Name draft in progress', 'An unrelated roster update must preserve inline drafts.');
    assert.equal(await create.locator('[name="name"]').inputValue(), '', 'The add form should clear only after a successful addition.');
    await rename.locator('input').press('Escape');
    assert.equal(await page.locator(`[data-training-staff-row="${reader}"] strong`).textContent(), 'Reader Team');
    const newLink = page.locator('[data-training-staff-link="100"]');
    await newLink.locator('select').selectOption('4');
    await newLink.locator('button[type="submit"]').click();
    await page.locator('[data-training-staff-unlink="100"]').waitFor();
    assert.match(await page.locator('[data-training-staff-row="100"] small').textContent(), /Available Account/);
    await page.locator('[data-training-staff-unlink="100"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-training-staff-unlink="100"]'));
    assert.equal(await newLink.locator('select').inputValue(), '');
    await page.evaluate(() => { window.__confirmed = false; });
    await page.locator('[data-training-staff-delete="100"]').click();
    assert.equal(await page.locator('[data-training-staff-row="100"]').count(), 1, 'Cancelled removal must leave the card intact.');
    await page.evaluate(() => { window.__confirmed = true; });
    await page.locator('[data-training-staff-delete="100"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-training-staff-row="100"]'));
    assert.match(await page.evaluate(() => window.__confirmations.at(-1).message), /account link will be removed.*Use Archive/);

    const archiveButton = (id) => page.locator(`[data-training-staff-state="${id}"][data-state="archive"]`);
    const restoreButton = (id) => page.locator(`[data-training-staff-state="${id}"][data-state="restore"]`);
    const inactive = staffIds['Inactive Reader'];
    const originals = await page.evaluate(() => structuredClone(window.__data.assignments));
    await page.evaluate(() => { window.__confirmed = false; });
    await archiveButton(reader).click();
    assert.equal(await page.locator(`[data-training-staff-row="${reader}"]`).count(), 1, 'Cancelled archive must keep the trainee active.');
    assert.equal(await page.evaluate(() => window.__requests.filter((row) => row.path.endsWith('/archive')).length), 0);
    await page.evaluate(() => { window.__confirmed = true; window.__failNext = true; });
    await archiveButton(reader).click();
    await page.waitForFunction(() => window.__toasts.some((args) => args[1] === 'Connection failed. Try again.'));
    assert.equal(await archiveButton(reader).isDisabled(), false, 'Archive failure must leave the action usable.');
    assert.equal(await page.locator(`[data-training-staff-row="${reader}"]`).count(), 1);
    await page.evaluate(() => { window.__holdNext = true; });
    await archiveButton(reader).click();
    await page.waitForFunction(() => Boolean(window.__releaseRequest));
    assert.equal(await archiveButton(reader).isDisabled(), true);
    await page.evaluate((id) => {
      document.querySelector(`[data-training-staff-state="${id}"]`).dispatchEvent(new MouseEvent('click', { bubbles: true }));
      window.__releaseRequest(); delete window.__releaseRequest;
    }, reader);
    await page.locator(`[data-training-staff-row="${reader}"]`).waitFor({ state: 'detached' });
    assert.equal(await page.evaluate(() => window.__requests.filter((row) => row.path.endsWith('/archive')).length), 2, 'A pending archive must not submit twice.');
    await archiveButton(inactive).click();
    await page.locator(`[data-training-staff-row="${inactive}"]`).waitFor({ state: 'detached' });
    assert.equal(await page.locator('[data-training-new-account] option[value="2"]').evaluate((option) => option.disabled), true, 'Archived account links must stay reserved.');
    await page.locator('[data-training-tab="assignments"]').click();
    assert.equal(await page.locator(`[name="staff_ids"][value="${reader}"]`).count(), 0, 'Archived trainees must leave the assignment picker.');
    assert.equal(await page.locator(`[data-training-person] option[value="staff:${reader}"]`).count(), 0, 'Archived trainees must leave active assignment filters.');
    await page.locator('[data-training-tab="unlinked"]').click();
    await page.locator('[data-training-staff-view]').selectOption('archived');
    assert.equal(await page.locator('[data-training-staff-row]').count(), 2);
    assert.equal(await create.isVisible(), false, 'The archived view must focus on existing history and restore.');
    assert.equal(await page.locator('[data-training-staff-link]').count(), 0);
    assert.equal(await page.locator('[data-training-staff-edit], [data-training-staff-delete]').count(), 0);
    assert.match(await page.locator(`[data-training-staff-row="${inactive}"] small`).first().textContent(), /Inactive Reader.*inactive/);
    const archivedHistory = page.locator(`[data-training-archive-history="${reader}"]`);
    await archivedHistory.locator('summary').click();
    await archivedHistory.locator('time').first().waitFor();
    assert.equal(await archivedHistory.locator('time').first().textContent(), '1 Sept 2026');
    assert.equal(await archivedHistory.locator('[data-training-void], [data-training-record]').count(), 0, 'Archived history must be read-only.');
    await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/reading-archived-${width}.png`, fullPage: true });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Archived roster must not overflow at ${width}px.`);
    await page.locator('[data-training-tab="library"]').click();
    await page.locator('[data-training-tab="unlinked"]').click();
    assert.equal(await page.locator('[data-training-staff-view]').inputValue(), 'archived', 'Trainee view must survive tab changes.');
    const beforeRefresh = await page.evaluate(() => window.__requests.filter((request) => request.method === 'GET').length);
    await page.evaluate(() => {
      document.activeElement?.blur();
      window.__data.archived_staff.find((person) => person.archived_at).name += ' Updated';
      document.querySelector('[data-training-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction((count) => window.__requests.filter((request) => request.method === 'GET').length > count, beforeRefresh);
    assert.equal(await page.locator('[data-training-staff-view]').inputValue(), 'archived', 'Live refresh must preserve the archived view.');
    assert.equal(await page.locator('[data-training-staff-row]').count(), 2, 'Live refresh must not resurrect archived trainees.');
    await restoreButton(reader).click();
    await restoreButton(reader).waitFor({ state: 'detached' });
    await restoreButton(inactive).click();
    await restoreButton(inactive).waitFor({ state: 'detached' });
    assert.match(await page.locator('[data-training-unlinked]').textContent(), /No Archived Trainees/);
    assert.deepEqual(await page.evaluate(() => window.__data.assignments.sort((a, b) => a.id - b.id)), originals.sort((a, b) => a.id - b.id), 'Restoring must retain assignment links, flags, dates and history.');
    await page.locator('[data-training-staff-view]').selectOption('active');
    assert.equal(await page.locator('[data-training-staff-row]').count(), 5);

    if (width === 1440) {
      const cardBounds = await page.locator('[data-training-staff-row]').evaluateAll((cards) => cards.slice(0, 2).map((card) => ({ x: card.offsetLeft, y: card.offsetTop })));
      assert.equal(cardBounds[0].y, cardBounds[1].y, 'Trainees should use side-by-side compact cards on desktop.');
      assert.notEqual(cardBounds[0].x, cardBounds[1].x);
    }
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Roster must not overflow at ${width}px.`);
    await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/reading-trainees-${width}.png`, fullPage: true });

    await page.locator('[data-training-tab="assignments"]').click();
    await page.locator('[data-training-assign-all]').click();
    assert.equal(await page.evaluate(() => window.__requests.filter((request) => request.path.endsWith('/all')).length), 0, 'Assign All must require people.');
    await page.locator(`[name="staff_ids"][value="${reader}"]`).check();
    await page.locator(`[name="staff_ids"][value="${readerTwo}"]`).check();
    const original = await page.evaluate(() => structuredClone(window.__data.assignments.filter((row) => row.id === 1 || row.id === 2)));
    await page.locator('[data-training-assign-form] [name="due_on"]').fill('2027-03-01');
    assert.equal(await page.locator('[data-training-item-select]').inputValue(), '', 'No single material is required for Assign All.');
    await page.evaluate(() => { window.__holdNext = true; });
    await page.locator('[data-training-assign-all]').click();
    await page.waitForFunction(() => Boolean(window.__releaseRequest));
    assert.equal(await page.locator('[data-training-assign-all]').isDisabled(), true);
    await page.evaluate(() => {
      const form = document.querySelector('[data-training-assign-form]');
      form.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: form.querySelector('[data-training-assign-all]') }));
      window.__releaseRequest(); delete window.__releaseRequest;
    });
    await page.waitForFunction(() => window.__toasts.some((args) => args[0] === '3 new assignments added'));
    assert.equal(await page.evaluate(() => window.__requests.filter((request) => request.path.endsWith('/all')).length), 1, 'Prevent duplicate bulk submissions.');
    const request = await page.evaluate(() => window.__requests.find((row) => row.path.endsWith('/all')));
    assert.deepEqual(request.body, { due_on: '2027-03-01', staff_ids: [reader, readerTwo] });
    assert.deepEqual(await page.evaluate(() => window.__data.assignments.filter((row) => row.id === 1 || row.id === 2)), original);
    assert.equal(await page.locator(`[name="staff_ids"][value="${reader}"]`).isChecked(), true, 'Preserve recipient choices after refresh.');
    await page.locator('[data-training-assign-all]').click();
    await page.waitForFunction(() => window.__toasts.some((args) => args[0].startsWith('No new assignments needed')));
    await page.locator('[data-training-person]').selectOption(`staff:${reader}`);
    assert.equal(await page.locator('[data-training-person-group]').count(), 1);
    assert.equal(await page.locator('[data-training-person-group] strong').first().textContent(), 'Reader Team');
    await page.locator('[data-training-search]').fill('New material');
    await page.waitForSelector('[data-training-row="100"]', { state: 'attached' });
    const openResult = await page.locator('[data-training-row="100"]').evaluate((row) => ({
      group: row.closest('[data-training-person-group]')?.open,
      category: row.closest('[data-training-person-category]')?.open,
      hidden: row.closest('[data-training-section]')?.hidden,
    }));
    assert.deepEqual(openResult, { group: true, category: true, hidden: false }, 'A one-result search should open its trainee and category.');
    assert.equal(await page.locator('[data-training-row="100"]').isVisible(), true, 'Filtered reading must stay visible after pending toggle events.');
    assert.equal(await page.locator('[data-training-row]').count(), 1, 'New assignments must remain nested by trainee/category and searchable.');
    await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/reading-assignments-${width}.png`, fullPage: true });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), true, `Assignments must not overflow at ${width}px.`);
    assert.deepEqual(errors, [], `${width}px browser errors`);
    await page.close();
  }
  console.log('Reading List compact roster, inline edits/drafts, account links, removal, Assign All, duplicate-submit guard, nested results and desktop/mobile layouts passed.');
} finally { await browser.close(); }
