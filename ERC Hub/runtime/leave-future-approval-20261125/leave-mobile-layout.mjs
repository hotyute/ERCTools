import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {createRequire} from 'node:module';
import {dirname,resolve,join} from 'node:path';
import {fileURLToPath} from 'node:url';
const root=fileURLToPath(new URL('../../', import.meta.url));
const {chromium}=createRequire(import.meta.url)('C:/Users/hotyu/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const markup=execFileSync('D:/Tools/php-8.5.11/php.exe',[join(root,'tests/leave-mobile-layout-fixture.php')],{encoding:'utf8'});
const browser=await chromium.launch({headless:true,executablePath:'C:/Users/hotyu/AppData/Local/ms-playwright/chromium_headless_shell-1228/chrome-headless-shell-win64/chrome-headless-shell.exe'});
try {
 for(const width of [1440,1024,1000,768,720,621,414,390,375,320]){
  const page=await browser.newPage({viewport:{width,height:900},reducedMotion:'reduce'});
  await page.setContent(markup);await page.addStyleTag({path:join(root,'public/assets/app.css')});
  await page.evaluate(()=>document.fonts.ready);
  for(const enlarged of [false,true]){
    if(enlarged)await page.addStyleTag({content:':root{--font-caption:16px;--font-ui:18px;--font-micro:14px;--font-body-small:17px}'});
    await page.waitForFunction(()=>document.getAnimations().every(animation=>animation.playState!=='running'||animation.effect?.getComputedTiming().iterations===Infinity));
    assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),`${width}, enlarged=${enlarged}: page overflow.`);
    for(const request of await page.locator('[data-leave-request]').all()){
      const bounds=await request.evaluate(row=>{
        const outer=row.getBoundingClientRect(),copy=row.querySelector(':scope > div'),preview=copy.querySelector('.leave-rota-preview').getBoundingClientRect();
        const status=row.querySelector(':scope > .leave-status').getBoundingClientRect(),balance=copy.querySelector('.leave-request-balance').getBoundingClientRect();
        return {contained:[preview,status,balance].every(r=>r.left>=outer.left-1&&r.right<=outer.right+1),fullWidth:Math.abs(preview.width-copy.getBoundingClientRect().width)<2,headerStatus:status.bottom<=preview.top,copyWidth:copy.getBoundingClientRect().width,rowWidth:outer.width};
      });
      assert.ok(bounds.contained,`${width}, enlarged=${enlarged}: content/badge/balance escapes the request.`);
      if(width<=1000){assert.ok(bounds.fullWidth&&bounds.headerStatus&&bounds.copyWidth>=bounds.rowWidth-40,`${width}: snapshot is still squeezed beside the status.`);}
    }
    // Two-day requests fit; longer requests scroll only within the shared strip.
    const short=page.locator('[data-leave-request="1"] .leave-rota-preview-track');
    assert.ok(await short.evaluate(node=>node.scrollWidth<=node.clientWidth+1),`${width}: a two-day snapshot still clips a card.`);
    const long=page.locator('[data-leave-request="5"] .leave-rota-preview-track');
    assert.ok(await long.evaluate(node=>node.scrollWidth>node.clientWidth),`${width}, enlarged=${enlarged}: long strip geometry ${JSON.stringify(await long.evaluate(node=>({width:node.clientWidth,scroll:node.scrollWidth,day:node.firstElementChild.getBoundingClientRect().width,days:node.children.length,flex:getComputedStyle(node.firstElementChild).flex,basis:getComputedStyle(node.firstElementChild).flexBasis,display:getComputedStyle(node).display,wrap:getComputedStyle(node).flexWrap,styleRules:document.styleSheets[0].cssRules.length})))}`);
    await long.focus();
    assert.ok(await long.evaluate(node=>{node.scrollLeft=120;return node.scrollLeft>0&&node===document.activeElement;}),`${width}: long snapshot is not focusable and scrollable.`);
    const admin=page.locator('.fixture-admin-review');
    assert.ok(await admin.evaluate(node=>node.scrollWidth<=node.clientWidth+1),`${width}, enlarged=${enlarged}: admin preview overflows: ${JSON.stringify(await admin.evaluate(node=>{const right=node.getBoundingClientRect().right;return [...node.querySelectorAll('*')].filter(child=>!child.closest('.leave-rota-preview-track')&&child.getBoundingClientRect().right>right).map(child=>({class:child.className,width:child.getBoundingClientRect().width}));}))}`);
    const subtitleFits=await page.locator('.leave-rota-preview-head span').evaluateAll(nodes=>nodes.every(node=>node.scrollWidth<=node.clientWidth+1));
    assert.ok(subtitleFits,`${width}: snapshot explanation overflows.`);
    const atomicDates=await page.locator('.leave-rota-preview-date > :is(b,strong,small,i)').evaluateAll(nodes=>nodes.every(node=>{const range=document.createRange();range.selectNodeContents(node);return range.getClientRects().length===1;}));
    assert.ok(atomicDates,`${width}: a weekday/date/month splits into individual characters.`);
  }
  if([1440,390,320].includes(width)){
    await page.locator('[data-leave-request="1"]').screenshot({path:join(root,'runtime/leave-future-approval-20261125',`leave-mobile-layout-${width}.png`)});
  }
  await page.close();
 }
 console.log('Leave layouts passed at 320–1440px: full-width mobile snapshots, readable status/balance/notes, two-day fit, focusable contained long-range scrolling and shared admin previews, including enlarged text.');
}finally{await browser.close();}
