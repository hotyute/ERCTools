import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if(!process.env.ERC_UI_LIVE_USER||!process.env.ERC_UI_LIVE_PASSWORD)throw new Error('Supply sign-in details through environment variables.');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context=await browser.newContext({viewport:{width:390,height:844},reducedMotion:'reduce',hasTouch:true});
const page=await context.newPage(),errors=[],writes=[];
page.on('pageerror',error=>errors.push(error.message));
await context.route('**/api/**',route=>{
  if(!['GET','HEAD'].includes(route.request().method())&&new URL(route.request().url()).pathname!=='/api/session/activity'){
    writes.push(new URL(route.request().url()).pathname);return route.abort();
  }
  return route.continue();
});
try{
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_UI_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_UI_LIVE_PASSWORD);
  await page.locator('.login-submit').click();await page.waitForURL(url=>!url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/leave');
  await page.locator('[data-leave-request] .leave-rota-preview').first().waitFor();
  for(const width of [390,375,320,768,1280]){
    await page.setViewportSize({width,height:844});await page.waitForTimeout(200);
    const layout=await page.locator('[data-leave-request]').evaluateAll(rows=>rows.map(row=>{
      const outer=row.getBoundingClientRect(),copy=row.querySelector(':scope > div'),status=row.querySelector(':scope > .leave-status').getBoundingClientRect(),balance=row.querySelector('.leave-request-balance').getBoundingClientRect();
      const preview=copy.querySelector('.leave-rota-preview'),track=copy.querySelector('.leave-rota-preview-track');
      return {contained:[copy.getBoundingClientRect(),status,balance].every(box=>box.left>=outer.left-1&&box.right<=outer.right+1),statusAbove:!preview||status.bottom<=preview.getBoundingClientRect().top,twoDaysFit:!track||track.children.length!==2||track.scrollWidth<=track.clientWidth+1};
    }));
    assert.ok(layout.length>0);
    assert.ok(layout.every(row=>row.contained&&row.twoDaysFit&&(width>1000||row.statusAbove)),`${width}: live request layout is clipped or squeezed.`);
  }
  assert.deepEqual(errors,[]);assert.deepEqual(writes,[]);
  console.log('Live leave history checks passed at 320, 375, 390, 768 and 1280px with saved site settings: contained balances/statuses and complete two-day previews. Read-only; no bookings or balances changed.');
}finally{await context.close();await browser.close();}
