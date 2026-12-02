import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=resolve(dirname(fileURLToPath(import.meta.url)),'..');
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
if(!process.env.ERC_DEV_LIVE_USER||!process.env.ERC_DEV_LIVE_PASSWORD)throw new Error('Supply live sign-in details using environment variables.');
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const context=await browser.newContext({viewport:{width:1440,height:1000},reducedMotion:'reduce'});
const page=await context.newPage();
const errors=[],blocked=[];
page.on('pageerror',error=>errors.push(error.message));
await context.route('**/api/development-tracker**',route=>{
  if(route.request().method()!=='GET'){blocked.push(route.request().method());return route.abort();}
  return route.continue();
});
try {
  await page.goto('https://erchub.co.uk/login');
  await page.locator('[name=username]').fill(process.env.ERC_DEV_LIVE_USER);
  await page.locator('[name=password]').fill(process.env.ERC_DEV_LIVE_PASSWORD);
  await page.locator('.login-submit').click();
  await page.waitForURL(url=>!url.pathname.endsWith('/login'));
  await page.goto('https://erchub.co.uk/tools/development-tracker');
  await page.locator('[data-development-tracker]').waitFor();
  assert.equal(await page.locator('[data-site-nav-id=development-tracker]').count(),1,'The live menu link is missing.');
  const overview=await context.request.get('https://erchub.co.uk/api/development-tracker');
  assert.equal(overview.status(),200);
  const data=(await overview.json()).data;
  assert.ok(data.can_manage&&data.can_submit,'The signed-in Administrator does not have tracker powers.');
  assert.ok(Array.isArray(data.entries)&&data.managers.length>0,'The live API did not return the tracker queue and assignees.');
  await page.waitForFunction(()=>document.querySelector('[data-live-status]')?.classList.contains('connected'));
  if(data.entries.length) {
    await page.locator(`[data-dev-open="${data.entries[0].id}"]`).click();
    await page.locator('[data-dev-detail-title]').waitFor();
    assert.equal(await page.locator('[data-dev-history]').evaluate(node=>node.open),false,'Live request history must start collapsed.');
  }
  for(const width of [1440,390,320]) {
    await page.setViewportSize({width,height:1000});
    await page.waitForTimeout(500);
    if(!await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)) {
      await page.screenshot({path:join(root,'tmp',`development-tracker-live-overflow-${width}.png`),fullPage:true});
      console.log(await page.evaluate(()=>[...document.querySelectorAll('body *')].filter(node=>{const r=node.getBoundingClientRect();return r.width&&r.right>innerWidth+1&&getComputedStyle(node).position!=='fixed';}).slice(0,15).map(node=>({tag:node.tagName,class:node.className,left:node.getBoundingClientRect().left,right:node.getBoundingClientRect().right}))));
    }
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),`${width}: live page overflows.`);
    if(data.entries.length) {
      const history=page.locator('[data-dev-history]');
      await history.locator(':scope > summary').click();
      assert.equal(await page.locator('[data-dev-activity]').isVisible(),true,`${width}: live history did not expand.`);
      assert.equal(await page.locator('[data-dev-comment-form]').isVisible(),true,'The comment form must stay accessible.');
      assert.match(await page.locator('[data-dev-history-count]').textContent(),/^\d+\+? Entr/);
      assert.equal(await history.evaluate(node=>node.scrollWidth<=node.clientWidth+1),true,`${width}: live history overflows.`);
      await history.locator(':scope > summary').click();
      assert.equal(await page.locator('[data-dev-activity]').isVisible(),false,`${width}: live history did not collapse.`);
    }
    await page.locator('[data-dev-new]').click();
    assert.ok(await page.locator('[data-dev-editor] .dialog-foot [data-dev-close]').isVisible(),`${width}: Cancel is hidden in the live editor.`);
    assert.ok(await page.locator('[data-dev-editor]').evaluate(node=>{const r=node.getBoundingClientRect();return r.left>=0&&r.right<=innerWidth&&r.top>=0&&r.bottom<=innerHeight;}),`${width}: live editor escapes viewport.`);
    await page.screenshot({path:join(root,'tmp',`development-tracker-live-editor-${width}.png`),fullPage:true});
    await page.locator('[data-dev-close]').first().click();
    await page.locator('[data-dev-editor]').waitFor({state:'hidden'});
  }
  assert.deepEqual(blocked,[],'A read-only smoke check attempted a tracker write.');
  assert.deepEqual(errors,[]);
  console.log(`Live signed-in checks passed: Administrator powers, Tools menu, queue API, connected updates, ${data.entries.length ? 'collapsible request history, ' : ''}viewport and editor controls at 1440/390/320px. No requests or comments created.`);
} finally {await context.close();await browser.close();}
