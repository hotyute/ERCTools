import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs/promises';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)),'..');
const out = resolve(root,'runtime/log-selection-20261020');
await fs.mkdir(out,{recursive:true});
const fixture = (role='admin',deleted=false) => JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/test_operational_logs.php')],{encoding:'utf8',env:{...process.env,ERC_LOGS_FIXTURE:'1',ERC_LOGS_ROLE:role,ERC_LOGS_DELETED:deleted?'1':'0'}}));
const browser = await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try {
  for (const [kind,width,reducedMotion,role,deleted] of [
    ['calls',1440,'no-preference','admin',false],['it',1440,'no-preference','admin',false],
    ['calls',390,'reduce','admin',false],['it',320,'reduce','admin',false],
    ['calls',390,'reduce','staff',false],['it',390,'reduce','staff',false],
    ['calls',390,'reduce','observer',false],['it',390,'reduce','observer',false],
    ['calls',1440,'reduce','admin',true],['it',390,'reduce','admin',true],
  ]) {
    const data = fixture(role,deleted);
    const prefix = kind==='calls'?'call':'fault';
    const page = await browser.newPage({viewport:{width,height:950},reducedMotion});
    const errors=[];page.on('pageerror',error=>errors.push(error.message));
    const markup=data[kind].replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g,'').replace(/<link[^>]+>/g,'');
    await page.route('https://log-selection.test/**',route=>route.fulfill({contentType:'text/html',body:markup}));
    await page.goto(`https://log-selection.test/tools/${kind==='calls'?'call-log':'it-faults'}?month=2026-10${deleted?'&deleted=1':''}`);
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.evaluate(()=>{document.body.dataset.notificationsLive='0';document.body.dataset.sessionIdleMinutes='0';});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(({kind,data})=>{
      window.__calls=[];window.__fail=false;window.__refreshes=0;window.__toasts=[];
      window.ERCHubLive={refresh:async()=>{window.__refreshes++;}};
      window.ERCHub={...window.ERCHub,toast:(...args)=>window.__toasts.push(args),api:async(path,options={})=>{
        window.__calls.push({path,...options});
        if(window.__fail) {window.__fail=false;throw new Error('A selected entry changed. Nothing was changed.');}
        if(path.endsWith('/selection'))return{data:{count:options.body.entries.length,action:options.body.action}};
        return {data:kind==='calls'?{call:{...data.call,can_manage:false},events:[],users:[]}:{fault:data.fault,can_manage:false,events:[]}};
      }};
    },{kind,data});
    await page.evaluate(()=>{
      const current=document.querySelector('[data-call-log],[data-it-faults]');
      window.__serverMarkup=current.outerHTML;
      window.__logUpdater=window.ERCHub.createDOMUpdater();
      window.__logUpdater.seed(current);
    });
    await page.addScriptTag({path:resolve(root,'public/assets/operational-log-selection.js')});
    await page.addScriptTag({path:resolve(root,`public/assets/${kind==='calls'?'call-log':'it-faults'}.js`)});
    const toggle=page.locator('[data-log-selection-toggle]');
    const panel=page.locator('[data-log-selection-panel]');
    const rows=page.locator('[data-log-select-row]');
    const boxes=page.locator('[data-log-selection-checkbox]');
    if(!deleted) {
      assert.equal(await panel.isVisible(),false);
      assert.equal(await boxes.first().isVisible(),false);
      await toggle.click();
    }
    assert.equal(await toggle.getAttribute('aria-expanded'),'true');
    await boxes.first().waitFor({state:'visible'});
    await page.waitForFunction(()=>document.getAnimations().every(animation=>animation.playState!=='running'));
    await rows.first().click();
    assert.equal(await boxes.first().isChecked(),true);
    assert.equal(await page.locator('dialog[open]').count(),0,'Selecting a row opened its details.');
    assert.equal(await page.locator('[data-log-selection-all]').evaluate(input=>input.indeterminate),true);
    assert.equal(await page.locator('[data-log-selection-print]').getAttribute('target'),'_blank');
    const printQuery=new URL(await page.locator('[data-log-selection-print]').getAttribute('href'),page.url()).searchParams;
    assert.equal(printQuery.get('month'),'2026-10');
    assert.equal(printQuery.get('ids'),'1');
    assert.equal(printQuery.has('deleted'),deleted);
    await boxes.nth(1).press('Space');
    assert.equal(await page.locator('[data-log-selection-count]').innerText(),'2 selected');
    await page.locator(`[data-${prefix}-search]`).fill('Jordan Example');
    assert.equal(await page.locator('[data-log-selection-count]').innerText(),'1 selected','A filtered-out entry stayed selected.');
    assert.equal(await page.locator('[data-log-selection-entry]:visible').count(),1);
    await page.locator(`[data-${prefix}-search]`).fill('');
    await page.locator('[data-log-selection-all]').check();
    assert.equal(await boxes.nth(1).isChecked(),true);
    await page.evaluate(()=>{window.__stableLogRow=document.querySelector('[data-log-select-row]');window.__stableLogBox=document.querySelector('[data-log-selection-checkbox]');});
    await boxes.first().focus();
    await page.evaluate(()=>{
      const current=document.querySelector('[data-call-log],[data-it-faults]');
      const fresh=new DOMParser().parseFromString(window.__serverMarkup,'text/html').querySelector('[data-call-log],[data-it-faults]');
      window.__logUpdater.patch(current,fresh);current.dispatchEvent(new Event('erc:live-rendered'));
    });
    // Use the real shared updater with a saved server baseline and verify no
    // user selection or focused checkbox is lost on an unchanged refresh.
    await boxes.first().focus();
    await page.evaluate(()=>document.querySelector('[data-call-log],[data-it-faults]').dispatchEvent(new Event('erc:live-rendered')));
    assert.equal(await page.evaluate(()=>window.__stableLogRow===document.querySelector('[data-log-select-row]')&&window.__stableLogBox===document.querySelector('[data-log-selection-checkbox]')),true);
    assert.equal(await page.evaluate(()=>document.activeElement===window.__stableLogBox),true,'An unchanged refresh lost checkbox focus.');
    assert.equal(await page.locator('[data-log-selection-count]').innerText(),'2 selected');
    await page.evaluate(()=>{
      const current=document.querySelector('[data-call-log],[data-it-faults]');
      const fresh=new DOMParser().parseFromString(window.__serverMarkup,'text/html').querySelector('[data-call-log],[data-it-faults]');
      fresh.querySelector('[data-log-select-row]').dataset.logRevision='2';
      window.__logUpdater.patch(current,fresh);current.dispatchEvent(new Event('erc:live-rendered'));
      window.__serverMarkup=fresh.outerHTML;
    });
    assert.match(await page.locator('[data-log-selection-count]').innerText(),/1 changed/);
    if(role==='admin') {
      const action=page.locator(`[data-log-selection-action="${deleted?'restore':'delete'}"]`);
      assert.equal(await action.isEnabled(),false,'Stale selection can be modified.');
    }
    await page.locator('[data-log-selection-clear]').click();
    await page.locator('[data-log-selection-all]').check();
    assert.equal(await page.locator('[data-log-selection-count]').innerText(),'2 selected');
    for (const phase of ['arrival','removal','restore']) {
      await page.evaluate(({phase,prefix})=>{
        const current=document.querySelector('[data-call-log],[data-it-faults]');
        const fresh=new DOMParser().parseFromString(window.__serverMarkup,'text/html').querySelector('[data-call-log],[data-it-faults]');
        if(phase==='arrival') {
          const added=fresh.querySelector('[data-log-selection-entry]').cloneNode(true);
          added.dataset.liveKey=`${prefix}-selection:3`;
          const row=added.querySelector('[data-log-select-row]');row.id=`${prefix}-3`;row.setAttribute(`data-${prefix}-id`,'3');
          added.querySelector('[data-log-selection-checkbox]').value='3';
          fresh.querySelector('[data-call-list],[data-fault-list]').append(added);
        } else if(phase==='removal') fresh.querySelectorAll('[data-log-selection-entry]')[1].remove();
        window.__logUpdater.patch(current,fresh);current.dispatchEvent(new Event('erc:live-rendered'));
      },{phase,prefix});
      assert.equal(await page.locator('[data-log-selection-count]').innerText(),phase==='arrival'?'2 selected':'1 selected',`${phase} changed the selection incorrectly.`);
      if(phase==='arrival')assert.equal(await page.locator('[data-log-selection-checkbox][value="3"]').isChecked(),false,'A new live entry was selected automatically.');
    }
    await page.locator('[data-log-selection-all]').check();
    if(role==='observer') {
      assert.equal(await page.locator('[data-log-selection-edit],[data-log-selection-action]').count(),0);
    } else if(!deleted && (kind==='calls'||role==='admin')) {
      const edit=page.locator('[data-log-selection-edit]');
      if(role==='staff'&&kind==='calls') {
        await rows.nth(1).evaluate(row=>{row.dataset.logCanUpdate='0';});
        await page.evaluate(()=>document.querySelector('[data-call-log]').dispatchEvent(new Event('erc:live-rendered')));
        assert.equal(await edit.isEnabled(),false,'Staff can bulk-update calls they do not manage.');
        await boxes.nth(1).uncheck();
      }
      await edit.click();
      const form=page.locator('[data-log-selection-form]');
      await form.locator('[name="priority"]').selectOption(kind==='calls'?'normal':'high');
      if(kind==='calls') {
        await form.locator('[name="follow_up_mode"]').selectOption('set');
        await form.locator('[name="follow_up_at"]').fill('2026-10-24T10:00');
        await form.locator('[name="outcome"]').fill('Keep this draft');
      } else {
        await form.locator('[name="status"]').selectOption('resolved');
        await form.locator('[name="resolution_note"]').fill('A verified bulk resolution');
      }
      await page.waitForFunction(()=>document.getAnimations().every(animation=>animation.playState!=='running'));
      assert.ok(await form.evaluate(form=>form.scrollWidth<=form.clientWidth+1),'Bulk dialog has horizontal overflow.');
      assert.equal(await form.locator('[name="assigned_to_user_id"]').count(),kind==='calls'?1:0,'Only Call Log bulk updates should offer an Owner.');
      await page.screenshot({path:resolve(out,`${kind}-${width}-${role}-dialog.png`)});
      await page.evaluate(()=>{window.__fail=true;});
      await form.locator('[type="submit"]').click();
      await form.locator('[data-log-selection-error]').waitFor({state:'visible'});
      assert.equal(await form.locator('[name="priority"]').inputValue(),kind==='calls'?'normal':'high','A failed action lost the draft.');
      await form.locator('[type="submit"]').click();
      await page.locator('[data-log-selection-dialog]').waitFor({state:'hidden'});
      await panel.waitFor({state:'hidden'});
      const posted=await page.evaluate(()=>window.__calls.filter(call=>call.path.endsWith('/selection')).at(-1));
      assert.equal(posted.body.action,'update');
      assert.equal('assigned_to_user_id' in posted.body.changes,false,'Leave unchanged cleared an owner.');
      assert.ok(posted.body.entries.every(entry=>entry.revision>=1));
      await toggle.click();
      await page.locator('[data-log-selection-all]').check();
    } else if(role==='staff'&&kind==='it') assert.equal(await page.locator('[data-log-selection-edit],[data-log-selection-action]').count(),0);
    if(role==='admin') {
      const action=page.locator(`[data-log-selection-action="${deleted?'restore':'delete'}"]`);
      await action.click();
      await page.locator('[data-confirm-dialog] [value="cancel"]').first().click();
      assert.equal(await page.evaluate(()=>window.__calls.filter(call=>['delete','restore'].includes(call.body?.action)).length),0,'Cancelling changed records.');
      await action.click();
      await page.locator('[data-confirm-button]').click();
      await panel.waitFor({state:'hidden'});
      assert.equal(await page.evaluate(()=>window.__calls.at(-1).body.action),deleted?'restore':'delete');
      assert.ok(await page.evaluate(()=>window.__refreshes>0));
    }
    if(await toggle.getAttribute('aria-expanded')==='false')await toggle.click();
    await page.locator('[data-log-selection-all]').check();
    await page.waitForFunction(()=>document.getAnimations().every(animation=>animation.playState!=='running'));
    // Check this module rather than the unrelated, horizontally scrolling
    // mobile navigation and topbar in the complete layout fixture.
    const fit=await page.evaluate(()=>{
      const root=document.querySelector('[data-call-log],[data-it-faults]');
      const bar=document.querySelector('.log-selection-bar');
      return {module:root.scrollWidth-root.clientWidth,right:root.getBoundingClientRect().right-innerWidth,bar:bar.scrollWidth-bar.clientWidth};
    });
    assert.ok(Object.values(fit).every(value=>value<=1),`${kind} ${width}px overflow: ${JSON.stringify(fit)}`);
    await page.screenshot({path:resolve(out,`${kind}-${width}-${role}${deleted?'-deleted':''}.png`)});
    await toggle.click();
    await toggle.click();
    await toggle.click();
    await panel.waitFor({state:'hidden'});
    assert.equal(await boxes.first().isVisible(),false,'Rapid toggles left checkboxes behind.');
    if(reducedMotion==='reduce')assert.equal(await page.evaluate(()=>document.getAnimations().filter(animation=>animation.constructor===Animation).length),0,'Selection added a JavaScript animation despite reduced motion.');
    await page.evaluate(()=>{
      const current=document.querySelector('[data-call-log],[data-it-faults]');
      const fresh=new DOMParser().parseFromString(window.__serverMarkup,'text/html').querySelector('[data-call-log],[data-it-faults]');
      fresh.querySelectorAll('[data-log-selection-entry]').forEach(entry=>entry.remove());
      window.__logUpdater.patch(current,fresh);current.dispatchEvent(new Event('erc:live-rendered'));
    });
    assert.equal(await toggle.isEnabled(),true,'An empty register prevents access to selection/recovery controls.');
    await toggle.click();
    assert.equal(await page.locator('[data-log-selection-count]').innerText(),'0 selected');
    assert.equal(await page.locator('[data-log-selection-all]').isDisabled(),true);
    if(role==='admin')assert.equal(await panel.getByRole('link',{name:deleted?'Active entries':'Deleted entries',exact:true}).count(),1);
    await page.evaluate(()=>{
      const current=document.querySelector('[data-call-log],[data-it-faults]');
      const fresh=new DOMParser().parseFromString(window.__serverMarkup,'text/html').querySelector('[data-call-log],[data-it-faults]');
      window.__logUpdater.patch(current,fresh);current.dispatchEvent(new Event('erc:live-rendered'));
    });
    assert.equal(await page.locator('[data-log-selection-count]').innerText(),'0 selected','New arrivals after an empty register were selected automatically.');
    await toggle.click();
    await panel.waitFor({state:'hidden'});
    if(!deleted) {
      await rows.first().click();
      await page.locator(`[data-${prefix}-detail-dialog]`).waitFor({state:'visible'});
    }
    assert.deepEqual(errors,[]);
    console.log(`${kind} ${role} ${width}px ${deleted?'deleted':'active'}: prompt animation, selection/filter/live stability, permissions, bulk actions, confirmation, print and keyboard checks passed.`);
    await page.close();
  }
} finally {await browser.close();}
