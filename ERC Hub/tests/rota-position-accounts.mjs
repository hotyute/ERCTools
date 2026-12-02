import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const fixture = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1' },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });

try {
  for (const width of [1440, 390]) {
    for (const mode of ['new', 'existing', 'rota']) {
      const page = await browser.newPage({ viewport: { width, height: 1000 }, reducedMotion: width === 390 ? 'reduce' : 'no-preference' });
      const errors = [];
      page.on('pageerror', (error) => errors.push(error.message));
      await page.route('https://erc-hub.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: fixture.html }));
      await page.goto(`https://erc-hub.test/rota?month=${fixture.data.month}&manage=team`);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      await page.evaluate(() => {
        document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
        document.querySelector('#rotaApp').dataset.manageTeam = 'true';
        localStorage.setItem('erc-hub-rota-view', 'month');
        window.EventSource = class { addEventListener() {} close() {} };
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.evaluate(({ data, today, mode }) => {
        window.__rotaData = structuredClone(data); window.__requests = []; window.__toasts = [];
        window.__fillError = false;
        // Also exercise Accounts when there are no occupied permanent positions.
        if (mode === 'new') window.__rotaData.staff = window.__rotaData.staff.filter((row) => row.id !== 101);
        window.ERCHub = { ...window.ERCHub,
          toast: (...args) => window.__toasts.push(args), confirm: async () => true,
          api: async (path, options = {}) => {
            if (path.startsWith('/api/rota/month?')) return { data: structuredClone(window.__rotaData) };
            if (path.startsWith('/api/rota/revision?')) return { revision: window.__rotaData.revision };
            if (path === '/api/rota/staff/temporary') return { staff: [] };
            if (/\/staff\/\d+\/fill$/.test(path)) {
              const body = options.body;
              window.__requests.push({ path, body });
              if (window.__fillError) throw new Error('Account is already scheduled elsewhere; nothing was changed');
              if (window.__holdNext) {
                window.__holdNext = false;
                await new Promise((resolve) => { window.__releaseRequest = resolve; });
              }
              const newAccount = body.source_type === 'account' && body.user_id === 3;
              const person = newAccount ? 'New Account' : 'Existing Account';
              const accountId = newAccount ? 3 : 4;
              const target = window.__rotaData.staff.find((row) => row.id === 102);
              const apply = (member, vacant) => {
                const before = new Date(`${body.effective_date}T12:00:00Z`); before.setUTCDate(before.getUTCDate() - 1);
                const old = member.assignments.find((row) => row.starts_on <= body.effective_date && (!row.ends_on || row.ends_on >= body.effective_date));
                old.ends_on = before.toISOString().slice(0, 10);
                member.assignments.push({ id: 9000 + member.id, staff_id: member.id, user_id: vacant ? null : accountId,
                  display_name: vacant ? 'Vacant' : person, team_label: vacant ? 'Vacant rota position' : 'ERC team',
                  starts_on: body.effective_date, ends_on: null, is_vacant: vacant, initials: vacant ? 'XX' : 'NA', avatar_colour: '' });
                if (body.effective_date <= today) member.linked_user_id = vacant ? null : accountId;
              };
              apply(target, false);
              if (!newAccount) apply(window.__rotaData.staff.find((row) => row.id === 101), true);
              return { position: { target_staff_id: 102, source_staff_id: newAccount ? null : 101, account_added: newAccount,
                person, effective_date: body.effective_date, made_live: body.make_live, cancelled: false } };
            }
            throw new Error(`Unexpected fixture request: ${path}`);
          },
        };
      }, { ...fixture, mode });
      await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
      await page.addScriptTag({ path: resolve(root, 'public/assets/rota.js') });
      await page.waitForSelector('[data-staff-dialog][open]');
      await page.locator('[data-fill-position="102"]').click();
      const popup = page.locator('[data-fill-position-dialog]');
      const form = popup.locator('[data-fill-position-form]');
      await popup.waitFor({ state: 'visible' });
      assert.deepEqual(await form.locator('[name="source_type"] option').allTextContents(), ['Rota Staff', 'Accounts']);
      assert.equal(await form.locator('[name="source_type"]').inputValue(), 'rota');
      assert.equal(await form.locator('[name="user_id"]').isDisabled(), true);
      if (mode !== 'rota') {
        await form.locator('[name="source_type"]').selectOption('account');
        assert.equal(await form.locator('[data-position-account-field]').isVisible(), true);
        assert.equal(await form.locator('[data-position-rota-field]').isVisible(), false);
        assert.equal(await form.locator('[name="source_staff_id"]').isDisabled(), true);
        assert.equal(await form.locator('[name="user_id"]').isDisabled(), false);
        assert.equal(await form.locator('[name="user_id"] option[value="4"]').evaluate((option) => option.disabled), false, 'Already-on-rota accounts must be selectable for automatic reuse.');
        await form.locator('[name="user_id"]').selectOption(mode === 'new' ? '3' : '4');
        assert.match(await form.locator('[data-position-move-summary]').textContent(), new RegExp(mode === 'new' ? 'New Account' : 'Existing Account'));
        assert.match(await form.locator('[data-position-move-help]').textContent(), mode === 'new' ? /linked Rota Staff record/ : /former line/);
        // Changing methods must preserve the account choice and correct validity.
        await form.locator('[name="source_type"]').selectOption('rota');
        await form.locator('[name="source_type"]').selectOption('account');
        assert.equal(await form.locator('[name="user_id"]').inputValue(), mode === 'new' ? '3' : '4');
      } else {
        await form.locator('[name="source_staff_id"]').selectOption('101');
        assert.match(await form.locator('[data-position-move-help]').textContent(), /former line/);
      }
      await form.locator('[name="effective_date"]').fill(fixture.today);
      await form.locator('.position-live-switch').click();
      assert.equal(await form.locator('[name="make_live"]').isChecked(), false);
      assert.equal(await form.evaluate((node) => node.checkValidity()), true, 'Only the selected source method should affect form validity.');
      const bounds = await popup.evaluate((dialog) => ({ left: dialog.getBoundingClientRect().left, right: dialog.getBoundingClientRect().right,
        scroll: dialog.scrollWidth, width: dialog.clientWidth }));
      assert.ok(bounds.left >= 0 && bounds.right <= width + 1 && bounds.scroll <= bounds.width + 1, `Fill popup must fit at ${width}px.`);
      await page.screenshot({ path: `C:/Users/hotyu/.codex/visualizations/2026/08/27/01a041dd-5e30-7ee2-a54d-a28b18fbcc09/rota-fill-${mode}-${width}.png`, fullPage: true });

      await page.evaluate(() => { window.__fillError = true; });
      await form.locator('[type="submit"]').click();
      await page.waitForFunction(() => window.__toasts.some((args) => args[0] === 'Position was not filled'));
      assert.equal(await popup.evaluate((dialog) => dialog.open), true, 'Failed fills must keep the popup and its draft open.');
      assert.equal(await form.locator('[name="effective_date"]').inputValue(), fixture.today);
      assert.equal(await form.locator('[name="make_live"]').isChecked(), false);
      await page.evaluate(() => { window.__fillError = false; window.__holdNext = true; });
      await form.locator('[type="submit"]').click();
      await page.waitForFunction(() => Boolean(window.__releaseRequest));
      assert.equal(await form.locator('[type="submit"]').isDisabled(), true);
      await form.evaluate((node) => node.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true })));
      await page.evaluate(() => { window.__releaseRequest(); });
      await page.waitForFunction(() => !document.querySelector('[data-fill-position-dialog]').open);
      await page.waitForFunction(() => window.__toasts.some((args) => args[0] === 'Account added to rota' || args[0] === 'Person moved into position'));
      const requests = await page.evaluate(() => window.__requests);
      assert.equal(requests.length, 2, 'A held fill must not accept duplicate submissions.');
      assert.deepEqual(requests.at(-1), { path: '/api/rota/staff/102/fill', body: {
        source_type: mode === 'rota' ? 'rota' : 'account', ...(mode === 'rota' ? { source_staff_id: 101 } : { user_id: mode === 'new' ? 3 : 4 }),
        effective_date: fixture.today, make_live: false,
      } });
      const successToast = await page.evaluate(() => window.__toasts.at(-1));
      assert.match(successToast[1], mode === 'new' ? /linked to this position/ : /former rota line is now vacant/);
      const moveMarker = staffId => page.locator(`[data-cell-key="${staffId}:${fixture.today}"]`).evaluate(button =>
        button.closest('.shift-cell').querySelector('.position-change-marker')?.textContent);
      assert.equal(await moveMarker(102), 'IN', 'Genuine fills must retain their position-change marker.');
      assert.equal(await page.locator(`.date-head[data-date="${fixture.today}"] .position-change-day-badge`).count(), 1);
      assert.equal(await page.locator('[data-cancel-position-change="102"]').count(), 1, 'Genuine fills must remain cancellable.');
      if (mode !== 'new') assert.equal(await moveMarker(101), 'OUT', 'The former position must retain its move-out marker.');
      assert.deepEqual(errors, [], `${mode} ${width}px browser errors`);
      await page.close();
    }
  }
  console.log('Vacant-position staff/accounts selection, empty-rota accounts, reuse preview, method drafts/validation, payloads, failure recovery, duplicate-submit guard and desktop/mobile popup layouts passed.');
} finally { await browser.close(); }
