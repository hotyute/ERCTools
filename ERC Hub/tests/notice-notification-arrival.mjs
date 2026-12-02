import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const board = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_notice_board_layout_render.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_NOTICE_LIVE_COLUMNS_FIXTURE: '1' },
}).replace(/(<article id="notice-3"[^>]*data-display-periods=")[^"]*/, '$1all');
const href = '/tools/notice-board?month=2026-11#notice-3';
const overviews = Object.fromEntries(['overview', 'observer'].map(source => [source, execFileSync(
  'D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/dashboard-rota-fixture.php')], {
    encoding: 'utf8', env: { ...process.env, ERC_DASHBOARD_NOTICE_COUNT: '3', ERC_DASHBOARD_NOTICE_MONTH: '2026-11',
      ERC_DASHBOARD_OBSERVER: source === 'observer' ? '1' : '0' },
  },
)]));
const inbox = `
  <section data-notification-page-list>
    <article data-page-notification-row><a data-page-notification-id="11" href="${href}">Open notice from inbox</a></article>
    <article data-page-notification-row><a data-page-notification-id="12" href="/leave">Open leave</a></article>
  </section>
  <button type="button" data-notification-trigger>Notifications</button>
  <div data-notification-menu hidden><div data-notification-list></div></div>
  <a id="ordinary" href="${href}">Ordinary board link</a>`;
const items = [{
  id: 11, type: 'notice_posted', title: 'Open notice from bell', message: 'Test notice',
  created_at: '2026-11-03T09:00:00Z', link_url: href, is_read: false,
}];
const assets = ['app.js', 'link-previews.js', 'notice-board.js', 'notice-board-views.js', 'app.css'];
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, view, motion, source] of [
    [1440, 'standard', 'no-preference', 'inbox'],
    [390, 'classic', 'no-preference', 'bell'],
    [390, 'classic', 'reduce', 'bell'],
    [1440, 'standard', 'no-preference', 'overview'],
    [390, 'classic', 'no-preference', 'overview'],
    [390, 'classic', 'reduce', 'observer'],
  ]) {
    const page = await browser.newPage({ viewport: { width, height: 900 }, reducedMotion: motion });
    const errors = [];
    const writes = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.addInitScript(({ view }) => {
      sessionStorage.setItem('erc:notice-board:live:view:7', view);
      sessionStorage.setItem('erc:notice-board:favourites-only:7', '1');
    }, { view });
    await page.route('https://notices.test/**', route => {
      const path = new URL(route.request().url()).pathname;
      const asset = assets.find(name => path === `/assets/${name}`);
      if (asset) return route.fulfill({
        contentType: asset.endsWith('.css') ? 'text/css' : 'application/javascript',
        body: readFileSync(resolve(root, 'public/assets', asset), 'utf8'),
      });
      if (path.startsWith('/api/notifications')) {
        if (route.request().method() === 'POST') writes.push(path);
        return route.fulfill({ json: { ok: true, data: { items, unread_count: 1 } } });
      }
      if (path.startsWith('/api/')) return route.fulfill({ json: { ok: true, data: {} } });
      const isBoard = path === '/tools/notice-board';
      return route.fulfill({
        contentType: 'text/html; charset=utf-8',
        body: `<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1">
          <link rel="stylesheet" href="/assets/app.css"><script defer src="/assets/app.js"></script>
          ${isBoard ? '<script defer src="/assets/link-previews.js"></script><script defer src="/assets/notice-board.js"></script><script defer src="/assets/notice-board-views.js"></script>' : ''}
          </head><body data-notifications-live="0" data-session-idle-minutes="0" data-user-id="7">${isBoard ? board : (overviews[source] ?? inbox)}</body></html>`,
      });
    });

    if (overviews[source]) {
      await page.goto('https://notices.test/dashboard');
      const noticeLink = page.getByRole('link', { name: /Example notice 3/ });
      assert.equal(await noticeLink.getAttribute('href'), '/tools/notice-board?month=2026-11&entry_alert=1#notice-3');
      const boardLink = page.getByRole('link', { name: /Open Notice Board|All notices/ });
      assert.equal(await boardLink.getAttribute('href'), '/tools/notice-board');
      if (source === 'overview' && view === 'classic') await noticeLink.press('Enter');
      else await noticeLink.click();
    } else {
      await page.goto('https://notices.test/notifications');
      const inboxLink = page.locator('[data-page-notification-id="11"]');
      assert.match(await inboxLink.getAttribute('href'), /entry_alert=1#notice-3$/);
      assert.equal(await page.locator('[data-page-notification-id="12"]').getAttribute('href'), '/leave');
      assert.equal(await page.locator('#ordinary').getAttribute('href'), href);
      if (source === 'bell') {
        await page.locator('[data-notification-trigger]').click();
        const bellLink = page.locator('[data-notification-id="11"]');
        assert.match(await bellLink.getAttribute('href'), /entry_alert=1#notice-3$/);
        await bellLink.click();
      } else await inboxLink.click();
    }

    const card = page.locator('#notice-3');
    await page.locator('#notice-3.notification-arrival').waitFor({ timeout: 5000 }).catch(async error => {
      const state = await card.evaluate(node => ({ hidden: node.hidden, classes: node.className, period: node.dataset.displayPeriods }));
      throw new Error(`${source}, ${width}px ${view}: ${page.url()} ${JSON.stringify(state)} ${errors.join(' | ')}`, { cause: error });
    });
    assert.equal(await card.isVisible(), true);
    assert.equal(await card.locator('.notice-card-main').isVisible(), true);
    assert.equal(await card.evaluate(node => document.activeElement === node), true);
    assert.equal(new URL(page.url()).searchParams.has('entry_alert'), false, 'Arrival should not replay on reload.');
    assert.equal(new URL(page.url()).searchParams.get('month'), '2026-11');
    assert.equal(new URL(page.url()).hash, '#notice-3');
    assert.equal(await page.locator('[data-notice-display-period]').inputValue(), 'all');
    assert.equal(await page.evaluate(() => sessionStorage.getItem('erc:notice-board:favourites-only:7')), '1');
    assert.deepEqual(writes, source === 'bell' ? ['/api/notifications/read'] : []);

    if (motion === 'reduce') {
      assert.equal(await card.locator('.notification-arrival-beams').count(), 0);
      assert.equal(await card.evaluate(node => node.getAnimations().length), 0);
      assert.equal(await card.evaluate(node => getComputedStyle(node).outlineStyle), 'solid');
    } else {
      const frame = card.locator('.notification-arrival-beams');
      assert.equal(await frame.locator('.notification-arrival-beam').count(), 2);
      const timing = await card.evaluate(node => {
        const lift = node.getAnimations()[0];
        const frame = node.querySelector('.notification-arrival-beams');
        const animations = frame.getAnimations({ subtree: true });
        for (const animation of [lift, ...animations]) {
          animation.pause();
          animation.currentTime = 700;
        }
        const beams = [...frame.querySelectorAll('g')].map(beam => beam.lastElementChild);
        return {
          lift: lift.effect.getTiming().duration,
          beams: beams.map(beam => beam.getAnimations()[0].effect.getTiming().duration),
          phase: Math.abs(parseFloat(getComputedStyle(beams[0]).strokeDashoffset) - parseFloat(getComputedStyle(beams[1]).strokeDashoffset)),
          transform: getComputedStyle(node).transform,
          bounds: { left: node.getBoundingClientRect().left, right: node.getBoundingClientRect().right, viewport: innerWidth },
        };
      });
      assert.equal(timing.lift, 3000);
      assert.deepEqual(timing.beams, [6000, 6000]);
      assert.equal(timing.phase, 500);
      assert.notEqual(timing.transform, 'none');
      assert.ok(timing.bounds.left >= 0 && timing.bounds.right <= timing.bounds.viewport);
      if (!overviews[source]) await page.screenshot({ path: resolve(root, `tmp/notification-arrival-${width}.png`) });
      await card.evaluate(node => node.getAnimations()[0].finish());
      assert.equal(await frame.count(), 1, 'The beams must outlast the lift.');
      await frame.evaluate(node => node.getAnimations({ subtree: true }).forEach(animation => animation.finish()));
      await frame.waitFor({ state: 'detached' });
      assert.equal(await card.evaluate(node => node.classList.contains('notification-arrival')), false);
    }

    await page.reload();
    assert.equal(await page.locator('.notification-arrival').count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('Notice arrival passed through Notifications and staff and Observer Overview links, including Standard and Classic views, keyboard opening, filters, timed lift and beams, mobile bounds and reduced motion.');
  const logs = JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_operational_logs.php')], {
    encoding: 'utf8', env: { ...process.env, ERC_LOGS_FIXTURE: '1' },
  }));
  const logCases = [
    { slug: 'call-log', prefix: 'call', markup: logs.calls, entry: logs.call, title: logs.call.subject, width: 1440 },
    { slug: 'it-faults', prefix: 'fault', markup: logs.it, entry: logs.fault, title: logs.fault.title, width: 390 },
  ];
  for (const { slug, prefix, markup, entry, title, width } of logCases) {
    const page = await browser.newPage({ viewport: { width, height: 800 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const logPath = '/tools/' + slug;
    const logHref = logPath + '?month=2026-10#' + prefix + '-1';
    const inbox = '<section data-notification-page-list><article data-page-notification-row>'
      + '<a data-page-notification-id="1" href="' + logHref + '">Open record</a></article></section>';
    await page.route('https://logs.test/**', route => {
      const path = new URL(route.request().url()).pathname;
      if (path === '/api/' + slug + '/1') {
        return route.fulfill({ json: { ok: true, data: { [prefix]: entry, events: [], can_manage: false } } });
      }
      if (path.startsWith('/api/')) return route.fulfill({ json: { ok: true, data: {} } });
      if (['/assets/app.js', '/assets/app.css', '/assets/' + slug + '.js'].includes(path)) {
        return route.fulfill({
          contentType: path.endsWith('.css') ? 'text/css' : 'application/javascript',
          body: readFileSync(resolve(root, 'public' + path), 'utf8'),
        });
      }
      if (path.startsWith('/assets/')) return route.fulfill({ status: 404 });
      if (path === logPath) {
        const html = markup.replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '')
          .replace('</body>', '<script src="/assets/app.js"></script><script src="/assets/' + slug + '.js"></script></body>');
        return route.fulfill({ contentType: 'text/html', body: html });
      }
      return route.fulfill({ contentType: 'text/html', body: '<!doctype html><body data-notifications-live="0" data-session-idle-minutes="0">'
        + inbox + '<script src="/assets/app.js"></script></body>' });
    });
    await page.goto('https://logs.test/notifications');
    const link = page.locator('[data-page-notification-id="1"]');
    assert.match(await link.getAttribute('href'), /month=2026-10&entry_alert=1#(call|fault)-1$/);
    await link.click();
    const dialog = page.locator('[data-' + prefix + '-detail-dialog]');
    await dialog.locator('.notification-arrival-beams').waitFor();
    assert.equal(await dialog.locator('[data-' + prefix + '-detail-title]').textContent(), title);
    assert.equal(new URL(page.url()).searchParams.has('entry_alert'), false);
    const timing = await dialog.evaluate(node => ({
      lift: node.getAnimations().map(animation => animation.effect.getTiming().duration),
      beams: [...node.querySelectorAll('.notification-arrival-beam')].map(beam => beam.lastElementChild.getAnimations()[0].effect.getTiming().duration),
    }));
    assert.ok(timing.lift.includes(3000));
    assert.deepEqual(timing.beams, [6000, 6000]);
    await page.keyboard.press('Escape');
    await dialog.locator('.notification-arrival-beams').waitFor({ state: 'detached' });
    await page.reload();
    await dialog.locator('[data-' + prefix + '-detail-title]').filter({ hasText: title }).waitFor();
    assert.equal(await dialog.locator('.notification-arrival-beams').count(), 0);
    assert.deepEqual(errors, []);
    await page.close();
  }
  console.log('Call Log and IT Fault notification links passed on desktop and mobile, including popup animation, cleanup and one-time playback.');
} finally {
  await browser.close();
}
