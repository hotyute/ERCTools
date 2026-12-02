import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { mkdir } from 'node:fs/promises';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const render = (file, env = {}) => {
  const result = execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests', file)], { encoding: 'utf8', env: { ...process.env, ...env } });
  assert.doesNotMatch(result, /(?:Warning|Fatal error|Deprecated):/);
  return result;
};
const rota = JSON.parse(render('test_rota_position_accounts.php', { ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1' }));
const logs = JSON.parse(render('test_operational_logs.php', { ERC_LOGS_FIXTURE: '1' }));
const fixtures = {
  leave: render('test_site_navigation.php', { ERC_HOURS_TRACKER_FIXTURE: '1' }),
  appraisals: render('appraisals-report-fixture.php'),
  notices: render('test_notice_board_layout_render.php', { ERC_NOTICE_COLOUR_DROPDOWN_FIXTURE: 'live' }),
  rota: rota.html,
  brew: render('brew-receipts-fixture.php'),
  calls: logs.calls,
  it: logs.it,
  messages: render('test_observer_messages_render.php', { ERC_OBSERVER_MESSAGE_FIXTURE: 'admin' }),
  questions: render('question-bank-fixture.php'),
};
const output = process.env.ERC_POPUP_FRAME_OUTPUT;
if (output) await mkdir(output, { recursive: true });
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const frameSelector = ':scope > :is(form, div):has(> .dialog-head)';

try {
  for (const [width, height, editorEnabled] of [[1440, 1000, true], [390, 900, true], [1024, 560, true], [1440, 1000, false]]) {
    let count = 0;
    for (const [name, markup] of Object.entries(fixtures)) {
      const page = await browser.newPage({ viewport: { width, height } });
      page.on('pageerror', (error) => errors.push(`${name}: ${error.message}`));
      const html = markup.replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link[^>]+>/g, '');
      await page.route('https://popup-frame.test/**', (route) => route.request().isNavigationRequest()
        ? route.fulfill({ contentType: 'text/html; charset=utf-8', body: html }) : route.abort());
      await page.goto('https://popup-frame.test/fixture');
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      await page.evaluate((editorEnabled) => {
        document.body.dataset.notificationsLive = '0';
        document.body.dataset.sessionIdleMinutes = '0';
        document.body.dataset.canEditSite = editorEnabled ? '1' : '0';
        let template = document.querySelector('[data-site-editor-state]');
        if (!template) {
          template = document.createElement('template');
          template.dataset.siteEditorState = '';
          document.body.append(template);
        }
        template.content.textContent = JSON.stringify({ can_edit: editorEnabled });
        window.__popupWrites = 0;
      }, editorEnabled);
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.evaluate(() => {
        window.ERCHub.api = async () => { window.__popupWrites++; throw new Error('Frame tests must not change data.'); };
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/site-editor.js') });
      const dialogs = page.locator('dialog.overlay-dialog:has(footer)');
      assert.ok(await dialogs.count(), `${name} must exercise real popup markup.`);
      for (let index = 0; index < await dialogs.count(); index++) {
        const dialog = dialogs.nth(index);
        const label = `${name} popup ${index + 1} at ${width}×${height} (editor ${editorEnabled})`;
        const frameCount = await dialog.evaluate((node, selector) => node.querySelectorAll(selector).length, frameSelector);
        assert.ok(frameCount === 1 || (frameCount === 0 && await dialog.evaluate((node) => node.querySelectorAll(':scope > :is(.dialog-head,.dialog-foot)').length === 2)), `${label}: popup content must use a shared frame or direct header/footer.`);
        await dialog.evaluate((node) => window.ERCHub.showDialog(node));
        const editingMenu = await dialog.evaluate((node) => node.classList.contains('site-menu-dialog'));
        if (editorEnabled && !editingMenu) await dialog.evaluate((node) => new Promise((resolve) => {
          const ready = () => node.classList.contains('site-editor-dialog-host') ? resolve() : requestAnimationFrame(ready);
          ready();
        }));
        const dimensions = await dialog.evaluate((node) => {
          const frame = node.querySelector(':scope > :is(form, div):has(> .dialog-head)');
          const outerStyle = getComputedStyle(node);
          const radius = (style) => ['borderTopLeftRadius', 'borderTopRightRadius', 'borderBottomRightRadius', 'borderBottomLeftRadius'].map((key) => style[key]);
          const panels = frame ? [frame] : [...node.querySelectorAll(':scope > :is(.dialog-head,.dialog-foot)')];
          const styles = panels.map((panel) => getComputedStyle(panel));
          const shape = frame ? radius(styles[0]) : [styles[0].borderTopLeftRadius, styles[0].borderTopRightRadius, styles[1].borderBottomRightRadius, styles[1].borderBottomLeftRadius];
          return { radius: shape, outerRadius: radius(outerStyle), clipped: styles.every((style) => ['clip', 'hidden'].includes(style.overflowX) && ['clip', 'hidden'].includes(style.overflowY)) };
        });
        assert.deepEqual(dimensions.radius, dimensions.outerRadius, `${label}: the frame must follow the popup's exact corner shape.`);
        assert.ok(dimensions.clipped, `${label}: square child backgrounds must not paint over the rounded frame.`);

        if (name === 'leave' && await dialog.getAttribute('data-hours-dialog') !== null) {
          const body = dialog.locator('.hours-tracker-body');
          await body.evaluate((node) => {
            const probe = document.createElement('div');
            probe.dataset.popupScrollProbe = '';
            probe.style.height = '1600px';
            probe.textContent = 'Long popup content — scroll remains inside the body.';
            node.append(probe);
          });
          const scroll = await body.evaluate((node) => {
            const before = node.clientHeight;
            node.scrollTop = node.scrollHeight;
            return { before, content: node.scrollHeight, top: node.scrollTop, overflow: getComputedStyle(node).overflowY };
          });
          assert.ok(scroll.content > scroll.before && scroll.top > 0 && scroll.overflow === 'auto', `${label}: body scrolling must remain available.`);
          const footer = dialog.locator('.hours-tracker-foot');
          assert.equal(await footer.locator('button').isVisible(), true);
          assert.equal(await footer.locator('button').evaluate((button) => {
            const rect = button.getBoundingClientRect();
            return button.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2));
          }), true, `${label}: footer controls must remain reachable after scrolling.`);
          if (output && editorEnabled && height > 560) await page.screenshot({ path: resolve(output, `popup-hours-frame-${width}.png`) });
          if (editorEnabled) {
            await dialog.locator('[data-site-editor-dialog-toggle]').click();
            const dock = dialog.locator(':scope > .site-editor-dock');
            assert.equal(await dock.isVisible(), true, `${label}: editor tools must remain outside the clipped content frame.`);
            assert.equal(await dock.evaluate((node) => {
              const rect = node.getBoundingClientRect();
              return node.contains(document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2));
            }), true, `${label}: floating editing tools must not be clipped.`);
            await dialog.locator('[data-site-editor-dialog-toggle]').click();
          }
          await body.locator('[data-popup-scroll-probe]').evaluate((node) => node.remove());
        }
        await dialog.evaluate((node) => window.ERCHub.closeDialog(node));
        count++;
      }
      assert.equal(await page.evaluate(() => window.__popupWrites), 0);
      await page.close();
    }
    console.log(`Popup frames ${width}×${height}, editor ${editorEnabled}: ${count} real dialogs retain matching corners, scrolling and accessible actions.`);
  }
  assert.deepEqual(errors, []);
} finally {
  await browser.close();
}
