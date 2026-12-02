import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const path = (url) => fileURLToPath(new URL(url, import.meta.url));
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const php = 'D:/Tools/php-8.5.11/php.exe';
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const fixture = path('../brew-ledger-tab-20261126/tabs-fixture.php');
const markup = execFileSync(php, [fixture, 'tab=overview', '1'], { encoding: 'utf8' })
  .replace(/<link[^>]+>|<script\b[^>]*><\/script>/g, '');
const style = (tab) => tab.evaluate((link) => {
  const css = getComputedStyle(link);
  return {
    border: css.borderTopColor, borderStyle: css.borderTopStyle, borderRadius: css.borderTopLeftRadius,
    fill: css.backgroundColor, bottom: css.borderBottomWidth, shadow: css.boxShadow,
    outline: css.outlineStyle, outlineWidth: css.outlineWidth, height: link.getBoundingClientRect().height,
  };
});

try {
  for (const [width, forcedColors] of [[1440, 'none'], [390, 'none'], [320, 'none'], [390, 'active']]) {
    const page = await browser.newPage({ viewport: { width, height: 800 }, forcedColors });
    await page.setContent(markup);
    await page.addStyleTag({ path: path('../../public/assets/app.css') });
    const nav = page.getByRole('navigation', { name: 'Brew Fund sections' });
    const overview = nav.getByRole('link', { name: 'Overview', exact: true });
    const ledger = nav.getByRole('link', { name: 'Monthly Activity Ledger', exact: true });
    const currentStyle = await style(overview);
    const inactiveStyle = await style(ledger);
    assert.equal(await overview.getAttribute('aria-current'), 'page');
    assert.equal(await ledger.getAttribute('aria-current'), null);
    assert.equal(inactiveStyle.borderStyle, 'solid');
    assert.equal(inactiveStyle.borderRadius, '9px');
    assert.notEqual(inactiveStyle.border, 'rgba(0, 0, 0, 0)');
    if (forcedColors === 'active') {
      assert.equal(currentStyle.bottom, '3px');
      assert.equal(inactiveStyle.bottom, '1px');
    } else {
      assert.equal(currentStyle.height, inactiveStyle.height);
      assert.notEqual(inactiveStyle.fill, currentStyle.fill);
      assert.match(currentStyle.shadow, /inset/);
      assert.equal(inactiveStyle.shadow, 'none');
      assert.notEqual(inactiveStyle.fill, (await ledger.hover().then(() => style(ledger))).fill);
    }
    await page.mouse.move(0, 0);
    await overview.focus();
    await page.keyboard.press('Tab');
    assert.equal(await ledger.evaluate((link) => link === document.activeElement && link.matches(':focus-visible')), true);
    assert.equal((await style(ledger)).outline, 'solid');
    assert.equal((await style(ledger)).outlineWidth, '2px');
    assert.equal(await overview.getAttribute('aria-current'), 'page');
    if (width === 390 && forcedColors === 'none') {
      await nav.screenshot({ path: path('tabs-phone.png') });
    }
    console.log('Outlined inactive tabs, selected state and independent keyboard focus passed at ' + width + 'px, forced-colors ' + forcedColors + '.');
    await page.close();
  }

  const sample = execFileSync(php, ['-r', String.raw`
    function e($value) { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
    $sectionTabs = [
        'label' => 'Reference & history',
        'current' => 'published',
        'items' => [
            'drafts' => ['label' => 'Drafts <new>', 'href' => '/example?view=drafts&class=work'],
            'published' => ['label' => 'Published', 'href' => '/example?view=published'],
            'archive' => ['label' => 'A long section label for historical records', 'href' => '/example?view=archive'],
        ],
    ];
    require $argv[1];
  `, path('../../views/_section-tabs.php')], { encoding: 'utf8' });
  const samplePage = await browser.newPage({ viewport: { width: 320, height: 600 } });
  await samplePage.setContent('<html><head><meta name="viewport" content="width=device-width, initial-scale=1"></head><body><main class="page-content">' + sample + '</main></body></html>');
  await samplePage.addStyleTag({ path: path('../../public/assets/app.css') });
  const sampleNav = samplePage.getByRole('navigation', { name: 'Reference & history', exact: true });
  assert.equal(await sampleNav.getByRole('link', { name: 'Drafts <new>', exact: true }).getAttribute('href'), '/example?view=drafts&class=work');
  assert.equal(await sampleNav.locator('[aria-current="page"]').textContent(), 'Published');
  assert.equal(await sampleNav.evaluate((node) => node.scrollWidth <= node.clientWidth), true);
  console.log('Standalone section tabs passed for three links with a different label and route.');
} finally {
  await browser.close();
}
