import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const sprite = readFileSync(resolve(root, 'public/assets/hub-icons.svg'));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const html = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_site_navigation.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ADMIN_MODE_FIXTURE: 'hub' },
}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, height, motion] of [[1440, 950, 'no-preference'], [390, 844, 'no-preference'], [320, 420, 'reduce']]) {
    const page = await browser.newPage({ viewport: { width, height }, reducedMotion: motion });
    const errors = []; const requests = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://hub-search.test/**', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/assets/hub-icons.svg') return route.fulfill({ contentType: 'image/svg+xml', body: sprite });
      if (url.pathname !== '/api/search') return route.fulfill({ contentType: 'text/html; charset=utf-8', body: html });
      const q = url.searchParams.get('q'); requests.push({ q, group: url.searchParams.get('group'), before: url.searchParams.get('before') });
      if (q === 'slow') await new Promise(done => setTimeout(done, 650));
      if (q === 'fail') return route.fulfill({ status: 500, json: { ok: false, error: 'Test outage' } });
      const group = { key: 'notices', label: 'Notice Board', more: !url.searchParams.has('before'), before: '21',
        items: [{ key: `notices:${url.searchParams.has('before') ? 20 : 21}`, title: `${q} content <img src=x onerror=alert(1)>`,
          excerpt: 'A matching message with a very long unbroken word ' + 'word'.repeat(80), url: '/tools/notice-board?month=2026-10#notice-21', icon: 'megaphone' }] };
      const groups = q === 'nomatches' ? [] : [group];
      return route.fulfill({ json: { ok: true, data: { query: q, groups } } });
    });
    await page.goto('https://hub-search.test/fixture');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.evaluate(() => {
      document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
      document.querySelector('[data-site-nav-id="rota"] [data-site-edit-key]').textContent = 'Edited Rota';
      document.querySelector('[data-command-dialog]').dataset.commandDisabled = '["appraisals"]';
    });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.keyboard.press('Control+k');
    const dialog = page.locator('[data-command-dialog]'); const input = dialog.locator('[data-command-input]');
    await input.waitFor();
    assert.match(await dialog.locator('[data-command-sections]').innerText(), /Edited Rota/);
    assert.equal(await dialog.locator('[data-command-sections] a[href$="/rota"] svg').getAttribute('data-hub-icon'), 'calendar-dots');
    assert.doesNotMatch(await dialog.locator('[data-command-sections]').innerText(), /Appraisals/);
    assert.equal(requests.length, 0, 'Opening the sections must not scan content.');
    const bounds = await dialog.boundingBox();
    assert.ok(bounds.y >= -1 && bounds.y + bounds.height <= height + 1 && bounds.x >= -1 && bounds.x + bounds.width <= width + 1, 'The dialog must fit the viewport.');
    assert.equal(await dialog.evaluate(node => getComputedStyle(node).overflow === 'hidden'), true);
    await input.press('ArrowUp');
    assert.equal(await dialog.locator('[data-command-results]').evaluate(node => node.scrollTop > 0), true, 'Keyboard selection must scroll the bounded result list.');
    assert.equal(await page.evaluate(() => window.scrollY), 0, 'Selecting a result scrolled the background page.');
    await input.fill('Edited Rota');
    await page.waitForSelector('[data-command-content] [data-command-item]');
    assert.equal(await dialog.locator('[data-command-content] svg').getAttribute('data-hub-icon'), 'megaphone');
    assert.equal(await dialog.locator('.selected').getAttribute('data-live-key'), 'notices:21', 'Content matches should be selected ahead of section shortcuts.');
    assert.equal(await dialog.locator('[data-command-content] img').count(), 0, 'Result text must never be interpreted as HTML.');
    assert.match(await dialog.locator('[data-command-section-list]').innerText(), /Edited Rota/);
    await dialog.locator('[data-command-more]').click();
    await page.waitForFunction(() => document.querySelectorAll('[data-command-content] [data-command-item]').length === 2);
    assert.equal(await dialog.locator('[data-command-more]').count(), 0);
    assert.equal(requests.at(-1).before, '21');
    const keys = await dialog.locator('[data-command-content] [data-command-item]').evaluateAll(nodes => nodes.map(node => node.dataset.liveKey));
    assert.deepEqual(keys, ['notices:21', 'notices:20']);
    await input.fill('nomatches');
    await page.waitForFunction(() => document.querySelector('[data-command-status]').textContent === 'No matching content or sections.');
    assert.equal(await dialog.locator('[data-command-item]:visible').count(), 0, 'Hidden rows must actually be hidden despite their flex styles.');
    assert.equal(await input.getAttribute('aria-activedescendant'), null);
    await input.fill('slow');
    await page.waitForTimeout(260);
    await input.fill('new');
    await page.waitForFunction(() => document.querySelector('[data-command-content] strong')?.textContent.startsWith('new content'));
    await page.waitForTimeout(700);
    assert.match(await dialog.locator('[data-command-content] strong').textContent(), /^new content/);
    await input.fill('fail');
    await page.waitForSelector('[data-command-retry]');
    assert.match(await dialog.locator('[data-command-status]').textContent(), /could not load/);
    await input.fill('needle');
    await page.waitForFunction(() => document.querySelector('[data-command-content] strong')?.textContent.startsWith('needle content'));
    assert.equal(await dialog.locator('[data-command-results]').evaluate(node => node.scrollWidth <= node.clientWidth + 1), true, 'Long words overflowed the dialog horizontally.');
    if (process.env.ERC_SEARCH_OUTPUT) await dialog.screenshot({ path: resolve(process.env.ERC_SEARCH_OUTPUT, `hub-search-${width}.png`), animations: 'disabled' });
    if (motion === 'reduce') assert.equal(await dialog.locator('[data-command-content]').evaluate(node => node.getAnimations().length), 0);
    await input.press('ArrowDown');
    await input.press('ArrowUp');
    const destination = await dialog.locator('.selected').getAttribute('href');
    await input.press('Enter');
    await page.waitForURL(destination);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Hub search ${width}×${height}: containment, real navigation, hidden rows, content-first keyboard selection, safe text, pagination, stale requests, errors and reduced motion passed.`);
  }
} finally { await browser.close(); }
