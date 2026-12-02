import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fixture=(file,env={})=>execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests',file)],{encoding:'utf8',env:{...process.env,...env}});
const admin=fixture('test_site_admin_permissions.php',{SITE_ADMIN_POWERS_FIXTURE:'1',EMPLOYEE_SHIFTS_FIXTURE:'1'}),leave=fixture('leave-mobile-layout-fixture.php');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try {
  for(const width of [1440,390,320]) {
    const page=await browser.newPage({viewport:{width,height:950},reducedMotion:'reduce'}),errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    await page.route('http://fixture.test/**',route=>route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html><head><meta charset="utf-8"></head><body>'+admin+'</body></html>'}));
    await page.goto('http://fixture.test/admin?tab=shifts');
    for(const file of ['app.css','employee-shifts.css'])await page.addStyleTag({path:resolve(root,'public/assets',file)});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(()=>{
      const state=JSON.parse(document.querySelector('[data-admin-state]').content.textContent).employee_shifts;
      window.__writes=[];
      window.ERCHub.api=async(path,options={})=>{
        if(path.endsWith('/pending'))return {data:[{id:91,user_id:1,start_date:'2026-11-13',end_date:'2026-11-16',old_days:4,new_days:2,changed:true,employee_shift:{label:'Office'},preview_token:'review-91'}]};
        if(path.endsWith('/history'))return {data:[{action:'shift_assigned',previous_json:'{"code":null}',current_json:'{"code":"office"}',actor_name:'Administrator',created_at:'2026-10-30 10:00:00'}]};
        if(options.method==='POST'){
          window.__writes.push({path,body:options.body});
          const person=state.people.find(p=>path.endsWith('/'+p.id));
          if(person){person.shift_code=options.body.shift_code;person.revision++;}
        }
        return {data:state};
      };
    });
    for(const file of ['admin.js','employee-shifts.js'])await page.addScriptTag({path:resolve(root,'public/assets',file)});
    assert.equal(await page.locator('[data-admin-tab="powers"] + [data-admin-tab="shifts"]').count(),1);
    assert.equal(await page.locator('[data-employee-shift-row]').count(),2);
    assert.equal(await page.locator('[data-employee-shift-save]:visible').count(),0);
    await page.locator('[data-employee-shift-select="1"]').selectOption('shift');
    await page.locator('[data-employee-shift-select="2"]').selectOption('office');
    await page.locator('[data-employee-shift-save="1"]').click();
    assert.equal(await page.locator('[data-employee-shift-select="2"]').inputValue(),'office','Saving one row lost another draft.');
    assert.equal(await page.locator('[data-employee-shift-save="2"]').isVisible(),true);
    assert.deepEqual(await page.evaluate(()=>window.__writes[0]),{path:'/api/admin/employee-shifts/1',body:{shift_code:'shift',revision:1}});
    await page.locator('[data-employee-shift-history="1"]').click();
    assert.match(await page.locator('[data-employee-shift-body]').textContent(),/Not Assigned → Office/);
    await page.locator('[data-employee-shift-dialog] .dialog-close').click();
    await page.locator('[data-employee-shift-pending="1"]').click();
    assert.match(await page.locator('[data-employee-shift-body]').textContent(),/4 → 2 Leave Days/);
    await page.locator('[data-shift-recalculate="91"]').click();
    await page.waitForFunction(()=>window.__writes.length===2);
    assert.deepEqual(await page.evaluate(()=>window.__writes[1]),{path:'/api/admin/employee-shifts/leave/91/recalculate',body:{preview_token:'review-91'}});
    assert.ok(await page.locator('[data-employee-shift-dialog]').evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Dialog overflow');
    await page.locator('[data-employee-shift-dialog] .dialog-close').click();
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),`${width}: Admin overflow`);
    await page.locator('[data-employee-shifts]').screenshot({path:resolve(root,`tmp/employee-shifts-${width}.png`)});
    assert.deepEqual(errors,[]);
    await page.close();
  }
  for(const code of ['office','shift']) {
    const page=await browser.newPage({viewport:{width:390,height:900}}),errors=[];
    page.on('pageerror',error=>errors.push(error.message));
    await page.setContent(leave);
    for(const file of ['app.css','employee-shifts.css'])await page.addStyleTag({path:resolve(root,'public/assets',file)});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(code=>{
      const shift=code==='shift';
      window.__leaveWrites=[];
      window.ERCHub.toast=()=>{};
      window.ERCHub.api=async(path,options)=>{
        if(path==='/api/leave/preview')return {data:{employee_shift:{code,label:shift?'Shift Work':'Office',minutes_per_shift:shift?720:540,revision:3},ordinary_leave_days:shift?3:2,bank_holidays:[],schedule_token:'checked-rota',date_breakdown:[13,14,15,16].map(day=>({date:`2026-11-${day}`,is_working_day:day===13||day===16||shift&&day===14,is_bank_holiday:false,reason:shift?'No working shift on the Rota — not deducted':'Non-working day — not deducted'}))}};
        window.__leaveWrites.push({path,body:options.body});return {ok:true};
      };
    },code);
    await page.addScriptTag({path:resolve(root,'public/assets/leave.js')});
    await page.locator('[data-open-leave-request]').click();
    await page.locator('[data-period-start]').first().fill('2026-11-13');
    await page.locator('[data-period-end]').first().fill('2026-11-16');
    await page.locator('[data-leave-form] [type=submit]').click();
    const review=page.locator('[data-bank-holiday-dialog]');
    await review.waitFor({state:'visible'});
    assert.match(await review.textContent(),new RegExp(`${code==='office'?2:3} leave days in this request`));
    assert.equal(await review.locator('.leave-shift-date.excluded').count(),code==='office'?2:1);
    assert.ok(await review.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Mobile leave review overflow');
    await review.screenshot({path:resolve(root,`tmp/leave-shift-${code}.png`)});
    await review.locator('[type=submit]').click();
    await page.waitForFunction(()=>window.__leaveWrites.length===1);
    const write=await page.evaluate(()=>window.__leaveWrites[0]);
    assert.equal(write.body.schedule_token,'checked-rota');assert.equal(write.body.shift_revision,3);
    assert.deepEqual(errors,[]);await page.close();
  }
  console.log('Employee Shifts browser: 320–1440px layouts, Powers-adjacent tab, hidden-until-needed save, independent drafts, history, pending corrections and Office/Shift Work date review passed.');
}finally{await browser.close();}
