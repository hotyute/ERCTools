import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs/promises';

const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root = resolve(dirname(fileURLToPath(import.meta.url)),'..');
const fixture = (variables = {}) => {
  const env = {...process.env,...variables};
  return {
    markup: execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/sentryp_fixture.php')],{encoding:'utf8',env:{...env,SENTRYP_BROWSER_FIXTURE:'1'}}),
    state: JSON.parse(execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/sentryp_fixture.php')],{encoding:'utf8',env:{...env,SENTRYP_FIXTURE_JSON:'1'}})),
  };
};
const browser = await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const saveDir = resolve(root,'runtime/sentryp-tracker-20261020');
await fs.mkdir(saveDir,{recursive:true});
try {
  for (const [role,width,reducedMotion] of [['admin',1440,'no-preference'],['staff',390,'reduce'],['observer',320,'reduce']]) {
    const {markup,state} = fixture(role==='observer' ? {SENTRYP_FIXTURE_OBSERVER:'1'} : role==='staff' ? {SENTRYP_FIXTURE_STAFF:'1'} : {});
    const page = await browser.newPage({viewport:{width,height:1000},reducedMotion});
    const errors = [];
    page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://erc.test/**',route=>new URL(route.request().url()).pathname==='/assets/sentryp-logo.png'
      ? route.fulfill({contentType:'image/png',path:resolve(root,'public/assets/sentryp-logo.png')})
      : route.fulfill({contentType:'text/html',body:`<!doctype html><html lang="en"><meta charset="utf-8"><body data-notifications-live="0" data-session-idle-minutes="0">${markup}<div class="toast-stack" data-toast-stack></div></body></html>`}));
    await page.goto('https://erc.test/tools/sentryp/tracker?month=2026-10');
    await page.addStyleTag({path:resolve(root,'public/assets/app.css')});
    await page.addStyleTag({path:resolve(root,'public/assets/sentryp-tracker.css')});
    const logo=page.getByRole('img',{name:'SenTryp',exact:true});
    assert.equal(await logo.evaluate(img=>img.complete && img.naturalWidth===492 && img.naturalHeight===102),true,'The original SenTryp logo must load without redrawing or distortion.');
    assert.equal(await logo.evaluate(img=>{const r=img.getBoundingClientRect();return Math.abs(r.width/r.height-492/102)<.02 && r.left>=0 && r.right<=innerWidth+1;}),true,'The logo must keep its aspect ratio and fit the viewport.');
    assert.equal(await page.locator('.sentryp-brand-heading').evaluate(el=>el.scrollWidth<=el.clientWidth+1),true,'The branded heading must not overflow on mobile.');
    await page.locator('.page-intro').screenshot({path:resolve(saveDir,`logo-${role}-${width}.png`)});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(({state,role})=>{
      window.__tracker = state;
      window.__calls = [];
      window.__toasts = [];
      window.__fail = false;
      window.__delays = {};
      const [available, empty, failed] = state.overview.entries;
      window.__trackingResponses = {
        [available.id]: {state:'available', last_position_at:'2026-10-20T12:15:00Z'},
        [empty.id]: {state:'no_data', last_position_at:null, check_again_in:role==='admin' ? 4 : 3600},
        [failed.id]: {state:'unavailable', last_position_at:'2026-10-18T09:00:00Z'},
      };
      const actorId = role==='admin' ? 1 : role==='staff' ? 2 : 3;
      const normalise = entry => {
        const now = '2026-10-20 12:00';
        const result = {...entry};
        result.title = result.school_name || result.group_name;
        result.state = result.finished ? 'finished' : now < `${result.start_date} ${result.start_time || '00:00'}` ? 'upcoming' : now > `${result.end_date} ${result.end_time || '23:59'}` ? 'to_close' : 'in_progress';
        result.can_archive = !result.deleted_at && role!=='observer' && (role==='admin'||result.created_by_user_id===actorId);
        result.can_edit = result.can_archive;
        result.can_restore = !!result.deleted_at && role==='admin';
        return result;
      };
      const showToast = window.ERCHub.toast;
      window.ERCHub = {...window.ERCHub,
        toast:(...args)=>{ window.__toasts.push(args); showToast(...args); },
        api:async (path,options={})=>{
          window.__calls.push({path,method:options.method||'GET',body:options.body});
          const url = new URL(path,'https://erc.test');
          const segments = url.pathname.split('/');
          const method = options.method||'GET';
          if (method==='POST'&&window.__fail) { window.__fail=false; throw new Error('This trip changed. Your draft has not been saved.'); }
          if (method==='POST'&&role==='observer') throw new Error('Observer write attempted');
          const entryId = Number(segments[3]);
          if (method==='GET' && entryId && segments[4]==='tracking-status') {
            const entry = window.__tracker.entries.find(row => row.id === entryId);
            if (!entry?.tracking_url) throw new Error('No share link to check');
            return {data:{state:'no_data', last_position_at:null, checked_at:'2026-10-20T12:20:00Z', check_again_in:3600,
              ...window.__trackingResponses[entryId], entry_version:entry.version}};
          }
          if (method==='GET'&&entryId) {
            // PHP can queue detail requests behind an overview in the same session.
            if (window.__overviewGate) await window.__overviewGate;
            return {entry:structuredClone(normalise(window.__tracker.entries.find(row=>row.id===entryId)))};
          }
          if (method==='GET') {
            const month = url.searchParams.get('month')||'2026-10';
            const archived = url.searchParams.get('archived')==='1';
            const entries = window.__tracker.entries.map(normalise).filter(row=>!!row.deleted_at===archived
              && (!archived||role==='admin'||row.created_by_user_id===actorId)
              && (month==='all'||row.start_date.slice(0,7)<=month&&row.end_date.slice(0,7)>=month))
              .sort((a,b)=>b.start_date.localeCompare(a.start_date)||(b.start_time||'').localeCompare(a.start_time||'')||b.id-a.id);
            const stats = {total:entries.length,in_progress:0,upcoming:0,to_close:0,finished:0};
            entries.forEach(row=>stats[row.state]++);
            const overview = structuredClone({...window.__tracker.overview,entries,stats,month,archived,codes:window.__tracker.all.codes});
            if (window.__holdNextOverview) {
              window.__holdNextOverview = false;
              window.__overviewGate = new Promise(resolve => { window.__releaseOverview = resolve; });
              await window.__overviewGate;
              window.__overviewGate = null;
            }
            if (window.__delays[month]) await new Promise(resolve=>setTimeout(resolve,window.__delays[month]));
            return {data:overview};
          }
          if (segments[3]==='codes') {
            if (role!=='admin') throw new Error('Manager-only codes write attempted');
            const payload = options.body;
            const index = window.__tracker.all.codes.findIndex(code=>code.code===payload.code);
            if (payload.remove) window.__tracker.all.codes.splice(index,1);
            else if (index>=0) Object.assign(window.__tracker.all.codes[index],payload,{version:Number(payload.version)+1});
            else window.__tracker.all.codes.push({...payload,version:1});
            return {ok:true};
          }
          let entry = window.__tracker.entries.find(row=>row.id===entryId);
          if (entry&&entry.version!==options.body.version) throw new Error('Stale revision');
          if (entry&&role!=='admin'&&entry.created_by_user_id!==actorId) throw new Error('Non-owner update attempted');
          if (segments[4]==='archive'||segments[4]==='restore') {
            if (segments[4]==='archive'&&role!=='admin'&&entry.created_by_user_id!==actorId) throw new Error('Cannot delete another person’s entry');
            entry.deleted_at = segments[4]==='archive' ? '2026-10-20 12:00:00' : null;
            entry.version++;
          } else if (entry) { Object.assign(entry,options.body,{version:entry.version+1}); }
          else {
            entry = {id:Math.max(...window.__tracker.entries.map(row=>row.id))+1,version:1,created_by_user_id:actorId,history:[],warnings:[],deleted_at:null,...options.body};
            window.__tracker.entries.push(entry);
          }
          Object.assign(entry,normalise(entry));
          return {entry:structuredClone(entry)};
        },
      };
    },{state,role});
    await page.addScriptTag({path:resolve(root,'public/assets/sentryp-tracker.js')});
    const row = id=>page.locator(`[data-sentryp-entry="${id}"]`);
    const visibleRows = page.locator('[data-sentryp-entry]');
    const expectedOrder=entries=>[...entries].sort((a,b)=>b.start_date.localeCompare(a.start_date)||(b.start_time||'').localeCompare(a.start_time||'')||b.id-a.id).map(entry=>entry.id);
    const renderedIds=()=>visibleRows.evaluateAll(nodes=>nodes.map(node=>Number(node.dataset.sentrypEntry)));
    assert.equal(await visibleRows.count(),15);
    const trackButton=visibleRows.locator('.sentryp-track-link').first();
    assert.equal(await trackButton.getAttribute('target'),'_blank','Tracking must still open separately.');
    assert.equal(await trackButton.locator('svg').getAttribute('aria-hidden'),'true','The external-link drawing must be decorative.');
    const trackStyle=await trackButton.evaluate(link=>{
      const bounds=link.getBoundingClientRect(),label=link.querySelector('span').getBoundingClientRect(),icon=link.querySelector('svg').getBoundingClientRect(),style=getComputedStyle(link);
      const contentLeft=Math.min(label.left,icon.left),contentRight=Math.max(label.right,icon.right);
      return {dx:Math.abs((contentLeft+contentRight-bounds.left-bounds.right)/2),dy:Math.max(Math.abs(label.top+label.height/2-bounds.top-bounds.height/2),Math.abs(icon.top+icon.height/2-bounds.top-bounds.height/2)),gap:icon.left-label.right,fits:link.scrollWidth<=link.clientWidth+1,colour:style.color,background:style.backgroundImage,shadow:style.boxShadow};
    });
    assert.ok(trackStyle.dx<=1 && trackStyle.dy<=1,'The complete Track label and icon must be centred together, horizontally and vertically.');
    assert.ok(trackStyle.gap>=4 && trackStyle.gap<=8,'Keep the arrow beside the label instead of pinned to the right edge.');
    assert.equal(trackStyle.fits,true,'The styled tracking button must fit on mobile.');
    assert.equal(trackStyle.colour,'rgb(255, 255, 255)');
    assert.match(trackStyle.background,/linear-gradient/);
    assert.notEqual(trackStyle.shadow,'none');
    await visibleRows.first().locator('summary').screenshot({path:resolve(saveDir,`track-${role}-${width}.png`)});
    assert.deepEqual(await renderedIds(),expectedOrder(state.overview.entries),'Initial trips must be newest first.');
    assert.equal(await page.locator('[data-stat-value-key="total"]').textContent(),'15');
    const firstId = Number(await visibleRows.first().getAttribute('data-sentryp-entry'));
    const tracking = id => row(id).locator('[data-sentryp-tracking]');
    await tracking(firstId).locator('time').waitFor({state:'visible'});
    assert.match(await tracking(firstId).textContent(), /Tracking Data Available[\s\S]*Last position[\s\S]*20 Oct[^\d]*13:15/);
    assert.equal(await tracking(firstId).locator('time').getAttribute('datetime'), '2026-10-20T12:15:00Z');
    const emptyId = state.overview.entries[1].id;
    await tracking(emptyId).scrollIntoViewIfNeeded();
    await tracking(emptyId).getByText('No Tracking Data Yet').waitFor();
    assert.equal(await tracking(emptyId).locator('time').isVisible(), false);
    const failedId = state.overview.entries[2].id;
    await tracking(failedId).scrollIntoViewIfNeeded();
    await tracking(failedId).getByText('Couldn’t Check Tracking').waitFor();
    assert.match(await tracking(failedId).textContent(), /Last known/);
    if (role==='admin') {
      await page.evaluate(id => { window.__trackingResponses[id] = {state:'available',last_position_at:'2026-10-20T12:19:00Z'}; }, emptyId);
      await tracking(emptyId).getByText('Tracking Data Available').waitFor({timeout:11000});
      assert.equal(await tracking(emptyId).locator('time').getAttribute('datetime'), '2026-10-20T12:19:00Z',
        'A new position must become visible without reloading the register.');
    }
    await row(firstId).locator(':scope > summary').click();
    await page.waitForFunction(id=>document.querySelector(`[data-sentryp-entry="${id}"] > summary`).getAttribute('aria-expanded')==='true',firstId);
    await row(firstId).locator(':scope > div').waitFor({state:'visible'});
    assert.equal(await row(firstId).locator('.sentryp-history').count(),1);
    await page.evaluate(id=>{ window.__stableRow=document.querySelector(`[data-sentryp-entry="${id}"]`);window.__stableSummary=window.__stableRow.querySelector('summary'); },firstId);
    await page.evaluate(()=>document.querySelector('[data-sentryp-root]').dispatchEvent(new CustomEvent('erc:live-update')));
    await page.waitForTimeout(100);
    assert.deepEqual(await renderedIds(),expectedOrder(state.overview.entries),'Live refresh reversed the trip order.');
    assert.equal(await page.evaluate(id=>window.__stableRow===document.querySelector(`[data-sentryp-entry="${id}"]`)&&window.__stableSummary===window.__stableRow.querySelector('summary')&&window.__stableRow.open,firstId),true,'Live refresh replaced an unchanged row or collapsed it.');
    const secondId = Number(await visibleRows.nth(1).getAttribute('data-sentryp-entry'));
    await row(secondId).locator(':scope > summary').click();
    await page.waitForFunction(id=>document.querySelector(`[data-sentryp-entry="${id}"] > summary`).getAttribute('aria-expanded')==='false',firstId);
    await page.locator('[data-sentryp-all-dates]').click();
    await page.waitForFunction(()=>document.querySelectorAll('[data-sentryp-entry]').length===58);
    assert.deepEqual(await renderedIds(),expectedOrder(state.all.entries),'All dates must remain newest first.');
    await page.getByLabel('Trip status',{exact:true}).selectOption('in_progress');
    assert.equal(await visibleRows.count(),2);
    await page.locator('[data-stat-filter="finished"]').click();
    assert.equal(await visibleRows.count(),54);
    await page.locator('[data-stat-filter="all"]').click();
    assert.equal(await visibleRows.count(),58,'The register was capped at 50.');
    await page.locator('[data-sentryp-search]').fill('Birmingham');
    assert.ok(await visibleRows.count()>0&&await visibleRows.count()<58);
    await page.locator('[data-sentryp-search]').fill('No such party 999');
    assert.equal(await visibleRows.count(),0);
    await page.locator('[data-sentryp-search]').fill('');
    assert.equal(await visibleRows.count(),58);
    const linked = page.locator('[data-sentryp-entry] a').first();
    assert.match(await linked.getAttribute('rel'),/noreferrer/);
    assert.equal(await linked.getAttribute('referrerpolicy'),'no-referrer');
    await linked.evaluate(link=>link.addEventListener('click',event=>event.preventDefault(),{once:true}));
    const linkedParent = linked.locator('xpath=ancestor::details[1]');
    const wasOpen = await linkedParent.getAttribute('open');
    await linked.click();
    assert.equal(await linkedParent.getAttribute('open'),wasOpen,'Tracking a trip toggled its disclosure.');

    if (role==='observer') {
      assert.equal(await page.locator('[data-sentryp-new],[data-sentryp-edit],[data-sentryp-finish],[data-sentryp-archive],[data-sentryp-dialog],[data-sentryp-archive-filter]').count(),0);
      await page.locator('[data-sentryp-codes]').click();
      assert.equal(await page.locator('[data-sentryp-code-list] .sentryp-code-copy').count(),6);
      assert.equal(await page.locator('[data-sentryp-code-new]').count(),0);
      assert.equal(await page.evaluate(()=>window.__calls.some(call=>call.method==='POST')),false);
      await page.locator('[data-sentryp-codes-dialog] [data-dialog-close]').first().click();
    } else {
      if (role==='staff') {
        await row(firstId).locator(':scope > summary').click();
        await row(firstId).locator('.sentryp-detail-foot').waitFor({state:'visible'});
        assert.equal(await row(firstId).locator('[data-sentryp-edit],[data-sentryp-finish]').count(),0,'Staff can edit an imported entry.');
        assert.equal(await row(firstId).locator('[data-sentryp-archive]').count(),0,'Staff can delete an imported entry.');
      }
      const form = page.locator('[data-sentryp-form]');
      const team = form.locator('[data-sentryp-disclosure]').first();
      const teamSummary = team.locator('summary');
      const contacts = form.locator('[data-sentryp-contact-row]');
      const contactField = (index, field) => contacts.nth(index).locator(`[data-sentryp-contact-field="${field}"]`);
      const addContact = form.locator('[data-sentryp-contact-add]');
      const boys = form.getByLabel('Number of Boys');
      const girls = form.getByLabel('Number of Girls');
      const recordedStudents = form.locator('[data-sentryp-recorded-students]');
      assert.equal(await form.locator('[name="leader_name"],[name="leader_email"],[name="leader_phone"],[name="student_count"]').count(), 0);
      if (role === 'admin') {
        const legacy = state.entries.find(entry => entry.student_count !== null);
        assert.ok(legacy, 'The import contains a trip with a total only.');
        const legacySummary = row(legacy.id).locator(':scope > summary');
        if (await legacySummary.getAttribute('aria-expanded') !== 'true') await legacySummary.click();
        await row(legacy.id).locator('[data-sentryp-edit]').click();
        await teamSummary.click();
        assert.equal(await recordedStudents.textContent(), `Recorded student total ${legacy.student_count}`);
        assert.equal(await boys.inputValue(), '');
        assert.equal(await girls.inputValue(), '');
        await form.locator('[data-dialog-close]').first().click();
        await page.locator('[data-sentryp-dialog]').waitFor({state:'hidden'});
      }
      await page.locator('[data-sentryp-new]').click();
      await form.locator('[name="school_name"]').fill('<Example & Test>');
      await form.locator('[name="destination"]').fill('Test town');
      await form.locator('[name="start_date"]').fill('2026-10-22');
      await form.locator('[name="end_date"]').fill('2026-10-24');
      await teamSummary.click();
      await form.locator('[name="staff_count"]').fill('0');
      await boys.fill('0');
      await girls.fill('12');
      assert.equal(await recordedStudents.isVisible(), false, 'A new trip displayed an earlier trip’s legacy total.');
      await page.evaluate(() => {
        window.__contactAnimations = 0;
        const animate = Element.prototype.animate;
        Element.prototype.animate = function (...args) {
          if (this.matches('[data-sentryp-contact-row]')) window.__contactAnimations++;
          return animate.apply(this, args);
        };
      });
      await addContact.click();
      assert.equal(await contactField(0, 'title').evaluate(input => input === document.activeElement), true, 'Adding a contact must focus its Title.');
      assert.equal(await contactField(0, 'all_day').isVisible(), false);
      await contactField(0, 'title').fill('Duty desk');
      await contactField(0, 'name').fill('<Night & Desk>');
      await contactField(0, 'phone').fill('+44 20 7946 0123');
      await contactField(0, 'email').fill('night@example.test');
      await contactField(0, 'out_of_hours').check();
      await contactField(0, 'from_time').fill('18:00');
      await teamSummary.click();
      await form.locator('[data-sentryp-save]').click();
      await contactField(0, 'to_time').waitFor({state:'visible'});
      assert.equal(await contactField(0, 'to_time').evaluate(input => input.validity.valueMissing && input === document.activeElement), true,
        'Submitting missing contact hours must reveal and focus the field.');
      await contactField(0, 'to_time').fill('08:00');
      await addContact.click();
      await contactField(1, 'name').fill('Control room');
      await contactField(1, 'out_of_hours').check();
      await contactField(1, 'from_time').fill('19:00');
      await contactField(1, 'all_day').check();
      assert.equal(await contactField(1, 'from_time').isVisible(), false);
      assert.equal(await contactField(1, 'from_time').isDisabled(), true);
      await addContact.click();
      await contactField(2, 'title').fill('Discarded contact');
      await form.getByRole('button', {name:'Remove contact 3'}).click();
      await contacts.nth(2).waitFor({state:'detached'});
      assert.equal(await contacts.count(), 2);
      assert.equal(await page.evaluate(() => window.__contactAnimations), reducedMotion === 'reduce' ? 0 : 4,
        'Contact add and remove must follow the shared motion preference.');
      await form.locator('[name="notes"]').fill('A local test draft');
      await page.waitForFunction(()=>document.getAnimations().every(animation=>animation.playState!=='running'));
      await form.locator('.dialog-body').evaluate(body=>{ body.scrollTop=0; });
      const dialogFit = await page.locator('[data-sentryp-dialog]').evaluate(dialog=>({
        width:dialog.getBoundingClientRect().width, viewport:innerWidth,
        scroll:dialog.scrollWidth-dialog.clientWidth,
        footBottom:dialog.querySelector('.dialog-foot').getBoundingClientRect().bottom,
        bottom:dialog.getBoundingClientRect().bottom,
        radius:getComputedStyle(dialog).borderTopLeftRadius,
      }));
      assert.ok(dialogFit.width<=dialogFit.viewport&&dialogFit.scroll<=1&&dialogFit.footBottom<=dialogFit.bottom+1,`Trip editor did not fit: ${JSON.stringify(dialogFit)}`);
      assert.notEqual(dialogFit.radius,'0px','The trip editor is not using the shared popup frame.');
      await page.screenshot({path:resolve(saveDir,`tracker-editor-${role}-${width}.png`)});
      await contacts.first().screenshot({path:resolve(saveDir,`tracker-contact-${role}-${width}.png`)});
      await page.evaluate(()=>document.querySelector('[data-sentryp-root]').dispatchEvent(new CustomEvent('erc:live-update')));
      await page.waitForTimeout(50);
      assert.equal(await form.locator('[name="notes"]').inputValue(),'A local test draft');
      await page.evaluate(()=>{window.__fail=true;});
      await form.locator('[data-sentryp-save]').click();
      await form.locator('[data-sentryp-error]').waitFor({state:'visible'});
      assert.equal(await form.locator('[name="notes"]').inputValue(),'A local test draft','A failed save discarded the draft.');
      assert.equal(await contactField(0, 'to_time').inputValue(), '08:00', 'A failed save discarded the contact draft.');
      assert.equal(await page.locator('[data-sentryp-dialog]').getAttribute('open'),'');
      await page.evaluate(() => { window.__holdNextOverview = true; });
      await form.locator('[data-sentryp-save]').click();
      await page.locator('[data-sentryp-dialog]').waitFor({state:'hidden'});
      await page.waitForFunction(() => typeof window.__releaseOverview === 'function');
      await page.waitForFunction(()=>document.querySelectorAll('[data-sentryp-entry]').length===59, null, {timeout:3000});
      assert.deepEqual(await renderedIds(),expectedOrder(await page.evaluate(()=>window.__tracker.entries)),'Saving a trip did not preserve newest-first order.');
      const saved = await page.evaluate(()=>window.__tracker.entries.at(-1));
      assert.equal(saved.school_name,'<Example & Test>');
      assert.equal(saved.start_time,'');
      assert.equal(saved.staff_count,'0');
      assert.equal(saved.boys_count, '0');
      assert.equal(saved.girls_count, '12');
      assert.deepEqual(saved.contacts, [
        {title:'Duty desk',name:'<Night & Desk>',phone:'+44 20 7946 0123',email:'night@example.test',out_of_hours:true,all_day:false,from_time:'18:00',to_time:'08:00'},
        {title:'',name:'Control room',phone:'',email:'',out_of_hours:true,all_day:true},
      ], 'The trip save must include the contact list and exclude hidden hours.');
      assert.equal(await row(saved.id).locator('strong').textContent(),'<Example & Test>');
      assert.equal(await row(saved.id).locator('example').count(),0,'Unescaped party name became HTML.');
      await row(saved.id).locator(':scope > summary').click();
      const contactDetails = row(saved.id).locator('.sentryp-contact-details');
      await contactDetails.getByText('18:00–08:00', {exact:true}).waitFor();
      assert.equal(await contactDetails.getByText('All Day', {exact:true}).count(), 1);
      assert.equal(await contactDetails.getByText('Duty desk · <Night & Desk>', {exact:true}).count(), 1);
      assert.equal(await row(saved.id).locator('dt').getByText('Boys', {exact:true}).count(), 1);
      assert.equal(await row(saved.id).locator('dt').getByText('Girls', {exact:true}).count(), 1);
      await row(saved.id).locator('[data-sentryp-edit]').click();
      await page.locator('[data-sentryp-dialog]').waitFor({state:'visible',timeout:3000});
      assert.equal(await boys.inputValue(), '0');
      assert.equal(await girls.inputValue(), '12');
      assert.equal(await contactField(0, 'email').inputValue(), 'night@example.test');
      assert.equal(await contactField(1, 'all_day').isChecked(), true);
      const school = form.locator('[name="school_name"]');
      await school.click({timeout:2500});
      assert.equal(await school.evaluate(field => field === document.activeElement), true, 'The reopened popup must let the user focus an input by clicking it.');
      await page.evaluate(() => {
        window.__tracker.entries[0].country = 'Browser test country';
        document.querySelector('[data-sentryp-root]').dispatchEvent(new CustomEvent('erc:live-update'));
      });
      await page.evaluate(() => { window.__releaseOverview(); delete window.__releaseOverview; });
      await page.waitForFunction(() => document.querySelector('[data-sentryp-list]').textContent.includes('Browser test country'));
      assert.equal(await school.evaluate(field => field === document.activeElement), true, 'Refreshing the register must not take focus from the editor.');
      const newCountry = form.locator('#sentryp-country-options option[value="Browser test country"]');
      assert.equal(await newCountry.count(), 0, 'A live register update must leave the open form’s suggestions alone.');
      await page.keyboard.press('End');
      await page.keyboard.type(' trip');
      assert.equal(await school.inputValue(), '<Example & Test> trip');
      await teamSummary.click();
      await boys.fill('5');
      await contactField(1, 'out_of_hours').uncheck();
      await form.locator('[name="notes"]').fill('Updated');
      await page.evaluate(() => { window.__holdNextOverview = true; });
      await form.locator('[data-sentryp-save]').click();
      await page.locator('[data-sentryp-dialog]').waitFor({state:'hidden'});
      await page.waitForFunction(() => typeof window.__releaseOverview === 'function');
      await row(saved.id).locator('[data-sentryp-edit]').click();
      await page.locator('[data-sentryp-dialog]').waitFor({state:'visible',timeout:3000});
      assert.equal(await form.locator('[name="notes"]').inputValue(),'Updated','Reopening a trip during refresh must show the saved details.');
      assert.equal(await boys.inputValue(), '5');
      assert.equal(await girls.inputValue(), '12');
      assert.equal(await contactField(1, 'out_of_hours').isChecked(), false);
      assert.equal(await contactField(0, 'from_time').inputValue(), '18:00');
      assert.equal(await school.inputValue(), '<Example & Test> trip');
      assert.equal(await newCountry.count(), 1, 'The latest country suggestions should be available next time the editor opens.');
      assert.equal(await form.locator('[data-sentryp-save]').isEnabled(),true,'A background refresh must leave the reopened editor usable.');
      const notes = form.locator('[name="notes"]');
      await notes.click({timeout:2500});
      assert.equal(await notes.evaluate(field => field === document.activeElement), true);
      await page.keyboard.press('End');
      await page.keyboard.type(' again');
      assert.equal(await notes.inputValue(), 'Updated again', 'Typing in the reopened popup must work while the register request is pending.');
      await form.locator('[data-sentryp-save]').click();
      await page.locator('[data-sentryp-dialog]').waitFor({state:'hidden'});
      assert.deepEqual(await page.evaluate(id => window.__calls
        .filter(call => call.path === `/api/sentryp-tracker/${id}` && call.method === 'POST')
        .map(call => call.body.version), saved.id), [1,2], 'Successive edits must save against the latest version.');
      await page.evaluate(() => { window.__releaseOverview(); delete window.__releaseOverview; });
      await row(saved.id).locator('.sentryp-detail-notes').filter({hasText:'Updated again'}).waitFor({state:'visible',timeout:3000});
      await row(saved.id).locator('[data-sentryp-finish]').click();
      await page.waitForFunction(id=>document.querySelector(`[data-sentryp-entry="${id}"] [data-sentryp-finish]`)?.getAttribute('aria-pressed')==='true',saved.id);
      await row(saved.id).locator('[data-sentryp-finish]').click();
      await page.waitForFunction(id=>document.querySelector(`[data-sentryp-entry="${id}"] [data-sentryp-finish]`)?.getAttribute('aria-pressed')==='false',saved.id);
      await row(saved.id).locator('[data-sentryp-archive]').click();
      await page.locator('[data-confirm-button]').click();
      await row(saved.id).waitFor({state:'detached'});
      await page.locator('[data-sentryp-archive-filter]').selectOption('archived');
      await row(saved.id).waitFor({state:'visible'});
      await row(saved.id).locator(':scope > summary').click();
      if (role==='admin') {
        await row(saved.id).locator('[data-sentryp-restore]').click();
        await row(saved.id).waitFor({state:'detached'});
      } else assert.equal(await row(saved.id).locator('[data-sentryp-restore]').count(),0);
      await page.locator('[data-sentryp-archive-filter]').selectOption('active');
      await page.waitForFunction(()=>document.querySelector('[data-sentryp-archive-filter]').value==='active'&&!document.querySelector('[data-sentryp-list]').hasAttribute('aria-busy'));
      await page.locator('[data-sentryp-codes]').click();
      if (role==='admin') {
        const newCode = page.locator('[data-sentryp-code-new]');
        const stableCode = page.locator('[data-sentryp-code="TBC"] [name="description"]');
        await stableCode.fill('Keep this unsaved abbreviation draft');
        await page.evaluate(()=>{window.__stableCode=document.querySelector('[data-sentryp-code="TBC"]');});
        await newCode.locator('[name="code"]').fill('DEMO');
        await newCode.locator('[name="description"]').fill('Local test code');
        await newCode.locator('button').click();
        await page.locator('[data-sentryp-code="DEMO"]').waitFor({state:'visible'});
        assert.equal(await stableCode.inputValue(),'Keep this unsaved abbreviation draft');
        assert.equal(await page.evaluate(()=>window.__stableCode===document.querySelector('[data-sentryp-code="TBC"]')),true,'Adding an abbreviation replaced another code’s form.');
        await page.locator('[data-sentryp-code="DEMO"] [name="description"]').fill('Updated test code');
        await page.locator('[data-sentryp-code="DEMO"] button[type="submit"]').click();
        await page.waitForFunction(()=>window.__tracker.all.codes.some(code=>code.code==='DEMO'&&code.description==='Updated test code'));
        await page.locator('[data-sentryp-code="DEMO"] [data-sentryp-code-remove]').click();
        await page.locator('[data-confirm-button]').click();
        await page.locator('[data-sentryp-code="DEMO"]').waitFor({state:'detached'});
      } else assert.equal(await page.locator('[data-sentryp-code-list] form').count(),0);
      await page.locator('[data-sentryp-codes-dialog] [data-dialog-close]').first().click();
    }
    // Older month responses must not overwrite the most recently selected month.
    await page.evaluate(()=>{window.__delays['2026-09']=180;});
    await page.locator('[data-sentryp-month]').fill('2026-09');
    await page.locator('[data-sentryp-month]').dispatchEvent('change');
    await page.locator('[data-sentryp-month]').fill('2026-10');
    await page.locator('[data-sentryp-month]').dispatchEvent('change');
    await page.waitForTimeout(250);
    assert.equal(await page.locator('[data-sentryp-month]').inputValue(),'2026-10');
    assert.ok((await page.locator('[data-sentryp-count]').textContent()).includes('15 of 15')||(await page.locator('[data-sentryp-count]').textContent()).includes('16 of 16'));
    await page.evaluate(id => {
      const entry = window.__tracker.entries.find(row => row.id === id);
      entry.tracking_url = null;
      entry.version++;
      document.querySelector('[data-sentryp-root]').dispatchEvent(new CustomEvent('erc:live-update'));
    }, firstId);
    await tracking(firstId).getByText('No Tracking Link').waitFor();
    assert.equal(await tracking(firstId).locator('time').getAttribute('datetime'), null, 'A removed link must clear its old position time.');
    const overflow = await page.evaluate(width=>({body:document.documentElement.scrollWidth-width,root:document.querySelector('[data-sentryp-root]').getBoundingClientRect().right-width}),width);
    assert.ok(overflow.body<=1&&overflow.root<=1,`${role} ${width}px layout overflows: ${JSON.stringify(overflow)}`);
    if (reducedMotion==='reduce') assert.equal(await page.evaluate(()=>document.getAnimations()
      .filter(animation=>animation.effect?.getComputedTiming().activeDuration > 1
        && !animation.effect?.target?.closest('[data-toast-stack]')).length),0);
    assert.deepEqual(errors,[],`${role} browser errors`);
    await page.screenshot({path:resolve(saveDir,`tracker-${role}-${width}.png`),fullPage:true});
    await page.close();
    console.log(`SenTryp browser: ${role}, ${width}px, ${reducedMotion}: compact list, filters, expansions, safe links, roles, live stability, forms, trip contacts and mutations passed.`);
  }
} finally { await browser.close(); }
