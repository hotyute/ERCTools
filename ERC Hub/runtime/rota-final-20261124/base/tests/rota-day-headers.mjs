import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
try {
  for (const mode of ['fit','standard','lab']) {
    const lab = mode === 'lab';
    const page = await browser.newPage({ viewport: { width: 600, height: 300 }, deviceScaleFactor: 1.25 });
    const head = lab ? 'rota-lab-day-head' : 'date-head';
    const weekTag = lab ? 'small' : 'span';
    const arrow = lab ? 'rota-lab-position-change-day' : 'position-change-day-badge';
    await page.setContent(`<body data-notifications-live="0" data-session-idle-minutes="0"><main id="fixture" class="${lab ? 'rota-lab-page' : `rota-page${mode === 'fit' ? ' rota-fit-month' : ''}`}" style="margin:16px;--rota-fit-head-height:36px;--rota-fit-primary-font:11px;--rota-fit-caption-font:10px;--day-column:43px">
      <div style="display:grid;grid-template-columns:100px repeat(3,43px)">
        <div class="${lab ? 'rota-lab-name-head' : 'staff-head'}">Team</div>
        <div class="${head}"><strong>24</strong><${weekTag}>THU</${weekTag}></div>
        <div class="${head} bank-holiday"><strong>25</strong><${weekTag}>FRI</${weekTag}><div class="day-header-markers"><em class="bank-holiday-badge">BH</em></div></div>
        <div class="${head} position-change-date-column"><strong>26</strong><${weekTag}>SAT</${weekTag}><em class="${arrow}">↔</em></div>
      </div><div class="next-row" style="height:45px;background:#fffdf7">Day details</div>
    </main></body>`);
    await page.addStyleTag({ path: resolve(root, 'public/assets/app.css') });
    await page.addScriptTag({ path: resolve(root, 'public/assets/app.js') });
    await page.evaluate(() => window.ERCHub.updateRotaDayHeaders?.(document.querySelector('#fixture')));
    const inspect = () => page.evaluate(() => {
      const fixture = document.querySelector('#fixture');
      const header = fixture.querySelector('.bank-holiday');
      const box = header.getBoundingClientRect();
      const day = header.querySelector('strong').getBoundingClientRect();
      const weekday = header.querySelector(':scope > span,:scope > small').getBoundingClientRect();
      const badge = header.querySelector('.bank-holiday-badge');
      const badgeBox = badge.getBoundingClientRect();
      const style = getComputedStyle(badge);
      const arrows=[...fixture.querySelectorAll('.position-change-day-badge,.rota-lab-position-change-day')].map(marker=>{
        const rect=marker.getBoundingClientRect(),header=marker.closest('.date-head,.rota-lab-day-head'),cell=header.getBoundingClientRect(),day=header.querySelector('strong').getBoundingClientRect();
        const holiday=header.querySelector('.bank-holiday-badge')?.getBoundingClientRect();
        return{top:rect.top-cell.top,left:rect.left-cell.left,bottom:rect.bottom,dateTop:day.top,overlapsHoliday:holiday?rect.right>holiday.left+1:false};
      });
      return { height:box.height, headerBottom:box.bottom, dayTop:day.top, weekdayBottom:weekday.bottom, badgeBottom:badgeBox.bottom,arrows,
        paddingLeft:parseFloat(style.paddingLeft), paddingRight:parseFloat(style.paddingRight), badgeRight:badgeBox.right, headerRight:box.right,
        nextRowTop:fixture.querySelector('.next-row').getBoundingClientRect().top,
        peerHeights:[...fixture.firstElementChild.children].map(node=>node.getBoundingClientRect().height) };
    });
    const check = async label => {
      const geometry = await inspect();
      assert.ok(geometry.weekdayBottom <= geometry.headerBottom - 2.5, `${label}: the weekday must clear the bottom border: ${JSON.stringify(geometry)}`);
      assert.ok(geometry.weekdayBottom <= geometry.nextRowTop - 2.5, `${label}: weekday must not spill into day details.`);
      assert.ok(geometry.dayTop >= geometry.badgeBottom, `${label}: the badge and date number must not overlap.`);
      assert.ok(geometry.paddingLeft <= 2 && geometry.paddingRight <= 2, `${label}: brown padding must hug BH.`);
      assert.ok(Math.abs(geometry.badgeRight - geometry.headerRight) <= 1, `${label}: BH remains top-right.`);
      assert.ok(geometry.arrows.every(arrow=>Math.abs(arrow.top)<=1&&Math.abs(arrow.left)<=1),`${label}: position-change arrows must sit at the uppermost top-left corner: ${JSON.stringify(geometry.arrows)}`);
      assert.ok(geometry.arrows.every(arrow=>arrow.bottom<=arrow.dateTop&&!arrow.overlapsHoliday),`${label}: corner arrows must not cover date text or the BH badge.`);
      assert.ok(geometry.peerHeights.every(height=>Math.abs(height-geometry.height)<=.01), `${label}: all date/staff headers must stay aligned.`);
      return geometry;
    };
    const initial = await check(mode);
    await page.evaluate(() => {
      const fixture = document.querySelector('#fixture');
      const header = fixture.querySelector('.bank-holiday');
      window.__holidayDate = header.querySelector('strong');
      window.__holidayDate.style.fontSize = '28px';
      header.querySelector(':scope > span,:scope > small').style.fontSize = '20px';
      fixture.style.setProperty('--rota-badge-day-header-fit','24px');
      fixture.style.setProperty('--rota-badge-day-header-standard','30px');
      window.ERCHub.updateRotaDayHeaders?.(fixture);
    });
    assert.ok((await check(`${mode} enlarged`)).height > initial.height, 'Larger actual text must grow the complete header row.');
    await page.evaluate(() => {
      const fixture = document.querySelector('#fixture');
      const header = fixture.querySelector('.bank-holiday');
      header.querySelectorAll('strong,:scope > span,:scope > small').forEach(node=>node.style.removeProperty('font-size'));
      fixture.style.removeProperty('--rota-badge-day-header-fit'); fixture.style.removeProperty('--rota-badge-day-header-standard');
      for (let pass=0;pass<3;pass++) window.ERCHub.updateRotaDayHeaders?.(fixture);
    });
    assert.equal((await check(`${mode} restored`)).height, initial.height, 'Restoring font sizes must release added height.');
    assert.equal(await page.evaluate(()=>window.__holidayDate.isConnected), true, 'Sizing must preserve existing header nodes.');
    if (process.env.ERC_ROTA_WRAP_OUTPUT) await page.screenshot({path:resolve(process.env.ERC_ROTA_WRAP_OUTPUT,`rota-holiday-header-${mode}.png`)});
    await page.close();
    console.log(`Bank Holiday headers ${mode}: compact badge, full weekday, aligned row and dynamic font resizing passed.`);
  }
} finally { await browser.close(); }
