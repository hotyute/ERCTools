import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if(!process.env.ERC_UI_LIVE_USER||!process.env.ERC_UI_LIVE_PASSWORD)throw new Error('Supply sign-in details through disposable environment variables.');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
  const context=await browser.newContext({viewport:{width:1440,height:950},reducedMotion:'reduce'}),page=await context.newPage(),errors=[],writes=[];
  page.on('pageerror',error=>errors.push(error.message));
  await context.route('**/api/**',route=>{
    const request=route.request(),path=new URL(request.url()).pathname;
    if(!['GET','HEAD'].includes(request.method())&&path!=='/api/session/activity'){writes.push(path);return route.abort();}
    return route.continue();
  });
  await page.goto('https://erchub.co.uk/login');await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click();await page.waitForURL(url=>url.pathname!=='/login');
  for(const width of [1440,390]){
    await page.setViewportSize({width,height:950});await page.goto('https://erchub.co.uk/rota?month=2026-12');
    await page.locator('[data-rota-card][aria-busy="false"]').waitFor();
    // Select a full month explicitly: narrow screens otherwise start on Week.
    await page.locator('[data-rota-view="month"]').click();
    await page.locator('[data-rota-more]').click();
    const monthInput=page.locator('[data-more-menu] input[type="month"]');
    await monthInput.fill('2026-12');await monthInput.dispatchEvent('change');
    await page.waitForFunction(()=>document.querySelector('[data-month-label]')?.textContent==='December 2026'&&document.querySelector('[data-rota-card]')?.getAttribute('aria-busy')==='false');
    await page.locator('.shift-cell.bank-holiday .cell-shift:visible').first().waitFor();
    await page.waitForFunction(()=>[...document.querySelectorAll('.shift-cell.bank-holiday .cell-shift')].every(node=>node.dataset.siteSizeReady==='1'));
    const styles=await page.evaluate(()=>{
      const typography=node=>{const style=getComputedStyle(node);return {key:node.dataset.siteSizeKey,weight:style.fontWeight,font:style.fontFamily,spacing:style.letterSpacing,fontStyle:style.fontStyle};};
      const visible=selector=>[...document.querySelectorAll(selector)].filter(node=>node.getClientRects().length);
      const normal=visible('.shift-cell:not(.bank-holiday) .cell-shift')[0];
      return {normal:typography(normal),holiday:visible('.shift-cell.bank-holiday .cell-shift').map(typography)};
    });
    assert.ok(styles.holiday.length>0);
    for(const holiday of styles.holiday)assert.deepEqual(holiday,styles.normal,`${width}: live Bank Holiday shift typography differs`);
    const cell=page.locator('.shift-cell.bank-holiday .cell-shift:visible').first().locator('../..');await cell.scrollIntoViewIfNeeded();await cell.screenshot({path:resolve(root,`tmp/rota-bank-holiday-live-${width}.png`)});
  }
  assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);
  console.log('Live Bank Holiday shift lettering matches normal shifts on desktop and mobile. Read-only check; no shifts or saved formatting changed.');
  await context.close();
}finally{await browser.close();}
