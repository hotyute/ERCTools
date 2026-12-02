import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const {chromium} = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: {...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1'},
}));
const browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const errors = [];
try {
  for (const [width, temporary, motion] of [[1440, true, 'no-preference'], [390, true, 'no-preference'], [320, false, 'reduce']]) {
    const page = await browser.newPage({viewport: {width, height: 950}, reducedMotion: motion});
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://rota-vacancy.test/**', route => route.fulfill({contentType: 'text/html; charset=utf-8', body: fixture.html}));
    await page.goto(`https://rota-vacancy.test/rota?month=${fixture.data.month}&manage=team`);
    await page.addStyleTag({path: resolve(root, 'public/assets/app.css')});
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
      document.querySelector('#rotaApp').dataset.manageTeam = 'true';
      localStorage.setItem('erc-hub-rota-view', 'month');
      window.EventSource = class {addEventListener() {} close() {}};
    });
    await page.addScriptTag({path: resolve(root, 'public/assets/app.js')});
    await page.evaluate(({fixture, temporary}) => {
      const data = structuredClone(fixture.data); data.temporary_staff_enabled = temporary;
      window.__vacancy = {data, calls: [], toasts: [], fail: false, hold: false, nextId: 501, motions: 0};
      const state = window.__vacancy;
      const animate = Element.prototype.animate;
      Element.prototype.animate = function (...args) {
        if (this.matches('.staff-vacancy-body')) state.motions++;
        return animate.apply(this, args);
      };
      window.ERCHub = {...window.ERCHub, toast: (...args) => state.toasts.push(args), confirm: async () => true,
        api: async (path, options = {}) => {
          if (path.startsWith('/api/rota/month?')) return {data: structuredClone(state.data)};
          if (path.startsWith('/api/rota/revision?')) return {revision: state.data.revision};
          if (path === '/api/rota/staff/temporary') return {staff: []};
          if (path === '/api/rota/staff') {
            state.calls.push({path, body: options.body});
            if (state.fail) throw new Error('Simulated save error');
            if (state.hold) await new Promise(resolve => {state.release = resolve;});
            const staff = {id: state.nextId++, user_id: null, display_name: 'Vacant', initials: 'XX', avatar_colour: '', is_temporary: false,
              display_order: 100, ...options.body, month_end_is_vacant: true};
            const assignment = {id: 9000 + staff.id, staff_id: staff.id, user_id: null, display_name: 'Vacant', team_label: staff.team_label,
              is_vacant: true, starts_on: staff.starts_on, ends_on: null, initials: 'XX', avatar_colour: ''};
            staff.assignments = [assignment]; staff.month_end_assignment = assignment;
            state.data.staff.push(staff); state.data.revision++;
            return {staff};
          }
          throw new Error(`Unexpected vacancy test request: ${path}`);
        },
      };
    }, {fixture, temporary});
    await page.addScriptTag({path: resolve(root, 'public/assets/rota-personal-colours.js')});
    await page.addScriptTag({path: resolve(root, 'public/assets/rota.js')});
    const dialog = page.locator('[data-staff-dialog]'), form = dialog.locator('[data-add-vacant-position-form]');
    const personForm = dialog.locator('[data-add-staff-form]'), summary = dialog.locator('[data-vacant-position-creator] > summary');
    await page.waitForSelector('[data-staff-dialog][open]');
    assert.equal(await dialog.locator('[data-add-tab="vacant"]').count(), 0, 'There must not be a separate vacancy tab.');
    assert.equal(await form.isVisible(), false, 'The compact form starts collapsed.');
    await dialog.locator('[data-add-tab="custom"]').click();
    await personForm.locator('[name="display_name"]').fill('Keep This Draft');
    await summary.focus();
    await page.keyboard.press('Enter');
    await page.waitForTimeout(300);
    assert.equal(await summary.getAttribute('aria-expanded'), 'true');
    assert.equal(await form.locator('[name="display_name"], [name="user_id"]').count(), 0);
    assert.equal(await form.locator('[name="position_starts_on"]').inputValue(), fixture.today);
    assert.equal(await form.evaluate(node => node.checkValidity()), true, 'Vacancy creation must not require a person.');
    await form.locator('[name="team_label"]').fill('Keep Vacancy Draft');
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('[data-vacant-position-creator]').open);
    assert.equal(await dialog.evaluate(node => node.open), true, 'Escape closes only the inline form, not Manage Teams.');
    assert.equal(await summary.evaluate(node => document.activeElement === node), true, 'Closing restores keyboard focus to the plus.');
    await summary.click();
    await page.waitForTimeout(250);
    assert.equal(await form.locator('[name="team_label"]').inputValue(), 'Keep Vacancy Draft', 'Reopening keeps the unsaved vacancy draft.');
    await dialog.locator('[data-cancel-vacant-position]').click();
    await page.waitForFunction(() => !document.querySelector('[data-vacant-position-creator]').open);
    await summary.click(); await summary.click(); await summary.click();
    await page.waitForTimeout(300);
    assert.equal(await summary.getAttribute('aria-expanded'), 'true', 'Rapid toggles must settle in the requested state.');
    await form.locator('[name="position_starts_on"]').fill('');
    assert.equal(await form.evaluate(node => node.checkValidity()), false, 'The start date is required.');
    await form.locator('[name="position_starts_on"]').fill(fixture.today);
    await form.locator('[name="team_label"]').fill('West Team');
    const bounds = await dialog.evaluate(node => {
      const panel = node.querySelector('.staff-list-panel').getBoundingClientRect();
      return {fits: node.scrollWidth <= node.clientWidth + 1,
        fieldsFit: [...node.querySelectorAll('[data-vacant-position-creator] summary, [data-add-vacant-position-form] input, [data-add-vacant-position-form] button')]
          .filter(element => element.getClientRects().length).every(element => {
            const rect = element.getBoundingClientRect(); return rect.left >= panel.left && rect.right <= panel.right + 1;
          })};
    });
    assert.ok(bounds.fits && bounds.fieldsFit, `${width}px vacancy controls must fit.`);
    await page.evaluate(() => {window.__vacancy.fail = true;});
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => window.__vacancy.toasts.some(toast => toast[0] === 'Position Was Not Created'));
    assert.equal(await form.locator('[name="team_label"]').inputValue(), 'West Team', 'A failed save must keep the draft.');
    await page.evaluate(() => {window.__vacancy.fail = false; window.__vacancy.hold = true;});
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(() => Boolean(window.__vacancy.release));
    await form.evaluate(node => node.dispatchEvent(new SubmitEvent('submit', {bubbles: true, cancelable: true})));
    await page.evaluate(() => window.__vacancy.release());
    await dialog.locator('[data-fill-position="501"]').waitFor();
    await page.waitForFunction(() => !document.querySelector('[data-vacant-position-creator]').open);
    const calls = await page.evaluate(() => window.__vacancy.calls);
    assert.equal(calls.length, 2, 'A held save must not create duplicate positions.');
    assert.deepEqual(calls[1].body, {user_id: null, display_name: '', team_label: 'West Team', starts_on: fixture.today, is_vacant: true});
    assert.equal(await personForm.locator('[name="display_name"]').inputValue(), 'Keep This Draft', 'Creating a vacancy must not clear the person draft.');
    assert.equal(await dialog.locator('[data-add-tab="custom"]').getAttribute('aria-pressed'), 'true', 'Creating a vacancy must not change the person mode.');
    await dialog.locator('[data-fill-position="501"]').click();
    await page.waitForSelector('[data-fill-position-dialog][open]');
    assert.equal(await page.locator('[data-fill-position-form] [name="target_staff_id"]').inputValue(), '501');
    await page.locator('[data-fill-position-dialog] [data-dialog-close]').first().click();
    assert.equal(await personForm.locator('[name="display_name"]').isDisabled(), false);
    await dialog.locator('[data-add-tab="account"]').click();
    assert.equal(await personForm.evaluate(node => node.checkValidity()), false, 'Account mode still requires a real account.');
    await personForm.locator('[name="user_id"]').selectOption('3');
    assert.equal(await personForm.evaluate(node => node.checkValidity()), true);
    if (temporary) {
      await dialog.locator('[data-add-tab="temporary"]').click();
      assert.equal(await personForm.locator('[name="starts_on"]').isDisabled(), false);
      assert.equal(await personForm.locator('[name="position_starts_on"]').isDisabled(), true);
      await personForm.locator('[name="display_name"]').fill('Keep Temporary Draft');
      await personForm.locator('[data-temporary-shift-date]').first().click();
      await summary.click();
      await page.evaluate(() => {window.__vacancy.hold = false;});
      await form.locator('[type="submit"]').click();
      await dialog.locator('[data-fill-position="502"]').waitFor();
      await page.waitForFunction(() => !document.querySelector('[data-vacant-position-creator]').open);
      assert.equal(await personForm.locator('[name="display_name"]').inputValue(), 'Keep Temporary Draft');
      assert.equal(await personForm.locator('[data-temporary-shift-date]').first().getAttribute('aria-pressed'), 'true', 'Saving a vacancy must preserve planned temporary shifts.');
    } else assert.equal(await dialog.locator('[data-add-tab="temporary"]').isVisible(), false);
    await summary.click();
    await page.waitForTimeout(300);
    await form.locator('[name="team_label"]').fill('Response Team');
    assert.equal((await page.evaluate(() => window.__vacancy.motions)) > 0, motion !== 'reduce', 'Shared JavaScript animation must respect reduced motion.');
    await dialog.locator('[data-add-tab="account"]').click();
    await page.evaluate(() => {
      document.querySelectorAll('.staff-dialog-columns, .staff-list-panel, .staff-add-panel').forEach(node => {node.scrollTop = 0;});
    });
    await page.waitForTimeout(300);
    await dialog.screenshot({path: resolve(root, `tmp/rota-create-vacant-position-${width}.png`)});
    await page.close();
    console.log(`Inline vacancy plus ${width}px (${motion}, temporary staff ${temporary ? 'on' : 'off'}): keyboard, cancel/Escape, reversible animation, dates, save/error, double-submit guard, Fill, preserved person/cover drafts and contained layout passed.`);
  }
  assert.deepEqual(errors, []);
} finally {await browser.close();}
