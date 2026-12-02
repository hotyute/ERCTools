import assert from 'node:assert/strict';
import { selectCountryView } from './countries-test-helpers.mjs';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = (manager = true, view = manager ? 'manage' : 'mine', observer = false) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/countries_fixture.php')], {
  encoding: 'utf8', env: { ...process.env, COUNTRY_VIEW: view, COUNTRY_CAN_MANAGE: manager ? '1' : '0', COUNTRY_OBSERVER: observer ? '1' : '0' },
});
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
async function initialise(page) {
  await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
  await page.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
  await page.evaluate(() => { document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0'; });
  await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
  await page.evaluate(() => {
    const data = JSON.parse(document.querySelector('#countries-initial-data').textContent);
    if (data.can_manage && !data.directory) {
      const names = ['Zulu', 'brazil', 'Åland Islands', 'Albania', 'Albania'];
      data.countries.forEach((row, index) => { row.name = names[index]; });
      data.countries[2].owner_label = 'Mick';
      data.countries[2].staff_id = 2;
      data.countries[2].assignee_user_id = 3;
      data.countries[1].components.local_intel.status = 'overdue';
      data.countries[1].components.local_intel.due_on = '2020-01-01';
      data.countries[0].components.local_intel.submitted = true;
      data.countries.push({ ...structuredClone(data.countries[0]), id: 6, name: '<b>New & Country</b>', owner_label: 'Manager & QA' });
    }
    window.__countries = data;
    window.__originalOrder = data.countries.map((row) => row.id);
    window.__writes = [];
    window.__pendingCountryViews = [];
    window.__viewAnimations = 0;
    const animate = Element.prototype.animate;
    Element.prototype.animate = function (...args) {
      window.__viewAnimations += 1;
      return animate.apply(this, args);
    };
    document.querySelector('#countries-initial-data').textContent = JSON.stringify(data);
    window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path, options) => {
      if (options?.method === 'POST') {
        window.__writes.push({ path, body: options.body });
        const [id, key] = path.match(/countries\/(\d+)\/components\/(\w+)/).slice(1);
        Object.assign(data.countries.find((row) => row.id === Number(id)).components[key], options.body);
      }
      const response = structuredClone(data);
      if (path.includes('view=mine')) { response.manage = false; response.countries = response.countries.filter((row) => row.assignee_user_id === 2); }
      if (path.includes('view=all')) {
        response.manage = false; response.directory = true;
        response.countries = response.countries.map(({id, name, owner_label, set_code}) => ({id, name, owner_label, set_code}));
        if (!data.can_manage && !response.countries.some(row => row.id === 5)) response.countries.push({id:5, name:'Argentina', owner_label:'Mick', set_code:'N'});
        for (const key of ['stats', 'users', 'staff', 'source_conflicts']) response[key] = [];
      }
      if (window.__failCountryView === path) {
        window.__failCountryView = null;
        throw new Error('Temporary directory failure');
      }
      if (window.__deferCountryViews && !options?.method) {
        return new Promise(resolve => window.__pendingCountryViews.push({path, resolve: () => resolve({data:response})}));
      }
      return { data: response };
    } };
  });
  await page.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
}
const rowIds = (page) => page.locator('[data-country-row]').evaluateAll((rows) => rows.map((row) => Number(row.dataset.countryRow)));

try {
  for (const [width, motion] of [[1440, 'no-preference'], [390, 'no-preference'], [1024, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height: 960 }, reducedMotion: motion });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://countries-view.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture() }));
    await page.goto('https://countries-view.test/tools/countries?view=manage');
    await initialise(page);
    const picker = page.locator('[data-country-layout]');
    assert.equal(await picker.inputValue(), 'grouped');
    assert.equal(await page.locator('[data-country-stat-filter]').evaluateAll(buttons =>
      buttons.length === 3 && buttons.every(button => button.scrollWidth <= button.clientWidth + 1)), true,
    'Summary filters should fit at each viewport.');
    assert.equal(await page.locator('[data-country-row]').count(), 0, 'The existing grouped view must stay collapsed by default.');
    await picker.selectOption('alphabetical');
    const expected = await page.evaluate(() => {
      const order = new Intl.Collator('en-GB', { sensitivity: 'base', numeric: true });
      return [...window.__countries.countries].sort((left, right) => order.compare(left.name, right.name)
        || order.compare(left.owner_label, right.owner_label) || left.id - right.id).map((row) => row.id);
    });
    assert.deepEqual(await rowIds(page), expected);
    assert.equal(await page.locator('[data-country-group]').count(), 0, 'Alphabetical must be flat, not grouped by owner or set.');
    assert.deepEqual(await page.evaluate(() => window.__countries.countries.map((row) => row.id)), await page.evaluate(() => window.__originalOrder), 'Sorting the view must not mutate API data.');
    assert.match(await page.locator('[data-country-row="5"] .countries-list-context').textContent(), /Mick · No set/);
    assert.equal(await page.locator('[data-country-row="6"] .countries-country-cell strong').textContent(), '<b>New & Country</b>', 'Country names must remain escaped text.');
    assert.equal(await page.locator('[data-country-row="2"]').getAttribute('class').then((value) => value.includes('overdue')), true);
    await page.locator('[data-country-search]').fill('Mick');
    assert.deepEqual(await rowIds(page), [3, 5]);
    await page.locator('[data-country-search]').fill('');
    await page.locator('[data-country-set-filter]').selectOption('B');
    assert.deepEqual(await rowIds(page), [4]);
    await page.locator('[data-country-set-filter]').selectOption('all');
    await page.locator('[data-country-filter]').selectOption('awaiting_review');
    assert.deepEqual(await rowIds(page), [6, 1]);
    await page.locator('[data-country-filter]').selectOption('all');
    await page.locator('[data-country-toggle="1"]').click();
    await page.waitForFunction(() => document.querySelector('[data-country-detail="1"]').getAnimations().length === 0);
    const form = page.locator('[data-country-component="1:local_intel"]');
    await form.locator('[name="updated_on"]').fill('2026-10-01');
    await form.locator('[name="review_note"]').fill('Unfinished general note');
    await form.locator('[data-country-request-changes]').click();
    await form.locator('[name="changes_note"]').fill('Unfinished review note');
    await picker.selectOption('grouped');
    assert.deepEqual(await page.locator('[data-country-set="A"] [data-country-row]').evaluateAll((rows) => rows.map((row) => Number(row.dataset.countryRow))), [1, 2, 6], 'Alphabetical sorting must not change the grouped source order.');
    assert.equal(await form.locator('[name="review_note"]').inputValue(), 'Unfinished general note');
    assert.equal(await form.locator('[name="changes_note"]').inputValue(), 'Unfinished review note');
    assert.equal(await form.locator('[name="updated_on"]').inputValue(), '2026-10-01');
    assert.equal(await form.locator('[data-country-changes-panel]').isVisible(), true);
    await picker.selectOption('alphabetical');
    assert.equal(await form.locator('[name="review_note"]').inputValue(), 'Unfinished general note');
    assert.equal(await form.locator('[data-country-request-changes]').getAttribute('aria-expanded'), 'true');
    assert.equal(await page.evaluate(() => window.__writes.length), 0, 'Changing layout must not save work or send a review.');
    await form.locator('[value="save_update"]').click();
    await page.waitForFunction(() => window.__writes.length === 1);
    assert.equal((await page.evaluate(() => window.__writes))[0].body.review_note, 'Unfinished general note');
    await form.locator('[data-country-cancel-changes]').click();
    await page.locator('[data-country-toggle="1"]').click();
    await page.waitForFunction(() => !document.querySelector('[data-country-detail="1"]'));
    await page.evaluate(() => {
      window.__stableCountry = document.querySelector('[data-country-row="3"]');
      window.__countries.countries[1].name = 'Aardvark';
      document.querySelector('[data-countries-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-country-row="2"] .countries-country-cell strong').textContent === 'Aardvark');
    assert.deepEqual(await rowIds(page), [6, 2, 3, 4, 5, 1]);
    assert.equal(await page.evaluate(() => window.__stableCountry === document.querySelector('[data-country-row="3"]')), true, 'Unchanged countries must retain their nodes on live updates.');
    await selectCountryView(page, 'mine');
    await page.waitForFunction(() => document.querySelector('[data-country-title]').textContent === 'Assigned to you');
    assert.equal(await page.locator('[data-country-layout-picker]').isVisible(), false);
    assert.equal(await page.locator('.countries-alphabetical-list').count(), 0);
    await selectCountryView(page, 'manage');
    await page.waitForSelector('.countries-alphabetical-list');
    assert.equal(await picker.inputValue(), 'alphabetical');
    await page.reload();
    await initialise(page);
    assert.equal(await picker.inputValue(), 'alphabetical', 'The selected layout must survive a refresh in this tab.');
    const bounds = await page.locator('[data-country-row]').evaluateAll((rows) => rows.map((row) => {
      const rect = row.getBoundingClientRect(); return { left: rect.left, right: rect.right };
    }));
    assert.ok(bounds.every((rect) => rect.left >= 0 && rect.right <= width + 1), 'List rows must not overflow the viewport.');
    assert.equal(await page.locator('[data-country-layout]').evaluate((select) => getComputedStyle(select).appearance), 'none');
    assert.equal(await page.locator('.countries-alphabetical-list').evaluate((list) => getComputedStyle(list).gridTemplateColumns.split(' ').length), 1);
    const writesBeforeDirectory = await page.evaluate(() => window.__writes.length);
    await page.locator('[data-country-filter]').selectOption('overdue');
    await selectCountryView(page, 'all');
    await page.waitForSelector('.countries-directory-table');
    assert.deepEqual(await rowIds(page), expected, 'Directory rows must be alphabetical and ignore a hidden work-status filter.');
    assert.equal(await page.locator('[data-country-view="all"]').getAttribute('aria-selected'), 'true');
    assert.equal(await page.locator('[data-country-layout-picker]').isVisible(), false);
    assert.equal(await page.locator('[data-country-filter]').isVisible(), false);
    assert.equal(await page.locator('[data-country-stats]').isVisible(), false);
    assert.equal(await page.locator('[data-country-add]').isVisible(), false);
    assert.equal(await page.locator('[data-country-list] form, [data-country-toggle], .countries-card-components').count(), 0, 'The directory must contain no work or editing controls.');
    assert.equal(await page.locator('[data-country-row="6"] td:first-child').textContent(), '<b>New & Country</b>');
    assert.equal(await page.locator('.countries-directory-table b').count(), 0, 'Country names must not become HTML.');
    await page.locator('[data-country-search]').fill('Mick');
    assert.deepEqual(await rowIds(page), [3, 5]);
    await page.locator('[data-country-search]').fill('');
    await page.locator('[data-country-set-filter]').selectOption('B');
    assert.deepEqual(await rowIds(page), [4]);
    await page.locator('[data-country-set-filter]').selectOption('all');
    await page.evaluate(() => {
      window.__directoryStableRow = document.querySelector('[data-country-row="5"]');
      window.__countries.countries[2].owner_label = 'Updated directory owner';
      document.querySelector('[data-countries-root]').dispatchEvent(new Event('erc:live-update'));
    });
    await page.waitForFunction(() => document.querySelector('[data-country-row="3"] td:last-child')?.textContent === 'Updated directory owner');
    assert.equal(await page.evaluate(() => window.__directoryStableRow === document.querySelector('[data-country-row="5"]')), true);
    assert.equal(await page.evaluate(() => window.__writes.length), writesBeforeDirectory, 'Directory navigation/search/live updates must never save anything.');
    const directoryBounds = await page.locator('.countries-directory-table').boundingBox();
    assert.ok(directoryBounds.x >= 0 && directoryBounds.x + directoryBounds.width <= width + 1);
    await selectCountryView(page, 'mine');
    await page.waitForFunction(() => document.querySelector('[data-country-title]').textContent === 'Assigned to you');
    assert.equal(await page.locator('.countries-directory-table').count(), 0);
    assert.equal(await page.locator('[data-country-filter]').isVisible(), true);
    await selectCountryView(page, 'manage');
    await page.waitForFunction(() => document.querySelector('[data-country-title]').textContent === 'All country profiles');
    assert.equal(await picker.inputValue(), 'alphabetical', 'The management layout must survive a visit to the directory.');
    console.log(`Countries Grouped/Alphabetical views: sorting, filters, shared edits/reviews, drafts, live updates, persistence and layout passed (${width}px, ${motion}).`);
    await page.close();
  }
  const staff = await browser.newPage();
  await staff.route('https://countries-view.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture(false) }));
  await staff.goto('https://countries-view.test/tools/countries');
  await initialise(staff);
  assert.equal(await staff.locator('[data-country-layout]').count(), 0, 'Non-managers must not receive Manage All layout controls.');
  assert.equal(await staff.locator('[data-country-section]').count(), 0, 'The section switch is only needed when management views are available.');
  assert.deepEqual(await staff.locator('[data-country-view]').evaluateAll(buttons => buttons.map(button => button.dataset.countryView)), ['mine', 'all']);
  await selectCountryView(staff, 'all');
  await staff.waitForSelector('.countries-directory-table');
  assert.equal(await staff.locator('.countries-directory-table tbody tr').count(), 5);
  assert.equal(await staff.locator('[data-country-row="5"] td:last-child').textContent(), 'Mick', 'Ordinary staff must see another person’s assignment.');
  assert.equal(await staff.locator('[data-country-list] form, [data-country-toggle], .countries-card-components').count(), 0);
  await selectCountryView(staff, 'mine');
  await staff.waitForFunction(() => document.querySelector('[data-country-title]').textContent === 'Assigned to you');
  assert.equal(await staff.locator('.countries-directory-table').count(), 0);
  await staff.close();

  for (const [width, observer] of [[320, false], [390, false], [1024, true]]) {
    const direct = await browser.newPage({viewport:{width,height:850}});
    direct.on('pageerror', error => errors.push(error.message));
    await direct.route('https://countries-view.test/**', route => route.fulfill({contentType:'text/html',body:fixture(false, 'all', observer)}));
    await direct.goto('https://countries-view.test/tools/countries?view=all');
    await initialise(direct);
    await direct.waitForSelector('.countries-directory-table');
    assert.equal(await direct.locator('.countries-directory-table tbody tr').count(), 5);
    assert.equal(await direct.locator('[data-country-view="all"]').getAttribute('aria-selected'), 'true');
    assert.equal(await direct.locator('[data-country-view="manage"], [data-country-staff-page], [data-country-sets-page]').count(), 0);
    const table = await direct.locator('.countries-directory-table').boundingBox();
    assert.ok(table.x >= 0 && table.x + table.width <= width + 1);
    const positions = await direct.locator('[data-country-view="mine"], [data-country-view="all"]').evaluateAll(buttons => buttons.map(button => {
      const box=button.getBoundingClientRect(); return {left:box.left,right:box.right,top:box.top};
    }));
    assert.ok(positions[0].right <= positions[1].left + 1 && positions[0].top === positions[1].top, 'All Countries must be immediately to the right of My Countries.');
    await direct.reload(); await initialise(direct);
    assert.equal(await direct.locator('.countries-directory-table tbody tr').count(), 5, 'A bookmarked directory must survive refresh for non-managers.');
    await direct.close();
  }
  console.log('All Countries: ordinary staff and permitted Observers, direct links, A–Z rows, search/set filters, safe read-only output, live updates and responsive button order passed.');

  for (const [width, motion] of [[320, 'no-preference'], [660, 'no-preference'], [768, 'reduce'], [1440, 'no-preference']]) {
    const navigation = await browser.newPage({viewport:{width,height:900},reducedMotion:motion});
    navigation.on('pageerror', error => errors.push(error.message));
    await navigation.route('https://countries-view.test/**', route => route.fulfill({contentType:'text/html',body:fixture()}));
    await navigation.goto('https://countries-view.test/tools/countries?view=manage');
    await initialise(navigation);
    assert.deepEqual(await navigation.locator('.countries-intro button').allTextContents(), ['Countries', 'Manage'], 'Only the two section buttons belong in the page intro.');
    assert.equal(await navigation.locator('[data-country-section="manage"]').getAttribute('aria-pressed'), 'true');
    assert.deepEqual(await navigation.locator('[role=tablist]:visible [role=tab]').allTextContents(), ['Manage all', 'Countries staff', 'Manage sets']);
    assert.equal(await navigation.locator('[data-country-workspace] > .section-tabs[role=tablist]').count(), 2, 'Both shared tab groups use one content workspace.');
    for (const selector of ['.countries-intro > .section-tabs', '.countries-workspace > .section-tabs[role=tablist]:visible']) {
      assert.equal(await navigation.locator(selector).evaluate((tabs) => {
        const current = getComputedStyle(tabs.querySelector('[aria-pressed="true"], [aria-selected="true"]'));
        const inactive = getComputedStyle(tabs.querySelector('[aria-pressed="false"], [aria-selected="false"]'));
        return inactive.borderTopStyle === 'solid' && inactive.borderTopColor !== 'rgba(0, 0, 0, 0)'
          && current.backgroundColor !== inactive.backgroundColor && current.boxShadow.includes('inset');
      }), true, 'Both tab levels must distinguish selected and inactive tabs.');
    }
    assert.equal(await navigation.locator('[role=tabpanel]').getAttribute('aria-labelledby'), 'country-tab-manage');
    assert.equal(await navigation.locator('[role=tabpanel] [data-country-register]').isVisible(), true);
    await navigation.evaluate(() => { window.__viewAnimations = 0; });
    await navigation.locator('[data-country-section="countries"]').click();
    await navigation.waitForSelector('[data-country-view="mine"][aria-selected=true]');
    assert.deepEqual(await navigation.locator('[role=tablist]:visible [role=tab]').allTextContents(), ['My countries', 'All countries']);
    assert.equal(await navigation.locator('[role=tabpanel]').getAttribute('aria-labelledby'), 'country-tab-mine');
    assert.equal((await navigation.evaluate(() => window.__viewAnimations)) > 0, motion !== 'reduce', 'Existing JS transitions must respect reduced motion.');
    await selectCountryView(navigation, 'all');
    await selectCountryView(navigation, 'staff');
    assert.equal(await navigation.locator('[role=tabpanel] [data-country-staff-page]').isVisible(), true);
    await navigation.locator('[data-country-section="countries"]').click();
    await navigation.waitForSelector('[data-country-view="all"][aria-selected=true]');
    await navigation.locator('[data-country-section="manage"]').click();
    await navigation.waitForSelector('[data-country-view="staff"][aria-selected=true]');
    await selectCountryView(navigation, 'sets');
    const setsTab = navigation.getByRole('tab', {name:'Manage sets', exact:true});
    await setsTab.press('ArrowRight');
    assert.equal(await navigation.getByRole('tab', {name:'Manage all',exact:true}).evaluate(tab => tab === document.activeElement), true, 'Right arrow wraps focus within the visible tab group.');
    assert.equal(await setsTab.getAttribute('aria-selected'), 'true', 'Arrow navigation must not fetch or change a tab until activated.');
    await navigation.getByRole('tab', {name:'Manage all',exact:true}).press('End');
    assert.equal(await setsTab.evaluate(tab => tab === document.activeElement), true);
    await setsTab.press('Home');
    await navigation.getByRole('tab', {name:'Manage all',exact:true}).press('ArrowLeft');
    assert.equal(await setsTab.evaluate(tab => tab === document.activeElement), true);
    await setsTab.press('ArrowLeft');
    await navigation.getByRole('tab', {name:'Countries staff',exact:true}).press('Enter');
    await navigation.waitForSelector('[data-country-view="staff"][aria-selected=true]');
    await navigation.getByRole('tab', {name:'Countries staff',exact:true}).press('Home');
    await navigation.getByRole('tab', {name:'Manage all',exact:true}).press('Space');
    await navigation.waitForSelector('[data-country-view="manage"][aria-selected=true]');
    assert.equal(await navigation.locator('[role=tablist]:visible [tabindex="0"]').count(), 1);
    const navBounds = await navigation.locator('[role=tablist]:visible [role=tab]').evaluateAll(tabs => tabs.map(tab => {const box=tab.getBoundingClientRect();return {left:box.left,right:box.right};}));
    assert.ok(navBounds.every(box => box.left >= 0 && box.right <= width + 1), 'Tabs must wrap within the mobile panel, not overflow it.');
    assert.equal(await navigation.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), true);
    if (width === 1440) {
      await navigation.evaluate(() => {window.__deferCountryViews = true;});
      await navigation.locator('[data-country-view="staff"]').click();
      await navigation.locator('[data-country-view="sets"]').click();
      assert.equal(await navigation.locator('[data-country-workspace]').getAttribute('aria-busy'), 'true');
      await navigation.evaluate(() => window.__pendingCountryViews.find(request => request.path.endsWith('view=sets')).resolve());
      await navigation.waitForSelector('[data-country-view="sets"][aria-selected=true]');
      await navigation.evaluate(() => window.__pendingCountryViews.find(request => request.path.endsWith('view=staff')).resolve());
      assert.equal(await setsTab.getAttribute('aria-selected'), 'true', 'An older response must not override the latest selected tab.');
      assert.match(navigation.url(), /view=sets$/);
      await navigation.locator('[data-country-section="countries"]').click();
      await navigation.locator('[data-country-section="manage"]').click();
      await navigation.evaluate(() => window.__pendingCountryViews.find(request => request.path.endsWith('view=all')).resolve());
      assert.equal(await setsTab.getAttribute('aria-selected'), 'true', 'Returning to the current section cancels a pending navigation.');
      assert.equal(await navigation.locator('[data-country-workspace]').getAttribute('aria-busy'), null);
      await navigation.evaluate(() => {window.__deferCountryViews = false;window.__failCountryView = '/api/countries?view=staff';});
      await navigation.locator('[data-country-view="staff"]').click();
      await navigation.waitForFunction(() => !window.__failCountryView);
      assert.equal(await setsTab.getAttribute('aria-selected'), 'true', 'A failed request keeps the current content and selected tab together.');
      assert.equal(await navigation.locator('[data-country-workspace]').getAttribute('aria-busy'), null);
    }
    assert.equal(await navigation.evaluate(() => window.__writes.length), 0);
    await navigation.close();
  }
  for (const view of ['mine', 'all', 'manage', 'staff', 'sets']) {
    const direct = await browser.newPage();
    await direct.route('https://countries-view.test/**', route => route.fulfill({contentType:'text/html',body:fixture(true,view)}));
    await direct.goto(`https://countries-view.test/tools/countries?view=${view}`);
    await initialise(direct);
    assert.equal(await direct.locator(`[data-country-view="${view}"]`).getAttribute('aria-selected'), 'true');
    const section = ['mine','all'].includes(view) ? 'countries' : 'manage';
    assert.equal(await direct.locator(`[data-country-section="${section}"]`).getAttribute('aria-pressed'), 'true');
    assert.equal(await direct.locator('[role=tabpanel]').getAttribute('aria-labelledby'), `country-tab-${view}`);
    assert.equal(await direct.locator('[role=tablist]:visible').count(), 1);
    await direct.close();
  }
  console.log('Countries/Manage tabs: shared workspace, remembered tabs, keyboard controls, all direct links, motion preferences, narrow layouts, failed/racing requests and read-only navigation passed.');

  const large = await browser.newPage();
  await large.route('https://countries-view.test/**', (route) => route.fulfill({ contentType: 'text/html', body: fixture() }));
  await large.goto('https://countries-view.test/tools/countries?view=manage');
  await initialise(large);
  await large.evaluate(() => {
    const template = window.__countries.countries[0];
    window.__countries.countries = Array.from({ length: 75 }, (_, index) => ({ ...structuredClone(template), id: 100 + index, name: `Country ${75 - index}` }));
    document.querySelector('[data-countries-root]').dispatchEvent(new Event('erc:live-update'));
  });
  await large.waitForFunction(() => document.querySelector('.countries-result-count')?.textContent.startsWith('75 matching'));
  await large.locator('[data-country-layout]').selectOption('alphabetical');
  assert.deepEqual(await rowIds(large), Array.from({ length: 75 }, (_, index) => 174 - index), 'Alphabetical must show every matching country, without a 50-row limit.');
  await selectCountryView(large, 'all');
  await large.waitForSelector('.countries-directory-table');
  assert.equal(await large.locator('.countries-directory-table tbody tr').count(), 75, 'The directory must not impose a 50-country limit.');
  console.log('Alphabetical view: 75 countries, natural name ordering and no row limit passed.');
  await large.close();
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
