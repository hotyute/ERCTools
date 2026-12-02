import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { createRequire } from 'node:module';
import { dirname,resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import fs from 'node:fs/promises';
const { chromium } = createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const output=resolve(root,'runtime/sentryp-trip-data-countries-20261106'); await fs.mkdir(output,{recursive:true});
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try {
  for(const [role,width] of [['admin',1440],['admin',1024],['writer',390],['reader',320],['observer',390]]) {
    const fixture=mode=>execFileSync('D:/Tools/php-8.5.11/php.exe',[resolve(root,'tests/trip-data-fixture.php')],{encoding:'utf8',maxBuffer:16e6,env:{...process.env,TRIP_DATA_FIXTURE:mode,TRIP_DATA_ROLE:role}});
    const state=JSON.parse(fixture('json')),markup=fixture('html');
    const page=await browser.newPage({viewport:{width,height:1000},reducedMotion:width<500?'reduce':'no-preference'});
    const errors=[]; page.on('pageerror',error=>errors.push(error.message));
    await page.route('https://erc.test/**',route=>{
      const asset = new URL(route.request().url()).pathname;
      if (asset === '/assets/sentryp-logo.png') return route.fulfill({contentType:'image/png',path:resolve(root,'public/assets/sentryp-logo.png')});
      if (asset === '/assets/hub-icons.svg') return route.fulfill({contentType:'image/svg+xml',path:resolve(root,'public/assets/hub-icons.svg')});
      return route.fulfill({contentType:'text/html',body:`<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><body data-notifications-live="0" data-session-idle-minutes="0">${markup}<div data-toast-stack></div></body></html>`});
    });
    await page.goto('https://erc.test/tools/sentryp/trip-data');
    for(const asset of ['app.css','sentryp-tracker.css','sentryp-trip-data.css']) await page.addStyleTag({path:resolve(root,'public/assets',asset)});
    await page.addScriptTag({path:resolve(root,'public/assets/app.js')});
    await page.evaluate(({state})=>{
      window.__state=state; window.__calls=[]; window.__fail=false;
      window.ERCHub={...window.ERCHub,toast:()=>{},api:async(path,options={})=>{
        window.__calls.push({path,...options});
        const url=new URL(path,location.origin),segments=url.pathname.split('/'),id=Number(segments[3]);
        if(options.method==='POST') {
          if(window.__fail) {window.__fail=false;throw new Error('This entry has changed. Your draft remains here.');}
          let record=state.details.find(record=>record.entry.id===id);
          if(segments[4]) {record.entry.deleted_at=segments[4]==='archive'?'2026-11-06 12:00:00':null;record.entry.version++;}
          else if(record) record.entry={...record.entry,...options.body,version:record.entry.version+1};
          else {record={entry:{id:1000,version:1,deleted_at:null,warnings:[],...options.body},history:[],can_write:true,can_manage:state.data.can_manage};state.details.push(record);}
          return {ok:true,entry:structuredClone(record.entry)};
        }
        if(id) return structuredClone(state.details.find(record=>record.entry.id===id));
        const entries=state.details.map(record=>record.entry).filter(entry=>!!entry.deleted_at===(url.searchParams.get('deleted')==='1'));
        const counts=Object.fromEntries(Object.keys(state.data.categories).map(key=>[key,entries.filter(entry=>entry.category===key).length]));
        return {ok:true,data:{...state.data,entries:structuredClone(entries),counts,total:entries.length,countries:[...new Set(entries.map(entry=>entry.country).filter(Boolean))].sort(),deleted:url.searchParams.get('deleted')==='1'}};
      }};
    },{state});
    await page.addScriptTag({path:resolve(root,'public/assets/sentryp-trip-data.js')});
    await page.waitForFunction(()=>document.querySelectorAll('[data-trip-country-group]').length>0);
    const expectedCountries=[...state.data.countries,''];
    assert.deepEqual(await page.locator('[data-trip-country-group]').evaluateAll(nodes=>nodes.map(node=>node.dataset.tripCountryGroup)),expectedCountries,'Every country must have an alphabetical group, with unassigned entries last.');
    assert.equal(await page.locator('.trip-data-country > summary[aria-expanded="true"]').count(),1,'The first country opens by default.');
    const groupCounts=await page.locator('[data-trip-country-group]').evaluateAll(nodes=>nodes.map(node=>({country:node.dataset.tripCountryGroup,count:parseInt(node.querySelector('summary small').textContent,10)})));
    for(const group of groupCounts) assert.equal(group.count,state.data.entries.filter(entry=>(entry.country||'')===group.country).length,'Country counts must include all records, including those behind Show More.');
    assert.equal(groupCounts.reduce((sum,group)=>sum+group.count,0),653,'Country grouping cannot lose entries.');
    await page.locator('[data-trip-collapse]').click();
    assert.equal(await page.locator('.trip-data-country > summary[aria-expanded="true"]').count(),0);
    await page.evaluate(()=>Promise.all(document.getAnimations().map(animation=>animation.finished.catch(()=>{}))));
    await page.screenshot({path:resolve(output,`countries-${role}-${width}.png`),fullPage:false});
    await page.locator('.trip-data-country > summary').first().press('Enter');
    assert.equal(await page.locator('.trip-data-country > summary[aria-expanded="true"]').count(),1,'Country headers must work from the keyboard.');
    assert.equal(await page.locator('[data-trip-new]').count(),['admin','writer'].includes(role)?1:0);
    assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Page must fit viewport.');
    assert(await page.locator('.trip-data-sections').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Sections must wrap.');
    const coaches = page.locator('[data-trip-section="coaches"]');
    const coachIcon = coaches.locator('[data-hub-icon="custom-coach"]');
    const iconColor = icon => icon.evaluate(element => getComputedStyle(element).color);
    await page.waitForFunction(() => document.querySelector('[data-trip-section="coaches"] svg[data-hub-icon="custom-coach"]')?.getBBox().width > 0);
    const idleColor = await iconColor(coachIcon);
    await coaches.click();
    assert.equal(await coaches.getAttribute('aria-pressed'), 'true');
    assert(await page.locator('[data-trip-card]').count()>0);
    const selectedColor = await iconColor(coachIcon);
    assert.notEqual(selectedColor, idleColor);
    const travel = page.locator('[data-trip-section="travel"]');
    await travel.click();
    assert.equal(selectedColor, await iconColor(travel.locator('span[aria-hidden="true"]')));
    assert.equal(await iconColor(coachIcon), idleColor);
    await page.locator('[data-trip-type]').selectOption('Airlines');
    assert(await page.locator('[data-trip-card]').count()>0);
    assert(await page.locator('.trip-data-card-top').first().textContent().then(text=>text.includes('Airlines')));
    await page.locator('[data-trip-reset]').click();
    await page.locator('[data-trip-search]').fill('123456_NO_MATCH');
    assert.equal(await page.locator('[data-trip-card]').count(),0);
    await page.locator('[data-trip-search]').fill('');
    await page.locator('[data-trip-country]').selectOption('France');
    assert.equal(await page.locator('[data-trip-country-group]').count(),1);
    assert.equal(await page.locator('[data-trip-country-group]').getAttribute('data-trip-country-group'),'France');
    assert.equal(await page.locator('[data-trip-card]').count(),24);
    await page.locator('[data-trip-more]').click();
    assert.equal(await page.locator('[data-trip-card]').count(),48,'Show More extends the same country instead of splitting it across pages.');
    assert.equal(new Set(await page.locator('[data-trip-card]').evaluateAll(nodes=>nodes.map(node=>node.dataset.tripCard))).size,48,'Show More cannot duplicate records.');
    assert(await page.locator('.trip-data-card-top').allTextContents().then(items=>items.every(text=>text.includes('France'))));
    await page.locator('[data-trip-reset]').click();
    await page.evaluate(()=>Promise.all(document.getAnimations().map(animation=>animation.finished.catch(()=>{}))));
    await page.screenshot({path:resolve(output,`${role}-${width}.png`),fullPage:false});
    await page.locator('[data-trip-section="venues"]').click();
    await page.locator('[data-trip-open]').first().click();
    await page.locator('[data-trip-detail]').waitFor({state:'visible'});
    assert.equal(await page.locator('.trip-data-warnings').count(),1);
    assert.equal(await page.locator('.trip-data-history').getAttribute('open'),null);
    await page.locator('.trip-data-history > summary').click();
    assert(await page.locator('.trip-data-history').evaluate(node=>node.open));
    assert(await page.locator('[data-trip-detail]').evaluate(node=>node.scrollWidth<=node.clientWidth+1),'Detail dialog must fit.');
    if(role==='admin' && width===1440) await page.locator('[data-trip-detail]').screenshot({path:resolve(output,'venue-detail.png')});
    await page.locator('[data-trip-detail] [data-dialog-close]').last().click();
    if(['admin','writer'].includes(role)) {
      await page.locator('[data-trip-new]').click();
      await page.locator('[data-trip-form] [name=label]').fill('Example <unsafe> Name');
      await page.locator('[data-trip-form] [name=details]').fill('A useful test contact');
      await page.evaluate(()=>window.__fail=true);
      await page.locator('[data-trip-save]').click();
      await page.locator('[data-trip-error]').waitFor({state:'visible'});
      assert.equal(await page.locator('[data-trip-form] [name=label]').inputValue(),'Example <unsafe> Name');
      assert(await page.locator('[data-trip-editor]').evaluate(node=>node.open),'Save conflict retains draft.');
      // Incoming revisions must wait for the open editor.
      await page.evaluate(()=>document.querySelector('[data-trip-data-root]').dispatchEvent(new CustomEvent('erc:live-update')));
      assert(await page.locator('[data-trip-editor]').evaluate(node=>node.open));
      await page.locator('[data-trip-save]').click();
      await page.waitForFunction(()=>!document.querySelector('[data-trip-editor]').open);
      await page.locator('[data-trip-reset]').click();
      await page.locator('[data-trip-search]').fill('Example <unsafe> Name');
      await page.waitForFunction(()=>document.querySelectorAll('[data-trip-card]').length===1);
      assert.equal(await page.locator('unsafe').count(),0,'Contact text is never interpreted as markup.');
      await page.locator('[data-trip-open]').first().click();
      await page.locator('[data-trip-detail]').waitFor({state:'visible'});
      assert.equal(await page.locator('[data-trip-operation]').count(),role==='admin'?1:0);
      if(role==='admin') {
        await page.locator('[data-trip-operation]').click();
        await page.locator('[data-confirm-dialog]').waitFor({state:'visible'});
        await page.locator('[data-confirm-dialog] button').filter({hasText:'Delete Entry'}).click();
        await page.waitForFunction(()=>!document.querySelector('[data-trip-detail]').open);
        await page.locator('[data-trip-deleted]').selectOption('1');
        await page.waitForFunction(()=>document.querySelector('[data-trip-count]').textContent.includes('deleted'));
        await page.locator('[data-trip-open]').first().click();
        await page.locator('[data-trip-operation]').filter({hasText:'Restore Entry'}).click();
        await page.waitForFunction(()=>!document.querySelector('[data-trip-detail]').open);
      }
    } else {
      await page.locator('[data-trip-search]').fill('Airport');
      assert(!(await page.evaluate(()=>window.__calls)).some(call=>call.method==='POST'),'Read access must never mutate.');
    }
    assert.deepEqual(errors,[]);
    await page.close();
    console.log(`Trip Data ${role} ${width}px passed.`);
  }
} finally {await browser.close();}
