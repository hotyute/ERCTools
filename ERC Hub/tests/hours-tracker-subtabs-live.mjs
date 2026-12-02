import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if(!process.env.ERC_UI_LIVE_USER||!process.env.ERC_UI_LIVE_PASSWORD)throw new Error('Supply sign-in details through disposable environment variables.');
const duration=minutes=>`${Math.floor(minutes/60)}h${minutes%60?' '+minutes%60+'m':''}`;
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
  const context=await browser.newContext({viewport:{width:1440,height:950},reducedMotion:'reduce'}),page=await context.newPage(),errors=[],writes=[];
  page.on('pageerror',error=>errors.push(error.message));
  await context.route('**/api/**',route=>{const request=route.request(),path=new URL(request.url()).pathname;if(!['GET','HEAD'].includes(request.method())&&path!=='/api/session/activity'){writes.push(path);return route.abort();}return route.continue();});
  await page.goto('https://erchub.co.uk/login');await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click();await page.waitForURL(url=>url.pathname!=='/login');
  await page.goto('https://erchub.co.uk/leave');await page.locator('button[data-open-hours-tracker]').click();
  const dialog=page.locator('[data-hours-dialog]');await page.waitForFunction(()=>document.querySelector('[data-hours-loading]').hidden);
  const data=await page.evaluate(async()=>(await window.ERCHub.api('/api/leave/hours')).data);
  for(const width of [1440,390,320]){
    await page.setViewportSize({width,height:950});
    for(const scope of ['peers','company']){
      await dialog.locator(`[data-hours-mine-tab="${scope}"]`).click();
      const rows=data.balances.filter(item=>Boolean(item.company)===(scope==='company'));
      const total=direction=>duration(rows.reduce((sum,item)=>sum+(item.direction===direction?Number(item.minutes):0),0));
      assert.equal(await dialog.locator('[data-hours-owed-to-me]').textContent(),total('owed_to_me'));
      assert.equal(await dialog.locator('[data-hours-i-owe]').textContent(),total('i_owe'));
      const expected=data.entries.filter(item=>(item.debtor_user_id===null)===(scope==='company')).map(item=>Number(item.id)).sort((a,b)=>a-b);
      assert.deepEqual(await dialog.locator('[data-hours-entries] [data-hours-entry-id]').evaluateAll(nodes=>nodes.map(node=>Number(node.dataset.hoursEntryId)).sort((a,b)=>a-b)),expected);
      assert.equal(await dialog.locator('[data-hours-colleague-field]').isHidden(),scope==='company');
      assert.ok(await dialog.locator('[data-hours-panel="mine"]').evaluate(node=>node.scrollWidth<=node.clientWidth+1),`${width}: live My Hours overflow`);
      await dialog.locator('.hours-tracker-body').evaluate(node=>node.scrollTop=0);
      await dialog.screenshot({path:resolve(root,`tmp/hours-${scope}-live-${width}.png`),animations:'disabled'});
    }
    await dialog.locator('[data-hours-tab="all"]').click();await dialog.locator('[data-hours-tab="mine"]').click();
    assert.equal(await dialog.locator('[data-hours-mine-tab="company"]').getAttribute('aria-selected'),'true');
  }
  assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);
  console.log('Live Hours Tracker: Company and Peers totals/history match their stored relationships, entry forms stay scoped, selection survives main tabs, and 320–1440px layouts fit. No hours or balances changed.');
  await context.close();
}finally{await browser.close();}
