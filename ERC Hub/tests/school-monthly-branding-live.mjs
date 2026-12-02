import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {chromium} = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if (!process.env.ERC_UI_LIVE_USER || !process.env.ERC_UI_LIVE_PASSWORD) throw new Error('Supply sign-in details through environment variables.');
const browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context = await browser.newContext({viewport: {width: 1440, height: 950}, reducedMotion: 'reduce'});
const page = await context.newPage(), errors = [], writes = [];
page.on('pageerror', error => errors.push(error.message));
await context.route('**/api/**', route => {
  if (!['GET', 'HEAD'].includes(route.request().method()) && new URL(route.request().url()).pathname !== '/api/session/activity') {
    writes.push(new URL(route.request().url()).pathname); return route.abort();
  }
  return route.continue();
});
try {
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click(); await page.waitForURL(url => !url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/tools/reports/summary?month=2026-10');
  await page.evaluate(async () => {await document.fonts.ready; await Promise.all([...document.images].map(image => image.decode()));});
  const original = await page.locator('.monthly-school-row a').evaluateAll(links => links.map(link => link.getAttribute('href')));
  assert.ok(original.length > 0, 'The real October list must be present.');
  for (const [width, media] of [[1440, 'screen'], [390, 'screen'], [320, 'screen'], [1440, 'print'], [390, 'print']]) {
    await page.setViewportSize({width, height: 950}); await page.emulateMedia({media});
    // Viewport and print changes resolve container units asynchronously. Wait
    // for the sheet-relative fonts before checking pagination and text bounds.
    await page.waitForFunction(() => [...document.querySelectorAll('.monthly-cover,.monthly-school-list')].every(sheet => {
      const title = sheet.querySelector(sheet.matches('.monthly-cover') ? 'h1' : 'h2');
      const style = getComputedStyle(sheet), contentWidth = sheet.getBoundingClientRect().width
        - parseFloat(style.borderLeftWidth) - parseFloat(style.borderRightWidth);
      const ratio = sheet.matches('.monthly-cover') ? .074882 : .132701;
      return Math.abs(parseFloat(getComputedStyle(title).fontSize) - contentWidth * ratio) < .2;
    }));
    await page.evaluate(() => new Promise(done => requestAnimationFrame(() => requestAnimationFrame(done))));
    const checks = await page.evaluate(() => {
      const images = [...document.querySelectorAll('.monthly-cover-watermark,.monthly-list-watermark')];
      const schools = JSON.parse(document.querySelector('[data-map-schools]').textContent);
      const cover = document.querySelector('.monthly-cover').getBoundingClientRect();
      return {
        complete: schools.length === document.querySelectorAll('.monthly-school-row').length,
        transparent: images.every(image => {
          const canvas = document.createElement('canvas'); canvas.width = image.naturalWidth; canvas.height = image.naturalHeight;
          const drawing = canvas.getContext('2d'); drawing.drawImage(image, 0, 0);
          return image.src.includes('/ag-lockdown-watermark.png') && drawing.getImageData(0, 0, 1, 1).data[3] === 0;
        }),
        opacity: images.map(image => Number(getComputedStyle(image).opacity)),
        rounded: [...document.querySelectorAll('.monthly-cover-logo,.monthly-list-logo')].every(image => parseFloat(getComputedStyle(image).borderTopLeftRadius) > 0),
        rowsFit: [...document.querySelectorAll('.monthly-school-list')].every(sheet => {
          const logo = sheet.querySelector('.monthly-list-logo').getBoundingClientRect();
          return [...sheet.querySelectorAll('.monthly-school-row')].every(row => row.getBoundingClientRect().bottom < logo.top);
        }),
        titleFits: [...document.querySelectorAll('.monthly-cover h1,.monthly-cover-content > p,.monthly-cover-month')].every(element => {
          const range = document.createRange(); range.selectNodeContents(element); const bounds = range.getBoundingClientRect();
          return bounds.left >= cover.left - 1 && bounds.right <= cover.right + 1;
        }),
        responseStats: (() => {
          const cards = [...document.querySelectorAll('.monthly-response-cards > div')];
          const table = [...document.querySelectorAll('#monthly-response .monthly-breakdown-row strong')].map(cell => cell.textContent.trim());
          return cards.length === 4 && cards.every((card, index) => {
            const bounds = card.getBoundingClientRect(), label = card.querySelector('.monthly-response-label')?.getBoundingClientRect();
            const count = card.querySelector('strong').getBoundingClientRect();
            const range = document.createRange(); range.selectNodeContents(card.querySelector('strong')); const text = range.getBoundingClientRect();
            return card.querySelector('.monthly-response-icon svg') && card.querySelector('strong').textContent.trim() === table[index]
              && label.bottom <= count.top + 1 && text.left >= bounds.left && text.right <= bounds.right + 1
              && count.bottom <= bounds.bottom + 1;
          });
        })(),
        shieldTotals: [...document.querySelectorAll('.monthly-total-pill')].every(total => total.querySelector('svg path') && getComputedStyle(total).borderTopColor === 'rgb(18, 105, 255)'),
        cardTops: [...document.querySelectorAll('.monthly-response-cards > div')].map(card => card.getBoundingClientRect().top),
      };
    });
    assert.ok(checks.complete && checks.transparent && checks.rounded && checks.rowsFit && checks.titleFits && checks.responseStats && checks.shieldTotals, `${width}px ${media}: ${JSON.stringify(checks)}`);
    if (media === 'print' || width > 1000) assert.ok(checks.cardTops.every(top => Math.abs(top - checks.cardTops[0]) < 1));
    assert.equal(checks.opacity[0], .55); assert.ok(checks.opacity.slice(1).every(value => value === .86));
    assert.deepEqual(await page.locator('.monthly-school-row a').evaluateAll(links => links.map(link => link.getAttribute('href'))), original);
  }
  assert.deepEqual(errors, []); assert.deepEqual(writes, []);
  console.log('Live Reports Summary: response icons, tinted cards, centred counts, single PDF row and shared shield totals passed alongside original branding and complete ordered report links on desktop/mobile/print. Read-only: no reports or settings changed.');
} finally {await context.close(); await browser.close();}
