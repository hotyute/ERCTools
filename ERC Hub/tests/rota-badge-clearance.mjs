import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const require = createRequire(import.meta.url);
const { chromium } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const { PNG } = require('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/pngjs');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });

try {
  for (const ratio of [1, 1.25]) {
    const page = await browser.newPage({ viewport: { width: 700, height: 600 }, deviceScaleFactor: ratio });
    await page.setContent('<body data-notifications-live="0" data-session-idle-minutes="0"><main id="cases" style="display:flex;flex-wrap:wrap;align-items:flex-start"></main></body>');
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    const measurements = await page.evaluate(() => {
      const cases = [
        { font: 9, width: 43, note: 10, confirmed: 13, maximumHeight: 43, tightBoth: true },
        { font: 10, width: 43, note: 10, confirmed: 13 },
        { font: 12, width: 52, note: 10, confirmed: 13 },
        { font: 9, width: 32, note: 10, confirmed: 13 },
        { font: 12, width: 52, note: 16, confirmed: 24 },
        { code: 'D/SS/CS/E', font: 16, width: 70, note: 11, confirmed: 18, flags: true },
        { code: 'ABCD1234EFGH', font: 16, width: 70, note: 11, confirmed: 18 },
        { code: 'Gary away', font: 12, width: 52, note: 10, confirmed: 13 },
        { code: 'away gyp', font: 12, width: 52, note: 10, confirmed: 13 },
        { code: 'GARY I', font: 9, width: 43, note: 0, confirmed: 13, noGrowth: true },
        { code: 'WWW III', font: 16, width: 70, note: 0, confirmed: 13, flags: 'mixed', extraSize: 13 },
        { code: 'WWW III', font: 16, width: 70, note: 0, confirmed: 13, flags: 'mixed', extraSize: 13, extraHeight: 24, sameHeightAs: 10 },
      ];
      window.__badgeMeasures = [];
      return cases.map((item, index) => {
        const panel = document.createElement('section');
        panel.className = 'rota-page rota-fit-month'; panel.id = `case-${index}`;
        panel.style.cssText = `margin:12px;--rota-fit-row-height:38.68px;--rota-fit-cell-inset:3.07px;--rota-badge-shift-note-fit:${item.note}px;--rota-badge-confirmed-fit:${item.confirmed}px;--rota-badge-shift-flags-fit:${item.extraSize || 13}px`;
        panel.innerHTML = `<div class="rota-grid" style="display:grid;grid-template-columns:${item.width}px;min-width:0;width:max-content">
          <div class="shift-cell" data-staff-row="1" style="position:relative">
            <button class="rota-cell-button"><span class="cell-shift" data-wrap-text="on" style="--shift-bg:#FFFA0B;--shift-fg:#111;--rota-fit-custom-font-size:${item.font}px;font-family:Arial,Tahoma,sans-serif;font-weight:900">${item.code || 'GARY AWAY'}</span><span class="cell-flags"><i class="cell-flag confirmed-flag">✓</i>${item.flags === 'mixed' ? `<i class="cell-flag"${item.extraHeight ? ` style="height:${item.extraHeight}px"` : ''}>E</i>` : item.flags ? '<i class="cell-flag">SS</i><i class="cell-flag">E</i>' : ''}</span></button>
            ${item.note ? '<i class="cell-note-dot"></i>' : ''}
            ${item.flags === true ? '<span class="cell-top-flags"><i class="cell-private-note-badge">P</i></span>' : ''}
          </div></div>`;
        document.querySelector('#cases').append(panel);
        const sizes = new Map();
        const measure = () => window.ERCHub.updateWrappedGridRows(panel.querySelectorAll('[data-staff-row]'), {
          minimumHeight: 38.68, textSelector: '.cell-shift', sizes,
          topSelector: '.cell-note-dot,.cell-top-flags > *', bottomSelector: '.cell-flags > *',
        });
        window.__badgeMeasures.push(measure);
        measure();
        const first = panel.querySelector('.shift-cell').getBoundingClientRect().height;
        for (let pass = 0; pass < 4; pass++) measure();
        const cell = panel.querySelector('.shift-cell');
        const box = cell.getBoundingClientRect();
        const badges = [...cell.querySelectorAll('.cell-flags > *,.cell-note-dot,.cell-top-flags > *')].map(node => {
          const badge = node.getBoundingClientRect();
          return { left: badge.left - box.left, right: badge.right - box.left, top: badge.top - box.top, bottom: badge.bottom - box.top };
        });
        return { ...item, index, first, height: box.height, badges };
      });
    });
    for (const item of measurements) {
      assert.ok(Math.abs(item.first - item.height) < .1, `Repeated sizing must not grow the ${item.font}px row: ${JSON.stringify(item)}`);
      if (item.maximumHeight) assert.ok(item.height <= item.maximumHeight,
        `Top and bottom badge clearance must be independent: ${JSON.stringify(item)}`);
      if (item.sameHeightAs !== undefined) assert.equal(item.height, measurements[item.sameHeightAs].height,
        'A taller badge elsewhere in the group must not enlarge the space under a letter beside the smaller badge.');
      if (item.noGrowth) assert.ok(item.height <= 39.68, 'A short last line beside a corner badge must not grow the row.');
      const locator = page.locator(`#case-${item.index} .shift-cell`);
      const buffer = await locator.screenshot({ animations: 'disabled' });
      const png = PNG.sync.read(buffer);
      await locator.locator('.cell-flags,.cell-note-dot,.cell-top-flags').evaluateAll(nodes => nodes.forEach(node => { node.style.visibility = 'hidden'; }));
      const unobscured = PNG.sync.read(await locator.screenshot({ animations: 'disabled' }));
      const unclippedHeight = await locator.evaluate(node => {
        const value = node.style.getPropertyValue('--rota-row-height');
        node.style.setProperty('--rota-row-height', `${node.getBoundingClientRect().height + 160}px`);
        return value;
      });
      const unclipped = PNG.sync.read(await locator.screenshot({ animations: 'disabled' }));
      await locator.evaluate((node, height) => {
        if (height) node.style.setProperty('--rota-row-height', height);
        else node.style.removeProperty('--rota-row-height');
      }, unclippedHeight);
      await locator.locator('.cell-flags,.cell-note-dot,.cell-top-flags').evaluateAll(nodes => nodes.forEach(node => { node.style.removeProperty('visibility'); }));
      const darkPixels = [];
      for (let y = 0; y < png.height; y++) {
        for (let x = 0; x < png.width; x++) {
          const pixel = (y * png.width + x) * 4;
          if (unobscured.data[pixel] < 70 && unobscured.data[pixel + 1] < 70 && unobscured.data[pixel + 2] < 70 && unobscured.data[pixel + 3] > 240) {
            assert.ok(png.data[pixel] < 70 && png.data[pixel + 1] < 70 && png.data[pixel + 2] < 70,
              `No part of a letter may be hidden behind a badge: ${JSON.stringify({ ratio, ...item, x, y })}`);
            darkPixels.push({ x: x / ratio, y: y / ratio });
          }
        }
      }
      assert.ok(darkPixels.length, 'The wrapped letters must remain visible.');
      const gap = Math.min(...darkPixels.flatMap(pixel => item.badges.map(badge => Math.hypot(
        Math.max(0, badge.left - pixel.x - 1 / ratio, pixel.x - badge.right),
        Math.max(0, badge.top - pixel.y - 1 / ratio, pixel.y - badge.bottom)))));
      if (item.tightBoth) for (const badge of item.badges) {
        const ownGap = Math.min(...darkPixels.map(pixel => Math.hypot(
          Math.max(0, badge.left - pixel.x - 1 / ratio, pixel.x - badge.right),
          Math.max(0, badge.top - pixel.y - 1 / ratio, pixel.y - badge.bottom))));
        assert.ok(ownGap <= 3.5, `A small note dot must not inherit bottom-badge spacing: ${JSON.stringify({ ratio, ...item, ownGap })}`);
      }
      const inkColumns = (image) => Array.from({ length: image.width }, (_, x) => {
        let pixels = 0;
        for (let y = 0; y < image.height; y++) {
          const index = (y * image.width + x) * 4;
          if (image.data[index] < 70 && image.data[index + 1] < 70 && image.data[index + 2] < 70 && image.data[index + 3] > 240) pixels++;
        }
        return pixels;
      });
      assert.deepEqual(inkColumns(unobscured), inkColumns(unclipped), 'Tightening the cell must not crop any part of a letter.');
      // Curved/diagonal glyph edges need not occupy every pixel in their ink box.
      if (item.height > 39.68) assert.ok(gap <= 3.5,
        `Only visible text/badge overlap may enlarge the row, not invisible font leading: ${JSON.stringify({ ratio, ...item, gap })}`);
      console.log(`Badge clearance ${ratio}x, ${item.font}px font/${item.width}px cell: ${item.height}px row, ${gap.toFixed(2)}px nearest visible gap.`);
    }
    const states = await page.evaluate(() => {
      const panel = document.querySelector('#case-0');
      const cell = panel.querySelector('.shift-cell');
      const text = cell.querySelector('.cell-shift');
      const dot = cell.querySelector('.cell-note-dot');
      const flags = cell.querySelector('.cell-flags');
      const measure = window.__badgeMeasures[0];
      const values = {};
      const record = (name) => {
        measure();
        const style = getComputedStyle(text);
        values[name] = { height: cell.getBoundingClientRect().height, top: parseFloat(style.paddingTop), bottom: parseFloat(style.paddingBottom), sameText: text === cell.querySelector('.cell-shift') };
      };
      record('both');
      flags.remove(); record('noteOnly');
      dot.remove(); record('none');
      cell.querySelector('button').append(flags); record('confirmationOnly');
      panel.style.setProperty('--rota-badge-shift-note-fit', '32px'); record('unusedBigNote');
      dot.style.visibility = 'hidden'; cell.append(dot); record('hiddenBigNote');
      panel.style.setProperty('--rota-badge-shift-note-fit', '10px'); dot.style.removeProperty('visibility'); record('bothAgain');
      panel.style.setProperty('--rota-badge-confirmed-fit', '24px'); record('bigConfirmation');
      panel.style.setProperty('--rota-badge-confirmed-fit', '13px'); record('restored');
      return values;
    });
    assert.ok(states.noteOnly.height < states.both.height);
    assert.ok(states.confirmationOnly.height < states.both.height);
    assert.equal(states.none.top + states.none.bottom, 0, 'Without badges the text must stay normally centred.');
    const sameLayout = (actual, expected, message) => {
      assert.ok(Math.abs(actual.height - expected.height) < .01
        && Math.abs(actual.top - expected.top) < .05 && Math.abs(actual.bottom - expected.bottom) < .05,
      `${message}: ${JSON.stringify({ actual, expected })}`);
    };
    sameLayout(states.unusedBigNote, states.confirmationOnly, 'An unused configured badge size must not affect the cell');
    sameLayout(states.hiddenBigNote, states.confirmationOnly, 'A hidden badge must not reserve space');
    sameLayout(states.bothAgain, states.both, 'Re-adding the badge must restore the original spacing');
    assert.ok(states.bigConfirmation.height > states.both.height, 'A larger badge must reserve space only when present.');
    sameLayout(states.restored, states.both, 'Restoring the badge size must restore the original spacing');
    assert.ok(Object.values(states).every(state => state.sameText), 'Badge updates must preserve the text node.');
    console.log(`Dynamic badges ${ratio}x: adding/removing/hiding/resizing badges changes only their own cell clearance, with stable text nodes.`);
    if (process.env.ERC_ROTA_WRAP_OUTPUT) await page.screenshot({ path: resolve(process.env.ERC_ROTA_WRAP_OUTPUT, `rota-badge-gaps-${ratio}.png`) });
    await page.close();
  }
} finally { await browser.close(); }
