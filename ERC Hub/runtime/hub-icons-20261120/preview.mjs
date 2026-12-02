import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const out = dirname(fileURLToPath(import.meta.url));
const root = resolve(out, '../..');
const php = 'D:/Tools/php-8.5.11/php.exe';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const host = 'https://hub-icons.test';
const render = (name) => execFileSync(php, [resolve(root, 'tests/test_site_navigation.php')], {
  encoding:'utf8', env:{ ...process.env, ERC_ADMIN_MODE_FIXTURE:name },
}).replace('data-notifications-live="1"', 'data-notifications-live="0"').replace('data-session-idle-minutes="10"', 'data-session-idle-minutes="0"');
const fixtures = { '/resources':render('hub'), '/admin':render('overview') };
const mime = { js:'text/javascript', css:'text/css', svg:'image/svg+xml', png:'image/png', woff2:'font/woff2' };
const browser = await chromium.launch({ headless:true, executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const [width, height] of [[1440, 850], [768, 960], [390, 850], [320, 720]]) {
    const page = await browser.newPage({ viewport:{ width, height }, reducedMotion:'reduce' });
    page.setDefaultTimeout(8000);
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route(host + '/**', async route => {
      const path = new URL(route.request().url()).pathname;
      if (/^\/assets\/[a-z0-9._-]+$/i.test(path)) {
        try { return route.fulfill({ body:await readFile(resolve(root, 'public', path.slice(1))), contentType:mime[path.split('.').at(-1)] }); }
        catch { return route.fulfill({ status:404 }); }
      }
      return route.fulfill({ body:fixtures[path] || fixtures['/resources'], contentType:'text/html; charset=utf-8' });
    });
    for (const [path, slug] of [['/resources', 'resources'], ['/admin', 'admin']]) {
      await page.goto(host + path);
      if (path === '/admin' && width <= 900) await page.getByRole('button', { name:'Admin Sections' }).click();
      await page.waitForFunction(() => [...document.querySelectorAll('.hub-icon')]
        .filter(icon => icon.getBoundingClientRect().width > 0)
        .every(icon => icon.getBBox().width > 0));
      const visibleIconCount = await page.locator('svg.hub-icon:visible').count();
      assert.ok(visibleIconCount > 10, `Missing visible icons at ${width}px on ${path}`);
      const docScrollWidth = await page.evaluate(() => document.documentElement.scrollWidth);
      assert.ok(docScrollWidth <= width + 1, `Document overflows by ${docScrollWidth - width}px on ${path}`);
      if (width === 1440 || width === 390) await page.screenshot({ path:resolve(out, slug + '-' + width + '.png') });
      console.log(slug, width, visibleIconCount + ' visible symbols', 'no page overflow');
    }
    assert.deepEqual(errors, []);
    await page.close();
  }
} finally { await browser.close(); }
