import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {readFileSync} from 'node:fs';
import {spawn} from 'node:child_process';
import {createServer} from 'node:net';
import {createRequire} from 'node:module';
import {dirname, resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const {chromium} = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const watermark = readFileSync(resolve(root, 'public/assets/ag-lockdown-watermark.png'));
assert.equal(createHash('sha256').update(watermark).digest('hex'), '124a6b5d75e138537bdfe20b9c618d7ce57a29890d6ea20cbd4ae14ccb45f8b1', 'Use the exact original artwork.');
assert.equal(watermark[25], 6, 'The PNG must retain its alpha channel.');
const reservation = createServer(); await new Promise(done => reservation.listen(0, '127.0.0.1', done));
const port = reservation.address().port; await new Promise(done => reservation.close(done));
const origin = `http://127.0.0.1:${port}`;
const server = spawn('D:/Tools/php-8.5.11/php.exe', ['-S', `127.0.0.1:${port}`, '-t', 'public', 'tests/school-monthly-branding-fixture.php'], {
  cwd: root, env: {...process.env, ERC_HUB_CONFIG: resolve(root, 'config/config.example.php')}, stdio: ['ignore', 'ignore', 'pipe'],
});
let browser, serverErrors = ''; server.stderr.on('data', chunk => {serverErrors += chunk;});
try {
  let ready = false;
  for (let attempt = 0; attempt < 50; attempt++) {
    try {const response = await fetch(origin); await response.arrayBuffer(); ready = true; break;} catch {await new Promise(done => setTimeout(done, 100));}
  }
  assert.ok(ready, serverErrors);
  browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
  for (const [width, mode] of [[1440, 'reference'], [1024, 'reference'], [768, 'reference'], [390, 'reference'], [320, 'reference'], [1440, 'many'], [1440, 'long'], [390, 'long'], [390, 'empty']]) {
    const page = await browser.newPage({viewport: {width, height: 1000}, reducedMotion: 'reduce'}), errors = [];
    page.on('pageerror', error => errors.push(error.message));
    await page.route('https://api.postcodes.io/**', async route => {
      const headers = {'Access-Control-Allow-Origin': '*', 'Access-Control-Allow-Methods': 'POST, OPTIONS', 'Access-Control-Allow-Headers': 'Content-Type'};
      if (route.request().method() === 'OPTIONS') return route.fulfill({status: 204, headers});
      const body = route.request().postDataJSON();
      return route.fulfill({contentType: 'application/json', headers, body: JSON.stringify({status: 200,
        result: body.postcodes.map(query => ({query, result: {postcode: query, longitude: -2.449419, latitude: 53.569182}}))})});
    });
    await page.goto(`${origin}/tools/reports/summary?case=${mode}`);
    await page.evaluate(async () => {await document.fonts.ready; await Promise.all([...document.images].map(image => image.decode()));});
    if (mode === 'long') assert.ok(await page.locator('.monthly-school-list').count() >= 3, 'Long names must move to additional pages rather than overlap the logo.');
    else assert.equal(await page.locator('.monthly-school-list').count(), mode === 'many' ? 3 : 1);
    assert.equal(await page.locator('.monthly-school-row').count(), mode === 'many' ? 31 : mode === 'long' ? 19 : mode === 'empty' ? 0 : 5);
    const originalOrder = await page.locator('.monthly-school-row a').evaluateAll(links => links.map(link => link.getAttribute('href')));
    assert.equal(await page.locator('.monthly-cover-rule i').count(), 4);
    assert.equal(await page.locator('.monthly-cover-month svg').count(), 1);
    const verify = async media => {
      await page.emulateMedia({media});
      await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
      const checks = await page.evaluate(() => {
        const cover = document.querySelector('.monthly-cover'), rect = cover.getBoundingClientRect();
        const ratio = selector => {
          const element = cover.querySelector(selector), bounds = element.getBoundingClientRect();
          return {width: bounds.width / cover.clientWidth,
            x: (bounds.left - rect.left - cover.clientLeft) / cover.clientWidth,
            y: (bounds.top - rect.top - cover.clientTop) / cover.clientHeight};
        };
        const images = [...document.querySelectorAll('.monthly-cover-watermark,.monthly-list-watermark')];
        return {
          coverWatermark: ratio('.monthly-cover-watermark'),
          watermarkOpacity: images.map(image => Number(getComputedStyle(image).opacity)),
          transparent: images.every(image => {
            const canvas = document.createElement('canvas'); canvas.width = image.naturalWidth; canvas.height = image.naturalHeight;
            const context = canvas.getContext('2d'); context.drawImage(image, 0, 0);
            return context.getImageData(0, 0, 1, 1).data[3] === 0;
          }),
          rounded: [...document.querySelectorAll('.monthly-cover-logo,.monthly-list-logo')].every(image => parseFloat(getComputedStyle(image).borderTopLeftRadius) > 0),
          listsFit: [...document.querySelectorAll('.monthly-school-list')].every(sheet => {
            const rect = sheet.getBoundingClientRect(), logo = sheet.querySelector('.monthly-list-logo').getBoundingClientRect();
            const rows = [...sheet.querySelectorAll('.monthly-school-row')];
            return rows.every(row => row.getBoundingClientRect().bottom < logo.top)
              && Math.abs(rect.height / rect.width - 1491 / 1055) < .015
              && rows.every(row => Math.abs(parseFloat(getComputedStyle(row.querySelector('strong')).fontSize) / sheet.clientWidth - 38 / 1055) < .002)
              && Boolean(document.getElementById(sheet.getAttribute('aria-labelledby')));
          }),
          stats: (() => {
            const cards = [...document.querySelectorAll('.monthly-response-cards > div')];
            const table = [...document.querySelectorAll('#monthly-response .monthly-breakdown-row strong')].map(cell => cell.textContent.trim());
            const totals = [...document.querySelectorAll('.monthly-total-pill')];
            return {
              fourCards: cards.length === 4 && cards.every(card => card.querySelector('.monthly-response-icon svg')),
              valuesMatch: cards.every((card, index) => card.querySelector('strong').textContent.trim() === table[index]),
              contentsFit: cards.every(card => {
                const bounds = card.getBoundingClientRect(), icon = card.querySelector('.monthly-response-icon').getBoundingClientRect();
                const label = card.querySelector('.monthly-response-label').getBoundingClientRect(), count = card.querySelector('strong').getBoundingClientRect();
                const range = document.createRange(); range.selectNodeContents(card.querySelector('strong')); const text = range.getBoundingClientRect();
                return label.bottom <= count.top + 1 && icon.left >= bounds.left && icon.right <= label.left
                  && Math.abs(icon.width - icon.height) < 1 && text.left >= bounds.left && text.right <= bounds.right
                  && count.bottom <= bounds.bottom + 1 && label.right <= bounds.right + 1
                  && Math.abs((text.left + text.right) / 2 - (count.left + count.right) / 2) < 1;
              }),
              tinted: cards.every(card => getComputedStyle(card).backgroundImage.includes('linear-gradient')
                && getComputedStyle(card).borderLeftWidth === getComputedStyle(card).borderRightWidth),
              tops: cards.map(card => card.getBoundingClientRect().top),
              totalBadges: totals.length === 3 && totals.every(total => {
                const bounds = total.getBoundingClientRect(), span = total.querySelector('span').getBoundingClientRect();
                return total.querySelector('svg path') && getComputedStyle(total).borderTopColor === 'rgb(18, 105, 255)'
                  && span.left >= bounds.left && span.right <= bounds.right + 1;
              }),
            };
          })(),
          content: [...cover.querySelectorAll('h1,p,.monthly-cover-month')].map(element => ({tag: element.tagName,
            bounds: element.getBoundingClientRect().toJSON(), scroll: element.scrollWidth, client: element.clientWidth})),
          contained: [...cover.querySelectorAll('h1,p,.monthly-cover-month,.monthly-cover-watermark,.monthly-cover-logo')].every(element => {
            const box = element.getBoundingClientRect();
            const range = document.createRange(); range.selectNodeContents(element);
            const text = range.getBoundingClientRect();
            return box.left >= rect.left && box.right <= rect.right + 1 && box.top >= rect.top && box.bottom <= rect.bottom + 1
              && (!text.width || (text.left >= rect.left && text.right <= rect.right + 1));
          }),
        };
      });
      assert.ok(checks.transparent && checks.rounded && checks.contained && checks.listsFit, `${width}px ${mode} ${media}: branding and list rows must fit the original page geometry: ${JSON.stringify(checks)}`);
      assert.ok(checks.stats.fourCards && checks.stats.valuesMatch && checks.stats.contentsFit && checks.stats.tinted && checks.stats.totalBadges,
        `${width}px ${mode} ${media}: restored response cards and shared totals must fit and retain the generated figures: ${JSON.stringify(checks.stats)}`);
      if (media === 'print' || width > 1000) assert.ok(checks.stats.tops.every(top => Math.abs(top - checks.stats.tops[0]) < 1), 'The four response cards must stay in one row on desktop and in the PDF.');
      assert.deepEqual(await page.locator('.monthly-school-row a').evaluateAll(links => links.map(link => link.getAttribute('href'))), originalOrder, 'Pagination must preserve every report link and its order.');
      assert.equal(checks.watermarkOpacity[0], .55); assert.ok(checks.watermarkOpacity.slice(1).every(value => value === .86));
      assert.ok(Math.abs(checks.coverWatermark.width - 795 / 1055) < .007, `Restore the original watermark scale: ${width}px ${media} ${JSON.stringify(checks)}`);
      assert.ok(Math.abs(checks.coverWatermark.x - 134 / 1055) < .007, 'Restore the original watermark position.');
      assert.ok(Math.abs(checks.coverWatermark.y - 803 / 1491) < .007, 'Restore the original watermark height.');
    };
    await verify('screen');
    if (width === 1440 && mode === 'reference') {
      await page.locator('#monthly-cover').screenshot({path: resolve(root, 'tmp/pdfs/generated-school-cover-screen.png')});
      await page.locator('#monthly-schools').screenshot({path: resolve(root, 'tmp/pdfs/generated-school-list-screen.png')});
      await page.locator('#monthly-response').screenshot({path: resolve(root, 'tmp/pdfs/generated-response-stats-screen.png')});
      await verify('print');
      await page.locator('[data-map-plot] svg').waitFor();
      if (process.env.ERC_BRANDING_PDF === '1') {
        // Include the real Hub layout so its print header and shell affect the page count.
        await page.emulateMedia({media: 'screen'});
        await page.goto(`${origin}/tools/reports/summary?case=reference&shell=hub`);
        await page.locator('[data-map-plot] svg').waitFor();
        await page.emulateMedia({media: null});
        await page.pdf({path: resolve(root, 'tmp/pdfs/school-summary-branding.pdf'), format: 'A4', preferCSSPageSize: true,
          displayHeaderFooter: true, printBackground: true});
        await page.pdf({path: resolve(root, 'tmp/pdfs/school-summary-smaller-paper.pdf'), format: 'A5', preferCSSPageSize: false,
          displayHeaderFooter: true, printBackground: true});
        // A printer can give the final sheet slightly less height than nominal A4.
        const printerStyle = await page.addStyleTag({content: `
          @page monthly-final { size:210mm 296.8mm; margin:0; }
          @media print { .monthly-heatmap:last-child { page:monthly-final; } }
        `});
        await page.pdf({path: resolve(root, 'tmp/pdfs/school-summary-short-final-page.pdf'), format: 'A4', preferCSSPageSize: true,
          displayHeaderFooter: true, printBackground: true});
        await printerStyle.evaluate(style => style.remove());
      }
    } else await verify('print');
    if (mode === 'reference' && [1440, 320].includes(width)) {
      await page.evaluate(() => {
        const card = document.querySelector('[data-response-card]'); card.style.setProperty('--response-count-digits', '8');
        card.querySelector('strong').textContent = '99999999';
        document.querySelectorAll('.monthly-total-pill strong').forEach(element => {element.textContent = '99999999';});
      });
      for (const media of ['screen', 'print']) {
        await page.emulateMedia({media});
        await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
        assert.equal(await page.evaluate(() => [...document.querySelectorAll('[data-response-card] strong,.monthly-total-pill > span')].every(element => {
          const bounds = element.getBoundingClientRect(), range = document.createRange(); range.selectNodeContents(element);
          const text = range.getBoundingClientRect(); return text.left >= bounds.left - 1 && text.right <= bounds.right + 1;
        })), true, 'Large generated counts must fit their cards and total badges.');
      }
    }
    assert.deepEqual(errors, []); await page.close();
    console.log(`Monthly summary ${width}px ${mode}: original branding, response icons/tints/centred counts, shared shield totals, print row, unchanged figures and lossless pagination passed.`);
  }
} finally {if (browser) await browser.close(); server.kill();}
