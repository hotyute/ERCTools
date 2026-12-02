import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup=execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/test_site_navigation.php')],{encoding:'utf8',env:{...process.env,ERC_HOURS_TRACKER_FIXTURE:'1'}}).replace(/<script[^>]+src=[^>]*>[\s\S]*?<\/script>/g,'').replace(/<link[^>]+>/g,'');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
  for(const width of [1440,390,320]){
    const page=await browser.newPage({viewport:{width,height:900}}),errors=[];page.on('pageerror',error=>errors.push(error.message));
    await page.setContent(markup);await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.evaluate(()=>{document.body.dataset.notificationsLive='0';document.body.dataset.sessionIdleMinutes='0';});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(()=>{
      const entry=(id,debtor,extra={})=>({id,creditor_user_id:1,creditor_name:'You',debtor_user_id:debtor,debtor_name:debtor===null?'Company':'A colleague',entry_type:'earned',minutes:60,occurred_on:'2026-10-30',note:'Scope test entry',status:'approved',submitted_by_user_id:1,submitter_name:'You',is_scheduled:false,...extra});
      window.__scopeData={today:'2026-10-30',timezone:'Europe/London',people:[{id:2,name:'A colleague'},{id:3,name:'Company'}],all_people:[],admin_balances:[],adjustments:[],audit_trail:[],review:[],review_count:0,can_review:true,can_view_all_balances:true,all_balances:[],all_scheduled_entries:[],
        owed_to_me_minutes:465,i_owe_minutes:30,
        balances:[{person:'Company',company:true,direction:'owed_to_me',minutes:300},{person:'A colleague',company:false,direction:'owed_to_me',minutes:120},{person:'Another colleague',company:false,direction:'i_owe',minutes:30},{person:'Company',company:false,direction:'owed_to_me',minutes:45}],
        entries:[entry(11,2),entry(12,1,{creditor_user_id:2,creditor_name:'A colleague'}),entry(21,null),entry(22,null,{entry_type:'repaid'}),entry(23,null,{is_scheduled:true,occurred_on:'2026-11-03'}),entry(24,null,{status:'pending'})]};
      window.__scopeWrites=[];window.__scopeReads=0;window.__scopeAnimations=0;window.__shiftUnitWrites=[];
      window.ERCHub.toast=()=>{};
      window.ERCHub.api=async(path,options={})=>{
        if(path==='/api/account/preferences'&&options.method==='POST'){window.__shiftUnitWrites.push(options.body);return {};}
        if(path==='/api/leave/hours'&&options.method==='POST'){window.__scopeWrites.push(options.body);return {};}
        if(path==='/api/leave/hours'){window.__scopeReads++;return {data:structuredClone(window.__scopeData)};}
        throw new Error('Unexpected endpoint '+path);
      };
      const animate=Element.prototype.animate;Element.prototype.animate=function(...args){if(this.hasAttribute('data-hours-mine-content'))window.__scopeAnimations++;return animate.apply(this,args);};
    });
    await page.addScriptTag({path:resolve(root,'public/assets/hours-tracker.js')});
    await page.locator('button[data-open-hours-tracker]').click();
    const dialog=page.locator('[data-hours-dialog]'),form=dialog.locator('[data-hours-form]'),peers=dialog.locator('[data-hours-mine-tab="peers"]'),company=dialog.locator('[data-hours-mine-tab="company"]');
    const totals=async(a,b)=>{await page.waitForFunction(([a,b])=>document.querySelector('[data-hours-owed-to-me]').textContent===a&&document.querySelector('[data-hours-i-owe]').textContent===b,[a,b]);};
    const ids=()=>dialog.locator('[data-hours-entries] [data-hours-entry-id]').evaluateAll(nodes=>nodes.map(node=>Number(node.dataset.hoursEntryId)).sort((a,b)=>a-b));
    await totals('2h 45m','0h 30m');assert.deepEqual(await ids(),[11,12]);
    assert.equal(await dialog.locator('[data-hours-balances] .hours-party-balance').count(),3,'A colleague named Company must remain in Peers.');
    await form.locator('[name=counterparty_id]').selectOption('2');await form.locator('[name=hours]').fill('2');await form.locator('[name=note]').fill('Peer draft');
    await dialog.locator('[data-hours-history-year="2026"] > summary').click();
    await dialog.locator('[data-hours-history-month="2026-10"] > summary').click();
    await company.click();await totals('5h','0h');assert.deepEqual(await ids(),[21,22,23,24]);
    assert.equal(await form.locator('[name=relationship]').inputValue(),'company_owes_me');assert.equal(await form.locator('[data-hours-colleague-field]').isHidden(),true);
    assert.equal(await form.locator('[name=counterparty_id]').evaluate(node=>node.required),false);assert.equal(await form.locator('[name=note]').inputValue(),'');
    assert.equal(await dialog.locator('[data-hours-history-year="2026"]').evaluate(node=>node.open),false,'Company must have independent history expansion.');
    await form.locator('[name=entry_type][value=repaid]').check();await form.locator('[name=hours]').fill('1');await form.locator('[name=note]').fill('Company draft');
    assert.match(await dialog.locator('[data-hours-preview]').textContent(),/You take back 1h from the company/);
    await peers.click();await totals('2h 45m','0h 30m');assert.equal(await form.locator('[name=note]').inputValue(),'Peer draft');assert.equal(await form.locator('[name=counterparty_id]').inputValue(),'2');assert.equal(await form.locator('[name=hours]').inputValue(),'2');
    assert.equal(await dialog.locator('[data-hours-history-year="2026"]').evaluate(node=>node.open),true);assert.equal(await dialog.locator('[data-hours-history-month="2026-10"]').evaluate(node=>node.open),true);
    await peers.focus();await page.keyboard.press('ArrowRight');await totals('5h','0h');assert.equal(await company.getAttribute('aria-selected'),'true');assert.equal(await form.locator('[name=note]').inputValue(),'Company draft');
    assert.equal(await page.evaluate(()=>window.__scopeReads),1,'Switching sub-tabs must not refetch or mutate hours.');assert.deepEqual(await page.evaluate(()=>window.__scopeWrites),[]);
    await dialog.screenshot({path:resolve(root,`tmp/hours-company-${width}.png`),animations:'disabled'});
    assert.ok(await dialog.locator('[data-hours-panel="mine"]').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'My Hours overflows the popup');
    await form.locator('[type=submit]').click();await page.waitForFunction(()=>window.__scopeWrites.length===1);
    assert.deepEqual(await page.evaluate(()=>window.__scopeWrites[0]),{relationship:'company_owes_me',counterparty_id:null,entry_type:'repaid',occurred_on:'2026-10-30',minutes:60,note:'Company draft'});
    await company.click();assert.equal(await form.locator('[name=note]').inputValue(),'');await peers.click();assert.equal(await form.locator('[name=note]').inputValue(),'Peer draft');
    await form.locator('[type=submit]').click();await page.waitForFunction(()=>window.__scopeWrites.length===2);assert.equal((await page.evaluate(()=>window.__scopeWrites[1])).counterparty_id,'2');
    await page.evaluate(()=>{window.__scopeData.balances[0]={person:'Company',company:true,direction:'i_owe',minutes:90};});
    await dialog.locator('[data-dialog-close]').first().click();await page.locator('button[data-open-hours-tracker]').click();await company.click();await totals('0h','1h 30m');assert.match(await dialog.locator('[data-hours-balances]').textContent(),/You.*owe.*1h 30m.*Company/s);
    await dialog.locator('[data-hours-tab="all"]').click();await dialog.locator('[data-hours-tab="mine"]').click();assert.equal(await company.getAttribute('aria-selected'),'true','Main tabs lost the chosen sub-tab.');
    assert.ok(await page.evaluate(()=>window.__scopeAnimations>0),'Sub-tab changes must animate.');
    await page.emulateMedia({reducedMotion:'reduce'});await peers.click();assert.equal(await dialog.locator('[data-hours-mine-content]').evaluate(node=>node.getAnimations().length),0);
    await dialog.screenshot({path:resolve(root,`tmp/hours-peers-${width}.png`),animations:'disabled'});
    if (width === 1440) {
      await page.evaluate(() => {
        const forward = { creditor_user_id: 1, creditor_name: 'You', debtor_user_id: 2, debtor_name: 'A colleague' };
        const reverse = { creditor_user_id: 2, creditor_name: 'A colleague', debtor_user_id: 1, debtor_name: 'You' };
        const movement = { occurred_on: '2026-11-03', entry_type: 'earned' };
        Object.assign(window.__scopeData, {
          offset_peer_balances: true,
          balances: [{ person: 'A colleague', company: false, direction: 'owed_to_me', minutes: 180 }],
          all_people: [{ id: 1, name: 'You' }, { id: 2, name: 'A colleague' }],
          admin_balances: [{ ...forward, minutes: 180 }],
          all_balances: [{ ...forward, minutes: 180 }],
          all_scheduled_entries: [
            { ...forward, ...movement, id: 102, minutes: 60 },
            { ...reverse, ...movement, id: 103, minutes: 300 },
            { ...reverse, ...movement, id: 104, minutes: 720, awaiting_reply: true },
          ],
        });
        document.querySelector('[data-live-module="leave"]').dispatchEvent(new Event('erc:live-revision'));
      });
      await totals('3h', '0h');
      assert.deepEqual(await ids(), [11, 12], 'Both original entries must still appear in history.');
      await dialog.locator('[data-hours-tab="all"]').click();
      await dialog.locator('[data-hours-all-tab="peers"]').click();
      await dialog.locator('[data-hours-current-group] > summary').click();
      const pair = dialog.locator('[data-hours-balance-person="1"]');
      await pair.locator(':scope > summary').click();
      assert.equal(await pair.locator(':scope > summary b').textContent(), '3h → [−1h]');
      assert.equal(await pair.locator('.hours-balance-row strong').textContent(), '3h → [−1h]',
        'The projection must offset both directions and ignore a held shift.');
      await dialog.locator('[data-hours-tab="adjust"]').click();
      await dialog.locator('[data-hours-adjust-creditor]').selectOption('2');
      await dialog.locator('[data-hours-adjust-debtor]').selectOption('1');
      assert.equal(await dialog.locator('[data-hours-current-balance]').textContent(), 'A colleague owes You 3h');
    }

    await page.evaluate(() => {
      const company = { debtor_user_id: null, debtor_name: 'Company' };
      const officeBalance = { ...company, creditor_user_id: 1, creditor_name: 'You', minutes: 1440 };
      Object.assign(window.__scopeData, {
        shift_unit_minutes: { 1: 540, 2: 720 },
        balances: [
          { person: 'A colleague', company: false, direction: 'owed_to_me', minutes: 1440 },
          { person: 'Another colleague', company: false, direction: 'i_owe', minutes: 575 },
        ],
        all_balances: [officeBalance, { ...company, creditor_user_id: 2, creditor_name: 'Shift worker', minutes: 1440 },
          { ...company, creditor_user_id: 3, creditor_name: 'Unassigned', minutes: 1440 }],
        all_scheduled_entries: [{ ...officeBalance, id: 201, entry_type: 'adjust_remove', minutes: 2115, occurred_on: '2026-11-03' }],
        admin_balances: [officeBalance],
        all_people: [{ id: 1, name: 'You' }, { id: 2, name: 'Shift worker' }, { id: 3, name: 'Unassigned' }],
      });
      document.querySelector('[data-live-module="leave"]').dispatchEvent(new Event('erc:live-revision'));
    });
    await dialog.locator('[data-hours-tab="mine"]').click();
    await peers.click();
    const units = dialog.getByRole('switch', { name: 'Shift Units' });
    assert.equal(await units.isChecked(), true);
    await totals('2do + 6h', '1do + 35m');
    assert.match(await dialog.locator('[data-hours-shift-basis]').textContent(), /1do = 9h/);
    const draft = form.locator('[name="note"]');
    await draft.fill('Keep this draft when the units change');
    await units.press('Space');
    await totals('24h', '9h 35m');
    assert.deepEqual(await page.evaluate(() => window.__shiftUnitWrites), [{ hours_shift_units: false }]);
    assert.equal(await draft.inputValue(), 'Keep this draft when the units change');
    await units.click();
    await totals('2do + 6h', '1do + 35m');
    assert.deepEqual(await page.evaluate(() => window.__shiftUnitWrites), [{ hours_shift_units: false }, { hours_shift_units: true }]);
    assert.ok(await dialog.locator('.hours-tracker-overview strong').evaluateAll(nodes =>
      nodes.every(node => node.getBoundingClientRect().right <= node.closest('article').getBoundingClientRect().right)));

    await dialog.locator('[data-hours-tab="all"]').click();
    await dialog.locator('[data-hours-all-tab="company"]').click();
    const currentGroup = dialog.locator('[data-hours-current-group]');
    if (!await currentGroup.evaluate(node => node.open)) await currentGroup.locator(':scope > summary').click();
    const person = id => dialog.locator(`[data-hours-balance-person="${id}"]`);
    const officeAmount = '2do + 6h → [−(1do + 2h 15m)]';
    assert.equal(await person(1).locator(':scope > summary b').textContent(), officeAmount);
    await person(1).locator(':scope > summary').click();
    assert.equal(await person(1).locator('.hours-balance-row strong').textContent(), officeAmount);
    assert.equal(await person(2).locator(':scope > summary b').textContent(), '2do');
    assert.equal(await person(3).locator(':scope > summary b').textContent(), '24h');

    await dialog.locator('[data-hours-tab="scheduled"]').click();
    await dialog.locator('[data-hours-scheduled-group] > summary').click();
    await dialog.locator('[data-hours-scheduled-person="1"] > summary').click();
    assert.equal(await dialog.locator('[data-hours-scheduled-entry-id="201"] strong').textContent(), '−(3do + 8h 15m)');
    assert.ok(await dialog.locator('[data-hours-panel="scheduled"]').evaluate(node => node.scrollWidth <= node.clientWidth + 1));

    await page.evaluate(() => {
      window.__scopeData.shift_unit_minutes[1] = 720;
      document.querySelector('[data-live-module="leave"]').dispatchEvent(new Event('erc:live-revision'));
    });
    await dialog.locator('[data-hours-tab="mine"]').click();
    await totals('2do', '9h 35m');
    assert.deepEqual(errors,[]);await page.close();
  }
  console.log('Hours sub-tabs: independent Company/Peers balances and history, negative company balance, drafts, unchanged payloads, keyboard/animations and 320–1440px layouts passed.');
  console.log('Shift Units: defaults, saved choices, assigned lengths, minute remainders, negative projections and live changes passed.');
}finally{await browser.close();}
