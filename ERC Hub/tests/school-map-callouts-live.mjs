import assert from 'node:assert/strict';
import {readFileSync, writeFileSync} from 'node:fs';
import {createRequire} from 'node:module';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const require = createRequire(import.meta.url);
const {chromium} = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const geometry = require('../public/assets/map-callouts.js');
if (!process.env.ERC_UI_LIVE_USER || !process.env.ERC_UI_LIVE_PASSWORD) throw new Error('Supply sign-in details through environment variables.');
const browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context = await browser.newContext({viewport: {width: 1440, height: 1000}, reducedMotion: 'reduce'});
const page = await context.newPage(), errors = [], writes = [];
page.on('pageerror', error => errors.push(error.message));
await context.route('**/api/**', route => {
  if (new URL(route.request().url()).hostname === 'erchub.co.uk' && !['GET', 'HEAD'].includes(route.request().method()) && new URL(route.request().url()).pathname !== '/api/session/activity') {
    writes.push(new URL(route.request().url()).pathname); return route.abort();
  }
  return route.continue();
});
const preview = process.env.ERC_MAP_PREVIEW === '1';
if (preview) {
  // Read-only pre-publication check: actual report data and postcode lookup,
  // with just this disposable browser's presentation assets replaced locally.
  const toolbar = readFileSync(resolve(root, 'views/school-reports-summary.php'), 'utf8').match(/<div class="monthly-map-tools[\s\S]*?<\/div><\/div>/)?.[0];
  if (!toolbar) throw new Error('The local map toolbar was not found.');
  await context.route('**/assets/school-monthly.css*', route => route.fulfill({contentType: 'text/css', body: readFileSync(resolve(root, 'public/assets/school-monthly.css'), 'utf8')}));
  for (const file of ['map-callouts.js', 'school-monthly.js']) await context.route(`**/assets/${file}*`, route => route.fulfill({
    contentType: 'application/javascript', body: readFileSync(resolve(root, 'public/assets', file), 'utf8')}));
  await context.route('**/tools/reports/summary**', async route => {
    const response = await route.fetch(), html = await response.text();
    return route.fulfill({response, body: html.includes('data-map-tools') ? html : html.replace('<div class="monthly-map-body">', '<div class="monthly-map-body">' + toolbar)});
  });
}
try {
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click(); await page.waitForURL(url => !url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/tools/reports/summary?month=2026-10');
  await page.locator('[data-map-plot] svg').first().waitFor({timeout: 30000});
  const reportLinks = await page.locator('.monthly-school-row a').evaluateAll(links => links.map(link => link.getAttribute('href')));
  const maps = await page.locator('[data-monthly-map]').evaluateAll(sheets => sheets.map(sheet => {
    const svg = sheet.querySelector('svg');
    return {markers: [...svg.querySelectorAll('[data-map-incident]')].map(marker => marker.dataset.mapIncident),
      labels: [...svg.querySelectorAll('[data-map-callout]')].map(group => {
        const box = JSON.parse(group.dataset.mapLabelBox);
        const line = [...svg.querySelectorAll('[data-map-leader]')].find(line => line.dataset.mapLeader === group.dataset.mapCallout);
        return {id: group.dataset.mapCallout, report: group.dataset.mapLabelReport, box: {x: box.x, y: box.y, width: box.width, height: box.height},
          path: [...line.points].map(point => ({x: point.x, y: point.y})),
          textFits: [...group.querySelectorAll('tspan')].every(span => {
            const text = span.getBBox(); return text.x >= box.x - 1 && text.x + text.width <= box.x + box.width + 1 && text.y >= box.y - 1 && text.y + text.height <= box.y + box.height + 1;
          })};
      })};
  }));
  if (process.env.ERC_MAP_LAYOUT_OUTPUT) {
    const model = await page.locator('[data-monthly-map]').first().evaluate(sheet => {
      const svg = sheet.querySelector('svg'), context = [...svg.querySelectorAll('[data-map-incident]')].map(marker => ({
        id: marker.dataset.mapIncident, x: Number(marker.querySelector('circle').getAttribute('cx')), y: Number(marker.querySelector('circle').getAttribute('cy'))}));
      const measuring = document.createElement('canvas').getContext('2d'); measuring.font = '700 17px Arial';
      const obstacles = [...svg.querySelectorAll('[data-map-base] g[clip-path] > text')].map(text => {
        const width = measuring.measureText(text.textContent).width + text.textContent.length * 1.2 + 4;
        return {x: Number(text.getAttribute('x')) - width / 2, y: Number(text.getAttribute('y')) - 19, width, height: 25};
      });
      const input = [...svg.querySelectorAll('[data-map-callout]')].map(group => {
        const box = JSON.parse(group.dataset.mapLabelBox), marker = context.find(marker => marker.id === group.dataset.mapLabelReport);
        return {id: group.dataset.mapCallout, x: marker.x, y: marker.y, width: box.width, height: box.height, portOffset: box.height > 150 ? box.height / 2 : 15};
      });
      return {input, options: {context, obstacles}};
    });
    writeFileSync(process.env.ERC_MAP_LAYOUT_OUTPUT, JSON.stringify(model, null, 2) + '\n');
  }
  assert.ok(maps[0].markers.length > 0);
  assert.equal(await page.locator('[data-map-callout] rect').count(), 0, 'Captions must not have background panels.');
  assert.ok(new Set(maps.flatMap(map => map.labels.map(label => Math.round(label.box.x)))).size > 4, 'Captions must float near markers rather than occupy side columns.');
  assert.deepEqual([...new Set(maps.flatMap(map => map.labels.map(label => label.report)))].sort(), [...maps[0].markers].sort(), 'Each plotted report needs a visible school/location callout.');
  for (const map of maps) for (const label of map.labels) {
    assert.ok(label.textFits);
    for (const other of map.labels) if (label !== other) {
      assert.ok(!geometry.overlaps(label.box, other.box, 1));
      for (let a = 1; a < label.path.length; a++) for (let b = 1; b < other.path.length; b++) {
        assert.ok(geometry.intersections(label.path[a - 1], label.path[a], other.path[b - 1], other.path[b]).every(hit =>
          Math.hypot(hit.x - label.path[0].x, hit.y - label.path[0].y) < 10.03 && Math.hypot(hit.x - other.path[0].x, hit.y - other.path[0].y) < 10.03));
      }
    }
  }
  // Opt-in local visual review; normal live checks never persist report content.
  if (process.env.ERC_MAP_SCREENSHOT) await page.locator('[data-monthly-map]').first().screenshot({path: process.env.ERC_MAP_SCREENSHOT});
  for (const width of [1440, 390]) {
    await page.setViewportSize({width, height: 1000});
    const first = page.locator('[data-monthly-map]').first(), plot = first.locator('[data-map-plot]');
    await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
    assert.ok(await first.evaluate(sheet => {
      const map = sheet.querySelector('[data-map-frame]').getBoundingClientRect(), viewport = sheet.querySelector('[data-map-plot]');
      return map.width >= viewport.clientWidth * .995 && map.width >= sheet.getBoundingClientRect().width * (window.innerWidth > 650 ? .9 : .84)
        && sheet.querySelector('[data-map-note]').getBoundingClientRect().bottom <= sheet.getBoundingClientRect().bottom + 1;
    }), 'The live summary preview must fill its available map width.');
    await first.locator('[data-map-zoom="in"]').click();
    await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
    assert.ok(await plot.evaluate(node => node.scrollWidth > node.clientWidth));
    await first.locator('[data-map-zoom="fit"]').click();
    assert.equal(await plot.getAttribute('data-zoom'), '1');
  }
  await page.setViewportSize({width: 1440, height: 1000});
  await page.emulateMedia({media: 'print'});
  await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
  assert.equal(await page.locator('[data-monthly-map]').evaluateAll(sheets => sheets.every(sheet => {
    const bounds = sheet.getBoundingClientRect(), note = sheet.querySelector('[data-map-note]').getBoundingClientRect();
    const map = sheet.querySelector('[data-map-frame]').getBoundingClientRect();
    return Math.abs(bounds.height - 297 * 96 / 25.4) < 1 && note.bottom <= bounds.bottom + 1
      && map.width >= bounds.width * .9 && map.height >= bounds.height * .75;
  })), true);
  if (process.env.ERC_MAP_PRINT_SCREENSHOT) await page.locator('[data-monthly-map]').first().screenshot({path: process.env.ERC_MAP_PRINT_SCREENSHOT});
  assert.deepEqual(await page.locator('.monthly-school-row a').evaluateAll(links => links.map(link => link.getAttribute('href'))), reportLinks);
  assert.deepEqual(errors, []); assert.deepEqual(writes, []);
  console.log(`${preview ? 'Pre-publication browser preview' : 'Live heatmap'}: ${maps[0].markers.length} actual October markers, ${maps.flatMap(map => map.labels).length} complete callouts on ${maps.length} map page(s), no label/leader crossings, mobile zoom and A4 bounds passed. Read-only; no reports or settings changed.`);
} finally {await context.close(); await browser.close();}
