import assert from 'node:assert/strict';
import { selectCountryView } from './countries-test-helpers.mjs';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];

try {
  for (const view of ['mine', 'manage']) {
    const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.emulateMedia({ reducedMotion: 'reduce' });
    const markup = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/countries_fixture.php')], {
      encoding: 'utf8', env: { ...process.env, COUNTRY_VIEW: view },
    });
    await page.setContent(markup);
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addStyleTag({ path: resolve(root, 'public/assets/countries.css') });
    await page.addScriptTag({ path: resolve(root, "public/assets/app.js") });
    await page.evaluate((mine) => {
      history.replaceState = () => {};
      const state = JSON.parse(document.querySelector('#countries-initial-data').textContent);
      state.manage = !mine;
      for (const row of state.countries) {
        for (const component of Object.values(row.components)) Object.assign(component, {
          status: 'up_to_date', submitted: false, signed_off: true, changes_requested: false,
        });
      }
      Object.assign(state.countries[0].components.local_intel, { signed_off: false, submitted: true });
      state.countries[1].components.embassy.status = 'due_soon';
      Object.assign(state.countries[2].components.country_intel, { status: 'overdue', due_on: '2020-01-01' });
      Object.assign(state.countries[3].components.local_intel, { signed_off: false, changes_requested: true });
      Object.assign(state.stats, { overdue: 1, due_soon: 1, awaiting_review: 1 });
      window.__countryAttention = { state, refreshes: 0 };
      document.querySelector('#countries-initial-data').textContent = JSON.stringify(state);
      window.ERCHub = { ...window.ERCHub,
        api: async (path) => {
          state.manage = path !== '/api/countries?view=mine';
          window.__countryAttention.refreshes += 1;
          return { ok: true, data: structuredClone(state) };
        },
        toast: () => {}, confirm: async () => true,
      };
    }, view === 'mine');
    await page.addScriptTag({ path: resolve(root, 'public/assets/countries.js') });
    const badges = page.locator('[data-country-group-toggle] .countries-group-attention');
    const status = page.locator('[data-country-filter]');
    const summary = page.locator('[data-country-stats]');
    const summaryFilter = (key) => summary.locator(`[data-country-stat-filter="${key}"]`);
    const attentionIds = async () => page.locator('[data-country-row]').evaluateAll((rows) => rows.map((row) => Number(row.dataset.countryRow)).sort());
    if (view === 'manage') {
      assert.deepEqual(await badges.allTextContents(), ['3 need attention'], 'Managers count awaiting checks, due-soon and overdue work, but not changes-requested-only or clean work.');
      assert.equal(await summary.getByRole('button').count(), 3);
      for (const [key, id] of [['overdue', 3], ['due_soon', 2], ['awaiting_review', 1]]) {
        const button = summaryFilter(key);
        await button.press('Space');
        assert.equal(await button.getAttribute('aria-pressed'), 'true');
        assert.equal(await button.evaluate(node => node === document.activeElement), true);
        assert.equal(await summary.locator('[aria-pressed=true]').count(), 1);
        assert.equal(await status.inputValue(), key);
        assert.deepEqual(await attentionIds(), [id]);
      }
      await summaryFilter('awaiting_review').click();
      assert.equal(await status.inputValue(), 'all');
      assert.equal(await summary.locator('[aria-pressed=true]').count(), 0);
      const query = page.locator('[data-country-search]');
      const set = page.locator('[data-country-set-filter]');
      await query.fill('Algeria');
      await set.selectOption('A');
      await summaryFilter('overdue').click();
      assert.deepEqual(await attentionIds(), [3]);
      assert.equal(await query.inputValue(), 'Algeria');
      assert.equal(await set.inputValue(), 'A');
      await summaryFilter('due_soon').click();
      assert.deepEqual(await attentionIds(), []);
      await query.clear();
      assert.deepEqual(await attentionIds(), [2]);
      await set.selectOption('all');
    } else {
      assert.deepEqual(await badges.allTextContents(), ['2 need attention', '1 needs attention'], 'My countries counts work needing an update or correction, not pending-only work.');
      assert.equal(await summary.getByRole('button').count(), 0);
    }
    await status.selectOption('attention');
    assert.equal(await summary.locator('[aria-pressed=true]').count(), 0);
    assert.deepEqual(await attentionIds(), view === 'manage' ? [1, 2, 3] : [2, 3, 4]);
    const otherView = view === 'manage' ? 'mine' : 'manage';
    await selectCountryView(page, otherView);
    await page.waitForFunction((expected) => document.querySelector(`[data-country-view="${expected}"]`)?.getAttribute('aria-selected') === 'true', otherView);
    assert.deepEqual(await attentionIds(), otherView === 'manage' ? [1, 2, 3] : [2, 3, 4], 'Attention rules must follow the selected view, even for an administrator.');
    await selectCountryView(page, view);
    await page.waitForFunction((expected) => document.querySelector(`[data-country-view="${expected}"]`)?.getAttribute('aria-selected') === 'true', view);
    assert.deepEqual(await attentionIds(), view === 'manage' ? [1, 2, 3] : [2, 3, 4]);
    await page.locator('[data-country-filter]').selectOption('changes_requested');
    assert.deepEqual(await attentionIds(), [4], 'Changes requested must remain available through its own filter in both views.');
    await page.locator('[data-country-filter]').selectOption('awaiting_review');
    assert.deepEqual(await page.locator('[data-country-row]').evaluateAll((rows) => rows.map((row) => Number(row.dataset.countryRow))), [1], 'Pending-only work remains visible through its own filter.');
    assert.equal(await page.locator('[data-country-row="1"] .countries-component-review-pending').count(), 1);
    const refreshes = await page.evaluate(() => window.__countryAttention.refreshes);
    await page.evaluate(() => {
      const state = window.__countryAttention.state;
      state.countries[1].components.embassy.status = 'up_to_date';
      state.countries[2].components.country_intel.status = 'up_to_date';
      state.countries[3].components.local_intel.changes_requested = false;
      Object.assign(state.stats, { overdue: 0, due_soon: 0 });
      document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction((previous) => window.__countryAttention.refreshes > previous, refreshes);
    await page.locator('[data-country-filter]').selectOption('all');
    assert.deepEqual(await badges.allTextContents(), view === 'manage' ? ['1 needs attention'] : [], 'A remaining check only needs attention in Manage all.');
    await page.locator('[data-country-filter]').selectOption('attention');
    assert.deepEqual(await attentionIds(), view === 'manage' ? [1] : []);
    if (view === 'manage') {
      await status.selectOption('awaiting_review');
      assert.equal(await summaryFilter('awaiting_review').getAttribute('aria-pressed'), 'true', 'Changing the status dropdown also selects the summary filter.');
    }
    const beforeApproval = await page.evaluate(() => window.__countryAttention.refreshes);
    await page.evaluate(() => {
      window.__countryAttention.state.countries[0].components.local_intel.signed_off = true;
      window.__countryAttention.state.stats.awaiting_review = 0;
      document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    });
    await page.waitForFunction((previous) => window.__countryAttention.refreshes > previous, beforeApproval);
    assert.equal(await page.locator('[data-country-row]').count(), 0);
    assert.equal(await page.locator('.countries-empty strong').textContent(), 'No countries to show');
    if (view === 'manage') {
      assert.equal(await summaryFilter('awaiting_review').getAttribute('aria-pressed'), 'true', 'Live updates must preserve the applied summary filter.');
      assert.equal(await summaryFilter('awaiting_review').locator('strong').textContent(), '0');
    }
    await page.locator('[data-country-filter]').selectOption('all');
    assert.equal(await badges.count(), 0, 'Attention badges should clear after the last pending check is approved.');
    if (view === 'manage') {
      const previous = await page.evaluate(() => window.__countryAttention.refreshes);
      await page.evaluate(() => {
        const inactive = window.__countryAttention.state.countries[4];
        inactive.active = false;
        Object.assign(inactive.components.local_intel, { submitted: true, signed_off: false });
        document.querySelector('[data-countries-root]').dispatchEvent(new CustomEvent('erc:live-update'));
      });
      await page.waitForFunction((old) => window.__countryAttention.refreshes > old, previous);
      await summaryFilter('awaiting_review').click();
      assert.deepEqual(await attentionIds(), [], 'The filter should ignore inactive countries, as the summary count does.');
    }
    await page.close();
  }
  assert.deepEqual(errors, []);
  console.log('Countries attention: pending-only, clean, due-soon, overdue, changes-requested, grouping, filters and live-refresh checks passed in both views.');
} finally {
  await browser.close();
}
