import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {dirname,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if(!process.env.ERC_SHIFT_SMOKE_USERNAME||!process.env.ERC_SHIFT_SMOKE_PASSWORD)throw new Error('Supply disposable sign-in environment variables.');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
try{
  const context=await browser.newContext({viewport:{width:1440,height:1000}}),errors=[],failures=[];
  // Preview is a read-only POST. Never create, approve or change live leave here.
  await context.route('**/api/**',route=>{
    const request=route.request(),path=new URL(request.url()).pathname;
    if(!['GET','HEAD'].includes(request.method())&&!['/api/session/activity','/api/leave/preview'].includes(path))return route.fulfill({status:403,contentType:'application/json',body:'{"ok":false,"error":"Live smoke test is read-only."}'});
    return route.continue();
  });
  const page=await context.newPage();page.on('pageerror',error=>errors.push(error.message));page.on('response',response=>{if(response.status()>=500)failures.push(new URL(response.url()).pathname);});
  await page.goto('https://erchub.co.uk/login',{waitUntil:'domcontentloaded'});
  await page.locator('[name=username]').fill(process.env.ERC_SHIFT_SMOKE_USERNAME);await page.locator('[name=password]').fill(process.env.ERC_SHIFT_SMOKE_PASSWORD);
  await Promise.all([page.waitForURL(url=>url.pathname!=='/login'),page.locator('.login-submit').click()]);
  for(const width of [1440,390,320]){
    await page.setViewportSize({width,height:1000});await page.goto('https://erchub.co.uk/admin?tab=shifts',{waitUntil:'domcontentloaded'});
    const panel=page.locator('[data-employee-shifts]');await panel.waitFor({state:'visible'});
    assert.equal(await page.locator('[data-admin-tab="powers"] + [data-admin-tab="shifts"]').count(),1);
    await panel.locator('[data-employee-shift-search]').fill(process.env.ERC_SHIFT_SMOKE_USERNAME);
    const row=panel.locator('[data-employee-shift-row]');assert.equal(await row.count(),1);assert.equal(await row.locator('select').inputValue(),'office');
    assert.equal(await row.locator('[data-employee-shift-save]').isVisible(),false);
    assert.ok(await panel.evaluate(el=>el.scrollWidth<=el.clientWidth+1),`${width}: live Shifts overflow`);
    await panel.screenshot({path:resolve(root,`tmp/employee-shifts-live-${width}.png`)});
  }
  await page.setViewportSize({width:390,height:900});await page.goto('https://erchub.co.uk/leave',{waitUntil:'domcontentloaded'});
  assert.match(await page.locator('.leave-employee-shift').textContent(),/Office.*9h.*Weekends Are Not Deducted/);
  await page.locator('[data-open-leave-request]').click();
  await page.locator('[data-period-start]').first().fill('2026-11-13');await page.locator('[data-period-end]').first().fill('2026-11-16');
  await page.locator('[data-leave-form] [type=submit]').click();
  const review=page.locator('[data-bank-holiday-dialog]');await review.waitFor({state:'visible'});
  assert.match(await review.locator('[data-bank-holiday-summary]').textContent(),/2 leave days/);
  assert.equal(await review.locator('.leave-shift-date.excluded').count(),2);
  assert.ok(await review.evaluate(el=>el.scrollWidth<=el.clientWidth+1),'Live leave review overflow');
  await review.screenshot({path:resolve(root,'tmp/leave-office-live.png')});
  await review.locator('[data-bank-holiday-cancel]').first().click();await page.locator('[data-leave-dialog] .dialog-close').click();
  assert.deepEqual(errors,[]);assert.deepEqual(failures,[]);
  console.log('Live Employee Shifts passed: Admin placement, Office assignment and controls at 1440/390/320px; Friday–Monday previews as two days with both weekends excluded. No leave request or staff assignment was changed by the browser test.');
  await context.close();
}finally{await browser.close();}
