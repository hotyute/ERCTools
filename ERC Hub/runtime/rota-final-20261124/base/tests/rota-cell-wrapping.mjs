import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture = (layout) => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root, 'tests/test_rota_position_accounts.php')], {
  encoding: 'utf8', env: { ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE: '1', ERC_ROTA_FIXTURE_LAYOUT: layout },
}));
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
const textCentred = async (locator, label) => {
  const geometry = await locator.evaluate((node) => {
    const range = document.createRange(); range.selectNodeContents(node);
    const lines = [...range.getClientRects()];
    const box = node.getBoundingClientRect();
    const style = getComputedStyle(node);
    const top = Math.min(...lines.map((line) => line.top));
    const bottom = Math.max(...lines.map((line) => line.bottom));
    return {
      offset: (top + bottom - box.top - box.bottom) / 2,
      topPadding: parseFloat(style.paddingTop), bottomPadding: parseFloat(style.paddingBottom),
      text: node.textContent, lineCount: lines.length,
    };
  });
  const badgeAdjustment = (geometry.topPadding - geometry.bottomPadding) / 2;
  assert.ok(Math.abs(geometry.offset - badgeAdjustment) <= 1.5,
    `${label}: the full text block must stay centred within its own badge clearance: ${JSON.stringify(geometry)}`);
};
const textFits = async (locator, label) => {
  const geometry = await locator.evaluate((node) => {
    const range = document.createRange(); range.selectNodeContents(node);
    const rect = node.getBoundingClientRect();
    const lines = [...range.getClientRects()].map((line) => ({ left: line.left, right: line.right, top: line.top, bottom: line.bottom }));
    return { box: { left: rect.left, right: rect.right, top: rect.top, bottom: rect.bottom }, lines, font: getComputedStyle(node).fontSize, weight: getComputedStyle(node).fontWeight };
  });
  assert.ok(geometry.lines.every((line) => line.left >= geometry.box.left - 1 && line.right <= geometry.box.right + 1),
    `${label}: all wrapped lines must fit horizontally: ${JSON.stringify(geometry)}`);
  assert.ok(geometry.lines.length > 1, `${label}: long codes should actually wrap.`);
  // Font-box leading can share space with a badge. The independent screenshot
  // checks in rota-badge-clearance.mjs verify visible letters are never covered
  // or cropped, including comparison with an unconstrained-height reference.
};
try {
  for (const layout of ['classic','sticky','lab-classic','lab-sticky']) {
    const source = fixture(layout);
    for (const width of [1920,1440,390]) {
      const page = await browser.newPage({ viewport: { width, height: 1000 }, timezoneId: 'Europe/London' });
      page.on('pageerror', (error) => errors.push(error.message));
      await page.route('https://rota-wrap.test/**', (route) => route.fulfill({ contentType: 'text/html; charset=utf-8', body: source.html }));
      await page.goto(`https://rota-wrap.test/rota?month=${source.data.month}`);
      await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
      await page.evaluate(() => {
        document.body.dataset.notificationsLive = '0'; document.body.dataset.sessionIdleMinutes = '0';
        if (document.querySelector('#rotaApp')) document.querySelector('#rotaApp').dataset.manageTeam = 'false';
        localStorage.setItem('erc-hub-rota-view','month'); localStorage.setItem('erc-hub-rota-fit-month','false');
        window.EventSource = class { addEventListener() {} close() {} };
      });
      await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
      await page.evaluate(({ data }) => {
        window.__wrapData = structuredClone(data);
        const model = window.__wrapData;
        const dates = model.days.map((day) => day.date);
        window.__wrapDates = { shift: dates[1], longest: dates[2], holiday: dates[4] };
        const base = Object.values(model.entries).find((entry) => entry.staff_id === 101);
        model.entries[`101:${dates[1]}`] = { ...base, id: 8001, shift_date: dates[1], display_code: 'D/SS/CS/E', text_size_px: 16 };
        model.entries[`101:${dates[2]}`] = { ...base, id: 8002, shift_date: dates[2], display_code: 'ABCD1234EFGH', text_size_px: 16 };
        window.__centredLabels = [
          { name: 'no badges', code: 'GARY AWAY', note: '', confirmed: false },
          { name: 'note dot only', code: 'GARY AWAY', note: 'A note must not push wrapped text down.', confirmed: false },
          { name: 'confirmation only', code: 'GARY AWAY', note: '', confirmed: true },
          { name: 'note and confirmation', code: 'GARY AWAY', note: 'Keep the whole label centred.', confirmed: true },
          { name: 'single-line note', code: 'GARY', note: 'Single lines stay centred too.', confirmed: false },
        ].map((item, index) => ({ ...item, date: dates[index + 5] }));
        window.__centredLabels.forEach((item, index) => {
          model.entries[`102:${item.date}`] = { ...base, id: 8100 + index, staff_id: 102, shift_date: item.date,
            display_code: item.code, text_size_px: 16, wrap_text: true, note: item.note, confirmed: item.confirmed,
            extra_duty: false, shift_swap: false, pattern_changed: false, pending_confirmation: false };
        });
        model.bank_holidays ||= {};
        model.bank_holidays[dates[4]] = { date: dates[4], title: 'InternationalEmergencyResponseCompanyAnnualHoliday' };
        model.days[4].bank_holiday = true; model.days[4].bank_holiday_title = model.bank_holidays[dates[4]].title;
        model.day_notes ||= {};
        model.day_notes[dates[4]] = { shift_date: dates[4], note: 'Holiday details should wrap just like an ordinary day note.', note_font_size_px: 13 };
        const member = model.staff.find((member) => member.id === 101);
        const original = member.assignments[0];
        const prior = new Date(`${dates[4]}T12:00:00Z`); prior.setUTCDate(prior.getUTCDate() - 1);
        original.ends_on = prior.toISOString().slice(0,10);
        member.assignments.push({ ...original, id: 8003, user_id: null, display_name: 'Vacant', is_vacant: true, starts_on: dates[4], ends_on: null });
        // Adjacent cover periods belong to one temporary identity, not two occupants.
        const temporary = { id: 901, user_id: null, display_name: 'Temporary Cover', team_label: 'Temporary cover', is_temporary: true, is_vacant: false };
        model.staff.push({ ...temporary, assignments: [
          { ...temporary, id: 9001, staff_id: 901, starts_on: dates[0], ends_on: dates[1] },
          { ...temporary, id: 9002, staff_id: 901, starts_on: dates[2], ends_on: dates[3] },
        ] });
        window.ERCHub = { ...window.ERCHub, toast: () => {}, api: async (path) => {
          if (path.startsWith('/api/rota/month?')) return { data: structuredClone(model) };
          if (path.startsWith('/api/rota/revision?')) return { revision: model.revision };
          if (path === '/api/rota/staff/temporary') return { staff: [] };
          throw new Error(`Unexpected wrap-test request: ${path}`);
        }};
      }, source);
      await page.addScriptTag({ path: resolve(root, 'public/assets/rota-personal-colours.js') });
      const lab = layout.startsWith('lab-');
      await page.addScriptTag({ path: resolve(root, lab ? 'public/assets/admin-rota-lab.js' : 'public/assets/rota.js') });
      const dates = await page.evaluate(() => window.__wrapDates);
      const shift = (date, staffId = 101) => lab ? page.locator(`[data-rota-lab-track] .rota-lab-shift-cell[data-staff-row="${staffId}"]`).nth(source.data.days.findIndex((day) => day.date === date)).locator(':scope > span')
        : page.locator(`.rota-cell-button[data-staff-id="${staffId}"][data-date="${date}"] .cell-shift`);
      await shift(dates.shift).waitFor();
      assert.equal(await page.locator('[data-staff-row="901"] .position-change-marker, [data-staff-row="901"] .rota-lab-position-change-marker').count(), 0,
        `${layout}: temporary cover must not get an individual move marker.`);
      assert.equal(await page.locator('[data-staff-row="901"].has-position-change, [data-staff-row="901"] .staff-position-change-copy').count(), 0,
        `${layout}: temporary cover must not get a move-labelled staff heading.`);
      const temporaryPeriodHead = lab ? page.locator('.rota-lab-day-head').nth(2) : page.locator(`.date-head[data-date="${dates.longest}"]`);
      assert.equal(await temporaryPeriodHead.locator('.position-change-day-badge, .rota-lab-position-change-day').count(), 0,
        `${layout}: a repeated cover period must not create a day-level move badge.`);
      assert.equal(await temporaryPeriodHead.evaluate(node => node.classList.contains('position-change-date-column')), false);
      // Wait for the shared row-sizing pass, not merely for the new DOM nodes.
      await page.waitForFunction(() => document.querySelector('[data-staff-row="101"]')?.style.getPropertyValue('--rota-row-height'));
      for (const fitted of lab ? [false] : [false,true]) {
        if (fitted) {
          await page.locator('[data-fit-month]').click();
          await page.waitForFunction(() => document.querySelector('#rotaApp').classList.contains('rota-fit-month'));
          await page.waitForTimeout(150);
        }
        const label = `${layout} ${width}px ${fitted ? 'fit' : 'standard'}`;
        await textFits(shift(dates.shift), `${label} suffix code`);
        await textFits(shift(dates.longest), `${label} 12-character code`);
        for (const item of await page.evaluate(() => window.__centredLabels)) {
          await textCentred(shift(item.date, 102), `${label} ${item.code}, ${item.name}`);
          if (item.code === 'GARY AWAY') await textFits(shift(item.date, 102), `${label} ${item.name}`);
        }
        if (!lab && (fitted || width >= 1440)) {
          const compactHeight = await shift((await page.evaluate(() => window.__centredLabels))[3].date, 102)
            .evaluate((node) => node.closest('.shift-cell').getBoundingClientRect().height);
          assert.ok(compactHeight <= (fitted ? (width === 1920 ? 60 : 54) : 76),
            `${label}: corner badges must not leave oversized strips around the label (${compactHeight}px row).`);
        }
        assert.equal(await shift(dates.longest).textContent(), 'ABCD1234EFGH', 'Wrapping must not change stored or displayed characters.');
        const head = lab ? page.locator('.rota-lab-day-head').nth(4) : page.locator(`.date-head[data-date="${dates.holiday}"]`);
        const badge = head.locator('.bank-holiday-badge');
        const markers = await head.evaluate((node) => {
          const box = node.getBoundingClientRect(); const badge = node.querySelector('.bank-holiday-badge').getBoundingClientRect();
          const arrow = node.querySelector('.position-change-day-badge,.rota-lab-position-change-day').getBoundingClientRect();
          const day = node.querySelector('strong').getBoundingClientRect();
          const weekday = node.querySelector(':scope > span,:scope > small').getBoundingClientRect();
          const badgeStyle = getComputedStyle(node.querySelector('.bank-holiday-badge'));
          return { top: badge.top-box.top, right: box.right-badge.right, dayTop: day.top, dayLeft: day.left, badgeBottom: badge.bottom, badgeLeft: badge.left, arrowTop:arrow.top-box.top, arrowLeft:arrow.left-box.left, arrowRight: arrow.right, weekdayBottom:weekday.bottom, headerBottom:box.bottom, badgePaddingX:Number.parseFloat(badgeStyle.paddingLeft), height:box.height, boxLeft:box.left, boxRight:box.right, padding:getComputedStyle(node).paddingTop, badgeFont:badgeStyle.fontSize, badgePadding:badgeStyle.padding, badgeWidth:badgeStyle.width };
        });
        assert.ok(Math.abs(markers.top) <= 1 && Math.abs(markers.right) <= 1, `${label}: BH must be at the uppermost top-right corner.`);
        assert.ok(Math.abs(markers.arrowTop) <= 1 && Math.abs(markers.arrowLeft) <= 1, `${label}: the position-change arrow must stay at the uppermost top-left corner beside BH.`);
        assert.ok(markers.dayTop >= markers.badgeBottom - 1, `${label}: BH must not cover the date number: ${JSON.stringify(markers)}`);
        assert.ok(markers.arrowRight <= markers.badgeLeft + 1, `${label}: BH and the position-change badge must not collide.`);
        assert.ok(markers.weekdayBottom <= markers.headerBottom - 2.5, `${label}: the weekday must clear the bottom highlight: ${JSON.stringify(markers)}`);
        assert.ok(markers.badgePaddingX <= 2, `${label}: the BH badge must fit closely around its text.`);
        assert.equal(await badge.textContent(), 'BH');
        const aligned = await page.locator(`[data-staff-row="101"]`).evaluateAll((nodes) => nodes.map((node) => node.getBoundingClientRect().height));
        assert.ok(aligned.every((height) => Math.abs(height-aligned[0]) <= 1), `${label}: staff names and every date must keep matching row heights.`);
        if (lab) continue;
        const note = page.locator(`.note-cell[data-date="${dates.holiday}"]`);
        const title = note.locator('.day-holiday-title');
        assert.equal(await title.evaluate((node) => node.scrollWidth <= node.clientWidth + 1 && getComputedStyle(node).overflowWrap === 'anywhere'), true, `${label}: holiday titles must wrap within the day-details width.`);
        const expand = note.locator('.day-note-expand-trigger');
        await page.waitForFunction((date) => !document.querySelector(`.note-cell[data-date="${date}"] .day-note-expand-trigger`).hidden, dates.holiday);
        await expand.click();
        const reader = page.locator('.day-note-reader');
        await reader.waitFor();
        assert.equal(await reader.locator('.day-holiday-title').textContent(), 'InternationalEmergencyResponseCompanyAnnualHoliday');
        assert.equal(await reader.locator('.day-note-reader-content').evaluate((node) => node.scrollWidth <= node.clientWidth + 1), true, `${label}: full details must also wrap.`);
        await reader.locator('.day-note-reader-close').click();
        if (process.env.ERC_ROTA_WRAP_OUTPUT) {
          await page.locator('.rota-scroll,.rota-day-clip').evaluateAll((nodes) => nodes.forEach((node) => { node.scrollLeft = 0; }));
          await page.screenshot({ path: resolve(process.env.ERC_ROTA_WRAP_OUTPUT, `rota-wrap-${layout}-${width}-${fitted ? 'fit' : 'standard'}.png`), animations:'disabled' });
        }
      }
      // A shortened label must release its extra height and retain DOM identity
      // on the live rota, rather than flashing a replaced cell during refresh.
      await page.evaluate(({ shift, longest }) => {
        window.__wrappedCell = document.querySelector(`.rota-cell-button[data-staff-id="101"][data-date="${longest}"]`);
        window.__wrapData.entries[`101:${shift}`].display_code = 'D';
        window.__wrapData.entries[`101:${longest}`].display_code = 'D';
        window.__wrapData.revision++;
      }, dates);
      if (lab) await page.locator('[data-rota-lab-refresh]').click();
      else { await page.locator('[data-rota-more]').click(); await page.locator('[data-more-action="refresh"]').click(); }
      await page.waitForFunction(() => [...document.querySelectorAll('.rota-cell-button[data-staff-id="101"] .cell-shift,.rota-lab-shift-cell[data-staff-row="101"] > span')]
        .every((node) => node.textContent !== 'ABCD1234EFGH'));
      await page.waitForFunction(() => [...document.querySelectorAll('[data-staff-row="101"]')].every((node) => !node.style.getPropertyValue('--rota-row-height')));
      if (!lab) assert.equal(await page.evaluate(() => window.__wrappedCell.isConnected), true, 'Refreshing wrapping must preserve the existing cell.');
      await page.close();
      console.log(`Rota wrapping ${layout} ${width}px: full codes, holiday names/details, top-right BH, flags and matching row heights passed (${lab ? 'prototype snapshot' : 'standard and Fit Month'}).`);
    }
  }
  assert.deepEqual(errors, []);
} finally { await browser.close(); }
