import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const path = (url) => fileURLToPath(new URL(url, import.meta.url));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const render = (file, view) => execFileSync('D:/Tools/php-8.5.11/php.exe', ['-r', String.raw`
    function e($value) { return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8'); }
    function hub_url($url) { return $url; }
    $dailyTasksData = ['view' => $argv[2], 'layout' => 'calendar',
        'date' => '2026-11-26', 'today' => '2026-11-26', 'timezone' => 'Europe/London', 'can_manage' => $argv[2] === 'team'];
    require $argv[1];
  `, file, view], {encoding:'utf8'});
const origin = 'https://daily-tasks-tabs.test';
const tone = (link) => {
  const style = getComputedStyle(link);
  return [style.borderTopStyle, style.borderTopColor, style.backgroundColor, style.boxShadow, style.minHeight, style.borderRadius];
};
try {
  for (const [width, view] of [[1440, 'team'], [540, 'team'], [390, 'team'], [320, 'team'], [390, 'mine']]) {
    const page = await browser.newPage({viewport:{width, height:680}, forcedColors:'none'});
    await page.route(origin + '/assets/**', route => {
      const asset = new URL(route.request().url()).pathname.split('/').at(-1);
      const css = asset === 'old-daily-tasks.css' ? path('daily-tasks.css.base') : path('../../public/assets/' + asset);
      return route.fulfill({path:css, contentType:'text/css'});
    });
    await page.route(origin + '/daily-tasks?*', route => {
      const baseline = new URL(route.request().url()).searchParams.get('baseline') === '1';
      const file = baseline ? path('daily-tasks.php.base') : path('../../views/daily-tasks.php');
      return route.fulfill({contentType:'text/html; charset=utf-8', body:
        '<!doctype html><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/assets/app.css"><link rel="stylesheet" href="/assets/'
        + (baseline ? 'old-daily-tasks.css' : 'daily-tasks.css') + '"></head><body>' + render(file, view) + '</body>'});
    });
    const layout = page.getByRole('navigation', { name:'Daily Tasks layout' });
    await page.goto(origin + '/daily-tasks?baseline=1');
    const original = await layout.getByRole('link').evaluateAll(links => links.map(link => {
      const style = getComputedStyle(link);
      return [style.borderTopStyle, style.borderTopColor, style.backgroundColor, style.boxShadow, style.minHeight, style.borderRadius];
    }));
    await page.goto(origin + '/daily-tasks?baseline=0');
    assert.deepEqual(await layout.getByRole('link').evaluateAll(links => links.map(link => {
      const style = getComputedStyle(link);
      return [style.borderTopStyle, style.borderTopColor, style.backgroundColor, style.boxShadow, style.minHeight, style.borderRadius];
    })), original);
    assert.equal(await layout.locator('[aria-current="page"]').textContent(), 'Calendar');
    assert.equal(await page.locator('.daily-task-navigation').evaluate(nav => nav.scrollWidth <= nav.clientWidth + 1), true);
    const views = page.locator('.daily-task-navigation > .section-tabs');
    assert.equal(await views.count(), Number(view === 'team'));
    if (view === 'team') {
      assert.equal(await views.locator('[aria-current="page"]').textContent(), 'Team Tasks');
      const selected = await views.getByRole('link', {name:'Team Tasks'}).evaluate(tone);
      const inactive = await views.getByRole('link', {name:'My Tasks'}).evaluate(tone);
      assert.equal(inactive[0], 'solid');
      assert.notEqual(inactive[1], 'rgba(0, 0, 0, 0)');
      assert.notEqual(inactive[2], selected[2]);
      assert.match(selected[3], /inset/);
      for (const target of ['My Tasks', 'Team Tasks', 'Recurring']) {
        const url = new URL(await views.getByRole('link', {name:target}).getAttribute('href'), origin);
        assert.equal(url.searchParams.get('date'), '2026-11-26');
        assert.equal(url.searchParams.get('layout'), target === 'Recurring' ? null : 'calendar');
      }
      if (width === 390 || width === 1440) await page.screenshot({path:path('team-' + width + '.png')});
    }
    console.log('Daily Tasks tabs and original Checklist/Calendar styling verified for ' + view + ' at ' + width + 'px.');
    await page.close();
  }
} finally {
  await browser.close();
}
