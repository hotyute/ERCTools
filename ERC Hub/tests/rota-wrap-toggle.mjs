import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const source = (layout) => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe', [resolve(root,'tests/test_rota_position_accounts.php')], {
  encoding:'utf8', env:{ ...process.env, ERC_ROTA_POSITION_ACCOUNTS_FIXTURE:'1', ERC_ROTA_FIXTURE_LAYOUT:layout },
}));
const browser = await chromium.launch({ headless:true, executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors = [];
try {
  for (const layout of ['classic','sticky']) for (const width of [1440,390]) {
    const fixture = source(layout);
    const page = await browser.newPage({ viewport:{ width,height:1000 } });
    page.on('pageerror',(error)=>errors.push(error.message));
    await page.route('https://wrap-toggle.test/**',(route)=>route.fulfill({ contentType:'text/html',body:fixture.html }));
    await page.goto(`https://wrap-toggle.test/rota?month=${fixture.data.month}`);
    await page.addStyleTag({ path:resolve(root,'public/assets/app.css') });
    await page.evaluate(()=>{
      document.body.dataset.notificationsLive='0'; document.body.dataset.sessionIdleMinutes='0';
      document.querySelector('#rotaApp').dataset.manageTeam='false';
      localStorage.setItem('erc-hub-rota-view','month'); localStorage.setItem('erc-hub-rota-fit-month','false');
      window.EventSource=class { addEventListener(){} close(){} };
    });
    await page.addScriptTag({ path:resolve(root,'public/assets/app.js') });
    await page.evaluate(({data,today})=>{
      window.__wrap = { data:structuredClone(data), writes:[] };
      const model=window.__wrap.data;
      model.entries[`101:${today}`].display_code='ABCD1234EFGH';
      window.ERCHub={ ...window.ERCHub,toast:()=>{},api:async(path,options={})=>{
        if(path.startsWith('/api/rota/month?')) return {data:structuredClone(model)};
        if(path.startsWith('/api/rota/revision?')) return {revision:model.revision};
        if(path==='/api/rota/staff/temporary') return {staff:[]};
        const save=(body)=>{
          const key=`${body.staff_id}:${body.date}`;
          const cell={...model.entries[key],...body,staff_id:body.staff_id,shift_date:body.date,kind:'shift'};
          model.entries[key]=cell; window.__wrap.writes.push(body); return cell;
        };
        if(path==='/api/rota/cell') return {cell:save(options.body)};
        if(path==='/api/rota/cells/batch') return {cells:options.body.cells.map(save)};
        throw new Error(`Unexpected wrap toggle request: ${path}`);
      }};
    },fixture);
    await page.addScriptTag({ path:resolve(root,'public/assets/rota-personal-colours.js') });
    await page.addScriptTag({ path:resolve(root,'public/assets/rota.js') });
    const cell=page.locator(`.rota-cell-button[data-cell-key="101:${fixture.today}"]`);
    await cell.waitFor();
    await page.locator('[data-toggle-edit]').click();
    const dialog=page.locator('[data-entry-dialog]'); const form=dialog.locator('form');
    const open=async()=>{ await cell.dispatchEvent('dblclick'); await dialog.waitFor(); };
    await open();
    const wrap=form.locator('[name="wrap_text"]'); const size=form.locator('[name="text_size_px"]');
    assert.equal(await wrap.isChecked(),true,'Existing entries and the popup must default to wrap on.');
    const placement=await form.locator('.shift-text-settings').evaluate((node)=>{
      const size=node.querySelector('[name="text_size_px"]').getBoundingClientRect();
      const flag=node.querySelector('[name="wrap_text"]').getBoundingClientRect();
      return flag.left>=size.right && flag.top>=size.top-5 && flag.bottom<=size.bottom+5;
    });
    assert.equal(placement,true,'Wrap must sit beside the text-size input, including on mobile.');
    assert.equal(await size.inputValue(),'16');
    await wrap.uncheck(); await form.locator('[type="submit"]').click();
    await page.waitForFunction(()=>!document.querySelector('[data-entry-dialog]').open);
    await page.waitForFunction(()=>document.querySelector('.rota-cell-button[data-staff-id="101"] .cell-shift[data-wrap-text="off"]'));
    assert.equal(await cell.locator('.cell-shift').evaluate((node)=>getComputedStyle(node).whiteSpace),'nowrap');
    assert.equal(await page.evaluate(()=>window.__wrap.writes[0].wrap_text),false);
    await open(); assert.equal(await wrap.isChecked(),false,'Reopening must retain wrap off.');
    await wrap.check(); await form.locator('[type="submit"]').click();
    await page.waitForFunction(()=>!document.querySelector('[data-entry-dialog]').open);
    assert.equal(await cell.locator('.cell-shift').getAttribute('data-wrap-text'),'on');
    await page.keyboard.press('Control+z');
    await page.waitForFunction(()=>window.__wrap.writes.length===3);
    assert.equal(await page.evaluate(()=>window.__wrap.writes[2].wrap_text),false,'Undo must restore the previous wrap preference.');
    assert.equal(await cell.locator('.cell-shift').textContent(),'ABCD1234EFGH');
    await open();
    await form.locator('[data-copy-entry]').click();
    if (await dialog.evaluate((node)=>node.open)) await dialog.locator('.dialog-head [data-dialog-close]').click();
    const next = new Date(`${fixture.today}T12:00:00Z`); next.setUTCDate(next.getUTCDate()+1);
    await page.locator(`.rota-cell-button[data-cell-key="101:${next.toISOString().slice(0,10)}"]`).dispatchEvent('dblclick');
    await dialog.waitFor(); await form.locator('[data-paste-entry]').click();
    await page.waitForFunction(()=>window.__wrap.writes.length===4);
    assert.equal(await page.evaluate(()=>window.__wrap.writes[3].wrap_text),false,'Copy/paste must keep the wrap choice.');
    await page.close();
    console.log(`Rota wrap toggle ${layout} ${width}px: default on, adjacent placement, save/reopen, no-wrap rendering, unchanged code/size and undo passed.`);
  }
  assert.deepEqual(errors,[]);
} finally { await browser.close(); }
