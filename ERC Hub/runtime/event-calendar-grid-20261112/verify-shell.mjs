import assert from 'node:assert/strict';
import {spawn,execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {mkdtemp,rm,rmdir} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root="C:/Users/hotyu/source/repos/ERC Tools/ERC Hub";
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const folder=await mkdtemp(join(tmpdir(),'erc-event-calendar-'));
const database=join(folder,'events.sqlite');
const php='D:/Tools/php-8.5.11/php.exe';
execFileSync(php,[join(root,'tests/event-calendar-fixture.php')],{env:{...process.env,ERC_EVENT_TEST_DB:database,ERC_EVENT_BROWSER_FIXTURE:'1',ERC_EVENT_FIXTURE_JSON:'1'}});
const port=18937,url=`http://127.0.0.1:${port}`;
const server=spawn(php,['-S',`127.0.0.1:${port}`,'-t','public','tests/event-calendar-router.php'],{cwd:root,env:{...process.env,ERC_EVENT_TEST_DB:database},stdio:'pipe',windowsHide:true});
let serverOutput='';server.stderr.on('data',chunk=>serverOutput+=chunk);
const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
const errors=[];
try {
  for (let attempt=0;attempt<30;attempt++) {
    try { if ((await fetch(url+'/api/event-calendar')).ok) break; } catch {}
    await new Promise(resolve=>setTimeout(resolve,100));
  }
  for (const baseline of [true,false]) {
    const context = await browser.newContext({viewport:{width:320,height:900}, reducedMotion:'reduce', extraHTTPHeaders:{'X-Test-User':'1'}});
    const page=await context.newPage();
    if (baseline) await page.route('**/assets/event-calendar.*',route=>route.fulfill({path:join(root,'runtime/event-calendar-grid-20261112/base/public/assets',new URL(route.request().url()).pathname.split('/').at(-1))}));
    await page.goto(url+'/tools/event-calendar?date=2026-10-22');
    await page.locator('.event-month-grid').waitFor();
    console.log({baseline,...await page.evaluate(()=>({
      innerWidth,
      content:document.documentElement.scrollWidth,
      regions:['[data-event-calendar]','.event-calendar-panel','.topbar','.topbar-actions','.sidebar','.main-nav'].map(selector=>{
        const region=document.querySelector(selector), rect=region.getBoundingClientRect();
        return {selector, width:rect.width, right:rect.right, scrollWidth:region.scrollWidth,clientWidth:region.clientWidth};
      })
    }))});
    await context.close();
  }
} finally {
  await browser.close();
  await new Promise(resolve=>{server.once('exit',resolve);server.kill();});
  await rm(database,{force:true});
  await rmdir(folder);
}