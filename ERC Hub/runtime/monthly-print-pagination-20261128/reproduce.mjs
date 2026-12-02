import assert from 'node:assert/strict';
import { spawn, execFileSync } from 'node:child_process';
import { createServer } from 'node:net';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { resolve } from 'node:path';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const output = resolve('tmp/pdfs/print-pagination-20261128');
await mkdir(output, { recursive: true });
const listener = createServer();
await new Promise(done => listener.listen(0, '127.0.0.1', done));
const port = listener.address().port;
await new Promise(done => listener.close(done));
const origin = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe',
  ['-S', `127.0.0.1:${port}`, '-t', 'public', 'runtime/monthly-print-pagination-20261128/report-print-router.php'],
  { env: { ...process.env, ERC_HUB_CONFIG: resolve('config/config.example.php') }, windowsHide: true, stdio: ['ignore', 'ignore', 'pipe'] });
let serverLog = '';
server.stderr.on('data', chunk => { serverLog += chunk; });
let browser;
try {
  for (let attempt = 0; attempt < 50; attempt++) {
    try { if ((await fetch(origin + '/assets/app.css')).ok) break; } catch {}
    await new Promise(done => setTimeout(done, 100));
  }
  browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  for (const [label, width, route, options = {}] of [
    ['after-a4', 1440, '/tools/reports/summary?shell=hub'],
    ['after-printer', 1440, '/tools/reports/summary?shell=hub', { preferCSSPageSize: false }],
    ['after-a5', 390, '/tools/reports/summary?shell=hub', { format: 'A5', preferCSSPageSize: false }],
    ['after-many', 1440, '/tools/reports/summary?shell=hub&case=many'],
    ['after-long', 390, '/tools/reports/summary?shell=hub&case=long'],
    ['after-empty', 390, '/tools/reports/summary?shell=hub&case=empty'],
    ['after-single', 1440, '/tools/reports/71'],
    ['after-observer', 390, '/tools/reports/71?observer=1'],
    ['after-batch', 390, '/tools/reports?print=1'],
    ['after-generic', 390, '/generic'],
  ]) {
    const page = await browser.newPage({ viewport: { width, height: 1050 }, reducedMotion: 'reduce' });
    await page.route('**/api/**', route => route.fulfill({ json: {} }));
    await page.route('https://api.postcodes.io/**', async route => {
      const headers = { 'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Methods': 'POST, OPTIONS', 'Access-Control-Allow-Headers': 'Content-Type' };
      if (route.request().method() === 'OPTIONS') return route.fulfill({ headers, status: 204 });
      const { postcodes } = route.request().postDataJSON();
      return route.fulfill({ headers, json: { status: 200, result: postcodes.map(query =>
        ({ query, result: { postcode: query, longitude: -2.449419, latitude: 53.569182 } })) } });
    });
    await page.addInitScript(() => { window.print = () => { window.didClickPrint = true; }; });
    await page.goto(origin + route);
    const print = page.locator('[data-print-report]');
    if (await print.count()) {
      await print.click();
      await page.waitForFunction(() => window.didClickPrint);
    }
    const path = resolve(output, label + '.pdf');
    await page.pdf({ path, format: 'A4', preferCSSPageSize: true, displayHeaderFooter: true, printBackground: true, ...options });
    const pages = JSON.parse(execFileSync('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/python/python.exe',
      ['-c', 'import json,sys; from pypdf import PdfReader; print(json.dumps([" ".join(p.extract_text().split()) for p in PdfReader(sys.argv[1]).pages]));', path], { encoding: 'utf8' }));
    if (route.startsWith('/tools/reports/summary')) {
      assert.match(pages[0], /UK School Lockdown/);
      assert.match(pages.at(-1), /Heat Map of School/);
      if (options.format !== 'A5') assert.equal(pages.length, await page.locator('.monthly-sheets > .monthly-sheet').count());
    } else if (route.startsWith('/tools/reports/71')) {
      assert.equal(pages.length, 1);
      assert.match(pages[0], /INCIDENT RECORD #71/);
      assert.match(pages[0], /Final status confirmed/);
    } else if (label === 'after-batch') {
      assert.ok(pages.length >= 4);
      assert.match(pages[0], /INCIDENT RECORD #71/);
      assert.match(pages[1], /INCIDENT RECORD #72/);
      assert.match(pages.at(-1), /INCIDENT RECORD #73/);
      assert.match(pages.at(-1), /Final status confirmed/);
      assert.equal([...pages.join(' ').matchAll(/Narrative paragraph \d+\./g)].length, 15, 'Keep every paragraph of the long incident.');
    } else {
      assert.equal(pages.length, 1);
      assert.match(pages[0], /AG Lockdown ERC Hub/);
      assert.match(pages[0], /Example printable Hub content/);
    }
    console.log(label, pages.length, 'pages', pages.map(text => text.slice(0, 55)));
    await page.close();
  }
} catch (error) {
  console.error(serverLog.split('\n').slice(-35).join('\n'));
  throw error;
} finally {
  await browser?.close();
  server.kill();
}
