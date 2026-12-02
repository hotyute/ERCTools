import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const browser = await chromium.launch({ headless:true, executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe' });
const errors=[];
const fixtureFor = layout => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/test_sick_leave.php'),'--fixture'],{
  encoding:'utf8',env:{...process.env,ERC_ROTA_FIXTURE_LAYOUT:layout},
}));
try {
  for (const layout of ['classic','sticky']) for (const width of [1440,390]) {
    const fixture=fixtureFor(layout);
    const page=await browser.newPage({viewport:{width,height:900}});
    page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://sick-leave.test/**',route=>route.fulfill({contentType:'text/html',body:fixture.html}));
    await page.goto(`https://sick-leave.test/rota?month=${fixture.data.month}`);
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.evaluate(()=>{
      document.body.dataset.notificationsLive='0';document.body.dataset.sessionIdleMinutes='0';
      document.querySelector('#rotaApp').dataset.manageTeam='false';
      localStorage.setItem('erc-hub-rota-view','month');localStorage.setItem('erc-hub-rota-fit-month','false');
      window.EventSource=class{addEventListener(){} close(){}};
    });
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(({data})=>{
      window.__sick={data:structuredClone(data),writes:[]};
      const model=window.__sick.data;
      window.ERCHub={...window.ERCHub,toast:()=>{},api:async(path,options={})=>{
        if(path.startsWith('/api/rota/month?'))return{data:structuredClone(model)};
        if(path.startsWith('/api/rota/revision?'))return{revision:model.revision};
        if(path==='/api/rota/staff/temporary')return{staff:[]};
        const save=body=>{
          const key=`${body.staff_id}:${body.date}`;
          const cell={...model.entries[key],...body,staff_id:body.staff_id,shift_date:body.date,kind:'shift'};
          model.entries[key]=cell;window.__sick.writes.push(body);return cell;
        };
        if(path==='/api/rota/cell')return{cell:save(options.body)};
        if(path==='/api/rota/cells/batch')return{cells:options.body.cells.map(save)};
        throw new Error(`Unexpected sick-leave request ${path}`);
      }};
    },fixture);
    await page.addScriptTag({path:resolve(root,'public/assets/rota.js')});
    const cell=page.locator(`.rota-cell-button[data-cell-key="101:${fixture.today}"]`);
    await cell.waitFor();
    await page.locator('[data-toggle-edit]').click();
    const dialog=page.locator('[data-entry-dialog]');
    const form=dialog.locator('[data-entry-form]');
    const open=async()=>{await cell.dispatchEvent('dblclick');await dialog.waitFor();};
    await open();
    const panel=form.locator('[data-rota-sick-leave]');
    const toggle=form.locator('[name="sick_leave_counted"]');
    await panel.waitFor();
    assert.equal(await toggle.isChecked(),true,'Counted S status must survive reload.');
    assert.match(await panel.locator('[data-rota-sick-leave-status]').innerText(),/1 day · Counted/);
    assert.equal(await toggle.getAttribute('aria-describedby'),'rota-sick-leave-help','The explanation must remain accessible without occupying a separate row.');
    assert.match(await panel.locator('label').getAttribute('title'),/Annual leave is unchanged/,'The full explanation must remain available on hover.');
    assert.ok(await panel.evaluate(el=>el.getBoundingClientRect().height)<=44,'The sick-leave control should fit in one compact strip.');
    await panel.screenshot({path:resolve(root,`tmp/rota-sick-compact-${layout}-${width}.png`)});
    await panel.locator('label').click();
    assert.equal(await toggle.isChecked(),false);
    assert.match(await panel.innerText(),/Remove on save/,'An unsaved removal must not imply the recorded day is already removed.');
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(()=>!document.querySelector('[data-entry-dialog]').open);
    assert.equal(await page.evaluate(()=>window.__sick.writes.at(-1).sick_leave_counted),false);
    await open();
    assert.equal(await toggle.isChecked(),false,'Unticking must persist after reopening.');
    await form.locator('[data-shift-chooser] [data-code="D"]').click();
    await panel.waitFor({state:'hidden'});
    await form.locator('[data-shift-chooser] [data-code="S"]').click();
    await panel.waitFor();
    await panel.locator('label').click();
    assert.equal(await toggle.isChecked(),true);
    assert.match(await panel.innerText(),/1 day on save/);
    assert.equal(await panel.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true,'Sick controls must fit the popup.');
    await form.locator('[type="submit"]').click();
    await page.waitForFunction(()=>!document.querySelector('[data-entry-dialog]').open);
    assert.equal(await page.evaluate(()=>window.__sick.writes.at(-1).sick_leave_counted),true);
    await page.keyboard.press('Control+z');
    await page.waitForFunction(()=>window.__sick.writes.length===3);
    assert.equal(await page.evaluate(()=>window.__sick.writes.at(-1).sick_leave_counted),false,'Undo must restore the original sick choice.');
    await page.locator(`.rota-cell-button[data-cell-key="103:${fixture.today}"]`).dispatchEvent('dblclick');
    await dialog.waitFor();
    await form.locator('[data-shift-chooser] [data-code="S"]').click();
    await panel.waitFor();
    assert.equal(await toggle.isDisabled(),true,'Unlinked staff cannot count against another account.');
    assert.match(await panel.locator('[data-rota-sick-leave-help]').textContent(),/Link this rota person/);
    assert.match(await panel.innerText(),/Account not linked/,'Disabled controls must still explain the missing account visibly.');
    await page.close();
    console.log(`Sick shift ${layout} ${width}px: animated controls, persisted choices, shift changes, undo and unlinked-account guard passed.`);
  }
  const fixture=fixtureFor('classic');
  for (const width of [1440,390]) {
    const page=await browser.newPage({viewport:{width,height:800},reducedMotion:'reduce'});
    page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://sick-leave.test/**',route=>route.request().url().endsWith('/sick-leave-ailment.svg')
      ? route.fulfill({contentType:'image/svg+xml',path:resolve(root,'public/assets/sick-leave-ailment.svg')})
      : route.fulfill({contentType:'text/html',body:fixture.leaveHtml}));
    await page.goto('https://sick-leave.test/leave');
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.evaluate(data=>{
      document.body.dataset.notificationsLive='0';document.body.dataset.sessionIdleMinutes='0';
      window.__sickData=data;
    },fixture.sick);
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(()=>{window.ERCHub.api=async path=>{
      if(path==='/api/leave/sick?user_id=4')return{data:structuredClone(window.__sickData)};
      throw new Error(`Unexpected history request ${path}`);
    };});
    await page.addScriptTag({path:resolve(root,'public/assets/sick-leave.js')});
    const summary=page.locator('.sick-leave-summary');
    assert.equal(await summary.evaluate(el=>el.scrollWidth<=el.clientWidth+1),true,'Personal sick summary must fit mobile.');
    assert.match(await summary.evaluate(el=>getComputedStyle(el).backgroundImage),/sick-leave-ailment\.svg/,'Sick leave must use its decorative illness backdrop.');
    assert.equal(await summary.locator('svg,img').count(),0,'Decorative artwork must not add content or accessible images to the compact bar.');
    assert.equal(await summary.evaluate(el=>new Promise(resolve=>{const image=new Image();image.onload=()=>resolve(image.naturalWidth>0);image.onerror=()=>resolve(false);image.src=getComputedStyle(el).backgroundImage.match(/url\(["']?([^"')]+)/)[1];})),true,'The decorative SVG must load successfully.');
    await summary.screenshot({path:resolve(root,`tmp/sick-leave-summary-${width}.png`)});
    await summary.getByRole('button',{name:'View days',exact:true}).click();
    const dialog=page.locator('[data-sick-leave-dialog]');
    await dialog.locator('.sick-leave-day-list li').first().waitFor();
    assert.equal(await dialog.locator('.sick-leave-day-list li').count(),fixture.sick.entries.length);
    assert.match(await dialog.innerText(),/2 days used/);
    assert.match(await dialog.locator('.sick-leave-day-list a').first().getAttribute('href'),/\/rota\?month=.*focus_date=.*focus_staff=/);
    const bounds=await dialog.evaluate(el=>{
      const d=el.getBoundingClientRect(),body=el.querySelector('.dialog-body').getBoundingClientRect(),foot=el.querySelector('.dialog-foot').getBoundingClientRect();
      return{within:d.left>=0&&d.right<=innerWidth+1&&d.top>=0&&d.bottom<=innerHeight+1,noOverlap:body.bottom<=foot.top+1,bodyHeight:body.height};
    });
    assert.equal(bounds.within,true,'Sick-day popup must stay within the viewport.');
    assert.equal(bounds.noOverlap,true,'Sick-day body and footer must not overlap.');
    await dialog.locator('.dialog-foot [data-dialog-close]').click();
    await page.evaluate(()=>{window.__sickData.entries=Array.from({length:366},()=>window.__sickData.entries[0]);});
    await summary.getByRole('button',{name:'View days',exact:true}).click();
    await page.waitForFunction(()=>document.querySelectorAll('.sick-leave-day-list li').length===366);
    assert.equal(await dialog.locator('.dialog-body').evaluate(el=>el.scrollHeight>el.clientHeight+50),true,'A full year of days must scroll inside the body.');
    assert.equal(await dialog.locator('.dialog-foot').evaluate(el=>el.getBoundingClientRect().bottom<=innerHeight+1),true,'The footer must stay inside the viewport for long histories.');
    await dialog.locator('.dialog-foot [data-dialog-close]').click();
    await page.close();
    console.log(`Personal sick usage and shared history popup ${width}px: totals, scheduled days, date links, viewport and reduced-motion passed.`);
  }
  assert.deepEqual(errors,[]);
} finally { await browser.close(); }
