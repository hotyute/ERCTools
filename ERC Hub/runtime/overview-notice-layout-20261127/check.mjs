import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const runtime = dirname(fileURLToPath(import.meta.url));
const root = process.cwd();
const origin = 'http://overview.test';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const html = new Map();

async function overview(count, width, baseline = false) {
  if (!html.has(count)) {
    const output = execFileSync('D:/Tools/php-8.5.11/php.exe', [join(runtime, 'overview.php'), String(count)], { encoding: 'utf8' });
    assert.doesNotMatch(output, /(?:Warning|Fatal error):/);
    html.set(count, output);
  }
  const page = await browser.newPage({ viewport: { width, height: 1080 }, reducedMotion: 'reduce' });
  await page.route(origin + '/**', async (route) => {
    const path = new URL(route.request().url()).pathname;
    if (path === '/dashboard') return route.fulfill({ status: 200, contentType: 'text/html', body: html.get(count) });
    if (path === '/assets/app.css' && baseline) return route.fulfill({ path: join(runtime, 'app.before.css') });
    if (/^\/assets\/[a-zA-Z0-9._/-]+$/.test(path)) return route.fulfill({ path: join(root, 'public', path) });
    return route.fulfill({ status: 200, contentType: 'application/json', body: '{}' });
  });
  await page.goto(origin + '/dashboard', { waitUntil: 'load' });
  return page;
}

async function positions(page) {
  return page.locator('.dashboard-notice').evaluateAll(cards => cards.map(card => {
    const { x, y, width, height } = card.getBoundingClientRect();
    return { x, y, width, height, bottom: y + height, right: x + width };
  }));
}

function near(actual, expected, epsilon = 1) {
  assert.ok(Math.abs(actual - expected) <= epsilon, `Expected ${actual} to be within ${epsilon} of ${expected}`);
}

try {
  const before = await overview(6, 1920, true);
  const after = await overview(6, 1920);
  const oldCards = await positions(before);
  const [latest, second, third, fourth, fifth, sixth] = await positions(after);
  near(second.x, oldCards[3].x);
  near(third.x, oldCards[4].x);
  near(fourth.x, oldCards[1].x);
  near(fifth.x, oldCards[2].x);
  near(sixth.x, oldCards[5].x);
  near(latest.bottom + 1, second.y);
  near(second.y, third.y);
  near(second.y, fifth.y + fifth.height / 2, 1);
  near(second.height, sixth.height * 1.5, 2);
  near(third.height, second.height);
  near(second.bottom, sixth.bottom);
  near(fourth.height, fifth.height, 1);
  near(fifth.height, sixth.height, 1);
  assert.ok(second.height >= oldCards[1].height * 1.4);
  const summaries = await after.locator('.dashboard-notice-copy > small').evaluateAll(items => items.map(item => ({
    lines: getComputedStyle(item).webkitLineClamp,
    height: item.clientHeight,
  })));
  assert.equal(summaries[1].lines, '3');
  assert.equal(summaries[2].lines, '3');
  assert.ok(summaries[1].height > summaries[3].height);
  const links = after.locator('.dashboard-notice');
  await links.first().focus();
  for (let index = 0; index < 6; index++) {
    assert.ok((await after.evaluate(() => document.activeElement.getAttribute('href'))).endsWith('#notice-' + (index + 1)));
    await after.keyboard.press('Tab');
  }
  await before.locator('.dashboard-notice-list').screenshot({ path: join(runtime, 'before.png') });
  await after.locator('.dashboard-notice-list').screenshot({ path: join(runtime, 'after.png') });
  console.log(`Desktop cards 2 and 3 are ${Math.round(second.height)} px tall. The right column is ${Math.round(sixth.height)} px per card.`);
  await before.close();
  await after.close();

  for (const width of [1101, 1280]) {
    for (const count of [1, 2, 3, 4, 5, 6]) {
      const page = await overview(count, width);
      const cards = await positions(page);
      assert.equal(cards.length, count);
      assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
      if (count >= 3) {
        const [first, second, third, fourth, fifth] = cards;
        near(first.bottom + 1, second.y);
        near(second.y, third.y);
        near(second.right + 1, third.x);
        near(first.right, third.right);
        if (fourth) {
          near(fourth.x, first.right + 1);
          near(fourth.y, first.y);
          if (fifth) near(fifth.x, fourth.x);
        }
      }
      await page.close();
    }
  }

  for (const width of [1100, 768, 390]) {
    const page = await overview(6, width);
    const cards = await positions(page);
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth), false);
    assert.ok(cards.every((card, index) => index === 0 || card.y >= cards[index - 1].y));
    if (width <= 720) assert.ok(cards.every((card, index) => index === 0 || card.y > cards[index - 1].y));
    if (width === 390) await page.locator('.dashboard-notice-list').screenshot({ path: join(runtime, 'mobile.png') });
    await page.close();
  }
  console.log('Overview layout passed at desktop, tablet and phone widths, with one to six notices and links in keyboard order.');
} finally {
  await browser.close();
}
