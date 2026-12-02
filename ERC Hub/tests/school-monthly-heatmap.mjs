import assert from 'node:assert/strict';
import { spawn } from 'node:child_process';
import { createServer } from 'node:net';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const reservation = createServer();
await new Promise((done) => reservation.listen(0, '127.0.0.1', done));
const port = reservation.address().port;
await new Promise((done) => reservation.close(done));
const origin = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/school-monthly-heatmap-fixture.php'], {
  cwd: root, env: { ...process.env, ERC_HUB_CONFIG: resolve(root, 'config/config.example.php') }, stdio: ['ignore', 'ignore', 'pipe'],
});
let serverErrors = '';
server.stderr.on('data', (chunk) => { serverErrors += chunk; });
let browser;
try {
  let ready = false;
  for (let attempt = 0; attempt < 50; attempt++) {
    try { await fetch(origin); ready = true; break; } catch { await new Promise((done) => setTimeout(done, 100)); }
  }
  assert.ok(ready, `The PHP test server did not start. ${serverErrors}`);
  const connectSources = (policy) => policy.match(/(?:^|;)\s*connect-src\s+([^;]+)/)?.[1];
  const summaryPath = '/tools/reports/summary?month=2026-09';
  const summaryPolicy = (await fetch(origin + summaryPath)).headers.get('content-security-policy');
  assert.equal(connectSources(summaryPolicy), "'self' https://api.postcodes.io");
  for (const path of ['/', '/tools/reports', '/tools/reports/1', '/resources/training', '/tools/reports/summary/other', '/?next=/tools/reports/summary']) {
    const policy = (await fetch(origin + path)).headers.get('content-security-policy');
    assert.equal(connectSources(policy), "'self'", `${path} must retain the same-origin-only connection policy.`);
  }
  for (const path of ['/messages', '/tools/notice-board', '/admin/playground/notice-board-lab']) {
    const policy = (await fetch(origin + path)).headers.get('content-security-policy');
    assert.equal(connectSources(policy), "'self' https:", 'Existing browser link previews must keep their policy.');
  }
  for (const directive of ["script-src 'self'", "frame-src 'self'", "img-src 'self' data: blob:", "frame-ancestors 'none'"]) {
    assert.ok(summaryPolicy.includes(directive), `The heatmap allowance must not weaken ${directive}.`);
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  const coordinates = { BL35NA: [-2.449419, 53.569182], SW1A1AA: [-0.141588, 51.501009], ZE10AA: [-1.145, 60.155] };
  const basemap = readFileSync(resolve(root, 'public/assets/british-isles-land.json'), 'utf8');
  const geometry = JSON.parse(basemap);
  assert.equal(geometry.source.license, 'Public domain');
  assert.equal(geometry.features.length, 5);
  for (const [mode, width] of [['success', 1440], ['success', 390], ['print-wait', 1440], ['unavailable', 390], ['land-unavailable', 390]]) {
    const page = await browser.newPage({ viewport: { width, height: 1000 } });
    const errors = []; const calls = [];
    let releaseLand;
    const landReady = new Promise((done) => { releaseLand = done; });
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('**/assets/british-isles-land.json*', async (route) => {
      if (mode === 'print-wait') await landReady;
      return route.fulfill({ status: mode === 'land-unavailable' ? 503 : 200, contentType: 'application/json', body: basemap });
    });
    await page.route('https://api.postcodes.io/**', async (route) => {
      const request = route.request();
      const headers = { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Methods': 'POST, OPTIONS', 'Access-Control-Allow-Headers': 'Content-Type' };
      if (request.method() === 'OPTIONS') return route.fulfill({ status: 204, headers });
      const body = request.postDataJSON();
      calls.push({ method: request.method(), body, cookie: request.headers().cookie });
      if (mode === 'unavailable') return route.fulfill({ status: 503, headers, body: 'Unavailable' });
      await route.fulfill({ contentType: 'application/json', headers, body: JSON.stringify({ status: 200, result: body.postcodes.map((query) => ({
        query, result: { postcode: query, longitude: coordinates[query][0], latitude: coordinates[query][1] },
      })) }) });
    });
    await page.goto(origin + summaryPath);
    if (mode === 'print-wait') {
      await page.evaluate(() => { window.__printed = 0; window.print = () => window.__printed++; });
      await page.locator('[data-print-report]').click();
      assert.equal(await page.locator('[data-print-report]').isDisabled(), true);
      assert.equal(await page.evaluate(() => window.__printed), 0, 'Printing must wait for the local basemap as well as postcode coordinates.');
      releaseLand();
      await page.waitForFunction(() => window.__printed === 1);
    }
    if (mode === 'success' || mode === 'print-wait') {
      await page.locator('[data-map-plot] svg').waitFor();
      assert.equal(await page.locator('[data-map-incident]').count(), 3, 'Plot one marker per located incident, not per school, including Shetland.');
      assert.match(await page.locator('[data-map-note]').textContent(), /^3 of 4 incident reports mapped/);
      assert.equal(await page.locator('[data-map-land]').count(), 5, 'Detailed land paths include the UK, Ireland and the Crown Dependencies.');
      assert.ok((await page.locator('[data-map-land="GBR"]').getAttribute('d')).match(/[ML]/g).length > 1000, 'The UK outline must not regress to a coarse polygon.');
      assert.equal(await page.locator('[data-map-land]').evaluateAll(paths => paths.every(path => !path.getAttribute('d').includes('NaN'))), true);
      assert.equal(await page.evaluate(() => {
        const svg = document.querySelector('[data-map-plot] svg');
        const marker = document.querySelector('[data-map-incident="1"] circle:last-child');
        const location = svg.createSVGPoint(); location.x = Number(marker.getAttribute('cx')); location.y = Number(marker.getAttribute('cy'));
        return document.querySelector('[data-map-land="GBR"]').isPointInFill(location);
      }), true, 'The Bolton marker must align with the UK land, using the same projection.');
      assert.equal(await page.locator('[data-map-incident="4"] circle:last-child').evaluate(marker => Number(marker.getAttribute('cy')) > 0 && Number(marker.getAttribute('cy')) < 140), true, 'Northern-island locations must be visible in the map frame.');
      assert.equal(calls.length, 1, 'Shared postcodes should be looked up only once.');
      assert.deepEqual(calls[0].body, { postcodes: ['BL35NA', 'SW1A1AA', 'ZE10AA'] });
      assert.equal(calls[0].method, 'POST'); assert.equal(calls[0].cookie, undefined);
      await page.evaluate(() => { window.__printed = 0; window.print = () => window.__printed++; });
      await page.locator('[data-print-report]').click();
      assert.equal(await page.evaluate(() => window.__printed), 1);
      await page.locator('[data-monthly-map]').scrollIntoViewIfNeeded();
      assert.equal(await page.locator('[data-map-plot]').evaluate((node) => node.getBoundingClientRect().right <= innerWidth), true);
      if (process.env.ERC_REPORTS_HEATMAP_OUTPUT) await page.locator('[data-monthly-map]').screenshot({ path: resolve(process.env.ERC_REPORTS_HEATMAP_OUTPUT, `reports-heatmap-${width}.png`) });
      if (width === 1440) {
        await page.setViewportSize({ width: Math.ceil(210 * 96 / 25.4), height: Math.ceil(297 * 96 / 25.4) });
        await page.emulateMedia({ media: 'print' });
        assert.equal(await page.locator('[data-map-land]').count(), 5);
        assert.equal(await page.locator('[data-monthly-map]').evaluate(section => {
          const rectangle = section.getBoundingClientRect();
          const lastLine = section.querySelector('[data-map-note]').getBoundingClientRect();
          return Math.abs(rectangle.height - 296 * 96 / 25.4) < 1 && lastLine.bottom < rectangle.bottom;
        }), true, 'The full map and caption must fit one A4 portrait page.');
        if (process.env.ERC_REPORTS_HEATMAP_OUTPUT) await page.locator('[data-monthly-map]').screenshot({ path: resolve(process.env.ERC_REPORTS_HEATMAP_OUTPUT, 'reports-heatmap-print.png') });
      }
    } else {
      await page.waitForFunction(() => document.querySelector('[data-map-plot]').textContent.includes('temporarily unavailable'));
      assert.equal(await page.locator('[data-map-plot] svg').count(), 0, 'Lookup failures must not invent locations.');
    }
    // The external map service is allowed; arbitrary external connections are not.
    assert.equal(await page.evaluate(async () => { try { await fetch('https://not-allowed.invalid/'); return true; } catch { return false; } }), false);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`Reports heatmap ${mode} ${width}px: real bootstrap policy, map lookup, markers and restricted external access passed.`);
  }
} finally {
  if (browser) await browser.close();
  server.kill();
}
