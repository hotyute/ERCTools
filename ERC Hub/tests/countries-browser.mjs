import assert from 'node:assert/strict';
import { selectCountryView } from './countries-test-helpers.mjs';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (view) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/countries_fixture.php')], {
  encoding: 'utf8', env: { ...process.env, COUNTRY_VIEW: view },
});
const markup = fixture('manage');
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe';
const browser = await chromium.launch({ headless: true, executablePath: existsSync(chrome) ? chrome : undefined });

try {
  const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  await page.setContent(`<!doctype html><html><body>${markup}</body></html>`);
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await page.evaluate(() => {
    window.__countryRequests = [];
    window.__countryConfirms = 0;
    window.__countryAnimations = 0;
    const nativeAnimate = Element.prototype.animate;
    Element.prototype.animate = function (...args) {
      window.__countryAnimations += 1;
      return nativeAnimate.apply(this, args);
    };
    history.replaceState = () => {};
    const state = JSON.parse(document.querySelector('#countries-initial-data').textContent);
    window.__countryState = state;
    state.countries[0].components.local_intel.status = 'up_to_date';
    state.countries[0].components.local_intel.signed_off = false;
    state.countries[0].components.local_intel.submitted = true;
    state.countries[0].components.local_intel.review_note = 'Please check the wording';
    state.countries[1].components.local_intel.status = 'up_to_date';
    state.countries[1].components.local_intel.signed_off = true;
    state.countries[1].components.local_intel.review_note = 'Reviewed wording';
    document.querySelector('#countries-initial-data').textContent = JSON.stringify(state);
    window.ERCHub = { ...window.ERCHub,
      api: async (path, options) => {
        window.__countryRequests.push({ path, body: options?.body });
        if (path.includes('/components/')) {
          const row = state.countries[0].components.local_intel;
          const { action, updated_on, review_note, changes_note, actioned_on } = options.body;
          if ((action === 'request_changes' && window.__failCountryChanges)
            || (action === 'confirm_complete' && window.__failCountryCompletion)) {
            window.__failCountryChanges = window.__failCountryCompletion = false;
            throw new Error('Temporary test failure');
          }
          if (['save_update', 'request_check', 'confirm_complete'].includes(action)) {
            if (row.updated_on !== updated_on) {
              Object.assign(row, { submitted: false, signed_off: false, signed_off_on: null });
            }
            Object.assign(row, { updated_on });
          }
          if (action === 'request_check' || action === 'confirm_complete') Object.assign(row, { submitted: true, signed_off: false, changes_requested: false });
          if (action === 'confirm_complete') row.actioned_on = actioned_on;
          if (action === 'approve_check') Object.assign(row, { submitted: true, signed_off: true, changes_requested: false, signed_off_on: '2026-10-01' });
          if (action === 'request_changes') Object.assign(row, { submitted: false, signed_off: false, changes_requested: true, signed_off_on: null, actioned_on: null, changes_note: changes_note?.trim() || null });
          if (action === 'cancel_check') Object.assign(row, { submitted: false, signed_off: false, changes_requested: false, signed_off_on: null });
          if (['save_update', 'request_check', 'confirm_complete'].includes(action)) row.review_note = review_note;
          row.status = 'up_to_date';
        }
        if (path === '/api/countries/sets' && options?.method === 'POST') {
          state.sets.push({ code: 's_test', name: options.body.name, sort_order: 30 });
        }
        if (path === '/api/countries/sets/s_test' && options?.method === 'POST') {
          state.sets.find((item) => item.code === 's_test').name = options.body.name;
        }
        if (path === '/api/countries/sets/s_test' && options?.method === 'DELETE') {
          state.sets = state.sets.filter((item) => item.code !== 's_test');
          state.countries.filter((row) => row.set_code === 's_test').forEach((row) => { row.set_code = 'N'; });
        }
        if (path === '/api/countries/staff' && options?.method === 'POST') {
          state.staff.push({ id: 3, name: options.body.name, user_id: null, account_name: null, country_count: 0 });
        }
        if (path === '/api/countries/staff/3/account') {
          const person = state.staff.find((item) => item.id === 3);
          person.user_id = options.body.user_id ? Number(options.body.user_id) : null;
          person.account_name = person.user_id ? 'Administrator' : null;
        }
        if (path === '/api/countries/staff/1' && options?.method === 'POST') {
          state.staff[0].name = options.body.name;
          state.countries.filter((row) => row.staff_id === 1).forEach((row) => { row.owner_label = options.body.name; });
        }
        if (path === '/api/countries/staff/3' && options?.method === 'DELETE') {
          state.staff = state.staff.filter((item) => item.id !== 3);
        }
        if (path === '/api/countries?view=mine') {
          state.manage = false;
          state.countries = state.countries.filter((row) => row.assignee_user_id === 2);
        }
        return { ok: true, data: structuredClone(state) };
      },
      toast: () => {},
      confirm: async () => { window.__countryConfirms += 1; return true; },
    };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
  assert.deepEqual(await page.locator('[data-country-view]').evaluateAll(buttons => buttons.map(button => button.dataset.countryView)),
    ['mine', 'all', 'manage', 'staff', 'sets']);
  assert.equal(await page.locator('[data-country-group-level="owner"]').count(), 2);
  assert.equal(await page.locator('[data-country-row]').count(), 0, 'Person groups should start collapsed.');
  assert.equal(await page.locator('[data-country-staff-page]').isVisible(), false, 'The staff roster should not sit inside Manage all.');
  const initialAnimations = await page.evaluate(() => window.__countryAnimations);
  assert.ok(initialAnimations > 0, 'The person groups should animate into the register.');
  await selectCountryView(page, 'staff');
  assert.equal(await page.locator('[data-country-staff-page]').isVisible(), true);
  assert.equal(await page.locator('[data-country-register]').isVisible(), false);
  assert.equal(await page.locator('[data-country-stats]').isVisible(), false);
  assert.equal(await page.locator('[data-country-staff-row]').count(), 2);
  await page.locator('[data-country-staff-link="1"] [name="user_id"]').selectOption('1');
  await page.locator('[data-country-staff-edit="1"]').click();
  const inlineName = page.locator('[data-country-staff-row="1"] [data-country-staff-rename="1"]');
  assert.equal(await inlineName.isVisible(), true, 'The pencil should edit the name on its card.');
  assert.equal(await page.locator('[data-country-staff-link="1"] [name="user_id"]').inputValue(), '1', 'Opening name edit should not discard an unsaved account choice.');
  await inlineName.locator('[name="name"]').fill('Unsaved name');
  await inlineName.locator('[name="name"]').press('Escape');
  assert.equal(await page.locator('[data-country-staff-row="1"] .countries-staff-identity strong').textContent(), 'Jon');
  await page.locator('[data-country-staff-edit="1"]').click();
  await page.locator('[data-country-staff-rename="1"] [name="name"]').fill('Jon Country Team');
  await page.locator('[data-country-staff-rename="1"] button[type="submit"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-staff-row="1"] .countries-staff-identity strong')?.textContent === 'Jon Country Team');
  const rename = await page.evaluate(() => window.__countryRequests.find((item) => item.path === '/api/countries/staff/1'));
  assert.equal(rename.body.name, 'Jon Country Team');
  assert.equal(await page.locator('[data-country-staff-link="1"] [name="user_id"]').inputValue(), '1', 'Saving a name should not discard a separate unsaved account choice.');
  assert.equal(await page.evaluate(() => window.__countryConfirms), 0, 'Inline name editing should not open a confirmation popup.');
  await page.locator('[data-country-staff-edit="1"]').click();
  await page.locator('[data-country-staff-rename="1"] [name="name"]').fill('Draft name in progress');
  await page.locator('[data-country-staff-new] [name="name"]').fill('Test Specialist');
  await page.locator('[data-country-staff-new] button[type="submit"]').click();
  await page.locator('[data-country-staff-row="3"]').waitFor();
  assert.equal(await page.locator('[data-country-staff-rename="1"] [name="name"]').inputValue(), 'Draft name in progress', 'Another roster update should not discard an inline name draft.');
  await page.locator('[data-country-staff-cancel="1"]').click();
  assert.equal(await page.locator('[data-country-staff-row]').count(), 3);
  await page.locator('[data-country-staff-link="3"] [name="user_id"]').selectOption('1');
  await page.locator('[data-country-staff-link="3"] button[type="submit"]').click();
  await page.locator('[data-country-staff-unlink="3"]').waitFor();
  await page.locator('[data-country-staff-unlink="3"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-country-staff-unlink="3"]'));
  await page.locator('[data-country-staff-delete="3"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-country-staff-row="3"]'));
  await selectCountryView(page, 'manage');
  assert.equal(await page.locator('[data-country-register]').isVisible(), true);
  assert.equal(await page.locator('[data-country-staff-page]').isVisible(), false);
  assert.equal(await page.locator('[data-country-staff-row]').count(), 0);
  assert.ok((await page.locator('[data-country-group="owner:staff:1"] .countries-group-name strong').textContent()).includes('Jon Country Team'));
  const jon = page.locator('[data-country-group="owner:staff:1"]');
  await jon.locator(':scope > [data-country-group-toggle]').click();
  await page.waitForFunction(() => {
    const body = document.querySelector('[data-country-group="owner:staff:1"] > [data-country-group-body]');
    return body && body.getAnimations().length === 0;
  });
  assert.equal(await jon.locator('[data-country-group-level="manager-set"]').count(), 2);
  await jon.locator('[data-country-group-level="manager-set"]').filter({ hasText: '3-month updates' }).click();
  await page.waitForFunction(() => {
    const toggle = [...document.querySelectorAll('[data-country-group-level="manager-set"]')].find((button) => button.textContent.includes('3-month updates'));
    const body = toggle?.parentElement.querySelector(':scope > [data-country-group-body]');
    return body && body.getAnimations().length === 0;
  });
  assert.equal(await page.locator('[data-country-row]').count(), 3);
  const colourByDate = await page.evaluate(() => {
    const first = document.querySelector('[data-country-row="1"] .countries-component-name').closest('.countries-component');
    const second = document.querySelector('[data-country-row="2"] .countries-component-name').closest('.countries-component');
    return {
      first: first.className, second: second.className,
      firstColour: getComputedStyle(first).backgroundColor,
      secondColour: getComputedStyle(second).backgroundColor,
      firstText: first.querySelector('small').textContent,
      secondText: second.querySelector('small').textContent,
    };
  });
  assert.ok(colourByDate.first.includes('up_to_date') && colourByDate.second.includes('up_to_date'));
  assert.equal(colourByDate.firstColour, colourByDate.secondColour, 'Checked and unchecked dates in the same range need the same colour.');
  assert.ok(colourByDate.firstText.includes('Up to date') && colourByDate.secondText.includes('Up to date'));
  const pendingPill = await page.evaluate(() => {
    const badge = document.querySelector('[data-country-row="1"] .countries-component-review-pending');
    const pendingNote = document.querySelector('[data-country-row="1"] .countries-component-review-note');
    const checkedNote = document.querySelector('[data-country-row="2"] .countries-component-review-note');
    return { label: badge?.getAttribute('aria-label'), icon: Boolean(badge?.querySelector('svg')),
      badgeColour: badge && getComputedStyle(badge).backgroundColor,
      badgeInk: badge && getComputedStyle(badge).color,
      pendingNote: pendingNote?.getAttribute('title'), checkedNote: checkedNote?.getAttribute('title') };
  });
  assert.equal(pendingPill.label, 'Check pending');
  assert.equal(pendingPill.icon, true);
  assert.equal(pendingPill.badgeColour, 'rgb(255, 240, 179)', 'Check pending must retain a yellow badge within its white halo.');
  assert.equal(pendingPill.badgeInk, 'rgb(142, 93, 13)', 'Check pending should keep its semantic amber drawing.');
  assert.deepEqual(await page.locator('[data-country-group-toggle] .countries-group-attention').allTextContents(),
    ['1 needs attention', '1 needs attention'], 'Manage all must count awaiting checks at both person and set level.');
  assert.ok(pendingPill.pendingNote.includes('Please check the wording'));
  assert.ok(pendingPill.checkedNote.includes('Reviewed wording'), 'A general Note should be indicated even after sign-off.');
  assert.ok(pendingPill.pendingNote.startsWith('Note:'), 'Existing notes should be labelled as general notes.');
  const checkedSymbol = page.locator('[data-country-row="2"] .countries-component-review-checked');
  assert.equal(await checkedSymbol.getAttribute('role'), 'img');
  assert.equal(await checkedSymbol.getAttribute('aria-label'), 'Checked');
  assert.equal(await checkedSymbol.locator('svg circle').count(), 1, 'Checked work needs a bold circled tick, not a text glyph.');
  assert.equal(await checkedSymbol.locator('svg path').count(), 1);
  assert.equal(await checkedSymbol.locator('svg').getAttribute('stroke-width'), '2.5');
  const desktopCards = await page.locator('[data-country-row]').evaluateAll((cards) => cards.map((card) => ({ x: card.offsetLeft, y: card.offsetTop })));
  assert.ok(desktopCards.every((card) => card.y === desktopCards[0].y), 'Desktop cards should sit side by side.');
  assert.ok(desktopCards[0].x < desktopCards[1].x && desktopCards[1].x < desktopCards[2].x);
  await page.locator('[data-country-toggle="1"]').click();
  const detail = page.locator('[data-country-detail="1"]');
  assert.equal(await detail.isVisible(), true);
  assert.ok(await page.evaluate(() => window.__countryAnimations) > initialAnimations, 'Opening a card should animate.');
  const work = detail.locator('[data-country-component="1:local_intel"]');
  assert.equal(await work.locator('[name="actioned_on"]').count(), 0, 'Ordinary updates and pending checks must not have a general Actioned on input.');
  assert.equal(await work.locator('[name="submitted"], [name="signed_off"]').count(), 0, 'Review states should not be editable checkboxes.');
  assert.equal(await work.getByLabel('Note', { exact: true }).evaluate((node) => node.closest('label').nextElementSibling?.classList.contains('countries-work-actions')), true,
    'The general Note should be directly above Save update / Request check.');
  assert.equal(await page.locator('[value="save_review_details"]').count(), 0, 'General notes must not need a separate review-details save.');
  await work.getByLabel('Note', { exact: true }).fill('General context');
  await work.locator('[value="save_update"]').click();
  assert.equal(await work.getByLabel('Note', { exact: true }).inputValue(), 'General context');
  const savedGeneralNote = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.equal(savedGeneralNote.body.review_note, 'General context', 'Save update should persist the general Note, including while a check is pending.');
  assert.equal(await work.locator('.countries-review-state').textContent(), 'Awaiting check');
  const panel = work.locator('[data-country-changes-panel]');
  assert.equal(await panel.isVisible(), false, 'Reviewer Note starts hidden until Request Changes is clicked.');
  const beforeChanges = await page.evaluate(() => ({ requests: window.__countryRequests.length, animations: window.__countryAnimations }));
  await work.locator('[data-country-request-changes]').click();
  await page.waitForFunction(() => document.activeElement?.getAttribute('name') === 'changes_note');
  assert.equal(await panel.isVisible(), true);
  assert.equal(await work.locator('[data-country-request-changes]').getAttribute('aria-expanded'), 'true');
  assert.ok(await page.evaluate(() => window.__countryAnimations) > beforeChanges.animations, 'Request Changes should animate open using the shared detail animation.');
  assert.equal(await page.evaluate(() => window.__countryRequests.length), beforeChanges.requests, 'Opening the section must not send a changes request.');
  await panel.locator('[name="changes_note"]').fill('Please correct the wording');
  await page.evaluate(async () => {
    document.querySelector('[data-country-search]').focus();
    document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  });
  assert.equal(await page.evaluate(() => window.__countryRequests.length), beforeChanges.requests, 'Live updates must not discard an open request draft after focus leaves the form.');
  assert.equal(await panel.locator('[name="changes_note"]').inputValue(), 'Please correct the wording');
  await panel.locator('[data-country-cancel-changes]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [data-country-changes-panel]')?.hidden === true);
  assert.equal(await work.locator('[data-country-request-changes]').getAttribute('aria-expanded'), 'false');
  assert.equal(await work.getByLabel('Note', { exact: true }).inputValue(), 'General context', 'Cancelling the section should preserve the unrelated Note draft.');
  assert.equal(await page.evaluate(() => window.__countryRequests.length), beforeChanges.requests, 'Cancelling the section must not change review state.');
  await work.locator('[data-country-request-changes]').click();
  await page.waitForFunction(() => document.activeElement?.getAttribute('name') === 'changes_note');
  await page.evaluate(() => { window.__failCountryChanges = true; });
  await work.locator('[value="request_changes"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [value="request_changes"]')?.disabled === false);
  assert.equal(await panel.isVisible(), true, 'A failed request must keep the section open for retry.');
  assert.equal(await panel.locator('[name="changes_note"]').inputValue(), 'Please correct the wording');
  await work.locator('[value="request_changes"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Changes requested');
  const changesRequest = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.equal(changesRequest.body.action, 'request_changes');
  assert.equal(Object.hasOwn(changesRequest.body, 'review_note'), false, 'Request Changes must not overwrite the separately saved general Note.');
  assert.equal(changesRequest.body.changes_note, 'Please correct the wording');
  assert.equal(Object.hasOwn(changesRequest.body, 'actioned_on'), false, 'Review actions must not overwrite the staff action date.');
  assert.equal(await page.locator('[data-country-row="1"] .countries-component-review-changes').count(), 1);
  const reviewerIcon = page.locator('[data-country-toggle="1"] .countries-component-review-note-changes');
  assert.equal(await reviewerIcon.getAttribute('aria-label'), 'Reviewer note available');
  assert.equal(await reviewerIcon.evaluate((node) => getComputedStyle(node).color), 'rgb(177, 68, 59)', 'The request-specific note icon must be red.');
  for (const width of [72, 90, 110, 150]) {
    const pair = await reviewerIcon.evaluate((note, width) => {
      const component = note.closest('.countries-component');
      component.style.width = `${width}px`;
      const review = component.querySelector('.countries-component-review-changes');
      const generalNote = component.querySelector('.countries-component-review-note:not(.countries-component-review-note-changes)');
      const reviewBox = review.getBoundingClientRect();
      const noteBox = note.getBoundingClientRect();
      return {
        reviewTop: reviewBox.top, noteTop: noteBox.top, gap: noteBox.left - reviewBox.right,
        adjacent: review.nextElementSibling === note && review.parentElement === note.parentElement,
        generalNoteSeparate: generalNote.parentElement !== note.parentElement,
      };
    }, width);
    assert.equal(pair.adjacent, true, 'Reviewer Note must be immediately next to the review symbol, before the general Note.');
    assert.equal(pair.generalNoteSeparate, true);
    assert.ok(Math.abs(pair.reviewTop - pair.noteTop) < .5, `The two review icons must stay on one line in a ${width}px tile.`);
    assert.ok(pair.gap >= 0 && pair.gap <= 4, 'The Reviewer Note must not be separated from its review symbol.');
  }
  await reviewerIcon.evaluate((note) => note.closest('.countries-component').style.removeProperty('width'));
  assert.equal(await work.locator('.countries-review-note-changes').textContent(), 'Reviewer note Please correct the wording');
  assert.equal(await work.locator('.countries-work-fields [name="actioned_on"]').count(), 0);
  const response = work.locator('[data-country-changes-response]');
  assert.equal(await response.locator('[data-country-response-body]').isVisible(), false, 'Requested changes must start collapsed.');
  assert.equal(await response.locator('[data-country-response-toggle]').getAttribute('aria-expanded'), 'false');
  const beforeResponseAnimation = await page.evaluate(() => window.__countryAnimations);
  await response.getByRole('button', { name: 'Requested changes', exact: true }).click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [data-country-response-body]')?.dataset.animating !== '1');
  assert.equal(await response.locator('[data-country-response-body]').isVisible(), true);
  assert.equal(await response.locator('[data-country-response-toggle]').getAttribute('aria-expanded'), 'true');
  assert.ok(await page.evaluate(() => window.__countryAnimations) > beforeResponseAnimation, 'The response must use the shared JavaScript expansion animation.');
  assert.equal(await response.locator('[name="actioned_on"]').count(), 1, 'The action date belongs only to the requested-changes response.');
  assert.equal(await work.locator('[value="request_check"]').count(), 0, 'Requested changes use Confirm complete, not an ordinary Request check.');
  assert.equal(await response.getByRole('button', { name: 'Confirm complete', exact: true }).count(), 1);
  const londonDate = await page.evaluate(() => new Intl.DateTimeFormat('en-CA', { timeZone: 'Europe/London', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date()));
  assert.equal(await response.locator('[name="actioned_on"]').inputValue(), londonDate);
  assert.equal(await response.locator('[name="actioned_on"]').getAttribute('max'), londonDate);
  assert.equal(await work.getByLabel('Note', { exact: true }).inputValue(), 'General context');
  await page.locator('[data-country-filter]').selectOption('changes_requested');
  assert.equal(await page.locator('[data-country-row]').count(), 1, 'Changes requested should filter to affected countries.');
  assert.equal(await page.locator('[data-country-row="1"]').count(), 1);
  await page.locator('[data-country-filter]').selectOption('all');
  await work.locator('[value="cancel_check"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Not sent for checking');
  const cancelled = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.deepEqual(cancelled.body, { action: 'cancel_check' }, 'Cancelling should not overwrite the saved reviewer note or staff date.');
  assert.equal(await work.locator('[value="cancel_check"]').count(), 0, 'The cancel action should disappear once there is no active check.');
  await work.locator('[value="request_check"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Awaiting check');
  assert.equal(await work.locator('[value="cancel_check"]').count(), 1, 'Managers should also be able to cancel an awaiting check.');
  const request = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.equal(request.body.action, 'request_check');
  assert.equal(request.body.updated_on, '2026-09-01');
  assert.equal(Object.hasOwn(request.body, 'actioned_on'), false, 'Ordinary Request check must not write a completion date.');
  assert.equal(await reviewerIcon.count(), 0, 'A past request note must not appear as an active reviewer note after resubmission.');
  await work.locator('[data-country-request-changes]').click();
  await page.waitForFunction(() => document.activeElement?.getAttribute('name') === 'changes_note');
  assert.equal(await panel.locator('[name="changes_note"]').inputValue(), '', 'New change requests must not prefill an old reviewer note.');
  await work.locator('[value="request_changes"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Changes requested');
  const optionalRequest = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.equal(optionalRequest.body.changes_note, '', 'Reviewer Note is optional.');
  assert.equal(await reviewerIcon.count(), 0, 'A request without a note should not show a red note icon.');
  await work.locator('[value="cancel_check"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Not sent for checking');
  await work.locator('[value="request_check"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Awaiting check');
  await page.setViewportSize({ width: 390, height: 844 });
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const beforeChangesReducedMotion = await page.evaluate(() => window.__countryAnimations);
  await work.locator('[data-country-request-changes]').click();
  await page.waitForFunction(() => document.activeElement?.getAttribute('name') === 'changes_note');
  assert.equal(await page.evaluate(() => window.__countryAnimations), beforeChangesReducedMotion, 'The section should respect reduced-motion preferences.');
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'The expanded Request Changes section should fit on mobile.');
  await panel.locator('[data-country-cancel-changes]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [data-country-changes-panel]')?.hidden === true);
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await work.locator('[name="review_note"]').fill('Checked against the profile');
  await work.locator('[value="save_update"]').click();
  assert.equal(await work.locator('[name="review_note"]').inputValue(), 'Checked against the profile');
  await work.locator('[value="approve_check"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Checked');
  const approved = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.equal(approved.body.action, 'approve_check');
  assert.equal(Object.hasOwn(approved.body, 'review_note'), false);
  assert.equal(await work.locator('[name="review_note"]').inputValue(), 'Checked against the profile', 'Approval must preserve the Note saved with Save update.');
  assert.equal(Object.hasOwn(approved.body, 'changes_note'), false, 'Approval must not write the request-specific note.');
  assert.equal(Object.hasOwn(approved.body, 'actioned_on'), false);
  assert.equal(await work.locator('.countries-review-state .countries-component-review-checked').count(), 1, 'Expanded checked work uses the same circled tick.');
  await selectCountryView(page, 'sets');
  assert.equal(await page.locator('[data-country-sets-page]').isVisible(), true);
  assert.equal(await page.locator('[data-country-register]').isVisible(), false);
  assert.equal(await page.locator('[data-country-stats]').isVisible(), false);
  await page.locator('[data-country-new-set] [name="name"]').fill('European profiles');
  await page.locator('[data-country-new-set] button[type="submit"]').click();
  await page.locator('[data-country-set-card="s_test"]').waitFor();
  await page.locator('[data-country-set-edit="s_test"]').click();
  await page.locator('[data-country-set-rename="s_test"] [name="name"]').fill('Europe and nearby');
  await page.locator('[data-country-set-rename="s_test"] button[type="submit"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-set-card="s_test"] strong')?.textContent === 'Europe and nearby');
  await selectCountryView(page, 'manage');
  await page.locator('[data-country-add]').click();
  await page.locator('[data-country-new] [name="name"]').fill('Test Country');
  await page.locator('[data-country-new] [name="staff_id"]').selectOption('1');
  await page.locator('[data-country-new] [name="set_code"]').selectOption('s_test');
  await page.locator('[data-country-new] [name="cycle_months"]').selectOption('6');
  await page.locator('[data-country-new] button[type="submit"]').click();
  const create = await page.evaluate(() => window.__countryRequests.find((item) => item.path === '/api/countries'));
  assert.equal(create.body.name, 'Test Country');
  assert.equal(create.body.staff_id, '1');
  assert.equal(create.body.set_code, 's_test');
  assert.equal(create.body.cycle_months, '6');
  await page.locator('[data-country-set-filter]').selectOption('B');
  assert.equal(await page.locator('[data-country-group][data-country-set="B"]').count(), 1, 'Set filtering should leave only that set.');
  assert.equal(await page.locator('[data-country-row]').count(), 1);
  await page.locator('[data-country-set-filter]').selectOption('all');
  await selectCountryView(page, 'sets');
  await page.locator('[data-country-set-delete="s_test"]').click();
  await page.waitForFunction(() => !document.querySelector('[data-country-set-card="s_test"]'));
  await selectCountryView(page, 'manage');
  const beforeFilter = await page.evaluate(() => window.__countryAnimations);
  await page.locator('[data-country-search]').fill('Albania');
  assert.equal(await page.locator('[data-country-row]').count(), 1);
  assert.ok(await page.evaluate(() => window.__countryAnimations) > beforeFilter, 'Filtering should animate the card layout.');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const beforeReducedMotion = await page.evaluate(() => window.__countryAnimations);
  await page.locator('[data-country-search]').fill('Algeria');
  assert.equal(await page.evaluate(() => window.__countryAnimations), beforeReducedMotion, 'Reduced-motion users should not get card animations.');
  await page.locator('[data-country-search]').fill('');
  assert.equal(await page.locator('[data-country-row]').count(), 3, 'Expanded folders should survive filtering.');
  await page.setViewportSize({ width: 390, height: 844 });
  const mobile = await page.evaluate(() => ({
    pageWidth: document.documentElement.scrollWidth,
    viewport: window.innerWidth,
    listScrolls: document.querySelector('.countries-list-scroll').scrollWidth > document.querySelector('.countries-list-scroll').clientWidth,
    cards: [...document.querySelectorAll('[data-country-row]')].map((card) => ({ x: card.offsetLeft, y: card.offsetTop })),
  }));
  assert.ok(mobile.pageWidth <= mobile.viewport + 1, 'The card register should not widen the mobile page.');
  assert.equal(mobile.listScrolls, false);
  assert.ok(mobile.cards.every((card) => card.x === mobile.cards[0].x), 'Mobile cards should form one column.');
  assert.ok(mobile.cards[0].y < mobile.cards[1].y && mobile.cards[1].y < mobile.cards[2].y);
  await selectCountryView(page, 'staff');
  const mobileStaff = await page.evaluate(() => ({
    pageWidth: document.documentElement.scrollWidth,
    viewport: window.innerWidth,
    cards: [...document.querySelectorAll('[data-country-staff-row]')].map((card) => ({ x: card.offsetLeft, y: card.offsetTop })),
  }));
  assert.ok(mobileStaff.pageWidth <= mobileStaff.viewport + 1, 'The Countries staff view should not widen the mobile page.');
  assert.equal(mobileStaff.cards.length, 2);
  assert.equal(mobileStaff.cards[0].x, mobileStaff.cards[1].x, 'Countries staff should form one mobile column.');
  assert.ok(mobileStaff.cards[0].y < mobileStaff.cards[1].y);
  await page.locator('[data-country-staff-edit="1"]').click();
  const mobileEditWidth = await page.evaluate(() => ({ page: document.documentElement.scrollWidth, viewport: window.innerWidth }));
  assert.ok(mobileEditWidth.page <= mobileEditWidth.viewport + 1, 'Inline name editing should fit on mobile.');
  await page.locator('[data-country-staff-cancel="1"]').click();
  await selectCountryView(page, 'mine');
  await page.waitForFunction(() => document.querySelector('[data-country-title]')?.textContent === 'Assigned to you');
  assert.equal(await page.locator('[data-country-group-level="owner"]').count(), 0, 'My countries should not repeat the owner level.');
  assert.equal(await page.locator('[data-country-group-level="mine-set"]').count(), 2);
  assert.equal(await page.locator('[data-country-row]').count(), 0, 'My set groups should start collapsed.');
  await page.locator('[data-country-group-level="mine-set"]').filter({ hasText: '3-month updates' }).click();
  await page.locator('[data-country-toggle="1"]').click();
  const mineWork = page.locator('[data-country-component="1:local_intel"]');
  assert.equal(await mineWork.locator('[value="approve_check"], [value="request_changes"]').count(), 0,
    'The staff view must not expose manager review actions.');
  assert.equal(await mineWork.locator('[value="cancel_check"]').count(), 0,
    'The staff view must not expose cancel check.');
  assert.equal(await mineWork.locator('[value="request_check"]').count(), 1,
    'Previously checked work should still be able to request a new check.');
  assert.equal(await mineWork.locator('[name="actioned_on"]').count(), 0, 'Checked work shows no general completion input.');
  await mineWork.getByLabel('Note', { exact: true }).fill('Staff context');
  await mineWork.locator('[name="updated_on"]').fill('2026-09-29');
  await mineWork.locator('[value="save_update"]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [name="updated_on"]')?.value === '2026-09-29'
    && document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Not sent for checking');
  const staffSave = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.equal(Object.hasOwn(staffSave.body, 'actioned_on'), false, 'Save update must not write a completion date.');
  assert.equal(staffSave.body.review_note, 'Staff context', 'Assigned staff should save their general Note with their work.');
  await mineWork.locator('[value="request_check"]').click();
  const staffRequest = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.deepEqual(Object.keys(staffRequest.body).sort(), ['action', 'review_note', 'updated_on'],
    'Ordinary Request check saves the work date and general Note without a completion date or Reviewer Note.');
  await page.evaluate(() => {
    Object.assign(window.__countryState.countries[0].components.local_intel, {
      submitted: false, signed_off: false, signed_off_on: null, changes_requested: true, actioned_on: null,
      changes_note: 'Please correct the wording',
    });
    document.querySelector('[data-country-search]').focus();
    document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update'));
  });
  const mineResponse = mineWork.locator('[data-country-changes-response]');
  await mineResponse.locator('[data-country-response-toggle]').waitFor();
  assert.equal(await mineResponse.locator('[data-country-response-body]').isVisible(), false);
  await mineResponse.getByRole('button', { name: 'Requested changes', exact: true }).click();
  await mineResponse.locator('[name="actioned_on"]').waitFor();
  assert.equal(await mineResponse.locator('[name="actioned_on"]').isEnabled(), true);
  assert.equal(await mineWork.locator('[value="request_check"]').count(), 0);
  assert.equal(await mineWork.locator('[value="approve_check"], [value="request_changes"], [value="cancel_check"]').count(), 0);
  await mineResponse.locator('[name="actioned_on"]').fill('2026-09-29');
  const beforeResponseLiveUpdate = await page.evaluate(() => window.__countryRequests.length);
  await page.evaluate(async () => {
    document.querySelector('[data-country-search]').focus();
    document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    await new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(resolve)));
  });
  assert.equal(await page.evaluate(() => window.__countryRequests.length), beforeResponseLiveUpdate, 'An open completion draft must not be discarded by live updates after focus leaves it.');
  assert.equal(await mineResponse.locator('[name="actioned_on"]').inputValue(), '2026-09-29');
  await page.emulateMedia({ reducedMotion: 'reduce' });
  const beforeResponseReducedMotion = await page.evaluate(() => window.__countryAnimations);
  await mineResponse.locator('[data-country-response-toggle]').click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [data-country-response-body]')?.hidden === true);
  await mineResponse.locator('[data-country-response-toggle]').click();
  assert.equal(await page.evaluate(() => window.__countryAnimations), beforeResponseReducedMotion, 'The response should respect reduced motion when closing and reopening.');
  assert.equal(await mineResponse.locator('[name="actioned_on"]').inputValue(), '2026-09-29', 'Toggling must not lose the response date.');
  await page.emulateMedia({ reducedMotion: 'no-preference' });
  await mineWork.locator('[value="save_update"]').click();
  const savedWhileReturned = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.deepEqual(Object.keys(savedWhileReturned.body).sort(), ['action', 'review_note', 'updated_on']);
  assert.equal(await mineWork.locator('.countries-review-state').textContent(), 'Changes requested', 'Saving work must not implicitly confirm completion.');
  await mineResponse.locator('[name="actioned_on"]').fill('2026-09-29');
  await page.evaluate(() => { window.__failCountryCompletion = true; });
  await mineResponse.getByRole('button', { name: 'Confirm complete', exact: true }).click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] [value="confirm_complete"]')?.disabled === false);
  assert.equal(await mineResponse.locator('[name="actioned_on"]').inputValue(), '2026-09-29', 'A failed completion keeps the entered response date for retry.');
  assert.equal(await mineWork.locator('.countries-review-state').textContent(), 'Changes requested');
  await mineResponse.getByRole('button', { name: 'Confirm complete', exact: true }).click();
  await page.waitForFunction(() => document.querySelector('[data-country-component="1:local_intel"] .countries-review-state')?.textContent === 'Awaiting check');
  const completion = await page.evaluate(() => window.__countryRequests.filter((item) => item.path.includes('/components/')).at(-1));
  assert.deepEqual(completion.body, { action: 'confirm_complete', updated_on: '2026-09-29', actioned_on: '2026-09-29', review_note: 'Staff context' });
  assert.equal(await mineWork.locator('[name="actioned_on"], [value="confirm_complete"]').count(), 0, 'The completion response becomes read-only once sent back for checking.');
  assert.equal(await mineResponse.locator('[data-country-response-body]').isVisible(), false, 'The completed response should return to a compact collapsed summary.');
  await mineResponse.getByRole('button', { name: 'Completed changes', exact: true }).click();
  assert.equal(await mineResponse.locator('.countries-actioned-on').textContent(), 'Actioned on 29 Sept 2026');
  assert.equal(await mineResponse.locator('.countries-review-note-changes').textContent(), 'Reviewer note Please correct the wording', 'The reviewer can still see which requested changes were completed.');
  assert.equal(await page.locator('[data-country-row="1"] .countries-component-review-changes').count(), 0);
  assert.equal(await page.locator('[data-country-row="1"] .countries-component-review-checked').count(), 0, 'Confirm complete is a response, not a manager sign-off.');
  assert.equal(await page.locator('[data-country-row="1"] .countries-component-review-pending').count(), 1);
  assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'The completion response must fit on mobile.');
  assert.ok((await page.locator('[data-country-row="1"] .countries-component').first().getAttribute('title')).includes('actioned 29 Sept 2026'));

  const setPage = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const setErrors = [];
  setPage.on('pageerror', (error) => setErrors.push(error.message));
  await setPage.setContent(`<!doctype html><html><body>${fixture('manage')}</body></html>`);
  await setPage.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await setPage.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  await setPage.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await setPage.evaluate(() => {
    history.replaceState = () => {};
    const state = JSON.parse(document.querySelector('#countries-initial-data').textContent);
    window.__setRequests = [];
    window.__setConfirms = 0;
    window.ERCHub = { ...window.ERCHub,
      api: async (path, options) => {
        window.__setRequests.push({ path, method: options?.method, body: options?.body });
        if (path === '/api/countries' && options?.method === 'POST') {
          const staff = state.staff.find((person) => person.id === Number(options.body.staff_id));
          state.countries.push({ ...structuredClone(state.countries[0]), ...options.body,
            id: 6, staff_id: staff?.id || null, assignee_user_id: staff?.user_id || null,
            owner_label: staff?.name || 'Unassigned', cycle_months: options.body.cycle_months ? Number(options.body.cycle_months) : null });
        }
        const match = path.match(/^\/api\/countries\/(\d+)$/);
        if (match && options?.method === 'POST') {
          const row = state.countries.find((item) => item.id === Number(match[1]));
          const staff = state.staff.find((person) => person.id === Number(options.body.staff_id));
          Object.assign(row, options.body, { staff_id: staff?.id || null, assignee_user_id: staff?.user_id || null,
            owner_label: staff?.name || 'Unassigned', cycle_months: options.body.cycle_months ? Number(options.body.cycle_months) : null });
        }
        if (match && options?.method === 'DELETE') state.countries = state.countries.filter((item) => item.id !== Number(match[1]));
        return { ok: true, data: structuredClone(state) };
      },
      toast: () => {},
      confirm: async () => { window.__setConfirms += 1; return true; },
    };
  });
  await setPage.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
  await selectCountryView(setPage, 'sets');
  await setPage.locator('[data-country-sets-page]').waitFor({ state: 'visible' });
  assert.equal(await setPage.locator('[data-country-set-card]').count(), 3);
  await setPage.locator('[data-country-set-expand="A"]').click();
  assert.equal(await setPage.locator('[data-country-set-card="A"] [data-country-set-member]').count(), 3);
  await setPage.locator('[data-country-set-search]').fill('Albania');
  assert.equal(await setPage.locator('[data-country-set-card="A"] [data-country-set-member]:visible').count(), 1);
  await setPage.locator('[data-country-set-search]').fill('');
  await setPage.locator('[data-country-set-edit-country="2"]').click();
  await setPage.locator('[data-country-set-card-body] [data-country-assignment="2"] [name="staff_id"]').selectOption('2');
  await setPage.locator('[data-country-set-card-body] [data-country-assignment="2"] [name="set_code"]').selectOption('B');
  await setPage.locator('[data-country-set-card-body] [data-country-assignment="2"] [name="cycle_months"]').selectOption('6');
  await setPage.locator('[data-country-set-card-body] [data-country-assignment="2"] button[type="submit"]').click();
  await setPage.waitForFunction(() => !document.querySelector('[data-country-set-card="A"] [data-country-set-member="2"]'));
  const assignment = await setPage.evaluate(() => window.__setRequests.find((item) => item.path === '/api/countries/2' && item.body?.set_code === 'B'));
  assert.equal(assignment.body.staff_id, '2', 'Assignment and set change should save together.');
  await setPage.locator('[data-country-set-expand="B"]').click();
  assert.equal(await setPage.locator('[data-country-set-card="B"] [data-country-set-member="2"]').count(), 1);
  await setPage.locator('[data-country-set-remove-country="2"]').click();
  await setPage.waitForFunction(() => !document.querySelector('[data-country-set-card="B"] [data-country-set-member="2"]'));
  const ungroup = await setPage.evaluate(() => window.__setRequests.find((item) => item.path === '/api/countries/2' && item.body?.set_code === 'N'));
  assert.equal(ungroup.body.cycle_months, 6, 'Removing from a set must retain the update cycle.');
  await setPage.locator('[data-country-set-expand="N"]').click();
  assert.equal(await setPage.locator('[data-country-set-card="N"] [data-country-set-member="2"]').count(), 1);
  await setPage.locator('[data-country-set-expand="A"]').click();
  await setPage.locator('[data-country-set-add-country="A"]').click();
  assert.equal(await setPage.locator('[data-country-set-new] [name="set_code"]').inputValue(), 'A');
  await setPage.locator('[data-country-set-new] [name="name"]').fill('Test Islands');
  await setPage.locator('[data-country-set-new] [name="staff_id"]').selectOption('1');
  await setPage.locator('[data-country-set-new] button[type="submit"]').click();
  await setPage.locator('[data-country-set-card="A"] [data-country-set-member="6"]').waitFor();
  await setPage.locator('[data-country-set-delete-country="6"]').click();
  await setPage.waitForFunction(() => !document.querySelector('[data-country-set-member="6"]'));
  assert.equal(await setPage.evaluate(() => window.__setConfirms), 1, 'Permanent deletion needs confirmation.');
  assert.equal(await setPage.evaluate(() => getComputedStyle(document.querySelector('[data-country-set-filter]')).appearance), 'none', 'Selects should use the consistent drawn arrow.');
  assert.equal(await setPage.locator('[data-country-set-expand="A"] svg').count(), 1, 'Set chevrons should be drawn icons.');
  await setPage.setViewportSize({ width: 390, height: 844 });
  const setMobile = await setPage.evaluate(() => ({ page: document.documentElement.scrollWidth, viewport: innerWidth }));
  assert.ok(setMobile.page <= setMobile.viewport + 1, 'The expanded set manager should fit on mobile.');
  assert.deepEqual(setErrors, []);

  const directSets = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  await directSets.setContent(`<!doctype html><html><body>${fixture('sets')}</body></html>`);
  await directSets.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await directSets.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  await directSets.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await directSets.evaluate(() => { window.ERCHub = { ...window.ERCHub, api: async () => ({}), toast: () => {}, confirm: async () => true }; });
  await directSets.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
  assert.equal(await directSets.locator('[data-country-sets-page]').isVisible(), true, 'A direct sets-view link should open Manage sets.');
  assert.equal(await directSets.locator('[data-country-register]').isVisible(), false);
  assert.equal(await directSets.locator('[data-country-set-card]').count(), 3);

  const directStaff = await browser.newPage({ viewport: { width: 1440, height: 900 } });
  const directErrors = [];
  directStaff.on('pageerror', (error) => directErrors.push(error.message));
  await directStaff.setContent(`<!doctype html><html><body>${fixture('staff')}</body></html>`);
  await directStaff.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await directStaff.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  await directStaff.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await directStaff.evaluate(() => { window.ERCHub = { ...window.ERCHub, api: async () => ({}), toast: () => {}, confirm: async () => true }; });
  await directStaff.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
  assert.equal(await directStaff.locator('[data-country-staff-page]').isVisible(), true, 'A direct staff-view link should open the roster.');
  assert.equal(await directStaff.locator('[data-country-register]').isVisible(), false);
  assert.equal(await directStaff.locator('[data-country-staff-row]').count(), 2);
  const readonlyPage = await browser.newPage({ viewport: { width: 390, height: 844 } });
  readonlyPage.on('pageerror', (error) => errors.push(error.message));
  await readonlyPage.setContent(fixture('mine'));
  await readonlyPage.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await readonlyPage.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  await readonlyPage.addScriptTag({ path: resolve(root, "public/assets/app.js") });
  await readonlyPage.evaluate(() => {
    history.replaceState = () => {};
    document.querySelector('[data-countries-root]').dataset.readOnly = '1';
    const data = JSON.parse(document.querySelector('#countries-initial-data').textContent);
    data.can_manage = data.manage = false;
    Object.assign(data.countries[0].components.local_intel, {
      actioned_on: '2026-09-29', changes_requested: true, review_note: 'General <context>', changes_note: 'Please correct <wording>',
    });
    document.querySelector('#countries-initial-data').textContent = JSON.stringify(data);
    window.ERCHub = { ...window.ERCHub, api: async () => { throw new Error('Read-only users must not save.'); }, toast: () => {}, confirm: async () => true };
  });
  await readonlyPage.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
  await readonlyPage.locator('[data-country-search]').fill('Afghanistan');
  await readonlyPage.locator('[data-country-toggle="1"]').click();
  const readonlyWork = readonlyPage.locator('[data-country-component="1:local_intel"]');
  assert.equal(await readonlyWork.locator('[data-country-response-body]').isVisible(), false);
  await readonlyWork.getByRole('button', { name: 'Requested changes', exact: true }).click();
  assert.equal(await readonlyWork.locator('.countries-actioned-on').textContent(), 'Actioned on 29 Sept 2026');
  assert.equal(await readonlyWork.locator('[name="actioned_on"]').count(), 0, 'Observers see the saved date without an editing control.');
  assert.equal(await readonlyWork.locator('[value="save_update"], [value="request_check"], [value="confirm_complete"], [value="approve_check"]').count(), 0);
  assert.equal(await readonlyWork.locator('[data-country-request-changes], [name="review_note"], [name="changes_note"]').count(), 0, 'Observers should see notes without manager editing controls.');
  assert.equal(await readonlyWork.locator('.countries-review-note:not(.countries-review-note-changes)').textContent(), 'Note General <context>');
  assert.equal(await readonlyWork.locator('.countries-review-note-changes').textContent(), 'Reviewer note Please correct <wording>');
  assert.equal(await readonlyWork.locator('context, wording').count(), 0, 'Both kinds of note must be escaped as text.');
  assert.ok(await readonlyPage.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'The read-only response must still fit on mobile.');
  assert.deepEqual(directErrors, []);
  assert.deepEqual(errors, []);
  console.log('Countries nesting, staff roster, inline editing, requested-changes completion, review handoff and read-only/mobile browser checks passed.');
} finally {
  await browser.close();
}
