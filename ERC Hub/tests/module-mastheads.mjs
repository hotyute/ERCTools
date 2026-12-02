import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (file, env = {}) => execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
const cases = [
  ['notice-board', fixture('test_notice_board_layout_render.php', { ERC_NOTICE_COLOUR_DROPDOWN_FIXTURE: 'live' })],
  ['notice-playground', fixture('test_notice_board_layout_render.php', { ERC_NOTICE_RENDER_FIXTURE: '1' })],
  ['reading-list', fixture('reading-list-counts-fixture.php')],
  ['admin-reading-list', fixture('reading-list-counts-fixture.php', { ERC_READING_COUNT_MODE: 'admin' })],
  ['rota', JSON.parse(fixture('test_rota_temporary_staff.php', { ERC_ROTA_TEMPORARY_FIXTURE: '1' })).html],
];
const css = readFileSync(resolve(root, 'public/assets/app.css'), 'utf8');
const logo = readFileSync(resolve(root, 'public/assets/ag-lockdown-logo.png'));
const operator = readFileSync(resolve(root, 'public/assets/control-room-operator.svg'), 'utf8');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const width of [1440, 390, 320]) for (const [name, markup] of cases) {
    const page = await browser.newPage({ viewport: { width, height: 900 } });
    const errors = []; let brandRequests = 0; let operatorRequests = 0;
    page.on('pageerror', (error) => errors.push(error.message));
    await page.route('https://mastheads.test/**', async (route) => {
      const pathname = new URL(route.request().url()).pathname;
      if (pathname === '/assets/app.css') return route.fulfill({ contentType: 'text/css', body: css });
      if (pathname === '/assets/ag-lockdown-logo.png') {
        brandRequests++;
        return route.fulfill({ contentType: 'image/png', body: logo });
      }
      if (pathname === '/assets/control-room-operator.svg') {
        operatorRequests++;
        return route.fulfill({ contentType: 'image/svg+xml', body: operator });
      }
      return route.fulfill({ contentType: 'text/html', body: `<!doctype html><html lang="en"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/app.css"></head><body>${markup}</body></html>` });
    });
    await page.goto('https://mastheads.test/preview');
    const label = page.locator('.status-pill').first();
    const metrics = await label.evaluate((node) => {
      const style = getComputedStyle(node), mark = getComputedStyle(node, '::before'), rect = node.getBoundingClientRect();
      return { radius: style.borderRadius, background: style.backgroundColor, colour: style.color, rule: style.borderBottomWidth,
        shadow: style.boxShadow, fontStyle: style.fontStyle, casing: style.textTransform, mask: mark.maskImage,
        mark: mark.backgroundImage, text: node.textContent.trim(), fits: rect.right <= innerWidth && node.scrollWidth <= node.clientWidth + 1,
        operator: getComputedStyle(node.querySelector('i')).maskImage, iconStyle: getComputedStyle(node.querySelector('i')).fontStyle };
    });
    assert.equal(metrics.radius, '0px'); assert.equal(metrics.background, 'rgba(0, 0, 0, 0)');
    assert.equal(metrics.colour, 'rgb(241, 246, 250)'); assert.equal(metrics.rule, '0px');
    assert.equal(metrics.shadow, 'none'); assert.equal(metrics.fontStyle, 'normal'); assert.equal(metrics.casing, 'none');
    assert.ok(metrics.mark.includes('repeating-linear-gradient'), 'The wash needs restrained texture, not a flat bar.');
    assert.ok(metrics.mark.includes('repeating-radial-gradient'), 'A fine contour pattern gives the wash its own visual character.');
    assert.ok(metrics.mask.includes('linear-gradient'), 'The background must fade into the page at its edges.');
    assert.ok(!metrics.mark.includes('url(')); assert.equal(brandRequests, 0, 'Module headings must not include the AG mark.');
    assert.ok(metrics.operator.includes('/assets/control-room-operator.svg'));
    assert.ok(operatorRequests > 0, 'The simplified headphone portrait must load as a reusable vector asset.');
    assert.equal(metrics.iconStyle, 'normal');
    assert.ok(metrics.text.length); assert.equal(metrics.fits, true, `${name} label must fit at ${width}px.`);
    if (name === 'notice-board') assert.equal(metrics.text, 'Official workplace channel');
    if (name === 'rota') {
      assert.equal(await label.evaluate(node => getComputedStyle(node, '::after').backgroundColor), 'rgb(183, 121, 18)');
      await label.evaluate(node => { node.classList.remove('draft'); node.querySelector('span').textContent = 'Published'; });
      assert.equal(await label.evaluate(node => getComputedStyle(node, '::after').backgroundColor), 'rgb(22, 139, 122)');
    }
    const intro = page.locator('.page-intro,.welcome-row,.rota-hero').first();
    assert.equal(await intro.evaluate(node => node.getBoundingClientRect().right <= innerWidth && node.scrollWidth <= node.clientWidth + 1), true);
    if (process.env.ERC_MASTHEAD_OUTPUT) await intro.screenshot({ path: resolve(process.env.ERC_MASTHEAD_OUTPUT, `ag-masthead-${name}-${width}.png`) });
    if (process.env.ERC_MASTHEAD_OUTPUT && name === 'notice-board' && width === 1440) await label.screenshot({ path: resolve(process.env.ERC_MASTHEAD_OUTPUT, 'ag-lockdown-masthead.png') });
    // Site-editor font settings and longer labels must wrap, not be clipped or shrunk.
    await label.evaluate(node => {
      node.style.fontSize = '20px';
      const text = 'Official AG workplace records and operational communications for the whole team';
      const span = node.querySelector('span');
      if (span) span.textContent = text;
      else { [...node.childNodes].filter(child => child.nodeType === Node.TEXT_NODE).forEach(child => child.remove()); node.append(document.createTextNode(text)); }
    });
    assert.equal(await label.evaluate(node => {
      const rect = node.getBoundingClientRect();
      return getComputedStyle(node).fontSize === '20px' && rect.right <= innerWidth && node.scrollWidth <= node.clientWidth + 1;
    }), true, 'Long/custom-sized headings must retain all their text on mobile.');
    assert.deepEqual(errors, []);
    await page.close();
    console.log(`AG module masthead ${name} ${width}px: shared brand styling, full text, original labels and responsive layout passed.`);
  }
} finally { await browser.close(); }
