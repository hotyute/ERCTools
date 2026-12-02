import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';
import {createRequire} from 'node:module';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const {chromium} = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const geometry = createRequire(import.meta.url)('../public/assets/map-callouts.js');
const reservation = createServer(); await new Promise(done => reservation.listen(0, '127.0.0.1', done));
const port = reservation.address().port; await new Promise(done => reservation.close(done));
const origin = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/school-monthly-heatmap-fixture.php'], {
  cwd: root, env: {...process.env, ERC_HUB_CONFIG: resolve(root, 'config/config.example.php')}, stdio: ['ignore', 'ignore', 'pipe'],
});
let serverErrors = '', browser;
server.stderr.on('data', chunk => {serverErrors += chunk;});
const locations = [[-1.61, 54.97], [.9, 51.88], [-.14, 51.5], [-.89, 52.24], [-1.15, 52.64], [-1.1, 53.96], [-1.89, 52.48], [-2.59, 51.45], [.13, 52.2], [-5.93, 54.59], [-2.09, 57.15]];
const normalized = value => value.replace(/\s/g, '');
function fixture(mode) {
  const count = mode === 'overflow' ? 36 : mode === 'multicampus' ? 17 : mode === 'cluster' ? 19 : mode === 'coincident' ? 12 : mode === 'unmapped' ? 4 : mode === 'unsafe' ? 3 : 11;
  const schools = [], positions = {};
  for (let index = 0; index < count; index++) {
    const postcode = mode === 'coincident' ? 'SW1A 1AA' : `AB1 ${index % 10}${String.fromCharCode(65 + Math.floor(index / 10))}A`;
    const [longitude, latitude] = mode === 'cluster' || mode === 'coincident' ? [-.14 + index % 4 * .001, 51.5 + index % 5 * .001] : locations[index % locations.length];
    schools.push({report_id: mode === 'multicampus' ? 1 : index + 1, incident_date: `2026-09-${String(index % 28 + 1).padStart(2, '0')}`,
      name: mode === 'overflow' ? `Saint ${'International Community and Technology '.repeat(4)}Academy ${index + 1}`
        : mode === 'unsafe' ? `School <img src=x onerror=window.__injected=1> & Academy ${index + 1}` : `Example ${index % 2 ? 'Secondary Academy' : 'Community Primary School'} ${index + 1}`,
      address: `Example Road, Example Town, ${postcode}`});
    positions[normalized(postcode)] = {postcode, longitude, latitude, admin_ward: `Ward ${index + 1}`, admin_district: mode === 'unsafe' ? '<svg onload=window.__injected=1>' : `Example Town ${index + 1}`};
  }
  if (mode === 'unmapped') { positions[normalized(schools[0].address.match(/AB1 .{3}/)[0])] = null; positions[normalized(schools[1].address.match(/AB1 .{3}/)[0])].latitude = null; }
  return {schools, positions};
}
function verifyGeometry(maps) {
  for (const map of maps) for (const label of map.labels) {
    assert.ok(label.textFits, 'SVG name/location text must fit its allocated label rectangle: ' + JSON.stringify(label));
    assert.ok(label.box.x >= map.frame.x - 1 && label.box.y >= map.frame.y - 1);
    assert.ok(label.box.x + label.box.width <= map.frame.x + map.frame.width + 1);
    assert.ok(label.box.y + label.box.height <= map.frame.y + map.frame.height + 1);
    assert.ok(label.path.every(point => point.x >= map.frame.x && point.x <= map.frame.x + map.frame.width && point.y >= map.frame.y && point.y <= map.frame.y + map.frame.height));
    for (const other of map.labels) if (other !== label) {
      assert.ok(!geometry.overlaps(label.box, other.box, 1), 'Rendered callout rectangles must not overlap.');
      const corners = [{x: other.box.x, y: other.box.y}, {x: other.box.x + other.box.width, y: other.box.y},
        {x: other.box.x + other.box.width, y: other.box.y + other.box.height}, {x: other.box.x, y: other.box.y + other.box.height}];
      for (let a = 1; a < label.path.length; a++) {
        for (let b = 1; b < other.path.length; b++) {
          const hits = geometry.intersections(label.path[a - 1], label.path[a], other.path[b - 1], other.path[b]);
          assert.ok(hits.every(hit => Math.hypot(hit.x - label.path[0].x, hit.y - label.path[0].y) < 10.03
            && Math.hypot(hit.x - other.path[0].x, hit.y - other.path[0].y) < 10.03), 'Visible leaders must not cross outside their common marker origin.');
        }
        assert.ok(corners.every((point, index) => !geometry.intersections(label.path[a - 1], label.path[a], point, corners[(index + 1) % 4]).length), 'Leaders must not pass through another label.');
      }
    }
  }
}
try {
  let ready = false;
  for (let attempt = 0; attempt < 50; attempt++) {try {const response = await fetch(origin); await response.arrayBuffer(); ready = true; break;} catch {await new Promise(done => setTimeout(done, 100));}}
  assert.ok(ready, serverErrors);
  browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
  for (const [mode, width] of [['standard', 1440], ['standard', 390], ['cluster', 1440], ['coincident', 390], ['overflow', 1440], ['multicampus', 1440], ['unmapped', 390], ['unsafe', 1440]]) {
    if (process.env.ERC_CALLOUT_MODE && mode !== process.env.ERC_CALLOUT_MODE) continue;
    const {schools, positions} = fixture(mode), page = await browser.newPage({viewport: {width, height: 1000}, reducedMotion: 'reduce'});
    const errors = [], calls = []; page.on('pageerror', error => errors.push(error.message));
    await page.route(`${origin}/tools/reports/summary*`, async route => {
      const response = await route.fetch();
      const json = JSON.stringify(schools).replace(/</g, '\\u003c').replace(/>/g, '\\u003e').replace(/&/g, '\\u0026');
      const html = (await response.text()).replace(/(<script type="application\/json" data-map-schools>)[\s\S]*?(<\/script>)/, `$1${json}$2`)
        .replace('· 4 reports at school postcode locations', `· ${new Set(schools.map(school => school.report_id)).size} reports at school postcode locations`);
      return route.fulfill({response, body: html});
    });
    await page.route('https://api.postcodes.io/**', async route => {
      const headers = {'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Methods': 'POST, OPTIONS', 'Access-Control-Allow-Headers': 'Content-Type'};
      if (route.request().method() === 'OPTIONS') return route.fulfill({status: 204, headers});
      calls.push({url: route.request().url(), body: route.request().postDataJSON()});
      return route.fulfill({contentType: 'application/json', headers, body: JSON.stringify({status: 200,
        result: route.request().postDataJSON().postcodes.map(query => ({query, result: positions[query]}))})});
    });
    await page.goto(`${origin}/tools/reports/summary?labels=${mode}`);
    await page.locator('[data-map-plot] svg').first().waitFor({timeout: 30000});
    const maps = await page.locator('[data-monthly-map]').evaluateAll(sheets => sheets.map(sheet => {
      const svg = sheet.querySelector('[data-map-plot] svg'), frame = svg.viewBox.baseVal;
      return {frame: {x: frame.x, y: frame.y, width: frame.width, height: frame.height},
        labels: [...svg.querySelectorAll('[data-map-callout]')].map(group => {
          const box = JSON.parse(group.dataset.mapLabelBox), bounds = {x: box.x, y: box.y, width: box.width, height: box.height};
          const polyline = [...svg.querySelectorAll('[data-map-leader]')].find(line => line.dataset.mapLeader === group.dataset.mapCallout);
          return {id: group.dataset.mapCallout, reportId: group.dataset.mapLabelReport, text: group.querySelector('text').textContent,
            box: bounds, path: [...polyline.points].map(point => ({x: point.x, y: point.y})),
            textBounds: [...group.querySelectorAll('tspan')].map(span => {const box = span.getBBox(); return {x: box.x, y: box.y, width: box.width, height: box.height};}),
            textFits: [...group.querySelectorAll('tspan')].every(span => {const text = span.getBBox(); return text.x >= box.x - 1 && text.x + text.width <= box.x + box.width + 1 && text.y >= box.y - 1 && text.y + text.height <= box.y + box.height + 1;})};
        })};
    }));
    verifyGeometry(maps);
    const labels = maps.flatMap(map => map.labels), expected = mode === 'unmapped' ? schools.slice(2) : schools;
    for (const school of expected) assert.ok(normalized(labels.filter(label => label.reportId === String(school.report_id)).map(label => label.text).join('')).includes(normalized(school.name)), 'Every located school name must be present without truncation.');
    assert.equal(new Set(labels.map(label => label.id)).size, labels.length);
    assert.equal(new Set(labels.map(label => label.reportId)).size, new Set(expected.map(school => school.report_id)).size);
    assert.ok(labels.every(label => label.text.includes('Example Town') || mode === 'unsafe'));
    assert.ok(labels.every(label => !label.text.includes('Ward') && !label.text.includes('Example Road') && !label.text.includes('Sept 2026')), 'Captions need only school names and short localities.');
    assert.equal(await page.locator('[data-map-callout] rect').count(), 0, 'School/location captions must have no background panels.');
    if (mode === 'standard') {
      assert.ok(new Set(labels.map(label => Math.round(label.box.x))).size > 4, 'Nearby labels must float around their markers rather than form fixed side columns.');
      assert.ok(labels.every(label => label.path.slice(1).reduce((sum, point, index) => sum + Math.hypot(point.x - label.path[index].x, point.y - label.path[index].y), 0) < 260), 'Ordinary map captions must stay close to their blips.');
    }
    assert.equal(await page.evaluate(() => Boolean(window.__injected)), false, 'Names and external area data must remain plain text.');
    assert.equal(calls.length, 1); assert.deepEqual(Object.keys(calls[0].body), ['postcodes']);
    assert.ok(calls[0].url.includes('admin_district') && !calls[0].url.includes('admin_ward'));
    const first = page.locator('[data-monthly-map]').first(), plot = first.locator('[data-map-plot]');
    assert.ok(await first.evaluate(sheet => {
      const bounds = sheet.getBoundingClientRect(), viewport = sheet.querySelector('[data-map-plot]');
      const map = sheet.querySelector('[data-map-frame]').getBoundingClientRect();
      return map.width >= viewport.clientWidth * .995 && map.width >= bounds.width * (window.innerWidth > 650 ? .9 : .84)
        && sheet.querySelector('[data-map-note]').getBoundingClientRect().bottom <= bounds.bottom + 1;
    }), 'The summary preview must use the available map width, with its caption inside the sheet.');
    await first.locator('[data-map-zoom="in"]').click();
    await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
    assert.equal(await plot.getAttribute('data-zoom'), '1.5');
    const zoomBounds = await plot.evaluate(node => ({scroll: node.scrollWidth, client: node.clientWidth,
      svg: node.querySelector('svg').getBoundingClientRect().width}));
    assert.ok(zoomBounds.scroll > zoomBounds.client, JSON.stringify(zoomBounds));
    await first.locator('[data-map-zoom="in"]').click();
    await page.emulateMedia({media: 'print'});
    await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
    assert.equal(await plot.locator('svg').evaluate(svg => Math.abs(svg.getBoundingClientRect().width - svg.parentElement.clientWidth) < 1), true, 'Print must ignore the interactive zoom level.');
    assert.equal(await first.locator('[data-map-tools]').isVisible(), false);
    assert.equal(await page.locator('[data-monthly-map]').evaluateAll(sheets => sheets.every(sheet => {
      const bounds = sheet.getBoundingClientRect(), caption = sheet.querySelector('[data-map-note]').getBoundingClientRect();
      const map = sheet.querySelector('[data-map-frame]').getBoundingClientRect();
      return Math.abs(bounds.height - 297 * 96 / 25.4) < 1 && caption.bottom <= bounds.bottom + 1
        && map.width >= bounds.width * .9 && map.height >= bounds.height * .75;
    })), true, 'Every labelled heatmap must fit one A4 portrait sheet and use its printable area.');
    if (process.env.ERC_CALLOUT_PDF === '1' && width === 1440 && ['standard', 'overflow'].includes(mode)) {
      await page.evaluate(() => document.querySelectorAll('.monthly-sheet:not([data-monthly-map])').forEach(sheet => sheet.remove()));
      await page.pdf({path: resolve(root, `tmp/pdfs/heatmap-labels-${mode}.pdf`), preferCSSPageSize: true, printBackground: true});
    }
    await page.emulateMedia({media: 'screen'});
    await first.locator('[data-map-zoom="fit"]').click();
    assert.equal(await plot.getAttribute('data-zoom'), '1');
    if (width === 1440 && ['standard', 'cluster'].includes(mode)) await first.screenshot({path: resolve(root, `tmp/pdfs/heatmap-labels-${mode}.png`)});
    assert.deepEqual(errors, []); await page.close();
    console.log(`Heatmap labels ${mode} ${width}px: ${expected.length} full school/location labels, ${maps.length} map page(s), collision checks, safe text, zoom and A4 layout passed.`);
  }
} finally {if (browser) await browser.close(); server.kill();}
