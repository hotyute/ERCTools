import assert from 'node:assert/strict';
import { execFileSync, spawn } from 'node:child_process';
import { readFile, mkdtemp, unlink, rmdir } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { join, resolve } from 'node:path';

const root = process.cwd();
const stage = resolve('runtime/daily-tasks-button-alignment-20261111');
const folder = await mkdtemp(join(stage, 'browser-'));
const database = join(folder, 'tasks.sqlite');
const php = 'D:/Tools/php-8.5.11/php.exe';
const env = { ...process.env, ERC_DAILY_TASK_TEST_DB: database };
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const base = 'http://127.0.0.1:18963';
const original = await readFile(join(stage, 'daily-tasks.base.css'), 'utf8');
execFileSync(php, ['tests/daily-tasks-router.php'], { cwd: root, env });
const server = spawn(php, ['-S', '127.0.0.1:18963', '-t', 'public', 'tests/daily-tasks-router.php'], {
  cwd: root, env, stdio: 'ignore', windowsHide: true,
});

let browser;
try {
  for (let attempt = 0; attempt < 30; attempt++) {
    try { if ((await fetch(base + '/api/daily-tasks')).ok) break; } catch {}
    await new Promise(resolve => setTimeout(resolve, 100));
  }
  browser = await chromium.launch({
    headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe',
  });
  const page = await browser.newPage({ extraHTTPHeaders: { 'X-Test-User': '2' } });
  await page.route('**/assets/daily-tasks.css', route => route.fulfill({ body: original, contentType: 'text/css' }));

  async function offsets(layout) {
    await page.goto(base + '/resources/daily-tasks?view=mine&layout=' + layout);
    await page.evaluate(() => document.fonts.ready);
    return page.locator('.daily-task-toolbar-actions a.button').evaluateAll(links => links.map(link => {
      const range = document.createRange();
      range.selectNodeContents(link);
      const text = range.getBoundingClientRect();
      const button = link.getBoundingClientRect();
      return {
        label: link.getAttribute('aria-label') || link.textContent,
        x: Number(((text.left + text.right - button.left - button.right) / 2).toFixed(2)),
        y: Number(((text.top + text.bottom - button.top - button.bottom) / 2).toFixed(2)),
      };
    }));
  }
  const before = await offsets('day');
  assert.equal(before.length, 3);
  assert.ok(before.every(({ y }) => y < -3), JSON.stringify(before));
  await page.unroute('**/assets/daily-tasks.css');
  for (const width of [1920, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    for (const layout of ['day', 'calendar']) {
      const after = await offsets(layout);
      assert.equal(after.length, 3);
      assert.ok(after.every(({ x, y }) => Math.abs(x) <= 1 && Math.abs(y) <= 2), JSON.stringify(after));
      assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
      console.log(`${layout}, ${width}px: ${JSON.stringify(after)}`);
    }
  }
} finally {
  await browser?.close();
  if (server.exitCode === null) {
    const exited = new Promise(resolve => server.once('exit', resolve));
    server.kill();
    await exited;
  }
  await unlink(database);
  await rmdir(folder);
}
